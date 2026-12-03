<?php

/**
 * UXConnector plugin for GLPI
 *
 * @copyright HELPLINE
 * @license   GPL-3.0-or-later
 */

declare(strict_types=1);

use GlpiPlugin\Uxconnector\Infrastructure\Engine\Http\Authentication\OAuth2ClientCredentialsAuthenticationStrategy;

if ($argc !== 3) {
    fwrite(STDERR, "Run from the release checkout: php tools/release-check.php ARCHIVE EMPTY_DIRECTORY\n");
    exit(2);
}

$destination = realpath($argv[2]);
if ($destination === false || !is_dir($destination) || scandir($destination) !== ['.', '..']) {
    throw new RuntimeException('An empty extraction directory is required.');
}

// GLPI's Marketplace uses this extraction method when it selects TarByPhar.
(new PharData($argv[1]))->extractTo($destination);
$plugin = $destination . '/uxconnector';

spl_autoload_register(static function (string $class) use ($plugin): void {
    $prefix = 'GlpiPlugin\\Uxconnector\\';
    if (str_starts_with($class, $prefix)) {
        $file = $plugin . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

if (!class_exists(OAuth2ClientCredentialsAuthenticationStrategy::class)) {
    throw new RuntimeException('Cannot load the OAuth2 Client Credentials class from the extracted archive.');
}

// Compare the packaged runtime classes, including their full case-sensitive paths.
function sourceHashes(string $directory): array
{
    $hashes = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $path = $file->getPathname();
        $relative = substr($path, strlen($directory) + 1);
        $hashes[$relative] = hash_file('sha256', $path);
    }
    return $hashes;
}

$expected = sourceHashes('src');
$actual = sourceHashes($plugin . '/src');
if ($actual != $expected) {
    $differences = array_keys(array_diff_assoc($expected, $actual) + array_diff_assoc($actual, $expected));
    throw new RuntimeException('Extracted src/ files differ from checkout: ' . implode(', ', $differences));
}

printf("PharData extraction verified: %d src/ files match the checkout and the OAuth2 class loads.\n", count($actual));
