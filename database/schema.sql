-- UNIRE RMS schema generated from the latest supplied unire_rms SQL dump.
-- Schema only: no employee/user production records are included.
CREATE DATABASE IF NOT EXISTS `unire_rms` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `unire_rms`;

CREATE TABLE IF NOT EXISTS `email_notification_logs` (

  `id` bigint NOT NULL AUTO_INCREMENT,
  `event_key` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `recipient_to` text COLLATE utf8mb4_unicode_ci,
  `recipient_cc` text COLLATE utf8mb4_unicode_ci,
  `subject` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `body` mediumtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` enum('queued','sent','failed','disabled') COLLATE utf8mb4_unicode_ci NOT NULL,
  `error_message` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `email_recipients` (

  `id` int NOT NULL AUTO_INCREMENT,
  `event_key` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `recipient_type` enum('to','cc') COLLATE utf8mb4_unicode_ci NOT NULL,
  `email` varchar(190) COLLATE utf8mb4_unicode_ci NOT NULL,
  `is_active` tinyint(1) DEFAULT '1',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_event_recipient` (`event_key`,`recipient_type`,`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `employee_audit_logs` (

  `id` bigint NOT NULL AUTO_INCREMENT,
  `employee_id` int DEFAULT NULL,
  `actor_id` int NOT NULL,
  `action` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `old_data` json DEFAULT NULL,
  `new_data` json DEFAULT NULL,
  `ip_address` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `employee_id` (`employee_id`),
  KEY `actor_id` (`actor_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `employee_movements` (

  `id` bigint NOT NULL AUTO_INCREMENT,
  `employee_id` int NOT NULL,
  `movement_request_id` bigint DEFAULT NULL,
  `movement_type` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `reason` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `movement_date` date NOT NULL,
  `old_data` json DEFAULT NULL,
  `new_data` json NOT NULL,
  `changed_by` int NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `employee_id` (`employee_id`),
  KEY `movement_request_id` (`movement_request_id`),
  KEY `changed_by` (`changed_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `employees` (

  `id` int NOT NULL AUTO_INCREMENT,
  `emp_code` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `doj` date DEFAULT NULL,
  `manager_id` int DEFAULT NULL,
  `tl_name` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `designation` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `department` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `employee_role` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `process_name` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `process_code` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `system_expertise` text COLLATE utf8mb4_unicode_ci,
  `destinations` text COLLATE utf8mb4_unicode_ci,
  `status` enum('Working','Bench','Training','New Joining','Rejoin','Resigned','About to Leave','Absconding','Long Leave','Left') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Working',
  `billing_type` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Billable',
  `account_status` enum('Working','Left') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Working',
  `left_date` date DEFAULT NULL,
  `seat_number` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `floor_id` int DEFAULT NULL,
  `block_id` int DEFAULT NULL,
  `shift_time` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `working_days` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `week_offs` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `exit_case` enum('Active','Non-active') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Active',
  `last_movement_date` date DEFAULT NULL,
  `created_by` int DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `emp_code` (`emp_code`),
  KEY `idx_emp_manager` (`manager_id`),
  KEY `idx_emp_process` (`process_name`),
  KEY `idx_emp_status` (`status`),
  KEY `idx_employees_resource_status` (`status`,`exit_case`,`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `floor_blocks` (

  `id` int NOT NULL AUTO_INCREMENT,
  `floor_id` int NOT NULL,
  `block_code` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `is_active` tinyint(1) DEFAULT '1',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_floor_block` (`floor_id`,`block_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `floor_master` (

  `id` int NOT NULL AUTO_INCREMENT,
  `floor_code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `floor_name` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `is_active` tinyint(1) DEFAULT '1',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `floor_code` (`floor_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `movement_requests` (

  `id` bigint NOT NULL AUTO_INCREMENT,
  `request_code` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `employee_id` int DEFAULT NULL,
  `requested_by` int NOT NULL,
  `current_manager_id` int DEFAULT NULL,
  `target_manager_id` int DEFAULT NULL,
  `movement_reason` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `movement_date` date NOT NULL,
  `new_designation` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `new_department` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `new_role` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `new_process_name` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `new_process_code` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `new_system_expertise` text COLLATE utf8mb4_unicode_ci,
  `new_destinations` text COLLATE utf8mb4_unicode_ci,
  `new_status` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `new_seat_number` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `new_tl_name` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `new_shift_time` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `new_working_days` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `new_week_offs` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `new_floor_id` int DEFAULT NULL,
  `new_block_id` int DEFAULT NULL,
  `approval_stage` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending_final',
  `manager_decision_by` int DEFAULT NULL,
  `manager_decision` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `manager_reason` text COLLATE utf8mb4_unicode_ci,
  `final_decision_by` int DEFAULT NULL,
  `final_decision` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `final_reason` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `manager_decision_at` datetime DEFAULT NULL,
  `final_decision_at` datetime DEFAULT NULL,
  `target_hr_id` int DEFAULT NULL,
  `target_training_manager_id` int DEFAULT NULL,
  `source_manager_id` int DEFAULT NULL,
  `source_process_id` int DEFAULT NULL,
  `source_tl_id` int DEFAULT NULL,
  `resource_role` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `target_tl_id` int DEFAULT NULL,
  `training_decision` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `training_decision_by` int DEFAULT NULL,
  `training_reason` text COLLATE utf8mb4_unicode_ci,
  `training_decision_at` datetime DEFAULT NULL,
  `hr_decision` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `hr_decision_by` int DEFAULT NULL,
  `hr_reason` text COLLATE utf8mb4_unicode_ci,
  `hr_decision_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `request_code` (`request_code`),
  KEY `employee_id` (`employee_id`),
  KEY `requested_by` (`requested_by`),
  KEY `current_manager_id` (`current_manager_id`),
  KEY `target_manager_id` (`target_manager_id`),
  KEY `idx_mr_stage` (`approval_stage`),
  KEY `idx_mr_training_stage` (`target_training_manager_id`,`approval_stage`),
  KEY `idx_mr_hr_stage` (`target_hr_id`,`approval_stage`),
  KEY `idx_mr_source_stage` (`source_manager_id`,`approval_stage`),
  KEY `idx_mr_source_tl_stage` (`source_tl_id`,`approval_stage`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `process_master` (

  `id` int NOT NULL AUTO_INCREMENT,
  `process_name` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `process_code` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `is_active` tinyint(1) DEFAULT '1',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `process_name` (`process_name`),
  UNIQUE KEY `process_code` (`process_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `resource_request_items` (

  `id` bigint NOT NULL AUTO_INCREMENT,
  `request_id` bigint NOT NULL,
  `employee_id` int DEFAULT NULL,
  `item_status` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `request_id` (`request_id`),
  KEY `employee_id` (`employee_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `resource_requests` (

  `id` bigint NOT NULL AUTO_INCREMENT,
  `request_code` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `request_type` enum('new_hire','existing_employee') COLLATE utf8mb4_unicode_ci NOT NULL,
  `requested_by` int NOT NULL,
  `current_manager_id` int DEFAULT NULL,
  `department` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `process_name` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `process_code` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `resource_role` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `designation` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `quantity` int NOT NULL DEFAULT '1',
  `required_from` date DEFAULT NULL,
  `shift_time` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `working_days` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `week_offs` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `destination` text COLLATE utf8mb4_unicode_ci,
  `system_expertise` text COLLATE utf8mb4_unicode_ci,
  `reason` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending_hr',
  `decision_by` int DEFAULT NULL,
  `decision_reason` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `target_training_manager_id` int DEFAULT NULL,
  `training_decision` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `training_decision_by` int DEFAULT NULL,
  `training_reason` text COLLATE utf8mb4_unicode_ci,
  `training_decision_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `request_code` (`request_code`),
  KEY `fk_rr_requester` (`requested_by`),
  KEY `fk_rr_manager` (`current_manager_id`),
  KEY `fk_rr_decider` (`decision_by`),
  KEY `idx_rr_status` (`status`),
  KEY `idx_rr_training_stage` (`target_training_manager_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `tl_master` (

  `id` int NOT NULL AUTO_INCREMENT,
  `tl_name` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `manager_id` int DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT '1',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `manager_id` (`manager_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `tl_process_mapping` (

  `id` int NOT NULL AUTO_INCREMENT,
  `tl_id` int NOT NULL,
  `process_id` int NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tl_process_mapping_tl_process` (`tl_id`,`process_id`),
  KEY `idx_tl_process_mapping_process` (`process_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `users` (

  `id` int NOT NULL AUTO_INCREMENT,
  `name` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `email` varchar(190) COLLATE utf8mb4_unicode_ci NOT NULL,
  `password_hash` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `role` enum('super_admin','admin','hr','approver','manager','training_manager') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'manager',
  `manager_id` int DEFAULT NULL,
  `can_final_approve` tinyint(1) NOT NULL DEFAULT '0',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`),
  KEY `fk_users_manager` (`manager_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
