# Verification status

Orchestrator is an experimental 0.1.0 module developed by FreePBX UK. The checks below cover source-level contracts only; they do not establish FreePBX integration or live PBX behavior.

## Passed locally

- All 19 PHP files passed `php -l` on PHP 8.4.29.
- 43 PHP engine contract checks passed, covering configuration-capture validation and hashing, comparisons and mappings, read-only plans and pre-flight guards, outcome verification, dependency handling, and query restrictions.
- Six Python registry/fixture contract checks passed.
- Three shell-wrapper contract tests passed using a fake PHP executable. They check wrapper control flow and do not execute or validate the PHP collector.
- Six Node mocked-DOM workbench contract checks passed. They do not constitute a real browser or FreePBX GUI test.

**Total: 52 passing contract checks**, plus successful PHP lint of all 19 PHP files. These results were obtained locally; PHP 7.4 compatibility has not been runtime-tested.

## Not verified

- Installation, module loading, Admin routes, session/access behavior and CLI discovery on FreePBX/PBXact 16 or 17.
- Compatibility on PHP 7.4 or PHP 8.2, despite those being intended platform targets.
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
