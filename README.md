# FridayPay WooCommerce Gateway

Accept BDT payments through FridayPay hosted checkout with a company or merchant account.

## Installation and upgrades

1. Back up the store. Download **fridaypay-woocommerce-gateway.zip** from the [latest release](https://github.com/fridaydizital/fridaypay-woocommerce-gateway/releases/latest). Use the packaged asset, which has the correct plugin folder.
2. In WordPress select Plugins → Add Plugin → Upload Plugin. For an existing installation choose Replace current with uploaded. Keep the plugin directory and do not uninstall it.
3. Activate WooCommerce and FridayPay. Check WooCommerce → Settings → Payments → FridayPay. Existing gateway settings and API keys remain in WordPress.
4. In Plugins → Installed Plugins, choose Enable auto-updates for FridayPay. WordPress checks periodically through WP-Cron. For manual updates use Dashboard → Updates → Check again.

WordPress 5.8+, a compatible WooCommerce installation, PHP 7.4+ with cURL and ZipArchive, HTTPS and BDT are required. Sites must allow outbound HTTPS to GitHub and its release asset hosts. Update checks read update.json directly from GitHub Releases and validate the ZIP against its SHA-256 before installation. Payment requests still go to FridayPay. Never put store credentials in this repository.

## Publishing

Update VERSION and the Version header in fridaypay.php together. Test the gateway, commit and push a matching stable tag such as v2.1.0. GitHub Actions checks the version and syntax and publishes the installable ZIP and update.json. Include any new runtime files in the package list. Branch pushes do not publish releases.
