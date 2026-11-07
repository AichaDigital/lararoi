<?php

use Illuminate\Support\Facades\File;

/**
 * AID-1885 — mechanical guard for CONSTITUTION §13.5: every read of a
 * `lararoi.*` key carries its own default at the read point. A consumer's
 * published config/lararoi.php is merged shallowly (mergeConfigFrom), so a
 * key added inside an existing array never reaches it; a read without a
 * default would then see null instead of the package behaviour.
 *
 * Catches `config('lararoi.x')` / `\config("lararoi.{$y}")` with no second
 * argument in src/ and database/. Array-offset reads on the whole config
 * (`$config['cache']['ttl'] ?? 86400`) are covered behaviourally by
 * tests/Feature/Upgrade/PublishedConfigCompatibilityTest.
 */
it('gives every lararoi config read a default at the read point', function () {
    $root = dirname(__DIR__, 3);
    $violations = [];

    foreach (['src', 'database'] as $dir) {
        foreach (File::allFiles($root.'/'.$dir) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            foreach (explode("\n", $file->getContents()) as $index => $line) {
                if (preg_match('/\bconfig\(\s*([\'"])lararoi(\.[^\'"]*)?\1\s*\)/', $line)) {
                    $violations[] = $dir.'/'.$file->getRelativePathname().':'.($index + 1).': '.trim($line);
                }
            }
        }
    }

    expect($violations)->toBe([]);
});

it('detects a read without a default (sensitivity)', function () {
    $pattern = '/\bconfig\(\s*([\'"])lararoi(\.[^\'"]*)?\1\s*\)/';

    expect(preg_match($pattern, '$x = config("lararoi.consumers.{$c}.mapper");'))->toBe(1)
        ->and(preg_match($pattern, "\$x = \\config('lararoi.timeout');"))->toBe(1)
        ->and(preg_match($pattern, "\$x = config('lararoi.timeout', 15);"))->toBe(0)
        ->and(preg_match($pattern, "\$x = config('lararoi', []);"))->toBe(0);
});

/**
 * AID-1885 — the scalar settings are parsed in one place. A raw read of one of
 * them (`config('lararoi.cache.ttl', 86400)`, `$config['cache']['ttl']`) hands
 * an env() string to typed code: the CACHE_TTL TypeError.
 */
function aid1885TypedReadPatterns(): array
{
    return [
        '/\bconfig\(\s*([\'"])lararoi\.(cache\.(enabled|ttl)|cache|timeout|tracking\.enabled|tracking|vies\.test_mode|vies|provider_config\.\w+\.(enabled|use_live))\1/',
        '/\[\s*[\'"](cache|ttl|timeout|test_mode|use_live|enabled)[\'"]\s*\]/',
    ];
}

it('reads the typed scalar settings only through Support\\LararoiConfig', function () {
    $root = dirname(__DIR__, 3);
    $violations = [];

    foreach (['src', 'database'] as $dir) {
        foreach (File::allFiles($root.'/'.$dir) as $file) {
            if ($file->getExtension() !== 'php' || $file->getRelativePathname() === 'Support/LararoiConfig.php') {
                continue;
            }

            foreach (explode("\n", $file->getContents()) as $index => $line) {
                foreach (aid1885TypedReadPatterns() as $pattern) {
                    if (preg_match($pattern, $line)) {
                        $violations[] = $dir.'/'.$file->getRelativePathname().':'.($index + 1).': '.trim($line);
                    }
                }
            }
        }
    }

    expect($violations)->toBe([]);
});

it('detects a raw read of a typed setting (sensitivity)', function () {
    $hits = fn (string $line): bool => collect(aid1885TypedReadPatterns())->contains(fn (string $p): bool => preg_match($p, $line) === 1);

    expect($hits("\$ttl = config('lararoi.cache.ttl', 86400);"))->toBeTrue()
        ->and($hits('$on = (bool) config("lararoi.tracking.enabled", false);'))->toBeTrue()
        ->and($hits("\$t = config('lararoi.timeout', 15);"))->toBeTrue()
        ->and($hits("\$e = \$config['provider_config']['vatlayer']['enabled'] ?? true;"))->toBeTrue()
        ->and($hits("\$k = config('lararoi.provider_config.vatlayer', []);"))->toBeFalse()
        ->and($hits("\$c = config('lararoi.consumers', []);"))->toBeFalse();
});
