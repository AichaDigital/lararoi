<?php

use Illuminate\Support\Facades\File;

/**
 * STD-005 condition 3 (AID-1885): a shipped migration is immutable — consumers
 * already ran it by name and will never run it again. Every entry of
 * tests/Contract/release-migration-manifest.json must exist at HEAD
 * byte-identical, and every migration at HEAD must be in the manifest (a new
 * one is added with `in_base: false` in the same change that creates it).
 *
 * `upgrade_base` is the oldest release the upgrade-path test starts from;
 * `in_base` marks the migrations that release shipped.
 */
function aid1885Manifest(): array
{
    return json_decode(File::get(dirname(__DIR__).'/Contract/release-migration-manifest.json'), true, flags: JSON_THROW_ON_ERROR);
}

it('keeps every shipped migration byte-identical at HEAD', function () {
    $dir = dirname(__DIR__, 2).'/database/migrations';

    foreach (aid1885Manifest()['migrations'] as $entry) {
        $path = $dir.'/'.$entry['name'];

        expect(File::exists($path))->toBeTrue("Shipped migration {$entry['name']} was renamed or deleted")
            ->and(hash_file('sha256', $path))->toBe($entry['sha256'], "Shipped migration {$entry['name']} was edited — add a new migration instead");
    }
});

it('lists every migration at HEAD in the manifest', function () {
    $listed = array_column(aid1885Manifest()['migrations'], 'name');
    $atHead = array_map(
        fn (SplFileInfo $file): string => $file->getFilename(),
        File::files(dirname(__DIR__, 2).'/database/migrations'),
    );

    sort($listed);
    sort($atHead);

    expect($atHead)->toBe($listed);
});

it('declares an upgrade base with at least one shipped migration', function () {
    $manifest = aid1885Manifest();

    expect($manifest['upgrade_base'])->toMatch('/^\d+\.\d+\.\d+$/')
        ->and(array_filter($manifest['migrations'], fn (array $entry): bool => $entry['in_base']))->not->toBeEmpty();
});
