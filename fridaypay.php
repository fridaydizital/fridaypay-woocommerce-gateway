<?php
/**
 * Plugin Name: FridayPay WooCommerce Gateway
 * Description: Accept BDT payments through FridayPay hosted checkout.
 * Update URI: https://github.com/fridaydizital/fridaypay-woocommerce-gateway
 * Version: 2.1.1
 * Requires at least: 5.8
 * Author: Friday Dizital
 * Requires Plugins: woocommerce
 * Requires PHP: 7.4
 */
defined('ABSPATH') || exit;
add_filter('woocommerce_get_order_item_totals', static function ($totals, $order) {
    if ($order->get_payment_method() === 'fridaypay') {
        $number = $order->get_meta('_fridaypay_display_invoice_number') ?: $order->get_meta('_fpmerchant_fd');
        if (is_string($number) && preg_match('/^FD-[0-9]{4}-[0-9]{6}$/D', $number)) {
            $totals['fridaypay_invoice'] = ['label' => 'FridayPay Invoice', 'value' => esc_html($number)];
        }
    }
    return $totals;
}, 10, 2);
add_action('before_woocommerce_init', static function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});
add_filter('woocommerce_payment_gateways', static function ($methods) {
    require_once __DIR__ . '/gateway.php';
    $methods[] = 'FD_Woo_Gateway';
    return $methods;
});
add_action('woocommerce_api_fridaypay', static function () {
    $gateway = WC()->payment_gateways()->payment_gateways()['fridaypay'];
    $gateway->callback();
});
add_action('woocommerce_blocks_payment_method_type_registration', static function ($registry) {
    $registry->register(new class extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {
        protected $name = 'fridaypay';
        public function initialize() { $this->settings = get_option('woocommerce_fridaypay_settings', []); }
        public function is_active() {
            return WC()->payment_gateways()->payment_gateways()['fridaypay']->is_available();
        }
        public function get_payment_method_script_handles() {
            wp_register_script('fd-woo-block', plugins_url('block.js', __FILE__), ['wc-blocks-registry','wc-settings','wp-element'], '1.1.2', true);
            return ['fd-woo-block'];
        }
        public function get_payment_method_data() {
            $gateway = WC()->payment_gateways()->payment_gateways()['fridaypay'];
            return ['title' => $gateway->title, 'description' => $gateway->description];
        }
    });
});

add_action('woocommerce_api_fridaypay_merchant', static function () {
    WC()->payment_gateways()->payment_gateways()['fridaypay']->merchantCallback();
});
add_action('woocommerce_api_fpmerchant', static function () {
    WC()->payment_gateways()->payment_gateways()['fridaypay']->merchantCallback(true);
});

// Update checks are independent of checkout and webhook registration.
if (is_readable(__DIR__.'/updates.php')) {
    try { require __DIR__.'/updates.php'; } catch (Throwable $error) { error_log('FridayPay update checks unavailable.'); }
}
