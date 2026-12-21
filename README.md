# Local WebP Converter & Reference Migrator

Read the [plain-language plugin guide](PLUGIN-GUIDE.md) and [version history](CHANGELOG.md).

**Author:** Marc Geppert — [Webdesign Geppert](https://webdesign-geppert.de/)  
**License:** GPL-2.0-or-later  
**Requires:** WordPress 6.2+, PHP 8.0+, Imagick or GD with WebP support, InnoDB tables

100% local, zero-API-key WordPress WebP migration plugin that preserves attachment IDs, updates stored database references safely (including serialized arrays and builder JSON), keeps original files intact, and provides a transactional 1-click rollback.

## Settings and worker controls

Quality applies when a file is first encoded. Existing conversions are immutable and keep their original quality, including after a retry or rollback. Changing quality does not re-encode old files. The size guard applies to fresh output and cached output before first activation, including at the final checkpoint. Existing active mappings remain unchanged when this setting changes, so published URLs remain valid. If a stricter size setting rejects an unfinished job, its originals, checkpoint and cached output remain available; changing the setting back and retrying can resume it.

Pause and rollback requests are checked from the database before each scan, conversion or reference step. An already running step finishes its atomic work; no later step is started after the worker observes the request. Browser polling stops immediately on an expired session, or after three consecutive connection failures, and offers reload or manual retry. Background cron processing is independent of browser connectivity.

Attachment metadata uniqueness and exact planned values are checked again under InnoDB repeatable-read range locks during final publication. Concurrent inserts into that attachment's metadata range wait until commit; edits committed before the lock cause a conflict. WordPress does not impose a permanent unique constraint on these metadata keys, so unrelated code can still insert duplicates after the transaction ends. Recursive, excessive-depth or excessive-branch serialized data is rejected without saving a partial rewrite.

## WP-CLI Usage

```bash
wp wdg-webp status
wp wdg-webp start
wp wdg-webp run --batches=20 --seconds=8
wp wdg-webp pause
wp wdg-webp resume
wp wdg-webp retry
wp wdg-webp rollback
```


## 1.1.0

Move the WebP dashboard to Tools and update dashboard redirects.

## Download and installation

Download the plugin ZIP from [GitHub Releases](https://github.com/MarcGeppert/wdg-local-webp-migrator/releases). In WordPress, open **Plugins → Add New → Upload Plugin**, select the ZIP, install it, and activate it. See [the plugin guide](PLUGIN-GUIDE.md) for requirements and use.

## Support and publishing status

Report reproducible problems or feature requests through [GitHub Issues](https://github.com/MarcGeppert/wdg-local-webp-migrator/issues). Include your WordPress, PHP, WooCommerce (if applicable), and plugin versions. Do not include passwords, access tokens, or customer data.

WordPress.org author: [geppert](https://profiles.wordpress.org/geppert/). This repository does not imply WordPress.org directory approval. GitHub releases alone do not enable automatic updates in WordPress.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE) for the GNU GPL version 2 text; the plugin may be used under version 2 or any later version.
