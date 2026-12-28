# CL08–CL10 rehearsal V1

This is the historical rehearsal package for local MariaDB 10.4.32 and PHP 8.2. The only database it creates or migrates is `pawcare_v2_cl08_rehearsal`. Keep that database for integration. The working and test databases were read-only inputs. Both have since been migrated. These commands require the original fingerprints and a separate CLI setup configuration. Leave the retained databases and current Apache configuration untouched.

Use the [deployment guide](../../deployment/README.md) for fresh installations, controlled migrations and recovery. The eight V1 objects below form only the rehearsal baseline.

## Scope and verification

Run commands from the repository root. Restrict access to the backup directory, keep it ignored and retain its checksums and installation receipt. Archives contain sensitive application data. They have a PHP exit guard and an Apache deny rule. They are compressed, **not encrypted**. Store any off-host copy in protected storage.

The following historical command checked the rehearsal without making database changes. It requires the backup set name printed at creation. It compares both sources with their original schema definitions, next IDs, row counts and per-row fingerprints. Both migrations changed those inputs. A comparison against the current databases would fail.

```powershell
C:\xampp\php\php.exe database/migrations/20261227_cl08/rehearse.php --verify <backup-set>
```

The two initial operations below apply only when the target is absent. Both refuse an existing rehearsal. There is no drop, overwrite or adoption mode. Do not rerun creation against a retained installation.

```powershell
C:\xampp\php\php.exe database/migrations/20261227_cl08/rehearse.php --backup
C:\xampp\php\php.exe database/migrations/20261227_cl08/rehearse.php --rehearse <backup-set>
```

1. Use an idle server and keep the rehearsal isolated from web traffic throughout installation. Check Apache access restrictions, grant enforcement, database identity, available disk space and the absence of conflicting accounts or objects. Keep the original server time zone for TIMESTAMP comparisons.
2. The backup utility writes two timestamped logical snapshots under `database/backups/`. Each contains the 18 SHOW CREATE TABLE definitions and ordered rows, including generated values. Readback verifies SHA-256, decoding and exact equality. The manifest is tied to the reviewed test dataset and seed revision.
3. Creation rechecks the sources and uses plain CREATE DATABASE. The archive reader accepts only the reviewed schema fingerprint, excluding numeric next-id counters. It creates tables in parent order and binds data as parameters. Generated columns are recomputed and compared. No dump script, credential import, USE statement or foreign-key bypass is involved.
4. The runner compares all original fields and definitions before any ALTER. It applies each V1.sql statement separately. The approved backfill runs once under locks after the three ALTERs and before enforcement objects exist. It checks all original data, new values and system audits before committing. A failure rolls back the entire data phase.
5. The final receipt pins the normalized V1 plan and actual table, trigger and procedure definitions. An internal second pass verifies an exact match and performs no DDL or DML. A changed candidate must fail. Verification checks every original row excluding only the two new columns, then reconciles those columns and all 65 added audits independently. Rollback-only probes may advance rehearsal AUTO_INCREMENT counters.
6. `verify.sql` contains schema-qualified diagnostic reads. Use the CLI for full archive and definition checks. Never import V1.sql as a dump. Its routine bodies require the runner's individual statement boundaries.

## Evidence and invariants

Catalogue category is authoritative for new bookings. Under the existing booking locks, supply the exact boolean derived from the locked category. Reclassification affects future bookings. Existing snapshots cannot be cleared or changed.

`manifest.php` binds the approved identities to exact original record sets. Seed rows 1–17 match the historical seed. The extra 46 nonclinical bathing and grooming snapshots are negative. All other 44 clinical rows remain unknown. Never infer an unknown classification from a name, the latest catalogue or the absence of a vaccine. The two seed doses match their own examination dates and sole completed vaccination services. All other historical links would need explicit evidence and a new reviewed manifest. Backfill entries use a NULL system actor to avoid inventing a human decision.

New doses require a draft belonging to the same appointment as a completed clinical vaccination service by the record's veterinarian. Multiple doses can share a service. Historical unlinked doses are protected. Clinical finalization and administrator completion check coverage of every completed vaccination service and reject unknown completed classifications. Cancelled services need no doses. The triggers do not replace application authorization or appointment locking.

## Authorization boundary

The rehearsal uses two newly created loopback-only principals with random in-memory authentication. It refuses pre-existing reserved or anonymous accounts. Only the temporary reviewer receives EXECUTE on `cl10_resolve`. The writer has limited status update access. Neither receives direct classification or audit writes. The runner verifies authenticated and session identities match and removes its accounts and grants in cleanup. If interrupted, have a DBA check the exact created principals and remove only verified temporary accounts. Never reuse a pre-existing login.

No reviewer is enabled after cleanup. For a separately approved deployment, provision an individually authenticated principal bound to a verified administrator. The rehearsal binds one login to demo administrator 1. Require exact grants, no proxy or anonymous mappings, no inherited broad writes, a restricted routine definer and no direct audit or classification updates. Verify effective grants independently. USER() is an additional check inside definer objects. The EXECUTE grant and identity binding are essential. Shared privileged application credentials are unsuitable for this boundary. A privileged DBA can bypass controls.

For an authorized review, verify the original evidence, begin an explicit transaction, call `cl10_resolve(id, flag, evidence_reference, reason)` and commit only the approved decision. The procedure locks the active administrator and unresolved item, records evidence and reason, and resolves exactly once. Any SQL exception rolls back the transaction. Evidence quality requires human review. The rehearsal probes inspect the uncommitted changes using additional test privileges and roll back. The deployed reviewer has no direct table access.

## Partial failure and recovery

MariaDB 10.4 DDL implicitly commits. A failed ALTER cannot be undone with a data rollback. Stop writers on any discrepancy. Retain the database, both archives and all step receipts. Compare actual definitions with SHOW CREATE and the last verified step. A crash can occur between a statement and its receipt. Treat missing receipts or unexplained definitions as unknown state. Never assume a step failed merely because its receipt is absent.

Do not retry creation, delete rows, drop objects or replay the seed. If backfill was interrupted, verify that all new values and audit entries either committed together or rolled back. After authorization, recover by a reviewed forward repair from the verified state or restore the original archive into a separately approved empty isolated database. For that restore, use the same parent order, schema allowlist and bound values, then verify every original field before cutover. This runner has no facility to overwrite an existing database or select another destination. Preserve the current rehearsal until a separate recovery decision.

## Historical integration tests

The eight rehearsal definitions covered the original integration tests. Current migrated web requests require the [full deployment package](../../deployment/README.md), including eleven additional triggers and the read-only view. The retained rehearsal is outside the migrated web target list.

**Do not run the following historical commands on the deployed server.** The rollback test expects to create a temporary reviewer named `pc_cl08_review_1`. The working database now uses that name for its permanent restricted reviewer. Never repurpose it, change its privileges or supply its credential to a rehearsal.

These commands require a separately authorized, isolated server with the original source fingerprints and setup configuration. The appointment suite verifies fixture ownership and all original rows before cleanup. Its finalization probe rolls back before commit because finalized doses cannot be deleted. The review test requires temporary account administration, refuses existing reviewer accounts and rolls back each decision before removing the temporary login.

```powershell
C:\xampp\php\php.exe tests/appointment_regression.php --rehearsal
C:\xampp\php\php.exe tests/clinical_review.php --rehearsal
```

For a separately approved fresh installation, use the [fresh CLI procedure](../../deployment/README.md#fresh-installation). Both SQL files contain working database selectors. The CLI verifies the full file digests, excludes database selectors and loads the linked seed before installing all deployment guards. Never import either file into a retained database.
