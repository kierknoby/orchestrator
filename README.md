# Orchestrator 0.1.1

Orchestrator is an **experimental FreePBX module developed by FreePBX UK** for engineer-led PBX configuration orchestration. Inspect a PBX, reconcile it against a peer or a desired configuration, prepare guarded actions and verify the outcome.

One shared engine serves **Admin > Orchestrator** and `fwconsole orchestrator`. There is no remote agent, AI dependency, background service or automatic change to a PBX.

Copyright © 2026 20 Telecom Ltd (trading as FreePBX UK). GPL-3.0-or-later. FreePBX is a trademark of Sangoma US Inc.

## Status

**Experimental and not for production.** The intended targets are FreePBX/PBXact 16 (PHP 7.4 / legacy MariaDB) and 17 (PHP 8.2 / modern MariaDB). A FreePBX 17 development integration was verified on Framework 17.0.35, Core 17.0.19, PHP 8.2.37 and MariaDB 10.11.19; results and remaining gaps are recorded in [verification status](docs/TESTING.md). FreePBX 16 and PHP 7.4 runtime compatibility, production readiness, live GUI import/comparison/reconciliation, corrective operations and call-flow remain unverified. The new 0.1.1 local `capture` action has not yet been exercised on a PBX. Unsupported or non-transactional schemas fail closed.

The source targets PHP 7.4 syntax. Portable configuration captures use schema version 2.

## Guided workflow

1. Select an inspection profile: identity, extensions, routing or all supported sections. Generate the command and review it. Copy or download the script; its SHA-256 checksum and embedded PHP payload checksum are displayed. The copyable wrapper creates its own private temporary PHP file, verifies the exact payload checksum, lints it and only then runs it; its own temporary file is removed on exit.
2. Run it as an authorised engineer on the intended **isolated test PBX**. The command uses local DB access and fixed read-only collection operations. It does not print passwords. Copy only the resulting JSON. The file contains routing and extension data; keep it private.
3. Validate the reference configuration capture and target capture. Paste JSON, choose a file or drop a .json capture in either field. Download a validated capture or export a smaller profile, e.g. extensions and devices, for another PBX. Files are locally read into the browser fields; the server processes contents only when submitted.
4. Select **Prepare reconciliation plan**. Orchestrator identifies create/update candidates, preserves target-only resources, models dependencies, and generates a target-bound pre-flight command. Explicit trunk role mappings can account for intentional name differences. A typed plan can be downloaded and checksum-verified.
5. Run the guarded pre-flight on the target; import its fresh output. If a captured field, profile, host or expected hash changes, discard the plan and reconcile again. A completed pre-flight does not authorise any write.
6. Corrective execution is deliberately disabled. Version-specific repair adapters, backup/rollback, exact target-state checks and independent approval must be implemented and tested first. **Apply Config** remains an explicit engineer decision. Re-collect and use the saved plan to verify the proposed outcome. This is different from cloning the reference: it also checks that the expected target-only resources were preserved. Pending Apply Config is reported separately.

## Why portable configuration captures?

A full database dump copies internal ID relationships and may include credentials. Orchestrator captures explicitly selected, version-reviewed fields and compares logical identities and per-section SHA-256 values. A matching hash means the selected normalised records match, not that the complete PBX is identical or its calls work. Hostname and timestamps are observational metadata, not authentication. Local IDs, secret values and unrelated configuration are not transferred by default.

## CLI (candidate integration)

```sh
fwconsole orchestrator capture --profile=all
fwconsole orchestrator collect --profile=extensions
fwconsole orchestrator manifest --profile=routing
fwconsole orchestrator import captured.json > normalised.json
fwconsole orchestrator export normalised.json --profile=extensions > extensions.json
fwconsole orchestrator validate extensions.json
fwconsole orchestrator compare reference.json target.json
fwconsole orchestrator reconcile reference.json target.json --mapping=roles.json
fwconsole orchestrator verify-preflight target-before.json target-after.json
fwconsole orchestrator verify reference.json target-after.json
fwconsole orchestrator verify-outcome plan.json target-after.json
```

The capture operation runs only the bundled, registry-backed read-only collector locally and returns validated canonical configuration JSON; it accepts a registered profile, not script or executable input. Execution is bounded by process, command, output and diagnostic limits. The collect operation **prints** the portable command, never executes it. Manifest includes exact script bytes and checksum. Plan output contains typed non-executable candidates and a guarded read-only pre-flight script. A real-world plan must be reviewed, not piped into a shell. A return code of 0 indicates the selected operation completed; 1 indicates invalid input or failure; 2 indicates differences, blocked or review-only status.

### Explicit mapping example

```json
{"trunk_roles":[{"reference":"Example Primary","target":"Example Peer Primary"}]}
```

Mapping is one-to-one and both named trunk identities must already exist and be unique. It changes only the comparison view, not the stored capture or the raw target pre-flight hashes. No hidden exclusions and no automatic renumbering.

## Database access

The command uses the installed FreePBX PDO interface by default. It attempts a consistent read-only transaction. When legacy MariaDB lacks read-only transaction syntax, collection is permitted only when explicit grant inspection verifies a strictly SELECT-only account for the PBX database. It refuses an ordinary privileged account in that fallback. No user or database grant is created by the module.

For a pre-existing restricted local test account, the operator may set `ORCHESTRATOR_DB_CREDENTIALS` to an absolute path to a private, owner-accessible (0600) JSON file containing `socket`, `username`, `password`. Never paste that file into the GUI or commit it. Its values stay on the PBX; they are not included in configuration captures, commands, logs or replies. The collector will reject symlinks, non-private permissions and unknown field names.

The script selects specific columns only, validates transactional table engines, applies bounded row/field/byte limits, checks framework version, uses a process deadline and modern MariaDB statement deadlines where recognised. It will not start in an existing transaction. Database/bootstrap errors are not echoed to avoid exposing sensitive detail. On older database engines, server-side statement deadlines may be unavailable; a process timeout alone is not a guarantee of immediate server-side cancellation. Test performance and privileges on a disposable PBX before any real use.

## Development tests and installation

Review the unsigned module source and use the normal local module development workflow on isolated FreePBX 16 and 17 environments only. Metadata permits both development test targets, not a claim of production acceptance. Do not bypass or disable signature verification on production systems. Install and upgrade/uninstall tests, GUI routes, actual CLI discovery, DB behaviour and signed packaging all require separate verification.

```sh
php tests/engine_contract.php
python3 tests/registry_contract.py
python3 tests/test_command_wrapper.py
node tests/workbench_contract.js
node --check assets/js/workbench.js
python3 tests/test_workbench.py
```

See [verification status](docs/TESTING.md), [architecture](docs/ARCHITECTURE.md), [development roadmap](docs/ROADMAP.md) and [platform review](docs/COMPATIBILITY.md).

No source-control, signing or production actions were performed.
