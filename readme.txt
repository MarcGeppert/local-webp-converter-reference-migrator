=== Local WebP Converter & Reference Migrator ===
Contributors: geppert
Tags: webp, image optimization, media library, performance, local
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.2.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Convert local media to WebP, preserve attachment IDs, update stored references, and roll back supported migrations.

== Description ==

**Local WebP Converter & Reference Migrator** converts your WordPress media library to modern WebP **100% locally on your own server** — no third-party SaaS account, no API keys, and no monthly credit limits.

Unlike drop-in proxy or URL-rewrite-only plugins, it migrates your WordPress attachments cleanly while keeping every original file safely on disk:

* **Imagick & GD Auto-Detection:** Uses PHP Imagick (when available with WebP support) or GD with automatic JPEG EXIF orientation normalization and full alpha transparency preservation.
* **Preserves Attachment IDs & Metadata:** Featured images, WooCommerce product galleries, alt text, captions, and attachment IDs stay 100% intact.
* **Skip-If-Larger Guard & Configurable Quality:** Configure WebP quality (50–100, default 82) and automatically skip files where WebP is not smaller than the original. Animated GIF/APNG/AVIF files are detected and preserved untouched.
* **Serialized-Safe Reference Migration:** Rewrites local upload URLs across posts, pages, product descriptions, postmeta, termmeta, taxonomy descriptions, and WordPress options — keeping PHP serialized array lengths valid and preserving JSON-escaped builder URLs (Divi, Elementor, Gutenberg).
* **InnoDB Transactional Journal & 1-Click Guarded Rollback:** Every database update uses compare-and-swap validation and records a recovery journal entry. Rolling back restores previous database values without overwriting later manual edits.
* **Resumable Queue & WP-CLI Support:** Processes large libraries in safe, locked batches via the dashboard, on-demand WP-Cron, or `wp wdg-webp run` (WP-CLI).
* **Multi-Cache Invalidation & Bilingual UI:** Automatically invalidates WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, SG Optimizer, WP Fastest Cache, Divi, and Elementor caches. Ships in English and formal German (`Sie`).

Developed by Marc Geppert at [Webdesign Geppert](https://webdesign-geppert.de/).

== Installation ==

1. Create a fresh backup of your database and `wp-content/uploads/` directory before running any bulk media migration.
2. Upload `local-webp-converter-reference-migrator` to `/wp-content/plugins/` or install via **Plugins → Add New**.
3. Activate the plugin and open **Tools → Local WebP**.
4. Review your preferred WebP quality and settings, then click **Scan & Convert All Existing Images**.

== Frequently Asked Questions ==

= How do I replace an older GitHub build? =
Deactivate the older `wdg-local-webp-migrator` copy before activating this package. The folder is now `local-webp-converter-reference-migrator`. Do not activate both copies together. Existing settings and database identifiers are preserved.


= Does this require an external API key or paid credits? =
No. All conversions run locally using your server's PHP Imagick or GD extension.

= Are my original JPEG/PNG files deleted? =
No. Original files remain untouched on disk so external links, emails, and rollback always stay intact.

= Does it work with WooCommerce? =
Yes. It preserves product featured image IDs and gallery IDs, skips order/customer records during reference sweeps, and declares full WooCommerce HPOS compatibility.

= Do changed settings re-encode existing conversions? =
No. Quality applies to new encodings; existing converted files retain their original quality, including retries and rollbacks. The size guard checks fresh and cached output before first activation, including the final checkpoint. Already active mappings remain unchanged so published URLs stay valid. A job rejected by a stricter size setting retains its original files and checkpoint and can be retried after changing that setting.

= How quickly does pause or rollback take effect? =
The worker checks the latest database flags before each scan, conversion or reference step. An already running step finishes safely before stopping forward work. A lost browser connection does not stop independent cron work. Expired sessions require a page reload; persistent connection failures stop polling after three attempts and offer manual retry.

= How are concurrent attachment edits handled? =
Final publication rechecks metadata uniqueness and planned values under InnoDB repeatable-read range locks. Conflicting edits are rejected, and inserts into the locked attachment range wait until commit. This protects the publication transaction; it cannot prohibit another plugin from inserting duplicates after commit. Recursive or excessively complex serialized values are rejected without saving a partial rewrite.

= What happens if reference rewriting or rollback fails? =
Large image lists are rewritten in bounded batches, including JSON URLs that mix literal and escaped slashes. Other JSON content and its original formatting stay intact. A replacement failure stops processing without saving an empty replacement. Reference writes stop if their transaction cannot start or its commit cannot be confirmed. Database read failures leave rollback pending for retry; existing empty values can also be restored. Completion updates for mappings and jobs are transactional.

= What happens if an image cannot be queued? =
A media scan stops before advancing its checkpoint when queue storage fails. Uploads and attachment edits still complete; an automatic queue failure appears in the dashboard's last error. Start a media scan after resolving that error to enqueue the missed image. The queue's Retry action only covers jobs that already exist. If starting a scan or retrying jobs cannot reset the queue, the action reports an error and does not resume processing; try the action again after resolving the storage problem.

= Which URL ports are treated as local? =
Relative uploads paths and the configured hostname are supported. Standard HTTP and HTTPS URLs, including their explicit default ports, remain compatible. A non-default port must match the configured uploads URL, so another service on the same hostname is not rewritten.

== Changelog ==

= 1.2.2 =
* Avoid PHP deprecation warnings when checking null or other non-text values for image references.
* Align the plugin folder, text domain and translations with the WordPress.org display name.
* Verify compatibility with WordPress 7.2.
* Rename the GitHub repository to match the WordPress.org slug.


= 1.2.1 =
* Prepare WordPress.org submission metadata, correct the contributor account, include the GPL license, and tidy release documentation. Preserve the 1.2.0 feature fixes.

= 1.2.0 =
* Hardened reference sweeps against corrupt or deeply nested serialized rows: unreadable values are logged and skipped without stalling the cursor, and trimmed `'b:0;'` boolean values are preserved.
* Fixed reference URL boundary matching so HTML-entity-encoded attributes (`&quot;...&quot;`) and pipe-delimited builder lists (`a.jpg|https://...`) rewrite reliably while foreign-host URLs stay untouched.
* Bounded reference sweep queries by primary-key windows (50 rows per batch), replaced `postmeta` order subqueries with a `LEFT JOIN`, and eliminated quadratic path merging.
* Switched animated PNG/GIF/AVIF/HEIF detection to bounded streaming header/chunk parsing (with instant bypass for JPEG/BMP/TIFF) to eliminate memory spikes and APNG false positives.
* Improved Imagick encoding with CMYK-to-sRGB conversion prior to metadata stripping, safe frame-0 extraction for multi-frame TIFF/ICO inputs, and updated `_wp_attachment_metadata` dimensions after EXIF auto-rotation.
* Improved GD memory release, bracketed filename sibling discovery via `DirectoryIterator`, non-destructive `maps` upsert, per-thumbnail `skip_if_larger` handling, and dedicated missing-file exception status mapping.
* Hardened rollback with explicit core table whitelisting and post-rollback state cleanup; prevented daily scans from resetting active scans or rolled-back jobs; ignored post revisions, autosaves, and `rewrite_rules`.
* Stopped idle dashboard polling once active work finishes, styled connection notices and localized status badges, moved textdomain loading to `init`, and added complete formal German (`Sie`) translations for runtime notices.

= 1.1.0 =
* Move the WebP dashboard to Tools and update dashboard redirects.

= 1.0.3 =
* Check forward transaction and queue reset failures, preserve recovery guarantees, and discover and replace mixed JSON slash escaping.

= 1.0.2 =
* Bound large reference replacements, preserve rollback and scan retry state on database failures, restore empty values, and keep foreign-port URLs unchanged.

= 1.0.1 =
* Bound recursive reference inspection, normalize all EXIF orientations, lock and recheck attachment metadata, respect control flags and limit browser retries.

= 1.0.0 =
* Initial public release by Marc Geppert (Webdesign Geppert).
* Dual Imagick + GD WebP encoder with EXIF auto-orientation, transparency preservation, and skip-if-larger guard.
* Checkpointed resumable queue, serialized-safe DB reference migrator, InnoDB recovery journal, guarded rollback, and WP-CLI commands.
* Multi-cache invalidation and complete English + formal German (`de_DE` / `de_DE_formal`) translations.
