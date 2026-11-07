<?php

use Aichadigital\Lararoi\Contracts\VatProviderInterface;
use Aichadigital\Lararoi\Contracts\VatVerificationServiceInterface;
use Aichadigital\Lararoi\Models\VatVerification;
use Aichadigital\Lararoi\Services\VatProviderManager;
use Illuminate\Support\Env;

/**
 * AID-1885 — values as a consumer's .env delivers them.
 *
 * env() returns strings for anything that is not true/false/null, so
 * `CACHE_TTL=3600` reached Carbon::addSeconds() as "3600" and threw a
 * TypeError under strict types: any consumer with that line in its .env
 * broke lararoi. The published config files of v0.5.0/v1.0.0 still read the
 * unprefixed names, so the fix lives at the read point, not in the file.
 *
 * The second half pins the variable names: LARAROI_* first, the deprecated
 * unprefixed names as a fallback.
 */
function aid1885WithEnv(array $vars, Closure $callback): mixed
{
    $previous = [];

    foreach ($vars as $name => $value) {
        $previous[$name] = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
        putenv("{$name}={$value}");
        $_ENV[$name] = $_SERVER[$name] = $value;
    }

    try {
        return $callback();
    } finally {
        foreach ($previous as $name => [$env, $envArray, $server]) {
            $env === false ? putenv($name) : putenv("{$name}={$env}");

            if ($envArray === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $envArray;
            }

            if ($server === null) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $server;
            }
        }
    }
}

function aid1885EvaluateConfig(string $file, array $vars): array
{
    return aid1885WithEnv($vars, fn () => require $file);
}

function aid1885BootConfig(string $file, array $vars): void
{
    config()->set('lararoi', aid1885EvaluateConfig($file, $vars));

    foreach ([VatProviderManager::class, VatVerificationServiceInterface::class] as $abstract) {
        app()->forgetInstance($abstract);
    }
}

dataset('aid1885_config_files', [
    'package config (HEAD)' => [__DIR__.'/../../../config/lararoi.php'],
    'published v0.5.0 (ArabeConAicha)' => [__DIR__.'/../../Fixtures/PublishedConfig/lararoi-v0.5.0.php'],
    'published v1.0.0' => [__DIR__.'/../../Fixtures/PublishedConfig/lararoi-v1.0.0.php'],
]);

it('reaches the config as strings, the shape the bug needed', function () {
    // Guard on the premise: if env() ever typed numbers, the regression tests
    // below would stop exercising the string path.
    expect(aid1885WithEnv(['CACHE_TTL' => '3600'], fn () => Env::get('CACHE_TTL')))->toBe('3600');
});

it('verifies and expires the cache with a numeric string TTL from the environment', function (string $file) {
    aid1885BootConfig($file, ['CACHE_TTL' => '3600', 'API_TIMEOUT' => '20', 'CACHE_ENABLED' => 'true']);

    expect(config('lararoi.cache.ttl'))->toBe('3600');

    $provider = Mockery::mock(VatProviderInterface::class);
    $provider->shouldReceive('isAvailable')->andReturn(true);
    $provider->shouldReceive('getName')->andReturn('STUB');
    $provider->shouldReceive('isFree')->andReturn(true);
    $provider->shouldReceive('verify')->once()->andReturn([
        'valid' => true, 'vat_number' => 'B12345678', 'country_code' => 'ES',
        'name' => 'ACME SL', 'address' => 'CALLE FALSA 123',
        'request_date' => now()->toIso8601String(), 'api_source' => 'STUB',
    ]);
    $manager = app(VatProviderManager::class);
    $manager->register('stub', $provider);
    $manager->setProviderOrder(['stub']);

    $service = app(VatVerificationServiceInterface::class);
    $service->verifyVatNumber('B12345678', 'ES');
    cache()->flush(); // force the second answer through the database cache
    $second = $service->verifyVatNumber('B12345678', 'ES');

    $row = VatVerification::query()->sole();

    expect($second['cached'])->toBeTrue()
        ->and($row->isExpired())->toBeFalse()
        ->and(VatVerification::query()->expired()->count())->toBe(0);

    $this->travel(3601)->seconds();

    expect($row->isExpired())->toBeTrue()
        ->and(VatVerification::query()->expired()->count())->toBe(1);
})->with('aid1885_config_files');

it('reads the LARAROI_ name before the deprecated unprefixed one', function () {
    $config = aid1885EvaluateConfig(__DIR__.'/../../../config/lararoi.php', [
        'LARAROI_CACHE_TTL' => '120', 'CACHE_TTL' => '999',
        'LARAROI_API_TIMEOUT' => '7', 'API_TIMEOUT' => '99',
        'LARAROI_CACHE_ENABLED' => 'false', 'CACHE_ENABLED' => 'true',
        'LARAROI_PROVIDERS_ORDER' => 'vies_rest, isvat', 'PROVIDERS_ORDER' => 'vatlayer',
        'LARAROI_VATLAYER_KEY' => 'prefixed', 'VATLAYER_KEY' => 'legacy',
    ]);

    expect($config['cache']['ttl'])->toBe('120')
        ->and($config['timeout'])->toBe('7')
        ->and($config['cache']['enabled'])->toBeFalse()
        ->and($config['providers_order'])->toBe(['vies_rest', 'isvat'])
        ->and($config['provider_config']['vatlayer']['api_key'])->toBe('prefixed');
});

it('still honours the deprecated unprefixed names', function () {
    $config = aid1885EvaluateConfig(__DIR__.'/../../../config/lararoi.php', [
        'CACHE_TTL' => '999', 'API_TIMEOUT' => '99', 'VIESAPI_KEY' => 'legacy', 'ISVAT_USE_LIVE' => 'true',
    ]);

    expect($config['cache']['ttl'])->toBe('999')
        ->and($config['timeout'])->toBe('99')
        ->and($config['provider_config']['viesapi']['api_key'])->toBe('legacy')
        ->and($config['provider_config']['isvat']['use_live'])->toBeTrue();
});

it('declares every environment variable under the LARAROI_ prefix', function () {
    preg_match_all("/env\(\s*'([A-Z0-9_]+)'/", file_get_contents(__DIR__.'/../../../config/lararoi.php'), $matches);

    $outer = array_values(array_filter(
        $matches[1],
        fn (string $name): bool => ! str_starts_with($name, 'LARAROI_'),
    ));

    // Every unprefixed name must appear only as the fallback of its prefixed twin.
    foreach ($outer as $legacy) {
        expect(file_get_contents(__DIR__.'/../../../config/lararoi.php'))
            ->toContain("env('LARAROI_{$legacy}', env('{$legacy}'");
    }
});
