<?php

use Aichadigital\Lararoi\Contracts\VatProviderInterface;
use Aichadigital\Lararoi\Contracts\VatVerificationServiceInterface;
use Aichadigital\Lararoi\Contracts\VerificationTrackerInterface;
use Aichadigital\Lararoi\Exceptions\TrackingDisabledException;
use Aichadigital\Lararoi\Mappers\IdentityVerificationResultMapper;
use Aichadigital\Lararoi\Models\VatVerification;
use Aichadigital\Lararoi\Models\VerificationQuery;
use Aichadigital\Lararoi\Services\VatProviderManager;
use Aichadigital\Lararoi\Services\VerificationResultMapperRegistry;
use Aichadigital\Lararoi\ValueObjects\VerificationContext;

/**
 * AID-1885 — unattended upgrade of the configuration a consumer published
 * with an older release (CONSTITUTION §13.5: a config published by an earlier
 * version keeps working; every new key has a default at the read point).
 *
 * The fixtures under tests/Fixtures/PublishedConfig are the config/lararoi.php
 * files of the tags they are named after, frozen byte for byte. v0.5.0 is the
 * exact file ArabeConAicha has published (it still carries `logging` and lacks
 * `tracking`, `consumers`, `upgrade` and `models.verification_query`); v1.0.0
 * is the oldest shape the `^1.0` constraint of Castris admits.
 *
 * Two loading modes per fixture:
 *  - merged: what Laravel's shallow mergeConfigFrom() produces — the package
 *    adds missing TOP-LEVEL keys only, so nested additions never reach the
 *    consumer (models.verification_query here);
 *  - published-only: the published file alone, nothing merged. Stricter than
 *    any real boot; it proves every read carries its own default instead of
 *    leaning on the merge.
 */
function aid1885PublishedConfig(string $release): array
{
    return require __DIR__."/../../Fixtures/PublishedConfig/lararoi-{$release}.php";
}

function aid1885LoadConfig(string $release, string $mode): void
{
    $published = aid1885PublishedConfig($release);

    $config = $mode === 'merged'
        // Illuminate\Support\ServiceProvider::mergeConfigFrom(): array_merge(package, app).
        ? array_merge(require __DIR__.'/../../../config/lararoi.php', $published)
        : $published;

    config()->set('lararoi', $config);

    // The bindings read config when they are first resolved: drop any instance
    // built against the package defaults during boot.
    foreach ([VatProviderManager::class, VerificationTrackerInterface::class, VatVerificationServiceInterface::class, VerificationResultMapperRegistry::class] as $abstract) {
        app()->forgetInstance($abstract);
    }
}

function aid1885StubProvider(): VatProviderInterface
{
    $provider = Mockery::mock(VatProviderInterface::class);
    $provider->shouldReceive('isAvailable')->andReturn(true);
    $provider->shouldReceive('getName')->andReturn('STUB');
    $provider->shouldReceive('isFree')->andReturn(true);
    $provider->shouldReceive('verify')->once()->andReturn([
        'valid' => true,
        'vat_number' => 'B12345678',
        'country_code' => 'ES',
        'name' => 'ACME SL',
        'address' => 'CALLE FALSA 123',
        'request_date' => now()->toIso8601String(),
        'api_source' => 'STUB',
    ]);

    return $provider;
}

dataset('aid1885_published_configs', [
    'v0.5.0 merged (ArabeConAicha)' => ['v0.5.0', 'merged'],
    'v0.5.0 published-only' => ['v0.5.0', 'published-only'],
    'v1.0.0 merged (Castris ^1.0)' => ['v1.0.0', 'merged'],
    'v1.0.0 published-only' => ['v1.0.0', 'published-only'],
]);

it('freezes the v0.5.0 fixture with the keys the current release added or retired', function () {
    $published = aid1885PublishedConfig('v0.5.0');

    // The gap the ticket describes; if a fixture is ever regenerated the test
    // must still exercise a config without the post-1.0 keys.
    expect($published)->toHaveKey('logging')
        ->not->toHaveKey('tracking')
        ->not->toHaveKey('consumers')
        ->not->toHaveKey('upgrade')
        ->and($published['models'])->not->toHaveKey('verification_query');
});

it('boots and resolves every binding against an older published config', function (string $release, string $mode) {
    aid1885LoadConfig($release, $mode);

    expect(app(VatProviderManager::class)->getProviderOrder())->toBe(VatProviderManager::DEFAULT_PROVIDER_ORDER)
        ->and(app(VatVerificationServiceInterface::class))->toBeInstanceOf(VatVerificationServiceInterface::class)
        ->and(app(VerificationTrackerInterface::class))->toBeInstanceOf(VerificationTrackerInterface::class)
        ->and(app(VerificationResultMapperRegistry::class)->mapperFor('larabill'))->toBeInstanceOf(IdentityVerificationResultMapper::class);
})->with('aid1885_published_configs');

it('verifies and caches with the default behaviour', function (string $release, string $mode) {
    aid1885LoadConfig($release, $mode);

    $manager = app(VatProviderManager::class);
    $manager->register('stub', aid1885StubProvider());
    $manager->setProviderOrder(['stub']);

    $service = app(VatVerificationServiceInterface::class);

    $first = $service->verifyVatNumber('B12345678', 'ES');
    // The stub allows a single call: the second answer must come from the cache.
    $second = $service->verifyVatNumber('B12345678', 'ES');

    expect($first['is_valid'])->toBeTrue()
        ->and($second['is_valid'])->toBeTrue()
        ->and(VatVerification::query()->count())->toBe(1);
})->with('aid1885_published_configs');

it('keeps tracking off by default, even when a context is supplied', function (string $release, string $mode) {
    aid1885LoadConfig($release, $mode);

    $manager = app(VatProviderManager::class);
    $manager->register('stub', aid1885StubProvider());
    $manager->setProviderOrder(['stub']);

    app(VatVerificationServiceInterface::class)->verifyVatNumber('B12345678', 'ES', new VerificationContext('larabill', 'invoice-1'));

    expect(VerificationQuery::query()->count())->toBe(0)
        ->and(fn () => app(VerificationTrackerInterface::class)->record(new VerificationContext('larabill'), []))
        ->toThrow(TrackingDisabledException::class);
})->with('aid1885_published_configs');

it('runs the provider listing command', function (string $release, string $mode) {
    aid1885LoadConfig($release, $mode);

    $this->artisan('lararoi:dev:list-providers')->assertSuccessful();
})->with('aid1885_published_configs');
