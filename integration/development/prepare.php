<?php

declare(strict_types=1);

// Pest uses the Composer project root to discover tests and generate namespaces.
$fixture = json_decode(file_get_contents(__DIR__ . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
$fixture['repositories'][0]['url'] = '.';
unset($fixture['config']['vendor-dir']);

$manifest = json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
if (file_put_contents(dirname(__DIR__, 2) . '/.composer-development.json', $manifest) !== strlen($manifest)) {
    throw new RuntimeException('Cannot write the CQRS Queue development manifest.');
}
