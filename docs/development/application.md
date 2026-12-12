# Application foundation

The application is Laravel. The bootstrap comes from `laravel/laravel` revision `06d016a364a37430eec9cbc52209adce3d7667ce`, release v13.11.0. Application code does not use the quarantined archive.

## Supported tools

The selected framework is Laravel 13.46.0. [Laravel 13 release requirements](https://laravel.com/docs/13.x/releases) and the framework's Composer manifest require PHP 8.3 or later. The skeleton uses PHPUnit 12.5. The application requires PHP 8.5.12 or later in the PHP 8 series. PHP 8.5.12, Composer 2.10.3, and PHPUnit 12.5 are the selected baseline. Composer resolves and locks transitive dependencies against PHP 8.5.12.

Laravel 13.40.0 is the first fixed 13.x release for [CVE-2026-128083](https://github.com/advisories/GHSA-63hm-g96r-2m2q), a task-output injection issue in the process concurrency driver. Laravel 13.43.0 is the first fixed 13.x release for [CVE-2026-142611](https://github.com/advisories/GHSA-cq3g-fj94-c8p3), an empty array key validation bypass. Laravel 13.44.1 fixes [CVE-2026-142610](https://github.com/advisories/GHSA-c25c-x5r7-2v5m), a resource exhaustion issue in numeric validation. The dependency audit covers production and development packages.

The December security update pins Laravel 13.46.0, Guzzle 8.6.4, and CommonMark 2.10.9 to resolve the advisories reported by the locked audit. Guzzle 8.6.4 requires Promises 3.2.0 or later in the 3.x series and PSR-7 3.6.1 or later in the 3.x series. [Laravel advisories](https://github.com/laravel/framework/security/advisories), [Guzzle advisories](https://github.com/guzzle/guzzle/security/advisories), [CommonMark advisories](https://github.com/thephpleague/commonmark/security/advisories).

The lockfile pins Symfony HTTP Foundation, HTTP Kernel, Mailer and Routing
to 8.1.12. This addresses five advisories published on November 25.
The [security correction record](ci-budget-investigation.md#november-5-security-correction)
preserves the earlier 8.1.11 correction and its evidence. PR #161 later
integrated Laravel 13.40.0 and passed complete CI before merging. That accepted
base does not replace final acceptance for later application changes or deployment.

Node 24.21.0 is an LTS release. Playwright 1.64.0 requires Node 20 or later. These are the selected browser tooling versions for the later shell issue. The foundation has no JavaScript assets and does not install unused frontend tools.

## Canonical commands

Run application checks inside project containers. The host needs Bash, Docker Engine, and Docker Compose.

```sh
./scripts/testing/run.sh health
./scripts/testing/run.sh unit
./scripts/testing/run.sh application
./scripts/testing/run.sh quality
./scripts/testing/run.sh test
./scripts/testing/run.sh database
./scripts/testing/run.sh test --filter HealthTest
./scripts/testing/run.sh format
./scripts/testing/run.sh analyse
./scripts/testing/run.sh syntax
./scripts/testing/run.sh security
```

The `.env.example` contains invalid database credentials on purpose. The test runner supplies ephemeral credentials directly to Compose and ignores host `.env` files. Do not point these commands at an existing database.

## Database lifecycle

Every invocation creates a random run token and a unique Compose project. Database-backed commands first run `tests/Unit/TestDatabaseGuardTest.php` without MariaDB. The separate `application` command runs all unit/feature coverage once against disposable MariaDB. Only passing guards permit startup of a newly created MariaDB service with a tmpfs data directory. The database and user names contain only letters and digits, so MariaDB grants cannot interpret underscore or percent wildcards. The root credential is generated for that container only.

The PHP guard rejects a non-MariaDB driver, external hostname, socket, URL override, unexpected port, empty password, root user, or database/user name inconsistent with the token. Laravel tests check the resolved connection before a database operation. Tests verify literal grants and transaction rollback. Fixture migration tests migrate up, repeat, migrate down, and rebuild.

The browser test web service uses a minimal init process to forward termination
signals to the PHP server and reap its children. Cleanup retains the existing
stop grace period and CI deadlines.

The runner handles exit, interruption, and termination with Compose shutdown and volume removal. It then queries Docker's Compose project labels to verify no containers, networks, or volumes remain. A cleanup failure fails the command. An uncatchable kill or Docker daemon failure can bypass shell cleanup. Compose labels identify the abandoned project for targeted cleanup.

Run the same commands twice or concurrently to check isolation. Never run unrestricted Docker pruning. Generated passwords and encryption keys stay in process memory and disposable container configuration; they are not written to source files.

## Test and code boundaries

Use `tests/Unit` for logic without Laravel or database connections, `tests/Feature` for HTTP/kernel behavior, and `tests/Database` for MariaDB behavior. Put deterministic migration probes under `tests/Fixtures/migrations`. New database tests must use `Tests\TestCase` and the disposable lifecycle. Later domain tests may use Laravel transactions or `RefreshDatabase` after isolation checks.

Use `App\Domain` for domain rules, `App\Application` for application services, `App\Infrastructure` for adapters, `App\Jobs` for bounded jobs, and `App\Livewire` for browser components when those implementations exist. Empty feature classes and placeholder services are unnecessary.

The existing `tests/fixtures` corpus is replay evidence with its own manifest and redaction contract. Never copy executable archived implementations into the application. Synthetic fixtures prove software behavior only.

The browser seed checks the disposable database guard and enables PDO's emulated prepares on its own connection to reduce network round trips. It creates and commits 51 independent replay workflows, verifies terminal safety and reconciles each report. Browser runs render exports for the first and last workflows for the report and printing journeys. The database test uses `--history-only`, which skips export rendering and logs the subprocess duration even if the 60-second limit expires. See the [bench timing record](acceptance/bench-2026-11.md#shard-1430-timing-headroom).

Data-only tests for appliance access, workflows, duplicate detection, exact targets, stopped evidence, components and evaluation use `Tests\Support\ReusesDatabaseSchema`. It reuses the migrated schema across consecutive classes that opt in and uses Laravel's `DatabaseTruncation` to clear data between cases. It restores the migration-seeded discovery/identity registry lock rows and the appliance maintenance row. A class that does not opt in invalidates the shared migration state; the next reusing class clears its table cache and rebuilds. Every case still starts with empty application tables and the original seed rows. The fixture opens no surrounding transaction, so real commits, independent connection reads and concurrency probes keep their existing meaning. Migration, schema-change and other database tests retain their fresh rebuilds. Use this fixture only when each case leaves the schema unchanged. Component and evaluation corruption fixtures restore their temporary trigger changes in `finally` before another case can run. Stopped-evidence cases alter stored replay rows and documents without changing the schema; their provider cases and assertions remain unchanged.

The fixture regression compares fresh data with two subsequent resets, including altered registry rows, independent-connection visibility, unchanged trigger definitions and restored foreign-key enforcement. This test setup change is intended to reduce repeated DDL under the existing CI budget. Canonical PHP 8.5/MariaDB timings and complete cleanup/verification evidence are required before claiming a budget improvement. It does not approve the separate thirty-shard producer proposal or change any deadline.

## Behavior test evidence

Write the failing test before its implementation. Record the command, exit code, expected behavior failure, and source revision. Then record the focused passing command and complete applicable suite at the final commit. Record formatting, static analysis, isolation, and cleanup results separately. A dependency failure or an earlier passing commit is not passing behavior evidence.
