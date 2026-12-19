<?php
defined('ABSPATH') || exit;

// No merchant credentials, site-specific payment settings or WordPress REST endpoints.
final class FridayPayGitHubUpdates {
    private const SLUG = 'fridaypay-woocommerce-gateway';
    private const RELEASES = 'https://github.com/fridaydizital/fridaypay-woocommerce-gateway/releases';

    private static function package($version) {
        return self::RELEASES.'/download/v'.$version.'/'.self::SLUG.'.zip';
    }

    public static function check($update, $plugin, $file) {
        if ($file !== plugin_basename(__DIR__.'/fridaypay.php')) return $update;
        // Ignore other updaters sharing the GitHub hostname for this plugin.
        $update = false;
        $response = wp_safe_remote_get(self::RELEASES.'/latest/download/update.json', [
            'timeout'=>10, 'redirection'=>5, 'limit_response_size'=>8192,
            'user-agent'=>'FridayPay-WooCommerce-Updater',
        ]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) return $update;
        $release = json_decode(wp_remote_retrieve_body($response), true);
        $version = $release['version'] ?? null;
        $digest = $release['sha256'] ?? null;
        if (!is_string($version) || !preg_match('/^\d+\.\d+\.\d+$/D', $version) ||
            !is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest)) return $update;

        return [
            'slug'=>self::SLUG, 'version'=>$version, 'url'=>self::RELEASES.'/tag/v'.$version,
            'package'=>self::package($version), 'fridaypay_sha256'=>$digest,
            'requires'=>'5.8', 'requires_php'=>'7.4',
        ];
    }

    public static function download($reply, $package, $upgrader, $extra) {
        $file = plugin_basename(__DIR__.'/fridaypay.php');
        if (($extra['plugin'] ?? '') !== $file || is_wp_error($reply)) return $reply;
        $updates = get_site_transient('update_plugins');
        $item = $updates->response[$file] ?? null;
        $version = $item->new_version ?? '';
        $digest = $item->fridaypay_sha256 ?? '';
        $error = new WP_Error('fridaypay_release_invalid', 'FridayPay update could not be verified. Check for updates again.');
        if (!is_string($version) || !preg_match('/^\d+\.\d+\.\d+$/D', $version) ||
            !is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest) ||
            $package !== self::package($version) || !class_exists('ZipArchive') ||
            !version_compare($version, trim(file_get_contents(__DIR__.'/VERSION')), '>')) return $error;

        $path = $reply === false ? download_url($package, 60) : $reply;
        if (is_wp_error($path)) return $path;
        if (!is_string($path) || !is_file($path)) return $error;
        if (filesize($path) <= 5242880 && hash_equals($digest, (string)hash_file('sha256', $path))
            && self::validZip($path, $version)) return $path;
        if ($reply === false) wp_delete_file($path);
        return $error;
    }

    private static function validZip($path, $version) {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) return false;
        $prefix = self::SLUG.'/';
        try {
            foreach (['fridaypay.php','gateway.php','Account.php','api.php','block.js','updates.php','VERSION'] as $name) {
                if ($zip->locateName($prefix.$name) === false) return false;
            }
            $seen = [];
            $bytes = 0;
            for ($i=0; $i<$zip->numFiles; ++$i) {
                $name = $zip->getNameIndex($i);
                $bytes += $zip->statIndex($i)['size'];
                if ($bytes > 10485760 || isset($seen[strtolower($name)])) return false;
                $seen[strtolower($name)] = true;
                if (strpos($name, $prefix) !== 0 || strpos($name, '..') !== false || strpos($name, '\\') !== false) return false;
                if (substr($name, -4) === '.php') token_get_all($zip->getFromIndex($i), TOKEN_PARSE);
            }
            return trim($zip->getFromName($prefix.'VERSION')) === $version &&
                preg_match('/^\s*\*\s*Version:\s*'.preg_quote($version,'/').'\s*$/m', $zip->getFromName($prefix.'fridaypay.php'));
        } catch (Throwable $error) {
            return false;
        } finally {
            $zip->close();
        }
    }
}

add_filter('update_plugins_github.com', ['FridayPayGitHubUpdates','check'], 100, 3);
add_filter('upgrader_pre_download', ['FridayPayGitHubUpdates','download'], 10, 4);
