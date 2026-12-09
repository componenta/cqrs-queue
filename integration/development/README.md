# Stable consumer fixture

The fixture installs the current CQRS Queue checkout. Composer resolves CQRS 5, DI 6, Queue 1, Backoff 1 and Identity 1.2 from Packagist.

## Install and run

From the repository root, with PHP 8.5.13 or a compatible newer 8.x version on `PATH`:

```sh
composer validate --strict
composer --working-dir=integration/development update --no-interaction --prefer-dist --no-progress
php vendor/bin/pest --configuration=phpunit.xml --colors=never
php vendor/bin/phpstan analyse --no-progress
php vendor/bin/php-cs-fixer fix --dry-run --diff
php examples/basic.php
php vendor/bin/phpbench run --report=aggregate
```

The fixture's public Composer `vendor-dir` is `../../vendor`. This is intentional: Pest derives its test root from its vendor installation. Putting the tools in the nested fixture directory and pointing them at external tests can generate invalid PHP namespaces for numeric checkout paths. Installing this consumer graph into the repository's vendor directory gives Pest the normal project root without patching its internals. The lock file remains under the fixture directory. Avoid concurrently installing another graph into the same vendor directory.

These are the CI commands in `.github/workflows/ci.yml`. PHPBench starts child PHP processes; when using a runtime outside `PATH`, append `--php-binary=/absolute/path/to/php` to its command. The benchmark measures four CPU boundaries with a non-persistent validating publisher; it does not measure database throughput or a production SLO.

The [verification record](../../docs/verification.md) describes the initial fixture run and its exact dependency revisions. CI runs the same fixture with the latest and lowest compatible stable dependencies.
