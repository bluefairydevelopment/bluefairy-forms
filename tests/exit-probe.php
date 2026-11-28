<?php
/**
 * Runs one PHP snippet in a process of its own, for the code that ends the
 * request with exit (a redirect handler, the CSV and file downloads): exit
 * cannot run inside the test runner. wp_safe_redirect() returns here instead
 * of throwing, so the handler's own exit is what ends the process.
 *
 *   php -d pcov.enabled=1 tests/exit-probe.php <out.json|''> <base64 snippet>
 *
 * With pcov loaded, the lines the process ran under includes/ are written as
 * JSON to <out.json> when it ends (the pcov method gate merges them with the
 * suite's report). Prints NOT-EXITED if the snippet returns.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

// phpcs:ignoreFile -- test tooling.

$bffrm_probe_out  = (string) ( $argv[1] ?? '' );
$bffrm_probe_code = (string) base64_decode( (string) ( $argv[2] ?? '' ), true );

if ( '' !== $bffrm_probe_out && function_exists( '\\pcov\\start' ) ) {
	\pcov\start();
	register_shutdown_function(
		static function () use ( $bffrm_probe_out ): void {
			\pcov\stop();
			$ran = [];
			foreach ( \pcov\collect( \pcov\all ) as $file => $lines ) {
				if ( ! str_contains( (string) $file, '/includes/' ) ) {
					continue;
				}
				foreach ( $lines as $line => $hits ) {
					if ( $hits > 0 ) {
						$ran[ $file ][] = (int) $line;
					}
				}
			}
			file_put_contents( $bffrm_probe_out, (string) json_encode( $ran ) );
		}
	);
}

require __DIR__ . '/bootstrap.php';
$GLOBALS['bffrm_redirect_returns'] = true;
eval( $bffrm_probe_code ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
echo "\nNOT-EXITED\n";
