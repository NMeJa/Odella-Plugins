<?php
/**
 * Plugin Name:       Odella Elementor Widgets
 * Description:       A growing library of custom Elementor widgets with WooCommerce support.
 * Version:           1.0.101
 * Requires at least: 6.3
 * Requires PHP:      8.1
 * Author:            NMJ
 * License:           GPL-2.0-or-later
 * Text Domain:       nmj
 * Domain Path:       /languages
 *
 * Elementor tested up to: 3.25
 * WC requires at least:   8.0
 * WC tested up to:        9.x
 */

defined('ABSPATH') || exit;

// ── Constants ──────────────────────────────────────────────────────────────────
define('NMJ_VERSION', '1.0.101');
define('NMJ_FILE', __FILE__);
define('NMJ_PATH', plugin_dir_path(__FILE__));
define('NMJ_URL', plugin_dir_url(__FILE__));
define('NMJ_WIDGETS_DIR', NMJ_PATH . 'includes/widgets/');

// ── WooCommerce Feature Compatibility ──────────────────────────────────────────
// Must be registered at file load, before `plugins_loaded` priority 20, because
// `before_woocommerce_init` fires earlier during WooCommerce bootstrap.
add_action('before_woocommerce_init', static function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables',
            NMJ_FILE,
            true
        );
    }
});

// ── Bootstrap ──────────────────────────────────────────────────────────────────
/**
 * Fire up the plugin after both Elementor and WooCommerce are loaded.
 * Using `plugins_loaded` with a late priority keeps us safely after
 * all dependencies are registered.
 */
add_action('plugins_loaded', static function () {

    // 0. Translations. Loaded before the guards so the admin notices below are
    //    themselves translatable.
    load_plugin_textdomain('nmj', false, dirname(plugin_basename(NMJ_FILE)) . '/languages');

    // 1. Guard: Elementor must be active.
    // Cart AJAX skips Elementor, but Georgian Modern Cart strings still have to load.
    if (!did_action('elementor/loaded')) {
        if (function_exists('odella_is_moderncart_ajax_request') && odella_is_moderncart_ajax_request()) {
            require_once NMJ_PATH . 'includes/i18n.php';
            require_once NMJ_PATH . 'includes/cart-refresh.php';
            return;
        }

        // Registration drops Elementor. Load the account flush without booting widgets.
        if (function_exists('odella_is_registration_post') && odella_is_registration_post()) {
            require_once NMJ_PATH . 'includes/i18n.php';
            require_once NMJ_PATH . 'includes/account.php';
            return;
        }

        add_action('admin_notices', static function () {
            printf(
                '<div class="notice notice-warning"><p>%s</p></div>',
                sprintf(
                    /* translators: %s: plugin name, wrapped in <strong> tags. */
                    esc_html__('%s requires the Elementor plugin to be active.', 'nmj'),
                    '<strong>' . esc_html__('Odella Elementor Widgets', 'nmj') . '</strong>'
                )
            );
        });
        return;
    }

    // 2. Guard: WooCommerce must be active.
    if (!class_exists('WooCommerce')) {
        add_action('admin_notices', static function () {
            printf(
                '<div class="notice notice-warning"><p>%s</p></div>',
                sprintf(
                    /* translators: %s: plugin name, wrapped in <strong> tags. */
                    esc_html__('%s requires WooCommerce to be active.', 'nmj'),
                    '<strong>' . esc_html__('Odella Elementor Widgets', 'nmj') . '</strong>'
                )
            );
        });
        return;
    }

    // 3. Load the plugin core.
    require_once NMJ_PATH . 'includes/plugin.php';
    \NMJ\Plugin::instance();

}, 20);
