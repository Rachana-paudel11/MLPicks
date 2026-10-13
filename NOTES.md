# DearContentica: project notes
Goal: free WordPress plugin that shows a "Read next" box of related content. Paid/AI features come later.
Rules:
- Prefix everything with `dearc_`. Text domain `dearcontentica`. GPL v2+.
- Works for any post type and any language (use Unicode-safe text handling; no English-only logic).
- Speed: NEVER compute suggestions while a visitor loads a page. Compute in the background when content is published or edited, save to table `{prefix}dearc_related`, and only read saved rows when displaying.
- Privacy: no personal data. Never store IP, user ID, cookies, or user agent. Click tracking stores only daily counts per post pair, on the site's own database.
- Must work with page-caching plugins (no per-visitor PHP output in the box).
- Security: sanitize all input, escape all output, nonces and capability checks on admin actions, `$wpdb->prepare` for every query with variables.
- Fallback: if a post has no saved matches, show recent posts of the same type.
- No machine learning in the core plugin yet. Meaning matching (embeddings) is an optional add-on later.
- One small task at a time. Show a plan first. Do not add features I did not ask for.
Table: dearc_related(post_id, related_post_id, score, updated_at).
Git rules: commit after every task that passes its checks, with a message in the form 'Task N: short description'. Allowed git commands without asking: status, add, commit, log, diff. Ask me before anything else. Never run reset --hard, push --force, clean -f, or any command that deletes history or work. Never run git push; I do that myself. Never commit secrets or API keys.
