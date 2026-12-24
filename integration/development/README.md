# Stable consumer fixture

The fixture installs the current CQRS Queue checkout. Composer resolves CQRS 5, DI 6, Queue 1, Backoff 1 and Identity 1.3 from Packagist.

## Install and run

From the repository root, with PHP 8.5.13 or a compatible newer 8.x version on `PATH`:

```sh
composer validate --strict
php integration/development/prepare.php
COMPOSER=.composer-development.json composer validate --strict
COMPOSER=.composer-development.json composer update --no-interaction --prefer-dist --no-progress
COMPOSER=.composer-development.json composer check-platform-reqs
php vendor/bin/pest --configuration=phpunit.xml --colors=never
php vendor/bin/phpstan analyse --no-progress
php vendor/bin/php-cs-fixer fix --dry-run --diff
php examples/basic.php
php vendor/bin/phpbench run --report=aggregate
```

The preparation script writes the fixture to `.composer-development.json` in the repository root and adjusts its path repository. This keeps both the Composer project and the vendor directory beside `tests/`. Pest can discover the tests and generate valid namespaces even when a parent directory starts with a digit. The generated manifest and `.composer-development.lock` are ignored by Git. Run the fixture in a clean checkout because it uses the repository's vendor directory.

These are the CI commands in `.github/workflows/ci.yml`. PHPBench starts child PHP processes; when using a runtime outside `PATH`, append `--php-binary=/absolute/path/to/php` to its command. The benchmark measures four CPU boundaries with a non-persistent validating publisher; it does not measure database throughput or a production SLO.

The [verification record](../../docs/verification.md) describes the initial fixture run and its exact dependency revisions. CI runs the same fixture with the latest and lowest compatible stable dependencies.
