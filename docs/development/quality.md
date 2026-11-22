# Quality checks

Run `./scripts/testing/run.sh quality` for formatting, syntax and policy with one locked project test image build. Individual `format`, `syntax` and `policy` commands remain available, along with `analyse`, `unit`, `application` and `test`. The `application` command runs the complete unit and feature suites once against disposable MariaDB. Database and browser setup repeat only `tests/Unit/TestDatabaseGuardTest.php` before provisioning the database. The `test` command still runs all application suites including MariaDB. Pint uses the Laravel preset. PHPStan starts at level 6 without a baseline. Increase strictness when focused tests demonstrate the intended rule; exceptions must name a scope, reason, owner, and removal condition.

The policy command checks domain dependency boundaries, direct subprocess execution in application code, seeders, and factories, literal credential assignments, and immutable locked dependencies. It emits JSON with paths and rule identifiers. These checks complement review; the credential pattern is deliberately narrow and does not claim to find every secret. Domain code must remain independent of framework, jobs, UI, and infrastructure. Hardware adapter execution needs its separately reviewed future contract.

The `security` command runs Composer's locked-dependency audit with network access only in its own container. That container receives neither database environment nor a database network. A network error fails the command. The database test network remains internal. No advisory result is reused as current evidence.

Literal callable targets remain tracked across assignments because a later assignment may be conditional. Reusing such a variable can fail the gate even after a safe assignment. Use distinct variables, or adopt a control-flow analyzer when legitimate reuse requires it.

The combined quality command keeps separate `<check>.stdout.log`, `<check>.stderr.log` and `<check>.result.json` files for format, syntax and policy. It stops on the first failure, preserves that exit code and still verifies cleanup. The trusted gate requires all three successful results.

The syntax command passes its PHP file inventory to one invocation of the locked
PHP linter. PHP checks each file without executing its source, reports every
syntax error, and returns failure if any file fails. This avoids starting PHP
once per file. Blade compilation and source-policy validation remain separate.

Each invocation writes `artifacts/testing/<unique-project>/result.json`, command output, and PHPUnit JUnit XML where applicable. Host evidence directories are private to their owner. A source revision override must match the checkout. Result metadata identifies source revision, duration, task, exit code, and whether the working tree is dirty. A dirty or unknown working tree is not exact-commit evidence. Pre-database guards retain their own log and JUnit file. Command stdout and stderr are separate so JSON output remains parseable. PHPStan, Pint, dependency audit, and policy commands emit machine-readable JSON. Do not commit artifacts. Preserve failing output for the PR, without credentials or customer data.

The complete application suite includes MariaDB migration checks. The separate repository contract validates the safe fixture manifest/schema, redaction, architecture documents, and workflow contracts. ci-fleet maps these commands through the [task plan](ci-fleet.md#avoiding-repeated-work). Pint checks PHP formatting. The Blade layout contains the shell styles; no separate frontend formatter is installed. Browser checks cover the Livewire shell and replay bench journey.

Data-only firmware tests, ComponentTest, EvaluationTest, StoppedEvidenceArtifactsTest and BenchShellTest use `Tests\Support\ReusesDatabaseSchema` to reuse migrations across consecutive classes that opt in and truncate data between tests. Classes that do not opt in invalidate the shared migration state. Component and evaluation fixtures restore any temporary trigger changes before the next case. Stopped-evidence cases leave the schema unchanged. The helper restores migration-seeded lock rows. The shell's login checks also need the users table; the shared setup initializes it before every case can render the page. Migration tests keep fresh schema setup and verify their own teardown and rebuild behavior. Historical migration fixtures restore only the columns present in their selected schema, so later account fields do not prevent the original immutability and rollback checks from running.

Frozen-clock scheduler recovery tests signal `schedule:interrupt` in their disposable test instance before `schedule:run`. This executes the due-event cycle without waiting for sub-minute repetition against a clock that cannot advance. It does not change the application's sampling cadence.

The container runtime probe also freezes its process clock and signals `schedule:interrupt` before `schedule:run`. It runs one complete due-event cycle in the disposable scheduler container, including observation sampling, without waiting for the rest of the real minute. Production `schedule:work`, its clock and the ten-second sampling cadence remain unchanged. Container teardown and exact image-absence checks still run within the existing task budget.

For later feature PRs, report the test-first revision and failing command, focused passing command, complete suite at the exact final head, formatter and static-analysis results, and any unavailable checks. Repeated runs must leave no project containers, networks, volumes, or test databases. No quarantined tests count as application evidence.

The gate compiles built-in Blade syntax and component bindings without executing templates or booting application code. Custom directives that introduce execution require their own compiler integration and regression. A failed Git status leaves the evidence cleanliness unknown.

The domain gate also rejects calls to loaded helpers whose definitions come from the locked Laravel framework. The process gate conservatively rejects builtin-like function names even if a namespace defines its own function with that name. Use a different function name until a concrete application need justifies namespace and control-flow resolution.

Ignored source files also mark evidence dirty, even when Docker excludes them. Remove local source caches before collecting exact-commit evidence. Docker includes Blade resources. Function-import aliases and fully qualified dependency names retain PHP's resolution rules.

The policy parses compiled Blade PHP before accepting its syntax. It checks literal callback targets at the declared argument position for common invoking APIs. Test evidence rechecks tracked and ignored source inputs and the checkout revision after cleanup before recording a clean source tree.

The policy checks named callback parameters and imported function aliases, rejects eval, and scans literal qualified class names. Global Process facade calls are prohibited. It parse-checks every scanned PHP file, including public entry points and artisan. Container-produced JUnit and browser artifacts are exported under a container subdirectory; the host invocation, output, and result files remain separate.

The domain boundary rejects Symfony, Livewire, and Twig dependencies as well as Illuminate. Known forbidden callable targets propagate through sequential variable assignments and callback parameters. Namespace-relative builtin names receive the same conservative process checks. This is a static review aid, not a PHP sandbox or a control-flow analyzer. Computed callables require review.

Source evidence checks a conservative superset of every path re-included by the Docker allowlist, including documentation and container configuration. Unreadable scanned PHP, Blade, and artisan files fail the policy with an unreadable-source result. Static facade aliases and output-buffer callbacks receive process checks.
