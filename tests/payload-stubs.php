<?php
declare(strict_types=1);

/**
 * Stubs for the payload-value tests (WPMAP-147): wp_mail() and the helpers
 * Mailer::notify_admin(), GdprHandler::export_user_data() and the submission
 * screen touch, and a $wpdb that answers with seeded rows. Every definition is
 * guarded, so a stub tests/bootstrap.php already defines wins.
 */

// phpcs:disable

defined('ABSPATH') || define('ABSPATH', __DIR__ . '/');
defined('ARRAY_A') || define('ARRAY_A', 'ARRAY_A');

if (! function_exists('__')) {
    function __($text, $domain = 'default') { return (string) $text; }
}
if (! function_exists('esc_html_e')) {
    function esc_html_e($text, $domain = 'default') { echo htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
}
if (! function_exists('esc_url')) {
    function esc_url($url) { return htmlspecialchars((string) $url, ENT_QUOTES, 'UTF-8'); }
}
if (! function_exists('admin_url')) {
    function admin_url($path = '') { return 'https://example.test/wp-admin/' . ltrim((string) $path, '/'); }
}
if (! function_exists('get_bloginfo')) {
    function get_bloginfo($show = '') { return 'Example Site'; }
}
if (! function_exists('sanitize_email')) {
    function sanitize_email($email) { return (string) filter_var((string) $email, FILTER_SANITIZE_EMAIL); }
}
if (! function_exists('wp_mail')) {
    /** Records each call in $GLOBALS['bffrm_test_mail']. */
    function wp_mail($to, $subject, $message, $headers = '', $attachments = []) {
        $GLOBALS['bffrm_test_mail'][] = ['to' => $to, 'subject' => $subject, 'body' => $message, 'headers' => $headers];
        return true;
    }
}

/**
 * A $wpdb whose get_row()/get_results() answer with $GLOBALS['bffrm_test_rows'].
 */
final class BFFRM_Test_Wpdb
{
    public string $prefix = 'wp_';

    public function prepare(string $query, mixed ...$args): string
    {
        $args = 1 === count($args) && is_array($args[0]) ? $args[0] : $args;
        return vsprintf(str_replace(['%s', '%d'], ["'%s'", '%d'], $query), $args);
    }

    public function get_row(string $query, $output = null): ?array { return $GLOBALS['bffrm_test_rows'][0] ?? null; }

    public function get_results(string $query, $output = null): array { $this->queries[] = $query; return $GLOBALS['bffrm_test_rows'] ?? []; }

    /** @var string[] */
    public array $queries = [];

    /**
     * In-memory stand-in for the bffrm_rate_limits table's counts, keyed by
     * "ip_hash|form_id|window_key" — so RateLimiter::is_limited() actually
     * accumulates across calls here, the way the real upsert does.
     *
     * @var array<string, int>
     */
    private array $rate_counts = [];

    public function query(string $query)
    {
        $this->queries[] = $query;
        if (preg_match("/INSERT INTO `wp_bffrm_rate_limits`.*VALUES \('([^']*)', (\d+), '([^']*)'/s", $query, $m)) {
            $key = $m[1] . '|' . $m[2] . '|' . $m[3];
            $this->rate_counts[$key] = ($this->rate_counts[$key] ?? 0) + 1;
        }
        return 1;
    }

    public function get_var(string $query)
    {
        $this->queries[] = $query;
        if (preg_match("/SELECT `count` FROM `wp_bffrm_rate_limits` WHERE `ip_hash` = '([^']*)' AND `form_id` = (\d+) AND `window_key` = '([^']*)'/", $query, $m)) {
            $key = $m[1] . '|' . $m[2] . '|' . $m[3];
            return $this->rate_counts[$key] ?? 0;
        }
        if (preg_match('/SELECT `id` FROM `wp_bffrm_forms` WHERE `id` = /', $query)) {
            // Mirrors get_row()'s convention: $GLOBALS['bffrm_test_rows'] decides
            // whether a form is "found", not the id in the query text.
            return $GLOBALS['bffrm_test_rows'][0]['id'] ?? null;
        }
        return 0;
    }

    /** @var array<int, array{0: string, 1: array<string, mixed>}> */
    public array $inserts = [];

    public function insert(string $table, array $data, $format = null) { $this->inserts[] = [$table, $data]; return 1; }
}
