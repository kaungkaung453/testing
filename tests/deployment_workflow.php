<?php
declare(strict_types=1);
// Only included by the disposable CLI runner after verified migration.
if (PHP_SAPI !== 'cli' || !defined('GUARD_TEST_ACTIVE')) { exit(1); }

use const PawCare\Deploy\LAB;
use function PawCare\Deploy\{demand,identity,identities,connectAs,verifyRuntime,principal};

function acting(int $id, string $role): void
{
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SESSION = ['user_id'=>$id, 'role'=>$role, 'full_name'=>'Isolated fixture'];
    $_POST = ['csrf_token'=>csrfToken()];
}

function deniedSql(PDO $db, string $sql, array $params, string $label, array $codes=[1142,1143,1370]): void
{
    demand($db->query('SELECT DATABASE()')->fetchColumn() === LAB, 'denial-target');
    $db->beginTransaction();
    try {
        bookingQuery($db,$sql,$params);
        throw new RuntimeException("Forbidden operation succeeded");
    } catch (PDOException $e) {
        guardPass($label, in_array($e->errorInfo[1] ?? null,$codes,true));
    } finally {
        if ($db->inTransaction() && $db->query('SELECT @@in_transaction')->fetchColumn()) $db->rollBack();
    }
}

function renderHistory(int $owner, int $pet): string
{
    global $pdo;
    acting($owner,'customer');
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = ['pet_id'=>(string)$pet];
    ob_start();
    try {
        require __DIR__.'/../customer/history.php';
        return ob_get_contents();
    } finally {
        ob_end_clean();
    }
}

function committedVisit(PDO $fixture, string $tag): array
{
    global $pdo;
    verifyRuntime($pdo, LAB);
    identity($fixture, LAB, 'pc_guard_fixture');
    $last = $pdo->query("SELECT GREATEST(CURRENT_DATE,DATE(MAX(end_at)),
        (SELECT DATE(MAX(end_at)) FROM appointments),
        (SELECT DATE(MAX(end_at)) FROM resource_reservations)) FROM vet_schedules")->fetchColumn();
    $day = (new DateTimeImmutable($last))->modify('next monday')->format('Y-m-d');
    bookingQuery($fixture,"INSERT INTO vet_schedules(vet_id,start_at,end_at) VALUES(2,?,?)",
        ["$day 08:00:00","$day 17:00:00"]);
    $shift = (int)$fixture->lastInsertId();
    $catalogue = [];
    foreach (['Bundle A','Bundle B'] as $name) {
        bookingQuery($fixture,"INSERT INTO services(name,category,description,price,duration_minutes,requires_vet,resource_type)
            VALUES (?,'Vaccination',?,15,15,1,'vet')",[$name,$tag]);
        $catalogue[] = (int)$fixture->lastInsertId();
    }
    acting(4,'customer');
    bookingQuery($pdo,"INSERT INTO pets(owner_id,name,species,notes) VALUES (4,?,'Dog',?)",[$tag,$tag]);
    $pet = (int)$pdo->lastInsertId();
    $booking = createBooking($pdo,$pet,[1,2,...$catalogue],"$day 09:00",2,$tag);
    guardPass('unoccupied dedicated veterinarian shift',$booking['provisional_vet_id']===2);
    $visit = $booking['appt_id'];
    acting(1,'admin');
    $before = adminAppointmentList($pdo)[$visit];
    updateAdminAppointment($pdo,$visit,'Pending','Confirmed',2,adminAssignmentState(null,$before['services']));
    updateAdminAppointment($pdo,$visit,'Confirmed','Checked in',null);
    updateAdminAppointment($pdo,$visit,'Checked in','In progress',null);
    acting(2,'vet');
    $items = vetAppointments($pdo)[$visit]['services'];
    $ids = array_keys($items);
    guardPass('restricted booking and confirmation', array_column($items,'is_vaccination') === [0,1,1,1]);
    foreach (array_slice($ids,0,3) as $item) {
        updateAppointmentService($pdo,$visit,$item,'Pending','In progress');
        updateAppointmentService($pdo,$visit,$item,'In progress','Completed');
    }
    updateAppointmentService($pdo,$visit,$ids[3],'Pending','Cancelled','Declined by owner');
    $form = ['diagnosis'=>'Workflow fixture','treatment'=>'Fixture treatment','clinical_notes'=>'Private '.$tag]
        + array_fill_keys(['weight_kg','temperature_c','heart_rate','respiratory_rate','symptoms'],'');
    $version = fn() => clinicalRecordVersion(vetAppointments($pdo)[$visit],vetClinicalRecords($pdo,$visit)[$visit]??null);
    saveClinicalRecord($pdo,$visit,$version(),$form,false,false);
    $record = vetClinicalRecords($pdo,$visit)[$visit]['record_id'];
    $dose = fn(int $i,int $item) => saveClinicalDocumentation($pdo,$visit,$version(),'vaccination','add',null,[
        'vaccination_service_id'=>(string)$item,'vaccine_name'=>"Dose $i $tag",
        'administered_at'=>date('Y-m-d'),'next_due_date'=>date('Y-m-d',strtotime('+1 year')),
    ]);
    $dose(1,$ids[1]);
    $dose(2,$ids[1]);
    try {
        saveClinicalRecord($pdo,$visit,$version(),$form,true,false);
        throw new RuntimeException('Incomplete coverage accepted');
    } catch (BookingUnavailable $e) {
        guardPass('two doses insufficient for two distinct services',str_starts_with($e->getMessage(),'Add vaccination'));
    }
    deniedSql($pdo,'UPDATE medical_records SET finalised_at=NOW() WHERE record_id=?',[$record],
        'direct incomplete finalization denied',[1644]);
    deniedSql($pdo,"UPDATE appointments SET status='Completed' WHERE appt_id=?",[$visit],
        'direct premature completion denied',[1644]);
    deniedSql($pdo,"INSERT INTO vaccinations(record_id,appointment_service_id,vaccine_name,administered_at)
        VALUES(?,?,'Fixture',CURRENT_DATE)",[$record,$ids[3]],'cancelled service denied',[1644]);
    guardPass('draft hidden from owner',!str_contains(renderHistory(4,$pet),'Workflow fixture'));
    acting(2,'vet');
    $dose(3,$ids[2]);
    saveClinicalDocumentation($pdo,$visit,$version(),'prescription','add',null,[
        'medication_name'=>$tag,'dosage'=>'Fixture amount','duration'=>'Fixture duration','frequency'=>'Fixture interval',
    ]);
    saveClinicalRecord($pdo,$visit,$version(),$form,true,false);
    $final = vetClinicalRecords($pdo,$visit)[$visit];
    guardPass('committed finalized visit, cancelled service excluded', !$pdo->inTransaction()
        && $final['finalised_at'] !== null && array_column($final['vaccinations'],'appointment_service_id')
            === [$ids[1],$ids[1],$ids[2]]);
    deniedSql($pdo,'DELETE FROM vaccinations WHERE record_id=?',[$record],'finalized doses protected',[1644]);
    deniedSql($pdo,"UPDATE prescriptions SET instructions='Revised' WHERE record_id=?",[$record],
        'finalized prescription protected',[1644]);
    deniedSql($pdo,'UPDATE medical_records SET finalised_at=NULL WHERE record_id=?',[$record],
        'finalized record cannot reopen',[1644]);
    acting(1,'admin');
    updateAdminAppointment($pdo,$visit,'In progress','Completed',null);
    guardPass('administrator completed documented visit',adminAppointmentList($pdo)[$visit]['status']==='Completed');
    $html = renderHistory(4,$pet);
    guardPass('customer history shows three doses without internal notes',str_contains($html,'Workflow fixture')
        && str_contains($html,"Dose 1 $tag") && str_contains($html,"Dose 2 $tag") && str_contains($html,"Dose 3 $tag")
        && !str_contains($html,"Private $tag"));
    guardPass('another customer cannot see this history',!str_contains(renderHistory(6,$pet),"Dose 1 $tag"));
    return compact('visit','pet','record','ids','catalogue','shift','day','tag');
}

function permissionCases(PDO $app): void
{
    acting(1,'admin');
    $app->exec('SET @actor_id=1,@allow_resolution=1');
    deniedSql($app,'UPDATE appointment_services SET is_vaccination=0 WHERE id=18',[],'direct resolution denied');
    deniedSql($app,"INSERT INTO audit_logs(action,entity_type) VALUES('CL10_RESOLVE','appointment_services')",[],
        'audit forgery denied');
    deniedSql($app,'DELETE FROM audit_logs WHERE audit_id=1',[],'audit deletion denied');
    deniedSql($app,"UPDATE users SET role='admin' WHERE user_id=4",[],'role escalation denied');
    deniedSql($app,"INSERT INTO users(full_name,email,password_hash,role) VALUES('Invalid','invalid@example.invalid','x','admin')",
        [],'admin registration denied');
    deniedSql($app,"CALL cl10_resolve(18,0,'Fixture','Fixture')",[],'forged session authorization denied');
    $reviewer = reviewerConnection($app);
    checkReviewer($reviewer);
    deniedSql($reviewer,'UPDATE appointment_services SET is_vaccination=0 WHERE id=18',[],'reviewer direct update denied');
    deniedSql($reviewer,'SELECT * FROM audit_logs',[],'reviewer audit access denied');
    $reviewer->beginTransaction();
    try {
        bookingQuery($reviewer,'CALL cl10_resolve(18,0,?,?)',['Rollback probe','Isolated test'])->closeCursor();
        guardPass('mapped EXECUTE-only reviewer accepted inside transaction',$reviewer->inTransaction());
    } finally {
        if ($reviewer->inTransaction()) $reviewer->rollBack();
    }
    guardPass('review rollback preserved unknown', $app->query('SELECT is_vaccination FROM appointment_services WHERE id=18')
        ->fetchColumn() === null);
    acting(4,'customer');
    guardPass('customer cannot review',!classificationReviewEnabled($app));
}
