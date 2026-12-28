<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Only the reviewed test dataset qualifies. IDs alone are not evidence.
// Fingerprints cover every original field in primary-key order (PHP 8.2, local time).
const EVIDENCE = [
    'appointment_services'=>'7301d1ef0aae026d1675a6085fdef0b8dad8fb192e32e3858031faf69e4a5eae',
    'medical_records'=>'996ec97232c3d18ae65fc80e581e458b23dff5679347f77e1473f47dad9bec1c',
    'vaccinations'=>'cdec27f0b98c939fc99db558754644a54886053dbe2ea242bd86f270d2c33ca5',
];
const NONCLINICAL = [20,21,24,25,27,28,29,30,31,32,33,34,35,36,37,38,47,48,49,53,55,56,
    57,58,59,61,62,63,64,65,66,69,71,72,75,77,80,84,85,88,94,98,101,104,107,109];
const UNRESOLVED = [18,19,22,23,26,43,44,45,46,50,51,52,54,60,67,68,70,73,74,76,78,79,81,82,83,
    86,87,89,90,91,92,93,95,96,97,99,100,102,103,105,106,108,110,111];
// vaccination_id => [record_id, appt_id, appointment_services.id].
const LINKS = [1=>[1,1,2], 2=>[2,2,4]];

function decisions(array $base): array
{
    foreach (EVIDENCE as $table=>$hash) {
        check(hash('sha256', serialize($base[$table])) === $hash, "Unreviewed evidence in $table");
    }
    $seed = str_replace("\r\n", "\n", file_get_contents(ROOT . '/database/seed_v2.sql'));
    // Original and reviewed CL08 fresh seed. The historical row fingerprints
    // above remain pinned to the original, pre-migration test archive.
    check(in_array(hash('sha256', $seed), [
        'd4de3bdbdc83b65eb7d71abf0bd34392e6b45ca1188c29fa3a59c5aeeed868b9',
        '1bc6087bb66eebef738294b30b58ea6e622c1ef11b22be1a550e34f671143606',
    ], true), 'Seed evidence changed');
    $flags = $log = [];
    foreach ($base['appointment_services'] as $s) {
        $id = $s['id'];
        if ($id <= 17) {
            // Verified original seed rows 281-297, service categories 33-40.
            $value = (int) ($s['service_id'] === 2);
            check($value === (int) in_array($id, [2,4], true), 'Seed mismatch');
            $basis = 'seed_v2.sql exact appointment service and category';
        } elseif (in_array($id, NONCLINICAL, true)) {
            check($s['requires_vet'] === 0 && in_array($s['resource_type'], ['bathing','grooming'], true),
                'Nonclinical evidence mismatch');
            $value = 0;
            $basis = 'Booked nonclinical resource ' . $s['resource_type'];
        } else {
            check(in_array($id, UNRESOLVED, true) && $s['requires_vet'] === 1, 'Unexpected classification');
            $flags[$id] = null;
            continue;
        }
        $flags[$id] = $value;
        $log[] = ['CL08_BACKFILL','appointment_services',$id,
            json_encode(['classification'=>$value,'evidence'=>$basis,'reason'=>'V1 verified history'])];
    }
    $records = array_column($base['medical_records'], null, 'record_id');
    foreach ($base['vaccinations'] as $v) {
        [$record, $appt, $service] = LINKS[$v['vaccination_id']];
        $m = $records[$record];
        $items = array_filter($base['appointment_services'], fn($s) =>
            $s['appt_id'] === $appt && $s['status'] === 'Completed' && $flags[$s['id']] === 1);
        check($record === $v['record_id'] && $m['appt_id'] === $appt && $m['finalised_at'] !== null
            && $v['administered_at'] === $m['exam_date'] && array_column($items,'id') === [$service]
            && reset($items)['completed_by'] === $m['vet_id'], 'Historical link ambiguous');
        $log[] = ['CL09_LINK','vaccinations',$v['vaccination_id'],
            json_encode(['appointment_service_id'=>$service,'evidence'=>'Seed dose, matching exam and unique completed vaccination'])];
    }
    check(count($flags) === 107 && count($log) === 65 && !$base['audit_logs'], 'Unexpected manifest counts');
    return [$flags, $log];
}
