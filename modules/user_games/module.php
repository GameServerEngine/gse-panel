<?php
/*
 *
 * GSP - GameServer Panel
 * Copyright (C) 2008 - 2018 The GSP Development Team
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
$module_title = "User games";
$module_version = "1.0";
$db_version = 4;
$module_required = TRUE;
$module_menus = array(
	array( 'subpage' => '', 'name'=>'Game Servers', 'group'=>'admin' )
);
$install_queries = array();
$install_queries[0] = array(
	"DROP TABLE IF EXISTS `".DB_PREFIX."user_homes`;",
	"CREATE TABLE IF NOT EXISTS ".DB_PREFIX."user_homes (
		`home_id` int(11) NOT NULL,
		`user_id` int(11) NOT NULL,
		`access_rights` varchar(63) default NULL,
		PRIMARY KEY (`user_id`,`home_id`)
	) ENGINE=MyISAM DEFAULT CHARSET=latin1;",
	"DROP TABLE IF EXISTS ".DB_PREFIX."user_group_remote_servers;",
	"CREATE TABLE ".DB_PREFIX."user_group_remote_servers (
		`remote_server_id` int(11) NOT NULL,
		`group_id` int(11) NOT NULL,
		`access_rights` varchar(63) default NULL,
		PRIMARY KEY (`remote_server_id`, `group_id`)
	)ENGINE=MyISAM DEFAULT CHARSET=latin1;",
	"DROP TABLE IF EXISTS ".DB_PREFIX."user_group_homes;",
	"CREATE TABLE ".DB_PREFIX."user_group_homes (
		`home_id` int(11) NOT NULL,
		`group_id` int(11) NOT NULL,
		`access_rights` varchar(63) default NULL,
		PRIMARY KEY (`home_id`, `group_id`)
	)ENGINE=MyISAM DEFAULT CHARSET=latin1;");

$install_queries[1] = array(
	"DROP TABLE IF EXISTS `".DB_PREFIX."master_server_homes`;",
	"CREATE TABLE IF NOT EXISTS ".DB_PREFIX."master_server_homes (
		`home_id` int(11) NOT NULL,
		`home_cfg_id` int(11) NOT NULL,
		`remote_server_id` int(11) NOT NULL,
		PRIMARY KEY (`remote_server_id`, `home_cfg_id`)
	)ENGINE=MyISAM DEFAULT CHARSET=latin1;");

$install_queries[2] = array(
	"ALTER TABLE `".DB_PREFIX."user_homes` ADD `user_expiration_date` VARCHAR(21) NOT NULL default 'X';",
	"ALTER TABLE `".DB_PREFIX."user_group_homes` ADD `user_group_expiration_date` VARCHAR(21) NOT NULL default 'X';");

$install_queries[3] = array(
	"ALTER TABLE `".DB_PREFIX."game_mods` modify column `cpu_affinity` varchar(64) null AFTER `extra_params`, comment = 'utf8mb4_general_ci';");

// db_version 4 - game switches (Change game on the Edit game server page). One row per switch;
// the backup worker (cron/cron-backups.php) and the switch page move each one forward.
$install_queries[4] = array(
	"CREATE TABLE IF NOT EXISTS `".DB_PREFIX."game_switches` (
		`switch_id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
		`home_id` INT UNSIGNED NOT NULL,
		`user_id` INT UNSIGNED NOT NULL DEFAULT 0,
		`by_admin` TINYINT(1) NOT NULL DEFAULT 0,
		`old_home_cfg_id` INT UNSIGNED NOT NULL,
		`new_home_cfg_id` INT UNSIGNED NOT NULL,
		`slots` INT UNSIGNED NOT NULL DEFAULT 0,
		`restore_snapshot_id` VARCHAR(64) NOT NULL DEFAULT '',
		`state` VARCHAR(16) NOT NULL DEFAULT 'queued',
		`job_row_id` INT UNSIGNED NOT NULL DEFAULT 0,
		`plan` TEXT,
		`old_setup` MEDIUMTEXT,
		`billing_result` TEXT,
		`message` VARCHAR(255) NOT NULL DEFAULT '',
		`created_at` INT UNSIGNED NOT NULL DEFAULT 0,
		`updated_at` INT UNSIGNED NOT NULL DEFAULT 0,
		`finished_at` INT UNSIGNED NOT NULL DEFAULT 0,
		KEY `idx_game_switch_home` (`home_id`, `created_at`),
		KEY `idx_game_switch_state` (`state`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
?>
