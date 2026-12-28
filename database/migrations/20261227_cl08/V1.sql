-- Rehearsal only. The runner sends each marked statement individually.
-- All DDL is schema-qualified. Never paste the file into a SQL client.
-- @table services
ALTER TABLE pawcare_v2_cl08_rehearsal.services
    ADD CONSTRAINT cl08_category CHECK
    (category <> '' AND (category <> 'Vaccination' OR requires_vet = 1));

-- @table appointment_services
ALTER TABLE pawcare_v2_cl08_rehearsal.appointment_services
    ADD COLUMN is_vaccination TINYINT UNSIGNED NULL DEFAULT NULL,
    ADD CONSTRAINT cl08_snapshot CHECK
    (is_vaccination IS NULL OR is_vaccination = 0 OR (is_vaccination = 1 AND requires_vet = 1));

-- @table vaccinations
ALTER TABLE pawcare_v2_cl08_rehearsal.vaccinations
    ADD COLUMN appointment_service_id INT UNSIGNED NULL DEFAULT NULL,
    ADD INDEX cl09_service (appointment_service_id),
    ADD CONSTRAINT cl09_service_fk FOREIGN KEY (appointment_service_id)
        REFERENCES pawcare_v2_cl08_rehearsal.appointment_services(id)
        ON UPDATE RESTRICT ON DELETE RESTRICT;

-- @trigger cl08_insert
CREATE TRIGGER pawcare_v2_cl08_rehearsal.cl08_insert
BEFORE INSERT ON pawcare_v2_cl08_rehearsal.appointment_services FOR EACH ROW
BEGIN
    DECLARE expected_flag TINYINT DEFAULT NULL;
    SELECT (category = 'Vaccination') INTO expected_flag
      FROM services WHERE service_id = NEW.service_id LOCK IN SHARE MODE;
    IF expected_flag IS NULL OR NOT (NEW.is_vaccination <=> expected_flag)
       OR (NEW.is_vaccination = 1 AND NEW.requires_vet <> 1) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CL08 invalid booking snapshot';
    END IF;
END;

-- @trigger cl08_update
CREATE TRIGGER pawcare_v2_cl08_rehearsal.cl08_update
BEFORE UPDATE ON pawcare_v2_cl08_rehearsal.appointment_services FOR EACH ROW
BEGIN
    IF OLD.id <> NEW.id OR OLD.appt_id <> NEW.appt_id OR OLD.service_id <> NEW.service_id
       OR OLD.requires_vet <> NEW.requires_vet OR OLD.resource_type <> NEW.resource_type
       OR OLD.unit_price <> NEW.unit_price OR OLD.duration_minutes <> NEW.duration_minutes
       OR BINARY OLD.service_name <> BINARY NEW.service_name
       OR (OLD.status = 'Completed' AND (NEW.status <> 'Completed'
           OR NOT (OLD.completed_by <=> NEW.completed_by) OR NOT (OLD.completed_at <=> NEW.completed_at))) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CL08 immutable service identity';
    END IF;
    IF NOT (OLD.is_vaccination <=> NEW.is_vaccination) THEN
        IF OLD.is_vaccination IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CL08 immutable classification';
        END IF;
        IF BINARY USER() NOT IN ('pc_cl08_review_1@localhost','pc_cl08_review_1@127.0.0.1')
           OR NOT EXISTS (
               SELECT 1 FROM audit_logs WHERE entity_type = 'appointment_services'
               AND entity_id = OLD.id AND actor_id = 1 AND action = 'CL10_RESOLVE'
               AND JSON_VALUE(details, '$.classification') = NEW.is_vaccination
               AND CHAR_LENGTH(TRIM(JSON_VALUE(details, '$.evidence'))) > 0
               AND CHAR_LENGTH(TRIM(JSON_VALUE(details, '$.reason'))) > 0
           ) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CL10 controlled review required';
        END IF;
    END IF;
END;

-- @procedure cl10_resolve
CREATE PROCEDURE pawcare_v2_cl08_rehearsal.cl10_resolve(
    IN p_id INT UNSIGNED, IN p_value TINYINT UNSIGNED, IN p_evidence TEXT, IN p_reason TEXT
)
SQL SECURITY DEFINER
MODIFIES SQL DATA
BEGIN
    DECLARE actor INT UNSIGNED DEFAULT NULL;
    DECLARE pending_id INT UNSIGNED DEFAULT NULL;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;
    IF @@in_transaction <> 1 OR BINARY USER() NOT IN
       ('pc_cl08_review_1@localhost','pc_cl08_review_1@127.0.0.1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CL10 authenticated review transaction required';
    END IF;
    IF p_value IS NULL OR p_value NOT IN (0,1)
       OR COALESCE(p_evidence,'') NOT REGEXP '[[:alnum:]]'
       OR COALESCE(p_reason,'') NOT REGEXP '[[:alnum:]]' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CL10 evidence and reason required';
    END IF;
    SELECT user_id INTO actor FROM users
        WHERE user_id = 1 AND role = 'admin' AND status = 'active' LOCK IN SHARE MODE;
    IF actor IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CL10 inactive reviewer';
    END IF;
    SELECT id INTO pending_id FROM appointment_services WHERE id = p_id
        AND is_vaccination IS NULL AND (p_value = 0 OR requires_vet = 1) FOR UPDATE;
    IF pending_id IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CL10 not unresolved';
    END IF;
    INSERT INTO audit_logs(actor_id,action,entity_type,entity_id,details)
    VALUES (actor,'CL10_RESOLVE','appointment_services',p_id,
            JSON_OBJECT('classification',p_value,'evidence',p_evidence,'reason',p_reason,'login',USER()));
    UPDATE appointment_services SET is_vaccination = p_value
        WHERE id = p_id AND is_vaccination IS NULL;
    IF ROW_COUNT() <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CL10 stale resolution';
    END IF;
END;

-- @procedure cl09_validate
CREATE PROCEDURE pawcare_v2_cl08_rehearsal.cl09_validate(IN p_record INT UNSIGNED, IN p_item INT UNSIGNED)
SQL SECURITY DEFINER
READS SQL DATA
BEGIN
    DECLARE matched INT UNSIGNED DEFAULT NULL;
    SELECT s.id INTO matched
      FROM appointment_services s JOIN medical_records m ON m.appt_id = s.appt_id
      WHERE s.id = p_item AND m.record_id = p_record AND m.finalised_at IS NULL
        AND s.status = 'Completed' AND s.requires_vet = 1 AND s.is_vaccination = 1
        AND s.completed_by = m.vet_id LOCK IN SHARE MODE;
    IF matched IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CL09 invalid vaccination service or record';
    END IF;
END;

-- @trigger cl09_insert
CREATE TRIGGER pawcare_v2_cl08_rehearsal.cl09_insert
BEFORE INSERT ON pawcare_v2_cl08_rehearsal.vaccinations FOR EACH ROW
BEGIN
    CALL cl09_validate(NEW.record_id, NEW.appointment_service_id);
END;

-- @trigger cl09_update
CREATE TRIGGER pawcare_v2_cl08_rehearsal.cl09_update
BEFORE UPDATE ON pawcare_v2_cl08_rehearsal.vaccinations FOR EACH ROW
BEGIN
    IF OLD.record_id <> NEW.record_id OR OLD.appointment_service_id IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CL09 protected vaccination history';
    END IF;
    CALL cl09_validate(NEW.record_id, NEW.appointment_service_id);
END;

-- @trigger cl09_delete
CREATE TRIGGER pawcare_v2_cl08_rehearsal.cl09_delete
BEFORE DELETE ON pawcare_v2_cl08_rehearsal.vaccinations FOR EACH ROW
BEGIN
    CALL cl09_validate(OLD.record_id, OLD.appointment_service_id);
END;

-- @trigger cl09_record
CREATE TRIGGER pawcare_v2_cl08_rehearsal.cl09_record
BEFORE UPDATE ON pawcare_v2_cl08_rehearsal.medical_records FOR EACH ROW
BEGIN
    IF NEW.appt_id <> OLD.appt_id OR NEW.vet_id <> OLD.vet_id
        OR NEW.record_id <> OLD.record_id OR OLD.finalised_at IS NOT NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CL09 protected medical record';
    END IF;
END;
