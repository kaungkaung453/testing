-- @trigger pc_record_insert
CREATE TRIGGER pc_record_insert
BEFORE INSERT ON medical_records FOR EACH ROW
BEGIN
    IF NEW.finalised_at IS NOT NULL OR NOT EXISTS (
        SELECT 1 FROM appointments a JOIN users u ON u.user_id=a.vet_id
        WHERE a.appt_id=NEW.appt_id AND a.status='In progress' AND a.vet_id=NEW.vet_id
          AND u.status='active' AND u.role='vet' LOCK IN SHARE MODE
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Draft requires assigned veterinarian';
    END IF;
END;

-- @trigger pc_record_update
CREATE TRIGGER pc_record_update
BEFORE UPDATE ON medical_records FOR EACH ROW
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM appointments a JOIN users u ON u.user_id=a.vet_id
        WHERE a.appt_id=OLD.appt_id AND a.status='In progress' AND a.vet_id=OLD.vet_id
          AND u.status='active' AND u.role='vet' LOCK IN SHARE MODE
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Inactive clinical visit';
    END IF;
    IF NEW.finalised_at IS NOT NULL AND (
        NEW.diagnosis NOT REGEXP '[^[:space:]]' OR NEW.treatment NOT REGEXP '[^[:space:]]'
        OR NOT EXISTS (SELECT 1 FROM appointment_services s WHERE s.appt_id=OLD.appt_id
            AND s.requires_vet=1 AND s.status='Completed' LOCK IN SHARE MODE)
        OR EXISTS (SELECT 1 FROM appointment_services s WHERE s.appt_id=OLD.appt_id
            AND s.requires_vet=1 AND s.status<>'Cancelled' AND (
                s.status<>'Completed' OR NOT (s.completed_by <=> OLD.vet_id) OR s.is_vaccination IS NULL
                OR (s.is_vaccination=1 AND NOT EXISTS (SELECT 1 FROM vaccinations v
                    WHERE v.record_id=OLD.record_id AND v.appointment_service_id=s.id LOCK IN SHARE MODE))
            ) LOCK IN SHARE MODE)
        OR EXISTS (SELECT 1 FROM vaccinations v LEFT JOIN appointment_services s ON s.id=v.appointment_service_id
            WHERE v.record_id=OLD.record_id AND (s.id IS NULL OR s.appt_id<>OLD.appt_id
              OR NOT (s.is_vaccination <=> 1) OR s.status<>'Completed'
              OR v.vaccine_name NOT REGEXP '[^[:space:]]' OR v.administered_at>CURRENT_DATE
              OR v.administered_at<'1000-01-01' OR v.next_due_date<=v.administered_at) LOCK IN SHARE MODE)
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Incomplete clinical documentation';
    END IF;
END;

-- @trigger pc_visit_update
CREATE TRIGGER pc_visit_update
BEFORE UPDATE ON appointments FOR EACH ROW
BEGIN
    IF OLD.status IN ('Cancelled','No-show','Completed')
        OR (OLD.status IN ('Checked in','In progress') AND NOT (OLD.vet_id <=> NEW.vet_id))
        OR (NEW.status='Completed' AND (OLD.status<>'In progress'
            OR NOT EXISTS (SELECT 1 FROM appointment_services WHERE appt_id=OLD.appt_id
                AND status='Completed' LOCK IN SHARE MODE)
            OR EXISTS (SELECT 1 FROM appointment_services s WHERE s.appt_id=OLD.appt_id
                AND s.status<>'Cancelled' AND (s.status<>'Completed'
                    OR (s.requires_vet=1 AND (s.is_vaccination IS NULL OR NOT (s.completed_by <=> NEW.vet_id)
                        OR NOT EXISTS (SELECT 1 FROM medical_records m WHERE m.appt_id=OLD.appt_id
                            AND m.vet_id=NEW.vet_id AND m.finalised_at IS NOT NULL
                            AND (s.is_vaccination=0 OR EXISTS (SELECT 1 FROM vaccinations v
                                WHERE v.record_id=m.record_id AND v.appointment_service_id=s.id LOCK IN SHARE MODE))
                            LOCK IN SHARE MODE)))) LOCK IN SHARE MODE))) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Visit closure rejected';
    END IF;
END;

-- @trigger pc_service_insert
CREATE TRIGGER pc_service_insert
BEFORE INSERT ON appointment_services FOR EACH ROW
BEGIN
    IF NEW.status<>'Pending' OR NOT EXISTS (SELECT 1 FROM appointments
        WHERE appt_id=NEW.appt_id AND status='Pending' LOCK IN SHARE MODE)
        OR NOT EXISTS (SELECT 1 FROM services WHERE service_id=NEW.service_id
            AND requires_vet=NEW.requires_vet AND resource_type=NEW.resource_type AND is_active=1
            LOCK IN SHARE MODE) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid booked service';
    END IF;
END;

-- @trigger pc_service_update
CREATE TRIGGER pc_service_update
BEFORE UPDATE ON appointment_services FOR EACH ROW
BEGIN
    IF NEW.status<>OLD.status THEN
        IF OLD.status IN ('Completed','Cancelled') OR NEW.status='Pending'
            OR (NEW.status='Cancelled' AND COALESCE(NEW.cancellation_reason,'') NOT REGEXP '[[:alpha:]].*[[:alpha:]]')
            OR (NEW.status='Completed' AND (OLD.status<>'In progress' OR NEW.completed_at IS NULL
                OR NOT EXISTS (SELECT 1 FROM users u JOIN appointments a ON a.appt_id=OLD.appt_id
                    WHERE u.user_id=NEW.completed_by AND u.status='active'
                    AND ((OLD.requires_vet=1 AND u.role='vet' AND u.user_id=a.vet_id)
                        OR (OLD.requires_vet=0 AND u.role='admin')) LOCK IN SHARE MODE)))
            OR NOT EXISTS (SELECT 1 FROM appointments WHERE appt_id=OLD.appt_id
                AND (status='In progress' OR (NEW.status='Cancelled' AND status IN
                    ('Pending','Confirmed','Cancelled','No-show'))) LOCK IN SHARE MODE) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid service transition';
        END IF;
    END IF;
END;
