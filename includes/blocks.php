<?php
defined('ABSPATH') || exit;
final class CFW_Blocks implements \Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface {
    public function get_name() { return 'cdek-flex'; }
    public function initialize() {
        wp_register_script('cfw-blocks', plugins_url('assets/blocks.js', CFW_FILE), ['wp-element', 'wp-plugins', 'wc-blocks-checkout', 'cfw-picker'], CFW_VERSION, true);
    }
    public function get_script_handles() { return ['cfw-blocks']; }
    public function get_editor_script_handles() { return []; }
    public function get_script_data() { return []; }
}
