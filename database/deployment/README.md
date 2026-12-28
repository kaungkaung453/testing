# CL08–CL10 deployment on local MariaDB 10.4

## Current installation and release limits

The test and working migrations are complete. **Do not rerun installation on these databases.** Apache2.4 serves PawCare on loopback only. The Windows application reads a restricted credential per request and checks the migrated database at startup. The reviewer is provisioned separately. Website classification review remains disabled with `review_file` set to `null`.

| Verified baseline | Tables | Rows | Vaccination / other / unknown | Linked doses | Finalized records | Migration audits |
| --- | ---: | ---: | --- | ---: | ---: | ---: |
| Fresh demo | 18 | 363 | 2 / 15 / 0 | 2 | 5 | 0 |
| Migrated test | 18 | 813 | 2 / 61 / 44 | 2 | 6 | 65 |
| Migrated working | 18 | 386 | 2 / 15 / 0 | 2 | 5 | 19 |

All three paths use 17 triggers, two procedures and one read-only metadata view. The working migration preserved all 367 original rows and added 19 audit rows. The fresh demo was verified on an isolated disposable database and starts with an empty audit log.

**Unresolved verification discrepancy.** During the working migration, the checksum of the test identities' raw `SHOW GRANTS` output changed. The original output was not retained, so the cause remains unproven. Ordering is one possible explanation. An independent comparison of every privilege, column and scope matched the approved sets. The original application and reviewer credentials authenticated, the definer remained locked, password timestamps predated deployment, and the test data, next IDs and rehearsal fingerprints matched. Continuation was explicitly approved on that evidence. Compare normalized privilege sets, account locks and actual authentication on future checks. Never publish raw grants.

**Before public access** rotate every demo password, including those previously published in this repository. Removing login examples from documentation does not change passwords. Review all accounts and invalidate old sessions. Require an individually authenticated active administrator 1, review the mapping and obtain separate authorization before enabling web review. Never place the operator or a privileged setup login in the application. Other sites running as the same Apache LocalSystem account can access files readable by that identity. Request-local loading prevents shared environment exposure but cannot isolate code with the same Windows privileges. Separate the service identity and review hosting security before a public release.

## Identities and configuration

The exact column grants are in `includes/enforcement.php` under `rights()`. All principals are local to this MariaDB server.

| Database | Application | Locked definer | Reviewer for active administrator 1 |
| --- | --- | --- | --- |
| `pawcare_v2_test` | `pc_test_app` | `pc_test_owner` | `pc_test_review_1` |
| `pawcare_v2` | `pc_cl08_app` | `pc_cl08_owner` | `pc_cl08_review_1` |
| `pawcare_v2_cl10_guard_test` | `pc_guard_app` | `pc_guard_owner` | `pc_guard_review_1` |
| `pawcare_v2_cl10_guard_recovery` | `pc_recover_app` | `pc_recover_owner` | `pc_recover_review_1` |

The definer receives a random discarded password and `ACCOUNT LOCK`. It owns all enforcement objects including `pc_enforcement`. The application can read that view without trigger or routine administration rights. Its grants exclude audit writes, historical classification changes, role escalation, service definition edits and legacy invoice writes. PHP enforces actor and ownership checks within the shared login. The reviewer has only `EXECUTE` on the local `cl10_resolve` procedure. Reject extra grants, proxies, anonymous accounts and inherited roles.

### Operator and secret preparation

Use PHP 8.2 with PDO MySQL and MariaDB 10.4 on `127.0.0.1:3306`. Start PowerShell in the checkout root. Keep traffic and other writers away from the target until verification finishes. Use an isolated process and close it after the work.

1. Obtain approval for the exact target, account names, maintenance and cleanup. Have the DBA provide a separate authenticated localhost operator. Inject `PAWCARE_OPERATOR_USER` and `PAWCARE_OPERATOR_SECRET` into this process through a protected provider. Never use command arguments, a committed file, a web process or diagnostic output for credentials.
2. The operator needs target creation or migration DDL, data access, view and routine inspection, trigger and routine creation, and authority to grant the matrix in `rights()`. Scope grants to the exact database, escaping underscores in database-level grants. Grant only the server authority required for explicit definers (`SUPER` on MariaDB 10.4), account provisioning (`CREATE USER`) and read access to privilege metadata. Working migration also requires read-only access to the 18 test tables and metadata view for the receipt check. Never disable replication or logging to force success. Provisioning refuses general, slow or binary logging.
3. Generate two independent 32-byte random values through a secure provider. Encode each as exactly 64 lowercase hexadecimal characters without a newline. Store them outside the document root with restricted ACLs. Keep the reviewer secret offline while review is disabled. For provisioning and fresh verification only, inject them into the operator process as `PAWCARE_DB_SECRET` and `PAWCARE_CL10_REVIEW_SECRET`. Never log the environment.
4. Use these common settings. Treat every nonzero exit as a stop. Arrange operator removal in a DBA cleanup step even on failure. Verify only the intended permanent users remain, and check that the temporary operator and its grants are gone.

```powershell
$ErrorActionPreference = 'Stop'
$php = 'C:\xampp\php\php.exe'
$tool = 'database/deployment/deploy.php'
function Invoke-PawCareDeployment {
    & $php $tool @args
    if ($LASTEXITCODE -ne 0) { throw 'Keep the target offline and inspect the last receipt' }
}
```

## Fresh installation

Choose this path only on a **new server with an absent target and absent identities**. Keep the intended web route offline. Use `pawcare_v2` for a new working installation. For a separately approved disposable test change only `$db` to `pawcare_v2_cl10_guard_test`. The latter is CLI-only for this procedure and shares names with the disposable deployment suite. Never run both against the same copy. Do not point a fresh run at either retained installation.

After preparing the operator and secrets above, run the following in the same PowerShell process.

```powershell
$db = 'pawcare_v2'
$env:PAWCARE_FRESH_TARGET = $db
$env:PAWCARE_MAINTENANCE_TARGET = $db
$env:PAWCARE_DB_MODE = 'migrated'
$env:PAWCARE_DB_TARGET = $db
Invoke-PawCareDeployment fresh $db
Invoke-PawCareDeployment verify-fresh $db
```

The runner verifies the LF-normalized digests of `database/schema_v2.sql` and `database/seed_v2.sql`, checks the embedded V1 definitions and excludes all database selectors. It locks the installation name and refuses an existing database or principal. It creates the tables, verifies their structure and loads the 18 approved seed statements in one transaction. These demonstration visits are already completed. The seed links the doses before finalizing their records. The live guards would reject direct insertion of completed work.

After seed verification, the runner installs the complete definitions from `includes/enforcement.php`, V1 and `guards.sql` under the target's locked owner. It provisions the restricted identities and compares all rows with the pre-enforcement seed. No historical ALTER, backfill, migration audit or migration receipt is needed. Direct SQL imports and `tests/booking.php` alone cannot produce a deployable installation.

`verify-fresh` checks the initial seed counts, snapshots, dose links, finalized records, exact enforcement bodies, modes, signatures, grants, owner lock, read-only view and restricted logins. Use it before any business writes. A second `fresh` must refuse the existing target. For a disposable test, use a new CLI process with only the migrated target, mode and application secret to exercise `includes/database.php`. Remove the test database and temporary users only after separate approval, confirming the creation receipts, name, contents, grants and absence of other sessions. Retain a partial or unverifiable copy.

## Windows Apache handoff

For a new working site, configure only its Apache directory. Restrict HTTP and HTTPS to `127.0.0.1` and `::1`, allow only loopback host names, disable displayed diagnostics and use a dedicated writable PHP session directory and cookie name. Keep the site gated during verification. Test Apache syntax with `C:\xampp\apache\bin\httpd.exe -t` before a coordinated service start. Protect shared sites during any maintenance.

Use the ignored `config/db.local.php` with the following shape on Windows Apache. Preserve an existing working file. The old username/password example is for the original bootstrap only. The example path below is outside the checkout and must point to the exact application secret used at provisioning.

```php
<?php
if (PHP_SAPI !== 'apache2handler' || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    throw new RuntimeException('Local service only');
}
return [
    'mode' => 'migrated',
    'target' => 'pawcare_v2',
    'app_file' => 'C:/ProgramData/PawCare-Clinic/pawcare_v2/application.secret',
    'review_file' => null,
];
```

Protect the configuration and secret directory with Windows ACLs. Disable broad inheritance, allow the deployment owner to maintain files, give the actual Apache service identity read and traverse access to the configuration and application secret, and grant modify access only on the session directory. Verify the final ACL after any file replacement. Current-user DPAPI backups require the original user context and are not a service credential source. Keep a protected recovery copy and verify readback.

Windows Apache loads settings per request. Do not inject credentials through shared service environment variables or Apache `SetEnv`. CLI and isolated processes use local process variables. Missing or malformed migrated settings must fail closed. Confirm the service identity, login, role boundaries, owner history, appointment pages, read-only finalized documentation and CSRF-protected logout through the gated site. Verify denied access to internal paths, archives and unrecognized hosts. Open loopback access only after checking the final configuration and unchanged data.

## Existing database migration

Use this procedure only for an original v2 installation matching a reviewed entry in `manifests.php`. It describes the completed cutover and how to reproduce it on matching pre-migration inputs. **Neither retained database is an eligible source now.** Never apply this procedure to a fresh deployment.

1. Start with `pawcare_v2_test`. Review the historical evidence, exact database identity, table definitions, row fingerprints and next IDs against its own manifest. Check the 748 original rows and 63 known classifications. Keep the 44 unknowns NULL. A different source requires a new review. Never copy IDs across databases.
2. Follow the operator preparation above. Keep working Apache running for the isolated test migration. Stop all target writers, including scheduled and CLI jobs. Check active database sessions. The installer lock coordinates other installers only.
3. Save an access-controlled, encrypted copy of local configuration, credentials and site settings outside the web root. Verify readback. Secure the Git-ignored `database/backups` directory with ACLs and block web access. The CLI writes a timestamped compressed PHP archive and a SHA-256 sidecar, reads them back and checks the original manifest. The archive contains private records without encryption. Protect any off-host copies and retain previous sets.
4. Run the following commands for test. Record the exact new `guard_` set name and nonsecret receipts. Take the approved digest from the independently reviewed manifest. Stop if the plan differs.

```powershell
$db = 'pawcare_v2_test'
Invoke-PawCareDeployment plan $db
Invoke-PawCareDeployment backup $db
$testSet = Read-Host 'Verified test guard set name'
$env:PAWCARE_MAINTENANCE_TARGET = $db
$env:PAWCARE_APPROVED_SNAPSHOT = Read-Host 'Approved test source SHA-256'
Invoke-PawCareDeployment migrate $db $testSet
Invoke-PawCareDeployment verify $db $testSet
```

The runner compares the archive with the live source, including next IDs, before making changes. It checks for conflicting accounts and applies three table alterations. It then locks, backfills and checks classifications, links and audit entries in one transaction. After that commit it installs the same enforcement package and grants as a fresh install. Verification checks original rows, the reviewed changes, object definitions, owners and privileges. Check next IDs separately after migration. A complete matching installation can be verified again before business writes. Partial installations fail verification.

Check the test totals above and restricted logins. Use `PAWCARE_DB_MODE=migrated`, `PAWCARE_DB_TARGET=pawcare_v2_test` and the test application secret in an isolated PHP process. Exercise role boundaries, booking, vaccination coverage, completion, review authorization and customer privacy on disposable copies. Retain the exact test baseline for the working gate. The historical rehearsal verifier expects both original sources. The disposable deployment suite requires separate setup credentials, approval and unused names. Keep both suites away from the live site.

### Separately approved working cutover

Only after test verification, obtain working approval and prepare a new operator process with working secrets, the PowerShell function above and read-only test verification access. Coordinate downtime across hosted sites, gate traffic and stop writers. Repeat the protected configuration backup. In the approved elevated maintenance window, confirm Apache is stopped and there are no active writers before proceeding. Verify the working manifest independently for the original 367 rows, 17 known classifications and two dose links.

```powershell
Stop-Service -Name Apache2.4
if ((Get-Service -Name Apache2.4).Status -ne 'Stopped') { throw 'Service still active' }
$db = 'pawcare_v2'
Invoke-PawCareDeployment plan $db
Invoke-PawCareDeployment backup $db
$workingSet = Read-Host 'Verified working guard set name'
$env:PAWCARE_MAINTENANCE_TARGET = $db
$env:PAWCARE_APPROVED_SNAPSHOT = Read-Host 'Approved working source SHA-256'
$env:PAWCARE_TEST_RECEIPT = Read-Host 'Verified test guard set name'
$env:PAWCARE_WORKING_APPROVAL = $workingSet
Invoke-PawCareDeployment migrate $db $workingSet
Invoke-PawCareDeployment verify $db $workingSet
```

Working migration rechecks test against its receipt. Compare totals against the working baseline, verify restricted logins, remove the operator and deploy the matching PHP and migrated configuration. Follow the Windows Apache handoff above. Run `Start-Service -Name Apache2.4` only when the configuration and enforcement checks pass. Verify the service is running and perform gated read-only smoke checks before allowing localhost access.

## Recovery

Keep writers offline on failure. Roll back open data transactions. MariaDB DDL and account operations commit implicitly. A failed step can leave a database, objects or users behind. Retain the failed installation and receipts. Compare definitions, account identities, grants and data with the last verified step. Never resume partial DDL, run the seed again, adopt existing accounts or revert to privileged application credentials. Remove the temporary operator even on failure.

For separately approved pre-migration recovery, give a new operator access to **only the unused restore target** and supply the matching verified set. Select one pair. For the working source use `pawcare_v2_restore` and its working set in place of the test values.

```powershell
$env:PAWCARE_RESTORE_TARGET = 'pawcare_v2_test_restore'
$set = Read-Host 'Verified guard set for this source'
Invoke-PawCareDeployment restore $env:PAWCARE_RESTORE_TARGET $set
```

The restore verifies the archive and DDL before importing into a new database, binds values in foreign-key order and compares every row and next ID. Independently verify the restored copy and configuration backup. Removing a failed installation, replacing data or switching traffic requires separate approval.

The deployment archive covers the original tables only. It cannot recover later business writes. For fresh and migrated sites, arrange recurring protected backups of current data, schema, enforcement objects, grants and configuration, and test restoration separately. The manifest-bound `backup` command only accepts the original migration source.
