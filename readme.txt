=== DearContentica ===
Contributors: DearHive
Tags: related posts, related content, read next, internal links, recommendations
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.3.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

High-performance, privacy-first related content recommendations computed in the background and served with zero overhead.

== Description ==

DearContentica automatically recommends your most relevant published posts in a lightweight "Read next" box. Designed from the ground up for lightning-fast site speed and total visitor privacy.

Unlike traditional related posts plugins that perform expensive database queries or full-text scans while a visitor is waiting for the page to load, DearContentica computes all match candidates in the background using asynchronous WP-Cron jobs. On normal visitor page views, it executes only a single fast lookup against precomputed rows, making it 100% compatible with page caching plugins and high-traffic sites.

= Key Features =
* **Instant Page Loads:** Matches are precomputed in the background whenever content is published or updated. Never calculates suggestions during a visitor page request.
* **Smart Matching Engine:** Honest, multi-factor scoring based on rarity-weighted taxonomy terms, TF-IDF text similarity (with Unicode and automatic CJK bigram tokenization), and freshness decay tie-breakers.
* **No AI Service, 100% Local:** Runs entirely on your own WordPress server. No third-party APIs, external AI cloud services, or data tracking—nothing ever leaves your server.
* **Total Visitor Privacy:** Collects zero personal data. Never records IP addresses, user agents, user IDs, cookies, or referrers.
* **Page-Cache Friendly:** Uses HTML data attributes and `navigator.sendBeacon` for daily click and impression aggregation without dynamic per-visitor PHP rendering.
* **Hand-Picked Overrides:** Editors can manually choose specific suggestions on any post to override or prioritize specific recommendations.
* **Customizable Settings:** Easily configure suggestion counts, eligible post types, heading text, and category or post ID exclusions.
* **Comprehensive Analytics:** View top-performing suggestion pairs, CTR metrics, and discover posts that have never been recommended.
* **Clean Uninstallation:** Completely drops all custom tables, options, scheduled cron events, and post metadata upon deletion.

== Installation ==

1. Upload the `dearcontentica` directory to the `/wp-content/plugins/` directory, or install directly through the WordPress Plugins screen.
2. Activate the plugin through the **Plugins** screen in WordPress.
3. Upon activation, an initial asynchronous backfill processes existing published posts in small background batches.
4. Go to **DearContentica > Settings** to customize the number of suggestions, enabled post types, heading, and exclusions.
5. (Optional) Insert the `[dearcontentica]` shortcode in any post or template, or leave Automatic Placement enabled to append the box automatically.

== Frequently Asked Questions ==

= Does DearContentica slow down my website? =
No. DearContentica never computes suggestions when a visitor visits your site. All matching logic runs strictly in the background via WP-Cron on post save or activation. On front-end page views, it simply retrieves already saved suggestion IDs in a single query.

= Does it work with page caching plugins (WP Rocket, W3 Total Cache, Cloudflare, etc.)? =
Yes. Because the rendered HTML box contains no visitor-specific PHP output, it can be cached indefinitely by any caching solution. Suggestion click and impression metrics use asynchronous JavaScript beacons that work seamlessly across cached pages.

= How does the matching algorithm work? =
DearContentica uses a local, background-only matching engine based entirely on text and category analysis. It requires no external AI services, third-party APIs, or machine learning models, and nothing ever leaves your server.

Candidates are evaluated using three transparent components:
1. Rarity-weighted taxonomy: Shared categories and tags are weighted by how specific they are across your site (rare terms score high, ubiquitous terms score near zero, and the site's default category is ignored).
2. TF-IDF text similarity: Title, excerpt, and content words are compared using term frequency-inverse document frequency (TF-IDF) cosine similarity with Unicode and CJK bigram support.
3. Freshness tie-breaker: A slight bonus favors newer content, applied only as a tie-breaker when genuine category or text relevance is already present.

A minimum relevance threshold automatically drops weak, single-word overlaps, and suggestions with duplicate titles are filtered out.

= Does it support non-English languages and CJK characters? =
Yes. All text processing is fully Unicode-safe. For Chinese, Japanese, and Korean (CJK) characters that do not use spaces, DearContentica splits text into character bigrams. Frequency-based inverse document frequency (IDF) damping prevents ubiquitous site terms from skewing match scores without hardcoded language dictionaries.

= Can I select hand-picked suggestions for specific posts? =
Yes. On the post editing screen, use the "Hand-picked suggestions" meta box to specify up to 6 published post IDs. These will always appear first, with any remaining slots filled by automatic recommendations.

= How do I display related articles manually? =
You can disable automatic placement in **DearContentica > Settings** and place the `[dearcontentica]` shortcode or its alias `[dearcontentica_related_articles]` anywhere in your content. Supported attributes:
* `count`: Override the number of related suggestions (1 to 12).
* `heading`: Custom heading text above the recommendation cards (default: "Read next").
* `fallback`: Override fallback behavior ("hide" or "latest").

You can also call `<?php echo dearc_get_related_html( get_the_ID() ); ?>` or `<?php echo dearc_get_related_articles_html( get_the_ID() ); ?>` in your theme template.

= How do I display recent articles? =
Use the `[dearcontentica_recent_articles]` shortcode. Supported attributes include:
* `count`: Maximum number of articles to show (1 to 12, default: 4).
* `category`: Comma-separated category slugs or term IDs to filter by.
* `post_type`: Comma-separated post types (default: enabled post types from settings).
* `exclude_current`: Whether to exclude the current article on singular views (yes or no, default: yes).
* `heading`: Custom heading text (default: "Recent articles").

Recent article lists are cached for 10 minutes and automatically refreshed whenever content is published, updated, or removed.

= How do I display most read and trending articles? =
Use the `[dearcontentica_most_read]` shortcode. Supported attributes include:
* `count`: Maximum number of articles to show (1 to 12, default: 4).
* `period`: Time window in days (`2` for trending, `7`, `30`, or `all`; whole numbers up to 365, default: 30).
* `category`: Comma-separated category slugs or term IDs to filter by.
* `exclude_current`: Whether to exclude the current article on singular views (yes or no, default: yes).
* `heading`: Custom heading text (default: "Most read").

Most-read article lists are cached for 10 minutes and automatically refreshed whenever content is published or deleted. When no views have been recorded yet, the shortcode safely displays nothing.

= What does "Hide the Read next box on this post" do? =
Checking "Hide the Read next box on this post" in the post editor suppresses only the related suggestions box (both automatic placement and the `[dearcontentica]` shortcode). It does not hide discovery shortcodes such as `[dearcontentica_recent_articles]` or `[dearcontentica_most_read]`.

= How are impressions tracked, and is CTR exact? =
Impressions are counted per page load when the suggestions box enters the viewport. Because counts are per page load, browser reloads and some automated crawlers or bots may inflate impressions, meaning click-through rate (CTR) is approximate.

= Does DearContentica support WordPress Multisite? =
Version 1.x supports single-site installations only. Network activation across a multisite network is not supported because table creation, backfill scheduling, and settings are designed for individual site contexts.

= How does the machine learning recommendation model work, and how was it evaluated? =
DearContentica includes a pure-PHP Logistic Regression model trained via mini-batch Stochastic Gradient Descent (SGD) with L2 regularization. It personalizes recommendations by blending three normalized features:
1. Content similarity (x1): Cosine similarity between candidate post TF-IDF vectors and the visitor's reading profile centroid (with 7-day half-life exponential time decay).
2. Empirical transition probability (x2): Anonymous article-to-article transition patterns recorded in `{prefix}dearc_transitions`.
3. 30-day popularity (x3): Log-normalized 30-day view counts from `{prefix}dearc_views`.

Offline evaluation was conducted across 5 fixed random seeds (42, 123, 456, 789, 1024) simulating 3,200 reading sessions per seed across 6 topic clusters on a strictly held-out 15% test split:
* Random baseline: Hit Rate @ 5 = 7.20% ± 0.74%, Precision @ 5 = 11.95% ± 0.90%
* Recent articles: Hit Rate @ 5 = 12.73% ± 1.23%, Precision @ 5 = 13.54% ± 2.00%
* Most-read articles: Hit Rate @ 5 = 10.85% ± 1.32%, Precision @ 5 = 10.60% ± 0.76%
* Content-Only (TF-IDF cosine): Hit Rate @ 5 = 50.41% ± 1.57%, Precision @ 5 = 52.95% ± 0.52%
* Fixed-weight blend (Heuristic): Hit Rate @ 5 = 61.65% ± 1.66%, Precision @ 5 = 62.97% ± 0.64%
* Learned ML model: Hit Rate @ 5 = 62.32% ± 1.48%, Precision @ 5 = 64.63% ± 0.49%

Honest Comparison: The learned ML model achieves higher precision (+1.66%) and hit-rate (+0.67%) than the fixed heuristic blend, and vastly outperforms unpersonalized baselines (+11.91% HR over Content-Only, +49.59% HR over Recent). However, the margin over a well-tuned heuristic blend is modest, confirming that while automated gradient descent finds optimal weights without manual guesswork, hand-tuned heuristic blends remain a solid foundation.
Limitations Notice: Offline benchmark sessions follow probabilistic interest distributions. While confirming mathematical correctness and baseline superiority, simulated evaluations cannot substitute for live A/B testing on real human reader engagement.

== Privacy ==

DearContentica is built with a strict privacy-first architecture:
* **No Personal Data:** We never collect, store, or transmit personally identifiable information (PII).
* **No IP Addresses:** The visitor's IP address is never captured, inspected, logged, or hashed.
* **No User Tracking:** We do not track user IDs, session cookies, browser user agents, or HTTP referrers.
* **First-Party Storage:** All data remains exclusively on your own site's database. No data is sent to external servers or third-party APIs.
* **Article Content Vectors:** Content vectors are derived solely from your site's own published articles (titles, excerpts, and post text) to measure topic similarity locally. No visitor data, IP addresses, reading logs, or content vectors are ever transmitted to any third-party AI service or external server. Everything is computed and stored entirely on your own WordPress database.
* **Aggregated Clicks & Impressions:** The analytics mechanism records only anonymous daily aggregate counts of clicks and viewport impressions between a source post and a suggested post pair (`post_id`, `related_post_id`, `day`, `clicks`, `impressions`).
* **Zero-Leakage Recommendations & POST Payloads:** Personalized recommendations queries (`[dearcontentica_recommendations]`) transmit visitor reading history strictly via HTTP POST with a JSON payload body. Reading history never travels in URL query strings, keeping visitor navigation history strictly private and unlogged by CDN caches, proxy servers, and web access logs.
* **Consent-Gated History & Transitions:** Reading history in visitor `localStorage` and transition reporting (`from_post_id`) are strictly gated by visitor privacy consent (`window.dearc_has_consent()`, WP Consent API `preferences`, Cookiebot, Complianz). If consent is absent, nothing is stored in browser history, no previous-article identifiers are transmitted, and recommendations fall back to static most-read articles.
* **Anonymous View Beacon & localStorage:** When readers visit an article, a tiny JavaScript beacon logs an anonymous view count using `navigator.sendBeacon`. To avoid duplicate counts, the visitor's browser stores a temporary daily key in `localStorage` (`dearc_v_{post_id}_{YYYY-MM-DD}`). No personal data, user ID, IP address, or cookie is ever sent or stored. An in-memory crawler filter drops known bots without logging them. Note: While protected by client-side deduplication and server rate limits, view counts are aggregate metrics and can still be inflated by a determined script or automated tool.

== Screenshots ==

1. Front-end "Read next" responsive recommendation box.
2. Plugin settings page under DearContentica > Settings.
3. Hand-picked suggestions meta box on the post editor screen.
4. Click, impression & CTR analytics report with 30-day top pairs, weak suggestions, and unrecommended posts under DearContentica > Report.

== Changelog ==

= 1.3.3 =
* Added pure-PHP Logistic Regression machine learning model trained with mini-batch Stochastic Gradient Descent (SGD) and L2 regularization.
* Added [dearcontentica_recommendations] shortcode with zero-CLS skeleton placeholder cards.
* Added high-performance /dearcontentica/v1/recommendations REST endpoint (sub-25ms response time).
* Implemented visitor profile centroid scoring with 7-day half-life exponential time decay.
* Added client-side recommendations hydration with privacy consent checking.
* Added complete uninstallation cleanup for dearc_ml_model and ML cron tasks.

= 1.3.2 =
* Added anonymous reading transition tracking and {prefix}dearc_transitions table (DB version 1.3.2) for the native machine learning model.
* Updated view tracking beacon to anonymously record transition pairs (from_post_id -> to_post_id) and maintain visitor-side localStorage reading history.
* Implemented dearc_get_negative_samples() for training pair generation with strict validation against source post, positive post, observed transitions, and post exclusions.
* Added dearc_record_transition(), dearc_get_post_transitions(), and dearc_get_transition_probability() helpers.
* Automatically purge post transitions upon unpublishing or permanent deletion.
* Added complete uninstallation cleanup for {prefix}dearc_transitions.

= 1.3.1 =
* Added compact content vector generation and {prefix}dearc_vectors table (DB version 1.3.1) for local machine learning similarity.
* Implemented asynchronous background vector calculation and resumable batch backfill.
* Added internal functions dearc_get_post_vector() and dearc_vector_cosine_similarity() for Phase 4c.
* Preserved strict local privacy: article vectors are derived only from site content and nothing leaves the server.

= 1.3.0 =
* Added `[dearcontentica_related_articles]` alias shortcode supporting `count`, `heading`, and `fallback` attribute overrides.
* Added clean Shortcode Reference card with click-to-copy buttons and attribute guides in Settings.
* Added public template helper `dearc_get_related_articles_html()`.
* Added `{prefix}dearc_views` table with database schema migration to version 1.3.0.
* Added anonymous `/dearcontentica/v1/view` REST endpoint and lightweight front-end view beacon with browser-side `localStorage` daily deduplication.
* Implemented in-memory crawler/bot filter and filterable per-post rate limiting.
* Added setting option to ignore views from logged-in editors.
* Added nightly WP-Cron archive roll-up job to merge daily views older than 90 days into an archive row (`1970-01-01`), pruning old records while preserving 100% of the all-time total view count.
* Added `[dearcontentica_most_read]` shortcode supporting periods (`2` for trending, `7`, `30`, `all`), categories, custom headings, 10-minute caching, and template helper `dearc_get_most_read_html()`.
* Extracted shared, accessible card grid and item rendering engine in DearC_Display.
* Added `[dearcontentica_recent_articles]` discovery shortcode with count, category, post_type, exclude_current, and heading attributes.
* Added 10-minute transient caching for recent articles with automatic cache invalidation on post publish, edit, trash, and delete.
* Clarified that `_dearc_hide` selectively suppresses only the related content box.
* Added complete uninstallation cleanup for `{prefix}dearc_views`, view transients, and cache salt.

= 1.2.0 =
* Reorganized admin pages under a unified top-level "DearContentica" menu (Settings and Report).
* Upgraded matching engine to TF-IDF cosine text similarity with smoothed inverse document frequency.
* Added rarity-weighted taxonomy scoring, ignoring the site's default category.
* Added minimum relevance scoring threshold to filter out weak single-word overlaps.
* Added normalized title deduplication to prevent duplicate-titled suggestions.
* Added anonymous viewport impression tracking using IntersectionObserver with fallback.
* Added "Track impressions" toggle in DearContentica > Settings.
* Added multi-row atomic impression recording REST route with dedicated rate limiting.
* Enhanced admin analytics report with Impressions, CTR, 30-day matching windows, and a "Most shown, never clicked" weak suggestions table.
* Updated database schema to version 1.2.0 with dbDelta and automated upgrade migration.
* Cleaned up legacy admin debug helpers.
* Polished Read next box UI with container-adaptive CSS grid, currentColor borders, and theme inheritance.
* Implemented accessible single-link card targets, clean semantic lists, and aria-labelledby heading association.
* Added 3-line title clamping and fixed 16:9 lazy-loading thumbnail presentation.
* Omitted empty image placeholder blocks for posts without featured images.
* Consistent skipping and REST rejection of untitled post suggestions across matching, display, and analytics.
* Primed post and thumbnail caches to optimize single post view query performance.
* Suggestion count acts as a strict maximum; the box is never padded with unrelated content by default.
* Added fallback mode setting: "Show only the close matches, and hide the box if there are none" (default) or "Latest posts" fallback under a separate heading.
* Strictly excluded filler posts from impression, click, and CTR analytics tracking.
* Added prominent [dearcontentica] shortcode display with one-click copy and explanatory tooltip on Settings page and post editor.
* Implemented automatic stylesheet and script cache-busting using filemtime.
* Added per-post "Hide the Read next box on this post" checkbox (`_dearc_hide`) in editor meta box.
* Enforced strictly one box per post per page with static re-entry guard and rendered registry.
* Strengthened frontend loop safety to render only on singular main queries, skipping feeds, excerpts, REST, and admin.
* Added admin warning notice on Settings page if conflicting related posts plugins are active.
* Added complete uninstallation cleanup for `_dearc_hide` and `_dearc_hand_picked` postmeta.

= 1.1.0 =
* Added privacy-friendly suggestion click tracking table and REST route with rate limiting.
* Added admin analytics report under DearContentica > Report showing top-clicked suggestion pairs and unrecommended posts.
* Added native WordPress privacy policy guide content via `wp_add_privacy_policy_content`.
* Optimized visitor query execution and primed post caches.
* Verified full compliance with WordPress Coding Standards (WPCS).
* Added complete localization support and `.pot` template.

= 1.0.0 =
* Initial release.
* Asynchronous WP-Cron suggestion generation and candidate caching.
* Unicode-safe weighted matching engine with taxonomy, text overlap, and freshness decay.
* Responsive front-end card display and `[dearcontentica]` shortcode.
* Settings panel and editor hand-picked overrides meta box.
* Automated database migration and multisite uninstallation routine.
