# Verification status

Orchestrator is an experimental 0.1.22 module developed by FreePBX UK. Verification below separates locally repeatable contracts from the specific FreePBX 17 development integration that was exercised; it does not establish production readiness.

## Current local checks

- The CLI contract passes 17 checks, including `preflight-create` and `reconcile --extension` acceptance/rejection, pair-only expected-hash projection, preserved target guards, resealing, and deferred operation reporting. A fake PHP executable provides only synthetic capture data; no real collector or PBX is contacted.
- The engine contract passes 68 checks, command-generation contract passes 32 checks, and the workbench integration contract includes focused media capture/comparison checks for a synthetic local sounds tree, envelope download, capture binding, path-safe output, CSRF rejection, four media result classes, extra target recordings, and no-audio-modification messaging. Tests use synthetic captures and isolated temporary files; they do not contact a PBX or database.
- Ringgroups are covered by a synthetic schema-2 fixture, static allowlist/profile checks, CLI generated-query and capture checks, GUI profile/reference import-export checks, comparison/member-order checks, local-reference warnings, duplicate group identity checks, and explicit unsupported reconciliation blocking. No PBX query or write is run by these contracts.
- IVR is covered by a synthetic schema-2 fixture, closed parent/entry column and join checks, CLI query/capture checks, GUI selector/import/export/comparison checks, logical-name identity comparison, selection/destination preservation, recording/destination review warnings, duplicate-name/selection and orphan blockers, and unsupported reconciliation checks. No PBX query or write is run by these contracts.
- Queues are covered by a synthetic schema-2 fixture, exact 22-column allowlist and profile checks, CLI query/capture checks excluding password and `queues_details`, GUI selector/import/comparison checks, queue-setting and destination comparison, local reference review warnings, duplicate/missing extension identity blockers, and explicit unsupported reconciliation checks. No PBX query or write is run by these contracts.
- Announcements are covered by a synthetic schema-2 fixture, exact ordered seven-column allowlist/profile checks proving `announcement_id` is omitted, CLI query/capture checks, GUI selector/import/comparison checks, logical description comparison, local recording/destination warnings, blank/duplicate identity blockers, and unsupported reconciliation checks. No PBX query or write is run by these contracts.
- Time Conditions are covered by a synthetic schema-2 fixture, exact condition-column order and sensitive/local ID exclusion checks, approved `timegroupid` join checks, CLI capture/query tests, GUI profile/import/comparison tests, logical identity and expression comparison, local-reference review, calendar semantic preservation, duplicate identity/orphan rule blockers, and unsupported reconciliation checks. No PBX query or write is run by these contracts.
- Recordings are covered by a metadata-only synthetic fixture using `fcode` values `0`/`1` and extensionless ampersand-separated custom references, exact five-column projection/filter checks, CLI and GUI profile/capture/validation/comparison checks, ordered reference preservation, blank/duplicate identity and native-placeholder exclusions, file-reference verification warnings, and blocked corrections. Contracts do not call `fileStatus()` or access audio files.
- The isolated System Recordings media verifier has a dedicated contract using temporary synthetic files/directories. It checks ordered reference resolution, allowlisted languages/formats, availability/size/SHA-256, missing/unreadable/unsafe states, symlink/non-regular/path traversal rejection, count/file-size bounds, and absence of absolute paths in results. It does not use native media helpers, copy/archive data, or modify audio; the verifier remains disconnected from GUI and CLI.
- The pure media comparison engine has an independent synthetic-result contract for matching/different checksums, missing target variants, unavailable source media, source-order preservation, malformed/ambiguous result rejection, and additive target-only reporting without deletion proposals. It performs no filesystem access and remains disconnected from GUI and CLI.
- Portable recording media manifests have a synthetic capture-bound contract covering deterministic canonical encoding, version and SHA-256 integrity validation, recording-section hash/source/timestamp binding, ordered per-recording references, language/format preservation, malformed/oversized/tampered/ambiguous inputs, and output of validated verifier results to the comparison engine. Fixtures include only synthetic hashes and metadata; manifests contain no audio, credentials or filesystem paths.
- CLI `capture-media` is covered with a fake local collector, a synthetic FreePBX Config directory, and temporary synthetic sounds. It checks combined capture/manifest JSON, root resolution through `ASTVARLIBDIR`, bounded language/format options, sanitized failures, and absence of audio/root data in the envelope. It does not invoke a real collector, PBX, or database.
- Workbench media capture/comparison is covered by its actual-view integration contract using a fake bounded collector, a synthetic FreePBX Config object, and temporary synthetic sound files. It checks downloadable envelope output, validation of both envelope captures against separately supplied configuration captures, rejection of detached captures, path-safe response output, CSRF enforcement, escaped status rendering, target-only reporting and absence of any audio write/transfer path. No FreePBX session, collector, PBX or database is used.
- The native extension adapter contract uses mocked Core methods and synthetic sealed plans/captures. It covers create behavior, identity conflicts, Core validation/import failures, secret non-disclosure, post-operation verification, approval-ready preflight and rejection of stale/drifted targets, target identity changes, pending Apply Config, blocked/extra plans, dependency errors and modified expected outcomes. It performs no real import, Core call for preflight, or PBX contact.
- Modified engine, CLI command and contract test pass `php -l` in the current development environment (PHP 8.4.29).

## Passed locally

- All 19 PHP files passed `php -l` on PHP 8.4.29.
- 43 PHP engine contract checks passed, covering configuration-capture validation and hashing, comparisons and mappings, read-only plans and pre-flight guards, outcome verification, dependency handling, and query restrictions.
- Six Python registry/fixture contract checks passed.
- Three shell-wrapper contract tests passed using a fake PHP executable. They check wrapper control flow and do not execute or validate the PHP collector.
- Six Node mocked-DOM workbench contract checks passed. They do not constitute a real browser or FreePBX GUI test.

**Earlier baseline: 52 passing contract checks**, plus successful PHP lint of all 19 PHP files. These results were obtained locally; PHP 7.4 compatibility has not been runtime-tested. The seven new capture checks above are subsequent and not included in that baseline total.

## Verified FreePBX 17 development integration

Environment: FreePBX Framework 17.0.35, Core 17.0.19, PHP 8.2.37 CLI, and MariaDB 10.11.19-MariaDB-0+deb12u1 on Debian 12. The unsigned module installed and enabled; the Admin page rendered; CLI command discovery and help passed. Generated collector command execution, embedded payload checksum verification and PHP lint passed. Identity and full captures succeeded with all 11 supported sections. Capture validation reported pending Apply Config, and scoped extension export/re-import passed. At that verification point, 67 engine contract checks passed. The full **0.1.5 GUI capture** completed successfully on FreePBX 17: the authenticated workbench captured the local PBX, showed success, populated the target capture, and made the configuration download available beside the capture action. The existing reference capture remained intact.

Native CLI capture verification was completed successfully using `fwconsole orchestrator capture --profile=all`; it returned a locally validated configuration JSON capture. Capture ran natively on the PBX CLI. The 0.1.5 workbench's GUI capture action is the preferred method; the CLI remains available in collapsed technical details.

This verifies the listed development path only. No private hostname, IP address or capture values are recorded here. FreePBX 17 successful GUI capture was verified; browser visual/button contrast and missing/malformed capture UX were not manually verified on the PBX. Local synthetic tests cover session/CSRF validation, profile rejection, target update/download rendering, reference preservation, and failure retention; they do not prove FreePBX 16 behavior, production readiness, or all web process permission/DB conditions.

## Not verified

- FreePBX/PBXact 16 integration, PHP 7.4 runtime compatibility, and production readiness.
- Native extension adapter behavior on actual Core 16/17, including Core return semantics, import side effects, race behavior, rollback and post-operation verification. The reported FreePBX 17 GUI capture result is not evidence that native extension execution was tested.
- Correction preflight's use against live FreePBX captures or any actual approval process. A sealed plan checksum is not a signature or authorization, and the approval-ready result is not wired to GUI/CLI or any execution path.
- Credential delivery/provisioning and Core-side secret logging/storage for the proposed extension adapter; credential field behavior must be verified before any real execution.
- Live GUI import/comparison/reconciliation, browser visual/button contrast, and GUI handling of missing/malformed captures; corrective operations and runtime call-flow.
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
