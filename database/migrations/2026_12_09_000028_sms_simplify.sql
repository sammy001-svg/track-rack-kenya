-- =====================================================================
--  Simplify setting up text messages
--
--  Three things were asking more of whoever installs this than they
--  earned.
--
--  Five near-identical switches -- one each for quotes, contact
--  enquiries, repairs, bookings and orders -- are collapsed into one.
--  Nobody wants to be told about quote requests but not about contact
--  enquiries; the distinction existed because it was easy to write, not
--  because anyone needed it.
--
--  `sms_enabled` now starts switched on. It was the classic footgun:
--  fill in every credential, see nothing happen, and discover hours
--  later that a separate flag was still 0. Nothing can send without
--  credentials anyway -- App\Core\Sms::enabled() requires both -- so
--  starting it on is safe, and it stays as the way to pause sending
--  without throwing the credentials away.
--
--  The labels drop their "(1/0)" because these are checkboxes on the
--  Text messages screen now, not numbers typed into a box.
--
--  Idempotent.
-- =====================================================================

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------
--  One switch for alerting the shop, in place of five
-- ---------------------------------------------------------------------
INSERT IGNORE INTO `settings` (`key_name`,`value`,`group_name`,`label`,`input_type`,`sort_order`) VALUES
('sms_notify_us','1','sms','Alert us when an enquiry arrives','text',7);

-- Carry forward an existing choice: if every one of the old switches was
-- off, the shop had deliberately silenced its own alerts, and that should
-- survive. Any one of them being on means alerts were wanted.
UPDATE `settings` SET `value` = '0'
 WHERE `key_name` = 'sms_notify_us'
   AND NOT EXISTS (
     SELECT 1 FROM (
       SELECT `key_name` FROM `settings`
        WHERE `key_name` IN ('sms_notify_quotes','sms_notify_messages',
                             'sms_notify_repairs','sms_notify_bookings','sms_notify_orders')
          AND `value` = '1'
     ) AS `any_on`
   )
   AND EXISTS (
     SELECT 1 FROM (
       SELECT `key_name` FROM `settings` WHERE `key_name` = 'sms_notify_quotes'
     ) AS `old_existed`
   );

DELETE FROM `settings`
 WHERE `key_name` IN ('sms_notify_quotes','sms_notify_messages',
                      'sms_notify_repairs','sms_notify_bookings','sms_notify_orders');

-- ---------------------------------------------------------------------
--  Sending starts on, but only where it was never configured
-- ---------------------------------------------------------------------
-- Guarded on the API key being empty, so an installation where somebody
-- deliberately switched sending off is left exactly as they left it.
UPDATE `settings` SET `value` = '1'
 WHERE `key_name` = 'sms_enabled'
   AND `value` <> '1'
   AND EXISTS (
     SELECT 1 FROM (
       SELECT `value` FROM `settings` WHERE `key_name` = 'sms_api_key'
     ) AS `key_now`
     WHERE `key_now`.`value` IS NULL OR `key_now`.`value` = ''
   );

-- ---------------------------------------------------------------------
--  Wording, now that these are checkboxes on their own screen
-- ---------------------------------------------------------------------
UPDATE `settings` SET `label` = 'Send text messages at all'
 WHERE `key_name` = 'sms_enabled';

UPDATE `settings` SET `label` = 'Keep customers informed about their own enquiry'
 WHERE `key_name` = 'sms_notify_customers';

UPDATE `settings` SET `label` = 'Shanfix address, e.g. sms.shanfix.co.ke'
 WHERE `key_name` = 'sms_base_url';

UPDATE `settings` SET `label` = 'Sender ID shown on the handset (optional)'
 WHERE `key_name` = 'sms_sender_id';

UPDATE `settings` SET `label` = 'Extra numbers to alert, one per line'
 WHERE `key_name` = 'sms_notify_numbers';

-- Close the gap the five deleted rows left behind, so the two remaining
-- switches sit next to each other.
UPDATE `settings` SET `sort_order` = 8 WHERE `key_name` = 'sms_notify_customers';

-- ---------------------------------------------------------------------
--  Bookkeeping, not settings
-- ---------------------------------------------------------------------
-- Shanfix reports the remaining credit on every successful call, and it is
-- kept here so the admin screen can show it without waiting on another
-- server to draw a page. Seeded explicitly because Setting::put() would
-- otherwise create them in the 'general' group, where they would turn up
-- on the settings screen as two editable fields nobody should touch. The
-- 'sms' group is not rendered there at all.
INSERT IGNORE INTO `settings` (`key_name`,`value`,`group_name`,`label`,`input_type`,`sort_order`) VALUES
('sms_balance','','sms','Credit Shanfix last reported','text',90),
('sms_balance_at','','sms','When that credit was reported','text',91);
