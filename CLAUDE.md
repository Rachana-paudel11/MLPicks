# DearContentica - Claude Handoff & Developer Guide

This document provides a complete technical guide, architectural reference, and history of all modifications made to **DearContentica** for Claude and future developers.

---

## 1. Project Overview & Core Philosophy

**DearContentica** is a high-performance, privacy-first WordPress plugin that displays a responsive "Read next" related content recommendation box.

- **Plugin Name**: DearContentica (`dearcontentica`)
- **Version**: 1.2.0 | **DB Version**: 1.2.0 | **Text Domain**: `dearcontentica`
- **License**: GPL v2 or later
- **PHP Requirement**: 7.4+ | **WordPress Requirement**: 5.8+
- **Prefix Standard**: All functions, classes, options, hooks, tables, and CSS use the `dearc_` or `DearC_` prefix.

### Core Architecture Principles:
1. **Zero Visitor Overhead**: Matching logic is **never** executed during visitor page requests. Matches are computed strictly asynchronously in the background via WP-Cron (`wp_schedule_single_event`) on publication/updates or during background backfill batches. Front-end visitors perform only a single lightweight SQL query against precomputed database rows.
2. **100% Local & Self-Hosted**: No external AI services, third-party cloud APIs, or external SaaS calls. All calculations run on the local server.
3. **Privacy-First Analytics**: Collects zero personally identifiable information (PII). Never records or inspects IP addresses, user IDs, cookies, user agents, or HTTP referrers. Analytics track only daily aggregate clicks and viewport impressions per post pair on the site's own database.
4. **Page-Cache Friendly**: 100% compatible with page-caching plugins (WP Rocket, W3 Total Cache, Cloudflare, etc.). Box HTML contains no per-visitor PHP dynamic variations. Analytics beacons use standard `navigator.sendBeacon` with REST POST endpoints.
5. **Single-Site Only**: Version 1.x supports single-site installations only. Network activation across multisite networks is not supported.

---

## 2. Directory Structure & File Responsibilities

```text
dearcontentica/
├── CLAUDE.md                   # This comprehensive handoff document
├── NOTES.md                    # Core architectural notes and design history
├── readme.txt                  # WordPress.org plugin directory readme & changelog
├── dearcontentica.php          # Main plugin bootstrap, constants, activation hooks
├── uninstall.php               # Clean uninstallation routine (tables, options, meta)
├── assets/
│   ├── css/
│   │   └── dearcontentica.css  # Front-end responsive card grid styles & theme resets
│   └── js/
│       └── dearcontentica.js   # Lightweight vanilla JS tracker (IntersectionObserver + sendBeacon)
├── includes/
│   ├── class-dearc-settings.php   # Admin settings API, top-level menus, conflict detection
│   ├── class-dearc-display.php    # Front-end display, shortcode, auto-placement, loop safety
│   ├── class-dearc-meta-box.php   # Post editor screen meta box (hand-picked & _dearc_hide)
│   ├── class-dearc-clicks.php     # DB table migrations & anonymous REST click/impression routes
│   ├── class-dearc-matcher.php    # Background matching engine (TF-IDF cosine + rarity taxonomy)
│   ├── class-dearc-background.php # WP-Cron async job scheduler and batch backfill runner
│   └── class-dearc-report.php     # Admin analytics dashboard (clicks, impressions, CTR)
└── languages/
    └── dearcontentica.pot      # Localization template (81 translatable strings)
```

---

## 3. Database Schema & Stored Options

### Tables (`DEARC_DB_VERSION = '1.2.0'`)
1. **`{prefix}dearc_related`**: Precomputed related post matches.
   - `post_id` (`bigint(20) unsigned` NOT NULL): Source post ID.
   - `related_post_id` (`bigint(20) unsigned` NOT NULL): Suggested post ID.
   - `score` (`float` NOT NULL DEFAULT 0): Calculated match score.
   - `updated_at` (`datetime` NOT NULL): Calculation timestamp.
   - **Primary Key**: `(post_id, related_post_id)`. **Index**: `related_post_id`.

2. **`{prefix}dearc_clicks`**: Privacy-friendly aggregate metrics.
   - `post_id` (`bigint(20) unsigned` NOT NULL): Source post ID.
   - `related_post_id` (`bigint(20) unsigned` NOT NULL): Suggested post ID.
   - `day` (`date` NOT NULL): UTC date bucket (`YYYY-MM-DD`).
   - `clicks` (`int(10) unsigned` NOT NULL DEFAULT 0): Aggregate clicks today.
   - `impressions` (`int(10) unsigned` NOT NULL DEFAULT 0): Aggregate viewport views today.
   - **Primary Key**: `(post_id, related_post_id, day)`. **Index**: `day`.

### Plugin Options (`dearc_settings`)
Retrieved via `dearc_get_settings()` with defaults:
- `suggestion_count` (int, default: `4`): Upper bound maximum (1 to 12).
- `enabled_post_types` (array, default: `['post']`): Eligible public post types.
- `auto_placement` (int, default: `1`): Automatically append box at end of post content.
- `fallback_mode` (string, default: `'hide'`):
  - `'hide'`: Show only close matches; hide box completely if 0 close matches exist.
  - `'latest'`: Show close matches, then top up remaining slots with newest posts under `<h3>Latest posts</h3>`.
- `track_impressions` (int, default: `1`): Toggle viewport impression tracking.
- `heading_text` (string, default: `'Read next'`): Heading displayed above cards.
- `excluded_categories` (int[]): Term IDs excluded from suggestions and fallback.
- `excluded_post_ids` (int[]): Post IDs excluded from suggestions and fallback.

### Post Metadata
- `_dearc_hand_picked` (int[]): Up to 6 manually selected post IDs prioritized before automatic recommendations.
- `_dearc_hide` (string `'1'`): Flag set when editor checks *"Hide the Read next box on this post"*. Completely suppresses auto-placement and `[dearcontentica]` shortcode.

---

## 4. Chronological Step-by-Step Changes

### Steps 8 to 9b (Earlier Milestones)
- **Step 8 (commit `522da46`)**: Replaced scattered admin pages under Options and Tools with a dedicated top-level admin menu **DearContentica** (position 63) with **Settings** and **Report** submenus. Automatic 302 redirects preserve backwards compatibility for old bookmark URLs.
- **Step 9a (commit `29d2f3e`)**: Filtered out untitled posts across matching candidate pools, front-end card rendering, and REST tracking endpoints. Implemented Unicode-safe zero-width space and NBSP cleaning (`preg_replace('/[\p{Z}\p{C}\s]+/u', '', $title)`).
- **Step 9b (commit `435889b`)**: Complete CSS refactor. Implemented container-adaptive CSS grid (`repeat(auto-fill, minmax(min(100%, 11rem), 1fr))`), `currentColor` borders with `color-mix`, accessible single-link `<a>` card containers, 3-line title clamping (`-webkit-line-clamp: 3`), and fixed 16:9 lazy thumbnails. Omitted empty gray thumbnail placeholders when no featured image exists.

### Steps 10a, 10b, 10c (Performance Diagnosis & Infinite Loop Investigation)
- **Problem**: On the production site (`wordpress07`), clicking a suggested post in the "Read next" box caused subsequent page loads to hang or take minutes.
- **Investigation Matrix**:
  - Apache workers were discovered frozen at **6.8 GB RAM**.
  - Systematic isolated testing with Apache restarts before each run revealed the exact trigger:
    - **Post 361 ("Smart Asset Allocation")** contained the shortcode `[dearcontentica]`.
    - Another plugin, **`ait-ai-related-posts`**, hooked into `the_content` with priority 10.
    - Inside `ait-ai-related-posts`: `extract_for_embedding()` called WordPress core's `get_the_excerpt()`.
    - In WordPress core: `get_the_excerpt()` calls `apply_filters('the_content', ...)`.
    - This caused `ait-ai-related-posts` to call itself recursively in an infinite loop: `extract_for_embedding` $\to$ `get_the_excerpt` $\to$ `the_content` $\to$ `extract_for_embedding` until PHP exhausted the worker's memory.
  - Proved that with `ait-ai-related-posts` deactivated, all posts loaded cleanly in **1.6s to 2.2s** with zero worker bloat.
  - Confirmed DearContentica had zero memory leaks and used no remote HTTP calls.

### Step 11: Real Suggestions Only (commit `b6cb821`)
- **Suggestion Count is a Strict Maximum**: Never pads the box to reach the count by default.
- **Fallback Mode Setting (`fallback_mode`)**:
  - `hide` (default): Only genuine matches from `_dearc_hand_picked` and `dearc_related` are shown. If 0 exist, returns `''` with no HTML, no heading, no empty wrapper, and CSS/JS assets are **not enqueued**.
  - `latest`: Real matches appear under the main heading; filler posts appear in a secondary group under `<h3 class="dearc-heading dearc-heading-fallback">Latest posts</h3>`. If 0 real matches exist, displays only the "Latest posts" section.
- **Analytics Integrity (Reversed Step 3b)**:
  - Real suggestions have `data-related-id="<id>"`.
  - Filler cards have class `dearc-card-fallback` and **no `data-related-id`**.
  - JavaScript excludes filler cards from impression payloads and click events.
  - REST route `/dearcontentica/v1/click` rejects filler IDs with `400 Bad Request` (`not_a_suggestion`).
  - REST route `/dearcontentica/v1/impression` filters out filler IDs.
  - CTR in reports is never diluted by filler posts.
- **Prominent Shortcode Display with Tooltip**:
  - Added copyable `[dearcontentica]` input, one-click copy button, and Dashicons help tooltip on Settings page and post editor screen.
- **Dynamic Asset Cache-Busting**:
  - Frontend CSS and JS are registered with `filemtime()` version strings so edits refresh immediately across browsers.

### Step 12: Per-Post Control and Safety Guards (commit `5933e8a`)
- **Per-Post Hide Control (`_dearc_hide`)**:
  - Added "Hide the Read next box on this post" checkbox in post meta box with nonce verification, `edit_post` capability checks, and sanitization.
  - Obeyed in `auto_place_related()`, `shortcode()`, and `get_related_html()`.
  - Cleaned up in `uninstall.php` across single and multisite.
- **One Box Per Post Per Page**:
  - Enforced via `DearC_Display::$rendered_posts` registry and re-entrancy lock `DearC_Display::$is_rendering`.
  - If multiple `[dearcontentica]` shortcodes exist, only the first renders.
  - If a shortcode renders, auto-placement skips appending a second box.
- **Frontend Loop Safety**:
  - Auto-placement strictly enforces `is_singular( dearc_get_enabled_post_types() ) && is_main_query() && in_the_loop() && get_queried_object_id() === $post_id`.
  - Automatically skipped in feeds (`is_feed()`), REST requests (`REST_REQUEST`), admin views (`is_admin()`), and excerpt generation.
  - **Zero Recursive Filtering**: Suggested cards only call `get_the_title()`, `get_permalink()`, and `get_the_post_thumbnail()`. They **never** invoke `the_content`, `get_the_excerpt`, `apply_filters('the_content')`, `do_shortcode`, or `do_blocks` on candidate posts.
  - Mutual shortcode suggestions (Post A suggests Post B, Post B suggests Post A) execute safely in < 3ms with zero recursion.
- **Conflicting Plugins Notice**:
  - Settings page detects active third-party related-posts plugins (`ait-ai-related-posts`, `yet-another-related-posts-plugin`, `contextual-related-posts`, Jetpack related posts).
  - Displays warning notice: *"Another related-posts plugin is active (%s). Showing two boxes can confuse readers and slow pages."*

---

## 5. Development & Testing Workflow

### Working Environments:
- **`wordpress07`** (`d:\laragon\www\wordpress07\wp-content\plugins\dearcontentica`): Main development repository. **Read-only for diagnostics.** Never perform destructive bulk database operations here.
- **`wpeval`** (`d:\laragon\www\wpeval\wp-content\plugins\dearcontentica`): Clean evaluation site with only DearContentica active. All destructive tests, post creations, and test assertions must run here.
- **PHP Path**: `D:\laragon\bin\php\php-8.3.28-Win32-vs16-x64\php.exe`.

### Key Utility & Test Scripts (in artifact scratch directory):
- **Sync Code to wpeval**:
  ```powershell
  & "D:\laragon\bin\php\php-8.3.28-Win32-vs16-x64\php.exe" "scratch/sync-to-wpeval.php"
  ```
- **Run Step 11 Test Suite** (27 tests):
  ```powershell
  & "D:\laragon\bin\php\php-8.3.28-Win32-vs16-x64\php.exe" "scratch/test-step-11.php"
  ```
- **Run Step 12 Test Suite** (17 tests):
  ```powershell
  & "D:\laragon\bin\php\php-8.3.28-Win32-vs16-x64\php.exe" "scratch/test-step-12.php"
  ```
- **Regenerate Localization POT**:
  ```powershell
  & "D:\laragon\bin\php\php-8.3.28-Win32-vs16-x64\php.exe" "scratch/generate-pot.php"
  ```
- **Rebuild Distribution Zip**:
  ```powershell
  & "D:\laragon\bin\php\php-8.3.28-Win32-vs16-x64\php.exe" "scratch/build-zip.php"
  ```

---

## 6. Critical Rules for Claude & Future Agents

1. **DO NOT PUSH COMMITS**:
   - The user has explicitly mandated that all git commits remain local. Do not run `git push`.
2. **DO NOT TOUCH WORDPRESS07 CONTENT**:
   - Never run bulk post deletions, resets, or destructive tests on `wordpress07`. Use `wpeval`.
3. **PRESERVE ZERO-RECURSION DESIGN**:
   - Never call `the_content`, `get_the_excerpt`, `apply_filters('the_content')`, `do_shortcode`, or `do_blocks` when rendering candidate cards in `get_related_html()`.
4. **ANALYTICS INTEGRITY**:
   - Never allow fallback filler posts to receive `data-related-id` or be accepted by REST tracking endpoints. Keep CTR calculations pure.
5. **POWERSHELL SYNTAX**:
   - When proposing PowerShell commands, remember statement separators are `;` (not `&&`), and binary paths require the call operator `& "path/to/binary"`.
