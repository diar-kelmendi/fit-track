-- ═══════════════════════════════════════════════════════
-- FitTrack — Database Schema
-- Import this file via phpMyAdmin or run via MySQL CLI.
--
-- SAFE TO RUN AGAIN on a database that already exists:
--   * tables are only created when missing (CREATE TABLE IF NOT EXISTS)
--   * new columns / keys are only added when missing (see "Upgrades" below;
--     written with information_schema checks so it works on MySQL 5.7/8.x
--     AND MariaDB — MySQL has no "ADD COLUMN IF NOT EXISTS")
--   * demo rows use INSERT IGNORE, so existing rows are never duplicated
--     or overwritten
-- ═══════════════════════════════════════════════════════

CREATE DATABASE IF NOT EXISTS `praktik_diar`
  DEFAULT CHARACTER SET utf8mb4
  DEFAULT COLLATE utf8mb4_unicode_ci;

USE `praktik_diar`;

-- ── Users ─────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `users` (
  `id`                  INT AUTO_INCREMENT PRIMARY KEY,
  `firstname`           VARCHAR(100)  NOT NULL,
  `lastname`            VARCHAR(100)  NOT NULL,
  `dob`                 DATE          NOT NULL,
  `country`             VARCHAR(100)  NOT NULL,
  `email`               VARCHAR(255)  NOT NULL UNIQUE,
  `password_hash`       VARCHAR(255)  NOT NULL,
  `subscription_plan`   ENUM('free','starter','pro','elite') DEFAULT 'free',
  `subscription_expires` DATETIME     DEFAULT NULL,
  `ai_messages_used`    INT           DEFAULT 0,
  `ai_messages_limit`   INT           DEFAULT 0,
  `is_admin`            TINYINT(1)    DEFAULT 0,
  `body_metrics`        JSON          DEFAULT NULL,
  `subscription_canceled` TINYINT(1)  DEFAULT 0,
  `joined_at`           DATETIME      DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ── Goals ─────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `goals` (
  `id`            INT AUTO_INCREMENT PRIMARY KEY,
  `user_id`       INT           NOT NULL,
  `title`         VARCHAR(255)  NOT NULL,
  `category`      VARCHAR(50)   NOT NULL,
  `unit`          VARCHAR(50)   DEFAULT '',
  `target`        FLOAT         DEFAULT 0,
  `start_value`   FLOAT         DEFAULT NULL,
  `current_value` FLOAT         DEFAULT 0,
  `notes`         TEXT          DEFAULT NULL,
  `deadline`      DATE          DEFAULT NULL,
  `icon`          VARCHAR(10)   DEFAULT '',
  `created_at`    DATETIME      DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ── Payments ────────────────────────────────────────────
-- One row per purchase AND per automatic renewal. Total revenue = SUM(amount).
-- user_id becomes NULL (not deleted) when the account is deleted, so revenue stays correct.
CREATE TABLE IF NOT EXISTS `payments` (
  `id`            INT AUTO_INCREMENT PRIMARY KEY,
  `user_id`       INT NULL,
  `amount`        DECIMAL(10,2) NOT NULL,
  `plan`          ENUM('starter', 'pro', 'elite') NOT NULL,
  `billing_cycle` ENUM('monthly', 'yearly') NOT NULL,
  `created_at`    DATETIME DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `fk_payments_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ── AI Chats ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `ai_chats` (
  `id`          INT AUTO_INCREMENT PRIMARY KEY,
  `user_id`     INT NOT NULL,
  `role`        ENUM('user', 'assistant', 'system') NOT NULL,
  `content`     TEXT NOT NULL,
  `created_at`  DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ── User Exercises (saved favourites + custom) ────────
CREATE TABLE IF NOT EXISTS `user_exercises` (
  `id`            INT AUTO_INCREMENT PRIMARY KEY,
  `user_id`       INT           NOT NULL,
  `exercise_id`   INT           DEFAULT NULL,
  `is_custom`     TINYINT(1)    DEFAULT 0,
  `name`          VARCHAR(255)  DEFAULT NULL,
  `category`      VARCHAR(50)   DEFAULT NULL,
  `difficulty`    VARCHAR(50)   DEFAULT NULL,
  `sets`          INT           DEFAULT NULL,
  `reps`          VARCHAR(50)   DEFAULT NULL,
  `rest`          VARCHAR(50)   DEFAULT NULL,
  `muscles`       VARCHAR(255)  DEFAULT NULL,
  `description`   TEXT          DEFAULT NULL,
  `steps`         TEXT          DEFAULT NULL,
  `created_at`    DATETIME      DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ── Progress Entries (weight tracking) ────────────────
CREATE TABLE IF NOT EXISTS `progress_entries` (
  `id`        INT AUTO_INCREMENT PRIMARY KEY,
  `user_id`   INT       NOT NULL,
  `date`      DATE      NOT NULL,
  `weight`    FLOAT     DEFAULT NULL,
  `notes`     TEXT      DEFAULT NULL,
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ── Admin Exercises (custom exercises + images) ──────
-- Images are files in uploads/exercises/; these columns hold their paths.
CREATE TABLE IF NOT EXISTS `admin_exercises` (
  `id`           INT AUTO_INCREMENT PRIMARY KEY,
  `name`         VARCHAR(255) NOT NULL,
  `category`     VARCHAR(50)  NOT NULL,
  `difficulty`   VARCHAR(50)  NOT NULL,
  `sets_count`   INT          DEFAULT 3,
  `reps`         VARCHAR(50)  DEFAULT NULL,
  `rest`         VARCHAR(50)  DEFAULT NULL,
  `muscles`      VARCHAR(255) DEFAULT NULL,
  `description`  TEXT         DEFAULT NULL,
  `steps`        TEXT         DEFAULT NULL,
  `image`        VARCHAR(500) DEFAULT NULL,
  `muscle_image` VARCHAR(500) DEFAULT NULL,
  `created_at`   DATETIME     DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;


-- ═══════════════════════════════════════════════════════
-- Upgrades (v2) — each step checks first, so running it again changes nothing.
-- Pattern: build the statement only if needed, otherwise run "DO 0" (a no-op).
-- ═══════════════════════════════════════════════════════

-- users.subscription_billing: 'monthly' / 'yearly' for paid subscriptions that
-- auto-renew; NULL for free users, admins and plans given by an admin (no renewal).
SET @s := IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'subscription_billing'),
  'DO 0', 'ALTER TABLE `users` ADD COLUMN `subscription_billing` ENUM(''monthly'',''yearly'') NULL DEFAULT NULL AFTER `subscription_expires`');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- users.terms_accepted_at: when the user accepted the Terms & Conditions
SET @s := IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'terms_accepted_at'),
  'DO 0', 'ALTER TABLE `users` ADD COLUMN `terms_accepted_at` DATETIME NULL DEFAULT NULL');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- users.is_banned / banned_at
SET @s := IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'is_banned'),
  'DO 0', 'ALTER TABLE `users` ADD COLUMN `is_banned` TINYINT(1) NOT NULL DEFAULT 0');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s := IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'banned_at'),
  'DO 0', 'ALTER TABLE `users` ADD COLUMN `banned_at` DATETIME NULL DEFAULT NULL');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- users.goal_weight (kg) for the Progress page
SET @s := IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'goal_weight'),
  'DO 0', 'ALTER TABLE `users` ADD COLUMN `goal_weight` FLOAT NULL DEFAULT NULL');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- progress_entries.unit ('kg' / 'lbs') and created_at
SET @s := IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'progress_entries' AND COLUMN_NAME = 'unit'),
  'DO 0', 'ALTER TABLE `progress_entries` ADD COLUMN `unit` ENUM(''kg'',''lbs'') NOT NULL DEFAULT ''kg'' AFTER `weight`');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s := IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'progress_entries' AND COLUMN_NAME = 'created_at'),
  'DO 0', 'ALTER TABLE `progress_entries` ADD COLUMN `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- payments.type ('purchase' / 'renewal')
SET @s := IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'type'),
  'DO 0', 'ALTER TABLE `payments` ADD COLUMN `type` ENUM(''purchase'',''renewal'') NOT NULL DEFAULT ''purchase'' AFTER `billing_cycle`');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- payments.period_start / period_end: the time the payment pays for
SET @s := IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'period_start'),
  'DO 0', 'ALTER TABLE `payments` ADD COLUMN `period_start` DATETIME NULL DEFAULT NULL AFTER `type`');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s := IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'period_end'),
  'DO 0', 'ALTER TABLE `payments` ADD COLUMN `period_end` DATETIME NULL DEFAULT NULL AFTER `period_start`');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- payments: keep revenue when an account is deleted
-- (old schema had ON DELETE CASCADE, which deleted the user's payments too)
SET @fk := (SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'payments'
              AND REFERENCED_TABLE_NAME = 'users' AND DELETE_RULE <> 'SET NULL' LIMIT 1);
SET @s := IF(@fk IS NULL, 'DO 0', CONCAT('ALTER TABLE `payments` DROP FOREIGN KEY `', @fk, '`'));
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s := IF((SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'user_id') = 'YES',
  'DO 0', 'ALTER TABLE `payments` MODIFY `user_id` INT NULL');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @s := IF(EXISTS(SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND REFERENCED_TABLE_NAME = 'users'),
  'DO 0', 'ALTER TABLE `payments` ADD CONSTRAINT `fk_payments_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- payments.amount: exact money (FLOAT gave totals like 1531.4700202941895)
SET @s := IF((SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'amount') = 'decimal',
  'DO 0', 'ALTER TABLE `payments` MODIFY `amount` DECIMAL(10,2) NOT NULL');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Fill in period/type for payments that existed before this upgrade
UPDATE `payments` SET `period_start` = `created_at` WHERE `period_start` IS NULL;
UPDATE `payments` SET `period_end` = IF(`billing_cycle` = 'yearly', DATE_ADD(`period_start`, INTERVAL 1 YEAR), DATE_ADD(`period_start`, INTERVAL 30 DAY))
  WHERE `period_end` IS NULL;

-- payments: the same user can never be charged twice for the same period
-- (protects against double clicks and two renewal checks running at once)
SET @s := IF(EXISTS(SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND INDEX_NAME = 'uniq_user_period'),
  'DO 0', 'ALTER TABLE `payments` ADD UNIQUE KEY `uniq_user_period` (`user_id`, `period_start`)');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;


-- ═══════════════════════════════════════════════════════
-- Upgrades (v3, 2026-12-09) — privacy & legal. Safe to run again.
-- ═══════════════════════════════════════════════════════

-- users.ai_consent_at: when the user agreed that AI Trainer messages and body
-- metrics are sent to NVIDIA. NULL = no consent → the AI chat does not send anything.
SET @s := IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'ai_consent_at'),
  'DO 0', 'ALTER TABLE `users` ADD COLUMN `ai_consent_at` DATETIME NULL DEFAULT NULL');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- payments.immediate_start_accepted_at: when, at checkout, the user agreed that the
-- subscription starts immediately and that they lose the right to cancel for a refund.
-- NULL on renewals and on payments made before this upgrade.
SET @s := IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'immediate_start_accepted_at'),
  'DO 0', 'ALTER TABLE `payments` ADD COLUMN `immediate_start_accepted_at` DATETIME NULL DEFAULT NULL');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- password_resets: one-time "reset your password" links sent by email.
-- Only a SHA-256 hash of the token is stored; a link expires after 15 minutes
-- and can be used once. Rows are removed with the account (ON DELETE CASCADE).
CREATE TABLE IF NOT EXISTS `password_resets` (
  `id`          INT AUTO_INCREMENT PRIMARY KEY,
  `user_id`     INT       NOT NULL,
  `token_hash`  CHAR(64)  NOT NULL,
  `expires_at`  DATETIME  NOT NULL,
  `used_at`     DATETIME  NULL DEFAULT NULL,
  `created_at`  DATETIME  DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uniq_token_hash` (`token_hash`),
  KEY `idx_reset_user` (`user_id`),
  CONSTRAINT `fk_password_resets_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Expired or used reset links are not needed any more
DELETE FROM `password_resets` WHERE `expires_at` < NOW() OR `used_at` IS NOT NULL;

-- users.session_version: raised when the password is reset or changed, which
-- logs out every other session of that user (each session remembers the number it started with)
SET @s := IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'session_version'),
  'DO 0', 'ALTER TABLE `users` ADD COLUMN `session_version` INT NOT NULL DEFAULT 0');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;


-- ── Default admin (the "admin master") ──────────────
-- Its password is ADMIN_PASSWORD from backend/config.php.
-- The dummy hash is replaced with a real one on the first login.
INSERT IGNORE INTO `users` (`firstname`, `lastname`, `dob`, `country`, `email`, `password_hash`, `subscription_plan`, `ai_messages_limit`, `is_admin`, `terms_accepted_at`)
VALUES ('Admin', 'Master', '2000-01-01', 'Kosovo', 'your-admin@example.com',
        '$2y$10$dummyhashwillbereplacedatfirstlogin', 'elite', 999999, 1, NOW());

-- ── Demo Users (the password is not written here) ────
INSERT IGNORE INTO `users` (`id`, `firstname`, `lastname`, `dob`, `country`, `email`, `password_hash`, `subscription_plan`, `subscription_expires`, `ai_messages_used`, `ai_messages_limit`, `is_admin`, `joined_at`) VALUES
(5, 'Johnny', 'Miller', '1998-05-14', 'USA', 'johnny@example.com', '$2y$10$ycujrqN.MOAg.Yx/t3PzU.aMslvpWvuCnsXOibpzoUDLewFrVtZIW', 'starter', '2026-11-10 14:20:00', 6, 15, 0, '2026-05-10 14:20:00'),
(6, 'Sarah', 'Jenkins', '1995-11-22', 'UK', 'sarah@example.com', '$2y$10$mwA7vPqjhxAeAG6ryisnLewjOoh7T4maxLv.8Lnut/piU8L3wqeYK', 'pro', '2026-11-04 10:15:00', 18, 50, 0, '2026-06-04 10:15:00'),
(7, 'Alex', 'Rivera', '1992-03-30', 'Spain', 'alex@example.com', '$2y$10$8eOqjJNmQMX2iHmDQ6k.VOX2R8LA8UlwB.86LryAeTxLTfNQkP5UW', 'elite', '2027-06-18 16:45:00', 84, 999999, 0, '2026-06-18 16:45:00'),
(8, 'Emma', 'Watson', '1999-08-19', 'Canada', 'emma@example.com', '$2y$10$re6x810XIT/NRdIhY5MK5uYlD5r07dah0bwbg.Y7Ymae2DlVJHWfK', 'pro', '2027-07-02 09:30:00', 22, 50, 0, '2026-07-02 09:30:00'),
(9, 'Lucas', 'Silva', '2001-01-12', 'Brazil', 'lucas@example.com', '$2y$10$gM5MwBnl8uIsng9C7N.ie.YyJT2DLwiYsunjivtps/LHkEkb4NUEW', 'starter', '2027-07-20 18:00:00', 5, 15, 0, '2026-07-20 18:00:00'),
(10, 'Maya', 'Patel', '1996-09-05', 'Germany', 'maya@example.com', '$2y$10$zyLV9yvSOTiM3c7EyRpq7ezcTrIqIE6f7cDyQrgfdQFKDAVEgH0jG', 'elite', '2026-11-12 11:10:00', 45, 999999, 0, '2026-08-12 11:10:00'),
(11, 'David', 'Kim', '1994-04-17', 'Australia', 'david@example.com', '$2y$10$lWJeF9lyJ0EP1HCn/jnTrOj/xIVXchh3Z/.Aj5rNXlDP6TwPEhCI.', 'pro', '2026-11-28 15:40:00', 12, 50, 0, '2026-08-28 15:40:00'),
(12, 'Elena', 'Rossi', '1997-12-08', 'Italy', 'elena@example.com', '$2y$10$hBzS5uERjeqk7psur8jq1.UfEWo/vN3Pk0DjVqHu4d9tOGtyU3kvu', 'starter', '2026-11-05 13:25:00', 9, 15, 0, '2026-09-05 13:25:00'),
(13, 'Liam', 'OConnor', '1993-07-25', 'Ireland', 'liam@example.com', '$2y$10$hOx2Ao5Nn04golUnbe.jN.uWMmqMl3CdcxcSh468RmV9L4s0ngvTa', 'elite', '2027-09-19 17:50:00', 112, 999999, 0, '2026-09-19 17:50:00'),
(14, 'Sophia', 'Novak', '2000-02-14', 'Sweden', 'sophia@example.com', '$2y$10$RGBiZp1lM7hzCnaXcozS1.eIONmO0tbaJpIjaVrI9RvdCHZI5TYYK', 'free', NULL, 0, 0, 0, '2026-10-01 12:00:00');

-- ── Demo Payments ──────────────────────────────────────
INSERT IGNORE INTO `payments` (`id`, `user_id`, `amount`, `plan`, `billing_cycle`, `type`, `period_start`, `period_end`, `created_at`) VALUES
(2, 5, 14.99, 'starter', 'monthly', 'purchase', '2026-05-10 14:20:00', '2026-06-09 14:20:00', '2026-05-10 14:20:00'),
(3, 6, 29.99, 'pro', 'monthly', 'purchase', '2026-06-04 10:15:00', '2026-07-04 10:15:00', '2026-06-04 10:15:00'),
(4, 7, 479.88, 'elite', 'yearly', 'purchase', '2026-06-18 16:45:00', '2027-06-18 16:45:00', '2026-06-18 16:45:00'),
(5, 8, 287.88, 'pro', 'yearly', 'purchase', '2026-07-02 09:30:00', '2027-07-02 09:30:00', '2026-07-02 09:30:00'),
(6, 9, 143.88, 'starter', 'yearly', 'purchase', '2026-07-20 18:00:00', '2027-07-20 18:00:00', '2026-07-20 18:00:00'),
(7, 10, 49.99, 'elite', 'monthly', 'purchase', '2026-08-12 11:10:00', '2026-09-11 11:10:00', '2026-08-12 11:10:00'),
(8, 11, 29.99, 'pro', 'monthly', 'purchase', '2026-08-28 15:40:00', '2026-09-27 15:40:00', '2026-08-28 15:40:00'),
(9, 12, 14.99, 'starter', 'monthly', 'purchase', '2026-09-05 13:25:00', '2026-10-05 13:25:00', '2026-09-05 13:25:00'),
(10, 13, 479.88, 'elite', 'yearly', 'purchase', '2026-09-19 17:50:00', '2027-09-19 17:50:00', '2026-09-19 17:50:00');


-- ═══════════════════════════════════════════════════════
-- Data fixes (v2) — only touch rows that still need it
-- ═══════════════════════════════════════════════════════

-- Paid users get the billing cycle of their latest payment, so they auto-renew.
-- (Paid users with no payment at all were given the plan by an admin → no renewal.)
UPDATE `users` u
JOIN (SELECT p.user_id, p.billing_cycle FROM `payments` p
      JOIN (SELECT user_id, MAX(id) AS max_id FROM `payments` WHERE user_id IS NOT NULL GROUP BY user_id) last
        ON last.max_id = p.id) lp ON lp.user_id = u.id
SET u.subscription_billing = lp.billing_cycle
WHERE u.subscription_billing IS NULL AND u.subscription_plan <> 'free' AND u.is_admin = 0;

-- Admins always have Elite with no expiry and no billing (never charged, never renewed)
UPDATE `users`
SET subscription_plan = 'elite', subscription_expires = NULL, subscription_billing = NULL,
    subscription_canceled = 0, ai_messages_limit = 999999
WHERE is_admin = 1
  AND (subscription_plan <> 'elite' OR subscription_expires IS NOT NULL OR subscription_billing IS NOT NULL
       OR subscription_canceled <> 0 OR ai_messages_limit <> 999999);

-- The admin master can never lose admin or be banned
UPDATE `users` SET is_admin = 1, is_banned = 0, banned_at = NULL
WHERE email = 'your-admin@example.com' AND (is_admin <> 1 OR is_banned <> 0);

-- Saved favourites of admin exercises used id = 162 + database id; they now use
-- 100000 + database id (stable even when built-in exercises are added)
UPDATE `user_exercises` SET `exercise_id` = `exercise_id` - 162 + 100000
WHERE `exercise_id` > 162 AND `exercise_id` < 100000;
