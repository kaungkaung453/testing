<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors','0');
ini_set('log_errors','0');
require __DIR__.'/../database/migrations/20261227_cl08/archive.php';
require __DIR__.'/../database/migrations/20261227_cl08/migration.php';
require __DIR__.'/../database/migrations/20261227_cl08/checks.php';

$created = false;
$failed = false;
try {
    check($argc===3 && $argv[1]==='--rehearsal' && preg_match('/^cl08_\d{8}_\d{6}_[a-f0-9]{10}$/D',$argv[2]),
        'Expected --rehearsal and original backup set');
    $folder = STORAGE.'/'.$argv[2];
    protectedCheck($folder);
    $admin = connectLocal(TARGET);
    verifyMigration($admin,$folder);
    check($admin->query("SELECT @@general_log=0 AND @@log_bin=0 AND @@slow_query_log=0")->fetchColumn()
        && !$admin->query("SELECT 1 FROM mysql.user WHERE user IN ('','pc_fixture_run')")->fetchColumn(),
        'Unsafe temporary principal');
    $account = "'pc_fixture_run'@'localhost'";
    $secret = bin2hex(random_bytes(32));
    $admin->exec("CREATE USER $account IDENTIFIED BY ".$admin->quote($secret));
    $created = true;
    // InnoDB wait observation only. This is a fixture runner, never a web login.
    $admin->exec("GRANT PROCESS ON *.* TO $account");
    foreach (TABLES as $table) {
        $priv = in_array($table,['appointments','appointment_services','resource_reservations',
            'appointment_status_history','pets','services','medical_records','vaccinations','vet_schedules'],true)
            ? 'SELECT,INSERT,UPDATE,DELETE' : 'SELECT';
        $admin->exec("GRANT $priv ON ".TARGET.".$table TO $account");
    }
    $pdo = connectLocal(TARGET,['username'=>'pc_fixture_run','password'=>$secret]);
    check($pdo->query('SELECT CURRENT_USER()')->fetchColumn()==='pc_fixture_run@localhost','Fixture login');
    rehearseChecks($admin,$folder,$pdo);
    putenv('PAWCARE_FIXTURE_SECRET='.$secret);
    $process = proc_open([PHP_BINARY,__DIR__.'/appointment_regression.php','--rehearsal'],
        [0=>STDIN,1=>STDOUT,2=>STDERR],$pipes,null,null,['bypass_shell'=>true]);
    check(is_resource($process) && proc_close($process)===0,'Appointment suite failed');
    require ROOT.'/includes/availability.php';
    $pdo->exec('START TRANSACTION READ ONLY');
    preg_match_all("~'([0-9: -]{19})', '([0-9: -]{19})', (true|false)\\]~",
        file_get_contents(__DIR__.'/vet_availability.php'),$cases,PREG_SET_ORDER);
    check(count($cases)===11,'Missing availability fixtures');
    foreach ($cases as [, $from,$to,$expected]) {
        check(isVetFree($pdo,2,$from,$to)===($expected==='true'),'Availability mismatch');
    }
    $pdo->rollBack();
    echo "Availability 11/11\n";
    verifyMigration($admin,$folder);
    protectedCheck($folder);
} catch (Throwable $e) {
    echo 'STOP '.get_class($e).' line '.$e->getLine().' driver '.(int)($e->errorInfo[1] ?? 0).PHP_EOL;
    $failed = true;
} finally {
    putenv('PAWCARE_FIXTURE_SECRET');
    unset($pdo,$secret);
    if ($created) {
        targetOnly($admin);
        $admin->exec("DROP USER $account");
        check(!$admin->query("SELECT 1 FROM mysql.user WHERE user='pc_fixture_run'")->fetchColumn(),'Fixture cleanup');
        echo "Temporary fixture account removed\n";
    }
}
exit((int)$failed);
