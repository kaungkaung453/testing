<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

const TARGET = 'pawcare_v2_cl08_rehearsal';
const SOURCES = ['pawcare_v2', 'pawcare_v2_test'];
const ROOT = __DIR__ . '/../../..';
const STORAGE = ROOT . '/database/backups';
const HEADER = "<?php http_response_code(404); exit; __halt_compiler();\n";
const SCHEMA_HASH = 'a8a91d8f57cf06afbed70e567e3f65002da7b2dd855b1dc8b138c709484593d4';
// Parent before child. Only these tables, in this order, can be restored.
const TABLES = [
    'users','pets','service_resources','services','clinic_settings','vet_schedules',
    'appointments','appointment_services','resource_reservations','appointment_status_history',
    'medical_records','prescriptions','vaccinations','medical_record_amendments',
    'invoices','invoice_items','payments','audit_logs',
];

final class StopRun extends RuntimeException {}

function check(bool $ok, string $message): void
{
    if (!$ok) throw new StopRun($message);
}

function connectLocal(string $name = '', ?array $account = null): PDO
{
    check(in_array($name, ['', TARGET, ...SOURCES], true), 'Unexpected database');
    $c = $account ?? require ROOT . '/config/db.local.php';
    $dsn = 'mysql:host=127.0.0.1;port=3306;charset=utf8mb4' . ($name ? ';dbname=' . $name : '');
    $db = new PDO($dsn, $c['username'], $c['password'], [
        PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
        PDO::MYSQL_ATTR_LOCAL_INFILE => false,
    ]);
    check($db->query('SELECT DATABASE()')->fetchColumn() === ($name ?: null), 'Wrong active database');
    if (in_array($name, SOURCES, true)) {
        $db->exec('START TRANSACTION READ ONLY');
    } elseif ($name === TARGET) {
        $db->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,NO_ENGINE_SUBSTITUTION'");
        targetOnly($db);
    }
    return $db;
}

function targetOnly(PDO $db): void
{
    check($db->query('SELECT DATABASE()')->fetchColumn() === TARGET
        && $db->query('SELECT @@foreign_key_checks AND @@check_constraint_checks')->fetchColumn() === 1,
        'Expected rehearsal with constraints enabled');
}

function sql(PDO $db, string $query, array $params = []): PDOStatement
{
    $stmt = $db->prepare($query);
    $stmt->execute($params);
    return $stmt;
}

function preflight(PDO $server): void
{
    check($server->query('SELECT DATABASE()')->fetchColumn() === null, 'No default database allowed');
    check(!sql($server, 'SELECT 1 FROM information_schema.schemata WHERE LOWER(schema_name)=?', [TARGET])
        ->fetchColumn(), 'Rehearsal already exists. Refusing creation or adoption.');
    check($server->query("SELECT VERSION() LIKE '10.4.%MariaDB%' AND @@log_bin=0 AND @@general_log=0
        AND @@foreign_key_checks AND @@check_constraint_checks")->fetchColumn() === 1, 'Unexpected server settings');
    $privs = $server->query("SELECT privilege_type FROM information_schema.user_privileges
        WHERE REPLACE(grantee,CHAR(39),'')=CURRENT_USER() AND is_grantable='YES'")->fetchAll(PDO::FETCH_COLUMN);
    check(!array_diff(['CREATE','CREATE USER','ALTER','TRIGGER','CREATE ROUTINE','EXECUTE',
        'SELECT','INSERT','UPDATE','DELETE'], $privs), 'Cannot provision restricted rehearsal access');
    check(!$server->query("SELECT 1 FROM mysql.user WHERE user='' OR user LIKE 'pc_cl08%' LIMIT 1")
        ->fetchColumn(), 'Anonymous account or reserved login already present');
}

function schemaMap(PDO $db): array
{
    $names = $db->query('SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE()
        ORDER BY table_name')->fetchAll(PDO::FETCH_COLUMN);
    check(count($names) === 18 && !array_diff(TABLES, $names), 'Expected exactly 18 reviewed tables');
    $ddl = [];
    foreach ($names as $table) {
        $ddl[$table] = $db->query("SHOW CREATE TABLE $table")->fetch(PDO::FETCH_NUM)[1];
    }
    return $ddl;
}

function structure(array $ddl): array
{
    // Only next-id counters may vary. All identifiers and foreign keys are pinned.
    return preg_replace('/ AUTO_INCREMENT=[0-9]+/', '', $ddl);
}

function checkSchema(array $ddl): void
{
    check(hash('sha256', json_encode(structure($ddl), JSON_THROW_ON_ERROR)) === SCHEMA_HASH,
        'Unreviewed source DDL. No restore allowed.');
}

function dataRows(PDO $db): array
{
    $data = [];
    foreach (TABLES as $table) {
        $data[$table] = $db->query("SELECT * FROM $table ORDER BY 1")->fetchAll();
    }
    return $data;
}

function sourceSnapshot(string $name): array
{
    check(in_array($name, SOURCES, true), 'Refusing unknown source');
    $db = connectLocal($name);
    try {
        foreach (['routines'=>'routine_schema','triggers'=>'trigger_schema','events'=>'event_schema'] as $kind=>$col) {
            check(!$db->query("SELECT 1 FROM information_schema.$kind WHERE $col=DATABASE() LIMIT 1")->fetchColumn(),
                "Unexpected source $kind");
        }
        $ddl = schemaMap($db);
        checkSchema($ddl);
        return ['database'=>$name, 'ddl'=>$ddl, 'rows'=>dataRows($db)];
    } finally {
        $db->rollBack();
    }
}

function matchRows(array $baseline, array $actual): void
{
    foreach (TABLES as $table) {
        check(count($baseline[$table]) === count($actual[$table]), "Count mismatch in $table");
        foreach ($baseline[$table] as $i=>$row) {
            check(hash('sha256', serialize($row)) === hash('sha256', serialize($actual[$table][$i])),
                "Record fingerprint mismatch in $table at offset $i");
        }
    }
}

function writeNew(string $file, string $bytes): void
{
    $handle = fopen($file, 'xb');
    check($handle !== false, 'Cannot create exclusive output');
    try {
        check(fwrite($handle, $bytes) === strlen($bytes) && fflush($handle), 'Incomplete archive write');
    } finally {
        fclose($handle);
    }
    check(hash_file('sha256', $file) === hash('sha256', $bytes), 'Archive readback mismatch');
}

function loadArchive(string $folder, string $name): array
{
    check(in_array($name, SOURCES, true), 'Invalid archive source');
    $file = "$folder/$name.php";
    $bytes = file_get_contents($file);
    check(str_starts_with($bytes, HEADER) && hash_equals(trim(file_get_contents("$file.sha256")),
        hash('sha256', $bytes)), 'Archive checksum failed');
    $copy = json_decode(gzdecode(substr($bytes, strlen(HEADER))), true, 512, JSON_THROW_ON_ERROR);
    check($copy['database'] === $name && array_keys($copy['rows']) === TABLES, 'Invalid backup identity');
    checkSchema($copy['ddl']);
    return $copy;
}

function archiveSources(string $folder): void
{
    preflight(connectLocal());
    check(!is_link(STORAGE) && (is_dir(STORAGE) || mkdir(STORAGE, 0700)), 'Invalid archive storage');
    check(mkdir($folder, 0700), 'Archive directory already exists');
    writeNew("$folder/.htaccess", "Require all denied\n");
    foreach (SOURCES as $name) {
        $snapshot = sourceSnapshot($name);
        $bytes = HEADER . gzencode(json_encode($snapshot, JSON_THROW_ON_ERROR), 9);
        writeNew("$folder/$name.php", $bytes);
        writeNew("$folder/$name.php.sha256", hash('sha256', $bytes) . "\n");
        $copy = loadArchive($folder, $name);
        check($copy === $snapshot, 'Backup differs from source');
        echo "$name verified 18 tables, " . array_sum(array_map('count', $copy['rows'])) . " rows\n";
    }
}

function protectedCheck(string $folder): void
{
    foreach (SOURCES as $name) {
        $copy = loadArchive($folder, $name);
        $live = sourceSnapshot($name);
        check($live['ddl'] === $copy['ddl'], "Source schema or counter changed in $name");
        matchRows($copy['rows'], $live['rows']);
        echo "$name all original schemas, counters and rows match\n";
    }
}

function createRehearsal(string $folder): PDO
{
    $server = connectLocal();
    preflight($server);
    protectedCheck($folder);
    $copy = loadArchive($folder, 'pawcare_v2_test');
    // No USE, redirects, dump parser, foreign-key disabling or IF NOT EXISTS.
    $server->exec('CREATE DATABASE pawcare_v2_cl08_rehearsal CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $db = connectLocal(TARGET);
    foreach (TABLES as $table) {
        targetOnly($db);
        $db->exec($copy['ddl'][$table]);
    }
    $db->beginTransaction();
    try {
        foreach (TABLES as $table) {
            targetOnly($db);
            // Column names come from the newly created, pinned schema. Bind all row values.
            $columns = [];
            foreach ($db->query("SHOW COLUMNS FROM $table") as $field) {
                if (!str_contains($field['Extra'], 'GENERATED')) $columns[] = $field['Field'];
            }
            $names = implode(',', $columns);
            $marks = implode(',', array_fill(0, count($columns), '?'));
            $stmt = $db->prepare("INSERT INTO $table ($names) VALUES ($marks)");
            foreach ($copy['rows'][$table] as $row) {
                $stmt->execute(array_map(fn($column) => $row[$column], $columns));
            }
        }
        matchRows($copy['rows'], dataRows($db));
        $db->commit();
    } finally {
        if ($db->inTransaction()) $db->rollBack();
    }
    targetOnly($db);
    check($copy['ddl'] === schemaMap($db), 'Restored table or next-id mismatch');
    matchRows($copy['rows'], dataRows($db));
    echo TARGET . " restore verified " . json_encode(array_map('count', $copy['rows'])) . "\n";
    return $db;
}
