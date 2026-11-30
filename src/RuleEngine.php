<?php
/**
 * Rule engine for analyzing cache headers against best practices.
 *
 * @package CacheChecker
 */

namespace CacheChecker;

/**
 * Analyzes cache headers and identifies issues based on best practices.
 */
class RuleEngine {

	/**
	 * Issue severity levels.
	 */
	public const LEVEL_ERROR   = 'error';
	public const LEVEL_WARNING = 'warning';
	public const LEVEL_INFO    = 'info';

	/**
	 * Recommended max-age values by resource type (in seconds).
	 */
	private const RECOMMENDED_MAX_AGE = [
		ResourceType::JS    => 31536000, // 1 year for fingerprinted.
		ResourceType::CSS   => 31536000, // 1 year for fingerprinted.
		ResourceType::FONT  => 31536000, // 1 year for fingerprinted.
		ResourceType::IMAGE => 86400,    // 1 day.
		ResourceType::HTML  => 60,       // 1 minute for browser.
	];

	/**
	 * Cookies CDNs set at their edge, outside the origin's control (Cloudflare).
	 */
	public const CDN_EDGE_COOKIES = [ '__cf_bm', '_cfuvid', '__cflb', 'cf_clearance', '__cfruid', '__cfwaitingroom' ];

	/**
	 * Minimum acceptable max-age for static assets (1 hour).
	 */
	private const MIN_STATIC_MAX_AGE = 3600;

	/**
	 * Analyze headers for a resource and return issues.
	 *
	 * @param array  $headers       Parsed headers from HeaderParser.
	 * @param string $resource_type Resource type constant.
	 * @param string $url           Resource URL.
	 * @param bool   $fingerprinted Whether the resource appears fingerprinted.
	 * @param array  $context       Extra facts: 'is_external' (bool, asset on another host than the page).
	 *
	 * @return array List of issues found.
	 */
	public function analyze( array $headers, string $resource_type, string $url, bool $fingerprinted = false, array $context = [] ): array {
		$issues = [];

		// Run checks based on resource type.
		$issues = array_merge( $issues, $this->check_common_issues( $headers ) );

		if ( ResourceType::is_static( $resource_type ) ) {
			$issues = array_merge(
				$issues,
				$this->check_static_asset_issues( $headers, $resource_type, $fingerprinted )
			);
		}

		if ( $resource_type === ResourceType::HTML ) {
			$issues = array_merge( $issues, $this->check_html_issues( $headers ) );
		}

		if ( $resource_type === ResourceType::IMAGE ) {
			$issues = array_merge( $issues, $this->check_image_issues( $headers ) );
		}

		if ( $resource_type === ResourceType::API ) {
			$issues = array_merge( $issues, $this->check_api_issues( $headers ) );
		}

		if ( $resource_type === ResourceType::FONT ) {
			$issues = array_merge( $issues, $this->check_font_issues( $headers, ! empty( $context['is_external'] ) ) );
		}

		// Check CDN-specific issues.
		if ( $headers['cdn']['detected'] ) {
			$issues = array_merge( $issues, $this->check_cdn_issues( $headers, $resource_type ) );
		}

		return $issues;
	}

	/**
	 * Check for common cache header issues.
	 *
	 * @param array $headers Parsed headers.
	 *
	 * @return array Issues found.
	 */
	private function check_common_issues( array $headers ): array {
		$issues = [];
		$cc     = $headers['cache_control'];

		// No Cache-Control at all: caches fall back to heuristics (guide: "Freshness lifetime",
		// "Clock skew and heuristic surprises": "Explicit freshness directives are always safer").
		if ( $cc['raw'] === '' ) {
			if ( $headers['expires'] === null ) {
				$issues[] = $this->create_issue(
					'missing_cache_control',
					'No Cache-Control or Expires header',
					'Browsers and CDNs will guess how long to cache this (heuristic freshness). Set an explicit Cache-Control.',
					self::LEVEL_WARNING
				);
			} else {
				$issues[] = $this->create_issue(
					'expires_only',
					'Only the legacy Expires header sets freshness',
					'Expires is the older way to set freshness and is ignored when Cache-Control max-age is present. Prefer Cache-Control.',
					self::LEVEL_INFO
				);
			}
		}

		// private forbids shared caches, so s-maxage (shared caches only) can never apply
		// (guide: definitions of private and s-maxage; the combination itself isn't discussed).
		if ( $cc['private'] && $cc['s_maxage'] !== null ) {
			$issues[] = $this->create_issue(
				'private_with_s_maxage',
				'private together with s-maxage',
				'private means only the browser may store this; s-maxage applies only to shared caches (CDNs), so it has no effect. Drop one: public + s-maxage to cache at the CDN, or private alone for personal responses.',
				self::LEVEL_WARNING
			);
		}

		// Set-Cookie on a response shared caches may store (HTTP spec; not covered by the guide).
		// Cookies a CDN adds at its own edge (Cloudflare bot management, load balancing) aren't the origin's doing.
		$shared_cacheable = ( $cc['public'] || $cc['s_maxage'] !== null ) && ! $cc['private'] && ! $cc['no_store'];
		$origin_cookies   = array_diff( $headers['set_cookie_names'] ?? [], self::CDN_EDGE_COOKIES );
		if ( ! empty( $headers['set_cookie'] ) && $origin_cookies && $shared_cacheable ) {
			$issues[] = $this->create_issue(
				'set_cookie_cacheable',
				'Set-Cookie on a response CDNs may cache',
				'A shared cache could store this response with its cookie and hand it to other visitors, or bypass caching altogether. Drop the cookie on cacheable responses or mark them private.',
				self::LEVEL_WARNING,
				'spec'
			);
		}

		// Guide ("The Date header"): "Every response should carry a Date header".
		if ( empty( $headers['date'] ) ) {
			$issues[] = $this->create_issue(
				'missing_date',
				'Missing Date header',
				'Caches use Date to calculate age and freshness; every response should carry one.',
				self::LEVEL_INFO
			);
		}

		// Conflicting directives.
		if ( $cc['no_store'] && $cc['max_age'] !== null && $cc['max_age'] > 0 ) {
			$issues[] = $this->create_issue(
				'conflicting_directives',
				'no-store conflicts with max-age',
				'Cache-Control contains both no-store and max-age, which is contradictory.',
				self::LEVEL_ERROR
			);
		}

		if ( $cc['public'] && $cc['private'] ) {
			$issues[] = $this->create_issue(
				'conflicting_directives',
				'public and private directives conflict',
				'Cache-Control cannot be both public and private.',
				self::LEVEL_ERROR
			);
		}

		// Vary: * makes resource uncacheable.
		if ( $headers['vary']['has_wildcard'] ?? false ) {
			$issues[] = $this->create_issue(
				'vary_wildcard',
				'Vary: * makes resource effectively uncacheable',
				'Using Vary: * means each request is treated as unique, defeating caching.',
				self::LEVEL_ERROR
			);
		}

		// Vary: User-Agent causes cache fragmentation.
		if ( $headers['vary']['has_user_agent'] ?? false ) {
			$issues[] = $this->create_issue(
				'vary_user_agent',
				'Vary: User-Agent causes severe cache fragmentation',
				'User-Agent has thousands of variants. Consider normalizing at CDN level instead.',
				self::LEVEL_WARNING
			);
		}

		// Vary: Cookie can cause fragmentation.
		if ( $headers['vary']['has_cookie'] ?? false ) {
			$issues[] = $this->create_issue(
				'vary_cookie',
				'Vary: Cookie may cause cache fragmentation',
				'Cookie values vary per user. Consider bypassing cache for authenticated users instead.',
				self::LEVEL_WARNING
			);
		}

		return $issues;
	}

	/**
	 * Check issues specific to static assets (JS, CSS, fonts).
	 *
	 * @param array  $headers       Parsed headers.
	 * @param string $resource_type Resource type.
	 * @param bool   $fingerprinted Whether asset is fingerprinted.
	 *
	 * @return array Issues found.
	 */
	private function check_static_asset_issues( array $headers, string $resource_type, bool $fingerprinted ): array {
		$issues = [];
		$cc     = $headers['cache_control'];

		// Check no-store on static assets.
		if ( $cc['no_store'] ) {
			$issues[] = $this->create_issue(
				'no_store_static',
				'no-store on static asset is wasteful',
				'Static assets should be cached. no-store prevents all caching.',
				self::LEVEL_ERROR
			);
		}

		// Check no-cache on fingerprinted assets.
		if ( $fingerprinted && $cc['no_cache'] ) {
			$issues[] = $this->create_issue(
				'no_cache_fingerprinted',
				'no-cache on fingerprinted asset causes unnecessary revalidation',
				'Fingerprinted assets have unique URLs and can be cached immutably.',
				self::LEVEL_WARNING
			);
		}

		// Check for missing immutable on fingerprinted assets.
		if ( $fingerprinted && ! $cc['immutable'] ) {
			$issues[] = $this->create_issue(
				'missing_immutable',
				'Missing immutable directive on fingerprinted asset',
				'Fingerprinted assets should use immutable to prevent revalidation on reload.',
				self::LEVEL_WARNING
			);
		}

		// Check max-age is reasonable for fingerprinted assets.
		if ( $fingerprinted ) {
			if ( $cc['max_age'] === null ) {
				$issues[] = $this->create_issue(
					'missing_max_age',
					'Missing max-age on fingerprinted static asset',
					'Fingerprinted assets should have max-age=31536000 (1 year).',
					self::LEVEL_ERROR
				);
			} elseif ( $cc['max_age'] < 86400 ) {
				$issues[] = $this->create_issue(
					'short_max_age_fingerprinted',
					'Short max-age on fingerprinted asset',
					sprintf(
						'Fingerprinted assets should have max-age=31536000. Current: %d seconds.',
						$cc['max_age']
					),
					self::LEVEL_WARNING
				);
			}
		} else {
			// Non-fingerprinted static assets.
			if ( $cc['max_age'] !== null && $cc['max_age'] < self::MIN_STATIC_MAX_AGE ) {
				$issues[] = $this->create_issue(
					'short_max_age',
					'Short max-age on unversioned static asset',
					sprintf(
						'Every visit revalidates this file (max-age %d). Fingerprint the filename and cache it for a year with immutable, or allow a longer max-age.',
						$cc['max_age']
					),
					self::LEVEL_INFO
				);
			}

			// Non-fingerprinted should have ETag for revalidation.
			if ( $headers['etag'] === null && $headers['last_modified'] === null ) {
				$issues[] = $this->create_issue(
					'missing_validators',
					'Missing ETag and Last-Modified on non-fingerprinted asset',
					'Without fingerprinting, assets need validators for efficient revalidation.',
					self::LEVEL_INFO
				);
			}
		}

		// Check private on public static assets.
		if ( $cc['private'] && ! $cc['no_store'] ) {
			$issues[] = $this->create_issue(
				'private_static',
				'private directive on static asset',
				'Static assets should be public to allow CDN caching.',
				self::LEVEL_WARNING
			);
		}

		return $issues;
	}

	/**
	 * Check issues specific to HTML documents.
	 *
	 * @param array $headers Parsed headers.
	 *
	 * @return array Issues found.
	 */
	private function check_html_issues( array $headers ): array {
		$issues = [];
		$cc     = $headers['cache_control'];

		// Check for missing stale-while-revalidate.
		if ( $cc['stale_while_revalidate'] === null && ! $cc['no_store'] && ! $cc['private'] ) {
			$issues[] = $this->create_issue(
				'missing_swr',
				'Missing stale-while-revalidate on HTML',
				'stale-while-revalidate improves perceived performance during revalidation.',
				self::LEVEL_INFO
			);
		}

		// Check for missing validators.
		if ( $headers['etag'] === null && $headers['last_modified'] === null ) {
			if ( ! $cc['no_store'] ) {
				$issues[] = $this->create_issue(
					'missing_validators_html',
					'Missing ETag or Last-Modified on HTML',
					'Validators enable cheap 304 revalidation responses.',
					self::LEVEL_WARNING
				);
			}
		}

		// Guide ("BFCache"): avoid no-store on documents.
		if ( $cc['no_store'] ) {
			$issues[] = $this->create_issue(
				'no_store_html',
				'no-store on an HTML document',
				'no-store keeps the page out of the back/forward cache. For personal pages, private, no-cache with an ETag is usually enough; keep no-store for truly sensitive data.',
				self::LEVEL_INFO
			);
		}

		// Check for immutable on HTML (bad practice).
		if ( $cc['immutable'] ) {
			$issues[] = $this->create_issue(
				'immutable_html',
				'immutable directive on HTML document',
				'HTML content changes; immutable locks users into stale versions.',
				self::LEVEL_ERROR
			);
		}

		// Very long max-age without s-maxage might be problematic.
		if ( $cc['max_age'] !== null && $cc['max_age'] > 3600 && $cc['s_maxage'] === null ) {
			$issues[] = $this->create_issue(
				'long_browser_cache_html',
				'Long browser cache for HTML without CDN differentiation',
				sprintf(
					'max-age of %d seconds is long for HTML. Consider using shorter max-age with longer s-maxage.',
					$cc['max_age']
				),
				self::LEVEL_INFO
			);
		}

		return $issues;
	}

	/**
	 * Check issues specific to images.
	 *
	 * @param array $headers Parsed headers.
	 *
	 * @return array Issues found.
	 */
	private function check_image_issues( array $headers ): array {
		$issues = [];
		$cc     = $headers['cache_control'];

		// Check no-store on images.
		if ( $cc['no_store'] ) {
			$issues[] = $this->create_issue(
				'no_store_image',
				'no-store on image is wasteful',
				'Images should be cached for at least one day.',
				self::LEVEL_WARNING
			);
		}

		// Check for very short max-age.
		if ( $cc['max_age'] !== null && $cc['max_age'] < 3600 ) {
			$issues[] = $this->create_issue(
				'short_max_age_image',
				'Short max-age on image',
				sprintf(
					'Images should typically be cached for at least 1 day. Current: %d seconds.',
					$cc['max_age']
				),
				self::LEVEL_INFO
			);
		}

		return $issues;
	}

	/**
	 * Check issues specific to API endpoints.
	 *
	 * @param array $headers Parsed headers.
	 *
	 * @return array Issues found.
	 */
	private function check_api_issues( array $headers ): array {
		$issues = [];
		$cc     = $headers['cache_control'];

		// APIs should generally use s-maxage for CDN caching.
		if ( $cc['max_age'] !== null && $cc['s_maxage'] === null && ! $cc['private'] ) {
			$issues[] = $this->create_issue(
				'missing_s_maxage_api',
				'API using max-age without s-maxage',
				'Consider using s-maxage to differentiate CDN caching from browser caching.',
				self::LEVEL_INFO
			);
		}

		// Check for stale-if-error on APIs.
		if ( $cc['stale_if_error'] === null && ! $cc['no_store'] && ! $cc['private'] ) {
			$issues[] = $this->create_issue(
				'missing_stale_if_error',
				'Missing stale-if-error on API',
				'stale-if-error provides resilience during origin outages.',
				self::LEVEL_INFO
			);
		}

		return $issues;
	}

	/**
	 * Check issues specific to font files.
	 *
	 * @param array $headers     Parsed headers.
	 * @param bool  $is_external Whether the font is served from another host than the page.
	 *
	 * @return array Issues found.
	 */
	private function check_font_issues( array $headers, bool $is_external ): array {
		$issues = [];

		// Browsers fetch fonts in CORS mode, so a font from another host needs Access-Control-Allow-Origin.
		// Same-host fonts don't (HTTP/Fetch spec; not covered by the guide).
		if ( $is_external && ! $headers['cors']['has_cors'] ) {
			$issues[] = $this->create_issue(
				'missing_cors_font',
				'Missing CORS header on cross-origin font',
				'This font is served from another host; without Access-Control-Allow-Origin the browser will refuse to use it.',
				self::LEVEL_WARNING,
				'spec'
			);
		}

		return $issues;
	}

	/**
	 * Check CDN-specific issues.
	 *
	 * @param array  $headers       Parsed headers.
	 * @param string $resource_type Resource type.
	 *
	 * @return array Issues found.
	 */
	private function check_cdn_issues( array $headers, string $resource_type ): array {
		$issues = [];
		$cc     = $headers['cache_control'];

		// Behind CDN but no s-maxage for public resources.
		if ( ! $cc['private'] && ! $cc['no_store'] && $cc['s_maxage'] === null ) {
			if ( $resource_type === ResourceType::HTML || $resource_type === ResourceType::API ) {
				$issues[] = $this->create_issue(
					'missing_s_maxage_cdn',
					'Behind CDN but missing s-maxage',
					'Use s-maxage to set different cache duration for CDN vs browser.',
					self::LEVEL_INFO
				);
			}
		}

		// One MISS is normal (cold edge). Guide ("Observability helpers"): "a steady stream of MISS or
		// DYNAMIC" means the CDN isn't following your headers. The checker re-requests a static asset
		// once when the first status isn't a hit and stores it in cdn.cache_status_retry.
		$retry_status = strtoupper( (string) ( $headers['cdn']['cache_status_retry'] ?? '' ) );
		if ( ResourceType::is_static( $resource_type ) && self::is_uncached_status( $retry_status ) ) {
			$issues[] = $this->create_issue(
				'cdn_not_caching',
				sprintf( 'CDN reports %s twice in a row for a static asset', $retry_status ),
				'The CDN is not storing this file. Check its cache rules, cookies on the request, or the response headers.',
				self::LEVEL_WARNING
			);
		}

		return $issues;
	}

	/**
	 * Create an issue array.
	 *
	 * @param string $code        Issue code for identification.
	 * @param string $title       Short issue title.
	 * @param string $description Detailed description.
	 * @param string $level       Severity level.
	 * @param string $source      'guide' (Jono Alderson's HTTP caching guide) or 'spec' (HTTP/Fetch spec, beyond the guide).
	 *
	 * @return array Issue data.
	 */
	private function create_issue( string $code, string $title, string $description, string $level, string $source = 'guide' ): array {
		return [
			'code'        => $code,
			'title'       => $title,
			'description' => $description,
			'level'       => $level,
			'source'      => $source,
		];
	}

	/**
	 * Whether a CDN cache status means the response was not served from the CDN cache.
	 *
	 * @param string $status Upper-cased status (cf-cache-status, x-cache, ...).
	 *
	 * @return bool
	 */
	public static function is_uncached_status( string $status ): bool {
		if ( $status === '' ) {
			return false;
		}
		return (bool) preg_match( '/\b(MISS|BYPASS|DYNAMIC|PASS)\b/', $status );
	}
}
