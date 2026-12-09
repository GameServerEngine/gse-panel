<?php
/*
 *
 * GSP - GameServer Panel
 * Copyright (C) 2008 - 2017 The GSP Development Team
 *
 *
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; either version 2
 * of the License, or any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 59 Temple Place - Suite 330, Boston, MA  02111-1307, USA.
 *
 */

// Module general information
$module_title = "billing";
$module_version = "3.9";
$db_version = 34;
$module_required = TRUE;
// Module description
$module_description = "Billing storefront / provisioning integration.";

$module_menus = array(
    array('subpage' => 'billing', 'name' => 'Billing', 'group' => 'admin'),
);

$install_queries = array();

// -----------------------------------------------------------------------
// db_version 1 — Baseline schema for fresh installs.
// All CREATE TABLE statements use IF NOT EXISTS so they are safe to re-run.
// NOTE: The panel updater runs $install_queries[$i+1] when upgrading a
//       module from db_version $i.  A module installed fresh at db_version 0
//       therefore runs $install_queries[1], not $install_queries[0].
// -----------------------------------------------------------------------
$install_queries[1] = array(
    // Billing Services — available game server packages
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."billing_services` (
        `service_id`       INT(11)          NOT NULL AUTO_INCREMENT,
        `home_cfg_id`      INT(11)          NOT NULL DEFAULT 0,
        `mod_cfg_id`       INT(11)          NOT NULL DEFAULT 0,
        `service_name`     VARCHAR(255)     NOT NULL,
        `description`      VARCHAR(1000)    NOT NULL DEFAULT '',
        `img_url`          VARCHAR(255)     NOT NULL DEFAULT '',
        `remote_server_id` VARCHAR(255)     NOT NULL DEFAULT '',
        `out_of_stock`     VARCHAR(255)     NOT NULL DEFAULT '',
        `slot_max_qty`     INT(11)          NOT NULL DEFAULT 0,
        `slot_min_qty`     INT(11)          NOT NULL DEFAULT 0,
        `price_daily`      FLOAT(15,4)      NOT NULL DEFAULT 0,
        `price_monthly`    FLOAT(15,4)      NOT NULL DEFAULT 0,
        `price_year`       FLOAT(15,4)      NOT NULL DEFAULT 0,
        `ftp`              VARCHAR(255)     NOT NULL DEFAULT '',
        `install_method`   VARCHAR(255)     NOT NULL DEFAULT 'steamcmd',
        `manual_url`       VARCHAR(255)     NOT NULL DEFAULT '',
        `access_rights`    VARCHAR(255)     NOT NULL DEFAULT '',
        `enabled`          INT(11)          NOT NULL DEFAULT 0,
        PRIMARY KEY (`service_id`),
        KEY `enabled`     (`enabled`),
        KEY `mod_cfg_id`  (`mod_cfg_id`)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4;",

    // Billing Orders — active game server instances
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."billing_orders` (
        `order_id`               INT(11)      NOT NULL AUTO_INCREMENT,
        `user_id`                INT(11)      NOT NULL,
        `service_id`             INT(11)      NOT NULL,
        `home_name`              VARCHAR(255) NOT NULL,
        `ip`                     VARCHAR(255) NOT NULL DEFAULT '',
        `qty`                    INT(11)      NOT NULL DEFAULT 1,
        `invoice_duration`       VARCHAR(16)  NOT NULL DEFAULT 'month',
        `max_players`            INT(11)      NOT NULL DEFAULT 0,
        `price`                  FLOAT(15,2)  NOT NULL DEFAULT 0,
        `discount_amount`        DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        `remote_control_password` VARCHAR(255) NULL,
        `ftp_password`           VARCHAR(255) NULL,
        `home_id`                VARCHAR(255) NOT NULL DEFAULT '0',
        `status`                 VARCHAR(16)  NOT NULL DEFAULT 'in-cart',
        `order_date`             DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `end_date`               DATETIME     NULL,
        `payment_txid`           VARCHAR(255) NULL,
        `paid_ts`                DATETIME     NULL,
        `coupon_id`              INT(11)      NOT NULL DEFAULT 0,
        `paypal_data`            TEXT         NULL,
        PRIMARY KEY (`order_id`),
        KEY `user_id` (`user_id`),
        KEY `status`  (`status`),
        KEY `home_id` (`home_id`)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4;",

    // Billing Invoices — created on cart add, paid after payment capture.
    // home_id is 0 until the service is provisioned after payment.
    // billing_status tracks the renewal lifecycle (Active / Invoiced / Expired)
    // independently of payment_status which tracks the payment state.
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."billing_invoices` (
        `invoice_id`             INT(11)          NOT NULL AUTO_INCREMENT,
        `order_id`               INT(11)          NOT NULL DEFAULT 0,
        `user_id`                INT(11)          NOT NULL,
        `service_id`             INT(11)          NOT NULL DEFAULT 0, -- 0 = ad-hoc or admin-created invoice not linked to a catalogue service
        `home_id`                INT(11)          NOT NULL DEFAULT 0,
        `home_name`              VARCHAR(255)     NOT NULL DEFAULT '',
        `ip`                     INT(11)          NOT NULL DEFAULT 0,
        `max_players`            INT(11)          NOT NULL DEFAULT 0,
        `remote_control_password` VARCHAR(255)    NULL,
        `ftp_password`           VARCHAR(255)     NULL,
        `customer_name`          VARCHAR(255)     NOT NULL DEFAULT '',
        `customer_email`         VARCHAR(255)     NOT NULL DEFAULT '',
        `amount`                 FLOAT(15,2)      NOT NULL DEFAULT 0,
        `discount_amount`        DECIMAL(10,2)    NOT NULL DEFAULT 0.00,
        `currency`               VARCHAR(3)       NOT NULL DEFAULT 'USD',
        `status`                 VARCHAR(16)      NOT NULL DEFAULT 'due',
        `billing_status`         VARCHAR(16)      NOT NULL DEFAULT 'due',
        `invoice_date`           DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `due_date`               DATETIME         NULL,
        `paid_date`              DATETIME         NULL,
        `payment_txid`           VARCHAR(255)     NULL,
        `payment_method`         VARCHAR(50)      NULL,
        `description`            VARCHAR(500)     NOT NULL DEFAULT '',
        `invoice_duration`       VARCHAR(16)      NOT NULL DEFAULT 'month',
        `rate_type`              ENUM('daily','monthly','yearly') NOT NULL DEFAULT 'monthly',
        `rate_per_player`        DECIMAL(15,4)    NOT NULL DEFAULT 0,
        `players`                INT(11)          NOT NULL DEFAULT 0,
        `period_start`           DATETIME         NULL,
        `period_end`             DATETIME         NULL,
        `subtotal`               DECIMAL(15,2)    NOT NULL DEFAULT 0,
        `total_due`              DECIMAL(15,2)    NOT NULL DEFAULT 0,
        `payment_status`         ENUM('unpaid','paid','cancelled','refunded') NOT NULL DEFAULT 'unpaid',
        `qty`                    INT(11)          NOT NULL DEFAULT 1,
        `coupon_id`              INT(11)          NOT NULL DEFAULT 0,
        PRIMARY KEY (`invoice_id`),
        KEY `order_id`      (`order_id`),
        KEY `user_id`       (`user_id`),
        KEY `home_id`       (`home_id`),
        KEY `status`        (`status`),
        KEY `due_date`      (`due_date`),
        KEY `service_id`    (`service_id`),
        KEY `coupon_id`     (`coupon_id`)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4;",

    // Billing Transactions — immutable payment audit trail
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."billing_transactions` (
        `transaction_id`          INT(11)      NOT NULL AUTO_INCREMENT,
        `invoice_id`              INT(11)      NOT NULL DEFAULT 0,
        `user_id`                 INT(11)      NOT NULL DEFAULT 0,
        `home_id`                 INT(11)      NOT NULL DEFAULT 0,
        `payment_method`          VARCHAR(50)  NOT NULL DEFAULT 'paypal',
        `transaction_external_id` VARCHAR(255) NOT NULL DEFAULT '',
        `amount`                  DECIMAL(15,2) NOT NULL DEFAULT 0.00,
        `currency`                VARCHAR(3)   NOT NULL DEFAULT 'USD',
        `status`                  ENUM('pending','completed','failed','refunded') NOT NULL DEFAULT 'pending',
        `raw_response`            MEDIUMTEXT   NULL,
        `created_at`              DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at`              DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`transaction_id`),
        KEY `invoice_id`     (`invoice_id`),
        KEY `user_id`        (`user_id`),
        KEY `home_id`        (`home_id`),
        KEY `status`         (`status`),
        KEY `payment_method` (`payment_method`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",

    // Billing Coupons — discount codes
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."billing_coupons` (
        `coupon_id`         INT(11)                              NOT NULL AUTO_INCREMENT,
        `code`              VARCHAR(50)                          NOT NULL,
        `name`              VARCHAR(255)                         NOT NULL DEFAULT '',
        `description`       TEXT                                 NULL,
        `discount_percent`  DECIMAL(5,2)                         NOT NULL DEFAULT 0.00,
        `usage_type`        ENUM('one_time','permanent')         NOT NULL DEFAULT 'one_time',
        `game_filter_type`  ENUM('all_games','specific_games')   NOT NULL DEFAULT 'all_games',
        `game_filter_list`  TEXT                                 NULL,
        `max_uses`          INT(11)                              NULL,
        `current_uses`      INT(11)                              NOT NULL DEFAULT 0,
        `expires`           DATETIME                             NULL,
        `created_date`      DATETIME                             NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `created_by`        INT(11)                              NULL,
        `is_active`         TINYINT(1)                           NOT NULL DEFAULT 1,
        PRIMARY KEY (`coupon_id`),
        UNIQUE KEY `idx_code`            (`code`),
        KEY `idx_active_expires`         (`is_active`,`expires`),
        KEY `idx_created_by`             (`created_by`)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4;",

    // Billing Config — global and per-game-key billing settings used by cron
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."billing_config` (
        `config_id`                 INT(11)                          NOT NULL AUTO_INCREMENT,
        `game_key`                  VARCHAR(100)                     NULL DEFAULT NULL,
        `enabled`                   TINYINT(1)                       NOT NULL DEFAULT 1,
        `grace_days`                INT(11)                          NOT NULL DEFAULT 0,
        `delete_after_expired_days` INT(11)                          NOT NULL DEFAULT 7,
        `rate_type`                 ENUM('daily','monthly','yearly') NOT NULL DEFAULT 'monthly',
        `price_per_player`          DECIMAL(10,4)                    NOT NULL DEFAULT 0.0000,
        PRIMARY KEY (`config_id`),
        KEY `game_key` (`game_key`),
        KEY `enabled`  (`enabled`)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4;",

    // Legacy mapping table is handled by a later idempotent migration.
    "SELECT 1"
);

// db_version 11 — explicit billing suspension and reminder idempotency.
$install_queries[11] = array(
    function($db) { $r=$db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='DB_PREFIXserver_homes' AND COLUMN_NAME='billing_suspended'"); return ($r && (int)$r[0]['cnt']>0) || (bool)$db->query("ALTER TABLE `DB_PREFIXserver_homes` ADD `billing_suspended` TINYINT(1) NOT NULL DEFAULT 0"); },
    function($db) { $r=$db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='DB_PREFIXserver_homes' AND COLUMN_NAME='billing_reminder_sent_for'"); return ($r && (int)$r[0]['cnt']>0) || (bool)$db->query("ALTER TABLE `DB_PREFIXserver_homes` ADD `billing_reminder_sent_for` DATE NULL"); }
);

// db_version 12 — restore billing admin menu entries for existing installs.
$install_queries[12] = array(
    "INSERT INTO `".DB_PREFIX."module_menus` (`module_id`, `subpage`, `group`, `menu_name`, `pos`)
     SELECT m.id, 'admin_config', 'admin', 'Billing Configuration', 0
     FROM `".DB_PREFIX."modules` m
     WHERE m.folder = 'billing'
       AND NOT EXISTS (SELECT 1 FROM `".DB_PREFIX."module_menus` mm WHERE mm.module_id = m.id AND mm.subpage = 'admin_config' AND mm.group = 'admin')",
    "INSERT INTO `".DB_PREFIX."module_menus` (`module_id`, `subpage`, `group`, `menu_name`, `pos`)
     SELECT m.id, 'admin_payments', 'admin', 'Billing Payments', 1 FROM `".DB_PREFIX."modules` m
     WHERE m.folder = 'billing' AND NOT EXISTS (SELECT 1 FROM `".DB_PREFIX."module_menus` mm WHERE mm.module_id = m.id AND mm.subpage = 'admin_payments' AND mm.group = 'admin')",
    "INSERT INTO `".DB_PREFIX."module_menus` (`module_id`, `subpage`, `group`, `menu_name`, `pos`)
     SELECT m.id, 'admin_orders', 'admin', 'Billing Orders', 2 FROM `".DB_PREFIX."modules` m
     WHERE m.folder = 'billing' AND NOT EXISTS (SELECT 1 FROM `".DB_PREFIX."module_menus` mm WHERE mm.module_id = m.id AND mm.subpage = 'admin_orders' AND mm.group = 'admin')",
    "INSERT INTO `".DB_PREFIX."module_menus` (`module_id`, `subpage`, `group`, `menu_name`, `pos`)
     SELECT m.id, 'admin_invoices', 'admin', 'Billing Invoices', 3 FROM `".DB_PREFIX."modules` m
     WHERE m.folder = 'billing' AND NOT EXISTS (SELECT 1 FROM `".DB_PREFIX."module_menus` mm WHERE mm.module_id = m.id AND mm.subpage = 'admin_invoices' AND mm.group = 'admin')",
    "INSERT INTO `".DB_PREFIX."module_menus` (`module_id`, `subpage`, `group`, `menu_name`, `pos`)
     SELECT m.id, 'admin_cancellations', 'admin', 'Billing Cancellations', 4 FROM `".DB_PREFIX."modules` m
     WHERE m.folder = 'billing' AND NOT EXISTS (SELECT 1 FROM `".DB_PREFIX."module_menus` mm WHERE mm.module_id = m.id AND mm.subpage = 'admin_cancellations' AND mm.group = 'admin')",
    "INSERT INTO `".DB_PREFIX."module_menus` (`module_id`, `subpage`, `group`, `menu_name`, `pos`)
     SELECT m.id, 'admin_coupons', 'admin', 'Billing Coupons', 5 FROM `".DB_PREFIX."modules` m
     WHERE m.folder = 'billing' AND NOT EXISTS (SELECT 1 FROM `".DB_PREFIX."module_menus` mm WHERE mm.module_id = m.id AND mm.subpage = 'admin_coupons' AND mm.group = 'admin')",
    "INSERT INTO `".DB_PREFIX."module_menus` (`module_id`, `subpage`, `group`, `menu_name`, `pos`)
     SELECT m.id, 'admin_locations', 'admin', 'Billing Locations', 6 FROM `".DB_PREFIX."modules` m
     WHERE m.folder = 'billing' AND NOT EXISTS (SELECT 1 FROM `".DB_PREFIX."module_menus` mm WHERE mm.module_id = m.id AND mm.subpage = 'admin_locations' AND mm.group = 'admin')"
);

// db_version 13 — consolidate the billing administration menu.
$install_queries[13] = array(
    "DELETE mm FROM `".DB_PREFIX."module_menus` mm
     INNER JOIN `".DB_PREFIX."modules` m ON m.id = mm.module_id
     WHERE m.folder = 'billing' AND mm.group = 'admin'",
    "INSERT INTO `".DB_PREFIX."module_menus` (`module_id`, `subpage`, `group`, `menu_name`, `pos`)
     SELECT m.id, 'billing_setup', 'admin', 'Billing Setup', 0
     FROM `".DB_PREFIX."modules` m
     WHERE m.folder = 'billing'
       AND NOT EXISTS (SELECT 1 FROM `".DB_PREFIX."module_menus` mm WHERE mm.module_id = m.id AND mm.subpage = 'billing_setup' AND mm.group = 'admin')",
    "INSERT INTO `".DB_PREFIX."module_menus` (`module_id`, `subpage`, `group`, `menu_name`, `pos`)
     SELECT m.id, 'billing_operations', 'admin', 'Billing Operations', 1
     FROM `".DB_PREFIX."modules` m
     WHERE m.folder = 'billing'
       AND NOT EXISTS (SELECT 1 FROM `".DB_PREFIX."module_menus` mm WHERE mm.module_id = m.id AND mm.subpage = 'billing_operations' AND mm.group = 'admin')"
);

// -----------------------------------------------------------------------
// db_version 2 — Safe idempotent column migrations for existing installs.
// Each callable queries INFORMATION_SCHEMA to confirm the column is absent
// before issuing ALTER TABLE, so this migration is safe to re-run.
//
// NOTE: The 'DB_PREFIXtable_name' placeholder inside SQL string
// literals is intentional.  Both $db->query() and $db->resultQuery()
// call str_replace("DB_PREFIX", $this->table_prefix, $query) at
// the PHP level before passing the SQL to MySQL, so the placeholder is
// resolved to the real prefix (e.g. 'DB_PREFIXbilling_orders') even when it
// appears inside a single-quoted string in the SQL text.
// -----------------------------------------------------------------------
$install_queries[2] = array(
    // billing_orders: add discount_amount if missing
    function($db) {
        $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXbilling_orders' AND COLUMN_NAME = 'discount_amount'");
        if ($r && isset($r[0]['cnt']) && (int)$r[0]['cnt'] > 0) return true;
        return (bool)$db->query("ALTER TABLE `DB_PREFIXbilling_orders` ADD `discount_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `price`");
    },
    // billing_invoices: add home_id if missing (needed by cron-shop.php join)
    function($db) {
        $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXbilling_invoices' AND COLUMN_NAME = 'home_id'");
        if ($r && isset($r[0]['cnt']) && (int)$r[0]['cnt'] > 0) return true;
        return (bool)$db->query("ALTER TABLE `DB_PREFIXbilling_invoices` ADD `home_id` INT(11) NOT NULL DEFAULT 0 AFTER `service_id`");
    },
    // billing_invoices: add discount_amount if missing
    function($db) {
        $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXbilling_invoices' AND COLUMN_NAME = 'discount_amount'");
        if ($r && isset($r[0]['cnt']) && (int)$r[0]['cnt'] > 0) return true;
        return (bool)$db->query("ALTER TABLE `DB_PREFIXbilling_invoices` ADD `discount_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `amount`");
    },
    // billing_invoices: add billing_status (lifecycle: Active/Invoiced/Expired) if missing
    function($db) {
        $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXbilling_invoices' AND COLUMN_NAME = 'billing_status'");
        if ($r && isset($r[0]['cnt']) && (int)$r[0]['cnt'] > 0) return true;
        return (bool)$db->query("ALTER TABLE `DB_PREFIXbilling_invoices` ADD `billing_status` VARCHAR(16) NOT NULL DEFAULT 'due' AFTER `status`");
    },
    // billing_invoices: add rate_type enum if missing
    function($db) {
        $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXbilling_invoices' AND COLUMN_NAME = 'rate_type'");
        if ($r && isset($r[0]['cnt']) && (int)$r[0]['cnt'] > 0) return true;
        return (bool)$db->query("ALTER TABLE `DB_PREFIXbilling_invoices` ADD `rate_type` ENUM('daily','monthly','yearly') NOT NULL DEFAULT 'monthly' AFTER `invoice_duration`");
    },
    // billing_invoices: add rate_per_player if missing
    function($db) {
        $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXbilling_invoices' AND COLUMN_NAME = 'rate_per_player'");
        if ($r && isset($r[0]['cnt']) && (int)$r[0]['cnt'] > 0) return true;
        return (bool)$db->query("ALTER TABLE `DB_PREFIXbilling_invoices` ADD `rate_per_player` DECIMAL(15,4) NOT NULL DEFAULT 0 AFTER `rate_type`");
    },
    // billing_invoices: add players if missing
    function($db) {
        $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXbilling_invoices' AND COLUMN_NAME = 'players'");
        if ($r && isset($r[0]['cnt']) && (int)$r[0]['cnt'] > 0) return true;
        return (bool)$db->query("ALTER TABLE `DB_PREFIXbilling_invoices` ADD `players` INT(11) NOT NULL DEFAULT 0 AFTER `rate_per_player`");
    },
    // billing_invoices: add subtotal if missing
    function($db) {
        $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXbilling_invoices' AND COLUMN_NAME = 'subtotal'");
        if ($r && isset($r[0]['cnt']) && (int)$r[0]['cnt'] > 0) return true;
        return (bool)$db->query("ALTER TABLE `DB_PREFIXbilling_invoices` ADD `subtotal` DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER `players`");
    },
    // billing_invoices: add total_due if missing
    function($db) {
        $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXbilling_invoices' AND COLUMN_NAME = 'total_due'");
        if ($r && isset($r[0]['cnt']) && (int)$r[0]['cnt'] > 0) return true;
        return (bool)$db->query("ALTER TABLE `DB_PREFIXbilling_invoices` ADD `total_due` DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER `subtotal`");
    },
    // billing_invoices: add payment_status enum if missing
    function($db) {
        $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXbilling_invoices' AND COLUMN_NAME = 'payment_status'");
        if ($r && isset($r[0]['cnt']) && (int)$r[0]['cnt'] > 0) return true;
        return (bool)$db->query("ALTER TABLE `DB_PREFIXbilling_invoices` ADD `payment_status` ENUM('unpaid','paid','cancelled','refunded') NOT NULL DEFAULT 'unpaid' AFTER `currency`");
    },
    // billing_invoices: add coupon_id if missing
    function($db) {
        $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXbilling_invoices' AND COLUMN_NAME = 'coupon_id'");
        if ($r && isset($r[0]['cnt']) && (int)$r[0]['cnt'] > 0) return true;
        return (bool)$db->query("ALTER TABLE `DB_PREFIXbilling_invoices` ADD `coupon_id` INT(11) NOT NULL DEFAULT 0 AFTER `qty`");
    },
    // Create billing_config table for cron-shop settings if missing
    "CREATE TABLE IF NOT EXISTS `DB_PREFIXbilling_config` (
        `config_id`                 INT(11)                          NOT NULL AUTO_INCREMENT,
        `game_key`                  VARCHAR(100)                     NULL DEFAULT NULL,
        `enabled`                   TINYINT(1)                       NOT NULL DEFAULT 1,
        `grace_days`                INT(11)                          NOT NULL DEFAULT 0,
        `delete_after_expired_days` INT(11)                          NOT NULL DEFAULT 7,
        `rate_type`                 ENUM('daily','monthly','yearly') NOT NULL DEFAULT 'monthly',
        `price_per_player`          DECIMAL(10,4)                    NOT NULL DEFAULT 0.0000,
        PRIMARY KEY (`config_id`),
        KEY `game_key` (`game_key`),
        KEY `enabled`  (`enabled`)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4;",
    // Create billing_coupons table if missing (older installs using panel.sql may not have it)
    "CREATE TABLE IF NOT EXISTS `DB_PREFIXbilling_coupons` (
        `coupon_id`         INT(11)                              NOT NULL AUTO_INCREMENT,
        `code`              VARCHAR(50)                          NOT NULL,
        `name`              VARCHAR(255)                         NOT NULL DEFAULT '',
        `description`       TEXT                                 NULL,
        `discount_percent`  DECIMAL(5,2)                         NOT NULL DEFAULT 0.00,
        `usage_type`        ENUM('one_time','permanent')         NOT NULL DEFAULT 'one_time',
        `game_filter_type`  ENUM('all_games','specific_games')   NOT NULL DEFAULT 'all_games',
        `game_filter_list`  TEXT                                 NULL,
        `max_uses`          INT(11)                              NULL,
        `current_uses`      INT(11)                              NOT NULL DEFAULT 0,
        `expires`           DATETIME                             NULL,
        `created_date`      DATETIME                             NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `created_by`        INT(11)                              NULL,
        `is_active`         TINYINT(1)                           NOT NULL DEFAULT 1,
        PRIMARY KEY (`coupon_id`),
        UNIQUE KEY `idx_code`       (`code`),
        KEY `idx_active_expires`    (`is_active`,`expires`),
        KEY `idx_created_by`        (`created_by`)
    ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4;"
);

// -----------------------------------------------------------------------
// db_version 3 — Add billing_paypal_webhook_events table for idempotent
// webhook event processing.
// -----------------------------------------------------------------------
$install_queries[3] = array(
    "CREATE TABLE IF NOT EXISTS `DB_PREFIXbilling_paypal_webhook_events` (
        `id`                INT(11)       NOT NULL AUTO_INCREMENT,
        `paypal_event_id`   VARCHAR(100)  NOT NULL DEFAULT '',
        `event_type`        VARCHAR(100)  NOT NULL DEFAULT '',
        `resource_id`       VARCHAR(100)  NOT NULL DEFAULT '',
        `order_id`          VARCHAR(100)  NOT NULL DEFAULT '',
        `capture_id`        VARCHAR(100)  NOT NULL DEFAULT '',
        `billing_order_id`  INT(11)       NOT NULL DEFAULT 0,
        `processing_status` VARCHAR(50)   NOT NULL DEFAULT 'received',
        `raw_json`          MEDIUMTEXT    NULL,
        `created_at`        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `processed_at`      DATETIME      NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uidx_paypal_event_id` (`paypal_event_id`),
        KEY `idx_event_type`          (`event_type`),
        KEY `idx_billing_order_id`    (`billing_order_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
);

// -----------------------------------------------------------------------
// db_version 4 — Add billing_paypal_errors table for checkout error logging.
// -----------------------------------------------------------------------
$install_queries[4] = array(
    "CREATE TABLE IF NOT EXISTS `DB_PREFIXbilling_paypal_errors` (
        `id`                INT           NOT NULL AUTO_INCREMENT,
        `context`           VARCHAR(64)   NOT NULL DEFAULT '',
        `error_code`        VARCHAR(128)  NOT NULL DEFAULT '',
        `message`           TEXT          NULL,
        `paypal_debug_id`   VARCHAR(128)  NULL,
        `order_id`          VARCHAR(128)  NULL,
        `capture_id`        VARCHAR(128)  NULL,
        `billing_order_id`  INT           NULL,
        `user_id`           INT           NULL,
        `raw_json`          LONGTEXT      NULL,
        `created_at`        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_context`    (`context`),
        KEY `idx_created_at` (`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
);

// -----------------------------------------------------------------------
// db_version 5 — Preserve the unused legacy service/node mapping table by
// renaming it to a *_deprecated_backup table instead of dropping it.
// -----------------------------------------------------------------------
$install_queries[5] = array(
    function($db) {
        $legacy = 'DB_PREFIXbilling_service_remote_servers';
        $backup = 'DB_PREFIXbilling_service_remote_servers_deprecated_backup';
        $legacyCheck = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$legacy}'");
        if (!$legacyCheck || empty($legacyCheck[0]['cnt']) || (int)$legacyCheck[0]['cnt'] === 0) return true;

        $backupCheck = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$backup}'");
        if ($backupCheck && !empty($backupCheck[0]['cnt']) && (int)$backupCheck[0]['cnt'] > 0) return true;

        return (bool)$db->query("RENAME TABLE `{$legacy}` TO `{$backup}`");
    }
);

// -----------------------------------------------------------------------
// db_version 6 — Add server_os column to remote_servers for OS-aware
// game/service selection in the billing storefront.
// Default 'linux' preserves existing behaviour for all current installs.
// -----------------------------------------------------------------------
$install_queries[6] = array(
    function($db) {
        $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXremote_servers' AND COLUMN_NAME = 'server_os'");
        if ($r && isset($r[0]['cnt']) && (int)$r[0]['cnt'] > 0) return true;
        return (bool)$db->query("ALTER TABLE `DB_PREFIXremote_servers` ADD `server_os` ENUM('linux','windows','any') NOT NULL DEFAULT 'linux' AFTER `display_public_ip`");
    }
);

// -----------------------------------------------------------------------
// db_version 7 — Ensure period_start and period_end columns exist in
// billing_invoices.  These columns were defined in the baseline CREATE TABLE
// (db_version 1) but no migration was provided for existing installations
// that created the table before those columns were added, causing a fatal
// "Unknown column 'period_start'" error in add_to_cart.php.
// Each callable uses INFORMATION_SCHEMA so it is safe to re-run.
// -----------------------------------------------------------------------
$install_queries[7] = array(
    // billing_invoices: add period_start if missing
    function($db) {
        $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXbilling_invoices' AND COLUMN_NAME = 'period_start'");
        if ($r && isset($r[0]['cnt']) && (int)$r[0]['cnt'] > 0) return true;
        return (bool)$db->query("ALTER TABLE `DB_PREFIXbilling_invoices` ADD `period_start` DATETIME NULL AFTER `players`");
    },
    // billing_invoices: add period_end if missing
    function($db) {
        $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXbilling_invoices' AND COLUMN_NAME = 'period_end'");
        if ($r && isset($r[0]['cnt']) && (int)$r[0]['cnt'] > 0) return true;
        return (bool)$db->query("ALTER TABLE `DB_PREFIXbilling_invoices` ADD `period_end` DATETIME NULL AFTER `period_start`");
    },
);

// -----------------------------------------------------------------------
// db_version 8 — Phase 2 lifecycle guards.
// Adds only verified drift needed by centralized billing lifecycle paths.
// -----------------------------------------------------------------------
$install_queries[8] = array(
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXserver_homes', 'billing_status', "VARCHAR(16) NOT NULL DEFAULT 'Active'"); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXserver_homes', 'next_invoice_date', 'DATETIME NULL DEFAULT NULL'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXserver_homes', 'billing_enabled', 'TINYINT(1) NOT NULL DEFAULT 0'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXserver_homes', 'last_invoice_id', 'INT(11) NOT NULL DEFAULT 0'); },
    function($db) {
        $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXbilling_orders' AND COLUMN_NAME = 'paypal_data'");
        if ($r && isset($r[0]['cnt']) && (int)$r[0]['cnt'] > 0) return true;
        return (bool)$db->query("ALTER TABLE `DB_PREFIXbilling_orders` ADD `paypal_data` TEXT NULL AFTER `coupon_id`");
    },
    function($db) {
        $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXbilling_invoices' AND COLUMN_NAME = 'home_id'");
        if ($r && isset($r[0]['cnt']) && (int)$r[0]['cnt'] > 0) return true;
        return (bool)$db->query("ALTER TABLE `DB_PREFIXbilling_invoices` ADD INDEX `idx_billing_invoices_home_id` (`home_id`)");
    },
    // gamemanager install_queries[2] also adds these columns (same definitions),
    // but modules install in alphabetical order, so billing runs first and the
    // two indexes below would find no columns on a fresh build. Add the two
    // columns the indexes need here, before the index steps.
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXserver_homes', 'billing_enabled', 'TINYINT(1) NOT NULL DEFAULT 0'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXserver_homes', 'last_invoice_id', 'INT NOT NULL DEFAULT 0'); },
    function($db) {
        $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXserver_homes' AND INDEX_NAME = 'idx_server_homes_billing_cron'");
        if ($r && isset($r[0]['cnt']) && (int)$r[0]['cnt'] > 0) return true;
        return (bool)$db->query("ALTER TABLE `DB_PREFIXserver_homes` ADD INDEX `idx_server_homes_billing_cron` (`billing_enabled`, `billing_status`, `next_invoice_date`)");
    },
    function($db) {
        $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXserver_homes' AND INDEX_NAME = 'idx_server_homes_last_invoice_id'");
        if ($r && isset($r[0]['cnt']) && (int)$r[0]['cnt'] > 0) return true;
        return (bool)$db->query("ALTER TABLE `DB_PREFIXserver_homes` ADD INDEX `idx_server_homes_last_invoice_id` (`last_invoice_id`)");
    },
);

// db_version 9 — cancellation requests, refund policy, and expiry cancellation.
$install_queries[9] = array(
    "CREATE TABLE IF NOT EXISTS `DB_PREFIXbilling_cancellation_requests` (
        `request_id` INT(11) NOT NULL AUTO_INCREMENT,
        `home_id` INT(11) NOT NULL, `order_id` INT(11) NOT NULL, `user_id` INT(11) NOT NULL,
        `mode` ENUM('immediate','end_of_term') NOT NULL,
        `status` ENUM('pending','approved','rejected','completed','failed') NOT NULL DEFAULT 'pending',
        `requested_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, `decided_at` DATETIME NULL,
        `decided_by` INT(11) NULL, `refund_amount` DECIMAL(10,2) NULL,
        `refund_currency` VARCHAR(3) NOT NULL DEFAULT 'USD',
        `refund_status` ENUM('none','pending','refunded','manual_required','failed') NOT NULL DEFAULT 'none',
        `refund_txid` VARCHAR(255) NULL, `note` TEXT NULL,
        PRIMARY KEY (`request_id`), KEY `idx_cancel_home_status` (`home_id`,`status`), KEY `idx_cancel_status` (`status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    function($db) { $r=$db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='DB_PREFIXbilling_config' AND COLUMN_NAME='refund_full_days'"); return ($r && (int)$r[0]['cnt']>0) || (bool)$db->query("ALTER TABLE `DB_PREFIXbilling_config` ADD `refund_full_days` INT(11) NOT NULL DEFAULT 30"); },
    function($db) { $r=$db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='DB_PREFIXserver_homes' AND COLUMN_NAME='cancel_at_expiry'"); return ($r && (int)$r[0]['cnt']>0) || (bool)$db->query("ALTER TABLE `DB_PREFIXserver_homes` ADD `cancel_at_expiry` TINYINT(1) NOT NULL DEFAULT 0"); }
);


// -----------------------------------------------------------------------
// db_version 10 - locations (regions and cities), machine location and install
// toggle, per-game minimum resources, placement headroom, and PayPal credential
// columns (previously added by sql/010_paypal_credentials.sql).
if (!function_exists('billing_add_column_if_missing')) {
    function billing_add_column_if_missing($db, $table, $column, $definition)
    {
        $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $table . "' AND COLUMN_NAME = '" . $column . "'");
        if ($r && isset($r[0]['cnt']) && (int)$r[0]['cnt'] > 0) return true;
        return (bool)$db->query("ALTER TABLE `" . $table . "` ADD `" . $column . "` " . $definition);
    }
}
$install_queries[10] = array(
    "CREATE TABLE IF NOT EXISTS `DB_PREFIXbilling_locations` (
        `location_id` INT(11) NOT NULL AUTO_INCREMENT,
        `parent_id` INT(11) NULL,
        `kind` ENUM('region','city') NOT NULL,
        `name` VARCHAR(120) NOT NULL,
        `enabled` TINYINT(1) NOT NULL DEFAULT 1,
        PRIMARY KEY (`location_id`), KEY `idx_loc_parent` (`parent_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXremote_servers', 'location_id', 'INT(11) NULL'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXremote_servers', 'install_enabled', 'TINYINT(1) NOT NULL DEFAULT 1'); },
    "CREATE TABLE IF NOT EXISTS `DB_PREFIXbilling_service_requirements` (
        `home_cfg_id` INT(11) NOT NULL,
        `min_cpu_cores` DECIMAL(6,2) NOT NULL DEFAULT 0,
        `min_ram_mb` INT(11) NOT NULL DEFAULT 0,
        `min_disk_gb` INT(11) NOT NULL DEFAULT 0,
        PRIMARY KEY (`home_cfg_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_config', 'headroom_cpu_pct', 'TINYINT NOT NULL DEFAULT 70'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_config', 'headroom_ram_pct', 'TINYINT NOT NULL DEFAULT 70'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_config', 'headroom_disk_pct', 'TINYINT NOT NULL DEFAULT 85'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_config', 'paypal_mode', "ENUM('sandbox','live') NOT NULL DEFAULT 'sandbox'"); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_config', 'paypal_client_id', 'VARCHAR(255) NULL'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_config', 'paypal_client_secret_enc', 'TEXT NULL'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_config', 'paypal_webhook_id', 'VARCHAR(255) NULL'); }
);

// db_version 27 - each remote server can be shown or hidden as its own storefront location.
$install_queries[27] = array(
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXremote_servers', 'storefront_enabled', 'TINYINT(1) NOT NULL DEFAULT 1'); }
);

// db_version 31 - status history is enabled per agent, with daily hardware baselines.
$install_queries[31] = array(
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXremote_servers', 'stats_enabled', 'TINYINT(1) NOT NULL DEFAULT 1'); },
    "CREATE TABLE IF NOT EXISTS `DB_PREFIXserver_baseline` (
        `remote_server_id` INT NOT NULL, `measured_at` INT UNSIGNED NOT NULL, `cpu_model` VARCHAR(128) NOT NULL,
        `cores` SMALLINT UNSIGNED NULL, `cpu_score` INT UNSIGNED NULL, `disk_write_mb_s` DECIMAL(9,1) NULL,
        `fsync_ms_avg` DECIMAL(9,2) NULL, `fsync_ms_p95` DECIMAL(9,2) NULL, `error` VARCHAR(255) NULL,
        PRIMARY KEY (`remote_server_id`,`measured_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

// db_version 32 — storefront abuse protection and account verification fields.
$install_queries[32] = array(
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXusers', 'users_email_verified', 'TINYINT(1) NOT NULL DEFAULT 1'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXusers', 'users_email_verify_token', 'CHAR(64) NULL'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXusers', 'users_email_verify_expires', 'DATETIME NULL'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXusers', 'billing_server_limit', 'INT NULL'); },
    "CREATE TABLE IF NOT EXISTS `DB_PREFIXbilling_coupon_redemptions` (`coupon_id` INT NOT NULL, `user_id` INT NOT NULL, `invoice_id` INT NOT NULL, `redeemed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (`coupon_id`,`user_id`), KEY `idx_coupon_redemptions_user` (`user_id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS `DB_PREFIXbilling_rate_limit` (`bucket` VARCHAR(40) NOT NULL, `key_hash` CHAR(64) NOT NULL, `window_start` DATETIME NOT NULL, `count` INT NOT NULL DEFAULT 0, PRIMARY KEY (`bucket`,`key_hash`,`window_start`), KEY `idx_rate_limit_window` (`window_start`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

// db_version 33 - Billing > Payment gateways has an "Automatic billing" switch (billing_config.automation_enabled).
// Off by default: cron/cron-shop.php then makes no invoices, charges, suspensions or deletions. Idempotent.
$install_queries[33] = array(
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_config', 'automation_enabled', 'TINYINT(1) NOT NULL DEFAULT 0'); },
);

// db_version 34 - server ownership limits and the VIP role. Same as sql/migrations/0039. Idempotent.
// users.users_role already fits 'vip'. Drops the old "established days" setting and the old default of 3 servers.
$install_queries[34] = array(
    "DELETE FROM `DB_PREFIXsettings` WHERE `setting` = 'billing_limit_established_days'",
    "DELETE FROM `DB_PREFIXsettings` WHERE `setting` = 'billing_limit_servers_new' AND `value` = '3'",
);

// db_version 29 - server content ticked on the order page, kept with the invoice (and linked to the server once it exists).
// Same as sql/migrations/0033. Idempotent.
$install_queries[29] = array(
    "CREATE TABLE IF NOT EXISTS `DB_PREFIXbilling_invoice_content` (
        `invoice_id` INT(11) NOT NULL,
        `addon_id` INT(11) NOT NULL,
        `name` VARCHAR(80) NOT NULL,
        `home_id` INT(11) NOT NULL DEFAULT 0,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`invoice_id`, `addon_id`),
        KEY `idx_bic_home` (`home_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

// db_version 28 - optional per-game RAM ceiling.
$install_queries[28] = array(
    // placement_requirements is created by sql/migrations/0021, which a fresh schema build runs after the module
    // steps; migration 0032 adds the column there. Where the table already exists (an upgrade) add it here.
    function($db) {
        $t = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXplacement_requirements'");
        if (!$t || (int)$t[0]['cnt'] === 0) return true;
        return billing_add_column_if_missing($db, 'DB_PREFIXplacement_requirements', 'ram_max_mb', 'INT NULL');
    }
);

// db_version 11 - game catalog on billing_services: one row per game, pricing modes on the game,
// agents allowed per game, and a location tree of any depth (billing_locations.kind is a free label).
$install_queries[11] = array(
    "ALTER TABLE `DB_PREFIXbilling_locations` MODIFY `kind` VARCHAR(32) NOT NULL DEFAULT 'region'",
    "CREATE TABLE IF NOT EXISTS `DB_PREFIXbilling_service_agents` (
        `service_id` INT(11) NOT NULL,
        `remote_server_id` INT(11) NOT NULL,
        PRIMARY KEY (`service_id`, `remote_server_id`),
        KEY `idx_bsa_remote` (`remote_server_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    function($db) {
        $rows = $db->resultQuery("SELECT service_id, remote_server_id FROM `DB_PREFIXbilling_services` WHERE remote_server_id <> ''");
        foreach ((array)$rows as $row) {
            foreach (preg_split('/[\s,]+/', trim((string)$row['remote_server_id'])) as $rsid) {
                $rsid = (int)$rsid;
                if ($rsid > 0) {
                    $db->query("INSERT IGNORE INTO `DB_PREFIXbilling_service_agents` (service_id, remote_server_id) VALUES (" . (int)$row['service_id'] . ", " . $rsid . ")");
                }
            }
        }
        return true;
    },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_services', 'pricing_mode', "VARCHAR(16) NOT NULL DEFAULT 'per_slot'"); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_services', 'base_slots', 'INT(11) NOT NULL DEFAULT 0'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_services', 'per_slot_price_monthly', 'FLOAT(15,4) NOT NULL DEFAULT 0'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_services', 'base_price_monthly', 'FLOAT(15,4) NOT NULL DEFAULT 0'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_services', 'extra_price_per_slot_monthly', 'FLOAT(15,4) NOT NULL DEFAULT 0'); },
    "CREATE TABLE IF NOT EXISTS `DB_PREFIXbilling_service_tiers` (
        `service_id` INT(11) NOT NULL,
        `tier_key` VARCHAR(16) NOT NULL,
        `slot_count` INT(11) NOT NULL DEFAULT 0,
        `price_monthly` FLOAT(15,4) NOT NULL DEFAULT 0,
        PRIMARY KEY (`service_id`, `tier_key`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

// db_version 14 - one Billing entry in the Administration menu. All billing admin screens are
// tabs of that page (panel_admin.php). Idempotent: removes the old Billing Setup / Billing Operations
// rows and adds the Billing row only when it is missing.
$install_queries[14] = array(
    "DELETE mm FROM `".DB_PREFIX."module_menus` mm
     INNER JOIN `".DB_PREFIX."modules` m ON m.id = mm.module_id
     WHERE m.folder = 'billing' AND mm.group = 'admin' AND mm.subpage IN ('billing_setup', 'billing_operations')",
    "INSERT INTO `".DB_PREFIX."module_menus` (`module_id`, `subpage`, `group`, `menu_name`, `pos`)
     SELECT m.id, 'billing', 'admin', 'Billing', 0
     FROM `".DB_PREFIX."modules` m
     WHERE m.folder = 'billing'
       AND NOT EXISTS (SELECT 1 FROM `".DB_PREFIX."module_menus` mm WHERE mm.module_id = m.id AND mm.subpage = 'billing' AND mm.group = 'admin')"
);

// db_version 15 - services besides game servers (server setup, custom development, ...).
// Service types are edited by the admin; each order is a service request tied to a support ticket and to
// one invoice per payment stage. Idempotent: tables are created only when missing, the invoice columns
// only when absent, and the starter service types only when the table is empty.
$install_queries[15] = array(
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."billing_service_types` (
        `type_id` INT(11) NOT NULL AUTO_INCREMENT,
        `slug` VARCHAR(40) NOT NULL,
        `name` VARCHAR(80) NOT NULL,
        `kind` VARCHAR(10) NOT NULL DEFAULT 'paid',
        `summary` VARCHAR(255) NOT NULL DEFAULT '',
        `description` TEXT NULL,
        `price_mode` VARCHAR(10) NOT NULL DEFAULT 'quote',
        `price` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        `stages` TEXT NULL,
        `fields` TEXT NULL,
        `enabled` TINYINT(1) NOT NULL DEFAULT 1,
        `sort_order` INT(11) NOT NULL DEFAULT 0,
        PRIMARY KEY (`type_id`),
        UNIQUE KEY `slug` (`slug`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."billing_service_requests` (
        `request_id` INT(11) NOT NULL AUTO_INCREMENT,
        `type_id` INT(11) NOT NULL,
        `user_id` INT(11) NOT NULL,
        `home_id` INT(11) NOT NULL DEFAULT 0,
        `tid` INT(11) NOT NULL DEFAULT 0,
        `details` TEXT NULL,
        `total_price` DECIMAL(10,2) NULL DEFAULT NULL,
        `next_stage` INT(11) NOT NULL DEFAULT 1,
        `status` VARCHAR(20) NOT NULL DEFAULT 'awaiting_quote',
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`request_id`),
        KEY `user_id` (`user_id`),
        KEY `tid` (`tid`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    function($db) {
        $cols = array(
            'invoice_kind' => "VARCHAR(10) NOT NULL DEFAULT 'game'",
            'request_id'   => "INT(11) NOT NULL DEFAULT 0",
            'stage_no'     => "INT(11) NOT NULL DEFAULT 0",
            'stage_label'  => "VARCHAR(60) NOT NULL DEFAULT ''",
        );
        foreach ($cols as $name => $def) {
            $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXbilling_invoices' AND COLUMN_NAME = '".$name."'");
            if ($r && isset($r[0]['cnt']) && (int)$r[0]['cnt'] > 0) continue;
            if (!$db->query("ALTER TABLE `DB_PREFIXbilling_invoices` ADD `".$name."` ".$def)) return false;
        }
        return true;
    },
    function($db) {
        $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM `DB_PREFIXbilling_service_types`");
        if ($r && isset($r[0]['cnt']) && (int)$r[0]['cnt'] > 0) return true;
        $two = json_encode(array(array('label' => 'Deposit to start', 'percent' => 50), array('label' => 'Payment on delivery', 'percent' => 50)));
        $one = json_encode(array(array('label' => 'Payment', 'percent' => 100)));
        $setup = json_encode(array(
            array('label' => 'Game', 'type' => 'text', 'required' => true),
            array('label' => 'Mods or plugins to install', 'type' => 'textarea', 'required' => false),
            array('label' => 'Settings you want (slots, difficulty, rules)', 'type' => 'textarea', 'required' => false),
        ));
        $dev = json_encode(array(
            array('label' => 'Game', 'type' => 'text', 'required' => true),
            array('label' => 'What should it do?', 'type' => 'textarea', 'required' => true),
            array('label' => 'Deadline, if any', 'type' => 'text', 'required' => false),
        ));
        $rows = array(
            array('support', 'Support Request', 'support', 'Help with your server, billing or an account question.', 'fixed', 0, $one, '[]', 1),
            array('server-setup', 'Server Setup', 'paid', 'We install and configure your game, mods and settings for you.', 'fixed', 25, $one, $setup, 2),
            array('custom-development', 'Custom Development', 'paid', 'We build a mod, script or feature for your server. We quote after we read your idea.', 'quote', 0, $two, $dev, 3),
        );
        foreach ($rows as $x) {
            $ok = $db->query("INSERT INTO `DB_PREFIXbilling_service_types` (slug, name, kind, summary, price_mode, price, stages, fields, enabled, sort_order) VALUES ('"
                . $db->real_escape_string($x[0]) . "','" . $db->real_escape_string($x[1]) . "','" . $x[2] . "','" . $db->real_escape_string($x[3]) . "','"
                . $x[4] . "'," . (float)$x[5] . ",'" . $db->real_escape_string($x[6]) . "','" . $db->real_escape_string($x[7]) . "',1," . (int)$x[8] . ")");
            if (!$ok) return false;
        }
        return true;
    }
);

// db_version 16 - Stripe: settings in billing_config, one Stripe customer per user and mode, the
// subscription on each order, and the webhook event log (each event applied once). Idempotent:
// tables only when missing, columns and the index only when absent.
$install_queries[16] = array(
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."billing_stripe_customers` (
        `user_id` INT(11) NOT NULL,
        `mode` VARCHAR(4) NOT NULL DEFAULT 'test',
        `customer_id` VARCHAR(64) NOT NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`user_id`, `mode`),
        KEY `customer_id` (`customer_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."billing_stripe_events` (
        `id` INT(11) NOT NULL AUTO_INCREMENT,
        `event_id` VARCHAR(64) NOT NULL,
        `event_type` VARCHAR(80) NOT NULL,
        `object_id` VARCHAR(80) NOT NULL DEFAULT '',
        `livemode` TINYINT(1) NOT NULL DEFAULT 0,
        `processing_status` VARCHAR(20) NOT NULL DEFAULT 'received',
        `note` VARCHAR(1000) NOT NULL DEFAULT '',
        `raw_json` MEDIUMTEXT NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `processed_at` DATETIME NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `event_id` (`event_id`),
        KEY `event_type` (`event_type`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    function($db) {
        $add = array(
            'billing_config' => array(
                'stripe_mode' => "VARCHAR(4) NOT NULL DEFAULT 'test'",
                'stripe_publishable_key' => "VARCHAR(255) NULL",
                'stripe_secret_key_enc' => "TEXT NULL",
                'stripe_webhook_secret_enc' => "TEXT NULL",
                'stripe_automatic_tax' => "TINYINT(1) NOT NULL DEFAULT 0",
            ),
            'billing_orders' => array(
                'stripe_subscription_id' => "VARCHAR(64) NULL",
                'stripe_customer_id' => "VARCHAR(64) NULL",
            ),
        );
        foreach ($add as $table => $cols) {
            foreach ($cols as $name => $def) {
                $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIX".$table."' AND COLUMN_NAME = '".$name."'");
                if ($r && isset($r[0]['cnt']) && (int)$r[0]['cnt'] > 0) continue;
                if (!$db->query("ALTER TABLE `DB_PREFIX".$table."` ADD `".$name."` ".$def)) return false;
            }
        }
        $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXbilling_orders' AND INDEX_NAME = 'stripe_subscription_id'");
        if (!($r && isset($r[0]['cnt']) && (int)$r[0]['cnt'] > 0)) {
            if (!$db->query("ALTER TABLE `DB_PREFIXbilling_orders` ADD KEY `stripe_subscription_id` (`stripe_subscription_id`)")) return false;
        }
        return true;
    },
);

// db_version 17 - billing schedule and auto-renew. Settings on the global billing_config row:
// invoice_days_before (renewal invoice this many days before the due date), autopay_days_before
// (first automatic charge this many days before the due date, then daily until it is paid; never
// after the due date) and stripe_checkout_ui (hosted page or embedded form). billing_autopay keeps,
// per server, only the payment provider's references (never card data); billing_payment_attempts
// logs every automatic charge. Idempotent.
$install_queries[17] = array(
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."billing_autopay` (
        `home_id` INT(11) NOT NULL,
        `user_id` INT(11) NOT NULL,
        `gateway` VARCHAR(20) NOT NULL DEFAULT 'stripe',
        `customer_ref` VARCHAR(80) NULL,
        `method_ref` VARCHAR(80) NULL,
        `enabled` TINYINT(1) NOT NULL DEFAULT 0,
        `enabled_at` DATETIME NULL,
        `disabled_at` DATETIME NULL,
        `disabled_reason` VARCHAR(120) NOT NULL DEFAULT '',
        PRIMARY KEY (`home_id`),
        KEY `user_id` (`user_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."billing_payment_attempts` (
        `attempt_id` INT(11) NOT NULL AUTO_INCREMENT,
        `invoice_id` INT(11) NOT NULL,
        `home_id` INT(11) NOT NULL DEFAULT 0,
        `gateway` VARCHAR(20) NOT NULL DEFAULT 'stripe',
        `attempt_date` DATE NOT NULL,
        `status` VARCHAR(20) NOT NULL,
        `reference` VARCHAR(80) NOT NULL DEFAULT '',
        `error` VARCHAR(255) NOT NULL DEFAULT '',
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`attempt_id`),
        KEY `invoice_day` (`invoice_id`, `attempt_date`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    function($db) {
        $cols = array(
            'invoice_days_before' => "INT(11) NOT NULL DEFAULT 7",
            'autopay_days_before' => "INT(11) NOT NULL DEFAULT 3",
            'stripe_checkout_ui' => "VARCHAR(10) NOT NULL DEFAULT 'hosted'",
        );
        foreach ($cols as $name => $def) {
            $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXbilling_config' AND COLUMN_NAME = '".$name."'");
            if ($r && isset($r[0]['cnt']) && (int)$r[0]['cnt'] > 0) continue;
            if (!$db->query("ALTER TABLE `DB_PREFIXbilling_config` ADD `".$name."` ".$def)) return false;
        }
        // The daily billing job also needs these server columns; add them where an older install lacks them.
        $homeCols = array('billing_suspended' => "TINYINT(1) NOT NULL DEFAULT 0", 'billing_reminder_sent_for' => "DATE NULL");
        foreach ($homeCols as $name => $def) {
            $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXserver_homes' AND COLUMN_NAME = '".$name."'");
            if ($r && isset($r[0]['cnt']) && (int)$r[0]['cnt'] > 0) continue;
            if (!$db->query("ALTER TABLE `DB_PREFIXserver_homes` ADD `".$name."` ".$def)) return false;
        }
        return true;
    },
);

// db_version 18 - one-time order options (Server Setup at $5 and similar). The options are edited in
// Billing > Order Options. Each ticked option is copied onto its invoice. The old $25 "Server Setup"
// service is switched off because the option replaces it.
// The statements live in includes/order_options.php because the Order Options page runs the same ones.
require_once __DIR__ . '/includes/order_options.php';
$install_queries[18] = order_options_install_sql(DB_PREFIX);

// db_version 19 - percent discount for ordering 3, 6 or 12 months at once (Order Options page).
$install_queries[19] = array(
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_config', 'discount_3m_pct', 'TINYINT NOT NULL DEFAULT 0'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_config', 'discount_6m_pct', 'TINYINT NOT NULL DEFAULT 0'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_config', 'discount_12m_pct', 'TINYINT NOT NULL DEFAULT 0'); }
);

// db_version 20 - Billing > Website storage. One row per state in billing_website_documents: 'draft' (what the
// administrator is editing) and 'published' (what the public site shows). Each body is one JSON document with a
// schema_version. billing_website_revisions keeps a copy of each published document for restore. Idempotent.
$install_queries[20] = array(
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."billing_website_documents` (
        `doc_id` INT(11) NOT NULL AUTO_INCREMENT,
        `doc_state` VARCHAR(12) NOT NULL,
        `schema_version` INT(11) NOT NULL DEFAULT 1,
        `body` MEDIUMTEXT NOT NULL,
        `updated_at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        `updated_by` INT(11) NOT NULL DEFAULT 0,
        PRIMARY KEY (`doc_id`),
        UNIQUE KEY `doc_state` (`doc_state`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."billing_website_revisions` (
        `revision_id` INT(11) NOT NULL AUTO_INCREMENT,
        `schema_version` INT(11) NOT NULL DEFAULT 1,
        `body` MEDIUMTEXT NOT NULL,
        `note` VARCHAR(120) NOT NULL DEFAULT '',
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `created_by` INT(11) NOT NULL DEFAULT 0,
        PRIMARY KEY (`revision_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

// db_version 21 - Billing > Website media library. One row per uploaded image. stored_name is the random file name in
// uploads/website/; original_name is for display only. Idempotent.
$install_queries[21] = array(
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."billing_website_media` (
        `media_id` INT(11) NOT NULL AUTO_INCREMENT,
        `stored_name` VARCHAR(48) NOT NULL,
        `display_name` VARCHAR(120) NOT NULL DEFAULT '',
        `original_name` VARCHAR(200) NOT NULL DEFAULT '',
        `category` VARCHAR(20) NOT NULL DEFAULT 'other',
        `mime` VARCHAR(30) NOT NULL DEFAULT '',
        `width` INT(11) NOT NULL DEFAULT 0,
        `height` INT(11) NOT NULL DEFAULT 0,
        `size_bytes` INT(11) NOT NULL DEFAULT 0,
        `alt_text` VARCHAR(200) NOT NULL DEFAULT '',
        `caption` VARCHAR(300) NOT NULL DEFAULT '',
        `license_info` VARCHAR(300) NOT NULL DEFAULT '',
        `focal_x` INT(11) NOT NULL DEFAULT 50,
        `focal_y` INT(11) NOT NULL DEFAULT 50,
        `uploaded_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `uploaded_by` INT(11) NOT NULL DEFAULT 0,
        PRIMARY KEY (`media_id`),
        UNIQUE KEY `stored_name` (`stored_name`),
        KEY `category` (`category`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

// db_version 22 - private hosting costs (agent_costs, one row per Remote Agent) and financial settings on billing_config
// (the '__global__' row = defaults, a game's row = overrides; NULL inherits). Same as sql/migrations/0026. Idempotent.
$install_queries[22] = array(
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."agent_costs` (
        `remote_server_id` INT(11) NOT NULL,
        `monthly_cost` DECIMAL(10,2) NULL,
        `hardware_cost` DECIMAL(10,2) NULL,
        `licensing_cost` DECIMAL(10,2) NULL,
        `backup_cost` DECIMAL(10,2) NULL,
        `other_cost` DECIMAL(10,2) NULL,
        `currency` CHAR(3) NULL,
        `occupancy_pct` DECIMAL(5,2) NULL,
        `updated_at` BIGINT NOT NULL DEFAULT 0,
        PRIMARY KEY (`remote_server_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_config', 'fin_margin_pct', 'DECIMAL(5,2) NULL'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_config', 'fin_occupancy_pct', 'DECIMAL(5,2) NULL'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_config', 'fin_currency', 'CHAR(3) NULL'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_config', 'fin_fee_pct', 'DECIMAL(5,2) NULL'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_config', 'fin_fixed_fee', 'DECIMAL(10,2) NULL'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_config', 'fin_support_allowance', 'DECIMAL(10,2) NULL'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_config', 'fin_extra_cost', 'DECIMAL(10,2) NULL'); }
);

// db_version 23 - pricing groups, manual game assignments and the price change log. Same as sql/migrations/0027. Idempotent.
$install_queries[23] = array(
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."price_group` (
        `group_id` INT(11) NOT NULL AUTO_INCREMENT,
        `name` VARCHAR(60) NOT NULL,
        `sort_order` INT(11) NOT NULL DEFAULT 0,
        `ram_base_mb` DECIMAL(10,1) NOT NULL DEFAULT 0,
        `ram_slot_mb` DECIMAL(10,2) NOT NULL DEFAULT 0,
        `cpu_base` DECIMAL(6,3) NOT NULL DEFAULT 0,
        `cpu_slot` DECIMAL(6,3) NOT NULL DEFAULT 0,
        `disk_gb` DECIMAL(8,1) NOT NULL DEFAULT 0,
        `margin_pct` DECIMAL(5,2) NULL,
        `per_slot_price` DECIMAL(10,4) NULL,
        `base_slots` INT(11) NULL,
        `base_price` DECIMAL(10,2) NULL,
        `extra_price` DECIMAL(10,4) NULL,
        `tier_small` DECIMAL(10,2) NULL,
        `tier_medium` DECIMAL(10,2) NULL,
        `tier_large` DECIMAL(10,2) NULL,
        `tier_full` DECIMAL(10,2) NULL,
        `updated_at` BIGINT NOT NULL DEFAULT 0,
        PRIMARY KEY (`group_id`),
        UNIQUE KEY `price_group_name` (`name`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."price_group_game` (
        `game_key` VARCHAR(100) NOT NULL,
        `group_id` INT(11) NOT NULL,
        `updated_at` BIGINT NOT NULL DEFAULT 0,
        PRIMARY KEY (`game_key`),
        KEY `price_group_game_group` (`group_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."price_change_log` (
        `change_id` INT(11) NOT NULL AUTO_INCREMENT,
        `batch` VARCHAR(32) NOT NULL,
        `changed_at` BIGINT NOT NULL,
        `admin_user` VARCHAR(100) NOT NULL DEFAULT '',
        `home_cfg_id` INT(11) NOT NULL,
        `remote_server_id` INT(11) NOT NULL,
        `field` VARCHAR(60) NOT NULL,
        `old_value` VARCHAR(40) NULL,
        `new_value` VARCHAR(40) NULL,
        `reason` VARCHAR(200) NOT NULL DEFAULT '',
        PRIMARY KEY (`change_id`),
        KEY `price_change_batch` (`batch`),
        KEY `price_change_game` (`home_cfg_id`, `remote_server_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."competitor_price` (
        `price_id` INT(11) NOT NULL AUTO_INCREMENT,
        `home_cfg_id` INT(11) NOT NULL,
        `provider` VARCHAR(100) NOT NULL,
        `game` VARCHAR(100) NOT NULL DEFAULT '',
        `platform` VARCHAR(20) NOT NULL DEFAULT '',
        `configuration` VARCHAR(120) NOT NULL DEFAULT '',
        `slots_min` INT(11) NOT NULL DEFAULT 0,
        `slots_max` INT(11) NOT NULL DEFAULT 0,
        `ram_gb` DECIMAL(8,2) NULL,
        `location` VARCHAR(100) NOT NULL DEFAULT '',
        `price` DECIMAL(10,4) NOT NULL,
        `currency` CHAR(3) NOT NULL,
        `per` VARCHAR(10) NOT NULL DEFAULT 'SLOT',
        `period` VARCHAR(10) NOT NULL DEFAULT 'monthly',
        `source` VARCHAR(255) NOT NULL DEFAULT '',
        `collected_at` BIGINT NOT NULL DEFAULT 0,
        PRIMARY KEY (`price_id`),
        KEY `competitor_price_game` (`home_cfg_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

// db_version 24 - refund and performance policies. Same as sql/migrations/0029. Idempotent.
// billing_refunds has a UNIQUE key on invoice_id: one refund per paid invoice, ever.
// billing_compensation has a UNIQUE key on home_id + window_start: one compensation per server and day.
$install_queries[24] = array(
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_config', 'refund_policy', "VARCHAR(20) NOT NULL DEFAULT 'prorated'"); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_config', 'refund_auto', 'TINYINT NOT NULL DEFAULT 0'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_config', 'performance_policy', "VARCHAR(12) NOT NULL DEFAULT 'none'"); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_config', 'performance_target_pct', 'DECIMAL(5,2) NOT NULL DEFAULT 99.00'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_invoices', 'policy_snapshot', 'TEXT NULL'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_orders', 'policy_snapshot', 'TEXT NULL'); },
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."billing_refunds` (
        `refund_id` INT(11) NOT NULL AUTO_INCREMENT,
        `invoice_id` INT(11) NOT NULL,
        `request_id` INT(11) NOT NULL DEFAULT 0,
        `order_id` INT(11) NOT NULL DEFAULT 0,
        `home_id` INT(11) NOT NULL DEFAULT 0,
        `gateway` VARCHAR(20) NOT NULL,
        `capture_id` VARCHAR(80) NOT NULL,
        `amount` DECIMAL(10,2) NOT NULL,
        `currency` CHAR(3) NOT NULL,
        `idempotency_key` VARCHAR(100) NOT NULL,
        `status` VARCHAR(12) NOT NULL DEFAULT 'queued',
        `source` VARCHAR(10) NOT NULL DEFAULT 'admin',
        `refund_txid` VARCHAR(80) NOT NULL DEFAULT '',
        `error` VARCHAR(255) NOT NULL DEFAULT '',
        `attempts` INT(11) NOT NULL DEFAULT 0,
        `created_at` BIGINT NOT NULL DEFAULT 0,
        `updated_at` BIGINT NOT NULL DEFAULT 0,
        PRIMARY KEY (`refund_id`),
        UNIQUE KEY `billing_refunds_invoice` (`invoice_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."billing_refund_attempts` (
        `attempt_id` INT(11) NOT NULL AUTO_INCREMENT,
        `refund_id` INT(11) NOT NULL,
        `attempt_no` INT(11) NOT NULL,
        `amount` DECIMAL(10,2) NOT NULL,
        `started_at` BIGINT NOT NULL DEFAULT 0,
        `finished_at` BIGINT NOT NULL DEFAULT 0,
        `result` VARCHAR(12) NOT NULL DEFAULT 'started',
        `error` VARCHAR(255) NOT NULL DEFAULT '',
        `response_txid` VARCHAR(80) NOT NULL DEFAULT '',
        `http_code` INT(11) NOT NULL DEFAULT 0,
        PRIMARY KEY (`attempt_id`),
        KEY `billing_refund_attempts_refund` (`refund_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."billing_compensation` (
        `comp_id` INT(11) NOT NULL AUTO_INCREMENT,
        `home_id` INT(11) NOT NULL,
        `order_id` INT(11) NOT NULL,
        `remote_server_id` INT(11) NOT NULL,
        `window_start` BIGINT NOT NULL,
        `window_end` BIGINT NOT NULL,
        `uptime_pct` DECIMAL(5,2) NOT NULL,
        `seconds` INT(11) NOT NULL DEFAULT 0,
        `status` VARCHAR(12) NOT NULL,
        `note` VARCHAR(255) NOT NULL DEFAULT '',
        `created_at` BIGINT NOT NULL DEFAULT 0,
        `applied_at` BIGINT NOT NULL DEFAULT 0,
        PRIMARY KEY (`comp_id`),
        UNIQUE KEY `billing_compensation_window` (`home_id`, `window_start`),
        KEY `billing_compensation_status` (`status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

// db_version 25 - the old services list no longer has per-service requirements, agents or tiers (the game catalog
// holds them), so the three tables and the deprecated copy of the service/node mapping are dropped.
// Take a database backup first; the data is not copied anywhere.
$install_queries[25] = array(
    "DROP TABLE IF EXISTS `DB_PREFIXbilling_service_requirements`",
    "DROP TABLE IF EXISTS `DB_PREFIXbilling_service_agents`",
    "DROP TABLE IF EXISTS `DB_PREFIXbilling_service_tiers`",
    "DROP TABLE IF EXISTS `DB_PREFIXbilling_service_remote_servers_deprecated_backup`"
);

// Version 26: orders and invoices carry their own product (offer_id, home_cfg_id, service_name), so the old
// billing_services list is no longer read. Existing rows are filled from billing_services and the catalog,
// then the table is renamed billing_services_retired. Drop it in a later release once nothing is missing.
$install_queries[26] = array(
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_orders', 'offer_id', 'INT NOT NULL DEFAULT 0'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_orders', 'home_cfg_id', 'INT NOT NULL DEFAULT 0'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_orders', 'service_name', "VARCHAR(255) NOT NULL DEFAULT ''"); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_invoices', 'offer_id', 'INT NOT NULL DEFAULT 0'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_invoices', 'home_cfg_id', 'INT NOT NULL DEFAULT 0'); },
    function($db) { return billing_add_column_if_missing($db, 'DB_PREFIXbilling_invoices', 'service_name', "VARCHAR(255) NOT NULL DEFAULT ''"); },
    function($db) {
        $t = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='DB_PREFIXbilling_services'");
        if ($t && (int)$t[0]['cnt'] > 0) {
            $db->query("UPDATE `DB_PREFIXbilling_orders` o JOIN `DB_PREFIXbilling_services` s ON s.service_id=o.service_id SET o.home_cfg_id=s.home_cfg_id, o.service_name=s.service_name WHERE o.home_cfg_id=0 AND o.service_id>0");
            $db->query("UPDATE `DB_PREFIXbilling_invoices` i JOIN `DB_PREFIXbilling_services` s ON s.service_id=i.service_id SET i.home_cfg_id=s.home_cfg_id, i.service_name=s.service_name WHERE i.home_cfg_id=0 AND i.service_id>0");
        }
        $o = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='DB_PREFIXcatalog_order_price'");
        if ($o && (int)$o[0]['cnt'] > 0) {
            $db->query("UPDATE `DB_PREFIXbilling_orders` o JOIN `DB_PREFIXcatalog_order_price` p ON p.order_id=o.order_id SET o.offer_id=p.offer_id WHERE o.offer_id=0");
        }
        $db->query("UPDATE `DB_PREFIXbilling_invoices` SET offer_id = CAST(JSON_UNQUOTE(JSON_EXTRACT(catalog_snapshot, '$.offer_id')) AS UNSIGNED) WHERE offer_id=0 AND catalog_snapshot IS NOT NULL AND JSON_VALID(catalog_snapshot)");
        $c = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='DB_PREFIXcatalog_offer'");
        if ($c && (int)$c[0]['cnt'] > 0) {
            foreach (array('billing_orders', 'billing_invoices') as $table) {
                $db->query("UPDATE `DB_PREFIX{$table}` x JOIN `DB_PREFIXcatalog_offer` co ON co.offer_id=x.offer_id SET x.home_cfg_id=co.home_cfg_id WHERE x.home_cfg_id=0 AND x.offer_id>0");
            }
        }
        foreach (array('billing_orders', 'billing_invoices') as $table) {
            $db->query("UPDATE `DB_PREFIX{$table}` x JOIN `DB_PREFIXconfig_homes` ch ON ch.home_cfg_id=x.home_cfg_id SET x.service_name=ch.game_name WHERE x.service_name='' AND x.home_cfg_id>0");
        }
        return true;
    },
    function($db) {
        $s = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='DB_PREFIXbilling_services'");
        $r = $db->resultQuery("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='DB_PREFIXbilling_services_retired'");
        if ($s && (int)$s[0]['cnt'] > 0 && $r && (int)$r[0]['cnt'] === 0) {
            return (bool)$db->query("RENAME TABLE `DB_PREFIXbilling_services` TO `DB_PREFIXbilling_services_retired`");
        }
        return true;
    }
);

// db_version 30 — one bounded global record drives homepage featured-game recency.
$install_queries[30] = array(
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."billing_featured_recency` (
        `recency_id` TINYINT UNSIGNED NOT NULL,
        `game_key` VARCHAR(64) NOT NULL,
        `viewed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`recency_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

?>
