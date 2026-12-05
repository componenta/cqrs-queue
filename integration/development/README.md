# Explicit development consumer

The library manifest keeps production constraints `componenta/cqrs:^5.0` and `componenta/queue:^1.0`. This separate consumer installs the local bridge as a dependency and selects the current audit commits for Queue, CQRS and DI. Each audit commit retains a development version in the consumer graph.

| Dependency | Explicit fixture reference |
| --- | --- |
| Queue | `dev-audit/verified-2026-12-01#e940a3c68aa31b890263b238af8758c8be522526 as 1.0.x-dev` |
| Backoff | `^1.1` from published GitHub tags. |
| CQRS | `dev-audit/verified-2026-12-01#55e1a73bec8d29f201fdf76e66d9f1f634e32c93 as 5.0.x-dev` |
| DI | `dev-audit/verified-2026-12-02#088d9ef53b854a53c6a6193c8cf579f2f1e33e27 as 6.0.x-dev` |
| Identity | `^1.2` from Packagist. |
| This bridge | Local checkout, explicitly `dev-main`, with its own `1.0.x-dev` alias. |

The graph uses published Identity 1.2 for Config 4 support. The CQRS and DI audit commits also require the published Reflection 3.1 line.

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

Development `#commit` requirements pin source revisions, while Composer can still consult branch metadata when resolving a branch. Commit the generated consumer lock in an application that needs a frozen deployment graph. This library fixture intentionally remains updateable; no stable release is manufactured, and no library lock or vendor tree is committed.

The [verification record](../../docs/verification.md) describes the initial fixture run and its exact dependency revisions. CI runs the commands above against the current fixture references.
