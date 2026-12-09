-- =====================================================================
--  Count the notifications that were never sent
--
--  A quote request arrived on the live site and nobody was told. Not a
--  bug in the notification layer -- every event is wired -- but text
--  messages had never been set up, so App\Core\Notify found SMS disabled,
--  returned 0, and said nothing to anybody. The first sign of trouble was
--  a person asking why they had not heard.
--
--  That is the same silent failure the spam trap had: a thing that stops
--  working without ever reporting it. So the near misses are counted, and
--  the Text messages screen says so in as many words.
--
--  Kept in the 'sms' group, which the settings screen does not render, so
--  these never appear as two editable boxes nobody should touch. They are
--  bookkeeping, not settings.
--
--  Idempotent.
-- =====================================================================

SET NAMES utf8mb4;

INSERT IGNORE INTO `settings` (`key_name`,`value`,`group_name`,`label`,`input_type`,`sort_order`) VALUES
('sms_skipped','0','sms','Notifications not sent while text messages were off','text',92),
('sms_skipped_at','','sms','When the most recent one was missed','text',93);
