<?php
/**
 * Child-process probes for code that ends the request with exit (a redirect
 * handler, a download): exit cannot run inside the test runner. The probe
 * runs the snippet in tests/exit-probe.php, where wp_safe_redirect() returns
 * instead of throwing, so the handler's own exit is what ends the process.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

// phpcs:disable

/**
 * Run a snippet in tests/exit-probe.php: [exit status, output, coverage file].
 * The coverage file holds the lines the child ran; bffrm_probe_keep() hands
 * it to the line gate (bin/method-coverage.php) once the test has asserted
 * what the child did.
 *
 * @return array{0: int, 1: string, 2: string}
 */
function bffrm_probe(string $code): array
{
    $json = tempnam(sys_get_temp_dir(), 'bffrm-probe-');
    $root = dirname(__DIR__);
    $cmd  = escapeshellarg(PHP_BINARY) . ' -d pcov.enabled=1 -d ' . escapeshellarg('pcov.directory=' . $root) . ' '
        . escapeshellarg(__DIR__ . '/exit-probe.php') . ' ' . escapeshellarg((string) $json) . ' ' . escapeshellarg(base64_encode($code));
    exec($cmd . ' 2>&1', $lines, $status);

    return [(int) $status, implode("\n", $lines), (string) $json];
}

/** Keep a probe's coverage for the gate (BFFRM_EXIT_COVERAGE_DIR), only once the probe was asserted. */
function bffrm_probe_keep(string $json): void
{
    $dir = (string) getenv('BFFRM_EXIT_COVERAGE_DIR');
    if ('' !== $dir && is_file($json) && filesize($json) > 2) {
        @mkdir($dir, 0777, true);
        copy($json, rtrim($dir, '/') . '/' . basename($json) . '.json');
    }
    @unlink($json);
}
