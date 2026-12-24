# Verification status — revision 2

The unsigned source was developed in an isolated computer without a working PHP executable, FreePBX installation, MariaDB or Chromium binary. It has not been installed or run against any PBX. Package installation and real browser launch were unavailable.

## Executed

- Six Python static registry/fixture checks: allowlisted columns, profile manifests, independently recomputed hashes of synthetic fixtures, dual-platform development metadata, checks against selected PHP 8-only syntax, and collector guard/limit markers. These are **not** a PHP execution test.
- Three shell-wrapper tests using a fake PHP executable: success path checks payload integrity before lint/execution and removes its owned temp file; corrupted payload never invokes PHP; failed lint prevents execution. These check real shell control flow, not PHP syntax.
- Six dependency-free Node mocked DOM interaction tests: snapshot file selection, drag-and-drop, malformed input preservation, oversized file rejection before read, clipboard fallback, download content and filename. These are **not** a real browser or FreePBX GUI test.
- JavaScript syntax check and XML parser check passed.

## Supplied; not executed here

- PHP engine contracts for deterministic snapshots, cross-version comparison, explicit trunk roles, raw target hash preservation, missing/target-only resources, dependencies and cycle rejection, typed PJSIP provisioning draft, plan checksums, selected-profile export and imports, corrupt/missing hashes, unsupported version, duplicate identities, disabled trunk and pending changes, fresh target guards, projected expected-state verification preserving target-only resources, unintended deletion detection, credential-column and arbitrary-SQL rejection.
- Native PHP CLI collector test against isolated DB fixtures; confirm PDO/MySQL client behaviour, access and transactions. No claim of actual live supporter status.
- Browser test using synthetic markup and Playwright. Run with an installed matching Chromium; then separately exercise the actual FreePBX admin layout. The static browser fixture is not equivalent to real module integration.

## First real GUI/CLI acceptance

1. Validate syntax with PHP 7.4 and 8.2; run engine contracts. On a disposable FreePBX 16 and 17, verify module load, Admin menu, direct-access guard, session and CLI command discovery.
2. Use synthetic bundled fixtures before any local collection. Validate both snapshots, export only extensions, re-import, compare, reconcile, confirm target-only data is preserved, inspect/download typed plan and guarded command. Compare the CLI results.
3. Test explicit trunk role mappings, duplicate/unknown mappings, input/output limits, corrupt JSON and hashes, unknown schema/versions, expired/changed target and unauthorized direct access. Ensure no background tasks, network connections, writes or Apply Config operations arise.
4. Review and run the collector only on isolated PBXs using a test account. Confirm all queries and schema, PHP 7.4/8.2 behaviour, legacy restricted-account fallback, non-transactional table refusal, timeouts, complete section hashes, guard mismatch and no leaked credential values. Recheck that captured snapshots contain synthetic data only when creating repository fixtures.
5. Establish a separately tested corrective adapter before adding any executable write command. Verify backup and rollback, change scope, failure behaviour, actual call-flow checks and separate Apply Config.

Nothing was staged, committed, pushed, signed or deployed.
