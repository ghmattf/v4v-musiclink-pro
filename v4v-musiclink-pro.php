<?php
/**
 * Plugin Name: V4V Music Link Resolver Pro
 * Description: PRO EDITION - isolated copy of V4V Music Link Resolver with entirely separate settings/options/cache/database storage from the standard edition, safe to run alongside it on the same site without conflicts. Uses the [musiclink_pro] shortcode (not [musiclink]). Provides guid-based cross-platform music links (Stablekraft, PodTunes.app, v4vmusic.com, Fountain) based on ?album={guid}&track={guid} in the page URL. With no guid supplied, shows a Music Index search box instead.
 * Version: 1.20.46
 * Author: Matt Finlay
 *
 * USAGE:
 * 1. Install and activate this plugin. No API credentials needed for
 *    Stablekraft, PodTunes.app, or Music Index (title/artwork lookups).
 *
 *    Fountain.fm direct links are OPTIONAL and need one extra bit of
 *    config, since Fountain has no public/stable API - only an internal,
 *    undocumented endpoint their own web app uses:
 *      a) Open https://fountain.fm in a browser, dev tools open,
 *         Network tab, Fetch/XHR filter on.
 *      b) Search for anything in Fountain's own search box.
 *      c) Find the POST request to "fountain.fm/search", open its Headers, copy
 *         the "next-action" header value (a long hex string).
 *      d) Paste it into Settings > V4V MusicLink in wp-admin.
 *    This value is a build fingerprint that changes whenever Fountain
 *    redeploys - if it goes stale, the plugin now tries to self-heal
 *    automatically (see below) before falling back to a plain link, so
 *    manual re-capture is a fallback rather than a requirement. Nothing
 *    breaks if this is left unset from the start either - Fountain just
 *    always falls back to a Fountain search for the release until a value
 *    (manual or auto-detected) is available.
 * 2. Create a WordPress Page with the slug "musiclink" (Pages > Add New).
 *    Set the page content to just the shortcode: [musiclink_pro]
 * 3. Link to it as:
 *    https://phafe.com/musiclink                       (shows a search box)
 *    https://phafe.com/musiclink?album={album-guid}
 *    https://phafe.com/musiclink?album={album-guid}&track={track-guid}
 *
 *    Or hardcode a specific release inline in a post/page instead:
 *    [musiclink_pro album="{album-guid}"]
 *    [musiclink_pro album="{album-guid}" track="{track-guid}"]
 *    [musiclink_pro album="{album-guid}" header="false"]
 *
 * NOTES ON EACH TARGET APP (see project reference doc for full details):
 * - Stablekraft: fully formulaic guid-based URL, no lookup required.
 * - PodTunes.app: fully formulaic guid-based URL, no lookup required.
 * - v4vmusic.com: fully formulaic guid-based URL (/lookup/{album}, or
 *   /lookup/{album}/{track} when a track guid is present), no lookup
 *   required - so the button renders even if Music Index titles were
 *   only partially resolved.
 * - Fountain: no reliable public guid-based or search-page link exists
 *   (both confirmed to 404 by direct testing). Their only resolution
 *   mechanism is the unofficial Server Action endpoint described above.
 *   If a resolution attempt fails (most often because the configured
 *   "next-action" has gone stale after a Fountain redeploy), the plugin
 *   automatically tries to self-heal: it crawls fountain.fm's own script
 *   files looking for a fresh next-action value (best-effort heuristic,
 *   throttled to once per 15 minutes), retries once with it, and - if
 *   that succeeds - saves it so future requests use it directly without
 *   repeating the crawl. Falls back to a Fountain search for the release
 *   (or fountain.fm/discover if no title is known) if all of that fails too.
 *
 * SOCIAL PREVIEWS: when the musiclink page (or any page containing the
 * [musiclink_pro] shortcode) is shared on social media, this plugin can add
 * Open Graph / Twitter Card meta tags so the shared link shows a rich
 * preview - the release's own art and "Track from Album" / artist as
 * title/description when a valid guid is in the URL, or the site's logo
 * (or favicon) and this page's own WordPress title otherwise.
 *
 * This is controlled by a setting under Settings > V4V MusicLink:
 *   - Off: no preview tags added or changed by this plugin at all.
 *   - On (this plugin only) [default]: adds its own tags via wp_head.
 *     If an SEO plugin also adds tags site-wide, this one page may get
 *     two competing sets of tags.
 *   - Entire Site: rewrites whatever tags your theme/SEO plugin already
 *     produces, on the musiclink page only, instead of adding new ones -
 *     avoids duplicate tags and leaves every other page's previews
 *     (e.g. from an SEO plugin's own site-wide social feature) untouched.
 *
 * PER-APP CONTROLS: also under Settings > V4V MusicLink, each of the four
 * apps (Stablekraft, PodTunes.app, v4vmusic.com, Fountain) can be
 * individually disabled (hides its button entirely) and/or given a custom
 * icon URL overriding the default live favicon.
 * The same table's "Order" column (arrow buttons) sets the order in
 * which those buttons are listed on the front end.
 *
 * HEADER CONTROLS: whether the release header (title, artist, artwork)
 * appears above the buttons defaults to the "Release header" Show/Hide
 * drop-down under Settings > V4V MusicLink Pro (default: Show). The optional
 * header="true" / header="false" shortcode attribute overrides that
 * setting per placement - useful when one page wants the bare button
 * list while the site default is the opposite. Unrecognized header
 * values fall back to the admin setting.
 *
 * VIEW LOGGING: two kinds of row go into the dedicated table
 * `{wp_prefix}v4v_musiclink_pro_log` - created automatically on first load
 * after this version is installed, and altered in place on upgrade (the
 * `app` column arrived with app-launch logging; schema version 1 -> 2):
 *
 *   - OPENS: a visitor picking a result on the search page - the click
 *     that generates the shareable URL. One row per pick, sent as a
 *     beacon from the search results; the render that follows (and every
 *     later view of that URL, shared-link opens included) logs nothing.
 *   - LAUNCHES: a click on an app button that actually navigates. One row
 *     carrying the same date/artist/album/track plus the `app` slug,
 *     from every placement (a click is a deliberate action), and only
 *     when the click goes through - cancelling Fountain's modal dialog
 *     logs nothing.
 *
 * Page renders are never logged, from any source (URL query string or
 * hardcoded shortcode attribute): a render can be triggered by refreshes,
 * feeds, previews and crawlers alike, so it says little about deliberate
 * usage while letting any request grow the table without bound.
 *
 * Both beacon endpoints are rate limited per client IP (30 requests per
 * minute per endpoint by default, configurable under Settings): over-limit
 * beacons are answered 429 and write nothing, and the check runs before
 * any Music Index lookup, so a flood is never relayed upstream. Budgets
 * are keyed on REMOTE_ADDR only - see is_rate_limited() for the window
 * semantics.
 *
 * The table is pruned back to a configured maximum (100,000 rows by
 * default, configurable under Settings) - checked at most once per hour
 * after a row is written, so retention stays bounded without paying a
 * size query on every insert.
 *
 * The columns hold titles resolved from Music Index; the album/track
 * guids that drove a row are never stored, and nothing is written
 * anywhere else (no error log, no debug file). Rows are logged
 * unconditionally, not deduplicated per visitor/session. Read them and
 * run the reports - "Total by Artist/Album/Track" counts opens,
 * "Total by Music App" counts launches - from the View Log and Reports
 * tabs under Settings > V4V MusicLink Pro, which can also clear the
 * table.
 *
 * NOT FOUND HANDLING: if a guid is validly formatted but Music Index has no
 * matching release, the page falls back to the search view (same as no
 * guid at all) with an "Album/Song not found" message, rather than showing
 * broken/empty app buttons.
 *
 * CACHING: everything a page view needs for one release lives on a single
 * cache-table row keyed on album/track guid - the Music Index metadata
 * (titles, artist, artwork) and the resolved Fountain.fm link. Stale
 * metadata keeps serving while a background refresh runs after the page
 * has been sent (plain PHP on the shutdown hook - no cron, no queue),
 * so a Music Index outage can't blank an already-seen release. When
 * that refresh is triggered is admin-configurable (Settings >
 * V4V MusicLink Pro, "Music Index refresh", default 12 hours), and only
 * front-end page renders may trigger it - never the search box, the log
 * beacons, or the og: preview. Fountain.fm links are permanent: they
 * never go stale and are never auto-refreshed (blank a link on the
 * Cache tab to force a re-search). Failure throttles (not-found /
 * outage) stay in short-lived transients.
 *
 * RESOLVE BUDGET: while a share page (or its og:/document-title tags)
 * resolves visitor-supplied ?album=/?track= guids, each actual upstream
 * attempt - one Music Index GET, one Fountain POST - spends a per-IP
 * budget of 60/minute, so churning distinct guids cannot force unbounded
 * outbound requests. Cached serves and remembered misses are free; the
 * search relay, the log beacons and the background refresh are already
 * bounded and never spend it. Over budget the page falls back exactly
 * like an unresolvable guid (search view / Fountain search URL), and
 * nothing is remembered against the guid - see is_rate_limited().
 *
 * Icons are pulled live from each app's own favicon via a favicon service
 * (no logo assets are stored or reproduced by this plugin).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

class V4V_Music_Link_Resolver_Pro {

	const MI_ROOT        = 'https://api.musicindex.org';
	const MI_API_BASE    = 'https://api.musicindex.org/v1';
	// Default hours between background refreshes of cached Music Index
	// metadata, before the admin "Music Index refresh" setting (clamped
	// 1..720 by mi_refresh_interval()). Stale rows keep serving; this only
	// decides when a background pull is queued.
	const MI_REFRESH_DEFAULT_HOURS = 12;
	const FAIL_CACHE_TTL  = HOUR_IN_SECONDS;
	// Negative cache for failures that do NOT prove the guid is missing
	// (timeout, DNS error, 5xx, redirect, undecodable body). Long enough to
	// stop hammering a struggling API, short enough that an outage stops
	// masquerading as "Album/Song not found" almost immediately - see
	// negative_cache_ttl().
	const SOFT_FAIL_CACHE_TTL = 30;
	// Namespaces the negative (miss) transients for Music Index lookups,
	// so a changed miss-policy shape never lets an old remembered failure
	// be served. Positives live in the cache table now, not transients.
	const CACHE_SCHEMA_VERSION = 4;

	/**
	 * Cache table schema generation. Bump when the CREATE TABLE changes so
	 * existing installs run dbDelta() again (see maybe_create_cache_table()).
	 *
	 * 1 = one row per release holding Music Index metadata (titles, artist,
	 *     art, mi_updated_at) plus the Fountain link (fountain_url,
	 *     fountain_updated_at), keyed on lookup_hash. Supersedes the old
	 *     stored-links table (whose migration code has been removed - no
	 *     installation left could need it).
	 * 2 = adds the release description (description TEXT), shown behind the
	 *     "Show details" toggle on the card. Rows written under 1 have no
	 *     value for it, so the bump also arms a one-time backfill - see
	 *     DESC_BACKFILL_OPTION.
	 */
	const CACHE_TABLE_VERSION = 2;

	/**
	 * The instant the cache table schema last changed (site-local 'Y-m-d
	 * H:i:s'), recorded by maybe_create_cache_table() on every version
	 * bump - for now, when the description column was added. Rows stamped
	 * before it were written under the older schema and therefore carry no
	 * description, so row_mi_is_fresh() treats "empty description and
	 * stamped before this instant" as stale once - one background pull
	 * backfills it and re-stamps mi_updated_at past the instant, after
	 * which the row is fresh again even when the release genuinely has no
	 * description (no retry loop, no extra upstream traffic). Missing
	 * entirely (fresh install, or a test stub) means no backfill to do.
	 */
	const DESC_BACKFILL_OPTION = 'v4v_musiclink_pro_desc_backfill_before';

	/**
	 * The link column each app stores its resolved URL in, keyed by app
	 * slug. Rows are shared across apps (one per release), so another app
	 * joining later means: its own column in CREATE TABLE plus a version
	 * bump, one entry in this map, and one field in
	 * the tab - not another row.
	 */
	const LINK_COLUMNS = array( 'fountain' => 'fountain_url' );

	/**
	 * The columns the Cache tab's edit controls may write, keyed by the
	 * edit form's link_field value. LINK_COLUMNS stays fountain-only -
	 * it also drives the Clear scope dropdown and app_display_label() -
	 * while the artwork control joins here so it can rewrite or blank
	 * image_url. Validation differs per field: a link must be an https
	 * URL on its own app's domain, artwork only has to be http(s).
	 */
	const CACHE_EDIT_COLUMNS = array(
		'fountain' => 'fountain_url',
		'art'      => 'image_url',
	);

	/**
	 * The HTML the "Show details" panel may print for a release's
	 * description (security review 2026-12-06, O31).
	 *
	 * wp_kses_post() would have been the lazy choice, but kses runs every
	 * entry in $allowedposttags through _wp_add_global_attributes(), which
	 * adds class, id, style, data-*, aria-*, role, hidden and title to
	 * every allowed element - and the panel renders ABOVE the app list, so
	 * an injected <span class="v4v-musiclink-pro-fountain"> or
	 * <div id="v4v-musiclink-pro-fountain-modal"> would have won this
	 * plugin's own first-match JS lookups. Descriptions are plain RSS text
	 * in practice, so prose tags with NO global attributes are enough; the
	 * inline JS scopes its selectors to the app list as the second layer.
	 */
	const DETAILS_ALLOWED_HTML = array(
		'p'          => array(),
		'br'         => array(),
		'b'          => array(),
		'strong'     => array(),
		'i'          => array(),
		'em'         => array(),
		'u'          => array(),
		's'          => array(),
		'small'      => array(),
		'sub'        => array(),
		'sup'        => array(),
		'ul'         => array(),
		'ol'         => array(),
		'li'         => array(),
		'blockquote' => array(),
		'cite'       => array(),
		'a'          => array( 'href' => true ),
	);

	// Search pagination. Music Index caps `limit` at 100 and pages the rest
	// behind opaque cursors, so a batch is at most SEARCH_BATCH_LIMIT rows and
	// deeper results are reached by chaining. SEARCH_MAX_BATCHES bounds how
	// many upstream calls a single AJAX request may trigger.
	const SEARCH_PER_PAGE        = 8;
	const SEARCH_BATCH_LIMIT     = 100;
	const SEARCH_MAX_BATCHES     = 3;
	const SEARCH_CACHE_SCHEMA    = 2;
	const SEARCH_CACHE_TTL       = HOUR_IN_SECONDS;

	// Namespaces the Fountain OFFICIAL-API transients in both directions
	// (guid -> id in fountain_api_resolve(), id -> guids in
	// fountain_reverse()), so a change to either response shape or miss
	// policy can invalidate remembered answers by bumping this one
	// constant (O28 resolution, O29 paste-a-link reversal).
	const FOUNTAIN_API_SCHEMA = 1;

	// Per-IP budget, attempts per minute, for the visitor-driven resolve
	// path (security review O25): Music Index GETs and Fountain POSTs
	// issued while rendering a ?album=/?track= share page or its
	// og:/document-title tags. 60/min is generous next to the search
	// relay's own 30/min cap - the plugin's own discovery route is
	// already the slower of the two - while bounding a client that
	// churns distinct guids, which previously cost one blocking
	// upstream call each with no limit at all. Cached serves,
	// remembered misses, the background refresh, the beacons and the
	// search relay never spend it (see $resolve_budgeted).
	const RESOLVE_RATE_MAX = 60;

	/**
	 * O32 (2026-12-06 security review): every budget is keyed on
	 * REMOTE_ADDR, which is the right call for a spoof-proof client
	 * identity but has no answer for a distributed one - N addresses
	 * multiply the upstream Music Index/Fountain traffic and the log
	 * writes by N. So each bucket ALSO keeps one site-wide counter, and
	 * the site-wide ceiling is this factor times the per-IP cap: 10x the
	 * busiest single client, high enough that a normal site never sees
	 * it and low enough to bound a spread-out flood. Counted only over
	 * requests the per-IP check already allowed, and - like the per-IP
	 * counter - a rejected request never advances it, so hammering never
	 * extends the block.
	 */
	const GLOBAL_RATE_FACTOR = 10;

	/**
	 * Per-IP budget for drawing composed preview cards (O30 phase 2) - each
	 * is a cover download plus GD work, so a visitor churning distinct
	 * releases cannot make the server draw without limit. Cached cards cost
	 * nothing and spend none of it.
	 */
	const CARD_RATE_MAX = 12;

	/**
	 * Short share links (O30): /{page}/k3x9q2/. Codes are 6 characters from
	 * this alphabet (lowercase letters and digits without the look-alikes
	 * 0 o 1 l i), minted on a deliberate act that CREATES the release URL -
	 * a Share click, or a search pick, which now lands on the short link
	 * instead of the long guid one - never on a plain page view, and kept in
	 * their own table so Clear-cache never breaks a link that has already
	 * been shared.
	 */
	const LINK_ALPHABET       = 'abcdefghjkmnpqrstuvwxyz23456789';
	const LINKS_TABLE_VERSION = 1;
	const MINT_RATE_MAX       = 20;

	/**
	 * HTTP status of the most recent mi_api_get() call (0 = transport
	 * failure or an undecodable body). Lets mi_get_feed()/mi_get_track()
	 * distinguish a definitive 404 from an unreliable failure when they
	 * decide how long to remember a miss - see negative_cache_ttl().
	 */
	private $last_mi_status = 0;

	/**
	 * HTTP status of the most recent fountain_try_resolve() call (0 =
	 * transport failure, redirect, or a 200 body we couldn't read as a
	 * hits payload). Lets fountain_negative_cache_ttl() separate a
	 * definitive Fountain answer from an unreliable failure - the same
	 * policy negative_cache_ttl() applies to the Music Index API.
	 */
	private $last_fountain_status = 0;

	/**
	 * Whether the last extract_fountain_hit() actually parsed a hits
	 * array (an empty one included = a trustworthy "Fountain has no
	 * results for this"). When false after a 200, the body was not the
	 * shape we understand, so the miss is unconfirmed.
	 */
	private $last_fountain_hits_parsed = false;

	/**
	 * The search relay's rate-limit verdict for THIS request (null = not
	 * asked yet). The direct-link branch (O29) may need the budget twice
	 * - once for a Fountain reversal, once for the Music Index title
	 * fetch - so the first upstream-dependent branch spends the single
	 * unit and remembers the answer; a pure-parse shape with cached
	 * titles never asks at all, and an over-budget verdict keeps holding
	 * for the rest of the request.
	 */
	private $search_rate_verdict = null;

	/**
	 * Whether a stale cache row may queue a background Music Index
	 * refresh in this request. Default-deny: only render() turns it on,
	 * so the search box, the log beacons and the og: preview can never
	 * trigger a refresh (they may still fill an absent row).
	 */
	private $mi_refresh_allowed = false;

	/**
	 * Whether upstream resolve attempts in this request spend the
	 * per-IP 'resolve' budget (RESOLVE_RATE_MAX per minute). Opt-in like
	 * $mi_refresh_allowed: render() and compute_preview_fields() turn it
	 * on - the two paths driven by visitor-supplied ?album=/?track=
	 * query args (security review O25). The log beacons and the search
	 * relay are already bounded by their own budgets, and
	 * run_queued_mi_refresh() clears this on entry so a background pull
	 * queued from the same request always runs.
	 */
	private $resolve_budgeted = false;

	/**
	 * Rows queued for a background Music Index pull this request, as
	 * hash => array( 'kind' => 'feed'|'track', 'album' => ..., 'track' => ... ).
	 * Drained by run_queued_mi_refresh() on the shutdown hook.
	 */
	private $mi_refresh_pending = array();

	/**
	 * Memoized cache-row reads for this request: lookup_hash => row object
	 * (or false when no row exists), so one render makes at most one query
	 * per album/track pair no matter how often the row is consulted.
	 */
	private $row_memo = array();

	/**
	 * Set by maybe_resolve_short_link() while serving /{page}/{code}/ for a
	 * known code: array( 'album', 'track', 'code', 'url' ). get_guid_arg()
	 * answers from it, so the whole render, the social tags and the canonical
	 * treat the short link exactly like ?album=&track= on the same page.
	 */
	private $active_link = null;

	/** True while serving /{page}/{code}/ for a code that does not exist. */
	private $link_not_found = false;

	/** Per-request memo of code => row (or false). */
	private $link_memo = array();

	public function __construct() {
		add_shortcode( 'musiclink_pro', array( $this, 'render' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_v4v_musiclink_pro_search', array( $this, 'ajax_search' ) );
		add_action( 'wp_ajax_nopriv_v4v_musiclink_pro_search', array( $this, 'ajax_search' ) );
		add_action( 'wp_ajax_v4v_musiclink_pro_log_open', array( $this, 'ajax_log_open' ) );
		add_action( 'wp_ajax_nopriv_v4v_musiclink_pro_log_open', array( $this, 'ajax_log_open' ) );
		add_action( 'wp_ajax_v4v_musiclink_pro_log_app', array( $this, 'ajax_log_app' ) );
		add_action( 'wp_ajax_nopriv_v4v_musiclink_pro_log_app', array( $this, 'ajax_log_app' ) );
		add_action( 'wp_ajax_v4v_musiclink_pro_mint_link', array( $this, 'ajax_mint_link' ) );
		add_action( 'wp_ajax_nopriv_v4v_musiclink_pro_mint_link', array( $this, 'ajax_mint_link' ) );
		add_action( 'parse_request', array( $this, 'maybe_resolve_short_link' ) );
		add_filter( 'redirect_canonical', array( $this, 'keep_short_link_url' ) );
		add_filter( 'wp_robots', array( $this, 'robots_for_unknown_link' ) );
		add_action( 'admin_menu', array( $this, 'register_settings_page' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_post_v4v_musiclink_pro_clear_log', array( $this, 'handle_clear_log' ) );
		add_action( 'admin_post_v4v_musiclink_pro_update_cache_row', array( $this, 'handle_update_cache_row' ) );
		add_action( 'admin_post_v4v_musiclink_pro_delete_cache_row', array( $this, 'handle_delete_cache_row' ) );
		add_action( 'admin_post_v4v_musiclink_pro_clear_cache', array( $this, 'handle_clear_cache' ) );
		// Background Music Index refreshes, after the page has gone out
		// (priority 10 lets wp_ob_end_flush_all at priority 1 flush first).
		add_action( 'shutdown', array( $this, 'run_queued_mi_refresh' ) );

		$mode = $this->get_social_preview_mode();
		if ( 'off' === $mode ) {
			// Nothing added - musiclink page uses whatever the theme/SEO
			// plugin normally produces, completely untouched.
		} elseif ( 'plugin_only' === $mode ) {
			add_action( 'wp_head', array( $this, 'output_social_preview_meta' ) );
			add_filter( 'get_canonical_url', array( $this, 'fix_canonical_url' ), 10, 2 );
			add_action( 'template_redirect', array( $this, 'maybe_buffer_output_for_canonical_fix' ) );
			add_filter( 'pre_get_document_title', array( $this, 'override_document_title' ), PHP_INT_MAX );
		} elseif ( 'entire_site' === $mode ) {
			add_filter( 'get_canonical_url', array( $this, 'fix_canonical_url' ), 10, 2 );
			add_action( 'template_redirect', array( $this, 'maybe_buffer_output_for_site_wide_fix' ) );
			add_filter( 'pre_get_document_title', array( $this, 'override_document_title' ), PHP_INT_MAX );
		}

		$this->maybe_create_log_table();
		$this->maybe_create_cache_table();
		$this->maybe_create_links_table();
	}

	/**
	 * Overrides the actual <title> tag (not just og:title/twitter:title) to
	 * match the resolved release, since some link-preview clients read the
	 * plain document title instead of Open Graph tags - confirmed via a
	 * real-world screenshot showing a client displaying the page's default
	 * WordPress title ("Page Name - Site Name") instead of the release
	 * title, even though og:title was already correct. Only overrides when
	 * a guid is present and actually resolves - the bare search page keeps
	 * WordPress's normal title untouched.
	 */
	public function override_document_title( $title ) {
		global $post;
		if ( ! $post instanceof WP_Post || ! has_shortcode( $post->post_content, 'musiclink_pro' ) ) {
			return $title;
		}
		$album = $this->get_guid_arg( 'album' );
		if ( ! $album ) {
			return $title; // Bare search page - leave WordPress's normal title alone.
		}
		$fields = $this->compute_preview_fields( $post );

		// esc_html(): core's _wp_render_title_tag() echoes the
		// pre_get_document_title value verbatim, and this title comes from
		// the external Music Index API - a "</title>" in a release title
		// would otherwise close the element early and inject markup into
		// the page (stored XSS via a catalog entry).
		return $fields['title'] ? esc_html( $fields['title'] ) : $title;
	}

	/**
	 * Creates the view-log table if it doesn't exist yet. Checked on every
	 * load (via a cheap option flag, not a real DB query in the common
	 * case) rather than relying solely on register_activation_hook, since
	 * updates to this plugin are typically deployed by overwriting the
	 * file in place without a deactivate/reactivate cycle - which means a
	 * normal activation hook would never fire for this change.
	 */
	private function maybe_create_log_table() {
		// '1' = rows are views only; '2' adds the app column (+ index) that
		// launch rows need, so an install last written before app-launch
		// logging runs dbDelta once more and is altered in place.
		if ( '2' === get_option( 'v4v_musiclink_pro_log_table_version' ) ) {
			return;
		}
		self::create_log_table();
		update_option( 'v4v_musiclink_pro_log_table_version', '2' );
	}

	public static function create_log_table() {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'v4v_musiclink_pro_log';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			logged_at DATETIME NOT NULL,
			artist VARCHAR(255) NOT NULL DEFAULT '',
			album VARCHAR(255) NOT NULL DEFAULT '',
			track VARCHAR(255) NOT NULL DEFAULT '',
			app VARCHAR(64) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY app (app)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Logs one row: date, artist, album, track (blank when the pick or
	 * launch carried no track) plus the music app that was launched -
	 * blank for a search-result open, one of app_registry()'s slugs for a
	 * button launch. Only titles resolved from Music Index are stored; the
	 * album/track guids that drove the row never are. Called only from the
	 * two beacon handlers (ajax_log_open, ajax_log_app) - page renders
	 * never log, from any source - and logged on every qualifying row,
	 * not deduplicated per visitor/session. The admin logging switch
	 * (logging_enabled(), default on) is checked here as the write-path
	 * choke point, and earlier still in both beacon handlers so a
	 * disabled switch spends no rate-limit budget and no upstream
	 * resolution. After the insert, at most once per hour, the table is
	 * pruned back to log_max_rows() newest rows so retention stays bounded.
	 *
	 * @param string $artist      Resolved artist title.
	 * @param string $album_title Resolved album title.
	 * @param string $track_title Resolved track title, or ''.
	 * @param string $app         Launched app slug, or '' for an open.
	 */
	private function log_view( $artist, $album_title, $track_title, $app = '' ) {
		if ( ! $this->logging_enabled() ) {
			return;
		}

		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'v4v_musiclink_pro_log',
			array(
				'logged_at' => current_time( 'mysql' ),
				'artist'    => $artist,
				'album'     => $album_title,
				'track'     => $track_title,
				'app'       => $app,
			),
			array( '%s', '%s', '%s', '%s', '%s' )
		);

		// Retention backstop. The size check walks the primary key past
		// the cap, so it is throttled to at most one attempt per hour:
		// the table may overshoot the cap between checks, but never for
		// long under sustained traffic, and the common case (a handful of
		// rows a day) pays nothing.
		if ( ! get_transient( 'v4v_log_prune' ) ) {
			$this->prune_log();
			set_transient( 'v4v_log_prune', 1, HOUR_IN_SECONDS );
		}
	}

	/**
	 * Keeps the log at its configured maximum by deleting every row at or
	 * below the id of the first row that falls outside the newest
	 * log_max_rows() entries (id is AUTO_INCREMENT, so id order is
	 * insertion order). When the table is at or under the cap the OFFSET
	 * lookup returns nothing and no DELETE is issued. Runs at most hourly,
	 * from log_view() - see the throttle there.
	 */
	private function prune_log() {
		global $wpdb;
		$table = $wpdb->prefix . 'v4v_musiclink_pro_log';
		$cutoff = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table} ORDER BY id DESC LIMIT 1 OFFSET %d",
				$this->log_max_rows()
			)
		);

		if ( ! $cutoff ) {
			return; // At or under the cap - nothing to prune.
		}

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id <= %d", $cutoff ) );
	}

	/**
	 * Per-endpoint log-write budget for is_rate_limited(): requests per
	 * minute one client IP may have accepted for the given bucket
	 * ('log_app' or 'log_open'), read from the matching admin setting and
	 * re-clamped here so a value written outside the settings UI can't
	 * disable logging (0/blank -> default 30) or exceed 600/min.
	 *
	 * @param string $bucket Rate-limiter bucket; doubles as the option-name suffix.
	 * @return int Allowed requests per minute.
	 */
	private function log_rate_max( $bucket ) {
		return $this->sanitize_log_rate( get_option( 'v4v_musiclink_pro_' . $bucket . '_rate', 30 ) );
	}

	/**
	 * Configured row cap for the log: the newest this many rows are kept
	 * (see prune_log()). Same defensive re-clamping as log_rate_max(),
	 * with 0/blank -> default 100,000 and a 1,000..1,000,000 range.
	 *
	 * @return int Maximum rows kept.
	 */
	private function log_max_rows() {
		return $this->sanitize_log_max_rows( get_option( 'v4v_musiclink_pro_log_max_rows', 100000 ) );
	}

	/**
	 * Whether interaction logging is on. Admin switch stored as '1'/'0'
	 * (settings checkbox, default on): the stored value is only ever '0'
	 * when the admin has explicitly opted out, so an absent option - every
	 * site that never opened the settings - keeps logging exactly as
	 * before. Read in both beacon handlers before any budget or upstream
	 * work, and again in log_view() as the write-path choke point.
	 *
	 * @return bool True when the log beacons may record events.
	 */
	private function logging_enabled() {
		return (bool) get_option( 'v4v_musiclink_pro_log_enabled', 1 );
	}

	/**
	 * Whether the AJAX request in front of us was made by a page on THIS
	 * site (O32, 2026-12-06 security review).
	 *
	 * Every public endpoint's nonce only proves the request came from a
	 * page holding the shortcode - for a logged-out visitor that nonce is
	 * shared by all visitors, so it is page provenance, not identity, and
	 * cross-site script running in someone else's browser could otherwise
	 * post beacons (or searches) straight into this site. Browsers do
	 * send a cross-origin marker on those requests: `Origin` on the
	 * CORS-mode POST a sendBeacon issues (and on any cross-site request),
	 * with `Referer` as the fallback when a referrer policy stripped it.
	 *
	 * Only a POSITIVE mismatch is rejected: a request carrying neither
	 * header cannot be judged (a strict referrer policy can remove both),
	 * and rejecting it would be indistinguishable from punishing curl -
	 * which can forge the headers anyway. So this stops browser-driven
	 * cross-site abuse; scripted same-origin forgery is bounded instead
	 * by the per-IP and site-wide budgets in is_rate_limited(), and the
	 * residual is recorded in OUTSTANDING.md (O32).
	 *
	 * @return bool False when the request is provably from another origin.
	 */
	private function request_is_same_origin() {
		$origin = isset( $_SERVER['HTTP_ORIGIN'] ) ? trim( (string) wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ) : '';
		if ( '' === $origin ) {
			$origin = isset( $_SERVER['HTTP_REFERER'] ) ? trim( (string) wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
		}
		if ( '' === $origin ) {
			return true;
		}

		$host = strtolower( (string) wp_parse_url( $origin, PHP_URL_HOST ) );
		$home = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

		return '' !== $host && $host === $home;
	}

	/**
	 * AJAX beacon fired when a visitor picks a result on the search page -
	 * the click that generates the shareable URL. This is the only thing
	 * that logs an "open": the render it navigates to (and any later view
	 * of that URL, shared links included) deliberately logs nothing. The
	 * page sends only the guids; the titles are resolved server-side
	 * before anything is written, so the client never decides what lands
	 * in the log, and the guids have to resolve to a real release or
	 * nothing is recorded.
	 */
	public function ajax_log_open() {
		// Same nonce action as the launch beacon - one "log write" token
		// family, so already-cached pages keep verifying after upgrade.
		check_ajax_referer( 'v4v_musiclink_pro_log_app', 'nonce' );

		// Cross-site POST? Refuse before spending budget, a Music Index
		// lookup or a row (O32).
		if ( ! $this->request_is_same_origin() ) {
			wp_send_json_error( null, 403 );
		}

		// Admin logging switch off: acknowledge and do nothing - no
		// rate-limit budget spent, no Music Index lookup, no row. The
		// client is fire-and-forget sendBeacon, and a deliberately
		// disabled feature is not a failure, so this answers success.
		if ( ! $this->logging_enabled() ) {
			wp_send_json_success();
		}

		// Bound the write path before it spends any upstream work - see
		// is_rate_limited() for the window semantics.
		if ( $this->is_rate_limited( 'log_open', $this->log_rate_max( 'log_open' ), MINUTE_IN_SECONDS ) ) {
			wp_send_json_error( null, 429 );
		}

		$album = $this->guard_guid( isset( $_POST['album'] ) ? sanitize_text_field( wp_unslash( $_POST['album'] ) ) : '' );
		$track = $this->guard_guid( isset( $_POST['track'] ) ? sanitize_text_field( wp_unslash( $_POST['track'] ) ) : '' );

		if ( ! $album ) {
			wp_send_json_error( null, 400 );
		}

		$has_track = ! empty( $track );
		$release   = $this->resolve_release_meta( $album, $track, $has_track );

		if ( ! $release['album_title'] && ! $release['track_title'] ) {
			wp_send_json_error( null, 404 );
		}

		$this->log_view( $release['artist'], $release['album_title'], $release['track_title'] );
		wp_send_json_success();
	}

	/**
	 * AJAX beacon fired the instant an app button actually launches. The
	 * page sends the release's guids (read off the DOM, so it works with
	 * or without a query string) and the app slug; the titles are resolved
	 * server-side before anything is written, so the client never decides
	 * what lands in the log. The slug has to be one of the registry's, and
	 * the guids have to resolve to a real release, otherwise nothing is
	 * recorded.
	 */
	public function ajax_log_app() {
		check_ajax_referer( 'v4v_musiclink_pro_log_app', 'nonce' );

		// Cross-site POST? Refuse before spending budget, a Music Index
		// lookup or a row (O32).
		if ( ! $this->request_is_same_origin() ) {
			wp_send_json_error( null, 403 );
		}

		// Admin logging switch off: acknowledge and do nothing - no
		// rate-limit budget spent, no Music Index lookup, no row. The
		// client is fire-and-forget sendBeacon, and a deliberately
		// disabled feature is not a failure, so this answers success.
		if ( ! $this->logging_enabled() ) {
			wp_send_json_success();
		}

		// Bound the write path before it spends any upstream work - see
		// is_rate_limited() for the window semantics. Own budget, so
		// launch floods can't starve search-result opens or vice versa.
		if ( $this->is_rate_limited( 'log_app', $this->log_rate_max( 'log_app' ), MINUTE_IN_SECONDS ) ) {
			wp_send_json_error( null, 429 );
		}

		$album    = $this->guard_guid( isset( $_POST['album'] ) ? sanitize_text_field( wp_unslash( $_POST['album'] ) ) : '' );
		$track    = $this->guard_guid( isset( $_POST['track'] ) ? sanitize_text_field( wp_unslash( $_POST['track'] ) ) : '' );
		$app      = isset( $_POST['app'] ) ? sanitize_key( wp_unslash( $_POST['app'] ) ) : '';
		$registry = $this->app_registry();

		if ( ! $album || ! isset( $registry[ $app ] ) ) {
			wp_send_json_error( null, 400 );
		}

		$has_track = ! empty( $track );
		$release   = $this->resolve_release_meta( $album, $track, $has_track );

		if ( ! $release['album_title'] && ! $release['track_title'] ) {
			wp_send_json_error( null, 404 );
		}

		$this->log_view( $release['artist'], $release['album_title'], $release['track_title'], $app );
		wp_send_json_success( array( 'app' => $app ) );
	}

	/**
	 * SiteSEO (and some other SEO plugins) generate their own canonical
	 * tag independently of WordPress core's get_canonical_url filter above,
	 * so that filter alone isn't enough to fix it for every plugin. This is
	 * a plugin-agnostic fallback: buffer the whole page's output and
	 * directly correct the canonical tag's href in the final rendered HTML,
	 * regardless of which plugin (if any) produced it.
	 */
	public function maybe_buffer_output_for_canonical_fix() {
		global $post;
		if ( $post instanceof WP_Post && has_shortcode( $post->post_content, 'musiclink_pro' ) && $this->has_release_request() ) {
			ob_start( array( $this, 'rewrite_canonical_in_html' ) );
		}
	}

	/**
	 * Length-only guard for guids at intake (#3): anything over 256 bytes
	 * is dropped and behaves exactly like an absent guid, before it can
	 * reach an API lookup, an outbound app URL, the canonical/og tags or
	 * the log. Deliberately NO charset whitelist - Music Index ids are
	 * free-form (e.g. track_01-they're-right!) - so only size is bounded.
	 */
	private function guard_guid( $guid ) {
		return strlen( $guid ) <= 256 ? $guid : '';
	}

	/**
	 * The single read path for guid query args: unslash, sanitise, guard.
	 */
	private function get_guid_arg( $key ) {
		// A known short link (/{page}/{code}/) stands in for the query args.
		if ( null !== $this->active_link ) {
			return ( 'album' === $key || 'track' === $key ) ? $this->active_link[ $key ] : '';
		}

		$raw = isset( $_GET[ $key ] ) ? wp_unslash( $_GET[ $key ] ) : '';
		return $this->guard_guid( sanitize_text_field( $raw ) );
	}

	/**
	 * True when this request names a release: a known short link or the
	 * legacy ?album= arg.
	 */
	private function has_release_request() {
		return null !== $this->active_link || ! empty( $_GET['album'] );
	}

	/**
	 * Serves /{page}/{code}/ (O30). Runs on parse_request, after WordPress has
	 * matched the path (to a page that does not exist, so it would 404) and
	 * before it queries, so no rewrite rule or flush is needed and it works
	 * under any page slug.
	 *
	 * Only a path whose last segment is shaped like a code AND whose parent
	 * is a published page holding [musiclink_pro] is touched, and a real
	 * child page with that slug always wins. A known code makes the request
	 * the parent page with the code's guids; an unknown one makes it the
	 * parent page too - HTTP 200, the search UI and a "not found" notice,
	 * noindex - instead of a 404.
	 */
	public function maybe_resolve_short_link( $wp ) {
		if ( is_admin() || ! is_object( $wp ) || empty( $wp->request ) ) {
			return;
		}

		$request = trim( (string) $wp->request, '/' );
		if ( false === strpos( $request, '/' ) ) {
			return;
		}
		$parts = explode( '/', $request );
		$code  = array_pop( $parts );
		if ( 1 !== preg_match( '/^[' . self::LINK_ALPHABET . ']{6}$/', $code ) ) {
			return;
		}

		$parent = get_page_by_path( implode( '/', $parts ) );
		if ( ! $parent || 'publish' !== $parent->post_status || ! has_shortcode( $parent->post_content, 'musiclink_pro' ) ) {
			return;
		}
		if ( get_page_by_path( $request ) ) {
			return;
		}

		$wp->query_vars = array( 'page_id' => (int) $parent->ID );

		$row = $this->link_get_by_code( $code );
		if ( ! $row ) {
			$this->link_not_found = true;
			return;
		}

		$this->active_link = array(
			'album' => $row->album_guid,
			'track' => $row->track_guid,
			'code'  => $code,
			'url'   => trailingslashit( get_permalink( $parent ) ) . $code . '/',
		);
		$this->link_count_hit( $code );
	}

	/**
	 * WordPress would "correct" /{page}/{code}/ to the bare page URL (the
	 * query was rewritten to that page), losing the code - leave it alone.
	 */
	public function keep_short_link_url( $redirect_url ) {
		return ( null !== $this->active_link || $this->link_not_found ) ? false : $redirect_url;
	}

	/** An unknown code's page is a "not found" notice, not content to index. */
	public function robots_for_unknown_link( $robots ) {
		if ( $this->link_not_found ) {
			$robots['noindex'] = true;
			$robots['follow']  = true;
			unset( $robots['index'], $robots['max-image-preview'] );
		}
		return $robots;
	}

	/**
	 * This page's canonical URL: the request path plus the sanitised
	 * album/track args, and nothing else.
	 *
	 * The query string IS this page's content, but echoing the raw
	 * REQUEST_URI (add_query_arg( null, null )) into the get_canonical_url
	 * filter or the buffer rewrite hands consumers every other -
	 * attacker-supplied - query arg, and not all of them escape on output.
	 * Rebuilding also drops junk args, so every producer of this page's URL
	 * - the get_canonical_url filter, the buffer rewrite, og:url in both
	 * social-preview modes, and the Share button - agrees on one URL.
	 *
	 * Returned UNESCAPED: consumers escape once at their own output (core's
	 * rel_canonical() applies esc_url, this plugin's output sites apply
	 * esc_url). Pre-escaping here made the escaping count depend on which
	 * consumer received the value - the get_canonical_url filter result
	 * used to be esc_url'd a second time downstream.
	 */
	private function musiclink_canonical_url() {
		// A short link is its own canonical: og:url, the canonical tag and
		// the Share button all agree on /{page}/{code}/.
		if ( null !== $this->active_link ) {
			return $this->active_link['url'];
		}

		$album = $this->get_guid_arg( 'album' );
		$track = $this->get_guid_arg( 'track' );

		$args = array();
		if ( $album ) {
			$args['album'] = $album;
		}
		if ( $track ) {
			$args['track'] = $track;
		}

		$path = explode( '?', add_query_arg( null, null ), 2 )[0];

		return home_url( add_query_arg( $args, $path ) );
	}

	public function rewrite_canonical_in_html( $html ) {
		$correct_url = $this->musiclink_canonical_url();

		// Callback rather than a replacement string: the URL is built from
		// the request's query string, and "$" / "\" in a replacement are
		// expanded as backreferences - "?x=$2" would splice the captured
		// tag tail into the middle of the href and corrupt the markup.
		return preg_replace_callback(
			'/(<link[^>]+rel=["\']canonical["\'][^>]+href=["\'])[^"\']*(["\'][^>]*>)/i',
			function ( $matches ) use ( $correct_url ) {
				return $matches[1] . esc_url( $correct_url ) . $matches[2];
			},
			$html,
			1
		);
	}

	/**
	 * "Entire Site" mode: buffers this page's full output so the existing
	 * og:/twitter: tags (from an SEO plugin or theme) can be corrected in
	 * place, rather than adding a second competing set. Every other page
	 * on the site is completely untouched - only pages containing the
	 * [musiclink_pro] shortcode are buffered at all.
	 */
	public function maybe_buffer_output_for_site_wide_fix() {
		global $post;
		if ( $post instanceof WP_Post && has_shortcode( $post->post_content, 'musiclink_pro' ) ) {
			ob_start( array( $this, 'rewrite_all_meta_in_html' ) );
		}
	}

	public function rewrite_all_meta_in_html( $html ) {
		global $post;
		$fields      = $this->compute_preview_fields( $post );
		$current_url = $this->musiclink_canonical_url();

		$html = $this->rewrite_canonical_in_html( $html );

		// Also rewrite the actual <title> tag, not just og:title - some
		// link-preview clients read the plain document title instead of
		// Open Graph tags (confirmed via a real screenshot). Only touches
		// it when a guid is present and resolved; the bare search page
		// keeps its normal WordPress title.
		$album = $this->get_guid_arg( 'album' );
		if ( $album && $fields['title'] ) {
			// Callback so a "$0" / "$1" in a release title is never expanded
			// as a backreference (that would re-insert the raw old <title>
			// element into the replacement, nesting/corrupting the head).
			$replacement = '<title>' . esc_html( $fields['title'] ) . '</title>';
			$html        = preg_replace_callback(
				'/<title>.*?<\/title>/s',
				function () use ( $replacement ) {
					return $replacement;
				},
				$html,
				1
			);
		}

		$html = $this->set_or_insert_meta( $html, 'property', 'og:title', $fields['title'] );
		$html = $this->set_or_insert_meta( $html, 'property', 'og:description', $fields['description'] );
		$html = $this->set_or_insert_meta( $html, 'property', 'og:type', $fields['type'] );
		$html = $this->set_or_insert_meta( $html, 'property', 'og:url', $current_url, true );
		if ( $fields['site_name'] ) {
			$html = $this->set_or_insert_meta( $html, 'property', 'og:site_name', $fields['site_name'] );
		}
		if ( $fields['image'] ) {
			$html = $this->set_or_insert_meta( $html, 'property', 'og:image', $fields['image'], true );
			$html = $this->set_or_insert_meta( $html, 'name', 'twitter:card', 'summary_large_image' );
			$html = $this->set_or_insert_meta( $html, 'name', 'twitter:image', $fields['image'], true );
			if ( $fields['image_width'] && $fields['image_height'] ) {
				$html = $this->set_or_insert_meta( $html, 'property', 'og:image:width', (string) (int) $fields['image_width'] );
				$html = $this->set_or_insert_meta( $html, 'property', 'og:image:height', (string) (int) $fields['image_height'] );
			}
			$html = $this->set_or_insert_meta( $html, 'property', 'og:image:type', $fields['image_type'] );
			$html = $this->set_or_insert_meta( $html, 'property', 'og:image:alt', $fields['image_alt'] );
			$html = $this->set_or_insert_meta( $html, 'name', 'twitter:image:alt', $fields['image_alt'] );
		} else {
			$html = $this->set_or_insert_meta( $html, 'name', 'twitter:card', 'summary' );
		}
		$html = $this->set_or_insert_meta( $html, 'name', 'twitter:title', $fields['title'] );
		$html = $this->set_or_insert_meta( $html, 'name', 'twitter:description', $fields['description'] );

		return $html;
	}

	/**
	 * Replaces an existing <meta property/name="X" content="..."> tag's
	 * content value in place if that tag already exists in the HTML
	 * (regardless of which plugin produced it), or inserts a new one right
	 * before </head> if it doesn't exist yet. $is_url controls whether the
	 * value is escaped as a URL or as plain attribute text.
	 */
	private function set_or_insert_meta( $html, $attr, $attr_value, $content, $is_url = false ) {
		if ( '' === $content ) {
			return $html;
		}
		$escaped_content = $is_url ? esc_url( $content ) : esc_attr( $content );
		$pattern = '/<meta[^>]+' . preg_quote( $attr, '/' ) . '=["\']' . preg_quote( $attr_value, '/' ) . '["\'][^>]*>/i';

		if ( preg_match( $pattern, $html ) ) {
			$new_tag = '<meta ' . $attr . '="' . esc_attr( $attr_value ) . '" content="' . $escaped_content . '" />';

			// Callback form: a "$0" / "$1" inside the escaped content must
			// not be expanded as a backreference - that would re-insert the
			// raw matched <meta> tag inside the attribute value and break
			// out of the quote.
			return preg_replace_callback(
				$pattern,
				function () use ( $new_tag ) {
					return $new_tag;
				},
				$html,
				1
			);
		}

		$new_tag = '<meta ' . $attr . '="' . esc_attr( $attr_value ) . '" content="' . $escaped_content . '" />' . "\n";
		return str_ireplace( '</head>', $new_tag . '</head>', $html );
	}

	/**
	 * The musiclink page's query string IS its content (?album=&track=),
	 * unlike most pages where a canonical URL should strip query args.
	 * Without this, WordPress/SEO plugins declare every guid'd URL as
	 * canonically the same bare page - which some platforms (confirmed:
	 * Telegram) use as their preview-cache key, making every release show
	 * whichever preview was cached first instead of its own.
	 */
	public function fix_canonical_url( $canonical_url, $post ) {
		if ( $post instanceof WP_Post && has_shortcode( $post->post_content, 'musiclink_pro' ) && $this->has_release_request() ) {
			return $this->musiclink_canonical_url();
		}
		return $canonical_url;
	}

	public function register_settings_page() {
		add_options_page(
			__( 'V4V MusicLink Pro', 'v4v-musiclink-pro' ),
			__( 'V4V MusicLink Pro', 'v4v-musiclink-pro' ),
			'manage_options',
			'v4v-musiclink-pro',
			array( $this, 'render_settings_page' )
		);
	}

	/**
	 * Converts a date-range selection into [start, end] MySQL datetime
	 * strings (or [null, null] for "all time"), computed in WordPress's
	 * configured timezone so "Today" etc. match what the site owner
	 * actually means by "today" rather than the DB server's own timezone.
	 */
	private function get_report_date_bounds( $range, $custom_start, $custom_end ) {
		$tz  = wp_timezone();
		$now = new DateTimeImmutable( 'now', $tz );

		switch ( $range ) {
			case 'today':
				$start = $now->setTime( 0, 0, 0 );
				$end   = $start->modify( '+1 day' );
				break;
			case 'this_month':
				// Calendar month, not a rolling 30 days: the 1st at
				// midnight up to (but not including) the 1st of the next.
				$start = $now->modify( 'first day of this month' )->setTime( 0, 0, 0 );
				$end   = $start->modify( '+1 month' );
				break;
			case 'last_month':
				$start = $now->modify( 'first day of last month' )->setTime( 0, 0, 0 );
				$end   = $start->modify( '+1 month' );
				break;
			case '7days':
				$start = $now->modify( '-6 days' )->setTime( 0, 0, 0 );
				$end   = $now->modify( '+1 day' )->setTime( 0, 0, 0 );
				break;
			case '30days':
				$start = $now->modify( '-29 days' )->setTime( 0, 0, 0 );
				$end   = $now->modify( '+1 day' )->setTime( 0, 0, 0 );
				break;
			case '90days':
				$start = $now->modify( '-89 days' )->setTime( 0, 0, 0 );
				$end   = $now->modify( '+1 day' )->setTime( 0, 0, 0 );
				break;
			case 'custom':
				$start = $custom_start ? DateTimeImmutable::createFromFormat( 'Y-m-d', $custom_start, $tz ) : false;
				$end   = $custom_end ? DateTimeImmutable::createFromFormat( 'Y-m-d', $custom_end, $tz ) : false;
				$start = $start ? $start->setTime( 0, 0, 0 ) : null;
				$end   = $end ? $end->setTime( 0, 0, 0 )->modify( '+1 day' ) : null;
				break;
			case 'all':
			default:
				return array( null, null );
		}

		return array(
			$start ? $start->format( 'Y-m-d H:i:s' ) : null,
			$end ? $end->format( 'Y-m-d H:i:s' ) : null,
		);
	}

	/**
	 * Reports tab: consolidated totals from the log table, grouped by
	 * artist, album, or track, with an artist text filter and a date-range
	 * filter (presets or a custom start/end range). Uses a plain GET form
	 * so results are bookmarkable/shareable and the page works with a
	 * normal reload, no JS required for the core functionality.
	 */
	private function render_reports_tab_content() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'v4v_musiclink_pro_log';

		$report_type   = isset( $_GET['report_type'] ) ? sanitize_text_field( wp_unslash( $_GET['report_type'] ) ) : 'artist';
		$artist_filter = isset( $_GET['filter_artist'] ) ? sanitize_text_field( wp_unslash( $_GET['filter_artist'] ) ) : '';
		$date_range    = isset( $_GET['date_range'] ) ? sanitize_text_field( wp_unslash( $_GET['date_range'] ) ) : '30days';
		$custom_start  = isset( $_GET['date_start'] ) ? sanitize_text_field( wp_unslash( $_GET['date_start'] ) ) : '';
		$custom_end    = isset( $_GET['date_end'] ) ? sanitize_text_field( wp_unslash( $_GET['date_end'] ) ) : '';

		if ( ! in_array( $report_type, array( 'artist', 'album', 'track', 'app' ), true ) ) {
			$report_type = 'artist';
		}
		if ( ! in_array( $date_range, array( 'today', 'this_month', 'last_month', '7days', '30days', '90days', 'all', 'custom' ), true ) ) {
			$date_range = '30days';
		}

		list( $range_start, $range_end ) = $this->get_report_date_bounds( $date_range, $custom_start, $custom_end );
		?>
		<form method="get">
			<input type="hidden" name="page" value="v4v-musiclink-pro" />
			<input type="hidden" name="tab" value="reports" />
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="v4v-report-type"><?php esc_html_e( 'Report', 'v4v-musiclink-pro' ); ?></label></th>
					<td>
						<select name="report_type" id="v4v-report-type">
							<option value="artist" <?php selected( $report_type, 'artist' ); ?>><?php esc_html_e( 'Total by Artist', 'v4v-musiclink-pro' ); ?></option>
							<option value="album" <?php selected( $report_type, 'album' ); ?>><?php esc_html_e( 'Total by Album', 'v4v-musiclink-pro' ); ?></option>
							<option value="track" <?php selected( $report_type, 'track' ); ?>><?php esc_html_e( 'Total by Track', 'v4v-musiclink-pro' ); ?></option>
							<option value="app" <?php selected( $report_type, 'app' ); ?>><?php esc_html_e( 'Total by Music App', 'v4v-musiclink-pro' ); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="v4v-filter-artist"><?php esc_html_e( 'Artist filter', 'v4v-musiclink-pro' ); ?></label></th>
					<td>
						<input
							type="text"
							id="v4v-filter-artist"
							name="filter_artist"
							value="<?php echo esc_attr( $artist_filter ); ?>"
							class="regular-text"
							placeholder="<?php esc_attr_e( 'Leave blank for all artists', 'v4v-musiclink-pro' ); ?>"
						/>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="v4v-report-date-range"><?php esc_html_e( 'Date range', 'v4v-musiclink-pro' ); ?></label></th>
					<td>
						<select name="date_range" id="v4v-report-date-range">
							<option value="today" <?php selected( $date_range, 'today' ); ?>><?php esc_html_e( 'Today', 'v4v-musiclink-pro' ); ?></option>
							<option value="this_month" <?php selected( $date_range, 'this_month' ); ?>><?php esc_html_e( 'This month', 'v4v-musiclink-pro' ); ?></option>
							<option value="last_month" <?php selected( $date_range, 'last_month' ); ?>><?php esc_html_e( 'Last month', 'v4v-musiclink-pro' ); ?></option>
							<option value="7days" <?php selected( $date_range, '7days' ); ?>><?php esc_html_e( 'Last 7 days', 'v4v-musiclink-pro' ); ?></option>
							<option value="30days" <?php selected( $date_range, '30days' ); ?>><?php esc_html_e( 'Last 30 days', 'v4v-musiclink-pro' ); ?></option>
							<option value="90days" <?php selected( $date_range, '90days' ); ?>><?php esc_html_e( 'Last 90 days', 'v4v-musiclink-pro' ); ?></option>
							<option value="all" <?php selected( $date_range, 'all' ); ?>><?php esc_html_e( 'All time', 'v4v-musiclink-pro' ); ?></option>
							<option value="custom" <?php selected( $date_range, 'custom' ); ?>><?php esc_html_e( 'Custom', 'v4v-musiclink-pro' ); ?></option>
						</select>
						<span id="v4v-report-custom-dates" style="margin-left:0.75em; <?php echo 'custom' === $date_range ? '' : 'display:none;'; ?>">
							<label><?php esc_html_e( 'From', 'v4v-musiclink-pro' ); ?>
								<input type="date" name="date_start" value="<?php echo esc_attr( $custom_start ); ?>" />
							</label>
							<label style="margin-left:0.5em;"><?php esc_html_e( 'To', 'v4v-musiclink-pro' ); ?>
								<input type="date" name="date_end" value="<?php echo esc_attr( $custom_end ); ?>" />
							</label>
						</span>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Generate Report', 'v4v-musiclink-pro' ), 'primary', '', false ); ?>
		</form>
		<script>
		(function () {
			var select = document.getElementById( 'v4v-report-date-range' );
			var customSpan = document.getElementById( 'v4v-report-custom-dates' );
			if ( select && customSpan ) {
				select.addEventListener( 'change', function () {
					customSpan.style.display = ( 'custom' === select.value ) ? 'inline' : 'none';
				} );
			}
		})();
		</script>
		<?php

		$where  = array( '1=1' );
		$params = array();

		if ( 'track' === $report_type ) {
			$where[] = "track != ''";
		}
		if ( 'app' === $report_type ) {
			// Launch rows only - a blank app means a search-result open.
			$where[] = "app != ''";
		} else {
			// Keep launch rows out of the three open reports: a launch
			// repeats the artist/album/track of the open behind it, so
			// counting both would double numbers these reports have always
			// presented per release. (Blank-app rows written before opens
			// replaced URL views still count here, as they always did.)
			$where[] = "app = ''";
		}
		if ( $artist_filter ) {
			$where[]  = 'artist LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $artist_filter ) . '%';
		}
		if ( $range_start ) {
			$where[]  = 'logged_at >= %s';
			$params[] = $range_start;
		}
		if ( $range_end ) {
			$where[]  = 'logged_at < %s';
			$params[] = $range_end;
		}
		$where_sql = implode( ' AND ', $where );

		if ( 'artist' === $report_type ) {
			$sql = "SELECT artist AS label, COUNT(*) AS total FROM {$table_name} WHERE {$where_sql} GROUP BY artist ORDER BY total DESC";
		} elseif ( 'album' === $report_type ) {
			$sql = "SELECT album AS label, artist, COUNT(*) AS total FROM {$table_name} WHERE {$where_sql} GROUP BY album, artist ORDER BY total DESC";
		} elseif ( 'app' === $report_type ) {
			$sql = "SELECT app AS label, COUNT(*) AS total FROM {$table_name} WHERE {$where_sql} GROUP BY app ORDER BY total DESC";
		} else {
			$sql = "SELECT track AS label, album, artist, COUNT(*) AS total FROM {$table_name} WHERE {$where_sql} GROUP BY track, album, artist ORDER BY total DESC";
		}

		$prepared = $params ? $wpdb->prepare( $sql, $params ) : $sql;
		$rows     = $wpdb->get_results( $prepared );

		// Label + supporting columns + Total (2, or 3/4 with extras).
		$colspan = 2 + ( 'album' === $report_type ? 1 : 0 ) + ( 'track' === $report_type ? 2 : 0 );
		?>
		<table class="widefat striped" style="margin-top:1.5em;">
			<thead>
				<tr>
					<?php if ( 'artist' === $report_type ) : ?>
						<th><?php esc_html_e( 'Artist', 'v4v-musiclink-pro' ); ?></th>
					<?php elseif ( 'album' === $report_type ) : ?>
						<th><?php esc_html_e( 'Album', 'v4v-musiclink-pro' ); ?></th>
						<th><?php esc_html_e( 'Artist', 'v4v-musiclink-pro' ); ?></th>
					<?php elseif ( 'app' === $report_type ) : ?>
						<th><?php esc_html_e( 'Music App', 'v4v-musiclink-pro' ); ?></th>
					<?php else : ?>
						<th><?php esc_html_e( 'Track', 'v4v-musiclink-pro' ); ?></th>
						<th><?php esc_html_e( 'Album', 'v4v-musiclink-pro' ); ?></th>
						<th><?php esc_html_e( 'Artist', 'v4v-musiclink-pro' ); ?></th>
					<?php endif; ?>
					<th>
						<?php
						if ( 'app' === $report_type ) {
							esc_html_e( 'Total Launches', 'v4v-musiclink-pro' );
						} else {
							esc_html_e( 'Total Views', 'v4v-musiclink-pro' );
						}
						?>
					</th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $rows ) ) : ?>
					<tr><td colspan="<?php echo (int) $colspan; ?>"><?php esc_html_e( 'No matching data.', 'v4v-musiclink-pro' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $rows as $row ) : ?>
						<tr>
							<td><?php echo esc_html( 'app' === $report_type ? $this->app_display_label( $row->label ) : ( $row->label ? $row->label : '—' ) ); ?></td>
							<?php if ( 'track' === $report_type ) : ?>
								<td><?php echo esc_html( $row->album ? $row->album : '—' ); ?></td>
							<?php endif; ?>
							<?php if ( in_array( $report_type, array( 'album', 'track' ), true ) ) : ?>
								<td><?php echo esc_html( $row->artist ? $row->artist : '—' ); ?></td>
							<?php endif; ?>
							<td><?php echo esc_html( $row->total ); ?></td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Renders the log tab's table content only (used inside the tabbed
	 * settings page) - most recent 100 entries, newest first.
	 */
	private function render_log_tab_content() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'v4v_musiclink_pro_log';
		$rows       = $wpdb->get_results( "SELECT logged_at, artist, album, track, app FROM {$table_name} ORDER BY id DESC LIMIT 100" );
		$total      = $wpdb->get_var( "SELECT COUNT(*) FROM {$table_name}" );

		// admin-post.php action for emptying the table, nonce-bound so a
		// crafted link (or an <img> hit) cannot wipe the log.
		$clear_url = wp_nonce_url(
			add_query_arg( array( 'action' => 'v4v_musiclink_pro_clear_log' ), admin_url( 'admin-post.php' ) ),
			'v4v_musiclink_pro_clear_log'
		);

		$just_cleared = isset( $_GET['cleared'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['cleared'] ) );
		?>
		<?php if ( $just_cleared ) : ?>
			<div class="notice notice-success is-dismissible">
				<p><?php esc_html_e( 'View log cleared.', 'v4v-musiclink-pro' ); ?></p>
			</div>
		<?php endif; ?>
		<p>
			<?php
			printf(
				/* translators: %d: total number of log entries (search-result opens and app launches) */
				esc_html__( 'Showing the most recent 100 of %d total log entries.', 'v4v-musiclink-pro' ),
				(int) $total
			);
			?>
		</p>
		<?php if ( (int) $total > 0 ) : ?>
			<p>
				<a
					class="button button-secondary"
					href="<?php echo esc_url( $clear_url ); ?>"
					onclick="return confirm('<?php echo esc_js( __( 'Clear the entire view log? This cannot be undone.', 'v4v-musiclink-pro' ) ); ?>');"
				>
					<?php esc_html_e( 'Clear log', 'v4v-musiclink-pro' ); ?>
				</a>
			</p>
		<?php endif; ?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Date', 'v4v-musiclink-pro' ); ?></th>
					<th><?php esc_html_e( 'Artist', 'v4v-musiclink-pro' ); ?></th>
					<th><?php esc_html_e( 'Album', 'v4v-musiclink-pro' ); ?></th>
					<th><?php esc_html_e( 'Track', 'v4v-musiclink-pro' ); ?></th>
					<th><?php esc_html_e( 'App', 'v4v-musiclink-pro' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $rows ) ) : ?>
					<tr><td colspan="5"><?php esc_html_e( 'No views logged yet.', 'v4v-musiclink-pro' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $rows as $row ) : ?>
						<tr>
							<td><?php echo esc_html( get_date_from_gmt( $row->logged_at, 'Y-m-d H:i:s' ) ); ?></td>
							<td><?php echo esc_html( $row->artist ); ?></td>
							<td><?php echo esc_html( $row->album ); ?></td>
							<td><?php echo esc_html( $row->track ? $row->track : '—' ); ?></td>
							<?php /* Blank app = a search-result open; a slug = the button that launched. */ ?>
							<td><?php echo esc_html( $row->app ? $this->app_display_label( $row->app ) : '—' ); ?></td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * admin-post.php handler behind the "Clear log" button: empties the
	 * whole view table and returns to the tab with a confirmation notice.
	 * Nonce and capability are both checked before anything is written, so
	 * neither a forged link nor a logged-in non-admin can wipe it.
	 */
	public function handle_clear_log() {
		check_admin_referer( 'v4v_musiclink_pro_clear_log' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to clear the view log.', 'v4v-musiclink-pro' ) );
		}

		global $wpdb;
		$table_name = $wpdb->prefix . 'v4v_musiclink_pro_log';

		// DELETE rather than TRUNCATE: needs only the DELETE privilege, so
		// it also works on restricted WordPress database users.
		$wpdb->query( "DELETE FROM {$table_name}" );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => 'v4v-musiclink-pro',
					'tab'     => 'log',
					'cleared' => '1',
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	/* ------------------------------------------------------------------------
	 * Cache table - Music Index metadata and the Fountain link, one row per
	 * release
	 *
	 * The row's identity is the album/track pair via lookup_hash, and it
	 * carries BOTH halves of what a render needs:
	 *
	 * - Music Index half (album_title, track_title, artist, image_url,
	 *   mi_updated_at): goes stale after the admin-set interval
	 *   (mi_refresh_interval(), default 12h) and is refreshed in the
	 *   BACKGROUND while the stale row keeps serving (stale-while-
	 *   revalidate). Rows are never evicted, at any age, at any setting;
	 *   a Music Index outage therefore cannot turn an already-seen
	 *   release into "Album/Song not found".
	 * - Fountain half (fountain_url, fountain_updated_at): permanent.
	 *   A row with a non-empty link is used verbatim - no search, no
	 *   write-back - so a link corrected by hand can never be silently
	 *   reverted; a missing row, or one whose link was blanked, runs the
	 *   normal search and then upserts the result.
	 *
	 * Refreshes are queued only from render() - never from the search box,
	 * the log beacons or the og: preview (all default-deny under
	 * $mi_refresh_allowed) - and run after the response is flushed, on the
	 * shutdown hook: no cron, no queue option. Absent rows may still be
	 * filled synchronously from any context (same API traffic as the old
	 * transient fill), because search and the beacons need titles.
	 * --------------------------------------------------------------------- */

	/**
	 * Creates the cache table if it doesn't exist yet. Checked on every
	 * load behind a cheap option flag rather than relying solely on
	 * register_activation_hook, since updates to this plugin are typically
	 * deployed by overwriting the file in place without a
	 * deactivate/reactivate cycle - which means a normal activation hook
	 * would never fire for this change. Same pattern as the log table.
	 *
	 * The migrations that used to run here first (the v1 stored-links
	 * fixup, then the copy of the old table into this one) have been
	 * removed: only an installation predating 1.20.23 could have needed
	 * them, and because every step was gated on columns/tables actually
	 * being present, a fresh install never ran them either.
	 *
	 * Each step is individually re-runnable, so a run interrupted half-way
	 * resumes on the next load instead of failing.
	 */
	private function maybe_create_cache_table() {
		if ( self::CACHE_TABLE_VERSION === (int) get_option( 'v4v_musiclink_pro_cache_table_version' ) ) {
			return;
		}

		// Recorded BEFORE the schema runs: everything stamped at or after
		// this instant was written with the description column available,
		// so the backfill window (see DESC_BACKFILL_OPTION) never has to
		// look at it twice.
		$backfill_before = current_time( 'mysql' );

		self::create_cache_table();

		update_option( 'v4v_musiclink_pro_cache_table_version', self::CACHE_TABLE_VERSION );
		update_option( self::DESC_BACKFILL_OPTION, $backfill_before );
	}

	private static function create_cache_table() {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'v4v_musiclink_pro_cache';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			lookup_hash CHAR(40) NOT NULL DEFAULT '',
			album_guid VARCHAR(256) NOT NULL DEFAULT '',
			track_guid VARCHAR(256) NOT NULL DEFAULT '',
			album_title VARCHAR(255) NOT NULL DEFAULT '',
			track_title VARCHAR(255) NOT NULL DEFAULT '',
			artist VARCHAR(255) NOT NULL DEFAULT '',
			image_url TEXT NOT NULL,
			description TEXT NOT NULL,
			fountain_url TEXT NOT NULL,
			mi_updated_at DATETIME NULL,
			fountain_updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY lookup_hash (lookup_hash)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	private function maybe_create_links_table() {
		if ( self::LINKS_TABLE_VERSION === (int) get_option( 'v4v_musiclink_pro_links_table_version' ) ) {
			return;
		}

		global $wpdb;
		$table_name      = $this->links_table();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			code CHAR(6) NOT NULL DEFAULT '',
			lookup_hash CHAR(40) NOT NULL DEFAULT '',
			album_guid VARCHAR(256) NOT NULL DEFAULT '',
			track_guid VARCHAR(256) NOT NULL DEFAULT '',
			created_at DATETIME NOT NULL,
			last_hit_at DATETIME NULL,
			hits BIGINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY code (code),
			UNIQUE KEY lookup_hash (lookup_hash)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		update_option( 'v4v_musiclink_pro_links_table_version', self::LINKS_TABLE_VERSION );
	}

	private function links_table() {
		global $wpdb;

		return $wpdb->prefix . 'v4v_musiclink_pro_links';
	}

	/** The row for a short code, or false. Memoized per request. */
	private function link_get_by_code( $code ) {
		global $wpdb;

		if ( array_key_exists( $code, $this->link_memo ) ) {
			return $this->link_memo[ $code ];
		}

		$table = $this->links_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT album_guid, track_guid FROM {$table} WHERE code = %s", $code ) );

		$this->link_memo[ $code ] = $row ? $row : false;
		return $this->link_memo[ $code ];
	}

	private function link_count_hit( $code ) {
		global $wpdb;

		$table = $this->links_table();
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET hits = hits + 1, last_hit_at = %s WHERE code = %s", current_time( 'mysql' ), $code ) );
	}

	/**
	 * The short code for an album/track pair, minting one if the pair has
	 * none. One code per release, forever: the (album, track) hash is
	 * unique, so concurrent first shares converge on a single row.
	 *
	 * @return string The code, or '' when none could be stored.
	 */
	private function link_mint( $album, $track ) {
		global $wpdb;

		$table = $this->links_table();
		$hash  = $this->cache_row_hash( $album, $track );

		$existing = $wpdb->get_var( $wpdb->prepare( "SELECT code FROM {$table} WHERE lookup_hash = %s", $hash ) );
		if ( $existing ) {
			return (string) $existing;
		}

		$alphabet = self::LINK_ALPHABET;
		$max      = strlen( $alphabet ) - 1;

		for ( $attempt = 0; $attempt < 8; $attempt++ ) {
			$code = '';
			for ( $i = 0; $i < 6; $i++ ) {
				$code .= $alphabet[ wp_rand( 0, $max ) ];
			}

			// INSERT IGNORE: a clash on the code (retry with another) or on
			// the hash (someone else minted this release first) inserts
			// nothing instead of erroring.
			$inserted = $wpdb->query( $wpdb->prepare(
				"INSERT IGNORE INTO {$table} (code, lookup_hash, album_guid, track_guid, created_at, hits) VALUES (%s, %s, %s, %s, %s, 0)",
				$code,
				$hash,
				$album,
				$track,
				current_time( 'mysql' )
			) );
			if ( $inserted ) {
				return $code;
			}

			$existing = $wpdb->get_var( $wpdb->prepare( "SELECT code FROM {$table} WHERE lookup_hash = %s", $hash ) );
			if ( $existing ) {
				return (string) $existing;
			}
		}

		return '';
	}

	/**
	 * AJAX behind the Share button AND behind a search pick: returns the
	 * short URL for the release, minting its code on first use (O30
	 * decision: only on a deliberate act that creates the URL - a Share
	 * click or picking a search result - never on a plain page view). The
	 * guids must resolve to a real release - so the table cannot be filled
	 * with junk - and the page must be a published page holding the
	 * shortcode. The client falls back to the long URL on any error.
	 */
	public function ajax_mint_link() {
		check_ajax_referer( 'v4v_musiclink_pro_mint_link', 'nonce' );

		// Cross-site POST? Refuse before spending budget or a DB row (O32).
		if ( ! $this->request_is_same_origin() ) {
			wp_send_json_error( null, 403 );
		}

		if ( $this->is_rate_limited( 'mint', self::MINT_RATE_MAX, MINUTE_IN_SECONDS ) ) {
			wp_send_json_error( null, 429 );
		}

		// Short paths need pretty permalinks (/page/code/); plain ?page_id= sites keep the long URL.
		if ( '' === (string) get_option( 'permalink_structure' ) ) {
			wp_send_json_error( null, 400 );
		}

		$album   = $this->guard_guid( isset( $_POST['album'] ) ? sanitize_text_field( wp_unslash( $_POST['album'] ) ) : '' );
		$track   = $this->guard_guid( isset( $_POST['track'] ) ? sanitize_text_field( wp_unslash( $_POST['track'] ) ) : '' );
		$post_id = isset( $_POST['post'] ) ? absint( wp_unslash( $_POST['post'] ) ) : 0;
		$page    = $post_id ? get_post( $post_id ) : null;

		if ( ! $album || ! $page || 'page' !== $page->post_type || 'publish' !== $page->post_status || ! has_shortcode( $page->post_content, 'musiclink_pro' ) ) {
			wp_send_json_error( null, 400 );
		}

		$has_track = ! empty( $track );
		$release   = $this->resolve_release_meta( $album, $track, $has_track );
		if ( ! $release['album_title'] && ! $release['track_title'] ) {
			wp_send_json_error( null, 404 );
		}

		$code = $this->link_mint( $album, $track );
		if ( '' === $code ) {
			wp_send_json_error( null, 500 );
		}

		wp_send_json_success( array( 'url' => trailingslashit( get_permalink( $page ) ) . $code . '/' ) );
	}

	private function cache_table() {
		global $wpdb;

		return $wpdb->prefix . 'v4v_musiclink_pro_cache';
	}

	/**
	 * The identity of a cache row: sha1( album_guid|track_guid ).
	 *
	 * The guids themselves are deliberately NOT part of any index.
	 * Music Index ids are free-form and guard_guid() allows up to 256
	 * bytes, so a composite unique index over two utf8mb4 columns can
	 * exceed InnoDB's index byte limit on older servers - and a failed
	 * CREATE TABLE would take the whole feature down with it. A fixed
	 * 40-byte hash keeps the unique key (and with it the "one row per
	 * release" rule) cheap and length-independent, while the raw guids
	 * stay in plain columns for display and filtering. Apps are not part
	 * of the identity at all: they share the row.
	 */
	private function cache_row_hash( $album, $track ) {
		return sha1( $album . '|' . $track );
	}

	/**
	 * The cache row for an exact album/track pair, memoized per request
	 * (false when no row exists), so the Music Index lookups and the
	 * Fountain link read make at most one query per pair per render.
	 * Writers drop their row from the memo so a later read in the same
	 * request re-queries instead of serving what was just superseded.
	 */
	private function cache_get_row( $album, $track ) {
		global $wpdb;
		$table = $this->cache_table();
		$hash  = $this->cache_row_hash( $album, $track );

		if ( array_key_exists( $hash, $this->row_memo ) ) {
			return $this->row_memo[ $hash ];
		}

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE lookup_hash = %s LIMIT 1",
				$hash
			)
		);

		$this->row_memo[ $hash ] = $row ? $row : false;

		return $this->row_memo[ $hash ];
	}

	/**
	 * The cached Fountain link for an exact album/track pair, or '' when
	 * there is no row OR the row's link was blanked (an admin blanking
	 * the field is the documented way to force a fresh search).
	 * Returning '' for both cases means the caller only ever needs one
	 * branch: '' -> search.
	 */
	private function get_cached_fountain_url( $album, $track ) {
		$row = $this->cache_get_row( $album, $track );

		return ( $row && is_string( $row->fountain_url ) ) ? $row->fountain_url : '';
	}

	/**
	 * Persists a freshly resolved Fountain link plus the guids/titles it
	 * was resolved for. Only ever called from the path that had no usable
	 * cached link, so a link already in use cannot be overwritten here.
	 *
	 * Link-scoped on purpose: guids/titles only apply on insert, and the
	 * ON DUPLICATE KEY UPDATE touches fountain_url/fountain_updated_at
	 * ONLY - never the Music Index half (mi_updated_at), which this
	 * function does not own. ON DUPLICATE KEY rather than
	 * SELECT-then-INSERT: two concurrent first renders of the same
	 * release would otherwise race into a duplicate-key failure on the
	 * unique lookup_hash.
	 *
	 * fountain_updated_at stores site-local time (current_time('mysql')),
	 * and the admin table prints it raw - converting it again with
	 * get_date_from_gmt() would shift it by the site's GMT offset (the
	 * display half of O3).
	 */
	private function store_fountain_link( $album, $track, $url, $album_title, $track_title, $artist ) {
		global $wpdb;
		$table = $this->cache_table();
		$hash  = $this->cache_row_hash( $album, $track );

		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table}
					(lookup_hash, album_guid, track_guid, album_title, track_title, artist, image_url, fountain_url, fountain_updated_at)
				VALUES (%s, %s, %s, %s, %s, %s, '', %s, %s)
				ON DUPLICATE KEY UPDATE
					fountain_url = VALUES(fountain_url),
					fountain_updated_at = VALUES(fountain_updated_at)",
				$hash,
				$album,
				$track,
				$album_title,
				$track_title,
				$artist,
				$url,
				current_time( 'mysql' )
			)
		);

		unset( $this->row_memo[ $hash ] );
	}

	/**
	 * Whether an admin-supplied stored link is acceptable: always https,
	 * and on the app's own domain when we know it (fountain.fm for
	 * Fountain, including subdomains - matching the trust rule used for
	 * Fountain's script discovery). An app with no registry domain
	 * (unknown slug or a future entry missing its `domain` key) fails
	 * closed: with no known domain there is no host to positively match,
	 * so rejecting outright is the only safe answer (security review
	 * 2026-10-06).
	 */
	private function is_valid_stored_url( $url, $app ) {
		$parts = wp_parse_url( $url );

		if ( empty( $parts['scheme'] ) || 'https' !== strtolower( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}

		$registry = $this->app_registry();
		if ( ! isset( $registry[ $app ]['domain'] ) ) {
			return false;
		}

		$host   = strtolower( $parts['host'] );
		$domain = strtolower( $registry[ $app ]['domain'] );

		return $host === $domain || '.' . $domain === substr( $host, -1 * ( strlen( $domain ) + 1 ) );
	}

	/**
	 * The fields the Cache tab filters on, in display order.
	 *
	 * One list serves both the filter form and the URL that carries those
	 * filters across pagination and handler redirects, so the two cannot
	 * drift apart: the form writes `sl_` + key, the URL reads those same
	 * keys back.
	 */
	private function cache_filters() {
		return array(
			// Display order: the release, then its link, then when it was
			// last written - the table follows the same order. The art
			// URL and the two timestamps are deliberately not filterable.
			'artist'       => __( 'Artist', 'v4v-musiclink-pro' ),
			'album_title'  => __( 'Album title', 'v4v-musiclink-pro' ),
			'track_title'  => __( 'Track title', 'v4v-musiclink-pro' ),
			'album_guid'   => __( 'Album GUID', 'v4v-musiclink-pro' ),
			'track_guid'   => __( 'Track GUID', 'v4v-musiclink-pro' ),
			// One key per app link column (LINK_COLUMNS), labelled for
			// the app that owns one today.
			'fountain_url' => __( 'Fountain.fm link', 'v4v-musiclink-pro' ),
		);
	}

	/**
	 * URL of the Cache tab, carrying any active filters so pagination
	 * keeps the admin's current view.
	 */
	private function cache_admin_url( $extra = array() ) {
		$args = array(
			'page' => 'v4v-musiclink-pro',
			'tab'  => 'cache',
		);

		foreach ( array_keys( $this->cache_filters() ) as $field ) {
			$key = 'sl_' . $field;
			if ( ! isset( $_GET[ $key ] ) ) {
				continue;
			}

			$value = sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
			if ( '' !== $value ) {
				$args[ $key ] = $value;
			}
		}

		return add_query_arg( array_merge( $args, $extra ), admin_url( 'options-general.php' ) );
	}

	/**
	 * Where an admin-post handler lands after writing: back on the tab
	 * they came from, with its filters intact (the referer carries them),
	 * falling back to the plain tab URL when there is no referer to reuse.
	 */
	private function redirect_to_cache_tab( $extra = array() ) {
		$base = wp_get_referer();
		if ( ! $base || false === strpos( $base, 'page=v4v-musiclink-pro' ) ) {
			$base = $this->cache_admin_url();
		}

		wp_safe_redirect( add_query_arg( $extra, $base ) );
		exit;
	}

	/**
	 * Contents of the "Cache" tab: a per-field filter row, the matching
	 * rows (Music Index metadata + Fountain link, with inline link
	 * editing and per-row removal), and a clear control scoped either to
	 * the whole table or to one app. Every write goes through the
	 * admin-post.php handlers below; this view only reads and renders.
	 */
	private function render_cache_tab_content() {
		global $wpdb;

		$table    = $this->cache_table();
		$per_page = 50;

		// Field => column label, in display order. The keys are literals
		// from cache_filters() - never request data - so they are
		// safe to interpolate into SQL.
		$filter_fields = $this->cache_filters();

		$filters = array();
		foreach ( array_keys( $filter_fields ) as $field ) {
			$raw               = isset( $_GET[ 'sl_' . $field ] ) ? wp_unslash( $_GET[ 'sl_' . $field ] ) : '';
			$filters[ $field ] = sanitize_text_field( $raw );
		}

		$where  = array();
		$params = array();
		foreach ( $filters as $field => $value ) {
			if ( '' === $value ) {
				continue;
			}

			// Every filterable field is a literal column name from the map
			// above; only its value ever reaches the query, and that goes
			// through prepare().
			$where[]  = $field . ' LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $value ) . '%';
		}

		$where_sql = $where ? ' WHERE ' . implode( ' AND ', $where ) : '';

		$total = $params
			? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table}{$where_sql}", $params ) )
			: (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );

		$paged = isset( $_GET['sl_paged'] ) ? max( 1, (int) $_GET['sl_paged'] ) : 1;
		$pages = max( 1, (int) ceil( $total / $per_page ) );
		$paged = min( $paged, $pages );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, album_guid, track_guid, album_title, track_title, artist, image_url, fountain_url, mi_updated_at, fountain_updated_at
				FROM {$table}{$where_sql}
				ORDER BY fountain_updated_at DESC, id DESC
				LIMIT %d OFFSET %d",
				array_merge( $params, array( $per_page, ( $paged - 1 ) * $per_page ) )
			)
		);

		// Apps that own a link column - there is no app column to read
		// them from, since rows are shared across apps (one per release).
		$link_apps = array_keys( self::LINK_COLUMNS );

		$plain_tab_url = admin_url( 'options-general.php?page=v4v-musiclink-pro&tab=cache' );
		?>
		<?php if ( isset( $_GET['sl_links_cleared'], $_GET['sl_cleared_app'] ) ) : ?>
			<?php // Per-app clear: the link column was blanked, the rows stay. ?>
			<div class="notice notice-success is-dismissible">
				<p><?php printf(
					esc_html__( '%1$s link cleared on %2$s row(s).', 'v4v-musiclink-pro' ),
					esc_html( $this->app_display_label( sanitize_text_field( wp_unslash( $_GET['sl_cleared_app'] ) ) ) ),
					esc_html( sanitize_text_field( wp_unslash( $_GET['sl_links_cleared'] ) ) )
				); ?></p>
			</div>
		<?php elseif ( isset( $_GET['sl_cleared'] ) ) : ?>
			<?php // Clear all: the rows themselves are gone. ?>
			<div class="notice notice-success is-dismissible">
				<p><?php printf( esc_html__( '%s cache row(s) removed.', 'v4v-musiclink-pro' ), esc_html( sanitize_text_field( wp_unslash( $_GET['sl_cleared'] ) ) ) ); ?></p>
			</div>
		<?php elseif ( isset( $_GET['sl_saved'] ) ) : ?>
			<div class="notice notice-success is-dismissible">
				<p><?php esc_html_e( 'Fountain.fm link updated.', 'v4v-musiclink-pro' ); ?></p>
			</div>
		<?php elseif ( isset( $_GET['sl_art_saved'] ) ) : ?>
			<div class="notice notice-success is-dismissible">
				<p><?php esc_html_e( 'Artwork URL updated.', 'v4v-musiclink-pro' ); ?></p>
			</div>
		<?php elseif ( isset( $_GET['sl_deleted'] ) ) : ?>
			<div class="notice notice-success is-dismissible">
				<p><?php esc_html_e( 'Cache row removed. It will be created again if the release is viewed again.', 'v4v-musiclink-pro' ); ?></p>
			</div>
		<?php elseif ( isset( $_GET['sl_error'] ) ) : ?>
			<div class="notice notice-error is-dismissible">
				<p><?php esc_html_e( 'That link was not saved: it must be an https URL on this app\'s own domain.', 'v4v-musiclink-pro' ); ?></p>
			</div>
		<?php elseif ( isset( $_GET['sl_art_error'] ) ) : ?>
			<div class="notice notice-error is-dismissible">
				<p><?php esc_html_e( 'That artwork URL was not saved: it must be an http(s) URL, or blank to remove the artwork.', 'v4v-musiclink-pro' ); ?></p>
			</div>
		<?php endif; ?>

		<p class="description">
			<?php esc_html_e( 'One row per release: cached Music Index metadata (titles, artist, artwork) plus the resolved Fountain.fm link. Artwork and the Fountain.fm link are edited here per row; titles and artist refresh in the background on the interval set under Settings ("Music Index refresh") while stale rows keep serving.', 'v4v-musiclink-pro' ); ?>
		</p>

		<form method="get" action="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>" style="display:flex; flex-wrap:wrap; gap:8px; align-items:flex-end; margin:1em 0;">
			<input type="hidden" name="page" value="v4v-musiclink-pro" />
			<input type="hidden" name="tab" value="cache" />
			<?php foreach ( $filter_fields as $field => $label ) : ?>
				<label style="flex:1 1 130px; min-width:110px;">
					<span style="display:block;"><?php echo esc_html( $label ); ?></span>
					<input type="text" name="sl_<?php echo esc_attr( $field ); ?>" value="<?php echo esc_attr( $filters[ $field ] ); ?>" style="width:100%;" />
				</label>
			<?php endforeach; ?>
			<button type="submit" class="button button-primary"><?php esc_html_e( 'Filter', 'v4v-musiclink-pro' ); ?></button>
			<a class="button" href="<?php echo esc_url( $plain_tab_url ); ?>"><?php esc_html_e( 'Clear filters', 'v4v-musiclink-pro' ); ?></a>
		</form>

		<?php if ( $total > 0 ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0 0 1em;" onsubmit="var label = this.scope.options[ this.scope.selectedIndex ].text; return confirm( 'all' === this.scope.value ? '<?php echo esc_js( __( 'Clear all cached rows? Every row is removed - hand-edited links included - and each release re-resolves when it is viewed again.', 'v4v-musiclink-pro' ) ); ?>' : label + ' <?php echo esc_js( __( 'The rows stay, but those links are blanked and re-resolve when their releases are viewed again.', 'v4v-musiclink-pro' ) ); ?>' );">
				<input type="hidden" name="action" value="v4v_musiclink_pro_clear_cache" />
				<?php wp_nonce_field( 'v4v_musiclink_pro_clear_cache' ); ?>
				<label for="v4v-sl-clear-scope"><?php esc_html_e( 'Clear cache:', 'v4v-musiclink-pro' ); ?></label>
				<select name="scope" id="v4v-sl-clear-scope">
					<option value="all"><?php esc_html_e( 'Clear all cached rows', 'v4v-musiclink-pro' ); ?></option>
					<?php foreach ( $link_apps as $app_slug ) : ?>
						<option value="<?php echo esc_attr( $app_slug ); ?>"><?php printf( esc_html__( 'Clear %s links', 'v4v-musiclink-pro' ), esc_html( $this->app_display_label( $app_slug ) ) ); ?></option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="button"><?php esc_html_e( 'Clear', 'v4v-musiclink-pro' ); ?></button>
			</form>
		<?php endif; ?>

		<p>
			<?php printf( esc_html__( '%s cached row(s).', 'v4v-musiclink-pro' ), esc_html( number_format_i18n( $total ) ) ); ?>
			<?php if ( $pages > 1 ) : ?>
				<?php if ( $paged > 1 ) : ?>
					<a class="button button-small" href="<?php echo esc_url( $this->cache_admin_url( array( 'sl_paged' => $paged - 1 ) ) ); ?>">&laquo;</a>
				<?php endif; ?>
				<span class="paging-input"><?php echo esc_html( number_format_i18n( $paged ) ); ?> of <?php echo esc_html( number_format_i18n( $pages ) ); ?></span>
				<?php if ( $paged < $pages ) : ?>
					<a class="button button-small" href="<?php echo esc_url( $this->cache_admin_url( array( 'sl_paged' => $paged + 1 ) ) ); ?>">&raquo;</a>
				<?php endif; ?>
			<?php endif; ?>
		</p>

		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Metadata Updated', 'v4v-musiclink-pro' ); ?></th>
					<th><?php esc_html_e( 'Artist', 'v4v-musiclink-pro' ); ?></th>
					<th><?php esc_html_e( 'Album title', 'v4v-musiclink-pro' ); ?></th>
					<th><?php esc_html_e( 'Track title', 'v4v-musiclink-pro' ); ?></th>
					<th><?php esc_html_e( 'Album GUID', 'v4v-musiclink-pro' ); ?></th>
					<th><?php esc_html_e( 'Track GUID', 'v4v-musiclink-pro' ); ?></th>
					<th><?php esc_html_e( 'Art', 'v4v-musiclink-pro' ); ?></th>
					<th><?php esc_html_e( 'Fountain.fm link', 'v4v-musiclink-pro' ); ?></th>
					<th><?php esc_html_e( 'Fountain updated', 'v4v-musiclink-pro' ); ?></th>
					<th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'v4v-musiclink-pro' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $rows ) ) : ?>
					<tr><td colspan="10"><?php esc_html_e( 'No cached rows match.', 'v4v-musiclink-pro' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $rows as $row ) : ?>
						<?php $art_label = trim( $row->artist . ' - ' . ( $row->album_title ? $row->album_title : (string) $row->track_title ) ); ?>
						<?php // Timestamps are stored as MySQL datetimes; only the date part is useful here. ?>
						<tr>
							<td><?php echo esc_html( $row->mi_updated_at ? substr( $row->mi_updated_at, 0, 10 ) : '—' ); ?></td>
							<td><?php echo esc_html( $row->artist ); ?></td>
							<td><?php echo esc_html( $row->album_title ); ?></td>
							<td><?php echo esc_html( $row->track_title ? $row->track_title : '—' ); ?></td>
							<td class="code"><?php echo esc_html( $row->album_guid ); ?></td>
							<td class="code"><?php echo esc_html( $row->track_guid ? $row->track_guid : '—' ); ?></td>
							<td>
								<?php // Tick or cross says whether an artwork URL is stored;
								// clicking opens the modal below to rewrite or blank it. ?>
								<button type="button" class="button button-small v4v-sl-art-toggle"
									data-id="<?php echo (int) $row->id; ?>"
									data-url="<?php echo esc_attr( (string) $row->image_url ); ?>"
									data-label="<?php echo esc_attr( $art_label ); ?>"
									title="<?php echo esc_attr( $row->image_url ? __( 'Edit artwork URL', 'v4v-musiclink-pro' ) : __( 'Add an artwork URL', 'v4v-musiclink-pro' ) ); ?>">
									<?php if ( $row->image_url ) : ?>
										<span style="color:#00a32a; font-size:16px; line-height:1;" aria-hidden="true">&#10003;</span>
										<span class="screen-reader-text"><?php esc_html_e( 'Artwork URL stored - edit it', 'v4v-musiclink-pro' ); ?></span>
									<?php else : ?>
										<span style="color:#d63638; font-size:16px; line-height:1;" aria-hidden="true">&#10007;</span>
										<span class="screen-reader-text"><?php esc_html_e( 'No artwork URL stored - add one', 'v4v-musiclink-pro' ); ?></span>
									<?php endif; ?>
								</button>
							</td>
							<td style="white-space:nowrap;">
								<button type="button" class="button button-small v4v-sl-edit-toggle" data-id="<?php echo (int) $row->id; ?>"><?php esc_html_e( 'Edit', 'v4v-musiclink-pro' ); ?></button>
								<?php if ( $row->fountain_url ) : ?>
									<a class="button button-small" href="<?php echo esc_url( $row->fountain_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Launch', 'v4v-musiclink-pro' ); ?></a>
								<?php else : ?>
									<span style="color:#d63638; font-size:16px; line-height:1;" aria-hidden="true">&#10007;</span>
									<span class="screen-reader-text"><?php esc_html_e( 'No Fountain.fm link stored', 'v4v-musiclink-pro' ); ?></span>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( substr( (string) $row->fountain_updated_at, 0, 10 ) ); ?></td>
							<td style="white-space:nowrap;">
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
									<input type="hidden" name="action" value="v4v_musiclink_pro_delete_cache_row" />
									<input type="hidden" name="link_id" value="<?php echo (int) $row->id; ?>" />
									<?php wp_nonce_field( 'v4v_musiclink_pro_delete_cache_row' ); ?>
									<button type="submit" class="button button-small" onclick="return confirm('<?php echo esc_js( __( 'Remove this cached row? The release re-resolves the next time it is viewed.', 'v4v-musiclink-pro' ) ); ?>');"><?php esc_html_e( 'Remove', 'v4v-musiclink-pro' ); ?></button>
								</form>
							</td>
						</tr>
						<tr id="v4v-sl-edit-<?php echo (int) $row->id; ?>" hidden>
							<td colspan="10">
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex; flex-wrap:wrap; gap:8px; align-items:center; padding:0.5em 0;">
									<input type="hidden" name="action" value="v4v_musiclink_pro_update_cache_row" />
									<input type="hidden" name="link_id" value="<?php echo (int) $row->id; ?>" />
									<?php // Which column is being edited; whitelisted against CACHE_EDIT_COLUMNS. ?>
									<input type="hidden" name="link_field" value="fountain" />
									<?php wp_nonce_field( 'v4v_musiclink_pro_update_cache_row' ); ?>
									<label for="v4v-sl-url-<?php echo (int) $row->id; ?>"><?php esc_html_e( 'Fountain.fm link', 'v4v-musiclink-pro' ); ?></label>
									<input type="url" class="regular-text code" id="v4v-sl-url-<?php echo (int) $row->id; ?>" name="url" value="<?php echo esc_attr( $row->fountain_url ); ?>" style="flex:1 1 320px;" />
									<button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'v4v-musiclink-pro' ); ?></button>
									<span class="description"><?php esc_html_e( 'Leave blank to clear it: the next page view re-runs the Fountain search and stores the result again. Titles and artist are read-only - the next refresh overwrites them.', 'v4v-musiclink-pro' ); ?></span>
								</form>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
		<?php
		// Artwork editor: one shared dialog, filled from the row's art
		// control. The wrapper is display:none inline rather than hidden,
		// so the flex layout below is never fighting the [hidden] rule.
		?>
		<div id="v4v-sl-art-modal" style="position:fixed; inset:0; z-index:100000; background:rgba(0,0,0,.55); display:none; align-items:center; justify-content:center;">
			<div style="background:#fff; padding:1em 1.25em 1.25em; max-width:560px; width:92%; box-shadow:0 3px 14px rgba(0,0,0,.3); border-radius:4px;">
				<h2 style="margin-top:0;" id="v4v-sl-art-title"></h2>
				<p id="v4v-sl-art-preview" style="margin:.5em 0 1em;">
					<img id="v4v-sl-art-img" alt="" style="max-width:100%; max-height:320px; display:block;" />
				</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="v4v_musiclink_pro_update_cache_row" />
					<input type="hidden" name="link_id" id="v4v-sl-art-id" value="" />
					<input type="hidden" name="link_field" value="art" />
					<?php wp_nonce_field( 'v4v_musiclink_pro_update_cache_row' ); ?>
					<label for="v4v-sl-art-url"><?php esc_html_e( 'Artwork URL', 'v4v-musiclink-pro' ); ?></label>
					<input type="url" class="regular-text code" id="v4v-sl-art-url" name="url" value="" style="width:100%; box-sizing:border-box;" />
					<p class="description"><?php esc_html_e( 'Leave blank to remove the artwork. The next Music Index refresh fills it in again unless the row is still within its refresh interval.', 'v4v-musiclink-pro' ); ?></p>
					<p style="margin-bottom:0; display:flex; gap:8px;">
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Update', 'v4v-musiclink-pro' ); ?></button>
						<button type="button" class="button v4v-sl-art-close"><?php esc_html_e( 'Cancel', 'v4v-musiclink-pro' ); ?></button>
					</p>
				</form>
			</div>
		</div>
		<script>
		document.querySelectorAll( '.v4v-sl-edit-toggle' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				var row = document.getElementById( 'v4v-sl-edit-' + button.getAttribute( 'data-id' ) );
				if ( row ) { row.hidden = ! row.hidden; }
			} );
		} );
		( function () {
			var modal = document.getElementById( 'v4v-sl-art-modal' );
			if ( ! modal ) { return; }
			var close = function () { modal.style.display = 'none'; };
			document.querySelectorAll( '.v4v-sl-art-toggle' ).forEach( function ( button ) {
				button.addEventListener( 'click', function () {
					var url   = button.getAttribute( 'data-url' ) || '';
					var image = document.getElementById( 'v4v-sl-art-img' );
					document.getElementById( 'v4v-sl-art-id' ).value    = button.getAttribute( 'data-id' ) || '';
					document.getElementById( 'v4v-sl-art-title' ).textContent = button.getAttribute( 'data-label' ) || '';
					document.getElementById( 'v4v-sl-art-url' ).value   = url;
					document.getElementById( 'v4v-sl-art-preview' ).style.display = url ? '' : 'none';
					image.src = url;
					modal.style.display = 'flex';
					document.getElementById( 'v4v-sl-art-url' ).focus();
				} );
			} );
			modal.querySelectorAll( '.v4v-sl-art-close' ).forEach( function ( button ) {
				button.addEventListener( 'click', close );
			} );
			modal.addEventListener( 'click', function ( event ) {
				if ( event.target === modal ) { close(); }
			} );
			document.addEventListener( 'keydown', function ( event ) {
				if ( 'Escape' === event.key && 'flex' === modal.style.display ) { close(); }
			} );
		}() );
		</script>
		<?php
	}

	/**
	 * admin-post.php handler behind both Cache-tab edit controls: the
	 * Fountain link (or a blank, forcing a re-search) must be an https
	 * URL on the app's own domain; the artwork URL only has to be
	 * http(s), or blank to drop the art. Each edit stamps its own half's
	 * timestamp - fountain_updated_at for the link, mi_updated_at for
	 * artwork, which also defers the next background pull - and leaves
	 * the other half alone.
	 */
	public function handle_update_cache_row() {
		check_admin_referer( 'v4v_musiclink_pro_update_cache_row' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to edit cache rows.', 'v4v-musiclink-pro' ) );
		}

		global $wpdb;
		$table = $this->cache_table();
		$id    = isset( $_POST['link_id'] ) ? (int) $_POST['link_id'] : 0;
		$url   = isset( $_POST['url'] ) ? esc_url_raw( trim( wp_unslash( $_POST['url'] ) ) ) : '';

		// Which column the form was editing: whitelisted against
		// CACHE_EDIT_COLUMNS, so a field name can never reach SQL. The
		// app slug (fountain) is what the domain check below keys off;
		// artwork is not domain-bound and gets the looser check instead.
		$field  = isset( $_POST['link_field'] ) ? sanitize_key( wp_unslash( $_POST['link_field'] ) ) : '';
		$column = isset( self::CACHE_EDIT_COLUMNS[ $field ] ) ? self::CACHE_EDIT_COLUMNS[ $field ] : '';
		$is_art = 'art' === $field;

		$exists = ( $id && '' !== $column )
			? $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE id = %d", $id ) )
			: null;

		$ok_url = $is_art
			? ( '' === $url || 0 === strpos( $url, 'http://' ) || 0 === strpos( $url, 'https://' ) )
			: ( '' === $url || $this->is_valid_stored_url( $url, $field ) );

		// The edit's own timestamp: the link half for a link edit, the
		// metadata half for artwork (which also defers the next pull).
		$stamp = $is_art ? 'mi_updated_at' : 'fountain_updated_at';

		$valid = $id && null !== $exists && '' !== $column && $ok_url;
		if ( $valid ) {
			$wpdb->update(
				$table,
				array(
					$column => $url,
					$stamp  => current_time( 'mysql' ),
				),
				array( 'id' => $id ),
				array( '%s', '%s' ),
				array( '%d' )
			);
		}

		$result = $valid
			? ( $is_art ? 'sl_art_saved' : 'sl_saved' )
			: ( $is_art ? 'sl_art_error' : 'sl_error' );

		$this->redirect_to_cache_tab( array( $result => '1' ) );
	}

	/**
	 * admin-post.php handler behind each row's Remove button: deletes the
	 * one row (never the table), so the release simply re-resolves the
	 * next time it is viewed.
	 */
	public function handle_delete_cache_row() {
		check_admin_referer( 'v4v_musiclink_pro_delete_cache_row' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to remove cache rows.', 'v4v-musiclink-pro' ) );
		}

		$id = isset( $_POST['link_id'] ) ? (int) $_POST['link_id'] : 0;
		if ( $id ) {
			global $wpdb;
			$wpdb->delete( $this->cache_table(), array( 'id' => $id ), array( '%d' ) );
		}

		$this->redirect_to_cache_tab( array( 'sl_deleted' => '1' ) );
	}

	/**
	 * admin-post.php handler behind the Clear control: empties the whole
	 * table, or - for a single app - blanks only the link column and
	 * leaves every other field of those rows in place (a cleared row
	 * shows the empty-link cross until it re-resolves on its next
	 * view). Returns to the tab with a count either way. The
	 * DELETE for Clear all rather than TRUNCATE: it needs only the DELETE
	 * privilege, so it also works on restricted WordPress database users
	 * (same reasoning as the view log's clear handler above).
	 */
	public function handle_clear_cache() {
		check_admin_referer( 'v4v_musiclink_pro_clear_cache' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to clear the cache.', 'v4v-musiclink-pro' ) );
		}

		global $wpdb;
		$table = $this->cache_table();
		$scope = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : 'all';

		if ( 'all' === $scope ) {
			// Purge the rows outright - the only bulk way to drop entries
			// (including their guids, titles and any hand-edited link).
			$cleared = (int) $wpdb->query( "DELETE FROM {$table}" );

			// O14 belt: the rows are only half of the cache. The lookup
			// transients outlive them, and although a row-less render now
			// skips remembered HITS anyway, dropping them here too means
			// the first view after a Clear does not read them at all -
			// remembered misses included, so Clear really is a fresh
			// start. Transients are options, so this is one LIKE sweep
			// over the options table.
			$this->purge_lookup_transients();

			$this->redirect_to_cache_tab( array( 'sl_cleared' => (string) $cleared ) );
		} elseif ( isset( self::LINK_COLUMNS[ $scope ] ) ) {
			// Blank that app's link column only: guids, titles, artist,
			// art and the MI timestamp survive on the shared row, and
			// fountain_updated_at records the clear the same way a hand
			// edit does.
			$column  = self::LINK_COLUMNS[ $scope ];
			$cleared = (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET {$column} = '', fountain_updated_at = %s WHERE {$column} <> ''",
					current_time( 'mysql' )
				)
			);

			$this->redirect_to_cache_tab( array(
				'sl_links_cleared' => (string) $cleared,
				'sl_cleared_app'   => $scope,
			) );
		} else {
			$this->redirect_to_cache_tab( array( 'sl_cleared' => '0' ) );
		}
	}

	/**
	 * Drops every transient the resolve paths read (O14), so a Clear-all
	 * on the Cache tab means "re-resolve everything" rather than "delete
	 * the rows and hope": the rows alone never controlled what a
	 * row-less render answered from.
	 *
	 * Names mirror the keys the readers build - the official-API lookup,
	 * the legacy next-action hits, the id reversal, the album-page cache,
	 * the two Music Index negative caches and the background-refresh
	 * attempt markers - and each is swept as both its value row
	 * (`_transient_{name}`) and its expiry row
	 * (`_transient_timeout_{name}`), since transients are options. One
	 * statement, prefix LIKE: new transients added to these families are
	 * covered automatically; a genuinely new family has to be added here.
	 *
	 * Rate-limit counters, the search cache and the short-link state are
	 * deliberately NOT swept - none of them describe a release.
	 */
	private function purge_lookup_transients() {
		global $wpdb;

		$names = array(
			'fountain_api_pro_v' . self::FOUNTAIN_API_SCHEMA . '_',
			'fountain_id_pro_v5_',
			'fountain_frv_pro_v' . self::FOUNTAIN_API_SCHEMA . '_',
			'fountain_albumpage_pro_v1_',
			'mi_feed_pro_v' . self::CACHE_SCHEMA_VERSION . '_',
			'mi_track_pro_v' . self::CACHE_SCHEMA_VERSION . '_',
			'v4v_musiclink_pro_mi_attempt_',
		);

		$like = array();
		foreach ( $names as $name ) {
			$like[] = '_transient_' . $name . '%';
			$like[] = '_transient_timeout_' . $name . '%';
		}

		$clause = implode( ' OR ', array_fill( 0, count( $like ), 'option_name LIKE %s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.PreparedSQLNotPrepared -- built above, every value bound below.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}options WHERE {$clause}", $like ) );
	}

	public function register_settings() {
		register_setting( 'v4v_musiclink_pro', 'v4v_musiclink_pro_fountain_next_action', array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'default'           => '',
		) );
		register_setting( 'v4v_musiclink_pro', 'v4v_musiclink_pro_social_preview_mode', array(
			'type'              => 'string',
			'sanitize_callback' => array( $this, 'sanitize_social_preview_mode' ),
			'default'           => 'plugin_only',
		) );
		register_setting( 'v4v_musiclink_pro', 'v4v_musiclink_pro_card_enabled', array(
			'type'              => 'boolean',
			'sanitize_callback' => 'rest_sanitize_boolean',
			'default'           => true,
		) );
		register_setting( 'v4v_musiclink_pro', 'v4v_musiclink_pro_show_header', array(
			'type'              => 'boolean',
			'sanitize_callback' => 'rest_sanitize_boolean',
			'default'           => true,
		) );
		register_setting( 'v4v_musiclink_pro', 'v4v_musiclink_pro_random_app_order', array(
			'type'              => 'boolean',
			'sanitize_callback' => 'rest_sanitize_boolean',
			'default'           => false,
		) );
		register_setting( 'v4v_musiclink_pro', 'v4v_musiclink_pro_apps', array(
			'type'              => 'array',
			'sanitize_callback' => array( $this, 'sanitize_apps_settings' ),
			'default'           => array(),
		) );
		register_setting( 'v4v_musiclink_pro', 'v4v_musiclink_pro_log_app_rate', array(
			'type'              => 'integer',
			'sanitize_callback' => array( $this, 'sanitize_log_rate' ),
			'default'           => 30,
		) );
		register_setting( 'v4v_musiclink_pro', 'v4v_musiclink_pro_log_open_rate', array(
			'type'              => 'integer',
			'sanitize_callback' => array( $this, 'sanitize_log_rate' ),
			'default'           => 30,
		) );
		register_setting( 'v4v_musiclink_pro', 'v4v_musiclink_pro_log_max_rows', array(
			'type'              => 'integer',
			'sanitize_callback' => array( $this, 'sanitize_log_max_rows' ),
			'default'           => 100000,
		) );
		register_setting( 'v4v_musiclink_pro', 'v4v_musiclink_pro_log_enabled', array(
			'type'              => 'boolean',
			'sanitize_callback' => 'rest_sanitize_boolean',
			'default'           => true,
		) );
		register_setting( 'v4v_musiclink_pro', 'v4v_musiclink_pro_mi_refresh_hours', array(
			'type'              => 'integer',
			'sanitize_callback' => array( $this, 'sanitize_mi_refresh_hours' ),
			'default'           => self::MI_REFRESH_DEFAULT_HOURS,
		) );
	}

	/**
	 * Admin "Music Index refresh" hours: absint, then 0/empty/non-numeric
	 * fall back to the default (12), then clamp to 1..720 (1 hour ..
	 * 30 days).
	 *
	 * @param mixed $value Raw option value from the settings form.
	 * @return int Hours between background MI refreshes.
	 */
	public function sanitize_mi_refresh_hours( $value ) {
		$hours = absint( $value );
		if ( ! $hours ) {
			$hours = self::MI_REFRESH_DEFAULT_HOURS;
		}

		return min( max( $hours, 1 ), 720 );
	}

	/**
	 * Sanitize callback for both log-write rate settings: accepted
	 * requests per minute, per client IP, for one beacon endpoint.
	 * Blank/zero/garbage falls back to the 30/min default rather than 0 -
	 * a 0 saved here would silently turn every log beacon into a 429 and
	 * quietly stop all logging - and anything above 600/min (10 per
	 * second) is clamped, so the setting can tune the budget but can't
	 * remove the flood guard entirely.
	 *
	 * @param mixed $value Raw option value from the settings form.
	 * @return int Allowed requests per minute, 1..600.
	 */
	public function sanitize_log_rate( $value ) {
		$value = absint( $value );
		if ( $value < 1 ) {
			return 30;
		}
		return min( $value, 600 );
	}

	/**
	 * Sanitize callback for the log row cap: the newest this many rows
	 * are kept (see prune_log()). Blank/zero/garbage falls back to the
	 * 100,000 default, and the value is clamped to 1,000..1,000,000 -
	 * below a thousand the log is useless and prune churns on nearly
	 * every insert, above a million the reports scan badly (the reason
	 * the cap exists at all).
	 *
	 * @param mixed $value Raw option value from the settings form.
	 * @return int Maximum rows kept, 1000..1000000.
	 */
	public function sanitize_log_max_rows( $value ) {
		$value = absint( $value );
		if ( $value < 1 ) {
			return 100000;
		}
		return max( 1000, min( $value, 1000000 ) );
	}

	/**
	 * Static metadata for each target app - single source of truth for
	 * slug/label/domain used both when building links and rendering the
	 * per-app enable/disable + icon-override settings.
	 */
	private function app_registry() {
		return array(
			'stablekraft' => array( 'label' => 'StableKraft.app', 'domain' => 'stablekraft.app' ),
			'podtunes'    => array( 'label' => 'PodTunes.app', 'domain' => 'podtunes.app' ),
			'v4vmusic'    => array( 'label' => 'v4vmusic.com', 'domain' => 'v4vmusic.com' ),
			'fountain'    => array( 'label' => 'Fountain.fm', 'domain' => 'fountain.fm' ),
		);
	}

	/**
	 * Display name for a stored app slug. Falls back to the slug itself so
	 * a row written before an app was removed from the registry still
	 * renders as something readable instead of a blank cell.
	 */
	private function app_display_label( $slug ) {
		$registry = $this->app_registry();
		return isset( $registry[ $slug ] ) ? $registry[ $slug ]['label'] : (string) $slug;
	}

	private function get_app_config( $slug ) {
		$all      = get_option( 'v4v_musiclink_pro_apps', array() );
		$defaults = array( 'enabled' => true, 'icon_url' => '', 'icon_bg' => '' );
		return isset( $all[ $slug ] ) && is_array( $all[ $slug ] )
			? wp_parse_args( $all[ $slug ], $defaults )
			: $defaults;
	}

	private function is_app_enabled( $slug ) {
		return (bool) $this->get_app_config( $slug )['enabled'];
	}

	/**
	 * The icon actually used for an app's button: the admin-configured
	 * override if one is set, otherwise the live favicon fallback.
	 */
	private function get_app_icon( $slug, $domain ) {
		$config = $this->get_app_config( $slug );
		return ! empty( $config['icon_url'] ) ? $config['icon_url'] : $this->favicon_url( $domain );
	}

	/**
	 * The per-app icon background colour: a validated CSS hex colour
	 * (#abc / #aabbcc) or '' for transparent (no background). The rule
	 * mirrors core's sanitize_hex_color(); it runs on the render side
	 * too, so a value that bypassed the settings sanitizer (hand-edited
	 * option) can never reach the page as anything but a hex colour.
	 */
	private function app_icon_bg( $slug ) {
		$config = $this->get_app_config( $slug );
		$color  = isset( $config['icon_bg'] ) ? (string) $config['icon_bg'] : '';
		return preg_match( '/^#([0-9a-fA-F]{3}){1,2}$/', $color ) ? strtolower( $color ) : '';
	}

	public function sanitize_apps_settings( $value ) {
		$slugs  = array_keys( $this->app_registry() );
		$orders = array();
		$clean  = array();

		foreach ( $slugs as $slug ) {
			$row = isset( $value[ $slug ] ) && is_array( $value[ $slug ] ) ? $value[ $slug ] : array();
			if ( isset( $row['order'] ) && '' !== $row['order'] ) {
				$orders[ $slug ] = $row['order'];
			}
			// "None" ticked wins over whatever the colour input holds,
			// so an unchecked-then-reticked swatch cannot resurrect a
			// colour the admin has explicitly cleared.
			$icon_bg = '';
			if ( empty( $row['icon_bg_none'] ) && isset( $row['icon_bg'] ) ) {
				$color   = sanitize_hex_color( $row['icon_bg'] );
				$icon_bg = $color ? $color : '';
			}
			$clean[ $slug ] = array(
				'enabled'  => ! empty( $row['enabled'] ),
				'icon_url' => ! empty( $row['icon_url'] ) ? esc_url_raw( trim( $row['icon_url'] ) ) : '',
				'icon_bg'  => $icon_bg,
			);
		}

		// Positions are always stored as unique 0..n-1 values, so a saved
		// order survives being re-saved without drifting or colliding.
		foreach ( self::sort_slugs_by_order( $slugs, $orders ) as $position => $slug ) {
			$clean[ $slug ]['order'] = $position;
		}

		return $clean;
	}

	/**
	 * App slugs sorted by saved position. A slug with no saved position
	 * (never configured) keeps its registry slot, and exact ties keep the
	 * registry order too - usort() is only stable from PHP 8.0.
	 */
	private static function sort_slugs_by_order( $slugs, $orders ) {
		$registry_order = array_flip( $slugs );
		$sorted         = $slugs;

		usort( $sorted, function ( $a, $b ) use ( $registry_order, $orders ) {
			$a_position = isset( $orders[ $a ] ) ? (int) $orders[ $a ] : $registry_order[ $a ];
			$b_position = isset( $orders[ $b ] ) ? (int) $orders[ $b ] : $registry_order[ $b ];

			if ( $a_position === $b_position ) {
				return $registry_order[ $a ] - $registry_order[ $b ];
			}

			return $a_position - $b_position;
		} );

		return $sorted;
	}

	/**
	 * The app registry in the admin-configured button order. With no order
	 * saved yet, this matches app_registry()'s hard-coded order exactly.
	 */
	private function ordered_app_registry() {
		$registry = $this->app_registry();
		$all      = get_option( 'v4v_musiclink_pro_apps', array() );
		$orders   = array();

		foreach ( array_keys( $registry ) as $slug ) {
			if ( isset( $all[ $slug ]['order'] ) && '' !== $all[ $slug ]['order'] ) {
				$orders[ $slug ] = $all[ $slug ]['order'];
			}
		}

		$ordered = array();
		foreach ( self::sort_slugs_by_order( array_keys( $registry ), $orders ) as $slug ) {
			$ordered[ $slug ] = $registry[ $slug ];
		}

		return $ordered;
	}

	/**
	 * Reorders the assembled shortcode link list to match the admin-
	 * configured button order. Apps whose link couldn't be built simply
	 * stay missing; any link outside the registry keeps its old slot.
	 */
	private function sort_links_by_app_order( $links ) {
		$sorted = array();

		foreach ( array_keys( $this->ordered_app_registry() ) as $slug ) {
			if ( isset( $links[ $slug ] ) ) {
				$sorted[ $slug ] = $links[ $slug ];
				unset( $links[ $slug ] );
			}
		}

		return $sorted + $links;
	}

	public function sanitize_social_preview_mode( $value ) {
		return in_array( $value, array( 'off', 'plugin_only', 'entire_site' ), true ) ? $value : 'plugin_only';
	}

	private function get_social_preview_mode() {
		return get_option( 'v4v_musiclink_pro_social_preview_mode', 'plugin_only' );
	}

	/**
	 * This plugin's version, read live from the file header above so the
	 * "Version:" line remains the only copy bump-version.sh has to update.
	 */
	private function plugin_version() {
		$version = get_file_data( __FILE__, array( 'Version' => 'Version' ), 'plugin' );

		return isset( $version['Version'] ) ? $version['Version'] : '';
	}

	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$active_tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : 'settings';
		if ( ! in_array( $active_tab, array( 'settings', 'log', 'reports', 'cache' ), true ) ) {
			$active_tab = 'settings';
		}
		$mode = $this->get_social_preview_mode();
		?>
		<div class="wrap">
			<h1>
				<?php esc_html_e( 'V4V MusicLink Pro Settings', 'v4v-musiclink-pro' ); ?>
				<span class="description">
					<?php
					printf(
						/* translators: %s: this plugin's version number. */
						esc_html__( 'Version %s', 'v4v-musiclink-pro' ),
						esc_html( $this->plugin_version() )
					);
					?>
				</span>
			</h1>
			<h2 class="nav-tab-wrapper">
				<a href="<?php echo esc_url( admin_url( 'options-general.php?page=v4v-musiclink-pro&tab=settings' ) ); ?>" class="nav-tab <?php echo 'settings' === $active_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Settings', 'v4v-musiclink-pro' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'options-general.php?page=v4v-musiclink-pro&tab=log' ) ); ?>" class="nav-tab <?php echo 'log' === $active_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'View Log', 'v4v-musiclink-pro' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'options-general.php?page=v4v-musiclink-pro&tab=reports' ) ); ?>" class="nav-tab <?php echo 'reports' === $active_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Reports', 'v4v-musiclink-pro' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'options-general.php?page=v4v-musiclink-pro&tab=cache' ) ); ?>" class="nav-tab <?php echo 'cache' === $active_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Cache', 'v4v-musiclink-pro' ); ?>
				</a>
			</h2>

			<?php if ( 'log' === $active_tab ) : ?>
				<?php $this->render_log_tab_content(); ?>
			<?php elseif ( 'reports' === $active_tab ) : ?>
				<?php $this->render_reports_tab_content(); ?>
			<?php elseif ( 'cache' === $active_tab ) : ?>
				<?php $this->render_cache_tab_content(); ?>
			<?php else : ?>
				<form method="post" action="options.php">
				<?php settings_fields( 'v4v_musiclink_pro' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Social media link previews', 'v4v-musiclink-pro' ); ?></th>
						<td>
							<fieldset>
								<label style="display:block; margin-bottom:0.75em;">
									<input type="radio" name="v4v_musiclink_pro_social_preview_mode" value="off" <?php checked( $mode, 'off' ); ?> />
									<strong><?php esc_html_e( 'Off', 'v4v-musiclink-pro' ); ?></strong>
									<p class="description" style="margin-left:1.5em;">
										<?php esc_html_e( 'This plugin will not add or change any link-preview (Open Graph/Twitter Card) tags at all. The musiclink page will show whatever preview your theme or SEO plugin normally produces for it (which may be no preview, or a generic one) - nothing else on your site is touched, but you also lose release art/title previews for music links.', 'v4v-musiclink-pro' ); ?>
									</p>
								</label>
								<label style="display:block; margin-bottom:0.75em;">
									<input type="radio" name="v4v_musiclink_pro_social_preview_mode" value="plugin_only" <?php checked( $mode, 'plugin_only' ); ?> />
									<strong><?php esc_html_e( 'On (this plugin only)', 'v4v-musiclink-pro' ); ?></strong>
									<p class="description" style="margin-left:1.5em;">
										<?php esc_html_e( 'This plugin adds its own preview tags (release art, title, artist) to the musiclink page only. If you also have an SEO plugin generating its own preview tags site-wide (e.g. a "Social Networks" feature), you may end up with two competing sets of tags on this one page specifically, which can cause an inconsistent or wrong preview depending on which tag a given platform reads first. Every other page on your site is completely unaffected either way.', 'v4v-musiclink-pro' ); ?>
									</p>
								</label>
								<label style="display:block;">
									<input type="radio" name="v4v_musiclink_pro_social_preview_mode" value="entire_site" <?php checked( $mode, 'entire_site' ); ?> />
									<strong><?php esc_html_e( 'Entire Site', 'v4v-musiclink-pro' ); ?></strong>
									<p class="description" style="margin-left:1.5em;">
										<?php esc_html_e( 'Instead of adding new tags, this plugin corrects the existing preview tags your theme or SEO plugin already produces - but only on the musiclink page. This avoids duplicate/conflicting tags and lets your SEO plugin keep generating previews normally on every other page of your site (recommended if you use an SEO plugin\'s own social-preview feature site-wide, e.g. SiteSEO\'s "Social Networks" feature).', 'v4v-musiclink-pro' ); ?>
									</p>
								</label>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<?php esc_html_e( 'Preview image', 'v4v-musiclink-pro' ); ?>
						</th>
						<td>
							<?php $card_value = get_option( 'v4v_musiclink_pro_card_enabled', true ) ? '1' : '0'; ?>
							<select id="v4v_musiclink_pro_card_enabled" name="v4v_musiclink_pro_card_enabled">
								<option value="1" <?php selected( $card_value, '1' ); ?>><?php esc_html_e( 'Composed card', 'v4v-musiclink-pro' ); ?></option>
								<option value="0" <?php selected( $card_value, '0' ); ?>><?php esc_html_e( 'Cover art only', 'v4v-musiclink-pro' ); ?></option>
							</select>
							<label for="v4v_musiclink_pro_card_enabled"><?php esc_html_e( ' for the image shown in link previews', 'v4v-musiclink-pro' ); ?></label>
							<p class="description">
								<?php esc_html_e( 'A composed card is a 1200x630 picture (plus a square version) drawn on your server from the release cover, title, artist, album and this page\'s address, and saved under wp-content/uploads/v4v-musiclink-pro/. It needs PHP\'s GD with FreeType; without it, or for titles with characters outside Latin letters and common punctuation (e.g. Japanese or Cyrillic), the plain cover art is used instead. Only applies when social link previews above are not Off.', 'v4v-musiclink-pro' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<?php esc_html_e( 'Release header', 'v4v-musiclink-pro' ); ?>
						</th>
						<td>
							<?php $show_header_value = get_option( 'v4v_musiclink_pro_show_header', true ) ? '1' : '0'; ?>
							<select id="v4v_musiclink_pro_show_header" name="v4v_musiclink_pro_show_header">
								<option value="1" <?php selected( $show_header_value, '1' ); ?>><?php esc_html_e( 'Show', 'v4v-musiclink-pro' ); ?></option>
								<option value="0" <?php selected( $show_header_value, '0' ); ?>><?php esc_html_e( 'Hide', 'v4v-musiclink-pro' ); ?></option>
							</select>
							<label for="v4v_musiclink_pro_show_header"><?php esc_html_e( ' the release title, artist and artwork above the music app buttons', 'v4v-musiclink-pro' ); ?></label>
							<p class="description">
								<?php esc_html_e( 'This is the site-wide default for every [musiclink_pro] shortcode. It can be overridden per placement with the optional header attribute: header="false" hides the header for that instance, header="true" shows it, regardless of this setting.', 'v4v-musiclink-pro' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Music apps', 'v4v-musiclink-pro' ); ?></th>
						<td>
							<table class="widefat" style="max-width:900px;">
								<thead>
									<tr>
										<th style="width:100px;"><?php esc_html_e( 'Order', 'v4v-musiclink-pro' ); ?></th>
										<th style="width:60px;"><?php esc_html_e( 'Active', 'v4v-musiclink-pro' ); ?></th>
										<th><?php esc_html_e( 'App', 'v4v-musiclink-pro' ); ?></th>
										<th style="width:60px;"><?php esc_html_e( 'Icon', 'v4v-musiclink-pro' ); ?></th>
										<th><?php esc_html_e( 'Icon override URL', 'v4v-musiclink-pro' ); ?></th>
										<th style="width:120px;"><?php esc_html_e( 'Background', 'v4v-musiclink-pro' ); ?></th>
									</tr>
								</thead>
								<tbody>
									<?php $position = 0; ?>
									<?php foreach ( $this->ordered_app_registry() as $slug => $app ) : ?>
										<?php
										$config        = $this->get_app_config( $slug );
										$preview        = $this->get_app_icon( $slug, $app['domain'] );
										$default_icon   = $this->favicon_url( $app['domain'] );
										$icon_bg        = $this->app_icon_bg( $slug );
										$field_name     = 'v4v_musiclink_pro_apps[' . $slug . ']';
										?>
										<tr class="v4v-app-row">
											<td style="width:100px; white-space:nowrap;">
												<input
													type="hidden"
													class="v4v-app-order-input"
													name="<?php echo esc_attr( $field_name ); ?>[order]"
													value="<?php echo esc_attr( $position ); ?>"
												/>
												<span class="v4v-app-order-position"><?php echo esc_html( $position + 1 ); ?></span>
												<button type="button" class="button button-small v4v-app-move-up" title="<?php echo esc_attr( sprintf( __( 'Move %s up', 'v4v-musiclink-pro' ), $app['label'] ) ); ?>" aria-label="<?php echo esc_attr( sprintf( __( 'Move %s up', 'v4v-musiclink-pro' ), $app['label'] ) ); ?>">&#8593;</button>
												<button type="button" class="button button-small v4v-app-move-down" title="<?php echo esc_attr( sprintf( __( 'Move %s down', 'v4v-musiclink-pro' ), $app['label'] ) ); ?>" aria-label="<?php echo esc_attr( sprintf( __( 'Move %s down', 'v4v-musiclink-pro' ), $app['label'] ) ); ?>">&#8595;</button>
											</td>
											<td>
												<input
													type="checkbox"
													name="<?php echo esc_attr( $field_name ); ?>[enabled]"
													value="1"
													<?php checked( $config['enabled'] ); ?>
												/>
											</td>
											<td><?php echo esc_html( $app['label'] ); ?></td>
											<td>
												<img
													class="v4v-app-icon-preview"
													src="<?php echo esc_url( $preview ); ?>"
													alt=""
													width="32"
													height="32"
													style="display:block; width:32px; height:32px; border-radius:4px;<?php echo '' !== $icon_bg ? ' background-color:' . esc_attr( $icon_bg ) . ';' : ''; ?>"
												/>
											</td>
											<td>
												<input
													type="url"
													class="v4v-app-icon-input regular-text"
													name="<?php echo esc_attr( $field_name ); ?>[icon_url]"
													value="<?php echo esc_attr( $config['icon_url'] ); ?>"
													placeholder="<?php esc_attr_e( 'Leave blank to use the default favicon', 'v4v-musiclink-pro' ); ?>"
													data-default-icon="<?php echo esc_url( $default_icon ); ?>"
												/>
												<button type="button" class="button v4v-app-icon-set"><?php esc_html_e( 'Set', 'v4v-musiclink-pro' ); ?></button>
												<span class="v4v-app-icon-warning" style="color:#a00; display:none;"><?php esc_html_e( 'Image could not be loaded from that URL.', 'v4v-musiclink-pro' ); ?></span>
											</td>
											<td>
												<label style="display:block; margin-bottom:4px;">
													<input
														type="checkbox"
														class="v4v-app-bg-none"
														name="<?php echo esc_attr( $field_name ); ?>[icon_bg_none]"
														value="1"
														<?php checked( '' === $icon_bg ); ?>
													/>
													<?php esc_html_e( 'None (transparent)', 'v4v-musiclink-pro' ); ?>
												</label>
												<input
													type="color"
													class="v4v-app-bg-color"
													name="<?php echo esc_attr( $field_name ); ?>[icon_bg]"
													value="<?php echo esc_attr( '' !== $icon_bg ? $icon_bg : '#ffffff' ); ?>"
													title="<?php esc_attr_e( 'Icon background colour', 'v4v-musiclink-pro' ); ?>"
												/>
											</td>
										</tr>
									<?php $position++; ?>
									<?php endforeach; ?>
								</tbody>
							</table>
							<p class="description">
								<?php esc_html_e( 'Unchecking "Active" hides that app\'s button entirely wherever the [musiclink_pro] shortcode is used. Use the arrows in the "Order" column to set the order the buttons appear in on the front end, then click "Save Changes" below to apply it. Click "Set" to preview an icon override before saving - the preview updates immediately, but nothing is saved until you click "Save Changes" below. In the "Background" column, pick a colour to sit behind the icon (useful for transparent PNGs) or tick "None (transparent)" to keep today\'s look - the 32px preview updates immediately; a saved colour is applied to the icon itself on the front end.', 'v4v-musiclink-pro' ); ?>
							</p>
							<script>
							(function () {
								var SPINNER_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 50 50" width="32" height="32">' +
									'<circle cx="25" cy="25" r="20" fill="none" stroke="#ddd" stroke-width="5"/>' +
									'<circle cx="25" cy="25" r="20" fill="none" stroke="#666" stroke-width="5" stroke-dasharray="31.4 94.2" stroke-linecap="round">' +
									'<animateTransform attributeName="transform" type="rotate" from="0 25 25" to="360 25 25" dur="0.8s" repeatCount="indefinite"/>' +
									'</circle></svg>';
								var SPINNER_URI = 'data:image/svg+xml;base64,' + window.btoa( SPINNER_SVG );

								document.querySelectorAll( '.v4v-app-icon-set' ).forEach( function ( button ) {
								button.addEventListener( 'click', function () {
									var row     = button.closest( '.v4v-app-row' );
									var input   = row.querySelector( '.v4v-app-icon-input' );
									var preview = row.querySelector( '.v4v-app-icon-preview' );
									var warning = row.querySelector( '.v4v-app-icon-warning' );
									var typed   = input.value.trim();
									var url     = typed || input.getAttribute( 'data-default-icon' );

									warning.style.display = 'none';
									preview.src = SPINNER_URI;

									var tester = new Image();
									tester.onload = function () {
										preview.src = url;
									};
									tester.onerror = function () {
										if ( typed ) {
											warning.style.display = 'inline';
										}
										preview.src = url; // standard broken-image icon, per design
									};
									tester.src = url;
								} );
							} );
							})();
							(function () {
								function v4vRenumberApps() {
									var rows = document.querySelectorAll( '.v4v-app-row' );
									rows.forEach( function ( row, index ) {
										row.querySelector( '.v4v-app-order-input' ).value = index;
										row.querySelector( '.v4v-app-order-position' ).textContent = index + 1;
										row.querySelector( '.v4v-app-move-up' ).disabled = ( 0 === index );
										row.querySelector( '.v4v-app-move-down' ).disabled = ( index === rows.length - 1 );
									} );
								}

								document.querySelectorAll( '.v4v-app-move-up, .v4v-app-move-down' ).forEach( function ( button ) {
									button.addEventListener( 'click', function () {
										var row = button.closest( '.v4v-app-row' );

										if ( button.classList.contains( 'v4v-app-move-up' ) && row.previousElementSibling ) {
											row.parentNode.insertBefore( row, row.previousElementSibling );
										} else if ( button.classList.contains( 'v4v-app-move-down' ) && row.nextElementSibling ) {
											row.parentNode.insertBefore( row.nextElementSibling, row );
										}

										v4vRenumberApps();
									} );
								} );

								v4vRenumberApps();
							})();
							(function () {
								function v4vUpdateAppBg( row ) {
									if ( ! row ) {
										return;
									}
									var none    = row.querySelector( '.v4v-app-bg-none' );
									var color   = row.querySelector( '.v4v-app-bg-color' );
									var preview = row.querySelector( '.v4v-app-icon-preview' );
									if ( ! none || ! color || ! preview ) {
										return;
									}
									preview.style.backgroundColor = none.checked ? '' : color.value;
								}

								document.querySelectorAll( '.v4v-app-bg-none, .v4v-app-bg-color' ).forEach( function ( input ) {
									input.addEventListener( 'change', function () { v4vUpdateAppBg( input.closest( '.v4v-app-row' ) ); } );
									input.addEventListener( 'input', function () { v4vUpdateAppBg( input.closest( '.v4v-app-row' ) ); } );
								} );
							})();
							</script>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="v4v_musiclink_pro_random_app_order"><?php esc_html_e( 'Random order', 'v4v-musiclink-pro' ); ?></label>
						</th>
						<td>
							<input type="hidden" name="v4v_musiclink_pro_random_app_order" value="0" />
							<input
								type="checkbox"
								id="v4v_musiclink_pro_random_app_order"
								name="v4v_musiclink_pro_random_app_order"
								value="1"
								<?php checked( get_option( 'v4v_musiclink_pro_random_app_order', false ) ); ?>
							/>
							<label for="v4v_musiclink_pro_random_app_order">
								<?php esc_html_e( 'Shuffle the music app buttons into a new random order on every page load', 'v4v-musiclink-pro' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'The "Order" column above is never changed by this: it stays the fixed order shown in the table, and is used whenever this box is unticked. When ticked, every load of a page containing the shortcode - including refreshes, and pages served from a cache - shows the buttons in a fresh random order. Without JavaScript the configured order is shown. The same randomisation applies to every visitor.', 'v4v-musiclink-pro' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="v4v_musiclink_pro_fountain_next_action"><?php esc_html_e( 'Fountain "next-action" header', 'v4v-musiclink-pro' ); ?></label>
						</th>
						<td>
							<input
								type="text"
								id="v4v_musiclink_pro_fountain_next_action"
								name="v4v_musiclink_pro_fountain_next_action"
								value="<?php echo esc_attr( get_option( 'v4v_musiclink_pro_fountain_next_action', '' ) ); ?>"
								class="regular-text code"
							/>
							<p class="description">
								<?php
								esc_html_e(
									'Optional starting point for direct Fountain.fm links (without any value here, Fountain buttons link to a Fountain search for the release until one is found). This value changes whenever Fountain redeploys - if it goes stale, the plugin automatically tries to detect a fresh one in the background and saves it here when successful, so manual updates usually aren\'t needed. If you want to set it directly anyway: open fountain.fm with browser dev tools\' Network tab open, search for anything, find the POST request to "fountain.fm/search", and copy its "next-action" request header.',
									'v4v-musiclink-pro'
								);
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="v4v_musiclink_pro_log_enabled"><?php esc_html_e( 'Log interactions', 'v4v-musiclink-pro' ); ?></label>
						</th>
						<td>
							<input type="hidden" name="v4v_musiclink_pro_log_enabled" value="0" />
							<input
								type="checkbox"
								id="v4v_musiclink_pro_log_enabled"
								name="v4v_musiclink_pro_log_enabled"
								value="1"
								<?php checked( $this->logging_enabled() ); ?>
							/>
							<label for="v4v_musiclink_pro_log_enabled">
								<?php esc_html_e( 'Record search-result opens and app-button launches (View Log and Reports tabs).', 'v4v-musiclink-pro' ); ?>
							</label>
							<p class="description">
								<?php
								esc_html_e(
									'Enabled by default. A row stores only the resolved artist, album, track, app and timestamp - never an IP address or anything sent from the page - and page renders are never logged. Turning this off stops all new rows: the beacons acknowledge without writing anything (no rate-limit budget is spent and nothing is sent to Music Index); existing rows stay until you press Clear log or the row cap prunes them. The rate and row-cap settings below apply only while this is on.',
									'v4v-musiclink-pro'
								);
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="v4v_musiclink_pro_log_app_rate"><?php esc_html_e( 'App-launch log rate (per minute, per IP)', 'v4v-musiclink-pro' ); ?></label>
						</th>
						<td>
							<input
								type="number"
								min="1"
								max="600"
								id="v4v_musiclink_pro_log_app_rate"
								name="v4v_musiclink_pro_log_app_rate"
								value="<?php echo esc_attr( get_option( 'v4v_musiclink_pro_log_app_rate', 30 ) ); ?>"
								class="small-text"
							/>
							<p class="description">
								<?php
								esc_html_e(
									'How many app-button launch beacons one visitor IP address may have accepted per minute (default 30, allowed range 1-600). Beacons over the budget receive an error response and write nothing, and the check runs before any Music Index lookup, so a flood can never be relayed upstream; page rendering, search and the buttons themselves are never blocked by this. The budget is per endpoint and per IP (never the spoofable forwarded headers), and requests over the limit do not extend it, so a shared address can never be locked out permanently.',
									'v4v-musiclink-pro'
								);
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="v4v_musiclink_pro_log_open_rate"><?php esc_html_e( 'Search-result open log rate (per minute, per IP)', 'v4v-musiclink-pro' ); ?></label>
						</th>
						<td>
							<input
								type="number"
								min="1"
								max="600"
								id="v4v_musiclink_pro_log_open_rate"
								name="v4v_musiclink_pro_log_open_rate"
								value="<?php echo esc_attr( get_option( 'v4v_musiclink_pro_log_open_rate', 30 ) ); ?>"
								class="small-text"
							/>
							<p class="description">
								<?php
								esc_html_e(
									'Same budget, counted separately, for the beacon fired when a visitor picks a search result - the only thing that logs an "open" (the page render that follows logs nothing, and a shared link opened cold is deliberately not counted). Separate from the launch budget, so one kind of traffic can never starve the other. Blank or invalid values fall back to 30 on save.',
									'v4v-musiclink-pro'
								);
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="v4v_musiclink_pro_log_max_rows"><?php esc_html_e( 'Maximum log rows kept', 'v4v-musiclink-pro' ); ?></label>
						</th>
						<td>
							<input
								type="number"
								min="1000"
								max="1000000"
								id="v4v_musiclink_pro_log_max_rows"
								name="v4v_musiclink_pro_log_max_rows"
								value="<?php echo esc_attr( get_option( 'v4v_musiclink_pro_log_max_rows', 100000 ) ); ?>"
								class="small-text"
							/>
							<p class="description">
								<?php
								esc_html_e(
									'The log keeps only its newest rows: once the count passes this limit, the oldest are deleted (default 100,000, allowed range 1,000-1,000,000). The size check runs at most once per hour, after a row is written, so the table may briefly sit above the limit between checks; the Clear log button on the View Log tab still empties it immediately. Blank or invalid values fall back to 100,000 on save.',
									'v4v-musiclink-pro'
								);
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="v4v_musiclink_pro_mi_refresh_hours"><?php esc_html_e( 'Music Index refresh', 'v4v-musiclink-pro' ); ?></label>
						</th>
						<td>
							<input
								type="number"
								id="v4v_musiclink_pro_mi_refresh_hours"
								name="v4v_musiclink_pro_mi_refresh_hours"
								value="<?php echo esc_attr( get_option( 'v4v_musiclink_pro_mi_refresh_hours', self::MI_REFRESH_DEFAULT_HOURS ) ); ?>"
								min="1"
								max="720"
								step="1"
								class="small-text"
							/>
							<?php esc_html_e( 'hours', 'v4v-musiclink-pro' ); ?>
							<p class="description">
								<?php esc_html_e( 'When a background refresh of cached Music Index metadata (titles, artist, artwork) is triggered. Cached data keeps serving at any age and is never cleared by this value - lower means fresher metadata, higher means fewer Music Index requests. Default: 12 hours. This does not affect failure throttles, stored Fountain.fm links, search results, log beacons, or social previews.', 'v4v-musiclink-pro' ); ?>
							</p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
			<?php endif; ?>
		</div>
		<?php
	}

	public function enqueue_assets() {
		wp_register_style( 'v4v-musiclink-pro', false );
		wp_enqueue_style( 'v4v-musiclink-pro' );
		wp_add_inline_style( 'v4v-musiclink-pro', $this->inline_css() );

		wp_register_script( 'v4v-musiclink-pro', false, array(), '1.20.46', true );
		wp_enqueue_script( 'v4v-musiclink-pro' );
		wp_localize_script( 'v4v-musiclink-pro', 'v4vMusicLinkPro', array(
			'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( 'v4v_musiclink_pro_search' ),
			// Separate nonce for the log-write beacons (app launches and
			// search-result opens share it), so a token lifted from the
			// page can't be replayed against the search endpoint.
			'logNonce'  => wp_create_nonce( 'v4v_musiclink_pro_log_app' ),
			// Share button: asks the server for the release's short link.
			'mintNonce' => wp_create_nonce( 'v4v_musiclink_pro_mint_link' ),
			'i18n'      => array(
				'searching'   => __( 'Searching…', 'v4v-musiclink-pro' ),
				'noResults'   => __( 'No results found.', 'v4v-musiclink-pro' ),
				'searchError' => __( 'Search failed - please try again.', 'v4v-musiclink-pro' ),
				'copied'      => __( 'Link copied!', 'v4v-musiclink-pro' ),
				'copyPrompt'  => __( 'Copy this link:', 'v4v-musiclink-pro' ),
				'prevPage'    => __( '‹ Previous', 'v4v-musiclink-pro' ),
				'nextPage'    => __( 'Next ›', 'v4v-musiclink-pro' ),
				/* translators: 1: current page number. */
				'pageLabel'   => __( 'Page %1$d', 'v4v-musiclink-pro' ),
				/* translators: 1: first result index on this page, 2: last result index on this page. */
				'rangeLabel'  => __( 'Results %1$d–%2$d', 'v4v-musiclink-pro' ),
			),
		) );
		wp_add_inline_script( 'v4v-musiclink-pro', $this->inline_js() );
	}

	private function inline_css() {
		return '
			.v4v-musiclink-pro { max-width: 480px; margin: 1.5em 0; }
			.v4v-musiclink-pro-header { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 1.2em; margin-bottom: 0.75em; }
			.v4v-musiclink-pro-info { flex: 1 1 220px; min-width: 0; }
			.v4v-musiclink-pro-title { font-weight: 700; font-size: 2em; line-height: 1.2; margin: 0 0 0.2em; }
			.v4v-musiclink-pro-artist { font-weight: 600; font-size: 1.1em; margin: 0; }
			.v4v-musiclink-pro-art {
				width: 200px; height: 200px; object-fit: cover; border-radius: 8px;
				flex: 0 0 200px; order: 2;
			}
			.v4v-musiclink-pro-share {
				display: flex; flex-wrap: wrap; align-items: center;
				gap: 0.5em; margin: 0 0 1.1em;
			}
			.v4v-musiclink-pro-share-btn,
			.v4v-musiclink-pro-details-btn {
				display: inline-flex; align-items: center; gap: 0.4em;
				padding: 0.5em 0.9em; border: 1px solid #ddd; border-radius: 6px;
				background: #fafafa; cursor: pointer; font-size: 0.95em;
			}
			.v4v-musiclink-pro-share-btn:hover,
			.v4v-musiclink-pro-details-btn:hover { background-color: #f0f0f0; }
			/* The caret sits in the icon slot the Share button gives its
			   link glyph: a drawn chevron in a 1.25em box (the optical
			   size of that emoji) rather than a 0.8em text character. It
			   is stroked in a light blue-grey instead of the near-black
			   text colour of the button, so it reads as light as the
			   chain-link emoji to its left; that glyph takes its colour
			   from the emoji font of each visitor, which CSS cannot
			   read, so this is the matching CSS tone rather than a
			   sample of it. It points down while collapsed and is
			   rotated 180deg to point up while expanded - driven off
			   aria-expanded in CSS, so the arrow can never desync from
			   the label. */
			.v4v-musiclink-pro-details-arrow {
				display: inline-flex; align-items: center; justify-content: center;
				width: 1.25em; height: 1.25em; line-height: 1;
				transition: transform 0.15s ease-out;
			}
			.v4v-musiclink-pro-details-arrow svg { display: block; width: 100%; height: 100%; }
			.v4v-musiclink-pro-details-arrow path {
				fill: none; stroke: #6f8fb8; stroke-width: 2;
				stroke-linecap: round; stroke-linejoin: round;
			}
			.v4v-musiclink-pro-details-btn[aria-expanded="true"] .v4v-musiclink-pro-details-arrow {
				transform: rotate(180deg);
			}
			/* The toggle sits at the right edge of the card, directly
			   under the artwork (the right-hand element of the header
			   row); Share stays where it was, on the left. */
			.v4v-musiclink-pro-details-btn { margin-left: auto; }
			/* Pulled up under the bottom margin of the Share row, so the
			   two sit close together and the heading below keeps its
			   spacing whether or not a description is showing. */
			.v4v-musiclink-pro-details {
				margin: -0.7em 0 1.1em; padding: 0.75em 0.9em;
				background: #fafafa; border: 1px solid #eee; border-radius: 6px;
				font-size: 0.95em; line-height: 1.55;
			}
			.v4v-musiclink-pro-details[hidden] { display: none; }
			.v4v-musiclink-pro-details p { margin: 0 0 0.6em; }
			.v4v-musiclink-pro-details p:last-child { margin-bottom: 0; }
			.v4v-musiclink-pro-heading { font-weight: 600; margin-bottom: 0.75em; }
			.v4v-musiclink-pro-list { list-style: none; margin: 0; padding: 0; }
			.v4v-musiclink-pro-item { margin-bottom: 0.5em; }
			.v4v-musiclink-pro-item a {
				display: flex;
				align-items: center;
				gap: 0.6em;
				padding: 0.75em 1em;
				border: 2px solid #ddd;
				border-radius: 6px;
				text-decoration: none;
				transition: background-color 0.15s ease;
			}
			.v4v-musiclink-pro-item a:hover { background-color: #f5f5f5; }
			.v4v-musiclink-pro-icon { width: 40px; height: 40px; flex: 0 0 40px; border-radius: 6px; }
			.v4v-musiclink-pro-error { color: #a00; }

			.v4v-musiclink-pro-modal-overlay {
				display: none;
				position: fixed;
				inset: 0;
				background: rgba(0, 0, 0, 0.55);
				align-items: center;
				justify-content: center;
				z-index: 100000;
				padding: 1em;
			}
			.v4v-musiclink-pro-modal-overlay.is-open { display: flex; }
			.v4v-musiclink-pro-modal {
				background: var(--wp--preset--color--background, #fff);
				color: var(--wp--preset--color--foreground, #1e1e1e);
				border-radius: 8px;
				padding: 1.5em;
				max-width: 380px;
				width: 100%;
				box-shadow: 0 12px 32px rgba(0, 0, 0, 0.25);
				font-family: inherit;
			}
			.v4v-musiclink-pro-modal-message { margin: 0 0 0.75em; line-height: 1.5; }
			.v4v-musiclink-pro-modal-message:last-of-type { margin-bottom: 1.25em; }
			.v4v-musiclink-pro-modal-actions { display: flex; justify-content: flex-end; gap: 0.6em; }
			.v4v-musiclink-pro-modal-btn {
				padding: 0.55em 1.2em;
				border-radius: 6px;
				border: 1px solid #ccc;
				cursor: pointer;
				font-size: 0.95em;
				font-family: inherit;
			}
			.v4v-musiclink-pro-modal-cancel { background: #f5f5f5; color: #1e1e1e; }
			.v4v-musiclink-pro-modal-cancel:hover { background: #ebebeb; }
			.v4v-musiclink-pro-modal-ok {
				background: var(--wp--preset--color--primary, #2271b1);
				border-color: var(--wp--preset--color--primary, #2271b1);
				color: #fff;
			}
			.v4v-musiclink-pro-modal-ok:hover { filter: brightness(0.92); }
			.v4v-musiclink-pro-footer { margin-top: 1.25em; font-size: 0.85em; color: #444; }
			.v4v-musiclink-pro-footer a { color: inherit; text-decoration: underline; }

			.v4v-musiclink-pro-search-title { font-weight: 700; font-size: 2em; line-height: 1.2; margin: 0 0 0.2em; }
			.v4v-musiclink-pro-search-subtitle { font-weight: 600; font-size: 1.1em; margin: 0 0 1.1em; color: #666; }
			.v4v-musiclink-pro-search-row { display: flex; gap: 0.5em; margin-bottom: 1em; }
			.v4v-musiclink-pro-search-input {
				flex: 1 1 auto; padding: 0.65em 0.9em; border: 1px solid #ccc; border-radius: 6px; font-size: 1em;
			}
			.v4v-musiclink-pro-search-btn {
				flex: 0 0 auto; padding: 0.65em 1.2em; border: 1px solid #333; border-radius: 6px;
				background: #333; color: #fff; cursor: pointer; font-size: 1em;
			}
			.v4v-musiclink-pro-search-btn:hover { background: #111; }
			.v4v-musiclink-pro-search-status { color: #666; margin-bottom: 0.75em; }
			.v4v-musiclink-pro-results { list-style: none; margin: 0; padding: 0; }
			.v4v-musiclink-pro-result { margin-bottom: 0.5em; }
			.v4v-musiclink-pro-result button {
				display: block; width: 100%; text-align: left;
				padding: 0.7em 1em; border: 1px solid #ddd; border-radius: 6px;
				background: #fff; cursor: pointer; font: inherit;
			}
			.v4v-musiclink-pro-result button:hover { background-color: #f5f5f5; }
			.v4v-musiclink-pro-result-title { font-weight: 600; }
			.v4v-musiclink-pro-result-subtitle { color: #666; font-size: 0.9em; }

			.v4v-musiclink-pro-pager {
				display: flex; align-items: center; gap: 0.6em;
				margin-top: 0.9em;
			}
			.v4v-musiclink-pro-pager[hidden] { display: none; }
			.v4v-musiclink-pro-pager-btn {
				padding: 0.45em 0.9em; border: 1px solid #ddd; border-radius: 6px;
				background: #fff; cursor: pointer; font: inherit; font-size: 0.95em;
			}
			.v4v-musiclink-pro-pager-btn:hover:not(:disabled) { background-color: #f5f5f5; }
			.v4v-musiclink-pro-pager-btn:disabled { opacity: 0.45; cursor: default; }
			.v4v-musiclink-pro-pager-label { color: #666; font-size: 0.9em; }
		';
	}

	private function inline_js() {
		return <<<'JS'
		document.addEventListener("DOMContentLoaded", function () {
			var root = document.querySelector(".v4v-musiclink-pro-search");
			if (root) {
				var input   = root.querySelector(".v4v-musiclink-pro-search-input");
				var button  = root.querySelector(".v4v-musiclink-pro-search-btn");
				var status  = root.querySelector(".v4v-musiclink-pro-search-status");
				var results = root.querySelector(".v4v-musiclink-pro-results");
				var pager      = root.querySelector(".v4v-musiclink-pro-pager");
				var pagerPrev  = root.querySelector(".v4v-musiclink-pro-pager-prev");
				var pagerNext  = root.querySelector(".v4v-musiclink-pro-pager-next");
				var pagerLabel = root.querySelector(".v4v-musiclink-pro-pager-label");

				// The server picks up where it left off, so this is just the
				// page we last asked for - not a result count (the total is
				// unknown while Music Index still has more batches behind its
				// cursor).
				var currentPage = 1;
				var currentHasMore = false;
				var currentPerPage = 8;

				pagerPrev.textContent = v4vMusicLinkPro.i18n.prevPage;
				pagerNext.textContent = v4vMusicLinkPro.i18n.nextPage;

				// "%1$d"-style placeholders, so translators can reorder them.
				function fmt(template) {
					var values = Array.prototype.slice.call(arguments, 1);
					var i = 0;
					return template.replace(/%(\d+\$)?d/g, function (m, ord) {
						var idx = ord ? parseInt(ord, 10) - 1 : i;
						if (!ord) { i++; }
						return String(values[idx]);
					});
				}

				function renderPager(count) {
					var show = currentPage > 1 || currentHasMore;
					pager.hidden = !show;
					if (!show) { return; }

					pagerPrev.disabled = currentPage <= 1;
					pagerNext.disabled = !currentHasMore;

					var start = (currentPage - 1) * currentPerPage + 1;
					pagerLabel.textContent = fmt(v4vMusicLinkPro.i18n.pageLabel, currentPage);
					if (count > 0) {
						// An empty page past the end has no meaningful range.
						pagerLabel.textContent += " · "
							+ fmt(v4vMusicLinkPro.i18n.rangeLabel, start, start + count - 1);
					}
				}

				// A pick IS the moment the release URL comes into
				// existence, so it is also the moment to mint the short
				// link (O30) and land on /{page}/{code}/ instead of the
				// long ?album=&track= form. Every failure - no page id on
				// the container, no nonce, plain permalinks, the mint
				// budget, an error payload, a slow answer - falls back to
				// that long URL, which is exactly what this page used to
				// build by itself.
				function pickRelease(item) {
					var longUrl = new URL(window.location.pathname, window.location.origin);
					longUrl.searchParams.set("album", item.album_guid);
					if (item.track_guid) {
						longUrl.searchParams.set("track", item.track_guid);
					}

					var container = document.querySelector(".v4v-musiclink-pro");
					var post = container ? container.getAttribute("data-post") : "";
					var nonce = v4vMusicLinkPro.mintNonce;
					if (!post || "0" === post || !nonce) {
						window.location.href = longUrl.toString();
						return;
					}

					var body = new URLSearchParams();
					body.append("action", "v4v_musiclink_pro_mint_link");
					body.append("nonce", nonce);
					body.append("post", post);
					body.append("album", item.album_guid);
					body.append("track", item.track_guid || "");

					// One navigation only: a slow mint answered after the
					// timeout has already sent the visitor to the long URL
					// must not yank them back.
					var gone = false;
					function go(href) {
						if (gone) { return; }
						gone = true;
						window.location.href = href;
					}

					fetch(v4vMusicLinkPro.ajaxUrl, { method: "POST", body: body, keepalive: true })
						.then(function (r) { return r.json(); })
						.then(function (j) {
							go(j && j.success && j.data && j.data.url ? j.data.url : longUrl.toString());
						})
						.catch(function () { go(longUrl.toString()); });

					// A hung request must never strand the visitor on the
					// search page with a dead click.
					setTimeout(function () { go(longUrl.toString()); }, 5000);
				}

				function runSearch(page) {
					var q = input.value.trim();
					if (!q) { return; }

					currentPage = page;
					results.innerHTML = "";
					pager.hidden = true;
					status.textContent = v4vMusicLinkPro.i18n.searching;

					var body = new URLSearchParams();
					body.append("action", "v4v_musiclink_pro_search");
					body.append("nonce", v4vMusicLinkPro.nonce);
					body.append("q", q);
					body.append("page", String(page));

					fetch(v4vMusicLinkPro.ajaxUrl, { method: "POST", body: body })
						.then(function (r) { return r.json(); })
						.then(function (res) {
							if (!res.success || !res.data || !res.data.results) {
								status.textContent = v4vMusicLinkPro.i18n.searchError;
								return;
							}
							var data = res.data;
							var items = data.results;

							currentPage   = data.page;
							currentHasMore = !!data.has_more;
							currentPerPage = data.per_page || 8;

							if (!items.length) {
								status.textContent = v4vMusicLinkPro.i18n.noResults;
								renderPager(0);
								return;
							}
							status.textContent = "";
							items.forEach(function (item) {
								var li = document.createElement("li");
								li.className = "v4v-musiclink-pro-result";

								var btn = document.createElement("button");
								btn.type = "button";

								var titleEl = document.createElement("div");
								titleEl.className = "v4v-musiclink-pro-result-title";
								titleEl.textContent = item.title;

								var subtitleEl = document.createElement("div");
								subtitleEl.className = "v4v-musiclink-pro-result-subtitle";
								subtitleEl.textContent = item.subtitle;

								btn.appendChild(titleEl);
								btn.appendChild(subtitleEl);
								btn.addEventListener("click", function () {
									// Record the open: this click is what generates
									// the page URL, so it - not the render that
									// follows - is the event worth logging. Fire
									// and forget; sendBeacon survives the
									// navigation below, and titles are resolved
									// server-side from the guids alone.
									var logBody = new URLSearchParams();
									logBody.append("action", "v4v_musiclink_pro_log_open");
									logBody.append("nonce", v4vMusicLinkPro.logNonce);
									logBody.append("album", item.album_guid);
									logBody.append("track", item.track_guid || "");
									if (navigator.sendBeacon) {
										navigator.sendBeacon(v4vMusicLinkPro.ajaxUrl, logBody);
									} else {
										fetch(v4vMusicLinkPro.ajaxUrl, { method: "POST", body: logBody, keepalive: true }).catch(function () {});
									}

									// The pick is the moment the release URL comes into
									// existence, so it mints the short link and lands there
									// (the long-URL fallback lives inside pickRelease). The
									// beacon above still records the pick.
									pickRelease(item);
								});

								li.appendChild(btn);
								results.appendChild(li);
							});
							renderPager(items.length);
						})
						.catch(function () {
							status.textContent = v4vMusicLinkPro.i18n.searchError;
						});
				}

				pagerPrev.addEventListener("click", function () {
					if (currentPage > 1) { runSearch(currentPage - 1); }
				});
				pagerNext.addEventListener("click", function () {
					if (currentHasMore) { runSearch(currentPage + 1); }
				});

				button.addEventListener("click", function () { runSearch(1); });
				input.addEventListener("keydown", function (e) {
					if (e.key === "Enter") { runSearch(1); }
				});
			}

			// Fire-and-forget beacon for a button that actually launches.
			// sendBeacon survives the target=_blank navigation that follows
			// the click, and the guids are read off the container so this
			// works the same for URL-driven and shortcode-embedded
			// releases. Only the guids, the nonce and the slug cross the
			// wire - the server resolves and stores the titles itself.
			function logLaunch(slug) {
				var container = document.querySelector(".v4v-musiclink-pro");
				var album = container ? (container.getAttribute("data-album") || "") : "";
				if (!slug || !album) { return; }

				var body = new URLSearchParams();
				body.append("action", "v4v_musiclink_pro_log_app");
				body.append("nonce", v4vMusicLinkPro.logNonce);
				body.append("album", album);
				body.append("track", container.getAttribute("data-track") || "");
				body.append("app", slug);

				if (navigator.sendBeacon) {
					navigator.sendBeacon(v4vMusicLinkPro.ajaxUrl, body);
				} else {
					fetch(v4vMusicLinkPro.ajaxUrl, { method: "POST", body: body, keepalive: true }).catch(function () {});
				}
			}

			// Every button except Fountain: that one goes through its own
			// modal below, and a cancelled modal never launches anything.
			document.querySelectorAll(".v4v-musiclink-pro-item[data-app]").forEach(function (item) {
				var link = item.querySelector("a");
				var slug = item.getAttribute("data-app");
				if (!link || !slug || "fountain" === slug) { return; }
				link.addEventListener("click", function () { logLaunch(slug); });
			});

			document.querySelectorAll(".v4v-musiclink-pro-share-btn").forEach(function (btn) {
				btn.addEventListener("click", function () {
					var longUrl = btn.getAttribute("data-url");
					var label = btn.querySelector(".v4v-musiclink-pro-share-label");
					var restore = label.textContent;

					function copy(url) {
						var done = function () {
							label.textContent = v4vMusicLinkPro.i18n.copied;
							setTimeout(function () { label.textContent = restore; }, 2000);
						};
						if (navigator.clipboard && navigator.clipboard.writeText) {
							navigator.clipboard.writeText(url).then(done).catch(function () {
								window.prompt(v4vMusicLinkPro.i18n.copyPrompt, url);
							});
						} else {
							window.prompt(v4vMusicLinkPro.i18n.copyPrompt, url);
						}
					}

					function finish(url) {
						if (navigator.share) {
							navigator.share({ url: url }).catch(function (err) {
								// A dismissed share sheet is not an error; anything else
								// (e.g. the browser dropping the click's permission while
								// the short link was fetched) falls back to copying.
								if (!err || "AbortError" !== err.name) { copy(url); }
							});
							return;
						}
						copy(url);
					}

					// Short link already fetched for this button: share at once.
					var cached = btn.getAttribute("data-short");
					if (cached) { finish(cached); return; }

					var box = btn.closest(".v4v-musiclink-pro");
					var post = btn.getAttribute("data-post");
					if (!box || !post || "0" === post || !v4vMusicLinkPro.mintNonce) { finish(longUrl); return; }

					var body = new FormData();
					body.append("action", "v4v_musiclink_pro_mint_link");
					body.append("nonce", v4vMusicLinkPro.mintNonce);
					body.append("album", box.getAttribute("data-album") || "");
					body.append("track", box.getAttribute("data-track") || "");
					body.append("post", post);

					fetch(v4vMusicLinkPro.ajaxUrl, { method: "POST", body: body, credentials: "same-origin" })
						.then(function (r) { return r.json(); })
						.then(function (j) {
							if (j && j.success && j.data && j.data.url) {
								btn.setAttribute("data-short", j.data.url);
								finish(j.data.url);
							} else {
								finish(longUrl);
							}
						})
						.catch(function () { finish(longUrl); });
				});
			});

			// Details toggle: shows/hides the release description panel
			// that sits above the app list, and flips its own label
			// (Show details <-> Hide details) and caret (down <-> up)
			// to match. The panel is rendered hidden; aria-expanded
			// tracks the state for screen readers.
			document.querySelectorAll(".v4v-musiclink-pro-details-btn").forEach(function (btn) {
				btn.addEventListener("click", function () {
					var panel = document.getElementById(btn.getAttribute("aria-controls"));
					if (!panel) { return; }

					var open = !panel.hasAttribute("hidden");
					if (open) { panel.setAttribute("hidden", ""); } else { panel.removeAttribute("hidden"); }
					btn.setAttribute("aria-expanded", open ? "false" : "true");

					var label = btn.querySelector(".v4v-musiclink-pro-details-label");
					if (label) { label.textContent = open ? btn.getAttribute("data-show") : btn.getAttribute("data-hide"); }

					// The caret needs no script here: aria-expanded (set
					// above) is what rotates the chevron in CSS, so it
					// always matches the label and the panel state.
				});
			});

			// Scoped to the app list, and the modal rejected when it sits
			// inside the details panel: that panel prints third-party
			// description HTML ABOVE this list, so a document-level match
			// could be won by markup in the blurb (security review
			// 2026-12-06, O31 - the panel's allowlist already drops class/id,
			// this is the belt to that braces).
			var fountainLink = document.querySelector(".v4v-musiclink-pro-list .v4v-musiclink-pro-fountain a");
			var modal = document.getElementById("v4v-musiclink-pro-fountain-modal");
			var okBtn = modal ? modal.querySelector(".v4v-musiclink-pro-modal-ok") : null;
			var cancelBtn = modal ? modal.querySelector(".v4v-musiclink-pro-modal-cancel") : null;
			if (fountainLink && modal && okBtn && cancelBtn && !modal.closest(".v4v-musiclink-pro-details")) {
				var pendingHref = null;

				function closeModal() {
					modal.classList.remove("is-open");
					pendingHref = null;
				}

				fountainLink.addEventListener("click", function (e) {
					var href = fountainLink.getAttribute("href");
					// Unresolved fallbacks: the generic discover page or
					// the release search URL; the bare homepage stays
					// matched for a link set by hand.
					var isFallback = href === "https://fountain.fm/discover"
						|| 0 === href.indexOf("https://fountain.fm/search?")
						|| href === "https://fountain.fm" || href === "https://fountain.fm/";
					if (isFallback) {
						e.preventDefault();
						pendingHref = href;
						modal.classList.add("is-open");
						// Nothing has launched yet - cancelling (button,
						// Escape or backdrop) closes without logging.
						return;
					}
					// A resolved Fountain URL navigates away on this click.
					logLaunch("fountain");
				});

				cancelBtn.addEventListener("click", closeModal);

				okBtn.addEventListener("click", function () {
					var href = pendingHref;
					closeModal();
					if (href) {
						logLaunch("fountain");
						window.open(href, "_blank", "noopener,noreferrer");
					}
				});

				modal.addEventListener("click", function (e) {
					if (e.target === modal) { closeModal(); }
				});

				document.addEventListener("keydown", function (e) {
					if (e.key === "Escape" && modal.classList.contains("is-open")) {
						closeModal();
					}
				});
			}
		});
JS;
	}

	/**
	 * Computes the title/description/image/type/site_name for the social
	 * preview - shared by both the "plugin only" mode (adds new tags via
	 * wp_head) and "entire site" mode (rewrites whatever tags already
	 * exist), so the two modes never show different content, only differ
	 * in how they get the tags into the page.
	 */
	private function compute_preview_fields( $post ) {
		// Runs from wp_head on the same visitor-controlled query args as
		// render() - and before it - so it spends the same resolve budget;
		// otherwise the og: fetch would be an unbudgeted bypass for the
		// only upstream call the request makes (security review O25).
		$this->resolve_budgeted = true;

		$album = $this->get_guid_arg( 'album' );
		$track = $this->get_guid_arg( 'track' );

		if ( $album ) {
			$has_track = ! empty( $track );
			$release   = $this->resolve_release_meta( $album, $track, $has_track );

			if ( $release['album_title'] || $release['track_title'] ) {
				$is_track_page = $has_track && $release['track_title'];
				$name          = $is_track_page ? $release['track_title'] : $release['album_title'];
				$image_alt     = $release['art_url']
					? sprintf(
						/* translators: %s: album title */
						__( 'Cover art for %s', 'v4v-musiclink-pro' ),
						$release['album_title'] ? $release['album_title'] : $name
					)
					: '';

				$image   = $release['art_url'];
				$square  = '';
				$width   = 0;
				$height  = 0;
				$type    = '';
				$cards   = $release['art_url'] ? $this->maybe_compose_cards( array(
					'label'  => (string) get_the_title( $post ),
					'title'  => (string) $name,
					'artist' => (string) $release['artist'],
					'from'   => __( 'from', 'v4v-musiclink-pro' ),
					'album'  => $is_track_page ? (string) $release['album_title'] : '',
					'cta'    => __( 'Listen with your favorite music player.', 'v4v-musiclink-pro' ),
					'url'    => preg_replace( '#^https?://#i', '', untrailingslashit( (string) get_permalink( $post ) ) ),
				), $release['art_url'] ) : null;
				if ( $cards ) {
					$image  = $cards['wide'];
					$square = $cards['square'];
					$width  = V4V_Music_Link_Resolver_Pro_Card::WIDE_W;
					$height = V4V_Music_Link_Resolver_Pro_Card::WIDE_H;
					$type   = 'image/jpeg';
				}

				return array(
					// A track's title stands alone: the album moves into the
					// description, so the two never repeat each other.
					'title'       => $name,
					'description' => $this->preview_description( $release, $is_track_page ),
					'image'        => $image,
					'image_alt'    => $image_alt,
					'image_square' => $square,
					'image_width'  => $width,
					'image_height' => $height,
					'image_type'   => $type,
					'type'         => $has_track ? 'music.song' : 'music.album',
					'site_name'   => get_the_title( $post ),
				);
			}
			// Guid present but nothing resolved - fall through to the
			// generic fallback rather than showing blank title/image.
		}

		// Fallback: no guid, or nothing resolved for it.
		return array(
			'title'       => get_the_title( $post ),
			'description' => __( 'Powered by MusicIndex.org', 'v4v-musiclink-pro' ),
			'image'        => $this->site_logo_or_favicon_url(),
			'image_alt'    => '',
			'image_square' => '',
			'image_width'  => 0,
			'image_height' => 0,
			'image_type'   => '',
			'type'         => 'website',
			'site_name'   => '',
		);
	}

	/**
	 * Composed link-preview cards (O30 phase 2): returns array( 'wide' => url,
	 * 'square' => url ) for the 1200x630 and 1200x1200 JPEGs of this release,
	 * drawing and caching them on first use, or null when the plain cover art
	 * should be used instead (feature off, no GD/FreeType, a character the
	 * embedded font lacks, over budget, or any failure).
	 *
	 * Cards are content-addressed - the file name is a hash of everything on
	 * the card - so an unchanged release is a pair of is_file() checks and a
	 * changed one simply draws a new pair. Per-IP budget and a one-hour
	 * failure memory keep a crawler or visitor from forcing repeated work.
	 */
	private function maybe_compose_cards( $spec, $art_url ) {
		static $memo = array();

		if ( ! get_option( 'v4v_musiclink_pro_card_enabled', true ) || 'off' === $this->get_social_preview_mode() ) {
			return null;
		}
		if ( ! V4V_Music_Link_Resolver_Pro_Card::available() || ! preg_match( '#^https?://#i', $art_url ) ) {
			return null;
		}
		foreach ( array( 'label', 'title', 'artist', 'from', 'album', 'cta', 'url' ) as $key ) {
			if ( ! V4V_Music_Link_Resolver_Pro_Card::text_supported( $spec[ $key ] ) ) {
				return null;
			}
		}

		$hash = sha1( V4V_Music_Link_Resolver_Pro_Card::CARD_SCHEMA . "\n" . $art_url . "\n" . implode( "\n", array( $spec['label'], $spec['title'], $spec['artist'], $spec['from'], $spec['album'], $spec['cta'], $spec['url'] ) ) );
		if ( array_key_exists( $hash, $memo ) ) {
			return $memo[ $hash ];
		}
		$memo[ $hash ] = null;

		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return null;
		}
		$root = trailingslashit( $uploads['basedir'] ) . 'v4v-musiclink-pro';
		$dir  = $root . '/cards';
		$wide = $dir . '/' . $hash . '-wide.jpg';
		$sq   = $dir . '/' . $hash . '-square.jpg';
		$base = trailingslashit( set_url_scheme( $uploads['baseurl'] ) ) . 'v4v-musiclink-pro/cards/' . $hash;
		$urls = array(
			'wide'   => $base . '-wide.jpg',
			'square' => $base . '-square.jpg',
		);

		if ( is_file( $wide ) && is_file( $sq ) ) {
			$memo[ $hash ] = $urls;
			return $urls;
		}

		$fail_key = 'v4v_card_fail_' . $hash;
		if ( false !== get_transient( $fail_key ) ) {
			return null;
		}
		// Over budget: nothing remembered, so a retry draws once the window frees.
		if ( $this->is_rate_limited( 'card', self::CARD_RATE_MAX, MINUTE_IN_SECONDS ) ) {
			return null;
		}

		if ( ! $this->build_cards( $art_url, $spec, $root, $dir, $wide, $sq ) ) {
			set_transient( $fail_key, 1, HOUR_IN_SECONDS );
			return null;
		}

		$memo[ $hash ] = $urls;
		return $urls;
	}

	/**
	 * Downloads the cover (fixed to public hosts by wp_safe_remote_get, a few
	 * redirects, 8 s, 5 MB, real image types only, bounded pixel count) and
	 * draws both cards, each written atomically. True only when both exist.
	 */
	private function build_cards( $art_url, $spec, $root, $dir, $wide_file, $square_file ) {
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		if ( ! is_file( $root . '/index.php' ) ) {
			@file_put_contents( $root . '/index.php', "<?php\n// Silence is golden.\n" );
		}

		$response = wp_safe_remote_get( $art_url, array(
			'timeout'             => 8,
			'redirection'         => 3,
			'limit_response_size' => 5 * MB_IN_BYTES,
			'user-agent'          => 'V4V-MusicLink-Pro/' . $this->plugin_version() . '; ' . home_url(),
		) );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}
		$bytes = (string) wp_remote_retrieve_body( $response );
		if ( '' === $bytes || strlen( $bytes ) > 5 * MB_IN_BYTES ) {
			return false;
		}

		$info = @getimagesizefromstring( $bytes );
		if ( ! $info || ! in_array( $info[2], array( IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP ), true ) ) {
			return false;
		}
		// Decoding allocates ~4 bytes per pixel, so bound the pixel count.
		if ( $info[0] < 32 || $info[1] < 32 || $info[0] > 6000 || $info[1] > 6000 || $info[0] * $info[1] > 16000000 ) {
			return false;
		}

		$cover = @imagecreatefromstring( $bytes );
		unset( $bytes, $response );
		if ( ! $cover ) {
			return false;
		}

		$fonts = array(
			'regular' => V4V_Music_Link_Resolver_Pro_Card::font_file( $root, 'regular' ),
			'bold'    => V4V_Music_Link_Resolver_Pro_Card::font_file( $root, 'bold' ),
		);
		if ( '' === $fonts['regular'] || '' === $fonts['bold'] ) {
			imagedestroy( $cover );
			return false;
		}

		$ok = true;
		foreach ( array( 'wide' => $wide_file, 'square' => $square_file ) as $layout => $file ) {
			$jpeg = V4V_Music_Link_Resolver_Pro_Card::render( $cover, $spec, $layout, $fonts );
			$tmp = $file . '.' . substr( md5( uniqid( '', true ) ), 0, 8 ) . '.tmp';
			if ( '' === $jpeg || false === @file_put_contents( $tmp, $jpeg ) || ! @rename( $tmp, $file ) ) {
				@unlink( $tmp );
				$ok = false;
				break;
			}
		}
		imagedestroy( $cover );

		if ( $ok && 1 === wp_rand( 1, 20 ) ) {
			$this->prune_cards( $dir );
		}

		return $ok;
	}

	/** Deletes cards not drawn for 90 days (a changed release leaves its old pair behind). */
	private function prune_cards( $dir ) {
		$files = glob( $dir . '/*.jpg' );
		if ( ! is_array( $files ) ) {
			return;
		}
		$cutoff = time() - 90 * DAY_IN_SECONDS;
		foreach ( array_slice( $files, 0, 2000 ) as $file ) {
			if ( filemtime( $file ) < $cutoff ) {
				@unlink( $file );
			}
		}
	}

	/**
	 * The social-preview description for a resolved release:
	 *   album: "{album} by {artist}. Listen with your favorite music player."
	 *   track: "{track} by {artist}, from {album}. Listen with your favorite music player."
	 * Pieces the Music Index did not supply are dropped rather than left as
	 * gaps, so a release with no artist still reads as a sentence.
	 */
	private function preview_description( $release, $is_track_page ) {
		$name   = $is_track_page ? $release['track_title'] : $release['album_title'];
		$artist = $release['artist'];
		$album  = $release['album_title'];
		$cta    = __( 'Listen with your favorite music player.', 'v4v-musiclink-pro' );

		$lead = $artist
			/* translators: 1: release or track title, 2: artist */
			? sprintf( __( '%1$s by %2$s', 'v4v-musiclink-pro' ), $name, $artist )
			: $name;

		if ( $is_track_page && $album ) {
			/* translators: 1: "track by artist" text, 2: album title */
			$lead = sprintf( __( '%1$s, from %2$s', 'v4v-musiclink-pro' ), $lead, $album );
		}

		return $lead . '. ' . $cta;
	}

	/**
	 * "On (this plugin only)" mode: adds this plugin's own Open Graph /
	 * Twitter Card tags via wp_head. Only runs on a page that actually
	 * contains the [musiclink_pro] shortcode. If an SEO plugin is also adding
	 * its own tags site-wide, this page specifically may end up with two
	 * competing sets - see the settings page for the "Entire Site" mode,
	 * which avoids that by rewriting the existing tags instead.
	 */
	public function output_social_preview_meta() {
		global $post;
		if ( ! $post instanceof WP_Post || ! has_shortcode( $post->post_content, 'musiclink_pro' ) ) {
			return;
		}

		$fields      = $this->compute_preview_fields( $post );
		$current_url = $this->musiclink_canonical_url();

		$this->render_meta_tags(
			$fields['title'],
			$fields['description'],
			$fields['image'],
			$fields['type'],
			$current_url,
			$fields['site_name'],
			$fields['image_alt'],
			array(
				'width'  => $fields['image_width'],
				'height' => $fields['image_height'],
				'type'   => $fields['image_type'],
				'square' => $fields['image_square'],
			)
		);
	}

	private function render_meta_tags( $title, $description, $image, $type, $url, $site_name, $image_alt = '', $extra = array() ) {
		?>
		<meta property="og:title" content="<?php echo esc_attr( $title ); ?>" />
		<meta property="og:description" content="<?php echo esc_attr( $description ); ?>" />
		<meta property="og:type" content="<?php echo esc_attr( $type ); ?>" />
		<meta property="og:url" content="<?php echo esc_url( $url ); ?>" />
		<?php if ( $site_name ) : ?>
			<meta property="og:site_name" content="<?php echo esc_attr( $site_name ); ?>" />
		<?php endif; ?>
		<?php if ( $image ) : ?>
			<meta property="og:image" content="<?php echo esc_url( $image ); ?>" />
			<?php if ( ! empty( $extra['width'] ) && ! empty( $extra['height'] ) ) : ?>
				<meta property="og:image:width" content="<?php echo esc_attr( (string) (int) $extra['width'] ); ?>" />
				<meta property="og:image:height" content="<?php echo esc_attr( (string) (int) $extra['height'] ); ?>" />
			<?php endif; ?>
			<?php if ( ! empty( $extra['type'] ) ) : ?>
				<meta property="og:image:type" content="<?php echo esc_attr( $extra['type'] ); ?>" />
			<?php endif; ?>
			<?php if ( $image_alt ) : ?>
				<meta property="og:image:alt" content="<?php echo esc_attr( $image_alt ); ?>" />
			<?php endif; ?>
			<?php if ( ! empty( $extra['square'] ) ) : ?>
				<meta property="og:image" content="<?php echo esc_url( $extra['square'] ); ?>" />
				<meta property="og:image:width" content="<?php echo esc_attr( (string) V4V_Music_Link_Resolver_Pro_Card::SQUARE_S ); ?>" />
				<meta property="og:image:height" content="<?php echo esc_attr( (string) V4V_Music_Link_Resolver_Pro_Card::SQUARE_S ); ?>" />
				<meta property="og:image:type" content="image/jpeg" />
				<?php if ( $image_alt ) : ?>
					<meta property="og:image:alt" content="<?php echo esc_attr( $image_alt ); ?>" />
				<?php endif; ?>
			<?php endif; ?>
			<meta name="twitter:card" content="summary_large_image" />
			<meta name="twitter:image" content="<?php echo esc_url( $image ); ?>" />
			<?php if ( $image_alt ) : ?>
				<meta name="twitter:image:alt" content="<?php echo esc_attr( $image_alt ); ?>" />
			<?php endif; ?>
		<?php else : ?>
			<meta name="twitter:card" content="summary" />
		<?php endif; ?>
		<meta name="twitter:title" content="<?php echo esc_attr( $title ); ?>" />
		<meta name="twitter:description" content="<?php echo esc_attr( $description ); ?>" />
		<?php
	}

	/**
	 * Best-effort site logo/favicon URL for the fallback social preview -
	 * tries the theme's custom logo first, then the site icon (favicon),
	 * returns empty string if neither is set (image tags are then omitted
	 * rather than showing broken/missing image previews).
	 */
	private function site_logo_or_favicon_url() {
		$logo_id = get_theme_mod( 'custom_logo' );
		if ( $logo_id ) {
			$logo_url = wp_get_attachment_image_url( $logo_id, 'full' );
			if ( $logo_url ) {
				return $logo_url;
			}
		}
		return get_site_icon_url( 512 );
	}

	/**
	 * Live favicon URL for a given domain - avoids storing/reproducing any
	 * app's logo assets ourselves, and keeps the visitor's browser from
	 * contacting any third party (this used to proxy through Google's
	 * favicon service). The icon is read straight off the app's own
	 * domain: every app serves the conventional /favicon.ico except
	 * PodTunes, which serves favicon.png (verified 2026-09-25 - its
	 * /favicon.ico 404s).
	 */
	private function favicon_url( $domain ) {
		$path = ( 'podtunes.app' === $domain ) ? '/favicon.png' : '/favicon.ico';
		return 'https://' . $domain . $path;
	}

	/**
	 * Resolves title/artist/artwork for an album (and optionally a track)
	 * via Music Index, once, in one place - the single source for the
	 * on-page display, social-preview meta tags, and log beacons.
	 */
	private function resolve_release_meta( $album, $track, $has_track ) {
		$track_data = $has_track ? $this->mi_get_track( $album, $track ) : null;
		$feed_data  = ( ! $has_track || empty( $track_data ) ) ? $this->mi_get_feed( $album ) : null;

		$source      = ( $has_track && $track_data ) ? $track_data : $feed_data;
		$description = ( $source && isset( $source['description'] ) ) ? $source['description'] : '';

		return array(
			'album_title' => $has_track && $track_data ? $track_data['album_title'] : ( $feed_data ? $feed_data['title'] : '' ),
			'track_title' => $has_track && $track_data ? $track_data['title'] : '',
			'artist'      => $has_track && $track_data ? $track_data['artist'] : ( $feed_data ? $feed_data['artist'] : '' ),
			'art_url'     => $has_track && $track_data ? $track_data['image'] : ( $feed_data ? $feed_data['image'] : '' ),
			// The release's own description - what the card's details
			// toggle expands. Track-level first: Music Index returns the
			// track's description for a track page.
			'description' => $description,
			'track_data'  => $track_data,
			'feed_data'   => $feed_data,
		);
	}

	public function render( $atts ) {
		// Page renders are the only context allowed to queue background
		// Music Index refreshes (see the $mi_refresh_allowed gate). The
		// search box, the log beacons and the og: preview all call
		// resolve_release_meta() without this flag and can never queue one.
		$this->mi_refresh_allowed = true;

		// ...and the context that spends the per-IP resolve budget:
		// ?album=/?track= are visitor-controlled, so every cache miss
		// this render may trigger would otherwise be an unauthenticated,
		// uncapped outbound request (security review O25).
		$this->resolve_budgeted = true;

		$atts = shortcode_atts( array(
			'album'  => '',
			'track'  => '',
			'header' => '',
		), $atts, 'musiclink_pro' );

		// Explicit shortcode attributes (for hardcoding a specific release
		// inline in post content) take priority over the URL's query string
		// (used by the shareable /musiclink page).
		$album = $atts['album']
			? $this->guard_guid( sanitize_text_field( $atts['album'] ) )
			: $this->get_guid_arg( 'album' );
		$track = $atts['track']
			? $this->guard_guid( sanitize_text_field( $atts['track'] ) )
			: $this->get_guid_arg( 'track' );

		// Optional per-placement override of the admin "Release header"
		// setting; empty (not supplied) falls back to that setting.
		$show_header = $this->resolve_show_header( $atts['header'] );

		if ( empty( $album ) ) {
			return $this->render_search_ui(
				$this->link_not_found ? __( "That link wasn't found. Search for the release below.", 'v4v-musiclink-pro' ) : ''
			);
		}

		$has_track = ! empty( $track );

		$release = $this->resolve_release_meta( $album, $track, $has_track );
		$album_title = $release['album_title'];
		$track_title = $release['track_title'];
		$artist      = $release['artist'];
		$art_url     = $release['art_url'];
		$description = $release['description'];
		$track_data  = $release['track_data'];
		$feed_data   = $release['feed_data'];

		if ( ! $album_title && ! $track_title ) {
			return $this->render_search_ui( __( 'Album/Song not found', 'v4v-musiclink-pro' ) );
		}

		$links = array();

		// --- Stablekraft: fully formulaic, no lookup needed ---
		if ( $this->is_app_enabled( 'stablekraft' ) ) {
			$stablekraft_url = 'https://stablekraft.app/album/' . rawurlencode( $album );
			if ( $has_track ) {
				$stablekraft_url .= '?track=' . rawurlencode( $track );
			}
			$links['stablekraft'] = array(
				'url'      => $stablekraft_url,
				'label'    => 'StableKraft.app',
				'icon_url' => $this->get_app_icon( 'stablekraft', 'stablekraft.app' ),
			);
		}

		// --- PodTunes.app: fully formulaic, no lookup needed ---
		if ( $this->is_app_enabled( 'podtunes' ) ) {
			$podtunes_url = 'https://podtunes.app/g/' . rawurlencode( $album );
			if ( $has_track ) {
				$podtunes_url .= '/' . rawurlencode( $track );
			}
			$links['podtunes'] = array(
				'url'      => $podtunes_url,
				'label'    => 'PodTunes.app',
				'icon_url' => $this->get_app_icon( 'podtunes', 'podtunes.app' ),
			);
		}

		// --- v4vmusic.com: fully formulaic guid lookup, no lookup needed ---
		if ( $this->is_app_enabled( 'v4vmusic' ) ) {
			$v4vmusic_url = 'https://v4vmusic.com/lookup/' . rawurlencode( $album );
			if ( $has_track ) {
				$v4vmusic_url .= '/' . rawurlencode( $track );
			}
			$links['v4vmusic'] = array(
				'url'      => $v4vmusic_url,
				'label'    => 'v4vmusic.com',
				'icon_url' => $this->get_app_icon( 'v4vmusic', 'v4vmusic.com' ),
			);
		}

		// --- Fountain: resolved through the official no-key API first
		// (POST api.fountain.fm/v1/search/lookup, the same call
		// p20-link-resolver uses - see fountain_api_resolve()). When that
		// cannot answer (unreachable, or a miss the API cannot make with
		// the guids we have), the unofficial Next.js Server Action path
		// remains as automatic fallback: its "next-action" build
		// fingerprint changes whenever Fountain redeploys, so successes
		// there are cached long and every failure falls back to a
		// Fountain search for the release title (or fountain.fm/discover
		// when no title is known) - a stale/broken hash never breaks the
		// button, it just stops being a direct link until refreshed
		// (see FOUNTAIN_NEXT_ACTION below).
		if ( $this->is_app_enabled( 'fountain' ) ) {
			$fountain_url = 'https://fountain.fm/discover';

			// Cached link first: an exact album/track match with a link on
			// file is used exactly as it stands - no search, no transient,
			// no self-heal and no write-back - so a link that already
			// works keeps working through a Fountain redeploy, and one
			// corrected by hand is never reverted. '' means either "no
			// entry yet" or "entry whose link was blanked to force a
			// re-search"; both fall through to the search below.
			$cached_url = $this->get_cached_fountain_url( $album, $track );
			// O14: '' means no row at all (a Clear) OR a row whose Fountain
			// column was blanked - the documented way to force a fresh
			// search. Either way this render resolves live instead of
			// reusing the 30-day transient and re-storing the very answer
			// that was just cleared; remembered misses still count.
			$fountain_bypass = ( '' === $cached_url );

			if ( '' !== $cached_url ) {
				$fountain_url = $cached_url;
			} else {
				// Keep the search text and the guid we're matching against in
				// sync: if track-level data didn't resolve, fall back to the
				// ALBUM for both, rather than searching by album title while
				// still trying to match against the track guid (which would
				// never succeed).
				$fountain_has_track   = $has_track && $track_data;
				$fountain_search_text = $fountain_has_track ? $track_data['title'] : ( $feed_data ? $feed_data['title'] : '' );
				$fountain_target_guid = $fountain_has_track ? $track : $album;
				// The album guid doubles as the lookup PARENT for a track
				// target: the official API only accepts an item guid
				// together with its feed parent (O28), and this render is
				// the one context that always holds both.
				$fountain_hit         = $fountain_search_text
					? $this->fountain_resolve( $fountain_target_guid, $fountain_search_text, $fountain_has_track ? $album : '', $fountain_bypass )
					: null;

				// A readable "no match" from the search action (the guid
				// simply isn't in Fountain's search index - live-confirmed
				// for releases whose track the album page still lists)
				// enables the album-page fallback below. Captured right
				// after the call because any nested fountain_resolve()
				// resets the flag. An unhittable search (transport, stale
				// next-action) leaves it false - that state gets no extra
				// GET, only the unchanged search fallback.
				$fountain_search_missed = ! $fountain_hit
					&& $fountain_search_text
					&& $this->last_fountain_hits_parsed;

				if ( $fountain_hit ) {
					// The path prefix comes from Fountain's own _type on the
					// matched hit - see fountain_path_segment().
					$fountain_url = 'https://fountain.fm/'
						. $this->fountain_path_segment( $fountain_hit, $fountain_has_track )
						. '/'
						. rawurlencode( $fountain_hit['id'] );

					// Only a real deep link is ever stored: neither
					// fallback (fountain.fm/discover, or the release
					// search URL below) may ever be persisted, or it
					// would pin a generic Fountain link to this release
					// forever.
					$this->store_fountain_link( $album, $track, $fountain_url, $album_title, $track_title, $artist );
				} elseif ( $fountain_search_missed && $fountain_has_track ) {
					// Track guid definitively absent from the SEARCH
					// index, but Fountain often still lists the track on
					// its ALBUM page (live-confirmed 2026-10-12). Resolve
					// the album - normally a 30-day cache hit from the
					// album-level view - and read the track's id straight
					// off that page. A hit here is a real deep link, so
					// it is stored exactly like a search hit; every miss
					// falls through to the search fallback untouched.
					$album_fountain_hit = $album_title
						? $this->fountain_resolve( $album, $album_title, '', $fountain_bypass )
						: null;
					$track_fountain_id  = $album_fountain_hit
						? $this->fountain_track_via_album_page( $album_fountain_hit['id'], $track )
						: null;

					if ( $track_fountain_id ) {
						$fountain_url = 'https://fountain.fm/track/'
							. rawurlencode( $track_fountain_id );
						$this->store_fountain_link( $album, $track, $fountain_url, $album_title, $track_title, $artist );
					} elseif ( $fountain_search_text ) {
						// Album unresolvable, page fetched without the
						// track, or over budget: same search fallback as
						// below (generic - never stored).
						$fountain_url = 'https://fountain.fm/search?q='
							. urlencode( '"' . $fountain_search_text . '"' );
					}
				} elseif ( $fountain_search_text ) {
					// Unresolved (or no cached link): hand the visitor
					// Fountain's own search results for this release -
					// the double quotes are Fountain's exact-phrase
					// syntax - instead of the generic discover page. One
					// click lands on results for the title we already
					// have. Just as generic as discover, so the never-
					// store rule above still applies; with no title to
					// pre-fill the discover default set above stands.
					$fountain_url = 'https://fountain.fm/search?q='
						. urlencode( '"' . $fountain_search_text . '"' );
				}
			}

			$links['fountain'] = array(
				'url'      => $fountain_url,
				'label'    => 'Fountain.fm',
				'icon_url' => $this->get_app_icon( 'fountain', 'fountain.fm' ),
			);
		}

		// Buttons appear in the admin-configured order, not the order
		// the links happen to be assembled in above.
		$links = $this->sort_links_by_app_order( $links );

		return $this->render_html( $links, $has_track, $album_title, $track_title, $artist, $art_url, $show_header, $album, $track, $description );
	}

	/**
	 * Whether the release header (title/artist/artwork) should render.
	 * The optional shortcode header="true|false" attribute overrides the
	 * admin "Release header" setting; when the attribute is absent or has
	 * an unrecognized value, the admin setting decides (default: shown).
	 */
	private function resolve_show_header( $raw ) {
		$default = (bool) get_option( 'v4v_musiclink_pro_show_header', true );

		if ( ! is_string( $raw ) ) {
			return $default;
		}
		$value = strtolower( sanitize_text_field( $raw ) );
		if ( in_array( $value, array( 'true', '1', 'yes', 'on' ), true ) ) {
			return true;
		}
		if ( in_array( $value, array( 'false', '0', 'no', 'off' ), true ) ) {
			return false;
		}
		return $default;
	}

	/**
	 * Search-box UI shown when no album/track guid is present in the URL.
	 */
	private function render_search_ui( $not_found_message = '' ) {
		ob_start();
		?>
		<?php
		// The page id the search pick's short-link mint needs: the
		// search page has no Share button to carry it, and this root IS
		// the .v4v-musiclink-pro element the pick handler reads. 0 = no
		// post context, which the JS treats as "long URL only".
		?>
		<div class="v4v-musiclink-pro v4v-musiclink-pro-search" data-post="<?php echo esc_attr( (string) (int) get_the_ID() ); ?>">
			<h1 class="v4v-musiclink-pro-search-title"><?php esc_html_e( 'V4V MusicLink', 'v4v-musiclink-pro' ); ?></h1>
			<p class="v4v-musiclink-pro-search-subtitle"><?php esc_html_e( 'Powered by MusicIndex.org', 'v4v-musiclink-pro' ); ?></p>
			<div class="v4v-musiclink-pro-search-row">
				<input
					type="text"
					class="v4v-musiclink-pro-search-input"
					placeholder="<?php esc_attr_e( 'Search for album or track…', 'v4v-musiclink-pro' ); ?>"
				/>
				<button type="button" class="v4v-musiclink-pro-search-btn"><?php esc_html_e( 'Search', 'v4v-musiclink-pro' ); ?></button>
			</div>
			<?php if ( $not_found_message ) : ?>
				<p class="v4v-musiclink-pro-error"><?php echo esc_html( $not_found_message ); ?></p>
			<?php endif; ?>
			<p class="v4v-musiclink-pro-search-status"></p>
			<ul class="v4v-musiclink-pro-results"></ul>
			<nav class="v4v-musiclink-pro-pager" hidden>
				<button type="button" class="v4v-musiclink-pro-pager-btn v4v-musiclink-pro-pager-prev"></button>
				<span class="v4v-musiclink-pro-pager-label"></span>
				<button type="button" class="v4v-musiclink-pro-pager-btn v4v-musiclink-pro-pager-next"></button>
			</nav>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Stable key for one search hit, used to drop the duplicates Music
	 * Index's /search sometimes repeats within and across batches. Must be
	 * based only on the hit's own identity - never on its position - or
	 * page boundaries would shift between requests.
	 */
	private function search_hit_key( $hit ) {
		if ( empty( $hit['entity_type'] ) || empty( $hit['entity_id'] ) ) {
			return '';
		}

		// Track-type hits carry a separate feed_guid (their parent album)
		// and need it to fetch details. Feed/album-type hits have no
		// feed_guid at all - entity_id IS the album's own guid.
		$album_guid = ( 'track' === $hit['entity_type'] ) ? ( $hit['feed_guid'] ?? '' ) : $hit['entity_id'];
		if ( 'track' === $hit['entity_type'] && '' === $album_guid ) {
			return ''; // Can't resolve a track without knowing its album.
		}

		return $hit['entity_type'] . '|' . $hit['entity_id'] . '|' . $album_guid;
	}

	/**
	 * Returns the accumulated, de-duplicated hits for a query in Music
	 * Index's relevance order, fetching more cursor batches only when fewer
	 * than $needed hits are already known.
	 *
	 * The accumulated list is stored in a per-query transient, so it only
	 * ever grows by appending: a hit keeps the same index for the lifetime of
	 * the cache, which is what makes page boundaries stable and lets the
	 * browser walk backwards for free. Relevance order is exactly the order
	 * Music Index returned - nothing is re-sorted here.
	 *
	 * @return array{hits: array, has_more: bool} De-duplicated hits, and
	 *         whether a further batch is known to exist behind the cursor.
	 */
	private function mi_search_hits( $query, $needed ) {
		$cache_key = 'mi_search_hits_v' . self::SEARCH_CACHE_SCHEMA . '_' . md5( $query );
		$state     = get_transient( $cache_key );
		if (
			! is_array( $state )
			|| ! isset( $state['hits'], $state['has_more'], $state['cursor'] )
			|| ! is_array( $state['hits'] )
		) {
			$state = array(
				'hits'     => array(),
				'seen'     => array(),
				'cursor'   => '',
				'has_more' => true, // Assume more until a batch says otherwise.
			);
		}

		$batches = 0;
		while (
			count( $state['hits'] ) < $needed
			&& $state['has_more']
			&& $batches < self::SEARCH_MAX_BATCHES
		) {
			$path = '/search?q=' . rawurlencode( $query ) . '&limit=' . self::SEARCH_BATCH_LIMIT;
			if ( '' !== $state['cursor'] ) {
				$path .= '&cursor=' . rawurlencode( $state['cursor'] );
			}

			$body   = $this->mi_api_get( $path );
			$batches++;

			if ( empty( $body['data'] ) || ! is_array( $body['data'] ) ) {
				// An empty batch ends the chain even when the response still
				// claims has_more - a no-match query returns zero rows with
				// has_more=true, and trusting it would loop forever.
				$state['has_more'] = false;
				break;
			}

			foreach ( $body['data'] as $hit ) {
				$key = $this->search_hit_key( $hit );
				if ( '' === $key || isset( $state['seen'][ $key ] ) ) {
					continue;
				}
				$state['seen'][ $key ] = true;
				$state['hits'][]       = $hit;
			}

			$cursor  = (string) ( $body['pagination']['cursor'] ?? '' );
			$has_more = ! empty( $body['pagination']['has_more'] ) && '' !== $cursor;
			if ( '' === $cursor || $cursor === $state['cursor'] ) {
				$has_more = false; // No progress possible, stop regardless.
			}
			$state['cursor']   = $cursor;
			$state['has_more'] = $has_more;
		}

		set_transient( $cache_key, $state, self::SEARCH_CACHE_TTL );

		return array(
			'hits'     => $state['hits'],
			'has_more' => $state['has_more'],
		);
	}

	/**
	 * Per-client rate limit for the public (nopriv) AJAX endpoints.
	 *
	 * Their nonces are printed on every page containing the shortcode, so they
	 * only prove a request came from a real page - not who is asking. Without
	 * a budget, a single client could loop the search relay (up to
	 * SEARCH_MAX_BATCHES upstream batches plus one detail lookup per result
	 * for every call) and turn this site into a request amplifier.
	 *
	 * Semantics - sliding window, counted requests only:
	 *  - Each allowed request resets the counter's TTL to $window, so a quiet
	 *    client gets its full budget back $window seconds after its last
	 *    allowed request.
	 *  - Requests over the cap are rejected WITHOUT advancing the counter, so
	 *    hammering never extends the block: the sustained ceiling is exactly
	 *    $max allowed requests per $window, and a shared/NAT address can never
	 *    be locked out permanently.
	 *
	 * Keyed on REMOTE_ADDR only - never X-Forwarded-For, which any client can
	 * spoof to mint itself a fresh bucket. A second counter per bucket covers
	 * the whole site at GLOBAL_RATE_FACTOR times the per-IP cap, so N spoofed
	 * or real addresses cannot multiply the traffic by N (O32).
	 *
	 * @param string $bucket Namespace so separate endpoints don't share a budget.
	 * @param int    $max    Allowed requests per window.
	 * @param int    $window Window length in seconds.
	 * @return bool True when over budget - the caller should reject.
	 */
	private function is_rate_limited( $bucket, $max, $window ) {
		$ip   = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$key  = 'v4v_rl_' . md5( $bucket . '|' . $ip );
		$hits = (int) get_transient( $key );

		if ( $hits >= $max ) {
			return true;
		}

		set_transient( $key, $hits + 1, $window );

		// O32: the same budget again, once for the whole site, so a
		// client spread across N addresses cannot multiply the traffic by
		// N. Checked AFTER the per-IP counter (this request is one the
		// per-IP window already allowed) and never advanced when over, so
		// the sustained site-wide ceiling is exactly
		// $max * GLOBAL_RATE_FACTOR per window.
		$gkey   = 'v4v_rl_all_' . $bucket;
		$ghits  = (int) get_transient( $gkey );
		$gmax   = $max * self::GLOBAL_RATE_FACTOR;
		if ( $ghits >= $gmax ) {
			return true;
		}

		set_transient( $gkey, $ghits + 1, $window );
		return false;
	}

	/**
	 * AJAX handler backing the search box: queries Music Index's /search
	 * endpoint, then resolves each hit's title/artist (search results only
	 * contain guids, not display text) before returning results to the
	 * browser.
	 *
	 * A pasted share link for one of the target apps (O29) is recognised
	 * first and jumps straight to that release - see search_direct_link()
	 * for the null / array() / false contract that keeps plain titles on
	 * the normal path above.
	 *
	 * Results are paginated server-side in Music Index's relevance order.
	 * Because the endpoint only offers opaque cursors (never an offset or a
	 * total), a grand total cannot be reported - the response says whether
	 * another page exists instead.
	 */
	public function ajax_search() {
		check_ajax_referer( 'v4v_musiclink_pro_search', 'nonce' );

		// Cross-site POST? Refuse before any upstream work (O32): this
		// endpoint is the amplification risk of the four.
		if ( ! $this->request_is_same_origin() ) {
			wp_send_json_error( null, 403 );
		}

		$query = isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : '';
		$page  = isset( $_POST['page'] ) ? absint( $_POST['page'] ) : 1;
		$page  = max( 1, $page );
		$per_page = self::SEARCH_PER_PAGE;

		$payload = array(
			'results'  => array(),
			'page'     => $page,
			'per_page' => $per_page,
			'has_more' => false,
		);

		if ( '' === $query ) {
			wp_send_json_success( $payload );
		}

		// A pasted app share link (O29) resolves to guids and returns the
		// one matching result, so the click below - and only the click -
		// navigates to that release. Detection runs BEFORE the rate limit:
		// the guid-carrying shapes are pure parsing (no upstream budget to
		// spend), and the branches that do reach out (the Fountain
		// reversal, the Music Index title fetch) charge it themselves via
		// search_rate_limited(). null = not a share link at all, so plain
		// titles fall through to the title search unchanged.
		$direct = $this->search_direct_link( $query );
		if ( null !== $direct ) {
			if ( false === $direct ) {
				// Unreliable answer (transport/5xx, or over budget): an
				// empty failure. A blip is remembered only for seconds
				// under the '~' sentinel (never as a definitive miss),
				// so the next paste retries shortly without hammering a
				// struggling API; an over-budget verdict writes nothing
				// at all and the window alone limits the burst.
				wp_send_json_error( null, 502 );
			}
			if ( array() === $direct ) {
				// Recognised but definitively absent/unusable - show "no
				// results" and NEVER title-search the URL text.
				wp_send_json_success( $payload );
			}

			// Titles for the single direct result come from the same cache
			// row + Music Index detail lookups the loop below uses. The
			// budget is charged only when those lookups will actually go
			// out (no row with MI data on file yet).
			if ( ! $this->row_has_cached_mi( $direct['album_guid'], (string) $direct['track_guid'] )
				&& $this->search_rate_limited() ) {
				wp_send_json_error( null, 502 );
			}
			$row = $this->search_result_row( $direct['album_guid'], $direct['track_guid'] );
			if ( ! $row ) {
				// Titles could not be resolved (Music Index answered 404 -
				// the guids it does not know cannot be rendered on this
				// site either - or failed outright): reported as an
				// upstream error, not as "no results" - the link WAS
				// recognised, and the next paste retries.
				wp_send_json_error( null, 502 );
			}
			$payload['results'][] = $row;
			$payload['page']      = 1; // One direct hit: its own single page.
			wp_send_json_success( $payload );
		}

		// Bound the upstream relay per client before it can spend any
		// outbound requests - see is_rate_limited() for the window
		// semantics, and search_rate_limited() for the per-request memo.
		if ( $this->search_rate_limited() ) {
			wp_send_json_error( null, 429 );
		}

		$offset = ( $page - 1 ) * $per_page;
		$search = $this->mi_search_hits( $query, $offset + $per_page );
		$hits   = $search['hits'];

		// De-duplicate again over just this page as a cheap guard: a stale
		// cache written by an older schema could otherwise leak repeats.
		$seen = array();

		foreach ( array_slice( $hits, $offset, $per_page ) as $hit ) {
			$key = $this->search_hit_key( $hit );
			if ( '' === $key || isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;

			$album_guid_for_hit = ( 'track' === $hit['entity_type'] ) ? $hit['feed_guid'] : $hit['entity_id'];
			$track_guid_for_hit = ( 'track' === $hit['entity_type'] ) ? $hit['entity_id'] : null;

			$row = $this->search_result_row( $album_guid_for_hit, $track_guid_for_hit );
			if ( ! $row ) {
				continue;
			}
			$payload['results'][] = $row;
		}

		// Another page exists if we already hold hits beyond this one, or if
		// the cursor says another batch is fetchable. An empty page is always
		// the last one, so a request past the end can't offer "Next".
		$payload['has_more'] = ( ! $payload['results'] )
			? false
			: ( isset( $hits[ $offset + $per_page ] ) || $search['has_more'] );

		wp_send_json_success( $payload );
	}

	/**
	 * The search relay's per-client rate limit, asked at most once per
	 * request: the first upstream-dependent branch spends the single unit
	 * and remembers the verdict for the rest of this request, so one
	 * pasted link that needs both a Fountain reversal and a Music Index
	 * title fetch is charged exactly like a plain search, while a
	 * pure-parse shape with cached titles never asks at all (O29).
	 * Window semantics stay those of is_rate_limited().
	 */
	private function search_rate_limited() {
		if ( null === $this->search_rate_verdict ) {
			$this->search_rate_verdict = $this->is_rate_limited( 'search', 30, MINUTE_IN_SECONDS );
		}

		return $this->search_rate_verdict;
	}

	/**
	 * One search-result row: the guids plus resolved display text, in the
	 * exact shape the browser's result list renders (and turns into the
	 * ?album=/?track= jump on click). Shared by the Music Index hit loop
	 * and the direct-link branch (O29) so both render identically.
	 *
	 * @param string      $album_guid Album/feed guid the row is about.
	 * @param string|null $track_guid Track guid, or null for an album-level result.
	 * @return array|null null when Music Index could not supply titles for the pair.
	 */
	private function search_result_row( $album_guid, $track_guid ) {
		if ( $track_guid ) {
			$track_data = $this->mi_get_track( $album_guid, $track_guid );
			if ( ! $track_data ) {
				return null;
			}
			return array(
				'album_guid' => $album_guid,
				'track_guid' => $track_guid,
				'title'      => $track_data['title'],
				'subtitle'   => trim( sprintf(
					/* translators: 1: album title, 2: artist name */
					__( 'from %1$s · %2$s', 'v4v-musiclink-pro' ),
					$track_data['album_title'],
					$track_data['artist']
				), " ·" ),
			);
		}

		// Anything without a track guid (e.g. "feed"/"album") is an
		// album-level result.
		$feed_data = $this->mi_get_feed( $album_guid );
		if ( ! $feed_data ) {
			return null;
		}
		return array(
			'album_guid' => $album_guid,
			'track_guid' => null,
			'title'      => $feed_data['title'],
			'subtitle'   => $feed_data['artist']
				? sprintf( __( 'Album by %s', 'v4v-musiclink-pro' ), $feed_data['artist'] )
				: __( 'Album', 'v4v-musiclink-pro' ),
		);
	}

	/**
	 * Whether the cache row already carries Music Index data for the
	 * pair - i.e. the title lookup that follows will be served without
	 * any outbound request (and therefore needs no rate-limit unit).
	 */
	private function row_has_cached_mi( $album_guid, $track_guid ) {
		$row = $this->cache_get_row( $album_guid, $track_guid );

		return $row && $this->row_has_mi( $row );
	}

	/**
	 * Any recognised share link -> direct result payload (guids only):
	 * Fountain first (it needs reversal), then the three guid-carrying
	 * apps (pure parsing). Same contract everywhere:
	 *
	 *  - null     $q is not a share link -> the caller falls through to
	 *             the normal Music Index title search.
	 *  - array()  recognised but definitively absent/unusable -> "no
	 *             results"; must NOT title-search the URL text.
	 *  - false    recognised but unreliable (transport/5xx/over budget)
	 *             -> failure, retried next time.
	 *  - array    array( 'album_guid' => ..., 'track_guid' => ...|null )
	 *             -> the direct result the UI jumps to.
	 */
	private function search_direct_link( $q ) {
		$link = $this->search_fountain_link( $q );
		if ( null !== $link ) {
			return $link;
		}
		return $this->search_app_link( $q );
	}

	/**
	 * Resolve a pasted Fountain share link (fountain.fm/{show|album|
	 * track|episode}/{id}) into the guids a release page needs.
	 *
	 * The derived canonical URL is matched against the cache row's stored
	 * fountain_url first (the plugin writes exactly this shape when it
	 * resolves a release), which recovers the guids with no upstream call
	 * and no rate-limit unit at all. Otherwise the official content API
	 * reverses the id - see fountain_reverse() - with p20's
	 * definitive-vs-soft miss caching (FAIL_CACHE_TTL / SOFT_FAIL_CACHE_TTL
	 * under the '~' sentinel) so a Fountain blip is retried in seconds.
	 *
	 * @return null|array|false As search_direct_link().
	 */
	private function search_fountain_link( $q ) {
		$q = trim( (string) $q );
		if ( ! preg_match( '~^(?:https?://)?(?:www\.)?fountain\.fm/(show|album|track|episode)/([A-Za-z0-9_-]{1,64})(?:[/?#].*)?$~i', $q, $m ) ) {
			return null;
		}
		$kind  = strtolower( $m[1] );
		$id    = $m[2];
		$canon = 'https://fountain.fm/' . $kind . '/' . $id;

		// fountain_url is unindexed, but this only runs for a pasted
		// Fountain link and the cache table is one row per release, so
		// the scan stays cheap.
		global $wpdb;
		$table = $this->cache_table();
		$row   = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE fountain_url = %s LIMIT 1", $canon )
		);
		if ( $row ) {
			$album      = $this->guard_guid( isset( $row->album_guid ) ? (string) $row->album_guid : '' );
			$track      = $this->guard_guid( isset( $row->track_guid ) ? (string) $row->track_guid : '' );
			$wants_item = in_array( $kind, array( 'track', 'episode' ), true );
			if ( $wants_item ) {
				// An item link only resolves from a row that knows BOTH
				// guids - a hand-edited link on an album-only row must
				// fall through to the API rather than jump to the album.
				if ( '' !== $album && '' !== $track ) {
					return array( 'album_guid' => $album, 'track_guid' => $track );
				}
			} elseif ( '' !== $album ) {
				return array( 'album_guid' => $album, 'track_guid' => null );
			}
		}

		$key    = 'fountain_frv_pro_v' . self::FOUNTAIN_API_SCHEMA . '_' . md5( $kind . '|' . $id );
		$cached = get_transient( $key );
		if ( false !== $cached ) {
			if ( '~' === $cached ) {
				return false;
			}
			if ( '' === $cached ) {
				return array();
			}
			return is_array( $cached ) ? $cached : array();
		}

		// Only this branch - and only on the way to a real HTTP call -
		// spends the search budget; every cache hit above is free.
		if ( $this->search_rate_limited() ) {
			return false;
		}

		$found = $this->fountain_reverse( $kind, $id );
		if ( is_array( $found ) ) {
			set_transient( $key, $found, 30 * DAY_IN_SECONDS );
			return $found;
		}
		if ( '' === $found ) {
			set_transient( $key, '', self::FAIL_CACHE_TTL );
			return array();
		}
		set_transient( $key, '~', self::SOFT_FAIL_CACHE_TTL );
		return false;
	}

	/**
	 * One GET to Fountain's official content endpoint
	 * (api.fountain.fm/v1/content/{kind}:id:{fountain id}) - the reverse
	 * of the lookup the resolver uses. Verified live for music 2026-11-21:
	 * the reversed hit._guid equals the Music Index guid (feeds resolve as
	 * ALBUM/SHOW, tracks as TRACK with the feed guid on parent._guid and
	 * in links as album:guid: - the shape mirrored below).
	 *
	 * @param string $kind        show|album|track|episode (charset-checked by the caller's regex).
	 * @param string $fountain_id Fountain's opaque id (same charset).
	 * @return array|string|null array( 'album_guid' => ..., 'track_guid' => ...|null ),
	 *                           '' for a definitive miss (404, or a readable hit
	 *                           without usable guids), null for an unreliable
	 *                           answer (transport, 5xx, undecodable body, type
	 *                           mismatch - a wrong prefix never proves absence).
	 */
	private function fountain_reverse( $kind, $fountain_id ) {
		// redirection => 0: never follow a remote redirect (SSRF hardening).
		$response = wp_remote_get( 'https://api.fountain.fm/v1/content/' . $kind . ':id:' . $fountain_id, array(
			'timeout'     => 8,
			'redirection' => 0,
			'headers'     => array(
				'Accept'     => 'application/json',
				'User-Agent' => 'phafe.com-MusicLink/1.10 (' . home_url() . ')',
			),
		) );

		if ( is_wp_error( $response ) ) {
			return null;
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			return 404 === $status ? '' : null;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || ! isset( $body['hit'] ) || ! is_array( $body['hit'] ) ) {
			return null; // An undecodable 200 proves nothing.
		}

		$hit  = $body['hit'];
		$type = isset( $hit['_type'] ) ? strtoupper( (string) $hit['_type'] ) : '';
		$want = array(
			'show'    => 'SHOW',
			'album'   => 'ALBUM',
			'track'   => 'TRACK',
			'episode' => 'EPISODE',
		);
		$want = isset( $want[ $kind ] ) ? $want[ $kind ] : '';
		if ( '' === $want || $want !== $type ) {
			// Fountain answers 500 for a real id under the wrong type
			// prefix (live-confirmed), and a mismatched 200 would be no
			// answer either: unreliable, never "absent".
			return null;
		}

		$item = $this->guard_guid( isset( $hit['_guid'] ) ? (string) $hit['_guid'] : '' );
		if ( 'show' === $kind || 'album' === $kind ) {
			return '' !== $item ? array( 'album_guid' => $item, 'track_guid' => null ) : '';
		}

		// Item links need the parent feed guid too - parent._guid first,
		// then the links array (album:guid: / show:guid: both carry the
		// feed guid Fountain filed the parent under; music feeds surface
		// as album:guid:, podcast-style ones as show:guid:).
		$album = '';
		if ( isset( $body['parent'] ) && is_array( $body['parent'] ) ) {
			$album = $this->guard_guid( isset( $body['parent']['_guid'] ) ? (string) $body['parent']['_guid'] : '' );
		}
		if ( '' === $album && isset( $hit['links'] ) && is_array( $hit['links'] ) ) {
			foreach ( $hit['links'] as $link ) {
				if ( ! is_string( $link ) ) {
					continue;
				}
				foreach ( array( 'album:guid:', 'show:guid:' ) as $prefix ) {
					if ( 0 === strpos( $link, $prefix ) ) {
						$album = $this->guard_guid( substr( $link, strlen( $prefix ) ) );
						if ( '' !== $album ) {
							break 2;
						}
					}
				}
			}
		}

		return ( '' !== $item && '' !== $album )
			? array( 'album_guid' => $album, 'track_guid' => $item )
			: '';
	}

	/**
	 * Resolve another target app's share URL - the URL shapes these
	 * plugins themselves emit, so reversal is pure parsing with no HTTP:
	 *
	 *  - stablekraft.app/album/{album guid}[?track={track guid}]
	 *  - podtunes.app/g/{album guid}[/{track guid}]
	 *  - v4vmusic.com/lookup/{album guid}[/{track guid}]
	 *
	 * Schemeless pastes still parse ('https://' prepended), 'www.' is
	 * ignored, query strings beyond the documented ones are ignored, and
	 * every extracted guid passes guard_guid().
	 *
	 * @return null|array|false As search_direct_link().
	 */
	private function search_app_link( $q ) {
		$q = trim( (string) $q );
		if ( ! preg_match( '~^[A-Za-z][A-Za-z0-9+.\-]*://~', $q ) ) {
			$q = 'https://' . $q; // Bare domain pastes still parse.
		}
		$parts = wp_parse_url( $q );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return null;
		}
		$host = strtolower( preg_replace( '/^www\./i', '', (string) $parts['host'] ) );
		$path = isset( $parts['path'] ) ? (string) $parts['path'] : '';
		$query_args = array();
		if ( ! empty( $parts['query'] ) ) {
			parse_str( $parts['query'], $query_args );
		}

		// Path segments are captured encoded (they may carry free-form
		// Music Index id characters) and decoded before guarding.
		switch ( $host ) {
			case 'stablekraft.app':
				// stablekraft.app/album/{album}[?track={track}]
				if ( ! preg_match( '~^/album/([^/?#]{1,2048})/?$~', $path, $m ) ) {
					return null;
				}
				return $this->direct_pair(
					rawurldecode( $m[1] ),
					isset( $query_args['track'] ) ? (string) $query_args['track'] : ''
				);

			case 'podtunes.app':
				// podtunes.app/g/{album}[/{track}]
				if ( ! preg_match( '~^/g/([^/?#]{1,2048})(?:/([^/?#]{1,2048}))?/?$~', $path, $m ) ) {
					return null;
				}
				return $this->direct_pair(
					rawurldecode( $m[1] ),
					isset( $m[2] ) && '' !== $m[2] ? rawurldecode( $m[2] ) : ''
				);

			case 'v4vmusic.com':
				// v4vmusic.com/lookup/{album}[/{track}]
				if ( ! preg_match( '~^/lookup/([^/?#]{1,2048})(?:/([^/?#]{1,2048}))?/?$~', $path, $m ) ) {
					return null;
				}
				return $this->direct_pair(
					rawurldecode( $m[1] ),
					isset( $m[2] ) && '' !== $m[2] ? rawurldecode( $m[2] ) : ''
				);
		}

		return null;
	}

	/**
	 * Build the direct payload for a pair of extracted guids. A URL whose
	 * album guid fails the guard is recognised-but-unusable (array():
	 * "no results", never a title search of the URL text); a missing
	 * track part simply makes it an album-level result.
	 */
	private function direct_pair( $album, $track ) {
		$album = $this->guard_guid( (string) $album );
		$track = $this->guard_guid( (string) $track );
		if ( '' === $album ) {
			return array();
		}

		return array(
			'album_guid' => $album,
			'track_guid' => '' !== $track ? $track : null,
		);
	}

	/**
	 * Resolves a guid to Fountain's opaque internal ID plus the content
	 * type Fountain filed it under. Returns array( 'id' => ..., 'type' =>
	 * ... ) or null on any failure - so the caller can fall back to a
	 * plain link.
	 *
	 * Two resolvers, in order (O28):
	 *
	 *  1. The official no-key API (POST api.fountain.fm/v1/search/lookup,
	 *     the call p20-link-resolver has used live since 2026-11-12). It
	 *     is stable across Fountain redeploys, so a release resolved here
	 *     no longer depends on the next-action fingerprint churn at all
	 *     (the O7/O9/O11 self-heal machinery simply never runs).
	 *  2. The unofficial Next.js Server Action - the historic path - as
	 *     AUTOMATIC FALLBACK for every case the API could not answer:
	 *     transport trouble, over budget, or a miss that needs the
	 *     title-based search index the API's guid lookup cannot query
	 *     (a track guid passed without its parent feed, for one).
	 *
	 * Successes from either are cached for a long time (30 days) since a
	 * release's Fountain ID never changes once assigned; misses are
	 * remembered briefly (see fountain_api_resolve() and
	 * fountain_negative_cache_ttl()) so a temporary failure doesn't cause
	 * a repeated slow request on every page view.
	 *
	 * @param string $guid        Album/feed guid, or a track guid when $parent_guid says which feed it belongs to.
	 * @param string $search_text Title the legacy search action matches on.
	 * @param string $parent_guid Album/feed guid of the release - required for the official API to accept a track guid.
	 */
	private function fountain_resolve( $guid, $search_text, $parent_guid = '', $bypass_positives = false ) {
		$api = $this->fountain_api_resolve( $guid, $parent_guid, $bypass_positives );

		if ( is_array( $api ) ) {
			return $api;
		}

		$result = $this->fountain_resolve_legacy( $guid, $search_text, $bypass_positives );

		if ( '' === $api && ! $this->last_fountain_hits_parsed ) {
			// The API gave a DEFINITIVE "not in Fountain" (200 with a
			// readable hits array lacking our guid) while the legacy path
			// could not confirm an answer of its own (over budget,
			// transport, stale next-action, unparsable body - anything
			// leaving the flag false). Promote the API's readable "no" so
			// the render's album-page fallback for a track the search
			// index omits still runs: that fallback is gated on this very
			// flag, and the API's answer is exactly the signal it needs.
			// A soft API miss (false) or a skipped attempt (null) changes
			// nothing - an unconfirmed "no" must stay unconfirmed.
			$this->last_fountain_hits_parsed = true;
		}

		return $result;
	}

	/**
	 * Resolves a guid to Fountain's opaque internal ID plus type through
	 * the OFFICIAL no-key API - POST api.fountain.fm/v1/search/lookup,
	 * documented at fountain.fm/docs.md (O28). Verified live for music
	 * guids 2026-11-21: an album/feed guid goes up as
	 * podcast:guid:{guid} and answers with SHOW/ALBUM hits; a TRACK guid
	 * only resolves TOGETHER with its parent feed guid
	 * (podcast:item:guid: + parent) - alone the API answers 400
	 * "missing parent guid" - which is why render() passes the album
	 * alongside a track target.
	 *
	 * Return contract:
	 *  - array( 'id' => ..., 'type' => ... )  hit.
	 *  - ''   DEFINITIVE miss: 200 with a readable hits array lacking
	 *        our guid, or 404 (p20's rule: a 404 from the API is a real
	 *        "no", not a transport wobble).
	 *  - false UNRELIABLE answer: transport error, 5xx, redirect, or a
	 *        200 body we could not read.
	 *  - null nothing was asked: over budget - no HTTP, nothing
	 *        remembered, so the window - not the cache - limits a burst
	 *        (security review O25).
	 *
	 * The caller treats only '' as readable ("Fountain does not have
	 * this") and falls through to the legacy path in every other
	 * non-hit case, so an API problem can only ever cost one extra
	 * attempt - never the link.
	 *
	 * Misses are cached under '~' - outside the [A-Za-z0-9_-] id
	 * alphabet - so a soft miss can never be read back as a definitive
	 * one and pin the fallback for a full FAIL_CACHE_TTL instead of
	 * retrying in 30 seconds.
	 */
	private function fountain_api_resolve( $guid, $parent_guid = '', $bypass_positives = false ) {
		$guid   = $this->guard_guid( (string) $guid );
		$parent = $this->guard_guid( (string) $parent_guid );
		if ( '' === $guid ) {
			return null;
		}

		$cache_key = 'fountain_api_pro_v' . self::FOUNTAIN_API_SCHEMA . '_' . md5( $guid . '|' . $parent );
		$cached    = get_transient( $cache_key );
		// O14: no cache row (a Clear) or a blanked link means "resolve this
		// now", so a remembered HIT is skipped and the call goes out live;
		// remembered MISSES are still honoured - an outage must not turn
		// every row-less view into a blocking POST.
		if ( false !== $cached && ! ( $bypass_positives && is_array( $cached ) ) ) {
			if ( is_array( $cached ) ) {
				return $cached;
			}
			return '' === $cached ? '' : false;
		}

		// Same per-IP resolve budget as the legacy POSTs, charged only
		// when a request would actually go out (the cached hit above is
		// free): a rejection returns before any HTTP and writes no entry
		// (security review O25).
		if ( $this->resolve_budgeted && $this->is_rate_limited( 'resolve', self::RESOLVE_RATE_MAX, MINUTE_IN_SECONDS ) ) {
			return null;
		}

		// An item (track) lookup is only valid WITH its parent feed; a
		// feed guid goes up on its own. $parent === $guid would be a
		// caller mistake, so it degrades to the feed shape.
		$payload = array( 'id' => 'podcast:guid:' . $guid );
		if ( '' !== $parent && $parent !== $guid ) {
			$payload = array(
				'id'     => 'podcast:item:guid:' . $guid,
				'parent' => 'podcast:guid:' . $parent,
			);
		}

		// redirection => 0: never follow a remote redirect (SSRF
		// hardening), same rule as every other outbound call here.
		$response = wp_remote_post( 'https://api.fountain.fm/v1/search/lookup', array(
			'timeout'     => 8,
			'redirection' => 0,
			'headers'     => array(
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
				'User-Agent'   => 'phafe.com-MusicLink/1.10 (' . home_url() . ')',
			),
			'body'        => wp_json_encode( $payload ),
		) );

		if ( is_wp_error( $response ) ) {
			set_transient( $cache_key, '~', self::SOFT_FAIL_CACHE_TTL );
			return false;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 404 === $status ) {
			set_transient( $cache_key, '', self::FAIL_CACHE_TTL );
			return '';
		}
		if ( 200 !== $status ) {
			set_transient( $cache_key, '~', self::SOFT_FAIL_CACHE_TTL );
			return false;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || ! isset( $body['hits'] ) || ! is_array( $body['hits'] ) ) {
			// An undecodable 200 proves nothing (proxy hiccup) - soft.
			set_transient( $cache_key, '~', self::SOFT_FAIL_CACHE_TTL );
			return false;
		}

		// Readable from here on, hit or miss. Match by _guid rather than
		// by position: one feed guid legitimately answers with several
		// hits (SHOW plus one or more ALBUM ids) and the first guid match
		// is what the legacy search path would have taken too - the type
		// then picks the URL prefix via fountain_path_segment().
		foreach ( $body['hits'] as $hit ) {
			if ( ! is_array( $hit ) || ! isset( $hit['_id'], $hit['_guid'] ) || $hit['_guid'] !== $guid ) {
				continue;
			}
			// The docs describe ContentIDs as "{type}:id:{id}"; live
			// lookup responses have carried the bare id. Accept both, and
			// refuse anything outside Fountain's opaque id alphabet so a
			// surprising payload can never reach a URL (p20's rule).
			$id = preg_replace( '/^(show|album|track|episode):id:/', '', (string) $hit['_id'] );
			if ( ! preg_match( '/^[A-Za-z0-9_-]{1,128}$/', $id ) ) {
				set_transient( $cache_key, '~', self::SOFT_FAIL_CACHE_TTL );
				return false;
			}
			$found = array(
				'id'   => $id,
				'type' => isset( $hit['_type'] ) ? strtoupper( (string) $hit['_type'] ) : '',
			);
			set_transient( $cache_key, $found, 30 * DAY_IN_SECONDS );
			return $found;
		}

		set_transient( $cache_key, '', self::FAIL_CACHE_TTL );
		return '';
	}

	/**
	 * The historic resolution path: Fountain's unofficial Server Action
	 * search endpoint. Returns array( 'id' => ..., 'type' => ... ) or
	 * null on any failure - missing config, network error, unexpected
	 * response shape, or no matching hit - so the caller can fall back to
	 * a plain link. Kept as the automatic fallback behind the official
	 * API (see fountain_resolve()); everything below predates that and
	 * behaves exactly as it always has.
	 *
	 * Successes are cached for a long time (30 days) since a release's
	 * Fountain ID never changes once assigned. Failures are cached briefly
	 * (1 hour) so a temporarily stale next-action hash doesn't cause a
	 * repeated slow request on every page view, but recovers automatically
	 * once the hash is fixed.
	 */

	private function fountain_resolve_legacy( $guid, $search_text, $bypass_positives = false ) {
		$next_action = get_option( 'v4v_musiclink_pro_fountain_next_action', '' );
		if ( ! $next_action && defined( 'V4V_MUSICLINK_FOUNTAIN_NEXT_ACTION' ) ) {
			$next_action = V4V_MUSICLINK_FOUNTAIN_NEXT_ACTION; // Optional fallback for advanced users.
		}

		if ( $next_action ) {
			$result = $this->fountain_try_resolve( $guid, $search_text, $next_action, $bypass_positives );
			if ( $result ) {
				return $result;
			}
			if ( $this->last_fountain_hits_parsed ) {
				// The stored id answered with a readable hits payload that
				// simply doesn't contain this guid: the action works and
				// Fountain just doesn't know the release, so there is nothing
				// for self-heal to fix - don't crawl for a new id every 15
				// minutes on a release that can never resolve.
				return null;
			}
		}

		// No stored value, or the stored one is dead (Fountain rotates these
		// ids on every deploy, and a redeploy can leave several of them side
		// by side in the same chunk where only one still works). Probe the
		// detected candidates in scan order and persist the FIRST one that
		// actually answers with a hits payload - never a silent, 404 or
		// unparsable one, or a freshly discovered dead id would be pinned as
		// the stored value and self-heal would re-derive it forever. A miss
		// cached for candidate #1 does not block candidate #2: those caches
		// are keyed per id (see fountain_try_resolve()).
		//
		// Over budget: stop before the self-heal crawl - seed pages plus
		// chunk downloads are the expensive half - as well as before any
		// candidate POSTs. The button falls back to the Fountain search
		// URL this render and retries on a later view; the crawl keeps
		// its own 15-minute throttle regardless (security review O25).
		if ( $this->resolve_budgeted && $this->is_rate_limited( 'resolve', self::RESOLVE_RATE_MAX, MINUTE_IN_SECONDS ) ) {
			return null;
		}

		foreach ( $this->fountain_autodetect_next_actions() as $candidate ) {
			if ( $candidate === $next_action ) {
				continue; // Already tried (and failed) above - don't repeat it.
			}

			$result = $this->fountain_try_resolve( $guid, $search_text, $candidate, $bypass_positives );
			if ( $result ) {
				update_option( 'v4v_musiclink_pro_fountain_next_action', $candidate );
				return $result;
			}

			if ( $this->last_fountain_hits_parsed ) {
				// Live, readable "no match": this id IS a working search
				// action (the release just isn't in Fountain's index), so
				// store it - otherwise the option keeps pointing at a dead id
				// and every later release repeats this whole crawl.
				update_option( 'v4v_musiclink_pro_fountain_next_action', $candidate );
				return null;
			}
		}

		return null;
	}

	/**
	 * A single resolution attempt against Fountain's unofficial search
	 * endpoint using a specific next-action value. Cached per guid+value
	 * pair, so a stale cached failure never survives a next-action change;
	 * how long a miss is remembered depends on how trustworthy it was
	 * (see fountain_negative_cache_ttl()).
	 *
	 * last_fountain_hits_parsed is reset up front so it always describes
	 * THIS attempt: anything that short-circuits before the body is parsed
	 * (a cached miss, a 404, a transport error) leaves it false, which is
	 * what lets fountain_resolve() tell "this id is alive and simply has no
	 * match" from "this id is dead" while probing several candidates.
	 */
	private function fountain_try_resolve( $guid, $search_text, $next_action, $bypass_positives = false ) {
		$this->last_fountain_hits_parsed = false;

		// v5: the cached value is now the whole hit (id + _type), not just
		// the id, so the old v4 entries - which carry no type and would
		// otherwise survive for up to 30 days - are deliberately left
		// behind and re-resolved once each.
		$cache_key = 'fountain_id_pro_v5_' . md5( $guid . '|' . $next_action );
		$cached    = get_transient( $cache_key );
		// O14: a remembered HIT is skipped when there is no row (or the
		// link was blanked), so a Clear or a blank forces the live POST;
		// a remembered miss still answers, so an outage stays cheap.
		if ( false !== $cached && ! ( $bypass_positives && is_array( $cached ) ) ) {
			return $cached ? $cached : null;
		}

		// Same per-IP resolve budget as the Music Index half, charged
		// only when a POST would actually go out (the cached hit above
		// is free): a rejection returns before any HTTP and writes no
		// miss entry, so the window - not the cache - is what remembers
		// it (security review O25). last_fountain_hits_parsed stays
		// false, which the caller reads as "got no answer".
		if ( $this->resolve_budgeted && $this->is_rate_limited( 'resolve', self::RESOLVE_RATE_MAX, MINUTE_IN_SECONDS ) ) {
			return null;
		}

		// redirection => 0: never let a remote host bounce an outbound
		// request elsewhere - WP's default 5 hops would follow an open
		// redirect to arbitrary (e.g. internal) addresses. SSRF hardening.
		//
		// POST target is /search, NOT the site root: searchContent is a
		// page-bound action registered from the search page's own module
		// graph, and since Fountain's restructure a root POST gets an
		// empty application/json {} back instead of results (confirmed
		// live in 2026 - same id, same body, only the path differs),
		// while the same POST to /search returns the hits payload. The
		// headers and body below stay exactly what Fountain's own client
		// sends (the state-tree header is tolerated as-is).
		$response = wp_remote_post( 'https://fountain.fm/search', array(
			'timeout'     => 8,
			'redirection' => 0,
			'headers'     => array(
				'Accept'                 => 'text/x-component',
				'Content-Type'           => 'text/plain;charset=UTF-8',
				'next-action'            => $next_action,
				'next-router-state-tree' => '%5B%22%22%2C%7B%22children%22%3A%5B%22__PAGE__%22%2C%7B%7D%2Cnull%2Cnull%2C0%5D%7D%2Cnull%2Cnull%2C16%5D',
				'Origin'                 => 'https://fountain.fm',
				'Referer'                => 'https://fountain.fm/',
				'Accept-Language'        => 'en-US,en;q=0.8',
				'Sec-Fetch-Dest'         => 'empty',
				'Sec-Fetch-Mode'         => 'cors',
				'Sec-Fetch-Site'         => 'same-origin',
				'Sec-GPC'                => '1',
				'sec-ch-ua'              => '"Not=A?Brand";v="99", "Chromium";v="151"',
				'sec-ch-ua-mobile'       => '?0',
				'sec-ch-ua-platform'     => '"Linux"',
				'User-Agent'             => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/151.0.0.0 Safari/537.36',
			),
			'body' => wp_json_encode( array( $search_text, array() ) ),
		) );

		$this->last_fountain_status = is_wp_error( $response )
			? 0
			: (int) wp_remote_retrieve_response_code( $response );

		$hit = null;
		if ( 200 === $this->last_fountain_status ) {
			$hit = $this->extract_fountain_hit( wp_remote_retrieve_body( $response ), $guid );
			if ( ! $hit && ! $this->last_fountain_hits_parsed ) {
				// A 200 whose body wasn't a readable hits payload is not a
				// trustworthy "no" - treat it like an unreliable failure.
				$this->last_fountain_status = 0;
			}
		}

		if ( ! $hit ) {
			set_transient( $cache_key, '', $this->fountain_negative_cache_ttl() );
			return null;
		}

		set_transient( $cache_key, $hit, 30 * DAY_IN_SECONDS );
		return $hit;
	}

	/**
	 * How long to remember a Fountain resolution miss - the Fountain-side
	 * twin of negative_cache_ttl(), applying the same policy (#8) to
	 * finding a hit:
	 *
	 *   - 404: Fountain doesn't know the next-action id (stale build
	 *     fingerprint after a redeploy). The self-heal path then tries a
	 *     FRESH id, whose attempts are cached under a different key, so
	 *     the long TTL can never block recovery.
	 *   - 200 whose hits payload we could read but which lacks our guid:
	 *     Fountain genuinely has no match for this guid+title pair.
	 *
	 * Both are definitive and keep FAIL_CACHE_TTL. Everything else -
	 * transport failure, 5xx, redirect, or a 200 body we couldn't read -
	 * is unconfirmed and gets SOFT_FAIL_CACHE_TTL, so one blip can't pin
	 * the button to the fallback (a Fountain search for the release) for a
	 * full hour.
	 */
	private function fountain_negative_cache_ttl() {
		return ( 200 === $this->last_fountain_status || 404 === $this->last_fountain_status )
			? self::FAIL_CACHE_TTL
			: self::SOFT_FAIL_CACHE_TTL;
	}

	/**
	 * Best-effort background attempt to discover Fountain's current
	 * "next-action" Server Action IDs by fetching Fountain's search page
	 * AND its homepage, finding same-origin JS chunk URLs, and searching
	 * each for 40-44 character hex strings appearing near the word
	 * "search" (a plausibility filter - minifiers preserve string
	 * literals but mangle variable/function names).
	 *
	 * Returns EVERY candidate the walk below finds as an ordered,
	 * de-duplicated list (chunk order, then file order within a chunk), or
	 * an empty list when nothing was found or the run is throttled.
	 * Fountain publishes several near-"search" ids at once - typically an
	 * older or unrelated action listed first - and rotates them on every
	 * deploy, so a single "first one wins" pick is exactly how a dead id
	 * got stored and re-derived forever (O11). The caller probes the list
	 * in order instead; this function only gathers, and never decides
	 * which id is live.
	 *
	 * The walk is two phases so a self-heal stays as cheap as it was
	 * before O11: phase 1 is the chunks ONLY the search page references
	 * (a handful - that is where the registration lives), walked in full;
	 * phase 2, the homepage's historic first 20, is fallback coverage for
	 * a layout Fountain has not used since 2026 and is only walked when
	 * phase 1 found nothing. Walking phase 2 regardless - it holds the
	 * big framework chunks - would add tens of downloads and megabytes to
	 * a crawl that runs inline in a visitor's page render.
	 *
	 * The search page leads because that is where the registration now
	 * lives: searchContent is bound from chunks ONLY /search references
	 * (verified live in 2026 - there are zero near-"search" candidates
	 * anywhere in the homepage's own chunks), so a homepage-only crawl
	 * can no longer self-heal anything. If Fountain moved the registration
	 * back into a chunk both pages share, phase 1 would come up empty and
	 * phase 2 would pick it up.
	 *
	 * Throttled to at most once per 15 minutes (regardless of outcome) so
	 * a broken detection mechanism doesn't repeatedly hammer fountain.fm
	 * on every page view - a successful detection persists the new value
	 * via update_option() in fountain_resolve() above, so this path is
	 * only ever hit again if something's still wrong after that.
	 */
	private function fountain_autodetect_next_actions() {
		$throttle_key = 'fountain_autodetect_throttle_pro';
		if ( get_transient( $throttle_key ) ) {
			return array();
		}
		set_transient( $throttle_key, true, 15 * MINUTE_IN_SECONDS );

		// Collect same-origin _next chunk URLs from both seed pages.
		// redirection => 0: never let a remote host bounce an outbound
		// request elsewhere - WP's default 5 hops would follow an open
		// redirect to arbitrary (e.g. internal) addresses. SSRF hardening.
		$seed_scripts = array(); // Seed URL => unique trusted chunk URLs on that page.
		foreach ( array( 'https://fountain.fm/search', 'https://fountain.fm/' ) as $seed_url ) {
			$seed_response = wp_remote_get( $seed_url, array(
				'timeout'     => 10,
				'redirection' => 0,
			) );
			if ( is_wp_error( $seed_response ) || 200 !== (int) wp_remote_retrieve_response_code( $seed_response ) ) {
				continue;
			}
			preg_match_all( '/<script[^>]+src=["\']([^"\']+)["\']/i', wp_remote_retrieve_body( $seed_response ), $matches );

			$found = array();
			foreach ( $matches[1] as $src ) {
				// Normalise relative forms first (protocol-relative "//host/x",
				// root-relative "/path") so the check below sees a real URL.
				if ( 0 === strpos( $src, '//' ) ) {
					$src = 'https:' . $src;
				} elseif ( 0 === strpos( $src, '/' ) ) {
					$src = 'https://fountain.fm' . $src;
				}

				// Exact host match (apex or subdomain), HTTPS only. The previous
				// substring check also accepted e.g. https://evil.tld/fountain.fm/_next/x.js,
				// sending this server after whatever such a page declared. The
				// scheme check keeps a cleartext http:// chunk - modifiable in
				// transit - from supplying a next-action value this plugin then
				// persists via update_option().
				$host    = wp_parse_url( $src, PHP_URL_HOST );
				$scheme  = wp_parse_url( $src, PHP_URL_SCHEME );
				$trusted = $scheme && 'https' === strtolower( $scheme )
					&& $host && ( 'fountain.fm' === $host || '.fountain.fm' === substr( $host, -12 ) );

				if ( $trusted && false !== strpos( $src, '_next' ) ) {
					$found[] = $src;
				}
			}
			$seed_scripts[ $seed_url ] = array_values( array_unique( $found ) );
		}
		if ( ! $seed_scripts ) {
			return array();
		}

		// Phase 1: chunks the search page references and the homepage does
		// NOT - that delta is where the action registration lives now.
		// Phase 2: the homepage's historic first 20 as fallback only, and
		// only when phase 1 turned up nothing (see the docblock) - so a
		// routine self-heal downloads the handful of delta chunks and
		// stops instead of re-walking the homepage's big framework bundles.
		// Both caps keep a chunk-storm from turning this into a full-site
		// crawl; the 15-minute throttle bounds it anyway. A failed seed
		// just contributes an empty list, so either page alone still
		// yields a sane scan (homepage-only exactly matches the pre-2026
		// behaviour as a floor).
		$search_scripts = isset( $seed_scripts['https://fountain.fm/search'] )
			? $seed_scripts['https://fountain.fm/search']
			: array();
		$home_scripts   = isset( $seed_scripts['https://fountain.fm/'] )
			? $seed_scripts['https://fountain.fm/']
			: array();

		$candidates = $this->fountain_scan_chunks_for_actions(
			array_slice( array_values( array_diff( $search_scripts, $home_scripts ) ), 0, 20 )
		);

		if ( ! $candidates ) {
			$candidates = $this->fountain_scan_chunks_for_actions( array_slice( $home_scripts, 0, 20 ) );
		}

		return $candidates;
	}

	/**
	 * Walks JS chunk URLs in order and returns every near-"search" hex id
	 * they carry as an ordered, de-duplicated list (a hex seen in two
	 * chunks is listed once, at its first position). A chunk that fails to
	 * fetch simply contributes nothing - one missing chunk must not abort
	 * the walk.
	 */
	private function fountain_scan_chunks_for_actions( $script_urls ) {
		$candidates = array(); // Keyed by hex => order-preserving de-duplication.
		foreach ( $script_urls as $script_url ) {
			$response = wp_remote_get( $script_url, array(
				'timeout'     => 8,
				'redirection' => 0,
			) );
			if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				continue;
			}
			$js = wp_remote_retrieve_body( $response );

			if ( ! preg_match_all( '/[0-9a-f]{40,44}/i', $js, $hex_matches, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			foreach ( $hex_matches[0] as $hex_match ) {
				$hex    = $hex_match[0];
				$offset = $hex_match[1];
				$window = substr( $js, max( 0, $offset - 300 ), 600 );
				if ( false !== stripos( $window, 'search' ) ) {
					$candidates[ $hex ] = true;
				}
			}
		}

		return array_keys( $candidates );
	}

	/**
	 * Parses Fountain's React Server Components wire format looking for
	 * the chunk containing a "hits" array, then returns the _id AND _type
	 * of whichever hit's _guid matches ours, as array( 'id' => ..., 'type'
	 * => ... ). The _type is essential: Fountain serves a different path
	 * prefix per type (see fountain_path_segment()), and guessing it from
	 * the shortcode's own attributes 404s whenever Fountain has filed the
	 * release under the other category.
	 *
	 * IMPORTANT: this chunk is NOT reliably at the start of its own line -
	 * confirmed via live testing that it can be glued directly onto the
	 * end of a preceding text chunk with no newline separator at all
	 * (e.g. "...</p>1:{"hits":[...>). An earlier version of this parser
	 * assumed line-start boundaries and silently failed to find real
	 * matches because of this. Since the hits chunk is reliably the LAST
	 * chunk in the stream, this instead searches for its distinctive
	 * "N:{"hits":" marker anywhere in the body (no line-start assumption)
	 * and takes everything from there to the end as the JSON payload.
	 * Also maintains last_fountain_hits_parsed so
	 * fountain_negative_cache_ttl() can tell a readable (even if empty)
	 * answer from a body we couldn't understand.
	 */
	private function extract_fountain_hit( $raw_body, $target_guid ) {
		$this->last_fountain_hits_parsed = false;
		if ( ! preg_match( '/\d+:(\{"hits":.*)/s', (string) $raw_body, $matches ) ) {
			return null;
		}
		$decoded = json_decode( trim( $matches[1] ), true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['hits'] ) || ! is_array( $decoded['hits'] ) ) {
			return null;
		}
		// Past this point the answer is readable even if empty: a hits
		// array without our guid is a trustworthy "no match".
		$this->last_fountain_hits_parsed = true;
		foreach ( $decoded['hits'] as $hit ) {
			if ( isset( $hit['_guid'], $hit['_id'] ) && $hit['_guid'] === $target_guid ) {
				return array(
					'id'   => $hit['_id'],
					'type' => isset( $hit['_type'] ) ? (string) $hit['_type'] : '',
				);
			}
		}
		return null;
	}

	/**
	 * The fountain.fm path prefix for a resolved hit.
	 *
	 * Fountain serves the SAME opaque id under four different prefixes,
	 * chosen by how IT has filed the release - not by anything the
	 * shortcode knows. Music ingested normally is TRACK/ALBUM, but a
	 * release Fountain has categorised as a podcast is EPISODE/SHOW (this
	 * happens to real music releases, e.g. an album Fountain ingested via
	 * an RSS feed). The wrong prefix always renders Fountain's client-side
	 * 404 - the response is still HTTP 200, so the status code cannot be
	 * used to detect it.
	 *
	 * The type therefore decides the prefix. Only when Fountain omits a
	 * type we recognise do we fall back to the historic guess - whether
	 * the shortcode supplied a track guid - which preserves the previous
	 * behaviour rather than degrading to a generic fallback.
	 *
	 * @param array $hit      Resolution result from extract_fountain_hit().
	 * @param bool  $has_track Whether the shortcode carried track data (fallback only).
	 */
	private function fountain_path_segment( $hit, $has_track ) {
		$by_type = array(
			'TRACK'   => 'track',
			'ALBUM'   => 'album',
			'EPISODE' => 'episode',
			'SHOW'    => 'show',
		);

		$type = isset( $hit['type'] ) ? strtoupper( (string) $hit['type'] ) : '';
		if ( isset( $by_type[ $type ] ) ) {
			return $by_type[ $type ];
		}

		return $has_track ? 'track' : 'album';
	}

	/**
	 * The Fountain id for a track guid, read from an album page's own
	 * embedded payload - the deterministic fallback for a release whose
	 * track Fountain's SEARCH index omits while its album page still
	 * lists it (live-confirmed 2026-10-12: searchContent returns no
	 * TRACK hit for a guid the album page carries).
	 *
	 * Fountain renders album pages with a "tracks" array whose entries
	 * are {"_id":...,"_guid":...,"_type":"TRACK"} - the _id immediately
	 * precedes the _guid, so matching that exact shape pins the entry
	 * and can never be fooled by the guid appearing elsewhere on the
	 * page (artist:guid tags, image URLs, etc.).
	 *
	 * @param string $raw_body  Raw album-page HTML (escaped RSC payload and all).
	 * @param string $track_guid Guid being resolved.
	 * @return string|null The Fountain id, or null when absent/unparseable.
	 */
	private function fountain_track_id_from_album_page( $raw_body, $track_guid ) {
		if ( ! is_string( $raw_body ) || ! is_string( $track_guid ) || '' === $track_guid ) {
			return null;
		}

		// The page embeds the payload as an escaped JS string, so the
		// entry shape arrives with LITERAL backslash-quote pairs:
		// \"_id\":\"...\",\"_guid\":\"...\". preg_quote the exact byte
		// sequences so the backslashes are matched, not treated as
		// regex escapes. The id charset is Fountain's opaque
		// base64url-style alphabet, enforced by the capture itself.
		$pattern = '/'
			. preg_quote( '\\"_id\\":\\"', '/' )
			. '([A-Za-z0-9_-]+)'
			. preg_quote( '\",\\"_guid\\":\\"', '/' )
			. preg_quote( $track_guid, '/' )
			. preg_quote( '\\"', '/' )
			. '/';
		if ( preg_match( $pattern, $raw_body, $matches ) ) {
			return $matches[1];
		}

		return null;
	}

	/**
	 * Resolves a track guid through its ALBUM's Fountain page when the
	 * search action has definitively no match for it. One GET of the
	 * album page (whose Fountain id is normally already cached from the
	 * album-level resolve), parsed for the track's own entry.
	 *
	 * Misses are negative-cached per album/track pair for FAIL_CACHE_TTL
	 * so an unlisted track costs one GET per hour at worst; successes
	 * need no transient here because the caller stores the deep link on
	 * the cache row, which short-circuits this path entirely from then
	 * on. Charged to the same per-IP resolve budget as the search POSTs
	 * (security review O25), and only ever called after a DEFINITIVE
	 * search miss - a transport failure or stale next-action must not
	 * spend an extra GET on a page that would answer the same way.
	 *
	 * @param string $album_fountain_id Fountain id of the ALBUM (not a guid).
	 * @param string $track_guid        Track guid to find on that page.
	 * @return string|null Fountain track id, or null on any miss.
	 */
	private function fountain_track_via_album_page( $album_fountain_id, $track_guid ) {
		// Ids are Fountain's opaque tokens; anything else never reaches
		// the URL (belt-and-braces beside rawurlencode below).
		if ( ! is_string( $album_fountain_id ) || ! preg_match( '/^[A-Za-z0-9_-]{1,128}$/', $album_fountain_id ) ) {
			return null;
		}

		$cache_key = 'fountain_albumpage_pro_v1_' . md5( $album_fountain_id . '|' . $track_guid );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return $cached ? $cached : null;
		}

		if ( $this->resolve_budgeted && $this->is_rate_limited( 'resolve', self::RESOLVE_RATE_MAX, MINUTE_IN_SECONDS ) ) {
			return null;
		}

		// Same SSRF hardening as every other outbound call: fixed host,
		// no redirects followed.
		$response = wp_remote_get( 'https://fountain.fm/album/' . rawurlencode( $album_fountain_id ), array(
			'timeout'     => 8,
			'redirection' => 0,
			'user-agent'  => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/151.0.0.0 Safari/537.36',
		) );

		$fetched = ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response );
		$id      = $fetched
			? $this->fountain_track_id_from_album_page( wp_remote_retrieve_body( $response ), $track_guid )
			: null;

		if ( ! $id ) {
			// TTL from THIS request's outcome, not last_fountain_status
			// (which still describes the search POST that led here): a
			// fetched page without the track is definitive, a transport
			// failure is unconfirmed - same policy as the search misses.
			set_transient(
				$cache_key,
				'',
				$fetched ? self::FAIL_CACHE_TTL : self::SOFT_FAIL_CACHE_TTL
			);
			return null;
		}

		return $id;
	}

	/**
	 * GET /v1/feeds/{feedGuid} - album/feed-level metadata: title and
	 * artist, served from the cache row (stale-while-revalidate):
	 *
	 *  1. Row has MI data and mi_updated_at is within
	 *     mi_refresh_interval()  -> serve, no HTTP.
	 *  2. Row has MI data but is stale (or mi_updated_at IS NULL) ->
	 *     serve it immediately, then queue a background pull - only when
	 *     the render gate allows, no failure is being remembered and no
	 *     attempt is already in flight (see queue_mi_refresh()).
	 *  3. Row has no MI data at all -> the old blocking miss path:
	 *     negative-transient check, fetch, record onto the row (or
	 *     remember the failure per negative_cache_ttl()).
	 *
	 * Branch 3 is NOT gated: the search box, the log beacons and the og:
	 * preview all need titles to do their job, and filling an absent row
	 * costs the same API traffic the old transient fill did. Only branch
	 * 2's queueing is render-only. Rows are never evicted: stale data
	 * keeps serving at any age, so a Music Index outage cannot turn an
	 * already-seen release into "Album/Song not found".
	 */
	private function mi_get_feed( $feed_guid ) {
		$row = $this->cache_get_row( $feed_guid, '' );

		if ( ! $row || ! $this->row_has_mi( $row ) ) {
			return $this->mi_fetch_and_record( 'feed', $feed_guid, '' );
		}

		if ( ! $this->row_mi_is_fresh( $row ) ) {
			$this->queue_mi_refresh( 'feed', $feed_guid, '' );
		}

		return array(
			'title'       => $row->album_title,
			'artist'      => $row->artist,
			'image'       => $row->image_url,
			// Missing on a row written before the column existed (the
			// backfill fills it in on the next view) - never fatal.
			'description' => isset( $row->description ) ? (string) $row->description : '',
		);
	}

	/**
	 * GET /v1/feeds/{feedGuid}/tracks/{trackGuid} - track-level metadata:
	 * track title, its parent album title, and artist. Same three-branch
	 * cache contract as mi_get_feed(); see the docblock there.
	 */
	private function mi_get_track( $feed_guid, $track_guid ) {
		$row = $this->cache_get_row( $feed_guid, $track_guid );

		if ( ! $row || ! $this->row_has_mi( $row ) ) {
			return $this->mi_fetch_and_record( 'track', $feed_guid, $track_guid );
		}

		if ( ! $this->row_mi_is_fresh( $row ) ) {
			$this->queue_mi_refresh( 'track', $feed_guid, $track_guid );
		}

		return array(
			'title'       => $row->track_title,
			'album_title' => $row->album_title,
			'artist'      => $row->artist,
			'image'       => $row->image_url,
			'description' => isset( $row->description ) ? (string) $row->description : '',
		);
	}

	/**
	 * Branch 3: no cached MI data for this pair at all - fetch it now
	 * (blocking, exactly like the old transient miss path) and record it
	 * on the row. Deliberately not gated (see mi_get_feed()).
	 *
	 * Returns the parsed result array, or null when the lookup failed -
	 * in which case the failure is remembered per negative_cache_ttl()
	 * and the row is left untouched.
	 */
	private function mi_fetch_and_record( $kind, $album, $track ) {
		$result = ( 'feed' === $kind )
			? $this->mi_fetch_feed( $album )
			: $this->mi_fetch_track( $album, $track );

		if ( null === $result ) {
			return null;
		}

		$this->mi_store_mi_fields( $kind, $album, $track, $result );

		return $result;
	}

	/**
	 * The fetch half of the feed lookup: negative-transient check, API
	 * call, parse. Shared by branch 3 and the background pull so the two
	 * can never drift. On a miss (definitive or not) the failure is
	 * remembered under the key branch 3 checks, for however long
	 * negative_cache_ttl() says it deserves.
	 */
	private function mi_fetch_feed( $feed_guid ) {
		$negative_key = $this->mi_negative_key( 'feed', $feed_guid, '' );

		if ( false !== get_transient( $negative_key ) ) {
			return null;
		}

		// Charge the attempt itself, after the remembered-miss short
		// circuit so cached misses stay free: over budget means no HTTP
		// and - deliberately - no negative entry, so nothing is
		// remembered against the guid beyond the window and a retry
		// resolves normally once the budget frees (rejected requests
		// never advance the counter). Only the visitor-driven paths set
		// $resolve_budgeted - see the property docblock.
		if ( $this->resolve_budgeted && $this->is_rate_limited( 'resolve', self::RESOLVE_RATE_MAX, MINUTE_IN_SECONDS ) ) {
			return null;
		}

		$body = $this->mi_api_get( '/feeds/' . rawurlencode( $feed_guid ) );

		if ( empty( $body['data']['title'] ) ) {
			set_transient( $negative_key, array(), $this->negative_cache_ttl() );
			return null;
		}

		return array(
			'title'       => $body['data']['title'],
			'artist'      => isset( $body['data']['release_artist'] ) ? $body['data']['release_artist'] : '',
			'image'       => isset( $body['data']['image_url'] ) ? $body['data']['image_url'] : '',
			// The release's own blurb (RSS description). Plain text more
			// often than not, but sometimes markup - never printed raw,
			// see render_html().
			'description' => isset( $body['data']['description'] ) ? $body['data']['description'] : '',
		);
	}

	/**
	 * The fetch half of the track lookup - see mi_fetch_feed().
	 */
	private function mi_fetch_track( $feed_guid, $track_guid ) {
		$negative_key = $this->mi_negative_key( 'track', $feed_guid, $track_guid );

		if ( false !== get_transient( $negative_key ) ) {
			return null;
		}

		// Same per-IP resolve budget as the feed half - see there.
		if ( $this->resolve_budgeted && $this->is_rate_limited( 'resolve', self::RESOLVE_RATE_MAX, MINUTE_IN_SECONDS ) ) {
			return null;
		}

		$body = $this->mi_api_get( '/feeds/' . rawurlencode( $feed_guid ) . '/tracks/' . rawurlencode( $track_guid ) );

		if ( empty( $body['data']['title'] ) ) {
			set_transient( $negative_key, array(), $this->negative_cache_ttl() );
			return null;
		}

		$data = $body['data'];

		return array(
			'title'       => $data['title'],
			'album_title' => isset( $data['feed_title'] ) ? $data['feed_title'] : '',
			'artist'      => ! empty( $data['track_artist'] ) ? $data['track_artist'] : ( isset( $data['release_artist'] ) ? $data['release_artist'] : '' ),
			'image'       => isset( $data['image_url'] ) ? $data['image_url'] : '',
			'description' => isset( $data['description'] ) ? $data['description'] : '',
		);
	}

	/**
	 * Writes freshly fetched MI data onto the cache row: the MI columns
	 * plus mi_updated_at, and NOTHING else - fountain_url and
	 * fountain_updated_at are owned by the link path and are never
	 * touched here (the ON DUPLICATE KEY UPDATE lists only MI columns).
	 * A successful pull with no artwork still stamps mi_updated_at, so a
	 * legitimately empty image_url never re-pulls.
	 */
	private function mi_store_mi_fields( $kind, $album, $track, $result ) {
		global $wpdb;
		$table = $this->cache_table();
		$hash  = $this->cache_row_hash( $album, $track );

		if ( 'feed' === $kind ) {
			$album_title = $result['title'];
			$track_title = '';
		} else {
			$album_title = isset( $result['album_title'] ) ? $result['album_title'] : '';
			$track_title = $result['title'];
		}

		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table}
					(lookup_hash, album_guid, track_guid, album_title, track_title, artist, image_url, description, fountain_url, fountain_updated_at, mi_updated_at)
				VALUES (%s, %s, %s, %s, %s, %s, %s, %s, '', %s, %s)
				ON DUPLICATE KEY UPDATE
					album_title = VALUES(album_title),
					track_title = VALUES(track_title),
					artist = VALUES(artist),
					image_url = VALUES(image_url),
					description = VALUES(description),
					mi_updated_at = VALUES(mi_updated_at)",
				$hash,
				$album,
				$track,
				$album_title,
				$track_title,
				isset( $result['artist'] ) ? $result['artist'] : '',
				isset( $result['image'] ) ? $result['image'] : '',
				isset( $result['description'] ) ? $result['description'] : '',
				current_time( 'mysql' ),
				current_time( 'mysql' )
			)
		);

		unset( $this->row_memo[ $hash ] );
	}

	/**
	 * The transient key a failed MI lookup is remembered under - the key
	 * branch 3 and the background pull both check first. Unchanged
	 * formula from the old positive/negative shared key (the `_pro_`
	 * keeps this plugin's misses in their own keyspace): the positives
	 * have moved to the cache table, so this key only ever holds
	 * remembered misses.
	 */
	private function mi_negative_key( $kind, $album, $track ) {
		return 'feed' === $kind
			? 'mi_feed_pro_v' . self::CACHE_SCHEMA_VERSION . '_' . md5( $album )
			: 'mi_track_pro_v' . self::CACHE_SCHEMA_VERSION . '_' . md5( $album . '|' . $track );
	}

	/**
	 * Whether a cache row carries Music Index data worth serving. A
	 * migrated row counts (its copied titles are real data even though
	 * mi_updated_at is still NULL - which is exactly why a NULL stamp is
	 * always refresh-eligible).
	 */
	private function row_has_mi( $row ) {
		return ( null !== $row->mi_updated_at && '' !== $row->mi_updated_at )
			|| '' !== $row->album_title
			|| '' !== $row->track_title
			|| '' !== $row->artist
			|| '' !== $row->image_url;
	}

	/**
	 * Whether the row's MI half is within the admin-set refresh interval
	 * (mi_refresh_interval()). NULL/empty/unparsable mi_updated_at is
	 * always stale. Both sides of the comparison are site-local
	 * 'Y-m-d H:i:s' strings: mi_updated_at is stamped with
	 * current_time('mysql'), and the cutoff is "now - interval" in GMT
	 * converted the same way, so no timezone conversion can skew the
	 * window. A freshly-stamped row may still come back false exactly once
	 * when it predates the description column - see DESC_BACKFILL_OPTION.
	 */
	private function row_mi_is_fresh( $row ) {
		if ( empty( $row->mi_updated_at ) ) {
			return false;
		}

		$cutoff = get_date_from_gmt( gmdate( 'Y-m-d H:i:s', time() - $this->mi_refresh_interval() ) );

		if ( (string) $row->mi_updated_at < $cutoff ) {
			return false;
		}

		// One-time description backfill: a row that predates the column
		// was refreshed within the interval yet has nothing to show
		// behind the details toggle. Pull it once - the refresh re-stamps
		// mi_updated_at past DESC_BACKFILL_OPTION, so a release that
		// simply has no description is never pulled for this again.
		$backfill_before = get_option( self::DESC_BACKFILL_OPTION );
		$description     = isset( $row->description ) ? (string) $row->description : '';

		if ( $backfill_before && '' === $description ) {
			return (string) $row->mi_updated_at >= (string) $backfill_before;
		}

		return true;
	}

	/**
	 * The admin-configured MI refresh interval in seconds: option
	 * (hours), 0/missing/unset falling back to the 12-hour default,
	 * clamped to 1..720 (1 hour .. 30 days). Refresh-only: it decides
	 * when a background pull is queued, never when a row is dropped.
	 */
	private function mi_refresh_interval() {
		$hours = (int) get_option( 'v4v_musiclink_pro_mi_refresh_hours', self::MI_REFRESH_DEFAULT_HOURS );

		return min( max( $hours, 1 ), 720 ) * HOUR_IN_SECONDS;
	}

	/**
	 * Queue a background Music Index pull for a stale row (branch 2 of
	 * mi_get_feed()/mi_get_track()). Default-deny: the $mi_refresh_allowed
	 * gate means only render() can ever get here - the search box, the
	 * log beacons and the og: preview cannot trigger a refresh. The
	 * per-row attempt marker keeps concurrent renders of the same stale
	 * row from stacking pulls, and expires after a minute so a hard-killed
	 * attempt self-heals on the next allowed render.
	 */
	private function queue_mi_refresh( $kind, $album, $track ) {
		if ( ! $this->mi_refresh_allowed ) {
			return;
		}

		$hash         = $this->cache_row_hash( $album, $track );
		$marker       = 'v4v_musiclink_pro_mi_attempt_' . md5( $hash );
		$negative_key = $this->mi_negative_key( $kind, $album, $track );

		// A remembered failure, or an attempt already in flight: this row
		// is spoken for - do nothing. (The failure transient holds an
		// empty array, so the check is "is set", never "is truthy".)
		if ( false !== get_transient( $negative_key ) ) {
			return;
		}
		if ( get_transient( $marker ) ) {
			return;
		}

		$this->mi_refresh_pending[ $hash ] = array(
			'kind'  => $kind,
			'album' => $album,
			'track' => $track,
		);

		set_transient( $marker, 1, MINUTE_IN_SECONDS );
	}

	/**
	 * Runs the queued background pulls on the shutdown hook (priority 10,
	 * so WordPress's own wp_ob_end_flush_all at priority 1 has already
	 * sent the page). No cron, no queue option, no server config:
	 * ignore_user_abort() plus fastcgi_finish_request() when available
	 * close the response first, then one short Music Index GET completes
	 * per stale row. If PHP dies mid-pull the row simply stays stale,
	 * keeps serving, and the next allowed render retries (the attempt
	 * marker expires after a minute).
	 */
	public function run_queued_mi_refresh() {
		// Shutdown runs inside the request that may have enabled the
		// resolve budget (render / og above), but a queued background
		// pull is already bounded - one attempt per row per minute - and
		// must keep working while the site is busy, so it never spends
		// it (security review O25).
		$this->resolve_budgeted = false;

		if ( empty( $this->mi_refresh_pending ) ) {
			return;
		}

		ignore_user_abort( true );
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}

		$pending                  = $this->mi_refresh_pending;
		$this->mi_refresh_pending = array();

		foreach ( $pending as $item ) {
			$kind  = $item['kind'];
			$album = $item['album'];
			$track = $item['track'];
			$hash  = $this->cache_row_hash( $album, $track );

			// A failure remembered since the queue was taken: skip; the
			// row's next view re-queues once that transient expires.
			if ( false !== get_transient( $this->mi_negative_key( $kind, $album, $track ) ) ) {
				continue;
			}

			// Re-read the row straight from the database (the memo may
			// predate this request's end): gone, or already refreshed by
			// a concurrent request, means there is nothing to do.
			global $wpdb;
			$row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT * FROM ' . $this->cache_table() . ' WHERE lookup_hash = %s LIMIT 1',
					$hash
				)
			);
			if ( ! $row || $this->row_mi_is_fresh( $row ) ) {
				continue;
			}
			unset( $this->row_memo[ $hash ] );

			// The shared fetch half; a failure sets the negative
			// transient (via negative_cache_ttl()) and leaves the row
			// stale - the same contract branch 3 has.
			$result = ( 'feed' === $kind )
				? $this->mi_fetch_feed( $album )
				: $this->mi_fetch_track( $album, $track );

			if ( null !== $result ) {
				$this->mi_store_mi_fields( $kind, $album, $track, $result );
			}
		}
	}

	/**
	 * How long a failed lookup may be remembered as "not found".
	 *
	 * A definitive answer - HTTP 404, or a 200 whose payload simply lacks
	 * the title - proves the guid doesn't resolve, so it earns the full
	 * FAIL_CACHE_TTL. Anything else (timeout, DNS, 5xx, redirect,
	 * undecodable body) says nothing about the guid itself. Caching *that*
	 * for an hour is what made a brief Music Index outage keep rendering
	 * "Album/Song not found" long after the API recovered: the negative
	 * transient short-circuited every retry, and the one plugin could show
	 * a stale success from its own separate keyspace while the other kept
	 * serving the recorded failure. Unconfirmed failures get only
	 * SOFT_FAIL_CACHE_TTL - enough to spare a struggling API a retry storm,
	 * little enough to self-heal almost immediately.
	 */
	private function negative_cache_ttl() {
		return ( 200 === $this->last_mi_status || 404 === $this->last_mi_status )
			? self::FAIL_CACHE_TTL
			: self::SOFT_FAIL_CACHE_TTL;
	}

	/**
	 * Low-level GET against the Music Index API. Returns the decoded
	 * response body as an array, or null on any failure (network error,
	 * non-200 response, bad JSON). No authentication required. Records the
	 * outcome's HTTP status in $last_mi_status (0 = unreliable: transport
	 * error or undecodable body) so callers can pick the right negative
	 * cache TTL - see negative_cache_ttl().
	 */
	private function mi_api_get( $path ) {
		$url = self::MI_API_BASE . $path;

		// redirection => 0: never let a remote host bounce an outbound
		// request elsewhere - WP's default 5 hops would follow an open
		// redirect to arbitrary (e.g. internal) addresses. SSRF hardening.
		$response = wp_remote_get( $url, array(
			'timeout'     => 8,
			'redirection' => 0,
			'headers'     => array(
				'User-Agent' => 'phafe.com-MusicLink/1.10 (' . home_url() . ')',
			),
		) );

		if ( is_wp_error( $response ) ) {
			$this->last_mi_status = 0;
			return null;
		}

		$this->last_mi_status = (int) wp_remote_retrieve_response_code( $response );

		if ( 200 !== $this->last_mi_status ) {
			return null;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) ) {
			// A 200 we can't parse proves nothing either - don't let a
			// transient proxy error be remembered as a missing guid.
			$this->last_mi_status = 0;
			return null;
		}
		return $body;
	}

	private function render_html( $links, $has_track, $album_title, $track_title, $artist, $art_url, $show_header = true, $album_guid = '', $track_guid = '', $description = '' ) {
		$heading = $has_track
			? __( 'Listen to this track:', 'v4v-musiclink-pro' )
			: __( 'Listen to this album:', 'v4v-musiclink-pro' );

		$title_line = $has_track && $track_title
			? sprintf( '"%s" from %s', $track_title, $album_title )
			: $album_title;

		$current_url = $this->musiclink_canonical_url();

		ob_start();
		?>
		<?php
		// data-post feeds the search pick's short-link mint: the search
		// page has no Share button to read the page id from, and the mint
		// endpoint needs a published page holding the shortcode. Same
		// get_the_ID() the Share button below uses; 0 = no post context,
		// which the JS treats as "long URL only".
		?>
		<div class="v4v-musiclink-pro" data-album="<?php echo esc_attr( $album_guid ); ?>" data-track="<?php echo esc_attr( $track_guid ); ?>" data-post="<?php echo esc_attr( (string) (int) get_the_ID() ); ?>">
			<?php if ( $show_header && ( $title_line || $art_url ) ) : ?>
				<div class="v4v-musiclink-pro-header">
					<div class="v4v-musiclink-pro-info">
						<?php if ( $title_line ) : ?>
							<h1 class="v4v-musiclink-pro-title"><?php echo esc_html( $title_line ); ?></h1>
						<?php endif; ?>
						<?php if ( $artist ) : ?>
							<p class="v4v-musiclink-pro-artist"><?php echo esc_html( sprintf( __( 'by %s', 'v4v-musiclink-pro' ), $artist ) ); ?></p>
						<?php endif; ?>
					</div>
					<?php if ( $art_url ) : ?>
						<img
							class="v4v-musiclink-pro-art"
							src="<?php echo esc_url( $art_url ); ?>"
							alt="<?php echo esc_attr( $title_line ? $title_line : __( 'Album art', 'v4v-musiclink-pro' ) ); ?>"
							loading="lazy"
						/>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<?php
			// The release's own description, hidden behind the toggle
			// button that sits beside Share. No description means no
			// button and no panel - there would be nothing to reveal.
			$details_text = trim( (string) $description );
			$has_details  = '' !== $details_text;
			$details_id   = 'v4v-musiclink-pro-details-' . substr( md5( $album_guid . '|' . $track_guid ), 0, 8 );
			?>
			<p class="v4v-musiclink-pro-share">
				<button type="button" class="v4v-musiclink-pro-share-btn" data-url="<?php echo esc_url( $current_url ); ?>" data-post="<?php echo esc_attr( (string) (int) get_the_ID() ); ?>">
					<span aria-hidden="true">🔗</span>
					<span class="v4v-musiclink-pro-share-label"><?php esc_html_e( 'Share', 'v4v-musiclink-pro' ); ?></span>
				</button>
				<?php if ( $has_details ) : ?>
					<button
						type="button"
						class="v4v-musiclink-pro-details-btn"
						aria-expanded="false"
						aria-controls="<?php echo esc_attr( $details_id ); ?>"
						data-show="<?php esc_attr_e( 'Show details', 'v4v-musiclink-pro' ); ?>"
						data-hide="<?php esc_attr_e( 'Hide details', 'v4v-musiclink-pro' ); ?>"
					>
						<span class="v4v-musiclink-pro-details-label"><?php esc_html_e( 'Show details', 'v4v-musiclink-pro' ); ?></span>
						<span class="v4v-musiclink-pro-details-arrow" aria-hidden="true"><svg viewBox="0 0 12 8" focusable="false"><path d="M1 1.5 L6 6.5 L11 1.5" /></svg></span>
					</button>
				<?php endif; ?>
			</p>

			<?php if ( $has_details ) : ?>
				<div class="v4v-musiclink-pro-details" id="<?php echo esc_attr( $details_id ); ?>" hidden>
					<?php echo wp_kses( wpautop( $details_text ), self::DETAILS_ALLOWED_HTML ); ?>
				</div>
			<?php endif; ?>

			<p class="v4v-musiclink-pro-heading"><?php echo esc_html( $heading ); ?></p>
			<?php if ( empty( $links ) ) : ?>
				<p class="v4v-musiclink-pro-error"><?php esc_html_e( 'No music apps are currently enabled - check Settings > V4V MusicLink.', 'v4v-musiclink-pro' ); ?></p>
			<?php else :
				$random_order = (bool) get_option( 'v4v_musiclink_pro_random_app_order', false ) && count( $links ) > 1;
			?>
				<ul class="v4v-musiclink-pro-list"<?php echo $random_order ? ' data-v4v-shuffle="1"' : ''; ?>>
					<?php foreach ( $links as $slug => $link ) : ?>
						<?php $icon_bg = $this->app_icon_bg( $slug ); ?>
						<li class="v4v-musiclink-pro-item v4v-musiclink-pro-<?php echo esc_attr( $slug ); ?>" data-app="<?php echo esc_attr( $slug ); ?>">
							<a href="<?php echo esc_url( $link['url'] ); ?>" target="_blank" rel="noopener noreferrer">
								<img
									class="v4v-musiclink-pro-icon"
									src="<?php echo esc_url( $link['icon_url'] ); ?>"
									alt=""
									width="40"
									height="40"
									loading="lazy"
									<?php if ( '' !== $icon_bg ) : ?>
									style="background-color: <?php echo esc_attr( $icon_bg ); ?>"
									<?php endif; ?>
								/>
								<span><?php echo esc_html( $link['label'] ); ?></span>
							</a>
						</li>
					<?php endforeach; ?>
				</ul>
				<?php if ( $random_order ) : ?>
					<script>
					(function () {
						var lists = document.querySelectorAll( '[data-v4v-shuffle="1"]' );
						for ( var i = 0; i < lists.length; i++ ) {
							var ul = lists[ i ];
							var items = Array.prototype.slice.call( ul.children );
							for ( var j = items.length - 1; j > 0; j-- ) {
								var k = Math.floor( Math.random() * ( j + 1 ) );
								var tmp = items[ j ];
								items[ j ] = items[ k ];
								items[ k ] = tmp;
							}
							for ( var n = 0; n < items.length; n++ ) {
								ul.appendChild( items[ n ] );
							}
							ul.setAttribute( 'data-v4v-shuffle', '0' );
						}
					})();
					</script>
				<?php endif; ?>
			<?php endif; ?>

			<p class="v4v-musiclink-pro-footer">
				<?php esc_html_e( 'Generated by', 'v4v-musiclink-pro' ); ?>
				<a href="https://phafe.com/musiclink"><?php esc_html_e( 'V4V MusicLink', 'v4v-musiclink-pro' ); ?></a>.
				<?php esc_html_e( 'Powered by', 'v4v-musiclink-pro' ); ?>
				<a href="https://musicindex.org">MusicIndex.org</a>
			</p>
		</div>

		<div class="v4v-musiclink-pro-modal-overlay" id="v4v-musiclink-pro-fountain-modal">
			<div class="v4v-musiclink-pro-modal" role="dialog" aria-modal="true">
				<p class="v4v-musiclink-pro-modal-message"><?php esc_html_e( 'Unable to generate Fountain.fm link for this release.', 'v4v-musiclink-pro' ); ?></p>
				<p class="v4v-musiclink-pro-modal-message"><?php esc_html_e( 'Please use Fountain\'s search.', 'v4v-musiclink-pro' ); ?></p>
				<div class="v4v-musiclink-pro-modal-actions">
					<button type="button" class="v4v-musiclink-pro-modal-btn v4v-musiclink-pro-modal-cancel"><?php esc_html_e( 'Cancel', 'v4v-musiclink-pro' ); ?></button>
					<button type="button" class="v4v-musiclink-pro-modal-btn v4v-musiclink-pro-modal-ok"><?php esc_html_e( 'OK', 'v4v-musiclink-pro' ); ?></button>
				</div>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}
}

/**
 * Draws the composed link-preview cards (O30 phase 2): a 1200x630 wide card
 * (cover left, title/artist/album/call-to-action/address right) and a
 * 1200x1200 square variant (cover on top, text below), as JPEG bytes (about
 * 120-150 KB; PNG of the blurred art ran 300-440 KB, over what some messaging
 * apps will fetch for a preview).
 *
 * Pure GD - no WordPress calls - so it can be exercised on its own. The
 * caller (V4V_Music_Link_Resolver_Pro::maybe_compose_cards()) owns fetching
 * the cover, the upload directory, caching, budgets and failure memory.
 *
 * Text is drawn with an embedded, subset copy of the Inter typeface (below)
 * written to a file on first use, because GD can only draw text from a font
 * FILE and this plugin is a single file that cannot rely on a download. The
 * subset holds Basic Latin, Latin-1, Latin Extended-A and common punctuation
 * only: text_supported() reports whether every character is covered, and the
 * caller falls back to the plain cover image when it is not, rather than
 * ever drawing empty "missing glyph" boxes.
 *
 * Inter font software:
 * Copyright 2016-2023 The Inter Project Authors (https://github.com/rsms/inter)
 * Licensed under the SIL Open Font License, Version 1.1 (OFL-1.1), reproduced
 * in full at the end of this class. The embedded files are an unmodified-outline
 * subset (glyphs removed only) and use the original family name, which the
 * license does not reserve.
 */
class V4V_Music_Link_Resolver_Pro_Card {

	/** Bump to regenerate every cached card (layout or wording change). */
	const CARD_SCHEMA = 1;

	const WIDE_W   = 1200;
	const WIDE_H   = 630;
	const SQUARE_S = 1200;

	/**
	 * Whether this PHP's GD can draw the cards at all (FreeType text plus a
	 * JPEG encoder and an image decoder).
	 */
	public static function available() {
		return function_exists( 'imagecreatetruecolor' )
			&& function_exists( 'imagettftext' )
			&& function_exists( 'imagettfbbox' )
			&& function_exists( 'imagecreatefromstring' )
			&& function_exists( 'imagejpeg' );
	}

	/**
	 * True when every character of $text is in the embedded font subset.
	 */
	public static function text_supported( $text ) {
		return 1 === preg_match( '/^[\x{20}-\x{7E}\x{A0}-\x{17F}\x{2010}-\x{2015}\x{2018}-\x{201E}\x{2022}\x{2026}\x{20AC}\x{2122}]*$/u', (string) $text );
	}

	/**
	 * Path of the embedded font for $weight ('regular' or 'bold') inside
	 * $dir, writing it first when missing or the wrong size. Empty string
	 * when it cannot be written.
	 */
	public static function font_file( $dir, $weight ) {
		$weight = 'bold' === $weight ? 'bold' : 'regular';
		$path   = rtrim( $dir, '/\\' ) . '/inter-' . $weight . '-sub1.otf';
		$data   = base64_decode( preg_replace( '/\s+/', '', 'bold' === $weight ? self::font_bold_b64() : self::font_regular_b64() ) );

		if ( ! is_file( $path ) || filesize( $path ) !== strlen( $data ) ) {
			$tmp = $path . '.' . substr( md5( uniqid( '', true ) ), 0, 8 ) . '.tmp';
			if ( false === @file_put_contents( $tmp, $data ) ) {
				return '';
			}
			if ( ! @rename( $tmp, $path ) ) {
				@unlink( $tmp );
				return is_file( $path ) ? $path : '';
			}
		}

		return $path;
	}

	/**
	 * Renders one card.
	 *
	 * @param resource|GdImage $cover  Decoded cover art.
	 * @param array            $spec   label, title, artist, album (may be ''), cta, url.
	 * @param string           $layout 'wide' or 'square'.
	 * @param array            $fonts  'regular' and 'bold' font file paths.
	 * @return string JPEG bytes, or '' on failure.
	 */
	public static function render( $cover, $spec, $layout, $fonts ) {
		$src_w = imagesx( $cover );
		$src_h = imagesy( $cover );
		if ( $src_w < 1 || $src_h < 1 ) {
			return '';
		}

		$square = ( 'square' === $layout );
		$w      = $square ? self::SQUARE_S : self::WIDE_W;
		$h      = $square ? self::SQUARE_S : self::WIDE_H;

		$im = imagecreatetruecolor( $w, $h );
		if ( ! $im ) {
			return '';
		}
		imagealphablending( $im, true );
		imagefilledrectangle( $im, 0, 0, $w, $h, imagecolorallocate( $im, 255, 255, 255 ) );

		$ink    = imagecolorallocate( $im, 25, 28, 31 );
		$body   = imagecolorallocate( $im, 70, 76, 82 );
		$muted  = imagecolorallocate( $im, 110, 118, 125 );
		$rule   = imagecolorallocate( $im, 208, 213, 217 );
		$reg    = $fonts['regular'];
		$bold   = $fonts['bold'];
		$native = min( $src_w, $src_h );

		// Art panel. Large covers fill the wide card's full height; small
		// ones are NOT blown up to full size (that just shows pixels): they
		// sit at most 2.5x on a blurred, darkened copy of themselves.
		if ( $square ) {
			$panel_w = $w;
			$panel_h = 700;
			$max_side = 620;
		} else {
			$panel_w = 630;
			$panel_h = 630;
			$max_side = 630;
		}

		if ( ! $square && $native >= 500 ) {
			self::paste_cover( $im, $cover, 0, 0, 630, 630 );
		} else {
			self::paint_backdrop( $im, $cover, $panel_w, $panel_h );
			$cap  = $square ? 520 : 460;
			$side = (int) min( $cap, max( 260, round( $native * 2.5 ) ) );
			if ( $native >= 500 ) {
				$side = $max_side;
			}
			self::paste_cover( $im, $cover, (int) round( ( $panel_w - $side ) / 2 ), (int) round( ( $panel_h - $side ) / 2 ), $side, $side );
		}

		// Text block geometry.
		if ( $square ) {
			$x      = 72;
			$text_w = $w - 144;
			$y      = $panel_h + 56;
			$title_max = 60;
			$title_lines = 2;
			$bottom = $h - 40;
		} else {
			$x      = 630 + 56;
			$text_w = $w - $x - 48;
			$y      = 56;
			$title_max = 52;
			$title_lines = 3;
			$bottom = $h - 40;
		}

		// Label (site / page name).
		$label = self::fit( self::upper( $spec['label'] ), $bold, 24, 18, $text_w, 1 );
		$y     = self::draw_lines( $im, $label, $bold, $muted, $x, $y, 34 );
		$y    += 14;

		// Title.
		$title = self::fit( $spec['title'], $bold, $title_max, 34, $text_w, $title_lines );
		$y     = self::draw_lines( $im, $title, $bold, $ink, $x, $y, (int) round( $title['size'] * 1.2 ) );
		$y    += 18;

		// Artist.
		if ( '' !== $spec['artist'] ) {
			$artist = self::fit( $spec['artist'], $reg, 34, 24, $text_w, 1 );
			$y      = self::draw_lines( $im, $artist, $reg, $body, $x, $y, 44 );
			$y     += 10;
		}

		// Album, on track cards.
		if ( '' !== $spec['album'] ) {
			$from = self::fit( $spec['from'], $reg, 24, 20, $text_w, 1 );
			$y    = self::draw_lines( $im, $from, $reg, $muted, $x, $y, 32 );
			$alb  = self::fit( $spec['album'], $reg, 28, 22, $text_w, 2 );
			$y    = self::draw_lines( $im, $alb, $reg, $body, $x, $y, 36 );
			$y   += 6;
		}

		// Rule + call to action + address, anchored to the bottom.
		$url  = self::fit( $spec['url'], $bold, 24, 18, $text_w, 1 );
		$url_y = $bottom - 4;
		$cta  = self::fit( $spec['cta'], $reg, 26, 20, $text_w, 2 );
		$cta_h = count( $cta['lines'] ) * 34;
		$cta_top = $url_y - 24 - 22 - $cta_h;
		if ( $cta_top < $y + 20 ) {
			$cta_top = $y + 20;
		}
		imagefilledrectangle( $im, $x, $cta_top - 22, $x + $text_w, $cta_top - 21, $rule );
		self::draw_lines( $im, $cta, $reg, $body, $x, $cta_top, 34 );
		self::draw_lines( $im, $url, $bold, $ink, $x, $url_y - 24, 30 );

		ob_start();
		imagejpeg( $im, null, 88 );
		$jpeg = (string) ob_get_clean();
		imagedestroy( $im );

		return $jpeg;
	}

	/** Copies the whole cover, scaled, into a destination rectangle. */
	private static function paste_cover( $im, $cover, $dx, $dy, $dw, $dh ) {
		imagecopyresampled( $im, $cover, $dx, $dy, 0, 0, $dw, $dh, imagesx( $cover ), imagesy( $cover ) );
	}

	/**
	 * Fills the top-left $w x $h area with a heavily blurred, darkened,
	 * centre-cropped copy of the cover.
	 */
	private static function paint_backdrop( $im, $cover, $w, $h ) {
		$sw   = imagesx( $cover );
		$sh   = imagesy( $cover );
		$tiny = imagecreatetruecolor( 48, max( 1, (int) round( 48 * $h / $w ) ) );

		// Centre-crop the cover to the panel's aspect ratio.
		$want = $w / $h;
		if ( $sw / $sh > $want ) {
			$cw = (int) round( $sh * $want );
			$ch = $sh;
		} else {
			$cw = $sw;
			$ch = (int) round( $sw / $want );
		}
		$cx = (int) round( ( $sw - $cw ) / 2 );
		$cy = (int) round( ( $sh - $ch ) / 2 );

		imagecopyresampled( $tiny, $cover, 0, 0, $cx, $cy, imagesx( $tiny ), imagesy( $tiny ), $cw, $ch );
		for ( $i = 0; $i < 4; $i++ ) {
			imagefilter( $tiny, IMG_FILTER_GAUSSIAN_BLUR );
		}
		// Enlarge in two smoothed steps (a single big jump shows blocks), blurring
		// again after the first, then lay the result on the card.
		$mid = imagescale( $tiny, (int) round( $w / 4 ), (int) round( $h / 4 ), IMG_BICUBIC );
		imagedestroy( $tiny );
		if ( ! $mid ) {
			return;
		}
		for ( $i = 0; $i < 3; $i++ ) {
			imagefilter( $mid, IMG_FILTER_GAUSSIAN_BLUR );
		}
		$big = imagescale( $mid, $w, $h, IMG_BICUBIC );
		imagedestroy( $mid );
		if ( ! $big ) {
			return;
		}
		imagecopy( $im, $big, 0, 0, 0, 0, $w, $h );
		imagedestroy( $big );

		imagefilledrectangle( $im, 0, 0, $w - 1, $h - 1, imagecolorallocatealpha( $im, 0, 0, 0, 72 ) );
	}

	private static function upper( $text ) {
		return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $text, 'UTF-8' ) : strtoupper( $text );
	}

	private static function text_width( $size, $font, $text ) {
		$box = imagettfbbox( $size, 0, $font, $text );
		if ( ! $box ) {
			return 0;
		}
		return abs( $box[2] - $box[0] );
	}

	/**
	 * Picks the largest size between $max and $min at which $text wraps into
	 * at most $max_lines lines of $width px; at $min anything left over is
	 * cut with an ellipsis. Returns array( 'size' => int, 'lines' => string[] ).
	 */
	private static function fit( $text, $font, $max, $min, $width, $max_lines ) {
		$text = trim( preg_replace( '/\s+/u', ' ', (string) $text ) );
		for ( $size = $max; $size >= $min; $size -= 2 ) {
			$lines = self::wrap( $text, $font, $size, $width );
			if ( count( $lines ) <= $max_lines ) {
				return array( 'size' => $size, 'lines' => $lines );
			}
		}

		$lines = self::wrap( $text, $font, $min, $width );
		$lines = array_slice( $lines, 0, $max_lines );
		$last  = (string) end( $lines );
		$key   = key( $lines );
		while ( '' !== $last && self::text_width( $min, $font, $last . "\u{2026}" ) > $width ) {
			$last = function_exists( 'mb_substr' ) ? mb_substr( $last, 0, -1, 'UTF-8' ) : substr( $last, 0, -1 );
			$last = rtrim( $last );
		}
		$lines[ $key ] = $last . "\u{2026}";

		return array( 'size' => $min, 'lines' => $lines );
	}

	/** Greedy word wrap that also breaks a single over-long word. */
	private static function wrap( $text, $font, $size, $width ) {
		if ( '' === $text ) {
			return array( '' );
		}
		$lines = array();
		$line  = '';
		foreach ( explode( ' ', $text ) as $word ) {
			$try = '' === $line ? $word : $line . ' ' . $word;
			if ( self::text_width( $size, $font, $try ) <= $width ) {
				$line = $try;
				continue;
			}
			if ( '' !== $line ) {
				$lines[] = $line;
				$line    = '';
			}
			// The word alone may still be too wide: break it by character.
			while ( self::text_width( $size, $font, $word ) > $width ) {
				$chars = preg_split( '//u', $word, -1, PREG_SPLIT_NO_EMPTY );
				$piece = '';
				foreach ( $chars as $ch ) {
					if ( '' !== $piece && self::text_width( $size, $font, $piece . $ch ) > $width ) {
						break;
					}
					$piece .= $ch;
				}
				$lines[] = $piece;
				$word    = substr( $word, strlen( $piece ) );
				if ( '' === $word ) {
					break;
				}
			}
			$line = $word;
		}
		if ( '' !== $line ) {
			$lines[] = $line;
		}

		return $lines;
	}

	/** Draws wrapped lines top-down and returns the y below the last one. */
	private static function draw_lines( $im, $fit, $font, $color, $x, $y, $line_height ) {
		foreach ( $fit['lines'] as $line ) {
			// imagettftext() takes the baseline, so drop by roughly the cap height.
			imagettftext( $im, $fit['size'], 0, $x, (int) round( $y + $fit['size'] * 0.95 ), $color, $font, $line );
			$y += $line_height;
		}

		return $y;
	}

	private static function font_regular_b64() {
		return <<<'B64'
T1RUTwAMAIAAAwBAQ0ZGIDAiEncAAADUAACOs0dERUYKrgsqAACaJAAAAFhHUE9TgttQ3QAAmnwA
AC80R1NVQrj6uPQAAMmwAAAAKk9TLzJw8ROKAACVIAAAAGBjbWFw9S/yrgAAlvgAAAMMaGVhZDDb
8nYAAI+IAAAANmhoZWEWhQw9AACU/AAAACRobXR4AYmYWAAAj8AAAAU6bWF4cAFPUAAAAADMAAAA
Bm5hbWUcGzU1AACVgAAAAXhwb3N0/qcAjAAAmgQAAAAgAABQAAFPAAABAAQCAAEBAQ5JbnRlci1S
ZWd1bGFyAAEBAUT4mgD4mwH4nAwA+J0C+J4D+/AMA/cgDAQeSIKMj4uLHkiCjI+LiwwHHPoX/Sgc
FKocCN0FHAV4D48dAACOrxIcCAERAIQCAAEACAAOABUAGwAmADAANgA8AEMASQBTAFoAYABrAHEA
ewCCAI0AkQCXAJ4ApACrALUAwADHAM0A1ADaAOAA5wDtAPAA9wD9AQoBEAEXAR0BIwEuATYBPQFD
AUkBUAFWAVsBaAFvAXoBhQGLAZUBmwGiAakBrwG6AcQBygHQAdYB3QHjAe0B9AH6Af8CCgIQAhoC
IQIlAjACNgI9AkMCSgJMAlcCXgJiAmgCbwJ1AngCfgKFAosCkgKYAqUCqwKyArgCvgLJAtEC1QLc
AuIC6ALvAvYC/AMBAw4DFQMgAysDMQM7Az8DRgNTA1sDYwNtA3QDegN8A4ADhAOQA5gDpQOoA9ID
+gQHBAxBbWFjcm9uQWJyZXZlQW9nb25la0NhY3V0ZUNjaXJjdW1mbGV4Q2RvdGFjY2VudENjYXJv
bkRjYXJvbkVtYWNyb25FYnJldmVFZG90YWNjZW50RW9nb25la0VjYXJvbkdjaXJjdW1mbGV4R2Jy
ZXZlR2RvdGFjY2VudHVuaTAxMjJIY2lyY3VtZmxleEhiYXJJdGlsZGVJbWFjcm9uSWJyZXZlSW9n
b25la0lkb3RhY2NlbnRKY2lyY3VtZmxleHVuaTAxMzZMYWN1dGV1bmkwMTNCTGNhcm9uTmFjdXRl
dW5pMDE0NU5jYXJvbkVuZ09tYWNyb25PYnJldmVPaHVuZ2FydW1sYXV0UmFjdXRldW5pMDE1NlJj
YXJvblNhY3V0ZVNjaXJjdW1mbGV4U2NlZGlsbGF1bmkwMjFBVGNhcm9uVXRpbGRlVW1hY3JvblVi
cmV2ZVVyaW5nVWh1bmdhcnVtbGF1dFVvZ29uZWtXY2lyY3VtZmxleFljaXJjdW1mbGV4WmFjdXRl
WmRvdGFjY2VudGFicmV2ZWFtYWNyb25hb2dvbmVrY2FjdXRlY2NpcmN1bWZsZXhjZG90YWNjZW50
Y2Nhcm9uZGNyb2F0ZGNhcm9uZW1hY3JvbmVicmV2ZWVkb3RhY2NlbnRlb2dvbmVrZWNhcm9ubG9u
Z3NnY2lyY3VtZmxleGdicmV2ZWdkb3RhY2NlbnR1bmkwMTIzaGJhcmhjaXJjdW1mbGV4aXRpbGRl
aW1hY3JvbmlicmV2ZWlvZ29uZWtpampjaXJjdW1mbGV4dW5pMDEzN2xkb3RsYWN1dGV1bmkwMTND
bGNhcm9uZW5nbmFjdXRldW5pMDE0Nm5jYXJvbm9tYWNyb25vYnJldmVvaHVuZ2FydW1sYXV0cmFj
dXRldW5pMDE1N3JjYXJvbnNhY3V0ZXNjaXJjdW1mbGV4c2NlZGlsbGF0YmFydW5pMDE2M3RjYXJv
bnV0aWxkZXVuaTAwQjV1bWFjcm9udWJyZXZldXJpbmd1aHVuZ2FydW1sYXV0dW9nb25la3djaXJj
dW1mbGV4eWNpcmN1bWZsZXh6YWN1dGV6ZG90YWNjZW50RXVyb3VuaTIwMTVxdW90ZXJldmVyc2Vk
b25lLnN1cHN0d28uc3Vwc3RocmVlLnN1cHN1bmkwMEEwRGNyb2F0SUpMZG90VGJhcmtncmVlbmxh
bmRpY2h5cGhlbl9faHlwaGVubm9icmVhazQuMEludGVyIFVJIGFuZCBJbnRlciBpcyBhIHRyYWRl
bWFyayBvZiByc21zLkNvcHlyaWdodCAyMDE2IFRoZSBJbnRlciBQcm9qZWN0IEF1dGhvcnNJbnRl
ciBSZWd1bGFySW50ZXIAAAEAIgAArQAAsAAArgAAqwEArwABhwIAigAAIwEAsQABigMAJQABjgAA
JgAAtQAAsgIBjwQAJwEBlAMAKQABmAEAKgAAuAEAtgEBmgQAKwABnwAALAABoAAALQABoQIAjAAA
LgEAugABpAMAMAAAvQAAvwAAjQAAvgAAuwEBqAIAjgAAMQIBqwIANAABrgIAwAAANQABsQEANgAA
xAAAwQIBswUANwEBuQAAOQEAxQABugAAxgAAOwABuwEAxwAAQgAAyAABvQAAyQIBvgEAzAEAkAAA
QwAAogAARAAAzgABwAMARQABxAEARgAA0QEAzwEBxgQARwABywAASAABzAMASQAB0AEASgAAkQAA
1QAB0gAA1gAA0wEB0wMASwAB1wAATAAB2AAATQAAkgAB2QMATgEA1wAB3QMAUAAA2gAA3AAAkwAA
2wAA2AEB4QIAlAAAUQIB5AIAVAAB5wIA3QAAlQAAVQAB6gIAVgAA4AAB7QEA4QAA3gEB7wQAVwEB
9AAAWQEA4wAA4gAB9QAAWwAB9gEA5AAAnQAApwAABQAAYQAAZAAAYgAB+AAAEQkABwAAAgAAYAAA
IAAAewAACQEAPAAAPgAAXAAAXgAAIQAABAAAZwAAEAAAXQAAoAAAPQAADgAAbwABOgAAiQAB+QAA
dAAAQQAACAAAaAAAAwAAaQAAdwAAdgAAdQAB+gAADQAADwAAeQAAGwEAcgAAagAAeAAAHQAAHwAA
HgAADAAAqAAAnwAAnAAAXwAAlwAAQAAAPwAACwAApQAAqgAAmQAAoQAAiwAAjwAAcwAAZgAB+wIA
mwAAngAAowAABgAAfQAAfAAAgwAAgAAAhQAAAQAB/gAAmgAB/wYBTwIAAQADAEkA0AFPAacB/wJs
AwMDWgPRBEMElwUVBXwGFgaPBx4Hpgg0CH4I7wkhCWUJqQoCCnUKuAsbC24L0AwoDFIMxQ1gDgQO
mA8dD1EPrBASECgQgBCpENIREBFfEYcRzhIQEkcSixL3EzoTkBOrE9cUBRQxFG8U4xU1FcAWJBaJ
FwEXghflGIoZJxnJGj4asxs+G7McRxzQHT0dih4SHnMe5h9aH+IgdSEaIdUimyNVI3oj1iQhJGwk
ySUmJZkmJiarJwgnhCggKJEpCylAKbgqVyqwKukrMyuSLAwsVCyvLRktiC4cLsEvhjBBMRcxvDJi
MyY0DDTaNbo2MjaqNwo3nTgPOJc5GDmfOhc6rzs5O6Q8UDzNPUo93D5XPvM/f0AhQLJBB0E8QdxC
o0NzRDNE8kU/RaxGIUZURmdGu0cHRytHT0eIR6xH70hVSNVJJEl6SbVKA0oZSk5KhUquStZK/kt6
S8ZMTEy+TR1Nek3tTktO60+DUBpQiVD4UX5R7lJ9UwBTwFQ1VKtU7FU/VZJV+VZ+VxVXwlh6WSZZ
tloJWnxbC1twW79cUFzZXTxdnV3+XnRe1V9VX/VgamDpYRhhkmIzYohi2mNuY9NkTWSAZMVlGmV0
ZctmbWcrZ6ZoE2igaUdpqWnQajNqzWsQa4RsFmw5bPVth25BbnZuqm8rb6xv6XAlcEpwcHDncVdy
PXLAc3tzknOoc8xz4nP2dAp0IHQ3dE50gXSVdKp0vnTjdQh1L3VWdWt1gHWVdbh2G3ZedpN2t3bx
dyl3T3d1d5h3yngIeF14oHjweQt5HnlDeZd6R3sJe157snw0fJZ8yn2hfcd+Hn6efyp/oYBygTyB
UoFogayBwYH/ggKCBYJtgtODK4Nng6qD5IP4hAzkDvcyv4sV916LBfck+DQF+PqLBfcp/DQF91yL
Bfy4HAXSBftwiwX7Hf4gFfT3wgWr57n3Isr3cAjK+2y3+x6vJwj3APvCBQ73Mr+LFfdeiwX3JPg0
Bfj6iwX3Kfw0BfdciwX8uBwF0gX7cIsF+x3+IBX098IFq+e59yLK93AIyvtst/serycI9wD7wgX8
XfrXFcyLwMGLzAiLzFbASosISYtWVotKCItKwFXNiwj4OYsVzIvAwYvMCIvMVsBKiwhJi1ZWi0oI
i0rAVc2LCA73Mr+LFfdeiwX3JPg0Bfj6iwX3Kfw0BfdciwX8uBwF0gX7cIsF+x3+IBX098IFq+e5
9yLK93AIyvtst/serycI9wD7wgX7CPrjFe2Lxd2P9xII+w+LBYRRe3RqiwhIi0XgI4sIIItYM4f7
DAj3EosFjbKbs66LCL6L6DjuiwgO9zK/ixX3XosF9yT4NAX4+osF9yn8NAX3XIsF/LgcBdIF+3CL
Bfsd/iAV9PfCBavnufciyvdwCMr7bLf7Hq8nCPcA+8IF+9L6shX3KIsF+yD3ugX7XYsFDvcyv4sV
916LBfck+DQF+PqLBfcp/DQF91yLBfy4HAXSBftwiwX7Hf4gFfT3wgWr57n3Isr3cAjK+2y3+x6v
Jwj3APvCBfva+rIV9yeLBfdW97oF+12LBQ73Mr+LFfdeiwX3JPg0Bfj6iwX3Kfw0BfdciwX8uBwF
0gX7cIsF+x3+IBX098IFq+e59yLK93AIyvtst/serycI9wD7wgX8G/rEFfck90MF9yL7QwX3R4sF
i5QF+4D3nwX7P4sF+3/7nwWLggUO9zK/ixX3XosF9yT4NAX4+osF9yn8NAX3XIsF/LgcBdIF+3CL
BfcFvhX3Jov3CfcEi/cfCIv3H/sJ9wP7JosI+yaL+wn7A4v7HwiL+x/3CfsE9yaLCPuO/lMV9PfC
BavnufciyvdwCMr7bLf7Hq8nCPcA+8IF+4v60RVGi1PCi9EIi9DCw9GLCNGLwlOLRgiLRVNURosI
Dvcyv4sV916LBfck+DQF+PqLBfcp/DQF91yLBfy4HAXSBftwiwX7Hf4gFfT3wgWr57n3Isr3cAjK
+2y3+x6vJwj3APvCBakcBQEV/L6LBYv7IgX4vosFDvcyv4sV916LBfck+DQF+PqLBfcp/DQF91yL
Bfy4HAXSBftwiwX7Hf4gFfT3wgWr57n3Isr3cAjK+2y3+x6vJwj3APvCBfuL+r0V9zeL9xP3EYv3
Mgj7GIsFizBJSy+LCC+LScuL5gj7GIsFi/sz9xT7EPc2iwgO9zK/ixX3XosF9yT4NAX4+osF9yn8
MwUvR1E4iy8Ii/sR9kb3FosI3IvHprOiCE/3FQVyfG1+ZosIU4twqYu8CIve18XmzAj8uBwF0gX7
cIsF+x3+IBX098IFq+e59yLK93AIyvtst/serycI9wD7wgUO+aC/ixX3ZYsF91b4NAX4rYsFi/w0
BfohiwWL9zwF/WuLBYv4ggX5MosFi/c8Bf0yiwWL+IAF+WCLBYv3PAX+9osF+4P+KBX4BvmtBeiL
BYv9rQUO4PdIixX4tYsF9/OL9yj3QIv3dQiL9377N/cU+x+UCIuZBfcWrvcG4ov3UwiL9277J/dF
+8uLCPykiwX3Uhz61hWL+JAF9/yLBfdTi/cM+xSL+ykIi/sVMiX7fIsI+/L5MBWL+HoF9+KLBfdV
i+Ili/sVCIv7LvsSJvs0iwgO94X5o3cV98WL94j3Tr/3wwj7UosFYftf+0L7AvtXiwj7n4v7Zfdj
i/gRCIv4Evdk92T3oIsI91aL90P7AbX7YAj3UosFVvfH+4r3SvvCiwj8Eov7q/u5i/xtCIv8bPer
+7j4EosIDveF+TP8QRX3C4sF9zSL0r+L9woIi/cAULz7FpAIi9oF966d93H3Srz3swj7UosFYftf
+0L7AvtXiwj7n4v7Zfdji/gRCIv4Evdk92T3oIsI91aL90P7AbX7YAj3UosFVvfH+4r3SvvCiwj8
Eov7q/u5i/xtCIv8VveR+7L393EIdPtDBd2LBdSLpHuLWgiLWnJ6QosI+wqLBQ73hfmjdxX3xYv3
iPdOv/fDCPtSiwVh+1/7QvsC+1eLCPufi/tl92OL+BEIi/gS92T3ZPegiwj3Vov3Q/sBtftgCPdS
iwVW98f7ivdK+8KLCPwSi/ur+7mL/G0Ii/xs96v7uPgSiwg8HAZ4FfcniwX3Vve6BftdiwUO94X5
o3cV98WL94j3Tr/3wwj7UosFYftf+0L7AvtXiwj7n4v7Zfdji/gRCIv4Evdk92T3oIsI91aL90P7
AbX7YAj3UosFVvfH+4r3SvvCiwj8Eov7q/u5i/xtCIv8bPer+7j4EosI+yQcBooV9yT3QwX3IvtD
BfdHiwWLlAX7gPefBfs/iwX7f/ufBYuCBQ73hfmjdxX3xYv3iPdOv/fDCPtSiwVh+1/7QvsC+1eL
CPufi/tl92OL+BEIi/gS92T3ZPegiwj3Vov3Q/sBtftgCPdSiwVW98f7ivdK+8KLCPwSi/ur+7mL
/G0Ii/xs96v7uPgSiwiLHAadFdCLxMCLzQiLzVLARosIR4tSVotJCItJxFbPiwgO94X5o3cV98WL
94j3Tr/3wwj7UosFYftf+0L7AvtXiwj7n4v7Zfdji/gRCIv4Evdk92T3oIsI91aL90P7AbX7YAj3
UosFVvfH+4r3SvvCiwj8Eov7q/u5i/xtCIv8bPer+7j4EosI+yQcB54V+0WLBYuCBfd/+58F9z+L
BfeA958Fi5QF+0eLBfsi+0MFDvdz+RmLFfhai/eV966L+GYIi/hi+5X3rPxHiwj8eIsFixz6LgX3
Uvc8FYscBIIF962LBffti/dE+2yL+/oIi/v++0T7bvv/iwgO93P5GYsV+FqL95X3rov4ZgiL+GL7
lfes/EeLCPx4iwWLHPouBfdS9zwVixwEggX3rYsF9+2L90T7bIv7+giL+/77RPtu+/+LCPsyHAbi
FftFiwWLggX3f/ufBfc/iwX3gPefBYuUBftHiwX7IvtDBQ5z90iLFfopiwWL9zwF/WuLBYv4iAX5
MYsFi/c8Bf0xiwWL+HoF+WKLBYv3PAX+IIsFDnP3SIsV+imLBYv3PAX9a4sFi/iIBfkxiwWL9zwF
/TGLBYv4egX5YosFi/c8Bf4giwX4GPcmFfcoiwX7IPe6BftdiwUOc/dIixX6KYsFi/c8Bf1riwWL
+IgF+TGLBYv3PAX9MYsFi/h6BfliiwWL9zwF/iCLBfgQ9yYV9yeLBfdW97oF+12LBQ5z90iLFfop
iwWL9zwF/WuLBYv4iAX5MYsFi/c8Bf0xiwWL+HoF+WKLBYv3PAX+IIsF98/3OBX3JPdDBfci+0MF
90eLBYuUBfuA958F+z+LBft/+58Fi4IFDnP3SIsV+imLBYv3PAX9a4sFi/iIBfkxiwWL9zwF/TGL
BYv4egX5YosFi/c8Bf4giwX3jfdLFcyLwMGLzAiLzFbASosISYtWVotKCItKwFXNiwj4OYsVzIvA
wYvMCIvMVsBKiwhJi1ZWi0oIi0rAVc2LCA5z90iLFfopiwWL9zwF/WuLBYv4iAX5MYsFi/c8Bf0x
iwWL+HoF+WKLBYv3PAX+IIsF+XT4CRX8vosFi/siBfi+iwUOc/dIixX6KYsFi/c8Bf1riwWL+IgF
+TGLBYv3PAX9MYsFi/h6BfliiwWL9zwF/iCLBfhf9zEV9zeL9xP3EYv3Mgj7GIsFizBJSy+LCC+L
ScuL5gj7GIsFi/sz9xT7EPc2iwgOc/dIixX6KYsFi/c8Bf1riwWL+IgF+TGLBYv3PAX9MYsFi/h6
BfliiwWL9zwF/iCLBfhf90sV0IvEwIvNCIvNUsBGiwhHi1JWi0kIi0nEVs+LCA5z90iLFflgiwUs
RVY3izMIi/sR9Eb3FosI3YvGprOiCFD3FQVyfGx+ZosIU4twqYu8CIvf28fjyQiL9zwF/WuLBYv4
iAX5MYsFi/c8Bf0xiwWL+HoF+WKLBYv3PAX+IIsFDnP3SIsV+imLBYv3PAX9a4sFi/iIBfkxiwWL
9zwF/TGLBYv4egX5YosFi/c8Bf4giwX3z/hMFftFiwWLggX3f/ufBfc/iwX3gPefBYuUBftHiwX7
IvtDBQ5d90iLFfdSiwWL+RgF+ReLBYv3PAX9F4sFi/iSBflbiwWL9zwF/hmLBQ73pfmpdxX394v3
lPeAi/gGCIv3NwX80IsFi/s6BfgWiwWG+5r7P/s5+42LCPumi/tk92SL+BAIi/gT92X3Y/eaiwj3
Z4v3I/sMyPtTCPdYiwVV97X7h/da+8+LCPwSi/ul+7mL/G0Ii/xr96H7ufgiiwgO96X5qXcV9/eL
95T3gIv4BgiL9zcF/NCLBYv7OgX4FosFhvua+z/7OfuNiwj7pov7ZPdki/gQCIv4E/dl92P3mosI
92eL9yP7DMj7Uwj3WIsFVfe1+4f3WvvPiwj8Eov7pfu5i/xtCIv8a/eh+7n4IosI+zAcBooV9yT3
QwX3IvtDBfdHiwWLlAX7gPefBfs/iwX7f/ufBYuCBQ73pfmpdxX394v3lPeAi/gGCIv3NwX80IsF
i/s6BfgWiwWG+5r7P/s5+42LCPumi/tk92SL+BAIi/gT92X3Y/eaiwj3Z4v3I/sMyPtTCPdYiwVV
97X7h/da+8+LCPwSi/ul+7mL/G0Ii/xr96H7ufgiiwh/HAaDFfc3i/cT9xGL9zII+xiLBYswSUsv
iwgvi0nLi+YI+xiLBYv7M/cU+xD3NosIDvel+al3Fff3i/eU94CL+AYIi/c3BfzQiwWL+zoF+BaL
BYb7mvs/+zn7jYsI+6aL+2T3ZIv4EAiL+BP3Zfdj95qLCPdni/cj+wzI+1MI91iLBVX3tfuH91r7
z4sI/BKL+6X7uYv8bQiL/Gv3ofu5+CKLCH8cBp0V0IvEwIvNCIvNUsBGiwhHi1JWi0kIi0nEVs+L
CA73pfmpdxX394v3lPeAi/gGCIv3NwX80IsFi/s6BfgWiwWG+5r7P/s5+42LCPumi/tk92SL+BAI
i/gT92X3Y/eaiwj3Z4v3I/sMyPtTCPdYiwVV97X7h/da+8+LCPwSi/ul+7mL/G0Ii/xr96H7ufgi
iwj7U/xtFfceiwX3E/gLBftMiwUO95/3SIsV91KLBYv5OgX5oosFi/06BfdSiwWLHAXSBftSiwWL
/RgF/aKLBYv5GAX7UosFDvef90iLFfdSiwWL+ToF+aKLBYv9OgX3UosFixwF0gX7UosFi/0YBf2i
iwWL+RgF+1KLBfhI9zgV9yT3QwX3IvtDBfdHiwWLlAX7gPefBfs/iwX7f/ufBYuCBQ734xwF1BwE
mBX7BIsFi/fOBftSiwWL+84F/aKLBYv3zgX7UosFi/vOBfsMiwWL+ywF9wyLBYv+lAX3UosFi/k6
BfmiiwWL/ToF91KLBYv6lAX3BIsF+8KLFYv7RgX9oosFi/dGBQ79VfgGHAXSFftSiwWLHPouBfdS
iwUO/VX4BhwF0hX7UosFixz6LgX3UosF+8UcBokVzIvAwYvMCIvMVsBKiwhJi1ZWi0oIi0rAVc2L
CPg5ixXMi8DBi8wIi8xWwEqLCEmLVlaLSgiLSsBVzYsIDv1V+AYcBdIV+1KLBYsc+i4F91KLBfs6
HAZkFfcoiwX7IPe6BftdiwUO/VX4BhwF0hX7UosFixz6LgX3UosF+0IcBmQV9yeLBfdW97oF+12L
BQ79VfgGHAXSFftSiwWLHPouBfdSiwX7gxwGdhX3JPdDBfci+0MF90eLBYuUBfuA958F+z+LBft/
+58Fi4IFDv1V+AYcBdIV+1KLBYsc+i4F91KLBa8cBpUV7YvF3Y/3Egj7D4sFhFF7dGqLCEiLReAj
iwggi1gzh/sMCPcSiwWNspuzrosIvovoOO6LCA79VfgGHAXSFftSiwWLHPouBfdSiwX3ShwHRxX8
vosFi/siBfi+iwUO/VX4BhwF0hX7UosFixz6LgX3UosFLBwGbxX3N4v3E/cRi/cyCPsYiwWLMElL
L4sIL4tJy4vmCPsYiwWL+zP3FPsQ9zaLCA79VfgGHAXSFftSiwWLHPo2BSVDUjSLMAiL+xH0RvcW
iwjdi8ams6IIUPcVBXJ8bH5miwhTi3Cpi7wIi9/bx+PJCA79VfgGHAXSFftSiwWLHPouBfdSiwUs
HAaJFdCLxMCLzQiLzVLARosIR4tSVotJCItJxFbPiwgONfi1dxX3m4v3Sfc0i/eyCIv6vAX7UosF
i/68BYv7SiUq+yyLCPstiyXsi/dKCIvbBftSiwWLOwWL+7L3Svs095uLCA41+LV3Ffebi/dJ9zSL
97IIi/q8BftSiwWL/rwFi/tKJSr7LIsI+y2LJeyL90oIi9sF+1KLBYs7BYv7svdK+zT3m4sI92Ec
BooV9yT3QwX3IvtDBfdHiwWLlAX7gPefBfs/iwX7f/ufBYuCBQ73DfdIixX3UosFi/h9Bfdr93cF
+JH9YAX3dYsF/O/54QX47vkZBfuNiwX8Ufx1BTApOCk4IAiO96YFi/iSBftSiwUO9w33SIsV91KL
BYv4fQX3a/d3BfiR/WAF93WLBfzv+eEF+O75GQX7jYsF/FH8dQUwKTgpOCAIjvemBYv4kgX7UosF
9/Ec+EEV9x6LBfcT+AsF+0yLBQ4q90iLFfoEiwWL9zwF/UaLBYscBSoF+1KLBQ4q90iLFfoEiwWL
9zwF/UaLBYscBSoF+1KLBZv3JhX3J4sF91b3ugX7XYsFDir3SIsV+gSLBYv3PAX9RosFixwFKgX7
UosF95wc+EEV9x6LBfcT+AsF+0yLBQ4q90iLFfoEiwWL9zwF/UaLBYscBSoF+1KLBfhO+8gV9xSL
Bb/4DgX7SIsFDmb3hIsV+gSLBYv3PAX9RosFi/jGBfgB92cFi/dRBfwB+2cFi/jPBftSiwWL/TwF
+1L7AgWL+1EF91L3AgUO+Of3SIsV90mLBYv55wWL9weH90SI9yIIxvtDxftCrDcI9+b95wX3OYsF
9+H55wWt4sn3R8H3PgiH+y+I+z+L+wIIi/3nBfdPiwWLHAXSBfujiwX7/v5ABW5AXfsnaPsJCGj3
DVz3Jm/TCPwD+kAF+6KLBQ73tPdIixX3U4sFi/nmBYvThPcpg/dTCPcI+2PEJ88gCPiw/eQF93aL
BYscBdIF+1KLBYv+JgWLO4z7E5f7JAhH9xtH9wZjygj88vpNBft0iwUO97T3SIsV91OLBYv55gWL
04T3KYP3Uwj3CPtjxCfPIAj4sP3kBfd2iwWLHAXSBftSiwWL/iYFizuM+xOX+yQIR/cbR/cGY8oI
/PL6TQX7dIsF+Wf3VxXti8Xdj/cSCPsPiwWEUXt0aosISItF4COLCCCLWDOH+wwI9xKLBY2ym7Ou
iwi+i+g47osIDve090iLFfdTiwWL+eYFi9OE9ymD91MI9wj7Y8QnzyAI+LD95AX3dosFixwF0gX7
UosFi/4mBYs7jPsTl/skCEf3G0f3BmPKCPzy+k0F+3SLBfiV9yYV9yeLBfdW97oF+12LBQ73tPdI
ixX3U4sFi/nmBYvThPcpg/dTCPcI+2PEJ88gCPiw/eQF93aLBYscBdIF+1KLBYv+JgWLO4z7E5f7
JAhH9xtH9wZjygj88vpNBft0iwX4NRz4QRX3HosF9xP4CwX7TIsFDve090iLFfdTiwWL+eYFi9OE
9ymD91MI9wj7Y8QnzyAI+LD95AX3dosFixwF0gX7UosFi/4mBYs7jPsTl/skCEf3G0f3BmPKCPzy
+k0F+3SLBfhU+EwV+0WLBYuCBfd/+58F9z+LBfeA958Fi5QF+0eLBfsi+0MFDve0+mf8NhWfhrSH
tosI91KL8OWL9zoIi/e/BYCLBYscBVIF+1KLBYv+JgWLO4z7E5f7JAhH9xtH9wZjygj88vpNBft0
iwWLHPouBfdTiwWL+eYFi9OE9ymD91MI9wj7Y8QnzyAI+LD95AW6iwWL+zcFi0Zoa/sDiwh8i3WM
dY8IDvfL+aR3FfgSi/eq97iL+GwIi/ht+6r3ufwSiwj8Eov7rPu5i/xtCIv8bPes+7j4EosIi/dE
Ffugi/tl92SL+BAIi/gS92X3ZPegiwj3nov3Zftji/wTCIv8Eftl+2P7nosIDvfL+aR3FfgSi/eq
97iL+GwIi/ht+6r3ufwSiwj8Eov7rPu5i/xtCIv8bPes+7j4EosIi/dEFfugi/tl92SL+BAIi/gS
92X3ZPegiwj3nov3Zftji/wTCIv8Eftl+2P7nosI+2YcBe0VzIvAwYvMCIvMVsBKiwhJi1ZWi0oI
i0rAVc2LCPg5ixXMi8DBi8wIi8xWwEqLCEmLVlaLSgiLSsBVzYsIDvfL+aR3FfgSi/eq97iL+GwI
i/ht+6r3ufwSiwj8Eov7rPu5i/xtCIv8bPes+7j4EosIi/dEFfugi/tl92SL+BAIi/gS92X3ZPeg
iwj3nov3Zftji/wTCIv8Eftl+2P7nosI9xccBfkV7YvF3Y/3Egj7D4sFhFF7dGqLCEiLReAjiwgg
i1gzh/sMCPcSiwWNspuzrosIvovoOO6LCA73y/mkdxX4Eov3qve4i/hsCIv3fEj3UfsF9xgI8/cp
BfsW5QUv+xkFJdH7ELD7HIsI/BKL+6z7uYv8bQiL+3zO+1D3BvsYCCT7KAX3FjEF5/cYBfFG9xBm
9xyLCPwH+AYVSOxk9xiL9zkIi/gS92X3ZPegiwjri+Nw1VcI+5b+3xUrizKmQb8I+Qn6HAXNKrL7
GYv7OQiL/BH7Zftj+56LCA73y/mkdxX4Eov3qve4i/hsCIv4bfuq97n8EosI/BKL+6z7uYv8bQiL
/Gz3rPu4+BKLCIv3RBX7oIv7Zfdki/gQCIv4Evdl92T3oIsI956L92X7Y4v8EwiL/BH7Zftj+56L
CEQcBcgV9yiLBfsg97oF+12LBQ73y/mkdxX4Eov3qve4i/hsCIv4bfuq97n8EosI/BKL+6z7uYv8
bQiL/Gz3rPu4+BKLCIv3RBX7oIv7Zfdki/gQCIv4Evdl92T3oIsI956L92X7Y4v8EwiL/BH7Zftj
+56LCDwcBcgV9yeLBfdW97oF+12LBQ73y/mkdxX4Eov3qve4i/hsCIv4bfuq97n8EosI/BKL+6z7
uYv8bQiL/Gz3rPu4+BKLCIv3RBX7oIv7Zfdki/gQCIv4Evdl92T3oIsI956L92X7Y4v8EwiL/BH7
Zftj+56LCPskHAXaFfck90MF9yL7QwX3R4sFi5QF+4D3nwX7P4sF+3/7nwWLggUO98v5pHcV+BKL
96r3uIv4bAiL+G37qve5/BKLCPwSi/us+7mL/G0Ii/xs96z7uPgSiwiL90QV+6CL+2X3ZIv4EAiL
+BL3Zfdk96CLCPeei/dl+2OL/BMIi/wR+2X7Y/ueiwj3qRwGqxX8vosFi/siBfi+iwUO98v5pHcV
+BKL96r3uIv4bAiL+G37qve5/BKLCPwSi/us+7mL/G0Ii/xs96z7uPgSiwiL90QV+6CL+2X3ZIv4
EAiL+BL3Zfdk96CLCPeei/dl+2OL/BMIi/wR+2X7Y/ueiwiLHAXTFfc3i/cT9xGL9zII+xiLBYsw
SUsviwgvi0nLi+YI+xiLBYv7M/cU+xD3NosIDvfL+aR3FfgSi/eq97iL+GwIi/ht+6r3ufwSiwj8
Eov7rPu5i/xtCIv8bPes+7j4EosIi/dEFfugi/tl92SL+BAIi/gS92X3ZPegiwj3nov3Zftji/wT
CIv8Eftl+2P7nosI94EcBcgV93H3ugX7XYsF+zz7ugX7SIsV9z73ugX7XIsF+wn7ugUO+bf5q4sV
HARtiwWL9zwF/WuLBYv4iAX5MYsFi/c8Bf0xiwWL+HoF+WKLBYv3PAX++IsF/B2L+6j7vYv8VQiL
/FD3qPvA+B2LCPds9zwV+2yLBfu0i/tY93iL9/AIi/f191j3dfe0iwj3bIsFDsD3SIsV91KLBYv4
rwX31YsF9++L9zT3Z4v3ngiL9537NPdl+/CLCPySiwX3Uv2kFYv4/QX3yosF94KL5vsXi/tECIv7
RTD7GfuAiwgO98v5pHcV64vknduuCPcV+0EF91qLBftU95MF9zX3Fu73bYv3rgiL+G37qve5/BKL
CPwSi/us+7mL/G0Ii/xs96z7uPgSiwhN+HoV92z7sQVbe1eCVYsI+6CL+2X3ZIv4EAiL+BL3Zfdk
96CLCPeei/dl+2OL/BMIi/tyRPs3+wQpCPsw92EFDsr3SIsV91KLBYv41gX31YsFl4uWi5eMCPfK
/NcF93CLBfvi+PkF91DN4/cti/daCIv3nvs091b78IsI/JKLBfdS/XsVi/jUBffKiwX3gYvn+wiL
+0UIi/tDL/sA+3+LCA7K90iLFfdSiwWL+NYF99WLBZeLlouXjAj3yvzXBfdwiwX74vj5BfdQzeP3
LYv3WgiL9577NPdW+/CLCPySiwX3Uv17FYv41AX3yosF94GL5/sIi/tFCIv7Qy/7APt/iwj7AvoN
FfcniwX3Vve6BftdiwUOyvdIixX3UosFi/jWBffViwWXi5aLl4wI98r81wX3cIsF++L4+QX3UM3j
9y2L91oIi/ee+zT3Vvvwiwj8kosF91L9exWL+NQF98qLBfeBi+f7CIv7RQiL+0Mv+wD7f4sI+0gc
+ygV9x6LBfcT+AsF+0yLBQ7K90iLFfdSiwWL+NYF99WLBZeLlouXjAj3yvzXBfdwiwX74vj5BfdQ
zeP3LYv3WgiL9577NPdW+/CLCPySiwX3Uv17FYv41AX3yosF94GL5/sIi/tFCIv7Qy/7APt/iwj7
QxwEnxX7RYsFi4IF93/7nwX3P4sF94D3nwWLlAX7R4sF+yL7QwUOxvklcRX37Iv3WfdQi/eICIv3
qvua5fs0twj7KbQF+wGp+0PCi/cwCIv3IPcU8fdViwj3RYv3Gjic+yUI906LBYL3dfth9z/7uosI
+7SL+3T7O4v7kAiL+1r3IPsP94RHCPdIWAX3M173HFaL+yQIi/sz+y4h+16LCPtDi/sw2Hz3PQj7
V4sFnPuO9137OvfXiwgOxvklcRX37Iv3WfdQi/eICIv3qvua5fs0twj7KbQF+wGp+0PCi/cwCIv3
IPcU8fdViwj3RYv3Gjic+yUI906LBYL3dfth9z/7uosI+7SL+3T7O4v7kAiL+1r3IPsP94RHCPdI
WAX3M173HFaL+yQIi/sz+y4h+16LCPtDi/sw2Hz3PQj7V4sFnPuO9137OvfXiwg7HAZ+FfcniwX3
Vve6BftdiwUOxvklcRX37Iv3WfdQi/eICIv3qvua5fs0twj7KbQF+wGp+0PCi/cwCIv3IPcU8fdV
iwj3RYv3Gjic+yUI906LBYL3dfth9z/7uosI+7SL+3T7O4v7kAiL+1r3IPsP94RHCPdIWAX3M173
HFaL+yQIi/sz+y4h+16LCPtDi/sw2Hz3PQj7V4sFnPuO9137OvfXiwj7JRwGkBX3JPdDBfci+0MF
90eLBYuUBfuA958F+z+LBft/+58Fi4IFDsb4t/w2FfcLiwX3NIvSv4v3CgiL9wBQvPsWkAiLyAX3
zJ33RvdJi/d8CIv3qvua5fs0twj7KbQF+wGp+0PCi/cwCIv3IPcU8fdViwj3RYv3Gjic+yUI906L
BYL3dfth9z/7uosI+7SL+3T7O4v7kAiL+1r3IPsP94RHCPdIWAX3M173HFaL+yQIi/sz+y4h+16L
CPtDi/sw2Hz3PQj7V4sFm/uA90j7Nfe4egh2+zIF3YsF1Iuke4taCItacnpCiwj7CosFDsb5JXEV
9+yL91n3UIv3iAiL96r7muX7NLcI+ym0BfsBqftDwov3MAiL9yD3FPH3VYsI90WL9xo4nPslCPdO
iwWC93X7Yfc/+7qLCPu0i/t0+zuL+5AIi/ta9yD7D/eERwj3SFgF9zNe9xxWi/skCIv7M/suIfte
iwj7Q4v7MNh89z0I+1eLBZz7jvdd+zr314sI+yUcB6QV+0WLBYuCBfd/+58F9z+LBfeA958Fi5QF
+0eLBfsi+0MFDs7tHAUqFfhpiwWLHPrWBfdSiwWLHAUqBfhniwWL9zwF/vqLBQ7O7RwFKhX4aYsF
ixz61gW4iwVz+0oF3YsF1Iuke4taCItacnpCiwj7CosFiyIF9wuLBfc0i9K/i/cKCIv3AFC8+xaQ
CIvhBbeLBYscBSoF+GeLBYv3PAX++osFDs7tHAUqFfhpiwWLHPrWBfdSiwWLHAUqBfhniwWL9zwF
/vqLBfg4+EwV+0WLBYuCBfd/+58F9z+LBfeA958Fi5QF+0eLBfsi+0MFDveh+Y9zFffzi/d693SL
98cIi/prBftSiwWL/lwFi/tq+yj7MPuHiwj7iIv7Kfcwi/dqCIv6XAX7UosFi/5rBYv7x/d6+3T3
9YsIDveh+Y9zFffzi/d693SL98cIi/prBftSiwWL/lwFi/tq+yj7MPuHiwj7iIv7Kfcwi/dqCIv6
XAX7UosFi/5rBYv7x/d6+3T39YsIRBwGfBX3KIsF+yD3ugX7XYsFDveh+Y9zFffzi/d693SL98cI
i/prBftSiwWL/lwFi/tq+yj7MPuHiwj7iIv7Kfcwi/dqCIv6XAX7UosFi/5rBYv7x/d6+3T39YsI
PBwGfBX3J4sF91b3ugX7XYsFDveh+Y9zFffzi/d693SL98cIi/prBftSiwWL/lwFi/tq+yj7MPuH
iwj7iIv7Kfcwi/dqCIv6XAX7UosFi/5rBYv7x/d6+3T39YsI+yQcBo4V9yT3QwX3IvtDBfdHiwWL
lAX7gPefBfs/iwX7f/ufBYuCBQ73ofmPcxX384v3evd0i/fHCIv6awX7UosFi/5cBYv7avso+zD7
h4sI+4iL+yn3MIv3agiL+lwF+1KLBYv+awWL+8f3evt09/WLCPtmHAahFcyLwMGLzAiLzFbASosI
SYtWVotKCItKwFXNiwj4OYsVzIvAwYvMCIvMVsBKiwhJi1ZWi0oIi0rAVc2LCA73ofmPcxX384v3
evd0i/fHCIv6awX7UosFi/5cBYv7avso+zD7h4sI+4iL+yn3MIv3agiL+lwF+1KLBYv+awWL+8f3
evt09/WLCPcXHAatFe2Lxd2P9xII+w+LBYRRe3RqiwhIi0XgI4sIIItYM4f7DAj3EosFjbKbs66L
CL6L6DjuiwgO96H5j3MV9/OL93r3dIv3xwiL+msF+1KLBYv+XAWL+2r7KPsw+4eLCPuIi/sp9zCL
92oIi/pcBftSiwWL/msFi/vH93r7dPf1iwj3qRwHXxX8vosFi/siBfi+iwUO96H5j3MV9/OL93r3
dIv3xwiL+msF+1KLBYv+XAWL+2r7KPsw+4eLCPuIi/sp9zCL92oIi/pcBftSiwWL/msFi/vH93r7
dPf1iwiLHAaHFfc3i/cT9xGL9zII+xiLBYswSUsviwgvi0nLi+YI+xiLBYv7M/cU+xD3NosIDveh
+Y9zFffzi/d693SL98cIi/prBftSiwWL/lwFi/tq+yj7MPuHiwj7iIv7Kfcwi/dqCIv6XAX7UosF
i/5rBYv7x/d6+3T39YsIixwGHRX3Jov3CfcEi/cfCIv3H/sJ9wP7JosI+yaL+wn7A4v7HwiL+x/3
CfsE9yaLCIv3EhVGi1PCi9EIi9DCw9GLCNGLwlOLRgiLRVNURosIDveh+Y9zFffzi/d693SL98cI
i/prBftSiwWL/lwFi/tq+yj7MPuHiwj7iIv7Kfcwi/dqCIv6XAX7UosFi/5rBYv7x/d6+3T39YsI
94EcBnwV93H3ugX7XYsF+zz7ugX7SIsV9z73ugX7XIsF+wn7ugUO96H5j3MVjIuMi4uLCCdRP02L
KQiL+xH0RvcWiwjdi8ams6IIUPcVBXJ8bH5miwhTi3Cpi7wIi/dk+NJ4i/igCIv6awX7UosFi/5c
BYv7avso+zD7h4sI+4iL+yn3MIv3agiL+lwF+1KLBYv+awWL+8f3evt09/WLCA73MvjsixX3b4sF
+LIcBdIF+16LBfvH/ggFay9c+yJM+24ITfdpW/cnaucI+8/6CAX7XIsFDvmP+F6LFfdyiwX3k/pE
Baj3AKHwofcOCKL7F6MipSwI95T+RAX3cYsF+CwcBdIF+1iLBft//iYFa/sSbfsVcfseCG/3Hm33
FWr3Egj7g/omBftsiwX7hf4mBWn7FG77F3D7IAhw9yBu9xdr9xQI+4D6JgX7VosFDvmP+F6LFfdy
iwX3k/pEBaj3AKHwofcOCKL7F6MipSwI95T+RAX3cYsF+CwcBdIF+1iLBft//iYFa/sSbfsVcfse
CG/3Hm33FWr3Egj7g/omBftsiwX7hf4mBWn7FG77F3D7IAhw9yBu9xdr9xQI+4D6JgX7VosF+cH3
OBX3JPdDBfci+0MF90eLBYuUBfuA958F+z+LBft/+58Fi4IFDvcixIsV92yLBfeb+A4F2PcCsMW8
6Qi9Ka9U1vsBCPeZ/A4F92+LBfyl+ZYF+In5ZAX7a4sF+2/70AUz+xNnUVYjCFX0aMM09xQI+2v3
0AX7cIsF+In9awUO9xv47IsV91KLBYv49gX4uPoEBftviwX7uvx1BVs8Y0djKwhj6GPPWd0I+7v4
dQX7cIsF+Lj+BAUO9xv47IsV91KLBYv49gX4uPoEBftviwX7uvx1BVs8Y0djKwhj6GPPWd0I+7v4
dQX7cIsF+Lj+BAWb+pYV9yeLBfdW97oF+12LBQ73G/jsixX3UosFi/j2Bfi4+gQF+2+LBfu6/HUF
WzxjR2MrCGPoY89Z3Qj7u/h1BftwiwX4uP4EBVr6qBX3JPdDBfci+0MF90eLBYuUBfuA958F+z+L
Bft/+58Fi4IFDvcb+OyLFfdSiwWL+PYF+Lj6BAX7b4sF+7r8dQVbPGNHYysIY+hjz1ndCPu7+HUF
+3CLBfi4/gQF+wf6uxXMi8DBi8wIi8xWwEqLCEmLVlaLSgiLSsBVzYsI+DmLFcyLwMGLzAiLzFbA
SosISYtWVotKCItKwFXNiwgOrPcWixX6oIsFi/c8BfyiiwUoiymKKYcIwdLB1LzTCPkk+mMFi/cc
Bf6giwWL+zwF+J+LBe6L74zujwhYSFhHXkgI/S7+cwUOrPcWixX6oIsFi/c8BfyiiwUoiymKKYcI
wdLB1LzTCPkk+mMFi/ccBf6giwWL+zwF+J+LBe6L74zujwhYSFhHXkgI/S7+cwX4RxwF3hX3J4sF
91b3ugX7XYsFDqz3FosV+qCLBYv3PAX8oosFKIspiimHCMHSwdS80wj5JPpjBYv3HAX+oIsFi/s8
BfifiwXui++M7o8IWEhYR15ICP0u/nMF+JYcBgMV0IvEwIvNCIvNUsBGiwhHi1JWi0kIi0nEVs+L
CA6s9xaLFfqgiwWL9zwF/KKLBSiLKYophwjB0sHUvNMI+ST6YwWL9xwF/qCLBYv7PAX4n4sF7ovv
jO6PCFhIWEdeSAj9Lv5zBfgGHAcEFftFiwWLggX3f/ufBfc/iwX3gPefBYuUBftHiwX7IvtDBQ4i
+GtxFfdRi/TusdoIl4sFi/ssBfdFiwWL+XUFi/fx+6G5+yqLCPtBi/tUTTX7Xwj3QVIFrtni4fc1
iwj3L4vaO4v7HwiLhQWLODOR+1tyCPtjcft4XIv7lAiL+3D3PfsQ92iLCKr3MxX7Gosqx4v3CAiL
9xP3B7X3F5wI0JT3WJ+prgiL+y8Fi/sd+wP7GvtbiwgOIvhrcRX3UYv07rHaCJeLBYv7LAX3RYsF
i/l1BYv38fuhufsqiwj7QYv7VE01+18I90FSBa7Z4uH3NYsI9y+L2juL+x8Ii4UFizgzkftbcgj7
Y3H7eFyL+5QIi/tw9z37EPdoiwiq9zMV+xqLKseL9wgIi/cT9we19xecCNCU91ifqa4Ii/svBYv7
HfsD+xr7W4sIdPr/FfcniwX3Vve6BftdiwUOIvhrcRX3UYv07rHaCJeLBYv7LAX3RYsFi/l1BYv3
8fuhufsqiwj7QYv7VE01+18I90FSBa7Z4uH3NYsI9y+L2juL+x8Ii4UFizgzkftbcgj7Y3H7eFyL
+5QIi/tw9z37EPdoiwiq9zMV+xqLKseL9wgIi/cT9we19xecCNCU91ifqa4Ii/svBYv7HfsD+xr7
W4sIwxwEdhX3N4v3E/cRi/cyCPsYiwWLMElLL4sIL4tJy4vmCPsYiwWL+zP3FPsQ9zaLCA4i+Gtx
FfdRi/TusdoIl4sFi/ssBfdFiwWL+XUFi/fx+6G5+yqLCPtBi/tUTTX7Xwj3QVIFrtni4fc1iwj3
L4vaO4v7HwiLhQWLODOR+1tyCPtjcft4XIv7lAiL+3D3PfsQ92iLCKr3MxX7Gosqx4v3CAiL9xP3
B7X3F5wI0JT3WJ+prgiL+y8Fi/sd+wP7GvtbiwgzHAR9Ffck90MF9yL7QwX3R4sFi5QF+4D3nwX7
P4sF+3/7nwWLggUOIvhrcRX3UYv07rHaCJeLBYv7LAX3RYsFi/l1BYv38fuhufsqiwj7QYv7VE01
+18I90FSBa7Z4uH3NYsI9y+L2juL+x8Ii4UFizgzkftbcgj7Y3H7eFyL+5QIi/tw9z37EPdoiwiq
9zMV+xqLKseL9wgIi/cT9we19xecCNCU91ifqa4Ii/svBYv7HfsD+xr7W4sI+y4cBJAVzIvAwYvM
CIvMVsBKiwhJi1ZWi0oIi0rAVc2LCPg5ixXMi8DBi8wIi8xWwEqLCEmLVlaLSgiLSsBVzYsIDiL4
a3EV91GL9O6x2giXiwWL+ywF90WLBYv5dQWL9/H7obn7KosI+0GL+1RNNftfCPdBUgWu2eLh9zWL
CPcvi9o7i/sfCIuFBYs4M5H7W3II+2Nx+3hci/uUCIv7cPc9+xD3aIsIqvczFfsaiyrHi/cICIv3
E/cHtfcXnAjQlPdYn6muCIv7LwWL+x37A/sa+1uLCHz6/xX3KIsF+yD3ugX7XYsFDiL4a3EV91GL
9O6x2giXiwWL+ywF90WLBYv5dQWL9/H7obn7KosI+0GL+1RNNftfCPdBUgWu2eLh9zWLCPcvi9o7
i/sfCIuFBYs4M5H7W3II+2Nx+3hci/uUCIv7cPc9+xD3aIsIqvczFfsaiyrHi/cICIv3E/cHtfcX
nAjQlPdYn6muCIv7LwWL+x37A/sa+1uLCPfhHAVOFfy+iwWL+yIF+L6LBQ4i+GtxFfdRi/TusdoI
l4sFi/scBYqLBfsCQU47iy0Ii/sR9Eb3FosI3YvGprOiCFD3FAV2f2t8Y4sIU4twqYu7CIvf2bzl
ywiL+XUFi/fx+6G5+yqLCPtBi/tUTTX7Xwj3QVIFrtni4fc1iwj3L4vaO4v7HwiLhQWLODOR+1ty
CPtjcft4XIv7lAiL+3D3PfsQ92iLCKr3MxX7Gosqx4v3CAiL9xP3B7X3F5wI0JT3WJ+prgiL+y8F
i/sd+wP7GvtbiwgOIvhrcRX3UYv07rHaCJeLBYv7LAX3RYsFi/l1BYv38fuhufsqiwj7QYv7VE01
+18I90FSBa7Z4uH3NYsI9y+L2juL+x8Ii4UFizgzkftbcgj7Y3H7eFyL+5QIi/tw9z37EPdoiwji
HAS/Ffcli/cK9wSL9yAIi/cf+wr3BPsliwj7JYv7CvsEi/sfCIv7IPcK+wT3JYsIU/60FfsaiyrH
i/cICIv3E/cHtfcXnAjQlPdYn6muCIv7LwWL+x37A/sa+1uLCMMcBJ4VRotTw4vRCIvQwsPRiwjR
i8NTi0YIi0VTU0WLCA4i+GtxFfdRi/TusdoIl4sFi/ssBfdFiwWL+XUFi/fx+6G5+yqLCPtBi/tU
TTX7Xwj3QVIFrtni4fc1iwj3L4vaO4v7HwiLhQWLODOR+1tyCPtjcft4XIv7lAiL+3D3PfsQ92iL
CKr3MxX7Gosqx4v3CAiL9xP3B7X3F5wI0JT3WJ+prgiL+y8Fi/sd+wP7Gvtbiwj3TxwEnBXti8Xd
j/cSCPsPiwWEUXt0aosISItF4COLCCCLWDOH+wwI9xKLBY2ym7Ouiwi+i+g47osIDvkE+GxxFfdQ
i/dI68D3DAjV+xf3KTj3V4sI93yL9zr3Cb/3Pgj7Q7gFYPsGKFH7GYsI+1eL+x33FYL3fQj5vYsF
i9YFi/gx+4v3JvuBiwj7OYv7D0Y8+wgIPPcx+zWn+weLCPtBi/tUTTX7Xwj3QVIFrtnj4fc0iwj3
L4vYOov7HgiLIgX7iIsF+2+L+5U+i/uTCIv7cPc9+xD3aYsI9+b4oBWLLQWL+x37Afsa+1uLCPsa
iyrHi/cICIv3FPcfyPcyiwj4J/csFZb3PvcM9yz3VYsI90mL9wn7HIz7TggOivk5cxX3q4v3Vvd0
i/f4CIv39vtX93L7q4sI+26LRvsaZlAIfYsFi/i7BftIiwWLHPouBfdCiwWL90EFn4sFsE3W+xv3
aYsIcPc1Fftfi/sD90CL940Ii/eL9wD3Ovdiiwj3aIv0+0mL+3wIi/t/+wD7TvtliwgOivk5cxX3
q4v3Vvd0i/f4CIv39vtX93L7q4sI+26LRvsaZlAIfYsFi/i7BftIiwWLHPiMBfdIiwWL+OMFmYsF
sE3W+xv3aYsIcPc1Fftfi/sD90CL940Ii/eL9wD3Ovdiiwj3aIv0+0mL+3wIi/t/+wD7TvtliwgO
Nvj5cxX3b4v3RvcLx/dbCPtAvAVq+w0lNvsqiwj7c4sk91eL93AIi/dz8vdY93OLCPcni+85rPsH
CPdBvAVO91f7RPcG+2yLCPvEi/th+3qL+/IIi/vt92H7e/fEiwgONviK/DYV9wuLBfc0i9K/i/cK
CIv3AFC8+xaQCIvLBfdYnPcw9wfC90wI+0C8BWr7DSU2+yqLCPtziyT3V4v3cAiL93Py91j3c4sI
9yeL7zms+wcI90G8BU73V/tE9wb7bIsI+8SL+2H7eov78giL+9j3Sft096ZyCHb7NQXdiwXUi6R7
i1oIi1pyekKLCPsKiwUONvj5cxX3b4v3RvcLx/dbCPtAvAVq+w0lNvsqiwj7c4sk91eL93AIi/dz
8vdY93OLCPcni+85rPsHCPdBvAVO91f7RPcG+2yLCPvEi/th+3qL+/IIi/vt92H7e/fEiwg8HAUI
FfcniwX3Vve6BftdiwUONvj5cxX3b4v3RvcLx/dbCPtAvAVq+w0lNvsqiwj7c4sk91eL93AIi/dz
8vdY93OLCPcni+85rPsHCPdBvAVO91f7RPcG+2yLCPvEi/th+3qL+/IIi/vt92H7e/fEiwj7JBwF
GhX3JPdDBfci+0MF90eLBYuUBfuA958F+z+LBft/+58Fi4IFDjb4+XMV92+L90b3C8f3Wwj7QLwF
avsNJTb7KosI+3OLJPdXi/dwCIv3c/L3WPdziwj3J4vvOaz7Bwj3QbwFTvdX+0T3Bvtsiwj7xIv7
Yft6i/vyCIv77fdh+3v3xIsIixwFLRXQi8TAi80Ii81SwEaLCEeLUlaLSQiLScRWz4sIDjb4+XMV
92+L90b3C8f3Wwj7QLwFavsNJTb7KosI+3OLJPdXi/dwCIv3c/L3WPdziwj3J4vvOaz7Bwj3QbwF
TvdX+0T3Bvtsiwj7xIv7Yft6i/vyCIv77fdh+3v3xIsI+yQcBi4V+0WLBYuCBfd/+58F9z+LBfeA
958Fi5QF+0eLBfsi+0MFDor41XMV92mL1vcbsMkIn4sFi/tBBfdCiwWLHAXSBftIiwWL/LsFfYsF
ZsZG9xr7bosI+6uL+1f7cov79giL+/j3Vvt096uLCKb3NRX7ZYv7APdOi/d/CIv3fPT3Sfdoiwj3
Yov3APs6i/uLCIv7jfsD+0D7X4sIDor41XMV92mL1vcbsMkIn4sFi/tBBfdCiwWLHATTBfcoiwWL
9x4F+yiLBYv3CQX7SIsFi/sJBfvSiwWL+x4F99KLBYv7vAV9iwVmxkb3Gvtuiwj7q4v7V/tyi/v2
CIv7+PdW+3T3q4sIpvc1Fftli/sA906L938Ii/d89PdJ92iLCPdii/cA+zqL+4sIi/uN+wP7QPtf
iwgO91v41XMV92mL1vcbsMkIn4sFi/tBBfdCiwWLHAXSBftIiwWL/LsFfYsFZsZG9xr7bosI+6uL
+1f7cov79giL+/j3Vvt096uLCKb3NRX7ZYv7APdOi/d/CIv3fPT3Sfdoiwj3Yov3APs6i/uLCIv7
jfsD+0D7X4sI+Qj6qRX3FIsFv/gOBftIiwUOTvkIcxX3eYv3O/cHv/c9CPtCuwVh+wYoUfsYiwj7
Wov7HPcUgvd+CPm8iwWL1gWL+DH7jvcm+4GLCPvFi/ta+4OL++sIi/vs91z7evfYiwj76fk2FZb3
P/cJ9yv3VIsI90yL8vsYnPtSCA5O+QhzFfd5i/c79we/9z0I+0K7BWH7BihR+xiLCPtai/sc9xSC
934I+byLBYvWBYv4MfuO9yb7gYsI+8WL+1r7g4v76wiL++z3XPt699iLCPvp+TYVlvc/9wn3K/dU
iwj3TIvy+xic+1II/Jr5HxXMi8DBi8wIi8xWwEqLCEmLVlaLSgiLSsBVzYsI+DmLFcyLwMGLzAiL
zFbASosISYtWVotKCItKwFXNiwgOTvkIcxX3eYv3O/cHv/c9CPtCuwVh+wYoUfsYiwj7Wov7HPcU
gvd+CPm8iwWL1gWL+DH7jvcm+4GLCPvFi/ta+4OL++sIi/vs91z7evfYiwj76fk2FZb3P/cJ9yv3
VIsI90yL8vsYnPtSCPwP+PoV9yiLBfsg97oF+12LBQ5O+QhzFfd5i/c79we/9z0I+0K7BWH7BihR
+xiLCPtai/sc9xSC934I+byLBYvWBYv4MfuO9yb7gYsI+8WL+1r7g4v76wiL++z3XPt699iLCPvp
+TYVlvc/9wn3K/dUiwj3TIvy+xic+1II/Bf4+hX3J4sF91b3ugX7XYsFDk75CHMV93mL9zv3B7/3
PQj7QrsFYfsGKFH7GIsI+1qL+xz3FIL3fgj5vIsFi9YFi/gx+473JvuBiwj7xYv7WvuDi/vrCIv7
7Pdc+3r32IsI++n5NhWW9z/3Cfcr91SLCPdMi/L7GJz7Ugj8WPkMFfck90MF9yL7QwX3R4sFi5QF
+4D3nwX7P4sF+3/7nwWLggUOTvkIcxX3eYv3O/cHv/c9CPtCuwVh+wYoUfsYiwj7Wov7HPcUgvd+
CPm8iwWL1gWL+DH7jvcm+4GLCPvFi/ta+4OL++sIi/vs91z7evfYiwj76fk2FZb3P/cJ9yv3VIsI
90yL8vsYnPtSCGz53RX8vosFi/siBfi+iwUOTvkIcxX3eYv3O/cHv/c9CPtCuwVh+wYoUfsYiwj7
Wov7HPcUgvd+CPm8iwWL1gWL+DH7jvcm+4GLCPvFi/ta+4OL++sIi/vs91z7evfYiwj76fk2FZb3
P/cJ9yv3VIsI90yL8vsYnPtSCPvI+QUV9zeL9xP3EYv3Mgj7GIsFizBJSy+LCC+LScuL5gj7GIsF
i/sz9xT7EPc2iwgOTvkIcxX3eYv3O/cHv/c9CPtCuwVh+wYoUfsYiwj7Wov7HPcUgvd+CPm8iwWL
1gWL+DH7jvcm+4GLCPvFi/ta+4OL++sIi/vs91z7evfYiwj76fk2FZb3P/cJ9yv3VIsI90yL8vsY
nPtSCPvI+R8V0IvEwIvNCIvNUsBGiwhHi1JWi0kIi0nEVs+LCA5O+QhzFbWLtI+xkghQOmVDiz8I
i/sR9Eb3FosI3YvGprOiCFD3FQVyfGx+ZosIU4twqYu8CIv3Avcz9wnZ93EIjZGNkY2RCPtCuwVh
+wYoUfsYiwj7Wov7HPcUgvd+CPm8iwWL1gWL+DH7jvcm+4GLCPvFi/ta+4OL++sIi/vs91z7evfY
iwj76fk2FZb3P/cJ9yv3VIsI90yL8vsYnPtSCA5O+QhzFfd5i/c79we/9z0I+0K7BWH7BihR+xiL
CPtai/sc9xSC934I+byLBYvWBYv4MfuO9yb7gYsI+8WL+1r7g4v76wiL++z3XPt699iLCPvp+TYV
lvc/9wn3K/dUiwj3TIvy+xic+1II/Fj6IBX7RYsFi4IF93/7nwX3P4sF94D3nwWLlAX7R4sF+yL7
QwUO/IX5OvryFfuWiwWL9wEFi/cAu8X3A4sIvYungJ6FCL33LgVwl1OdNosI+zeL+y8oi/tWCIv7
KQX7cIsFi/suBfdwiwWL/lgF90iLBYv6WAX3losFDvz39zKLFfdIiwWLHATLBYv3ALvF9wOLCL2L
p4CehQi99y4FcJdTnTaLCPs3i/svKIv7VggOjPj3/E4V96SL92v3EIv3tQiLHAR7BftDiwWL+0cF
eosFZcdD9xn7bIsI+6uL+1n7cov77giL+/P3YPtX96CLCPdsi9L3D7HLCJyLBYv7dAWL+0z7FTn7
RosI+1mLRe9czAj7Ji0F0PsP9yMi94yLCIb5ABX7Zov7Afc0i/d6CIv3c/X3SPdpiwj3Yov3APs6
i/uBCIv7iPsD+yb7X4sIDoz49/xOFfeki/dr9xCL97UIixwEewX7Q4sFi/tHBXqLBWXHQ/cZ+2yL
CPuri/tZ+3KL++4Ii/vz92D7V/egiwj3bIvS9w+xywiciwWL+3QFi/tM+xU5+0aLCPtZi0XvXMwI
+yYtBdD7D/cjIveMiwiG+QAV+2aL+wH3NIv3egiL93P190j3aYsI92KL9wD7Oov7gQiL+4j7A/sm
+1+LCPsl+uQV9yT3QwX3IvtDBfdHiwWLlAX7gPefBfs/iwX7f/ufBYuCBQ6M+Pf8ThX3pIv3a/cQ
i/e1CIscBHsF+0OLBYv7RwV6iwVlx0P3Gftsiwj7q4v7Wftyi/vuCIv78/dg+1f3oIsI92yL0vcP
scsInIsFi/t0BYv7TPsVOftGiwj7WYtF71zMCPsmLQXQ+w/3IyL3jIsIhvkAFftmi/sB9zSL93oI
i/dz9fdI92mLCPdii/cA+zqL+4EIi/uI+wP7JvtfiwiK+t0V9zeL9xP3EYv3Mgj7GIsFizBJSy+L
CC+LScuL5gj7GIsFi/sz9xT7EPc2iwgOjPj3/E4V96SL92v3EIv3tQiLHAR7BftDiwWL+0cFeosF
ZcdD9xn7bIsI+6uL+1n7cov77giL+/P3YPtX96CLCPdsi9L3D7HLCJyLBYv7dAWL+0z7FTn7RosI
+1mLRe9czAj7Ji0F0PsP9yMi94yLCIb5ABX7Zov7Afc0i/d6CIv3c/X3SPdpiwj3Yov3APs6i/uB
CIv7iPsD+yb7X4sIivr3FdCLxMCLzQiLzVLARosIR4tSVotJCItJxFbPiwgOjPj3/E4V96SL92v3
EIv3tQiLHAR7BftDiwWL+0cFeosFZcdD9xn7bIsI+6uL+1n7cov77giL+/P3YPtX96CLCPdsi9L3
D7HLCJyLBYv7dAWL+0z7FTn7RosI+1mLRe9czAj7Ji0F0PsP9yMi94yLCIb5ABX7Zov7Afc0i/d6
CIv3c/X3SPdpiwj3Yov3APs6i/uBCIv7iPsD+yb7X4sIO/qyFfcyiwWL9wwFi+Grzr/bCPsB0QVP
TkIgi/sSCA5f9+b5MhWL91P3DfcB9zWLCPcwi+ski/tACIv9SwX3SYsFi/laBYv3r/st9x/7dosI
+yaL+wlQQvspCIv4ygX7SIsFixz6LgX3SIsFDl/35vkyFYv3U/cN9wH3NYsI9zCL6ySL+0AIi/1L
BfdJiwWL+VoFi/ev+y33H/t2iwj7Jov7CVBC+ykIi/fLBffRiwWL9x4F+9GLBYv3CQX7SIsFi/sJ
BfspiwWL+x4F9ymLBYsc+y0F90iLBQ5f9+b5MhWL91P3DfcB9zWLCPcwi+ski/tACIv9SwX3SYsF
i/laBYv3r/st9x/7dosI+yaL+wlQQvspCIv4ygX7SIsFixz6LgX3SIsF+34cBnYV9yT3QwX3IvtD
BfdHiwWLlAX7gPefBfs/iwX7f/ufBYuCBQ79i/cyixX3SIsFi/ryBftIiwXm90sV0IvEwIvNCIvN
UsBGiwhHi1JWi0kIi0nEVs+LCA79i/cyixX3SIsFi/ryBftIiwUO/Yv3MosV90iLBYv68gX7SIsF
+wv3SxXMi8DBi8wIi8xWwEqLCEmLVlaLSgiLSsBVzYsI+DmLFcyLwMGLzAiLzFbASosISYtWVotK
CItKwFXNiwgO/Yv3MosV90iLBYv68gX7SIsF93L3VxXti8Xdj/cSCPsPiwWEUXt0aosISItF4COL
CCCLWDOH+wwI9xKLBY2ym7Ouiwi+i+g47osIDv2L9zKLFfdIiwWL+vIF+0iLBZ/3JhX3KIsF+yD3
ugX7XYsFDv2L9zKLFfdIiwWL+vIF+0iLBZf3JhX3J4sF91b3ugX7XYsFDv2L9zKLFfdIiwWL+vIF
+0iLBVb3OBX3JPdDBfci+0MF90eLBYuUBfuA958F+z+LBft/+58Fi4IFDv2L9zKLFfdIiwWL+vIF
+0iLBfgE+AkV/L6LBYv7IgX4vosFDv2L9zKLFfdIiwWL+vIF+0iLBeb3MRX3N4v3E/cRi/cyCPsY
iwWLMElLL4sIL4tJy4vmCPsYiwWL+zP3FPsQ9zaLCA79i/d0/EgV3YvGprOiCFD3FQVyfGx+ZosI
U4twqYu8CIvf28fjyQiL+vIF+0iLBYv+4wX7AEJOMYstCIv7EfRG9xaLCKQcBskV0IvEwIvNCIvN
UsBGiwhHi1JWi0kIi0nEVs+LCA77m/kh+vIVixz7UgWL+wNdTiOLCGqLBYv7OgWviwX3bYv3BPcR
ivdpCIscBK4F/Tj+8hX3SIsFi/ryBftIiwXm90sV0IvEwIvNCIvNUsBGiwhHi1JWi0kIi0nEVs+L
CPiDixXQi8TAi80Ii81SwEaLCEeLUlaLSQiLScRWz4sIDv2L9zH68hWLHPtSBYv7A11OI4sIaosF
i/s6Ba+LBfdti/cE9xGK92kIixwErgUx90sV0IvEwIvNCIvNUsBGiwhHi1JWi0kIi0nEVs+LCA79
i/cx+vIVixz7UgWL+wNdTiOLCGqLBYv7OgWviwX3bYv3BPcRivdpCIscBK4F+373OBX3JPdDBfci
+0MF90eLBYuUBfuA958F+z+LBft/+58Fi4IFDvsX9zKLFfdIiwWL+DAF9wr3AwX4LfyfBfd7iwX8
i/kSBfho+HQF+3OLBfxy/IEFdYsFi/n1BftIiwUO+xf3MosV90iLBYv4MAX3CvcDBfgt/J8F93uL
BfyL+RIF+Gj4dAX7c4sF/HL8gQV1iwWL+fUF+0iLBfeMHPhBFfceiwX3E/gLBftMiwUO/Yv35hwF
0hX7SIsFixz6LgX3SIsFDv2L9+YcBdIV+0iLBYv8ygX7PikFi/s1Bfc+7QWL/Y8F90iLBYv5+AX3
POwFi/c1Bfs8KgUO/Jv35hwF0hX7SIsFixz6LgX3SIsF95v49hXWi8fHi9YIi9ZPx0CLCECLT0+L
QAiLQMdP1osIDv2L9+YcBdIV+0iLBYsc+i4F90iLBfs9HAZkFfcniwX3Vve6BftdiwUO/Yv35hwF
0hX7SIsFixz6LgX3SIsF+578gRX3HosF9xP4CwX7TIsFDvzD9+YcBdIV+0iLBYsc+i4F90iLBfcj
HASeFfcUiwW/+A4F+0iLBQ74r/cyixX3SIsFi/lUBYv3RvcL5/cXiwj3EovoOIv7EAiL/ZMF90iL
BYv5bgWL9yHn8vcriwj3DIv0S4v7NQiL/YEF90mLBYv5hgWL95f7MvcR+1aLCPs2i/sdNFb7IQhj
9x4p5fsniwj7GIv7EkFU+ysIivdhBftDiwUOXvfm+TIVi/dT9w33Afc1iwj3MIvrJIv7QAiL/UsF
90iLBYv5WgWL96/7LPcf+3aLCPsqi/sMTEP7MgiK92MF+0GLBYv+8gX3SIsFDl735vkyFYv3U/cN
9wH3NYsI9zCL6ySL+0AIi/1LBfdIiwWL+VoFi/ev+yz3H/t2iwj7Kov7DExD+zIIivdjBftBiwWL
/vIF90iLBfgiHAUhFe2Lxd2P9xII+w+LBYRRe3RqiwhIi0XgI4sIIItYM4f7DAj3EosFjbKbs66L
CL6L6DjuiwgOXvkm/DYVn4a0h7aLCPdSi/Dli/c6CIv3PwWKiwWL+VoFi/ev+yz3H/t2iwj7Kov7
DExD+zIIivdjBftBiwWL/vIF90iLBYv5MgWL91P3DfcB9zWLCPcwi+ski/tACIv97gWLRmlr+wSL
CH6Laox1jwgOXvfm+TIVi/dT9w33Afc1iwj3MIvrJIv7QAiL/UsF90iLBYv5WgWL96/7LPcf+3aL
CPsqi/sMTEP7MgiK92MF+0GLBYv+8gX3SIsF91AcBPAV9yeLBfdW97oF+12LBQ5e9+b5MhWL91P3
DfcB9zWLCPcwi+ski/tACIv9SwX3SIsFi/laBYv3r/ss9x/7dosI+yqL+wxMQ/syCIr3YwX7QYsF
i/7yBfdIiwXn/IEV9x6LBfcT+AsF+0yLBQ5e9+b5MhWL91P3DfcB9zWLCPcwi+ski/tACIv9SwX3
SIsFi/laBYv3r/ss9x/7dosI+yqL+wxMQ/syCIr3YwX7QYsFi/7yBfdIiwX3DxwGFhX7RYsFi4IF
93/7nwX3P4sF94D3nwWLlAX7R4sF+yL7QwUOcPj5cxX3xYv3Yvd7i/ftCIv38vti93r7xYsI+8SL
+2H7eov78giL++33Yft798SLCIv3NRX7c4sk91eL93AIi/dz8vdY93OLCPd2i/L7WYv7cgiL+3Ak
+1f7dosIDnD4+XMV98WL92L3e4v37QiL9/L7Yvd6+8WLCPvEi/th+3qL+/IIi/vt92H7e/fEiwiL
9zUV+3OLJPdXi/dwCIv3c/L3WPdziwj3dovy+1mL+3IIi/twJPtX+3aLCPtmHASMFcyLwMGLzAiL
zFbASosISYtWVotKCItKwFXNiwj4OYsVzIvAwYvMCIvMVsBKiwhJi1ZWi0oIi0rAVc2LCA5w+Plz
FffFi/di93uL9+0Ii/fy+2L3evvFiwj7xIv7Yft6i/vyCIv77fdh+3v3xIsIi/c1FftziyT3V4v3
cAiL93Py91j3c4sI93aL8vtZi/tyCIv7cCT7V/t2iwj3FxwEmBXti8Xdj/cSCPsPiwWEUXt0aosI
SItF4COLCCCLWDOH+wwI9xKLBY2ym7Ouiwi+i+g47osIDnD4+XMV98WL92L3e4v37QiL9ypl9xRI
7Aj3EPcmBSHlBfsG+xkFOM0hr/sNiwj7xIv7Yft6i/vyCIv7Ja/7EMsrCPsN+yIF9jEF9wH3EwXe
R/cAZfcPiwiL9zUVNotIp1e6CPh8+NAFqUeaO4s3CIv7cCT7V/t2iwj7sfdXFW/MfteL2giL93Py
91j3c4sI3ovNcb5eCA5w+PlzFffFi/di93uL9+0Ii/fy+2L3evvFiwj7xIv7Yft6i/vyCIv77fdh
+3v3xIsIi/c1FftziyT3V4v3cAiL93Py91j3c4sI93aL8vtZi/tyCIv7cCT7V/t2iwhE+vsV9yiL
Bfsg97oF+12LBQ5w+PlzFffFi/di93uL9+0Ii/fy+2L3evvFiwj7xIv7Yft6i/vyCIv77fdh+3v3
xIsIi/c1FftziyT3V4v3cAiL93Py91j3c4sI93aL8vtZi/tyCIv7cCT7V/t2iwg8+vsV9yeLBfdW
97oF+12LBQ5w+PlzFffFi/di93uL9+0Ii/fy+2L3evvFiwj7xIv7Yft6i/vyCIv77fdh+3v3xIsI
i/c1FftziyT3V4v3cAiL93Py91j3c4sI93aL8vtZi/tyCIv7cCT7V/t2iwj7JBwEeRX3JPdDBfci
+0MF90eLBYuUBfuA958F+z+LBft/+58Fi4IFDnD4+XMV98WL92L3e4v37QiL9/L7Yvd6+8WLCPvE
i/th+3qL+/IIi/vt92H7e/fEiwiL9zUV+3OLJPdXi/dwCIv3c/L3WPdziwj3dovy+1mL+3IIi/tw
JPtX+3aLCPepHAVKFfy+iwWL+yIF+L6LBQ5w+PlzFffFi/di93uL9+0Ii/fy+2L3evvFiwj7xIv7
Yft6i/vyCIv77fdh+3v3xIsIi/c1FftziyT3V4v3cAiL93Py91j3c4sI93aL8vtZi/tyCIv7cCT7
V/t2iwiLHARyFfc3i/cT9xGL9zII+xiLBYswSUsviwgvi0nLi+YI+xiLBYv7M/cU+xD3NosIDnD4
+XMV98WL92L3e4v37QiL9/L7Yvd6+8WLCPvEi/th+3qL+/IIi/vt92H7e/fEiwiL9zUV+3OLJPdX
i/dwCIv3c/L3WPdziwj3dovy+1mL+3IIi/twJPtX+3aLCPeB+vsV93H3ugX7XYsF+zz7ugX7SIsV
9z73ugX7XIsF+wn7ugUO+az4+XMV91CL9yvj4/cpCOL7KfctM/ddiwj3eYv3O/cHv/c9CPtCuwVh
+wYoUfsYiwj7Wov7HPcUgvd+CPm8iwWL1gWL+DH7jvcm+4GLCPtPi/snMTX7KQg09yv7K+P7UYsI
+8SL+2H7eov78giL++33Yft798SLCIv3NRX7c4sk91eL93AIi/dz8vdY93OLCPd2i/L7WYv7cgiL
+3Ak+1f7dosI+KP4lRWW9z/3Cfcr91SLCPdMi/L7GJz7UggOivcy/DYV90iLBYv44wWZiwWwTdb7
G/dpiwj3q4v3Vvd0i/f4CIv39vtX93L7q4sI+26LRvsaZlAId4sFi/dHBftCiwX4gP5pFftfi/sD
90CL940Ii/eL9wD3Ovdiiwj3aIv0+0mL+3wIi/t/+wD7TvtliwgOivrc/DYVixwGAAX7QosFi/tH
BXeLBWbGRvca+26LCPuri/tX+3KL+/YIi/v491b7dPeriwj3aYvW9xuwyQiZiwWL/OMF+8z4vxX7
ZYv7APdOi/d/CIv3fPT3Sfdoiwj3Yov3APs6i/uLCIv7jfsD+0D7X4sIDvx49zKLFfdIiwWL+VAF
i/cr9wr3Afc1iwi7i7yDlokIi/dJBXaMX41xiwj7GYv7CEBi+wUIf4sFi/dABftCiwUO/Hj3MosV
90iLBYv5UAWL9yv3CvcB9zWLCLuLvIOWiQiL90kFdoxfjXGLCPsZi/sIQGL7BQh/iwWL90AF+0KL
BfdS9yYV9yeLBfdW97oF+12LBQ78ePcyixX3SIsFi/lQBYv3K/cK9wH3NYsIu4u8g5aJCIv3SQV2
jF+NcYsI+xmL+whAYvsFCH+LBYv3QAX7QosFNRz5tRX3HosF9xP4CwX7TIsFDvx49zKLFfdIiwWL
+VAFi/cr9wr3Afc1iwi7i7yDlokIi/dJBXaMX41xiwj7GYv7CEBi+wUIf4sFi/dABftCiwX3EfhM
FftFiwWLggX3f/ufBfc/iwX3gPefBYuUBftHiwX7IvtDBQ77QviucxX3mov3R/cji/dYCIv3LSzw
+1+7CPs9swX7F6pSuYveCIvo79D3GYsI9ySLyj2qOwj3N7UFWPcx+w33BPt6iwj7gov7RPsai/tU
CIv7Mewn919bCPdOXwX3AnHBWIs+CIsvJz77MIsI+xqLMMJr9w8I+z9iBbP7Vfc0Jfd6iwgO+0L4
rnMV95qL90f3I4v3WAiL9y0s8Ptfuwj7PbMF+xeqUrmL3giL6O/Q9xmLCPcki8o9qjsI9ze1BVj3
MfsN9wT7eosI+4KL+0T7Gov7VAiL+zHsJ/dfWwj3Tl8F9wJxwViLPgiLLyc++zCLCPsaizDCa/cP
CPs/YgWz+1X3NCX3eosISxwFCBX3J4sF91b3ugX7XYsFDvtC+K5zFfeai/dH9yOL91gIi/ctLPD7
X7sI+z2zBfsXqlK5i94Ii+jv0PcZiwj3JIvKPao7CPc3tQVY9zH7DfcE+3qLCPuCi/tE+xqL+1QI
i/sx7Cf3X1sI905fBfcCccFYiz4Iiy8nPvswiwj7Goswwmv3Dwj7P2IFs/tV9zQl93qLCPsVHAUa
Ffck90MF9yL7QwX3R4sFi5QF+4D3nwX7P4sF+3/7nwWLggUO+0L4S/w2FfcLiwX3NIvSv4v3CgiL
9wBQvPsWkAiLzAX3eKD3K/cbi/dICIv3LSzw+1+7CPs9swX7F6pSuYveCIvo79D3GYsI9ySLyj2q
Owj3N7UFWPcx+w33BPt6iwj7gov7RPsai/tUCIv7Mewn919bCPdOXwX3AnHBWIs+CIsvJz77MIsI
+xqLMMJr9w8I+z9iBbH7SfciJvdkfwh2+zMF3YsF1Iuke4taCItacnpCiwj7CosFDvtC+K5zFfea
i/dH9yOL91gIi/ctLPD7X7sI+z2zBfsXqlK5i94Ii+jv0PcZiwj3JIvKPao7CPc3tQVY9zH7DfcE
+3qLCPuCi/tE+xqL+1QIi/sx7Cf3X1sI905fBfcCccFYiz4Iiy8nPvswiwj7Goswwmv3Dwj7P2IF
s/tV9zQl93qLCPsVHAYuFftFiwWLggX3f/ufBfc/iwX3gPefBYuUBftHiwX7IvtDBQ6S90iLFfdK
iwWL+uQFi/ch9wHt9yqLCPcxi+z7AYv7HQiL+xgx+xD7JIsIMIsFi/s+BfcViwX3Q4v3AvsAi/sr
CIv7Iycl+y+LCPs5iwWL+zsF9zmLBfeci/dB90GL94EIi/dh+xb3IftVngiLmQX3Irzn9w2L9zoI
i/eD+1L3JvuPiwj7lIv7SPsti/uOCA783fjq+vIV+3qLBYv3ngX7SIsFi/ueBfs8iwWL+y4F9zyL
BYv9RAWL+0v3BiD3VYsIuYu+krCYCGb3LAVthWSFdIsILItmt4vvCIv5NgX3eosFDvzd+Or5hRX7
eosFi/dnBfd6iwWL9y4F+3qLBYv3ngX7SIsFi/ueBfs8iwWL+y4F9zyLBYv7ZwX7PIsFi/suBfc8
iwWL+9cFi/tL9wYg91WLCLmLvpKwmAhm9ywFbYVkhXSLCCyLZreL7wiL98kF93qLBQ783fdQHAVo
FYv7ngX7PIsFi/suBfc8iwWL/UQFi/sj0Sv3DmcIc/tLBd2LBdSLpHuLWgiLWnJ6QosI+wqLBYsi
BfcLiwX3NIvSv4v3CgiL9wBQvPsWkAiL0wWQi4+LkIsIuYu+krCYCGb3LAVthWSFdIsILItmt4vv
CIv5NgX3eosFi/cuBft6iwWL954FDvx591AcBWgVi/ueBfs8iwWL+y4F9zyLBYv9RAWL+0v3BiD3
VYsIuYu+krCYCGb3LAVthWSFdIsILItmt4vvCIv5NgX3eosFi/cuBft6iwWL954F9wj7FhX3FIsF
v/gOBftIiwUOX/itfRX3J4v3DsfU9zcIi/tlBfdCiwWL+vIF+0mLBYv9MgWL+1P7DfsB+zSLCPsw
iyryi/dACIv5SwX7SIsFi/1aBYv7r/ct+x/3dosIDl/4rX0V9yeL9w7H1Pc3CIv7ZQX3QosFi/ry
BftJiwWL/TIFi/tT+w37Afs0iwj7MIsq8ov3QAiL+UsF+0iLBYv9WgWL+6/3Lfsf93aLCPsiHAUj
FcyLwMGLzAiLzFbASosISYtWVotKCItKwFXNiwj4OYsVzIvAwYvMCIvMVsBKiwhJi1ZWi0oIi0rA
Vc2LCA5f+K19Ffcni/cOx9T3NwiL+2UF90KLBYv68gX7SYsFi/0yBYv7U/sN+wH7NIsI+zCLKvKL
90AIi/lLBftIiwWL/VoFi/uv9y37H/d2iwj3WxwFLxXti8Xdj/cSCPsPiwWEUXt0aosISItF4COL
CCCLWDOH+wwI9xKLBY2ym7Ouiwi+i+g47osIDlT3Mvw2FfdIiwWL+M0FyfsW9w5m4YsI5Yv3FbTG
9yMIp/sC5FH3K4sIr4sFi/cvBW6LBTuLb6SL1AiL+fUF+0iLBYv9OgWL+2T7BDL7LIsI+yuL+wzj
i/dlCIv5OgX7SIsFDl/4rX0V9yeL9w7H1Pc3CIv7ZQX3QosFi/ryBftJiwWL/TIFi/tT+w37Afs0
iwj7MIsq8ov3QAiL+UsF+0iLBYv9WgWL+6/3Lfsf93aLCIgcBP4V9yiLBfsg97oF+12LBQ5f+K19
Ffcni/cOx9T3NwiL+2UF90KLBYv68gX7SYsFi/0yBYv7U/sN+wH7NIsI+zCLKvKL90AIi/lLBftI
iwWL/VoFi/uv9y37H/d2iwiAHAT+FfcniwX3Vve6BftdiwUOX/itfRX3J4v3DsfU9zcIi/tlBfdC
iwWL+vIF+0mLBYv9MgWL+1P7DfsB+zSLCPswiyryi/dACIv5SwX7SIsFi/1aBYv7r/ct+x/3dosI
PxwFEBX3JPdDBfci+0MF90eLBYuUBfuA958F+z+LBft/+58Fi4IFDl/4rX0V9yeL9w7H1Pc3CIv7
ZQX3QosFi/ryBftJiwWL/TIFi/tT+w37Afs0iwj7MIsq8ov3QAiL+UsF+0iLBYv9WgWL+6/3Lfsf
93aLCPftHAXhFfy+iwWL+yIF+L6LBQ5f+K19Ffcni/cOx9T3NwiL+2UF90KLBYv68gX7SYsFi/0y
BYv7U/sN+wH7NIsI+zCLKvKL90AIi/lLBftIiwWL/VoFi/uv9y37H/d2iwjPHAUJFfc3i/cT9xGL
9zII+xiLBYswSUsviwgvi0nLi+YI+xiLBYv7M/cU+xD3NosIDl/4rX0V9yeL9w7H1Pc3CIv7ZQX3
QosFi/ryBftJiwWL/TIFi/tT+w37Afs0iwj7MIsq8ov3QAiL+UsF+0iLBYv9WgWL+6/3Lfsf93aL
CM8cBLMV9yWL9wr3BIv3IAiL9x/7CvcE+yWLCPsli/sK+wSL+x8Ii/sg9wr7BPcliwiL9xIVRotT
w4vRCIvQwsPRiwjRi8NTi0YIi0VTU0WLCA5f+K19Ffcni/cOx9T3NwiL+2UF90KLBYv68gX7SYsF
i/0yBYv7U/sN+wH7NIsI+zCLKvKL90AIi/lLBftIiwWL/VoFi/uv9y37H/d2iwj3xRwE/hX3cfe6
BftdiwX7PPu6BftIixX3Pve6BftciwX7Cfu6BQ5f+K19Ffcni/cOx9T3NwiL+1UFh4sF+wFCTTGL
LAiL+xH0RvcWiwjdi8ams6IIUPcVBXJ8bH5miwhTi3Cpi7wIi9/bx+PJCIv68gX7SYsFi/0yBYv7
U/sN+wH7NIsI+zCLKvKL90AIi/lLBftIiwWL/VoFi/uv9y37H/d2iwgOI/h1ixX3UYsF+D/68gX7
WYsF+4L9KwVoKnEpci4Icehx7WjsCPuC+SsF+1mLBQ74OfgtixX3R4sF9yX4jgWv9xGu9yCt9yII
rfsjrfscsPsUCPcl/I4F90eLBffn+vIF+1OLBfsc/HwFafsOZvshZvs/CGj3QWf3Imv3Cwj7GPh8
BftUiwX7Gvx8BWn7EGf7I2f7Pghm90Zl9yJr9wkI+xz4fAX7U4sFDvg5+C2LFfdHiwX3JfiOBa/3
Ea73IK33Igit+yOt+xyw+xQI9yX8jgX3R4sF9+f68gX7U4sF+xz8fAVp+w5m+yFm+z8IaPdBZ/ci
a/cLCPsY+HwF+1SLBfsa/HwFafsQZ/sjZ/s+CGb3RmX3Imv3CQj7HPh8BftTiwX5BPc4Ffck90MF
9yL7QwX3R4sFi5QF+4D3nwX7P4sF+3/7nwWLggUO+x3MixX3ZIsF9zr3jwW9163PrcoIsEywR7w/
CPc4+48F92WLBfwc+MgF+Ar4vgX7YosF+yL7bQVXPGlDZ0gIZM5l01jaCPsf920F+2aLBfgG/LQF
DiP3IPwpFZ6CvH/Liwj3Mov3ANzP90YI+H8cBQUF+1iLBfuE/SsFaCpxKnIuCHHocuto7Qj7gvkr
BftZiwX4P/74BWsuBVT7NDxz+wKoCHiQBQ4j9yD8KRWegrx/y4sI9zKL9wDcz/dGCPh/HAUFBftY
iwX7hP0rBWgqcSpyLghx6HLraO0I+4L5KwX7WYsF+D/++AVrLgVU+zQ8c/sCqAh4kAX3SBwGDhXM
i8DBi8wIi8xWwEqLCEmLVlaLSgiLSsBVzYsI+DmLFcyLwMGLzAiLzFbASosISYtWVotKCItKwFXN
iwgOI/cg/CkVnoK8f8uLCPcyi/cA3M/3Rgj4fxwFBQX7WIsF+4T9KwVoKnEqci4Icehy62jtCPuC
+SsF+1mLBfg//vgFay4FVPs0PHP7AqgIeJAF98scBekV9yeLBfdW97oF+12LBQ4j9yD8KRWegrx/
y4sI9zKL9wDcz/dGCPh/HAUFBftYiwX7hP0rBWgqcSpyLghx6HLraO0I+4L5KwX7WYsF+D/++AVr
LgVU+zQ8c/sCqAh4kAX3ihwF+xX3JPdDBfci+0MF90eLBYuUBfuA958F+z+LBft/+58Fi4IFDvsQ
9xKLFfoDiwWL9zsF/QmLBYuWBfj1+bEFi/cjBf3biwWL+zsF+POLBYuABf0H/boFDvsQ9xKLFfoD
iwWL9zsF/QmLBYuWBfj1+bEFi/cjBf3biwWL+zsF+POLBYuABf0H/boF9/L6/hX3J4sF91b3ugX7
XYsFDvsQ9xKLFfoDiwWL9zsF/QmLBYuWBfj1+bEFi/cjBf3biwWL+zsF+POLBYuABf0H/boF+EEc
BI8V0IvEwIvNCIvNUsBGiwhHi1JWi0kIi0nEVs+LCA77EPcSixX6A4sFi/c7Bf0JiwWLlgX49fmx
BYv3IwX924sFi/s7BfjziwWLgAX9B/26BfexHAWQFftFiwWLggX3f/ufBfc/iwX3gPefBYuUBftH
iwX7IvtDBQ669zwcBdIVixz6LgX3VIsFi/fZBfeviwX304v3RPdUi/eCCIv3gPtE91T704wI+6+M
BYv3xQWL/nsVi/ijBfeviwX3YIv3AySL+zgIi/s4+wMr+2CLCA5N+lscBYcVW/cCBfuM+wwFNNMv
xjC4CEL7EQXWZcxixWAI+2UmBbr7AgX3mvcTBfcg+xfY+yG2+wkIe4sFWuAk8Ps7iwj7jYv7Wvtw
i/vPCIv7zPdU+3T3wYsI97yL91j3aIv3/AiL99T7H/eY+033UQj7Oxz7YxX7cYsv90mL91gIi/di
8vdI92aLCPd0i+f7Zov7TwiL+2H7Afs1+2OLCA7G+On7bhX3DIsFi/dWBffHoPdC90iL93kIi/eq
+5rl+zS3CFCbBYv4jQX3Knz3Ajua+xYI906LBYL3aftL9zj7oZ0Ii/dbBfsMiwWL+14F+5By+0/7
NIv7egiL+1r3IPsP94RHCMZ6BYv8rgX7KZv7ENl+9ykI+1eLBZv7fvdF+zX3tHgI9wz3PxWL+IwF
jIsF9zNe9xxWi/skCIv7I/sQJ/tAeAj7DPllFfsAqvsmxov3IgiL9w/u6fcvoAgONvizixX3CosF
i/c8BfdZm/cw9wjD90wI+0C8BW77ADc8+xB7CIv50AX3DXvdP6glCPdBvAVT90j7L/cD+1abCIv3
PgX7CosFi/tABfudavtC+3GL+9YIi/vS90L7cfedagiL9zgV+0OwOvdDi/dYCIv3Wtz3RfdDsAgO
+xX3gxwF0hX7ZYsF+AX9fgX7lIsFi/scBffXiwWOhQWL+yYF+9qLBYv7HAX32osFi/vUBfdRiwWL
99QF99iLBYv3HAX72IsFi/cmBY6RBffViwWL9xwF+5KLBfgG+X4F+2aLBfvX/VgFh4sFDof3AosV
+ZaLBfdGi9zki/dFCIu6Bfs9iwWLTQWLT3RzTosI/MWLBdKvxsqI9giC970F+HKLBYv3KgX8d4sF
hPd/BYb3NuT3EvdTiwj3I4vlMaX7Iwj3QacFaPd1+z/3J/t3iwj7sIv7Rftbk/uZCJL7egX7KYsF
i/sqBfcuiwWU+8QFj/sWWkb7CosIDvcC+sL6VxX9CIsFxPeH9y/3FPdViwj3FIv1U+Q7CNT3MwX7
APD7Hr/7KosI+8CL+3f7YEj76wj7KIsFVvslBfdLiwWKc4pyi3IIi3OMc4xzCPsWiwVW+ycF912L
Bc776vd3+1/3wIsI9ymL9yK88OsIQPcxBTlGIVL7FYsI+1SL+y/3E1L3hgj4RYsFzvcnBfyeiwWK
ooqji6QIi6SMpIyjCPjZiwUOsPkadxX34Yv3U/eri/h5CIv4d/tW96/73osI+96L+1b7r4v8dwiL
/Hr3VPuq9+CLCIv3OhX7bov7D/dwi/gOCIv4D/cP93L3bosI926L9w/7cYv8EAiL/A77D/tw+26L
CA78OvkhHAXSFft9iwX72PuDBYv7YAX3/PefBZWLBYsc+t4F90+LBQ6F9y6LFfpJiwWL9zsF/UOL
BYuXBffa9+8F95v3rNT3E4v3NQiL9337UfdL+56LCPudi/tc+0eL+5wI90qLBYv3PPcA9wL3PosI
9zOL9w0qi/swCIv7HTcl+zn7Rwj8g/ytBQ6V+Q93Ffe4i/ds90mL94gIi/dQ+wP3HvtSqgiLlwX3
LLjq9w+L9zwIi/do+z73UPuqiwj7mov7avs1g/t+CPdLiwWR9yX3H+D3LIsI9zaL8yqL+ygIi/su
+wwn+0KLCPsNiwWL+zkF9w2LBfdxi/cR+wWL+zUIi/sv+xwi+0+LCPs+i/sa4oD3Igj7VIsFlfuA
92T7NPe4iwgOz/cM98MV+VGLBYv7wwX3SosFi/fDBfdeiwWL9zsF+16LBYv6kAX7e4sF/SD+nAX5
UpcV/IeLBYuXBfh7+ZYFl4sFDoH5BncV97OL92b3Zov3sgiL97T7Xfdn+6WLCCSLKGdOWAiDiwW+
+EcF+QSLBYv3OwX9pIsFM/12BfdGdQXGuPOs54sI90+L9xz7I4v7VAiL+1H7F/sd+0iLCPsqi/sO
63/3GQj7TIsFlft491j7PPeaiwgOmvkadxX3xIv3Wvdzi/eqCIv3tPto92H7k4sI+y+L+xhBO/sQ
CH+LBYv3+vce92T3eYsI9y+L6Cms+xUI906LBWf3fvtJ9zX7josI++aL+2X7vov8oAiL/Ln3p/sz
942LCIv3OxX7S4v7Gvcwi/dECIv3Qvch9zD3SYsI90iL9xn7Jov7SgiL+077H/so+0eLCA4r91yL
FfdciwX5KRwFIQWL90UF/leLBYv7OwX5kIsFi38FDpf5DXcV98CL92j3QYv3hwiL91D7Ffc0+zap
CIuTBfchsOn3HYv3MgiL93f7V/c9+5mLCPudi/tU+z2L+3cIi/sy5/sd9yVmCIuDBfs7bfsQ+zSL
+1AIi/uH92T7QffDiwiL9zkV+12L+w/yi/cyCIv3Ofcc9wr3UIsI90yL9x77Cov7OQiL+zL7EST7
WYsIi/lTFfs1i/sE8Iv3KwiL9yn3AOz3OYsI9zaL9wIqi/spCIv7K/sHJvsxiwgOmvjvdxX35Yv3
ZPe9i/ijCIv4uPun9y77iY8I+8aQ+1z7d4v7qgiL+7P3aPti95WLCPcwi/cX2Nv3DgiXiwWL+/37
IPtj+3eLCPsxiy7ubPcYCPtQiwWu+4L3Sfs195GLCJv5UxX7SIv7F/cli/dLCIv3TPcd9yj3SIsI
90uL9xv7MYv7PwiL+0P7I/sx+0mLCA7L+Nh3Ffcci/csuu7sCPL7EAX3bYsF+2T3kAXF1cn3EIv3
ZAj7QYsFiyV0MWVACPvT+BcF9wDbBfcI4d3xi/cdCIv3Rfse9yT7dIsI+3GL+yT7IIv7WQiL+xzQ
JvP7EQj7P/sS+w8mi/tRCIv7evdJ+0f3u4sI96v3pRU5QCRiIIsI+zmL+wXui/cnCIvnt9L3D+YI
vrEFqvd9FTzrVtWL5QiL9tfV9wWLCPcAi89HiywIiyI5TlVjCA79Lvdg+HMV90eLBZj6hwX7YIsF
8hz6IRXVi8fHi9UIi9ZPx0GLCECLT0+LQAiLQcdP1osIDv0u91X7/RX3YIsFf/qHBftHiwXj93MV
1ovHx4vWCIvVT8dAiwhBi09Pi0EIi0DHT9WLCA77ZPgT+FUV90mLBYuWBYv3Rby89xXaCPcV2tX3
BIv3NQiL93j7PPc5+5eLCPuAi/tS+ySB+48I91KLBZb3OvcJ0fcKiwj3G4v3ADOL+x8Ii/sIRzoz
Vgj7Hjg3UYv7pQjo/G0V1YvHx4vVCIvWT8dBiwhAi09Pi0AIi0HHT9aLCA77ZPks+TEV+0mLBYuA
BYv7RVpa+xU8CPsVPEH7BIv7NQiL+3j3PPs595eLCPeAi/dS9ySV948I+1KLBYD7OvsJRfsKiwj7
G4v7AOOL9x8Ii/cIz9zjwAj3Ht7fxYv3pQgu+G0VQYtPT4tBCItAx0/ViwjWi8fHi9YIi9VPx0CL
CA78kPdu+PMVi/u44/vF9z77tQj3Q4sF+0D39z33nov3nQiL97jq+AP3L/fPCPtDiwX7KvuL+wD8
Jov72QgO/JDr+6sV90OLBfc797Dm98WL970Ii/fY+wD4KPsq94oI+0OLBfcv+8/q/AOL+7gIi/uV
Qvuc+0X8AQgO/JD3dvurFfgiiwWL9y0F+3aLBYscBhIF93aLBYv3LQX8IosFDvyQ9w/7qxX4IosF
ixwHRAX8IosFi/stBfd2iwWLHPnuBft2iwUO/BL5gvurFYv3KQX7PotX14v3PQiL97AFi/cJZuX7
PK4Ii58F9zytsOSL9wkIi/eyBYv3PcDW9z2KCIv3KwX7sosl+wqL+6UIi/t6BYv7JltL+xyDCGmL
BYv7SgWsiwX3HYK7S4v7JwiL+3gFi/um8fsJ97KLCA78EvcP+6sV97GL8fcJi/emCIv3eAWL9zHC
yvc4jAiL90gFhIsF+zKNVciL9zAIi/d6BYv3pSX3CvuxiwiL+ysF9z6Lv0CL+zwIi/uyBYv7CbAy
9ztpCIt3Bfs7aGYwi/sICIv7sAWL+z1XP/s+iwgO+Wf6qPwfFfcri/dRtueyCGD3IAVQd/s4Uvsz
iwj8hIv7nveqi/iACIv4efei97X4XosI+GKL92771Yv73wiL+9po+yX7JosINYte0YvbCIv5JwX7
MosFizcFgYsFZ74zxPsUiwj7g4v7Qvtdi/ugCIv7rvcd+2z3nosI9yuL4tau4QiTiwWd+xD3Ll/z
iwj3yIuv99mL97EIi/gq+7H4HPy4iwj8yYv75Pvsi/zNCIv84Pfb++D454sIOfjdFftOi0b3PIv3
TQiL9zvr9yP3OIsI90KL50SL+4MIi/uBPfsI+1WLCA61+VuLFfctiwXO+C8F92+LBaT3KgX7b4sF
x/gCBfdyiwWi9ywF+3CLBc74LwX7K4sFR/wvBfwIiwXO+C8F+yuLBUj8LwX7b4sFcvssBfdviwVP
/AIF+3KLBXL7KgX3cosFSPwvBfcriwXO+C8F+AiLBfvv9yoVx/gCBfgIiwVP/AIFDvd5+XZ3Ffcj
i/cXvvLiCPcV+xkF9w73EAX7HvceBc/wsvcQi/ccCIv3ImD3FULzCPcn9ygF+w73EAX7I/snBSba
+xK6+xyLCPsbi/sPXic9CPsi9yQF+wr7EAX3IfslBUEjX/sWi/skCIv7HrP7Ec8lCPsX+xoF9wr7
EAX3FPcWBfE29xVZ9yGLCIv3NhX7g4v7Vvdni/eTCIv3lvdW92T3g4sI94OL91P7ZIv7lgiL+5P7
U/tn+4OLCA78mflIHAYYFfs6iwX8dBz5CAX3OosFDvzS+DccB7IV+zGLBYsc9m4F9zGLBQ79UvdU
+CcVi/0/Bfc9iwWL+T8Fi/rTFfs9iwWL/TsF9z2LBQ78mfii+3QV9zqLBfx0HAb4Bfs6iwUO+835
svljFf0iiwWL+zoF+SKLBQ77e/qU+WMV/pSLBYv7OgX6lIsFDtQcBMz5gBUc+5SLBYv7OgUcBGyL
BQ75rRwIAPljFRz4AIsFi/s6BRwIAIsFDvmtHAgA+WMVHPgAiwWL+zoFHAgAiwUOJPjU96YV90WL
9yP3I4v3RQiL90X7I/cj+0WLCPtFi/sj+yOL+0UIi/tF9yP7I/dFiwgO/WX3NPovFfdiiwXj+MsF
+x6LBQ79Zfc0+i8V9x6LBfcw+MsF+2KLBQ79Ffd8+i8V9yqLBaH4ywX7VosFDvvB93z6LxX3KosF
ofjLBftWiwX3/vzLFfcqiwWh+MsF+1aLBQ779fc0+i8V92KLBeP4ywX7HosF92j8yxX3YosF4/jL
BfseiwUO+/X3NPovFfceiwX3MPjLBftiiwX3rPzLFfceiwX3MPjLBftiiwUO/B33DPv7FfceiwX3
MPjLBftiiwX3rPzLFfceiwX3MPjLBftiiwUO/Y33DPv6FfceiwX3MPjLBftiiwUO/WX4CvovFTP4
ywX7YosF9zD8ywUO/S33FPv7FfceiwX3MPjLBftiiwUO/S33u34V1ovHx4vWCIvWT8dAiwhAi09P
i0AIi0DHT9aLCA74l/e7fhXWi8fHi9YIi9ZPx0CLCECLT0+LQAiLQMdP1osI+OKLFdaLx8eL1giL
1k/HQIsIQItPT4tACItAx0/Wiwj44osV1ovHx4vWCIvWT8dAiwhAi09Pi0AIi0DHT9aLCA79Lfe7
fhXWi8fHi9YIi9ZPx0CLCECLT0+LQAiLQMdP1osIi/m9FdaLx8eL1giL1k/HQIsIQItPT4tACItA
x0/WiwgO/RH3FPv7FfceiwX3MPjLBftiiwX2+OAV1ovHx4vWCIvWT8dAiwhAi09Pi0AIi0DHT9aL
CA79Lfe7+NEV1ovHx4vWCIvWT8dAiwhAi09Pi0AIi0DHT9aLCA5N+In3JBX3YosF/B74bAX4Hvhs
BftiiwX8JfxsBfm7/GwV92KLBfwe+GwF+B74bAX7YosF/CX8bAUOTdv3JBX3YosF+CX4bAX8Jfhs
BftiiwX4HvxsBZf8bBX3YosF+CX4bAX8JfhsBftiiwX4HvxsBQ7v90L4nBX6RPxwBYv3VgX9XPfm
BYuXBflc9+YFi/dYBf5E/HAFDu8cBJ34nBWL9xIF/kT4cAWL+1gF+Vz75gWLfwX9XPvmBYv7VgUO
7/d2968V+hyLBYv3OgX+HIsFi/egFfociwWL9zoF/hyLBQ7v+OXvFfc9iwWL+CgF+CKLBYv3MwX8
IosFi/gnBfs9iwWL/CcF/CKLBYv7MwX4IosFDu/6nvcEFfcI9wgF+/b39gX39vf2BfsI9woF+/b7
9wX79vf3BfsI+woF9/b79gX79vv2BfcI+wgF9/b39gUO7xwEe/kwFf49iwWL+z4F+j2LBfxq9+AV
1IvGxYvWCIvTUMdCiwhBi1BPi0MIi0DHUdSLCIv9ihXUi8bGi9UIi9NQxkKLCEKLT1CLQwiLQcdQ
1IsIDu/3YvkmFfgYiwWL+7oF9z2LBYv3ugX4F4sFi/c8BfwXiwWL97sF+z2LBYv7uwX8GIsFi/2J
FfpEiwWL9zwF/kSLBQ7v9zz4SxX3OIsFifcTxL3Ziwi9i6x1000I8jLUYPCLCPcni/cm6Ij3iwj7
OIsFi/sIWE45iwhYi2miRcgI+wDpRLIpiwj7KYv7JS6P+4wIDu/6D/fPFfc9iwWL+EIF/diLBYv7
MwX5L4sFDvvV+jqLFf46iwWL+zoF+jqLBQ77tt35whX3R4sF92v4awWYiwX3bfxrBfdFiwX7wfkJ
BftbiwUO+3n4TfkgFfckiwV/99EF95/7PwXT9xIF+673JgX3rvcmBUP3FAX7n/s/BZf30QX7JIsF
mPvRBfug9z8FQ/sUBfeu+yYF+677JgXT+xIF96D3PwUO9wv5QvfuFffWi/eY95mL99UIi/fV+5j3
mfvWiwj71Yv7mfuZi/vVCIv71feZ+5n31YsIi/chFfuHi/ta91mL94gIi/eI91r3WfeHiwj3iIv3
WftZi/uICIv7iPtZ+1n7iIsI+2H3RxX3DIsFi/dKBfcHiwXp+0oF9xiLBfsB92UFuqizwYvVCIv3
ByjCR4sI+6SLBfcM+50Vi/dGBfcCiwWoi7x4i0sIi0tcbGqLCA74/fo8dBX4PIv37Pfsi/g8CIv4
PPvs9+z8PIsI/DyL++z77Iv8PAiL/Dz37Pvs+DyLCIv3QhX73Iv7nveei/fcCIv33Pee95733IsI
99yL9577nov73AiL+9z7nvue+9yLCPw8+OUVi/uC91X7VveDiwj3Y4v3MvcmpvdWCPtEiwV3JzdF
+wSLCPsli/sL9wmL9yUIi/cm9wv3Cvcliwj3BIvvRJ8oCPdEiwVv91X7Qfcl+2OLCPuDi/tV+1WL
+4MIDof55/pOFb+LBfcx9/wFi/v8BeyLBYv4rAX7CYsF+zj8GwX7N/gbBfsIiwWL/KwF6osFi/f9
BfxU+/0V7IsFi/hYBfc2iwWL3wX8OYsFizcF9zaLBQ771vho+dEV90yL9yv3Kov3TQiL9077K/cs
+0yLCPtOi/ss+yyL+04Ii/tN9yz7KvdOiwiL9yoVI4s43ovxCIvy3t/ziwjxi943iyQIiyU4OCWL
CA774vji+ZwVj3KRdJJ1CPdEiwV3xoXFi8wIi/fOBYv3S/sI6PtDiwj7Uov7DiiL+xkI90B7BYvM
v67jiwjai7FeizgIi1kFJYsF+3uL+wY3i/soCIv7HeYw9zOLCO2LzbKzuAiE95gVi/sbBWhpTG5U
iwg7i2eri8MIi8W/v/cHiwgO++H3BvqoFYr7YfcZ+yf3bYsI92mL9xj3Jov3YgiL2QWL92P7GPcp
+2uLCPtpi/sb+yiM+2QI90KLFYv3CMXn9weLCPcHi8MxjPsKCIs9BYv7C1M0+waLCPsJi1Hji/cK
CA52+feLFfdPiwWLHAXSBfxXiwX70ov7Q/tdi/ufCIv7o/dD+1v30osI34sFi/mYBfdIiwUO+w76
OBwEcRWK92/7I/cu+3SLCPtmi/sr+xmL+0sIiyy1P8hNCIuGBfsGajT7C4r7AAiK+zf3Ayf0Twj3
rvs1BdFj31qLIAiLISxZIosI+xaLL9iL9x0I+0SLBYv7ffc7+yP3e4sI91mL90bwi/dtCIvsaNtG
yAiLjQX0rOb3AZHxCJb3U/so7z+3CPut9zcFRrMz0YvhCIvUx9z3E4sI9xiLyDKM+w4I8/0EFYr7
BfsNPEyvCPug9y0FQ7RFxI/rCJD3DPcCz8VqCPev+zUF02LKTIs6CA79DPiHHAauFftViwX7Y/sQ
BYv7LAX3b/cVBZOLBYv9LQX3QYsFDvvy9wr6FhX5O4sFi/cfBfxJiwWLkgX3LfcDBfdv9zOy24vk
CIv3H/sX7ftdiwj7VIv7GyiL+ywI9zqLBYvTzLjqiwjni9Jei0MIi09cYCs/CPvo+6EFDvvq+F76
DBX3Z4v3K+6L9x8Ii/I8z/sinAiLkQX3AprWy4vmCIv3FfsU8PtWiwj7UIv7KSuJ+yAI9zuLBY3H
17Poiwjmi8phi08Ii0tAXiWLCD+LBYv7DwXXiwX3DovYXYtKCItMQl0jiwgqizqxiMAI+0SLBY77
IfcvL/dZiwgO+HT3UYsV9z2LBfqUHAXSBfs9iwX7ERz6LhX4uosFi/cbBfvaiwWLlQX19wkF90L3
VK7Oi9YIi/cQ+wLw+zaLCPsti/sNMov7JQj3L4sFi8y6sc6LCMqLxmeLTAiLTWFZRT8I+6T7uwX9
HhwFZhX7XIsF+zf7EQWL+zQF91X3KQWUiwWL/TgF9zWLBQ74GPo59xEV+AaLBYv7EQX3LosFi/cR
Be6LBYv3GgUoiwWL+L0F+1yLBfvY/MIF/Xz7khX3PYsF+pQcBdIF+z2LBf2bixX7XIsF+zf7EQWL
+zQF91X3KQWUiwWL/TgF9zWLBfn4/DcV+2iLBYuWBfdd9/IFlosFDvi7+tz3ERX4BosFi/sRBfcu
iwWL9xEF7osFi/caBSiLBYv4vQX7XIsF+9j8wgX9fPuSFfc9iwX6lBwF0gX7PYsF/mX9yRX3RIv3
FO6L9xgIi/NU1PsGmQiLlQXenb/Ni+kIi/cCMPcC+z2LCPssi/sZOIT7Dgj3LosFkLrUpcSLCMyL
tGSLUQiLRlhdQosIN4sFi/sSBd+LBfGLuleLRgiLTU5iPosIS4tMooKtCPs3iwWU+wr3EED3OosI
+sL8LhX7aIsFi5YF91338gWWiwUO+YgcBdJuFfdRi/H3H4v3OAiL2QWL9zco9x/7VIsI+1CLIvse
i/s4CIs9BYv7OPH7H/dTiwj+W/nwFfdRi/H3H4v3OAiL2QWL9zco9x/7VIsI+1CLIvsei/s4CIs9
BYv7OPH7H/dTiwj7C/3TFfc9iwX6lBwF0gX7PYsFyRz6lBUki2bei+QIi9kFi+Oz3++LCPOLrTeL
MwiLPQWLMmY4JosI/lv58BUki2bei+QIi9kFi+Oz3++LCPOLrTeLMwiLPQWLMmY4JosIDvzm9zwc
BPAV9yeLBfdW97oF+12LBQ785vfrHATwFfcoiwX7IPe6BftdiwUOXvgfHAUVFcyLwMGLzAiLzFbA
SosISYtWVotKCItKwFXNiwj4OYsVzIvAwYvMCIvMVsBKiwhJi1ZWi0oIi0rAVc2LCA77qfmSHAXT
Ffy+iwWL+yIF+L6LBQ79Vvcv/DYV9wuLBfc0i9K/i/cKCIv3AFC8+xaQCIv3GgUsiwVt+3oF3YsF
1Iuke4taCItacnpCiwj7CosFDv07Dv07DveO+TSLFfhai/eV966L+GYIi/hi+5X3rPxHiwj8eIsF
i/0wBftPiwWL+y4F90+LBYv9MAX3Uvc8FYv4iAX4SIsFi/cuBfxIiwWL+IgF962LBffti/dE+2yL
+/oIi/v++0T7bvv/iwgO93P5GYsV+FqL95X3rov4ZgiL+GL7lfes/EeLCPx4iwWL/TcFI4sFi/sg
BfOLBYv9NwX3Uvc8FYv4jwX414sFi/cgBfzXiwWL+I8F962LBffti/dE+2yL+/oIi/v++0T7bvv/
iwgO+GT623cV95uL90n3NIv3sgiL+rwF+1KLBYv+vAWL+0olKvssiwj7LYsl7Iv3SgiL2wX7UosF
izsFi/uy90r7NPebiwj9aRwF5hX7UosFixz6LgX3UosFDiT3SIsV+gSLBYv3PAX9RosFixwFKgX7
UosF+KX9iRXQi8TAi80Ii81SwEaLCEeLUlaLSQiLScRWz4sIDs7tHAUqFfhpiwWL/HYF+8uLBYv7
LgX3y4sFi/1CBfdSiwWL+UIF98yLBYv3LgX7zIsFi/h2BfhniwWL9zwF/vqLBQ77R/fm+vIV+0iL
BYv+8gX3SIsFi/iCBdiLBfgn/IIF93SLBfxt+L8F+HP4xwX7b4sF/CP8hAUviwUO/J35SvljFf0i
iwWL+zoF+SKLBQ78nflK+WMV/SKLBYv7OgX5IosFDhwE5xUAAAEAAAAEAACNY5fFXw889QADCAAA
AAAA4YBTjQAAAADhgFOo+hf9bBSqCN0AAAADAAIAAAAAAAAFQAFIBYUANAWFADQFhQA0BYUANAWF
ADQFhQA0BYUANAWFADQFhQA0BYUANAfzADQFPAC0BdgAegXYAHoF2AB6BdgAegXYAHoF2AB6BcYA
tAXGALQEzwC0BM8AtATPALQEzwC0BM8AtATPALQEzwC0BM8AtATPALQEzwC0BLkAtAX4AHoF+AB6
BfgAegX4AHoF+AB6BfIAtAXyALQGNgBiAiYAtAIm/8oCJgALAiYAtAIm/9ICJv/wAib//gIm//EC
JgAVAiYAlgSRAGQEkQBkBWAAtAVgALQEhgC0BIYAtASGALQEhgC0BMIAMgc6ALQGBwC0BgcAtAYH
ALQGBwC0BgcAtAYHALQGHgB6Bh4AegYeAHoGHgB6Bh4AegYeAHoGHgB6Bh4AegYeAHoGHgB6CAoA
egUcALQGHgB6BSYAtAUmALQFJgC0BSYAtAUiAHQFIgB0BSIAdAUiAHQFIgB0BSoAYgUqAGIFKgBi
BfQAtAX0ALQF9AC0BfQAtAX0ALQF9AC0BfQAtAX0ALQF9AC0BfQAtAX0ALQFhQA0B+IANAfiADQF
dQA5BW4ANAVuADQFbgA0BW4ANAUIAHoFCAB6BQgAegUIAHoEfgBaBH4AWgR+AFoEfgBaBH4AWgR+
AFoEfgBaBH4AWgR+AFoEfgBaB1cAWgTmAJ4E5gCeBJIAaASSAGgEkgBoBJIAaASSAGgEkgBoBOYA
aATmAGgFrgBoBKoAaASqAGgEqgBoBKoAaASqAGgEqgBoBKoAaASqAGgEqgBoBKoAaAL2ABQChACe
BOgAaAToAGgE6ABoBOgAaAToAGgEuwCeBLsACQS7/7cB8AB8AfAAngHw/7AB8P/WAfD/8QHwAJ4B
8P+4AfD/5AHw/9cB8P/1A+AAfAHw/+YB8P+3BGQAngRkAJ4B8ACeAfD/9ALgAJ4B8ACeAfAASAK4
AJ4HAgCeBLoAngS6AJ4EugCeBLoAngS6AJ4EugCeBMwAaATMAGgEzABoBMwAUwTMAGgEzABoBMwA
aATMAGgEzABoBMwAaAf/AGgE5gCeBOYAaAMDAJ4DAwCeAwMASAMDAGoEOQBsBDkAbAQ5AGwEOQBs
BDkAbATuALQCngAUAp4AFAKeABQDAgAUBLsAngS7AJ4EuwCeBLAAngS7AJ4EuwCeBLsAngS7AJ4E
uwCeBLsAngS7AJ4EuwCeBH8ANgaMAEYGjABGBF4AQQR/ADYEfwA2BH8ANgR/ADYEawB+BGsAfgRr
AH4EawB+BRYAqASpAGgFIgB0BJIAaARmAB4E4wBuBVUANAUMAHoDQQBgBOEAmgTxAH0FKwB4BN0A
ngT2AHoEhwBiBPMAegT2AHoFJwBoAk0AoAJNAKAEFwBSBBcAZgLrANoC6wBgAusA4gLrAHsDaQCQ
A2kAewe6AHoFEQAiBcwAeALiAC4CqQEGAikAwALiAC4DrgCQBAAAAAUwAGAIAAAACAAAAASAAQAC
FgCgAhYAoAJmANIDugDSA4YAoAOGAKADXgB4Ae4AeAIWAFACTgCAAk4AoAbqAKACTgCgAmoAgAJO
AKAEqQBkBKkAUAVLAK4FSwDtBUsA4gVLAMMFSwDSBUsA0gVLAM4FSwCoBUsA4AOmAAADxQBSBAIA
cgVeAGgHUACoBOMAUgOlAIIDmQCIA5oAcgTSAG4EbQBoAm8AYwOJAHADkQBnBscASwZrAEsHDgBk
B9sA5gKVAKgClQCWBLoBFAPSANQCJQCbAkAAAAJAAAAF4QAUBcYATAa3ALQEgAC0BSoAYgQ0AJ4C
3gAoACgAAAABAAAHwP4SAAAVdPoY92gUqgABAAAAAAAAAAAAAAAAAAABTgAEBSEBkAAFAAAFMwTN
AAAAmgUzBM0AAALNAIwCnwAAAgAFAwAAAAIABIAAAAcAAAAKAAAAAAAAAABSU01TAMAAICEiB8D+
EgAAB8AB7gAAAJMAAAAABF4F0gAAACAACAAAAAcAWgADAAEECQAAAFAAAAADAAEECQABAAoAUAAD
AAEECQACAA4AWgADAAEECQADAEwAaAADAAEECQAEABoAtAADAAEECQAFADYAzgADAAEECQAGABoB
BABDAG8AcAB5AHIAaQBnAGgAdAAgADIAMAAxADYAIABUAGgAZQAgAEkAbgB0AGUAcgAgAFAAcgBv
AGoAZQBjAHQAIABBAHUAdABoAG8AcgBzAEkAbgB0AGUAcgBSAGUAZwB1AGwAYQByADQALgAwADAA
MAA7AGcAaQB0AC0AYQA1ADIAMQAzADEANQA5ADUAOwBSAFMATQBTADsASQBuAHQAZQByAC0AUgBl
AGcAdQBsAGEAcgBJAG4AdABlAHIAIABSAGUAZwB1AGwAYQByAFYAZQByAHMAaQBvAG4AIAA0AC4A
MAAwADAAOwBnAGkAdAAtAGEANQAyADEAMwAxADUAOQA1AEkAbgB0AGUAcgAtAFIAZQBnAHUAbABh
AHIAAAACAAAAAwAAABQAAwABAAAAFAAEAvgAAAAaABAAAwAKAC8AOQB+AKwBSAF/IBUgHiAiICYg
rCEi//8AAAAgADAAOgCgAK4BSiAQIBggIiAmIKwhIv//AAAAwgAAAAAAAAAAAAAAAODx4PngReAR
AAEAGgAAADYAvgDWAgoCdAJ+AAAAAAAAAAAAAAFFAP0BFwEIAO0BPwD8ARYBAQECATABKAEdAQ4B
HgEKASABIQElAScBJgD/AQcAAQAMAA0AEwAVAB8AIAAlACgAMgA0ADYAOwA8AEIATQBOAE8AUwBY
AFsAZgBnAGkAagBuAQMBDQEEAS8BLgFBAHIAfQB/AIUAiACSAJQAmQCcAKcAqQCrALEAsgC4AMMA
xADFAMkAzwDTAN8A4ADiAOMA5wEFAQsBBgEsAUYA/gDuAPABCQDvAQwBOAFCATIBNQEjAS0BMQFD
ATQBKwE6ATsBQADWATcBIgFEATkBNgEkAT0BPAE+AQAABAAFAAYAAwACAAcACwAOABYAFwAYABkA
KgArACwAKQFHAD0ARgBHAEgARABDASkARQBcAF0AXgBfAGsA6wDOAHcAcwB1AHsAdgB6AHwAgACK
AIsAjACJAKAAoQCiAJ4A7ACzALwAvQC+ALoAuQEqALsA1wDYANkA1ADlAH4A5AAIAHgACQB0AAoA
eQAPAIEAEACCABEAgwASAIQAFACHAUgAhgAaAI0AGwCOABwAjwAdAJAAHgCRACEAlQAiAJYAIwCX
ACQAmAAmAJsAJwCaAC0AnwAuAKMALwCkADAApQAxAJ0BSQCmADMAqAA1AKoBTAA3AK4AOACvADkA
sAFKAK0AOgCsAD4AtQA/ALYAQAC3AEEAtABJAL8ASgDAAEsAwQBMAMIAUADGAFEAxwBSAMgAVADK
AFUAywBWAMwAVwDNAFkA0QBaANIBSwDQAGAA1QBhANoAYgDbAGMA3ABkAN0AZQDeAGgA4QBsAOYA
bQBvAOgAcADpAHEA6gCTAU0BTgEQAQ8BEQESARQBFQEbARwBGAEZARoAAwAAAAAAAP6kAIwAAAAA
AAAAAAAAAAAAAAAAAAAAAAABAAAADAAAAAAAAAACAAwAAQB9AAEAfwCmAAEAqQDNAAEAzwDVAAEA
1wDqAAEA7QDuAAEA8gDyAAEA9AD1AAEBAwEEAAEBOgE8AAEBPgE+AAEBRwFLAAEAAQAAAAoAJAAy
AAJERkxUAA5sYXRuAA4ABAAAAAD//wABAAAAAWtlcm4ACAAAAAEAAAABAAQACQAIAAIACgASAAEA
AgAAABAAAQACAAAMkgABAXgABAAAALcCTgJOAk4CTgJOAk4CTgJOAk4CTgv2C/YL9gv2C/YL9gv2
C/YCVAveC94L3gveC94L3gveC94ELAQsAmICYgKaAnACmgK4At4L3gveC94L3gveC94L3gv2C/YL
9gv2C/YL9gv2C/YL9gv2AwgL9gMWA1QD2gQsBCwELAQsBCwELAQsBCwELAQsBCwEMgRQBFAEXgRs
BGwEbARsBJIEkgSSBJIEnAveBK4F3AXiBoQGhAXsBf4GhAaEBooGNAZeBoQGhAaEBooMgAyAC94L
3gveC94L3gveCYAJgAmABpwGnAacBpwGpgawBrAGsAawBtAG0AbQBrYG0AbQBtAG0AbQBtAG0AbQ
BuILyAvIBuIG4gbiBuIG9AduB9IL3geMB54HuAfSB9gIRgv2C94IeAl2CLYIvAvIC8gItgi8CNYI
1gjWCOQJEgl2CWQJdgl2CYAJkgvOC84LyAv2C9gLzgvYC9gL3gvkC/YL/AwODIAAAgAjAAEACgAA
AA0AFAAKAB8AHwASACUAKAATACoAKwAXADAASwAZAE0ATgA1AFgAcQA3AHgAeABRAIUAhwBSAJIA
kgBVAJwAsABWALMAswBrALkAugBsAMUAyABuAM4A4QByAOMA5gCGAOsA6wCKAO8A7wCLAPIA8wCM
APcA+QCOAPsA/ACRAP4A/gCTAQcBBwCUAQsBCwCVAQ0BDgCWARQBGQCYAR0BHwCeASIBIgChASYB
JgCiASgBKgCjASwBNwCmAT8BPwCyAUcBRwCzAUoBTAC0AAEBS/+MAAMBHv+7AR//UgEu/7sAAwEi
/6MBJf91AS3/mAAKAQ7/mAEc/6MBIv+YASj/mAEq/5gBLP+jAS3/mAEv/6MBMP+jATT/owAHAQ7/
mAEc/6MBIv+AASz/rwEt/vUBMP+vATT/owAJAQ7/rwEc/6MBIv+vASj/rwEq/68BLP+7AS3/rwEw
/68BNP+jAAoBDv+YARX/uwEZ/7sBHP+jASL/gAEs/68BLf71AS//uwEw/7sBNP+7AAMA/P+7AR7/
uwEf/zsADwB2/68Ae/+vAIn/mAC5/5gAuv+YANT/mADV/68A1v8vAOT/uwD8/7sBCv+YAR//UgEi
/14BJf9eAS7/jAAhAHb/rwB7/68Aif+YALn/mAC6/5gA0/+7ANT/uwDV/7sA1v+7ANf/uwDY/7sA
2f+7ANr/uwDb/7sA3P+7AN3/uwDe/7sA5P+7AOf/uwDo/7sA6f+7AOr/uwD8/7sBCv+YAQ7/uwEf
/1IBIv+7ASX/XgEo/7sBKv+7ASz/uwEt/7sBLv+MABQAdv+vAHv/rwCJ/5gAuf+YALr/mADU/5gA
1f+vANb/LwDk/7sA/P+7AQr/mAEO/7sBH/9SASL/uwEl/14BKP+7ASr/uwEs/7sBLf+7AS7/jAAB
AS7/mAAHAHb/rwC6/6MA/P+YASL/rwEl/2kBLf+AAS7/XgADAPz/mAEi/7sBJf9pAAMBIv+jASX/
jAEt/5gACQB2/5wAeP+hAL//jAD8/4ABH/87ASL/mAEl/y8BKf+jAS3/mAACASL/uwEl/4AABABY
/2kAWf9pAFr/aQFL/2kASwAMAEUAEwBFABQARQAVAEUAFgBFABcARQAYAEUAGQBFABoARQAbAEUA
HABFAB0ARQAeAEUAHwBFACUARQAmAEUAJwBFACgARQAqAEUAKwBFADAARQAxAEUANABFADUARQA2
AEUANwBFADgARQA5AEUAOgBFADsARQA8AEUAPQBFAD4ARQA/AEUAQABFAEEARQBNAEUATwBFAFAA
RQBRAEUAUgBFAFgARQBZAEUAWgBFAH0ARQB+AEUAkwBFAJkARQCaAFEAmwBFAJwARQCdAEUAngBR
AJ8AUQCgAEUAoQBFAKIAUQCjAFEApABRAKUARQCmAEUApwBRAKgAUQCpAEUAqgBFAKsARQCsAEUA
rQBFAK4ARQCvAEUAsABFAM4ARQDrAEUBCwBFAUsARQABAKIARQACAKMAUQEu/+MABACgAEUAogBF
AKQARQCoAEUADQCcAFEAnQBRAJ4ARQCfAEUAoABRAKEAUQCiAFEAowBFAKQARQClAFEApgBRAKcA
RQCoAEUACgCcAFEAnQBRAKAAUQChAFEAogBRAKQARQClAFEApgBRAKcAUQCoAFEACQCcAFEAnQBR
AKAAUQChAFEAogBRAKQARQClAFEApgBRAKgARQABAJ8ARQAEAJ4ARQCfAFEAowBFAKQARQACASX/
rwEt/7sAAgEU/3UBGP91AAEBJf/GAAYAWv9pART/mAEY/5gBJf+vAS3/uwEu/7sABABa/2kBJf+v
AS3/uwEu/7sABABa/4ABH/9pASX/uwEu/14AHgAB/68AAv+vAAP/rwAE/68ABf+vAAb/rwAH/68A
CP+vAAn/rwAK/68AC/+vADL/rwAz/68AWP+MAFn/jABa/4wAZv+YAG7/rwBv/68AcP+vAHH/rwEN
/5gBFP+MARj/jAEa/wABG/8AAR3/LwEe/y8BH/8vAUv/jAAHAJwARQCdAEUAoABFAKEARQCiAEUA
pQBFAKYARQAEAR3/yQEe/8kBH//JATH/9QAGARr/owEb/6MBHf+7AR7/uwEf/7sBLv+jAAYA9//s
APv/7AD8/6MBCP+MASX/RgEu/rsAAQEu/6MAGwBY/4wAWf+MAFr/jABm/4AAZ/+vAGj/rwBq/2kA
a/9pAGz/aQBt/2kA3/+7AOD/uwDh/7sA4/+7AOT/uwDl/7sA5v+7AQ3/gAEU/0YBFv+7ARf/uwEY
/0YBMf/SATP/rwE1/68BNv+vAUv/jAAMAFj/dQBZ/3UAWv91AGb/uwBq/3UAa/91AGz/dQBt/3UB
Df+7ART/uwEY/7sBS/91AA8AWP+vAFn/rwBa/68AZv+cAN//mADj/5gA5P+YAOX/mADm/5gBDf+c
ART/qQEV/4wBGP+pARn/jAFL/68AAQD8/4AABgDW/6MA/P91AQj/AAEl/zsBLP+jAS7/rwADAPf/
4wD7//IBHP7pAAsAWP9eAFn/XgBa/14AZv+vAGn/owBq/5gAa/+YAGz/mABt/5gBDf+vAUv/XgAU
AFj/XgBZ/14AWv9eAGb/aQBn/2kAaP9pAGn/jABq/0YAa/9GAGz/RgBt/0YAbv+AAG//gABw/4AA
cf+AAPn/aQEN/2kBFP87ARj/OwFL/14ABABY/4wAWf+MAFr/jAFL/4wAAgBZ/7sAWv+7AAQAWP+Y
AFn/mABa/5gBS/+YAI0ADABFAA3/rwAO/68AD/+vABD/rwAR/68AEv+vABMARQAUAEUAFQBFABYA
RQAXAEUAGABFABkARQAaAEUAGwBFABwARQAdAEUAHgBFAB8ARQAg/68AIf+vACL/rwAj/68AJP+v
ACUARQAmAEUAJwBFACgARQAqAEUAKwBFADAARQAxAEUANABFADUARQA2AEUANwBFADgARQA5AEUA
OgBFADsARQA8AEUAPQBFAD4ARQA/AEUAQABFAEEARQBC/68AQ/+vAET/rwBF/68ARv+vAEf/rwBI
/68ASf+vAEr/rwBL/68ATP+vAE0ARQBO/68ATwBFAFAARQBRAEUAUgBFAFj/jABZ/4wAWv+MAFv/
rwBc/68AXf+vAF7/rwBf/68AYP+vAGH/rwBi/68AY/+vAGT/rwBl/68AZv9eAH0ARQB+AEUAkwBF
AJkARQCaAEUAmwBFAJwARQCdAEUAoABFAKEARQCiAEUApQBFAKYARQCnAMUAqADFAKkARQCqAEUA
qwBFAKwARQCtAEUArgBFAK8ARQCwAEUAsQBFALIARQCzAEUAtABFALUARQC2AEUAtwBFAMMARQDF
AEUAxgBFAMcARQDIAEUAzgBFAN//XgDj/14A5P9eAOX/XgDm/14A6wBFAPL/owDz/yMA9f+jAPb/
jAD3/6MA+P+jAPr/owD7/6MBB/+vAQsARQEN/14BFP+vARj/rwEv/3UBMP91ATL/rwE0/3UBN/+j
AUv/jAFMAEUAAQD8/7sAAgD8/7sBLv91AAEA/P+vAAEBSABFAAQBFP+AARX/dQEY/4ABGf91AAEB
Lv+vAAQAav+7AGv/uwBs/7sAbf+7ABwAAf+MAAL/jAAD/4wABP+MAAX/jAAG/4wAB/+MAAj/jAAJ
/4wACv+MAAv/jAAy/wwAM/8MAHb/rwB7/68Aif+YALn/mAC6/5gA1P+YANX/rwDW/y8A5P+7APz/
uwEK/5gBH/9SASL/XgEl/14BLv+MAAIBJf9SAS3/dQACHQIABAAAHWYf5gBBADkAAAAAAAAAAAAA
AAAAHgAAAAAAAAAKAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAJcAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAABFAAAAAAAAAAAAAAAAAAAAAAAA
/7sAAAAUAAAAAP/YAAD/YP9SAAAAAAAAAAD/xgAAAAAAAP+YAAD/4v/SAAD/2/+YAAAAAP+7AAAA
AAAA/84AAP+A/+IAAAAA/+kAAAAAAAAAAAAA/7sAAAAA/+kAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAP/iAAD/dP9pAAAAAAAAAAAAAAAAAAAAAP+YAAAAAAAAAAAAAP+YAAAAAAAAAAAA
AAAA/9gAAP+jAAAAAAAAAAAAAAAAAAAAAAAA/68AAAAA/+8AAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAD/mP+MAAD/rwAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAB0AAP+vAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/uwAAAAAAAAAAAAAAAAAA
/7oAAAAAAAAAAAAAAAD/w/+7AAAAAAAAAAD/ugAAAAAAAP+7AAAAAAAAAAAAAAAAAAD/pgAA/68A
AAAAAAAAAP+7AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA//UAAAAAAAD/rwAAAAAAAAAAAAAAAP+6
AB7/2AAAAAD/2P91AAD/Uv9pAAv/uwAA/5gAAAAA/7sAAP90AAAAAAAAAAD/df+MAAAAAP9pAAAA
AAAA/y8AAP71/14AAP9eAAD/gAAA/7v/u/+c/7sAAAAA/28AAAAAAAAAKAAAAAAAAAAA/+wAAAAA
AAD/zgAKAAAAAAAo/+z/u//gAAD/2AAAAAAAAAAA/+kAFP/sAAAAAAAAAAAAHv/sAAAAAAAAAAAA
AP/OAAAAAP+vAAAAAAAAAAAAAP/jAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAJcAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
/9gAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/uwAA/14A
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/jAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAFEAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAg/94AIAAA
/68AIAAAAAAAAAAgAAD/jAAAACD/rwAAAAAAAAAAAAAAIAAA/7sAAAAgAAAAEQAAAEX/gAAA/17/
jAAgACAAAP+vAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/uwAAAAAAAAAK/9gAAAAA
/3UAHv/2AAAAAAAAAAD/u/+7AAD/rwAA/68AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/pgAA/17/
gAAeAAAAAAAAAAAAAAAAAAAAAAAA/68AAAAAAAAAAAAAAAAAAAAAAAD/jAAAAAAAAAAA/2P/r/+7
/2kAAP9v/68AAAAA/3UAKAAA/8b/XgAA/zsAAAAA/68AAAAAAAAAAAAA/4AAAAAAAAD/uwAA/yP/
uwAAAAAAAAAAAAAAAAAAAAAAAP91/0b/gAAAAAAAAAAA/+8AAAAAAAAAAAAAAAAAAAAA/2D/jP/D
/1L/L/9q/2kAAP+A/2kAAAAoAAD/aQAA/7sAAAAA/7sAAAAAAAD/o/+A/7v/gAAAALr/uwAA/wz/
RgAAAAD/uwAAAAAAAAAAAAAAAP91/vX/mAAAAAAAAAAAAAD/XgAAAAD/XgAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAD/af9pAAAAAAAAAAAAAAAAAAAAAP+jAAAAAAAAAAAAAP+7AAAAAAAA/+IA
AAAAAAAAAP+YAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/+8AAAAAAAAAAAAAAAAAAAAAAAAAAAAA
/7sAAAAAAAAAAAAAAAD/af9eAAAAAAAAAAD/ugAAAAAAAP+YAAAAAP/SAAAAAP+YAAAAAAAAAAD/
owAAAAAAAP+AAAD/6QAAAAAAAAAAAAAAAP/eAAAAAAAAAAD/0gAAAAAAAP+7AAAAAAAAAAAAAAAA
/5gAAAAAAAAAAP+vAAD/o/87AAAAAAAAAAD/mAAAAAAAAP91AAAAAP+7AAAAAP+AAAAAAAAAAAAA
AAAAAAAAAP+MAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAD/jAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAEUAAAAAAAAA
AAAAAAAAAP+AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/7AAAAAAAAAAAAAAAAAAAAAAAAAAAAF0AAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/+IAAAAA
AAAAAP/2AAAAAAAAAAAAAP/PAAAAAAAAAAAAAAAAAAAAAP/eAAAAAAAAAAAAAAAAAF0AAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/+IAAAAA
AAAAAAAAAAAAAAAAAAD/uwAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/68AAP+7
AAAAAAAA/7sAAP+vAAAAAAAAACD/I//s/7sAAAAA/7sAAAAAAAAAAAAAAAD/gAAAAK4AAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAA/5gAAAAAAAAAAAAA/+IAAAAAAAAAAAAAAAAAAAAA/9IAAAAA
AAAAAAAAAAAAAAAAAAD/jAAAAAD/owAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAP+j/5gAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
/9gAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/9QAAAAAAAAAAAAAAAAAAAAAAAAAAAEUAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAACgAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/8YAAP+6
AAAAAP+MAAAAAAAAAAD/rwAAAAD/uv/s/5gAAAAA/6MAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAD/ugAAAAD/2AAAAAAAAP+v/68AAAAAAAAAAAAA//IAAAAA/9gAAAAAAAAAAAAAAAAAAAAA
/9IAAAAAAAAAAAAAAAD/w//SAAAAAAAAAAD/9QAAAAAAAP/SAAAAAAAAAAAAAAAAAEUAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAP/G
AAD/0gAAAAAAAP91AAD/O/+7AAD/UgAAAAAAAAAA/7sAAP91AAAAAAAAAAAAAAAAAAAAAP87AAAA
AAAA/7AAAP9S/0YAAP71AAAAAAAA/4AAAP9M/6MAAAAA/1sAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAD/mAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
/7sAAAAAAAAAAAAAAAD/u/+jAAAAAAAAAAD/owAAAAAAAP+vAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAP+7
AAAAAAAAAAAAAAAAAAAAAAAAAAD/rwAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAK4AAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAA/7sAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/8QAAAAA
/7v/uv/gAAAAAAAA/9IAAAAUAAD/xgAAAAAAAAAA/9IAAAAAAAAAAAAAAAAAHgAAANH/jAAA/0b/
gP+wAAAAAAAAAAAAAAAAAAAAAP+A/68AAAAAAAAAAAAAAAAAAAAAAAD/xgAAAAAAAAAA/9sAAAAA
/3UAAAAAAAAAAAAAAAD/mAAAAAAAAAAAAAAAAAAAAAAAAAAA/7sAAAAAAAAAAAAAAAD/aQAA/17/
jAAAAAAAAAAAAAAAAAAAAAAAAAAA/7sAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/9IAAAAA
AAAAKAAAAAAAAAAAAAD/gAAAAAD/0gAA/7sAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAoAAAAAAAAAAAAAAAAAAAAAAAA/7sAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA//UAAAAA
/2kAAAAAAAAAAAAAAAAAAAAAAAD/owAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/rwAA/t7/
OwAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/5j/uwAA
/4wAAP+YAAAAAAAA/7sAAAAAAAD/mAAA/4AAAAAAAAAAAAAAAAAAAAAA/5gAAAAyAAD/OwAA/yP/
gAAAAAAAAAAAAAAAAAAAAAAAAP+7/4wAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/5gAAP+7
/3QAAP+YAAAAAAAA/6MAAAAAAAD/mAAA/4AAAAAA/68AAAAeAAAAAAAA/4AAAAAAAK7/OwAA/xj/
OwAAAAD/7AAAAAAAAAAAAAAAAP+7/4wAAAAAAAAAAAAAAAAAAAAAAAD/nAAAAAAAAABRAAAARQAA
AAAAaAAAAAAAAAAAAAAAugAAALoAAAAAAAAAAAAoAAD/jACuALoAAAAAAAAAAAAAAQQAAAAAAAAA
AABRAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAF0AAAAAAAAAugAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAD/XgAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAD/uwAAAAAAAAAAAAAAAAAAAAAAAP+AAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAP+jAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAP+m
AAAAAAAAAAAAAAAAAAD/u/+7AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAA/4z/zAAA/1j/yQAAAAD/TAAAAAAAAP+Y/08AAAAAAAD/4wAA/9IAAAAAAAAAAAAA/7sAAAAA
/2kAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/
aQAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/2AAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/0gAA/5gA
AAAAAAAAAAAAAAAAAP/iAAAAAAAA/7sAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAP+7AAAAAP+YAAD/O/8jAAAAAAAAAAAAAAAAAAAAAP9GAAAAAAAAAAAAAP+AAAAAAAAAAAAA
AAAA/zsAAP8AAAAAAAAAAAAAAAAAAAAAAAAA/3UAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/6//xAAA
/0YAAP/O/7sAAP+7AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/uwAAAAAAAAAAAAD/rwAA/wz/
dQAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/4D/1f+M
/ugAHf+M/68AAAAd/2MAAAAAAAD/gAAA/4wAAAAAAAAAAAAAAAAAAAAA/4wAAAAAAAD/NQAAAAD/
AAAAAAD/owAAAAAAAAAAAAAAAP87/1IAAP/pAAAAAP91AAD/gAAA/6/+3gAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/7AAAAAA
/zsAAAAAAAAAAAAA/9gAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/UgAA/4D+
0gAAAAAAAAAAAAAAAAAAAAAAAP+AAAAAAAAAAAAAAP+AAAAAAAAAAAD/OwAAAAAAAAAA/+IAAAAA
/14AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/WAAAAAD+
rwAAAAAAAAAAAAAAAAAAAAAAAP+AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAP/p
/14AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD+6QAAAAD/
OwAAAAAAAAAAAAAAAAAAAAAAAP+jAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/3T/iAAA
AAD/xP+I/4gAAP+I/4gAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/iP+IAAD/iAAAAAAAAAAAAAAA
AP/EAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/+kAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAOgAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAP+7AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
/4AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAHgAAAAAAAAAAAAAAAP+7AAAAAAAAAAD/ugAAAAAAAP/sAAAAAAAAAAAAAAAAAAD/zAAA/5gA
AAAAAAAAAP+jAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/2AAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/uwAAAAAA
AAAAAAAAAAAAAAAAAP/YAAAAAAAAAAAAAP+w/9gAAAAA//UAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
/7sAAAAAAAAAAAAAAAD/mP+AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
/7sAAAAAAAAAAP+7AAD+9f9GAAAAAAAAAAD/rwAAAAAAAP+A/7sAAP+7AAD/u/+MAAAAAAAAAAAA
AAAAAAAAAP9SAAD/owAAAAAAAAAAAAAAAAAA/68AAAAAAAD/mAAA/7sAAP+YAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAD/dQAAAAAAAAAAAAAAAAAAAAAAAP9gAAAAAAAAAAAAAP9qAAAAAAAAAAAA
AAAA/7sAAP+AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/8YAAP/1
/28AAP/pAAAAAAAA/+kAAP/vAAAAAAAAAAD/8gAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/
bwAAAAAAAAAAAAAAAAAAAAAAAP+bAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAABFAAAARQAA
AAAAAAAAAAAAAAAAAAAAUQAAAFEAAAAAAAAAAAAAAAAARQAAAAAAAAAAAAAAAAAAAEUAAABRAAAA
AAAAAAAAAABFAEUAAAB0ALQAAAAAAAAAAAAAAF0AAAAAACIAXQAAAAAAAAAAAAAAAAAA/5j/mAAA
/yMAAP+jAAAAAAAA/68AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/7sAAAAAALr/AAAA/t7/
OwAAAAD/4AAAAAD/3gAAAAAAAP+J/4AAAAAAAAAAAAAAAAAAKAAA/+MAAAAAAAAAAAAAAAAAAAAA
/84AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/rwAAAAD/
gAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAP/gAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAgAQAAEAhQAA
AIcAswCFALUA6gCyAOwA7gDoAPIA9gDrAPkA+wDwAP8BBwDzAQoBCwD8AQ0BDgD+ARMBGwEAAR0B
JAEJAScBLAERAS8BNwEXATkBOgEgAUcBRwEiAUsBTAEjAAIAagABAAoABQALAAsABwAMAAwAEQAN
ABIAFwATABQABAAVAB4ABwAfAB8ALAAgACQAGgApACkAGAAsAC8AGAAyADMACAA0ADUAFQA2ADoA
GwBCAEsABABMAEwABwBNAE0AIgBOAE4ABABPAFIAEwBTAFcAEgBYAFoADQBbAGUACABmAGYAJABn
AGgAIwBpAGkAGQBqAG0ADABuAHEAHgByAHsAAgB8AHwAJgB9AIQAAQCHAIcAPACIAJEAAQCSAJIA
HwCTAJMAMgCUAJgAHACZAJsAAgCcAJ0ACQCeAJ8AJQCgAKIACQCjAKQAJQClAKgACQCpAKoAFgCx
ALMAAgC1ALcAAgC4AMMAAQDEAMQAHADFAMgACgDJAM0ADgDOAM4AEQDPANIABgDTAN4AAwDfAN8A
CwDgAOEAIADiAOIAIQDjAOYACwDnAOoAFADsAOwAAQDtAO0AEgDuAO4AAQDyAPIANgD0APQAPwD1
APUAKgD2APYANwD5APkAPQD6APoAKgD7APsANgD/AP8ANQEAAQAAOgEBAQEAMwECAQIANAEDAQMA
MwEEAQQANAEFAQUAMwEGAQYANAEHAQcABAEKAQoAPgENAQ0ABQEOAQ4ADwETARMAHQEUARQALwEV
ARUALQEWARcAMAEYARgALwEZARkALQEaARsAKwEdAR8AKAEgASEAJwEiASIADwEjASMAOAEkASQA
OQEnAScAEAEoASgADwEpASkAHQEqASoADwErASsAEAEsASwADwEvATAAMQExATEAOwEyATIABAEz
ATMAKQE0ATQAMQE1ATYAKQE5ATkALgE6AToAQAFHAUcABAFLAUsADQFMAUwAFgACAGgAAQALAAUA
DAAMAAEADQASAAQAEwAfAAEAIAAkAAQAJQAoAAEAKQApABMAKgArAAEALAAvABMAMAAxAAEAMgAz
ACEANABBAAEAQgBMAAQATQBNAAEATgBOAAQATwBSAAEAUwBXABAAWABaAAwAWwBlAAkAZgBmABYA
ZwBoABwAaQBpABIAagBtAA0AbgBxABcAcgB8AAcAfQB+AAEAfwCRAAIAkgCSACIAkwCTAAEAlACY
AAIAmQCbAAEAnACdAA4AngCfAB0AoACiAA4AowCkAB0ApQCmAA4ApwCoABUAqQCwAAEAsQC3AAMA
uADCAAIAwwDDAAMAxADEAAIAxQDIAAMAyQDNAAsAzgDOAAEAzwDSAAYA0wDeAAgA3wDfAAoA4ADh
ABsA4gDiABkA4wDmAAoA5wDqABgA6wDrAAEA7ADsAAIA7QDtABAA7gDuAAIA8gDyACQA8wDzAC8A
9AD0ADcA9QD1ACcA9gD2ACsA+AD4ACQA+QD5ADMA+gD6ADUA/wD/ACoBAAEAADEBAgECACkBBAEE
ACkBBgEGACkBBwEHAAQBCgEKADYBCwELAAEBDQENABYBDgEOAA8BEwETABQBFAEUACUBFQEVACMB
FgEXACYBGAEYACUBGQEZACMBGgEbACABHQEfAB4BIAEhABoBIgEiAA8BIwEjACwBJAEkAC0BJwEn
ABEBKAEoAA8BKQEpABQBKgEqAA8BKwErABEBLAEtAA8BLwEwACgBMQExADIBMgEyAAQBMwEzAB8B
NAE0ACgBNQE2AB8BNwE3AC4BOQE5ADABOgE6ADgBRwFHADQBSwFLAAwBTAFMAAMAAQAAAAoAJgAo
AAJERkxUAA5sYXRuABgABAAAAAD//wAAAAAAAAAAAAAAAA==
B64;
	}

	private static function font_bold_b64() {
		return <<<'B64'
T1RUTwAMAIAAAwBAQ0ZGIH9XKuAAAADUAACNPkdERUYKrgsqAACYmAAAAFhHUE9TWWe37wAAmPAA
ADDMR1NVQrj6uPQAAMm8AAAAKk9TLzJyHRbIAACTrAAAAGBjbWFw9S/yrgAAlWwAAAMMaGVhZDB4
8pYAAI4UAAAANmhoZWEWIQrOAACTiAAAACRobXR4QfZ7rwAAjkwAAAU6bWF4cAFPUAAAAADMAAAA
Bm5hbWUZBDK6AACUDAAAAWBwb3N0/sAAvgAAmHgAAAAgAABQAAFPAAABAAQCAAEBAQtJbnRlci1C
b2xkAAEBAUf4mgD4mwH4nAwA+J0C+J4D+BQE+9cMA/dSDAQeSIKMj4uLHkiCjI+LiwwHHPmz/UEc
FKocCOcFHAV1D48dAACNOhIcB/4RAIQCAAEACAAOABUAGwAmADAANgA8AEMASQBTAFoAYABrAHEA
ewCCAI0AkQCXAJ4ApACrALUAwADHAM0A1ADaAOAA5wDtAPAA9wD9AQoBEAEXAR0BIwEuATYBPQFD
AUkBUAFWAVsBaAFvAXoBhQGLAZUBmwGiAakBrwG6AcQBygHQAdYB3QHjAe0B9AH6Af8CCgIQAhoC
IQIlAjACNgI9AkMCSgJMAlcCXgJiAmgCbwJ1AngCfgKFAosCkgKYAqUCqwKyArgCvgLJAtEC1QLc
AuIC6ALvAvYC/AMBAw4DFQMgAysDMQM7Az8DRgNTA1sDYwNtA3QDegN8A4ADhAOQA5gDpQOoA9ID
+gQEBAlBbWFjcm9uQWJyZXZlQW9nb25la0NhY3V0ZUNjaXJjdW1mbGV4Q2RvdGFjY2VudENjYXJv
bkRjYXJvbkVtYWNyb25FYnJldmVFZG90YWNjZW50RW9nb25la0VjYXJvbkdjaXJjdW1mbGV4R2Jy
ZXZlR2RvdGFjY2VudHVuaTAxMjJIY2lyY3VtZmxleEhiYXJJdGlsZGVJbWFjcm9uSWJyZXZlSW9n
b25la0lkb3RhY2NlbnRKY2lyY3VtZmxleHVuaTAxMzZMYWN1dGV1bmkwMTNCTGNhcm9uTmFjdXRl
dW5pMDE0NU5jYXJvbkVuZ09tYWNyb25PYnJldmVPaHVuZ2FydW1sYXV0UmFjdXRldW5pMDE1NlJj
YXJvblNhY3V0ZVNjaXJjdW1mbGV4U2NlZGlsbGF1bmkwMjFBVGNhcm9uVXRpbGRlVW1hY3JvblVi
cmV2ZVVyaW5nVWh1bmdhcnVtbGF1dFVvZ29uZWtXY2lyY3VtZmxleFljaXJjdW1mbGV4WmFjdXRl
WmRvdGFjY2VudGFicmV2ZWFtYWNyb25hb2dvbmVrY2FjdXRlY2NpcmN1bWZsZXhjZG90YWNjZW50
Y2Nhcm9uZGNyb2F0ZGNhcm9uZW1hY3JvbmVicmV2ZWVkb3RhY2NlbnRlb2dvbmVrZWNhcm9ubG9u
Z3NnY2lyY3VtZmxleGdicmV2ZWdkb3RhY2NlbnR1bmkwMTIzaGJhcmhjaXJjdW1mbGV4aXRpbGRl
aW1hY3JvbmlicmV2ZWlvZ29uZWtpampjaXJjdW1mbGV4dW5pMDEzN2xkb3RsYWN1dGV1bmkwMTND
bGNhcm9uZW5nbmFjdXRldW5pMDE0Nm5jYXJvbm9tYWNyb25vYnJldmVvaHVuZ2FydW1sYXV0cmFj
dXRldW5pMDE1N3JjYXJvbnNhY3V0ZXNjaXJjdW1mbGV4c2NlZGlsbGF0YmFydW5pMDE2M3RjYXJv
bnV0aWxkZXVuaTAwQjV1bWFjcm9udWJyZXZldXJpbmd1aHVuZ2FydW1sYXV0dW9nb25la3djaXJj
dW1mbGV4eWNpcmN1bWZsZXh6YWN1dGV6ZG90YWNjZW50RXVyb3VuaTIwMTVxdW90ZXJldmVyc2Vk
b25lLnN1cHN0d28uc3Vwc3RocmVlLnN1cHN1bmkwMEEwRGNyb2F0SUpMZG90VGJhcmtncmVlbmxh
bmRpY2h5cGhlbl9faHlwaGVubm9icmVhazQuMEludGVyIFVJIGFuZCBJbnRlciBpcyBhIHRyYWRl
bWFyayBvZiByc21zLkNvcHlyaWdodCAyMDE2IFRoZSBJbnRlciBQcm9qZWN0IEF1dGhvcnNJbnRl
ciBCb2xkSW50ZXIAAAEAIgAArQAAsAAArgAAqwEArwABhwIAigAAIwEAsQABigMAJQABjgAAJgAA
tQAAsgIBjwQAJwEBlAMAKQABmAEAKgAAuAEAtgEBmgQAKwABnwAALAABoAAALQABoQIAjAAALgEA
ugABpAMAMAAAvQAAvwAAjQAAvgAAuwEBqAIAjgAAMQIBqwIANAABrgIAwAAANQABsQEANgAAxAAA
wQIBswUANwEBuQAAOQEAxQABugAAxgAAOwABuwEAxwAAQgAAyAABvQAAyQIBvgEAzAEAkAAAQwAA
ogAARAAAzgABwAMARQABxAEARgAA0QEAzwEBxgQARwABywAASAABzAMASQAB0AEASgAAkQAA1QAB
0gAA1gAA0wEB0wMASwAB1wAATAAB2AAATQAAkgAB2QMATgEA1wAB3QMAUAAA2gAA3AAAkwAA2wAA
2AEB4QIAlAAAUQIB5AIAVAAB5wIA3QAAlQAAVQAB6gIAVgAA4AAB7QEA4QAA3gEB7wQAVwEB9AAA
WQEA4wAA4gAB9QAAWwAB9gEA5AAAnQAApwAABQAAYQAAZAAAYgAB+AAAEQkABwAAAgAAYAAAIAAA
ewAACQEAPAAAPgAAXAAAXgAAIQAABAAAZwAAEAAAXQAAoAAAPQAADgAAbwABOgAAiQAB+QAAdAAA
QQAACAAAaAAAAwAAaQAAdwAAdgAAdQAB+gAADQAADwAAeQAAGwEAcgAAagAAeAAAHQAAHwAAHgAA
DAAAqAAAnwAAnAAAXwAAlwAAQAAAPwAACwAApQAAqgAAmQAAoQAAiwAAjwAAcwAAZgAB+wIAmwAA
ngAAowAABgAAfQAAfAAAgwAAgAAAhQAAAQAB/gAAmgAB/wYBTwIAAQADAEkAzwFTAasCAwJwAwQD
WwPTBEkEnQUZBX4GFQaNBxoHoAgsCHUI5QkXCVsJnwn4CmsKrgsRC2QLxgweDEgMug1UDfcOig8O
D0IPnRADEBkQcBCZEMIRABFTEXsRwxIFEj0SgRLtEzETiBOjE88T/RQpFGcU2xUuFb4WIxaJFwIX
hBfnGIwZLRnNGkIauBtDG7gcTBzUHUIdjR4UHmwe1R9AH78gTiDwIaciaCMeI0QjoSPtJDgklSTz
JWYl8yZ8JtknVSftKF0o3ykWKZAqMSqGKr8rCStoK+EsKyyILPQtZS31LpYvWDAQMOExgjImMuUz
yDSXNWc13DZRNrE3Qze2OD44vzlGObs6TjrVOzk73jxUPMo9Vj3MPmE+5j95QARAVkCKQSVB50Ky
Q21EKUR0RN1FUEWERZdF6kY6Rl5Ggka7Rt9HI0eJSAhIVkiqSOJJLUlDSXhJr0nYSgBKKEqgSupL
ckvjTD9Mmk0KTWhOB06iTzpPqVAZUJ5RDlGcUh5S01NFU7lT91RHVJdU+1V9VhFWu1dvWBhYoVj1
WWlZ8VpXWqRbMlu9XBxce1zaXU5drV4sXstfPV+6X+lgXWD4YUphnWIyYphjE2NFY4lj3GQ1ZIpl
LGXdZlVmuGdEZ+toSmhxaNFpZ2mqah5qrmrRa4ZsFmzNbQNtOG2zbi9ua26mbstu8G9ob9hwwHFD
cf5yFXIrck9yZXJ5co1yo3K6ctFzBXMZcy5zQnNnc4xzs3Pac+90BHQZdDx0oHTkdRp1PnV4dbJ1
2XYAdiR2V3aVdut3L3eBd513sHfVeCl41XmReet6P3rBeyN7V3wlfEt8oH0ffal+IH70f8V/23/x
gDWASoCKgI2AkID4gWCBuYH1gjmCcoKGgpraDvecvIsV9+WLBfcD9+4F+KWLBfcH++4F9+eLBfye
HAXSBfwkiwWa/h0VtvcaBbj3Krf3Rb33YQi/+1+6+0S7+y0IuPsaBQ73nLyLFffliwX3A/fuBfil
iwX3B/vuBffniwX8nhwF0gX8JIsFmv4dFbb3GgW49yq390W992EIv/tfuvtEu/stCLj7GgWw+rcV
3YvOzYvbCIvbSMw5iwg4i0hKizsIizvOSd6LCPxPixXdi87Ni9sIi9tIzDmLCDiLSEqLOwiLO85J
3osIDvecvIsV9+WLBfcD9+4F+KWLBfcH++4F9+eLBfyeHAXSBfwkiwX37Pc4FfcLi+Drj/c9CPs3
iwWHS3lqXosIRotQ8vsViwj7EIs6K4f7PQj3OYsFjsWgsrWLCMqLziT3E4sI+93+wRW29xoFuPcq
t/dFvfdhCL/7X7r7RLv7LQi4+xoFDvecvIsV9+WLBfcD9+4F+KWLBfcH++4F9+eLBfyeHAXSBfwk
iwWa/h0VtvcaBbj3Krf3Rb33YQi/+1+6+0S7+y0IuPsaBfu0+qsV92eLBfsf98sF+6qLBQ73nLyL
FffliwX3A/fuBfiliwX3B/vuBffniwX8nhwF0gX8JIsFmv4dFbb3GgW49yq390W992EIv/tfuvtE
u/stCLj7GgX7uvqrFfdniwX3Y/fLBfuriwUO95y8ixX35YsF9wP37gX4pYsF9wf77gX354sF/J4c
BdIF/CSLBcj3KhX3I/c+Bfci+z4F95qLBYuSBfu197wF+3qLBfu0+7wFi4QF92r+sxW29xoFuPcq
t/dFvfdhCL/7X7r7RLv7LQi4+xoFDvecvIsV9+WLBfcD9+4F+KWLBfcH++4F9+eLBfyeHAXSBfwk
iwX3YMIV9zaL9wX2i/ceCIv3HvsF9fs2iwj7NYv7BiGL+x4Ii/se9wYg9zWLCPtR/lQVtvcaBbj3
Krf3Rb33YQi/+1+6+0S7+y0IuPsaBftN+tgVRotauovNCIvNvLrQiwjRi7tci0kIi0laXEaLCA73
nLyLFffliwX3A/fuBfiliwX3B/vuBffniwX8nhwF0gX8JIsFmv4dFbb3GgW49yq390W992EIv/tf
uvtEu/stCLj7GgX0HAUUFfzXiwWL+1IF+NeLBQ73nLyLFffliwX3A/fuBfiliwX3B/vuBffniwX8
nhwF0gX8JIsF92D3HhX3WIv3Kfcdi/dCCPtEiwWLN0JMK4sIKotCyovfCPtDiwWL+0L3Kvsd91eL
CPtR/qcVtvcaBbj3Krf3Rb33YQi/+1+6+0S7+y0IuPsaBQ73nLyLFffliwX3A/fuBfiliwX3B/vu
BZKLBUZSXj+LOQiL+xr3DTn3MIsI3YvkorynCEr3MAV1fnGBbosIW4tzp4u5CIvRw8D2vQj8nhwF
0gX8JIsFmv4dFbb3GgW49yq390W992EIv/tfuvtEu/stCLj7GgUO+dG8ixX35YsF9yb39gX4ZYsF
i/v2BfpwiwWL95EF/UqLBYv4CAX5E4sFi/eNBf0TiwWL9/8F+UeLBYv3kQUc+vaLBUb+KRX3v/ln
BdaLBYv9ZwUO5fcbixX5CYsF9+SL90T3Q4v3gAiL93H7MvcY+zyTCIuaBfctrfcH9wGL90UIi/dz
+zn3NPvbiwj844sF98Uc+ykVi/goBfekiwX3LYvsMYv7EQiL+wU8P/tHiwj7nPj5FYv4DQX3i4sF
9yOL2kGL+wEIi/sMKkH7F4sIDveO+aZ3FfgMi/d895Gt96kI+8mLBW37NvsUKvs+iwj7eov7Mfc+
i/fXCIv30Pcv90f3fYsI9z6L9xQrp/s2CPfJiwVf9+P7lvdW++eLCPwdi/u/+6uL/HsIi/x497v7
rPghiwgO9475Ifw4FfcgiwX3O4vTvYv3DwiL9UPE+xKFCJDTBfftofdn94as95wI+8mLBW37NvsU
Kvs+iwj7eov7Mfc+i/fXCIv30Pcv90f3fYsI9z6L9xQrp/s2CPfJiwVf9+P7lvdW++eLCPwdi/u/
+6uL/HsIi/xb95j7pvf9awhw+zUF54sFy4ujeotfCItfc3lLiwj7E4sFDveO+aZ3FfgMi/d895Gt
96kI+8mLBW37NvsUKvs+iwj7eov7Mfc+i/fXCIv30Pcv90f3fYsI9z6L9xQrp/s2CPfJiwVf9+P7
lvdW++eLCPwdi/u/+6uL/HsIi/x497v7rPghiwj7ARwGdBX3ZosF92P3ywX7qosFDveO+aZ3FfgM
i/d895Gt96kI+8mLBW37NvsUKvs+iwj7eov7Mfc+i/fXCIv30Pcv90f3fYsI9z6L9xQrp/s2CPfJ
iwVf9+P7lvdW++eLCPwdi/u/+6uL/HsIi/x497v7rPghiwj7IxwGfBX3I/c+Bfci+z4F95mLBYuS
Bfu197wF+3mLBfu1+7wFi4QFDveO+aZ3FfgMi/d895Gt96kI+8mLBW37NvsUKvs+iwj7eov7Mfc+
i/fXCIv30Pcv90f3fYsI9z6L9xQrp/s2CPfJiwVf9+P7lvdW++eLCPwdi/u/+6uL/HsIi/x497v7
rPghiwiLHAZ4FeWL1s+L4QiL4EDQMYsIMYtARos2CIs11kfliwgO9475pncV+AyL93z3ka33qQj7
yYsFbfs2+xQq+z6LCPt6i/sx9z6L99cIi/fQ9y/3R/d9iwj3Pov3FCun+zYI98mLBV/34/uW91b7
54sI/B2L+7/7q4v8ewiL/Hj3u/us+CGLCPsjHAerFfuZiwWLhAX3tfu8Bfd5iwX3tfe8BYuSBfuZ
iwX7Ivs+BQ73avknixX4WYv3pfesi/hmCIv4ZPul96z8VIsI/KWLBYsc+i4F98X3mxWL+lgF92KL
Bfexi/cq+yiL++EIi/vj+yr7KPuziwgO92r5J4sV+FmL96X3rIv4ZgiL+GT7pfes/FSLCPyliwWL
HPouBffF95sVi/pYBfdiiwX3sYv3Kvsoi/vhCIv74/sq+yj7s4sI+0kcBpAV+5mLBYuEBfe0+7wF
93qLBfe197wFi5IF+5mLBfsi+z4FDnb3G4sV+nuLBYv3kQX9SosFi/gLBfkUiwWL940F/RSLBYv3
/AX5SIsFi/eRBf55iwUOdvcbixX6e4sFi/eRBf1KiwWL+AsF+RSLBYv3jQX9FIsFi/f8BflIiwWL
95EF/nmLBfgi9yIV92eLBfsf98sF+6uLBQ529xuLFfp7iwWL95EF/UqLBYv4CwX5FIsFi/eNBf0U
iwWL9/wF+UiLBYv3kQX+eYsF+Bz3IhX3ZosF92P3ywX7qosFDnb3G4sV+nuLBYv3kQX9SosFi/gL
BfkUiwWL940F/RSLBYv3/AX5SIsFi/eRBf55iwX3+vcqFfcj9z4F9yL7PgX3mYsFi5IF+7X3vAX7
eYsF+7X7vAWLhAUOdvcbixX6e4sFi/eRBf1KiwWL+AsF+RSLBYv3jQX9FIsFi/f8BflIiwWL95EF
/nmLBfer9y4V3ovOzYvbCIvbSMw4iwg5i0hKizsIizvOSd2LCPhQixXdi87Ni9sIi9tIzDmLCDiL
SEqLOwiLO85J3osIDnb3G4sV+nuLBYv3kQX9SosFi/gLBfkUiwWL940F/RSLBYv3/AX5SIsFi/eR
Bf55iwX5qvgfFfzXiwWL+1IF+NeLBQ529xuLFfp7iwWL95EF/UqLBYv4CwX5FIsFi/eNBf0UiwWL
9/wF+UiLBYv3kQX+eYsF+In3HhX3WIv3Kfcdi/dCCPtEiwWLN0JMK4sIKotCyovfCPtDiwWL+0L3
Kfsd91iLCA529xuLFfp7iwWL95EF/UqLBYv4CwX5FIsFi/eNBf0UiwWL9/wF+UiLBYv3kQX+eYsF
+In3JhXli9bPi+EIi+BA0DGLCDGLQEaLNgiLNdZH5YsIDnb3G4sV+UKLBUZQYT6LOAiL+xr2Pfcw
iwjdi9uivacISvcwBXV+cYFuiwhai3Sni7kIi9HEwvW7CIv3kQX9SosFi/gLBfkUiwWL940F/RSL
BYv3/AX5SIsFi/eRBf55iwUOdvcbixX6e4sFi/eRBf1KiwWL+AsF+RSLBYv3jQX9FIsFi/f8BflI
iwWL95EF/nmLBff6+FkV+5mLBYuEBfe1+7wF93mLBfe197wFi5IF+5mLBfsi+z4FDkz3G4sV98WL
BYv40AX49YsFi/eNBfz1iwWL+DQF+TeLBYv3kQX+aIsFDvek+a93FfgKi/eh94GL+BsIi/dOBf0A
iwWL+3wF99iLBYb7U/sU+wz7aIsI+4OL+y73R4v30AiL99D3M/dF93qLCPc6i/cENLX7Igj3yosF
Yfe6+5b3Yvvjiwj8HIv7wvuwi/x3CIv8a/ev+7j4NosIDvek+a93FfgKi/eh94GL+BsIi/dOBf0A
iwWL+3wF99iLBYb7U/sU+wz7aIsI+4OL+y73R4v30AiL99D3M/dF93qLCPc6i/cENLX7Igj3yosF
Yfe6+5b3Yvvjiwj8HIv7wvuwi/x3CIv8a/ev+7j4NosI+zAcBnwV9yP3PgX3Ivs+BfeZiwWLkgX7
tPe8Bft6iwX7tfu8BYuEBQ73pPmvdxX4Cov3ofeBi/gbCIv3TgX9AIsFi/t8BffYiwWG+1P7FPsM
+2iLCPuDi/su90eL99AIi/fQ9zP3Rfd6iwj3Oov3BDS1+yII98qLBWH3uvuW92L744sI/ByL+8L7
sIv8dwiL/Gv3r/u4+DaLCH4cBnAV91iL9yn3HYv3Qgj7RIsFizdCTCuLCCqLQsqL3wj7Q4sFi/tC
9yn7HfdYiwgO96T5r3cV+AqL96H3gYv4GwiL904F/QCLBYv7fAX32IsFhvtT+xT7DPtoiwj7g4v7
LvdHi/fQCIv30Pcz90X3eosI9zqL9wQ0tfsiCPfKiwVh97r7lvdi++OLCPwci/vC+7CL/HcIi/xr
96/7uPg2iwh+HAZ4FeWL1s+L4QiL4EDQMYsIMYtARos2CIs11kfliwgO96T5r3cV+AqL96H3gYv4
GwiL904F/QCLBYv7fAX32IsFhvtT+xT7DPtoiwj7g4v7LvdHi/fQCIv30Pcz90X3eosI9zqL9wQ0
tfsiCPfKiwVh97r7lvdi++OLCPwci/vC+7CL/HcIi/xr96/7uPg2iwj7ifxeFfdniwX3Mvf8Bfur
iwUO9533G4sV98WLBYv5DwX5HYsFi/0PBffGiwWLHAXSBfvGiwWL/O4F/R2LBYv47gX7xYsFDved
9xuLFffFiwWL+Q8F+R2LBYv9DwX3xosFixwF0gX7xosFi/zuBf0diwWL+O4F+8WLBfh69yoV9yP3
PgX3Ivs+BfeaiwWLkgX7tfe8Bft6iwX7tPu8BYuEBQ74GBwGKRwEyhX7C4sFi/ecBfvGiwWL+5wF
/R2LBYv3nAX7xosFi/ucBfsOiwWL+0IF9w6LBYv+sAX3xosFi/kPBfkdiwWL/Q8F98aLBYv6sAX3
C4sF/D2LFYv7OAX9HYsFi/c4BQ79RvhMHAXSFfvFiwWLHPouBffFiwUO/Ub4TBwF0hX7xYsFixz6
LgX3xYsF0RwGbBXei87Ni9sIi9tIzDiLCDmLSEqLOwiLO85J3YsI/E+LFd2Lzs2L2wiL20jMOYsI
OItISos7CIs7zkneiwgO/Ub4TBwF0hX7xYsFixz6LgX3xYsF+5IcBmAV92aLBfsf98sF+6qLBQ79
RvhMHAXSFfvFiwWLHPouBffFiwX7mBwGYBX3ZosF92P3ywX7qosFDv1G+EwcBdIV+8WLBYsc+i4F
98WLBfu6HAZoFfcj9z4F9yL7PgX3mYsFi5IF+7X3vAX7eosF+7T7vAWLhAUO/Ub4TBwF0hX7xYsF
ixz6LgX3xYsFgBwGdhX3Covh6473PQj7NosFhkt5al6LCEeLT/L7FYsI+w+LOiuH+z0I9zmLBY3F
obK0iwjLi80k9xSLCA79RvhMHAXSFfvFiwWLHPouBffFiwX3HhwHXRX814sFi/tSBfjXiwUO/Ub4
TBwF0hX7xYsFixz6LgX3xYsF+yscBlwV91eL9yr3HYv3Qgj7RYsFizdDTCuLCCqLQsqL3wj7RIsF
i/tC9yr7HfdYiwgO/Ub4TBwF0hX7xYsFixz6NAVBUF47izUIi/sa9j33MIsI3YvborynCEv3MAV1
fnGBbosIWot0p4u5CIvRxML1uwgO/Ub4TBwF0hX7xYsFixz6LgX3xYsF+yscBmQV5YvVz4vhCIvg
QdAxiwgwi0FGizYIizXVR+aLCA5H+Mt3FffHi/dQ9zyL98EIi/qlBfvCiwWL/qoFi/skQUH7C4sI
+wuLQNWL9yMIi+cF+8WLBYs0BYv7wPdR+zz3yosIDkf4y3cV98eL91D3PIv3wQiL+qUF+8KLBYv+
qgWL+yRBQfsLiwj7C4tA1Yv3IwiL5wX7xYsFizQFi/vA91H7PPfKiwj3XBwGfBX3I/c+Bfci+z4F
95qLBYuSBfu197wF+3qLBfu0+7wFi4QFDvdk9xuLFffFiwWL+D4F91r3bgX4O/0YBff9iwX80fnh
BfjB+RkF/AmLBfwB/EAFKPsMRi1KIwiQ9+cFi/grBfvFiwUO92T3G4sV98WLBYv4PgX3WvduBfg7
/RgF9/2LBfzR+eEF+MH5GQX8CYsF/AH8QAUo+wxGLUojCJD35wWL+CsF+8WLBfgCHPhQFfdniwX3
Mvf8BfuriwUOIPcbixX6SIsFi/eRBf0XiwWLHATVBfvFiwUOIPcbixX6SIsFi/eRBf0XiwWLHATV
BfvFiwW19yIV92aLBfdj98sF+6uLBQ4g9xuLFfpIiwWL95EF/ReLBYscBNUF+8WLBfeKHPhQFfdn
iwX3Mvf8BfusiwUOIPcbixX6SIsFi/eRBf0XiwWLHATVBfvFiwX4p/vIFfdFiwXA+BMF+3qLBQ5y
92yLFfpIiwWL95EF/RaLBYv4WAX38fddBYv3nAX78fteBYv4ngX7xosFi/1OBftV+wMFi/ucBfdV
9wQFDvkX9xuLFffDiwWL+VMFi/cEg/dviPdJCMD7XMf7Za4kCPeP/VMF95WLBfeL+VMFrvXK9229
910IiPtQg/t0i/sECIv9UwX3x4sFixwF0gX8aosF+4L9QAVtLF37W2n7NQho9zZd91tt6Qj7hvlA
BfxoiwUO97z3G4sV98yLBYv5QQWL44L3NID3SAjn+07C+wHe+xoI+ED9QAX36YsFixwF0gX7zIsF
i/1fBYspk/s0lvsmCEr3L0z3BVDsCPxr+YYF++iLBQ73vPcbixX3zIsFi/lBBYvjgvc0gPdICOf7
TsL7Ad77Ggj4QP1ABffpiwWLHAXSBfvMiwWL/V8FiymT+zSW+yYISvcvTPcFUOwI/Gv5hgX76IsF
+ab3OBX3Covh6473PQj7NosFh0t4al6LCEeLT/L7FYsI+w+LOiuH+z0I9zmLBY3FobK0iwjLi80k
9xSLCA73vPcbixX3zIsFi/lBBYvjgvc0gPdICOf7TsL7Ad77Ggj4QP1ABffpiwWLHAXSBfvMiwWL
/V8FiymT+zSW+yYISvcvTPcFUOwI/Gv5hgX76IsF+K33IhX3ZosF92P3ywX7qosFDve89xuLFffM
iwWL+UEFi+OC9zSA90gI5/tOwvsB3vsaCPhA/UAF9+mLBYscBdIF+8yLBYv9XwWLKZP7NJb7JghK
9y9M9wVQ7Aj8a/mGBfvoiwX4Nhz4UBX3Z4sF9zH3/AX7q4sFDve89xuLFffMiwWL+UEFi+OC9zSA
90gI5/tOwvsB3vsaCPhA/UAF9+mLBYscBdIF+8yLBYv9XwWLKZP7NJb7JghK9y9M9wVQ7Aj8a/mG
BfvoiwX4i/hZFfuZiwWLhAX3tPu8Bfd6iwX3tfe8BYuSBfuZiwX7Ivs+BQ73vPom/DUVtIDBhMaL
CPeEi/cP9wCL92UIi/eKBYaLBYscBVIF+8yLBYv9XwWLKZP7NJb7JghK9y9M9wVQ7Aj8a/mGBfvo
iwWLHPouBffMiwWL+UEFi+OC9zSA90gI5/tOwvsB3vsaCPhA/UAFtIsFiyYFi0ptci6LCG+LbY5s
jwgO9835qXcV+B+L98D3q4v4eQiL+Hv7wPer/B+LCPwfi/vA+6uL/HsIi/x498D7rPgfiwiL96MV
+3uL+y73Qov30wiL99T3LvdD93uLCPd7i/cu+0KL+9UIi/vT+y77Qvt7iwgO9835qXcV+B+L98D3
q4v4eQiL+Hv7wPer/B+LCPwfi/vA+6uL/HsIi/x498D7rPgfiwiL96MV+3uL+y73Qov30wiL99T3
LvdD93uLCPd7i/cu+0KL+9UIi/vT+y77Qvt7iwj7cRwFcRXdi87Ni9sIi9tIzDmLCDiLSEqLOwiL
O85J3osI+E+LFd2Lz82L2wiL20fMOYsIOItISos7CIs7zkneiwgO9835qXcV+B+L98D3q4v4eQiL
+Hv7wPer/B+LCPwfi/vA+6uL/HsIi/x498D7rPgfiwiL96MV+3uL+y73Qov30wiL99T3LvdD93uL
CPd7i/cu+0KL+9UIi/vT+y77Qvt7iwj3IRwFexX3Covh6473PQj7NosFhkt5al6LCEeLT/L7FYsI
+xCLOyuH+z0I9zmLBY3FobK0iwjKi84k9xSLCA73zfmpdxX4H4v3wPeri/h5CIv3g0P3UfsN9xYI
9PcoBfso8QUr+x0FI8n7EKz7G4sI/B+L+8D7q4v8ewiL+4LU+1H3DfsXCCL7KAX3KCYF6/cdBfRN
9w9r9xqLCPvV+GIVYdl18Iv3DwiL99T3LvdD93uLCNeLz3jDZwj7XP45FUCLSJ5Srwj4nfl4BbQ9
oSaL+w8Ii/vT+y77Qvt7iwgO9835qXcV+B+L98D3q4v4eQiL+Hv7wPer/B+LCPwfi/vA+6uL/HsI
i/x498D7rPgfiwiL96MV+3uL+y73Qov30wiL99T3LvdD93uLCPd7i/cu+0KL+9UIi/vT+y77Qvt7
iwglHAVlFfdmiwX7H/fLBfuqiwUO9835qXcV+B+L98D3q4v4eQiL+Hv7wPer/B+LCPwfi/vA+6uL
/HsIi/x498D7rPgfiwiL96MV+3uL+y73Qov30wiL99T3LvdD93uLCPd7i/cu+0KL+9UIi/vT+y77
Qvt7iwj7ABwFZRX3ZosF92P3ywX7qosFDvfN+al3Ffgfi/fA96uL+HkIi/h7+8D3q/wfiwj8H4v7
wPuri/x7CIv8ePfA+6z4H4sIi/ejFft7i/su90KL99MIi/fU9y73Q/d7iwj3e4v3LvtCi/vVCIv7
0/su+0L7e4sI+yMcBW0V9yP3PgX3Ivs+BfeaiwWLkgX7tfe8Bft6iwX7tPu8BYuEBQ73zfmpdxX4
H4v3wPeri/h5CIv4e/vA96v8H4sI/B+L+8D7q4v8ewiL/Hj3wPus+B+LCIv3oxX7e4v7LvdCi/fT
CIv31Pcu90P3e4sI93uL9y77Qov71QiL+9P7LvtC+3uLCPe2HAZiFfzXiwWL+1IF+NeLBQ73zfmp
dxX4H4v3wPeri/h5CIv4e/vA96v8H4sI/B+L+8D7q4v8ewiL/Hj3wPus+B+LCIv3oxX7e4v7LvdC
i/fTCIv31Pcu90P3e4sI93uL9y77Qov71QiL+9P7LvtC+3uLCIscBWEV91iL9yn3HYv3Qgj7RIsF
izdDTCqLCCuLQsqL3wj7RIsFi/tC9yr7HfdXiwgO9835qXcV+B+L98D3q4v4eQiL+Hv7wPer/B+L
CPwfi/vA+6uL/HsIi/x498D7rPgfiwiL96MV+3uL+y73Qov30wiL99T3LvdD93uLCPd7i/cu+0KL
+9UIi/vT+y77Qvt7iwj3rRwFZRX3hffLBfuziwX7PfvLBfscixX3OffLBfugiwUg+8sFDvnH+bWL
FRwElosFi/eRBf1KiwWL+AsF+ROLBYv3jQX9E4sFi/f8BflIiwWL95EFHPtwiwX8QYv7rvu0i/xe
CIv8W/eu+7X4PYsI90L3mxX7OYsF+5CL+zT3LYv33AiL99/3NPcs95aLCPcziwUOyfcbixX3xYsF
i/h7BfehiwX364v3Wfdhi/e7CIv3uftW92b754sI/NmLBffF/YkVi/iNBfdviwX3T4vjJov7KgiL
+yozI/tOiwgO99r5qXcV7IvlnN2rCPcP+y0F97GLBftr96MF9yT3FuT3X4v3nAiL+Hv7wPer/B+L
CPwfi/vA+6uL/HsIi/x498D7rPgfiwgt+KgV91L7jgVthGuHaYsI+3uL+y73Qov30wiL99T3LvdD
93uLCPd7i/cu+0KL+9UIi/s3Y/sRRTgI+wD3HwUO2/cbixX3xYsFi/ioBfeEiwX3sPyoBffmiwX7
0fjZBfc+1On3J4v3YAiL97n7VvdU++eLCPzZiwX3xf1bFYv4XwX3b4sF90+L4ziL+yoIi/spMz77
TosIDtv3G4sV98WLBYv4qAX3hIsF97D8qAX35osF+9H42QX3PtTp9yeL92AIi/e5+1b3VPvniwj8
2YsF98X9WxWL+F8F92+LBfdPi+M4i/sqCIv7KTM++06LCCL56RX3ZosF92P3ywX7qosFDtv3G4sV
98WLBYv4qAX3hIsF97D8qAX35osF+9H42QX3PtTp9yeL92AIi/e5+1b3VPvniwj82YsF98X9WxWL
+F8F92+LBfdPi+M4i/sqCIv7KTM++06LCPtbHPsXFfdmiwX3Mvf8BfuriwUO2/cbixX3xYsFi/io
BfeEiwX3sPyoBffmiwX70fjZBfc+1On3J4v3YAiL97n7VvdU++eLCPzZiwX3xf1bFYv4XwX3b4sF
90+L4ziL+yoIi/spMz77TosI+x8cBIwV+5mLBYuEBfe0+7wF93qLBfe197wFi5IF+5qLBfsi+z4F
Dtf5PXUV9/6L92n3Q4v3owiL9477VvcU+4/FCPsbrAX7Eqn7BLqL9wMIi+/j0/cwiwj3LYvqRpb7
Cwj3u4sFhvea+2z3S/veiwj72Iv7gPtIi/uhCIv7bfcr+xP3kE4I9zhiBfc2Y+pciyUIi/sF+wA+
+zeLCPs5i/sN1oH3Kwj7vYsFlPvR93n7O/f6iwgO1/k9dRX3/ov3afdDi/ejCIv3jvtW9xT7j8UI
+xusBfsSqfsEuov3AwiL7+PT9zCLCPcti+pGlvsLCPe7iwWG95r7bPdL+96LCPvYi/uA+0iL+6EI
i/tt9yv7E/eQTgj3OGIF9zZj6lyLJQiL+wX7AD77N4sI+zmL+w3WgfcrCPu9iwWU+9H3efs79/qL
CPsLHAZ2FfdniwX3Y/fLBfuriwUO1/k9dRX3/ov3afdDi/ejCIv3jvtW9xT7j8UI+xusBfsSqfsE
uov3AwiL7+PT9zCLCPcti+pGlvsLCPe7iwWG95r7bPdL+96LCPvYi/uA+0iL+6EIi/tt9yv7E/eQ
Tgj3OGIF9zZj6lyLJQiL+wX7AD77N4sI+zmL+w3WgfcrCPu9iwWU+9H3efs79/qLCPstHAZ+Ffcj
9z4F9yL7PgX3mosFi5IF+7X3vAX7eosF+7T7vAWLhAUO1/i1/DYV9yCLBfc7i9O9i/cPCIv1RMT7
E4UIkM4F9+Cb91X3Pov3lwiL9477VvcU+4/FCPsbrAX7Eqn7BLqL9wMIi+/j0/cwiwj3LYvqRpb7
Cwj3u4sFhvea+2z3S/veiwj72Iv7gPtIi/uhCIv7bfcr+xP3kE4I9zhiBfc2Y+pciyUIi/sF+wA+
+zeLCPs5i/sN1oH3Kwj7vYsFk/u691r7OffPdQhx+zIF54sFy4uje4tfCItfc3lLiwj7E4sFDtf5
PXUV9/6L92n3Q4v3owiL9477VvcU+4/FCPsbrAX7Eqn7BLqL9wMIi+/j0/cwiwj3LYvqRpb7Cwj3
u4sFhvea+2z3S/veiwj72Iv7gPtIi/uhCIv7bfcr+xP3kE4I9zhiBfc2Y+pciyUIi/sF+wA++zeL
CPs5i/sN1oH3Kwj7vYsFlPvR93n7O/f6iwj7LRwHrRX7mIsFi4QF97T7vAX3eosF97X3vAWLkgX7
mosF+yL7PgUO8dYcBNUV+FyLBYsc+ysF98aLBYscBNUF+FuLBYv3kQUc+z+LBQ7x1hwE1RX4XIsF
ixz7KwXmiwVt+0UF54sFy4uje4tfCItfc3lLiwj7E4sFi/sLBfcgiwX3O4vTvYv3DwiL9UTE+xOF
CJHjBeiLBYscBNUF+FuLBYv3kQUc+z+LBQ7x1hwE1RX4XIsFixz7KwX3xosFixwE1QX4W4sFi/eR
BRz7P4sF+Gb4WRX7mIsFi4QF97T7vAX3eosF97X3vAWLkgX7mosF+yL7PgUO9375gnYV+ASL94v3
bov32giL+lsF+8aLBYv+QgWL+0L7DvsR+0+LCPtPi/sP9xGL90IIi/pCBfvFiwWL/lsFi/va94j7
bvgHiwgO9375gnYV+ASL94v3bov32giL+lsF+8aLBYv+QgWL+0L7DvsR+0+LCPtPi/sP9xGL90II
i/pCBfvFiwWL/lsFi/va94j7bvgHiwgkHAZ1FfdmiwX7H/fLBfuqiwUO9375gnYV+ASL94v3bov3
2giL+lsF+8aLBYv+QgWL+0L7DvsR+0+LCPtPi/sP9xGL90IIi/pCBfvFiwWL/lsFi/va94j7bvgH
iwj7ARwGdRX3ZosF92P3ywX7qosFDvd++YJ2FfgEi/eL926L99oIi/pbBfvGiwWL/kIFi/tC+w77
EftPiwj7T4v7D/cRi/dCCIv6QgX7xYsFi/5bBYv72veI+274B4sI+yMcBn0V9yP3PgX3Ivs+BfeZ
iwWLkgX7tfe8Bft6iwX7tPu8BYuEBQ73fvmCdhX4BIv3i/dui/faCIv6WwX7xosFi/5CBYv7QvsO
+xH7T4sI+0+L+w/3EYv3QgiL+kIF+8WLBYv+WwWL+9r3iPtu+AeLCPtyHAaBFd2Lzs2L2wiL20jM
OYsIOItISos7CIs7zkneiwj4T4sV3ovOzYvbCIvbSMw4iwg5i0hKizsIizvOSd2LCA73fvmCdhX4
BIv3i/dui/faCIv6WwX7xosFi/5CBYv7QvsO+xH7T4sI+0+L+w/3EYv3QgiL+kIF+8WLBYv+WwWL
+9r3iPtu+AeLCPcgHAaLFfcKi+Hrjvc9CPs2iwWGS3lqXosIR4tP8vsViwj7D4s6K4f7PQj3OYsF
jcWhsrSLCMuLzST3FIsIDvd++YJ2FfgEi/eL926L99oIi/pbBfvGiwWL/kIFi/tC+w77EftPiwj7
T4v7D/cRi/dCCIv6QgX7xYsFi/5bBYv72veI+274B4sI97UcB3IV/NeLBYv7UgX414sFDvd++YJ2
FfgEi/eL926L99oIi/pbBfvGiwWL/kIFi/tC+w77EftPiwj7T4v7D/cRi/dCCIv6QgX7xYsFi/5b
BYv72veI+274B4sIixwGcRX3V4v3Kvcdi/dCCPtFiwWLN0NMK4sIKotCyovfCPtEiwWL+0L3Kvsd
91iLCA73fvmCdhX4BIv3i/dui/faCIv6WwX7xosFi/5CBYv7QvsO+xH7T4sI+0+L+w/3EYv3QgiL
+kIF+8WLBYv+WwWL+9r3iPtu+AeLCIscBh4V9zWL9wX2i/ceCIv3HvsF9fs1iwj7Nov7BSGL+x4I
i/se9wUg9zaLCIv3GBVGi1q6i80Ii827utGLCNCLu1yLSQiLSVtcRosIDvd++YJ2FfgEi/eL926L
99oIi/pbBfvGiwWL/kIFi/tC+w77EftPiwj7T4v7D/cRi/dCCIv6QgX7xYsFi/5bBYv72veI+274
B4sI96wcBnUV94X3ywX7s4sF+z37ywX7G4sV9zj3ywX7oIsFIPvLBQ73fvnH/EMV3YvborynCEv3
MAV0fnKBbosIWotzp4u5CIv09zi39yjyCMGturavvQjG17Twi/cgCIv6WwX7xosFi/5CBYv7QvsO
+xH7T4sI+0+L+w/3EYv3QgiL+kIF+8WLBYv+WwWL+8X3avtn999yCEFYWU6LMgiL+xr2PfcwiwgO
95z4z4sV+COLBfiSHAXSBfvliwX7ev1jBV77Kl37QFn7XwhY911b90Jc9yoI+4L5YwX754sFDvnw
+FWLFffxiwX3WfmOBaj3BZ33C573EAig+xSf+w2mIAj3Wv2OBffwiwX4JRwF0gX74osF+0H9cQVt
+xxx+zRz+ywIcPcscPc0avccCPtJ+XEF+9GLBftK/XEFafsdcfs2cPstCHP3LXH3Nm33HQj7Qflx
BfvhiwUO+fD4VYsV9/GLBfdZ+Y4FqPcFnfcLnvcQCKD7FJ/7DaYgCPda/Y4F9/CLBfglHAXSBfvi
iwX7Qf1xBW37HHH7NHP7LAhw9yxw9zRq9xwI+0n5cQX70YsF+0r9cQVp+x1x+zZw+y0Ic/ctcfc2
bfcdCPtB+XEF++GLBfn79yoV9yL3PgX3Ivs+BfeaiwWLkgX7tfe8Bft6iwX7tPu8BYuEBQ73i76L
Fff1iwX3avfMBdL0p8Sy0wiyQqdT0CII92P7zAX3/osF/KP5lwX4d/ljBfvuiwX7OvuOBUUgZz1j
Oghk3GjZRvYI+zf3jgX79osF+Hv9bAUO93z47YsV98SLBYv4xAX4s/o2Bfv4iwX7iPxkBWhIbk1u
PAht2W7JZc8I+5D4ZAX7+YsF+Lz+NgUO93z47YsV98SLBYv4xAX4s/o2Bfv4iwX7iPxkBWhIbk1u
PAht2W7JZc8I+5D4ZAX7+YsF+Lz+NgWy+sQV92aLBfdj98sF+6qLBQ73fPjtixX3xIsFi/jEBfiz
+jYF+/iLBfuI/GQFaEhuTW48CG3Zbsllzwj7kPhkBfv5iwX4vP42BZD6zBX3Ivc+Bfci+z4F95qL
BYuSBfu197wF+3qLBfu0+7wFi4QFDvd8+O2LFffEiwWL+MQF+LP6NgX7+IsF+4j8ZAVoSG5NbjwI
bdluyWXPCPuQ+GQF+/mLBfi8/jYFQfrQFd2Lzs2L2wiL20jMOYsIOItISos7CIs7zkneiwj4T4sV
3ovOzYvbCIvbSMw4iwg5i0dKizsIizvPSd2LCA7q9weLFRwEbYsFi/eRBfxqiwUmiyeLJoYIytTH
1cDUCPjl+doFi/dMBRz7k4sFi/uRBfh7iwXqi+qL6o8IUEdSRlpHCPzw/ekFDur3B4sVHARtiwWL
95EF/GqLBSaLJ4smhgjK1MfVwNQI+OX52gWL90wFHPuTiwWL+5EF+HuLBeqL6ovqjwhQR1JGWkcI
/PD96QX4XxwFqRX3ZosF92P3ywX7qosFDur3B4sVHARtiwWL95EF/GqLBSaLJ4smhgjK1MfVwNQI
+OX52gWL90wFHPuTiwWL+5EF+HuLBeqL6ovqjwhQR1JGWkcI/PD96QX4zBwFrRXli9bPi+EIi+BA
0DGLCDGLQEaLNgiLNdZH5YsIDur3B4sVHARtiwWL95EF/GqLBSaLJ4smhgjK1MfVwNQI+OX52gWL
90wFHPuTiwWL+5EF+HuLBeqL6ovqjwhQR1JGWkcI/PD96QX4PRwG4BX7mYsFi4QF97X7vAX3eosF
97X3vAWLkgX7mosF+yL7PgUOP/hMdRX3OYv3ANTB8wiViwWL+y8F97CLBYv5hQWL96P7fvcA+4SL
CPuOi/tI+wNS+1YI96ddBaPT0sT3CIsI9wSLylWLLAiLhgWLQjyD+1R4CPtwdvteQ4v7jgiL+3H3
M/sG92mLCOD3ZxUoi0W4i+IIi+XVtvcDmwjNlPcLm7ClCIv7DQWL+wopLvsgiwgOP/hMdRX3OYv3
ANTB8wiViwWL+y8F97CLBYv5hQWL96P7fvcA+4SLCPuOi/tI+wNS+1YI96ddBaPT0sT3CIsI9wSL
ylWLLAiLhgWLQjyD+1R4CPtwdvteQ4v7jgiL+3H3M/sG92mLCOD3ZxUoi0W4i+IIi+XVtvcDmwjN
lPcLm7ClCIv7DQWL+wopLvsgiwhf+sMV92aLBfdj98sF+6qLBQ4/+Ex1Ffc5i/cA1MHzCJWLBYv7
LwX3sIsFi/mFBYv3o/t+9wD7hIsI+46L+0j7A1L7Vgj3p10Fo9PSxPcIiwj3BIvKVYssCIuGBYtC
PIP7VHgI+3B2+15Di/uOCIv7cfcz+wb3aYsI9ykcBP4V91iL9yn3HYv3Qgj7RIsFizdDTCqLCCqL
QsqL3wj7Q4sFi/tC9yr7HfdXiwhL/r8VKItFuIviCIvl1bb3A5sIzZT3C5uwpQiL+w0Fi/sKKS77
IIsIDj/4THUV9zmL9wDUwfMIlYsFi/svBfewiwWL+YUFi/ej+373APuEiwj7jov7SPsDUvtWCPen
XQWj09LE9wiLCPcEi8pViywIi4YFi0I8g/tUeAj7cHb7XkOL+44Ii/tx9zP7BvdpiwiRHAUKFfcj
9z4F9yL7PgX3mosFi5IF+7X3vAX7eosF+7T7vAWLhAX35/7LFSiLRbiL4giL5dW29wObCM2U9wub
sKUIi/sNBYv7Ciku+yCLCA4/+Ex1Ffc5i/cA1MHzCJWLBYv7LwX3sIsFi/mFBYv3o/t+9wD7hIsI
+46L+0j7A1L7Vgj3p10Fo9PSxPcIiwj3BIvKVYssCIuGBYtCPIP7VHgI+3B2+15Di/uOCIv7cfcz
+wb3aYsI4PdnFSiLRbiL4giL5dW29wObCM2U9wubsKUIi/sNBYv7Ciku+yCLCPsx+s8V3YvOzYvb
CIvbSMw5iwg4i0hKizsIizvOSd6LCPhPixXdi87Ni9sIi9tIzDmLCDiLSEqLOwiLO85J3osIDj/4
THUV9zmL9wDUwfMIlYsFi/svBfewiwWL+YUFi/ej+373APuEiwj7jov7SPsDUvtWCPenXQWj09LE
9wiLCPcEi8pViywIi4YFi0I8g/tUeAj7cHb7XkOL+44Ii/tx9zP7Bvdpiwjg92cVKItFuIviCIvl
1bb3A5sIzZT3C5uwpQiL+w0Fi/sKKS77IIsIZPrDFfdniwX7H/fLBfuqiwUOP/hMdRX3OYv3ANTB
8wiViwWL+y8F97CLBYv5hQWL96P7fvcA+4SLCPuOi/tI+wNS+1YI96ddBaPT0sT3CIsI9wSLylWL
LAiLhgWLQjyD+1R4CPtwdvteQ4v7jgiL+3H3M/sG92mLCPhLHAX/FfzXiwWL+1IF+NeLBfv2HPuS
FSiLRbiL4giL5dW29wObCM2U9wubsKUIi/sNBYv7Ciku+yCLCA4/+Ex1Ffc5i/cA1MHzCJWLBYv7
HwWKiwU1TlY+iy4Ii/sa9j73MIsI3YvborynCEv3MAV3f3CAbYsIWotzp4u4CIvSxLz2vAiL+YUF
i/ej+373APuEiwj7jov7SPsDUvtWCPenXQWj09LE9wiLCPcEi8pViywIi4YFi0I8g/tUeAj7cHb7
XkOL+44Ii/tx9zP7Bvdpiwjg92cVKItFuIviCIvl1bb3A5sIzZT3C5uwpQiL+w0Fi/sKKS77IIsI
Dj/4THUV9zmL9wDUwfMIlYsFi/svBfewiwWL+YUFi/ej+373APuEiwj7jov7SPsDUvtWCPenXQWj
09LE9wiLCPcEi8pViywIi4YFi0I8g/tUeAj7cHb7XkOL+44Ii/tx9zP7Bvdpiwj3KRwEwBX3LIv3
D/cHi/cjCIv3IvsP9wf7LIsI+yuL+xD7B4v7IgiL+yP3EPsH9yuLCEv+gRUoi0W4i+IIi+XVtvcD
mwjNlPcLm7ClCIv7DQWL+wopLvsgiwjLHAR3FUmLVsCLzgiLzcDAzYsIzovAVotJCItIVlZIiwgO
P/hMdRX3OYv3ANTB8wiViwWL+y8F97CLBYv5hQWL96P7fvcA+4SLCPuOi/tI+wNS+1YI96ddBaPT
0sT3CIsI9wSLylWLLAiLhgWLQjyD+1R4CPtwdvteQ4v7jgiL+3H3M/sG92mLCPe2HAUYFfcKi+Hr
jvc9CPs2iwWGS3lqXosIR4tP8vsViwj7EIs7K4f7PQj3OYsFjcWgsrWLCMqLziT3FIsI+2H+2RUo
i0W4i+IIi+XVtvcDmwjNlPcLm7ClCIv7DQWL+wopLvsgiwgO+Ov4XHUV9z+L9zjL1PcGCOH7A/ck
SPdLiwj3pov3SfcauPdfCPuqoAVqNTxdIYsI+yqLJeaE904I+ZGLBYvfBYv4Evt79037uIsI+yWL
+wpcNToIRuH7A7X7KIsI+46L+0j7A1L7Vgj3p10Fo9PTxPcHiwj3BIvLVIstCIsvBftXiwX7mIv7
gyWL+5IIi/tx9zP7Bvd5iwj3xviLFYs6BYv7Ciou+yCLCCiLRbiL5wiL5ODN9ymLCPhG91AVmPce
4e73I4sI9x+L4C6T+yQIDqX5hngV95aL91n3YIv4CAiL+BL7YfdV+4yLCPtSizP7BWIyCIKLBYv4
xAX7wIsFixz6LgX3u4sFi/dHBZmLBbUx5/sA90uLCC/3hRX7LYsz9xqL914Ii/df4vcX9y6LCPcx
i977Hov7WAiL+1k3+x/7MIsIDqX5hngV95aL91n3YIv4CAiL+BL7YfdV+4yLCPtSizP7BWIyCIKL
BYv4xAX7wIsFixz4jAX3wIsFi/jpBZSLBbUx5/sA90uLCC/3hRX7LYsz9xqL914Ii/df4vcX9y6L
CPcxi977Hov7WAiL+1k3+x/7MIsIDk/5CHUV96CL91H3JbX3fwj7q74Fc/sNPkH7CIsI+zSLN/ch
i/dcCIv3Xt/3H/c0iwj3CIvVQ6T7CAj3q78FYfd6+1L3Ivudiwj75Yv7Zvt8i/vuCIv77Pdm+3z3
5YsIDk/4h/w2FfcgiwX3O4vTvYv3DwiL9UTE+xKFCI/PBfeCn/c59yCy924I+6u+BXP7DT5B+wiL
CPs0izf3IYv3XAiL917f9x/3NIsI9wiL1UOk+wgI96u/BWH3evtS9yL7nYsI++WL+2b7fIv77giL
+9X3S/tz971uCHH7MgXmiwXLi6R7i18Ii19yeUuLCPsTiwUOT/kIdRX3oIv3Ufcltfd/CPurvgVz
+w0+QfsIiwj7NIs39yGL91wIi/de3/cf9zSLCPcIi9VDpPsICPervwVh93r7Uvci+52LCPvli/tm
+3yL++4Ii/vs92b7fPfliwj7ARwFAhX3ZosF92P3ywX7qosFDk/5CHUV96CL91H3JbX3fwj7q74F
c/sNPkH7CIsI+zSLN/chi/dcCIv3Xt/3H/c0iwj3CIvVQ6T7CAj3q78FYfd6+1L3Ivudiwj75Yv7
Zvt8i/vuCIv77Pdm+3z35YsI+yMcBQoV9yP3PgX3Ivs+BfeZiwWLkgX7tfe8Bft6iwX7tPu8BYuE
BQ5P+Qh1Ffegi/dR9yW1938I+6u+BXP7DT5B+wiLCPs0izf3IYv3XAiL917f9x/3NIsI9wiL1UOk
+wgI96u/BWH3evtS9yL7nYsI++WL+2b7fIv77giL++z3Zvt89+WLCIscBQYV5YvVz4vhCIvgQdAx
iwgwi0FGizYIizXVR+aLCA5P+Qh1Ffegi/dR9yW1938I+6u+BXP7DT5B+wiLCPs0izf3IYv3XAiL
917f9x/3NIsI9wiL1UOk+wgI96u/BWH3evtS9yL7nYsI++WL+2b7fIv77giL++z3Zvt89+WLCPsj
HAY5FfuZiwWLhAX3tPu8Bfd6iwX3tfe8BYuSBfuZiwX7Ivs+BQ6l+K14FfdKi+j3ALTlCJqLBYv7
RwX3u4sFixwF0gX7wIsFi/zEBYGLBWPkM/cF+1KLCPuMi/ti+1WL/BIIi/wI91r7YPeWiwjn94UV
+zCLN/cfi/dZCIv3WN33Hvcyiwj3Lovh+xeL+18Ii/teNPsa+y2LCA6l+K14FfdKi+j3ALTlCJqL
BYv7RwX3u4sFixwEvgX3EosFi/dIBfsSiwWL6wX7wIsFiysF+7mLBYv7SAX3uYsFi/uwBYGLBWPk
M/cF+1KLCPuMi/ti+1WL/BIIi/wI91r7YPeWiwjn94UV+zCLN/cfi/dZCIv3WN33Hvcyiwj3Lovh
+xeL+18Ii/teNPsa+y2LCA73rPiteBX3Sovo9wC05QiaiwWL+0cF97uLBYscBdIF+8CLBYv8xAWB
iwVj5DP3BftSiwj7jIv7YvtVi/wSCIv8CPda+2D3losI5/eFFfswizf3H4v3WQiL91jd9x73MosI
9y6L4fsXi/tfCIv7XjT7Gvstiwj5KPpUFfdFiwXA+BMF+3qLBQ5e+Q11FfeYi/dG9w3C904I+6S+
BWs1PF0iiwj7K4sl6YT3Swj5kYsFi98Fi/gS+333Tfu4iwj724v7Zvt+i/vtCIv79fdm+3L36osI
+5H5RxWX9x7h7vcjiwj3H4vaMJr7JggOXvkNdRX3mIv3RvcNwvdOCPukvgVrNTxdIosI+yuLJemE
90sI+ZGLBYvfBYv4Evt99037uIsI+9uL+2b7fov77QiL+/X3Zvty9+qLCPuR+UcVl/ce4e73I4sI
9x+L2jCa+yYI/GL47xXdi87Ni9sIi9tIzDmLCDiLSEqLOwiLO85J3osI+E+LFd2Lzs2L2wiL20jM
OYsIOItISos7CIs7zkneiwgOXvkNdRX3mIv3RvcNwvdOCPukvgVrNTxdIosI+yuLJemE90sI+ZGL
BYvfBYv4Evt99037uIsI+9uL+2b7fov77QiL+/X3Zvty9+qLCPuR+UcVl/ce4e73I4sI9x+L2jCa
+yYI++z44xX3Z4sF+x/3ywX7qosFDl75DXUV95iL90b3DcL3Tgj7pL4FazU8XSKLCPsriyXphPdL
CPmRiwWL3wWL+BL7ffdN+7iLCPvbi/tm+36L++0Ii/v192b7cvfqiwj7kflHFZf3HuHu9yOLCPcf
i9owmvsmCPvx+OMV92aLBfdj98sF+6uLBQ5e+Q11FfeYi/dG9w3C904I+6S+BWs1PF0iiwj7K4sl
6YT3Swj5kYsFi98Fi/gS+333Tfu4iwj724v7Zvt+i/vtCIv79fdm+3L36osI+zccBQoV9yP3PgX3
Ivs+BfeaiwWLkgX7tfe8Bft6iwX7tPu8BYuEBfc+/OsVl/ce4e73I4sI9x+L2jCa+yYIDl75DXUV
95iL90b3DcL3Tgj7pL4FazU8XSKLCPsriyXphPdLCPmRiwWL3wWL+BL7ffdN+7iLCPvbi/tm+36L
++0Ii/v192b7cvfqiwj3ohwF/xX814sFi/tSBfjXiwX8n/0iFZf3HuHu9yOLCPcfi9owmvsmCA5e
+Q11FfeYi/dG9w3C904I+6S+BWs1PF0iiwj7K4sl6YT3Swj5kYsFi98Fi/gS+333Tfu4iwj724v7
Zvt+i/vtCIv79fdm+3L36osIdxwE/hX3WIv3Kfcdi/dCCPtEiwWLN0NMKosIKotCyovfCPtDiwWL
+0L3Kvsd91eLCPt9/N8Vl/ce4e73I4sI9x+L2jCa+yYIDl75DXUV95iL90b3DcL3Tgj7pL4FazU8
XSKLCPsriyXphPdLCPmRiwWL3wWL+BL7ffdN+7iLCPvbi/tm+36L++0Ii/v192b7cvfqiwj7kflH
FZf3HuHu9yOLCPcfi9owmvsmCPuF+OcV5ovVz4vhCIvgQdAwiwgxi0FGizYIizXVR+WLCA5e+Q11
Fa2Lq42qjwhYSGtMi0IIi/sa9j33MIsI3YvborynCEv3MAVzfXOCbosIWot0p4u5CIvz9zH3Icj3
aQj7pL4FazU8XSKLCPsriyXphPdLCPmRiwWL3wWL+BL7ffdN+7iLCPvbi/tm+36L++0Ii/v192b7
cvfqiwj7kflHFZf3HuHu9yOLCPcfi9owmvsmCA5e+Q11FfeYi/dG9w3C904I+6S+BWs1PF0iiwj7
K4sl6YT3Swj5kYsFi98Fi/gS+333Tfu4iwj724v7Zvt+i/vtCIv79fdm+3L36osI+zccBjkV+5iL
BYuEBfe0+7wF93qLBfe197wFi5IF+5qLBfsi+z4F+339cBWX9x7h7vcjiwj3H4vaMJr7JggO/Fb5
gvryFft+iwWL1wWL2a255osIsouvg6SECMH3dgVmljefLYsI+2OL+zD7Cov7ggiLNQX7WYsFi/t5
BfdZiwWL/g0F97+LBYv6DQX3fosFDvzD9xSLFfe/iwWLHASqBYvZrLnniwiyi6+Do4QIwvd2BWWW
OJ8siwj7Y4v7L/sKi/uCCA6o+QX8ThX3z4v3dvcoi/fDCIv66QX7u4sFi/tQBX6LBWLkL/cF+1CL
CPuMi/tk+1WL/A4Ii/wG91/7Q/eQiwj3SYvj57TlCKKLBYv7YgWL+ycuRvstiwj7JotGzG/KCPuW
QwW8+zT3QvsG96yLCJD5QhX7MIs29xCL91cIi/dU3vcd9zKLCPcui+H7F4v7WgiL+1w0+wv7LYsI
Dqj5BfxOFffPi/d29yiL98MIi/rpBfu7iwWL+1AFfosFYuQv9wX7UIsI+4yL+2T7VYv8DgiL/Ab3
X/tD95CLCPdJi+PntOUIoosFi/tiBYv7Jy5G+y2LCPsmi0bMb8oI+5ZDBbz7NPdC+wb3rIsIkPlC
Ffswizb3EIv3VwiL91Te9x33MosI9y6L4fsXi/taCIv7XDT7C/stiwj7I/qUFfcj9z4F9yL7PgX3
mYsFi5IF+7T3vAX7eosF+7X7vAWLhAUOqPkF/E4V98+L93b3KIv3wwiL+ukF+7uLBYv7UAV+iwVi
5C/3BftQiwj7jIv7ZPtVi/wOCIv8Bvdf+0P3kIsI90mL4+e05QiiiwWL+2IFi/snLkb7LYsI+yaL
Rsxvygj7lkMFvPs090L7BvesiwiQ+UIV+zCLNvcQi/dXCIv3VN73Hfcyiwj3Lovh+xeL+1oIi/tc
NPsL+y2LCIv6iBX3WIv3Kfcdi/dCCPtEiwWLN0JMK4sIKotCyovfCPtDiwWL+0L3Kfsd91iLCA6o
+QX8ThX3z4v3dvcoi/fDCIv66QX7u4sFi/tQBX6LBWLkL/cF+1CLCPuMi/tk+1WL/A4Ii/wG91/7
Q/eQiwj3SYvj57TlCKKLBYv7YgWL+ycuRvstiwj7JotGzG/KCPuWQwW8+zT3QvsG96yLCJD5QhX7
MIs29xCL91cIi/dU3vcd9zKLCPcui+H7F4v7WgiL+1w0+wv7LYsIi/qQFeWL1s+L4QiL4EDQMYsI
MYtARos2CIs11kfliwgOqPkF/E4V98+L93b3KIv3wwiL+ukF+7uLBYv7UAV+iwVi5C/3BftQiwj7
jIv7ZPtVi/wOCIv8Bvdf+0P3kIsI90mL4+e05QiiiwWL+2IFi/snLkb7LYsI+yaLRsxvygj7lkMF
vPs090L7BvesiwiQ+UIV+zCLNvcQi/dXCIv3VN73Hfcyiwj3Lovh+xeL+1oIi/tcNPsL+y2LCCD6
bxX3ZosFi/cSBYv3ArXmssYI+yrRBTxRTfsBi/srCA6V+ED5GxWL9yjk4fcUiwj3EovXOIv7HwiL
/ScF98GLBYv5WwWL95r7Lfcz+3yLCPs6i/sCOUr7JgiL+N4F+7qLBYsc+i4F98CLBQ6V+ED5GxWL
9yjk4fcUiwj3EovXOIv7HwiL/ScF98GLBYv5WwWL95r7Lfcz+3yLCPs6i/sCOUr7JgiL98oF97WL
BYv3SAX7tYsFi+sF+7qLBYsrBfsdiwWL+0gF9x2LBYsc+0IF98CLBQ6V+ED5GxWL9yjk4fcUiwj3
EovXOIv7HwiL/ScF98GLBYv5WwWL95r7Lfcz+3yLCPs6i/sCOUr7JgiL+N4F+7qLBYsc+i4F98CL
Bfu+HAZoFfcj9z4F9yL7PgX3mosFi5IF+7X3vAX7eosF+7T7vAWLhAUO/Vr3FIsV98CLBYv68gX7
wIsF9yr3JhXli9bPi+EIi+BA0DGLCDCLQUaLNgiLNdVH5osIDv1a9xSLFffAiwWL+vIF+8CLBQ79
WvcUixX3wIsFi/ryBfvAiwVD9y4V3ovOzYvbCIvbSMw4iwg5i0hKizsIizvOSd2LCPhPixXei87N
i9sIi9tIzDiLCDmLSEqLOwiLO85J3YsIDv1a9xSLFffAiwWL+vIF+8CLBfe29zgV9wqL4euO9z0I
+zaLBYdLeGpeiwhHi0/y+xWLCPsPizorh/s9CPc5iwWNxaGytIsIy4vNJPcUiwgO/Vr3FIsV98CL
BYv68gX7wIsFuvciFfdmiwX7H/fLBfuqiwUO/Vr3FIsV98CLBYv68gX7wIsFtPciFfdmiwX3Y/fL
BfuqiwUO/Vr3FIsV98CLBYv68gX7wIsFkvcqFfcj9z4F9yL7PgX3mYsFi5IF+7X3vAX7eosF+7T7
vAWLhAUO/Vr3FIsV98CLBYv68gX7wIsF+Ev4HxX814sFi/tSBfjXiwUO/Vr3FIsV98CLBYv68gX7
wIsF9yr3HhX3WIv3Kfcdi/dCCPtFiwWLN0NMK4sIKotCyovfCPtDiwWL+0L3Kfsd91iLCA79Wvef
/EMV3YvborynCEv3MAV0fnGBbosIW4tzp4u5CIvRxcL1uwiL+vIF+8CLBYv+5wU+T1s5izMIi/sa
9wA99zCLCJYcBp8V5YvWz4vhCIvgQNAxiwgwi0FGizYIizXVR+aLCA77Lvk/+vIVixz7bQWLNWZg
J4sIY4sFi/uABceLBfeXi/cz84r3lQiLHASXBf3r/vIV98CLBYv68gX7wIsF9yr3JhXli9bPi+EI
i+BA0DGLCDCLQUaLNgiLNdVH5osI+L+LFeaL1c+L4QiL4EHQMIsIMYtBRos2CIs11UfliwgO/Vr3
E/ryFYsc+20FizVmYCeLCGOLBYv7gAXIiwX3l4v3MvOL95UIixwElwX7KvcmFeWL1s+L4QiL4EDQ
MYsIMYtARos2CIs11kfliwgO/Vr3E/ryFYsc+20FizVmYCeLCGOLBYv7gAXIiwX3l4v3MvOL95UI
ixwElwX7ufcqFfcj9z4F9yL7PgX3mYsFi5IF+7X3vAX7eYsF+7X7vAWLhAUOPvcUixX3wIsFi/f7
BeHsBffM/FwF9/WLBfxL+Q0F+Db4eQX774sF/AL8QgV6iwWL+bYF+8CLBQ4+9xSLFffAiwWL9/sF
4ewF98z8XAX39YsF/Ev5DQX4Nvh5BfvviwX8AvxCBXqLBYv5tgX7wIsF948c+FAV92aLBfcy9/wF
+6uLBQ79WvhAHAXSFfvAiwWLHPouBffAiwUO/Vr4QBwF0hX7wIsFi/z+BfsmNgWL+3kF9ybfBYv9
FgX3wIsFi/nDBfck3wWL93kF+yQ4BQ777fhAHAXSFfvAiwWLHPouBffAiwX3wfjRFe2L1taL7AiL
7EDWKYsIKYtAQIsqCIsq1kDtiwgO/Vr4QBwF0hX7wIsFixz6LgX3wIsF+5ccBmAV92aLBfdj98sF
+6qLBQ79WvhAHAXSFfvAiwWLHPouBffAiwX8D/xyFfdniwX3Mff8BfuriwUO/Fz4QBwF0hX7wIsF
ixz6LgX3wIsF9xQcBJ4V90WLBcD4EwX7eosFDvjw9xSLFffAiwWL+TgFi/ca3NX1iwjxi9NFi/sB
CIv9VQX3tosFi/lEBYv3CdHa9waLCPCL106L+xIIi/1NBffBiwWL+YYFi/eH+yz3Hvthiwj7Lov7
IjxM+0AIV/c+Ltz7I4sI+xqL+xFET/s3CH/3bQX7qosFDpX4QPkbFYv3KOTh9xSLCPcSi9c4i/sf
CIv9JwX3wIsFi/lbBYv3mvss9zP7fIsI+0CL+wUyTPswCIf3ewX7r4sFi/7yBffAiwUOlfhA+RsV
i/co5OH3FIsI9xKL1ziL+x8Ii/0nBffAiwWL+VsFi/ea+yz3M/t8iwj7QIv7BTJM+zAIh/d7Bfuv
iwWL/vIF98CLBffxHAUCFfcLi+Drj/c9CPs3iwWHS3lqXYsIR4tP8vsUiwj7EIs6K4f7PQj3OYsF
jsWgsrSLCMuLzST3FIsIDpX5Cvw1FbSAwYTHiwj3g4v3EPcAi/dlCIv3CgWKiwWL+VsFi/ea+yz3
M/t8iwj7QIv7BTJM+zAIh/d7BfuviwWL/vIF98CLBYv5GwWL9yjk4fcUiwj3EovXOIv7HwiL/YwF
i0ptci2LCHCLaY5rjwgOlfhA+RsVi/co5OH3FIsI9xKL1ziL+x8Ii/0nBffAiwWL+VsFi/ea+yz3
M/t8iwj7QIv7BTJM+zAIh/d7BfuviwWL/vIF98CLBe8cBOwV92aLBfdj98sF+6qLBQ6V+ED5GxWL
9yjk4fcUiwj3EovXOIv7HwiL/ScF98CLBYv5WwWL95r7LPcz+3yLCPtAi/sFMkz7MAiH93sF+6+L
BYv+8gX3wIsFePxyFfdniwX3Mvf8BfuriwUOlfhA+RsVi/co5OH3FIsI9xKL1ziL+x8Ii/0nBffA
iwWL+VsFi/ea+yz3M/t8iwj7QIv7BTJM+zAIh/d7BfuviwWL/vIF98CLBc0cBiMV+5mLBYuEBfe1
+7wF93qLBfe097wFi5IF+5mLBfsi+z4FDoL5CHUV9+SL92f3fIv37AiL9+77Z/d8++SLCPvli/tm
+3yL++4Ii/vs92b7fPfliwiL94AV+zSLOvcmi/dXCIv3Wtz3I/c0iwj3NIvd+ySL+1kIi/tXOfsm
+zSLCA6C+Qh1Fffki/dn93yL9+wIi/fu+2f3fPvkiwj75Yv7Zvt8i/vuCIv77Pdm+3z35YsIi/eA
Ffs0izr3Jov3VwiL91rc9yP3NIsI9zSL3fski/tZCIv7Vzn7Jvs0iwj7cvq2Fd6Lzs2L2wiL20jM
OIsIOYtHSos7CIs7z0ndiwj4T4sV3ovOzYvbCIvbSMw4iwg5i0hKizsIizvOSd2LCA6C+Qh1Fffk
i/dn93yL9+wIi/fu+2f3fPvkiwj75Yv7Zvt8i/vuCIv77Pdm+3z35YsIi/eAFfs0izr3Jov3VwiL
91rc9yP3NIsI9zSL3fski/tZCIv7Vzn7Jvs0iwj3IPrAFfcKi+Hrjvc9CPs2iwWHS3hqXosIR4tP
8vsViwj7D4s6K4f7PQj3OYsFjcWhsrSLCMuLzST3FIsIDoL5CHUV9+SL92f3fIv37AiL9y9h9xg+
7Qj3CvcZBSLnBfsF+xQFM8n7Aq37FosI++WL+2b7fIv77giL+yu0+xbVKQj7BvsVBfQvBfcB9w8F
40z3BGf3GIsIi/eAFUuLV6Nlswj4DfhABZdekliLVAiL+1c5+yb7NIsI+3T3WRWAtoW8i78Ii/da
3Pcj9zSLCMmLvnWxZQgOgvkIdRX35Iv3Z/d8i/fsCIv37vtn93z75IsI++WL+2b7fIv77giL++z3
Zvt89+WLCIv3gBX7NIs69yaL91cIi/da3Pcj9zSLCPc0i937JIv7WQiL+1c5+yb7NIsIJPqqFfdm
iwX7H/fLBfuqiwUOgvkIdRX35Iv3Z/d8i/fsCIv37vtn93z75IsI++WL+2b7fIv77giL++z3Zvt8
9+WLCIv3gBX7NIs69yaL91cIi/da3Pcj9zSLCPc0i937JIv7WQiL+1c5+yb7NIsI+wH6qhX3ZosF
92P3ywX7qosFDoL5CHUV9+SL92f3fIv37AiL9+77Z/d8++SLCPvli/tm+3yL++4Ii/vs92b7fPfl
iwiL94AV+zSLOvcmi/dXCIv3Wtz3I/c0iwj3NIvd+ySL+1kIi/tXOfsm+zSLCPsj+rIV9yP3PgX3
Ivs+BfeZiwWLkgX7tfe8Bft6iwX7tPu8BYuEBQ6C+Qh1Fffki/dn93yL9+wIi/fu+2f3fPvkiwj7
5Yv7Zvt8i/vuCIv77Pdm+3z35YsIi/eAFfs0izr3Jov3VwiL91rc9yP3NIsI9zSL3fski/tZCIv7
Vzn7Jvs0iwj3tRwFExX814sFi/tSBfjXiwUOgvkIdRX35Iv3Z/d8i/fsCIv37vtn93z75IsI++WL
+2b7fIv77giL++z3Zvt89+WLCIv3gBX7NIs69yaL91cIi/da3Pcj9zSLCPc0i937JIv7WQiL+1c5
+yb7NIsIi/qmFfdYi/cp9x2L90II+0WLBYs3Q0wriwgqi0LKi98I+0OLBYv7Qvcp+x33WIsIDoL5
CHUV9+SL92f3fIv37AiL9+77Z/d8++SLCPvli/tm+3yL++4Ii/vs92b7fPfliwiL94AV+zSLOvcm
i/dXCIv3Wtz3I/c0iwj3NIvd+ySL+1kIi/tXOfsm+zSLCPes+qoV94X3ywX7s4sF+z37ywX7G4sV
9zj3ywX7oIsFIPvLBQ75ivkIdRX3PYv3HMXq8AjqJfcgUvdCiwj3l4v3RvcNwvdOCPujvgVrNTxd
IosI+yyLJemE90sI+ZGLBYvfBYv4Evt99037t4sI+ziL+xtQLiUILPH7Hsb7PYsI++WL+2b7fIv7
7giL++z3Zvt89+WLCIv3gBX7NIs69yaL91cIi/da3Pcj9zSLCPc0i937JIv7WQiL+1c5+yb7NIsI
+L/4WxWY9x7g7vcjiwj3IIvaMJn7JggOpfcU/DYV98CLBYv46QWUiwW1Mef7APdLiwj3lov3Wfdg
i/gICIv4Evth91X7jIsI+1KLM/sFYjIIfYsFi/dQBfu7iwX4qv4UFfstizP3Gov3XgiL91/i9xf3
LosI9zGL3vsei/tYCIv7WTf7H/swiwgOpRwEi/w2FYscBgAF+7uLBYv7UAV8iwVj5DP3BftSiwj7
jIv7YvtVi/wSCIv8CPda+2D3losI90qL6PcAtOUIlYsFi/zpBft++RQV+zCLN/cfi/dZCIv3WN33
Hvcyiwj3Lovh+xeL+18Ii/teNPsa+y2LCA78Q/cUixX3wIsFi/kQBYv3H/Dq9x6LCLeLxoSmgwiL
96AFcJFkj2yLCPsSiyRDYvseCH+LBYv3VwX7tosFDvxD9xSLFffAiwWL+RAFi/cf8Or3HosIt4vG
hKaDCIv3oAVwkWSPbIsI+xKLJENi+x4If4sFi/dXBfu2iwX3cPciFfdmiwX3Y/fLBfuqiwUO/EP3
FIsV98CLBYv5EAWL9x/w6vceiwi3i8aEpoMIi/egBXCRZI9siwj7EoskQ2L7Hgh/iwWL91cF+7aL
BT4c+cQV92eLBfcy9/wF+6uLBQ78Q/cUixX3wIsFi/kQBYv3H/Dq9x6LCLeLxoSmgwiL96AFcJFk
j2yLCPsSiyRDYvseCH+LBYv3VwX7tosF9074WRX7mYsFi4QF97X7vAX3eYsF97X3vAWLkgX7mYsF
+yL7PgUO+wr40HUV97mL92P3J4v3cAiL9zMj7vtstwj7XbMFIaFlsovDCIvO17ntiwj3AYvKVaM/
CPeeugVh90r7M/cI+52LCPuvi/tP+xiL+2sIi/s79SH3bF8I91VjBe13uWeLUAiLSERb+waLCPsP
i0O+bvQI+6tbBbL7ZPdN+wz3oosIDvsK+NB1Ffe5i/dj9yeL93AIi/czI+77bLcI+12zBSGhZbKL
wwiLzte57YsI9wGLylWjPwj3nroFYfdK+zP3CPudiwj7r4v7T/sYi/trCIv7O/Uh92xfCPdVYwXt
d7lni1AIi0hEW/sGiwj7D4tDvm70CPurWwWy+2T3TfsM96KLCCMcBQIV92aLBfdj98sF+6qLBQ77
CvjQdRX3uYv3Y/cni/dwCIv3MyPu+2y3CPtdswUhoWWyi8MIi87Xue2LCPcBi8pVoz8I9566BWH3
Svsz9wj7nYsI+6+L+0/7GIv7awiL+zv1IfdsXwj3VWMF7Xe5Z4tQCItIRFv7BosI+w+LQ75u9Aj7
q1sFsvtk9037DPeiiwj7HhwFChX3I/c+Bfci+z4F95mLBYuSBfu197wF+3mLBfu1+7wFi4QFDvsK
+Fn8NhX3IIsF9zuL072L9w8Ii/VExPsShQiP0AX3laD3RPcgi/dfCIv3MyPu+2y3CPtdswUhoWWy
i8MIi87Xue2LCPcBi8pVoz8I9566BWH3Svsz9wj7nYsI+6+L+0/7GIv7awiL+zv1IfdsXwj3VWMF
7Xe5Z4tQCItIRFv7BosI+w+LQ75u9Aj7q1sFr/tV9zb7CfeCewhy+zEF5osFy4uke4tfCItfcnlL
iwj7E4sFDvsK+NB1Ffe5i/dj9yeL93AIi/czI+77bLcI+12zBSGhZbKLwwiLzte57YsI9wGLylWj
Pwj3nroFYfdK+zP3CPudiwj7r4v7T/sYi/trCIv7O/Uh92xfCPdVYwXtd7lni1AIi0hEW/sGiwj7
D4tDvm70CPurWwWy+2T3TfsM96KLCPseHAY5FfuZiwWLhAX3tfu8Bfd5iwX3tfe8BYuSBfuZiwX7
Ivs+BQ7c9xuLFffAiwWL+rIFi/cP4tv3FosI9xaL2DmL+wMIiyNFMyCLCDyLBYv7gAX3CYsF9ymL
6TyL+wsIi/sHNj77GYsI+yiLBYv7igX3V4sF962L91b3K4v3lwiL92T7Dvcq+1eZCIubBfcbst33
Cov3LQiL95v7gvcf+7OLCPvGi/td+zCL+5UIDvyX+T/68hX7ZYsFi/eeBfvAiwWL+54F+y6LBYv7
eQX3LosFi/zgBYv7YfcO+wT3dIsIx4vOks6fCGD3dQV1hVmEdIsIQoturIvSCIv4xgX3ZYsFDvyX
+T/5ahX7ZYsFi/c3BfdliwWL93kF+2WLBYv3ngX7wIsFi/ueBfsuiwWL+3kF9y6LBYv7NwX7LosF
i/tSBfcuiwWL+38Fi/th9w77BPd0iwjHi86Szp8IYPd1BXWFWYR0iwhCi26si9IIi/dlBfdliwUO
/Jf3QhwFaBWL+54F+y6LBYv7eQX3LosFi/zgBYv7Odoi9yhpCG/7QgXmiwXLi6R7i18Ii19yeUuL
CPsTiwWL+wsF9yCLBfc7i9O9i/cPCIv1RMT7EoUIkNMFxozNksyeCGD3dQV1hVmEdIsIQoturIvS
CIv4xgX3ZYsFi/d5BftliwWL954FDvv990IcBWgVi/ueBfsuiwWL+3kF9y6LBYv84AWL+2H3DvsE
93SLCMeLzpLOnwhg93UFdYVZhHSLCEKLbqyL0giL+MYF92WLBYv3eQX7ZYsFi/eeBfcP+xYV90WL
BcD4EwX7eosFDpX4lX0V9z6L9wbjyvcyCI/7fAX3sIsFi/ryBfvBiwWL/RsFi/soMTX7E4sI+xKL
P96L9x8Ii/knBfvAiwWL/VsFi/ua9y37M/d8iwgOlfiVfRX3Pov3BuPK9zIIj/t8BfewiwWL+vIF
+8GLBYv9GwWL+ygxNfsTiwj7Eos/3ov3HwiL+ScF+8CLBYv9WwWL+5r3Lfsz93yLCCscBQYV3YvO
zYvbCIvbSMw5iwg4i0hKizsIizvOSd6LCPhPixXdi87Ni9sIi9tIzDmLCDiLSEqLOwiLO85J3osI
DpX4lX0V9z6L9wbjyvcyCI/7fAX3sIsFi/ryBfvBiwWL/RsFi/soMTX7E4sI+xKLP96L9x8Ii/kn
BfvAiwWL/VsFi/ua9y37M/d8iwj3nRwFEBX3C4vg64/3PQj7N4sFh0t5al2LCEeLUPL7FYsI+xCL
OiuH+z0I9zmLBY7FoLK1iwjKi84k9xOLCA6g9xT8NhX3v4sFi/jKBcEj5mnWiwjbi+yyvvcSCKz7
BuZO9yuLCPcSiwWL938FX4sFT4tzpIvDCIv5tgX7v4sFi/0pBYv7LjQ/+w+LCPsOizHXi/cuCIv5
KQX7v4sFDpX4lX0V9z6L9wbjyvcyCI/7fAX3sIsFi/ryBfvBiwWL/RsFi/soMTX7E4sI+xKLP96L
9x8Ii/knBfvAiwWL/VsFi/ua9y37M/d8iwihHAT6FfdniwX7H/fLBfuqiwUOlfiVfRX3Pov3BuPK
9zIIj/t8BfewiwWL+vIF+8GLBYv9GwWL+ygxNfsTiwj7Eos/3ov3HwiL+ScF+8CLBYv9WwWL+5r3
Lfsz93yLCJscBPoV92aLBfdj98sF+6qLBQ6V+JV9Ffc+i/cG48r3MgiP+3wF97CLBYv68gX7wYsF
i/0bBYv7KDE1+xOLCPsSiz/ei/cfCIv5JwX7wIsFi/1bBYv7mvct+zP3fIsIeRwFAhX3I/c+Bfci
+z4F95qLBYuSBfu197wF+3qLBfu1+7wFi4QFDpX4lX0V9z6L9wbjyvcyCI/7fAX3sIsFi/ryBfvB
iwWL/RsFi/soMTX7E4sI+xKLP96L9x8Ii/knBfvAiwWL/VsFi/ua9y37M/d8iwj4MhwF9xX81osF
i/tSBfjWiwUOlfiVfRX3Pov3BuPK9zIIj/t8BfewiwWL+vIF+8GLBYv9GwWL+ygxNfsTiwj7Eos/
3ov3HwiL+ScF+8CLBYv9WwWL+5r3Lfsz93yLCPcRHAT2FfdYi/cp9x2L90II+0SLBYs3Qkwriwgq
i0LKi98I+0OLBYv7Qvcp+x33WIsIDpX4lX0V9z6L9wbjyvcyCI/7fAX3sIsFi/ryBfvBiwWL/RsF
i/soMTX7E4sI+xKLP96L9x8Ii/knBfvAiwWL/VsFi/ua9y37M/d8iwj3ERwEuBX3K4v3EPcHi/cj
CIv3IvsQ9wf7K4sI+yyL+w/7B4v7IgiL+yP3D/sH9yyLCIv3HhVJi1XAi84Ii83AwM6LCM6LwFaL
SQiLSFZWSIsIDpX4lX0V9z6L9wbjyvcyCI/7fAX3sIsFi/ryBfvBiwWL/RsFi/soMTX7E4sI+xKL
P96L9x8Ii/knBfvAiwWL/VsFi/ua9y37M/d8iwj4KhwE+hX3hffLBfuziwX7PfvLBfscixX3OffL
BfugiwUg+8sFDpX4lX0V9z6L9wbjyvcyCI/7ZgWKiwU1TlU1iy0Ii/sa9wA99zCLCN2L26K8pwhK
9zAFdX5xgW6LCFuLc6eLuQiL0cXC9bsIi/ryBfvBiwWL/RsFi/soMTX7E4sI+xKLP96L9x8Ii/kn
BfvAiwWL/VsFi/ua9y37M/d8iwgOZvhPixX36YsF+DH68gX7z4sF+0782AVsJnMndCMIc/Ny8Gzv
CPtQ+NgF+9OLBQ74cPf9ixX3xYsF9xD4QwWm6aX3FKX3Cgil+wml+xSnLAj3EPxDBffFiwX34Pry
BfvTiwUq/DEFbvsTbPshbvs5CGv3Omf3IW/3Eggn+DEF+6iLBSX8MQVt+xNn+yJs+zcIbfc6afch
cPcRCCr4MQX7z4sFDvhw9/2LFffFiwX3EPhDBabppfcUpfcKCKX7CaX7FKcsCPcQ/EMF98WLBffg
+vIF+9OLBSr8MQVu+xNs+yFu+zkIa/c6Z/chb/cSCCf4MQX7qIsFJfwxBW37E2f7Imz7Nwht9zpp
9yFw9xEIKvgxBfvPiwX5S/cqFfcj9z4F9yL7PgX3mosFi5IF+7X3vAX7eosF+7T7vAWLhAUOPrWL
FffSiwX3EPdnBbTTrNOr0QisRa5DtUMI9xD7ZwX31osF+/34zgX37fi4BfvSiwUi+0QFYUFoQmpE
CGrSadRi1Qgm90QF+9iLBffm/LQFDmv3DPwgFbZ61X7aiwj3dIv3CvcFz/dJCPhvHATiBfvPiwX7
WPzYBWsrcSt0Jwh27nfrbewI+1D42AX704sF+Dj+9QWDTwV++wQ4ZvsNrAhmlAUOa/cM/CAVtnrV
ftqLCPd0i/cK9wXP90kI+G8cBOIF+8+LBftY/NgFaytxK3QnCHbud+tt7Aj7UPjYBfvTiwX4OP71
BYNPBX77BDhm+w2sCGaUBfkfHAWiFd6Lzs2L2wiL20jMOIsIOYtISos7CIs7zkndiwj8T4sV3ovO
zYvbCIvbSMw4iwg5i0hKizsIizvOSd2LCA5r9wz8IBW2etV+2osI93SL9wr3Bc/3SQj4bxwE4gX7
z4sF+1j82AVrK3ErdCcIdu53623sCPtQ+NgF+9OLBfg4/vUFg08FfvsEOGb7DawIZpQF99UcBZYV
92aLBfdj98sF+6qLBQ5r9wz8IBW2etV+2osI93SL9wr3Bc/3SQj4bxwE4gX7z4sF+1j82AVrK3Er
dCcIdu53623sCPtQ+NgF+9OLBfg4/vUFg08FfvsEOGb7DawIZpQF97McBZ4V9yP3PgX3Ivs+BfeZ
iwWLkgX7tfe8Bft5iwX7tfu8BYuEBQ4v9wyLFfo5iwWL94YF/K+LBYuTBfic+TEFi/dbBf4ViwWL
+4YF+KqLBYuDBfy7/UIFDi/3DIsV+jmLBYv3hgX8r4sFi5MF+Jz5MQWL91sF/hWLBYv7hgX4qosF
i4MF/Lv9QgX39vrKFfdmiwX3Y/fLBfuqiwUOL/cMixX6OYsFi/eGBfyviwWLkwX4nPkxBYv3WwX+
FYsFi/uGBfiqiwWLgwX8u/1CBfhj+s4V5YvVz4vhCIvgQdAxiwgwi0FGizYIizXVR+aLCA4v9wyL
Ffo5iwWL94YF/K+LBYuTBfic+TEFi/dbBf4ViwWL+4YF+KqLBYuDBfy7/UIF99QcBW0V+5mLBYuE
Bfe0+7wF93qLBfe197wFi5IF+5mLBfsi+z4FDvT3FhwF0hWLHPouBffIiwWL98gF93KLBff4i/dX
91SL95kIi/eX+1f3Vfv4jAj7cowFi/enBYv+RhWL+EQF93KLBfdJi9ooi/sMCIv7Cjwt+0mKCA5l
+k4cBXwVdPceBfub+xoF+wjW+xTD+xWsCGn7NgXSbc9nymMI+2MiBaH7HwX3x/cwBfcHLOb7Ar77
BQh7iwVS0ivO+x+LCPugi/tN+3eL+70Ii/vS92b7bffSigj33oz3Y/d7i/f/CIv3z/so95P7Z/dG
CPs//usV+ziLOPcei/dLCIv3Sd33Gvc5iwj3QIvZ+yeL+0EIi/tQMPsU+zOLCA7X+QD7XRX3DIsF
i/dJBffanfdS9z6L95QIi/eO+1b3FPuPxQhEnAWL+AkF9wp71EqVIwj3u4sFhveL+1T3Rfu/ngiL
90sF+wyLBYv7SwX7tnT7YftBi/uPCIv7bfcr+xP3kE4I53QFi/weBfsamyzVgvcZCPu9iwWT+773
YPs699d5CPcM95gVi/f+BfcZZtdciy8Iiyk6RPsUegj7DPkwFSWqO7uL6QiL4MzN9wmcCA5P+MmL
FfcLiwWL9z4F94Ke9zr3ILL3bwj7q74FdyZSRjR4CIv5MgXgeMNJoCoI96u/BWT3afs69x77gJ4I
i/c+BfsLiwWL+z8F+8Bw+0z7dIv72AiL+9b3TPt098BwCIv3hhX7Ca1O9xSL9z4Ii/dAyPcT9wms
CA4q9+wcBdIV+86LBffg/WcF+4+LBYv7RQX304sFi/sDBfvTiwWL+0UF99OLBYv7wgX3wYsFi/fC
Bfe9iwWL90UF+72LBYv3AwX3vYsFi/dFBftziwX34/lnBfvQiwX7g/zaBQ626YsV+beLBfdpi/cD
9wCL910Ii8MF+6uLBYtTBYtlenpliwj8eIsF2q7Jx4f1CIX3VQX4FYsFi/dWBfwciwWF90UFhvcp
zuX3KIsI9waLzEif+w8I9623BWP3ivtT9y77kosI+72L+2r7VZ37zwiT+zYF+yeLBYv7VgX3MIsF
l/uCBZAkTVb7A4sIDvcd+uH6YxX8nYsFvPdI9wTd9yuLCPcWi+lMx2AI9wb3hwX7AuP7Grv7LosI
+82L+4H7V0L76Aj7LIsFUPsxBfdSiwWJc4pyi3EIi3OMc4x0CPsWiwVQ+zYF92eLBdT75veB+1T3
zYsI9yqL9x639OQI+wf3hQVUYi1O+xWLCPsri/sE21r3Rgj3xosF2Pc2BfwtiwWKooqii6QIi6WM
pI2jCPhviwUO9wj5RncV+A6L92/3rYv4dwiL+Hb7cfew/AyLCPwLi/tx+7CL/HYIi/x393D7rfgM
iwiL95EV+0yLJvdMi/fbCIv32/H3T/dLiwj3TIvx+06L+9wIi/vbJftM+0yLCA78EvmBHAXSFfvb
iwX73ft7BYv7qwX36feFBZWLBYsc+zsF98WLBQ6k9xCLFfqyiwWL948F/QqLBYuWBfd193IF98X3
rdv3Hov3OwiL95b7ZvdK+8+LCPvJi/tq+0+L+7YI97iLBYv3JeXj9x+LCPcZi+05i/sZCIv7DEA3
+xv7GAj8pPyDBQ7E+Sd3Fffgi/eB90uL95IIi/dN+wj3GfttqAiLlgX3Oav3BvcKi/c7CIv3fftg
9037xosI+8OL+3n7Rof7kwj3uosFjvcI9tT3FosI9xWL4j2L+wcIi/sLJjr7JYsI+x6LBYv7dwX3
HosF90GL9DWL+w8Ii/sNJDj7J4sI+yGL+wDUhvcECPvHiwWP+5f3fPtH99iLCA73DPD3nRX5XYsF
i/udBfe5iwWL950F906LBYv3igX7TosFi/pnBfwTiwX9A/5sBfljkBX8L4sFi5cF+CP5CwWXiwUO
t/ksdxX324v3dPdri/fACIv3svta92D7oYsI+xWL+wRXVkMIg4sFsvgNBfkciwWL95AF/hmLBUP9
ogX3plsFucbksuSLCPcti/cA+wOL+zMIi/syIfsA+ymLCPsUiyPahfcJCPu9iwWR+5P3c/tL98aL
CA7M+UB3Fffdi/d0922L98EIi/es+1j3Xfubiwj7N4v7JD1I+xYIgYsFi/e68/dK91mLCPcKi95K
pCII98CLBW33iftf91D7uYsI/AKL+3/7v4v8iQiL/Lb3s/tM98OLCIn3hhX7KIv7AfcMi/cnCIv3
JvcF9w33JosI9yiL9wD7CIv7KgiL+yz7A/sI+yeLCA5B90WLFffRiwX5AhwE0gWL95QF/qWLBYv7
kAX5ZosFi4EFDs/5LncV9+GL94X3Rov3hgiL9077JPcu+0WpCIuUBfcvrPcD9xuL9zcIi/d5+3H3
P/u+iwj7v4v7b/s+i/t6CIv7N/cA+xv3M2oIi4IF+0pt+x/7Lov7TgiL+4b3gvtG9+KLCIv3dhX7
Losm5Yv3FAiL9xj26fcoiwj3J4v3ACyL+xcIi/sVJTL7LYsIi/kwFfsUiy/fi/cLCIv3DOXb9xaL
CPcWi+U6i/sLCIv7Cy43+xOLCA7M+RB1FfgCi/d/98GL+IoIi/i1+7T3TPvAjQj73437dPtwi/vB
CIv7rPdX+173nYsI9zeL9yPbz/cVCJWLBYv7uyH7TPtYiwj7Cos4z3P1CPvCiwWp+4v3X/tS97qL
CJb5iRX7KIv7APcHi/crCIv3KvcD9wn3J4sI9ymL9wH7DYv7JAiL+yf7BfsN+yeLCA73A/jXdRX3
FYv3JLL3AN8I5iYF99CLBftz95UF3PbA9y+L918I+4+LBYsqczNkQgj7j/e1BeTLBfcO5Nf3BYv3
HgiL91X7J/cy+4KLCPuHi/s0+ziL+2kIi/sbyvsB2yYI+zj7BPsCI4v7RQiL+3v3UftM98mLCPdv
98UVSmJCdUOLCPsUizXTi/cFCIvatcHdxwiXkwXD99MVUNVnyYvOCIvexMLkiwjki71Vi0YIi0db
VE1iCA780fdi+GwV96uLBaH6jgX714sF9zYc+hsV9IvU0IvvCIvwQtAiiwgji0JGiyYIiyfURvOL
CA780fdN/AMV99eLBXX6jgX7q4sF9x/3LBX0i9TQi/AIi+9C0CKLCCOLQkaLJwiLJtRG84sIDvsL
+Br4XhX3oIsFi6MFi/ckv8H3CNAI9x3d4faL9z4Ii/eQ+173Kvuziwj7mYv7bPsfh/u0CPe0iwWQ
9w7lyuyLCPCL3EiLJAiLKkZLMVEI+w8/RkmL+5MI9xv8iRXzi9TQi+8Ii/BC0COLCCKLQkaLJgiL
J9RG9IsIDvsL+Yj5KBX7oIsFi3MFi/skV1X7CEYI+x06NfsAi/s+CIv7kPde+yr3s4sI95mL92v3
H5D3tAj7tIsFhvsOMUwqiwgmizrOi/IIi+zQy+XFCPcO19HNi/eTCPsb+IkVIotCRosnCIsm1Eb0
iwjzi9TQi/AIi+9C0COLCA78gfc9+PMVi/vA5PvG9z37rAj3q4sF+zj4Ckj3jov3mgiL98Dh9//3
JffLCPuriwX7K/uGIPwmi/veCA78gc77qxX3qosF9zz3quX3xov3wgiL994g+Cf7K/eFCPuqiwX3
JPvL4fv/i/vACIv7l0v7jPs6/A8IDvyB90r7qxX4fIsFi/d4BftbiwWLHAV8BfdbiwWL93gF/HyL
BQ78gfH7qxX4fYsFixwHRAX8fYsFi/t4BfdbiwWLHPqEBftbiwUO+8X57/urFYv3dgX7QYtezov3
IwiL920Fi/cBY/cA+1e8CIuhBfdXu7P2i/cCCIv3bgWL9yS4zPdBiwiL93cF+7qL+15Ui/v0CIv7
QwWL+yJXS/snhQhziwWL+6QFo4sF9yeFv0qL+yIIi/tCBYv79fdeVfe6iwgO+8Xx+6sV97mL917B
i/f1CIv3QgWL9ynEy/c6jAiL96IFiYsF+ziMUsqL9ykIi/dDBYv39Ptewvu5iwiL+3cF90GLuEmL
+yMIi/tuBYv7AbMg91ZaCIt0BftWW2P7AIv7AQiL+20Fi/sjXkj7QYsIDvnE+rr8QBX3Yov3Vb7v
uwg892QFOGj7K2H7N4sI/HWL+5X3k4v4ZQiL+F33kfek+GyLCPhUi/d0+5iL/BoIi/uYYPsK+xKL
CE2Lb7OLywiL+TcF+2KLBYslBYCLBWTUKL/7FosI+5eL+0X7YIv7uwiL+773MPte96aLCPcxi/cA
z7DvCJOLBZ77CPcMWPcWiwj3vov3CPeZi/fhCIv4fvv3+AT81osI/QCL++j8GIv80wiL/Oz39/vs
+PmLCGP5LxX7NYtA9xCL9zwIi/cy4vcB9yyLCPcwi+A/i/tUCIv7Uzwn+zmLCA7L+UaLFfd3iwXI
+AkF92CLBbL3dgX7YYsFuve3BfdhiwWx93cF+2GLBcj4CQX7d4sFTvwJBfu9iwXI+AkF+3eLBU78
CQX7YIsFZft3BfdhiwVb+7cF+2CLBWT7dgX3YosFTvwJBfd3iwXI+AkF97yLBfuX93YVu/e3Bfe8
iwVb+7cFDve7+Z93Ffchi/cWu/PeCPca+xsF9yL3IgX7I/cfBczusfcNjPcXCIr3HmL3EETxCPcs
9yoF+yL3IgX7KPsqBSbX+xG3+xuLCPsai/sQYCZBCPsn9ycF+x77IgX3JvsnBUQlYfsSi/sfCIv7
GbH7Dc0nCPsd+xwF9x77IgX3GfcYBfI69xZc9yCLCIv3UBX7g4r7UPdXi/eKCIv3jfdQ91P3g4sI
93+L91P7U4v7jQiL+4r7U/tX+3+MCA78avmUHAYYFfuYiwX8dBz5CAX3mIsFDvyM+J4cB7IV+7CL
BYsc9m4F97CLBQ78z/dp+DIVi/1KBfegiwWL+UoFi/rIFfugiwWL/UcF96CLBQ78aviQ+3QV95iL
Bfx0HAb4BfuYiwUO+8f5xvlxFf06iwWL+4QF+TqLBQ77hfqU+XEV/pSLBYv7hAX6lIsFDsYcBOT5
pBUc+2KLBYv7gwUcBJ6LBQ75oxwIAPlxFRz4AIsFi/uEBRwIAIsFDvmjHAgA+XEVHPgAiwWL+4QF
HAgAiwUO+7r4efemFfdFi/cj9yOL90UIi/dF+yP3I/tFiwj7RYv7I/sji/tFCIv7Rfcj+yP3RYsI
Dv0J9zn5+hX3wIsF4/kABftgiwUO/Qn3Ofn6FfdgiwX3TPkABfvAiwUO/M/3ffn6Ffd4iwWp+QAF
+7WLBQ77G/d9+foV93iLBan5AAX7tYsF+Gb9ABX3eYsFqfkABfu1iwUO+zP5D/n6FffAiwXj+QAF
+2CLBf0i/QAV98CLBeP5AAX7YIsFDvtE+P/5+hX3YIsF90z5AAX7wIsF/LL9ABX3YIsF90z5AAX7
wIsFDvtx+NH8HxX3YIsF90z5AAX7wIsF/LH9ABX3YIsF90z5AAX7wIsFDv029wz8HxX3YIsF90z5
AQX7wIsFDv0J+Gv5+hUz+QAF+8CLBfdM/QAFDvzZ9wv8HxX3YIsF90z5AAX7wIsFDvzZ9+p4Fe2L
1taL7AiL7EDWKYsIKYtAQIsqCIsq1kDtiwgO+af6lngV7YvW1ovsCIvsQNYpiwgpi0BAiyoIiyrW
QO2LCP1AixXti9bWi+wIi+xA1imLCCmLQECLKgiLKtZA7YsIHAVYixXti9bWi+wIi+xA1imLCCmL
QECLKgiLKtZA7YsIDvzZ9+r5ZxXti9bWi+wIi+xA1imLCCmLQECLKgiLKtZA7YsIi/16Fe2L1taL
7AiL7EDWKYsIKYtAQIsqCIsq1kDtiwgO/Mf3C/wfFfdgiwX3TPkABfvAiwX3LfiGFe2L19aL7AiL
7D/WKYsIKos/QIsqCIsq10DsiwgO/Nn36virFe2L1tWL7AiL7UDVKYsIKYtAQYspCIsq1kHtiwgO
4vh+9yQV99OLBfwe+GwF+B74bAX704sF/CX8bAX5+vxsFffSiwX8HvhsBfge+GwF+9KLBfwl/GwF
DuL4s/ckFffTiwX4JfhsBfwl+GwF+9OLBfge/GwF/fL8bBX30osF+CX4bAX8JfhsBfvSiwX4Hvxs
BQ73Efc6+GsV+o/8WAWL97MF/Un3rgWLmAX5SfeuBYv3tQX+j/xaBQ73ERwEyPhrFYv3iwX+j/ha
BYv7tQX5SvuuBYt9Bf1K+60Fi/uzBQ73EfdZ93oV+nmLBYv3kAX+eYsFi/d3Ffp5iwWL948F/nmL
BQ73EfjM3RX3kosFi/gdBfgWiwWL94QF/BaLBYv4HQX7kosFi/wdBfwViwWL+4QF+BWLBQ73Efqh
0BX3TfdNBfvn9+gF9+f35wX7TfdQBfvo++kF++j36QX7TvtQBffn++cF++f76AX3TvtNBffo9+cF
DvcRHASy+WAV/omLBYv7hgX6iYsF/I/39RXpitjYi+sIi+k+2C2LCCuLPj6LLQiLK9k+6owIi/27
FemM2NeL7AiL6D7XLYsIK4s+P4suCIsq2D/riggO9xH3TfkpFfgTiwWL+5MF95KLBYv3kwX4EosF
i/d+BfwSiwWL95QF+5KLBYv7lAX8E4sFi/3aFfqPiwWL94UF/o+LBQ73Efcx+CkV932LBYj3Db+7
0IsIvIuldclUCPA012Ttiwj3T4v3Gvcmg/emCPt9iwWN+whZVkWLCFiLbKZSvAgg6kGrL4sI+1WL
+xT7JpP7pggO9xH59/exFfeRiwWL+IUF/h2LBYv7hAX5IIsFDvu2+mOLFf5jiwWL+3sF+mOLBQ77
oND5whX3e4sF91T4SQWYiwX3VPxJBfd7iwX7x/kVBfuJiwUO+wz4cPkgFfdUiwV597AF94L7MwXq
9zwF+5P3EQX3k/cRBSz3PgX7gvszBZ33sAX7VIsFnvuwBfuC9zMFKvs+BfeV+xEF+5X7EQXs+zwF
94L3MwUO6/k89+4V99aL95j3mYv31QiL99X7mPeZ+9aLCPvVi/uY+5mL+9UIi/vV95j7mffViwiL
9y0V+4CL+1X3VIv3gQiL94H3VfdU94CLCPeBi/dU+1SL+4EIi/uC+1P7U/uCiwj7Zvc7FfceiwWL
90kF5osF3/tJBfctiwUj92MFvqiuv4vUCIv3BDXLKIoI+5uLBfce+5MVi/cvBeWLBbGLr3WLVgiL
VWhxY4sIDvjz+jx0Ffg8i/fs9+yL+DwIi/g8++z37Pw8iwj8PIv77Pvsi/w8CIv8PPfs++z4PIsI
i/eBFfu5i/uC94KL97kIi/e594L3gve5iwj3uYv3gvuCi/u5CIv7ufuC+4L7uYsI/Cr4phWL+3f3
TftM93iLCPdbi/c19yKh91EI+2eLBXtARlY1iwj7B4ss6Yv3BwiL9wjq6PcHiwjhi9dWmz8I92iL
BXP3Ufs79yP7W4sI+3iL+037TYv7eAgOufoM+k4V1YsF9w/3xwWL+8cF9xiLBYv4rAX7MosF+xr7
+QX7G/f5BfsxiwWL/KwF9xeLBYv3yAX8nPvIFfcZiwWL+D4F9zaLBYv3AgX8XYsFi/sCBfc2iwUO
+9j4a/mpFfdYivcz9zOL91gIi/dZ+zP3NPtYiwj7WYv7M/s0i/tZCIv7WPcz+zP3WYwIi/ddFTaM
R8+L3wiL4M/P4IsI34vQR4s2CIs3Rkc3iggO+6b5CPmaFY9zkXOSdgj3SosFdMqGyIvGCIv3zgWL
90v7C+j7R4sI+1WL+xMoi/sbCPdFfQWLzMCu5YsI3IuxW4s7CItYBSOLBfuAi/sHOIv7KAiL+x3n
MPc2iwjvi86wtbgIg/eYFYv7GwVnaUtuVIsIOItmrYvBCIvFwb/3CYsIDvuq9x76qBWK+2L3Hfsn
93KLCPdvi/ca9yeL92IIi9gFi/dk+xz3Kftwiwj7bYv7H/spjPtkCPdGixWL9wjH6PcJiwj3C4vE
L4z7CQiLPgWL+wtSNPsJiwj7DItP4ov3CwgOZPnlixX3h4sFixwF0gX8kYsF+9uL+0X7XYv7nwiL
+6P3Rftb99uLCOGLBYv5VAX3SIsFDlL6i/r1FYr3dfs89zj7kIsI+4eL+z/7LIv7YwiL+wO8NdNF
CIuIBT52KEqC+w4Ievte9y4w6WAI96r7FQXDb9pgjD0IikE9bT6JCPsHhkXBi+oI+56LBYv7hvdL
+zD3nYsI94WL9073F4v3eQiL9wNg4jvRCI6NBc6f9MuY9wkIoPdp+0HnPq8I+6r3FwVQpDrAi9II
i9HNsNyLCPKLvlGMPAjs/OsVhEpJZFyiCPuI9wMFOq5bupTECJPOx6++dAj3i/sGBd1ntVuFWAgO
/Nv4zRwGuBX7josF+2T7EAWL+1kF92v3EgWViwWL/Q0F932LBQ771/cG+hAV+WuLBYv3SwX8J4sF
i5MF3MMF96b3J6jti+gIi/cr+yDx+3mLCPtoi/skJYv7Ogj3cosFi8fAq9yLCNqLx2aLTAiLW2Vr
N04I+/j7lAUO+7/4c/oGFfd5i/c48Iv3KQiL8D/M+zObCIuTBfcIld3Ji+QIi/ch+yT1+2WLCPtg
i/s2JIr7LQj3dIsFjLjGqNuLCNqLvGyLWQiLVlNnPYsIIIsFi/sZBfaLBeWLxmaLVQiLVlJpNYsI
OItOqoq4CPuCiwWM+y/3SCH3XosIDviw92mLFfdjiwX6lBwF0gX7Y4sFIRz6LhX464sFi/c4BfvS
iwWLlQXFyQX3cPdhqNuL1wiL9x77CfH7UosI+0GL+xAti/suCPdWiwWLxrSrx4sIx4u9Z4tLCItV
cGJFSAj7uPuoBf0jHAVEFft5iwX7O/sSBYv7SgX3TPcgBZSLBYv9KAX3X4sFDvhn+nP3BBX4FYsF
i/sEBfdViwWL9wQF7YsFi/c3BSmLBYv4vQX7k4sF+9f8wQX9nvujFfdjiwX6lBwF0gX7Y4sF/Y2L
Fft5iwX7O/sSBYv7SgX3TPcgBZSLBYv9KAX3X4sF+h/8FxX7TosFi5cF90P3yAWWiwUO+P8cBHb3
BBX4FosFi/sEBfdViwWL9wQF7IsFi/c3BSqLBYv4vQX7k4sF+9j8wQX9nvujFfdkiwX6lBwF0gX7
ZIsF/nX92RX3VIv3H/CL9yMIi/RNzPsVmgiLlQXomcvLi+UIi/cV+wX3AvtGiwj7Oov7IS6I+yEI
91aLBY23wabGiwjDi7Fqi1kIi1RaYUyLCDOLBYv7JgXjiwXci7lhi1QIi1VcZ0uLCFCLV6GGpQj7
Y4sFj/sg9yw99ziLCBwEdPwOFftPiwWLlwX3Q/fIBZeLBQ75wxwGIXEV92aL9wf3KYv3RwiL2QWL
90f7BPcq+2mLCPtji/sK+yqL+0cIiz0Fi/tF9wX7K/doiwj+tvm5Ffdmi/cH9ymL90cIi9kFi/dH
+wT3Kvtpiwj7Y4v7Cvsqi/tHCIs9BYv7RfcF+yv3aIsIL/2fFfdjiwX6lBwF0gX7Y4sF/jj8pBUz
i27Ti9QIi9kFi9Go2OOLCOeLo0CLQwiLPQWLQnBDMosI+rb9uRUzi2/Ti9QIi9kFi9Gn2OOLCOiL
okCLQwiLPQWLQnFDMYsIDvyZ9z0cBOwV92aLBfdj98sF+6qLBQ78mfgDHATsFfdniwX7H/fLBfuq
iwUOlfg0HAT4Fd2Lzs2L2wiL20jMOYsIOItISos7CIs7zkneiwj4T4sV3YvPzYvbCIvbR8w5iwg4
i0hKizsIizvOSd6LCA78Avl3HAXpFfzXiwWL+1IF+NeLBQ78m/eA/DYV9yCLBfc7i9O9i/cPCIv1
RMT7EoUIkOMFi7cF+weLBWb7cQXniwXLi6N7i18Ii19zeUuLCPsTiwUO/aAO/aAO97f5dIsV+FmL
96X3rIv4ZgiL+GT7pfes/FSLCPyliwWL/RcF+1SLBYv7YAX3VIsFi/0XBffF95sVi/gQBfgKiwWL
92AF/AqLBYv4EAX3YosF97GL9yv7KIv74QiL++P7K/so+7KLCA73avknixX4WYv3pfesi/hmCIv4
ZPul96z8VIsI/KWLBYv9GgX7CYsFi/taBfcJiwWL/RoF98X3mxWL+BMF+F6LBYv3WgX8XosFi/gT
BfdiiwX3sYv3Kvsoi/vhCIv74/sq+yj7s4sIDviOHAR2dxX3x4v3UPc8i/fBCIv6pQX7w4sFi/6q
BYv7JEJB+wuLCPsMi0HVi/cjCIvnBfvGiwWLNAWL+8D3Uvs898qLCP1SHAXmFfvFiwWLHPouBffF
iwUOOfcfixX6SIsFi/eRBf0WiwWLHATVBfvGiwX49/1/FeWL1dCL4AiL4UHPMYsIMItBR4s1CIs2
1UbmiwgO8dYcBNUV+FyLBYv8PAX7rosFi/thBfeuiwWL/PQF98aLBYv49AX3r4sFi/dhBfuviwWL
+DwF+FuLBYv3kQUc+z+LBQ5L+ED68hX7wIsFi/7yBffAiwWL+FQF54sF9738VAX3/4sF/Cv4xgX4
OPjABfv/iwX7yfxaBS6LBQ775PnJ+XEV/TqLBYv7hAX5OosFDvvk+cn5cRX9OosFi/uEBfk6iwUO
HATxFQAAAAEAAAAEAADGOOAyXw889QADCAAAAAAA4YBTjQAAAADhgFPX+bP9UxSqCOcAAQADAAIA
AAAAAAAFQAFIBfkAMQX5ADEF+QAxBfkAMQX5ADEF+QAxBfkAMQX5ADEF+QAxBfkAMQguADEFSwCH
BesAXgXrAF4F6wBeBesAXgXrAF4F6wBeBccAhwXHAIcE3ACHBNwAhwTcAIcE3ACHBNwAhwTcAIcE
3ACHBNwAhwTcAIcE3ACHBLIAhwYBAF4GAQBeBgEAXgYBAF4GAQBeBfoAhwX6AIcGdQBLAj8AhwI/
/60CP//rAj8AhwI//40CP//FAj///wI//8cCPwAQAj8AfAStAEQErQBEBcEAhwXBAIcEhgCHBIYA
hwSGAIcEhgCHBNgAFwd0AIcGGQCHBhkAhwYZAIcGGQCHBhkAhwYZAIcGKgBeBioAXgYqAF4GKgBe
BioAXgYqAF4GKgBeBioAXgYqAF4GKgBeCCQAXgUvAIcGNwBeBUEAhwVBAIcFQQCHBUEAhwU9AFUF
PQBVBT0AVQU9AFUFPQBVBVcASwVXAEsFVwBLBdsAhwXbAIcF2wCHBdsAhwXbAIcF2wCHBdsAhwXb
AIcF2wCHBdsAhwXbAIcF+QAxCE0AMQhNADEF6AAzBdkAMQXZADEF2QAxBdkAMQVQAHAFUABwBVAA
cAVQAHAEpQBEBKUARASlAEQEpQBEBKUARASlAEQEpQBEBKUARASlAEQEpQBEB0gARAULAIAFCwCA
BLUAUQS1AFEEtQBRBLUAUQS1AFEEtQBRBQsAUQULAFEGCQBRBMQAUQTEAFEExABRBMQAUQTEAFEE
xABRBMQAUQTEAFEExABRBMQAUQMvABQCwgCABQ4AUQUOAFEFDgBRBQ4AUQUOAFEE+wCABPv/9wT7
/34CKwBxAisAgAIr/6MCK/+6Aiv/4AIrAIACK/+CAiv/9AIr/70CKwADBFcAcQIr/84CK/+CBKQA
gASkAIACKwCAAiv/7gOYAIACKwCAAisAMQMpAIAHTQCABPsAgAT7AIAE+wCABPsAgAT7AIAE+wCA
BOgAUQToAFEE6ABRBOgAUQToAFEE6ABRBOgAUQToAFEE6ABRBOgAUQfnAFEFCwCABQsAUQNCAIAD
QgCAA0IAMwNCADUEewBOBHsATgR7AE4EewBOBHsATgVCAIcC7gAUAu4AFALuABQDiAAUBPsAgAT7
AIAE+wCABQYAgAT7AIAE+wCABPsAgAT7AIAE+wCABPsAgAT7AIAE+wCABMwAHwbNAB8GzQAfBKQA
KgTRAB8E0QAfBNEAHwTRAB8ElQB4BJUAeASVAHgElQB4BVoAggTLAFEFPQBVBLUAUQSQAB4FHABe
BXoAOgVlAF4DcwBdBQoAbgUqAGMFaQBlBR0AgQUyAF4EpwBLBTUAXgUyAF4FYABRArQAqQK0AKkE
egBPBHoAYQMEAKkDBABDAwQAtgMEAGYDwACMA8AAZgghAF4FMQAWBhgAhwMbABwC+QDuArYA1QMb
ABwDvgCMBAAAAAUsAEYIAAAACAAAAAPLAKUCfAClAnwApQK2AMoEagDKBFIApQRBAKUEFAB4Ak8A
eAJ8AFMCrAB3AqwAqQgEAKkCrACpAr4AdwKsAKkFSABZBUgASwVuAKYFbgDNBW4AxQVuALcFbgCr
BW4AvQVuALkFbgCdBW4A1wPPAAAD5QBFBHkAoAVRAGMHUACoBR8AUgOtAHMD3wClA9sAigTKAE8E
uABzAqoAbwOuAGEDxgBgBw0AUAbEAFAHXABLCCAAugLsAKkC7AChBPsBCgODAKAC6gDsAeUAAAHl
AAAGFAAUBccAEgbrAIcEnwCLBVcASwSxAIADoQCPAI8AAAABAAAHwP4SAAAVdPm09fkUqgABAAAA
AAAAAAAAAAAAAAABTgAEBU0CvAAFAAAFMwTNAAAAmgUzBM0AAALNAL4CnwAAAgAIAwAAAAIABIAA
AAcAAAAKAAAAAAAAAABSU01TAKAAICEiB8D+EgAAB8AB7gAAAJMAAAAABF4F0gAAACAACAAAAAcA
WgADAAEECQAAAFAAAAADAAEECQABAAoAUAADAAEECQACAAgAWgADAAEECQADAEYAYgADAAEECQAE
ABQAqAADAAEECQAFADYAvAADAAEECQAGABQA8gBDAG8AcAB5AHIAaQBnAGgAdAAgADIAMAAxADYA
IABUAGgAZQAgAEkAbgB0AGUAcgAgAFAAcgBvAGoAZQBjAHQAIABBAHUAdABoAG8AcgBzAEkAbgB0
AGUAcgBCAG8AbABkADQALgAwADAAMAA7AGcAaQB0AC0AYQA1ADIAMQAzADEANQA5ADUAOwBSAFMA
TQBTADsASQBuAHQAZQByAC0AQgBvAGwAZABJAG4AdABlAHIAIABCAG8AbABkAFYAZQByAHMAaQBv
AG4AIAA0AC4AMAAwADAAOwBnAGkAdAAtAGEANQAyADEAMwAxADUAOQA1AEkAbgB0AGUAcgAtAEIA
bwBsAGQAAAACAAAAAwAAABQAAwABAAAAFAAEAvgAAAAaABAAAwAKAC8AOQB+AKwBSAF/IBUgHiAi
ICYgrCEi//8AAAAgADAAOgCgAK4BSiAQIBggIiAmIKwhIv//AAAAwgAAAAAAAAAAAAAAAODx4Png
ReARAAEAGgAAADYAvgDWAgoCdAJ+AAAAAAAAAAAAAAFFAP0BFwEIAO0BPwD8ARYBAQECATABKAEd
AQ4BHgEKASABIQElAScBJgD/AQcAAQAMAA0AEwAVAB8AIAAlACgAMgA0ADYAOwA8AEIATQBOAE8A
UwBYAFsAZgBnAGkAagBuAQMBDQEEAS8BLgFBAHIAfQB/AIUAiACSAJQAmQCcAKcAqQCrALEAsgC4
AMMAxADFAMkAzwDTAN8A4ADiAOMA5wEFAQsBBgEsAUYA/gDuAPABCQDvAQwBOAFCATIBNQEjAS0B
MQFDATQBKwE6ATsBQADWATcBIgFEATkBNgEkAT0BPAE+AQAABAAFAAYAAwACAAcACwAOABYAFwAY
ABkAKgArACwAKQFHAD0ARgBHAEgARABDASkARQBcAF0AXgBfAGsA6wDOAHcAcwB1AHsAdgB6AHwA
gACKAIsAjACJAKAAoQCiAJ4A7ACzALwAvQC+ALoAuQEqALsA1wDYANkA1ADlAH4A5AAIAHgACQB0
AAoAeQAPAIEAEACCABEAgwASAIQAFACHAUgAhgAaAI0AGwCOABwAjwAdAJAAHgCRACEAlQAiAJYA
IwCXACQAmAAmAJsAJwCaAC0AnwAuAKMALwCkADAApQAxAJ0BSQCmADMAqAA1AKoBTAA3AK4AOACv
ADkAsAFKAK0AOgCsAD4AtQA/ALYAQAC3AEEAtABJAL8ASgDAAEsAwQBMAMIAUADGAFEAxwBSAMgA
VADKAFUAywBWAMwAVwDNAFkA0QBaANIBSwDQAGAA1QBhANoAYgDbAGMA3ABkAN0AZQDeAGgA4QBs
AOYAbQBvAOgAcADpAHEA6gCTAU0BTgEQAQ8BEQESARQBFQEbARwBGAEZARoAAwAAAAAAAP69AL4A
AAAAAAAAAAAAAAAAAAAAAAAAAAABAAAADAAAAAAAAAACAAwAAQB9AAEAfwCmAAEAqQDNAAEAzwDV
AAEA1wDqAAEA7QDuAAEA8gDyAAEA9AD1AAEBAwEEAAEBOgE8AAEBPgE+AAEBRwFLAAEAAQAAAAoA
JAAyAAJERkxUAA5sYXRuAA4ABAAAAAD//wABAAAAAWtlcm4ACAAAAAEAAAABAAQACQAIAAIACgAS
AAEAAgAAABAAAQACAAANHAABAXgABAAAALcCTgJOAk4CTgJOAk4CTgJOAk4CTgyADIAMgAyADIAM
gAyADIACWAxkDGQMZAxkDGQMZAxkDGQERAREAmYCZgKeAnQCngK8AuIMZAxkDGQMZAxkDGQMZAyA
DIAMgAyADIAMgAyADIAMgAyAAxwMgAMqA2gD8gREBEQERAREBEQERAREBEQERAREBEQESgRsBGwE
egSMBIwEjASMBLoEugS6BLoExAxkBNYGBAYKBqwGrAYUBiYGrAasBrIGXAaGBqwGrAasBrINCg0K
DGQGxAbEDGQMZAxkCgYKBgoGBs4GzgbOBs4G2AbiBuIG4gbiBwYHBgcGBugHBgcGBwYHBgcGBwYH
BgcGBxwMTgxOBxwHHAccBxwHLgeoCBgMZAfGB+QH/ggYCB4IjAyADGQIvgn8CQgJDgxODE4JCAkO
CSgJKAkoCT4JbAn8CeoJ/An8CgYKGAxUDFQMTgyADF4MVAxeDF4MZAxuDIAMhgyYDQoAAgAjAAEA
CgAAAA0AFAAKAB8AHwASACUAKAATACoAKwAXADAASwAZAE0ATgA1AFgAcQA3AHgAeABRAIUAhwBS
AJIAkgBVAJwAsABWALMAswBrALkAugBsAMUAyABuAM4A4QByAOMA5gCGAOsA6wCKAO8A7wCLAPIA
8wCMAPcA+QCOAPsA/ACRAP4A/gCTAQcBBwCUAQsBCwCVAQ0BDgCWARQBGQCYAR0BHwCeASIBIgCh
ASYBJgCiASgBKgCjASwBNwCmAT8BPwCyAUcBRwCzAUoBTAC0AAIBJf+yAUv/jAADAR7/uwEf/1IB
Lv+7AAMBIv+jASX/dQEt/5gACgEO/54BHP+jASL/ngEo/54BKv+eASz/qQEt/54BL/+jATD/owE0
/6MABwEO/5gBHP+jASL/gAEs/68BLf71ATD/rwE0/6MACQEO/7UBHP+jASL/tQEo/7UBKv+1ASz/
tQEt/7UBMP+vATT/owAOAGr/uwBr/7sAbP+7AG3/uwEO/5gBFf+7ARn/uwEc/6MBIv+AASz/rwEt
/vUBL/+7ATD/uwE0/7sAAwD8/7sBHv+7AR//OwAPAHb/rwB7/68Aif+YALn/mAC6/5gA1P+YANX/
rwDW/y8A5P+7APz/uwEK/5gBH/9SASL/XgEl/14BLv+MACIAdv+vAHv/rwCJ/5gAuf+YALr/mADT
/48A1P+PANX/jwDW/48A1/+PANj/jwDZ/48A2v+PANv/jwDc/48A3f+PAN7/jwDi/6AA5P+7AOf/
rgDo/64A6f+uAOr/rgD8/7sBCv+YAQ7/uwEf/1IBIv+7ASX/XgEo/7sBKv+7ASz/uwEt/7sBLv+M
ABQAdv+vAHv/rwCJ/5gAuf+YALr/mADU/5gA1f+vANb/LwDk/7sA/P+7AQr/mAEO/7sBH/9SASL/
uwEl/14BKP+7ASr/uwEs/7sBLf+7AS7/jAABAS7/mAAIAHb/rwC6/6MA/P+YAQf/uwEi/68BJf9p
AS3/gAEu/14AAwD8/5gBIv+7ASX/aQAEASL/owEl/4wBLP+7AS3/mAALAHb/lwB4/0cAe/93AKH/
tgC//4wA/P+AAR//OwEi/5gBJf8vASn/owEt/5gAAgEi/7sBJf+AAAQAWP9qAFn/agBa/2oBS/9q
AEsADABFABMARQAUAEUAFQBFABYARQAXAEUAGABFABkARQAaAEUAGwBFABwARQAdAEUAHgBFAB8A
RQAlAEUAJgBFACcARQAoAEUAKgBFACsARQAwAEUAMQBFADQARQA1AEUANgBFADcARQA4AEUAOQBF
ADoARQA7AEUAPABFAD0ARQA+AEUAPwBFAEAARQBBAEUATQBFAE8ARQBQAEUAUQBFAFIARQBYAEUA
WQBFAFoARQB9AEUAfgBFAJMARQCZAEUAmgBRAJsARQCcAEUAnQBFAJ4AUQCfAFEAoABFAKEARQCi
AFEAowBRAKQAUQClAEUApgBFAKcAUQCoAFEAqQBFAKoARQCrAEUArABFAK0ARQCuAEUArwBFALAA
RQDOAEUA6wBFAQsARQFLAEUAAQCiAEUAAgCjAFEBLv/jAAQAoABFAKIARQCkAEUAqABFAA0AnABR
AJ0AUQCeAEUAnwBFAKAAUQChAFEAogBRAKMARQCkAEUApQBRAKYAUQCnAEUAqABFAAoAnABRAJ0A
UQCgAFEAoQBRAKIAUQCkAEUApQBRAKYAUQCnAFEAqABRAAkAnABRAJ0AUQCgAFEAoQBRAKIAUQCk
AEUApQBRAKYAUQCoAEUAAQCfAEUABACeAEUAnwBRAKMARQCkAEUAAgEuACUBSABFAAIBJf+vAS3/
uwACART/dQEY/3UAAQEl/8YABwBa/2kBFP+YARj/mAEl/68BLf+7AS7/uwFIACUABQBa/2kBJf+v
AS3/uwEu/7sBSAAlAAQAWv+AAR//aQEl/7sBLv9eAB4AAf+vAAL/rwAD/68ABP+vAAX/rwAG/68A
B/+vAAj/rwAJ/68ACv+vAAv/rwAy/68AM/+vAFj/jABZ/4wAWv+MAGb/mABu/68Ab/+vAHD/rwBx
/68BDf+YART/jAEY/4wBGv8AARv/AAEd/y8BHv8vAR//LwFL/4wABwCcAEUAnQBFAKAARQChAEUA
ogBFAKUARQCmAEUABwEd/9EBHv/RAR//0QEv//UBMP/1ATH/9QE0//UABgEa/6MBG/+jAR3/wwEe
/8MBH//DAS7/owAGAPf/7AD7/+wA/P+jAQj/jAEl/0YBLv67AAEBLv+jABsAWP+MAFn/jABa/4wA
Zv+AAGf/rwBo/68Aav9pAGv/aQBs/2kAbf9pAN//uwDg/7sA4f+7AOP/uwDk/7sA5f+7AOb/uwEN
/4ABFP9GARb/uwEX/7sBGP9GATH/0gEz/68BNf+vATb/rwFL/4wADABY/3UAWf91AFr/dQBm/7sA
av91AGv/dQBs/3UAbf91AQ3/uwEU/7sBGP+7AUv/dQASAFj/rwBZ/68AWv+vAGb/nABn/4oAaP+K
AN//mADj/5gA5P+YAOX/mADm/5gBDf+cART/qQEV/4wBGP+pARn/jAEl/7IBS/+vAAEA/P+AAAYA
1v+jAPz/dQEI/wABJf87ASz/owEu/68ABQD3//MA+//mAP3/5wEc/ukBRf/BAAsAWP9eAFn/XgBa
/14AZv+vAGn/owBq/5gAa/+YAGz/mABt/5gBDf+vAUv/XgAfAAH/sgAC/7IAA/+yAAT/sgAF/7IA
Bv+yAAf/sgAI/7IACf+yAAr/sgAL/7IAWP9eAFn/XgBa/14AZv9pAGf/aQBo/2kAaf+MAGr/RgBr
/0YAbP9GAG3/RgBu/4AAb/+AAHD/gABx/4AA+f9pAQ3/aQEU/zsBGP87AUv/XgAEAFj/jABZ/4wA
Wv+MAUv/jAACAFn/iQBa/4kABABY/5gAWf+YAFr/mAFL/5gAjQAMAEUADf+vAA7/rwAP/68AEP+v
ABH/rwAS/68AEwBFABQARQAVAEUAFgBFABcARQAYAEUAGQBFABoARQAbAEUAHABFAB0ARQAeAEUA
HwBFACD/rwAh/68AIv+vACP/rwAk/68AJQBFACYARQAnAEUAKABFACoARQArAEUAMABFADEARQA0
AEUANQBFADYARQA3AEUAOABFADkARQA6AEUAOwBFADwARQA9AEUAPgBFAD8ARQBAAEUAQQBFAEL/
rwBD/68ARP+vAEX/rwBG/68AR/+vAEj/rwBJ/68ASv+vAEv/rwBM/68ATQBFAE7/rwBPAEUAUABF
AFEARQBSAEUAWP+MAFn/jABa/4wAW/+vAFz/rwBd/68AXv+vAF//rwBg/68AYf+vAGL/rwBj/68A
ZP+vAGX/rwBm/14AfQBFAH4ARQCTAEUAmQBFAJoARQCbAEUAnAAgAJ0AIACgACAAoQAgAKIAIACl
ACAApgAgAKcAxQCoAMUAqQBFAKoARQCrAEUArABFAK0ARQCuAEUArwBFALAARQCxAEUAsgBFALMA
RQC0AEUAtQBFALYARQC3AEUAwwBFAMUARQDGAEUAxwBFAMgARQDOAEUA3/9eAOP/XgDk/14A5f9e
AOb/XgDrAEUA8v+jAPP/IwD1/6MA9v+MAPf/owD4/6MA+v+jAPv/owEH/68BCwBFAQ3/XgEU/68B
GP+vAS//dQEw/3UBMv+vATT/dQE3/6MBS/+MAUwARQABAPz/uwACAPz/uwEu/3UAAQD8/68AAgEu
ACUBSABLAAQBFP+AARX/dQEY/4ABGf91AAEBLv+vAAQAav+7AGv/uwBs/7sAbf+7ABwAAf+MAAL/
jAAD/4wABP+MAAX/jAAG/4wAB/+MAAj/jAAJ/4wACv+MAAv/jAAy/wwAM/8MAHb/rwB7/68Aif+Y
ALn/mAC6/5gA1P+YANX/rwDW/y8A5P+7APz/uwEK/5gBH/9SASL/XgEl/14BLv+MAAIBJf9SAS3/
dQACHfgABAAAHlwg4gBCADoAAAAAAAAAAAAAAAAAHgAAAAAAAAAVAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAJcAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAJQAAAAAAAAAAAAAA
AAAAAAAAAAAAAEUAAAAAAAAAAAAAAAAAAAAAAAD/uwAAABQAAAAA/9sAAP9g/xgAAAAAAAAAAP/G
AAAAAAAA/4MAAP/X/9cAAP/k/5oAAAAA/7sAAAAAAAD/0wAA/4D/1wAAAAAAAP/mAAAAAAAAAAAA
AP+7AAAAAP/pAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/3QAA/2//OgAAAAAAAAAA
AAAAAAAAAAD/mAAAAAAAAAAAAAD/mAAAAAAAAAAAAAAAAP/NAAD/o//VAAAAAAAAAAAAAAAAAAAA
AAAA/68AAAAA/+8AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/mP+MAAD/tQAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAB0AAP+vAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAP+7AAAAAAAAAAAAAAAAAAD/qgAAAAAAAAAAAAAAAP+//6gAAAAA
AAAAAP+UAAAAAAAA/64AAAAAAAAAAAAA/84AAP+mAAD/rwAAAAAAAAAA/7sAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAP/1AAAAAAAA/68AAAAAAAAAAP/RAAD/qgAe/8gAAAAA/9j/df/p/0r/XwAF
/7v/4f+YAAAAAP+7AAD/XgAAAAAAAAAA/3X/bQAAAAD/aQAAAAD/7v8vAAD+9f9eAAD/PgAAAAD/
gAAA/7v/u/+X/5oAAAAA/28AAAAAAAAAGAAAAAAAAAAF/+wAAAAAAAD/uAAKAAAAAAAt//H/u//x
AAD/3gAAAAAAAAAA//UAD//3AAAAAAAAAAAAKf/3AAAAAAAAAAAAAP++ABcAAP+vAAAAAAAAAAAA
AAAA//MAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAlwAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAP/YAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/7sAAP9eAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/jAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAFEAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAACD/zgAPAAD/rwAo/+QAAAAA
ACAAAP+MAAAAD/+1AAAAAAAAAAAAAAAfAAD/uwAAACAAAAARAAAAIP+AAAD/Xv+MACgAIQAA/68A
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/8EAAAAAAAAABf/bAAAAAP91ACP/7AAA
AAAAAAAA/7v/uwAA/68AAP+vAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAy/7EAAP9e/4AAHgAAAAAA
AAAAAAAAAAAAAAAAAAAA/68AAAAAAAAAAAAAAAAAAAAAAAD/jAAAAAAAAAAA/yD/r/+o/18AAP8w
/68AAAAA/3UAEgAA/9b/fQAA/zsAAAAA/68AAAAAAAAAAAAA/4AAAAAAAAD/fAAA/yP/uwAAAAAA
AAAAAAAAAAAAAAAAAAAA/3X/Rv+AAAAAAAAAAAD/7wAAAAAAAAAAAAAAAAAAAAD/YP+M/7//Sv8v
/2r/aQAA/4D/aQAAABIAAP+VAAD/uwAAAAD/uwAAAAAAAP+j/7//u/+AAAAAuv+7AAD/DP9GAAAA
AP+7AAAAAAAAAAAAAAAAAAD/df71/5gAAAAAAAAAAAAA/14AAAAA/14AAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAA/2n/aQAAAAAAAAAAAAAAAAAAAAD/owAAAAAAAAAAAAD/uwAAAAAAAP/yAAAA
AAAAAAD/mP/wAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/+8AAAAAAAAAAAAAAAAAAAAAAAAAAAAA
/7sAAAAAAAAAAAAAAAD/Y/99AAAAAAAAAAD/rgAAAAAAAP+kAAAAAP/SAAAAAP/QAAAAAAAAAAD/
owAAAAAAAP/FAAD/9QAAAAAAAAAAAAAAAAAA//AAAAAAAAAAAP/GAAAAAAAA/9QAAAAAAAAAAAAA
AAD/mAAAAAAAAAAA/68AAP+j/zsAAAAAAAAAAP+YAAAAAAAA/3UAAAAA/7sAAAAA/4AAAAAAAAAA
AAAAAAAAAAAA/4wAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAA/4wAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAABFAAAA
AAAAAAAAAAAAAAD/gAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAA/+EAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/5wAAAAAAAAAAAAAAAAAAAAAAAAAAAF0A
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAD/5wAAAAAAAAAA//YAAAAAAAAAAAAA/8QAAAAAAAAAAAAAAAAAAAAA/9gAAAAAAAAAAAAAAAAA
XQAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAP/XAAAAAAAAAAAAAAAAAAAAAAAA/7sAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAA/68AAP+uAAAAAAAA/7sAAP+vAAAAAAAAAA//Yv/s/7sAAAAA/7sAAAAAAAAAAAAAAAD/
gAAAAK4AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/mAAAAAAAAAAAAAD/4gAAAAAAAAAA
AAAAAAAAAAD/0gAAAAAAAAAAAAAAAAAAABAAAP+MAAAAAP+KAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/o/+YAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAP/IAAAAAAAAAAAADAAAAAAAAAAAAAAAAAAA/+IAAAAAAAAAAAAAAAAA
AAAAAAAAAABFAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAE4AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAD/xgAA/5QAAAAA/4wAAAAAAAAAAP+vAAAAAP+u/+f/mAAAAAD/owAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAP+1AAAAAP/TAAAAAAAAAAD/r/+vAAAAAAAAAAAAAP/y
AAAAAP/TAAAAAAAAAAAAAAAAAAAAAP/AAAAAAAAAAAAAAAAA/8H/xgAAAAAAAAAA/+IAAAAAAAD/
0gAAAAAAAAAAAAAAAABFAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAP/GAAD/0gAAAAAAAP91AAD/Rv9OAAD/eAAAAAAAAAAA/7sA
AP9iAAAAAAAAAAAAAP+1AAAAAP87AAAAAAAA/0QAAP9S/0YAAP71AAAAAAAAAAD/gAAA/2L/owAA
AAD/WwAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAP+YAAAAAAAAAAAAAAAAAAAA
AAASAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAP+7AAAAAAAAAAAAAAAA/7v/owAAAAAAAAAA/6MA
AAAAAAD/rwAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAP+7AAAAAAAAAAAAAAAAAAAAAAAAAAD/tQAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAK4AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/uwAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/1AAAAAD/u/+v/9gAAAAAAAD/2wAAAAkAEf/WAAAA
AAAAAAD/2wALAAAAAAAAAAAAAAApAAAA0f+MAAD/Rv+A/6sAAAAAAAAAAAAAAAAAAAAAAAD/gP+v
AAAAAAAAAAAAAAAAAAAAAAAA/+UAAAAAAAAAAP/kAAAAAP91AAD/+wAAAAAAAAAA/5gAAAAAAAAA
AAAAAAAAAAAAAAAAAP+7AAAAAAAAAAAAAAAA/2kAAP9e/4wAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
/7sAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/9cAAAAAAAAAHf/8AAAAAAAAAAD/vwAAAAD/
0gAA/7sAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAdAAAAAAAAAAAAAAAAAAAAAAAA
AAD/uwAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/7wAAAAD/VgAA/+YAAAAAAAAAAAAAAAAA
AP/VAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAP+vAAD+3v87AAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAP+a/7v/zv9tAAD/igAAAAAAAP+7AAAA
AAAA/6v/9P+AAAAAAAAAAAAAEAAAAAAAAP+YAAAALQAA/zsAAP8j/4AAAAAAAAAAAAAAAAAAAAAA
AAAAAP+7/4wAAAAAAAAAAP/BAAAAAAAAAAD/wAAAAAAAAAAA/4MAAP+u/14AAP+HAAAAAAAA/6MA
AAAAAAD/iwAA/4AAAAAA/68AAAAeAAAAAAAA/4AAAAAAAK7/OwAA/xj/OwAAAAD/zAAAAAAAAAAA
AAAAAAAA/7v/jAAAAAAAAAAA/8EAAAAAAAAAAP+cAAAAAAAAAFEAAAAgAAAAAABoAAAAAAAAAAAA
AAC6AAAAugAAAAAAAAAAAE4AAP+MAK4AugAAAAAAAAAAAAAA/wAAAAAAAAAAAFEAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAABdAAAAAAAAALoAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAA/14AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAD/uwAAAAAAAAAAAAAAAAAAAAAAAP+AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAP+j
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/pgAAAAAA
AAAAAAAAAAAA/7v/fAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAP8+
/8QAAP81/9EAAAAAAAD/TAAAAAAAAP+Y/0cAAAAAAAD/zAAA/8YAAAAAAAAAAAAA/7sAAAAA/2kA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/aQAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAP/TAAAAAAAAAAAAAAAAAAAAAAAAAAAAAP/VAAD/mAAA
AAAAAAAAAAAAAAAA//IAAAAAAAAAAP+7AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAD/uwAAAAD/mAAA/zv/IwAAAAAAAAAAAAAAAAAAAAD/RgAAAAAAAAAAAAD/gAAAAAAAAAAA
AAAAAP87AAD/AAAAAAAAAAAAAAAAAAAAAAAAAAAA/3UAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/8X/
2AAA/0YAAP/e/7sAAP+7AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/uwAAAAAAAAAAAAD/rwAA
/wz/dQAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/
gP/G/4z+6AAN/4z/rwAAAA3/cwAAAAAAAP+TAAD/jAAAAAAAAAAAAAAAAAAAAAD/jAAAAAAAAP73
AAAAAP8AAAAAAP+jAAAAAAAAAAAAAAAAAAD/O/9SAAD/6QAAAAD/dQAA/4AAAP+v/t4AAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAA/7AAAAAA/zsAAAAAAAAAAAAA/90AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAD/JgAA/zv+0gAAAAAAAAAAAAAAAAAAAAAAAAAA/4AAAAAAAAAAAAAA/4AAAAAAAAAAAP87AAAA
AAAAAAD/1wAAAAD/XgAAAAAAAAAAAAD/8AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAP9IAAAAAP6vAAAAAAAAAAAAAAAAAAAAAAAAAAD/gAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAD/3f8+AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAA/ukAAAAA/zsAAAAAAAAAAAAAAAAAAAAAAAAAAP+jAAAAAAAAAAAAAAAAAAAAAAAlAAAA
AAAAAAAAAAAA/3n/fQAAAAD/rv99/30AAP+D/30AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/ff+D
AAD/iAAAAAAAAAAAAAAAAP+uAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAACX/9QAlAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAbAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/uwAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAA/4AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAjAAAAAAAAAAAAAAAA/7sAAAAAAAAAAP+1AAAAAAAA
/8wAAAAAAAAAAAAAAAAAAP/EAAD/mAAAAAAAAAAA/6MAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAA/9gAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAA/7sAAAAAAAAAAAAAAAAAAAAAAAD/uAAAAAAAAAAAAAAAAP+l/7IA
AAAA//UAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/7sAAAAAAAAAAAAAAAD/mP+AAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/uwAAAAAAAAAA/7sAAP71/0YAAAAAAAAAAP+v
AAAAAAAA/4D/uwAA/7sAAP+7/4wAAAAAAAAAAAAAAAAAAAAA/1IAAP+jAAAAAAAAAAAAAAAAAAAA
AP+vAAAAAAAA/5gAAP+7AAD/mAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/3UAAAAAAAAAAAAA
AAAAAAAAAAD/EQAAAAAAAAAAAAD/OQAAAAAAAAAAAAAAAP+7AAD/gAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA/8YAAP/1/28AAP/pAAAAAAAA/+kAAP/vAAAAAAAA
AAD/8gAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAD/bwAAAAAAAAAAAAAAAAAAAAAAAAAA/5sA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAEUAAABFAAAAAAAAAAAAAAAAAAAAAABRAAAAUQAA
AAAAAAAAAAAAAABFAAAAAAAAAAAAAAAAAAAARQAAAFEAAAAAAAAAAAAAAEUARQAAAHQAEAENAAAA
AAAAAAAAAABdAAAAAAAiAF0AAAAAAAAAAAAAAAAAAP+Y/5gAAP8jAAD/owAAAAAAAP+vAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAP+7AAAAAAC6/wAAAP7e/zsAAAAA/+AAAAAA/94AAAAAAAAA
AP+J/4AAAAAAAAAAAAAAAAAAKAAA/+MAAAAAAAAAAAAAAAAAAAAA/84AAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAQAAAAAAAAAAAAAAAQAAD/rwAAAAD/gAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAD/4AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA
AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAgAQAAEAhQAAAIcAswCFALUA6gCy
AOwA7gDoAPIA9gDrAPkA+wDwAP8BBwDzAQoBCwD8AQ0BDgD+ARMBGwEAAR0BJAEJAScBLAERAS8B
NwEXATkBOwEgAUcBRwEjAUsBTAEkAAIAawABAAoABQALAAsABwAMAAwAEQANABIAFwATABQABAAV
AB4ABwAfAB8ALQAgACQAGgApACkAGAAsAC8AGAAyADMACAA0ADUAFQA2ADoAGwBCAEsABABMAEwA
BwBNAE0AIgBOAE4ABABPAFIAEwBTAFcAEgBYAFoADQBbAGUACABmAGYAJABnAGgAIwBpAGkAGQBq
AG0ADABuAHEAHgByAHsAAgB8AHwAJgB9AIQAAQCHAIcAPQCIAJEAAQCSAJIAHwCTAJMAMwCUAJgA
HACZAJsAAgCcAJ0ACQCeAJ8AJQCgAKIACQCjAKQAJQClAKgACQCpAKoAFgCxALMAAgC1ALcAAgC4
AMMAAQDEAMQAHADFAMgACgDJAM0ADgDOAM4AEQDPANIABgDTAN4AAwDfAN8ACwDgAOEAIADiAOIA
IQDjAOYACwDnAOoAFADsAOwAAQDtAO0AEgDuAO4AAQDyAPIANwD0APQAQAD1APUAKwD2APYAOAD5
APkAPgD6APoAKwD7APsANwD/AP8ANgEAAQAAOwEBAQEANAECAQIANQEDAQMANAEEAQQANQEFAQUA
NAEGAQYANQEHAQcABAEKAQoAPwENAQ0ABQEOAQ4ADwETARMAHQEUARQAMAEVARUALgEWARcAMQEY
ARgAMAEZARkALgEaARsALAEdAR8AKQEgASEAJwEiASIADwEjASMAOQEkASQAOgEnAScAEAEoASgA
DwEpASkAHQEqASoADwErASsAEAEsASwADwEvATAAMgExATEAPAEyATIABAEzATMAKgE0ATQAMgE1
ATYAKgE5ATkALwE6AToAQQE7ATsAKAFHAUcABAFLAUsADQFMAUwAFgACAGsAAQALAAUADAAMAAEA
DQASAAQAEwAfAAEAIAAkAAQAJQAoAAEAKQApABMAKgArAAEALAAvABMAMAAxAAEAMgAzACEANABB
AAEAQgBMAAQATQBNAAEATgBOAAQATwBSAAEAUwBXABAAWABaAAwAWwBlAAkAZgBmABYAZwBoABwA
aQBpABIAagBtAA0AbgBxABcAcgB8AAcAfQB+AAEAfwCRAAIAkgCSACIAkwCTAAEAlACYAAIAmQCb
AAEAnACdAA4AngCfAB0AoACiAA4AowCkAB0ApQCmAA4ApwCoABUAqQCwAAEAsQC3AAMAuADCAAIA
wwDDAAMAxADEAAIAxQDIAAMAyQDNAAsAzgDOAAEAzwDSAAYA0wDeAAgA3wDfAAoA4ADhABsA4gDi
ABkA4wDmAAoA5wDqABgA6wDrAAEA7ADsAAIA7QDtABAA7gDuAAIA8gDyACQA8wDzADAA9AD0ADgA
9QD1ACcA9gD2ACwA+AD4ACQA+QD5ADQA+gD6ADYA/wD/ACsBAAEAADIBAQEBACkBAgECACoBAwED
ACkBBAEEACoBBQEFACkBBgEGACoBBwEHAAQBCgEKADcBCwELAAEBDQENABYBDgEOAA8BEwETABQB
FAEUACUBFQEVACMBFgEXACYBGAEYACUBGQEZACMBGgEbACABHQEfAB4BIAEhABoBIgEiAA8BIwEj
AC0BJAEkAC4BJwEnABEBKAEoAA8BKQEpABQBKgEqAA8BKwErABEBLAEtAA8BLwEwACgBMQExADMB
MgEyAAQBMwEzAB8BNAE0ACgBNQE2AB8BNwE3AC8BOQE5ADEBOgE6ADkBRwFHADUBSwFLAAwBTAFM
AAMAAQAAAAoAJgAoAAJERkxUAA5sYXRuABgABAAAAAD//wAAAAAAAAAAAAAAAA==
B64;
	}
}

/*
 * SIL OPEN FONT LICENSE Version 1.1 - for the Inter font data embedded in
 * V4V_Music_Link_Resolver_Pro_Card above.
 * Copyright 2016-2023 The Inter Project Authors (https://github.com/rsms/inter)
 *
 * PREAMBLE
 * The goals of the Open Font License (OFL) are to stimulate worldwide
 * development of collaborative font projects, to support the font
 * creation efforts of academic and linguistic communities, and to
 * provide a free and open framework in which fonts may be shared and
 * improved in partnership with others.
 *
 * The OFL allows the licensed fonts to be used, studied, modified and
 * redistributed freely as long as they are not sold by themselves. The
 * fonts, including any derivative works, can be bundled, embedded,
 * redistributed and/or sold with any software provided that any
 * reserved names are not used by derivative works. The fonts and
 * derivatives, however, cannot be released under any other type of
 * license. The requirement for fonts to remain under this license
 * does not apply to any document created using the fonts or their
 * derivatives.
 *
 * DEFINITIONS
 * Font Software refers to the set of files released by the
 * Copyright Holder(s) under this license and clearly marked as such.
 * This may include source files, build scripts and documentation.
 *
 * Reserved Font Name refers to any names specified as such after
 * the copyright statement(s).
 *
 * Original Version refers to the collection of Font Software
 * components as distributed by the Copyright Holder(s).
 *
 * Modified Version refers to any derivative made by adding to,
 * deleting, or substituting in part or in whole any of the components
 * of the Original Version, by changing formats or by porting the Font
 * Software to a new environment.
 *
 * Author refers to any designer, engineer, programmer, technical
 * writer or other person who contributed to the Font Software.
 *
 * PERMISSION & CONDITIONS
 * Permission is hereby granted, free of charge, to any person
 * obtaining a copy of the Font Software, to use, study, copy, merge,
 * embed, modify, redistribute, and sell modified and unmodified copies
 * of the Font Software, subject to the following conditions:
 *
 * 1) Neither the Font Software nor any of its individual components,
 *    in Original or Modified Versions, may be sold by itself.
 *
 * 2) Original or Modified Versions of the Font Software may be bundled,
 *    redistributed and/or sold with any software, provided that each
 *    copy contains the above copyright notice and this license. These
 *    can be included either as stand-alone text files, human-readable
 *    headers or in the appropriate machine-readable metadata fields
 *    within text or binary files as long as those fields can be easily
 *    viewed by the user.
 *
 * 3) No Modified Version of the Font Software may use the Reserved Font
 *    Name(s) unless explicit written permission is granted by the
 *    corresponding Copyright Holder. This restriction only applies to
 *    the primary font name as presented to the users.
 *
 * 4) The name(s) of the Copyright Holder(s) or the Author(s) of the
 *    Font Software shall not be used to promote, endorse or advertise
 *    any Modified Version, except to acknowledge the contribution(s)
 *    of the Copyright Holder(s) and the Author(s) or with their
 *    explicit written permission.
 *
 * 5) The Font Software, modified or unmodified, in part or in whole,
 *    must be distributed entirely under this license, and must not be
 *    distributed under any other license. The requirement for fonts to
 *    remain under this license does not apply to any document created
 *    using the Font Software.
 *
 * TERMINATION
 * This license becomes null and void if any of the above conditions
 * are not met.
 *
 * DISCLAIMER
 * THE FONT SOFTWARE IS PROVIDED AS IS, WITHOUT WARRANTY OF ANY KIND,
 * EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO ANY WARRANTIES OF
 * MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT
 * OF COPYRIGHT, PATENT, TRADEMARK, OR OTHER RIGHT. IN NO EVENT SHALL
 * THE COPYRIGHT HOLDER BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, INCLUDING ANY GENERAL, SPECIAL, INDIRECT, INCIDENTAL, OR
 * CONSEQUENTIAL DAMAGES, WHETHER IN AN ACTION OF CONTRACT, TORT OR
 * OTHERWISE, ARISING FROM, OUT OF THE USE OR INABILITY TO USE THE FONT
 * SOFTWARE OR FROM OTHER DEALINGS IN THE FONT SOFTWARE.
 */

register_activation_hook( __FILE__, array( 'V4V_Music_Link_Resolver_Pro', 'create_log_table' ) );
new V4V_Music_Link_Resolver_Pro();
