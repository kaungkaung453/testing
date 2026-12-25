-- PawCare v2: fresh installation only. Never modifies vet_clinic.
CREATE DATABASE IF NOT EXISTS pawcare_v2 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE pawcare_v2;
SET time_zone = '+07:00';
CREATE TABLE users (
 user_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 full_name VARCHAR(100) NOT NULL,
 email VARCHAR(120) NOT NULL UNIQUE,
 password_hash VARCHAR(255) NOT NULL,
 phone VARCHAR(25),
 role ENUM('customer','vet','admin') NOT NULL DEFAULT 'customer',
 specialization VARCHAR(100),
 status ENUM('active','inactive') NOT NULL DEFAULT 'active',
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
CREATE TABLE pets (
 pet_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 owner_id INT UNSIGNED NOT NULL,
 name VARCHAR(80) NOT NULL,
 species VARCHAR(50) NOT NULL,
 breed VARCHAR(80),
 gender ENUM('Male','Female','Unknown') NOT NULL DEFAULT 'Unknown',
 dob DATE,
 weight_kg DECIMAL(7,2) CHECK(weight_kg > 0),
 notes TEXT,
 is_active BOOLEAN NOT NULL DEFAULT TRUE,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(pet_id,owner_id),
 FOREIGN KEY(owner_id) REFERENCES users(user_id)
) ENGINE=InnoDB;
CREATE TABLE service_resources (
 resource_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(120) NOT NULL,
 resource_type ENUM('vet','bathing','grooming','other') NOT NULL,
 vet_id INT UNSIGNED UNIQUE,
 is_active BOOLEAN NOT NULL DEFAULT TRUE,
 CHECK((resource_type='vet' AND vet_id IS NOT NULL) OR (resource_type<>'vet' AND vet_id IS NULL)),
 FOREIGN KEY(vet_id) REFERENCES users(user_id)
) ENGINE=InnoDB;
CREATE TABLE services (
 service_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(120) NOT NULL,
 category ENUM('Check-up','Vaccination','Bathing','Grooming','Other') NOT NULL,
 description TEXT,
 price DECIMAL(10,2) NOT NULL CHECK(price>=0),
 duration_minutes SMALLINT UNSIGNED NOT NULL CHECK(duration_minutes>0),
 requires_vet BOOLEAN NOT NULL,
 resource_type ENUM('vet','bathing','grooming','other') NOT NULL,
 is_active BOOLEAN NOT NULL DEFAULT TRUE,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 CHECK((requires_vet=1 AND resource_type='vet') OR (requires_vet=0 AND resource_type<>'vet'))
) ENGINE=InnoDB;
CREATE TABLE clinic_settings (
 weekday TINYINT UNSIGNED PRIMARY KEY CHECK(weekday BETWEEN 1 AND 7),
 opens_at TIME NOT NULL,
 closes_at TIME NOT NULL,
 is_open BOOLEAN NOT NULL DEFAULT TRUE,
 CHECK(opens_at<closes_at)
) ENGINE=InnoDB;
CREATE TABLE vet_schedules (
 schedule_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 vet_id INT UNSIGNED NOT NULL,
 start_at DATETIME NOT NULL,
 end_at DATETIME NOT NULL,
 CHECK(start_at<end_at),
 INDEX(vet_id,start_at,end_at),
 FOREIGN KEY(vet_id) REFERENCES users(user_id)
) ENGINE=InnoDB;
CREATE TABLE appointments (
 appt_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 customer_id INT UNSIGNED NOT NULL,
 pet_id INT UNSIGNED NOT NULL,
 preferred_vet_id INT UNSIGNED,
 vet_id INT UNSIGNED,
 start_at DATETIME NOT NULL,
 end_at DATETIME NOT NULL,
 status ENUM('Pending','Confirmed','Checked in','In progress','Completed','Cancelled','No-show') NOT NULL DEFAULT 'Pending',
 customer_notes TEXT,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 CHECK(start_at<end_at),
 INDEX(pet_id,start_at,end_at),
 FOREIGN KEY(pet_id,customer_id) REFERENCES pets(pet_id,owner_id),
 FOREIGN KEY(customer_id) REFERENCES users(user_id),
 FOREIGN KEY(preferred_vet_id) REFERENCES users(user_id),
 FOREIGN KEY(vet_id) REFERENCES users(user_id)
) ENGINE=InnoDB;
CREATE TABLE appointment_services (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 appt_id INT UNSIGNED NOT NULL,
 service_id INT UNSIGNED NOT NULL,
 service_name VARCHAR(120) NOT NULL,
 unit_price DECIMAL(10,2) NOT NULL CHECK(unit_price>=0),
 duration_minutes SMALLINT UNSIGNED NOT NULL CHECK(duration_minutes>0),
 requires_vet BOOLEAN NOT NULL,
 resource_type ENUM('vet','bathing','grooming','other') NOT NULL,
 start_at DATETIME NOT NULL,
 end_at DATETIME NOT NULL,
 status ENUM('Pending','In progress','Completed','Cancelled') NOT NULL DEFAULT 'Pending',
 completed_by INT UNSIGNED,
 completed_at DATETIME,
 cancellation_reason TEXT,
 CHECK(start_at<end_at),
 CHECK(TIMESTAMPDIFF(MINUTE,start_at,end_at)=duration_minutes),
 CHECK((requires_vet=1 AND resource_type='vet') OR (requires_vet=0 AND resource_type<>'vet')),
 CHECK(status<>'Completed' OR (completed_by IS NOT NULL AND completed_at IS NOT NULL)),
 CHECK(status<>'Cancelled' OR cancellation_reason IS NOT NULL),
 UNIQUE(appt_id,service_id),
 UNIQUE(id,appt_id),
 FOREIGN KEY(appt_id) REFERENCES appointments(appt_id),
 FOREIGN KEY(service_id) REFERENCES services(service_id),
 FOREIGN KEY(completed_by) REFERENCES users(user_id)
) ENGINE=InnoDB;
CREATE TABLE resource_reservations (
 reservation_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 appointment_service_id INT UNSIGNED NOT NULL,
 resource_id INT UNSIGNED NOT NULL,
 start_at DATETIME NOT NULL,
 end_at DATETIME NOT NULL,
 released_at DATETIME,
 active_service_id INT UNSIGNED AS (IF(released_at IS NULL,appointment_service_id,NULL)) PERSISTENT,
 UNIQUE(active_service_id),
 CHECK(start_at<end_at),
 INDEX(resource_id,released_at,start_at,end_at),
 FOREIGN KEY(appointment_service_id) REFERENCES appointment_services(id),
 FOREIGN KEY(resource_id) REFERENCES service_resources(resource_id)
) ENGINE=InnoDB;
CREATE TABLE appointment_status_history (
 history_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 appt_id INT UNSIGNED NOT NULL,
 old_status ENUM('Pending','Confirmed','Checked in','In progress','Completed','Cancelled','No-show'),
 new_status ENUM('Pending','Confirmed','Checked in','In progress','Completed','Cancelled','No-show') NOT NULL,
 changed_by INT UNSIGNED,
 reason TEXT,
 changed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(appt_id) REFERENCES appointments(appt_id),
 FOREIGN KEY(changed_by) REFERENCES users(user_id)
) ENGINE=InnoDB;
CREATE TABLE medical_records (
 record_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 appt_id INT UNSIGNED NOT NULL UNIQUE,
 vet_id INT UNSIGNED NOT NULL,
 exam_date DATE NOT NULL,
 weight_kg DECIMAL(7,2) CHECK(weight_kg>0),
 temperature_c DECIMAL(4,1),
 heart_rate SMALLINT UNSIGNED,
 respiratory_rate SMALLINT UNSIGNED,
 symptoms TEXT,
 diagnosis TEXT NOT NULL,
 treatment TEXT NOT NULL,
 clinical_notes TEXT,
 finalised_at DATETIME,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(appt_id) REFERENCES appointments(appt_id),
 FOREIGN KEY(vet_id) REFERENCES users(user_id)
) ENGINE=InnoDB;
CREATE TABLE prescriptions (
 prescription_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 record_id INT UNSIGNED NOT NULL,
 medication_name VARCHAR(150) NOT NULL,
 dosage VARCHAR(120) NOT NULL,
 frequency VARCHAR(120) NOT NULL,
 duration VARCHAR(120) NOT NULL,
 instructions TEXT,
 FOREIGN KEY(record_id) REFERENCES medical_records(record_id)
) ENGINE=InnoDB;
CREATE TABLE vaccinations (
 vaccination_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 record_id INT UNSIGNED NOT NULL,
 vaccine_name VARCHAR(120) NOT NULL,
 administered_at DATE NOT NULL,
 next_due_date DATE,
 CHECK(next_due_date IS NULL OR next_due_date>administered_at),
 INDEX(next_due_date),
 FOREIGN KEY(record_id) REFERENCES medical_records(record_id)
) ENGINE=InnoDB;
CREATE TABLE medical_record_amendments (
 amendment_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 record_id INT UNSIGNED NOT NULL,
 amended_by INT UNSIGNED NOT NULL,
 reason TEXT NOT NULL,
 amendment_text TEXT NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(record_id) REFERENCES medical_records(record_id),
 FOREIGN KEY(amended_by) REFERENCES users(user_id)
) ENGINE=InnoDB;
CREATE TABLE invoices (
 invoice_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 appt_id INT UNSIGNED NOT NULL UNIQUE,
 admin_id INT UNSIGNED,
 total_amount DECIMAL(12,2) NOT NULL DEFAULT 0 CHECK(total_amount>=0),
 payment_status ENUM('Unpaid','Paid','Void') NOT NULL DEFAULT 'Unpaid',
 issued_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(invoice_id,appt_id),
 FOREIGN KEY(appt_id) REFERENCES appointments(appt_id),
 FOREIGN KEY(admin_id) REFERENCES users(user_id)
) ENGINE=InnoDB;
CREATE TABLE invoice_items (
 item_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 invoice_id INT UNSIGNED NOT NULL,
 appt_id INT UNSIGNED NOT NULL,
 appointment_service_id INT UNSIGNED NOT NULL UNIQUE,
 description VARCHAR(150) NOT NULL,
 quantity INT UNSIGNED NOT NULL DEFAULT 1 CHECK(quantity=1),
 unit_price DECIMAL(10,2) NOT NULL CHECK(unit_price>=0),
 line_total DECIMAL(12,2) AS (quantity*unit_price) PERSISTENT,
 FOREIGN KEY(invoice_id,appt_id) REFERENCES invoices(invoice_id,appt_id),
 FOREIGN KEY(appointment_service_id,appt_id) REFERENCES appointment_services(id,appt_id)
) ENGINE=InnoDB;
CREATE TABLE payments (
 payment_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 invoice_id INT UNSIGNED NOT NULL UNIQUE,
 recorded_by INT UNSIGNED NOT NULL,
 amount DECIMAL(12,2) NOT NULL CHECK(amount>=0),
 method ENUM('Cash','Bank Transfer') NOT NULL,
 reference_no VARCHAR(120),
 paid_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(invoice_id) REFERENCES invoices(invoice_id),
 FOREIGN KEY(recorded_by) REFERENCES users(user_id)
) ENGINE=InnoDB;
CREATE TABLE audit_logs (
 audit_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 actor_id INT UNSIGNED,
 action VARCHAR(80) NOT NULL,
 entity_type VARCHAR(80) NOT NULL,
 entity_id BIGINT UNSIGNED,
 details TEXT,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX(entity_type,entity_id),
 FOREIGN KEY(actor_id) REFERENCES users(user_id)
) ENGINE=InnoDB;
