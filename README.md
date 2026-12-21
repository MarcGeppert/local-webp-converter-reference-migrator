# Local WebP Converter & Reference Migrator

**Version 1.2.2 · Webdesign Geppert**

## What is this plugin?

A local image-conversion and migration tool for WordPress. It creates WebP versions of eligible images on your own server and updates supported stored references to use them.

It also keeps the original files and a database change journal so that migration changes can be rolled back with checks for later edits.

## Who is this for?

- WordPress site owners who want to convert existing images without an external conversion service.
- WooCommerce stores where product image IDs and gallery assignments must remain stable.
- Agencies handling established sites whose image URLs appear in page-builder data, product descriptions and other stored content.

## What does it do?

- Uses a supported local Imagick or GD encoder, with configurable quality and an option to skip output that is not smaller than the original.
- Preserves attachment IDs and associated information such as alt text and captions.
- Handles orientation and transparency, and leaves detected animated formats outside the conversion path.
- Updates supported local image references in content, metadata and options, including serialized values and JSON-escaped URLs.
- Processes work through a resumable queue with pause, retry and progress reporting.
- Records database changes and checks for conflicts during publication and rollback.
- Supports dashboard processing, scheduled processing and a WP-CLI command.

## What benefits does it bring exactly?

| Everyday problem | Practical benefit |
|---|---|
| Conversion services charge per image or require external uploads. | Encoding runs locally, without that service's API keys or conversion credits. Hosting resources are still used. |
| Replacing image attachments could break product galleries. | Existing attachment IDs remain in place. |
| Old image URLs are embedded inside builder or metadata fields. | Supported reference migration reduces manual URL replacement work. |
| A large conversion cannot finish in one request. | Checkpointed batches can resume unfinished work. |
| A later edit changes a value that was previously migrated. | Guarded rollback avoids blindly overwriting that newer value. |

Smaller output files can reduce image transfer size. The actual saving depends on the source image, chosen quality and encoder; some images should be skipped.

## Where do I use it?

Open **Tools / Werkzeuge → Local WebP**. Review the settings and try a small, backed-up sample before a larger migration.

Originals are retained, so conversion needs additional disk space. The plugin is not a CDN, remote-image downloader or replacement for a complete site backup. Changing quality does not re-encode conversions already created. Conflicted rollback entries and uncertain database writes require review. Custom storage or reference formats outside the supported locations need their own check.

**Requirements:** WordPress 6.2+, PHP 8.0+, local writable image storage, a WebP-capable Imagick or GD encoder, and the required transactional database support. WooCommerce is optional. English and formal German interfaces are included.


## Release and support

Version 1.2.2 aligns the package and translations with its WordPress.org submission name.

[Report an issue](https://github.com/MarcGeppert/local-webp-converter-reference-migrator/issues). Do not post passwords or customer data.

Licensed under GPL-2.0-or-later; see [LICENSE](LICENSE). WordPress.org contributor: [geppert](https://profiles.wordpress.org/geppert/).

## Updating an older GitHub installation

Deactivate the old `wdg-local-webp-migrator` copy before activating this package. Its folder is now `local-webp-converter-reference-migrator`. Never activate both copies together. Internal settings, database identifiers and hooks are preserved; keep the previous ZIP for rollback.
