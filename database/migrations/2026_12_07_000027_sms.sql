-- =====================================================================
--  SMS notifications, sent through Shanfix SMS
--
--  Two things happen here.
--
--  `sms_messages` is both the outgoing queue and the permanent record.
--  A message is written the moment the event happens, inside the same
--  request that saved the quote or the order, and is sent later by
--  bin/sms-worker.php under cron. Nothing is sent during a customer's
--  request, so a slow or unreachable gateway can never hold up a form
--  submission or lose an enquiry.
--
--  The settings rows put the credentials, the company's notification
--  numbers and a switch per event in Admin -> Settings -> sms. Sending
--  is off until somebody fills the credentials in: `sms_enabled` is 0.
--
--  Idempotent: safe to apply over an installation that already has it.
-- =====================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `sms_messages` (
  `id`          INT UNSIGNED     NOT NULL AUTO_INCREMENT,

  -- Stored in the 2547XXXXXXXX form the gateway wants, so the worker
  -- never has to guess what a hand-typed number meant.
  `recipient`   VARCHAR(20)      NOT NULL,
  `body`        VARCHAR(960)     NOT NULL,

  -- Which event produced this, e.g. 'quote.requested'. Kept as plain
  -- text rather than an enum so a new notification needs no migration.
  `event`       VARCHAR(40)      NOT NULL,
  `audience`    ENUM('company','client') NOT NULL DEFAULT 'client',

  -- The customer-facing reference (QR-..., RP-..., order number), so the
  -- admin can see every message that concerns one job.
  `reference`   VARCHAR(40)      NULL,

  `status`      ENUM('queued','sent','failed','cancelled') NOT NULL DEFAULT 'queued',
  `attempts`    TINYINT UNSIGNED NOT NULL DEFAULT 0,

  -- When the worker may next try. Set ahead of now to back off after a
  -- failure; a first attempt is due immediately.
  `due_at`      DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,

  -- Claimed by a worker at this moment. Guards against two overlapping
  -- cron runs sending the same message twice.
  `locked_at`   DATETIME         NULL,

  `sent_at`     DATETIME         NULL,
  `provider_id` VARCHAR(64)      NULL,
  `units`       DECIMAL(8,2)     NULL,
  `last_error`  VARCHAR(255)     NULL,
  `created_at`  DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,

  PRIMARY KEY (`id`),
  KEY `ix_sms_messages_due` (`status`, `due_at`),
  KEY `ix_sms_messages_reference` (`reference`),
  KEY `ix_sms_messages_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  Settings
-- ---------------------------------------------------------------------
--
-- The settings screen passes `input_type` straight through as the HTML
-- input's type, so adding 'password' to the list is all it takes to stop a
-- credential sitting legible on a shared screen. Appending a value to an
-- ENUM leaves every existing row exactly as it was.
--
-- Only the new SMS key uses it. The M-Pesa and SMTP secrets are left as
-- they are: changing how the payment and mail settings display is a
-- separate decision from adding text messages.
ALTER TABLE `settings`
  MODIFY COLUMN `input_type`
  ENUM('text','textarea','email','tel','url','image','password')
  NOT NULL DEFAULT 'text';

INSERT IGNORE INTO `settings` (`key_name`,`value`,`group_name`,`label`,`input_type`,`sort_order`) VALUES
('sms_enabled','0','sms','Send SMS notifications (1/0)','text',1),
('sms_base_url','','sms','Shanfix SMS address, e.g. https://sms.shanfix.co.ke','url',2),
('sms_client_id','','sms','Shanfix API client ID','text',3),
-- 'password' reaches the settings screen as the input's type, so the key is
-- not left legible on a shared screen. The client ID is not a secret.
('sms_api_key','','sms','Shanfix API key','password',4),
('sms_sender_id','','sms','Approved sender ID shown on the handset','text',5),
('sms_notify_numbers','','sms','Numbers to alert when an enquiry arrives, one per line','textarea',6),
('sms_notify_quotes','1','sms','Alert us about quote requests (1/0)','text',7),
('sms_notify_messages','1','sms','Alert us about contact enquiries (1/0)','text',8),
('sms_notify_repairs','1','sms','Alert us about repair requests (1/0)','text',9),
('sms_notify_bookings','1','sms','Alert us about fitting bookings (1/0)','text',10),
('sms_notify_orders','1','sms','Alert us about new orders (1/0)','text',11),
('sms_notify_customers','1','sms','Send customers acknowledgements and status updates (1/0)','text',12);
