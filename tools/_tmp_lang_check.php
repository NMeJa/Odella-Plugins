<?php
add_action('template_redirect', function () {
    if (!isset($_GET['odella_lang_debug'])) {
        return;
    }
    $post = get_queried_object();
    nocache_headers();
    header('Content-Type: text/plain; charset=utf-8');
    echo 'locale=' . var_export(function_exists('pll_current_language') ? pll_current_language('locale') : null, true) . "\n";
    echo 'slug=' . var_export(function_exists('pll_current_language') ? pll_current_language('slug') : null, true) . "\n";
    echo 'queried=' . (is_object($post) && isset($post->ID) ? $post->ID . ' ' . $post->post_name : gettype($post)) . "\n";
    if (is_object($post) && isset($post->ID) && function_exists('pll_get_post_language')) {
        echo 'post_lang=' . pll_get_post_language((int) $post->ID, 'slug') . "\n";
    }
    echo 'acf_current=' . var_export(function_exists('acf_get_setting') ? acf_get_setting('current_language') : null, true) . "\n";
    echo 'valid=' . (function_exists('acf_get_valid_post_id') ? acf_get_valid_post_id('options') : '') . "\n";
    echo 'has_filter=' . (has_filter('acf/settings/current_language') ? 'yes' : 'no') . "\n";
    exit;
}, 999);
