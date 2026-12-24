# Architecture

## Shared application engine

- RuleRegistry owns the declarative, version-reviewed inspection vocabulary. It accepts known tables, fields, join relations, filters and limits. There is no public raw-SQL or shell-expression input.
- CommandCompiler selects a profile and constructs an inspectable, portable PHP collector. An optional guard binds the exact target hostname, profile and captured section hashes. Its manifest includes byte length and SHA-256 of the exact command and embedded PHP payload. A private temporary script is verified byte-for-byte and linted before invocation, with owned-file cleanup on exit. A corrupted paste or PHP syntax failure stops before script execution. It may be copied or downloaded; neither GUI nor CLI executes it automatically.
- The collector captures selected relational data in a consistent read-only transaction. A restricted local DB credential can be used on legacy systems that lack read-only transaction syntax. A hard process deadline, row/field/byte bounds and modern statement timeouts are layered defences. Unknown platform/schema and failed queries yield no configuration capture.
- ConfigurationCapture parses bounded JSON, checks metadata and complete declared sections, verifies the SHA-256 manifest, and canonicalises each record multiset. A smaller profile can be exported from a broader capture. Schema 2 requires matching manifests and rejects schema 1.
- ConfigurationValidator identifies duplicate identities, orphaned route/trunk relationships, disabled/unknown trunk references, invalid route priorities and pending/unknown Apply Config state.
- ComparisonPolicy provides explicit, one-to-one logical trunk roles. Mapping changes only a comparison view; raw target values and hashes remain pre-flight authority. Environment differences such as framework/module versions and Apply Config state are distinguished from configuration differences.
- ReconciliationPlanner produces typed create/update candidates; target-only resources are always preserved. Ambiguous identity and incomplete scope block a plan. It builds a dependency graph, emits a non-executable extension provisioning draft where a straightforward PJSIP device pair can be identified, and creates a target-bound read-only pre-flight command.
- OperationGraph orders candidates using graph dependencies. They are data, never code. Cycles, duplicate IDs and unknown dependencies are rejected.
- ExpectedState projects typed changes in memory, preserving target-only resources and translating logical roles back into target names. Invalid or ambiguous projections block the plan. OutcomeVerifier checks a fresh, correctly scoped target against projected hashes, detects unintended removal and distinguishes pending Apply Config.
- PlanManifest hashes the review artefact, including raw target preconditions, expected outcome and pre-flight script. It is not a signature or an authorisation token.
- GUI and CLI call the same engine. The workbench is an engineer's sequence of steps, not a monitoring dashboard. Browser code reads local configuration capture files into text areas, copies and downloads content, and leaves authoritative parsing to PHP.

## Safety invariants

The module does not execute generated scripts, store remote credentials, perform network connections, alter dialplans, touch SIP secrets, or write PBX configuration. Generated commands are for engineer review and execution; currently the only implemented commands are inspection and pre-flight.

Selected fields can still contain customer or operational information. Export only what is necessary, keep files private, and exclude secrets, arbitrary KV-store dumps, executable config fragments and authentication material. The operator must check the local web/proxy logging policy. No actual PBX data should be placed in tests, docs or release packages.

Imported configuration captures and role mappings are untrusted. No imported content becomes executable SQL or shell. The command compiler uses only code-defined, reviewed identifiers and recognised joins. Dynamic host and hash guards are restricted to their schema and embedded as data literals. The collector checks guard conditions before returning evidence. Hostnames can be duplicated or forged; a hash is not evidence of the physical identity of a server. A fresh guard is not proof of subsequent state or authorisation of a write.

The 2 MB input cap and section limits bound processing. Reconciliation plans are additionally capped at 2,500 candidate operations; future batching must preserve dependency guards across batches. Collection output is accumulated incrementally with an unbuffered PDO cursor. A timeout cannot guarantee cancellation of a query that the database is still executing. Do not expose collection on a public endpoint or use it on a live PBX before testing.

## Reconciliation semantics

- Logical name/identity is primary. Resolve the target's internal IDs and dependencies immediately before any future mutation; do not force unrelated databases to use identical IDs.
- Preserve the distinction between unknown, intentionally different, absent, disabled and present. Never convert an uncollected section to an empty section.
- Raw section hashes support change detection and exact pre-flight checks. A separate mapped comparison hash can explain approved logical equivalence.
- Route sequence is compared as collected. Relative order of common routes, including gaps from explicitly preserved target routes, needs a dedicated rule; never automatically renumber. Credentials and obscure embedded references are not assumed transferable.
- Configuration and runtime state are different. A saved configuration can match while pending Apply Config, Asterisk-generated dialplan or live contact evidence does not. Operational probes belong in post-change verification, not a general-purpose reporting facility.
- No destructive actions are implicit. Deletion and replacement need a distinct future operation type, a reviewed dependency impact plan and an explicit approval boundary.

## Extending a repair adapter

A future adapter should accept a typed candidate and validated target evidence, not user-authored shell or SQL. It must discover target resource IDs, check all required dependencies, confirm the actual target identity, enforce freshness/expected state, refuse ambiguous changes, require backups and offer rollback, constrain writes to known operations, verify in transaction where supported, and leave Apply Config separate. Any candidate touching emergency routing, trunk roles, credentials, extension conflicts or opaque destinations must remain review-only until its supported version-specific path is verified.

For extension creation, the public Core schema contains user and device records but those records do not describe every provisioning side effect. NativeExtensionAdapter prepares a create-only draft against the reviewed Core Bulk Handler method signatures, without any execution path. Both Core versions default to replacing existing resources unless explicitly passed false; do not rely on that flag alone. Native validation is shallow and does not establish feature-code collision safety. The default native credential generator is not relied upon: generate a cryptographically secure fresh credential on the target through a tested, controlled adapter. Require the simple fixed PJSIP device relation, no voicemail/emergency/hint override in this first draft and no existing extension or device identity. Unsupported configurations remain review-only. Never construct direct users/devices/PJSIP inserts merely from a configuration capture.

For custom destinations, both public Custom Applications Registration module versions expose a read accessor, `getAllCustomDests()`. A future optional adapter should explicitly select target, description, return behaviour and return destination, excluding free-form notes and local IDs from equality unless a logical mapping is required. Avoid generic deserialisation and raw KV-store dumps. Confirm the accessor is read-only using the intended database/session on both test platforms.

The shared engine is reusable by other provisioning applications, but this module remains independently useful without them.
