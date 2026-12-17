=== LinkFerry Redirects ===
Contributors: siaccslv
Tags: redirect, 301, 410, 404, regex
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.1.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Redirect old addresses with 301, 302, 307 or 410, even while the old page exists, and clear its cached copy for single-address rules.

== Description ==

LinkFerry Redirects sends visitors from an old address to a new one. It works for pages that are already gone and for pages that still exist, so you can move people to a new page before you delete the old one.

Most redirect plugins leave page caching to you. A cached copy of the old page is served without WordPress running at all, so a new redirect seems not to work until the cache expires. When a rule for a single address is added, changed, switched on or off, or deleted, LinkFerry clears that address from LiteSpeed Cache, WP Super Cache and W3 Total Cache. Pattern rules cover addresses that cannot be listed, so after adding or changing a pattern you clear your page cache once yourself. The redirect itself is kept out of every cache, browsers included, so switching a rule off works at once.

What the plugin does:

* **Exact addresses.** Each rule sends one path, such as /old-page/, to a path on your site or a full address on any site. Case, a trailing slash and percent-encoding do not matter, so /Old-Page and /old-page/ are the same rule, and addresses with non-English letters work as typed.
* **Patterns.** A rule can match a pattern instead of one address, such as ^/old-blog/(.*) sent to /blog/$1, so a whole section moves with one rule. See the FAQ for how patterns are matched.
* **301, 302, 307 and 410.** Permanent and temporary redirects, and 410 Gone for a page that has no replacement. A 410 shows your theme's normal not-found page.
* **Query strings handled on purpose.** By default a rule matches the path and passes the visitor's query on, so campaign tags such as utm_source reach the new page. A rule can instead match one exact query, such as /old/?id=5, with the parameters in any order.
* **No loops.** A rule that would send visitors round in a circle cannot be saved or switched on, however many rules the circle passes through. A rule whose new address is redirected again is saved with a warning, since every extra step slows visitors down. A pattern whose new address uses $1 to $9 cannot be checked ahead of time, so it is saved with a warning and visitors are never sent to an address the same pattern matches.
* **Hits.** Each rule counts its redirects and remembers the last one.
* **404 log, off until you switch it on.** Lists the addresses visitors asked for that do not exist, with how often and when last, and a link to make a redirect from each. It stores no visitor data.
* **Pages that move.** When a published page is renamed or moved under another parent, the old address of the page and of its sub-pages is redirected automatically. WordPress does this for posts but not for pages.
* **Import and export.** Add many rules at once from a CSV file, checked as a whole: if any row has a problem, nothing is imported and every problem is listed with its line. Export all rules to CSV.
* **Fast on every page.** One indexed database lookup per front-end request, and none at all while no rule is switched on. While patterns are switched on, a request that no single-address rule matches also reads the patterns, which a persistent object cache keeps in memory. WordPress admin, the login page and the REST API are never redirected.

Page caches cleared automatically for rules of single addresses: LiteSpeed Cache, WP Super Cache and W3 Total Cache. Other caches can listen to the `linkferry_purge_urls` action.

= For developers =

* `linkferry_purge_urls` (action): fires with the absolute URLs to drop from page caches after rules for single addresses change.
* `linkferry_active_caches` (filter): names of the caches cleared, shown in the notice after a save.
* `linkferry_count_hits` (filter): return false to stop counting hits, which saves one database write per redirect.
* `linkferry_auto_redirects` (filter): return false to stop redirects being added when a page's address changes.
* `linkferry_capability` (filter): the capability needed to manage rules, manage_options by default.
* WP-CLI: `wp linkferry list`, `wp linkferry import <file>`, `wp linkferry export [<file>]`, and `wp linkferry enable`, `disable` or `delete` with one or more rule IDs from the list. They run the same loop checks and cache clearing as the Tools, Redirects screen.

== Installation ==

1. Install and activate the plugin.
2. Go to Tools, Redirects and add a rule, or import a CSV file.

== Frequently Asked Questions ==

= What goes in the CSV file? =

A first row naming the columns, then one rule per row. The columns are source, target, code, query, type, enabled and note, in any order. Only source is required: code defaults to 301, query to pass, type to exact (write regex for a pattern) and enabled to yes. Commas and semicolons both work as separators. An export has the same columns plus hits and the last hit time, which an import ignores.

= Does a redirect work while the old page still exists? =

Yes. The rule is checked before WordPress looks the page up, so the old page can stay published, as a fallback or until you are ready to delete it.

= My cache plugin is not listed. Will a redirect still work? =

It works as soon as the cache no longer holds the old page. Clear that page from your cache after adding a rule, or ask the cache's author to listen to the `linkferry_purge_urls` action.

= Can I manage rules from the command line? =

Yes, with WP-CLI. `wp linkferry list` shows every rule with its ID. `wp linkferry import <file>` adds rules from a CSV file and `wp linkferry export [<file>]` writes them all out in the same columns as the export on the Tools, Redirects screen. `wp linkferry enable`, `wp linkferry disable` and `wp linkferry delete` take one or more rule IDs. Every command checks for loops and clears page caches like the screen does, and an ID that does not exist stops the command before anything changes.

= Why do browsers not remember a permanent redirect? =

Every redirect is sent with no-cache headers, permanent ones too. A browser that stored a 301 would keep following it after the rule was switched off or deleted, and nothing on the site could take it back. The cost is one quick lookup each time someone opens an old address.

= How do patterns work? =

Choose "A pattern" when adding a rule. The pattern is a regular expression that starts with ^ and is matched against the path in lowercase, without the trailing slash, so ^/old-blog/(.*) matches /Old-Blog/My-Post/. In the new address, $1 to $9 stand for the parts in brackets and $$ is a dollar sign. An address that has a rule of its own is always tried first, then patterns in the order they were added, and the first one that matches is used. The visitor's query string is passed on. A pattern that matches the home page or WordPress admin addresses, or that could run for a very long time, is refused. At most 100 patterns can be saved.

= Are cached pages cleared for a pattern? =

No. A pattern covers addresses that cannot be listed, so a page cache that already holds one of them can keep serving it until that page leaves the cache. After adding or changing a pattern, clear your page cache once. Rules for single addresses are cleared automatically.

= What does the 404 log store? =

Only the missing address (without its query), how many times it was asked for, and when it was first and last asked for. No IP address, browser, referrer or user is stored, and visitors who are logged in are not counted. The log is off until you switch it on under Tools, Redirects, 404 log. It keeps at most 1000 addresses, and one that is not asked for again within 30 days is removed. A missing page that a cache or the server answers without WordPress is not seen. Uninstalling the plugin removes the log.

= What happens when I rename a page? =

If the page was published and stays published, a 301 rule is added from its old address to the new one, and for each sub-page whose address changed with it. It appears in the list with a note saying it was added automatically, and can be edited or deleted like any rule. An old address that already has a rule is left alone, and a rule that sent visitors away from the page's new address is switched off. Posts are not touched, since WordPress redirects renamed posts itself. To turn this off, return false from the `linkferry_auto_redirects` filter.

== Screenshots ==

1. The rules under Tools, Redirects, with hit counts, pattern and exact-query rules, and the notice naming the page cache that was cleared.
2. Editing a rule that matches a pattern, with $1 in the new address.
3. A CSV import refused as a whole, with every problem listed by line.
4. A rule that would send visitors round in a circle cannot be saved.
5. The 404 log: missing addresses with how often they were requested, and a link to make a redirect from each.

== Changelog ==

= 1.1.3 =
* Tested with WordPress 7.2.

= 1.1.2 =
* Renamed to LinkFerry Redirects.
* The description says which cache clearing is automatic: rules for single addresses, not patterns.
* Fix: the notice after saving a pattern no longer says that cached copies were cleared.

= 1.1.1 =
* Fix: with LiteSpeed Cache active, tracking parameters such as utm_source, fbclid and gclid are kept on redirects. LiteSpeed Cache removes them from the request before the redirect runs, so they were lost.

= 1.1.0 =
* New: rules can match a pattern, with $1 to $9 in the new address.
* New: a 404 log, off by default, with a link to make a redirect from each missing address.
* New: renaming or moving a published page adds redirects for the page and its sub-pages.
* The loop check covers pattern rules.
* CSV and WP-CLI have a type column. The Status and Note fields of the rule form have one-line descriptions.

= 1.0.1 =
* Redirects send no-cache headers on every server, so browsers, proxies and CDNs never store them. Before, only LiteSpeed Cache added them.
* WP-CLI: new `export`, `enable`, `disable` and `delete` commands.

= 1.0.0 =
* First release: exact-address rules with 301, 302, 307 and 410, query string handling, loop protection, hit counts, CSV import and export, WP-CLI, and page cache clearing for LiteSpeed Cache, WP Super Cache and W3 Total Cache.
