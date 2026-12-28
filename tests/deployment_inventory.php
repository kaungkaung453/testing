<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !defined('GUARD_TEST_ACTIVE')) { exit(1); }

// Match every original row in all 18 tables and validate the complete set
// of additions. A mismatch forbids cleanup. This routine does not drop data.
function verifyLabRows(PDO $db, array $base, array $run): void
{
    PawCare\Deploy\targetOnlyHere($db,PawCare\Deploy\LAB);
    $all = dataRows($db);
    $visit = $run['visit'];
    $marker = $run['tag'];
    $ids = $run['ids'];
    $counts = ['pets'=>1,'services'=>2,'vet_schedules'=>1,'appointments'=>1,'appointment_services'=>4,
        'appointment_status_history'=>5,'resource_reservations'=>4,'medical_records'=>1,'prescriptions'=>1,'vaccinations'=>3];
    foreach ($all as $table=>$rows) {
        $original = count($base[$table]);
        $extra = array_slice($rows,$original);
        check(count($extra) === ($counts[$table] ?? 0),'Untracked row count');
        foreach ($extra as $row) {
            check(match($table) {
                'pets' => $row['pet_id']===$run['pet'] && $row['notes']===$marker && $row['owner_id']===4,
                'services' => in_array($row['service_id'],$run['catalogue'],true) && $row['description']===$marker,
                'vet_schedules' => $row['schedule_id']===$run['shift'] && $row['vet_id']===2
                    && $row['start_at']===$run['day'].' 08:00:00' && $row['end_at']===$run['day'].' 17:00:00',
                'appointments' => $row['appt_id']===$visit && $row['pet_id']===$run['pet']
                    && $row['customer_notes']===$marker && $row['status']==='Completed',
                'appointment_services' => $row['appt_id']===$visit && in_array($row['id'],$ids,true),
                'appointment_status_history' => $row['appt_id']===$visit,
                'resource_reservations' => in_array($row['appointment_service_id'],$ids,true) && $row['released_at']!==null,
                'medical_records' => $row['appt_id']===$visit && $row['record_id']===$run['record']
                    && $row['finalised_at']!==null && $row['clinical_notes']==='Private '.$marker,
                'prescriptions' => $row['record_id']===$run['record'] && $row['medication_name']===$marker,
                'vaccinations' => $row['record_id']===$run['record'] && str_ends_with($row['vaccine_name'],$marker)
                    && in_array($row['appointment_service_id'],[$ids[1],$ids[2]],true),
                default => false,
            }, 'Untracked fixture');
        }
        $all[$table] = array_slice($rows,0,$original);
    }
    matchRows($base,$all);
}
