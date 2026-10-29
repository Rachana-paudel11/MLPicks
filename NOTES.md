# DearContentica: Project Notes

## Development & Phasing Rules
- **Explicit Plan Approval Rule**: Every phase starts with a plan and waits for explicit user approval before any code changes, table creations, or commits are made. No phase implementation may begin until the user has reviewed and explicitly approved the plan.
- **Commit & Scope Rules**: Each phase is a separate small commit, tested on `wpeval` under `memory_limit=256M`. Show direct command/test output, not summaries. Never push to remote. Never build or rebuild a release zip unless explicitly requested.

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
2. **Heavy Neural Network Frameworks**: On-server Python/TensorFlow runtimes or external language model dependencies (DearContentica uses native pure-PHP SGD linear models).
3. **Third-Party AI Cloud Services**: Off-site SaaS API calls or data-sharing architectures (the plugin remains strictly self-hosted; nothing leaves the server).
4. **Paid & Commercial Pro Features**: Commercial licensing, paywalls, or multi-tier feature locks.

---

## Roadmap and Approved Decisions

This roadmap documents the architectural decisions, discovery shortcodes, native PHP ML system, and phased implementation schedule for versions 1.3.0+.

### 1. Discovery Shortcodes & Attributes
1. **`[dearcontentica_recent_articles]`** (Phase 1):
   - Newest published articles first.
   - Attributes:
     - `count` (int, 1–12, default `4`): Upper limit on returned cards.
     - `category` (string, default `''`): Comma-separated category slugs or term IDs.
     - `post_type` (string|array, default: enabled types): Post types to query.
     - `exclude_current` (string|bool, default `'yes'`): Excludes current post on singular views.
     - `heading` (string, default `'Recent articles'`): Header text.
   - Safety: Sanitizes all attributes. Bounded by `dearc_is_suggestable_post()`, global excluded categories, and excluded post IDs.
   - Scope: `_dearc_hide` suppresses ONLY the related box; it does NOT suppress `[dearcontentica_recent_articles]`.
   - Caching: 10-minute transient lifetime (`600` seconds) keyed by attributes, current post ID, and `dearc_discovery_cache_salt`.
2. **`[dearcontentica_most_read]`** (Phase 2):
   - Most-read articles across the site.
   - Attributes:
     - `count` (int, 1–12, default `4`).
     - `period` (string, default `'30'`): Supported windows: `'7'` (7 days), `'30'` (30 days), `'all'` (all time).
     - `category` (string, default `''`): Category slug or ID filtering.
     - `heading` (string, default `'Most read'`).
   - **Trending Decision**: "Trending" is implemented as a short-window view query (e.g. `period="2"`) within `[dearcontentica_most_read]`. No separate `[dearcontentica_trending]` shortcode or extra tables are created.
3. **`[dearcontentica_related_articles]`** (Phase 3):
   - Clean alias of `[dearcontentica]`, supporting attribute overrides (`count`, `heading`, `fallback`).
4. **`[dearcontentica_recommendations]`** (Phase 4):
   - Personalized recommendations based on reading history, content similarity, and transitions.
   - Attributes:
     - `count` (int, 1–12, default `4`).
     - `heading` (string, default `'Recommended for you'`).

### 2. Privacy Decisions & Disclosures
- **Browser-Side History**: Reading history (last 10 post IDs with timestamps) is stored exclusively in visitor `localStorage`, never on the server.
- **Personalization Default**: Personalization is OFF by default in settings.
- **No `wp_usermeta` History in v1**: User meta storage is skipped in version 1 to preserve a 100% zero-PII stance. Persisting history in user accounts later legally requires explicit opt-in consent and registration with WordPress Personal Data Exporters (`wp_privacy_personal_data_exporters`) and Erasers (`wp_privacy_personal_data_erasers`).
- **Supported Consent Signals**:
  - `window.dearc_has_consent()`
  - WP Consent API (`wp_has_consent('preferences')`)
  - Major CMP banner hooks (Cookiebot, Complianz).
  - When no consent signal is present, personalization remains disabled and the shortcode falls back to static most-read articles.
- **Privacy Policy & Readme Disclosures**:
  - Disclose `localStorage` article ID storage and the anonymous `/view` beacon.
  - State plainly that view counts are protected by rate limits and in-memory crawler filtering, but can still be inflated by a determined script.

### 3. Native PHP Machine Learning Architecture
- **Features ($x_1, x_2, x_3 \in [0.0, 1.0]$)**:
  1. $x_1$ (`content_similarity`): Cosine similarity between candidate vector and the visitor's time-decayed centroid profile vector ($\tau = 7$ days half-life).
  2. $x_2$ (`transition_score`): Smoothed conditional transition probability from the visitor's most recently read post.
  3. $x_3$ (`popularity_score`): Log-normalized 30-day view count.
- **Model**: Logistic Regression with Sigmoid scoring:
  $$\text{score} = \sigma\left(w_0 + w_1 x_1 + w_2 x_2 + w_3 x_3\right)$$
- **Training**: Mini-batch Stochastic Gradient Descent (SGD) in pure PHP via background WP-Cron.
  - Loss: Binary Cross-Entropy with $L_2$ Ridge Regularization ($\lambda = 0.01$).
  - Training Examples: Generated from anonymous transition counts in `{prefix}dearc_transitions`. Positive example ($y=1$): observed $(A \to B)$. Negative examples ($y=0$): unobserved $(A \to C)$.
  - **Negative Sampling Rules**: Negative candidate selection must NEVER pick the positive post, the source post, or any post failing `dearc_is_suggestable_post()`.
- **Cold Start & History Tiers**:
  - 0 history: Automatically serves 30-day most-read articles.
  - 1 history: Blends single-article content match + transitions + most-read.
  - 2+ history: Full time-decayed centroid profile.
- **Learned vs. Fixed Formula**:
  - *Learned*: The blend weights $(w_1, w_2, w_3)$, bias $w_0$, and empirical transition matrix.
  - *Fixed Formula*: Tokenization, TF-IDF weights, cosine similarity, exponential time decay, Laplace smoothing, fallback thresholds. No claims that the system "understands readers".
- **Model Storage**: Saved in `wp_options` under `dearc_ml_model` (`autoload = false`) with lightweight `dearc_ml_model_meta`.

### 4. Evaluation Protocol (`wpeval` Only)
- **Dataset**: 3,200 simulated reading sessions across 6 topic clusters on `wpeval` (60 published evaluation posts).
- **Split**: 70% train (2,240 sessions), 15% validation (480 sessions), 15% strictly held-out test split (480 sessions, never tuned against).
- **Repetition**: Repeated over 5 fixed random seeds (42, 123, 456, 789, 1024).
- **5-Seed Benchmark Results (Mean ± Std)**:
  - Random: Hit Rate @ 5 = 7.20% ± 0.74%, Precision @ 5 = 11.95% ± 0.90%, MRR @ 5 = 0.0326 ± 0.0044
  - Recent: Hit Rate @ 5 = 12.73% ± 1.23%, Precision @ 5 = 13.54% ± 2.00%, MRR @ 5 = 0.0581 ± 0.0064
  - Most-Read: Hit Rate @ 5 = 10.85% ± 1.32%, Precision @ 5 = 10.60% ± 0.76%, MRR @ 5 = 0.0510 ± 0.0076
  - Content-Only (TF-IDF Cosine): Hit Rate @ 5 = 50.41% ± 1.57%, Precision @ 5 = 52.95% ± 0.52%, MRR @ 5 = 0.2449 ± 0.0102
  - Heuristic Blend (Fixed Weights w0=-1.5, w1=2.0, w2=1.5, w3=1.0): Hit Rate @ 5 = 61.65% ± 1.66%, Precision @ 5 = 62.97% ± 0.64%, MRR @ 5 = 0.3472 ± 0.0111
  - Learned ML Model (Mini-batch SGD): Hit Rate @ 5 = 62.32% ± 1.48%, Precision @ 5 = 64.63% ± 0.49%, MRR @ 5 = 0.3481 ± 0.0090
- **Honest Comparative Analysis**:
  - The Learned ML Model achieves higher Precision @ 5 (+1.66%) and Hit Rate @ 5 (+0.67%) than the Fixed-Weight Blend, while vastly outperforming Content-Only (+11.91% Hit Rate) and unpersonalized baselines (+49.59% Hit Rate over Recent).
  - Learned weights consistently converge around $w_0 \approx -1.61$, $w_1 \approx 1.39$, $w_2 \approx 1.47$, $w_3 \approx 0.56$.
  - The performance difference between Learned ML and the Fixed-Weight Heuristic Blend is modest because the heuristic weights were already well-calibrated hand-tuned domain priors. The primary practical advantage of SGD learning is automatic adaptation to site-specific transition dynamics without requiring manual weight tuning.
- **Honest Limitations**: Simulated sessions follow probabilistic interest distributions across topic clusters. While a win demonstrates mathematical correctness, proper feature weighting, and baseline superiority, simulated evaluations cannot substitute for live A/B testing on real human reader engagement.

### 5. Database Schema & Migration Schedule
- **Version 1.3.0 (Phase 2)**:
  - `{prefix}dearc_views` (`post_id`, `day`, `views`). Primary key: `(post_id, day)`. Key: `day`.
- **Version 1.3.1 (Phase 4a)**:
  - `{prefix}dearc_vectors` (`post_id`, `terms_json`, `norm`, `updated_at`). Primary key: `post_id`.
- **Version 1.3.2 (Phase 4b)**:
  - `{prefix}dearc_transitions` (`from_post_id`, `to_post_id`, `weight`, `updated_at`). Primary key: `(from_post_id, to_post_id)`.
- All tables created via `dbDelta()` with version checks in `dearc_check_db_version()`. Cleaned up on uninstall.

### 6. Tracking Separation & Loop Safety
- **Analytics Integrity**:
  - Real related suggestions carry `data-related-id="123"` and container `data-post-id="456"`.
  - Discovery cards carry `data-discovery-type="recent|most_read|personalized"` and **NEVER `data-related-id`**.
  - Related-posts CTR in `class-dearc-report.php` remains 100% unpolluted.
- **Loop Safety**:
  - Never call `the_content`, `get_the_excerpt`, `apply_filters('the_content')`, `do_shortcode`, or `do_blocks` on candidate posts.
  - Enforce static re-entrancy lock `DearC_Display::$is_rendering`.
  - One-box rule: Identical shortcodes on the same page render only once, while distinct boxes (related and recent) may coexist.

### 7. Implementation Phasing & "Done When" Criteria
- **Phase 1: Shared card renderer & recent articles** [COMPLETED]:
  - *Done When*: Modular card helpers created; 10 posts render identical HTML before/after; Step 11 & 12 tests pass; `[dearcontentica_recent_articles]` implemented with sanitization, loop safety, 10-minute cache & invalidation; `uninstall.php` cleans transients; release zip built with `git archive` containing no local handoff files.
- **Phase 2: View tracking & most-read** [COMPLETED]:
  - *Done When*: DB version 1.3.0 provisions `dearc_views`; `/view` REST route logs views with browser deduplication and rate limiting; nightly archive roll-up prunes 90-day rows while preserving all-time total; `[dearcontentica_most_read]` supports 7d, 30d, all-time, and 2d (trending); automated tests pass on `wpeval`.
- **Phase 3: Related alias & shortcode help** [COMPLETED]:
  - *Done When*: `[dearcontentica_related_articles]` functions as an alias with attribute overrides (count, heading, fallback); one-box deduplication enforced; Settings shortcode reference panel displays all discovery shortcodes with click-to-copy buttons; automated tests pass on `wpeval`.
- **Phase 4a: Article vectors**:
  - *Done When*: DB version 1.3.1 provisions `dearc_vectors`; background cron builds top-50 TF-IDF vectors; automated tests pass on `wpeval`.
- **Phase 4b: Transitions**:
  - *Done When*: DB version 1.3.2 provisions `dearc_transitions`; transition pairs recorded anonymously; negative sampling adheres to constraints and passes tests on `wpeval`.
- **Phase 4c: Training, endpoint & frontend script**:
  - *Done When*: Pure-PHP SGD trains logistic regression; `/recommendations` responds $< 25\text{ms}$; frontend swaps placeholder cards with zero CLS; consent hooks function; automated tests pass on `wpeval`.
- **Phase 4d: Evaluation & release**:
  - *Done When*: 3,000+ simulated sessions across 5 seeds benchmark ML blend against baselines on `wpeval`; documentation & POT updated; clean release package built with `git archive`.

