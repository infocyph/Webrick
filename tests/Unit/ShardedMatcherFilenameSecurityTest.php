<?php

declare(strict_types=1);

use function Infocyph\Webrick\Router\Matching\sharded_matcher_sanitize_for_filename;
use function Infocyph\Webrick\Router\Matching\sharded_matcher_shard_file_path;

test('shard filename sanitization cannot escape its trusted cache directory', function (string $untrusted): void {
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'webrick-owned-cache';
    $safe = sharded_matcher_sanitize_for_filename($untrusted, ['CON', 'PRN', 'AUX']);
    $path = sharded_matcher_shard_file_path($root, '*', $untrusted);

    expect($safe)->not->toBe('')
        ->and($safe[0])->not->toBe('.')
        ->and(str_contains($safe, '/'))->toBeFalse()
        ->and(str_contains($safe, '\\'))->toBeFalse()
        ->and(str_contains($safe, ':'))->toBeFalse()
        ->and(str_contains($safe, chr(0)))->toBeFalse()
        ->and(preg_match('/^[A-Za-z0-9_.-]+$/D', $safe))->toBe(1)
        ->and(dirname($path))->toBe($root)
        ->and(preg_match('/^shard-[a-f0-9]{32}\\.php$/D', basename($path)))->toBe(1);
})->with([
    '../secret.php',
    '..\\..\\secret.php',
    'php://filter/resource=/etc/passwd',
    'phar://malicious.phar/exec.php',
    'https://example.invalid/payload.php',
    '..' . chr(0) . '/../escape',
    '/../../../../',
    'CON',
    '',
]);


test('shard identities are distinct across host and bucket boundaries and reserved names', function (): void {
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'webrick-owned-cache';
    $names = [];
    foreach ([['a.example', 'b.c'], ['a.example.b', 'c'], ['*', 'a.example.b.c'], ['*', '__metadata'], ['*', '__manifest'], ['*', '__aliases'], ['*', 'a:b'], ['*', 'a_b'], ['*', str_repeat('x', 4096)]] as [$host, $bucket]) {
        $path = sharded_matcher_shard_file_path($root, $host, $bucket);
        expect(dirname($path))->toBe($root)
            ->and(preg_match('/^shard-[a-f0-9]{32}\\.php$/D', basename($path)))->toBe(1);
        $names[] = basename($path);
    }
    expect(array_unique($names))->toHaveCount(count($names))
        ->and(basename(sharded_matcher_shard_file_path($root, 'a.example', 'b.c')))
        ->toBe('shard-' . hash('xxh128', '9:a.exampleb.c') . '.php');
});
