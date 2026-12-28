-- Read-only. The runner checks these queries in addition to full row comparisons.
-- @query snapshots
SELECT COUNT(*) AS total, SUM(is_vaccination=1) AS yes_count,
       SUM(is_vaccination=0) AS no_count, SUM(is_vaccination IS NULL) AS unresolved
FROM pawcare_v2_cl08_rehearsal.appointment_services;
-- @query unresolved
SELECT id FROM pawcare_v2_cl08_rehearsal.appointment_services WHERE is_vaccination IS NULL ORDER BY id;
-- @query violations
SELECT v.vaccination_id FROM pawcare_v2_cl08_rehearsal.vaccinations v
LEFT JOIN pawcare_v2_cl08_rehearsal.medical_records m ON m.record_id=v.record_id
LEFT JOIN pawcare_v2_cl08_rehearsal.appointment_services s ON s.id=v.appointment_service_id
WHERE v.appointment_service_id IS NOT NULL
  AND (s.id IS NULL OR m.record_id IS NULL OR m.appt_id<>s.appt_id OR s.status<>'Completed'
       OR NOT (s.is_vaccination <=> 1) OR s.requires_vet<>1 OR s.completed_by<>m.vet_id);
-- @query links
SELECT vaccination_id,record_id,appointment_service_id
FROM pawcare_v2_cl08_rehearsal.vaccinations ORDER BY vaccination_id;
-- @query finalized
SELECT record_id FROM pawcare_v2_cl08_rehearsal.medical_records WHERE finalised_at IS NOT NULL ORDER BY record_id;
-- @query audit
SELECT action,COUNT(*) AS total FROM pawcare_v2_cl08_rehearsal.audit_logs GROUP BY action ORDER BY action;
