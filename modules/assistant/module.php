<?php
/*
 * GSE - GameServer Engine
 *
 * Assistant: help from the Claude API inside the panel, for one server at a time.
 *  - Customers open it from a server in Game Monitor (the "AI Assist" button). It answers about that
 *    server (status, errors in the log, who joined, its MySQL database and FTP login) and offers buttons:
 *    Start / Stop / Restart or a new database / FTP password. The customer presses the button.
 *  - Administrators have an "AI Assist" page in the Admin menu with read-only diagnostics for the panel,
 *    MySQL, the game databases, the agents and every server.
 * The API key lives only on the panel server. Agents never see it.
 */

// Module general information
$module_title = "AI Assist";
$module_version = "1.1";
$db_version = 3;
$module_required = FALSE;
// Customers do not get a menu entry: the chat is opened from a server in Game Monitor.
$module_menus = array( array( 'subpage' => 'assistant_admin', 'name'=>'AI Assist', 'group'=>'admin' ) );

// Existing installs get these when the module upgrades from db_version 0.
// Fresh installs also get them from install/gse_panel.sql. Both use IF NOT EXISTS, so running them again is safe.
$install_queries[1] = array(
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."assistant_usage` (  `user_id` int NOT NULL,  `month` char(7) NOT NULL,  `input_tokens` bigint NOT NULL DEFAULT 0,  `output_tokens` bigint NOT NULL DEFAULT 0,  `requests` int NOT NULL DEFAULT 0,  PRIMARY KEY (`user_id`,`month`) ) ENGINE=InnoDB DEFAULT CHARSET=latin1",
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."assistant_log` (  `id` bigint NOT NULL AUTO_INCREMENT,  `user_id` int NOT NULL,  `created` datetime NOT NULL,  `question` text,  `tools` varchar(255) DEFAULT NULL,  `answer` text,  `input_tokens` int NOT NULL DEFAULT 0,  `output_tokens` int NOT NULL DEFAULT 0,  PRIMARY KEY (`id`),  KEY `user_time` (`user_id`,`created`) ) ENGINE=InnoDB DEFAULT CHARSET=latin1"
);

// 2.16.0: per-server usage (for the per-server cap) and the edits the assistant proposes.
// Contents are stored as blobs so files keep their exact bytes.
$install_queries[2] = array(
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."assistant_server_usage` (  `home_id` int NOT NULL,  `month` char(7) NOT NULL,  `input_tokens` bigint NOT NULL DEFAULT 0,  `output_tokens` bigint NOT NULL DEFAULT 0,  `requests` int NOT NULL DEFAULT 0,  PRIMARY KEY (`home_id`,`month`) ) ENGINE=InnoDB DEFAULT CHARSET=latin1",
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."assistant_proposals` (  `id` bigint NOT NULL AUTO_INCREMENT,  `user_id` int NOT NULL,  `home_id` int NOT NULL DEFAULT 0,  `kind` varchar(12) NOT NULL,  `target` varchar(300) NOT NULL,  `old_content` mediumblob,  `new_content` mediumblob,  `note` varchar(300) DEFAULT NULL,  `status` varchar(10) NOT NULL DEFAULT 'pending',  `created` datetime NOT NULL,  `decided` datetime DEFAULT NULL,  PRIMARY KEY (`id`),  KEY `home_status` (`home_id`,`status`),  KEY `kind_status` (`kind`,`status`) ) ENGINE=InnoDB DEFAULT CHARSET=latin1"
);

// Deeper checks of the assistant run as background jobs (assistant_jobs.php); the chat page polls their progress.
$install_queries[3] = array(
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."assistant_jobs` (  `id` bigint NOT NULL AUTO_INCREMENT,  `user_id` int NOT NULL,  `scope_key` varchar(40) NOT NULL,  `home_id` int NOT NULL DEFAULT 0,  `status` varchar(10) NOT NULL DEFAULT 'queued',  `question` text,  `history` mediumtext,  `progress` varchar(300) NOT NULL DEFAULT '',  `result` mediumtext,  `buttons` mediumtext,  `tools` varchar(255) NOT NULL DEFAULT '',  `tokens` int NOT NULL DEFAULT 0,  `created` datetime NOT NULL,  `finished` datetime DEFAULT NULL,  PRIMARY KEY (`id`),  KEY `user_status` (`user_id`,`status`),  KEY `user_created` (`user_id`,`created`) ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);
?>
