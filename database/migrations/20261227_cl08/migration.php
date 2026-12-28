<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/manifest.php';

// PDO sends one statement at a time, including compound trigger/procedure bodies.
function statements(string $file): array
{
    $text = str_replace("\r\n", "\n", file_get_contents(__DIR__ . '/' . $file));
    $parts = preg_split('/^-- @(table|trigger|procedure|query) ([a-z0-9_]+)\n/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
    array_shift($parts);
    $out = [];
    foreach (array_chunk($parts, 3) as [$kind,$name,$body]) {
        $body = trim($body);
        $prefix = match ($kind) {
            'table'=>'ALTER TABLE ', 'trigger'=>'CREATE TRIGGER ', 'procedure'=>'CREATE PROCEDURE ',
            'query'=>'SELECT ',
        };
        check(!isset($out[$name]) && ($kind === 'query') === ($file === 'verify.sql')
            && str_starts_with($body, $prefix . ($kind === 'query' ? '' : TARGET . '.' . $name))
            && !preg_match('/\bpawcare_v2(?:_test)?\b/i', $body), 'Unexpected statement');
        $out[$name] = [$kind, $body];
    }
    return $out;
}

function objects(PDO $db): array
{
    targetOnly($db);
    $out = structure(schemaMap($db));
    foreach (['TRIGGER'=>['triggers','trigger'], 'PROCEDURE'=>['routines','routine']] as $kind=>[$table,$column]) {
        $names = $db->query("SELECT {$column}_name FROM information_schema.$table
            WHERE {$column}_schema=DATABASE() ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($names as $name) {
            check(preg_match('/^cl[0-9]+_[a-z0-9_]+$/D', $name) === 1, 'Unexpected routine or trigger');
            $def = $db->query("SHOW CREATE $kind $name")->fetch();
            unset($def['Created']);
            $out[$name] = $def;
        }
    }
    ksort($out);
    return array_map(fn($d) => hash('sha256', serialize($d)), $out);
}

function compareData(PDO $db, array $base): void
{
    targetOnly($db);
    [$flags,$log] = decisions($base);
    $live = dataRows($db);
    foreach ($live['appointment_services'] as $i=>$s) {
        check(array_key_exists('is_vaccination',$s) && $s['is_vaccination'] === $flags[$s['id']],
            'Snapshot mismatch');
        unset($live['appointment_services'][$i]['is_vaccination']);
    }
    foreach ($live['vaccinations'] as $i=>$v) {
        check($v['appointment_service_id'] === LINKS[$v['vaccination_id']][2], 'Vaccination mismatch');
        unset($live['vaccinations'][$i]['appointment_service_id']);
    }
    check(count($live['audit_logs']) === count($log), 'Audit count mismatch');
    foreach ($live['audit_logs'] as $i=>$entry) {
        check($entry['actor_id'] === null && $entry['created_at'] !== null &&
            [$entry['action'],$entry['entity_type'],$entry['entity_id'],$entry['details']] === $log[$i],
            'Manifest audit mismatch');
    }
    $live['audit_logs'] = [];
    matchRows($base, $live);
}

function backfill(PDO $db, array $base): void
{
    targetOnly($db);
    [$flags,$log] = decisions($base);
    $db->beginTransaction();
    try {
        // One isolated writer during installation, before enforcement objects exist.
        foreach (['appointment_services','medical_records','vaccinations'] as $table) {
            $db->query("SELECT * FROM $table ORDER BY 1 FOR UPDATE")->fetchAll();
        }
        $actual = dataRows($db);
        foreach (['appointment_services'=>'is_vaccination','vaccinations'=>'appointment_service_id'] as $t=>$col) {
            foreach ($actual[$t] as $i=>$row) {
                check($row[$col] === null, 'Unexpected partial backfill');
                unset($actual[$t][$i][$col]);
            }
        }
        matchRows($base, $actual);
        foreach ($flags as $id=>$flag) {
            if ($flag === null) continue;
            check(sql($db, 'UPDATE appointment_services SET is_vaccination=? WHERE id=? AND is_vaccination IS NULL',
                [$flag,$id])->rowCount() === 1, 'Stale backfill');
        }
        foreach (LINKS as $id=>[$record,$appt,$service]) {
            check(sql($db, 'UPDATE vaccinations SET appointment_service_id=?
                WHERE vaccination_id=? AND record_id=? AND appointment_service_id IS NULL',
                [$service,$id,$record])->rowCount() === 1, 'Stale historical link');
        }
        foreach ($log as $entry) {
            sql($db, 'INSERT INTO audit_logs (action,entity_type,entity_id,details) VALUES (?,?,?,?)', $entry);
        }
        compareData($db, $base);
        $db->commit();
    } finally {
        if ($db->inTransaction()) $db->rollBack();
    }
    echo "Backfill committed after verification, 63 classifications, 44 unknown, 2 links, 65 system audits\n";
}

function migrationState(PDO $db, array $plan): array
{
    return ['database'=>TARGET, 'source'=>hash('sha256',serialize($plan)), 'objects'=>objects($db)];
}

function migrate(PDO $db, string $folder, ?array $plan = null): void
{
    targetOnly($db);
    $plan ??= statements('V1.sql');
    $base = loadArchive($folder, 'pawcare_v2_test');
    $file = "$folder/installed.json";
    if (is_file($file)) {
        $receipt = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        check($receipt === migrationState($db, $plan), 'V1 definition conflict');
        compareData($db, $base['rows']);
        echo "V1 already verified, no DDL or data changes\n";
        return;
    }
    check(!$db->inTransaction() && schemaMap($db) === $base['ddl'] && count(objects($db)) === 18,
        'Conflicting or partially migrated rehearsal');
    check(array_column(array_values($plan),0) === ['table','table','table','trigger','trigger',
        'procedure','procedure','trigger','trigger','trigger','trigger'], 'Unexpected migration order');
    decisions($base['rows']);
    matchRows($base['rows'], dataRows($db));
    $filled = false;
    foreach ($plan as $name=>[$kind,$statement]) {
        if ($kind !== 'table' && !$filled) {
            backfill($db, $base['rows']);
            $filled = true;
        }
        targetOnly($db);
        check(!$db->inTransaction(), 'DDL must be outside data transaction');
        $db->exec($statement);
        echo "Installed $kind $name\n";
        writeNew("$folder/step-$name.json", json_encode(objects($db), JSON_THROW_ON_ERROR));
    }
    compareData($db, $base['rows']);
    writeNew($file, json_encode(migrationState($db, $plan), JSON_THROW_ON_ERROR));
}

function verifyMigration(PDO $db, string $folder): void
{
    targetOnly($db);
    $receipt = json_decode(file_get_contents("$folder/installed.json"), true, 512, JSON_THROW_ON_ERROR);
    check($receipt === migrationState($db, statements('V1.sql')), 'Installed definitions differ');
    $original = loadArchive($folder, 'pawcare_v2_test')['rows'];
    compareData($db, $original);
    $expected = [
        'snapshots'=>[[107,2,61,44]],
        'unresolved'=>array_map(fn($id)=>[$id], UNRESOLVED),
        'violations'=>[], 'links'=>[[1,1,2],[2,2,4]], 'finalized'=>[[1],[2],[3],[4],[5],[6]],
        'audit'=>[['CL08_BACKFILL',63],['CL09_LINK',2]],
    ];
    $queries = statements('verify.sql');
    check(array_keys($queries) === array_keys($expected), 'Missing verification query');
    foreach ($queries as $label=>[, $query]) {
        $rows = $db->query($query)->fetchAll(PDO::FETCH_NUM);
        check($rows == $expected[$label], "Verification failed for $label");
    }
    echo "Verified all original fields, approved additions, finalized records, definitions and link integrity\n";
}
