# Changelog

All notable changes to Unified Inbox are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.2.15] - 2026-12-29

### Fixed
- Fixed **missing quoted message and `"On ..., ... wrote:"` line** caused by TinyMCE failing to load `../program/js/tinymce/themes/silver/theme.min.js` (HTTP 404): `unified_inbox.js` now resolves TinyMCE's `base_url` as an absolute URL directly from the loaded `<script src*="tinymce">` tag (with `asset_url()` and `theme.min.js`/`theme.js` checks in `unified_inbox.php`).
- Added an automatic **plain-text fallback watchdog** (2.5s timeout + promise rejection handler) so if TinyMCE ever fails to initialize, any hidden editor shell is removed and the populated `<textarea>` (with `"On ..., ... wrote:"` and the full quote) stays visible instead of showing a blank box.
- Fixed `.unified-tb-btn[hidden]` so `display: inline-flex !important` no longer overrides the `hidden` attribute on the **Plain text** button before TinyMCE finishes loading.

## [0.2.14] - 2026-12-29

### Added
- Added a native Roundcube **From identity selector** (`<select>`) on the Reply screen backed by `$rc->user->list_identities()`, automatically pre-selecting the identity matching the address the original message was sent to (`To` → `Cc` → `Delivered-To` → `X-Original-To` → `Envelope-To` → account identity → default). Changing the identity updates the reply hint live, and submitting strictly validates `_identity_id` against the logged-in user's identities (using the matching Gecka account SMTP server when applicable).

### Fixed
- Hardened quoted-message population inside TinyMCE by moving quote insertion to `init_instance_callback` with a delayed empty-body safety check, using `style="display:none"` on the hidden seed textareas, calling `initComposeEditor()` on `window.load` (guarded against double-init), and raising `fetch_reply_context()`'s body fetch cap to match `fetch_message()`.

## [0.2.13] - 2026-12-29

### Fixed
- Fixed **empty password / missing primary account** when switching from Unified Inbox back to the main individual email address: `unified_inbox.js` now captures the already-active Gecka account ID before setting the dropdown to `Unified Inbox`, and navigates directly to `./?_task=mail&_mbox=INBOX` instead of letting Gecka's `plugin_switchIdent_switch()` re-switch the primary account onto an empty `$_SESSION['password_iswitch']`.
- Fixed **missing original email** in the Reply editor by replacing `rcube::Q()` (which injects `<br />` tags and can drop large HTML strings inside `<textarea>`) with `htmlspecialchars(..., ENT_QUOTES | ENT_SUBSTITUTE, $charset)`, adding a raw-body fallback in `fetch_reply_context()`, and adding a plain-text fallback inside TinyMCE's `init` handler if the HTML quote renders empty.

## [0.2.12] - 2026-12-29

### Fixed
- Integrated Roundcube's bundled **TinyMCE** rich-text editor into the Reply / Reply All view (with a clean **HTML / Plain text** toggle, `multipart/alternative` sending in `UnifiedInboxMailer`, and Roundcube Elastic dark-mode styling) and fixed raw HTML leaking into the reply quote by stripping HTML comments and HTML inside mislabeled `text/plain` parts.
- Removed Elastic's `.header` class from `.unified-reader-bar` and forced `order: 0` on toolbar items, plus wired **Cancel** / **Back** on the Reply pane to in-place Ajax loading (`data-pane-url`)—eliminating the **Move** button jumping under **Delete** on full-page loads or after cancelling a reply.
- Added an AI-written code disclaimer to `README.md`.

## [0.2.11] - 2026-12-28

### Fixed
- Fixed **quoted-printable double-decoding** in `UnifiedInboxImapReader`: `rcube_imap_generic::handlePartBody()` already decodes `quoted-printable` / `base64` when passed the transfer encoding, and calling `quoted_printable_decode()` a second time whenever `/=[0-9A-F]{2}/i` matched corrupted URL query parameters such as eBay's image renderer (`tag=XX9b85b8-...` → `tag9b85b8-...`, `imgWidth=...` → `imgWidthD8`, `imgHeight=...` → `imgHeightD8`, `length=...` → `lengthD8`). Tracked `$already_decoded` from `fetch_part_body_robust()`, guarded `decode_transfer_body_if_needed()` against re-decoding HTML that already has plain attributes and no raw `=3D` escapes, and applied the same `$cid_decoded` guard in `build_cid_map()`.

## [0.2.10] - 2026-12-28

### Fixed
- Converted **Flag / Unflag** and **Mark read / Mark unread** to in-place Ajax POST requests (CSRF-protected JSON endpoint in `message_operation_action()`) that update both the reading pane and the selected list row's unread dot/star icon without reloading the page—eliminating the post-action toolbar jump where **Move** slipped under **Delete**.
- Removed `p > img { max-width: 100%; }` and `overflow-wrap: anywhere` on `p` inside the preview iframe so nested eBay item images (`<td><p><img ...></p></td>`) keep their natural dimensions instead of collapsing to `0px`.

## [0.2.9] - 2026-12-28

### Fixed
- Fixed HTTP `200 OK` images inside eBay/table-based HTML emails collapsing to `0px` width by removing global `table { max-width: 100%; }`, `overflow-wrap: anywhere`, and `overflow-y: hidden` from the preview iframe's `html, body` (keeping `max-width: 100%` scoped to standalone `p > img` / `.unified-message-html > img` while `.unified-message-html` scrolls horizontally if needed).
- Eliminated `ResizeObserver` feedback/re-entrancy issues in `sizeMessageFrame()` by guarding execution, measuring both `body.scrollHeight` and `documentElement.scrollHeight`, and only resetting height to `1px` on initial load rather than inside observer callbacks.
- Stabilized the reading-pane toolbar so **Move** never shifts or slips under **Delete** when toggling **Flag/Unflag** or **Mark read/unread** (fixed `min-width` on toggle buttons, `flex-wrap: wrap` with `height: auto`, `position: static`, and removed Elastic's `role="toolbar"` collision).

## [0.2.8] - 2026-12-28

### Fixed
- Fixed **Flag / Unflag** and **Mark read / Mark unread** failing silently because `UnifiedInboxImapReader::set_message_flag()` called non-existent `rcube_imap_generic::setFlag()` / `unsetFlag()` instead of `flag()` / `unflag()`. Also added a `flag(..., 'DELETED')` fallback guard in `move_message()` and `delete_message()`.
- Replaced fragile Elastic icon-font button classes in the reading-pane toolbar with self-contained inline SVG icons and visible labels (`.unified-tb-btn`) for Reply, Reply all, Mark read/unread, Flag/Unflag (amber star when flagged), Move, and Delete, with full `html.dark-mode` styling.

## [0.2.7] - 2026-12-28

### Fixed
- Switched the reading-pane iframe and its `srcdoc` document to `no-referrer` (`<meta name="referrer" content="no-referrer">` + `referrerpolicy="no-referrer"` on `<iframe>` and every washed `<img>` tag) so external CDNs with hotlink protection like `secureir.ebaystatic.com` don't reject the webmail `Referer` header (and private webmail hostnames are never leaked).
- Added URL-encoded `cid:` key variants in `build_cid_map()` and trimmed empty `&nbsp;`/`<br>` spacer `<div>` tags in marketing HTML emails.

## [0.2.6] - 2026-12-28

### Fixed
- Replaced colliding `#message-header` / `.header-content` / `.header-headers` / `.headers-table` / `#message-content` markup in the reading pane with isolated `unified-reader-header`, `unified-reader-meta` (`<dl>`), `unified-reader-content`, and `unified-remote-notice` elements. Roundcube Elastic hides `.header-headers` by default unless `.header-content.details-view` is active and reserves blank height via `min-height`, which caused only the subject to show above an empty gap.
- Added raw header fallbacks in `UnifiedInboxImapReader::fetch_message()` for `To`, `Cc`, `Subject`, and `Date` (matching `From`).
- Added light and `html.dark-mode` styling for the reading pane metadata grid, remote-image banner, and attachments.

## [0.2.5] - 2026-12-28

### Fixed
- Added inline `cid:` image embedding (`collect_inline_images` + `build_cid_map`) so inline MIME images render inside the sandboxed frame without broken icons.
- Normalized protocol-relative image URLs (`//host/...` → `https://host/...`) before `rcube_washtml::wash()` so CDNs like eBay load properly when remote images are enabled, and replaced the broken relative `blocked.gif` placeholder inside `srcdoc` with an inline SVG placeholder.
- Used `referrerpolicy="strict-origin-when-cross-origin"` on the reading-pane iframe (never exposes query parameters/message UIDs, while staying compatible with image CDNs).
- Tightened iframe height measurement (resets height before measuring with `ResizeObserver`) and collapsed excessive `<br>` chains and empty spacer `<p>` tags to reduce extra vertical spacing.

## [0.2.4] - 2026-12-28

### Fixed
- Added an in-place Ajax endpoint (`plugin.unified_inbox_pane`) so selecting a message updates only the reading pane instead of reloading the page and jumping the message list back to the top (with `history.pushState`/`popstate` support and `sessionStorage` scroll restoration after POST actions).
- Isolated every rendered message body inside a sandboxed `srcdoc` iframe (no `allow-scripts`, `<base target="_blank">`, auto-resizing height) and removed `<body>` from `rcube_washtml` allowed elements so message HTML/CSS/fonts/wide tables can never alter Roundcube's font or shift the navigation bar.

## [0.2.3] - 2026-12-28

### Fixed
- Replaced conflicting `table.messagelist`, `.searchbar`, and `.pagenav` markup with isolated `unified-messagelist`, `unified-searchbar`, and `unified-list-footer` components so Roundcube Elastic's `line-height: 2em` / `padding-left: 1.5em` / `flex-wrap` rules no longer break row alignment or truncation.
- Formatted list senders to concise display names (full RFC 5322 address preserved in tooltip) and dates to compact Roundcube-style timestamps (`HH:MM`, `M j`, `YYYY-MM-DD`).
- Added native Roundcube unread dot, clean amber star icon for flagged rows (without turning the entire row red), and full `html.dark-mode` support.

## [0.2.2] - 2026-11-29

### Fixed
- Fixed message bodies failing to render for single-part, `quoted-printable`, `base64`, non-UTF-8 (`BODYSTRUCTURE` parameter pair charset parsing), and `message/rfc822` (`.eml`) messages.
- Hardened `rcube_washtml` HTML sanitization for Roundcube 1.7 / PHP 8.4 (`<meta charset="UTF-8" />` normalization, UTF-8 scrubbing, and automatic fallback to `text/plain` or extracted text when HTML sanitization returns empty).
- Removed the redundant "Accounts included" section from `#layout-sidebar` and moved account selection access directly to the sidebar header settings action.
- Refined Elastic DOM structure and styles (`#message-header`, `#message-objects`, `#attachment-list`, `#messagelist`, and toolbar actions) for closer native integration.

## [0.2.1] - 2026-11-29

### Fixed
- Integrated Unified Inbox into Roundcube Elastic's native 4-pane mail shell (`#layout-sidebar`, `#layout-list`, `#layout-content`) via `skins/elastic/templates/unified_inbox.html`, including support for Elastic child skins via `skin_extends`.
- Restored and hardened `Unified Inbox` inside Gecka `ident_switch`'s `#plugin-ident_switch-account` dropdown using capture-phase `change` interception so it works regardless of plugin load order in `$config['plugins']`.
- Removed obsolete `templates/plugin.html` and avoided duplicate `unified_inbox.js` inclusion.
- Added unified virtual folders (`Unified Inbox`, `Unread`, `Flagged`, `Sent`, `Trash`) and sidebar account filtering.

## [0.2.0] - 2026-11-29

### Added
- **Phase 2 Filter & Cache**: Account filter selector, Unread-only toggle, sender/subject search, Refresh button, and `UnifiedInboxCache` per-user session header cache with automatic invalidation.
- **Phase 3 Message Operations**: Mark Read / Mark Unread (`\Seen`), Flag / Unflag (`\Flagged`), Move to any folder on the originating IMAP account, and Delete (Trash move or expunge) via CSRF-protected POST actions.
- **Phase 4 Reply Integration**: `UnifiedInboxMailer` and `plugin.unified_inbox_reply` composer for Reply and Reply All using the originating Roundcube identity, Gecka/Roundcube SMTP configuration, `In-Reply-To` / `References` threading headers, and Sent folder append.
- Configurable `unified_inbox_per_page` and `unified_inbox_cache_ttl` options in `config.inc.php.dist`.

### Security
- Enforced Roundcube CSRF token validation (`$rc->check_request()`) on preference saves, message operations, and reply submissions.
- Retained `rcube_washtml` sanitization and default remote-image blocking.

## [0.1.14] - 2026-11-28

### Fixed
- Preserved raw RFC 5322 `From` header fallback when parsed `from` header objects are empty.
- Normalized bare angle-bracket sender values and tightened HTML paragraph margins.
