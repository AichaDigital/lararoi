<?php

use Aichadigital\Lararoi\Exceptions\InvalidConfigurationException;
use Aichadigital\Lararoi\Support\LararoiConfig;
use Illuminate\Support\Facades\Log;

/**
 * AID-1885 — typed read point for scalar lararoi settings. Values arrive
 * untyped from env() and from published config files; every read parses them.
 * A malformed integer fails loud; an unrecognised boolean keeps its 1.x
 * truthiness and warns (a minor release must not flip a working flag).
 */
dataset('aid1885_int_inputs', [
    'int' => [3600, 3600],
    'numeric string from env' => ['3600', 3600],
    'padded string' => [' 3600 ', 3600],
    'integral float' => [3600.0, 3600],
    'zero' => ['0', 0],
]);

dataset('aid1885_bool_inputs', [
    'true' => [true, true],
    'false' => [false, false],
    'string true' => ['true', true],
    'string false' => ['false', false],
    'string off' => ['off', false],
    'string yes' => ['yes', true],
    'string 0' => ['0', false],
    'int 1' => [1, true],
]);

it('reads integers from any shape env() or a published file can produce', function (mixed $raw, int $expected) {
    config()->set('lararoi.cache.ttl', $raw);

    expect(LararoiConfig::cacheTtl())->toBe($expected);
})->with('aid1885_int_inputs');

it('reads booleans from any shape env() or a published file can produce', function (mixed $raw, bool $expected) {
    config()->set('lararoi.tracking.enabled', $raw);

    expect(LararoiConfig::trackingEnabled())->toBe($expected);
})->with('aid1885_bool_inputs');

it('falls back to the default when a key is absent, null or empty', function (mixed $raw) {
    config()->set('lararoi', $raw === 'absent' ? [] : [
        'cache' => ['enabled' => $raw, 'ttl' => $raw],
        'timeout' => $raw,
        'tracking' => ['enabled' => $raw],
        'vies' => ['test_mode' => $raw],
        'provider_config' => ['isvat' => ['use_live' => $raw], 'vatlayer' => ['enabled' => $raw]],
    ]);

    expect(LararoiConfig::cacheEnabled())->toBeTrue()
        ->and(LararoiConfig::cacheTtl())->toBe(LararoiConfig::DEFAULT_CACHE_TTL)
        ->and(LararoiConfig::timeout())->toBe(LararoiConfig::DEFAULT_TIMEOUT)
        ->and(LararoiConfig::trackingEnabled())->toBeFalse()
        ->and(LararoiConfig::viesTestMode())->toBeFalse()
        ->and(LararoiConfig::isvatUseLive())->toBeFalse()
        ->and(LararoiConfig::providerEnabled('vatlayer'))->toBeTrue();
})->with(['absent', null, '']);

it('rejects a value that is not an integer', function (mixed $raw) {
    config()->set('lararoi.cache.ttl', $raw);

    expect(fn () => LararoiConfig::cacheTtl())->toThrow(InvalidConfigurationException::class, 'lararoi.cache.ttl');
})->with(['24h', '1e3', '12.5', 12.5, [[]], true]);

it('rejects integers below the minimum', function () {
    config()->set('lararoi.cache.ttl', '-1');
    expect(fn () => LararoiConfig::cacheTtl())->toThrow(InvalidConfigurationException::class, 'lararoi.cache.ttl');

    config()->set('lararoi.timeout', 0);
    expect(fn () => LararoiConfig::timeout())->toThrow(InvalidConfigurationException::class, 'lararoi.timeout');
});

it('keeps the 1.x truthiness for an unrecognised boolean scalar and warns once, without the value', function () {
    Log::spy();
    LararoiConfig::flushWarnings();

    config()->set('lararoi.provider_config.viesapi.enabled', 'switched-on-please');
    expect(LararoiConfig::providerEnabled('viesapi'))->toBeTrue()
        ->and(LararoiConfig::providerEnabled('viesapi'))->toBeTrue();

    config()->set('lararoi.provider_config.vatlayer.enabled', 2);
    expect(LararoiConfig::providerEnabled('vatlayer'))->toBeTrue();

    Log::shouldHaveReceived('warning')->twice()->withArgs(
        fn (string $message): bool => str_contains($message, 'lararoi.provider_config.')
            && ! str_contains($message, 'switched-on-please')
    );
});

it('rejects a boolean setting that is not a scalar', function () {
    config()->set('lararoi.cache.enabled', ['on']);

    expect(fn () => LararoiConfig::cacheEnabled())->toThrow(InvalidConfigurationException::class, 'lararoi.cache.enabled');
});

it('never echoes the offending value in the message', function () {
    config()->set('lararoi.timeout', 'secret-looking-value');

    expect(fn () => LararoiConfig::timeout())->toThrow(
        fn (InvalidConfigurationException $e) => expect($e->getMessage())->not->toContain('secret-looking-value')
    );
});
