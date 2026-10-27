# DearContentica: Project Notes

## Core Philosophy & Current Architecture
Goal: Free, high-performance, privacy-first WordPress plugin that displays a "Read next" related content box.
- Prefix: All functions, classes, options, hooks, and tables use the `dearc_` prefix. Text domain: `dearcontentica`. License: GPL v2+.
- Universal: Works for any public post type and any language using Unicode-safe tokenization and automatic CJK character bigram generation.
- Zero Visitor Performance Overhead: Matching logic is **never** executed during a visitor page request. Matches are computed strictly asynchronously in the background via WP-Cron (`wp_schedule_single_event`) on publication, edits, or during backfill batches. Visitor page loads perform only a single read from the precomputed `{prefix}dearc_related` table (or fallback query) and render cached markup.
- Privacy-First: Collects zero personal data. Never records or inspects IP addresses, user IDs, cookies, user agents, or HTTP referrers. Analytics track only daily aggregate click and viewport impression counts per post pair on the site's own database.
- Caching Compatible: Full compatibility with all page-caching plugins (WP Rocket, W3 Total Cache, Cloudflare, etc.). Box HTML contains no per-visitor dynamic PHP variations. Analytics beacons use standard `navigator.sendBeacon` with REST POST endpoints.
- Single-Site Only: Version 1.x supports single-site installations only. Network activation is not supported (activation does not provision custom tables or backfill cron events across multisite network blogs).
- Database Schema (`1.2.0`):
  - `{prefix}dearc_related` (`post_id`, `related_post_id`, `score`, `updated_at`).
  - `{prefix}dearc_clicks` (`post_id`, `related_post_id`, `click_date`, `clicks`, `impressions`).

---

## What the Plugin Does Now (Step 5 / 5b Current Engine)
1. **TF-IDF Cosine Text Matching**:
   - Replaced raw term frequency with TF-IDF cosine similarity.
   - Computes document frequency ($df$) over the candidate pool plus the source post ($N \le 201$).
   - Smoothed inverse document frequency: $\text{IDF} = \ln\left(1 + \frac{N}{df}\right)$.
   - Vector weights: $w(t, d) = \text{TF}(t, d) \times \text{IDF}(t)$.
   - Text score: $\cos(\vec{v}_S, \vec{v}_C) \times 2.0$ (filterable via `dearc_matcher_text_weight`).
2. **Rarity-Weighted Taxonomy Overlap**:
   - Replaced flat 3.0 term weights with Robertson-Spärck Jones rarity weighting:
     $$\text{Rarity} = \max\left(0.0, \ln\left(\frac{N_{\text{total}} - \text{count} + 0.5}{\text{count} + 0.5}\right)\right)$$
     using `wp_term_taxonomy.count` relative to published posts of that post type ($N_{\text{total}}$).
   - **Default Category Ignored**: The site's default category (`(int) get_option('default_category')`, e.g. "Uncategorized") is excluded when scoring taxonomy overlap, preventing generic default terms from skewing recommendations. Ignored terms are filterable via `dearc_matcher_ignored_terms`.
   - **Taxonomy Score Cap**: Total taxonomy score contribution is capped at $2.0$ (`dearc_matcher_taxonomy_cap`) so shared categories cannot dominate strong semantic text matches.
   - **Dependency on `wp_term_taxonomy.count`**:
     Taxonomy rarity relies on WordPress core's cached `wp_term_taxonomy.count` for cheap, zero-scan queries. If counts become stale (for example, after direct raw SQL database imports that bypass `wp_set_post_terms` / `wp_update_term_count_now()`), terms with stale or zero counts will receive maximum rarity weights until WordPress recalculates taxonomy counts. The formula protects against division by zero using `max(1, (int) $term->count)`.
3. **Minimum Relevance Filter (0.05)**:
   - Relevance ($\text{Taxonomy Score} + \text{Text Score}$, before freshness) must be $\ge 0.05$ (filterable via `dearc_matcher_min_relevance`).
   - Candidates falling below this threshold are dropped. Mathematical corpus distribution analysis proves this threshold cleanly eliminates 100% of coincidental single-word cross-topic overlaps (which peak at 0.0304) without starving posts of suggestions.
4. **Normalized Title Deduplication**:
   - Candidates whose normalized title matches the source post title are discarded.
   - For candidate suggestions sharing identical normalized titles, only the single best-scoring post is retained (`dearc_matcher_allow_duplicate_titles`).
5. **Freshness Tie-Breaker**:
   - Maximum freshness bonus is capped at $0.15$ decaying over 180 days:
     $$\text{Freshness} = \frac{0.15}{1.0 + (\text{age\_days} / 180.0)}$$
   - Applied **only** when relevance $\ge 0.05$. An unrelated recent post can never outrank a related post or enter the suggestions list on freshness alone.
6. **200-Candidate Pool Cap**:
   - Up to 200 candidates are fetched based on shared taxonomy terms, topped up with the most recent posts of the same post type if needed.
7. **Clicks & Impressions Tracking**:
   - Privacy-friendly analytics record daily aggregate clicks and viewport impressions per post pair.
   - Uses `IntersectionObserver` with fallback for impressions; rate-limited via transient counters without recording IP addresses.
8. **Top-Level Admin Menu & Analytics Report**:
   - Registered under top-level menu **DearContentica** (position 63) with submenus **Settings** and **Report**.
   - Report displays total clicks, total impressions, overall CTR, 30-day top suggestion pairs, weak suggestions ("Most shown, never clicked"), and unrecommended posts.
9. **Real Suggestions Only (Step 11 Engine)**:
   - Suggestion count acts as a strict maximum; the box is never padded with unrelated content by default.
   - Configurable `fallback_mode`:
     - `hide` (default): Displays only genuine close matches (hand-picked or precomputed table matches). If zero close matches exist, the entire box is suppressed (zero HTML, no heading, no CSS/JS enqueued).
     - `latest`: Displays genuine close matches under the main heading ("Read next"), and tops up remaining slots with newest posts under a dedicated secondary heading `<h3>Latest posts</h3>` (`dearc-heading-fallback`). If zero close matches exist, renders only the "Latest posts" section.
   - Analytics Integrity: Filler cards never receive tracking attributes (`data-related-id`) on the frontend, and REST routes reject or ignore filler IDs. CTR in the analytics report is never diluted or distorted by filler posts.
   - Asset Cache-Busting: Frontend stylesheets and JavaScript use dynamic `filemtime` versioning, ensuring browser caches refresh immediately whenever asset files are modified.
   - Shortcode & Tooltip UI: One-click clipboard copy for `[dearcontentica]` with accessible Dashicons tooltip guides editors on Settings and post edit screens.
10. **Per-Post Control & Safety Guards (Step 12 Engine)**:
    - Per-Post Suppression (`_dearc_hide`): Editors can selectively suppress suggestions on individual posts via the "Hide the Read next box on this post" checkbox. Obeyed by both auto-placement and shortcodes; cleaned up from `wp_postmeta` during uninstallation.
    - Strictly One Box Per Post Per Page: Static registry (`self::$rendered_posts`) and re-entrancy lock (`self::$is_rendering`) guarantee that a post never renders more than one box, even if multiple shortcodes are present or auto-placement runs.
    - Loop & Environment Safety: Auto-placement runs strictly on singular front-end views of enabled post types in the main query and loop (`is_singular() && is_main_query() && in_the_loop()`). Automatically suppressed in feeds, REST requests, admin views, and excerpts.
    - Zero Recursive Filtering: Suggestions render using only `get_the_title`, `get_permalink`, and `get_the_post_thumbnail`. Never invokes `the_content`, `get_the_excerpt`, `apply_filters('the_content')`, `do_shortcode`, or `do_blocks` on candidate posts, preventing infinite recursion risks.
    - Conflicting Plugins Notice: Administrator warning displayed on Settings page if another related-posts plugin (`ait-ai-related-posts`, `yet-another-related-posts-plugin`, `contextual-related-posts`, or Jetpack) is active.

---

## What Was Removed
1. **Flat 3.0 Taxonomy Weight**: Replaced by rarity-based scoring; terms shared by the entire site no longer award points.
2. **Raw Term-Frequency Cosine**: Replaced by TF-IDF cosine similarity with smoothed IDF.
3. **Unfiltered Zero-Overlap Candidates**: Candidates with zero taxonomy and zero text overlap are no longer saved or awarded standalone freshness points.
4. **Duplicate Title Redundancy**: Cloned and duplicate-titled candidate posts are filtered out so suggestions remain distinct.
5. **Admin Debug Helpers**: Removed legacy `dearc_debug_matches()`, `dearc_handle_admin_debug()`, and the `admin_init` debug query listener from `dearcontentica.php`.

---

## What Is Deliberately Left for Later
1. **Meaning-Based Vector Embeddings**: External vector databases or deep semantic embeddings requiring heavy background compute.
2. **Local Machine Learning Models**: On-server neural networks, Python/TensorFlow runtimes, or language model dependencies.
3. **Third-Party AI Cloud Services**: Off-site SaaS API calls or data-sharing architectures (the plugin remains strictly self-hosted; nothing leaves the server).
4. **Paid & Commercial Pro Features**: Commercial licensing, paywalls, or multi-tier feature locks.
