<?php
/**
 * TokenEndpoint class.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

namespace BlueFairy\Forms;

/**
 * GET /wp-json/bffrm/v1/tokens/{form_id}: a fresh nonce and time token for a
 * form (WPMAP-152). The form's script calls it on load, so a page served from
 * any cache (one that ignores DONOTCACHEPAGE, a CDN) still submits with
 * tokens from now.
 *
 * For visitors (user 0): a logged-in user's nonce cannot be made here, as a
 * REST request without its own nonce runs as a visitor; logged-in pages are
 * not page-cached anyway, and the script leaves them alone.
 *
 * Uncached (no-store) and rate-limited per address: 30 a minute.
 */
final class TokenEndpoint {

	public const NAMESPACE = 'bffrm/v1';
	public const LIMIT     = 30;

	/**
	 * Endpoint for these settings.
	 *
	 * @param Settings $settings The plugin settings (HMAC key, trusted proxies).
	 */
	public function __construct( private Settings $settings ) {
	}

	/**
	 * Hook routes() on rest_api_init.
	 */
	public function register(): void {
		add_action( 'rest_api_init', [ $this, 'routes' ] );
	}

	/**
	 * Register GET bffrm/v1/tokens/{form_id}, open to everyone.
	 */
	public function routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/tokens/(?P<form_id>\d+)',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'tokens' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'form_id' => [
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					],
				],
			]
		);
	}

	/**
	 * The endpoint's URL for a form.
	 *
	 * @param int $form_id Form ID.
	 */
	public static function url( int $form_id ): string {
		return rest_url( self::NAMESPACE . '/tokens/' . $form_id );
	}

	/**
	 * A fresh nonce and time token for the requested form, uncached.
	 *
	 * @param \WP_REST_Request $request The request (form_id).
	 */
	public function tokens( \WP_REST_Request $request ): \WP_REST_Response {
		PageCache::bypass();
		$form_id = (int) $request['form_id'];

		if ( self::over_limit( ClientIp::current( $this->settings ), $this->settings->get_ip_hmac_key() ) ) {
			return self::no_store( new \WP_REST_Response( [ 'code' => 'rate_limited' ], 429 ) );
		}

		if ( null === ( new FormRepository() )->find( $form_id ) ) {
			return self::no_store( new \WP_REST_Response( [ 'code' => 'not_found' ], 404 ) );
		}

		return self::no_store(
			new \WP_REST_Response(
				[
					'nonce'  => wp_create_nonce( 'bffrm_submit_' . $form_id ),
					'fields' => ( new SpamChecker( $this->settings ) )->fresh_fields( 'bffrm_' . $form_id ),
				],
				200
			)
		);
	}

	/**
	 * Count this address's requests in the current minute; true past LIMIT.
	 *
	 * WPMAP-453 counted this through the object cache instead of a
	 * transient, to spare a wp_options write on every anonymous page view.
	 * WPMAP-497: that only works with a persistent object cache (Redis,
	 * Memcached) — WordPress's own default object cache is in-memory and
	 * per-request, so the count never survives to the next request on
	 * ordinary hosting and the limit silently never fires. Counted through
	 * the same DB-backed RateLimiter SubmissionHandler uses instead, with
	 * form_id 0 as a sentinel for "any form" (real form IDs auto-increment
	 * from 1, so 0 never collides). WPMAP-453's other change — the client
	 * script's data-bffrm-rendered freshness check (form-tokens.js) — means
	 * this endpoint is no longer hit on every anonymous page view, only on
	 * a genuinely stale cache hit, so the write this reintroduces is far
	 * rarer than the one WPMAP-453 originally removed.
	 *
	 * @param string $ip  The client address.
	 * @param string $key The HMAC key ('' hashes with plain SHA-256).
	 */
	public static function over_limit( string $ip, string $key ): bool {
		// WPMAP-471 made Settings::get_ip_hmac_key() always return a key;
		// WPMAP-494 removes the plain-hash fallback that was dead code
		// once that landed.
		$hash = hash_hmac( 'sha256', $ip, $key );

		return ( new RateLimiter( self::LIMIT ) )->is_limited( $hash, 0 );
	}

	/**
	 * Mark a response uncacheable.
	 *
	 * @param \WP_REST_Response $response The response.
	 */
	private static function no_store( \WP_REST_Response $response ): \WP_REST_Response {
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private' );
		$response->header( 'Expires', 'Wed, 11 Jan 1984 05:00:00 GMT' );

		return $response;
	}
}
