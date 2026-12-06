# Outstanding items & findings

The single running list of open work for the V4V Music Link Resolver Pro plugin, so any
future session can pick up exactly where the last one stopped.

**How this list is maintained** is codified in `AGENTS.md`
("Outstanding items (running list)"). Short version: anything discussed but
not implemented in the same turn gets added here the same turn, with enough
context to continue without re-deriving it; an item leaves the list once it
is **implemented and released** (`CHANGELOG.md` + git history then carry it)
or **explicitly declined**. Implemented history is never here - it is in
`CHANGELOG.md`.

**Status key:** **Planned** = user picked it, plan below, implement only on
request. **On hold** = user deferred. **Open** = identified, awaiting triage.

Line numbers below predate Resolver 1.22.25 / Pro 1.20.31 (2026-10-05)
unless a note says otherwise; they will drift - re-locate by symbol name.

**Repo split (2026-10-11):** this repository now hosts the Pro plugin only; standard-side items live in `ghmattf/v4v-musiclink`. Closed decisions are kept intact in both repositories for context.
---

## O3. View Log timestamps are shifted (`current_time` vs `get_date_from_gmt`)

**Status: On hold** (user deferred 2026-09-25).

**What:** `log_view()` stores `current_time( 'mysql' )` - site-**local**
time (Pro ~line 324) - but the View Log table prints
`get_date_from_gmt( $row->logged_at, 'Y-m-d H:i:s' )` (~line 1000), which
treats that string as GMT and converts it to local again. On any site not
at UTC the View Log shows times shifted by the site's GMT offset. Reports
are already consistent (`get_report_date_bounds()` ~line 716 computes
bounds with `wp_timezone()` = local, compared against local-stored rows),
so this is display-only.

**Plan sketch:** minimal fix is the View Log cell - print `logged_at`
directly (it is already site-local) instead of `get_date_from_gmt()`. Do
**not** switch storage to GMT: that would misread every existing row and
desync the report bounds. Also check View Log header/notes for wording
about displayed timezones. Probe first if site timezone != UTC (phafe.com
is currently UTC, which hides the bug).
---

## O5. Settings readout: last Fountain attempt

**Status: On hold** (user deferred 2026-09-25).

**What:** Fountain "next-action" self-heal state is invisible to admins.
Today there is only the in-memory `last_fountain_status` property (Pro
~line 186, standard ~line 116), the `fountain_autodetect_throttle(_pro)`
transient (Pro ~line 2757), and the stored `..._fountain_next_action`
option. If the background self-heal keeps failing, nobody can see that it
ran, when, or with what result.

**Plan sketch:** persist an attempt record - option
`v4v_musiclink(_pro)_fountain_last_attempt` = timestamp + HTTP status -
whenever `fountain_autodetect_next_actions()` runs (standard ~line 1030,
Pro ~line 2756); render a read-only line next to the "next-action" field
on each settings page (standard ~line 472, Pro ~line 1508): "Last attempt:
2026-09-25 12:00 - status 404" or "never attempted". Both plugins. A
manual "Test now" button would be a scope extension - only if the user
asks.
---

## O7. Fountain self-heal is slow to recover (or never fires) - diagnosis

**Status: On hold** (user deferred 2026-10-05 - diagnosis kept, nothing
picked; the review notes below are current as of that date).

**2026-11-23 triage (after O28 / Pro 1.20.37): much narrower, not moot.**
Resolution now asks the official no-key API first, so any release the API
can answer (feed guid, or track guid with its parent) never reaches the
Server Action or its self-heal crawl at all - causes 2, 3, 6 and 8 below
do not run for it, and the "first resolution after a redeploy" symptom is
gone for those. What is left: releases the API cannot answer still fall
back to the legacy path (which fountain.fm now rejects outright - 406/405,
O9), so the crawl cost/throttle behaviour below still applies there, and
untouched standard-plugin territory as a whole. Re-triage before picking
any fix from the plan sketch.

**What:** why, once self-heal is required, the button takes far too long
to start working again. Causes found this turn in `fountain_resolve()` /
`fountain_autodetect_next_actions()` (standard `fountain_resolve()` 1847,
`fountain_try_resolve()` 1914, `fountain_autodetect_next_actions()` 2049,
`fountain_scan_chunks_for_actions()` 2138; Pro 3569 / 3636 / 3771 / 3860),
roughly ranked:

1. Positive cache keyed on the hash - see O6 (also makes *whether*
   self-heal runs depend on which guid renders first).
2. The 15-minute throttle is armed **before** the attempt, unconditionally
   (standard 2050-2054, Pro 3771-3776), so any outcome -
   no candidates, unreachable seed page, aborted crawl - still costs a
   full 15 minutes of no effort, and consecutive failures stack.
3. The crawl runs synchronously inside the visitor's page render: 2 seed
   pages x 10s timeout + up to 20 delta chunks x 8s (plus up to 20
   fallback chunks x 8s when the delta is empty - the two-phase gate
   shipped with 1.22.24), plus the stale POST (8s) and retry (8s) ~ the
   theoretical worst is still ~6 minutes in one request, but a routine
   self-heal measured **~10s** on 2026-10-05 (the pre-gate always-walk was
   34s measured / ~5.5 min worst). If a
   proxy/PHP/client timeout kills it before `update_option()`, the work
   is discarded while the already-committed throttle transient blocks the
   next 15 minutes.
4. ~~`update_option()` only runs `if ( $result )`, so a *fresh* hash whose
   readable payload lacks this guid is never persisted - indistinguishable
   from "still stale" - producing a detect/fail loop.~~ **Fixed 2026-10-05
   (Resolver 1.22.24 / Pro 1.20.30):** a candidate that answers with a
   readable hits payload is now persisted even when our guid is absent.
5. ~~Deterministic first-candidate short-circuit: if the first
   near-"search" hex isn't the right action, detection returns the same
   wrong value forever until Fountain's chunk order changes.~~ **Fixed
   2026-10-05 (Resolver 1.22.24 / Pro 1.20.30):** detection returns every
   candidate (`fountain_autodetect_next_actions()`) and `fountain_resolve()`
   probes them in order - this was O11, released today.
6. Demand-driven only - no cron. Healing needs a render with a Fountain
   button that also gets a Music Index search text - the attempt is skipped
   entirely otherwise (standard `render()` 1747-1750; MI "not found" is
   negative-cached for 1 hour, `FAIL_CACHE_TTL` std 108), so on a
   quiet site attempts are naturally minutes-to-hours apart.
7. Unverified: site page caching may keep serving plain/stale HTML past
   the plugin's own heal.
8. **2026-10-05 observation (not a regression - baseline behaves the same):**
   `last_fountain_hits_parsed` is reset at the top of `fountain_try_resolve()`,
   so an answer served from the negative cache leaves it false. A release
   Fountain does not index therefore stops the crawl on the render that
   actually POSTed (the new "stored id is live, give up early" branch) but
   re-enters self-heal once that miss is being served from cache - i.e. the
   crawl can still repeat every 15 minutes for such releases. Making the
   negative cache remember *whether* it was parsed (`''` vs a marker) would
   close it; only worth it if the crawl cost ever matters.

**2026-10-05 review (Fountain working again - `fountain_live_test.php`
20/20 on the 1.22.24 / 1.20.30 release):** with causes 4 and 5 fixed and
stored links (1.22.17 / 1.20.23) covering every release that has rendered
once, this item now only concerns the *first* resolution after a redeploy.
Still live and unchanged: 1 (= O6), 2, 3 (typical cost only - see above),
6, 7, 8. Cause 3's timeout-discards-the-work hazard remains the sharpest
one, because the throttle is already committed by then (cause 2). No fix
picked yet - see the triage question below.

**Plan sketch (options identified, none picked):** ~~validate-on-200 and
persist regardless of our guid (1+4)~~ done 2026-10-05;
~~return a candidate list tried in order until one yields a readable hits
payload (5)~~ done 2026-10-05 (that was O11); arm the throttle
after a completed attempt with a 30-60s backoff on failure, keeping 15
minutes only after a conclusive scan (2); time-box the crawl and run it
via `fastcgi_finish_request()`/`shutdown` so a page timeout can't eat the
attempt (3); record every attempt - timestamp, stage reached, status,
candidate - which doubles as the O5 settings readout (6, diagnosis); a
cron-driven heal so recovery doesn't depend on traffic (6); positive
revalidation policy (7, shared with O6's open question).

**Mitigated (not fixed) by the stored-links work:** Resolver 1.22.17 /
Pro 1.20.23 make an already-resolved release immune to everything above -
its button URL now comes from the database, not from the hash, a
transient, or the self-heal - so the observed "homepage for 30+ minutes"
symptom can no longer recur for releases that have rendered once since
the upgrade. This item still matters for the *first* resolution after a
redeploy, which no stored row covers.

**Blocked on:** the user confirming which symptom is observed - plain
`fountain.fm` fallback vs a deep link Fountain rejects.
---

## O9. The live Fountain probes hardcode a rotated `next-action` token, so they now 404

**Status: On hold** (user deferred 2026-10-05 - fixture work not picked;
the plan below is current as of that date).

**What:** `tmp/fountain_candidate_test.php` and `tmp/fountain_case_test.php`
both POST to `https://fountain.fm/search` with a **hardcoded** `next-action`
header - `$SID` = `605af9c39c662ad04c72e52279d6db26f12973e250`
(`fountain_case_test.php` line 13) and a fixed candidate list passed to
`resolve_with()` (`fountain_candidate_test.php`). On the 2026-09-26 release
run both returned HTTP 404 with body `Server action not found.` on *every*
request (re-run once, identical), i.e. Fountain has rotated the action hash
those fixtures were captured against.

**This is a stale fixture, not a plugin bug.** `tmp/fountain_live_test.php`
autodetects the current next-action from the `/search-page` chunks exactly as
the shipped `fountain_autodetect_next_actions()` does, and it passed 20/20
against the same endpoint in the same run - so the production search path is
fine. Neither failing probe loads plugin code for its request either.

**Re-verified 2026-10-05 (Fountain working again - `fountain_live_test.php`
20/20 on the 1.22.24 / 1.20.30 release):** every hardcoded-token file still
404s on every POST, `Server action not found.` -
`fountain_case_test.php` (all 4 requests; its deliberate bogus-token
assertion at line 80 still passes as a 404),
`fountain_candidate_test.php` (both entries of the fixed list: `605af9c3…`
and `40654cc3…`), and a **third** live file this item did not know about:
`fountain_extract_verify.php` (`$SEARCH_ID` line 14, curl POST to
`/search` - 404 on both header variants it tests). The working ids that day
were `60f00dce…`, `60f643a9…`, `40089971…`, `60944205…` - rotation
continued, the fixtures did not. `fountain_search_matrix.php` and
`fountain_shape_matrix.php` also carry the old hex but make no network
calls (offline parsing fixtures) - they need no change.

**Plan sketch:** make the three live probes detect rather than embed - reuse
the chunk scan `fountain_live_test.php` already has (or call the plugin's
`fountain_autodetect_next_actions()` and feed one candidate from its list
into the `next-action` header - since 1.22.24 / 1.20.30 it returns a list,
and the plugin itself probes rather than trusts it);
keep the bogus-token request `fountain_case_test.php` already makes as the
deliberate stale-hash 404 assertion. Fold "the token must be detected, not
captured" into O4's `tests/` move so the fixtures cannot rot silently again.
---

## O13. "Flush Music Index data" action on the Cache tab

**Status: On hold** (user deferred 2026-10-03 - declined as part of the Applies to both plugins; also tracked in the sibling repository (`ghmattf/v4v-musiclink` for standard / `ghmattf/v4v-musiclink-pro` for Pro) since the 2026-10-11 repo split.
unified cache-table work of that day, listed at the user's request;
implement only if re-picked).

**2026-11-23 triage (after O28 / Pro 1.20.37): unchanged.** The official
Fountain API replaces the resolution path only; the Music Index half of
the cache row - the half this action would flush - is untouched, so the
item stands exactly as written.

**What:** a control on the Cache tab to purge only the Music Index half
of rows - blank `image_url`, `album_title`, `track_title`, `artist` and
set `mi_updated_at = NULL` - while keeping `fountain_url` +
`fountain_updated_at`, because under the shipped cache model (Resolver
1.22.21 / Pro 1.20.27) the MI half is disposable cache and the link half
is data. Rows repopulate their MI half on the next view (the blocking
fill used for a pair with no cached MI data).

**Plan sketch:** a fourth scope beside the existing Clear controls
(std/Pro Cache tab), `admin_post` handler modelled on
`handle_clear_cache()`: `check_admin_referer()` ->
`current_user_can( 'manage_options' )` -> one scoped `UPDATE ... WHERE`
(never `TRUNCATE`); confirmation wording distinguishes it from
"Clear all" (which still deletes whole rows, links included); notice
reports the affected row count. Both plugins, full rename applied.
---

## O14. No matching cache row → ignore transient TTLs and refresh live

**Status: Planned** (user requested 2026-10-04; they asked for the design Applies to both plugins; also tracked in the sibling repository (`ghmattf/v4v-musiclink` for standard / `ghmattf/v4v-musiclink-pro` for Pro) since the 2026-10-11 repo split.
answer first - implement only on their go-ahead. Ordering is now settled:
O11 shipped first, on 2026-10-05, so O14 may follow whenever they pick it).

**2026-11-23 triage (after O28 / Pro 1.20.37): still an issue, and now
cheaper to fix.** O28 adds another 30-day transient that outlives a
Cache-tab Clear (`fountain_api_pro_v…` lookup hits, plus the reversal
keys), so a cleared site can still render a deep link without
re-resolving - the exact symptom below. The flip side: the live lookup
this item would force is now a single no-key API GET instead of the
Server-Action crawl, so the "go straight to live" half costs little. Any
fix must cover the API lookup/reversal transients as well as the
pre-existing hit/miss keys.

**What:** when `cache_get_row()` returns nothing for the pair, stop
consulting the transient caches and go straight to the live lookup, so a
Clear on the Cache tab means "every release re-resolves now" rather than
"delete the rows and hope".

**Why (the user's hit, 2026-10-04):** Clear removes rows only - the
transients outlive it - so after clearing every row on the site the page
still rendered a deep Fountain link from the 30-day hit transient, and
the tab showed no row for it. Same class of gap for MI: a remembered miss
stops the fetch for up to `FAIL_CACHE_TTL`.

**Sites (std; pro is the mirror at 1373 / 3606 / 3924 / 3947 / 3975 /
3996 / 4028 / 4139):**
- MI: `mi_get_feed()` 2199, `mi_get_track()` 2222 -> `mi_fetch_and_record()`
  2253 -> `mi_fetch_feed()` 2274 / `mi_fetch_track()` 2306. Skip
  `mi_take_legacy_positive()` (2416) and the `get_transient( $negative_key )`
  check (2285 / 2316) when the caller had no row.
- Fountain: `get_cached_fountain_url()` 869 -> `fountain_try_resolve()`
  1884. Skip the `fountain_id_v5_*` read (positive AND, if the strict
  version is chosen, the negative) when there is no row.
- Background refreshes of rows that DO exist (`queue_mi_refresh()` /
  `run_queued_mi_refresh()`) keep honouring negatives - that is not the
  no-row case.

**Open decision:** are remembered *failures* ignored too? TTLs are
`FAIL_CACHE_TTL` = 1 h and `SOFT_FAIL_CACHE_TTL` = 30 s
(`negative_cache_ttl()` 2596, `fountain_negative_cache_ttl()` 1970).
Recommendation put to the user: ignore positives only, keep honouring
failures - otherwise an outage turns every view of every row-less release
into blocking API calls plus a Fountain POST per view, on the unofficial
endpoint we are already careful with.

**Ordering warning (resolved 2026-10-05):** this originally said to do
O11 first, because ignoring the 30-day Fountain hit while self-heal was
broken would have turned the user's one working deep link into
`fountain.fm/discover` with nothing able to re-resolve it. O11 shipped as
Resolver 1.22.24 / Pro 1.20.30, so that hazard is gone and O14 no longer
has to wait on anything.

**Plan sketch:** thread a "no row" flag from `mi_get_*()` /
`get_cached_fountain_url()` into the fetch/resolve helpers; both plugins
(identical after `_pro` normalization); extend `tmp/test_stored_links.php`
with: no row + remembered MI miss => live fetch runs; no row + cached
Fountain hit => POST attempted; row present => both still honoured.
---

## O18. New shortcode parameter accepting a direct fountain.fm link (both versions) - attribute only, never a URL query param

**Status: On hold** (user deferred 2026-10-05 - scope and precedence Applies to both plugins; also tracked in the sibling repository (`ghmattf/v4v-musiclink` for standard / `ghmattf/v4v-musiclink-pro` for Pro) since the 2026-10-11 repo split.
decisions from that day are retained below).

**What:** a `fountain` attribute on BOTH shortcodes (`[musiclink]` and
`[musiclink_pro]`) taking a pre-known direct link, e.g.
`[musiclink album="..." track="..." fountain="https://fountain.fm/<segment>/<id>"]`,
used as-is for that placement - no Server-Action resolve, no self-heal, no
Cache-tab edit needed. **Decided 2026-10-05: the attribute OVERRIDES the
cache row** for that placement; precedence is attribute -> cache row ->
`fountain_resolve()`. (The original request said Pro only; scope widened to
both versions 2026-10-05.)

**Where (both; pro is the mirror):**
- Attribute intake: `shortcode_atts( array( 'album', 'track', 'header' ) )`
  std **1637-1641** / pro **3121-3125** - unknown keys are silently dropped
  by `shortcode_atts`, so adding one is cheap, **but standard also has the
  `$unexpected` whitelist at std 1636**: an attribute name not in its
  `array( 'album', 'track', 'header' )` causes ALL attributes to be
  ignored, so `fountain` must be added to both lists in std or the feature
  silently never applies there.
- Fountain block that consumes it: std **1727-1766** (`$fountain_url`
  default 1728, cache-row hit 1737-1740, resolve 1750, `store_fountain_link()`
  1764) / pro **3208-3248** (default 3210, resolve 3232, store 3246) -
  the attribute check goes in front of the cache-row branch per the
  precedence decision above.
- Buttons render through `esc_url( $link['url'] )` std **2751** / pro **4483**.
- Existing "give me a link by hand" mechanism is the Cache-tab inline
  `fountain_url` edit (`handle_update_cache_row`) - global per release;
  the new attribute is per placement and outranks it (decided).

**Why not a URL query param (the user's abuse concern):** Pro is the only
surface that reads the query string for content (`get_guid_arg()` 612-615,
`$_GET['album']`/`$_GET['track']` feeding 3130-3135 for the shareable
/musiclink page). If a `fountain` URL followed that pattern, **any
visitor** could publish `?fountain=https://evil.example/phish` and the page
would emit that as the button's href - reflected link injection, and with a
full-page cache an attacker's URL can be frozen into cached HTML for every
later visitor. The shortcode-attribute path is author-gated (post content
needs `edit_posts`+), which is the same trust level already trusted with
`album`/`track`/`header`. Recommendation baked into this item: **attribute
only; no `$_GET` twin.** Standard can never grow this surface by accident -
it has no URL-parameter mode at all (README:22) - so the rule binds Pro.
If a URL-driven flavor is ever demanded, it needs
the validation below plus an explicit sign-off that any visitor may set it.

**Validation requirements (attribute value):** parse as URL; scheme must be
`https`; host exactly `fountain.fm` or `*.fountain.fm` - the same trust rule
the chunk scan already uses (std 2087-2090 / pro mirror); reject anything
else (`javascript:`, `http:`, look-alike hosts, userinfo tricks like
`fountain.fm@evil.tld`) by falling back to the normal cache-row/resolve
path rather than rendering it; keep the 256-byte length cap pattern
(`guard_guid()` std 1625 / pro 605-607) for consistency; output stays on
the existing `esc_url()` line (std 2751 / pro 4483).

**Open decisions:**
1. Persistence: should a valid attribute value be written back via
   `store_fountain_link()` (making one placement's override global) or stay
   placement-local (recommended - a per-post attribute silently editing the
   shared cache row would surprise the Cache tab).
2. Does the confirm-first modal need to know about it? Today `isFallback`
   matches only `discover`/`search?`/bare homepage, so a validated deep
   link correctly does not intercept - confirm no change needed.

**Plan sketch:** add `'fountain' => ''` to `shortcode_atts` in both
plugins (std 1637 **and the std 1636 `$unexpected` whitelist** / pro 3121);
new `fountain_direct_url_or_reject()` sanitizer per the rules above,
mirrored; feed it into both Fountain blocks **ahead of the cache-row branch**
(decided precedence: attribute -> cache row -> resolve); leave
`fountain_resolve()` / self-heal / stored-links untouched for placements
that don't supply it; unit-test the sanitizer as a host/scheme/length
matrix plus render assertions per plugin (valid attr -> button href, attr
outranks a conflicting cache row, invalid attr -> falls back, attribute
never reaches `store_fountain_link()` unless open decision 1 says so);
README usage sections for both versions gain the attribute.

---

## O30. Short-code share links and better social previews (Pro only)

**Status: Planned** (user picked 2026-11-29; phase 1 below is the first slice -
implement the rest only on request).

**Phase 2 (2026-11-29): implemented as Pro 1.20.39** - composed wide and square
cards, embedded Inter subset, cached under uploads, per-IP budget, setting to
turn it off. Not yet seen on a live link preview - check a real share. Font
choice changed from the recommended Noto Sans to Inter: the cloud session
could not reach the Noto download, and Inter was available to subset and
embed with its licence text (no runtime download). Both cover Latin only, so
non-Latin titles fall back to the plain cover. Short codes and the
Share button: implemented as Pro 1.20.40 (not yet seen live - check a Share click,
a short URL, an unknown code and an old ?album= link). O30 can be removed
once 1.20.38-1.20.40 are released and confirmed.

**Phase 1 progress (2026-11-29):** description wording, track title and
`og:image:alt`/`twitter:image:alt` are released as Pro 1.20.38
(local `tests/` harnesses were not run from the cloud session - run them
when convenient). **Still open:** the larger cover
image - nothing in the plugin knows where a bigger file lives, so
`og:image` still carries the Music Index `image_url` (150 px for the
Government Approved EP). `og:image:width`/`height` deliberately not added
until the real size is known (a wrong size is worse than none).

**What:** replace `?album=`/`?track=` share URLs with short links shaped like
`/musiclink/k3x9q2/`, and make the link previews good. Pro only - the
standard plugin stays shortcode-only on purpose.

**Findings that led here (2026-11-29, microlink.io sharing debugger on
`/musiclink/?album=204099cf-...`):** Pro's per-album tags already work -
title, `og:url`/canonical with the query string, author and publisher all
came through (an earlier "canonical collapses to /musiclink/" suspicion was
the fetch tool dropping the query). The real defects are: (a) `og:image` is
`.../government_approved_ep/cover-150.jpg`, a 150 px file - below the
Facebook/X minimums and soft when enlarged; (b) the description was only
`by <artist>` (14 chars, tool recommends ~90-155); (c) no `og:image:width`/
`height`/`alt`. The tool's "missing published date" error is a false
positive for a link page (`og:type` is `website`/`music.*`, not an article)
- do not add `article:published_time`, and never use "now" as a date.

**Decided wording (user, 2026-11-29):**
- Album: `{album} by {artist}. Listen with your favorite music player.`
- Track: `{track} by {artist}, from {album}. Listen with your favorite music player.`
- Track `og:title` is the track title alone (the album moves into the
  description), matching the approved mock-up.

**Decided design (Pro):**
- Short codes: 6 chars, lowercase letters/digits without look-alikes
  (no `0 o 1 l`), `/musiclink/{code}/`. New `_pro` table: code, album guid,
  optional track guid, created, last hit, hit count; unique key on
  (album, track) so a release always gets the same code. Created by a
  load-time schema-version check (direct-overwrite deploys never fire
  activation hooks). Rewrite rule flushed once when the schema-version
  option changes.
- Unknown code: do **not** 404. Fall back to the normal /musiclink search
  page with a short notice ("That link wasn't found. Search for the release
  below."), `noindex`, generic OG tags, canonical never pointing at the
  dead code.
- Social tags on a code URL: self-referencing `og:url`/canonical, album or
  track title, the new description, image with width/height/alt; hook an
  SEO plugin's filters rather than compete with it.
- Legacy `?album=` links keep working unchanged.
- Version: minor bump (e.g. 1.21.0). Never a major bump without approval.

**Preview image:**
- Phase 1 (first slice): use the cover art alone as `og:image` at the
  largest real size, with `og:image:width`/`height`/`alt`, plus the new
  description wording. Blocked on finding a cover larger than 150 px for
  each release (the current URL comes from Music Index `image_url`).
- Phase 2 (optional, only after seeing phase 1 on real shares): a composed
  1200x630 card (cover left full-height, title/artist/album/CTA/short link
  right) and a square variant, drawn with GD and cached under `uploads/`,
  keyed by code + content hash, falling back to the raw art on any failure.
  Single-file plugin cannot bundle a font - would need a one-off TTF
  download from a fixed host to `uploads/`. Mock-ups approved in design
  review: wide card (cover | text), no black letterbox bars.

**Decided (user, 2026-11-29):**
1. Mint a short code on Share-button click (nonce + per-IP budget, only
   for guids Music Index resolves) - not for every rendered release.
2. Unknown code falls back to the search page with HTTP 200.
3. Phase 2 font: none uploaded yet. Recommendation put to the user: Noto
   Sans (SIL OFL 1.1) for its wide script coverage (titles may be
   non-Latin); Inter is the nicer Latin-only alternative. Phase 2 itself
   still undecided - judge after phase 1 on real shares. Check the host's
   GD has FreeType (`imagettftext`) before relying on it.
4. Keep legacy `?album=` links working as-is (no 301).
5. Cover size: every RSS feed carries its own cover URL and larger covers
   may not exist, so the plugin cannot assume a bigger file. The 150 px
   cover is the feed's declared artwork; the lasting fix is larger covers
   in the feeds themselves. Phase 1 therefore keeps using the feed/MI
   image and adds no width/height tags.

**Sites:** `compute_preview_fields()` (title/description/image),
`render_meta_tags()` and `rewrite_all_meta_in_html()` (the "plugin only" and
"entire site" emitters - both must change together), `resolve_release_meta()`,
`musiclink_canonical_url()`, `get_guid_arg()`.
---

## O31. Details panel prints third-party description HTML with `wp_kses_post()` - `class`/`id` survive, so it can clobber this plugin's own JS hooks

**Status: Open** (found in the 2026-12-06 security review of Pro 1.20.42; not
yet triaged by the user).

**Severity: Low** - integrity/UI only, not XSS. Requires an attacker able to
publish or alter a release's `description` in Music Index (a third-party
feed/publisher), and the site to render that release.

**What:** `render_html()` prints the release description as
`echo wp_kses_post( wpautop( $details_text ) )` (~line 6006). Kses correctly
blocks scripts, event-handler attributes and bad `href`/`src` protocols - but
`wp-includes/kses.php` runs `$allowedposttags = array_map(
'_wp_add_global_attributes', $allowedposttags )`, which adds **`class`,
`id`, `style`, `data-*`, `aria-*`, `role`, `hidden`, `title` to every allowed
element**, and the `post` allowlist keeps `<div>`, `<span>`, `<a>`, `<img>`,
`<button>`, `<table>` and more. So description HTML can carry elements that
match this plugin's own JS selectors.

The panel sits ABOVE the app list and the modal (share row -> panel ->
`v4v-musiclink-pro-heading` -> list), so by document order an injected node
wins every first-match lookup in `inline_js()`:

- `<span class="v4v-musiclink-pro-fountain"><a href="...">` beats
  `querySelector(".v4v-musiclink-pro-fountain a")` (~3405): the real Fountain
  button silently loses its confirm-modal, and the injected anchor inherits
  the click handler.
- `<div id="v4v-musiclink-pro-fountain-modal">` beats
  `getElementById("v4v-musiclink-pro-fountain-modal")` (~3406): `modal.querySelector(".v4v-musiclink-pro-modal-ok")`
  then returns null and `okBtn.addEventListener(...)` throws a TypeError,
  aborting the rest of that block.
- `<div class="v4v-musiclink-pro">` beats `querySelector(".v4v-musiclink-pro")`
  in `logLaunch()` (~3291): that node has no `data-album`, so app-launch
  logging stops without any error - silent analytics loss.
- Injected `.v4v-musiclink-pro-search-*` nodes are what the search UI binds
  to (~3133-3142) - the search box can be wired to markup inside the panel.
- Injected `<img src>` / `<a href>` also put third-party fetches and links in
  front of every visitor who reads the blurb (privacy/markup injection).

**Why not XSS:** kses strips `on*` attributes, `wp_kses_bad_protocol()` kills
`javascript:`/`data:` in `href`/`src`, and `style` goes through
`safecss_filter_attr()`. Core source verified 2026-12-06.

**Plan sketch:**
1. Narrow the panel's allowlist - `wp_kses( wpautop( $details_text ), array( 'p'=>array(), 'br'=>array(), 'b'=>array(), 'strong'=>array(), 'i'=>array(), 'em'=>array(), 'ul'=>array(), 'ol'=>array(), 'li'=>array(), 'blockquote'=>array(), 'a'=>array('href'=>true) ) )`
   (no `class`/`id`/`style`), or simply `wp_strip_all_tags( ..., true )` for a
   prose blurb. Descriptions are plain RSS text in practice, so the loss is
   theoretical.
2. Defence in depth: scope the fountain selector to
   `.v4v-musiclink-pro-list .v4v-musiclink-pro-fountain a` and prefer
   `querySelector` on the modal over a bare `getElementById`.
3. Tests: the harnesses stub `wp_kses_post` as identity
   (`tests/test_stored_links.php`, `tests/v4vmusic_url_test.php`,
   `tests/e2e/gen_page.php`); a `wp_kses` stub is needed there, plus a D-series
   pin that a `class="v4v-musiclink-pro-fountain"` in a description does not
   survive to the panel.

**Sites:** `render_html()` (~6006), `inline_js()` (~3133, ~3291, ~3405-3450).

---

## O32. Public AJAX beacons: shared page-provenance nonces, per-IP-only budgets (analytics forgery + no aggregate cap)

**Status: Open** (found in the 2026-12-06 security review of Pro 1.20.42;
awaiting triage - the first half is a deliberate, documented design).

**Severity: Low / Informational** - abuse and availability only, no data
exposure or code execution.

**What:**
1. **Nonces are page-provenance, not identity.** For logged-out visitors
   `wp_create_nonce()` has no session token, so every anonymous visitor
   shares one nonce per 12-hour tick - fetch any page containing
   `[musiclink_pro]` and all four public endpoints
   (`ajax_search`, `ajax_log_open`, `ajax_log_app`, `ajax_mint_link`) are
   callable. This is documented in `is_rate_limited()`'s own docblock and is
   the right call for public endpoints; the consequence worth recording is
   that **the view log is forgeable**: anyone can insert rows for real
   releases at the default 30/min/IP, inflating or polluting the analytics
   the Reports tab reports.
2. **Every budget is per-`REMOTE_ADDR`** (correctly not `X-Forwarded-For`),
   but there is no site-wide aggregate bucket, so a distributed client
   multiplies upstream Music Index/Fountain traffic by its IP count. The
   caps: `resolve` 60/min, `search` 30/min, `log_open`/`log_app` 30/min
   (admin-settable to 600), `mint` 20/min, `card` 12/min.
3. **Counter state lives in transients**: on a site without an object cache
   each allowed request is a DB write (`set_transient`), so a sustained
   in-budget flood is also write amplification.

**Plan sketch (pick on request):**
- Send an `Origin`/`Referer` check in the two log beacons (`sendBeacon`
  always sends `Origin` on POST, including same-origin) - kills cross-site
  scripted spam cheaply; direct scripted forgery remains possible, which may
  be an accepted risk for a public beacon.
- Optional site-wide aggregate bucket per endpoint alongside the per-IP one
  (`is_rate_limited()` already namespaces by bucket; add a global key).
- Accept-and-document the residual is a legitimate outcome - if so, move this
  item to Closed decisions.

**Sites:** `is_rate_limited()` (~4260), `search_rate_limited()` (~4409),
`ajax_*` handlers (~611, ~656, ~1551, ~4293).

---

## O33. Hygiene backlog from the 2026-12-06 review (three informational nits)

**Status: Open** (informational; fix opportunistically, none is urgent).

1. **Unindexed lookup** - `search_fountain_link()` runs
   `SELECT * ... WHERE fountain_url = %s` (~4524) on every pasted Fountain
   share link; `fountain_url` is deliberately unindexed (see the
   `cache_row_hash()` docblock on guid index sizes). Cheap at the current
   one-row-per-release scale; add an index on `fountain_url` if the cache
   table ever grows past a few thousand rows.
2. **`.tmp` files in uploads** - `build_cards()` and `Card::font_file()`
   write `<name>.<8 hex>.tmp` into `wp-content/uploads/v4v-musiclink-pro/`
   (and `/cards/`) before `rename()`. Web-accessible for the duration of the
   write, JPEG/OTF bytes only - no execution path. Use a dot-prefixed or
   out-of-webroot temp dir if uploads are ever served unusually.
3. **No aggregate rate cap anywhere** - cross-reference O32 item 2; fixing
   it there closes this one.

---

## Closed decisions (context only - not work items; do not re-open or re-propose)

- **Pro-plugin security review, 2026-12-06 (at 1.20.42):** full re-read of
  `v4v-musiclink-pro.php` (8,345 lines) after the O30 short-link/card work and
  the 1.20.41 description panel - no critical or high findings; SQL, output
  escaping, admin authz, outbound HTTP and dangerous sinks all verified clean
  (coverage detail in the review turn). The three new items are O31 (low),
  O32 (low/info) and O33 (info).

- **Standard-plugin security review** (2026-10-06): no critical or
  high-severity findings across every surface (shortcode intake, output
  escaping, admin-post nonces/caps, REST gate, prepared SQL, fixed-host
  outbound HTTP with `redirection => 0`, no dangerous sinks). Its four
  low findings are resolved below or shipped: stored-URL fail-closed fix
  released as Resolver 1.22.30 / Pro 1.20.34 (see CHANGELOG).
- **Pro-plugin security review** (2026-10-06): full read of
  `v4v-musiclink-pro.php` at 1.20.34 - every surface verified clean except
  one low availability finding (the unbudgeted visitor-driven resolve
  path), fixed as Pro 1.20.35 (the per-IP `resolve` budget, formerly
  recorded as O25 - shipped 2026-10-11). Checked: shortcode/`$_GET`
  intake (`sanitize_text_field` + length-only `guard_guid`), output
  escaping everywhere (render HTML, search UI, social meta, document
  title, Log/Reports/Cache tables, settings fields, `textContent`-only JS
  DOM building - `innerHTML` used solely to clear), all four admin-post
  handlers nonce + `manage_options`, all three AJAX endpoints nonce-gated
  (search 30/min, beacons per-IP budgets; public-page nonces by design and
  documented), no REST routes, every `$wpdb` call prepared or static with
  whitelisted columns, outbound HTTP fixed-host with `redirection => 0`
  (MI API; fountain.fm seeds/chunks exact-host + HTTPS at ~3816-3829, 15-min
  crawl throttle; next-action tokens hex-only or `sanitize_text_field`'d, so
  no header injection), no dangerous sinks (no eval/unserialize/extract/
  file/shell), canonical/og rebuild from sanitized args only, Reports dates
  via `createFromFormat('Y-m-d')`. Pro's artwork edit branch shares the
  declined http:// art rule (see below); its admin post handlers mirror
  standard's.
- **O20 live-harness 404s** (closed 2026-10-05): duplicate of O9 - the
  `fountain_candidate_test`/`fountain_case_test` 404s are stale hardcoded
  `next-action` fixtures against fountain.fm (the originally recorded
  `api.musicindex.org` host was wrong); O9's detect-don't-embed plan is
  the work. Re-open only to triage that plan.
- **http:// artwork accepted - known issue, no current fix, closed**
  (security review finding 2, decided 2026-10-06): tightening
  `handle_update_cache_row()`'s art branch to https-only was declined -
  upstream artwork URLs can be http-only and the site cannot force https.
  Accepted impacts: strict browsers may auto-upgrade or block the art
  `<img>` (worst case: missing artwork), and an on-path attacker on the
  http hop could substitute image bytes; no script execution or session
  leakage is possible from an image, and `esc_url()` still governs what
  can be stored. Do not re-propose the https-only art rule.
- **No rate limit on standard's REST search - known issue, closed**
  (security review finding 3, decided 2026-10-06): `rest_search()` and
  its siblings are `manage_options` + nonce gated with deliberately no
  per-IP limiter (documented in the `register_rest_routes()` docblock);
  worst case is an admin generating bounded upstream MI load (3 batches
  of 100 per query, 8 hits resolved per page). Revisit only if the routes
  ever become non-admin or public, where Pro's per-IP relay limiter would
  then apply.
- **Block builder `clean_value()` strips dangerous characters from GUIDs -
  known issue, closed** (security review finding 4, decided 2026-10-06):
  the block UI deletes `"'<>&` from album/track GUID fields (defence in
  depth for the saved shortcode attribute; the server-side
  `sanitize_text_field()` + `guard_guid()` remain the authority), which
  can mangle a guid containing e.g. an apostrophe. No plugin fix: GUIDs
  should not use dangerous characters in the first place, and such guids
  should be corrected on the Music Index feed itself. Do not re-propose a
  client-side relaxation without a feed-side fix.
- **Fountain self-heal stays inline** (security review finding #5):
  declined 2026-09-24 - no refactor of the inline self-heal.
- **Telegram stale preview** (investigated 2026-09-25): phafe.com serves
  fresh, correct og: tags; the stale image is Telegram's own per-URL cache
  (no purge API). No plugin change; `?tg=1` renders a fresh variant.
- **Production "not logging launches" report** (2026-09-24): false alarm -
  logging worked; no code change resulted.
- **Double-escape Info item**: closed as part of Pro 1.20.20 - the
  canonical helper returns an unescaped URL and every consumer escapes
  exactly once (see CHANGELOG 1.20.20).
- **Security review findings #1-#4, #6-#8**: all implemented and released
  through 1.22.14 / 1.20.20 (see CHANGELOG).
- **Fountain official-API migration + spoofed-UA transparency fix**
  (offered as O10 options 2026-09-26): declined that day - user chose to
  stop after the unauthenticated probe (its record: 403 without a Bearer
  key on `/v1/search/content`). Re-requested by the user 2026-11-21 with
  p20-link-resolver's working no-key lookup as the precedent, re-picked as
  O28, and **shipped as Pro 1.20.37 (2026-11-23)**: `/v1/search/lookup` now
  runs first with the Server Action as automatic fallback, so no paid key
  was ever needed. O10 and O28 are off the work list; re-propose neither.
  (The keyed `/v1/search/content` option remains declined.)
- **O11 fix approach** (settled 2026-10-05): probe every detected
  `next-action` candidate rather than tighten the near-"search" heuristic,
  and skip O10's official API (Step 0) because O10 needs a paid key and is
  On hold - shipped as Resolver 1.22.24 / Pro 1.20.30 with a two-phase
  chunk walk (search-only delta in full, homepage's first 20 only when the
  delta is empty) so the crawl keeps its pre-fix cost. Re-propose neither
  the heuristic-only variant nor a full-window walk. (Step 0 is moot
  anyway since: the no-key official lookup shipped as Pro 1.20.37.)
- **O6 guid-keyed Fountain positive cache** (planned 2026-09-26): removed
  from the work list 2026-10-05 on user instruction; re-propose only on
  request (full plan preserved in git history).
