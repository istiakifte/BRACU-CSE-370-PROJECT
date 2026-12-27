-- Test data only. Run once, right after schema.sql. Password for every account: password123
USE bracu_sics;

INSERT INTO ADMIN (admin_id, name, access_level, username, password_hash) VALUES
(1, 'Test Admin', 'SUPER', 'admin', '$2y$10$jBXQAtSWx1TE8w/wY5YL7eGmlp9rfAIMVfO/KHlufuKXqozuxVbjS');

INSERT INTO DEPARTMENT (dept_id, dept_name) VALUES
(1, 'Computer Science and Engineering'), (2, 'Registrar Office'), (3, 'Accounts');
INSERT INTO DEPARTMENT (dept_name) VALUES ('IT');

INSERT INTO `USER` (user_id, bracu_id, email, name, password_hash, role, dept_id, admin_id) VALUES
(1, '00000001', 'student1@example.com', 'Test Student', '$2y$10$jBXQAtSWx1TE8w/wY5YL7eGmlp9rfAIMVfO/KHlufuKXqozuxVbjS', 'STUDENT', 1, NULL),
(2, '00000002', 'student2@example.com', 'Second Student', '$2y$10$jBXQAtSWx1TE8w/wY5YL7eGmlp9rfAIMVfO/KHlufuKXqozuxVbjS', 'STUDENT', 1, NULL),
(3, 'STAFF001', 'staff1@example.com', 'Test Staff', '$2y$10$jBXQAtSWx1TE8w/wY5YL7eGmlp9rfAIMVfO/KHlufuKXqozuxVbjS', 'SIC_STAFF', 2, 1);

INSERT INTO SIC_STAFF (user_id, designation) VALUES (3, 'Front Desk Officer');

INSERT INTO STUDENT (user_id, program, batch, semester, cgpa, enrollment_year, phone) VALUES
(1, 'CSE', '63', 'Fall 2026', 3.50, 2024, '01000000001'),
(2, 'CSE', '63', 'Fall 2026', 3.20, 2024, '01000000002');

INSERT INTO NOTICE (title, content, staff_id) VALUES
('Advising week', 'Advising starts next week.', 3),
('SIC hours', 'The help desk is open 9 AM to 5 PM.', 3);

INSERT INTO TICKET (subject, description, status, created_at, student_id, dept_id, managed_by) VALUES
('Wifi problem', 'Wifi is not working in the library.', 'Pending', NOW() - INTERVAL 10 DAY, 1, 1, NULL),
('Payment not shown', 'My payment is missing.', 'Processing', NOW() - INTERVAL 2 DAY, 1, 3, 3),
('ID card issue', 'My ID card does not scan.', 'Pending', NOW(), 2, 2, NULL);

INSERT INTO SERVICE_REQUEST (request_type, student_id) VALUES ('Transcript', 1), ('Certificate', 2);

INSERT INTO LOST_FOUND_ITEM (item_name, description, location, reported_date, staff_id) VALUES
('Calculator', 'Black scientific calculator', 'Library', CURDATE(), 3);

INSERT INTO MENU_ITEM (item_name, price, quantity_available, staff_id) VALUES
('Singara', 10.00, 50, 3), ('Tea', 15.00, 100, 3);

INSERT INTO ROOM (room_id, capacity) VALUES ('UB20101', 40), ('UB20102', 35), ('UB30201', 45);

INSERT INTO CLASS_SCHEDULE (day_of_week, start_time, end_time, room_id) VALUES
('Sunday', '08:00', '09:20', 'UB20101'),
('Wednesday', '14:00', '15:20', 'UB20102');

INSERT INTO CAN_ACCESS (student_id, room_id) VALUES (1, 'UB20101'), (1, 'UB20102');
