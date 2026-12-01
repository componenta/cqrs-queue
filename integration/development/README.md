# Explicit development consumer

The library manifest keeps production constraints `componenta/cqrs:^5.0` and `componenta/queue:^1.0`. This separate consumer explicitly opts into the current development lines. It resolves the local bridge as a dependency, rather than editing its production manifest. The dependency repositories supply their own `5.0.x-dev`, `6.0.x-dev`, `1.1.x-dev` and `1.0.x-dev` branch aliases; the fixture does not masquerade unreleased code as a stable version.

| Dependency | Explicit fixture reference |
| --- | --- |
| Queue | `dev-audit/verified-2026-12-01#e4a63a1a967f62c56b38491e260e391622545356 as 1.0.x-dev` |
| Backoff | `dev-main#45a4a9804fcc399e95cdacc97d1800214fb4a573 as 1.0.x-dev` |
| CQRS | `dev-fix/callback-dependency-baseline-2026-11-26#9d3da0fcb8a0d59d9639d2c5da2adb942dc7953f` |
| DI | `dev-fix/callback-dependency-baseline-2026-11-26#e4f19ab9a9f6bd18da85fc52c8d478433a32baec` |
| Identity | `dev-fix/callback-dependency-baseline-2026-11-26#3feb94e0d64956ecdf7b22abed4a8bd9f597abeb` |
| This bridge | Local checkout, explicitly `dev-main`, with its own `1.0.x-dev` alias. |

Identity's compatibility branch accepts Config 4 required by the current CQRS/DI line; published Identity 1.1.0 alone does not provide that compatibility. Published Config 4.0.0 and Reflection 3.0.0 are used normally. These are release-readiness constraints for the integration, not a reason to weaken Queue's independent core boundaries.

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

The local verification environment installed an ignored `composer.local.json` overlay that replaces remote sources with read-only checkouts at the exact references above and cached published packages. It installed this bridge as a real dependency into an initially absent root vendor directory, then ran the same Pest/static-analysis/example commands. This proves the consumer graph and runner layout; it does not claim that remote GitHub Actions ran or that offline security-advisory fetching succeeded. See the [verification record](../../docs/verification.md).
