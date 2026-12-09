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
$db_version = 8;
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

// Adds the columns a table is missing. $columns is column name => definition. Returns false when an ALTER fails.
// Safe to run again: a column that exists is skipped.
if (!function_exists('assistant_add_missing_columns')) {
    function assistant_add_missing_columns($db, $table, $columns)
    {
        foreach ($columns as $col => $definition) {
            $have = $db->resultQuery("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $db->realEscapeSingle(DB_PREFIX . $table) . "' AND COLUMN_NAME = '" . $col . "'");
            if (empty($have) && !$db->query("ALTER TABLE `" . DB_PREFIX . $table . "` ADD COLUMN `" . $col . "` " . $definition)) {
                return false;
            }
        }
        return true;
    }
}

// Model tiers (2026-12): one default model, one upgrade model, a high effort for administrators.
// Adds model and effort to the log and the jobs, sets the new settings and removes the old admin and quick ones.
// Safe to run again: columns are added only when missing, the settings are upserted, the deletes match nothing the second time.
if (!function_exists('assistant_migrate_model_tiers')) {
    function assistant_migrate_model_tiers($db)
    {
        $prefix = DB_PREFIX;
        foreach (array('assistant_log', 'assistant_jobs') as $table) {
            if (!assistant_add_missing_columns($db, $table, array('model' => "VARCHAR(40) NOT NULL DEFAULT ''", 'effort' => "VARCHAR(10) NOT NULL DEFAULT ''"))) {
                return false;
            }
        }
        $values = array('assistant_model' => 'claude-haiku-5-5', 'assistant_effort' => 'medium', 'assistant_upgrade_model' => 'claude-sonnet-5-5',
            'assistant_upgrade_effort' => 'medium', 'assistant_high_effort' => 'high');
        foreach ($values as $setting => $value) {
            if (!$db->query("INSERT INTO `" . $prefix . "settings` (`setting`,`value`) VALUES ('" . $setting . "', '" . $value . "') ON DUPLICATE KEY UPDATE `value` = '" . $value . "'")) {
                return false;
            }
        }
        return (bool)$db->query("DELETE FROM `" . $prefix . "settings` WHERE `setting` IN ('assistant_admin_model','assistant_admin_effort','assistant_quick_model','assistant_quick_effort')");
    }
}
$install_queries[4] = array(
    function ($db) {
        return assistant_migrate_model_tiers($db);
    }
);

// Local triage (2026-12): the log says which route the local model chose and who answered (local_refusal,
// local_status or cloud; every row from before is cloud). The jobs keep the route and the server the triage
// resolved, so the deeper check starts with the same hint. Safe to run again.
if (!function_exists('assistant_migrate_local_triage')) {
    function assistant_migrate_local_triage($db)
    {
        return assistant_add_missing_columns($db, 'assistant_log', array('route' => "VARCHAR(12) NOT NULL DEFAULT ''", 'answered_by' => "VARCHAR(16) NOT NULL DEFAULT 'cloud'"))
            && assistant_add_missing_columns($db, 'assistant_jobs', array('route' => "VARCHAR(12) NOT NULL DEFAULT ''", 'route_home_id' => "INT NOT NULL DEFAULT 0"));
    }
}
$install_queries[5] = array(
    function ($db) {
        return assistant_migrate_local_triage($db);
    }
);

// Knowledge search (2026-12): chunks of our game facts, product facts and docs/kb pages with their embedding
// (float32, little-endian), and the two settings. Safe to run again: the table is IF NOT EXISTS and an
// existing setting keeps its value.
if (!function_exists('assistant_migrate_knowledge_search')) {
    function assistant_migrate_knowledge_search($db)
    {
        $prefix = DB_PREFIX;
        if (!$db->query("CREATE TABLE IF NOT EXISTS `" . $prefix . "assistant_kb_chunks` (  `id` int NOT NULL AUTO_INCREMENT,  `source` varchar(16) NOT NULL,  `ref` varchar(190) NOT NULL,  `title` varchar(255) NOT NULL,  `body` text NOT NULL,  `hash` char(40) NOT NULL,  `model` varchar(60) NOT NULL,  `dim` int NOT NULL DEFAULT 0,  `vec` mediumblob NOT NULL,  `updated_at` datetime NOT NULL,  PRIMARY KEY (`id`),  UNIQUE KEY `ref` (`ref`) ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4")) {
            return false;
        }
        foreach (array('assistant_embed_model' => 'nomic-embed-text', 'assistant_kb_min_score' => '0.55') as $setting => $value) {
            if (!$db->query("INSERT INTO `" . $prefix . "settings` (`setting`,`value`) VALUES ('" . $setting . "', '" . $value . "') ON DUPLICATE KEY UPDATE `value` = `value`")) {
                return false;
            }
        }
        return true;
    }
}
$install_queries[6] = array(
    function ($db) {
        return assistant_migrate_knowledge_search($db);
    }
);

// Local investigator (2026-12): the log keeps why a question was escalated, the jobs keep the evidence package the
// local investigator gathered, and the two new settings get their defaults (an existing value is kept). Safe to run again.
if (!function_exists('assistant_migrate_local_investigator')) {
    function assistant_migrate_local_investigator($db)
    {
        $prefix = DB_PREFIX;
        if (!assistant_add_missing_columns($db, 'assistant_log', array('escalation_reason' => "VARCHAR(80) NOT NULL DEFAULT ''"))
            || !assistant_add_missing_columns($db, 'assistant_jobs', array('package' => 'MEDIUMTEXT NULL'))) {
            return false;
        }
        foreach (array('assistant_local_mode' => 'on', 'assistant_kb_answer_score' => '0.70') as $setting => $value) {
            if (!$db->query("INSERT INTO `" . $prefix . "settings` (`setting`,`value`) VALUES ('" . $setting . "', '" . $value . "') ON DUPLICATE KEY UPDATE `value` = `value`")) {
                return false;
            }
        }
        return true;
    }
}
$install_queries[7] = array(
    function ($db) {
        return assistant_migrate_local_investigator($db);
    }
);

// Brain / Effort (2026-12): Smart / Smarter / Smartest each get a provider and a model, Minimal / Average / Die Trying an
// effort. They start from what the old settings said (Smart = assistant_model, Smarter = assistant_upgrade_model, Smartest =
// claude-opus-5-5, Average = assistant_effort, Die Trying = assistant_high_effort, Minimal = low), and a value already
// saved is kept. The log and the jobs get the tier, effort level and (log) provider and fallback note. The old keys stay
// in the settings table and are still read (assistant_config) until a later release removes them. Safe to run again.
if (!function_exists('assistant_migrate_brain_effort')) {
    function assistant_migrate_brain_effort($db)
    {
        $prefix = DB_PREFIX;
        if (!assistant_add_missing_columns($db, 'assistant_log', array('tier' => "VARCHAR(10) NOT NULL DEFAULT ''", 'effort_level' => "VARCHAR(10) NOT NULL DEFAULT ''", 'provider' => "VARCHAR(12) NOT NULL DEFAULT ''", 'provider_note' => "VARCHAR(160) NOT NULL DEFAULT ''"))
            || !assistant_add_missing_columns($db, 'assistant_jobs', array('tier' => "VARCHAR(10) NOT NULL DEFAULT ''", 'effort_level' => "VARCHAR(10) NOT NULL DEFAULT ''"))) {
            return false;
        }
        // The model setting allows 80 characters; the 40-character columns of migration 4 would cut or reject longer names.
        foreach (array('assistant_log', 'assistant_jobs') as $table) {
            if (!$db->query("ALTER TABLE `" . $prefix . $table . "` MODIFY COLUMN `model` VARCHAR(80) NOT NULL DEFAULT ''")) {
                return false;
            }
        }
        $old = array();
        $rows = $db->resultQuery("SELECT `setting`, `value` FROM `" . $prefix . "settings` WHERE `setting` IN ('assistant_model','assistant_effort','assistant_upgrade_model','assistant_high_effort')");
        foreach (is_array($rows) ? $rows : array() as $row) {
            $old[$row['setting']] = (string)$row['value'];
        }
        $model = function ($key, $default) use ($old) {
            return isset($old[$key]) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,79}$/', $old[$key]) ? $old[$key] : $default;
        };
        $effort = function ($key, $default) use ($old) {
            return isset($old[$key]) && in_array($old[$key], array('low', 'medium', 'high'), true) ? $old[$key] : $default;
        };
        $values = array(
            'assistant_tier_smart_provider' => 'anthropic', 'assistant_tier_smart_model' => $model('assistant_model', 'claude-haiku-5-5'),
            'assistant_tier_smarter_provider' => 'anthropic', 'assistant_tier_smarter_model' => $model('assistant_upgrade_model', 'claude-sonnet-5-5'),
            'assistant_tier_smartest_provider' => 'anthropic', 'assistant_tier_smartest_model' => 'claude-opus-5-5',
            'assistant_effort_minimal' => 'low', 'assistant_effort_average' => $effort('assistant_effort', 'medium'), 'assistant_effort_dietrying' => $effort('assistant_high_effort', 'high'),
            'assistant_openai_base_url' => 'https://api.openai.com/v1', 'assistant_openai_key_file' => '/etc/gse-panel/openai.env',
        );
        foreach ($values as $setting => $value) {
            if (!$db->query("INSERT INTO `" . $prefix . "settings` (`setting`,`value`) VALUES ('" . $setting . "', '" . $value . "') ON DUPLICATE KEY UPDATE `value` = `value`")) {
                return false;
            }
        }
        return true;
    }
}
$install_queries[8] = array(
    function ($db) {
        return assistant_migrate_brain_effort($db);
    }
);
?>
