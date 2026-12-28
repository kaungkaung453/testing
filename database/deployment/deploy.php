<?php
declare(strict_types=1);
namespace PawCare\Deploy;
use Throwable;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors','0');
ini_set('log_errors','0');
define('PAWCARE_DEPLOY_CLI', true);
require __DIR__.'/operations.php';

$created = [];
try {
    $action = $argv[1] ?? '';
    $target = $argv[2] ?? '';
    $set = $argv[3] ?? '';
    if ($action === 'fresh' || $action === 'verify-fresh') {
        demand($argc === 3, 'arguments');
        require __DIR__.'/fresh.php';
        fresh($target,$action === 'verify-fresh',$created);
        exit;
    }
    demand(in_array($action,['plan','backup','restore','migrate','verify'],true), 'action');
    demand($argc === (in_array($action,['backup','plan'],true) ? 3 : 4), 'arguments');
    if ($action === 'restore') {
        demand(in_array($target,['pawcare_v2_test_restore','pawcare_v2_restore'],true), 'restore-target');
        demand(getenv('PAWCARE_RESTORE_TARGET',true) === $target, 'restore-authorization');
        restore($target,$set,$created);
        echo "New isolated restore verified for $target\n";
        exit;
    }
    demand(isset(APPROVED[$target]), 'deployment-target');
    if ($action === 'plan') {
        $plan = manifest($target,readSource($target));
        echo json_encode($plan,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
    } elseif ($action === 'backup') {
        echo 'Verified backup '.backup($target).PHP_EOL;
    } elseif ($action === 'verify') {
        $db = operator($target);
        $db->exec('START TRANSACTION READ ONLY');
        verifyInstallation($db,$target,$set);
        $db->rollBack();
        echo "Verified $target against the migration baseline\n";
    } else {
        // The rehearsal runner never accepts either deployment target.
        demand(getenv('PAWCARE_MAINTENANCE_TARGET',true) === $target
            && getenv('PAWCARE_APPROVED_SNAPSHOT',true) === APPROVED[$target]['sha256']
            && str_starts_with($set,'guard_'), 'maintenance-authorization');
        if ($target === 'pawcare_v2') {
            demand(getenv('PAWCARE_WORKING_APPROVAL',true) === $set, 'working-approval');
            $test = operator('pawcare_v2_test');
            verifyInstallation($test,'pawcare_v2_test',(string)getenv('PAWCARE_TEST_RECEIPT',true));
        }
        $db = operator($target);
        install($db,$target,$set,[
            'app'=>(string)getenv('PAWCARE_DB_SECRET',true),
            'review'=>(string)getenv('PAWCARE_CL10_REVIEW_SECRET',true),
        ],$created);
        echo "Verified $target. Keep writers offline until independent verification.\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'STOP '.basename($e->getFile()).':'.$e->getLine().' driver '.(int)($e->errorInfo[1]??0)
        .' created '.implode(',',$created).". Inspect state before recovery.\n");
    exit(1);
}
