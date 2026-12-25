-- Fresh empty pawcare_v2 only. Demo accounts: password. Never writes vet_clinic.

USE pawcare_v2;

SET time_zone = '+07:00';

START TRANSACTION;

INSERT INTO users (user_id,full_name,email,password_hash,phone,role,specialization) VALUES
(1,'Clinic Manager','admin@vetclinic.local','$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi','0901000001','admin',NULL),
(2,'Dr. Minh Tran','vet1@vetclinic.local','$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi','0901000002','vet','General Veterinary Medicine'),
(3,'Dr. Lan Nguyen','vet2@vetclinic.local','$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi','0901000003','vet','Surgery & Vaccination'),
(4,'Thiha Thu','customer@vetclinic.local','$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi','0901000004','customer',NULL),
(5,'Dr. An Le','vet3@vetclinic.local','$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',NULL,'vet','Preventive Care'),
(6,'Mai Nguyen','customer2@vetclinic.local','$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',NULL,'customer',NULL),
(7,'Alex Chen','customer3@vetclinic.local','$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',NULL,'customer',NULL),
(8,'Linh Pham','customer4@vetclinic.local','$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',NULL,'customer',NULL),
(9,'Sam Taylor','customer5@vetclinic.local','$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',NULL,'customer',NULL);

INSERT INTO pets (pet_id,owner_id,name,species,breed,gender,dob,weight_kg,notes) VALUES
(1,4,'Milo','Dog','Golden Retriever','Male','2024-03-15',18.5,NULL),
(2,4,'Luna','Cat','British Shorthair','Female','2025-01-10',4.2,NULL),
(3,4,'Ball Lay','Dog','Dragonial','Unknown','1988-12-12',120,'Fictional demonstration pet'),
(4,6,'Bella','Dog','Poodle','Female','2023-04-01',6,NULL),
(5,6,'Coco','Cat','Domestic Shorthair','Male','2024-06-01',4,NULL),
(6,7,'Max','Dog','Labrador','Male','2022-02-01',28,NULL),
(7,7,'Snow','Rabbit','Lop','Female','2025-03-01',2,NULL),
(8,8,'Nala','Cat','Persian','Female','2024-05-01',4.5,NULL),
(9,9,'Rocky','Dog','Beagle','Male','2023-08-01',12,NULL),
(10,9,'Oreo','Cat','Domestic Shorthair','Male','2025-01-01',3.5,NULL);

INSERT INTO services (service_id,name,category,price,duration_minutes,requires_vet,resource_type) VALUES
(1,'General Health Check-up','Check-up',15,30,1,'vet'),
(2,'Core Vaccination (5-in-1 / Rabies)','Vaccination',25,15,1,'vet'),
(3,'Medicated Pet Bathing','Bathing',12,30,0,'bathing'),
(4,'Full Grooming & Nail Trim','Grooming',22,60,0,'grooming'),
(5,'Follow-up Examination','Check-up',10,20,1,'vet'),
(6,'Wellness Consultation','Check-up',20,30,1,'vet'),
(7,'Basic Bathing','Bathing',10,30,0,'bathing'),
(8,'Nail Trim','Grooming',8,15,0,'grooming');

INSERT INTO service_resources (resource_id,name,resource_type,vet_id) VALUES
(1,'Dr. Minh Tran','vet',2),
(2,'Dr. Lan Nguyen','vet',3),
(3,'Dr. An Le','vet',5),
(4,'Bathing station 1','bathing',NULL),
(5,'Bathing station 2','bathing',NULL),
(6,'Grooming station 1','grooming',NULL),
(7,'Grooming station 2','grooming',NULL);

INSERT INTO clinic_settings (weekday,opens_at,closes_at,is_open) VALUES
(1,'08:00:00','17:00:00',1),
(2,'08:00:00','17:00:00',1),
(3,'08:00:00','17:00:00',1),
(4,'08:00:00','17:00:00',1),
(5,'08:00:00','17:00:00',1),
(6,'08:00:00','17:00:00',1),
(7,'08:00:00','17:00:00',0);

INSERT INTO vet_schedules (vet_id,start_at,end_at) VALUES
(2,'2026-12-21 08:00:00','2026-12-21 17:00:00'),
(2,'2026-12-22 08:00:00','2026-12-22 17:00:00'),
(2,'2026-12-23 08:00:00','2026-12-23 17:00:00'),
(2,'2026-12-24 08:00:00','2026-12-24 17:00:00'),
(2,'2026-12-25 08:00:00','2026-12-25 17:00:00'),
(2,'2026-12-26 08:00:00','2026-12-26 17:00:00'),
(3,'2026-12-21 08:00:00','2026-12-21 17:00:00'),
(3,'2026-12-22 08:00:00','2026-12-22 17:00:00'),
(3,'2026-12-23 08:00:00','2026-12-23 17:00:00'),
(3,'2026-12-24 08:00:00','2026-12-24 17:00:00'),
(3,'2026-12-25 08:00:00','2026-12-25 17:00:00'),
(3,'2026-12-26 08:00:00','2026-12-26 17:00:00'),
(5,'2026-12-21 08:00:00','2026-12-21 17:00:00'),
(5,'2026-12-22 08:00:00','2026-12-22 17:00:00'),
(5,'2026-12-23 08:00:00','2026-12-23 17:00:00'),
(5,'2026-12-24 08:00:00','2026-12-24 17:00:00'),
(5,'2026-12-25 08:00:00','2026-12-25 17:00:00'),
(5,'2026-12-26 08:00:00','2026-12-26 17:00:00');

INSERT INTO appointments (appt_id,customer_id,pet_id,preferred_vet_id,vet_id,start_at,end_at,status,customer_notes,created_at) VALUES
(1,4,1,2,2,'2026-12-21 09:00:00','2026-12-21 10:45:00','Completed','Demonstration booking','2026-12-20 09:00:00'),
(2,4,2,2,2,'2026-12-21 11:00:00','2026-12-21 11:15:00','Completed','Demonstration booking','2026-12-20 11:00:00'),
(3,4,3,NULL,NULL,'2026-12-21 13:00:00','2026-12-21 13:30:00','Completed','Demonstration booking','2026-12-20 13:00:00'),
(4,6,4,NULL,NULL,'2026-12-22 09:00:00','2026-12-22 10:00:00','Completed','Demonstration booking','2026-12-21 09:00:00'),
(5,6,5,2,2,'2026-12-22 11:00:00','2026-12-22 11:30:00','Completed','Demonstration booking','2026-12-21 11:00:00'),
(6,7,6,2,2,'2026-12-22 13:00:00','2026-12-22 13:30:00','Completed','Demonstration booking','2026-12-21 13:00:00'),
(7,7,7,NULL,NULL,'2026-12-23 09:00:00','2026-12-23 09:30:00','Cancelled','Demonstration booking','2026-12-22 09:00:00'),
(8,8,8,NULL,NULL,'2026-12-23 11:00:00','2026-12-23 12:00:00','No-show','Demonstration booking','2026-12-22 11:00:00'),
(9,9,9,2,2,'2026-12-23 13:00:00','2026-12-23 13:30:00','Completed','Demonstration booking','2026-12-22 13:00:00'),
(10,9,10,NULL,NULL,'2026-12-24 09:00:00','2026-12-24 09:30:00','Confirmed','Demonstration booking','2026-12-23 09:00:00'),
(11,4,1,NULL,NULL,'2026-12-24 11:00:00','2026-12-24 12:00:00','Pending','Demonstration booking','2026-12-23 11:00:00'),
(12,4,2,2,2,'2026-12-24 13:00:00','2026-12-24 13:30:00','Confirmed','Demonstration booking','2026-12-23 13:00:00'),
(13,4,3,NULL,NULL,'2026-12-25 09:00:00','2026-12-25 09:30:00','Pending','Demonstration booking','2026-12-24 09:00:00'),
(14,6,4,NULL,NULL,'2026-12-25 11:00:00','2026-12-25 12:00:00','Confirmed','Demonstration booking','2026-12-24 11:00:00'),
(15,6,5,2,NULL,'2026-12-25 13:00:00','2026-12-25 13:30:00','Pending','Demonstration booking','2026-12-24 13:00:00');

INSERT INTO appointment_services (id,appt_id,service_id,service_name,unit_price,duration_minutes,requires_vet,resource_type,start_at,end_at,status,completed_by,completed_at,cancellation_reason) VALUES
(1,1,1,'General Health Check-up',15,30,1,'vet','2026-12-21 09:00:00','2026-12-21 09:30:00','Completed',2,'2026-12-21 09:30:00',NULL),
(2,1,2,'Core Vaccination (5-in-1 / Rabies)',25,15,1,'vet','2026-12-21 09:30:00','2026-12-21 09:45:00','Completed',2,'2026-12-21 09:45:00',NULL),
(3,1,4,'Full Grooming & Nail Trim',22,60,0,'grooming','2026-12-21 09:45:00','2026-12-21 10:45:00','Completed',1,'2026-12-21 10:45:00',NULL),
(4,2,2,'Core Vaccination (5-in-1 / Rabies)',25,15,1,'vet','2026-12-21 11:00:00','2026-12-21 11:15:00','Completed',2,'2026-12-21 11:15:00',NULL),
(5,3,3,'Medicated Pet Bathing',12,30,0,'bathing','2026-12-21 13:00:00','2026-12-21 13:30:00','Completed',1,'2026-12-21 13:30:00',NULL),
(6,4,4,'Full Grooming & Nail Trim',22,60,0,'grooming','2026-12-22 09:00:00','2026-12-22 10:00:00','Completed',1,'2026-12-22 10:00:00',NULL),
(7,5,1,'General Health Check-up',15,30,1,'vet','2026-12-22 11:00:00','2026-12-22 11:30:00','Completed',2,'2026-12-22 11:30:00',NULL),
(8,6,1,'General Health Check-up',15,30,1,'vet','2026-12-22 13:00:00','2026-12-22 13:30:00','Completed',2,'2026-12-22 13:30:00',NULL),
(9,7,3,'Medicated Pet Bathing',12,30,0,'bathing','2026-12-23 09:00:00','2026-12-23 09:30:00','Cancelled',NULL,NULL,'Appointment cancelled'),
(10,8,4,'Full Grooming & Nail Trim',22,60,0,'grooming','2026-12-23 11:00:00','2026-12-23 12:00:00','Cancelled',NULL,NULL,'Appointment no-show'),
(11,9,1,'General Health Check-up',15,30,1,'vet','2026-12-23 13:00:00','2026-12-23 13:30:00','Completed',2,'2026-12-23 13:30:00',NULL),
(12,10,3,'Medicated Pet Bathing',12,30,0,'bathing','2026-12-24 09:00:00','2026-12-24 09:30:00','Pending',NULL,NULL,NULL),
(13,11,4,'Full Grooming & Nail Trim',22,60,0,'grooming','2026-12-24 11:00:00','2026-12-24 12:00:00','Pending',NULL,NULL,NULL),
(14,12,1,'General Health Check-up',15,30,1,'vet','2026-12-24 13:00:00','2026-12-24 13:30:00','Pending',NULL,NULL,NULL),
(15,13,3,'Medicated Pet Bathing',12,30,0,'bathing','2026-12-25 09:00:00','2026-12-25 09:30:00','Pending',NULL,NULL,NULL),
(16,14,4,'Full Grooming & Nail Trim',22,60,0,'grooming','2026-12-25 11:00:00','2026-12-25 12:00:00','Pending',NULL,NULL,NULL),
(17,15,1,'General Health Check-up',15,30,1,'vet','2026-12-25 13:00:00','2026-12-25 13:30:00','Pending',NULL,NULL,NULL);

INSERT INTO resource_reservations (appointment_service_id,resource_id,start_at,end_at,released_at) VALUES
(1,1,'2026-12-21 09:00:00','2026-12-21 09:30:00','2026-12-21 10:45:00'),
(2,1,'2026-12-21 09:30:00','2026-12-21 09:45:00','2026-12-21 10:45:00'),
(3,6,'2026-12-21 09:45:00','2026-12-21 10:45:00','2026-12-21 10:45:00'),
(4,1,'2026-12-21 11:00:00','2026-12-21 11:15:00','2026-12-21 11:15:00'),
(5,4,'2026-12-21 13:00:00','2026-12-21 13:30:00','2026-12-21 13:30:00'),
(6,6,'2026-12-22 09:00:00','2026-12-22 10:00:00','2026-12-22 10:00:00'),
(7,1,'2026-12-22 11:00:00','2026-12-22 11:30:00','2026-12-22 11:30:00'),
(8,1,'2026-12-22 13:00:00','2026-12-22 13:30:00','2026-12-22 13:30:00'),
(9,4,'2026-12-23 09:00:00','2026-12-23 09:30:00','2026-12-23 09:30:00'),
(10,6,'2026-12-23 11:00:00','2026-12-23 12:00:00','2026-12-23 12:00:00'),
(11,1,'2026-12-23 13:00:00','2026-12-23 13:30:00','2026-12-23 13:30:00'),
(12,4,'2026-12-24 09:00:00','2026-12-24 09:30:00',NULL),
(13,6,'2026-12-24 11:00:00','2026-12-24 12:00:00',NULL),
(14,1,'2026-12-24 13:00:00','2026-12-24 13:30:00',NULL),
(15,4,'2026-12-25 09:00:00','2026-12-25 09:30:00',NULL),
(16,6,'2026-12-25 11:00:00','2026-12-25 12:00:00',NULL),
(17,1,'2026-12-25 13:00:00','2026-12-25 13:30:00',NULL);

INSERT INTO appointment_status_history (appt_id,old_status,new_status,changed_by,changed_at) VALUES
(1,NULL,'Pending',4,'2026-12-20 09:00:00'),
(1,'Pending','Confirmed',1,'2026-12-21 07:00:00'),
(1,'Confirmed','Checked in',1,'2026-12-21 09:00:00'),
(1,'Checked in','In progress',1,'2026-12-21 09:00:00'),
(1,'In progress','Completed',1,'2026-12-21 10:45:00'),
(2,NULL,'Pending',4,'2026-12-20 11:00:00'),
(2,'Pending','Confirmed',1,'2026-12-21 09:00:00'),
(2,'Confirmed','Checked in',1,'2026-12-21 11:00:00'),
(2,'Checked in','In progress',1,'2026-12-21 11:00:00'),
(2,'In progress','Completed',1,'2026-12-21 11:15:00'),
(3,NULL,'Pending',4,'2026-12-20 13:00:00'),
(3,'Pending','Confirmed',1,'2026-12-21 11:00:00'),
(3,'Confirmed','Checked in',1,'2026-12-21 13:00:00'),
(3,'Checked in','In progress',1,'2026-12-21 13:00:00'),
(3,'In progress','Completed',1,'2026-12-21 13:30:00'),
(4,NULL,'Pending',6,'2026-12-21 09:00:00'),
(4,'Pending','Confirmed',1,'2026-12-22 07:00:00'),
(4,'Confirmed','Checked in',1,'2026-12-22 09:00:00'),
(4,'Checked in','In progress',1,'2026-12-22 09:00:00'),
(4,'In progress','Completed',1,'2026-12-22 10:00:00'),
(5,NULL,'Pending',6,'2026-12-21 11:00:00'),
(5,'Pending','Confirmed',1,'2026-12-22 09:00:00'),
(5,'Confirmed','Checked in',1,'2026-12-22 11:00:00'),
(5,'Checked in','In progress',1,'2026-12-22 11:00:00'),
(5,'In progress','Completed',1,'2026-12-22 11:30:00'),
(6,NULL,'Pending',7,'2026-12-21 13:00:00'),
(6,'Pending','Confirmed',1,'2026-12-22 11:00:00'),
(6,'Confirmed','Checked in',1,'2026-12-22 13:00:00'),
(6,'Checked in','In progress',1,'2026-12-22 13:00:00'),
(6,'In progress','Completed',1,'2026-12-22 13:30:00'),
(7,NULL,'Pending',7,'2026-12-22 09:00:00'),
(7,'Pending','Cancelled',1,'2026-12-23 07:00:00'),
(8,NULL,'Pending',8,'2026-12-22 11:00:00'),
(8,'Pending','Confirmed',1,'2026-12-23 09:00:00'),
(8,'Confirmed','No-show',1,'2026-12-23 12:00:00'),
(9,NULL,'Pending',9,'2026-12-22 13:00:00'),
(9,'Pending','Confirmed',1,'2026-12-23 11:00:00'),
(9,'Confirmed','Checked in',1,'2026-12-23 13:00:00'),
(9,'Checked in','In progress',1,'2026-12-23 13:00:00'),
(9,'In progress','Completed',1,'2026-12-23 13:30:00'),
(10,NULL,'Pending',9,'2026-12-23 09:00:00'),
(10,'Pending','Confirmed',1,'2026-12-24 07:00:00'),
(11,NULL,'Pending',4,'2026-12-23 11:00:00'),
(12,NULL,'Pending',4,'2026-12-23 13:00:00'),
(12,'Pending','Confirmed',1,'2026-12-24 11:00:00'),
(13,NULL,'Pending',4,'2026-12-24 09:00:00'),
(14,NULL,'Pending',6,'2026-12-24 11:00:00'),
(14,'Pending','Confirmed',1,'2026-12-25 09:00:00'),
(15,NULL,'Pending',6,'2026-12-24 13:00:00');

INSERT INTO medical_records (record_id,appt_id,vet_id,exam_date,diagnosis,treatment,finalised_at) VALUES
(1,1,2,'2026-12-21','Routine demonstration examination','No treatment recorded; fictional sample','2026-12-21 10:45:00'),
(2,2,2,'2026-12-21','Routine demonstration examination','No treatment recorded; fictional sample','2026-12-21 11:15:00'),
(3,5,2,'2026-12-22','Routine demonstration examination','No treatment recorded; fictional sample','2026-12-22 11:30:00'),
(4,6,2,'2026-12-22','Routine demonstration examination','No treatment recorded; fictional sample','2026-12-22 13:30:00'),
(5,9,2,'2026-12-23','Routine demonstration examination','No treatment recorded; fictional sample','2026-12-23 13:30:00');

INSERT INTO vaccinations (record_id,vaccine_name,administered_at,next_due_date) VALUES
(1,'Demo vaccine','2026-12-21','2027-12-21'),
(2,'Demo vaccine','2026-12-21','2027-12-21');

INSERT INTO invoices (invoice_id,appt_id,admin_id,total_amount,payment_status,issued_at) VALUES
(1,1,1,62,'Unpaid','2026-12-21 10:45:00'),
(2,2,1,25,'Paid','2026-12-21 11:15:00'),
(3,3,1,12,'Unpaid','2026-12-21 13:30:00'),
(4,4,1,22,'Paid','2026-12-22 10:00:00'),
(5,5,1,15,'Unpaid','2026-12-22 11:30:00'),
(6,6,1,15,'Paid','2026-12-22 13:30:00'),
(7,9,1,15,'Unpaid','2026-12-23 13:30:00');

INSERT INTO invoice_items (invoice_id,appt_id,appointment_service_id,description,unit_price) VALUES
(1,1,1,'General Health Check-up',15),
(1,1,2,'Core Vaccination (5-in-1 / Rabies)',25),
(1,1,3,'Full Grooming & Nail Trim',22),
(2,2,4,'Core Vaccination (5-in-1 / Rabies)',25),
(3,3,5,'Medicated Pet Bathing',12),
(4,4,6,'Full Grooming & Nail Trim',22),
(5,5,7,'General Health Check-up',15),
(6,6,8,'General Health Check-up',15),
(7,9,11,'General Health Check-up',15);

INSERT INTO payments (invoice_id,recorded_by,amount,method,paid_at) VALUES
(2,1,25,'Cash','2026-12-21 11:15:00'),
(4,1,22,'Cash','2026-12-22 10:00:00'),
(6,1,15,'Cash','2026-12-22 13:30:00');

COMMIT;

SELECT COUNT(*) AS total_users FROM pawcare_v2.users;

SELECT COUNT(*) AS total_appointments FROM pawcare_v2.appointments;
