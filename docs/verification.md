# Verification record — 2026-11-27

The implementation was verified with PHP 8.5.13 on a 64-bit Linux runtime, Pest 4.7.8 / PHPUnit 12.5.33, PHPStan 2.3.7 at `level: max`, PHP CS Fixer 3.95.32, PHPBench 1.7.1 and Composer 2.11.3. This records local execution, not a claim that remote GitHub Actions completed.

## Observed development cycles

1. Nineteen integration cases were written and executed before the bridge classes existed. All nineteen failed because those classes were absent, with the actual CQRS and Queue dependencies loaded. The initial implementation made them pass: **19 tests, 108 assertions**.
2. Recovery tests exercised real CQRS dispatch through Queue Worker. One new case failed because an uncompleted CQRS operation was acknowledged. The consumer now requires a non-null `OperationResult` after synchronous dispatch. The resulting suite passed **23 tests, 126 assertions**. The standard real terminal's `void` business result is separately accepted because it is wrapped in `OperationResult(null)`.
3. Public configuration/context boundary cases expanded the suite to **40 tests, 161 assertions**. They verify exact class/schema matching, configuration snapshots, non-string and malformed UTF-8 context, admission before decoder construction, and preservation of unexpected decoder and business-handler exceptions.
4. Independent review found that PHP converts the destination map key `'123'` to integer `123`. A real publication/consumption round-trip first failed in middleware construction. Canonical string normalization of integer keys made that regression pass. Final result: **41 tests, 165 assertions**.

Assertions observe public behavior, callback calls, returned operations, original exception identities and actual queue effects. Tests do not inspect private implementation state. Real `CommandBus`, `OperationFactory`, identity generation, `HandleCommandHandler`, `CallableInvoker`, `QueryBus`, in-memory queue and Queue Worker are used where their contracts matter; targeted publisher/settlement doubles inject failures at the corresponding boundaries.

Notable exercised cases include publication accepted by the queue before its publisher reports an indeterminate outcome, recovery with the exact retained message and delay, one business execution after deduplication, fresh consumer operation IDs across durable retries, rejection of aliases and headers before decoding/autoload, acknowledgement uncertainty without a replacement failure settlement, and preservation of the original handler error alongside failed failure capture.

## Publication preparation audit

A later public regression used the real `CommandBus` and a custom
`OperationInterface` whose `withAttribute()` throws. Before the fix, dispatch
failed after `RecordingPublisher` had accepted one message, without returning
the operation or a `PublicationException` recovery envelope. The asynchronous
operation is now derived before invoking the publisher. Preparation failure
preserves the original error and leaves zero publications and terminal calls.

The full suite passed **42 tests / 168 assertions**, maximum-level PHPStan and
PSR-12 checks. Existing tests still verify the normal operation ID and async
attribute, plus exact-message recovery after publisher failure. The consumer
installation and benchmark observations below describe their earlier runs.

## Consumer graph and tooling

The separate development consumer installed the bridge as a dependency while its production manifest retained `^5.0` and `^1.0`. Installation used read-only path sources at the exact commits below and cached published packages because direct package downloads were restricted. The previous root vendor directory was moved aside before this installation. No upstream source was modified.

An attempted nested vendor layout exposed two real Pest bootstrap issues: the external test directory needed an explicit path, and its absolute pathname could become an invalid generated namespace when a checkout segment starts with a digit. The final fixture uses Composer's public `vendor-dir: ../../vendor` setting, so Pest receives the normal repository root. No Pest internal state is patched.

The final consumer-installed vendor passed these repository-root commands using the explicit PHP 8.5.13 runtime:

| Check | Observed result |
| --- | --- |
| `php vendor/bin/pest --configuration=phpunit.xml --colors=never` | 41 tests, 165 assertions; pass. |
| `php vendor/bin/phpstan analyse --no-progress` | Max level; no errors or added suppressions. |
| `php vendor/bin/php-cs-fixer fix --dry-run --diff` | 0 of 25 PHP files need changes. |
| Production `composer validate --strict` | Pass. |
| Development consumer `composer validate --no-check-lock` | Valid; expected warnings about the four explicit development commit references. |
| `php examples/basic.php` | Acknowledged; exactly one demonstration business effect. |
| `php vendor/bin/phpbench run --report=aggregate --php-binary=…` | Four subjects; no failures or errors. |

The CI file uses the same final runner layout. Composer cannot fetch security-advisory data in the offline local installation, so this record makes no clean-audit claim. Composer warns about development `#commit` constraints because branch metadata can still move; the fixture README describes that limitation and the role of an application's lock file.

## Verified source dependencies

| Package | Source used |
| --- | --- |
| Queue | [`ea9a01a0d045c1b89242eacb9151c48d283d712b`](https://github.com/componenta/queue/tree/ea9a01a0d045c1b89242eacb9151c48d283d712b), actual `dev-main` / `1.0.x-dev`. |
| CQRS | [`9d3da0fcb8a0d59d9639d2c5da2adb942dc7953f`](https://github.com/componenta/cqrs/tree/9d3da0fcb8a0d59d9639d2c5da2adb942dc7953f), compatibility branch / `5.0.x-dev`. |
| DI | [`e4f19ab9a9f6bd18da85fc52c8d478433a32baec`](https://github.com/componenta/di/tree/e4f19ab9a9f6bd18da85fc52c8d478433a32baec), compatibility branch / `6.0.x-dev`. |
| Identity | [`3feb94e0d64956ecdf7b22abed4a8bd9f597abeb`](https://github.com/componenta/identity/tree/3feb94e0d64956ecdf7b22abed4a8bd9f597abeb), Config 4 compatibility branch / `1.1.x-dev`. |
| Config | Published 4.0.0, [`4685e71d86500a7b51f4a773bb3022dd787fba7f`](https://github.com/componenta/config/tree/4685e71d86500a7b51f4a773bb3022dd787fba7f). |
| Reflection | Published 3.0.0, [`f19a363e9e09a9d32f60c768f16e02fd8c93b631`](https://github.com/componenta/reflection/tree/f19a363e9e09a9d32f60c768f16e02fd8c93b631). |
| Clock | Published 1.2.0, [`522a039f56e8312160e1e62ed1ae58c6c558bbaf`](https://github.com/componenta/clock/tree/522a039f56e8312160e1e62ed1ae58c6c558bbaf). |

The compatibility branch name for CQRS, DI and Identity is `fix/callback-dependency-baseline-2026-11-26`. No inline stable-version aliases were used. CQRS 5 and Queue 1 stable-release availability remains a release gate for the production Composer requirements; this verification does not manufacture those releases.

## Bounded CPU baseline

The [raw PHPBench XML](evidence/bridge-2026-11-27.xml) contains the observations. Each subject ran five iterations of 500 revolutions with 20 warmup revolutions per iteration, on a shared host with CLI opcache and Xdebug disabled. The command body is 256 bytes; the admitted context contains one tenant string. The publisher only encodes/validates the outer wire format and retains no growing publication list. No database, network, delivery contention or production handler work is measured.

| Public boundary | PHPBench estimated mode per invocation | Relative standard deviation |
| --- | ---: | ---: |
| Unregistered command through the real synchronous bus | 2.819 µs | 2.68% |
| Registered publication plus queue wire validation | 7.372 µs | 8.10% |
| Admission, decoding and fresh synchronous CQRS dispatch | 4.006 µs | 6.07% |
| Unknown context rejection before command decoding | 0.662 µs | 25.75% |

These are exploratory CPU boundary costs, not latency percentiles, a transport throughput claim, a production capacity estimate or an SLO. In particular, the shortest failure path has substantial relative measurement noise. The benchmarks deliberately use no timing assertion.

The source/configuration fingerprint at this run was SHA-256 `9d853d50d252d731501cf977ccd2f2f5e936629bc48c196003b676fa0fc8dd9b`. It covers all PHP files below `src`, `tests`, `benchmarks`, `examples`, plus `composer.json`, `integration/development/composer.json`, `phpunit.xml`, `phpstan.neon`, `phpbench.json`, `.php-cs-fixer.dist.php` and `.github/workflows/ci.yml`. Sort relative paths lexically and hash each UTF-8 path, NUL, file bytes, NUL in that order. Documentation and generated result files are excluded.

## Full ecosystem review

The subsequent architecture, stability, performance and security review again
passed **42 tests / 168 assertions**, maximum-level PHPStan and PSR-12 checks.
No additional bridge runtime defect was confirmed. The review retained the
existing boundary: this package admits and dispatches commands, while Queue
owns retry and settlement. Exact registration and trusted message-local context
remain distinct from application authorization.

The refreshed benchmark used seven iterations of 1,000 revolutions and 100
warmup revolutions per iteration. Estimated modes were 3.281 µs for synchronous
unregistered dispatch, 10.039 µs for registered publication and wire validation,
4.965 µs for admission and consumption, and 0.676 µs for early context rejection.
Relative standard deviations were 10.73%, 10.43%, 28.06% and 13.56% respectively.
The same exclusions as the earlier CPU baseline apply; differences between
shared-host runs are not evidence of a runtime regression.

Advisory access was available during this later review: `composer audit --locked`
reported no known security advisories for the installed development graph.
Its nonzero status concerned abandoned `doctrine/annotations`, required only by
the PHPBench development tool, rather than a runtime dependency advisory.

The [full five-package review](https://github.com/componenta/queue/blob/main/docs/full-review.md)
contains the architecture assessment, limits, raw measurements and dependency
audit evidence. Earlier observations above remain attached to their original
workloads and source snapshots.
