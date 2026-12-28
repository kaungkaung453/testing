<?php
declare(strict_types=1);
namespace PawCare\Deploy;
use PDO;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../../includes/enforcement.php';

// Only the reviewed LF-normalized versions are accepted. Re-review any new SQL
// before updating the digests. Quoted sample text contains embedded semicolons.
function freshStatements(string $kind): array
{
    demand(in_array($kind,['schema','seed'],true), 'input-kind');
    $reviewed = [
        'schema' => '4ac6c652eef5a4617b66face22caa2dccad39210884ca13956da18187408d331',
        'seed' => '1bc6087bb66eebef738294b30b58ea6e622c1ef11b22be1a550e34f671143606',
    ];
    $sql = str_replace("\r\n", "\n", file_get_contents(BASE . "/{$kind}_v2.sql"));
    demand(hash('sha256', $sql) === $reviewed[$kind], "Review changed $kind before running");
    if ($kind === 'schema') {
        // Validate the embedded V1 section but never install it as the importer.
        // Both paths supply their own reviewed objects separately.
        [$sql, $section] = explode('-- CL08', $sql, 2);
        $bodies = explode("\nDELIMITER ;", explode("DELIMITER //\n", $section, 2)[1], 2)[0];
        $base = array_filter(definitions('pawcare_v2'), fn($ddl) => preg_match('/^CREATE (TRIGGER|PROCEDURE) cl/', $ddl));
        demand(count($base) === 8 && $bodies === implode("//\n\n", $base) . '//', 'Unexpected enforcement DDL');
    }
    $sql = preg_replace('/^[ \t]*--.*$/m', '', $sql);
    $safe = [];
    foreach (preg_split('/;[ \t]*(?:\n|$)/', $sql) as $statement) {
        $statement = trim($statement);
        if (in_array($statement, [
            '', 'CREATE DATABASE IF NOT EXISTS pawcare_v2 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
            'USE pawcare_v2', "SET time_zone = '+07:00'", 'START TRANSACTION', 'COMMIT',
            'SELECT COUNT(*) AS total_users FROM pawcare_v2.users',
            'SELECT COUNT(*) AS total_appointments FROM pawcare_v2.appointments',
        ], true)) {
            continue;
        }
        if ($kind === 'seed' && in_array($statement, [
            "UPDATE medical_records SET finalised_at='2026-12-21 10:45:00' WHERE record_id=1 AND finalised_at IS NULL",
            "UPDATE medical_records SET finalised_at='2026-12-21 11:15:00' WHERE record_id=2 AND finalised_at IS NULL",
        ], true)) {
            $safe[] = $statement;
            continue;
        }
        $prefix = $kind === 'schema' ? 'CREATE TABLE' : 'INSERT INTO';
        $structure = preg_replace("/'[^']*'/", "''", $statement);
        $structure = preg_replace('/\b\d+\.\d+\b/', '0', $structure);
        demand(preg_match("/^$prefix [a-z_]+ \(/", $structure) === 1
            && !preg_match('~[.;#@\x60]|/\*|--|\b(USE|DATABASE|CALL|SELECT|OUTFILE|TRIGGER|EXECUTE)\b~i', $structure),
            "Unsafe $kind statement");
        $safe[] = $statement;
    }
    demand(count($safe) === 18, "Unexpected $kind statement count");
    return $safe;
}

function verifySeed(PDO $db, string $target): array
{
    targetOnlyHere($db,$target);
    $rows = dataRows($db);
    demand(array_map('count',$rows) === [
        'users'=>9, 'pets'=>10, 'service_resources'=>7, 'services'=>8, 'clinic_settings'=>7,
        'vet_schedules'=>198, 'appointments'=>15, 'appointment_services'=>17,
        'resource_reservations'=>17, 'appointment_status_history'=>49, 'medical_records'=>5,
        'prescriptions'=>0, 'vaccinations'=>2, 'medical_record_amendments'=>0,
        'invoices'=>7, 'invoice_items'=>9, 'payments'=>3, 'audit_logs'=>0,
    ], 'seed-counts');
    demand($db->query("SELECT COUNT(*) FROM users WHERE user_id=1 AND role='admin' AND status='active'")
        ->fetchColumn() === 1, 'seed-reviewer');
    demand(!$db->query("SELECT 1 FROM appointment_services s JOIN services c USING(service_id)
        WHERE NOT (s.is_vaccination <=> (c.category='Vaccination')) OR s.requires_vet<>c.requires_vet
        OR s.resource_type<>c.resource_type OR s.unit_price<>c.price OR s.duration_minutes<>c.duration_minutes
        OR s.service_name<>c.name LIMIT 1")->fetchColumn(), 'seed-snapshots');
    $checks = statements('verify.sql');
    foreach (['snapshots'=>[[17,2,15,0]], 'unresolved'=>[], 'violations'=>[], 'links'=>[[1,1,2],[2,2,4]],
        'finalized'=>[[1],[2],[3],[4],[5]], 'audit'=>[]] as $key=>$expected) {
        $query = str_replace(TARGET.'.','',$checks[$key][1]);
        demand($db->query($query)->fetchAll(PDO::FETCH_NUM) == $expected, 'seed-'.$key);
    }
    return $rows;
}

function verifyFresh(PDO $db, string $target, array $secrets): void
{
    $db->exec('START TRANSACTION READ ONLY');
    try {
        verifyEnforcement($db,$target);
        demand($db->query("SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema=DATABASE() AND table_type='BASE TABLE' AND engine='InnoDB'")
            ->fetchColumn() === 18, 'seed-tables');
        verifySeed($db,$target);
        $ids = identities($target);
        verifyRuntime(connectAs($target,$ids['app'],$secrets['app']),$target);
        $review = connectAs($target,$ids['review'],$secrets['review']);
        verifyGrants($review->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN),$target,'review');
    } finally {
        $db->rollBack();
    }
}

// Only the fresh CLI action can create a new installation. No historical DDL,
// migration archive, backfill, object replacement or partial-install resume.
function fresh(string $target, bool $verifyOnly, array &$created): void
{
    demand(defined('PAWCARE_DEPLOY_CLI') && in_array($target,['pawcare_v2',LAB],true)
        && getenv('PAWCARE_FRESH_TARGET',true) === $target
        && getenv('PAWCARE_DB_MODE',true) === 'migrated'
        && getenv('PAWCARE_DB_TARGET',true) === $target, 'fresh-target');
    $secrets = ['app'=>(string)getenv('PAWCARE_DB_SECRET',true),
        'review'=>(string)getenv('PAWCARE_CL10_REVIEW_SECRET',true)];
    foreach ($secrets as $secret) demand((bool)preg_match('/^[a-f0-9]{64}$/D',$secret), 'credential-format');
    demand($secrets['app'] !== $secrets['review'], 'distinct-secrets');
    $tables = freshStatements('schema');
    $seed = freshStatements('seed');
    $db = controlConnection();
    $lock = 'pawcare:deploy:'.$target;
    demand(sql($db,'SELECT GET_LOCK(?,0)',[$lock])->fetchColumn() === 1, 'busy');
    try {
        $db->exec("SET SESSION time_zone='+07:00', sql_mode='".MODE."'");
        if (!$verifyOnly) {
            demand($db->query("SELECT VERSION() LIKE '10.4.%MariaDB%' AND @@foreign_key_checks
                AND @@check_constraint_checks AND DATABASE() IS NULL")->fetchColumn() === 1, 'server');
            demand(!sql($db,'SELECT 1 FROM information_schema.schemata WHERE LOWER(schema_name)=?',[$target])
                ->fetchColumn(), 'existing-target');
            checkNewPrincipals($db,$target,$secrets);
            $db->exec("CREATE DATABASE $target CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $created[] = $target;
        }
        $db->exec("USE $target");
        targetOnlyHere($db,$target);
        if (!$verifyOnly) {
            foreach ($tables as $ddl) {
                targetOnlyHere($db,$target);
                $db->exec($ddl);
            }
            schemaMap($db);
            verifyTables($db);
            noExtras($db);
            // The seed contains historical completed visits. Load it under
            // maintenance before the live-only service and clinical guards.
            $db->beginTransaction();
            try {
                foreach ($seed as $statement) {
                    targetOnlyHere($db,$target);
                    $db->exec($statement);
                }
                $baseline = verifySeed($db,$target);
                $db->commit();
            } finally {
                if ($db->inTransaction()) $db->rollBack();
            }
            installEnforcement($db,$target,$secrets,$created);
            matchRows($baseline,dataRows($db));
        }
        verifyFresh($db,$target,$secrets);
        echo "Verified fresh $target: 18 tables, 363 seed rows, 17 triggers, 2 procedures, read-only view, restricted identities\n";
    } finally {
        sql($db,'SELECT RELEASE_LOCK(?)',[$lock]);
    }
}
