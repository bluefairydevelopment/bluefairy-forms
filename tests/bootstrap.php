<?php
declare(strict_types=1);

/**
 * PHPUnit bootstrap — stubs WordPress functions used by the plugin classes.
 *
 * Only functions exercised by the unit-test suite are defined here.
 * Integration and E2E coverage lives in the Playwright suite at
 * ~/Sites/wp-testkit/suites/forms/ (the rig that certifies this plugin).
 */

require_once __DIR__ . '/../vendor/autoload.php';

// ---------------------------------------------------------------------------
// WordPress function stubs
// ---------------------------------------------------------------------------

if (! function_exists('is_email')) {
    function is_email(string $email): bool
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }
}

if (! function_exists('is_user_logged_in')) {
    function is_user_logged_in(): bool
    {
        return ! empty($GLOBALS['bffrm_test_logged_in']);
    }
}

if (! function_exists('apply_filters')) {
    /** @param mixed ...$args */
    function apply_filters(string $tag, mixed $value, mixed ...$args): mixed
    {
        // A test hooks a filter by listing callables in
        // $GLOBALS['bffrm_test_filters'][$tag]; with none, the value passes through.
        foreach ($GLOBALS['bffrm_test_filters'][$tag] ?? [] as $callback) {
            $value = $callback($value, ...$args);
        }
        return $value;
    }
}

if (! function_exists('do_action')) {
    /** @param mixed ...$args */
    function do_action(string $tag, mixed ...$args): void
    {
        $GLOBALS['bffrm_test_did'][] = [$tag, $args];
        foreach ($GLOBALS['bffrm_test_actions'][$tag] ?? [] as $callback) {
            $callback(...$args);
        }
    }
}

if (! function_exists('has_action')) {
    /** Hooked in $GLOBALS['bffrm_test_actions'][$tag]: 10 (core's default priority), else false. */
    function has_action(string $tag, mixed $callback = false): bool|int
    {
        return [] !== ($GLOBALS['bffrm_test_actions'][$tag] ?? []) ? 10 : false;
    }
}

if (! function_exists('has_filter')) {
    /** Hooked in $GLOBALS['bffrm_test_filters'][$tag]: 10, else false. */
    function has_filter(string $tag, mixed $callback = false): bool|int
    {
        return [] !== ($GLOBALS['bffrm_test_filters'][$tag] ?? []) ? 10 : false;
    }
}

if (! function_exists('get_option')) {
    function get_option(string $option, mixed $default = false): mixed
    {
        if (isset($GLOBALS['bffrm_test_option_cb'])) {
            return ($GLOBALS['bffrm_test_option_cb'])($option, $default);
        }
        return array_key_exists($option, $GLOBALS['bffrm_test_options'] ?? []) ? $GLOBALS['bffrm_test_options'][$option] : $default;
    }
}

if (! function_exists('update_option')) {
    function update_option(string $option, mixed $value, bool|string $autoload = true): bool
    {
        $GLOBALS['bffrm_test_options'][$option] = $value;
        return true;
    }
}

if (! function_exists('wp_generate_password')) {
    function wp_generate_password(int $length = 12, bool $special = true, bool $extra_special = false): string
    {
        return bin2hex(random_bytes((int) ceil($length / 2)));
    }
}

if (! function_exists('hash_hmac')) {
    // hash_hmac is a native PHP function — no stub needed.
}

if (! function_exists('esc_attr')) {
    function esc_attr(string $text): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
}

if (! function_exists('esc_html')) {
    function esc_html(string $text): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
}

if (! function_exists('esc_html__')) {
    function esc_html__(string $text, string $domain = 'default'): string { return $text; }
}

if (! function_exists('wp_specialchars_decode')) {
    /** WPMAP-475's Mailer::notify_admin() added the one call this plugin
     * makes to it; no test file had ever needed it before. */
    function wp_specialchars_decode(string $text, int|string $quote_style = ENT_NOQUOTES): string
    {
        return htmlspecialchars_decode($text, $quote_style);
    }
}

if (! function_exists('wp_create_nonce')) {
    function wp_create_nonce(string $action = ''): string
    {
        return substr(md5($action . time()), 0, 10);
    }
}

if (! function_exists('sanitize_text_field')) {
    function sanitize_text_field(string $str): string { return trim($str); }
}

if (! function_exists('absint')) {
    function absint(mixed $maybeint): int { return abs((int) $maybeint); }
}

// WPMAP-453: a plain array, not persisted between requests, matching the
// behaviour of WordPress's own default (non-persistent) object cache when no
// caching plugin provides one — the case this stub exists to model. Each
// test that exercises a cached lookup resets $GLOBALS['bffrm_test_cache']
// itself, the same convention already used for bffrm_test_options etc.
if (! function_exists('wp_cache_get')) {
    function wp_cache_get(string $key, string $group = ''): mixed
    {
        // Not `?? false`: a cached null (a "no such row" answer) must read
        // back as null, not fall through to the "not cached at all" value.
        $bucket = $GLOBALS['bffrm_test_cache'][$group] ?? [];
        return array_key_exists($key, $bucket) ? $bucket[$key] : false;
    }
}
if (! function_exists('wp_cache_set')) {
    function wp_cache_set(string $key, mixed $data, string $group = '', int $expire = 0): bool
    {
        $GLOBALS['bffrm_test_cache'][$group][$key] = $data;
        return true;
    }
}
if (! function_exists('wp_cache_delete')) {
    function wp_cache_delete(string $key, string $group = ''): bool
    {
        unset($GLOBALS['bffrm_test_cache'][$group][$key]);
        return true;
    }
}
require_once __DIR__ . '/payload-stubs.php';
require_once __DIR__ . '/handler-stubs.php';
require_once __DIR__ . '/probe-stubs.php';
require_once __DIR__ . '/coverage-stubs.php';
require_once __DIR__ . '/render-stubs.php';
