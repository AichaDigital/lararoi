<?php

use Aichadigital\Lararoi\Contracts\VatProviderInterface;
use Aichadigital\Lararoi\Contracts\VatVerificationServiceInterface;
use Aichadigital\Lararoi\Contracts\VerificationTrackerInterface;
use Aichadigital\Lararoi\Services\VatProviderManager;
use Aichadigital\Lararoi\ValueObjects\VerificationContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * STD-005 condition 7 (AID-1885): upgrade path from the declared
 * `upgrade_base` (tests/Contract/release-migration-manifest.json) to HEAD,
 * the way a consumer gets it — `composer update` + `php artisan migrate`.
 *
 * Four cases: populated, empty, idempotent, structure. The base schema comes
 * from the `in_base` migrations, which ShippedMigrationImmutabilityTest pins
 * byte-identical to what that release shipped. Seeding uses raw inserts in the
 * base shape, never the models (they describe HEAD).
 *
 * MySQL only (LARAROI_TEST_DB_DRIVER=mysql, the `test-mysql` CI job): SQLite is
 * not evidence for an upgrade path (CONSTITUTION §13), and the sqlite suite
 * rides RefreshDatabase, which has already migrated to HEAD.
 */
beforeEach(function () {
    if (env('LARAROI_TEST_DB_DRIVER') !== 'mysql') {
        $this->markTestSkipped('Upgrade path is proven on MySQL only (LARAROI_TEST_DB_DRIVER=mysql).');
    }

    // Pest.php ran migrate:fresh to HEAD; start from a bare database instead.
    $this->artisan('db:wipe')->assertSuccessful();

    $dir = realpath(__DIR__.'/../../../database/migrations');
    $manifest = json_decode(File::get(__DIR__.'/../../Contract/release-migration-manifest.json'), true, flags: JSON_THROW_ON_ERROR);
    $basePaths = array_values(array_map(
        fn (array $entry): string => $dir.'/'.$entry['name'],
        array_filter($manifest['migrations'], fn (array $entry): bool => $entry['in_base']),
    ));

    $this->artisan('migrate', ['--path' => $basePaths, '--realpath' => true])->assertSuccessful();

    expect(Schema::hasTable('roi_vat_verifications'))->toBeTrue()
        ->and(DB::table('migrations')->count())->toBe(count($basePaths));
});

function aid1885SeedBaseRows(): void
{
    $now = now()->startOfSecond();

    DB::table('roi_vat_verifications')->insert([
        ['vat_code' => 'ESB12345678', 'country_code' => 'ES', 'is_valid' => true, 'company_name' => 'ACME SL', 'company_address' => 'CALLE FALSA 123', 'api_source' => 'VIES_SOAP', 'response_data' => json_encode(['valid' => true]), 'verified_at' => $now, 'created_at' => $now, 'updated_at' => $now],
        ['vat_code' => 'DE123456789', 'country_code' => 'DE', 'is_valid' => false, 'company_name' => null, 'company_address' => null, 'api_source' => 'VIES_REST', 'response_data' => null, 'verified_at' => $now, 'created_at' => $now, 'updated_at' => $now],
    ]);

    DB::table('roi_verification_queries')->insert([
        ['consumer' => 'larabill', 'subject_reference' => 'invoice-1', 'vat_code' => 'ESB12345678', 'country_code' => 'ES', 'is_valid' => true, 'api_source' => 'VIES_SOAP', 'cache_hit' => false, 'response_snapshot' => json_encode(['is_valid' => true]), 'queried_at' => $now, 'retention_until' => $now->copy()->addYears(7), 'created_at' => $now, 'updated_at' => $now],
    ]);
}

function aid1885Snapshot(): array
{
    return [
        'vat' => DB::table('roi_vat_verifications')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        'queries' => DB::table('roi_verification_queries')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
    ];
}

function aid1885IndexSignature(string $table): array
{
    $indexes = array_map(
        fn (array $index): string => $index['name'].'('.implode(',', $index['columns']).')'.($index['unique'] ? ':unique' : ''),
        Schema::getIndexes($table),
    );
    sort($indexes);

    return $indexes;
}

function aid1885Provider(int $calls): VatProviderInterface
{
    $provider = Mockery::mock(VatProviderInterface::class);
    $provider->shouldReceive('isAvailable')->andReturn(true);
    $provider->shouldReceive('getName')->andReturn('STUB');
    $provider->shouldReceive('isFree')->andReturn(true);
    $provider->shouldReceive('verify')->times($calls)->andReturn([
        'valid' => true,
        'vat_number' => 'B12345678',
        'country_code' => 'ES',
        'name' => 'ACME SL',
        'address' => 'CALLE FALSA 123',
        'request_date' => now()->toIso8601String(),
        'api_source' => 'STUB',
    ]);

    $manager = app(VatProviderManager::class);
    $manager->register('stub', $provider);
    $manager->setProviderOrder(['stub']);

    return $provider;
}

it('upgrades a populated base without losing rows and keeps verifying', function () {
    aid1885SeedBaseRows();
    $before = aid1885Snapshot();

    $this->artisan('migrate')->assertSuccessful();

    expect(aid1885Snapshot())->toBe($before)
        ->and(DB::table('migrations')->pluck('migration')->all())
        ->toContain('2025_01_01_000000_drop_legacy_larabill_vat_verifications_table');

    // Domain operation on the upgraded data: the seeded row is a fresh cache
    // entry, so no provider is called.
    aid1885Provider(0);
    $result = app(VatVerificationServiceInterface::class)->verifyVatNumber('B12345678', 'ES');

    expect($result['is_valid'])->toBeTrue()
        ->and($result['cached'])->toBeTrue()
        ->and($result['company_name'])->toBe('ACME SL');

    // Tracking history seeded at the base stays readable and appendable.
    config()->set('lararoi.tracking.enabled', true);
    config()->set('lararoi.consumers', ['larabill' => ['retention_days' => 2555]]);
    app()->forgetInstance(VerificationTrackerInterface::class);
    $tracker = app(VerificationTrackerInterface::class);
    $tracker->record(new VerificationContext('larabill', 'invoice-2'), $result);

    expect(collect($tracker->forVat('larabill', 'ESB12345678', 'ES')))->toHaveCount(2);
});

it('upgrades an empty base and verifies from scratch', function () {
    $this->artisan('migrate')->assertSuccessful();

    expect(DB::table('roi_vat_verifications')->count())->toBe(0)
        ->and(DB::table('roi_verification_queries')->count())->toBe(0);

    aid1885Provider(1);
    app(VatVerificationServiceInterface::class)->verifyVatNumber('B12345678', 'ES');

    expect(DB::table('roi_vat_verifications')->count())->toBe(1);
});

it('is idempotent: a second migrate changes nothing', function () {
    aid1885SeedBaseRows();
    $this->artisan('migrate')->assertSuccessful();

    $ledger = DB::table('migrations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    $data = aid1885Snapshot();

    $this->artisan('migrate')->expectsOutputToContain('Nothing to migrate')->assertSuccessful();

    expect(DB::table('migrations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($ledger)
        ->and(aid1885Snapshot())->toBe($data);
});

it('keeps the indexes and keys of the base schema', function () {
    $vatBefore = aid1885IndexSignature('roi_vat_verifications');
    $queriesBefore = aid1885IndexSignature('roi_verification_queries');

    $this->artisan('migrate')->assertSuccessful();

    expect(aid1885IndexSignature('roi_vat_verifications'))->toBe($vatBefore)
        ->toContain('roi_vat_verifications_vat_code_country_code_unique(vat_code,country_code):unique')
        ->and(aid1885IndexSignature('roi_verification_queries'))->toBe($queriesBefore);
});
