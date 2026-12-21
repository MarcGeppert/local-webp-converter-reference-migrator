# Local WebP Converter & Reference Migrator — changes from 1.0.0 to 1.1.0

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

## What remains deliberately unchanged

Original image files remain on disk. Existing conversions keep the quality with which they were encoded. Rollback checks for newer edits instead of blindly overwriting them. A lost database connection during commit can still leave an uncertain outcome; the plugin reports that uncertainty for review.

## Documentation delivery

Added the human guide and this history. Executable behavior remains the verified 1.1.0 build.
