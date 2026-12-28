<?php
// One newly created database per run. No adoption, DROP DATABASE or automatic
// reset. Retain the printed inventory for separately authorized disposal.
declare(strict_types=1);
use const PawCare\Deploy\LAB;
use function PawCare\Deploy\{identities,restore,operator,verifiedCopy,install,verifyTables,verifyRuntime,verifyInstallation,
    createObject,principal,connectAs,targetOnlyHere,manifest};

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors','0');
ini_set('log_errors','0');
date_default_timezone_set('Asia/Ho_Chi_Minh');
require __DIR__.'/../database/deployment/operations.php';
define('GUARD_TEST_ACTIVE',true);
require __DIR__.'/deployment_workflow.php';
require __DIR__.'/deployment_inventory.php';

function guardPass(string $label, bool $success): void
{
    global $checks;
    check($success,$label);
    ++$checks;
    echo "PASS $label\n";
}

function guardRefusal(string $label, Closure $attempt, string $reason): void
{
    try {
        $attempt();
    } catch (RuntimeException $e) {
        guardPass($label,$e->getMessage()===$reason);
        return;
    }
    throw new StopRun('Expected refusal');
}

function enforcementCases(PDO $db,PDO $app,string $set): void
{
    targetOnlyHere($db,LAB);
    $db->exec('DROP TRIGGER cl09_record');
    try {
        guardRefusal('missing trigger',fn()=>verifyRuntime($app,LAB),'object-count');
        $db->exec(str_replace(principal(identities(LAB)['owner']),principal(identities(LAB)['review']),
            createObject(LAB,'cl09_record')));
        try {
            guardRefusal('wrong trigger definer',fn()=>verifyRuntime($app,LAB),'owner-mode');
            guardRefusal('conflicting rerun',static function () use ($db,$set) {
                $none = [];
                install($db,LAB,$set,[],$none);
            },'owner-mode');
        } finally {
            $db->exec('DROP TRIGGER cl09_record');
        }
    } finally {
        $db->exec(createObject(LAB,'cl09_record'));
    }
    verifyRuntime($app,LAB);
    verifyInstallation($db,LAB,$set);
}

$failed = false;
$checks = 0;
$created = $accounts = [];
// A failed bootstrap or role guard can exit before PHP enters finally.
function removeRunAccounts(): void
{
    global $accounts,$db;
    foreach (array_reverse($accounts,true) as $role=>$account) {
        targetOnlyHere($db,LAB);
        $db->exec('DROP USER '.principal($account));
        unset($accounts[$role]);
        check(!sql($db,'SELECT 1 FROM mysql.user WHERE user=?',[$account])->fetchColumn(),'Principal cleanup');
    }
}
$finished = false;
register_shutdown_function(static function () use (&$finished) {
    removeRunAccounts();
    if (!$finished) exit(1);
});
ob_start();
try {
    check($argc===3 && $argv[1]==='--isolated' && preg_match('/^(guard|cl08)_\d{8}_\d{6}_[a-f0-9]{10}$/D',$argv[2]),
        'Use --isolated with the approved test archive');
    $set = $argv[2];
    guardRefusal('unapproved deployment target',fn()=>identities('other_clinic'),'target');
    guardRefusal('unsafe restore source',fn()=>verifiedCopy('pawcare_v2_test','../backup.sql'),'archive-selector');
    guardRefusal('protected restore forbidden',static function () use ($set) {
        $none = [];
        restore('pawcare_v2_test',$set,$none);
    },'recovery-target');
    $snapshot = verifiedCopy('pawcare_v2_test',$set);
    $bad = $snapshot;
    $bad['rows']['appointment_services'][0]['service_id'] = 0;
    try {
        manifest('pawcare_v2_test',$bad);
        throw new RuntimeException('Bad source accepted');
    } catch (StopRun $e) {
        guardPass('modified historical evidence refused',$e->getMessage()==='Unreviewed schema, counters or records');
    }
    $db = restore(LAB,$set,$created);
    guardPass('verified new isolated restore',$created===[LAB]);
    guardRefusal('refuse existing database',static function () use ($set) {
        $none = [];
        restore(LAB,$set,$none);
    },'existing-target');
    guardRefusal('missing migrated schema',fn()=>verifyTables($db),'table-services');
    // Simulate interruption after the first implicit DDL commit in the
    // just-created disposable database. Only reverse that one test change.
    targetOnlyHere($db,LAB);
    $db->exec(str_replace(TARGET.'.', LAB.'.', statements('V1.sql')['services'][1]));
    try {
        guardRefusal('partial deployment',fn()=>verifyTables($db),'table-appointment_services');
        guardRefusal('incomplete migration cannot restart',static function () use ($db,$set) {
            $none = [];
            install($db,LAB,$set,[],$none);
        },'schema-or-counter');
    } finally {
        $db->exec('ALTER TABLE services DROP CONSTRAINT cl08_category');
    }
    $secrets = ['app'=>bin2hex(random_bytes(32)), 'review'=>bin2hex(random_bytes(32))];
    install($db,LAB,$set,$secrets,$accounts);
    $baseline = dataRows($db);
    install($db,LAB,$set,$secrets,$accounts);
    guardPass('migration rerun is read-only',dataRows($db)===$baseline);
    $app = connectAs(LAB,identities(LAB)['app'],$secrets['app']);
    enforcementCases($db,$app,$set);
    $login = principal('pc_guard_fixture');
    check(!$db->query("SELECT 1 FROM mysql.user WHERE User='pc_guard_fixture'")->fetchColumn(),'Fixture login exists');
    $secret = bin2hex(random_bytes(32));
    $db->exec("CREATE USER $login IDENTIFIED BY ".$db->quote($secret));
    $accounts['fixture'] = 'pc_guard_fixture';
    foreach (['services','vet_schedules'] as $table) {
        $db->exec('GRANT INSERT ON '.LAB.".$table TO $login");
    }
    $fixture = connectAs(LAB,'pc_guard_fixture',$secret);
    putenv('PAWCARE_DB_MODE=migrated');
    putenv('PAWCARE_DB_TARGET='.LAB);
    putenv('PAWCARE_DB_SECRET='.$secrets['app']);
    putenv('PAWCARE_CL10_REVIEW_SECRET='.$secrets['review']);
    require __DIR__.'/../includes/clinical_records.php';
    require __DIR__.'/../includes/classification_review.php';
    guardPass('verified restricted application bootstrap',PAWCARE_VERIFIED_TARGET===LAB);
    permissionCases($pdo);
    matchRows($baseline,dataRows($db));
    $run = committedVisit($fixture,'pc-run-'.bin2hex(random_bytes(10)));
    verifyLabRows($db,$baseline,$run);
    guardPass('18-table baseline and all committed fixture chains verified',true);
    echo "Inventory ".json_encode($run,JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) {
    $failed = true;
    echo 'STOP '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine()
        .' driver '.(int)($e->errorInfo[1]??0).PHP_EOL;
} finally {
    foreach (['PAWCARE_DB_MODE','PAWCARE_DB_TARGET','PAWCARE_DB_SECRET','PAWCARE_CL10_REVIEW_SECRET'] as $key) {
        putenv($key);
    }
    unset($pdo,$fixture,$app,$secrets,$secret);
    $removed = count($accounts);
    removeRunAccounts();
    $finished = true;
    echo "$removed temporary accounts removed. $checks checks passed.\n";
    ob_end_flush();
}
exit((int)$failed);
