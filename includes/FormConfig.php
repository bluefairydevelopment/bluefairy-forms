<?php
/**
 * FormConfig class.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms;

/**
 * Decodes a form row's config_json, once per form per request.
 *
 * WPMAP-464: a submission is validated and processed by several independent
 * classes across this plugin and Forms Pro, each reading the same form's
 * config_json — SubmissionHandler, then (Pro) FormScheduler,
 * SubmissionLimiter, CaptchaVerifier, ConditionalLogic, WebhookDispatcher,
 * ConfirmationMailer and NotificationRouter. Each used to json_decode() it
 * again; cheap per call, pure duplication across a request.
 */
final class FormConfig {

	/**
	 * This request's decoded configs, by form id.
	 *
	 * @var array<int, array<string, mixed>|null>
	 */
	private static array $cache = [];

	/**
	 * $form['config_json'], decoded — the same array every time for one
	 * form id in one request, whichever class asks first.
	 *
	 * @param array<string, mixed> $form Form row; config_json is the JSON, id the form id.
	 * @return array<string, mixed>|null Null when config_json is missing or not a JSON object.
	 */
	public static function decode( array $form ): ?array {
		$id = (int) ( $form['id'] ?? 0 );
		if ( $id > 0 && array_key_exists( $id, self::$cache ) ) {
			return self::$cache[ $id ];
		}

		$decoded = json_decode( (string) ( $form['config_json'] ?? '' ), true );
		$config  = is_array( $decoded ) ? $decoded : null;

		if ( $id > 0 ) {
			self::$cache[ $id ] = $config;
		}

		return $config;
	}

	/**
	 * Forget this request's cached answers (tests only).
	 */
	public static function reset(): void {
		self::$cache = [];
	}
}
