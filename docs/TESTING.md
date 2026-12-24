# Verification status

Orchestrator is an experimental 0.1.4 module developed by FreePBX UK. Verification below separates locally repeatable contracts from the specific FreePBX 17 development integration that was exercised; it does not establish production readiness.

## Current local checks

- The new capture CLI contract passes seven checks using a fake PHP executable; it never runs the real collector or contacts a database.
- The engine contract passes 67 checks, command-generation contract passes 32 checks, and the 0.1.4 workbench integration contract passes 20 checks, including successful/failing local-capture paths with a test double and module-scoped button-state coverage. The command-generation checks lint generated payloads; the GUI test double does not run the collector or connect to a PBX database.
- Modified engine, CLI command and contract test pass `php -l` in the current development environment (PHP 8.4.29).

## Passed locally

- All 19 PHP files passed `php -l` on PHP 8.4.29.
- 43 PHP engine contract checks passed, covering configuration-capture validation and hashing, comparisons and mappings, read-only plans and pre-flight guards, outcome verification, dependency handling, and query restrictions.
- Six Python registry/fixture contract checks passed.
- Three shell-wrapper contract tests passed using a fake PHP executable. They check wrapper control flow and do not execute or validate the PHP collector.
- Six Node mocked-DOM workbench contract checks passed. They do not constitute a real browser or FreePBX GUI test.

**Earlier baseline: 52 passing contract checks**, plus successful PHP lint of all 19 PHP files. These results were obtained locally; PHP 7.4 compatibility has not been runtime-tested. The seven new capture checks above are subsequent and not included in that baseline total.

## Verified FreePBX 17 development integration

Environment: FreePBX Framework 17.0.35, Core 17.0.19, PHP 8.2.37 CLI, and MariaDB 10.11.19-MariaDB-0+deb12u1 on Debian 12. The unsigned module installed and enabled; the Admin page rendered; CLI command discovery and help passed. Generated collector command execution, embedded payload checksum verification and PHP lint passed. Identity and full captures succeeded with all 11 supported sections. Capture validation reported pending Apply Config, and scoped extension export/re-import passed. At that verification point, 67 engine contract checks passed.

Native CLI capture verification was completed successfully using `fwconsole orchestrator capture --profile=all`; it returned a locally validated configuration JSON capture. Capture ran natively on the PBX CLI. The 0.1.4 workbench also offers authenticated GUI capture; the CLI remains available in collapsed technical details.

This verifies the listed development path only. No private hostname, IP address or capture values are recorded here. The GUI capture action and revised button colors have not yet been exercised in a browser on the PBX. Local synthetic tests cover session/CSRF validation, profile rejection, target update/download rendering, reference preservation, and failure retention; they do not prove PBX-specific web process permissions or DB behavior.

## Not verified

- FreePBX/PBXact 16 integration, PHP 7.4 runtime compatibility, and production readiness.
- Live GUI import/comparison/reconciliation and browser validation of the workbench, including the 0.1.4 local capture action and button contrast; corrective operations and runtime call-flow.
- Further session/access-path coverage beyond the specific Admin render and CLI discovery/help checks listed above.
- Native PHP collector behavior against MariaDB/MySQL, including PDO behavior, grants, transactions, schema compatibility, timeouts and read-only enforcement on a live PBX.
- Real PBX configuration behavior, call-flow outcomes, or any production readiness.
- Playwright browser checks in `tests/test_workbench.py`; the Playwright dependency and browser were unavailable. The passing Node tests use mocked DOM behavior and are not a substitute.

## First real GUI/CLI acceptance

1. Validate syntax with PHP 7.4 and 8.2; run engine contracts. On disposable FreePBX 16 and 17 systems, verify module load, Admin menu, direct-access guard, session and CLI command discovery.
2. Use synthetic bundled fixtures before any local collection. Validate both configuration captures, export only extensions, re-import, compare, reconcile, confirm target-only data is preserved, inspect/download typed plan and guarded command. Compare the CLI results.
3. Test explicit trunk role mappings, duplicate/unknown mappings, input/output limits, corrupt JSON and hashes, unknown schema/versions, expired/changed target and unauthorized direct access. Ensure no background tasks, network connections, writes or Apply Config operations arise.
4. Review and run the collector only on isolated PBXs using a test account. Confirm all queries and schema, PHP 7.4/8.2 behaviour, legacy restricted-account fallback, non-transactional table refusal, timeouts, complete section hashes, guard mismatch and no leaked credential values. Recheck that configuration captures contain synthetic data only when creating repository fixtures.
5. Establish a separately tested corrective adapter before adding any executable write command. Verify backup and rollback, change scope, failure behaviour, actual call-flow checks and separate Apply Config.

Nothing was staged, committed, pushed, signed or deployed.
