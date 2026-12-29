-- BRACU SIC Portal (CSE370) : database schema for MariaDB / XAMPP
-- WARNING: running this again deletes all data in these tables.
CREATE DATABASE IF NOT EXISTS bracu_sics CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
USE bracu_sics;

DROP VIEW IF EXISTS v_ticket_details;
DROP VIEW IF EXISTS Student_Overdue_Tickets;
DROP TABLE IF EXISTS `CAN_ACCESS`;
DROP TABLE IF EXISTS `TICKET_LOG`;
DROP TABLE IF EXISTS `TICKET`;
DROP TABLE IF EXISTS `CLASS_SCHEDULE`;
DROP TABLE IF EXISTS `ROOM`;
DROP TABLE IF EXISTS `ORDERS`;
DROP TABLE IF EXISTS `MENU_ITEM`;
DROP TABLE IF EXISTS `SERVICE_REQUEST`;
DROP TABLE IF EXISTS `LOST_FOUND_ITEM`;
DROP TABLE IF EXISTS `NOTICE`;
DROP TABLE IF EXISTS `NOTIFICATION`;
DROP TABLE IF EXISTS `STUDENT`;
DROP TABLE IF EXISTS `SIC_STAFF`;
DROP TABLE IF EXISTS `USER`;
DROP TABLE IF EXISTS `DEPARTMENT`;
DROP TABLE IF EXISTS `ADMIN`;

CREATE TABLE `ADMIN` (
    admin_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    access_level VARCHAR(30) NOT NULL,
    username VARCHAR(50) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL
) ENGINE=InnoDB;

CREATE TABLE `DEPARTMENT` (
    dept_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    dept_name VARCHAR(100) NOT NULL UNIQUE
) ENGINE=InnoDB;

CREATE TABLE `USER` (
    user_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    bracu_id VARCHAR(20) NOT NULL UNIQUE,
    email VARCHAR(100) NOT NULL UNIQUE,
    name VARCHAR(100) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('STUDENT','SIC_STAFF') NOT NULL,
    dept_id INT UNSIGNED NULL,
    admin_id INT UNSIGNED NULL,
    FOREIGN KEY (dept_id) REFERENCES `DEPARTMENT`(dept_id) ON DELETE SET NULL,
    FOREIGN KEY (admin_id) REFERENCES `ADMIN`(admin_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE `SIC_STAFF` (
    user_id INT UNSIGNED PRIMARY KEY,
    designation VARCHAR(60) NOT NULL,
    FOREIGN KEY (user_id) REFERENCES `USER`(user_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE `STUDENT` (
    user_id INT UNSIGNED PRIMARY KEY,
    program VARCHAR(60) NOT NULL,
    batch VARCHAR(20),
    semester VARCHAR(20),
    cgpa DECIMAL(3,2) CHECK (cgpa BETWEEN 0 AND 4),
    enrollment_year YEAR,
    phone VARCHAR(20),
    FOREIGN KEY (user_id) REFERENCES `USER`(user_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE `NOTIFICATION` (
    notif_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    message VARCHAR(255) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    user_id INT UNSIGNED NOT NULL,
    FOREIGN KEY (user_id) REFERENCES `USER`(user_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE `NOTICE` (
    notice_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(150) NOT NULL,
    content TEXT NOT NULL,
    posted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    staff_id INT UNSIGNED NOT NULL,
    FOREIGN KEY (staff_id) REFERENCES `SIC_STAFF`(user_id)
) ENGINE=InnoDB;

CREATE TABLE `LOST_FOUND_ITEM` (
    item_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    item_name VARCHAR(100) NOT NULL,
    description TEXT,
    location VARCHAR(100),
    reported_date DATE NOT NULL,
    item_status ENUM('Lost','Found','Claimed') NOT NULL DEFAULT 'Found',
    staff_id INT UNSIGNED NOT NULL,
    FOREIGN KEY (staff_id) REFERENCES `SIC_STAFF`(user_id)
) ENGINE=InnoDB;

CREATE TABLE `SERVICE_REQUEST` (
    request_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    request_type VARCHAR(60) NOT NULL,
    status ENUM('Pending','Processing','Ready','Completed','Rejected') NOT NULL DEFAULT 'Pending',
    requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    staff_id INT UNSIGNED NULL,
    student_id INT UNSIGNED NOT NULL,
    FOREIGN KEY (staff_id) REFERENCES `SIC_STAFF`(user_id) ON DELETE SET NULL,
    FOREIGN KEY (student_id) REFERENCES `STUDENT`(user_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE `MENU_ITEM` (
    item_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    item_name VARCHAR(100) NOT NULL,
    price DECIMAL(8,2) NOT NULL CHECK (price >= 0),
    quantity_available INT UNSIGNED NOT NULL DEFAULT 0,
    staff_id INT UNSIGNED NULL,
    FOREIGN KEY (staff_id) REFERENCES `SIC_STAFF`(user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE `ORDERS` (
    order_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id INT UNSIGNED NOT NULL,
    item_id INT UNSIGNED NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    order_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (student_id) REFERENCES `STUDENT`(user_id) ON DELETE CASCADE,
    FOREIGN KEY (item_id) REFERENCES `MENU_ITEM`(item_id)
) ENGINE=InnoDB;

CREATE TABLE `ROOM` (
    room_id VARCHAR(15) PRIMARY KEY,
    capacity INT UNSIGNED NOT NULL
) ENGINE=InnoDB;

CREATE TABLE `CLASS_SCHEDULE` (
    schedule_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    day_of_week ENUM('Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday') NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    room_id VARCHAR(15) NOT NULL,
    source ENUM('USIS','MANUAL') NOT NULL DEFAULT 'USIS',
    CHECK (end_time > start_time),
    FOREIGN KEY (room_id) REFERENCES `ROOM`(room_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE `CAN_ACCESS` (
    student_id INT UNSIGNED NOT NULL,
    room_id VARCHAR(15) NOT NULL,
    PRIMARY KEY (student_id, room_id),
    FOREIGN KEY (student_id) REFERENCES `STUDENT`(user_id) ON DELETE CASCADE,
    FOREIGN KEY (room_id) REFERENCES `ROOM`(room_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE `TICKET` (
    ticket_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    subject VARCHAR(150) NOT NULL,
    description TEXT NOT NULL,
    status ENUM('Pending','Processing','Solved') NOT NULL DEFAULT 'Pending',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    resolved_at DATETIME NULL,
    student_id INT UNSIGNED NOT NULL,
    dept_id INT UNSIGNED NOT NULL,
    managed_by INT UNSIGNED NULL,
    FOREIGN KEY (student_id) REFERENCES `STUDENT`(user_id) ON DELETE CASCADE,
    FOREIGN KEY (dept_id) REFERENCES `DEPARTMENT`(dept_id),
    FOREIGN KEY (managed_by) REFERENCES `USER`(user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE `TICKET_LOG` (
    ticket_id INT UNSIGNED NOT NULL,
    log_id INT UNSIGNED NOT NULL,
    `timestamp` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    comment TEXT NOT NULL,
    commented_by INT UNSIGNED NOT NULL,
    PRIMARY KEY (ticket_id, log_id),
    FOREIGN KEY (ticket_id) REFERENCES `TICKET`(ticket_id) ON DELETE CASCADE,
    FOREIGN KEY (commented_by) REFERENCES `USER`(user_id)
) ENGINE=InnoDB;

-- Views. A ticket is "overdue" if it is not Solved after 3 days.
CREATE VIEW v_ticket_details AS
SELECT t.ticket_id, t.subject, t.description, t.status, t.created_at, t.last_updated_at, t.resolved_at,
       t.student_id, s.name AS student_name, s.bracu_id,
       t.dept_id, d.dept_name, t.managed_by, m.name AS manager_name,
       TIMESTAMPDIFF(HOUR, t.created_at, t.resolved_at) AS resolution_hours,
       (t.status <> 'Solved' AND t.created_at < NOW() - INTERVAL 3 DAY) AS is_overdue
FROM TICKET t
JOIN `USER` s ON s.user_id = t.student_id
JOIN DEPARTMENT d ON d.dept_id = t.dept_id
LEFT JOIN `USER` m ON m.user_id = t.managed_by;

CREATE VIEW Student_Overdue_Tickets AS
SELECT t.ticket_id, t.student_id, u.name AS student_name, u.bracu_id, t.subject, t.status, t.created_at,
       DATEDIFF(NOW(), t.created_at) AS days_open
FROM TICKET t
JOIN `USER` u ON u.user_id = t.student_id
WHERE t.status <> 'Solved' AND t.created_at < NOW() - INTERVAL 3 DAY;

DELIMITER $$

CREATE TRIGGER trg_user_after_insert AFTER INSERT ON `USER` FOR EACH ROW
BEGIN
    INSERT INTO NOTIFICATION (message, user_id)
    VALUES (CONCAT('Welcome to BRACU SIC Portal, ', NEW.name, '!'), NEW.user_id);
END$$

CREATE TRIGGER trg_orders_before_insert BEFORE INSERT ON ORDERS FOR EACH ROW
BEGIN
    IF NEW.quantity = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Quantity must be at least 1';
    END IF;
    IF NEW.quantity > (SELECT quantity_available FROM MENU_ITEM WHERE item_id = NEW.item_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Not enough stock';
    END IF;
END$$

CREATE TRIGGER trg_orders_after_insert AFTER INSERT ON ORDERS FOR EACH ROW
BEGIN
    UPDATE MENU_ITEM SET quantity_available = quantity_available - NEW.quantity
    WHERE item_id = NEW.item_id;
END$$

CREATE TRIGGER trg_ticket_before_update BEFORE UPDATE ON TICKET FOR EACH ROW
BEGIN
    SET NEW.last_updated_at = NOW();
    IF NEW.status = 'Solved' AND OLD.status <> 'Solved' THEN
        SET NEW.resolved_at = NOW();
    ELSEIF NEW.status <> 'Solved' THEN
        SET NEW.resolved_at = NULL;
    END IF;
END$$

CREATE TRIGGER trg_ticket_after_update AFTER UPDATE ON TICKET FOR EACH ROW
BEGIN
    DECLARE v_max INT;
    DECLARE v_next INT;
    DECLARE v_author INT;

    IF NEW.status <> OLD.status THEN
        SELECT MAX(log_id) INTO v_max FROM TICKET_LOG WHERE ticket_id = NEW.ticket_id;
        IF v_max IS NULL THEN
            SET v_next = 1;
        ELSE
            SET v_next = v_max + 1;
        END IF;

        IF NEW.managed_by IS NULL THEN
            SET v_author = NEW.student_id;
        ELSE
            SET v_author = NEW.managed_by;
        END IF;

        INSERT INTO TICKET_LOG (ticket_id, log_id, comment, commented_by)
        VALUES (
            NEW.ticket_id,
            v_next,
            CONCAT('Status changed from ', OLD.status, ' to ', NEW.status),
            v_author
        );

        INSERT INTO NOTIFICATION (message, user_id)
        VALUES (CONCAT('Ticket #', NEW.ticket_id, ' is now ', NEW.status), NEW.student_id);
    END IF;
END$$

CREATE TRIGGER trg_service_request_after_update AFTER UPDATE ON SERVICE_REQUEST FOR EACH ROW
BEGIN
    IF NEW.status <> OLD.status THEN
        INSERT INTO NOTIFICATION (message, user_id)
        VALUES (CONCAT('Your ', NEW.request_type, ' request is now ', NEW.status), NEW.student_id);
    END IF;
END$$

DELIMITER ;
