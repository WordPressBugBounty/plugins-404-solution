=== 404 Solution: Redirection and Page Suggestions ===
Contributors: aaron13100
Website: https://www.ajexperience.com/404-solution/
Tags: 404, redirect, 404 redirect, 301 redirect, spell check
Requires at least: 5.0
Requires PHP: 7.4
Tested up to: 7.2
Stable tag: 4.4.5
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Automatically redirect 404 errors to the right page using a 7-engine matching pipeline and spell-checking algorithm. Zero configuration required.

== Description ==

Stop losing visitors and search rankings to broken links. **404 Solution automatically redirects 404s to the right page** — not just your homepage — using a 7-engine matching pipeline that includes a spell-checking algorithm to find what visitors actually typed.

**Example:** A visitor hits `/prodcut/awesome-item` (typo). Most 404 redirect plugins send them to your homepage. 404 Solution's spell-checker finds `/product/awesome-item` and redirects them there automatically.

= Why 404 Solution Is Different =

Most redirect plugins fall into two categories: tools that require you to manually write every rule, or tools that blindly send every 404 to your homepage. 404 Solution does neither.

* **A spell-checking algorithm that actually matches typos.** Using Levenshtein distance and N-gram scoring, 404 Solution catches `/prodcut/`, `/categroy/`, and `/wooocmmerce/` and finds the real destination.
* **7 matching engines, in sequence.** Slug match → URL fix → Title keywords → Category/tag paths → Content search → Spelling similarity → Archive fallback. The first engine with a confident match wins.
* **Automatic, from day one.** Install and activate. 404 Solution starts capturing and redirecting immediately. You can tune it; you don't have to.
* **Redirect management when you need it.** Full manual redirect editor, regex support, bulk actions, and CSV/JSON import compatible with Redirection's export format.
* **Debug mode that shows its work.** Enable debug logging and see exactly which engine chose a redirect and why.
* **Built for real-world hosting.** Self-healing database tables, auto-recovery from corruption, automatic log trimming, and zero wp-admin-wide banners.
* **Ships with extras most plugins sell separately.** HTTP 410 Gone, 307/308/451 status codes, Google Search Console integration, REST API, WP-CLI support, email digest reports, and security probe detection — all free.

= Unlike plugins that blindly redirect to your homepage =

A 404-to-homepage redirect tells Google your broken URL is the same page as your homepage. That creates a soft 404 — a page Google may index as duplicate content, eroding crawl budget and ranking over time.

404 Solution redirects to the *correct* destination, or returns a proper 410 Gone when content is permanently removed. Both outcomes are better for search engines and for visitors.

When you trash or delete a published post, 404 Solution redirects its URL to the closest parent that still exists (its category, its parent page, or its post type archive) and falls back to the homepage only when there is none.

= How It Works =

1. A visitor reaches a URL that returns a 404.
2. 404 Solution runs the URL through its 7-engine pipeline.
3. Each engine tries to find a confident match above its score threshold.
4. The first engine to find a match wins. The visitor is redirected to the correct page.
5. The redirect is logged. You can review, edit, or delete it from the dashboard.

The whole process adds no perceptible latency for visitors on non-404 pages. The matching pipeline only runs when a genuine 404 occurs.

= Key Features =

**Intelligent Automatic Matching**

* 7-engine matching pipeline (slug, URL fix, title, category/tag, content, spelling, archive)
* Levenshtein distance + N-gram scoring catches genuine typos
* Per-engine confidence thresholds — tune aggressiveness per engine
* Conditional engine groups — override the matching strategy for specific URL patterns
* Slug-change auto-detection — redirects created automatically when you rename a post
* Trash/deletion monitoring: a trashed or deleted post's URL redirects to its closest parent (category, parent page or post type archive)

**Redirect Management**

* Manual redirect editor with bulk actions
* Full regular expression support
* Conditional redirects: match on login status, user role, referrer, user agent, IP range or HTTP header, combined with AND/OR
* Scheduled redirects with optional start and end dates
* CSV and JSON import/export (compatible with Redirection plugin format)
* .htaccess and Nginx server-level export
* Per-post and per-term exclusion via meta box
* HTTP status codes: 301, 302, 307 (method-preserving temporary), 308 (method-preserving permanent), 410 Gone, 451 Unavailable For Legal Reasons, and Meta Refresh
* Visitor IP addresses are replaced with a keyed hash by default. Turn on "Log raw IPs" to store full addresses.

**404 Monitoring and Logging**

* Captures every 404 hit with referrer, user agent, and timestamp
* Automatic log trimming with configurable disk usage limits
* Security monitoring — flags vulnerability scanner probes (.env, /wp-config.php, phpMyAdmin, etc.)

**Reporting and Diagnostics**

* Stats dashboard with traffic trend charts (404s, redirects, captures over time)
* Email digest reports
* Debug logging — see which engine fired and why
* Google Search Console search analytics in your WordPress admin
* Internal link scanner to find broken links before visitors do

**Developer and Integrator Tools**

* REST API for redirect management
* WP-CLI subcommands (list, create, delete, import, export)
* Scheduled maintenance cron
* Full WordPress Multisite support

**Compatibility**

* WooCommerce (products, variations, categories, custom URLs)
* Yoast SEO, Rank Math
* WPML, Polylang, TranslatePress
* Easy Digital Downloads
* All custom post types and custom taxonomies

= Perfect For =

* **eCommerce sites** (WooCommerce, EDD) with changing product URLs
* **Content sites** with evolving permalink structures
* **Migrated sites** where old URLs need to map to new content
* **Large sites** with thousands of pages where manual redirects are impractical

== Installation ==

1. Unzip the files and upload the contents to `/wp-content/plugins/`.
2. Activate the plugin.
3. Use the `Settings -> 404 Solution` options page to set the options.

== Frequently Asked Questions ==

= How is this different from the Redirection plugin? =

Redirection is a manual redirect manager — you write the rules, it applies them. That is useful when you know in advance which URLs will break. 404 Solution handles the URLs you don't know about: it automatically finds the right destination using a 7-engine matching pipeline and a spell-checking algorithm.

**Example:** If a visitor types `/prodcut/awesome-item`, Redirection does nothing unless you manually created that specific rule. 404 Solution finds `/product/awesome-item` automatically.

The two plugins are complementary. Many sites run both: Redirection for planned migrations and 404 Solution for everything else.

= How is this different from 404 to 301? =

404 to 301 sends every 404 that has no custom rule to one fallback destination (usually the homepage). 404 Solution finds the actual page the visitor was looking for. Sending visitors to your homepage is poor UX and can create soft 404 problems in Google Search Console.

= How is this different from WP 404 Auto Redirect to Similar Post? =

WP 404 Auto Redirect uses keyword matching, which works when the URL contains recognizable words from a post title. It fails on character-level typos — a URL like `/prodcut/` has no keyword that matches "product."

404 Solution adds Levenshtein spell-checking, which catches transpositions and typos regardless of whether the keywords match. It also includes: full 404 logging, manual redirect management, CSV import/export, 410/451 status codes, keyed IP hashing, debug logging, REST API, and WP-CLI support.

= What HTTP status codes are supported? =

**301** (permanent redirect), **302** (temporary redirect), **307** (temporary, method-preserving), **308** (permanent, method-preserving), **410 Gone** (correct response for permanently deleted content — better for SEO than a 301 to homepage), **451 Unavailable For Legal Reasons**, and **Meta Refresh** (client-side HTML redirect).

Using 410 instead of redirecting deleted content to your homepage produces better results in Google Search Console and prevents soft-404 indexing.

= Will this slow down my site? =

No. The matching pipeline only runs when a genuine 404 occurs — normal page loads are unaffected. For large sites, 404 Solution uses N-gram indexing and caching tables to keep matching fast. Once a redirect is established, subsequent hits are served from the redirect table directly, bypassing the pipeline.

= Does it work with WooCommerce? =

Yes. 404 Solution indexes WooCommerce products, product variations, product categories, and tags. When a product URL changes or a product is deleted, the appropriate redirect is created automatically.

= What happens when a redirect destination is deleted? =

404 Solution detects when a destination post is trashed or deleted and flags the redirect. Redirects pointing to deleted content are highlighted in the redirect table so nothing slips through unnoticed. The daily maintenance cron automatically removes orphaned auto-redirects.

= Can I import redirects from another plugin? =

Yes. 404 Solution imports CSV and JSON in the Redirection plugin's export format. It can also directly import from Rank Math, Yoast SEO, AIOSEO, and Safe Redirect Manager's database tables from the Tools tab.

= How does 404 Solution handle visitor IP addresses? =

By default, 404 Solution records a 16-character keyed hash in place of each visitor IP address in its logs. Each WordPress site has its own secret key, stored in the site's options separately from the logs. The hash contains no readable part of the address. The same address produces the same value, which lets the plugin count distinct visitors. Daily maintenance converts older log entries that kept part of the address readable. These records are pseudonymised personal data. If you enable "Log raw IPs" in the advanced logging settings, the plugin stores full addresses. You can set log retention limits.

Error reports and usage stats are off by default. Deactivation feedback and support requests are sent only when you submit them. See the Privacy section for report retention, access and deletion, and Google Search Console.

= Does it support regex? =

Yes. Manual redirect rules support full regular expression syntax for source URLs.
Capture-group replacements can use either full HTTP(S) destination URLs or site-relative paths such as `/archive/$1`.

= Does it work with WPML, Polylang, or TranslatePress? =

Yes. 404 Solution detects the active language from the multilingual plugin's API and resolves redirect destinations to the correct translated version automatically.

= Can I use WP-CLI to manage redirects? =

Yes. 404 Solution includes WP-CLI subcommands for listing, creating, deleting, importing, and exporting redirects — useful for scripted migrations and DevOps workflows.

= Does it work after a site migration? =

Yes. 404 Solution is ideal for site migrations: slug-change auto-detection, URL typo correction (strips `.html`, `.php`, `.asp`), hierarchical category path resolution, and regex redirects for bulk pattern changes.

= Can I redirect all 404s to a specific page? =

Yes. Go to **Settings → 404 Solution → Redirect all unhandled 404s to** and select your preferred fallback page.

= How do I manage log files and disk usage? =

Log cleanup is automatic. Configure maximum log size under **Options → General Settings → Maximum log table size**. You can also manually clear logs from the Logs page.

= What happens when I uninstall 404 Solution? =

By default, uninstall keeps your redirects and 404 logs so a later reinstall can reuse them. Rebuildable cache tables are removed. Plugin options are removed; `abj404_schema_high_water` is kept when any plugin tables remain so a downgrade does not discard columns created by a newer build. The schema marker is removed when all plugin tables are deleted.

The `uploads/temp_abj404_solution` directory is intentionally retained because it may contain existing diagnostic logs and CSV exports. Save any files you need, then remove that directory manually if you want a complete filesystem cleanup.

= Can I exclude certain URLs from being processed? =

Yes. Use **Options → Advanced Settings → Files and Folders Ignore Strings** to add paths to ignore. Per-post and per-term exclusion is also available via the edit screen checkbox.

Settings textareas save punctuation such as `&`, `<`, and `>` as typed and normalize line endings to LF. Existing entity spellings such as `&amp;` are read as literal text. If an earlier version altered a pattern, edit the field and save the intended value.

= How do I exclude a specific post or page? =

Edit the post/page and check the "Exclude from 404 Solution redirects" checkbox in the sidebar. Category and tag terms can also be excluded via term meta on the edit screen.

= Have you written any other programs? =

Check out [AJ Experience](https://www.ajexperience.com/) for other useful tools and resources.

== Privacy ==

Our reports server is hosted by Hetzner Online in Nuremberg, Germany, where it processes and stores reports. Requests pass through Cloudflare. The server records the sender's IP address with each report. Every night at 03:00 UTC, the server deletes reports older than 120 days. Deleted reports can remain in backups for up to five weeks.

Review feedback is sent by email. Deactivation feedback, error reports, and support requests can also be sent by email if delivery to the reports server fails. Our support mailbox receives email through Amazon Web Services in Ireland and keeps it until deleted.

For reports on our server, use **Download my data** or **Delete my data** under **Your Diagnostic Data** in the plugin's **Options** tab when those controls are available. To ask for a copy or deletion of reports or feedback, use the [contact form](https://forethought-studio.com/contact.html) and include your site's address.

If you connect Google Search Console, 404 Solution reads search analytics for the connected property and shows them in your WordPress admin. To look them up, it sends Google the addresses of up to 500 recently logged requests on your site. The results stay on your site in the WordPress database or its configured cache. With one-click connection, the plugin developer's authorization service exchanges the sign-in code and refresh token with Google and returns tokens to your site. The service does not store tokens or Search Console data. Disconnecting removes the stored tokens from your site.

== Source and Licences ==

The plugin ZIP contains the complete readable PHP, JavaScript and CSS for `forethought/wp-plugin-shared` in `includes/vendor-prefixed/forethought/wp-plugin-shared/lib/`. The `dist.reference` for that package in `includes/vendor-prefixed/composer/installed.json` identifies the exact source revision.

The production build stages the shared package's `composer.json` and `lib/` from that revision and runs `composer install --no-dev`. Then `wp-plugin-prefix` runs Strauss 0.32.0 with the settings below and copies only `lib/` from this package. [Strauss source](https://github.com/BrianHenryIE/strauss/tree/def485f4b00c34ca3ee1c3c5cba93a077282804d)

* `namespace_prefix` is `ABJ_404_Solution_Vendor\`.
* `classmap_prefix` is `ABJ_404_Solution_Vendor_`.
* `target_directory` is `includes/vendor-prefixed`.

404 Solution is licensed under GPL-3.0-or-later. The shared runtime's `lib/` is licensed under GPL-2.0-or-later. Its copyright notice and licence text are in `includes/vendor-prefixed/forethought/wp-plugin-shared/lib/LICENSE.txt`. Chart.js and its bundled `@kurkle/color` code carry their MIT licence notices in `includes/js/lib/chart.umd.min.js`.

== Screenshots ==

1. **Redirect Dashboard** — Active redirects with color-coded status badges (301, 302, 307, 308, 410, 451), match confidence scores, and engine names. Filter by manual, automatic, or regex. Sort by any column.
2. **Statistics** — Summary cards for redirects, captured URLs, and daily stats. Match confidence donut chart and 30/90-day trend analytics for 404 hits.
3. **Debug Log** — Real-time debug output showing engine processing, spell-check scoring, candidate evaluation, and redirect decisions for every 404 request.
4. **Captured 404s** — Every unhandled 404 logged with URL, hit count, first-seen and last-seen timestamps. Filter by captured, ignored, or later status.
5. **Settings** — Configure automatic redirect behavior, custom 404 page, auto-deletion rules, default redirect type, and notification preferences.
6. **Email Digest** — Weekly HTML email summarizing captured 404s, resolution rate, and a ranked table of top 404 URLs with color-coded hit badges.

== Changelog ==

= Version 4.4.5 (December 29, 2026) =

**Bug Fixes**

* Fixed a critical error on Duplicator's screens, which could keep them from opening while 404 Solution 4.4.4 was active.

= Version 4.4.4 (December 16, 2026) =

**Bug Fixes**

* Fixed errors in requests that overlap plugin updates and restored normal page output after the updater runs.
* Fixed file-opening errors during upgrades, debug log viewing and CSV imports and exports on hosts that disable PHP's `fopen`.
* Fixed older debug logs and archives getting stuck in their previous folder on hosts that disallow hard links. Maintenance can now move them to the plugin's uploads folder.
* Saved manual redirects using default or exact query matching now also match when differently named parameters arrive in a different order. The match still respects the order of repeated values for the same parameter.
* Redirect downloads now report incomplete CSV writes, early output that blocks the download, and database failures when generating server rules. Netlify, Cloudflare and Vercel exports report how many regex redirects they skipped.
* Fixed filtered admin lists that left later pages inaccessible and saved date sort directions that reset.
* Fixed category, tag and archive matching that ignored some saved settings. Old permalink matching now respects an empty list of recognized post types.
* Fixed due jobs failing to run with WordPress's alternate cron enabled, and maintenance recovery missing an unfinished pass.
* Search Console keeps the last successful report if a new fetch is incomplete. An unusable renewal response shows the cause and preserves the saved connection.
* Prevented duplicate digest emails when multiple requests start the same scheduled send.
* Fixed cases where overlapping requests could drop an export notice, interrupt redirect suggestions, or incorrectly report that deactivation preferences failed to save.
* Fixed delegated plugin access for logins with capital letters and Redirectioner imports on databases with case-sensitive table names.

**Improvements**

* Reduced the work 404 Solution does on WordPress requests unrelated to the plugin.
* Improved compatibility with older MySQL and MariaDB versions when indexing published content and rebuilding the permalink cache.
* Improved text contrast in dark WordPress admin color schemes.
* Automatic diagnostic reports retain the last recorded step after an interruption. Diagnostic logs and reports redact more sensitive details.
* Clarified that deleting diagnostic data removes reports from the active database. The site registration URL stays on the server, and deleted reports can remain in nightly backups for up to five weeks.

* Visitor logs now store a keyed pseudonym by default. Daily maintenance converts older entries that kept a readable part of the address. Entries stored with "Log raw IPs" keep the full address.

= Version 4.4.3 (December 3, 2026) =

**Bug Fixes**

* Fixed unchecking "Collect incoming 404 URLs" not stopping the recording of 404 URLs on sites that use a custom 404 page or the plugin's suggestions page.
* Fixed settings that were saved but not obeyed: the "Files and Folders Ignore" list did not apply in the site root, to its default entries, or when set outside the settings form, "Do Not Log" user agents were still logged, and ignored folders and internal user agents were still redirected by pattern rules when the plugin is set to redirect all requests.
* Fixed the simple settings form erasing the excluded pages and the dark mode choice, apostrophes and backslashes being altered in saved settings, and a refused save still changing the digest schedule.
* Fixed changes to excluded pages, post types and taxonomies not refreshing the cached suggestions, and a missing minimum score for automatic redirects being treated as 0 instead of the default of 90.
* Fixed a redirect saved with capital letters only working in that exact spelling, including on case-sensitive databases. Fixed /page and /page/ being treated as different addresses when capturing, importing, and adding redirects through the REST API or WP-CLI.
* Fixed pattern redirects ignoring their Active From and Until dates and conditions and adding the query string twice. Fixed a destination with its own query string or #fragment being broken by the visitor's query string, and a comment page number being glued onto a destination without a trailing slash.
* Prevented unsupported redirect codes such as 999 from being saved, kept a trashed redirect in the trash when it is edited, and fixed deleted redirects leaving conditions behind that a new redirect could inherit.
* Fixed one visit to a missing URL writing two rows to the Logs page, and doubling its hits, when a custom 404 page, the homepage or the suggestions page was set.
* Fixed CSV import skipping a URL that was only a recorded 404, and reporting the wrong number of overwritten redirects.
* Fixed "Default 404 Page" rules, and 410 and 451 rules made with WP-CLI, not taking effect.
* Fixed the suggestions on the 404 page and the automatic redirect disagreeing about categories and tags, and similar pages being missed on large sites because only a sample of the page index was scored.
* Fixed a path segment, a junk-URL pattern or an administrator login that is exactly 0 being dropped as empty, and bot and spam cleanup skipping stale captured URLs when its pattern list was empty.
* Fixed Clear Spelling Cache and wp abj404 flush-cache saying they succeeded when the database refused, and a failed table repair hiding the database's own error. Fixed a crashed plugin table not being repaired when the error first showed in a background read, and a database repair retrying forever on sites with two user logins that differ only in letter case.
* Fixed Empty Trash, the Tools purge and wp abj404 purge captured being cut off by host statement time limits on large sites. They now work in batches, report progress, and keep the Captured count correct.
* Fixed the redirect tester (the REST test route and wp abj404 test) answering differently from a real visit. It now follows the same steps a visit does, including the ignore list, the canonical redirect, automatic redirects, WordPress's own guess, the 404 page and a redirect refused as a loop, it works when no Host header is sent, and it changes nothing on the site.
* Fixed a Search Console domain property (sc-domain:) being blanked when saved.
* Fixed the deactivation survey's technical details box being ticked by default, and the site address reaching the report server when diagnostics were declined.
* Fixed uninstalling the plugin deleting data that still belongs to older Link Rot Repair installs or to a second installed copy of 404 Solution.
* Prevented the plugin from slowing WordPress's own list screens with background checks and permission checks.
* Fixed small admin problems: a parser error or empty response when the data contained invalid UTF-8, the captured-404 count badge appearing on core Settings instead of the plugin's own menu entry, the Statistics page staying on "Loading" the first time it was opened after an update, and untranslated step labels on the Logs page along with the French word for "Captured".
* Fixed problems on unusual hosts: lock checks reading from a replica with HyperDB or LudicrousDB, settings and version writes being refused on hosts that add a trace comment to SQL, and PHP warnings where functions such as getenv are disabled.

**Improvements**

* Made 404 responses faster on large sites.
* On large sites, upgrade steps and daily maintenance now work in small batches that shrink after a slow database statement, rebuilding the hit totals is no longer cut off after four seconds, and converting tables no longer happens while the upgrade page loads.
* The Statistics page has a new layout with ring charts, and the Trend chart marks the day under the pointer.
* Files the plugin writes now go only to its own protected folder inside the uploads folder.
* Added compatibility with PHP 8.6.
* Clarified the help text for "Create redirect when a page is trashed or deleted", and renamed one settings heading to "Do Not Capture".
* Slug changes now follow the global redirect setting. Post exclusions are still available in the block and Classic editors.

= Version 4.4.2 (November 19, 2026) =

**Bug Fixes**

* Fixed overdue daily maintenance staying stalled when scheduled jobs did not run. Cleanup can resume from plugin admin pages. Public visits can start background recovery after 48 hours without a completed run and continue unfinished maintenance on later visits.
* Fixed log cleanup leaving excessive database disk usage after deleting old entries. Cleanup now uses current allocation data, avoids unnecessary deletion of recent entries, and retries failed table rebuilds.
* Prevented repeated failed maintenance attempts from running on every page visit when reducing the batch cannot resolve the failure.
* Prevented maintenance from processing large category, tag, rate-limit and internal-link collections in a single request.
* Prevented malformed cached settings from interrupting maintenance.
* Fixed 404 requests not being logged when automatic redirect creation was disabled.
* Corrected redirect hit counts after URL changes and while log summaries rebuild during ongoing traffic.
* Fixed errors when requests from an older plugin version were still running during an update, including non-ASCII redirect lookups on legacy database connections.
* Prevented suggestion-index rebuilds from skipping remaining content when posts are deleted during a rebuild.
* Fixed large settings saves being rejected, which could leave upgrade steps unfinished.
* Kept redirect and log queries working when database indexes are disabled.
* Prevented concurrent multisite activation and upgrade jobs from overwriting their progress.
* Fixed weekly diagnostic reports not starting on some installations.
* Fixed the Save button on the Options page doing nothing when the hidden custom 404 page picker was empty, for example after the selected page was deleted.
* Fixed table sort and rows-per-page changes, and automatic corrections after the plugin's 404 page is deleted or recreated, overwriting settings saved at the same moment in another tab or by another administrator.

**Improvements**

* Maintenance now catches up sooner by completing several steps per run and resuming pending cache updates without cron.
* Improved large-site cleanup and statistics updates, including smaller deletion batches after database timeouts and recovery from lock conflicts.
* Added maintenance progress and table-rebuild outcomes to support reports.

= Version 4.4.1 (November 8, 2026) =

**Bug Fixes**

* Fixed external redirect destinations being saved with "&" changed to "`&#038;`", which broke every query parameter after the first one, such as UTM tracking tags. Redirects already affected are repaired automatically during the update.
* Fixed percent-encoded characters in external redirect destinations and in the custom 404 page address being decoded or removed when saved. Destinations are now stored and used exactly as entered.

= Version 4.4.0 (November 5, 2026) =

**New Features**

* Added redirect options for matching query strings and passing or discarding query parameters. These options are included in CSV imports and exports.
* Added a 404 Suggestions block for the WordPress editor and first-run setup for displaying similar pages, with improved keyboard and screen-reader support.

**Bug Fixes**

* Stopped tracking parameters, such as UTM tags, from creating duplicate automatic redirects.
* Preserved redirects after page and category URL changes, including changes affecting child pages, and improved redirect-loop prevention.
* Fixed cached 404 pages hiding new redirects by clearing affected entries in W3 Total Cache, WP Super Cache and LiteSpeed Cache.
* Fixed the blank Match Confidence chart and corrected email digest dates to use the site's timezone.
* Fixed errors during plugin updates when older requests were still running.
* Kept the redirect tables available when the database temporarily refuses writes.
* Corrected multisite uninstall cleanup to respect each site's saved data-retention choices.

**Improvements**

* Improved table loading and pagination on large sites, corrected URL searches containing punctuation, and moved statistics refresh work into the background.
* Improved recovery of unfinished upgrades and background rebuilds when WordPress scheduled tasks are stalled.

= Version 4.3.6 (September 29, 2026) =

**Bug Fixes**

* Fixed fatal "Maximum execution time exceeded" errors on sites with many pages, where suggestion matching kept working after the host's PHP time limit was nearly used up. Matching now runs against a time budget for the request and, when it runs out, serves the plain 404 the visitor was already getting instead of finishing the search.
* Fixed automatic redirects to a WooCommerce product category, or to a term of another category-like taxonomy, never being saved. The matching engine found these terms, but the check that an automatic redirect's destination exists looked for them only among post categories, so it rejected them and every later visit to the same broken URL ran the whole matching pipeline again.
* Fixed a fatal out-of-memory error when the debug log folder could not be created (an unwritable uploads folder, or a file sitting where the folder should be). Writing the warning about the missing folder tried to create the folder again, and so on without end.
* Fixed the Add Redirect form and CSV import reporting success when nothing was saved. A redirect that failed to save now says so, with the cause, and CSV rows that failed are counted as invalid instead of imported. A failed save of a regex redirect is reported as a save failure rather than as an invalid pattern.
* Fixed pages that show suggestions running the suggestion search for every 404, including scanner and bot visits that never read the result. The search now runs only when a real visitor's page asks for it, which cuts the extra WordPress requests and CPU a scanner probing many paths used to cause.
* Fixed the suggestions link on a custom 404 page showing a permanent loading state for visitors without JavaScript. It now offers a working link. The `abj404_suggest` opt-in is also no longer carried onto suggestion links or redirect destinations.
* Fixed the "hits" totals on the Page Redirects screen never finishing on sites where WP-Cron does not run (a blocked `wp-cron.php` or `DISABLE_WP_CRON`). The totals now complete without cron.
* Fixed an internal lock that the database refused to release (for example after a deadlock) staying behind for days and then being logged as a "Forcibly removed synchronization" error. The release is now retried, and a lock that is reclaimed is reported once and as a recovery rather than as an error.
* Fixed a harmless failure to store a temporary suggestions value being logged as a storage error.
* Fixed the time-limit report bars using fixed grey colors that ignored the admin color scheme.
* Fixed three hits-rollup notices that were not translatable.
* Fixed the Statistics trend chart showing an empty chart, as if there were no data, when its database query failed. It now reports the failure.
* Fixed users listed in the "Plugin Admin Users" setting being refused access to the plugin's admin pages ("Sorry, you are not allowed to access this page") unless they were already site administrators. The permission that lets them in was only switched on along a startup path normal page loads no longer take.

**Improvements**

* When a published post is trashed or deleted with "Create redirect when a page is trashed or deleted" enabled, its old URL now redirects to the closest parent that still exists instead of to the homepage: the post's primary category (as set in Yoast SEO or Rank Math, otherwise the category WordPress uses in its permalink), the nearest published parent page, or the post type archive, in that order. The homepage is used only when none of these exists. A mass redirect to the homepage is what Google reports as a soft 404. The category default ("Uncategorized") and archives that would be left empty are skipped, and the redirect's reason records which parent was chosen, for example "post trashed: parent category". Custom taxonomies such as WooCommerce product categories work the same way.
* Faster admin page loads: settings are read without building the plugin's full service graph, and one unused lookup was removed from the admin theme stylesheet hook.
* Better support reports when something goes wrong. Reports now include where a request's time went (a per-request phase timeline, including when PHP's time limit fires inside 404 Solution), CPU time and the running hook stack for fatal errors, and a short, redacted excerpt of a response that was not valid JSON, so an unexpected answer from a host or firewall can be identified. Failures in the plugin's admin screens now keep the HTTP status and the start of the response in the browser console instead of a generic message, and failures the plugin catches are recorded in its log even when debug logging is off. Nothing is sent anywhere unless you choose to send a report.

= Version 4.3.5 (August 30, 2026) =

**Bug Fixes**

* Fixed hosts with disabled PHP functions receiving repeated error-log entries during admin requests and a fatal error when opening Statistics. The plugin now checks whether each required PHP function is callable before using it and safely degrades when the host removes it.

**Improvements**

* Runtime diagnostics now report the plugin functions that are actually unavailable, including functions missing with an extension or host policy, instead of relying only on the `disable_functions` setting.

= Version 4.3.4 (August 20, 2026) =

**Bug Fixes**

* Fixed concurrent diagnostic writers being able to discard the newest retained journal generation. A writer whose file had already been rotated could retain its old near-limit size and mistakenly rotate a much smaller live file; destructive rotation now revalidates that the writer still owns the live path before renaming or deleting any journal.
* Fixed sites with more than 51 active regex redirects evaluating only the 51 oldest rules. The cache safety check used a 51-row query to decide whether the result was small enough to cache, but when it found more rules it kept using that same limited query instead of continuing through the table. Newer regex redirects therefore stayed at "Never Used" and matching requests fell through to the 404 page. Regex rules are now read completely in bounded batches, preserving their existing oldest-first precedence without imposing a matching limit.
* Fixed a fatal error on the plugin's own Page Redirects and Captured 404s screens for sites running WordPress 5.0, 5.1 or 5.2. The plugin supports WordPress 5.0 and above, but eight places that render a date called a WordPress function that only arrived in 5.3, so those screens died with "Call to undefined function wp_date()" instead of rendering.
* Fixed a redirect loop in which a request was answered with a redirect back to that same request. When a 404's destination was the home page and the request carried a query string such as `?page=1`, the destination was rebuilt into the original URL, so a browser or crawler looped until it gave up. Every hop was counted as another 404 hit, and one site recorded 3,892 hits on a single row this way. The home destination now resolves to the home page's own path, and no redirect is sent when the destination is the request being answered.
* Fixed a fatal error during a plugin update, when a request that started under the old version was still running as WordPress replaced the plugin files. The plugin now notices its own files changed mid-request and re-reads its class list, instead of looking up the new files through the previous version's list and failing with "Class ABJ_404_Solution_... not found".
* Fixed the Confidence column on the Captured 404s tab reading as a dash for every row on every install. The match score was worked out when the 404 was captured and then thrown away, so the column, its tooltip and the two indexes that exist to sort by it had no value to work with. Captured 404s now record the score of their closest match.
* Fixed apostrophes and quotes being stored with a backslash in front of them, so text typed as "didn't" was saved as "didn\'t". This affected support and uninstall feedback and other text saved from the admin screens. The redirect destination and 404 log search boxes had the same problem, so searching for a term containing an apostrophe matched nothing.
* Fixed the plugin emailing "Failed to schedule cron hook" reports for scheduling requests that had not failed. WordPress refuses a request when an equivalent scheduled task already exists, and reports that the task list "could not be saved" when the list is written with no change; both are normal outcomes that mean the task is scheduled. One site received 18 copies of the same message, 14 of them inside one second.
* Fixed the reverse scheduled-task check: a failed recurring schedule could be reported as successful when a different occurrence of the same task already existed. Exact schedule and removal checks now require the requested timestamp, and malformed WordPress cron responses are logged with their original context instead of being treated as success.
* Fixed two simultaneous requests being able to schedule separate links in the permalink-cache background chain. The existing hook-wide check stopped a later request from restarting an already-visible chain, but the check and cron write were separate, so racing requests could both observe an empty store and queue events with different arguments. Scheduling that chain is now serialized by an expiring database claim, and the claim holder refreshes WordPress's process-local cron cache before deciding, preserving the chain's execution limit without leaving a permanent lock if a request dies.
* Fixed canonical pagination handling terminating the request and recording a successful hit after WordPress rejected the redirect. A rejected redirect now keeps normal 404 handling active and records the destination, status and source in the debug log. Its captured evidence row is now inserted only when the source is absent, inside a serializable database transaction that prevents two simultaneous requests from both inserting it, and duplicate cleanup preserves a user-authored redirect over newer captured evidence.
* Fixed schema checks, database upgrades and internal database lock rows being able to wait effectively forever behind another connection's schema change. Metadata-lock waits for those operations are now bounded, the site's previous database-session setting is restored afterward, and the original database error remains available in the debug log.
* Fixed database index repair retrying an `ALTER TABLE` after failures that removing the optional online-DDL clauses could not cure, such as permission or storage errors. The bare fallback now runs only when the database specifically rejects `ALGORITHM=INPLACE` or `LOCK=NONE`.
* Fixed the plugin retrying forever when WordPress refused to remove one of its scheduled tasks. Nothing in the retry could make progress, so a deactivation or cleanup request kept asking until the server's time limit killed it. Security and scheduled-task manager plugins can refuse the removal, which is what made this reachable.
* Fixed a code path that could wait for one of the plugin's internal locks with no time limit at all. On a read-only database replica, a full disk, or an unwritable uploads directory the wait could never succeed, so the request slept and retried until the server's time limit killed it.
* Fixed the same internal lock being granted to two requests at once on sites with no persistent object cache. Ownership was decided by writing a value and reading it back, but WordPress answered the read from its own in-memory copy, so each competing request read back its own write and concluded it had won. Two database upgrades were seen starting in the same second on one site.
* Fixed two simultaneous requests entering the same database upgrade and the losing one reporting the winner's success as a string of errors, including a second change that could not succeed because the change it asked for had already been made.
* Fixed "COLLATION 'latin1_swedish_ci' is not valid for CHARACTER SET 'utf8mb4'" database errors repeating every few seconds on sites whose database settings still name a latin1 collation. The permalink cache never refreshed on those sites and the published-content lookup returned nothing.
* Fixed "Illegal mix of collations" errors when the plugin compared its own log rows against WordPress's posts table on sites where the two tables were created with different collations. The comparison returned no rows rather than failing visibly, so the check that depends on it silently found nothing.
* Fixed the plugin repeatedly trying to add a column named "using" of type "btree" to its redirects table, and logging the resulting database error, on sites where an index definition ended in USING BTREE. The error was logged three times per upgrade and three more times per scheduled run, indefinitely.
* Fixed the plugin rewriting a database table that was already correct. A table's character set was read from the first column that named one rather than from the table's own settings, so a correctly configured table could be read as out of date and converted when nothing had drifted.
* Fixed one of the plugin's index repairs naming a column without first checking that the column exists. That repair removes and re-adds an index in a single statement, so a database server that applied only half of it could leave the log table with neither index.

**Improvements**

* The Simple Mode setting for automatic redirects now says what the match score has to reach and where to change it, instead of only saying that a good match is required. It names the score actually in force on the site rather than the shipped default.
* The page that offers suggestions for a 404 now explains, to administrators only, what the number beside each suggestion means, what the current bar for an automatic redirect is, and the two ways to act on it: redirect that URL, or change the bar.

**Internationalization**

* Completed the translations for every language the plugin ships. 80 entries in Swedish and 846 across the other catalogs were still being shown in English; each is now translated, or marked to record that the English word is the right one in that language.
* The support request dialog, the confidence chart on the stats screen and the plugin migration tool now have translations. Their text previously rendered in English in every language, no matter how complete that language's translation was.
* Restored accented characters in seven Latin-script translations where entries had been typed without them.

