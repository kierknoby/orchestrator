# Development roadmap

The project should evolve in separately reviewable steps. Use development branches and retain the engineer's control over source control, signing, isolated tests and deployment.

## Completed in development source

- One PHP 7.4-compatible application architecture, standard module metadata and dedicated Admin workbench plus CLI adapter.
- Version-reviewed declarative inspection operations; profile compiler, integrity-checked copyable and downloadable PHP commands, lint gate and SHA-256 manifest.
- Portable schema-2 configuration captures and scoped extension/routing exports, per-section hashes, profile-aware cross-version comparison and explicit trunk-role mapping.
- Typed reconciliation candidates, target-only preservation, graph dependencies, plan integrity manifest and target-bound read-only pre-flight.
- Strict input, output and credential boundaries. Corrective adapters not enabled.

## First development sequence

- PHP lint and engine contracts on 7.4 and 8.2. Isolated FreePBX 16/17 module installation, lifecycle, CLI and GUI checks.
- Verify every declared collector against both installed schemas/DB engines and dedicated read-only permissions. Review the legacy fallback and different table engines. Add captured synthetic schema fixtures, hard timeouts and efficient bounded profiles.
- Test file drop, file choice, download, paste, round-trip, malformed/duplicate/missing collections, target identity, stale capture, checksums and role mapping.
- Add explicit local inspection action only after proving a separate least-privilege connection, with a deliberate user action; no automatic runtime monitoring.
- Extend static checks: extension ownership/technology, feature-code collision detection, caller-ID and dial pattern semantics, relative route priority and emergency route restrictions.
- Optional custom destination adapter using the reviewed native API; resolve destination IDs by logical identity and reject ambiguities. Add safe dependency-specific voicemail/forwarding flags as separate scopes, not automatic copying.
- Post-change verification evidence: pending Apply Config, relevant live contact presence/state and generated dialplan checks on isolated systems. Do not infer call success from saved configuration.

## First corrective adapter

- Start with a simple fixed PJSIP extension creation candidate. Verify the appropriate native FreePBX provisioning API or reviewed Bulk Handler integration on both platforms.
- Validate actual target feature ownership, technology, free extension/device identities, voicemail and route dependencies. Generate new credentials on target; explicitly obtain any missing engineer-supplied settings.
- Compile a typed, bounded operation into a downloadable repair script with checksum, not arbitrary SQL. Add target identity and exact current-state preconditions, pre-flight output, explicit approval and backup/rollback plans.
- Ensure failed/partial changes are detected and handled; preserve unrelated resources, default to no deletion and no reload. Verify intended configuration before/after independently controlled Apply Config.
- Build separate adapters for route patterns, order, trunks and custom destinations only after validating their specific native APIs, local resource mapping and safety invariants. Never treat a route password, unknown time dependency or opaque dialplan destination as implicitly portable.
- Add action graph batching with dependency-safe boundaries; exact operation and backup/verification manifests must apply to every batch.

## Future integration

The module should be standalone. Reusable versioned desired-state contracts, inspection compiler, dependency planner and independently verified repair adapters may underpin a separate provisioning/recovery system. Do not introduce a dependency on an external product or customer-specific routing convention.

## Release readiness

No signing, upload, push, installation on production PBXs or automatic application of configuration until explicitly approved. Treat all platform claims as provisional until actual isolated GUI/CLI acceptance and regression tests pass.
