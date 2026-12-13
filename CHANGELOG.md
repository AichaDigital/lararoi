# Changelog

All notable changes to `lararoi` will be documented in this file.

## [v1.3.0] - 2026-12-13

### Changed

- **Minimum framework versions raised to Laravel 12.77 and Laravel 13.46: `illuminate/*` is now `^12.77||^13.46`.** Reason: advisory PKSA-t3j2-z489-s8s7 (GHSA-4829-mfp9-g3rr, operator injection in the two-argument form of `whereRelation()`, `wherePivot()` and `whereNot()`) affects `laravel/framework` below 12.77.0 on the 12.x line and below 13.46.0 on the 13.x line. Both Laravel lines stay supported and tested. Applications on an older Laravel release must update the framework within their line; until they do, Composer keeps resolving v1.2.0. No API, schema or configuration change. (AID-2550)

## [v1.2.0] - 2026-11-07

Minor: adds public surface — `Support\LararoiConfig`, `Exceptions\InvalidConfigurationException` and the `LARAROI_` environment variable names. No schema change; configs published by v0.5.0 and v1.0.0 keep working unchanged.

### Fixed
- **A `config/lararoi.php` published by an older release keeps working after `composer update` + `php artisan migrate`, with no re-publish** (AID-1885, CONSTITUTION §13.5). Every `lararoi.*` read now carries its own default at the read point: the per-consumer mapper read gained an explicit `null` default, and `lararoi:dev:list-providers` shows the order the provider manager actually resolved instead of an empty list when `providers_order` is absent. Retired keys (`logging`, `models.vat_verification.primary_key`/`foreign_key`) are ignored.

- **A numeric value from `.env` no longer crashes the cache** (AID-1885). `CACHE_TTL=3600` reached `Carbon::addSeconds()` as the string `"3600"` and threw a `TypeError` in `VatVerification::isExpired()`, so any consumer with that line in its `.env` broke every cached verification. Every scalar setting (`cache.enabled`, `cache.ttl`, `timeout`, `tracking.enabled`, `vies.test_mode`, `provider_config.*.enabled`, `provider_config.isvat.use_live`) is now read through `Support\LararoiConfig`, which parses it at the read point: integers accept `3600`/`"3600"` and throw the new `InvalidConfigurationException` (naming the key, never the value) on anything else; booleans accept `true/false`, `1/0`, `on/off`, `yes/no`, and any other scalar keeps its 1.x reading (PHP truthiness) with a one-time warning in the log.

### Deprecated
- **Unprefixed environment variable names.** Every variable is now read as `LARAROI_<NAME>` first (`LARAROI_CACHE_TTL`, `LARAROI_API_TIMEOUT`, `LARAROI_VATLAYER_KEY`, ...); the old names (`CACHE_TTL`, `API_TIMEOUT`, `VATLAYER_KEY`, ...) are still read as a fallback and stop being read in 2.0. They collide with the host application's own variables. A config published by an earlier release keeps reading the names it was written with.

### Planned for 2.0
- Stop reading the unprefixed environment variable names (only `LARAROI_*` remains).
- Reject unrecognised boolean values with `InvalidConfigurationException` instead of reading them by PHP truthiness.

### Tests
- Published-config compatibility: the v0.5.0 file (the one ArabeConAicha published) and the v1.0.0 file are frozen as fixtures and booted against the current code, both merged and alone; behaviour must be the defaults.
- Mechanical guards: a `config('lararoi.…')` read without a default, or a raw read of a typed scalar setting outside `Support\LararoiConfig`, in `src/` or `database/` fails the suite.
- Environment values: a numeric-string TTL from the environment is booted through the package config and the v0.5.0/v1.0.0 published files, verified, cached and expired (red with the TypeError when the fix is removed); `LARAROI_` names win over the deprecated ones, which still work.
- STD-005 upgrade path: `tests/Contract/release-migration-manifest.json` (`upgrade_base` 1.0.0 + sha256 per shipped migration), an immutability test, and a MySQL-gated upgrade test from v1.0.0 to HEAD with four cases (populated, empty, idempotent, indexes).

## [v1.1.0] - 2026-07-11

### Added
- `VatFormat::mask()` — public helper that masks a VAT number/code for safe logging (keeps the first and last two characters, whole-masks values of four characters or fewer; built on `Str::mask()`). Introduced for the log-hygiene change below and available to consumers.

### Security
- **Vatlayer requests now use HTTPS instead of plain HTTP.** `VatlayerProvider` called `apilayer.net` over `http://`, so the API key (`access_key`) and the queried VAT travelled unencrypted — interceptable in transit (MITM) and exposed in intermediary proxy logs. Switched to `https://apilayer.net/api/validate`. No API change.
- **Provider URLs now percent-encode the input-derived path segments.** `ViesRestProvider`, `IsvatProvider` and `ViesApiProvider` interpolated the VAT number and country code straight into the request path; a value carrying `/`, `?` or `#` could alter the path within the (fixed, trusted) host. Each input segment is now `rawurlencode()`d. Transparent for well-formed input (`ES`, `B12345678` are unchanged); `ViesSoapProvider` and `VatlayerProvider` were unaffected (they pass parameters via SOAP/query, already encoded).
- **The VAT number / VAT code is now masked in logs.** Every provider and `VatVerificationService` logged the full fiscal identifier on API errors; a sole trader's VAT is personal data under GDPR. Logs now emit a masked form (e.g. `B1*****78`) via the new `VatFormat::mask()` helper (built on `Str::mask()`). **Persisted rows and returned results are unchanged — only log output is masked.**

## [v1.0.4] - 2026-07-04

### Fixed
- Preflight hardening after the post-ship adversarial review of v1.0.3 (AID-325): a drop of a pre-existing `vat_verifications` table now demands DOUBLE proof — the physical index fingerprint (the UNIQUE composite without the plain one, matched structurally so database prefixes cannot skew the verdict) AND larabill's ledger row, which corroborates but is never sufficient alone (a copied/squashed/stale ledger must never cost a table; a re-timestamped published lararoi table must never be claimed as "legacy"). The ledger is read and cleaned through Laravel's official `migration.repository` (honors custom migrations tables, connections and repository bindings). The abort path gains an explicit operator escape hatch — `lararoi.upgrade.assume_legacy_vat_table` / env `LARAROI_ASSUME_LEGACY_VAT_TABLE` — a human decision taken after verifying the table and exporting it (the packaged guidance now recommends a pre-migrate export: legacy rows may hold residual evidence value from raw VIES responses). Operational caveats (`migrate --pretend` blindness, deliberate drop-before-ledger-cleanup ordering, non-restoring `down()`) are documented in the migration itself. A second adversarial pass over the fix hardened two more spots: the hatch parses strictly (`filter_var` boolean — a published config carrying the string `'false'`/`'off'` never arms the drop) and the mid-upgrade shortcut demands the FULL lararoi create column set besides the plain composite index (a stale/copied canonical create row + an app table that merely has the index can no longer reach the rename). A third pass tightened the shortcut's index-set proof: the legacy UNIQUE composite must be ABSENT (lararoi's create never produces one; column names alone cannot tell the schemas apart, since legacy larabill carries the same 14 names), so a table carrying both composites under a copied create row aborts instead of reaching the rename.

## [v1.0.3] - 2026-07-04

### Fixed
- Upgrade path from larabill 3.x (AID-324): a new preflight migration (`2025_01_01_000000_drop_legacy_larabill_vat_verifications_table`) runs before the cache-table create. When the migrations ledger proves a pre-existing `vat_verifications` table is larabill 3.x's legacy VIES cache (its `2024_12_01_000007_create_vat_verifications_table` row), the preflight drops the table — disposable, TTL-bound cache data — together with the orphaned ledger row, letting lararoi create its canonical schema fresh; a homonymous table without that proof aborts the migration loudly with recovery steps (see larabill's packaged `UPGRADE-4.0.md`) instead of being claimed. A naive `hasTable` guard was rejected on purpose: it would let the legacy schema (UNIQUE composite index, string `company_address`) through to the rename migration, which drops the plain composite index by name and would crash halfway. Closes the "Known upgrade-path gap" documented under v1.0.2.

## [v1.0.2] - 2026-07-03

### Fixed
- The service provider now loads the package migrations via `loadMigrationsFrom()` in `boot()` (gated by `runningInConsole()`), so a consumer's plain `php artisan migrate` creates the `roi_*` tables as the README promises (AID-323). Previously they were only registered with Spatie's `hasMigrations()`, which makes them publishable but never feeds the migrator — consumers got no tables. The package's own suite masked the gap by registering the migrations path in its TestCase; that registration is removed so the whole suite now pins the provider's behavior, plus an explicit regression test (`MigrationLoadingTest`).

### Known upgrade-path gap (documented, not changed)
- Consumers coming from larabill 3.x with the legacy `vat_verifications` table already created will see `2025_01_01_000001_create_vat_verifications_table` collide (unguarded `Schema::create`). Drop the legacy larabill tables (`vat_verifications`, `roi_queries`, `user_roi_verifications`) and their migration-ledger rows before running `php artisan migrate` — or rebuild the database where acceptable.

## [v1.0.1] - 2026-07-03

### Documentation
- README refreshed for v1.0: dropped the beta banner, updated the feature list (tracking/audit log, per-consumer retention, output mapping, formal contract set), fixed the config publish tag to `lararoi-config`, and reflected the package-managed schema (`php artisan migrate`; tables `roi_vat_verifications` + `roi_verification_queries`). Linked `docs/contracts.md` and the ADRs.

### Fixed
- `VatVerificationServiceInterface::verifyVatNumber()` docblock no longer lists `@throws TrackingDisabledException`: that exception cannot surface on the inline tracking path (it is gated behind `tracking.enabled`, so only `UnknownConsumerException` can throw out of `verifyVatNumber()`). Dropped the now-unused import.
- Clarified the `VerificationResultMapperInterface::map()` docblock: the input is the full `verifyVatNumber()` result (with the seven canonical facts guaranteed), matching the implementation and examples, rather than "the seven facts" alone.

## [v1.0.0] - 2026-07-03

lararoi is now the single owner of the intra-community VAT/NIF verification domain — verification, cache, **and** multi-consumer tracking/audit — served to consumers through explicit, stable contracts and agnostic configuration (ADR-001, ADR-002). This is the first release consumers can pin to a real contract.

### Added
- **Multi-consumer tracking / audit log** (ADR-002 D3–D5): a new append-only `roi_verification_queries` table recording who verified what and when, attributed to the consumer, kept separate from the cache. Inert by default (`tracking.enabled` = `false`).
  - `VerificationContext` value object (`consumer` + opaque `subjectReference`).
  - `VerificationTrackerInterface` (+ default `VerificationTracker`): `record()` / `tryRecord()` and consumer-scoped reads `forSubject()` / `forVat()` / `between()`.
  - Optional third argument on `VatVerificationServiceInterface::verifyVatNumber($vat, $country, ?VerificationContext $ctx = null)` to record inline.
  - Consumer allow-list registry (`lararoi.consumers`): an unregistered consumer throws `UnknownConsumerException`; `record()` on a disabled tracker throws `TrackingDisabledException`.
  - Per-consumer retention (`retention_days`, UTC; `null` = keep forever) + the `roi:prune-verification-queries` command.
  - `VerificationQueryModelInterface` for a swappable tracking model.
- **Per-consumer output mapping** (ADR-002 D6): `VerificationResultMapperInterface` + `VerificationResultMapperRegistry` (config- or code-registered, identity default). Never applied inside `verifyVatNumber()` — the service's canonical `array` return stays stable.
- Formal, documented contract set (`docs/contracts.md`) and a full integration guide (`docs/integration.md`).

### Changed
- **Schema ownership** (ADR-002 D1/D2): the cache table is renamed `vat_verifications` → `roi_vat_verifications` via a new migration, with a UNIQUE `(vat_code, country_code)` index and an atomic upsert in `persistVerification()`. lararoi owns its tables under a `roi_` prefix; consumers must not create their own.
- Cache TTL now reads a single source, `lararoi.cache.ttl` (ADR-002 D8); the model no longer silently ignored a consumer-configured TTL.
- Migration is package-managed (auto-loaded on `php artisan migrate`), 0 stubs; the test suite discovers migrations via `RefreshDatabase` + `afterResolving('migrator')` (AID-301).

### Removed
- Dead config keys: `models.vat_verification.primary_key`, `models.vat_verification.foreign_key`, `logging.enabled`, `logging.level`. The audit trail is the tracking log, not Laravel logs.
- `SoftDeletes` on the cache model (incompatible with the UNIQUE cache key).

### Breaking
- `VatVerificationServiceInterface::verifyVatNumber()` gains an optional third parameter — a change for any alternate implementer / mock (callers are unaffected).
- Consumers obtain the schema by running `php artisan migrate` (package-managed), not by publishing a stub; the cache table is now `roi_vat_verifications`.
- The removed config keys above.

### Documentation
- Replaced the historical extraction analysis in `docs/integration.md` with an accurate guide; swept `configuration.md` / `usage.md` of the removed keys and the old table name; added `docs/contracts.md`.

## [v0.2.0] - 2025-11-16

### Added
- **Configurable caching system**: Enable/disable cache via `CACHE_ENABLED`
- **Cache status tracking**: Response includes `cache_status` field ('fresh', 'cached', 'refreshed')
- **Custom model support**: Full support for custom models with custom primary keys (UUID, ULID, etc.)
- **Custom foreign keys**: Configure foreign key names for relationships
- **Agnostic mode**: Disable cache for minimal database footprint
- Comprehensive test coverage for VerifyVatCommand (0% → 48.2%)
- Additional cache behavior tests

### Changed
- **Cache configuration restructured**: Moved from `cache_ttl` to `cache.enabled` and `cache.ttl`
- **Model configuration enhanced**: Support for `class`, `primary_key`, and `foreign_key`
- Updated all documentation (configuration.md, usage.md) with new features
- Environment variables updated in `.env.example`

### Fixed
- PHPStan nullsafe operator error in IsvatProvider
- PHP Insights code quality issues (empty() usage, parentheses)
- Test failures in VerifyVatCommandTest

### Documentation
- Added "Advanced Usage" section with agnostic mode examples
- Added complete guide for custom models with relationships
- Updated environment variables documentation
- Added cache behavior documentation

## [v0.1.0] - 2025-01-XX

### Initial Release
- VAT number verification via multiple providers
- Support for VIES (REST/SOAP), isvat.eu, vatlayer, viesapi
- Dual-layer caching (memory + database)
- Automatic provider fallback
- Robust error handling
- Development commands for testing
