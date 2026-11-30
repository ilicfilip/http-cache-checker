/**
 * Rule engine for analyzing cache headers against best practices.
 */

import { ResourceType } from './resource-type.js';

const LEVEL_ERROR = 'error';
const LEVEL_WARNING = 'warning';
const LEVEL_INFO = 'info';

const MIN_STATIC_MAX_AGE = 3600; // 1 hour.

// Cookies CDNs set at their edge, outside the origin's control (Cloudflare). Same list as RuleEngine::CDN_EDGE_COOKIES.
export const CDN_EDGE_COOKIES = ['__cf_bm', '_cfuvid', '__cflb', 'cf_clearance', '__cfruid', '__cfwaitingroom'];

/**
 * Whether a CDN cache status means the response was not served from the CDN cache.
 */
export function isUncachedStatus(status) {
	return status !== '' && /\b(MISS|BYPASS|DYNAMIC|PASS)\b/.test(status);
}

export class RuleEngine {
	/**
	 * Analyze headers for a resource and return issues.
	 */
	analyze(headers, resourceType, url, fingerprinted = false, context = {}) {
		let issues = [];

		// Common issues.
		issues.push(...this.checkCommonIssues(headers));

		// Static asset issues.
		if (ResourceType.isStatic(resourceType)) {
			issues.push(...this.checkStaticAssetIssues(headers, resourceType, fingerprinted));
		}

		// HTML issues.
		if (resourceType === ResourceType.HTML) {
			issues.push(...this.checkHtmlIssues(headers));
		}

		// Image issues.
		if (resourceType === ResourceType.IMAGE) {
			issues.push(...this.checkImageIssues(headers));
		}

		// API issues.
		if (resourceType === ResourceType.API) {
			issues.push(...this.checkApiIssues(headers));
		}

		// Font issues.
		if (resourceType === ResourceType.FONT) {
			issues.push(...this.checkFontIssues(headers, Boolean(context.is_external)));
		}

		// CDN issues.
		if (headers.cdn && headers.cdn.detected) {
			issues.push(...this.checkCdnIssues(headers, resourceType));
		}

		return issues;
	}

	/**
	 * Check for common cache header issues.
	 */
	checkCommonIssues(headers) {
		const issues = [];
		const cc = headers.cache_control;

		// No Cache-Control at all: caches fall back to heuristics (guide: "Freshness lifetime",
		// "Clock skew and heuristic surprises": "Explicit freshness directives are always safer").
		if (cc.raw === '') {
			if (headers.expires === null) {
				issues.push(
					this.createIssue(
						'missing_cache_control',
						'No Cache-Control or Expires header',
						'Browsers and CDNs will guess how long to cache this (heuristic freshness). Set an explicit Cache-Control.',
						LEVEL_WARNING
					)
				);
			} else {
				issues.push(
					this.createIssue(
						'expires_only',
						'Only the legacy Expires header sets freshness',
						'Expires is the older way to set freshness and is ignored when Cache-Control max-age is present. Prefer Cache-Control.',
						LEVEL_INFO
					)
				);
			}
		}

		// private forbids shared caches, so s-maxage (shared caches only) can never apply.
		if (cc.private && cc.s_maxage !== null) {
			issues.push(
				this.createIssue(
					'private_with_s_maxage',
					'private together with s-maxage',
					'private means only the browser may store this; s-maxage applies only to shared caches (CDNs), so it has no effect. Drop one: public + s-maxage to cache at the CDN, or private alone for personal responses.',
					LEVEL_WARNING
				)
			);
		}

		// Set-Cookie on a response shared caches may store (HTTP spec; not covered by the guide).
		// Cookies a CDN adds at its own edge (Cloudflare bot management, load balancing) aren't the origin's doing.
		const sharedCacheable = (cc.public || cc.s_maxage !== null) && !cc.private && !cc.no_store;
		const originCookies = (headers.set_cookie_names || []).filter((n) => !CDN_EDGE_COOKIES.includes(n));
		if (headers.set_cookie && originCookies.length && sharedCacheable) {
			issues.push(
				this.createIssue(
					'set_cookie_cacheable',
					'Set-Cookie on a response CDNs may cache',
					'A shared cache could store this response with its cookie and hand it to other visitors, or bypass caching altogether. Drop the cookie on cacheable responses or mark them private.',
					LEVEL_WARNING,
					'spec'
				)
			);
		}

		// Guide ("The Date header"): "Every response should carry a Date header".
		if (!headers.date) {
			issues.push(
				this.createIssue(
					'missing_date',
					'Missing Date header',
					'Caches use Date to calculate age and freshness; every response should carry one.',
					LEVEL_INFO
				)
			);
		}

		// Conflicting directives.
		if (cc.no_store && cc.max_age !== null && cc.max_age > 0) {
			issues.push(
				this.createIssue(
					'conflicting_directives',
					'no-store conflicts with max-age',
					'Cache-Control contains both no-store and max-age, which is contradictory.',
					LEVEL_ERROR
				)
			);
		}

		if (cc.public && cc.private) {
			issues.push(
				this.createIssue(
					'conflicting_directives',
					'public and private directives conflict',
					'Cache-Control cannot be both public and private.',
					LEVEL_ERROR
				)
			);
		}

		// Vary: * makes resource uncacheable.
		if (headers.vary && headers.vary.has_wildcard) {
			issues.push(
				this.createIssue(
					'vary_wildcard',
					'Vary: * makes resource effectively uncacheable',
					'Using Vary: * means each request is treated as unique, defeating caching.',
					LEVEL_ERROR
				)
			);
		}

		// Vary: User-Agent causes cache fragmentation.
		if (headers.vary && headers.vary.has_user_agent) {
			issues.push(
				this.createIssue(
					'vary_user_agent',
					'Vary: User-Agent causes severe cache fragmentation',
					'User-Agent has thousands of variants. Consider normalizing at CDN level instead.',
					LEVEL_WARNING
				)
			);
		}

		// Vary: Cookie can cause fragmentation.
		if (headers.vary && headers.vary.has_cookie) {
			issues.push(
				this.createIssue(
					'vary_cookie',
					'Vary: Cookie may cause cache fragmentation',
					'Cookie values vary per user. Consider bypassing cache for authenticated users instead.',
					LEVEL_WARNING
				)
			);
		}

		return issues;
	}

	/**
	 * Check issues specific to static assets.
	 */
	checkStaticAssetIssues(headers, resourceType, fingerprinted) {
		const issues = [];
		const cc = headers.cache_control;

		// no-store on static assets.
		if (cc.no_store) {
			issues.push(
				this.createIssue(
					'no_store_static',
					'no-store on static asset is wasteful',
					'Static assets should be cached. no-store prevents all caching.',
					LEVEL_ERROR
				)
			);
		}

		// no-cache on fingerprinted assets.
		if (fingerprinted && cc.no_cache) {
			issues.push(
				this.createIssue(
					'no_cache_fingerprinted',
					'no-cache on fingerprinted asset causes unnecessary revalidation',
					'Fingerprinted assets have unique URLs and can be cached immutably.',
					LEVEL_WARNING
				)
			);
		}

		// Missing immutable on fingerprinted assets.
		if (fingerprinted && !cc.immutable) {
			issues.push(
				this.createIssue(
					'missing_immutable',
					'Missing immutable directive on fingerprinted asset',
					'Fingerprinted assets should use immutable to prevent revalidation on reload.',
					LEVEL_WARNING
				)
			);
		}

		// Check max-age for fingerprinted assets.
		if (fingerprinted) {
			if (cc.max_age === null) {
				issues.push(
					this.createIssue(
						'missing_max_age',
						'Missing max-age on fingerprinted static asset',
						'Fingerprinted assets should have max-age=31536000 (1 year).',
						LEVEL_ERROR
					)
				);
			} else if (cc.max_age < 86400) {
				issues.push(
					this.createIssue(
						'short_max_age_fingerprinted',
						'Short max-age on fingerprinted asset',
						`Fingerprinted assets should have max-age=31536000. Current: ${cc.max_age} seconds.`,
						LEVEL_WARNING
					)
				);
			}
		} else {
			// Non-fingerprinted static assets.
			if (cc.max_age !== null && cc.max_age < MIN_STATIC_MAX_AGE) {
				issues.push(
					this.createIssue(
						'short_max_age',
						'Short max-age on unversioned static asset',
						`Every visit revalidates this file (max-age ${cc.max_age}). Fingerprint the filename and cache it for a year with immutable, or allow a longer max-age.`,
						LEVEL_INFO
					)
				);
			}

			// Non-fingerprinted should have ETag for revalidation.
			if (headers.etag === null && headers.last_modified === null) {
				issues.push(
					this.createIssue(
						'missing_validators',
						'Missing ETag and Last-Modified on non-fingerprinted asset',
						'Without fingerprinting, assets need validators for efficient revalidation.',
						LEVEL_INFO
					)
				);
			}
		}

		// private on public static assets.
		if (cc.private && !cc.no_store) {
			issues.push(
				this.createIssue(
					'private_static',
					'private directive on static asset',
					'Static assets should be public to allow CDN caching.',
					LEVEL_WARNING
				)
			);
		}

		return issues;
	}

	/**
	 * Check issues specific to HTML documents.
	 */
	checkHtmlIssues(headers) {
		const issues = [];
		const cc = headers.cache_control;

		// Missing stale-while-revalidate.
		if (cc.stale_while_revalidate === null && !cc.no_store && !cc.private) {
			issues.push(
				this.createIssue(
					'missing_swr',
					'Missing stale-while-revalidate on HTML',
					'stale-while-revalidate improves perceived performance during revalidation.',
					LEVEL_INFO
				)
			);
		}

		// Missing validators.
		if (headers.etag === null && headers.last_modified === null) {
			if (!cc.no_store) {
				issues.push(
					this.createIssue(
						'missing_validators_html',
						'Missing ETag or Last-Modified on HTML',
						'Validators enable cheap 304 revalidation responses.',
						LEVEL_WARNING
					)
				);
			}
		}

		// Guide ("BFCache"): avoid no-store on documents.
		if (cc.no_store) {
			issues.push(
				this.createIssue(
					'no_store_html',
					'no-store on an HTML document',
					'no-store keeps the page out of the back/forward cache. For personal pages, private, no-cache with an ETag is usually enough; keep no-store for truly sensitive data.',
					LEVEL_INFO
				)
			);
		}

		// immutable on HTML (bad practice).
		if (cc.immutable) {
			issues.push(
				this.createIssue(
					'immutable_html',
					'immutable directive on HTML document',
					'HTML content changes; immutable locks users into stale versions.',
					LEVEL_ERROR
				)
			);
		}

		// Very long max-age without s-maxage.
		if (cc.max_age !== null && cc.max_age > 3600 && cc.s_maxage === null) {
			issues.push(
				this.createIssue(
					'long_browser_cache_html',
					'Long browser cache for HTML without CDN differentiation',
					`max-age of ${cc.max_age} seconds is long for HTML. Consider using shorter max-age with longer s-maxage.`,
					LEVEL_INFO
				)
			);
		}

		return issues;
	}

	/**
	 * Check issues specific to images.
	 */
	checkImageIssues(headers) {
		const issues = [];
		const cc = headers.cache_control;

		// no-store on images.
		if (cc.no_store) {
			issues.push(
				this.createIssue(
					'no_store_image',
					'no-store on image is wasteful',
					'Images should be cached for at least one day.',
					LEVEL_WARNING
				)
			);
		}

		// Short max-age on images.
		if (cc.max_age !== null && cc.max_age < 3600) {
			issues.push(
				this.createIssue(
					'short_max_age_image',
					'Short max-age on image',
					`Images should typically be cached for at least 1 day. Current: ${cc.max_age} seconds.`,
					LEVEL_INFO
				)
			);
		}

		return issues;
	}

	/**
	 * Check issues specific to API endpoints.
	 */
	checkApiIssues(headers) {
		const issues = [];
		const cc = headers.cache_control;

		// APIs should generally use s-maxage for CDN caching.
		if (cc.max_age !== null && cc.s_maxage === null && !cc.private) {
			issues.push(
				this.createIssue(
					'missing_s_maxage_api',
					'API using max-age without s-maxage',
					'Consider using s-maxage to differentiate CDN caching from browser caching.',
					LEVEL_INFO
				)
			);
		}

		// stale-if-error on APIs.
		if (cc.stale_if_error === null && !cc.no_store && !cc.private) {
			issues.push(
				this.createIssue(
					'missing_stale_if_error',
					'Missing stale-if-error on API',
					'stale-if-error provides resilience during origin outages.',
					LEVEL_INFO
				)
			);
		}

		return issues;
	}

	/**
	 * Check issues specific to font files.
	 */
	checkFontIssues(headers, isExternal) {
		const issues = [];

		// Browsers fetch fonts in CORS mode, so a font from another host needs Access-Control-Allow-Origin.
		// Same-host fonts don't (HTTP/Fetch spec; not covered by the guide).
		if (isExternal && (!headers.cors || !headers.cors.has_cors)) {
			issues.push(
				this.createIssue(
					'missing_cors_font',
					'Missing CORS header on cross-origin font',
					'This font is served from another host; without Access-Control-Allow-Origin the browser will refuse to use it.',
					LEVEL_WARNING,
					'spec'
				)
			);
		}

		return issues;
	}

	/**
	 * Check CDN-specific issues.
	 */
	checkCdnIssues(headers, resourceType) {
		const issues = [];
		const cc = headers.cache_control;

		// Behind CDN but no s-maxage for public resources.
		if (!cc.private && !cc.no_store && cc.s_maxage === null) {
			if (resourceType === ResourceType.HTML || resourceType === ResourceType.API) {
				issues.push(
					this.createIssue(
						'missing_s_maxage_cdn',
						'Behind CDN but missing s-maxage',
						'Use s-maxage to set different cache duration for CDN vs browser.',
						LEVEL_INFO
					)
				);
			}
		}

		// One MISS is normal (cold edge). Guide ("Observability helpers"): "a steady stream of MISS or
		// DYNAMIC" means the CDN isn't following your headers. The checker re-requests a static asset
		// once when the first status isn't a hit and stores it in cdn.cache_status_retry.
		const retryStatus = String(headers.cdn.cache_status_retry || '').toUpperCase();
		if (ResourceType.isStatic(resourceType) && isUncachedStatus(retryStatus)) {
			issues.push(
				this.createIssue(
					'cdn_not_caching',
					`CDN reports ${retryStatus} twice in a row for a static asset`,
					'The CDN is not storing this file. Check its cache rules, cookies on the request, or the response headers.',
					LEVEL_WARNING
				)
			);
		}

		return issues;
	}

	/**
	 * Create an issue object.
	 */
	createIssue(code, title, description, level, source = 'guide') {
		return {
			code: code,
			title: title,
			description: description,
			level: level,
			source: source, // 'guide' (Jono Alderson's HTTP caching guide) or 'spec' (beyond the guide)
		};
	}
}
