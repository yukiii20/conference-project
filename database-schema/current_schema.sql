-- MySQL dump 10.13  Distrib 8.0.46, for Win64 (x86_64)
--
-- Host: 127.0.0.1    Database: conference_cms
-- ------------------------------------------------------
-- Server version	8.0.46

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!50503 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;

--
-- Table structure for table `abstract_books`
--

DROP TABLE IF EXISTS `abstract_books`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `abstract_books` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `file_path` varchar(500) NOT NULL,
  `options` json NOT NULL DEFAULT (json_object()),
  `abstract_count` int NOT NULL DEFAULT '0',
  `page_count` int NOT NULL DEFAULT '0',
  `is_published` tinyint(1) NOT NULL DEFAULT '0',
  `generated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `generated_by` char(36) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `abstract_books_conf_uq` (`conference_id`),
  KEY `abstract_books_user_fk` (`generated_by`),
  CONSTRAINT `abstract_books_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`),
  CONSTRAINT `abstract_books_user_fk` FOREIGN KEY (`generated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `abstract_books_options_chk` CHECK ((json_type(`options`) = _utf8mb4'OBJECT'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Latest generated book-of-abstracts PDF per conference, plus its public-download toggle.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `agenda_feed_tokens`
--

DROP TABLE IF EXISTS `agenda_feed_tokens`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `agenda_feed_tokens` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `user_id` char(36) NOT NULL,
  `token` char(64) NOT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `agenda_feed_tokens_user_uq` (`conference_id`,`user_id`),
  UNIQUE KEY `agenda_feed_tokens_token_uq` (`token`),
  KEY `agenda_feed_tokens_user_fk` (`user_id`),
  CONSTRAINT `agenda_feed_tokens_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`),
  CONSTRAINT `agenda_feed_tokens_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `agenda_feed_tokens_token_chk` CHECK (regexp_like(`token`,_utf8mb4'^[0-9a-f]{64}$',_utf8mb4'c'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Secret token behind each person''s private My agenda calendar-feed URL (resettable).';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `agenda_items`
--

DROP TABLE IF EXISTS `agenda_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `agenda_items` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `user_id` char(36) NOT NULL,
  `session_id` char(36) NOT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `agenda_items_uq` (`user_id`,`session_id`),
  KEY `agenda_items_conf_user_idx` (`conference_id`,`user_id`),
  KEY `agenda_items_session_fk` (`session_id`,`conference_id`),
  CONSTRAINT `agenda_items_session_fk` FOREIGN KEY (`session_id`, `conference_id`) REFERENCES `conference_sessions` (`id`, `conference_id`) ON DELETE CASCADE,
  CONSTRAINT `agenda_items_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Sessions a person starred for My agenda (automatic author/chair entries are not stored).';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `announcements`
--

DROP TABLE IF EXISTS `announcements`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `announcements` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `title` varchar(200) NOT NULL,
  `body` text NOT NULL,
  `audience` json NOT NULL DEFAULT (json_array(_utf8mb4'all')),
  `status` enum('draft','scheduled','published','archived') NOT NULL DEFAULT 'draft',
  `publish_at` datetime(3) DEFAULT NULL,
  `send_email` tinyint(1) NOT NULL DEFAULT '0',
  `created_by` char(36) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `announcements_conf_status_idx` (`conference_id`,`status`,`publish_at`),
  KEY `announcements_creator_fk` (`created_by`),
  CONSTRAINT `announcements_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`),
  CONSTRAINT `announcements_creator_fk` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `announcements_audience_chk` CHECK (((json_type(`audience`) = _utf8mb4'ARRAY') and (json_length(`audience`) > 0))),
  CONSTRAINT `announcements_schedule_chk` CHECK (((`status` <> _utf8mb4'scheduled') or (`publish_at` is not null)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `attendance_corrections`
--

DROP TABLE IF EXISTS `attendance_corrections`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `attendance_corrections` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `registration_id` char(36) NOT NULL,
  `scope` enum('conference','session') NOT NULL,
  `session_id` char(36) DEFAULT NULL,
  `attendance_date` date DEFAULT NULL,
  `action` enum('add','remove') NOT NULL,
  `reason` varchar(500) NOT NULL,
  `corrected_by` char(36) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `attendance_corrections_conf_idx` (`conference_id`,`created_at`),
  KEY `attendance_corrections_registration_fk` (`registration_id`,`conference_id`),
  KEY `attendance_corrections_session_fk` (`session_id`,`conference_id`),
  KEY `attendance_corrections_actor_fk` (`corrected_by`),
  CONSTRAINT `attendance_corrections_actor_fk` FOREIGN KEY (`corrected_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `attendance_corrections_registration_fk` FOREIGN KEY (`registration_id`, `conference_id`) REFERENCES `registrations` (`id`, `conference_id`),
  CONSTRAINT `attendance_corrections_session_fk` FOREIGN KEY (`session_id`, `conference_id`) REFERENCES `conference_sessions` (`id`, `conference_id`) ON DELETE CASCADE,
  CONSTRAINT `attendance_corrections_reason_chk` CHECK ((char_length(trim(`reason`)) between 3 and 500)),
  CONSTRAINT `attendance_corrections_scope_chk` CHECK ((((`scope` = _utf8mb4'conference') and (`attendance_date` is not null) and (`session_id` is null)) or ((`scope` = _utf8mb4'session') and (`session_id` is not null) and (`attendance_date` is null))))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Audited manual attendance changes';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `attendance_ticket_events`
--

DROP TABLE IF EXISTS `attendance_ticket_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `attendance_ticket_events` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `registration_id` char(36) NOT NULL,
  `event` enum('revoked','reissued') NOT NULL,
  `old_token_sha256` char(64) DEFAULT NULL,
  `reason` varchar(500) NOT NULL,
  `actor_user_id` char(36) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `attendance_ticket_events_old_token_uq` (`old_token_sha256`),
  KEY `attendance_ticket_events_registration_fk` (`registration_id`,`conference_id`,`created_at`),
  KEY `attendance_ticket_events_actor_fk` (`actor_user_id`),
  CONSTRAINT `attendance_ticket_events_actor_fk` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `attendance_ticket_events_registration_fk` FOREIGN KEY (`registration_id`, `conference_id`) REFERENCES `registrations` (`id`, `conference_id`),
  CONSTRAINT `attendance_ticket_events_reason_chk` CHECK ((char_length(trim(`reason`)) between 3 and 500)),
  CONSTRAINT `attendance_ticket_events_token_chk` CHECK (((`event` <> _utf8mb4'reissued') or (`old_token_sha256` is not null)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Ticket revocations and reissues; tokens only as SHA-256';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `audit_logs`
--

DROP TABLE IF EXISTS `audit_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `audit_logs` (
  `id` bigint NOT NULL AUTO_INCREMENT,
  `occurred_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `actor_user_id` char(36) DEFAULT NULL,
  `conference_id` char(36) DEFAULT NULL,
  `action` varchar(80) NOT NULL,
  `entity_type` varchar(50) NOT NULL,
  `entity_id` varchar(36) DEFAULT NULL,
  `old_values` json DEFAULT NULL,
  `new_values` json DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` varchar(500) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `audit_logs_entity_idx` (`entity_type`,`entity_id`),
  KEY `audit_logs_conf_time_idx` (`conference_id`,`occurred_at`),
  KEY `audit_logs_actor_idx` (`actor_user_id`,`occurred_at`),
  KEY `audit_logs_time_idx` (`occurred_at`),
  KEY `audit_logs_action_time_idx` (`action`,`occurred_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Append-only; the app DB user has no UPDATE/DELETE on this table';
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_0900_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `audit_logs_no_update` BEFORE UPDATE ON `audit_logs` FOR EACH ROW BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The audit log cannot be changed.';
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_0900_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `audit_logs_no_delete` BEFORE DELETE ON `audit_logs` FOR EACH ROW BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The audit log cannot be changed.';
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

--
-- Table structure for table `auth_sessions`
--

DROP TABLE IF EXISTS `auth_sessions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `auth_sessions` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `user_id` char(36) NOT NULL,
  `token_hash` char(64) NOT NULL,
  `remember_me` tinyint(1) NOT NULL DEFAULT '0',
  `is_admin_session` tinyint(1) NOT NULL DEFAULT '0',
  `conference_id` char(36) DEFAULT NULL,
  `user_agent` varchar(500) DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `last_seen_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `expires_at` datetime(3) NOT NULL,
  `revoked_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `auth_sessions_token_uq` (`token_hash`),
  KEY `auth_sessions_user_idx` (`user_id`,`revoked_at`),
  KEY `auth_sessions_conference_idx` (`conference_id`),
  CONSTRAINT `auth_sessions_conference_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`) ON DELETE CASCADE,
  CONSTRAINT `auth_sessions_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `auth_tokens`
--

DROP TABLE IF EXISTS `auth_tokens`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `auth_tokens` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `user_id` char(36) NOT NULL,
  `purpose` enum('password_reset','email_verification','invitation') NOT NULL,
  `token_hash` char(64) NOT NULL,
  `expires_at` datetime(3) NOT NULL,
  `used_at` datetime(3) DEFAULT NULL,
  `created_by` char(36) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `auth_tokens_token_uq` (`token_hash`),
  KEY `auth_tokens_user_idx` (`user_id`,`purpose`),
  KEY `auth_tokens_creator_fk` (`created_by`),
  CONSTRAINT `auth_tokens_creator_fk` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `auth_tokens_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `bulk_email_recipients`
--

DROP TABLE IF EXISTS `bulk_email_recipients`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `bulk_email_recipients` (
  `id` bigint NOT NULL AUTO_INCREMENT,
  `bulk_email_id` char(36) NOT NULL,
  `email_log_id` bigint DEFAULT NULL,
  `user_id` char(36) DEFAULT NULL,
  `recipient_email` varchar(254) NOT NULL,
  `recipient_name` varchar(200) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `bulk_email_recipients_uq` (`bulk_email_id`,`recipient_email`),
  KEY `bulk_email_recipients_user_idx` (`user_id`),
  KEY `bulk_email_recipients_log_idx` (`email_log_id`),
  CONSTRAINT `bulk_email_recipients_bulk_fk` FOREIGN KEY (`bulk_email_id`) REFERENCES `bulk_emails` (`id`) ON DELETE CASCADE,
  CONSTRAINT `bulk_email_recipients_log_fk` FOREIGN KEY (`email_log_id`) REFERENCES `email_logs` (`id`) ON DELETE SET NULL,
  CONSTRAINT `bulk_email_recipients_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='One row per person a bulk email was sent to; email_log_id is the live delivery status.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `bulk_emails`
--

DROP TABLE IF EXISTS `bulk_emails`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `bulk_emails` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `kind` enum('general','post_conference') NOT NULL DEFAULT 'general',
  `created_by` char(36) NOT NULL,
  `subject` varchar(300) NOT NULL,
  `body_html` text NOT NULL,
  `recipient_groups` json NOT NULL DEFAULT (json_array()),
  `status` enum('draft','sent') NOT NULL DEFAULT 'draft',
  `recipient_count` int NOT NULL DEFAULT '0',
  `sent_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `bulk_emails_conf_created_idx` (`conference_id`,`created_at`),
  KEY `bulk_emails_creator_fk` (`created_by`),
  CONSTRAINT `bulk_emails_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`),
  CONSTRAINT `bulk_emails_creator_fk` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `bulk_emails_body_chk` CHECK ((char_length(trim(`body_html`)) between 1 and 20000)),
  CONSTRAINT `bulk_emails_groups_chk` CHECK ((json_type(`recipient_groups`) = _utf8mb4'ARRAY')),
  CONSTRAINT `bulk_emails_subject_chk` CHECK ((char_length(trim(`subject`)) between 1 and 300))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Bulk emails composed/sent from the convenor Communication -> Bulk email tab.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `certificate_templates`
--

DROP TABLE IF EXISTS `certificate_templates`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `certificate_templates` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `certificate_type` enum('participation','presentation','speaker','reviewer','session_chair','staff','best_paper') NOT NULL,
  `name` varchar(200) NOT NULL,
  `background_path` varchar(500) DEFAULT NULL,
  `layout` json NOT NULL DEFAULT (json_object()),
  `signatories` json NOT NULL DEFAULT (json_array()),
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `active_flag` tinyint GENERATED ALWAYS AS (if(`is_active`,1,NULL)) STORED,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `certificate_templates_id_conf_uq` (`id`,`conference_id`),
  UNIQUE KEY `certificate_templates_one_active_uq` (`conference_id`,`certificate_type`,`active_flag`),
  CONSTRAINT `certificate_templates_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `certificates`
--

DROP TABLE IF EXISTS `certificates`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `certificates` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `recipient_user_id` char(36) NOT NULL,
  `recipient_name` varchar(200) NOT NULL,
  `certificate_type` enum('participation','presentation','speaker','reviewer','session_chair','staff','best_paper') NOT NULL,
  `template_id` char(36) DEFAULT NULL,
  `submission_id` char(36) DEFAULT NULL,
  `session_id` char(36) DEFAULT NULL,
  `certificate_number` varchar(40) NOT NULL,
  `verification_token` char(32) NOT NULL,
  `file_path` varchar(500) DEFAULT NULL,
  `source` enum('template','upload') NOT NULL DEFAULT 'template',
  `issued_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `issued_by` char(36) DEFAULT NULL,
  `status` enum('issued','revoked') NOT NULL DEFAULT 'issued',
  `revoked_at` datetime(3) DEFAULT NULL,
  `revoked_reason` varchar(500) DEFAULT NULL,
  `dedupe_key` varchar(80) GENERATED ALWAYS AS (concat(ifnull(`submission_id`,_utf8mb4'-'),_utf8mb4'|',ifnull(`session_id`,_utf8mb4'-'))) STORED,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  `version` smallint NOT NULL DEFAULT '1' COMMENT '1 = first issue; a reissue is the replaced version + 1',
  `replaces_certificate_id` char(36) DEFAULT NULL COMMENT 'The revoked certificate this one corrects',
  `revoked_by` char(36) DEFAULT NULL,
  `issuance_basis` enum('eligibility','manual_override') NOT NULL DEFAULT 'eligibility',
  `eligibility_evidence` json DEFAULT NULL COMMENT 'Snapshot of the rule checks or the override reason at issue',
  `content_sha256` char(64) DEFAULT NULL COMMENT 'SHA-256 of the stored PDF; NULL for certificates issued before 2026-12-15',
  `active_flag` tinyint GENERATED ALWAYS AS (if((`status` = _utf8mb4'issued'),1,NULL)) VIRTUAL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `certificates_number_uq` (`certificate_number`),
  UNIQUE KEY `certificates_token_uq` (`verification_token`),
  UNIQUE KEY `certificates_replaces_uq` (`replaces_certificate_id`),
  UNIQUE KEY `certificates_one_active_uq` (`conference_id`,`recipient_user_id`,`certificate_type`,`dedupe_key`,`active_flag`),
  KEY `certificates_recipient_idx` (`recipient_user_id`),
  KEY `certificates_template_fk` (`template_id`,`conference_id`),
  KEY `certificates_submission_fk` (`submission_id`,`conference_id`),
  KEY `certificates_session_fk` (`session_id`,`conference_id`),
  KEY `certificates_issuer_fk` (`issued_by`),
  KEY `certificates_revoked_by_fk` (`revoked_by`),
  CONSTRAINT `certificates_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`),
  CONSTRAINT `certificates_issuer_fk` FOREIGN KEY (`issued_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `certificates_recipient_fk` FOREIGN KEY (`recipient_user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `certificates_replaces_fk` FOREIGN KEY (`replaces_certificate_id`) REFERENCES `certificates` (`id`),
  CONSTRAINT `certificates_revoked_by_fk` FOREIGN KEY (`revoked_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `certificates_session_fk` FOREIGN KEY (`session_id`, `conference_id`) REFERENCES `conference_sessions` (`id`, `conference_id`),
  CONSTRAINT `certificates_submission_fk` FOREIGN KEY (`submission_id`, `conference_id`) REFERENCES `submissions` (`id`, `conference_id`),
  CONSTRAINT `certificates_template_fk` FOREIGN KEY (`template_id`, `conference_id`) REFERENCES `certificate_templates` (`id`, `conference_id`),
  CONSTRAINT `certificates_revoked_chk` CHECK (((`status` <> _utf8mb4'revoked') or (`revoked_at` is not null)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_0900_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `certificates_lifecycle_bi` BEFORE INSERT ON `certificates` FOR EACH ROW BEGIN
  IF NEW.replaces_certificate_id IS NOT NULL AND NOT EXISTS (
       SELECT 1 FROM certificates o WHERE o.id = NEW.replaces_certificate_id AND o.status = 'revoked'
         AND o.conference_id = NEW.conference_id AND o.recipient_user_id = NEW.recipient_user_id
         AND o.certificate_type = NEW.certificate_type AND o.submission_id <=> NEW.submission_id AND o.session_id <=> NEW.session_id) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A replacement must correct a revoked certificate of the same person, conference and purpose.';
  END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_0900_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `certificates_lifecycle_bu` BEFORE UPDATE ON `certificates` FOR EACH ROW BEGIN
  IF OLD.status = 'revoked' AND NEW.status <> 'revoked' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A revoked certificate cannot become valid again; issue a corrected one.';
  END IF;
  IF NEW.verification_token <> OLD.verification_token OR NEW.certificate_number <> OLD.certificate_number THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Certificate numbers and verification IDs never change.';
  END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

--
-- Table structure for table `committee_members`
--

DROP TABLE IF EXISTS `committee_members`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `committee_members` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `committee_id` char(36) NOT NULL,
  `user_id` char(36) DEFAULT NULL,
  `display_name` varchar(200) DEFAULT NULL,
  `affiliation` varchar(300) DEFAULT NULL,
  `country` char(2) DEFAULT NULL,
  `member_role` enum('chair','co_chair','secretary','member') NOT NULL DEFAULT 'member',
  `display_order` smallint NOT NULL DEFAULT '0',
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `committee_members_user_uq` (`committee_id`,`user_id`),
  KEY `committee_members_user_fk` (`user_id`),
  CONSTRAINT `committee_members_committee_fk` FOREIGN KEY (`committee_id`) REFERENCES `committees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `committee_members_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `committee_members_identity_chk` CHECK (((`user_id` is not null) or (`display_name` is not null)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `committees`
--

DROP TABLE IF EXISTS `committees`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `committees` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `name` varchar(200) NOT NULL,
  `committee_type` enum('organizing','program','technical','review','registration','advisory','other') NOT NULL DEFAULT 'other',
  `description` text,
  `display_order` smallint NOT NULL DEFAULT '0',
  `is_public` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `committees_name_uq` (`conference_id`,`name`),
  CONSTRAINT `committees_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `conference_attendance`
--

DROP TABLE IF EXISTS `conference_attendance`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `conference_attendance` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `registration_id` char(36) NOT NULL,
  `user_id` char(36) NOT NULL,
  `attendance_date` date NOT NULL,
  `checked_in_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `checked_out_at` datetime(3) DEFAULT NULL,
  `method` enum('qr','manual') NOT NULL DEFAULT 'manual',
  `checked_in_by` char(36) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `voided_at` datetime(3) DEFAULT NULL COMMENT 'Set by an audited correction; voided rows are not attendance',
  PRIMARY KEY (`id`),
  UNIQUE KEY `conference_attendance_once_per_day_uq` (`registration_id`,`attendance_date`),
  KEY `conference_attendance_user_idx` (`user_id`),
  KEY `conference_attendance_staff_fk` (`checked_in_by`),
  KEY `conference_attendance_conf_day_live_idx` (`conference_id`,`attendance_date`,`voided_at`,`registration_id`),
  KEY `conference_attendance_registration_live_fk` (`registration_id`,`conference_id`,`voided_at`,`checked_in_at`),
  CONSTRAINT `conference_attendance_registration_fk` FOREIGN KEY (`registration_id`, `conference_id`) REFERENCES `registrations` (`id`, `conference_id`),
  CONSTRAINT `conference_attendance_staff_fk` FOREIGN KEY (`checked_in_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `conference_attendance_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `conference_attendance_checkout_chk` CHECK (((`checked_out_at` is null) or (`checked_out_at` > `checked_in_at`)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `conference_counters`
--

DROP TABLE IF EXISTS `conference_counters`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `conference_counters` (
  `conference_id` char(36) NOT NULL,
  `counter_key` enum('submission','registration','certificate') NOT NULL,
  `current_value` bigint NOT NULL DEFAULT '0',
  PRIMARY KEY (`conference_id`,`counter_key`),
  CONSTRAINT `conference_counters_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Gapless numbers for codes like ICAI26-0001; update with SELECT ... FOR UPDATE';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `conference_deadlines`
--

DROP TABLE IF EXISTS `conference_deadlines`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `conference_deadlines` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `deadline_type` varchar(50) NOT NULL,
  `opens_at` datetime(3) NOT NULL,
  `closes_at` datetime(3) DEFAULT NULL,
  `grace_minutes` smallint NOT NULL DEFAULT '0',
  `is_public` tinyint(1) NOT NULL DEFAULT '1',
  `notes` varchar(500) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `conference_deadlines_type_uq` (`conference_id`,`deadline_type`),
  KEY `conference_deadlines_type_fk` (`deadline_type`),
  CONSTRAINT `conference_deadlines_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`),
  CONSTRAINT `conference_deadlines_type_fk` FOREIGN KEY (`deadline_type`) REFERENCES `deadline_types` (`code`),
  CONSTRAINT `conference_deadlines_grace_chk` CHECK ((`grace_minutes` between 0 and 1440)),
  CONSTRAINT `conference_deadlines_order_chk` CHECK (((`closes_at` is null) or (`closes_at` > `opens_at`)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `conference_feedback`
--

DROP TABLE IF EXISTS `conference_feedback`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `conference_feedback` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `rating` tinyint NOT NULL,
  `liked` varchar(1000) DEFAULT NULL,
  `improve` varchar(1000) DEFAULT NULL,
  `comments` varchar(1000) DEFAULT NULL,
  `name` varchar(150) DEFAULT NULL,
  `email` varchar(254) DEFAULT NULL,
  `participant_type` enum('author','reviewer','attendee','speaker','visitor') DEFAULT NULL,
  `user_id` char(36) DEFAULT NULL,
  `ip_hash` char(64) DEFAULT NULL,
  `status` enum('visible','hidden','deleted') NOT NULL DEFAULT 'visible',
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `source` enum('public','audience') NOT NULL DEFAULT 'public',
  `is_anonymous` tinyint(1) NOT NULL DEFAULT '0',
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  `audience_user_id` char(36) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `conference_feedback_audience_once_uq` (`conference_id`,`audience_user_id`),
  KEY `conference_feedback_conf_idx` (`conference_id`,`created_at`),
  KEY `conference_feedback_user_idx` (`conference_id`,`user_id`,`created_at`),
  KEY `conference_feedback_ip_idx` (`conference_id`,`ip_hash`,`created_at`),
  KEY `conference_feedback_user_fk` (`user_id`),
  CONSTRAINT `conference_feedback_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`) ON DELETE CASCADE,
  CONSTRAINT `conference_feedback_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `conference_feedback_rating_chk` CHECK ((`rating` between 1 and 5))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Public feedback from the conference home page; visible to organisers only.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `conference_invitations`
--

DROP TABLE IF EXISTS `conference_invitations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `conference_invitations` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `user_id` char(36) NOT NULL,
  `email` varchar(254) NOT NULL,
  `role_code` varchar(40) NOT NULL,
  `token_hash` char(64) NOT NULL,
  `status` enum('pending','accepted','declined','cancelled') NOT NULL DEFAULT 'pending',
  `expires_at` datetime(3) NOT NULL,
  `invited_by` char(36) DEFAULT NULL,
  `responded_at` datetime(3) DEFAULT NULL,
  `email_log_id` bigint DEFAULT NULL,
  `pending_flag` tinyint GENERATED ALWAYS AS (if((`status` = _utf8mb4'pending'),1,NULL)) STORED,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `conference_invitations_token_uq` (`token_hash`),
  UNIQUE KEY `conference_invitations_one_pending_uq` (`conference_id`,`user_id`,`role_code`,`pending_flag`),
  KEY `conference_invitations_conf_idx` (`conference_id`,`status`,`created_at`),
  KEY `conference_invitations_user_idx` (`user_id`,`status`),
  KEY `conference_invitations_role_fk` (`role_code`),
  KEY `conference_invitations_inviter_fk` (`invited_by`),
  KEY `conference_invitations_email_fk` (`email_log_id`),
  CONSTRAINT `conference_invitations_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`) ON DELETE CASCADE,
  CONSTRAINT `conference_invitations_email_fk` FOREIGN KEY (`email_log_id`) REFERENCES `email_logs` (`id`) ON DELETE SET NULL,
  CONSTRAINT `conference_invitations_inviter_fk` FOREIGN KEY (`invited_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `conference_invitations_role_fk` FOREIGN KEY (`role_code`) REFERENCES `roles` (`code`),
  CONSTRAINT `conference_invitations_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Pending invitations to a conference role; never grants access until accepted.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `conference_materials`
--

DROP TABLE IF EXISTS `conference_materials`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `conference_materials` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `title` varchar(200) NOT NULL,
  `description` varchar(1000) DEFAULT NULL,
  `storage_path` varchar(500) NOT NULL,
  `original_filename` varchar(255) NOT NULL,
  `mime_type` varchar(150) NOT NULL,
  `size_bytes` bigint NOT NULL,
  `is_visible` tinyint(1) NOT NULL DEFAULT '1',
  `display_order` smallint NOT NULL DEFAULT '0',
  `uploaded_by` char(36) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `conference_materials_path_uq` (`storage_path`),
  KEY `conference_materials_conf_idx` (`conference_id`,`is_visible`,`display_order`),
  KEY `conference_materials_uploader_fk` (`uploaded_by`),
  CONSTRAINT `conference_materials_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`) ON DELETE CASCADE,
  CONSTRAINT `conference_materials_uploader_fk` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `conference_materials_size_chk` CHECK ((`size_bytes` > 0)),
  CONSTRAINT `conference_materials_title_chk` CHECK ((char_length(trim(`title`)) between 2 and 200))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Files the convenor publishes for the Audience; served only through an authenticated route.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `conference_members`
--

DROP TABLE IF EXISTS `conference_members`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `conference_members` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `user_id` char(36) NOT NULL,
  `role_code` varchar(40) NOT NULL,
  `title` varchar(200) DEFAULT NULL,
  `status` enum('active','removed') NOT NULL DEFAULT 'active',
  `is_public` tinyint(1) NOT NULL DEFAULT '0',
  `max_review_load` smallint DEFAULT NULL,
  `added_by` char(36) DEFAULT NULL,
  `active_convenor_flag` tinyint GENERATED ALWAYS AS (if(((`role_code` = _utf8mb4'convenor') and (`status` = _utf8mb4'active')),1,NULL)) STORED,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `conference_members_role_uq` (`conference_id`,`user_id`,`role_code`),
  UNIQUE KEY `conference_members_one_convenor_uq` (`conference_id`,`active_convenor_flag`),
  KEY `conference_members_user_idx` (`user_id`,`status`),
  KEY `conference_members_conf_role_idx` (`conference_id`,`role_code`,`status`),
  KEY `conference_members_role_fk` (`role_code`),
  KEY `conference_members_added_fk` (`added_by`),
  CONSTRAINT `conference_members_added_fk` FOREIGN KEY (`added_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `conference_members_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`),
  CONSTRAINT `conference_members_role_fk` FOREIGN KEY (`role_code`) REFERENCES `roles` (`code`),
  CONSTRAINT `conference_members_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `conference_members_load_chk` CHECK (((`max_review_load` is null) or (`max_review_load` > 0)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `conference_reports`
--

DROP TABLE IF EXISTS `conference_reports`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `conference_reports` (
  `conference_id` char(36) NOT NULL,
  `body_text` text COMMENT 'Plain text',
  `pdf_path` varchar(500) DEFAULT NULL COMMENT 'Storage key; served through a backend route',
  `pdf_original_name` varchar(255) DEFAULT NULL,
  `is_published` tinyint(1) NOT NULL DEFAULT '0',
  `published_at` datetime(3) DEFAULT NULL,
  `published_by` char(36) DEFAULT NULL,
  `updated_by` char(36) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`conference_id`),
  KEY `conference_reports_pub_by_fk` (`published_by`),
  KEY `conference_reports_upd_by_fk` (`updated_by`),
  CONSTRAINT `conference_reports_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`),
  CONSTRAINT `conference_reports_pub_by_fk` FOREIGN KEY (`published_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `conference_reports_upd_by_fk` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `conference_reports_body_chk` CHECK (((`body_text` is null) or (char_length(`body_text`) <= 20000)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='One post-conference report per conference (Communication -> Conference report).';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `conference_sessions`
--

DROP TABLE IF EXISTS `conference_sessions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `conference_sessions` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `room_id` char(36) NOT NULL,
  `track_id` char(36) DEFAULT NULL,
  `slot_id` char(36) DEFAULT NULL,
  `title` varchar(300) NOT NULL,
  `session_type` enum('paper','keynote','panel','workshop','poster','opening','closing','break') NOT NULL DEFAULT 'paper',
  `description` text,
  `starts_at` datetime(3) NOT NULL,
  `ends_at` datetime(3) NOT NULL,
  `status` enum('draft','published','ongoing','completed','cancelled') NOT NULL DEFAULT 'draft',
  `timer_talk_minutes` smallint DEFAULT NULL,
  `timer_qa_minutes` smallint DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  `delivery_mode` enum('in_person','online','hybrid') NOT NULL DEFAULT 'in_person',
  `online_url` varchar(1000) DEFAULT NULL,
  `online_instructions` varchar(1000) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `conference_sessions_id_conf_uq` (`id`,`conference_id`),
  KEY `conference_sessions_room_time_idx` (`room_id`,`starts_at`,`ends_at`),
  KEY `conference_sessions_conf_time_idx` (`conference_id`,`starts_at`),
  KEY `conference_sessions_room_fk` (`room_id`,`conference_id`),
  KEY `conference_sessions_track_fk` (`track_id`,`conference_id`),
  KEY `conference_sessions_slot_fk` (`slot_id`),
  CONSTRAINT `conference_sessions_room_fk` FOREIGN KEY (`room_id`, `conference_id`) REFERENCES `rooms` (`id`, `conference_id`),
  CONSTRAINT `conference_sessions_slot_fk` FOREIGN KEY (`slot_id`) REFERENCES `schedule_slots` (`id`) ON DELETE SET NULL,
  CONSTRAINT `conference_sessions_track_fk` FOREIGN KEY (`track_id`, `conference_id`) REFERENCES `conference_tracks` (`id`, `conference_id`),
  CONSTRAINT `conference_sessions_online_url_chk` CHECK (((`online_url` is null) or regexp_like(`online_url`,_utf8mb4'^https://'))),
  CONSTRAINT `conference_sessions_time_chk` CHECK ((`ends_at` > `starts_at`)),
  CONSTRAINT `conference_sessions_timer_chk` CHECK ((((`timer_talk_minutes` is null) or (`timer_talk_minutes` between 1 and 240)) and ((`timer_qa_minutes` is null) or (`timer_qa_minutes` between 0 and 120)))),
  CONSTRAINT `conference_sessions_title_chk` CHECK ((char_length(trim(`title`)) between 2 and 300))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_0900_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `sessions_room_overlap_bi` BEFORE INSERT ON `conference_sessions` FOR EACH ROW BEGIN
  IF NEW.status <> 'cancelled' AND EXISTS (
       SELECT 1 FROM conference_sessions s
       WHERE s.room_id = NEW.room_id AND s.status <> 'cancelled'
         AND s.starts_at < NEW.ends_at AND s.ends_at > NEW.starts_at) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This room already has a session at that time.';
  END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_0900_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `sessions_room_overlap_bu` BEFORE UPDATE ON `conference_sessions` FOR EACH ROW BEGIN
  IF NEW.status <> 'cancelled' AND EXISTS (
       SELECT 1 FROM conference_sessions s
       WHERE s.id <> NEW.id AND s.room_id = NEW.room_id AND s.status <> 'cancelled'
         AND s.starts_at < NEW.ends_at AND s.ends_at > NEW.starts_at) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This room already has a session at that time.';
  END IF;
  IF (NEW.starts_at <> OLD.starts_at OR NEW.ends_at <> OLD.ends_at) AND EXISTS (
       SELECT 1 FROM presentations p
       WHERE p.session_id = NEW.id AND p.status <> 'cancelled'
         AND (p.starts_at < NEW.starts_at OR p.ends_at > NEW.ends_at)) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Some presentations would fall outside the new session time. Move them first.';
  END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

--
-- Table structure for table `conference_settings`
--

DROP TABLE IF EXISTS `conference_settings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `conference_settings` (
  `conference_id` char(36) NOT NULL,
  `review_mode` enum('open','single_blind','double_blind') NOT NULL DEFAULT 'double_blind',
  `reviews_required` smallint NOT NULL DEFAULT '3',
  `max_submissions_per_author` smallint DEFAULT NULL,
  `max_abstract_words` smallint NOT NULL DEFAULT '300',
  `max_file_size_mb` smallint NOT NULL DEFAULT '20',
  `allowed_file_types` json NOT NULL DEFAULT (json_array(_utf8mb4'pdf',_utf8mb4'doc',_utf8mb4'docx')),
  `registration_requires_payment` tinyint(1) NOT NULL DEFAULT '1',
  `registration_capacity` int DEFAULT NULL,
  `session_attendance_enabled` tinyint(1) NOT NULL DEFAULT '0',
  `certificate_min_sessions` smallint DEFAULT NULL,
  `authors_see_review_comments` tinyint(1) NOT NULL DEFAULT '1',
  `bidding_enabled` tinyint(1) NOT NULL DEFAULT '0',
  `bidding_start_at` datetime(3) DEFAULT NULL,
  `bidding_end_at` datetime(3) DEFAULT NULL,
  `default_currency` char(3) NOT NULL DEFAULT 'NPR',
  `timer_talk_minutes` smallint NOT NULL DEFAULT '15',
  `timer_qa_minutes` smallint NOT NULL DEFAULT '5',
  `review_reminders_enabled` tinyint(1) NOT NULL DEFAULT '1',
  `review_reminder_days_before` json NOT NULL DEFAULT (json_array(3,1)),
  `review_overdue_reminder_enabled` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  `public_feedback_enabled` tinyint(1) NOT NULL DEFAULT '1',
  `public_feedback_opens_at` datetime(3) DEFAULT NULL,
  `public_feedback_closes_at` datetime(3) DEFAULT NULL,
  `qa_minutes_after_end` smallint NOT NULL DEFAULT '30',
  `audience_feedback_closes_at` datetime(3) DEFAULT NULL,
  `schedule_change_emails` tinyint(1) NOT NULL DEFAULT '1',
  `audience_abstracts_enabled` tinyint(1) NOT NULL DEFAULT '1',
  `public_abstracts_enabled` tinyint(1) NOT NULL DEFAULT '0',
  `payment_instructions` text COMMENT 'Plain text: bank, account, wallet number...',
  `payment_qr_path` varchar(500) DEFAULT NULL COMMENT 'Storage key of the optional payment QR image',
  `publication_title` varchar(300) DEFAULT NULL COMMENT 'Publication title or proceedings name',
  `publication_publisher` varchar(300) DEFAULT NULL,
  `publication_isbn_issn` varchar(40) DEFAULT NULL,
  `publication_link` varchar(500) DEFAULT NULL COMMENT 'DOI prefix or proceedings link',
  `publication_date` date DEFAULT NULL COMMENT 'Expected or actual publication date',
  `publication_note` varchar(2000) DEFAULT NULL,
  PRIMARY KEY (`conference_id`),
  CONSTRAINT `conference_settings_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`),
  CONSTRAINT `conference_settings_cap_chk` CHECK (((`registration_capacity` is null) or (`registration_capacity` > 0))),
  CONSTRAINT `conference_settings_currency_chk` CHECK (regexp_like(`default_currency`,_utf8mb4'^[A-Z]{3}$',_utf8mb4'c')),
  CONSTRAINT `conference_settings_maxsub_chk` CHECK (((`max_submissions_per_author` is null) or (`max_submissions_per_author` > 0))),
  CONSTRAINT `conference_settings_qa_window_chk` CHECK ((`qa_minutes_after_end` between 0 and 1440)),
  CONSTRAINT `conference_settings_reminder_days_chk` CHECK ((json_type(`review_reminder_days_before`) = _utf8mb4'ARRAY')),
  CONSTRAINT `conference_settings_reviews_chk` CHECK ((`reviews_required` between 1 and 10)),
  CONSTRAINT `conference_settings_size_chk` CHECK ((`max_file_size_mb` between 1 and 100)),
  CONSTRAINT `conference_settings_timer_chk` CHECK (((`timer_talk_minutes` between 1 and 240) and (`timer_qa_minutes` between 0 and 120))),
  CONSTRAINT `conference_settings_types_chk` CHECK ((json_type(`allowed_file_types`) = _utf8mb4'ARRAY')),
  CONSTRAINT `conference_settings_words_chk` CHECK ((`max_abstract_words` between 50 and 2000))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `conference_speakers`
--

DROP TABLE IF EXISTS `conference_speakers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `conference_speakers` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `user_id` char(36) DEFAULT NULL,
  `full_name` varchar(200) NOT NULL,
  `designation` varchar(200) DEFAULT NULL,
  `affiliation` varchar(300) DEFAULT NULL,
  `bio` text,
  `research_topics` varchar(500) DEFAULT NULL,
  `photo_path` varchar(500) DEFAULT NULL,
  `speaker_type` enum('keynote','invited','panelist','guest') NOT NULL DEFAULT 'invited',
  `display_order` smallint NOT NULL DEFAULT '0',
  `is_public` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `conference_speakers_id_conf_uq` (`id`,`conference_id`),
  KEY `conference_speakers_conf_fk` (`conference_id`),
  KEY `conference_speakers_user_fk` (`user_id`),
  CONSTRAINT `conference_speakers_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`),
  CONSTRAINT `conference_speakers_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `conference_supporters`
--

DROP TABLE IF EXISTS `conference_supporters`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `conference_supporters` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `name` varchar(200) NOT NULL,
  `tier` enum('organizer','co_organizer','sponsor','partner','media') NOT NULL DEFAULT 'sponsor',
  `logo_path` varchar(500) DEFAULT NULL,
  `website_url` varchar(500) DEFAULT NULL,
  `display_order` smallint NOT NULL DEFAULT '0',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `conference_supporters_conf_idx` (`conference_id`,`is_active`),
  CONSTRAINT `conference_supporters_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`),
  CONSTRAINT `conference_supporters_name_chk` CHECK ((char_length(trim(`name`)) between 2 and 200)),
  CONSTRAINT `conference_supporters_web_chk` CHECK (((`website_url` is null) or regexp_like(`website_url`,_utf8mb4'^https://')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `conference_tracks`
--

DROP TABLE IF EXISTS `conference_tracks`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `conference_tracks` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `name` varchar(200) NOT NULL,
  `code` varchar(20) DEFAULT NULL,
  `description` text,
  `display_order` smallint NOT NULL DEFAULT '0',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `conference_tracks_name_uq` (`conference_id`,`name`),
  UNIQUE KEY `conference_tracks_id_conf_uq` (`id`,`conference_id`),
  CONSTRAINT `conference_tracks_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`),
  CONSTRAINT `conference_tracks_name_chk` CHECK ((char_length(trim(`name`)) between 2 and 200))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `conferences`
--

DROP TABLE IF EXISTS `conferences`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `conferences` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `slug` varchar(80) NOT NULL,
  `code` varchar(20) NOT NULL,
  `name` varchar(300) NOT NULL,
  `short_name` varchar(50) DEFAULT NULL,
  `tagline` varchar(200) DEFAULT NULL,
  `theme` varchar(300) DEFAULT NULL,
  `description` text,
  `welcome_text` text,
  `submission_guidelines` text,
  `logo_path` varchar(500) DEFAULT NULL,
  `banner_path` varchar(500) DEFAULT NULL,
  `primary_color` char(7) DEFAULT NULL,
  `venue_name` varchar(300) DEFAULT NULL,
  `address` varchar(500) DEFAULT NULL,
  `city` varchar(100) DEFAULT NULL,
  `country` char(2) DEFAULT NULL,
  `location_map_url` varchar(1000) DEFAULT NULL,
  `timezone` varchar(64) NOT NULL DEFAULT 'Asia/Kathmandu',
  `start_date` date NOT NULL,
  `end_date` date NOT NULL,
  `contact_email` varchar(254) DEFAULT NULL,
  `contact_phone` varchar(16) DEFAULT NULL,
  `website_url` varchar(500) DEFAULT NULL,
  `social_links` json DEFAULT NULL,
  `status` enum('draft','registration_open','submission_open','under_review','scheduling','published','ongoing','completed','closed') NOT NULL DEFAULT 'draft',
  `published_at` datetime(3) DEFAULT NULL,
  `created_by` char(36) DEFAULT NULL,
  `deleted_at` datetime(3) DEFAULT NULL,
  `slug_live` varchar(80) GENERATED ALWAYS AS (if((`deleted_at` is null),`slug`,NULL)) STORED,
  `code_live` varchar(20) GENERATED ALWAYS AS (if((`deleted_at` is null),`code`,NULL)) STORED,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `conferences_slug_live_uq` (`slug_live`),
  UNIQUE KEY `conferences_code_live_uq` (`code_live`),
  KEY `conferences_status_idx` (`status`,`deleted_at`),
  KEY `conferences_created_by_fk` (`created_by`),
  KEY `conferences_slug_idx` (`slug`),
  KEY `conferences_code_idx` (`code`),
  CONSTRAINT `conferences_created_by_fk` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `conferences_code_chk` CHECK (regexp_like(`code`,_utf8mb4'^[A-Z0-9]{2,20}$',_utf8mb4'c')),
  CONSTRAINT `conferences_color_chk` CHECK (((`primary_color` is null) or regexp_like(`primary_color`,_utf8mb4'^#[0-9A-Fa-f]{6}$'))),
  CONSTRAINT `conferences_country_chk` CHECK (((`country` is null) or regexp_like(`country`,_utf8mb4'^[A-Z]{2}$',_utf8mb4'c'))),
  CONSTRAINT `conferences_dates_chk` CHECK ((`end_date` >= `start_date`)),
  CONSTRAINT `conferences_map_chk` CHECK (((`location_map_url` is null) or regexp_like(`location_map_url`,_utf8mb4'^https://'))),
  CONSTRAINT `conferences_name_chk` CHECK ((char_length(trim(`name`)) between 3 and 300)),
  CONSTRAINT `conferences_slug_chk` CHECK (regexp_like(`slug`,_utf8mb4'^[a-z0-9]+(-[a-z0-9]+)*$',_utf8mb4'c')),
  CONSTRAINT `conferences_texts_chk` CHECK ((((`welcome_text` is null) or (char_length(`welcome_text`) <= 3000)) and ((`submission_guidelines` is null) or (char_length(`submission_guidelines`) <= 10000)))),
  CONSTRAINT `conferences_web_chk` CHECK (((`website_url` is null) or regexp_like(`website_url`,_utf8mb4'^https?://')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `conflicts_of_interest`
--

DROP TABLE IF EXISTS `conflicts_of_interest`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `conflicts_of_interest` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `submission_id` char(36) NOT NULL,
  `user_id` char(36) NOT NULL,
  `source` enum('author_declared','reviewer_declared','manager_flagged') NOT NULL,
  `reason` varchar(500) DEFAULT NULL,
  `created_by` char(36) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `conflicts_of_interest_uq` (`submission_id`,`user_id`),
  KEY `conflicts_of_interest_user_idx` (`user_id`),
  KEY `conflicts_creator_fk` (`created_by`),
  CONSTRAINT `conflicts_creator_fk` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `conflicts_sub_fk` FOREIGN KEY (`submission_id`) REFERENCES `submissions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `conflicts_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `deadline_extensions`
--

DROP TABLE IF EXISTS `deadline_extensions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `deadline_extensions` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_deadline_id` char(36) NOT NULL,
  `submission_id` char(36) DEFAULT NULL,
  `user_id` char(36) DEFAULT NULL,
  `new_closes_at` datetime(3) NOT NULL,
  `reason` varchar(500) DEFAULT NULL,
  `granted_by` char(36) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `deadline_extensions_deadline_idx` (`conference_deadline_id`),
  KEY `deadline_extensions_submission_idx` (`submission_id`),
  KEY `deadline_extensions_user_idx` (`user_id`),
  KEY `deadline_extensions_granter_fk` (`granted_by`),
  CONSTRAINT `deadline_extensions_deadline_fk` FOREIGN KEY (`conference_deadline_id`) REFERENCES `conference_deadlines` (`id`) ON DELETE CASCADE,
  CONSTRAINT `deadline_extensions_granter_fk` FOREIGN KEY (`granted_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `deadline_extensions_submission_fk` FOREIGN KEY (`submission_id`) REFERENCES `submissions` (`id`),
  CONSTRAINT `deadline_extensions_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `deadline_extensions_target_chk` CHECK (((`submission_id` is null) <> (`user_id` is null)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `deadline_types`
--

DROP TABLE IF EXISTS `deadline_types`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `deadline_types` (
  `code` varchar(50) NOT NULL,
  `name` varchar(100) NOT NULL,
  `is_window` tinyint(1) NOT NULL DEFAULT '1',
  `sort_order` smallint NOT NULL DEFAULT '100',
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `email_logs`
--

DROP TABLE IF EXISTS `email_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `email_logs` (
  `id` bigint NOT NULL AUTO_INCREMENT,
  `conference_id` char(36) DEFAULT NULL,
  `user_id` char(36) DEFAULT NULL,
  `recipient_email` varchar(254) NOT NULL,
  `template_key` varchar(60) NOT NULL,
  `subject` varchar(300) NOT NULL,
  `template_data` json NOT NULL DEFAULT (json_object()),
  `entity_type` varchar(50) DEFAULT NULL,
  `entity_id` char(36) DEFAULT NULL,
  `status` enum('queued','sending','sent','delivered','bounced','failed') NOT NULL DEFAULT 'queued',
  `provider_message_id` varchar(200) DEFAULT NULL,
  `error_message` varchar(1000) DEFAULT NULL,
  `attempts` smallint NOT NULL DEFAULT '0',
  `queued_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `sent_at` datetime(3) DEFAULT NULL,
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `email_logs_queue_idx` (`status`,`queued_at`),
  KEY `email_logs_conf_idx` (`conference_id`,`queued_at`),
  KEY `email_logs_user_fk` (`user_id`),
  KEY `email_logs_queued_idx` (`queued_at`),
  CONSTRAINT `email_logs_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`),
  CONSTRAINT `email_logs_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Stores template key + placeholder values only, never rendered bodies';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `email_templates`
--

DROP TABLE IF EXISTS `email_templates`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `email_templates` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) DEFAULT NULL,
  `template_key` varchar(60) NOT NULL,
  `subject` varchar(300) NOT NULL,
  `body_html` text NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `scope_key` varchar(40) GENERATED ALWAYS AS (ifnull(`conference_id`,_utf8mb4'global')) STORED,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `email_templates_scope_key_uq` (`scope_key`,`template_key`),
  KEY `email_templates_conf_fk` (`conference_id`),
  CONSTRAINT `email_templates_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`),
  CONSTRAINT `email_templates_key_chk` CHECK (regexp_like(`template_key`,_utf8mb4'^[a-z0-9_]{2,60}$',_utf8mb4'c'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `feedback_answers`
--

DROP TABLE IF EXISTS `feedback_answers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `feedback_answers` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `response_id` char(36) NOT NULL,
  `question_id` char(36) NOT NULL,
  `rating` tinyint DEFAULT NULL,
  `text_value` text,
  `choice_value` varchar(200) DEFAULT NULL,
  `session_id` char(36) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `feedback_answers_uq` (`response_id`,`question_id`),
  KEY `feedback_answers_question_idx` (`question_id`),
  KEY `feedback_answers_session_fk` (`session_id`),
  CONSTRAINT `feedback_answers_question_fk` FOREIGN KEY (`question_id`) REFERENCES `feedback_questions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `feedback_answers_response_fk` FOREIGN KEY (`response_id`) REFERENCES `feedback_responses` (`id`) ON DELETE CASCADE,
  CONSTRAINT `feedback_answers_session_fk` FOREIGN KEY (`session_id`) REFERENCES `conference_sessions` (`id`) ON DELETE SET NULL,
  CONSTRAINT `feedback_answers_rating_chk` CHECK (((`rating` is null) or (`rating` between 1 and 5)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Answers to feedback survey questions.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `feedback_invitations`
--

DROP TABLE IF EXISTS `feedback_invitations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `feedback_invitations` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `survey_id` char(36) NOT NULL,
  `user_id` char(36) NOT NULL,
  `sent_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `feedback_invitations_uq` (`survey_id`,`user_id`),
  KEY `feedback_invitations_user_fk` (`user_id`),
  CONSTRAINT `feedback_invitations_survey_fk` FOREIGN KEY (`survey_id`) REFERENCES `feedback_surveys` (`id`) ON DELETE CASCADE,
  CONSTRAINT `feedback_invitations_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Who has been emailed the feedback survey link (sent once each).';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `feedback_questions`
--

DROP TABLE IF EXISTS `feedback_questions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `feedback_questions` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `survey_id` char(36) NOT NULL,
  `position` smallint NOT NULL,
  `builtin_key` varchar(30) DEFAULT NULL,
  `kind` enum('rating','text','choice','session') NOT NULL,
  `prompt` varchar(300) NOT NULL,
  `options` json NOT NULL DEFAULT (json_array()),
  `is_required` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `feedback_questions_builtin_uq` (`survey_id`,`builtin_key`),
  KEY `feedback_questions_survey_idx` (`survey_id`,`position`),
  CONSTRAINT `feedback_questions_survey_fk` FOREIGN KEY (`survey_id`) REFERENCES `feedback_surveys` (`id`) ON DELETE CASCADE,
  CONSTRAINT `feedback_questions_options_chk` CHECK ((json_type(`options`) = _utf8mb4'ARRAY')),
  CONSTRAINT `feedback_questions_prompt_chk` CHECK ((char_length(trim(`prompt`)) between 2 and 300))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Questions of a feedback survey; builtin_key marks the standard ones.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `feedback_responses`
--

DROP TABLE IF EXISTS `feedback_responses`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `feedback_responses` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `survey_id` char(36) NOT NULL,
  `conference_id` char(36) NOT NULL,
  `user_id` char(36) NOT NULL,
  `is_anonymous` tinyint(1) NOT NULL DEFAULT '0',
  `submitted_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `feedback_responses_once_uq` (`survey_id`,`user_id`),
  KEY `feedback_responses_conf_idx` (`conference_id`),
  KEY `feedback_responses_survey_fk` (`survey_id`,`conference_id`),
  KEY `feedback_responses_user_fk` (`user_id`),
  CONSTRAINT `feedback_responses_survey_fk` FOREIGN KEY (`survey_id`, `conference_id`) REFERENCES `feedback_surveys` (`id`, `conference_id`) ON DELETE CASCADE,
  CONSTRAINT `feedback_responses_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='One response per person per survey; user_id is for de-duplication only when is_anonymous.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `feedback_surveys`
--

DROP TABLE IF EXISTS `feedback_surveys`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `feedback_surveys` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `title` varchar(200) NOT NULL,
  `intro` varchar(2000) DEFAULT NULL,
  `is_open` tinyint(1) NOT NULL DEFAULT '0',
  `opens_at` datetime(3) DEFAULT NULL,
  `closes_at` datetime(3) DEFAULT NULL,
  `allow_anonymous` tinyint(1) NOT NULL DEFAULT '1',
  `created_by` char(36) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `feedback_surveys_conf_uq` (`conference_id`),
  UNIQUE KEY `feedback_surveys_id_conf_uq` (`id`,`conference_id`),
  KEY `feedback_surveys_creator_fk` (`created_by`),
  CONSTRAINT `feedback_surveys_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`),
  CONSTRAINT `feedback_surveys_creator_fk` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `feedback_surveys_dates_chk` CHECK (((`opens_at` is null) or (`closes_at` is null) or (`closes_at` > `opens_at`))),
  CONSTRAINT `feedback_surveys_title_chk` CHECK ((char_length(trim(`title`)) between 2 and 200))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='One post-conference feedback survey per conference.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `notifications`
--

DROP TABLE IF EXISTS `notifications`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `notifications` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `user_id` char(36) NOT NULL,
  `conference_id` char(36) DEFAULT NULL,
  `type` enum('submission','review','acceptance','rejection','deadline','schedule','payment','certificate','announcement','system') NOT NULL,
  `title` varchar(200) NOT NULL,
  `body` varchar(2000) DEFAULT NULL,
  `link_path` varchar(500) DEFAULT NULL,
  `entity_type` varchar(50) DEFAULT NULL,
  `entity_id` char(36) DEFAULT NULL,
  `read_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `notifications_user_idx` (`user_id`,`read_at`,`created_at`),
  KEY `notifications_conf_fk` (`conference_id`),
  CONSTRAINT `notifications_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`),
  CONSTRAINT `notifications_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `payment_webhook_events`
--

DROP TABLE IF EXISTS `payment_webhook_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `payment_webhook_events` (
  `id` bigint NOT NULL AUTO_INCREMENT,
  `provider` varchar(40) NOT NULL,
  `provider_event_id` varchar(200) NOT NULL,
  `payment_id` char(36) DEFAULT NULL,
  `payload` json NOT NULL,
  `signature_valid` tinyint(1) NOT NULL,
  `received_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `processed_at` datetime(3) DEFAULT NULL,
  `processing_error` varchar(1000) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `payment_webhook_events_uq` (`provider`,`provider_event_id`),
  KEY `payment_webhook_events_payment_fk` (`payment_id`),
  CONSTRAINT `payment_webhook_events_payment_fk` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `payments`
--

DROP TABLE IF EXISTS `payments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `payments` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `registration_id` char(36) NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `currency` char(3) NOT NULL,
  `method` enum('esewa','khalti','fonepay','stripe','bank_transfer','cash','other') NOT NULL,
  `provider` varchar(40) NOT NULL DEFAULT 'manual',
  `provider_transaction_id` varchar(200) DEFAULT NULL,
  `provider_reference` varchar(200) DEFAULT NULL,
  `idempotency_key` char(36) NOT NULL DEFAULT (uuid()),
  `status` enum('pending','successful','failed','refunded','cancelled') NOT NULL DEFAULT 'pending',
  `failure_reason` varchar(500) DEFAULT NULL,
  `refunded_amount` decimal(12,2) NOT NULL DEFAULT '0.00',
  `recorded_by` char(36) DEFAULT NULL,
  `verified_at` datetime(3) DEFAULT NULL,
  `paid_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `payments_idempotency_uq` (`idempotency_key`),
  UNIQUE KEY `payments_provider_txn_uq` (`provider`,`provider_transaction_id`),
  KEY `payments_conf_status_idx` (`conference_id`,`status`),
  KEY `payments_registration_fk` (`registration_id`,`conference_id`),
  KEY `payments_recorder_fk` (`recorded_by`),
  CONSTRAINT `payments_recorder_fk` FOREIGN KEY (`recorded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `payments_registration_fk` FOREIGN KEY (`registration_id`, `conference_id`) REFERENCES `registrations` (`id`, `conference_id`),
  CONSTRAINT `payments_amount_chk` CHECK ((`amount` > 0)),
  CONSTRAINT `payments_refund_chk` CHECK (((`refunded_amount` >= 0) and (`refunded_amount` <= `amount`)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `permissions`
--

DROP TABLE IF EXISTS `permissions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `permissions` (
  `code` varchar(60) NOT NULL,
  `module` varchar(40) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`code`),
  CONSTRAINT `permissions_code_chk` CHECK (regexp_like(`code`,_utf8mb4'^[a-z_]+\\.[a-z_]+$',_utf8mb4'c'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `platform_settings`
--

DROP TABLE IF EXISTS `platform_settings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `platform_settings` (
  `setting_key` varchar(80) NOT NULL,
  `setting_value` json NOT NULL,
  `updated_by` char(36) DEFAULT NULL,
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`setting_key`),
  KEY `platform_settings_user_fk` (`updated_by`),
  CONSTRAINT `platform_settings_user_fk` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `platform_user_roles`
--

DROP TABLE IF EXISTS `platform_user_roles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `platform_user_roles` (
  `user_id` char(36) NOT NULL,
  `role_code` varchar(40) NOT NULL,
  `granted_by` char(36) DEFAULT NULL,
  `granted_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`user_id`,`role_code`),
  KEY `platform_user_roles_role_idx` (`role_code`),
  KEY `platform_user_roles_granter_fk` (`granted_by`),
  CONSTRAINT `platform_user_roles_granter_fk` FOREIGN KEY (`granted_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `platform_user_roles_role_fk` FOREIGN KEY (`role_code`) REFERENCES `roles` (`code`),
  CONSTRAINT `platform_user_roles_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `presentations`
--

DROP TABLE IF EXISTS `presentations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `presentations` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `session_id` char(36) NOT NULL,
  `submission_id` char(36) DEFAULT NULL,
  `speaker_id` char(36) DEFAULT NULL,
  `title` varchar(300) DEFAULT NULL,
  `presenter_user_id` char(36) DEFAULT NULL,
  `starts_at` datetime(3) NOT NULL,
  `ends_at` datetime(3) NOT NULL,
  `presentation_order` smallint NOT NULL,
  `status` enum('scheduled','confirmed','presented','absent','cancelled') NOT NULL DEFAULT 'scheduled',
  `marked_by` char(36) DEFAULT NULL,
  `marked_at` datetime(3) DEFAULT NULL,
  `notes` varchar(1000) DEFAULT NULL,
  `active_flag` tinyint GENERATED ALWAYS AS (if((`status` <> _utf8mb4'cancelled'),1,NULL)) STORED,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `presentations_submission_once_uq` (`submission_id`,`active_flag`),
  UNIQUE KEY `presentations_session_order_uq` (`session_id`,`presentation_order`,`active_flag`),
  KEY `presentations_presenter_idx` (`presenter_user_id`,`starts_at`),
  KEY `presentations_conf_time_idx` (`conference_id`,`starts_at`),
  KEY `presentations_session_fk` (`session_id`,`conference_id`),
  KEY `presentations_submission_fk` (`submission_id`,`conference_id`),
  KEY `presentations_speaker_fk` (`speaker_id`,`conference_id`),
  KEY `presentations_marker_fk` (`marked_by`),
  CONSTRAINT `presentations_marker_fk` FOREIGN KEY (`marked_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `presentations_presenter_fk` FOREIGN KEY (`presenter_user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `presentations_session_fk` FOREIGN KEY (`session_id`, `conference_id`) REFERENCES `conference_sessions` (`id`, `conference_id`),
  CONSTRAINT `presentations_speaker_fk` FOREIGN KEY (`speaker_id`, `conference_id`) REFERENCES `conference_speakers` (`id`, `conference_id`),
  CONSTRAINT `presentations_submission_fk` FOREIGN KEY (`submission_id`, `conference_id`) REFERENCES `submissions` (`id`, `conference_id`),
  CONSTRAINT `presentations_order_chk` CHECK ((`presentation_order` > 0)),
  CONSTRAINT `presentations_source_chk` CHECK (((`submission_id` is null) <> (`speaker_id` is null))),
  CONSTRAINT `presentations_time_chk` CHECK ((`ends_at` > `starts_at`)),
  CONSTRAINT `presentations_title_chk` CHECK (((`submission_id` is not null) or (`title` is not null)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_0900_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `presentations_rules_bi` BEFORE INSERT ON `presentations` FOR EACH ROW BEGIN
  DECLARE v_start DATETIME(3);
  DECLARE v_end   DATETIME(3);
  SELECT starts_at, ends_at INTO v_start, v_end FROM conference_sessions WHERE id = NEW.session_id;

  IF NEW.starts_at < v_start OR NEW.ends_at > v_end THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A presentation must fit inside its session time.';
  END IF;
  IF NEW.status <> 'cancelled' THEN
    IF EXISTS (SELECT 1 FROM presentations p
               WHERE p.session_id = NEW.session_id AND p.status <> 'cancelled'
                 AND p.starts_at < NEW.ends_at AND p.ends_at > NEW.starts_at) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Another presentation in this session overlaps that time.';
    END IF;
    IF NEW.presenter_user_id IS NOT NULL THEN
      IF EXISTS (SELECT 1 FROM presentations p
                 WHERE p.presenter_user_id = NEW.presenter_user_id AND p.status <> 'cancelled'
                   AND p.starts_at < NEW.ends_at AND p.ends_at > NEW.starts_at) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This presenter already has another presentation at that time.';
      END IF;
      IF EXISTS (SELECT 1 FROM session_chairs c JOIN conference_sessions s ON s.id = c.session_id
                 WHERE c.user_id = NEW.presenter_user_id AND s.status <> 'cancelled'
                   AND s.id <> NEW.session_id
                   AND s.starts_at < NEW.ends_at AND s.ends_at > NEW.starts_at) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This presenter is chairing another session at that time.';
      END IF;
    END IF;
  END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_0900_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `presentations_rules_bu` BEFORE UPDATE ON `presentations` FOR EACH ROW BEGIN
  DECLARE v_start DATETIME(3);
  DECLARE v_end   DATETIME(3);
  SELECT starts_at, ends_at INTO v_start, v_end FROM conference_sessions WHERE id = NEW.session_id;

  IF NEW.starts_at < v_start OR NEW.ends_at > v_end THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A presentation must fit inside its session time.';
  END IF;
  IF NEW.status <> 'cancelled' THEN
    IF EXISTS (SELECT 1 FROM presentations p
               WHERE p.id <> NEW.id AND p.session_id = NEW.session_id AND p.status <> 'cancelled'
                 AND p.starts_at < NEW.ends_at AND p.ends_at > NEW.starts_at) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Another presentation in this session overlaps that time.';
    END IF;
    IF NEW.presenter_user_id IS NOT NULL AND EXISTS (
         SELECT 1 FROM presentations p
         WHERE p.id <> NEW.id AND p.presenter_user_id = NEW.presenter_user_id AND p.status <> 'cancelled'
           AND p.starts_at < NEW.ends_at AND p.ends_at > NEW.starts_at) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This presenter already has another presentation at that time.';
    END IF;
  END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

--
-- Table structure for table `registration_categories`
--

DROP TABLE IF EXISTS `registration_categories`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `registration_categories` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `code` varchar(40) NOT NULL,
  `name` varchar(100) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `requires_proof` tinyint(1) NOT NULL DEFAULT '0',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `display_order` smallint NOT NULL DEFAULT '0',
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `registration_categories_code_uq` (`conference_id`,`code`),
  UNIQUE KEY `registration_categories_id_conf_uq` (`id`,`conference_id`),
  CONSTRAINT `registration_categories_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`),
  CONSTRAINT `registration_categories_code_chk` CHECK (regexp_like(`code`,_utf8mb4'^[a-z0-9_]{2,40}$',_utf8mb4'c'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `registration_fees`
--

DROP TABLE IF EXISTS `registration_fees`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `registration_fees` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `category_id` char(36) NOT NULL,
  `fee_type` enum('early_bird','regular','late','on_site') NOT NULL DEFAULT 'regular',
  `amount` decimal(12,2) NOT NULL,
  `currency` char(3) NOT NULL,
  `valid_from` datetime(3) NOT NULL,
  `valid_until` datetime(3) NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `registration_fees_category_idx` (`category_id`,`valid_from`),
  CONSTRAINT `registration_fees_category_fk` FOREIGN KEY (`category_id`) REFERENCES `registration_categories` (`id`),
  CONSTRAINT `registration_fees_amount_chk` CHECK ((`amount` >= 0)),
  CONSTRAINT `registration_fees_currency_chk` CHECK (regexp_like(`currency`,_utf8mb4'^[A-Z]{3}$',_utf8mb4'c')),
  CONSTRAINT `registration_fees_window_chk` CHECK ((`valid_until` > `valid_from`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_0900_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `fees_overlap_bi` BEFORE INSERT ON `registration_fees` FOR EACH ROW BEGIN
  IF NEW.is_active AND EXISTS (
       SELECT 1 FROM registration_fees f
       WHERE f.category_id = NEW.category_id AND f.is_active
         AND f.valid_from < NEW.valid_until AND f.valid_until > NEW.valid_from) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This category already has an active price for part of that period.';
  END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_0900_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `fees_overlap_bu` BEFORE UPDATE ON `registration_fees` FOR EACH ROW BEGIN
  IF NEW.is_active AND EXISTS (
       SELECT 1 FROM registration_fees f
       WHERE f.id <> NEW.id AND f.category_id = NEW.category_id AND f.is_active
         AND f.valid_from < NEW.valid_until AND f.valid_until > NEW.valid_from) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This category already has an active price for part of that period.';
  END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

--
-- Table structure for table `registrations`
--

DROP TABLE IF EXISTS `registrations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `registrations` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `user_id` char(36) NOT NULL,
  `category_id` char(36) NOT NULL,
  `fee_id` char(36) DEFAULT NULL,
  `registration_number` varchar(40) NOT NULL,
  `status` enum('pending','confirmed','waitlisted','cancelled') NOT NULL DEFAULT 'pending',
  `amount_due` decimal(12,2) NOT NULL,
  `currency` char(3) NOT NULL,
  `waiver_reason` varchar(500) DEFAULT NULL,
  `waived_by` char(36) DEFAULT NULL,
  `proof_path` varchar(500) DEFAULT NULL,
  `qr_token` char(48) NOT NULL,
  `printed_at` datetime(3) DEFAULT NULL,
  `active_flag` tinyint GENERATED ALWAYS AS (if((`status` <> _utf8mb4'cancelled'),1,NULL)) STORED,
  `registered_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `confirmed_at` datetime(3) DEFAULT NULL,
  `cancelled_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  `receipt_path` varchar(500) DEFAULT NULL COMMENT 'Private storage key; served only through a permission-checked route',
  `receipt_original_name` varchar(255) DEFAULT NULL,
  `receipt_mime_type` varchar(100) DEFAULT NULL,
  `receipt_amount` decimal(12,2) DEFAULT NULL,
  `receipt_paid_on` date DEFAULT NULL,
  `receipt_reference` varchar(120) DEFAULT NULL,
  `receipt_uploaded_at` datetime(3) DEFAULT NULL,
  `rejection_reason` varchar(500) DEFAULT NULL,
  `rejected_at` datetime(3) DEFAULT NULL,
  `rejected_by` char(36) DEFAULT NULL,
  `ticket_revoked_at` datetime(3) DEFAULT NULL COMMENT 'Set while the QR ticket is revoked; cleared by a reissue',
  `ticket_revoked_reason` varchar(500) DEFAULT NULL,
  `ticket_issued_at` datetime(3) DEFAULT NULL COMMENT 'When the current qr_token was reissued; NULL = original token',
  PRIMARY KEY (`id`),
  UNIQUE KEY `registrations_number_uq` (`registration_number`),
  UNIQUE KEY `registrations_qr_uq` (`qr_token`),
  UNIQUE KEY `registrations_id_conf_uq` (`id`,`conference_id`),
  UNIQUE KEY `registrations_one_active_uq` (`conference_id`,`user_id`,`active_flag`),
  KEY `registrations_conf_status_idx` (`conference_id`,`status`),
  KEY `registrations_conf_registered_idx` (`conference_id`,`registered_at`),
  KEY `registrations_user_idx` (`user_id`),
  KEY `registrations_category_fk` (`category_id`,`conference_id`),
  KEY `registrations_fee_fk` (`fee_id`),
  KEY `registrations_waiver_fk` (`waived_by`),
  KEY `registrations_rejected_by_fk` (`rejected_by`),
  CONSTRAINT `registrations_category_fk` FOREIGN KEY (`category_id`, `conference_id`) REFERENCES `registration_categories` (`id`, `conference_id`),
  CONSTRAINT `registrations_fee_fk` FOREIGN KEY (`fee_id`) REFERENCES `registration_fees` (`id`),
  CONSTRAINT `registrations_rejected_by_fk` FOREIGN KEY (`rejected_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `registrations_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `registrations_waiver_fk` FOREIGN KEY (`waived_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `registrations_amount_chk` CHECK ((`amount_due` >= 0)),
  CONSTRAINT `registrations_receipt_amount_chk` CHECK (((`receipt_amount` is null) or (`receipt_amount` >= 0)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='qr_token is a random secret; the QR image is generated on the fly';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `review_assignments`
--

DROP TABLE IF EXISTS `review_assignments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `review_assignments` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `submission_id` char(36) NOT NULL,
  `reviewer_id` char(36) NOT NULL,
  `round` smallint NOT NULL,
  `status` enum('assigned','in_progress','completed','declined','cancelled') NOT NULL DEFAULT 'assigned',
  `assigned_by` char(36) DEFAULT NULL,
  `assigned_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `due_at` datetime(3) NOT NULL,
  `responded_at` datetime(3) DEFAULT NULL,
  `completed_at` datetime(3) DEFAULT NULL,
  `cancel_reason` varchar(500) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `review_assignments_uq` (`submission_id`,`reviewer_id`,`round`),
  KEY `review_assignments_reviewer_idx` (`reviewer_id`,`status`),
  KEY `review_assignments_conf_idx` (`conference_id`,`status`),
  KEY `review_assignments_due_idx` (`due_at`),
  KEY `review_assignments_sub_fk` (`submission_id`,`conference_id`),
  KEY `review_assignments_assigner_fk` (`assigned_by`),
  CONSTRAINT `review_assignments_assigner_fk` FOREIGN KEY (`assigned_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `review_assignments_reviewer_fk` FOREIGN KEY (`reviewer_id`) REFERENCES `users` (`id`),
  CONSTRAINT `review_assignments_sub_fk` FOREIGN KEY (`submission_id`, `conference_id`) REFERENCES `submissions` (`id`, `conference_id`),
  CONSTRAINT `review_assignments_round_chk` CHECK ((`round` between 1 and 10))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Overdue is computed (due_at < now and assigned/in_progress), never stored';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `review_bids`
--

DROP TABLE IF EXISTS `review_bids`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `review_bids` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `submission_id` char(36) NOT NULL,
  `reviewer_id` char(36) NOT NULL,
  `preference` enum('want','can','not_interested','conflict') NOT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `review_bids_uq` (`submission_id`,`reviewer_id`),
  KEY `review_bids_conf_reviewer_idx` (`conference_id`,`reviewer_id`),
  KEY `review_bids_sub_fk` (`submission_id`,`conference_id`),
  KEY `review_bids_reviewer_fk` (`reviewer_id`),
  CONSTRAINT `review_bids_reviewer_fk` FOREIGN KEY (`reviewer_id`) REFERENCES `users` (`id`),
  CONSTRAINT `review_bids_sub_fk` FOREIGN KEY (`submission_id`, `conference_id`) REFERENCES `submissions` (`id`, `conference_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Reviewer bids (want/can/not_interested/conflict) from the reviewer portal Bid on papers screen.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `review_reminders`
--

DROP TABLE IF EXISTS `review_reminders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `review_reminders` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `assignment_id` char(36) NOT NULL,
  `kind` varchar(20) NOT NULL,
  `sent_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `triggered_by` char(36) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `review_reminders_uq` (`assignment_id`,`kind`),
  KEY `review_reminders_user_fk` (`triggered_by`),
  CONSTRAINT `review_reminders_assignment_fk` FOREIGN KEY (`assignment_id`) REFERENCES `review_assignments` (`id`),
  CONSTRAINT `review_reminders_user_fk` FOREIGN KEY (`triggered_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Which automatic review-due reminder (kind = before_<days> or overdue) has been sent for each assignment, so it is sent at most once.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `reviewer_tracks`
--

DROP TABLE IF EXISTS `reviewer_tracks`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `reviewer_tracks` (
  `conference_id` char(36) NOT NULL,
  `user_id` char(36) NOT NULL,
  `track_id` char(36) NOT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`conference_id`,`user_id`,`track_id`),
  KEY `reviewer_tracks_user_idx` (`user_id`),
  KEY `reviewer_tracks_track_fk` (`track_id`,`conference_id`),
  CONSTRAINT `reviewer_tracks_track_fk` FOREIGN KEY (`track_id`, `conference_id`) REFERENCES `conference_tracks` (`id`, `conference_id`),
  CONSTRAINT `reviewer_tracks_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `reviews`
--

DROP TABLE IF EXISTS `reviews`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `reviews` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `assignment_id` char(36) NOT NULL,
  `originality` tinyint DEFAULT NULL,
  `quality` tinyint DEFAULT NULL,
  `relevance` tinyint DEFAULT NULL,
  `methodology` tinyint DEFAULT NULL,
  `overall_score` tinyint DEFAULT NULL,
  `confidence` tinyint DEFAULT NULL,
  `recommendation` enum('accept','minor_revision','major_revision','reject') DEFAULT NULL,
  `comments_to_author` text,
  `confidential_comments` text,
  `status` enum('draft','submitted') NOT NULL DEFAULT 'draft',
  `submitted_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `reviews_assignment_uq` (`assignment_id`),
  CONSTRAINT `reviews_assignment_fk` FOREIGN KEY (`assignment_id`) REFERENCES `review_assignments` (`id`),
  CONSTRAINT `reviews_complete_chk` CHECK (((`status` = _utf8mb4'draft') or ((`originality` is not null) and (`quality` is not null) and (`relevance` is not null) and (`methodology` is not null) and (`overall_score` is not null) and (`confidence` is not null) and (`recommendation` is not null) and (`comments_to_author` is not null)))),
  CONSTRAINT `reviews_scores_chk` CHECK ((((`originality` is null) or (`originality` between 1 and 5)) and ((`quality` is null) or (`quality` between 1 and 5)) and ((`relevance` is null) or (`relevance` between 1 and 5)) and ((`methodology` is null) or (`methodology` between 1 and 5)) and ((`overall_score` is null) or (`overall_score` between 1 and 5)) and ((`confidence` is null) or (`confidence` between 1 and 5))))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_0900_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `reviews_lock_bu` BEFORE UPDATE ON `reviews` FOR EACH ROW BEGIN
  IF OLD.status = 'submitted' AND IFNULL(@app_allow_review_reopen, 0) <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Submitted reviews are locked. Ask the convenor to reopen it.';
  END IF;
  IF NEW.status = 'submitted' AND OLD.status = 'draft' THEN
    SET NEW.submitted_at = CURRENT_TIMESTAMP(3);
  END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

--
-- Table structure for table `role_permissions`
--

DROP TABLE IF EXISTS `role_permissions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `role_permissions` (
  `role_code` varchar(40) NOT NULL,
  `permission_code` varchar(60) NOT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`role_code`,`permission_code`),
  KEY `role_permissions_perm_idx` (`permission_code`),
  CONSTRAINT `role_permissions_perm_fk` FOREIGN KEY (`permission_code`) REFERENCES `permissions` (`code`) ON DELETE CASCADE,
  CONSTRAINT `role_permissions_role_fk` FOREIGN KEY (`role_code`) REFERENCES `roles` (`code`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `role_requests`
--

DROP TABLE IF EXISTS `role_requests`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `role_requests` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `user_id` char(36) NOT NULL,
  `conference_id` char(36) NOT NULL,
  `role_code` enum('author','reviewer','session_chair','staff','manager') NOT NULL,
  `status` enum('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  `note` varchar(500) DEFAULT NULL,
  `reject_reason` varchar(500) DEFAULT NULL,
  `reviewed_by` char(36) DEFAULT NULL,
  `reviewed_at` datetime(3) DEFAULT NULL,
  `pending_flag` tinyint GENERATED ALWAYS AS (if((`status` = _utf8mb4'pending'),1,NULL)) STORED,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `role_requests_one_pending_uq` (`user_id`,`conference_id`,`role_code`,`pending_flag`),
  KEY `role_requests_conf_status_idx` (`conference_id`,`status`),
  KEY `role_requests_reviewer_fk` (`reviewed_by`),
  CONSTRAINT `role_requests_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`),
  CONSTRAINT `role_requests_reviewer_fk` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `role_requests_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `role_requests_reason_chk` CHECK (((`status` <> _utf8mb4'rejected') or (`reject_reason` is not null)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `roles`
--

DROP TABLE IF EXISTS `roles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `roles` (
  `code` varchar(40) NOT NULL,
  `name` varchar(100) NOT NULL,
  `scope` enum('platform','conference','derived') NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`code`),
  CONSTRAINT `roles_code_chk` CHECK (regexp_like(`code`,_utf8mb4'^[a-z_]{2,40}$',_utf8mb4'c'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `rooms`
--

DROP TABLE IF EXISTS `rooms`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `rooms` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `name` varchar(100) NOT NULL,
  `room_number` varchar(40) DEFAULT NULL,
  `building` varchar(100) DEFAULT NULL,
  `floor` varchar(40) DEFAULT NULL,
  `capacity` int DEFAULT NULL,
  `equipment` json NOT NULL DEFAULT (json_array()),
  `description` varchar(500) DEFAULT NULL,
  `status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `rooms_name_uq` (`conference_id`,`name`),
  UNIQUE KEY `rooms_id_conf_uq` (`id`,`conference_id`),
  CONSTRAINT `rooms_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`),
  CONSTRAINT `rooms_capacity_chk` CHECK (((`capacity` is null) or (`capacity` > 0)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `schedule_changes`
--

DROP TABLE IF EXISTS `schedule_changes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `schedule_changes` (
  `id` bigint NOT NULL AUTO_INCREMENT,
  `conference_id` char(36) NOT NULL,
  `session_id` char(36) NOT NULL,
  `change_kinds` json NOT NULL,
  `summary` varchar(500) NOT NULL,
  `changed_by` char(36) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `emailed_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `schedule_changes_session_idx` (`session_id`,`created_at`),
  KEY `schedule_changes_pending_idx` (`conference_id`,`emailed_at`,`created_at`),
  KEY `schedule_changes_session_fk` (`session_id`,`conference_id`),
  KEY `schedule_changes_user_fk` (`changed_by`),
  CONSTRAINT `schedule_changes_session_fk` FOREIGN KEY (`session_id`, `conference_id`) REFERENCES `conference_sessions` (`id`, `conference_id`) ON DELETE CASCADE,
  CONSTRAINT `schedule_changes_user_fk` FOREIGN KEY (`changed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `schedule_changes_kinds_chk` CHECK (((json_type(`change_kinds`) = _utf8mb4'ARRAY') and (json_length(`change_kinds`) > 0)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Programme changes shown to the Audience; emailed_at NULL = still waiting for the 15-minute summary email.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `schedule_slots`
--

DROP TABLE IF EXISTS `schedule_slots`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `schedule_slots` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `label` varchar(100) NOT NULL,
  `starts_at` datetime(3) NOT NULL,
  `ends_at` datetime(3) NOT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `schedule_slots_conf_fk` (`conference_id`),
  CONSTRAINT `schedule_slots_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`),
  CONSTRAINT `schedule_slots_time_chk` CHECK ((`ends_at` > `starts_at`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `schema_changes`
--

DROP TABLE IF EXISTS `schema_changes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `schema_changes` (
  `change_id` varchar(100) NOT NULL COMMENT 'File name without .sql, e.g. 2026-12-15_attendance',
  `file_sha256` char(64) NOT NULL COMMENT 'SHA-256 of the change file with carriage returns removed',
  `status` enum('applying','applied','failed','rolling_back','rolled_back') NOT NULL,
  `started_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `finished_at` datetime(3) DEFAULT NULL,
  `applied_by` varchar(288) NOT NULL COMMENT 'MySQL account that ran it',
  `detail` varchar(500) DEFAULT NULL COMMENT 'Error, or how an earlier change was recognised (adopted)',
  PRIMARY KEY (`change_id`),
  CONSTRAINT `schema_changes_id_chk` CHECK (regexp_like(`change_id`,_utf8mb4'^[0-9]{4}-[0-9]{2}-[0-9]{2}_[a-z0-9_]+$')),
  CONSTRAINT `schema_changes_sha_chk` CHECK (regexp_like(`file_sha256`,_utf8mb4'^[0-9a-f]{64}$'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Reviewed schema changes applied to this database (scripts/db-changes.sh)';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `session_attendance`
--

DROP TABLE IF EXISTS `session_attendance`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `session_attendance` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `session_id` char(36) NOT NULL,
  `user_id` char(36) NOT NULL,
  `registration_id` char(36) NOT NULL,
  `checked_in_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `method` enum('qr','manual','online') NOT NULL DEFAULT 'manual',
  `recorded_by` char(36) DEFAULT NULL,
  `voided_at` datetime(3) DEFAULT NULL COMMENT 'Set by an audited correction; voided rows are not attendance',
  PRIMARY KEY (`id`),
  UNIQUE KEY `session_attendance_once_uq` (`session_id`,`user_id`),
  KEY `session_attendance_user_idx` (`user_id`),
  KEY `session_attendance_recorder_fk` (`recorded_by`),
  KEY `session_attendance_session_live_fk` (`session_id`,`conference_id`,`voided_at`),
  KEY `session_attendance_registration_live_fk` (`registration_id`,`conference_id`,`voided_at`),
  KEY `session_attendance_conf_live_idx` (`conference_id`,`voided_at`,`registration_id`),
  CONSTRAINT `session_attendance_recorder_fk` FOREIGN KEY (`recorded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `session_attendance_registration_fk` FOREIGN KEY (`registration_id`, `conference_id`) REFERENCES `registrations` (`id`, `conference_id`),
  CONSTRAINT `session_attendance_session_fk` FOREIGN KEY (`session_id`, `conference_id`) REFERENCES `conference_sessions` (`id`, `conference_id`),
  CONSTRAINT `session_attendance_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `session_chairs`
--

DROP TABLE IF EXISTS `session_chairs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `session_chairs` (
  `session_id` char(36) NOT NULL,
  `user_id` char(36) NOT NULL,
  `chair_role` enum('chair','co_chair') NOT NULL DEFAULT 'chair',
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`session_id`,`user_id`),
  KEY `session_chairs_user_idx` (`user_id`),
  CONSTRAINT `session_chairs_session_fk` FOREIGN KEY (`session_id`) REFERENCES `conference_sessions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `session_chairs_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_0900_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `session_chairs_overlap_bi` BEFORE INSERT ON `session_chairs` FOR EACH ROW BEGIN
  DECLARE v_start DATETIME(3);
  DECLARE v_end   DATETIME(3);
  SELECT starts_at, ends_at INTO v_start, v_end FROM conference_sessions WHERE id = NEW.session_id;

  IF EXISTS (SELECT 1 FROM session_chairs c JOIN conference_sessions s ON s.id = c.session_id
             WHERE c.user_id = NEW.user_id AND s.status <> 'cancelled'
               AND s.starts_at < v_end AND s.ends_at > v_start) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This person already chairs another session at that time.';
  END IF;
  IF EXISTS (SELECT 1 FROM presentations p
             WHERE p.presenter_user_id = NEW.user_id AND p.status <> 'cancelled'
               AND p.session_id <> NEW.session_id
               AND p.starts_at < v_end AND p.ends_at > v_start) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This person is presenting in another session at that time.';
  END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

--
-- Table structure for table `session_live_settings`
--

DROP TABLE IF EXISTS `session_live_settings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `session_live_settings` (
  `session_id` char(36) NOT NULL,
  `conference_id` char(36) NOT NULL,
  `attendance_enabled` tinyint(1) DEFAULT NULL COMMENT 'NULL = follow conference_settings.session_attendance_enabled',
  `checkin_window_enforced` tinyint(1) NOT NULL DEFAULT '0',
  `checkin_opens_minutes_before` smallint NOT NULL DEFAULT '30',
  `checkin_closes_minutes_after` smallint NOT NULL DEFAULT '30',
  `required_for_certificate` tinyint(1) NOT NULL DEFAULT '0',
  `updated_by` char(36) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  `qa_state` enum('scheduled','open','closed') NOT NULL DEFAULT 'scheduled',
  `qa_premoderation` tinyint(1) NOT NULL DEFAULT '0' COMMENT 'New questions wait for approval before anyone else sees them',
  PRIMARY KEY (`session_id`),
  KEY `session_live_settings_conf_fk` (`session_id`,`conference_id`),
  KEY `session_live_settings_conf_idx` (`conference_id`,`required_for_certificate`),
  KEY `session_live_settings_actor_fk` (`updated_by`),
  CONSTRAINT `session_live_settings_actor_fk` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `session_live_settings_session_fk` FOREIGN KEY (`session_id`, `conference_id`) REFERENCES `conference_sessions` (`id`, `conference_id`) ON DELETE CASCADE,
  CONSTRAINT `session_live_settings_window_chk` CHECK (((`checkin_opens_minutes_before` between 0 and 1440) and (`checkin_closes_minutes_after` between 0 and 1440)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Per-session attendance (and Q&A) settings';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `session_poll_ballots`
--

DROP TABLE IF EXISTS `session_poll_ballots`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `session_poll_ballots` (
  `poll_id` char(36) NOT NULL,
  `user_id` char(36) NOT NULL,
  `choices` smallint NOT NULL DEFAULT '0' COMMENT 'Number of options on this ballot (kept by the vote triggers)',
  `submitted_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`poll_id`,`user_id`),
  KEY `session_poll_ballots_user_idx` (`user_id`),
  CONSTRAINT `session_poll_ballots_poll_fk` FOREIGN KEY (`poll_id`) REFERENCES `session_polls` (`id`) ON DELETE CASCADE,
  CONSTRAINT `session_poll_ballots_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `session_poll_ballots_choices_chk` CHECK ((`choices` between 0 and 20))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='One ballot per person per poll';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `session_poll_options`
--

DROP TABLE IF EXISTS `session_poll_options`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `session_poll_options` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `poll_id` char(36) NOT NULL,
  `label` varchar(200) NOT NULL,
  `position` smallint NOT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `session_poll_options_id_poll_uq` (`id`,`poll_id`),
  UNIQUE KEY `session_poll_options_position_uq` (`poll_id`,`position`),
  CONSTRAINT `session_poll_options_poll_fk` FOREIGN KEY (`poll_id`) REFERENCES `session_polls` (`id`) ON DELETE CASCADE,
  CONSTRAINT `session_poll_options_label_chk` CHECK ((char_length(trim(`label`)) between 1 and 200)),
  CONSTRAINT `session_poll_options_position_chk` CHECK ((`position` between 1 and 20))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_0900_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `session_poll_options_bi` BEFORE INSERT ON `session_poll_options` FOR EACH ROW BEGIN
  IF (SELECT status FROM session_polls WHERE id = NEW.poll_id) <> 'draft' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Answer options cannot change after the poll has been opened.';
  END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_0900_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `session_poll_options_bu` BEFORE UPDATE ON `session_poll_options` FOR EACH ROW BEGIN
  IF (SELECT status FROM session_polls WHERE id = OLD.poll_id) <> 'draft' OR NEW.poll_id <> OLD.poll_id THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Answer options cannot change after the poll has been opened.';
  END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_0900_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `session_poll_options_bd` BEFORE DELETE ON `session_poll_options` FOR EACH ROW BEGIN
  IF (SELECT status FROM session_polls WHERE id = OLD.poll_id) <> 'draft' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Answer options cannot change after the poll has been opened.';
  END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

--
-- Table structure for table `session_poll_votes`
--

DROP TABLE IF EXISTS `session_poll_votes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `session_poll_votes` (
  `poll_id` char(36) NOT NULL,
  `user_id` char(36) NOT NULL,
  `option_id` char(36) NOT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`poll_id`,`user_id`,`option_id`),
  KEY `session_poll_votes_option_fk` (`option_id`,`poll_id`),
  CONSTRAINT `session_poll_votes_ballot_fk` FOREIGN KEY (`poll_id`, `user_id`) REFERENCES `session_poll_ballots` (`poll_id`, `user_id`) ON DELETE CASCADE,
  CONSTRAINT `session_poll_votes_option_fk` FOREIGN KEY (`option_id`, `poll_id`) REFERENCES `session_poll_options` (`id`, `poll_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Options chosen on a ballot; the option must belong to the same poll';
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_0900_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `session_poll_votes_bi` BEFORE INSERT ON `session_poll_votes` FOR EACH ROW BEGIN
  DECLARE v_status VARCHAR(10);
  DECLARE v_multiple TINYINT;
  DECLARE v_max SMALLINT;
  DECLARE v_choices SMALLINT;
  SELECT status, allow_multiple, max_choices INTO v_status, v_multiple, v_max FROM session_polls WHERE id = NEW.poll_id;
  IF v_status <> 'open' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This poll is not open for voting.';
  END IF;
  SELECT choices INTO v_choices FROM session_poll_ballots WHERE poll_id = NEW.poll_id AND user_id = NEW.user_id;
  IF v_multiple = 0 AND v_choices >= 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This poll allows one answer only.';
  END IF;
  IF v_max IS NOT NULL AND v_choices >= v_max THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Too many answers chosen for this poll.';
  END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_0900_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `session_poll_votes_ai` AFTER INSERT ON `session_poll_votes` FOR EACH ROW BEGIN
  UPDATE session_poll_ballots SET choices = choices + 1 WHERE poll_id = NEW.poll_id AND user_id = NEW.user_id;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_0900_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `session_poll_votes_ad` AFTER DELETE ON `session_poll_votes` FOR EACH ROW BEGIN
  UPDATE session_poll_ballots SET choices = choices - 1 WHERE poll_id = OLD.poll_id AND user_id = OLD.user_id;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

--
-- Table structure for table `session_polls`
--

DROP TABLE IF EXISTS `session_polls`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `session_polls` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `session_id` char(36) NOT NULL,
  `question` varchar(300) NOT NULL,
  `allow_multiple` tinyint(1) NOT NULL DEFAULT '0',
  `max_choices` smallint DEFAULT NULL COMMENT 'Multiple choice only; NULL = any number of options',
  `allow_vote_change` tinyint(1) NOT NULL DEFAULT '0',
  `results_visibility` enum('live','after_close','hidden') NOT NULL DEFAULT 'after_close',
  `status` enum('draft','open','closed') NOT NULL DEFAULT 'draft',
  `opened_at` datetime(3) DEFAULT NULL,
  `closed_at` datetime(3) DEFAULT NULL,
  `created_by` char(36) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `session_polls_session_fk` (`session_id`,`conference_id`,`status`,`created_at`),
  KEY `session_polls_creator_fk` (`created_by`),
  CONSTRAINT `session_polls_creator_fk` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `session_polls_session_fk` FOREIGN KEY (`session_id`, `conference_id`) REFERENCES `conference_sessions` (`id`, `conference_id`) ON DELETE CASCADE,
  CONSTRAINT `session_polls_choices_chk` CHECK (((`max_choices` is null) or ((`allow_multiple` = 1) and (`max_choices` between 2 and 20)))),
  CONSTRAINT `session_polls_closed_chk` CHECK (((`status` <> _utf8mb4'closed') or ((`closed_at` is not null) and (`closed_at` >= `opened_at`)))),
  CONSTRAINT `session_polls_opened_chk` CHECK (((`status` = _utf8mb4'draft') or (`opened_at` is not null))),
  CONSTRAINT `session_polls_question_chk` CHECK ((char_length(trim(`question`)) between 3 and 300))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Live polls in a session; draft -> open -> closed, never reopened';
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_0900_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `session_polls_bu` BEFORE UPDATE ON `session_polls` FOR EACH ROW BEGIN
  IF OLD.status <> 'draft' AND (NEW.question <> OLD.question OR NEW.allow_multiple <> OLD.allow_multiple
       OR NOT (NEW.max_choices <=> OLD.max_choices) OR NEW.session_id <> OLD.session_id OR NEW.conference_id <> OLD.conference_id) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A poll cannot be edited after it has been opened.';
  END IF;
  IF (OLD.status = 'closed' AND NEW.status <> 'closed') OR (OLD.status = 'open' AND NEW.status = 'draft') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A poll cannot go back to an earlier state.';
  END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

--
-- Table structure for table `session_question_votes`
--

DROP TABLE IF EXISTS `session_question_votes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `session_question_votes` (
  `question_id` char(36) NOT NULL,
  `user_id` char(36) NOT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`question_id`,`user_id`),
  KEY `session_question_votes_user_idx` (`user_id`,`created_at`),
  CONSTRAINT `session_question_votes_question_fk` FOREIGN KEY (`question_id`) REFERENCES `session_questions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `session_question_votes_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='One upvote per person per question.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `session_questions`
--

DROP TABLE IF EXISTS `session_questions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `session_questions` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `session_id` char(36) NOT NULL,
  `presentation_id` char(36) DEFAULT NULL,
  `user_id` char(36) NOT NULL,
  `body` varchar(300) NOT NULL,
  `is_anonymous` tinyint(1) NOT NULL DEFAULT '0',
  `status` enum('visible','answered','hidden','deleted','pending') NOT NULL DEFAULT 'visible',
  `vote_count` int NOT NULL DEFAULT '0',
  `moderated_by` char(36) DEFAULT NULL,
  `moderated_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  `is_highlighted` tinyint(1) NOT NULL DEFAULT '0',
  `answered_at` datetime(3) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `session_questions_session_idx` (`session_id`,`status`,`vote_count`),
  KEY `session_questions_user_idx` (`user_id`,`session_id`,`created_at`),
  KEY `session_questions_conf_idx` (`conference_id`,`created_at`),
  KEY `session_questions_session_fk` (`session_id`,`conference_id`),
  KEY `session_questions_presentation_fk` (`presentation_id`),
  KEY `session_questions_moderator_fk` (`moderated_by`),
  CONSTRAINT `session_questions_moderator_fk` FOREIGN KEY (`moderated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `session_questions_presentation_fk` FOREIGN KEY (`presentation_id`) REFERENCES `presentations` (`id`) ON DELETE SET NULL,
  CONSTRAINT `session_questions_session_fk` FOREIGN KEY (`session_id`, `conference_id`) REFERENCES `conference_sessions` (`id`, `conference_id`) ON DELETE CASCADE,
  CONSTRAINT `session_questions_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `session_questions_body_chk` CHECK ((char_length(trim(`body`)) between 1 and 300)),
  CONSTRAINT `session_questions_votes_chk` CHECK ((`vote_count` >= 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Audience Q&A questions; user_id is always kept (organisers see it) even when is_anonymous.';
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_0900_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `session_questions_bu` BEFORE UPDATE ON `session_questions` FOR EACH ROW BEGIN
  IF OLD.status = 'deleted' AND NEW.status <> 'deleted' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A deleted question cannot be restored.';
  END IF;
  IF NEW.session_id <> OLD.session_id OR NEW.conference_id <> OLD.conference_id OR NEW.user_id <> OLD.user_id THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A question cannot move to another session or person.';
  END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

--
-- Table structure for table `session_ratings`
--

DROP TABLE IF EXISTS `session_ratings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `session_ratings` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `session_id` char(36) NOT NULL,
  `user_id` char(36) NOT NULL,
  `rating` tinyint NOT NULL,
  `comment` varchar(1000) DEFAULT NULL,
  `is_anonymous` tinyint(1) NOT NULL DEFAULT '0',
  `status` enum('visible','hidden','deleted') NOT NULL DEFAULT 'visible',
  `moderated_by` char(36) DEFAULT NULL,
  `moderated_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `session_ratings_once_uq` (`session_id`,`user_id`),
  KEY `session_ratings_conf_idx` (`conference_id`,`created_at`),
  KEY `session_ratings_user_idx` (`user_id`,`created_at`),
  KEY `session_ratings_session_fk` (`session_id`,`conference_id`),
  KEY `session_ratings_moderator_fk` (`moderated_by`),
  CONSTRAINT `session_ratings_moderator_fk` FOREIGN KEY (`moderated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `session_ratings_session_fk` FOREIGN KEY (`session_id`, `conference_id`) REFERENCES `conference_sessions` (`id`, `conference_id`) ON DELETE CASCADE,
  CONSTRAINT `session_ratings_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `session_ratings_rating_chk` CHECK ((`rating` between 1 and 5))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='One rating per person per session; visible to the organisers and that session''s chairs only.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `submission_authors`
--

DROP TABLE IF EXISTS `submission_authors`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `submission_authors` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `submission_id` char(36) NOT NULL,
  `user_id` char(36) DEFAULT NULL,
  `author_order` smallint NOT NULL,
  `full_name` varchar(200) NOT NULL,
  `email` varchar(254) NOT NULL,
  `affiliation` varchar(300) DEFAULT NULL,
  `department` varchar(300) DEFAULT NULL,
  `country` char(2) DEFAULT NULL,
  `orcid` varchar(19) DEFAULT NULL,
  `is_corresponding` tinyint(1) NOT NULL DEFAULT '0',
  `corresponding_flag` tinyint GENERATED ALWAYS AS (if(`is_corresponding`,1,NULL)) STORED,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `submission_authors_order_uq` (`submission_id`,`author_order`),
  UNIQUE KEY `submission_authors_email_uq` (`submission_id`,`email`),
  UNIQUE KEY `submission_authors_one_corresponding_uq` (`submission_id`,`corresponding_flag`),
  KEY `submission_authors_user_idx` (`user_id`),
  KEY `submission_authors_email_idx` (`email`),
  CONSTRAINT `submission_authors_sub_fk` FOREIGN KEY (`submission_id`) REFERENCES `submissions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `submission_authors_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `submission_authors_corr_chk` CHECK (((0 = `is_corresponding`) or (`user_id` is not null))),
  CONSTRAINT `submission_authors_email_chk` CHECK (regexp_like(`email`,_utf8mb4'^[^@[:space:]]+@[^@[:space:]]+\\.[^@[:space:]]+$')),
  CONSTRAINT `submission_authors_order_chk` CHECK ((`author_order` between 1 and 50))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Author names are a snapshot for proceedings; user_id links accounts';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `submission_decisions`
--

DROP TABLE IF EXISTS `submission_decisions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `submission_decisions` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `submission_id` char(36) NOT NULL,
  `stage` enum('abstract','full_paper','final_approval') NOT NULL,
  `round` smallint NOT NULL,
  `decision` enum('accepted','rejected','revision_required') NOT NULL,
  `decided_by` char(36) DEFAULT NULL,
  `decided_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `comments_to_author` text,
  `internal_notes` text,
  `notified_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `submission_decisions_uq` (`submission_id`,`stage`,`round`),
  KEY `submission_decisions_user_fk` (`decided_by`),
  CONSTRAINT `submission_decisions_sub_fk` FOREIGN KEY (`submission_id`) REFERENCES `submissions` (`id`),
  CONSTRAINT `submission_decisions_user_fk` FOREIGN KEY (`decided_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_0900_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `decisions_lock_bu` BEFORE UPDATE ON `submission_decisions` FOR EACH ROW BEGIN
  IF NEW.submission_id <> OLD.submission_id OR NEW.stage <> OLD.stage
     OR NEW.round <> OLD.round OR NEW.decision <> OLD.decision THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A recorded decision cannot be changed. Record a new round instead.';
  END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

--
-- Table structure for table `submission_files`
--

DROP TABLE IF EXISTS `submission_files`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `submission_files` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `submission_id` char(36) NOT NULL,
  `file_kind` enum('abstract','full_paper','camera_ready','supplementary','slides') NOT NULL,
  `version` smallint NOT NULL,
  `storage_path` varchar(500) NOT NULL,
  `original_filename` varchar(255) NOT NULL,
  `mime_type` varchar(150) NOT NULL,
  `size_bytes` bigint NOT NULL,
  `checksum_sha256` char(64) DEFAULT NULL,
  `is_final` tinyint(1) NOT NULL DEFAULT '0',
  `status` enum('pending','active','superseded','rejected') NOT NULL DEFAULT 'active',
  `final_flag` tinyint GENERATED ALWAYS AS (if(`is_final`,1,NULL)) STORED,
  `uploaded_by` char(36) DEFAULT NULL,
  `uploaded_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `submission_files_path_uq` (`storage_path`),
  UNIQUE KEY `submission_files_version_uq` (`submission_id`,`file_kind`,`version`),
  UNIQUE KEY `submission_files_one_final_uq` (`submission_id`,`file_kind`,`final_flag`),
  KEY `submission_files_uploader_fk` (`uploaded_by`),
  CONSTRAINT `submission_files_sub_fk` FOREIGN KEY (`submission_id`) REFERENCES `submissions` (`id`),
  CONSTRAINT `submission_files_uploader_fk` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `submission_files_size_chk` CHECK ((`size_bytes` > 0)),
  CONSTRAINT `submission_files_version_chk` CHECK ((`version` > 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Files live on disk/object storage; this table is the only way to reach them';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `submission_publications`
--

DROP TABLE IF EXISTS `submission_publications`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `submission_publications` (
  `submission_id` char(36) NOT NULL,
  `conference_id` char(36) NOT NULL,
  `is_published` tinyint(1) NOT NULL DEFAULT '0',
  `published_in` varchar(300) DEFAULT NULL,
  `doi_or_link` varchar(500) DEFAULT NULL,
  `publication_date` date DEFAULT NULL,
  `updated_by` char(36) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`submission_id`),
  KEY `submission_publications_conf_idx` (`conference_id`,`is_published`),
  KEY `submission_publications_sub_fk` (`submission_id`,`conference_id`),
  KEY `submission_publications_user_fk` (`updated_by`),
  CONSTRAINT `submission_publications_sub_fk` FOREIGN KEY (`submission_id`, `conference_id`) REFERENCES `submissions` (`id`, `conference_id`),
  CONSTRAINT `submission_publications_user_fk` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Per-paper publication record (Papers tab). No row = not published.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `submission_status_history`
--

DROP TABLE IF EXISTS `submission_status_history`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `submission_status_history` (
  `id` bigint NOT NULL AUTO_INCREMENT,
  `submission_id` char(36) NOT NULL,
  `from_status` varchar(30) DEFAULT NULL,
  `to_status` varchar(30) NOT NULL,
  `changed_by` char(36) DEFAULT NULL,
  `reason` varchar(1000) DEFAULT NULL,
  `changed_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  KEY `submission_status_history_sub_idx` (`submission_id`,`changed_at`),
  KEY `submission_status_history_user_fk` (`changed_by`),
  CONSTRAINT `submission_status_history_sub_fk` FOREIGN KEY (`submission_id`) REFERENCES `submissions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `submission_status_history_user_fk` FOREIGN KEY (`changed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `submissions`
--

DROP TABLE IF EXISTS `submissions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `submissions` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `conference_id` char(36) NOT NULL,
  `track_id` char(36) NOT NULL,
  `submission_code` varchar(40) DEFAULT NULL,
  `title` varchar(300) NOT NULL,
  `abstract` text NOT NULL,
  `keywords` json NOT NULL DEFAULT (json_array()),
  `presentation_preference` enum('oral','poster','either') NOT NULL DEFAULT 'either',
  `status` enum('draft','submitted','under_review','revision_required','accepted','rejected','full_paper_pending','full_paper_submitted','final_approved','scheduled','presented','completed','withdrawn') NOT NULL DEFAULT 'draft',
  `current_round` smallint NOT NULL DEFAULT '1',
  `created_by` char(36) NOT NULL,
  `submitted_at` datetime(3) DEFAULT NULL,
  `withdrawn_at` datetime(3) DEFAULT NULL,
  `deleted_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  `audience_slides_allowed` tinyint(1) NOT NULL DEFAULT '0',
  `audience_paper_allowed` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `submissions_id_conf_uq` (`id`,`conference_id`),
  UNIQUE KEY `submissions_code_uq` (`submission_code`),
  KEY `submissions_conf_status_idx` (`conference_id`,`status`),
  KEY `submissions_created_by_idx` (`created_by`),
  KEY `submissions_track_fk` (`track_id`,`conference_id`),
  FULLTEXT KEY `submissions_title_ft` (`title`),
  CONSTRAINT `submissions_conf_fk` FOREIGN KEY (`conference_id`) REFERENCES `conferences` (`id`),
  CONSTRAINT `submissions_creator_fk` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `submissions_track_fk` FOREIGN KEY (`track_id`, `conference_id`) REFERENCES `conference_tracks` (`id`, `conference_id`),
  CONSTRAINT `submissions_kw_chk` CHECK (((json_type(`keywords`) = _utf8mb4'ARRAY') and (json_length(`keywords`) <= 10))),
  CONSTRAINT `submissions_round_chk` CHECK ((`current_round` between 1 and 10)),
  CONSTRAINT `submissions_title_chk` CHECK ((char_length(trim(`title`)) between 5 and 300))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_0900_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `submissions_history_ai` AFTER INSERT ON `submissions` FOR EACH ROW BEGIN
  INSERT INTO submission_status_history (submission_id, from_status, to_status, changed_by)
  VALUES (NEW.id, NULL, NEW.status, NEW.created_by);
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_0900_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `submissions_transition_bu` BEFORE UPDATE ON `submissions` FOR EACH ROW BEGIN
  DECLARE v_msg VARCHAR(200);
  IF NEW.conference_id <> OLD.conference_id OR NEW.created_by <> OLD.created_by THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The conference and creator of a submission cannot change.';
  END IF;

  IF NEW.status <> OLD.status AND CONCAT(OLD.status, '>', NEW.status) NOT IN (
       'draft>submitted', 'draft>withdrawn',
       'submitted>under_review', 'submitted>accepted', 'submitted>rejected',
       'submitted>revision_required', 'submitted>withdrawn',
       'under_review>accepted', 'under_review>rejected', 'under_review>revision_required',
       'under_review>withdrawn',
       'revision_required>submitted', 'revision_required>withdrawn',
       'accepted>full_paper_pending', 'accepted>full_paper_submitted', 'accepted>final_approved',
       'accepted>scheduled', 'accepted>withdrawn',
       'full_paper_pending>full_paper_submitted', 'full_paper_pending>withdrawn',
       'full_paper_submitted>final_approved', 'full_paper_submitted>revision_required',
       'full_paper_submitted>rejected', 'full_paper_submitted>withdrawn',
       'final_approved>scheduled', 'final_approved>withdrawn',
       'scheduled>presented', 'scheduled>final_approved', 'scheduled>accepted', 'scheduled>withdrawn',
       'presented>completed') THEN
    SET v_msg = CONCAT('A submission cannot move from ', OLD.status, ' to ', NEW.status, '.');
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
  END IF;

  IF NEW.status = 'submitted' AND OLD.status = 'draft' AND NEW.submitted_at IS NULL THEN
    SET NEW.submitted_at = CURRENT_TIMESTAMP(3);
  END IF;
  IF NEW.status = 'submitted' AND OLD.status = 'revision_required' THEN
    SET NEW.current_round = OLD.current_round + 1;
  END IF;
  IF NEW.status = 'withdrawn' AND OLD.status <> 'withdrawn' THEN
    SET NEW.withdrawn_at = CURRENT_TIMESTAMP(3);
  END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_0900_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `submissions_history_au` AFTER UPDATE ON `submissions` FOR EACH ROW BEGIN
  IF NEW.status <> OLD.status THEN
    INSERT INTO submission_status_history (submission_id, from_status, to_status, changed_by, reason)
    VALUES (NEW.id, OLD.status, NEW.status, @app_user_id, @app_reason);
  END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

--
-- Table structure for table `suggestions`
--

DROP TABLE IF EXISTS `suggestions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suggestions` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `name` varchar(120) DEFAULT NULL,
  `email` varchar(254) DEFAULT NULL,
  `category` enum('feature','bug','question','other') NOT NULL DEFAULT 'other',
  `message` varchar(2000) NOT NULL,
  `page_url` varchar(500) DEFAULT NULL,
  `user_id` char(36) DEFAULT NULL,
  `status` enum('new','read','in_progress','resolved','archived') NOT NULL DEFAULT 'new',
  `admin_note` varchar(2000) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  `handled_by` char(36) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `suggestions_status_created_idx` (`status`,`created_at`),
  KEY `suggestions_user_fk` (`user_id`),
  KEY `suggestions_handler_fk` (`handled_by`),
  CONSTRAINT `suggestions_handler_fk` FOREIGN KEY (`handled_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `suggestions_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `suggestions_email_chk` CHECK (((`email` is null) or regexp_like(`email`,_utf8mb4'^[^@[:space:]]+@[^@[:space:]]+\\.[^@[:space:]]+$'))),
  CONSTRAINT `suggestions_message_chk` CHECK ((char_length(trim(`message`)) between 1 and 2000))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Public suggestion box (home page) triaged from /super-admin. No IP address stored.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `users`
--

DROP TABLE IF EXISTS `users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `users` (
  `id` char(36) NOT NULL DEFAULT (uuid()),
  `email` varchar(254) NOT NULL,
  `password_hash` varchar(255) DEFAULT NULL,
  `email_verified_at` datetime(3) DEFAULT NULL,
  `full_name` varchar(200) NOT NULL,
  `phone` varchar(16) DEFAULT NULL,
  `institution` varchar(300) DEFAULT NULL,
  `department` varchar(300) DEFAULT NULL,
  `position` varchar(200) DEFAULT NULL,
  `bio` text,
  `country` char(2) DEFAULT NULL,
  `orcid` varchar(19) DEFAULT NULL,
  `photo_path` varchar(500) DEFAULT NULL,
  `status` enum('active','suspended','deactivated') NOT NULL DEFAULT 'active',
  `anonymized_at` datetime(3) DEFAULT NULL,
  `failed_login_count` smallint NOT NULL DEFAULT '0',
  `locked_until` datetime(3) DEFAULT NULL,
  `last_login_at` datetime(3) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  `updated_at` datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
  PRIMARY KEY (`id`),
  UNIQUE KEY `users_email_uq` (`email`),
  UNIQUE KEY `users_orcid_uq` (`orcid`),
  KEY `users_created_idx` (`created_at`),
  CONSTRAINT `users_country_chk` CHECK (((`country` is null) or regexp_like(`country`,_utf8mb4'^[A-Z]{2}$',_utf8mb4'c'))),
  CONSTRAINT `users_email_chk` CHECK (regexp_like(`email`,_utf8mb4'^[^@[:space:]]+@[^@[:space:]]+\\.[^@[:space:]]+$')),
  CONSTRAINT `users_name_chk` CHECK ((char_length(trim(`full_name`)) between 1 and 200)),
  CONSTRAINT `users_orcid_chk` CHECK (((`orcid` is null) or regexp_like(`orcid`,_utf8mb4'^[0-9]{4}-[0-9]{4}-[0-9]{4}-[0-9]{3}[0-9X]$'))),
  CONSTRAINT `users_phone_chk` CHECK (((`phone` is null) or regexp_like(`phone`,_utf8mb4'^\\+[1-9][0-9]{7,14}$')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Accounts and profiles (replaces Supabase auth.users + profiles)';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping routines for database 'conference_cms'
--
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

-- Dump completed on 2026-12-16 21:07:22
