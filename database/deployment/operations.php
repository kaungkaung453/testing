<?php
declare(strict_types=1);
namespace PawCare\Deploy;
use PDO;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../migrations/20261227_cl08/archive.php';
require_once __DIR__.'/../migrations/20261227_cl08/migration.php';
require_once __DIR__.'/../../includes/enforcement.php';
require_once __DIR__.'/manifests.php';
require_once __DIR__.'/privileges.php';

const RESTORES = [
    LAB=>'pawcare_v2_test', RESTORE_LAB=>'pawcare_v2',
    'pawcare_v2_test_restore'=>'pawcare_v2_test', 'pawcare_v2_restore'=>'pawcare_v2',
];

function sourceOf(string $db): string
{
    identities($db);
    return RESTORES[$db] ?? $db;
}

function targetOnlyHere(PDO $db, string $name): void
{
    demand(isset(APPROVED[$name]) || isset(RESTORES[$name]), 'target');
    demand($db->query("SELECT DATABASE(), @@foreign_key_checks, @@check_constraint_checks,
        VERSION() LIKE '10.4.%MariaDB%'")->fetch(PDO::FETCH_NUM) === [$name,1,1,1], 'connection');
}

function controlConnection(): PDO
{
    if (defined('PAWCARE_DEPLOY_CLI')) {
        $user = (string)getenv('PAWCARE_OPERATOR_USER',true);
        $password = (string)getenv('PAWCARE_OPERATOR_SECRET',true);
        demand($user !== '' && $password !== '', 'operator-configuration');
        return connectLocal('', ['username'=>$user,'password'=>$password]);
    }
    // Local isolated runner uses the existing setup login for DDL only.
    return connectLocal();
}

function operator(string $name): PDO
{
    demand(isset(APPROVED[$name]) || isset(RESTORES[$name]), 'target');
    $pdo = controlConnection();
    $pdo->exec("USE $name");
    targetOnlyHere($pdo, $name);
    $pdo->exec("SET SESSION sql_mode='".MODE."'");
    return $pdo;
}

function verifiedCopy(string $source, string $set): array
{
    demand(isset(APPROVED[$source]) && (bool)preg_match('/^(cl08|guard)_\d{8}_\d{6}_[a-f0-9]{10}$/D', $set),
        'archive-selector');
    $folder = STORAGE.'/'.$set;
    demand(!is_link(STORAGE) && !is_link($folder) && is_dir($folder)
        && dirname(realpath($folder)) === realpath(STORAGE), 'archive-location');
    $copy = loadArchive($folder, $source);
    manifest($source, $copy);
    return $copy;
}

function readSource(string $source): array
{
    demand(isset(APPROVED[$source]), 'source');
    $db = operator($source);
    $db->exec('START TRANSACTION READ ONLY');
    try {
        noExtras($db);
        $copy = ['database'=>$source, 'ddl'=>schemaMap($db), 'rows'=>dataRows($db)];
        manifest($source,$copy);
        return $copy;
    } finally {
        $db->rollBack();
    }
}

function backup(string $source): string
{
    $copy = readSource($source);
    $set = 'guard_'.date('Ymd_His').'_'.bin2hex(random_bytes(5));
    $folder = STORAGE.'/'.$set;
    demand(!is_link(STORAGE) && (is_dir(STORAGE) || mkdir(STORAGE,0700)) && mkdir($folder,0700), 'archive-create');
    writeNew($folder.'/.htaccess', "Require all denied\n");
    $file = "$folder/$source.php";
    $bytes = HEADER.gzencode(json_encode($copy, JSON_THROW_ON_ERROR),9);
    writeNew($file, $bytes);
    writeNew($file.'.sha256', hash('sha256',$bytes)."\n");
    demand(verifiedCopy($source, $set) === $copy, 'archive-readback');
    return $set;
}

function noExtras(PDO $db): void
{
    foreach (['routines'=>'routine_schema','triggers'=>'trigger_schema','events'=>'event_schema'] as $table=>$field) {
        demand(!$db->query("SELECT 1 FROM information_schema.$table WHERE $field=DATABASE() LIMIT 1")->fetchColumn(),
            'unexpected-objects');
    }
}

function pristine(PDO $db, string $name, array $copy): void
{
    targetOnlyHere($db, $name);
    noExtras($db);
    demand(schemaMap($db) === $copy['ddl'], 'schema-or-counter');
    matchRows($copy['rows'],dataRows($db));
}

// Only a new, named recovery database. The caller cannot supply SQL or a path.
// Record creation immediately, but never adopt or remove a partial restore.
function restore(string $name, string $set, array &$created): PDO
{
    demand(isset(RESTORES[$name]), 'recovery-target');
    $copy = verifiedCopy(RESTORES[$name],$set);
    $server = controlConnection();
    demand(!sql($server, 'SELECT 1 FROM information_schema.schemata WHERE LOWER(schema_name)=?',[$name])
        ->fetchColumn(), 'existing-target');
    $server->exec("CREATE DATABASE $name CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $created[] = $name;
    $db = operator($name);
    foreach (TABLES as $table) {
        targetOnlyHere($db,$name);
        $db->exec($copy['ddl'][$table]);
    }
    $db->beginTransaction();
    try {
        foreach (TABLES as $table) {
            targetOnlyHere($db,$name);
            $cols = [];
            foreach ($db->query("SHOW COLUMNS FROM $table") as $field) {
                if (!str_contains($field['Extra'], 'GENERATED')) {
                    $cols[] = $field['Field'];
                }
            }
            $stmt = $db->prepare("INSERT INTO $table (".implode(',',$cols).') VALUES ('
                .implode(',',array_fill(0,count($cols),'?')).')');
            foreach ($copy['rows'][$table] as $row) {
                $stmt->execute(array_map(fn($col) => $row[$col], $cols));
            }
        }
        pristine($db,$name,$copy);
        $db->commit();
    } finally {
        if ($db->inTransaction()) $db->rollBack();
    }
    pristine($db,$name,$copy);
    return $db;
}

function verifyRows(PDO $db, array $copy, array $plan): void
{
    $data = dataRows($db);
    foreach ($data['appointment_services'] as $i=>$s) {
        demand(array_key_exists('is_vaccination',$s) && array_key_exists($s['id'],$plan['flags'])
            && $s['is_vaccination'] === $plan['flags'][$s['id']], 'snapshot');
        unset($data['appointment_services'][$i]['is_vaccination']);
    }
    foreach ($data['vaccinations'] as $i=>$v) {
        demand($v['appointment_service_id'] === $plan['links'][$v['vaccination_id']][2], 'link');
        unset($data['vaccinations'][$i]['appointment_service_id']);
    }
    demand(count($data['audit_logs']) === count($plan['audit']), 'audit-count');
    foreach ($data['audit_logs'] as $i=>$entry) {
        demand($entry['actor_id'] === null && $entry['created_at'] !== null &&
            [$entry['action'],$entry['entity_type'],$entry['entity_id'],$entry['details']] === $plan['audit'][$i],
            'audit');
    }
    $data['audit_logs'] = [];
    matchRows($copy['rows'],$data);
}

function fill(PDO $db, string $name, array $copy, array $plan): void
{
    targetOnlyHere($db,$name);
    $db->beginTransaction();
    try {
        foreach (['appointment_services','medical_records','vaccinations','audit_logs'] as $t) {
            $db->query("SELECT * FROM $t ORDER BY 1 FOR UPDATE")->fetchAll();
        }
        $data = dataRows($db);
        foreach (['appointment_services'=>'is_vaccination','vaccinations'=>'appointment_service_id'] as $t=>$col) {
            foreach ($data[$t] as $i=>$row) {
                demand(array_key_exists($col,$row) && $row[$col] === null,'partial-fill');
                unset($data[$t][$i][$col]);
            }
        }
        matchRows($copy['rows'],$data);
        foreach ($plan['flags'] as $id=>$flag) {
            if ($flag !== null) {
                demand(sql($db,'UPDATE appointment_services SET is_vaccination=? WHERE id=? AND is_vaccination IS NULL',
                    [$flag,$id])->rowCount() === 1, 'classification');
            }
        }
        foreach ($plan['links'] as $id=>[$record,$visit,$service]) {
            demand(sql($db,'UPDATE vaccinations SET appointment_service_id=? WHERE vaccination_id=?
                AND record_id=? AND appointment_service_id IS NULL',[$service,$id,$record])->rowCount() === 1,'link');
        }
        foreach ($plan['audit'] as $audit) {
            sql($db,'INSERT INTO audit_logs(action,entity_type,entity_id,details) VALUES (?,?,?,?)',$audit);
        }
        verifyRows($db,$copy,$plan);
        $db->commit();
    } finally {
        if ($db->inTransaction()) $db->rollBack();
    }
}

function createObject(string $target, string $key): string
{
    $owner = principal(identities($target)['owner']);
    $statement = definitions($target)[$key];
    return "CREATE DEFINER=$owner ".substr($statement,7);
}

function installEnforcement(PDO $db, string $target, array $secrets, array &$created): void
{
    foreach (definitions($target) as $key=>$_) {
        targetOnlyHere($db,$target);
        $db->exec(createObject($target,$key));
        echo "Installed $key\n";
    }
    targetOnlyHere($db,$target);
    $db->exec(viewSql($target));
    provision($db,$target,$secrets,$created);
}

function verifyEnforcement(PDO $db, string $target): void
{
    targetOnlyHere($db,$target);
    verifyTables($db);
    verifyObjects($db,$target);
    verifyPrincipals($db,$target);
    demand($db->query('SELECT specific_name,parameter_mode,parameter_name,dtd_identifier
        FROM information_schema.parameters WHERE specific_schema=DATABASE()
        ORDER BY specific_name,ordinal_position')->fetchAll(PDO::FETCH_NUM) === [
            ['cl09_validate','IN','p_record','int(10) unsigned'], ['cl09_validate','IN','p_item','int(10) unsigned'],
            ['cl10_resolve','IN','p_id','int(10) unsigned'], ['cl10_resolve','IN','p_value','tinyint(3) unsigned'],
            ['cl10_resolve','IN','p_evidence','text'], ['cl10_resolve','IN','p_reason','text'],
        ], 'procedure-signature');
    demand(!$db->query('SELECT 1 FROM information_schema.events WHERE event_schema=DATABASE() LIMIT 1')->fetchColumn(),
        'unexpected-events');
    demand($db->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn() === 19
        && $db->query("SELECT definer FROM information_schema.views WHERE table_schema=DATABASE()
            AND table_name='pc_enforcement' AND security_type='DEFINER' AND is_updatable='NO'")->fetchColumn() === identities($target)['owner'].'@localhost',
        'metadata-view');
}

function verifyInstallation(PDO $db, string $target, string $set): void
{
    targetOnlyHere($db,$target);
    $copy = verifiedCopy(sourceOf($target),$set);
    $plan = manifest(sourceOf($target),$copy);
    verifyEnforcement($db,$target);
    foreach (array_diff(TABLES, array_keys(TABLE_DIGESTS)) as $table) {
        $ddl = $db->query("SHOW CREATE TABLE $table")->fetch(PDO::FETCH_NUM)[1];
        demand(structure([$ddl]) === structure([$copy['ddl'][$table]]), 'unrelated-ddl');
    }
    verifyRows($db,$copy,$plan);
}

// Never resume ambiguous DDL. On interruption inspect the last completed
// phase and recover from the verified backup in a new isolated database.
function install(PDO $db, string $target, string $set, array $secrets, array &$created): void
{
    $source = sourceOf($target);
    if (isset(APPROVED[$target])) {
        demand(defined('PAWCARE_DEPLOY_CLI') && getenv('PAWCARE_MAINTENANCE_TARGET',true) === $target
            && getenv('PAWCARE_APPROVED_SNAPSHOT',true) === APPROVED[$target]['sha256']
            && str_starts_with($set,'guard_'), 'deployment-approval');
    }
    targetOnlyHere($db,$target);
    demand(!$db->inTransaction(),'transaction');
    $copy = verifiedCopy($source,$set);
    $plan = manifest($source,$copy);
    $lock = 'pawcare:deploy:'.$target;
    demand(sql($db,'SELECT GET_LOCK(?,0)',[$lock])->fetchColumn() === 1, 'busy');
    try {
        if ($db->query("SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE()
            AND table_name='appointment_services' AND column_name='is_vaccination'")->fetchColumn()) {
            verifyInstallation($db,$target,$set);
            echo "Verified existing installation. No changes.\n";
            return;
        }
        pristine($db,$target,$copy);
        definitions($target);
        checkProvisioning($db,$target,$secrets);
        foreach (statements('V1.sql') as $key=>[$type,$statement]) {
            if ($type !== 'table') continue;
            targetOnlyHere($db,$target);
            $db->exec(str_replace(TARGET.'.',$target.'.',$statement));
            echo "ALTER $key complete\n";
        }
        verifyTables($db);
        fill($db,$target,$copy,$plan);
        echo 'Verified classifications and links, committed '.count($plan['audit'])." audits\n";
        installEnforcement($db,$target,$secrets,$created);
        verifyInstallation($db,$target,$set);
        verifyRuntime(connectAs($target,identities($target)['app'],$secrets['app']),$target);
    } finally {
        sql($db,'SELECT RELEASE_LOCK(?)',[$lock]);
    }
}
