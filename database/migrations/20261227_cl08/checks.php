<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

function passedCheck(bool $ok, string $label): void
{
    check($ok, $label);
    echo "PASS $label\n";
}

function rejected(PDO $db, string $label, string $statement, array $params, array $codes = [1644]): void
{
    targetOnly($db);
    try {
        sql($db, $statement, $params)->closeCursor();
    } catch (PDOException $e) {
        passedCheck(in_array($e->errorInfo[1], $codes, true), "$label (server " . $e->errorInfo[1] . ')');
        return;
    }
    throw new StopRun("Unexpected acceptance of $label");
}

// Only new local principals with random, in-memory authentication. No global,
// schema-wide or protected-table grants. Remove only accounts created here.
function authorizationChecks(PDO $db, ?PDO $fixture = null): void
{
    targetOnly($db);
    $fixture ??= $db;
    targetOnly($fixture);
    $created = [];
    $accounts = [];
    $privs = [
        'pc_cl08_writer'=>[
            'SELECT, UPDATE(status,completed_at,completed_by,cancellation_reason) ON pawcare_v2_cl08_rehearsal.appointment_services',
        ],
        'pc_cl08_review_1'=>[
            'SELECT(id,is_vaccination) ON pawcare_v2_cl08_rehearsal.appointment_services',
            'SELECT ON pawcare_v2_cl08_rehearsal.audit_logs',
            'EXECUTE ON PROCEDURE pawcare_v2_cl08_rehearsal.cl10_resolve',
        ],
    ];
    check(!$db->query("SELECT 1 FROM mysql.user WHERE user='' OR user LIKE 'pc_cl08%' LIMIT 1")->fetchColumn(),
        'Unsafe review principal configuration');
    try {
        foreach ($privs as $login=>$grants) {
            $account = "'$login'@'localhost'";
            $password = bin2hex(random_bytes(32));
            $db->exec("CREATE USER $account IDENTIFIED BY " . $db->quote($password));
            $created[] = $account;
            foreach ($grants as $grant) $db->exec("GRANT $grant TO $account");
            $accounts[$login] = connectLocal(TARGET, ['username'=>$login,'password'=>$password]);
            unset($password);
            $client = $accounts[$login];
            check($client->query('SELECT CURRENT_USER()=USER()')->fetchColumn() === 1
                && $client->query('SELECT CURRENT_USER()')->fetchColumn() === "$login@localhost",
                'Identity mismatch or anonymous grant');
            rejected($client, "$login cannot directly classify",
                'UPDATE appointment_services SET is_vaccination=0 WHERE id=18 AND 1=0', [], [1142,1143]);
            rejected($client, "$login cannot insert an audit decision",
                "INSERT INTO audit_logs(action,entity_type) SELECT 'forged','test' WHERE 1=0", [], [1142,1143]);
        }
        $writer = $accounts['pc_cl08_writer'];
        $reviewer = $accounts['pc_cl08_review_1'];
        $call = 'CALL cl10_resolve(?,?,?,?)';
        $good = [18,0,'Rollback probe only','Rehearsal authorization check'];
        $writer->exec('SET @actor_id=1,@allow_resolution=1');
        $writer->beginTransaction();
        rejected($writer, 'unauthorized execution despite session flags', $call, $good, [1370]);
        $writer->rollBack();
        $fixture->beginTransaction();
        $fixture->exec('SET @actor_id=1,@allow_resolution=1');
        rejected($fixture, 'direct NULL change denied by trigger',
            'UPDATE appointment_services SET is_vaccination=0 WHERE id=18', []);
        $fixture->rollBack();
        rejected($reviewer, 'review requires explicit transaction', $call, $good);
        foreach ([
            'empty evidence'=>[18,0,' ','test'],
            'empty reason'=>[18,0,'test',"\t"],
            'invalid value'=>[18,2,'test','test'],
            'already classified'=>[2,0,'test','test'],
        ] as $label=>$params) {
            $reviewer->beginTransaction();
            rejected($reviewer, $label, $call, $params);
            // A failed CALL can leave PDO's cached transaction bit set until
            // the next successful statement. Check server state directly.
            check($reviewer->query('SELECT @@in_transaction')->fetchColumn() === 0,
                'Failed review did not roll back');
        }
        $reviewer->beginTransaction();
        sql($reviewer, $call, $good)->closeCursor();
        passedCheck($reviewer->query('SELECT is_vaccination FROM appointment_services WHERE id=18')->fetchColumn() === 0
            && $reviewer->query("SELECT COUNT(*) FROM audit_logs WHERE actor_id=1 AND action='CL10_RESOLVE'
                AND entity_id=18 AND JSON_VALUE(details,'$.reason')='Rehearsal authorization check'
                AND JSON_VALUE(details,'$.evidence')='Rollback probe only'")->fetchColumn() === 1,
            'authorized resolution and actor audit visible together');
        rejected($reviewer, 'stale review rolls back entire probe', $call, $good);
        passedCheck($reviewer->query('SELECT @@in_transaction')->fetchColumn() === 0
            && $db->query('SELECT is_vaccination IS NULL FROM appointment_services WHERE id=18')->fetchColumn() === 1
            && !$db->query("SELECT 1 FROM audit_logs WHERE action='CL10_RESOLVE'")->fetchColumn(),
            'review rollback preserved unknown and audit baseline');
    } finally {
        if ($fixture->inTransaction()) $fixture->rollBack();
        if ($db->inTransaction()) $db->rollBack();
        foreach ($accounts as $client) if ($client->inTransaction()) $client->rollBack();
        unset($accounts, $writer, $reviewer, $client);
        foreach (array_reverse($created) as $account) $db->exec("DROP USER $account");
        check(!$db->query("SELECT 1 FROM mysql.user WHERE user LIKE 'pc_cl08%'")->fetchColumn(),
            'Temporary login cleanup failed');
    }
    echo "Temporary principals removed\n";
}

function fixtureVisit(PDO $db, int $pet): int
{
    sql($db, "INSERT INTO appointments(customer_id,pet_id,vet_id,start_at,end_at,status)
        VALUES (4,?,2,'2031-05-01 09:00','2031-05-01 09:30','In progress')", [$pet]);
    return (int) $db->lastInsertId();
}

function fixtureRecord(PDO $db, int $visit): int
{
    sql($db, "INSERT INTO medical_records(appt_id,vet_id,exam_date,diagnosis,treatment)
        VALUES (?,2,CURRENT_DATE,'','')", [$visit]);
    return (int) $db->lastInsertId();
}

function exerciseRules(PDO $db): void
{
    targetOnly($db);
    $db->beginTransaction();
    try {
        $a = fixtureVisit($db, 1);
        $b = fixtureVisit($db, 2);
        $ma = fixtureRecord($db, $a);
        $mb = fixtureRecord($db, $b);
        $db->exec("INSERT INTO services(name,category,price,duration_minutes,requires_vet,resource_type)
            VALUES ('CL08 fixture','Vaccination',10,15,1,'vet')");
        $catalogue = (int) $db->lastInsertId();
        $insert = "INSERT INTO appointment_services
            (appt_id,service_id,service_name,unit_price,duration_minutes,requires_vet,resource_type,
             start_at,end_at,is_vaccination,status,completed_by,completed_at)
            SELECT ?,service_id,name,price,duration_minutes,requires_vet,resource_type, '2031-05-01 09:00',
             TIMESTAMPADD(MINUTE,duration_minutes,'2031-05-01 09:00'),?,?,?,?
             FROM services WHERE service_id=?";
        $done = ['Completed',2,'2031-05-01 09:15'];
        $pending = ['Pending',null,null];
        rejected($db, 'null booking snapshot', $insert, [$a,null,...$pending,$catalogue]);
        rejected($db, 'false vaccination snapshot', $insert, [$a,0,...$pending,$catalogue]);
        rejected($db, 'incorrect positive snapshot', $insert, [$a,1,...$pending,1]);
        rejected($db, 'invalid snapshot domain', $insert, [$a,2,...$pending,1]);
        rejected($db, 'nonclinical vaccine category',
            "INSERT INTO services(name,category,price,duration_minutes,requires_vet,resource_type)
             VALUES ('Invalid','Vaccination',1,15,0,'bathing')", [], [4025]);
        sql($db, $insert, [$a,1,...$done,$catalogue]);
        $item = (int) $db->lastInsertId();
        sql($db, $insert, [$a,1,...$pending,2]);
        $waiting = (int) $db->lastInsertId();
        sql($db, $insert, [$a,0,...$done,1]);
        $exam = (int) $db->lastInsertId();
        sql($db, "UPDATE services SET name='Renamed', category='Check-up' WHERE service_id=?", [$catalogue]);
        sql($db, $insert, [$b,0,...$done,$catalogue]);
        passedCheck(sql($db, 'SELECT is_vaccination FROM appointment_services WHERE service_id=? ORDER BY id',
            [$catalogue])->fetchAll(PDO::FETCH_COLUMN) === [1,0], 'old and new bookings straddle reclassification');
        rejected($db, 'immutable established flag','UPDATE appointment_services SET is_vaccination=0 WHERE id=?',[$item]);
        rejected($db, 'cannot clear flag','UPDATE appointment_services SET is_vaccination=NULL WHERE id=?',[$item]);
        $dose = "INSERT INTO vaccinations(record_id,appointment_service_id,vaccine_name,administered_at)
            VALUES (?,?,'Rehearsal fixture',CURRENT_DATE)";
        rejected($db, 'new unlinked entry', $dose, [$ma,null]);
        rejected($db, 'cross-appointment insert', $dose, [$mb,$item]);
        rejected($db, 'pending vaccination service', $dose, [$ma,$waiting]);
        rejected($db, 'completed non-vaccination service', $dose, [$ma,$exam]);
        rejected($db, 'finalized record insertion', $dose, [1,2]);
        rejected($db, 'finalized dose edit', "UPDATE vaccinations SET vaccine_name='Probe' WHERE vaccination_id=1", []);
        rejected($db, 'finalized dose delete', 'DELETE FROM vaccinations WHERE vaccination_id=1', []);
        rejected($db, 'reopen finalized record', 'UPDATE medical_records SET finalised_at=NULL WHERE record_id=1', []);
        sql($db, $dose, [$ma,$item]);
        $entry = (int) $db->lastInsertId();
        sql($db, $dose, [$ma,$item]);
        passedCheck(sql($db, 'SELECT COUNT(*) FROM vaccinations WHERE appointment_service_id=?', [$item])
            ->fetchColumn() === 2, 'two vaccinations on one service after catalogue change');
        rejected($db, 'cross-appointment update','UPDATE vaccinations SET record_id=? WHERE vaccination_id=?',[$mb,$entry]);
        rejected($db, 'relink to incorrect service','UPDATE vaccinations SET appointment_service_id=? WHERE vaccination_id=?',
            [$exam,$entry]);
        rejected($db, 'unlink existing dose','UPDATE vaccinations SET appointment_service_id=NULL WHERE vaccination_id=?',[$entry]);
        rejected($db, 'move linked service','UPDATE appointment_services SET appt_id=? WHERE id=?',[$b,$item]);
        rejected($db, 'move parent record','UPDATE medical_records SET appt_id=? WHERE record_id=?',[$b,$ma]);
        rejected($db, 'downgrade completed service',
            "UPDATE appointment_services SET status='Pending' WHERE id=?",[$item]);
        sql($db, "UPDATE vaccinations SET vaccine_name='Edited fixture' WHERE vaccination_id=?",[$entry]);
        passedCheck(sql($db, 'DELETE FROM vaccinations WHERE vaccination_id=?',[$entry])->rowCount() === 1,
            'valid draft edit and removal');
    } finally {
        if ($db->inTransaction()) $db->rollBack();
    }
}

function rehearseChecks(PDO $db, string $folder, ?PDO $fixture = null): void
{
    verifyMigration($db, $folder);
    $before = dataRows($db);
    migrate($db, $folder);
    matchRows($before, dataRows($db));
    $conflict = statements('V1.sql');
    $conflict['appointment_services'][1] = str_replace('TINYINT UNSIGNED','INT UNSIGNED',$conflict['appointment_services'][1]);
    try {
        migrate($db, $folder, $conflict);
        throw new StopRun('Accepted conflicting type');
    } catch (StopRun $e) {
        passedCheck($e->getMessage() === 'V1 definition conflict', 'conflicting candidate rejected before DDL');
    }
    authorizationChecks($db, $fixture);
    exerciseRules($fixture ?? $db);
    matchRows($before, dataRows($db));
    echo "No test rows retained, all post-migration row fingerprints preserved\n";
}
