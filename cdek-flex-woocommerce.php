<?php
/**
 * Plugin Name: CDEK Flex for WooCommerce
 * Description: Прямая интеграция WooCommerce со СДЭК: тарифы, ПВЗ, отправления, документы и отслеживание. Без лицензий и платных модулей.
 * Version: 0.1.0
 * Requires at least: 6.6
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 * WC requires at least: 9.0
 * Text Domain: cdek-flex-woocommerce
 * License: GPL-3.0-or-later
 */
defined('ABSPATH') || exit;
define('CFW_VERSION', '0.1.0');
define('CFW_FILE', __FILE__);
define('CFW_DIR', __DIR__ . '/');
add_action('before_woocommerce_init', static function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', CFW_FILE, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', CFW_FILE, true);
    }
});
add_action('plugins_loaded', static function () {
    if (!class_exists('WooCommerce')) { return; }
    foreach (['domain', 'api', 'settings', 'shipping', 'checkout', 'orders', 'admin'] as $file) {
        require_once CFW_DIR . 'includes/' . $file . '.php';
    }
    add_filter('woocommerce_integrations', static function ($classes) { $classes[] = 'CFW_Settings'; return $classes; });
    add_filter('woocommerce_shipping_methods', static function ($classes) { $classes['cdek_flex'] = 'CFW_Shipping'; return $classes; });
    CFW_Checkout::boot();
    CFW_Orders::boot();
    CFW_Admin::boot();
});
register_deactivation_hook(__FILE__, static function () {
    foreach (['cfw_sync', 'cfw_sync_batch', 'cfw_sync_one'] as $hook) { wp_unschedule_hook($hook); }
    if (function_exists('as_unschedule_all_actions')) { as_unschedule_all_actions('cfw_sync_one', null, 'cdek-flex'); }
});
