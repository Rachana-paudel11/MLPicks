=== MLPicks ===
Contributors: rachanapaudel26
Tags: related posts, related content, read next, internal links, recommendations
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Smart related posts, personalized reading suggestions, and comparison cards for WordPress. Fast precomputed matching, privacy-first, and no external APIs.

== Description ==

**Turn one-article visitors into engaged readers—automatically.**

Most visitors read one post and leave. Basic related-post plugins often make things worse by running slow database queries on every page load or showing random posts from the same broad category.

**MLPicks** helps you keep readers on your site with relevant, good-looking recommendations that match your theme and run 100% inside your own WordPress site—no third-party accounts, no monthly fees, and no tracking cookies.

= Why Site Owners Choose MLPicks =

* **Fast on Every Page Load:** Instead of searching your entire database while a visitor waits, MLPicks prepares matches quietly in the background and reads them from a lightweight lookup table.
* **Smarter Than "Same Category":** Matches articles using title and heading phrases, topic tags, reader click paths, and freshness—not just a single broad category.
* **Tailored to Each Reader's Visit:** With `[mlpicks_recommendations]`, readers see suggestions based on what they recently explored on your site, stored in browser `localStorage` (respecting consent) and ranked by your site's own REST API—with zero cookies or third-party tracking.
* **100% Self-Hosted & Privacy-First:** No OpenAI key, no external SaaS bills, no IP logging, and no visitor data sent offsite.

= Everything You Need in One Plugin =

* **Related Articles (`[mlpicks]` / `[mlpicks_related_articles]`):** Automatically shows relevant "Read next" posts below your articles—or place them anywhere with a shortcode or Gutenberg block.
* **Personalized Recommendations (`[mlpicks_recommendations]`):** Adapts to a visitor's recent reading session in clean grid or list layouts, compatible with page caching and CDNs.
* **Side-by-Side Comparison Cards (`[mlpicks_comparison]`):** Great for product reviews and "vs" guides—pairs comparable articles with optional custom-field highlights (like price or rating).
* **Trending & Recent Blocks (`[mlpicks_most_read]`, `[mlpicks_recent_articles]`):** Showcase your most-read stories (7, 30, 90 days, or all-time) or newest posts in matching grid or list styles.
* **In-Article Callouts (`[mlpicks_inline]`):** Gently highlight a next read mid-article without disrupting the reading flow.
* **Full Editorial Control:** Pin hand-picked posts or hide the recommendation box on specific pages right from the post editor.
* **Clear Built-In Reports:** Track views, impressions, clicks, and click-through rate (CTR), and spot posts that still need matches in **MLPicks > Report**.
* **Clean Thumbnail Fallbacks:** Uses featured images, falls back to the first image in your post, or renders a clean text card when no image is set.
* **Cache, Multisite & Custom Post Type Ready:** Works alongside popular caching plugins, CDNs, custom post types, and WordPress Multisite.

= How It Works =

1. **Activate & Index:** Once activated, MLPicks indexes your published posts in the background using WordPress cron.
2. **Precompute Matches:** It scores related posts using content similarity, categories/tags, freshness, and reader journeys, saving top matches in a dedicated table.
3. **Display & Improve:** Your posts display fast, theme-friendly cards. Over time, anonymous click and impression counts help a daily background job refine ranking weights when enough interaction data is collected.

= Who Is MLPicks For? =

* **Blogs & Content Creators:** Lower bounce rate and increase pages per session.
* **Review & Affiliate Sites:** Connect product reviews with automatic comparison cards.
* **News & Magazines:** Surface trending stories and follow-up reads without slowing down your server.
* **Documentation & Knowledge Bases:** Guide readers straight to the next helpful guide.

== Installation ==

= From Your WordPress Dashboard =
1. Go to **Plugins > Add New**.
2. Search for **MLPicks**.
3. Click **Install Now**, then **Activate**.

= Manual Upload =
1. Download the `mlpicks.zip` file.
2. Upload and extract it into `/wp-content/plugins/mlpicks`.
3. Activate **MLPicks** from the **Plugins** screen in WordPress.

= Quick Setup =
1. Background indexing starts automatically after activation.
2. Visit **MLPicks > Settings** to choose your layout (Grid or List), card count, headings, and post types.
3. Visit **MLPicks > Report** anytime to view clicks, impressions, and suggestion coverage.

== Frequently Asked Questions ==

= Will MLPicks slow down my website? =
No. Heavy text analysis, indexing, and background learning run asynchronously via WordPress cron. Standard related-post boxes read precomputed results from an indexed database table instead of scanning your whole site on each page view.

= Does MLPicks work with page caching and CDNs? =
Yes. Standard related-post boxes output static HTML that works with WP Rocket, LiteSpeed Cache, W3 Total Cache, Cloudflare, and object caches. For personalized recommendations (`[mlpicks_recommendations]`), placeholder cards reserve space and are populated via lightweight JavaScript and your site's local REST API without bypassing your page cache.

= Is MLPicks GDPR and privacy friendly? =
Yes. MLPicks does not use tracking cookies, does not log IP addresses, and never sends visitor data to third-party servers. For personalized recommendations, recent post IDs and timestamps are stored in the visitor's browser `localStorage` (honoring consent APIs) and sent anonymously to your own site's WordPress REST API for ranking.

= Can I manually pick which related posts appear? =
Yes. In the post editor, use the **MLPicks - Hand-Picked Suggestions** box to pin specific posts. Hand-picked posts always appear first, and automatic matches fill any remaining slots. You can also hide the box on individual posts with one click.

= What happens if a new post has no close matches yet? =
In **MLPicks > Settings > Display & Placement > Fallbacks**, you can choose to either **Show only real matches** (recommended so off-topic posts are never shown as "related") or **Show latest posts when no matches exist** under a separate **Latest posts** heading.

= Does it require an OpenAI API key or paid subscription? =
No. Everything runs locally on your WordPress server in pure PHP with zero external API keys or recurring fees.

== Shortcodes ==

= [mlpicks] / [mlpicks_related_articles] =
Displays related articles for the current post.
* `count` (int): Number of cards to show (default: `4`, range: 1–12).
* `heading` (string): Custom heading (default from Settings, e.g. `Read next`).
* `layout` (string): `grid` or `list`.
* `show_date` (string): `yes` or `no`.
* `show_category` (string): `yes` or `no`.
* `show_reading_time` (string): `yes` or `no`.
* `fallback` (string): `hide` or `latest`.

*Example:* `[mlpicks_related_articles count="4" heading="Related stories" layout="grid"]`

= [mlpicks_recommendations] =
Displays personalized suggestions tailored to the visitor's recent reading history.
* `count` (int): Number of cards to show (default: `4`).
* `heading` (string): Custom heading (default: `Recommended for you`).
* `layout` (string): `grid` or `list`.

*Example:* `[mlpicks_recommendations count="4" layout="grid"]`

= [mlpicks_most_read] =
Displays your most-read posts over a chosen time window.
* `count` (int): Number of cards to show (default: `4`).
* `period` (int|string): `7`, `30`, `90`, or `0` / `all` (default: `30`).
* `heading` (string): Custom heading (default: `Trending Now`).
* `layout` (string): `grid` or `list`.

*Example:* `[mlpicks_most_read count="4" period="7" heading="This Week's Top Stories"]`

= [mlpicks_recent_articles] =
Displays your newest published posts.
* `count` (int): Number of cards to show (default: `4`).
* `heading` (string): Custom heading (default: `Recent articles`).
* `layout` (string): `grid` or `list`.

*Example:* `[mlpicks_recent_articles count="3" layout="list"]`

= [mlpicks_comparison] =
Displays side-by-side comparison cards for reviews and alternative guides.
* `count` (int): Number of comparison cards to show (default: `2`).
* `heading` (string): Custom heading (default: `Compare Alternatives`).
* `compare_to` (string): Comma-separated post IDs to compare against.
* `layout` (string): `grid` or `list`.
* `meta_key` (string): Optional allowlisted custom field (such as `price` or `rating`).
* `show_date` (string): `yes` or `no`.

*Example:* `[mlpicks_comparison count="2" meta_key="price"]`

= [mlpicks_inline] =
Displays a single-article mid-content callout box.
* `heading` (string): Custom inline prefix (default: `Also read:`).

*Example:* `[mlpicks_inline heading="Also read:"]`

== Screenshots ==

1. Responsive "Read next" card grid displayed cleanly below an article.
2. MLPicks Settings screen with layout options and ready-to-copy shortcodes.
3. Hand-picked suggestions and per-post visibility controls in the post editor.
4. Click & Suggestion Report showing views, impressions, clicks, CTR, and index health.

== Changelog ==

= 1.0.2 =
* Reorganized Display & Placement settings into Card Appearance, Fallbacks, and Placement & Inline sub-tabs, and moved Shortcode to the last tab with persistent type selection.
* Decoupled Mid-article inline box from Automatic placement so both can be enabled independently, and updated the default inline heading to "Also read:".
* Redesigned the `[mlpicks_inline]` callout card UI and unified category pill badge shapes across thumbnail and text-only cards.
* Updated the "Latest posts" fallback so it only appears when a post has zero related matches.
* Fixed shortcode `layout="horizontal"` / `layout="vertical"` overrides and unified top/bottom Save Changes buttons.

= 1.0.1 =
* Improved related-post accuracy with title/heading phrase matching, stopword filtering, and stricter relevance thresholds.
* Fixed `[mlpicks]` and `[mlpicks_related_articles]` custom `heading` handling (including curly/entity-encoded quotes and `title` alias) and guarded against `wp_head` pre-render conflicts.
* Fixed `[mlpicks_recommendations]` hydration in list layout so both grid and list placeholders load personalized cards reliably.
* Upgraded personalized ranking with multi-step session transitions, pairwise ranking optimization, diversity re-ranking, and time-based holdout model validation.
* Simplified plugin documentation and expanded automated regression and ML benchmark tests.

= 1.0.0 =
* Initial public release.
* Background content matching using phrases, categories, tags, and freshness.
* Privacy-first personalized recommendations using local browser history and the local REST API.
* Side-by-side comparison cards with allowlisted custom-field support.
* Shortcodes and Gutenberg block support: `[mlpicks]`, `[mlpicks_related_articles]`, `[mlpicks_recommendations]`, `[mlpicks_most_read]`, `[mlpicks_recent_articles]`, `[mlpicks_comparison]`, and `[mlpicks_inline]`.
* Anonymous daily view, impression, and click reporting.
* Hand-picked overrides and per-post hide controls in the editor.
* WordPress Multisite support and clean uninstall cleanup.
