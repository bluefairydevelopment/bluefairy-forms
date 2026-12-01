<?php
/**
 * Stubs for Renderer::render_form() and the form editor (WPMAP-441): script
 * enqueues are recorded, kses and URL sanitising pass the value through.
 * Every definition is guarded.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

// phpcs:disable

if (! function_exists('wp_enqueue_script')) {
    /** Records each call in $GLOBALS['bffrm_test_scripts']. */
    function wp_enqueue_script($handle, $src = '', $deps = [], $ver = false, $args = []) {
        $GLOBALS['bffrm_test_scripts'][] = [$handle, $src, $deps, $ver, $args];
    }
}
if (! function_exists('wp_kses_post')) {
    function wp_kses_post($data) { return strip_tags((string) $data, '<a><strong><em>'); }
}
if (! function_exists('sanitize_url')) {
    function sanitize_url($url, $protocols = null) { return (string) $url; }
}
if (! function_exists('wp_enqueue_code_editor')) {
    /** Answers $GLOBALS['bffrm_test_code_editor'] (false: the user turned syntax highlighting off). */
    function wp_enqueue_code_editor($args) { return $GLOBALS['bffrm_test_code_editor'] ?? false; }
}
if (! function_exists('wp_register_script')) {
    /** Records each call in $GLOBALS['bffrm_test_registered_scripts']. WPMAP-473. */
    function wp_register_script($handle, $src = '', $deps = [], $ver = false, $args = []) {
        $GLOBALS['bffrm_test_registered_scripts'][] = [$handle, $src, $deps, $ver, $args];
        return true;
    }
}
if (! function_exists('wp_add_inline_script')) {
    /** Records each call in $GLOBALS['bffrm_test_inline_scripts'][$handle][]. WPMAP-473. */
    function wp_add_inline_script($handle, $data, $position = 'after') {
        $GLOBALS['bffrm_test_inline_scripts'][$handle][] = [$data, $position];
        return true;
    }
}
