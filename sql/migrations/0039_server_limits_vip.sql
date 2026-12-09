-- Server ownership limits and the VIP role (docs/features/storefront-abuse-protection.md). Safe to run repeatedly.
-- No new column: users.users_role is varchar(30) and now also holds 'vip'. New defaults are 5 servers for a
-- new account, 10 after 24 hours (billing_limit_established_hours) and no limit for a VIP after 30 days
-- (billing_vip_days). The old "days since a paid invoice" setting is gone. A saved server limit of 3 was the
-- old default, so it is removed and the new default (5) applies; any other value an admin chose is kept.
DELETE FROM `DB_PREFIXsettings` WHERE `setting` = 'billing_limit_established_days';
DELETE FROM `DB_PREFIXsettings` WHERE `setting` = 'billing_limit_servers_new' AND `value` = '3';
