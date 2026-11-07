# Lararoi Configuration

Complete configuration guide for the Lararoi package. For the end-to-end consumer
flow see `integration.md`; for usage examples see `usage.md`; for every contract
signature see `contracts.md`.

## Environment Variables

### Naming and parsing

Every variable carries the `LARAROI_` prefix. The unprefixed names of earlier releases (`CACHE_TTL`, `API_TIMEOUT`, `VATLAYER_KEY`, ...) are still read as a fallback when the prefixed one is not set, but they are **deprecated** and stop being read in 2.0: they collide with the host application's own variables, so a `CACHE_TTL` meant for the app's cache would silently drive lararoi's TTL. Rename them in your `.env`.

A `config/lararoi.php` published by an earlier release keeps reading the unprefixed names it was written with; that keeps working. Re-publish (`php artisan vendor:publish --tag=lararoi-config --force`) when you want the prefixed names.

Values are parsed where the package reads them, so `.env` strings are fine:

- **Integers** (`LARAROI_CACHE_TTL`, `LARAROI_API_TIMEOUT`): `3600` or `"3600"`. Anything else (`24h`, `12.5`, a negative TTL, a timeout of 0) throws `InvalidConfigurationException` naming the key, never the value.
- **Booleans** (`*_ENABLED`, `LARAROI_VIES_TEST_MODE`, `LARAROI_ISVAT_USE_LIVE`): `true`/`false`, `1`/`0`, `on`/`off`, `yes`/`no`. Any other value keeps the 1.x reading (PHP truthiness: a non-empty string is on) and logs a warning once; 2.0 will reject it.
- An empty value means "not set" and yields the default.

### Cache Configuration

The package provides a flexible caching system that can be fully customized or disabled:

```env
# Enable/disable caching (default: true)
# - true: Cache verifications in memory (Laravel Cache) and database
# - false: Most agnostic mode - just return verification data without caching
LARAROI_CACHE_ENABLED=true

# Cache time to live in seconds (default: 86400 = 24 hours)
# When cache expires, the service will re-query the provider and save new data
LARAROI_CACHE_TTL=86400
```

**Cache Behavior:**

- **Cache Enabled (`LARAROI_CACHE_ENABLED=true`)**:
  - First verification returns `cache_status: 'fresh'`
  - Subsequent calls return `cache_status: 'cached'`
  - After TTL expiration, returns `cache_status: 'refreshed'`

- **Cache Disabled (`LARAROI_CACHE_ENABLED=false`)**:
  - Always queries the API directly
  - No database persistence
  - Always returns `cache_status: 'fresh'`
  - **Most agnostic mode** - minimal footprint

### Model Configuration

Both models lararoi owns are swappable. The **cache** model must implement
`VatVerificationModelInterface`; the **tracking** model must implement
`VerificationQueryModelInterface`. A consumer that needs a different store swaps
the model here instead of renaming lararoi's tables (the table names are fixed).

```env
# Cache model (must implement VatVerificationModelInterface)
# Default: \Aichadigital\Lararoi\Models\VatVerification::class
# LARAROI_VAT_VERIFICATION_MODEL=\App\Models\CustomVatVerification::class

# Tracking model (must implement VerificationQueryModelInterface)
# Default: \Aichadigital\Lararoi\Models\VerificationQuery::class
# LARAROI_VERIFICATION_QUERY_MODEL=\App\Models\CustomVerificationQuery::class
```

**Example:**

```php
// config/lararoi.php
'models' => [
    'vat_verification' => [
        'class' => \App\Models\CustomVatVerification::class,
    ],
    'verification_query' => [
        'class' => \App\Models\CustomVerificationQuery::class,
    ],
],
```

### Tracking & Retention

lararoi can keep an append-only audit log of "who verified what, when"
(`roi_verification_queries`). It is **inert by default** — a row is written only
when tracking is enabled **and** a `VerificationContext` is supplied (or via an
explicit `VerificationTrackerInterface::record()` call). See `integration.md` for
the full flow.

```env
# Tracking kill-switch (default: false). With it off, nothing is recorded.
LARAROI_TRACKING_ENABLED=false
```

When tracking is on, `lararoi.consumers` is a **mandatory allow-list** keyed by
consumer id. Recording for a consumer that is not listed throws
`UnknownConsumerException` (closing the typo hole). Each entry declares
`retention_days` and may declare an optional `mapper`:

```php
// config/lararoi.php
'tracking' => [
    'enabled' => env('LARAROI_TRACKING_ENABLED', false),
],
'consumers' => [
    // retention_days: number → retention_until = queried_at + days (UTC);
    //                 null   → conscious "keep forever" (never auto-pruned).
    'larabill' => [
        'retention_days' => 2555,                          // ~7 years
        'mapper' => \App\Lararoi\LarabillVatMapper::class,  // optional (ADR-002 D6)
    ],
    'archivist' => [
        'retention_days' => null,                          // keep forever
    ],
],
```

- **`retention_days`** governs the `roi:prune-verification-queries` command,
  which deletes only rows whose `retention_until` is set and has passed (UTC);
  `null`-retention rows are never touched.
- **`mapper`** (optional) is a class implementing
  `VerificationResultMapperInterface` that transforms the canonical result into
  the consumer's own shape. It is a separate, consumer-invoked transform resolved
  via `VerificationResultMapperRegistry::mapperFor()` — **never** applied inside
  `verifyVatNumber()`. Absent → the identity mapper (canonical shape unchanged).

### General Configuration

```env
# API timeout in seconds (default: 15)
LARAROI_API_TIMEOUT=15

# VIES test mode (uses European Commission test service)
LARAROI_VIES_TEST_MODE=false

# Provider order (comma-separated)
# Default: vies_soap,vies_rest,isvat
LARAROI_PROVIDERS_ORDER=vies_soap,vies_rest,isvat
```

### Paid Providers

```env
# vatlayer.com (100 queries/month free, then paid)
LARAROI_VATLAYER_ENABLED=false
LARAROI_VATLAYER_KEY=your_api_key_here

# viesapi.eu (free test plan, then paid)
LARAROI_VIESAPI_ENABLED=false
LARAROI_VIESAPI_KEY=your_api_key_here
LARAROI_VIESAPI_SECRET=your_secret_here  # Second value if provided
LARAROI_VIESAPI_IP=188.34.128.203      # IP for whitelist/configuration

# isvat.eu (free, 100/month limit)
LARAROI_ISVAT_USE_LIVE=false  # true for real-time queries
```


**Generic variables shared between packages:**

```env
# Path to PKCS#12 certificate (.p12 or .pfx)
CERT_P12_PATH=/path/to/certificate.p12

# Certificate password
CERT_P12_PASSWORD=your_password
```

**Important notes:**
- These variables are **generic** and can be used by other packages (digital signature, PDFs, etc.)
- The certificate can be **individual** or **company representative**
- The certificate must be in PKCS#12 format (.p12 or .pfx)

```env
# Default: personal/representative

# For electronic seal (if you have seal certificate)
```

## Provider Order

The package attempts to verify VAT using providers in the specified order. If one fails, it automatically tries the next.

### Recommended Order

**For general use (free first):**

```
vies_rest → vies_soap → isvat → vatlayer → viesapi
```

**High availability (with paid providers):**

```
vies_rest → vies_soap → viesapi → vatlayer → isvat
```

## Configuration by Provider

### VIES (Free)

No configuration required. Automatically available.

- **VIES REST**: Unofficial but functional
- **VIES SOAP**: Official from European Commission

### isvat.eu (Free)

No API key required, but has a limit of 100 queries/month.

```env
# Use real-time queries (without 14-day cache)
LARAROI_ISVAT_USE_LIVE=false
```

### vatlayer.com (Paid)

Requires API key. Free plan: 100 queries/month.

1. Sign up at https://vatlayer.com/
2. Get API key
3. Configure in `.env`:
   ```env
   LARAROI_VATLAYER_ENABLED=true
   LARAROI_VATLAYER_KEY=your_api_key
   ```

### viesapi.eu (Paid)

Requires API key. Free test plan available.

1. Sign up at https://viesapi.eu/
2. Get API key and secret (if provided)
3. Configure in `.env`:
   ```env
   LARAROI_VIESAPI_ENABLED=true
   LARAROI_VIESAPI_KEY=your_api_key
   LARAROI_VIESAPI_SECRET=your_secret  # Optional, if provided
   LARAROI_VIESAPI_IP=188.34.128.203 # Optional, IP for whitelist
   ```


Requires digital certificate. Free but needs configuration.

**Requirements:**

- Digital certificate for individual or company representative
- Certificate in PKCS#12 format (.p12 or .pfx)
- Generic variables configured: `CERT_P12_PATH` and `CERT_P12_PASSWORD`

**Configuration:**

```env
CERT_P12_PATH=/path/to/certificate.p12
CERT_P12_PASSWORD=your_password
```

The provider is automatically registered if the certificate is detected.

## Verify Configuration

You can verify which providers are available using the command:

```bash
php artisan lararoi:dev:list-providers
```

This command shows:

- List of all providers
- Availability status of each one
- Configured fallback order

## Complete `.env` Example

```env
# ============================================
# VAT Verification Configuration
# ============================================

# Cache Configuration
LARAROI_CACHE_ENABLED=true
LARAROI_CACHE_TTL=86400

# API Timeout (in seconds)
LARAROI_API_TIMEOUT=15

# Providers Order (comma-separated)
LARAROI_PROVIDERS_ORDER=vies_soap,vies_rest,isvat

# ============================================
# VIES Configuration
# ============================================
LARAROI_VIES_TEST_MODE=false

# ============================================
# Paid Providers (Optional)
# ============================================

# Vatlayer
LARAROI_VATLAYER_ENABLED=false
LARAROI_VATLAYER_KEY=

# ViesAPI
LARAROI_VIESAPI_ENABLED=false
LARAROI_VIESAPI_KEY=
LARAROI_VIESAPI_SECRET=
LARAROI_VIESAPI_IP=

# IsVAT
LARAROI_ISVAT_USE_LIVE=false

# ============================================
# Model Configuration (Optional)
# ============================================
# LARAROI_VAT_VERIFICATION_MODEL=\App\Models\CustomVatVerification::class
# LARAROI_VERIFICATION_QUERY_MODEL=\App\Models\CustomVerificationQuery::class

# ============================================
# Tracking / Audit (Optional, off by default)
# ============================================
LARAROI_TRACKING_ENABLED=false
# Consumers (allow-list) + retention/mapper are config-only (config/lararoi.php),
# not env — see "Tracking & Retention" above.

# ============================================
# Generic Certificate (shared between packages)
# ============================================
CERT_P12_PATH=./.certificates/certificate.p12
CERT_P12_PASSWORD=
```

## Troubleshooting

### Provider not available

If a provider shows "Not available":

- **Paid providers**: Verify you have the API key configured
- **VIES**: Should always be available (verify internet connection)

### Certificate not working

- Verify the file exists at the specified path
- Verify the password is correct
- Verify the certificate is in .p12 or .pfx format
- Verify the certificate has not expired

### Provider order not respected

- Verify `LARAROI_PROVIDERS_ORDER` is correctly configured
- Names must match exactly: `vies_rest`, `vies_soap`, etc.
- Separate by commas without spaces: `vies_rest,vies_soap` (not `vies_rest, vies_soap`)
