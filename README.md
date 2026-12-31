# Orchestrator 0.1.29

Orchestrator is an **experimental FreePBX module developed by FreePBX UK** for engineer-led PBX configuration orchestration. Inspect a PBX, reconcile it against a peer or a desired configuration, prepare guarded actions and verify the outcome.

One shared engine serves **Admin > Orchestrator** and `fwconsole orchestrator`. There is no remote agent, AI dependency, background service or automatic change to a PBX.

Copyright © 2026 20 Telecom Ltd (trading as FreePBX UK). GPL-3.0-or-later. FreePBX is a trademark of Sangoma US Inc.

## Status

**Experimental and not for production.** The intended targets are FreePBX/PBXact 16 (PHP 7.4 / legacy MariaDB) and 17 (PHP 8.2 / modern MariaDB). FreePBX 17 development integration and native CLI `capture` were verified on Framework 17.0.35, Core 17.0.19, PHP 8.2.37 and MariaDB 10.11.19; results and remaining gaps are recorded in [verification status](docs/TESTING.md). FreePBX 16 and PHP 7.4 runtime compatibility, production readiness, live GUI import/comparison/reconciliation, corrective operations and call-flow remain unverified. The web interface deliberately does not execute collectors. Unsupported or non-transactional schemas fail closed.

The source targets PHP 7.4 syntax. Portable configuration captures use schema version 2.

## Guided workflow

The Admin workbench presents four stages: **Capture**, **Compare**, **Reconcile** and **Verify**. The preferred method is **Capture this PBX** in the authenticated workbench. It runs the bounded read-only collector under the web process's current permissions, without sudo or privilege escalation. Success is shown in the target panel with an adjacent download action; only the target is replaced and reference data is preserved. Failures leave existing capture fields intact. Import a reference capture through the prominent file control, or use the secondary manual JSON editor. When both captures contain JSON, the workbench guides the engineer to **Compare**; server-side validation remains authoritative and reports which capture is missing or malformed. Native CLI capture (`fwconsole orchestrator capture --profile=all`) and the alternate portable script remain available under expandable technical details.

`NativeExtensionAdapter` now has an isolated create-only execution method for the narrow fixed PJSIP extension draft. It calls Core's `bulkhandlerValidate('extensions', $data)` and `bulkhandlerImport('extensions', $data, false)`, checks live user/device identity conflicts again immediately before import, and generates a new cryptographically secure credential in process memory. Credentials are not returned by Orchestrator or included in captures. Credential delivery, Core-side logging/storage, atomic uniqueness behavior and replacement semantics are not verified; a race between identity check and import cannot yet be ruled out. The adapter requires explicit target identity/freshness, driver, feature-conflict, voicemail/emergency and backup/rollback prerequisites, returns sanitized pending-verification outcomes, and fails closed on unsupported input or Core errors. This method is not exposed by the GUI or CLI and is not an enabled corrective workflow. Do not invoke it against a PBX until Core return semantics, import side effects, credential handling, race behavior, rollback and post-operation verification are tested on disposable FreePBX 16/17 systems. No real-PBX execution has been performed for this adapter.

The adapter also provides a non-executing correction pre-flight gate. It requires a valid sealed review-only plan with exactly one supported extension/device creation pair and the expected dependency, then revalidates the structured records and provisioning draft. A canonical fresh target capture must match the plan's target identity, profile and raw section hashes; both timestamps must be current, and the fresh capture must be newer than the plan. Pending/unknown Apply Config, blocked issues, extra operations, missing evidence, drift, and modified expected outcome hashes are rejected. An `approval_ready` result is a structured review artifact only: it is not signed approval, does not execute Core, does not enable Apply Config, and does not authorize or queue a write.

`fwconsole orchestrator preflight-create <plan-file>` reads a bounded sealed plan file and obtains its evidence from a new local `capture --profile=all` through the existing engine before invoking that gate. It does not accept a supplied target/replacement capture or stdin as current-state evidence. The command prints sanitized structured JSON; rejected plans and failed local captures exit non-zero. It never invokes the native adapter's execution method or changes configuration. Contract tests use a fake PHP collector and synthetic captures; no PBX is contacted.

For a broader reconciliation result, `fwconsole orchestrator reconcile <reference-file> <target-file> --extension=999` can emit a resealed review plan containing only one supported missing fixed PJSIP extension and its required device. It preserves the original target identity/profile/capture/hash preconditions and guarded read-only command, recomputes projected expected hashes from that pair alone, and lists omitted candidates under `deferred_operations`. Ambiguous, existing, unsupported, blocked, or non-pair selections are rejected. This is still review-only; it does not enable writes or Apply Config, and the normal reconcile output is unchanged when `--extension` is omitted.

The Reconcile stage in the workbench presents a selector after preparing an eligible full plan. Choosing an extension submits the original captures through the existing CSRF-protected form; the server rebuilds the plan and validates the selected pair again before rendering a separate isolated-plan download. Deferred operations are listed, original target guards are retained, and the UI provides `fwconsole orchestrator preflight-create` instructions. Full reconciliation remains available by preparing the full plan again. Both forms remain review-only and corrective writes stay disabled.

The dedicated `ringgroups` profile captures only Framework version, pending Apply Config state and the allowlisted FreePBX 17 `ringgroups` columns (`grpnum`, `description`, `strategy`, `grptime`, `grppre`, `grplist`, `annmsg_id`, `postdest`, `alertinfo`, `remotealert_id`, `needsconf`, `toolate_id`, `ringing`, `cwignore`, `cfignore`, `cpickup`, `recording`, `progress`, `elsewhere`, `rvolume`). Ring group identity is `grpnum`; the member-list value is compared exactly, so its stored member order is preserved and differences remain visible. Recording IDs and destinations are local references and receive a review warning. Differences are explicitly marked unsupported and block reconciliation; the section is read-only and no writes are enabled. Existing profiles keep their original capture scopes.

The dedicated `ivr` profile captures Framework version, pending Apply Config state, IVR names/recording references from `ivr_details`, and selections/destinations from `ivr_entries`. Entry rows are joined to parent IVRs for their logical name; local numeric IDs are not captured as identity. The allowlist is limited to `ivr_details.id`, `name`, `announcement` and `ivr_entries.ivr_id`, `selection`, `dest`, with IDs used only by the approved join. Duplicate IVR names, orphaned entries and duplicate selections within one IVR block validation. Recording references and local destinations require review. Entries and selections are compared and preserved as captured; corrective differences are explicitly unsupported and block reconciliation. The profile is read-only and does not change any existing profile.

The dedicated `queues` profile captures Framework version, pending Apply Config state, and only the explicitly allowlisted non-secret `queues_config` fields: `extension`, `descr`, `grppre`, `alertinfo`, `ringing`, `maxwait`, `ivr_id`, `dest`, `cwignore`, `queuewait`, `use_queue_context`, `togglehint`, `qnoanswer`, `callconfirm`, `callconfirm_id`, `qregex`, `agentannounce_id`, `joinannounce_id`, `monitor_type`, `monitor_heard`, `monitor_spoken`, and `callback_id`. Queue identity is `extension`; ring behavior, wait settings, and destination/reference values are compared as captured. Local IVR, announcement, recording, callback, and destination references require target-side review. The `password` column and all arbitrary `queues_details` key/value data are excluded. Queue differences are review-only and explicitly block reconciliation; no write operations are enabled.

The dedicated `announcements` profile contains only Framework version, pending Apply Config state, and these fields from `announcement`, in order: `description`, `recording_id`, `allow_skip`, `post_dest`, `return_ivr`, `noanswer`, `repeat_msg`. `description` is the logical identity; the local `announcement_id` is neither collected nor compared. Blank or duplicate descriptions block validation. Populated `recording_id` and `post_dest` values are local references requiring review. Differences are explicitly unsupported and block reconciliation; writes remain disabled.

The dedicated `timeconditions` profile contains Framework version, pending Apply Config state, Time Conditions from `timeconditions`, Time Group names from `timegroups_details`, and rule expressions from `timegroups_groups`. Conditions use `displayname` as identity and capture only `displayname`, `time`, `truegoto`, `falsegoto`, `deptname`, `generate_hint`, `invert_hint`, `priority`, `timezone`, `mode`, `calendar_id`, `calendar_group_id` in that order. `timeconditions_id` and `fcc_password` are excluded. Time Groups use `description` as identity; rules join via `timegroupid` and capture the logical description with the time expression, never local numeric IDs. Duplicate/missing identities and orphaned rules block validation. Local Time Group, calendar, and destination references require review. Calendar-backed conditions remain distinct; their reference semantics are not assumed to match conventional Time Groups. Differences are comparison-only and block corrective reconciliation.

The dedicated `recordings` profile captures only Framework version, pending Apply Config state, and `displayname`, `filename`, `description`, `fcode`, `fcode_lang` from `recordings`. The native `__invalid` placeholder is excluded. `displayname` is the logical identity; local `id` and `fcode_pass` are excluded. `fcode` is stored as the boolean-like value `0` or `1`. Ampersand-separated extensionless `filename` references such as `custom/name&custom/alternate` are preserved in order as metadata, not interpreted or copied as audio. Populated filename references require later media dependency verification. This profile does not call `fileStatus()` or otherwise access, copy, or modify audio. Blank/duplicate identities block validation; comparison is metadata-only and corrective operations are explicitly unsupported.

`RecordingMediaVerifier` is an isolated, read-only media dependency check. The caller must explicitly supply a trusted, existing Asterisk sounds directory plus bounded language and format allowlists. It checks ordered extensionless references against only those language/format variants, reporting per-file availability, byte size and SHA-256 where available. It rejects absolute/traversal references, symlinks, non-regular entries, unreadable files, oversized files, and references exceeding fixed count/candidate-check and configurable byte limits. Results never include resolved absolute paths. The verifier only opens candidate audio for reading and hashing; it does not call `fileStatus()`, copy or modify audio, create archives, or otherwise write to the filesystem. These checks are a point-in-time inspection and do not guarantee runtime Asterisk resolution.

`RecordingMediaComparison` is a pure comparison engine with no filesystem access. It compares matching logical references and language/format scopes by SHA-256, preserves source-reference order, and classifies variants as `matching`, `missing`, `different`, or `unverifiable`. If source media was missing, unreadable or unsafe, the target cannot be treated as a verified copy; this remains `unverifiable`, distinct from a missing target for an available source. Additional target references are reported separately and never imply deletion. It produces no corrective operations.

`RecordingMediaManifest` provides deterministic version-1 JSON envelopes containing per-recording verifier results, bound to the capture's source identity, capture timestamp and recordings-section SHA-256. It validates canonical JSON and an integrity SHA-256 before returning normalized verifier results usable by `RecordingMediaComparison`; input is size-bounded and rejects duplicate, malformed, out-of-order, or capture-mismatched references. Manifests include hashes and safe logical names only—no audio bytes, credentials, or filesystem paths.

`fwconsole orchestrator capture-media` runs a local recordings-profile capture, then resolves the sound root exclusively from `$freepbx->Config->get('ASTVARLIBDIR') . '/sounds'`. The authenticated workbench also supports importing a reference capture-media envelope, capturing a local target envelope, downloading it, and comparing manifests. Both envelopes' embedded configuration captures and manifests are validated against the corresponding ordinary reference/target configuration captures before comparison. The UI distinguishes matching, missing, different and unverifiable dependencies, and reports extra target media without deletion proposals. GUI and CLI accept bounded language/format selections (defaults: `en` and `wav`), use existing web/CLI permissions without privilege escalation, and fail closed on invalid captures, limits or verification. Capture, verification and comparison do not transfer or modify audio; ordinary configuration comparison is unchanged. The separately described, explicitly authorised `export-media` command writes selected custom audio bytes only into a new local archive, without modifying source recordings.

`fwconsole orchestrator export-media <capture-media.json> <new-archive.zip> --recording="After Hours" --authorize-audio-export` writes a portable ZIP only after explicit audio-export authorisation. Repeat `--recording` for each exact display name. The command validates the envelope and bound manifest, selects only the named recordings' available `custom/` references and verified language/format variants, and rechecks file identity, size and SHA-256 while reading. It rejects changed, unsafe, missing-selected variants and over-limit exports. The ZIP contains `capture-media.json`, custom audio under safe `audio/<language>/custom/...` paths, and an `archive-index.json` listing every payload file and SHA-256. The archive is capped at 400 entries, 100 MiB per file and 256 MiB total audio, created exclusively with private permissions, and never overwrites an existing path. Standard Asterisk sound packages, unrelated files and credentials are excluded. This operation does not modify source media. Keep the archive private: it contains real audio bytes.

`fwconsole orchestrator inspect-media-archive <archive.zip>` validates an exported archive without extracting or installing its audio. It validates the embedded configuration capture, bound media manifest, index, ZIP directory and every payload checksum; it rejects duplicate entries, unsafe paths, symlinks, unindexed content, malformed archives and per-file/aggregate decompressed-size violations. The result is structured JSON containing the normalized capture and manifest plus an inventory of verified files, checksums and sizes. Inspection is read-only and bounded by the export limits.

`fwconsole orchestrator plan-media-import <archive.zip>` first validates the archive, then checks every archived audio path against the trusted local sounds tree resolved from FreePBX configuration, including paths without a corresponding local recordings definition. It emits a sealed, create-only review plan bound to the archive SHA-256, target recordings capture identity/hash and each verified destination-file state. Files are classified as `already_matching`, `eligible_for_creation`, `conflicting` or `unverifiable`. Existing different files are never proposed for overwrite; symlinks, unsafe/ambiguous dependencies and invalid archives are rejected. The plan has no executable commands and `execution_enabled` is always `false`; no audio is written or installed.

`fwconsole orchestrator apply-media-import <archive.zip> <plan.json> --approve=<plan-hash>` exposes that guarded executor as an explicit CLI-only action. It resolves the trusted sounds directory from `ASTVARLIBDIR`, captures fresh local recordings evidence, validates approval and every planned destination again, and creates only missing files with exclusive creation. Missing custom subdirectories may be created only beneath verified existing language directories; new paths receive parent ownership and safe permissions, while metadata of all existing paths is left untouched. Each imported file is checksum-verified after creation. Conflicts are never overwritten. Structured results report created/already-matching/failed files and explicitly confirm that recording database entries were not registered and FreePBX was not reloaded. No global `fwconsole chown` is run. Synthetic contracts use temporary files and fake collectors; no live PBX execution was performed.

`fwconsole orchestrator plan-recording-registration <archive.zip>` plans native registration of the selected recordings in a validated archive. It binds a sealed review plan to the archive, source definitions, checksummed audio references, trusted sounds root and current local recordings capture. Names are matched by `displayname`; duplicate identities and conflicting target definitions are blocked, matching definitions are reported, and every required audio reference must be locally present with checksums matching the verified archive/manifest. Any source recording with `fcode=1` is blocked because its feature code requires local authorization. `fwconsole orchestrator apply-recording-registration <archive.zip> <plan.json> --approve=<plan-hash>` requires explicit approval and fresh target evidence, then calls only the native `Recordings::addRecording($name,$description,$files,0,'',$fcode_lang)` API. The `files` value stays ampersand-separated; FreePBX allocates IDs, returned as a logical-name-to-ID mapping. The adapter never uses `addRecordingWithId()`, `updateRecording()` or direct SQL. The native method may mark Apply Config pending, but Orchestrator does not reload automatically. Contracts use a mocked API and synthetic audio; no live recording creation was performed.

Recording ID portability is deliberately separate from logical comparison. `recordings` remains metadata-only and excludes local `id` and `fcode_pass`; the dedicated `recording_ids` capture allows only `id` and `displayname`. `capture-media` binds that explicit mapping and its source-capture hash into an optional manifest field and retains the allowlisted ID capture in the envelope. Older manifests and archives without ID data remain valid. `fwconsole orchestrator map-recording-ids <archive.zip>` reads the archive and fresh local recordings/ID captures, then reports source-ID to target-ID mappings only where display-name identity, complete logical definitions, and archived-versus-local audio checksums agree. Missing or conflicting references are reported; it does not modify recordings or dependent IVRs, Announcements, Ring Groups, Queues, or other configuration.

1. Select a profile: identity, extensions, routing, ringgroups, ivr, queues, announcements, timeconditions, recordings or all supported sections. Native CLI capture runs the bundled registry-backed read-only collector and returns validated JSON. The alternate generated wrapper verifies its exact payload checksum, lints it and removes its temporary file on exit.
2. Load reference and target captures by paste, file picker or drag-and-drop. Validate before exporting. Captures contain routing and extension data; keep them private. Files are loaded into browser fields, and the server processes contents only when submitted.
3. Compare captures, then prepare a review-only reconciliation plan. Orchestrator identifies candidates, preserves target-only resources, models dependencies and can apply explicit trunk role mappings. The typed plan and target-bound read-only pre-flight are available for download.
4. Verify the target is unchanged by running the plan's pre-flight on the target, then verify the proposed outcome after any separately reviewed changes. Changes to captured fields, profile, host or expected hash invalidate the plan. A pre-flight does not authorize a write.

Corrective execution is deliberately disabled. Version-specific repair adapters, backup/rollback, exact target-state checks and independent approval must be implemented and tested first. **Apply Config** remains an explicit engineer decision. Outcome verification also checks that target-only resources remain preserved. Pending Apply Config is reported separately.

## Why portable configuration captures?

A full database dump copies internal ID relationships and may include credentials. Orchestrator captures explicitly selected, version-reviewed fields and compares logical identities and per-section SHA-256 values. A matching hash means the selected normalised records match, not that the complete PBX is identical or its calls work. Hostname and timestamps are observational metadata, not authentication. Local IDs, secret values and unrelated configuration are not transferred by default.

## CLI (candidate integration)

```sh
fwconsole orchestrator capture --profile=all
fwconsole orchestrator capture-media --profile=recordings > capture-media.json
fwconsole orchestrator export-media capture-media.json selected-recordings.zip --recording="After Hours" --authorize-audio-export
fwconsole orchestrator inspect-media-archive selected-recordings.zip
fwconsole orchestrator plan-media-import selected-recordings.zip
fwconsole orchestrator apply-media-import selected-recordings.zip reviewed-plan.json --approve=<plan-sha256>
fwconsole orchestrator plan-recording-registration selected-recordings.zip
fwconsole orchestrator apply-recording-registration selected-recordings.zip registration-plan.json --approve=<plan-sha256>
fwconsole orchestrator map-recording-ids selected-recordings.zip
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

The capture operation runs only the bundled, registry-backed read-only collector locally and returns validated canonical configuration JSON; it accepts a registered profile, not script or executable input. Execution is bounded by process, command, output and diagnostic limits. The collect operation **prints** the portable command, never executes it. Manifest includes exact script bytes and checksum. Configuration plan output contains typed non-executable candidates and a guarded read-only pre-flight script. Review every media import plan and supply its exact `plan_sha256` through `--approve`; import is create-only and has no database registration or reload step. A return code of 0 indicates the selected operation completed; 1 indicates invalid input or failure; 2 indicates differences, blocked or review-only status.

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
php tests/recording_media_archive_contract.php
php tests/recording_media_archive_inspector_contract.php
php tests/recording_media_import_planner_contract.php
php tests/recording_media_import_executor_contract.php
php tests/recording_registration_contract.php
php tests/recording_media_manifest_contract.php
php tests/recording_media_id_mapping_contract.php
php tests/capture_cli_contract.php
python3 tests/registry_contract.py
python3 tests/test_command_wrapper.py
node tests/workbench_contract.js
node --check assets/js/workbench.js
python3 tests/test_workbench.py
```

See [verification status](docs/TESTING.md), [architecture](docs/ARCHITECTURE.md), [development roadmap](docs/ROADMAP.md) and [platform review](docs/COMPATIBILITY.md).

No source-control, signing or production actions were performed.
