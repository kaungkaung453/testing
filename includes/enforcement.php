<?php
declare(strict_types=1);
namespace PawCare\Deploy;

use PDO;
use RuntimeException;

const LAB = 'pawcare_v2_cl10_guard_test';
const RESTORE_LAB = 'pawcare_v2_cl10_guard_recovery';
const MODE = 'STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION';
const BASE = __DIR__ . '/../database';
const TABLE_DIGESTS = [
    'services'=>'4b9e07e2ea5c6b21f3ece0804e391b68b0f704ce04dcfb0adc3c56a9452445f9',
    'appointment_services'=>'5b2ae3facd196abac70a9e2a314886db97b7e962b69188c07f79055bab734a5e',
    'vaccinations'=>'3219e0b5be7b2fe8c8167237a3be92804ecfdf0246cc8c0dd82824c348580888',
];

function demand(bool $value, string $code): void
{
    if (!$value) {
        throw new RuntimeException($code);
    }
}

function identities(string $target): array
{
    $prefix = match ($target) {
        'pawcare_v2' => 'pc_cl08',
        'pawcare_v2_test' => 'pc_test',
        LAB => 'pc_guard',
        RESTORE_LAB => 'pc_recover',
        default => throw new RuntimeException('target'),
    };
    return ['app'=>$prefix.'_app', 'owner'=>$prefix.'_owner', 'review'=>$prefix.'_review_1'];
}

function connectAs(string $db, string $login, string $secret): PDO
{
    identities($db);
    demand($secret !== '', 'credential');
    $pdo = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4;dbname='.$db, $login, $secret, [
        PDO::ATTR_EMULATE_PREPARES=>false, PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::MYSQL_ATTR_MULTI_STATEMENTS=>false,
        PDO::MYSQL_ATTR_LOCAL_INFILE=>false,
    ]);
    $pdo->exec("SET SESSION time_zone='+07:00', sql_mode='".MODE."'");
    identity($pdo, $db, $login);
    return $pdo;
}

function identity(PDO $pdo, string $db, string $login): void
{
    $name = $login.'@localhost';
    demand($pdo->query('SELECT DATABASE(), CURRENT_USER(), USER(), CURRENT_ROLE(),
        @@foreign_key_checks, @@check_constraint_checks')->fetch(PDO::FETCH_NUM)
        === [$db,$name,$name,null,1,1], 'identity');
}

function verifyTables(PDO $pdo): void
{
    // Pin every column, key, check expression, FK rule and engine. Ignore next IDs only.
    foreach (TABLE_DIGESTS as $table=>$hash) {
        $ddl = $pdo->query("SHOW CREATE TABLE $table")->fetch(PDO::FETCH_NUM)[1];
        demand(hash_equals($hash, hash('sha256', preg_replace('/ AUTO_INCREMENT=[0-9]+/', '', $ddl))),
            'table-'.$table);
    }
}

// Same reviewed source for installation and runtime verification.
function definitions(string $db): array
{
    $ids = identities($db);
    $v1 = str_replace("\r\n", "\n", file_get_contents(BASE.'/migrations/20261227_cl08/V1.sql'));
    demand(hash('sha256', $v1) === '81d5e8f993dddada99e15f55ad026ea67851fc7852fbc28e268dffe0ff02a548', 'v1');
    $guards = str_replace("\r\n", "\n", file_get_contents(BASE.'/deployment/guards.sql'));
    demand(hash('sha256', $guards) === 'c429c7ec2a949e037b436493fbd4650f8d3c6df9666aca14574afbaf9a975934',
        'unreviewed-supplement');
    $source = str_replace(['pawcare_v2_cl08_rehearsal.', 'pc_cl08_review_1'], ['', $ids['review']], $v1)
        . "\n" . $guards;
    $parts = preg_split('/^-- @(trigger|procedure) ([a-z0-9_]+)\n/m', $source, -1, PREG_SPLIT_DELIM_CAPTURE);
    array_shift($parts);
    $objects = [];
    foreach (array_chunk($parts, 3) as [$type,$name,$sql]) {
        demand(str_starts_with($sql, 'CREATE '.strtoupper($type)." $name"), 'object');
        $objects[$name] = rtrim(trim($sql), ';');
    }
    // A child may never be moved to a different record. Validate OLD on
    // DELETE too. Lock its parent against concurrent clinical finalization.
    foreach (['prescriptions'=>'rx','vaccinations'=>'dose'] as $table=>$short) {
        foreach (['INSERT','UPDATE','DELETE'] as $event) {
            $row = $event === 'DELETE' ? 'OLD' : 'NEW';
            $condition = $event === 'UPDATE' ? 'NEW.record_id<>OLD.record_id OR ' : '';
            if ($event !== 'DELETE' && $short === 'dose') {
                $condition .= "NEW.vaccine_name NOT REGEXP '[^[:space:]]' OR NEW.administered_at>CURRENT_DATE "
                    ."OR NEW.administered_at<'1000-01-01' OR NEW.next_due_date<=NEW.administered_at OR ";
            }
            if ($event !== 'DELETE' && $short === 'rx') {
                foreach (['medication_name','dosage','frequency','duration'] as $field) {
                    $condition .= "NEW.$field NOT REGEXP '[^[:space:]]' OR ";
                }
            }
            $name = 'pc_'.$short.'_'.strtolower($event);
            $objects[$name] = "CREATE TRIGGER $name\nBEFORE $event ON $table FOR EACH ROW\nBEGIN
    IF $condition"."NOT EXISTS (SELECT 1 FROM medical_records m JOIN appointments a ON a.appt_id=m.appt_id
        JOIN users u ON u.user_id=m.vet_id WHERE m.record_id=$row.record_id AND m.finalised_at IS NULL
        AND a.status='In progress' AND a.vet_id=m.vet_id AND u.role='vet' AND u.status='active'
        LOCK IN SHARE MODE) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Clinical documentation rejected';
    END IF;
END";
        }
    }
    demand(count($objects) === 19, 'object-count');
    return $objects;
}

// Non-updatable metadata only. The web account never receives TRIGGER,
// access to mysql.proc, CREATE ROUTINE, or a privileged inspection login.
function viewSql(string $db): string
{
    $owner = identities($db)['owner'];
    return "CREATE DEFINER='$owner'@'localhost' SQL SECURITY DEFINER VIEW pc_enforcement AS
        SELECT trigger_name AS object_name, definer AS owner_name, sql_mode AS object_mode,
            CONCAT(action_timing,' ',event_manipulation,' ON ',event_object_table) AS kind,
            action_statement AS body FROM information_schema.triggers WHERE trigger_schema='$db'
        UNION ALL
        SELECT routine_name, definer, sql_mode, CONCAT(routine_type,' ',security_type), routine_definition
            FROM information_schema.routines WHERE routine_schema='$db'";
}

function verifyObjects(PDO $pdo, string $db): void
{
    $owner = identities($db)['owner'].'@localhost';
    $expected = definitions($db);
    $rows = $pdo->query('SELECT * FROM pc_enforcement')->fetchAll(PDO::FETCH_ASSOC);
    demand(count($rows) === count($expected), 'object-count');
    foreach ($rows as $r) {
        $name = $r['object_name'];
        demand(isset($expected[$name]) && $r['owner_name'] === $owner && $r['object_mode'] === MODE, 'owner-mode');
        $sql = $expected[$name];
        $kind = str_starts_with($sql, 'CREATE PROCEDURE ') ? 'PROCEDURE DEFINER'
            : explode(' FOR EACH ROW', explode("\n", $sql)[1])[0];
        demand($r['kind'] === $kind && str_replace("\r\n", "\n", (string) $r['body'])
            === substr($sql, strpos($sql, 'BEGIN')), 'definition-'.$name);
        unset($expected[$name]);
    }
    demand(!$expected, 'missing-object');
}

function verifyRuntime(PDO $pdo, string $target): void
{
    identity($pdo, $target, identities($target)['app']);
    verifyGrants($pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN), $target, 'app');
    verifyTables($pdo);
    verifyObjects($pdo, $target);
}

function rights(string $db): array
{
    identities($db);
    $app = [
        'users'=>'SELECT (user_id,full_name,email,phone,password_hash,role,status), INSERT (full_name,email,phone,password_hash)',
        'pets'=>'SELECT, INSERT (owner_id,name,species,breed,gender,dob,weight_kg,notes),
            UPDATE (name,species,breed,gender,dob,weight_kg,notes,is_active)',
        'appointments'=>'SELECT, INSERT (customer_id,pet_id,preferred_vet_id,start_at,end_at,customer_notes),
            UPDATE (status,vet_id)',
        'appointment_services'=>'SELECT, INSERT (appt_id,service_id,service_name,unit_price,duration_minutes,
            requires_vet,resource_type,start_at,end_at,is_vaccination), UPDATE (status,completed_by,completed_at,cancellation_reason)',
        'resource_reservations'=>'SELECT, INSERT (appointment_service_id,resource_id,start_at,end_at), UPDATE (released_at)',
        'appointment_status_history'=>'INSERT (appt_id,old_status,new_status,changed_by,reason)',
        'medical_records'=>'SELECT, INSERT (appt_id,vet_id,exam_date,weight_kg,temperature_c,heart_rate,respiratory_rate,
            symptoms,diagnosis,treatment,clinical_notes), UPDATE (weight_kg,temperature_c,heart_rate,respiratory_rate,
            symptoms,diagnosis,treatment,clinical_notes,finalised_at)',
    ];
    foreach (['services','service_resources','clinic_settings','vet_schedules','invoices','invoice_items','pc_enforcement'] as $t) {
        $app[$t] = 'SELECT';
    }
    foreach (['vaccinations'=>'vaccine_name,administered_at,next_due_date,appointment_service_id',
        'prescriptions'=>'medication_name,dosage,frequency,duration,instructions'] as $t=>$cols) {
        $app[$t] = "SELECT, INSERT (record_id,$cols), UPDATE ($cols), DELETE";
    }
    return [
        'app'=>$app,
        'owner'=>[
            'appointments'=>'SELECT, TRIGGER', 'appointment_services'=>'SELECT, TRIGGER, UPDATE (is_vaccination)',
            'medical_records'=>'SELECT, TRIGGER', 'prescriptions'=>'SELECT, TRIGGER', 'vaccinations'=>'SELECT, TRIGGER',
            'services'=>'SELECT (service_id,category,requires_vet,resource_type,is_active)',
            'users'=>'SELECT (user_id,role,status)',
            'audit_logs'=>'SELECT (entity_type,entity_id,actor_id,action,details), INSERT (actor_id,action,entity_type,entity_id,details)',
            'cl09_validate'=>'EXECUTE', 'cl10_resolve'=>'EXECUTE',
        ],
        'review'=>['cl10_resolve'=>'EXECUTE'],
    ];
}

function permissionSet(string $text): array
{
    $result = [];
    foreach (preg_split('/,(?![^()]*\))/', preg_replace('/\s+/', '', $text)) as $part) {
        if (!str_contains($part, '(')) {
            $result[] = $part;
            continue;
        }
        [$right,$columns] = explode('(', rtrim($part, ')'));
        foreach (explode(',', $columns) as $column) {
            $result[] = $right.':'.$column;
        }
    }
    sort($result);
    return $result;
}

function verifyGrants(array $grants, string $target, string $role): void
{
    $actual = [];
    foreach ($grants as $grant) {
        demand(!str_contains($grant, 'WITH GRANT OPTION'), 'grant-option');
        $s = str_replace(chr(96), '', explode(' TO ', $grant, 2)[0]);
        if ($s === 'GRANT USAGE ON *.*') {
            continue;
        }
        demand(preg_match("/^GRANT (.+) ON (?:PROCEDURE )?$target\\.([a-z0-9_]+)$/D", $s, $m) === 1,
            'grant-scope');
        demand(!isset($actual[$m[2]]), 'duplicate-grant');
        $actual[$m[2]] = $m[1];
    }
    $expected = rights($target)[$role];
    demand(count($actual) === count($expected), 'grant-count');
    foreach ($expected as $table=>$permissions) {
        demand(permissionSet($actual[$table] ?? '') === permissionSet($permissions), 'privileges-'.$table);
    }
}
