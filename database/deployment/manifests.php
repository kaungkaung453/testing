<?php
declare(strict_types=1);
namespace PawCare\Deploy;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Reviewed against the two independent 20261227 archives. Digest covers the
// source name, SHOW CREATE including next IDs, and every original ordered row.
// Only aggregates and service IDs are stored here. Never log clinical records.
const APPROVED = [
    'pawcare_v2' => [
        'sha256' => '75f5fa5f65a66128ff7468fb4b5dc8b7087777cfd40adc24ac39c9cac9ee8d1b',
        'yes' => [2,4],
        'no' => [1,3,5,6,7,8,9,10,11,12,13,14,15,16,17],
        'unknown' => [],
        'links' => [1=>[1,1,2], 2=>[2,2,4]],
        'finalized' => [1,2,3,4,5],
    ],
    'pawcare_v2_test' => [
        'sha256' => 'c4d1971c9824cf10ac8eb4d13b2cece4ef507def2234d00e1ff0c2ac1390b7c1',
        'yes' => [2,4],
        'no' => [1,3,5,6,7,8,9,10,11,12,13,14,15,16,17,20,21,24,25,27,28,29,30,31,32,33,34,35,36,37,
            38,47,48,49,53,55,56,57,58,59,61,62,63,64,65,66,69,71,72,75,77,80,84,85,88,94,98,101,104,107,109],
        'unknown' => [18,19,22,23,26,43,44,45,46,50,51,52,54,60,67,68,70,73,74,76,78,79,81,82,83,
            86,87,89,90,91,92,93,95,96,97,99,100,102,103,105,106,108,110,111],
        'links' => [1=>[1,1,2], 2=>[2,2,4]],
        'finalized' => [1,2,3,4,5,6],
    ],
];

function manifest(string $source, array $copy): array
{
    check(isset(APPROVED[$source]) && $copy['database'] === $source, 'Unapproved source');
    $plan = APPROVED[$source];
    checkSchema($copy['ddl']);
    check(hash_equals($plan['sha256'], hash('sha256', serialize($copy))), 'Unreviewed schema, counters or records');
    $data = $copy['rows'];
    $admin = array_column($data['users'], null, 'user_id')[1];
    check($admin['role'] === 'admin' && $admin['status'] === 'active', 'Unexpected reviewer mapping');
    $items = array_column($data['appointment_services'], null, 'id');
    $ids = [...$plan['yes'], ...$plan['no'], ...$plan['unknown']];
    sort($ids);
    check($ids === array_keys($items) && !$data['audit_logs'], 'Incomplete service manifest');
    $flags = $audit = [];
    foreach ($items as $id => $item) {
        $seed = $id <= 17;
        $value = in_array($id, $plan['unknown'], true) ? null : (int) in_array($id, $plan['yes'], true);
        $flags[$id] = $value;
        if ($seed) {
            check($value === (int) ($item['service_id'] === 2), 'Seed evidence mismatch');
        } elseif ($value === null) {
            check($item['requires_vet'] === 1, 'Unexpected unresolved service');
            continue;
        } else {
            check($value === 0 && !$item['requires_vet'] && in_array($item['resource_type'], ['bathing','grooming'], true),
                'Nonclinical evidence mismatch');
        }
        $audit[] = ['CL08_BACKFILL','appointment_services',$id,json_encode([
            'classification'=>$value, 'evidence'=>$seed ? 'Verified original seed service' : 'Booked nonclinical resource',
            'reason'=>'Reviewed historical classification', 'source'=>$source,
        ], JSON_THROW_ON_ERROR)];
    }
    $records = array_column($data['medical_records'], null, 'record_id');
    check(array_keys(array_filter($records, fn($r) => $r['finalised_at'] !== null)) === $plan['finalized']
        && array_column($data['vaccinations'], 'vaccination_id') === array_keys($plan['links']), 'Historical record mismatch');
    foreach ($data['vaccinations'] as $dose) {
        $id = $dose['vaccination_id'];
        [$record, $visit, $service] = $plan['links'][$id];
        $match = array_filter($items, fn($s) => $s['appt_id'] === $visit && $s['status'] === 'Completed'
            && $flags[$s['id']] === 1 && $s['requires_vet'] === 1);
        $m = $records[$record];
        check($dose['record_id'] === $record && $m['appt_id'] === $visit && $m['finalised_at'] !== null
            && $dose['administered_at'] === $m['exam_date'] && array_keys($match) === [$service]
            && $items[$service]['completed_by'] === $m['vet_id'], 'Ambiguous dose');
        $audit[] = ['CL09_LINK','vaccinations',$id,json_encode(['appointment_service_id'=>$service,
            'evidence'=>'Same examination and unique completed seed vaccination', 'source'=>$source], JSON_THROW_ON_ERROR)];
    }
    return $plan + ['flags'=>$flags, 'audit'=>$audit];
}
