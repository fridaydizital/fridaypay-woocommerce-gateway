<?php
defined('ABSPATH') || exit;

require_once __DIR__.'/Account.php';
require_once __DIR__.'/api.php';

class FD_Woo_Gateway extends WC_Payment_Gateway {
    private const BASE = 'https://fridaydizital.com';

    public function __construct() {
        $this->id = 'fridaypay';
        $this->method_title = 'FridayPay';
        $this->method_description = 'Hosted BDT checkout. Register your HTTPS store URL in the FridayPay allowlist.';
        $this->form_fields = [
            'enabled' => ['title'=>'Enable FridayPay','type'=>'checkbox','default'=>'no'],
            'title' => ['title'=>'Checkout title','type'=>'text','default'=>'FridayPay'],
            'description' => ['title'=>'Description','type'=>'textarea','default'=>'Pay securely with FridayPay.'],
            'api_key' => ['title'=>'FridayPay API key','type'=>'password'],
        ];
        $this->init_settings();
        if (get_option('woocommerce_fridaypay_settings', false) === false) {
            $legacy = get_option('woocommerce_fpmerchant_settings', []);
            if (!empty($legacy['api_key'])) {
                $this->settings = array_merge($this->settings, $legacy);
            }
        }
        foreach (['enabled','title','description'] as $field) {
            $this->$field = $this->get_option($field);
        }
        add_action('woocommerce_update_options_payment_gateways_fridaypay', [$this, 'process_admin_options']);
    }

    public function is_available() {
        return parent::is_available() && $this->get_option('api_key') !== '' && get_woocommerce_currency() === 'BDT' && is_ssl();
    }

    private function request($path, $payload = null) {
        $args = ['method'=>$payload === null ? 'GET' : 'POST', 'timeout'=>20, 'redirection'=>0,
            'headers'=>['Accept'=>'application/json','Content-Type'=>'application/json','X-FRIDAYPAY-API-KEY'=>$this->get_option('api_key')]];
        if ($payload !== null) {
            $args['body'] = wp_json_encode($payload);
        }
        $response = wp_safe_remote_request(self::BASE . $path, $args);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            throw new RuntimeException('Gateway unavailable');
        }
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (($body['ok'] ?? false) !== true) {
            throw new RuntimeException('Invalid response');
        }
        return $body;
    }

    private function locked($id, $operation) {
        global $wpdb;
        $name = hash('sha256', home_url() . '/fridaypay/' . $id);
        if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $name)) !== 1) {
            throw new RuntimeException('Order busy');
        }
        try {
            return $operation(wc_get_order($id));
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
    }

    public function process_payment($order_id) {
        try {
            return $this->locked($order_id, function ($order) {
                if (!$order || !$order->needs_payment() || $order->get_currency() !== 'BDT' || !$this->is_available()) {
                    throw new RuntimeException('Order unavailable');
                }
                $amount = wc_format_decimal($order->get_total(), 2);
                $url = $order->get_meta('_fridaypay_url');
                if ($url && $order->get_meta('_fridaypay_amount') !== $amount) {
                    throw new RuntimeException('Order amount changed');
                }
                if (!$url) {
                    $key = $this->get_option('api_key');
                    if (FridayPayAccount::type($key) === 'merchant') {
                        $ref = FridayPayUnifiedMerchantApi::ref('woo', home_url(), $order->get_id());
                        $result = FridayPayUnifiedMerchantApi::call($key, 'checkout', [
                            'order_ref'=>$ref, 'amount'=>$amount,
                            'webhook_url'=>WC()->api_request_url('fridaypay_merchant', true),
                        ]);
                        $order->update_meta_data('_fpmerchant_fd', $result['display_invoice_number']);
                        $order->update_meta_data('_fridaypay_amount', $amount);
                        $order->update_meta_data('_fridaypay_url', $result['payment_url']);
                        $order->save();
                        return ['result'=>'success', 'redirect'=>$result['payment_url']];
                    }
                    $result = $this->request('/api/payment/create', [
                        'amount'=>$amount, 'email'=>$order->get_billing_email(), 'full_name'=>$order->get_formatted_billing_full_name(),
                        'redirect_url'=>$this->get_return_url($order), 'cancel_url'=>$order->get_checkout_payment_url(),
                        'webhook_url'=>WC()->api_request_url('fridaypay'),
                        'metadata'=>['type'=>'woocommerce', 'woo_order_id'=>$order->get_id(), 'currency'=>'BDT',
                            'invoiceid'=>hash('sha256', home_url() . '/' . $order->get_order_key())],
                    ]);
                    $url = $result['payment_url'] ?? '';
                    if (!preg_match('~^https://fridaydizital\.com/pay/[A-Za-z0-9_-]+(?:\?[^\s#]*)?$~D', $url) ||
                        !preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $result['invoice_id'] ?? '')) {
                        throw new RuntimeException('Invalid checkout');
                    }
                    $order->update_meta_data('_fridaypay_invoice', $result['invoice_id']);
                    $this->store_display_number($order, $result);
                    $order->update_meta_data('_fridaypay_amount', $amount);
                    $order->update_meta_data('_fridaypay_url', $url);
                    $order->save();
                }
                return ['result'=>'success','redirect'=>$url];
            });
        } catch (Throwable $e) {
            wc_add_notice('FridayPay checkout could not start. Please check the order and try again.', 'error');
            return ['result'=>'failure'];
        }
    }

    private function store_display_number($order, $response) {
        $number = $response['display_invoice_number'] ?? null;
        if (is_string($number) && preg_match('/^FD-[0-9]{4}-[0-9]{6}$/D', $number)) {
            $order->update_meta_data('_fridaypay_display_invoice_number', $number);
        }
    }

    public function callback() {
        $key = (string)$this->get_option('api_key');
        $new = $_SERVER['HTTP_X_FRIDAYPAY_API_KEY'] ?? null;
        $old = $_SERVER['HTTP_X_CREATIVEPAY_API_KEY'] ?? null;
        $incomingKey = ($new !== null && $old !== null && $new !== $old) ? '' : ($new ?? $old ?? '');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $key === '' || !hash_equals($key, $incomingKey)) {
            wp_send_json(['ok'=>false], 403);
        }
        $event = json_decode(file_get_contents('php://input'), true);
        $id = $event['invoice_id'] ?? '';
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $id)) {
            wp_send_json(['ok'=>false], 400);
        }
        try {
            $payment = $this->request('/api/payment/verify/' . rawurlencode($id))['data'] ?? [];
            $meta = $payment['metadata'] ?? [];
            $status = $this->locked(absint($meta['woo_order_id'] ?? 0), function ($order) use ($payment, $meta, $id) {
                if (!$order || $order->get_payment_method() !== 'fridaypay' || $order->get_meta('_fridaypay_invoice') !== $id ||
                    ($payment['invoice_id'] ?? '') !== $id || ($meta['type'] ?? '') !== 'woocommerce' ||
                    ($meta['invoiceid'] ?? '') !== hash('sha256', home_url() . '/' . $order->get_order_key()) ||
                    ($meta['currency'] ?? '') !== $order->get_currency() ||
                    !preg_match('/^\d+(?:\.\d{1,2})?$/D', (string)($payment['amount'] ?? '')) ||
                    wc_format_decimal($payment['amount'], 2) !== wc_format_decimal($order->get_total(), 2)) {
                    throw new UnexpectedValueException();
                }
                $this->store_display_number($order, $payment);
                $order->save_meta_data();
                if (($payment['status'] ?? '') !== 'COMPLETED') {
                    return 'received';
                }
                $txn = $payment['transaction_id'] ?? '';
                if (!is_string($txn) || trim($txn) === '') {
                    throw new UnexpectedValueException();
                }
                if ($order->is_paid() && $order->get_transaction_id() === $txn) {
                    return 'recorded';
                }
                if (!$order->needs_payment() || !$order->payment_complete($txn)) {
                    throw new RuntimeException('Order requires review');
                }
                return 'recorded';
            });
        } catch (UnexpectedValueException $e) {
            wp_send_json(['ok'=>false], 422);
        } catch (Throwable $e) {
            wp_send_json(['ok'=>false], 503);
        }
        wp_send_json(['ok'=>true, 'status'=>$status]);
    }
    public function merchantCallback($legacy = false) {
        global $wpdb;
        $key=$legacy ? (get_option('woocommerce_fpmerchant_settings', [])['api_key'] ?? '') : $this->get_option('api_key');
        try{
            $event=FridayPayUnifiedMerchantApi::event(file_get_contents('php://input'),$key,$_SERVER['HTTP_X_FRIDAYPAY_SIGNATURE']??'');
        }catch(Throwable $e){wp_send_json(['ok'=>false],403);}
        $ref=$event['order_ref'];
        $id=(int)substr(strrchr($ref,'-')?:'',1);
        if(!$id || $ref!==FridayPayUnifiedMerchantApi::ref('woo',home_url(),$id)) wp_send_json(['ok'=>false],422);
        $lock=hash('sha256','woo/'.$ref);
        if((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$lock))!==1) wp_send_json(['ok'=>false],503);
        try {
            $o=wc_get_order($id);
            $p=FridayPayUnifiedMerchantApi::call($key,'verify',['order_ref'=>$ref]);
            $fd=$p['display_invoice_number'];
            if(!$o || $o->get_payment_method()!==($legacy ? 'fpmerchant' : 'fridaypay') || $o->get_currency()!=='BDT' || $o->get_meta('_fpmerchant_fd')!==$fd ||
                ($event['display_invoice_number']??null)!==$fd || !FridayPayUnifiedMerchantApi::sameAmount($o->get_total(),$p['amount'])) throw new RuntimeException();
            if($p['status']==='paid' && !($o->is_paid() && $o->get_transaction_id()===$fd)){
                if(!$o->needs_payment() || !$o->payment_complete($fd)) throw new RuntimeException();
            }
            $code=200;
        }catch(Throwable $e){$code=503;}
        finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
        wp_send_json(['ok'=>$code===200],$code);
    }
}
