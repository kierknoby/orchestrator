# Platform review

This is a development compatibility review, not an installation or release certification.

## Public source conventions

- [Concurrency Count module metadata](https://github.com/freepbxUK/concurrencycount/blob/main/module.xml) uses the standard BMO/GUI and FreePBX console registration and declares both 16 and 17. Its [README](https://github.com/freepbxUK/concurrencycount) documents the PHP 7.4 source baseline and database capability checks.
- [Repeat Caller](https://github.com/freepbxUK/repeatcaller) documents PHP 7.4 and legacy MariaDB schema compatibility.
- [Registration Watch module metadata](https://github.com/freepbxUK/registrationwatch/blob/main/module.xml) declares 16 and 17, and the project documents cross-version GUI and database behaviour.
- [FreePBX Core 16](https://github.com/FreePBX/core/blob/release/16.0/module.xml) and [Core 17](https://github.com/FreePBX/core/blob/release/17.0/module.xml): selected users, devices, incoming, outbound routes, route sequences, patterns, trunk sequence and trunk fields exist in both public schemas. Some fields have different max lengths. No assumption is made that all installed or patched builds use an identical schema.
- [Framework 16](https://github.com/FreePBX/framework/blob/release/16.0/module.xml) and [Framework 17](https://github.com/FreePBX/framework/blob/release/17.0/module.xml): common admin/module inventory fields and framework PHP minima. Use PHP 7.4 syntax in module source, runtime PHP 8.2 or later for 17.
- [MariaDB transaction reference](https://mariadb.com/docs/server/reference/sql-statements/transactions/start-transaction) and [statement timeout reference](https://mariadb.com/docs/server/ha-and-performance/optimization-and-tuning/query-optimizations/aborting-statements): read-only transactions and version-dependent statement timeouts need capability-aware execution. Legacy fallback permits only a verified existing SELECT-only account and transactional tables; otherwise collection stops.

The [Core 16](https://github.com/FreePBX/core/blob/release/16.0/Core.class.php) and [Core 17](https://github.com/FreePBX/core/blob/release/17.0/Core.class.php) native Bulk Handler validation/import methods are present on both branches. They are the candidate integration boundary for a simple extension repair adapter, not an approved or tested execution path.

## Required test matrix

| Component | FreePBX/PBXact 16 | FreePBX/PBXact 17 |
|---|---|---|
| PHP | 7.4 | 8.2+ |
| Database candidate | MariaDB 5.5 legacy and supported newer versions | MariaDB 10.x/11.x on Debian |
| Module registration | Test unsigned dev installation, Admin menu, BMO lifecycle and CLI | Same |
| Collector | Confirm schema, storage engines, read-only mode or restricted-account fallback, deadlines and capture completeness | Confirm read-only transaction, schema, statement and process deadlines |
| Portable files | Export, import, profile subset, malformed JSON, hash tampering and 16/17 cross-version comparison | Same |
| Action planning | Target identity, stale target, dependencies, preserve target-only, no writes | Same |
| Real GUI | Native 16 layout and authentication, file drops, copy and downloads | Native 17 layout and authentication, file drops, copy and downloads |

Do not infer actual compatibility from matching source schema alone. Older systems are legacy test subjects, not a recommendation to deploy unsupported systems. No production use of this unsigned candidate.
