# Local WebP Converter & Reference Migrator — Changelog

## 1.2.2 — WordPress.org naming and compatibility

- Treat null and other non-text values as having no image references, avoiding PHP 8.3 deprecation warnings during reference discovery.

- Align the folder, main file, translation domain and language filenames with `local-webp-converter-reference-migrator`.
- Rename the GitHub repository to the same slug while retaining its history.
- Verify WordPress 7.2 compatibility; preserve internal settings, table names and hooks.


## 1.2.1 — WordPress.org submission preparation

Prepare WordPress.org submission metadata, correct the contributor account, include the GPL license, and tidy release documentation. Preserve the 1.2.0 feature fixes.

## 1.0.0 — initial build

Introduced local Imagick/GD encoding, retained originals and attachment IDs, configurable quality, a skip-if-larger check, resumable processing, stored-reference migration, a database journal, guarded rollback, WP-CLI support and cache integrations.

## 1.0.1 — bound work and protect publication

- Bounded recursive/complex reference inspection to avoid runaway traversal.
- Corrected normalization for all eight EXIF orientations.
- Added metadata conflict checks and database locking around final attachment publication.
- Checked current pause/stop/rollback flags between processing steps.
- Clarified existing-output behavior when quality or size settings change.
- Limited browser retries and surfaced expired sessions or repeated connection failures.

## 1.0.2 — preserve recoverable state

- Reworked large reference replacements into bounded batches so large galleries are preserved.
- Kept rollback pending when required reads or writes failed and allowed restoration of originally empty values.
- Retained media-scan checkpoints when queue storage failed, allowing a later retry to discover missed work.
- Left URLs on unrelated non-default ports unchanged.

The migration now distinguishes a completed step from a step that merely attempted to write. Recovery information remains available on the tested failure paths.

## 1.0.3 — transaction and queue failure reporting

- Stopped forward reference processing when a transaction could not start or its commit could not be confirmed.
- Reported queue-reset failures without falsely restarting processing.
- Discovered and rewrote JSON image URLs containing mixed literal/escaped slashes while preserving unrelated content bytes.
- Preserved recovery information instead of reporting unconfirmed work as completed.

## 1.1.0 — Tools placement

Moved the dashboard to Tools / Werkzeuge and updated its redirects.

## 1.2.0 — reliability, streaming image checks, and bounded sweeps

- Prevented reference-sweep deadlocks on corrupt, deeply nested, or oversized serialized rows by skipping unreadable columns with a notice while always advancing the cursor, and trimming serialized values before `'b:0;'` checks.
- Fixed URL lookbehind and boundary patterns so HTML-entity-encoded (`&quot;...&quot;`) and pipe-delimited (`a.jpg|https://...`) URLs rewrite cleanly while foreign hosts and non-default ports remain untouched.
- Bounded reference sweeps to 50 rows per step over primary-key windows with sparse-gap fast-forwarding, replaced the `postmeta` order subquery with a `LEFT JOIN`, and removed quadratic path merging.
- Rewrote animated image detection to bypass JPEG/BMP/TIFF immediately and stream-parse PNG chunk headers, GIF frames (64 KB buffer), and AVIF/HEIF headers (128 bytes) without loading large files into RAM.
- Added Imagick CMYK-to-sRGB conversion before `stripImage()`, safe frame-0 handling for multi-frame TIFF/ICO files, and refreshed `_wp_attachment_metadata` width/height after EXIF orientation rotation.
- Freed raw GD image buffers immediately after decoding, guarded canvas allocation, switched sibling crop discovery to `DirectoryIterator` for bracketed filenames, preserved active `maps` rows on upsert, and kept non-main thumbnail `skip_if_larger` failures as warnings instead of aborting the attachment.
- Added explicit WordPress core table whitelisting and stale-state cleanup to rollback, prevented daily scans from interrupting in-progress scans or re-queuing rolled-back jobs, and skipped post revisions, autosaves, and `rewrite_rules`.
- Stopped dashboard polling when idle, added styling for connection notices and localized status badges, moved `load_plugin_textdomain()` to `init`, improved PHPCS/PCP compliance, and localized runtime error/status strings in English and formal German (`Sie`).

## What remains deliberately unchanged

Original image files remain on disk. Existing conversions keep the quality with which they were encoded. Rollback checks for newer edits instead of blindly overwriting them. A lost database connection during commit can still leave an uncertain outcome; the plugin reports that uncertainty for review.
