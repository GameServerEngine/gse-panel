-- Automatic agent install over SSH/SFTP (Add Server > Automatic). One row per install job.
-- Passwords and private keys are NOT stored here: they live in a 0600 file that the worker deletes
-- when the job ends. The pinned SSH host key and every log line (redacted) are kept.
CREATE TABLE IF NOT EXISTS `DB_PREFIXagent_deploy_job` (
  `job_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `remote_server_id` INT NULL DEFAULT NULL,
  `name` VARCHAR(100) NOT NULL,
  `os` VARCHAR(10) NOT NULL DEFAULT 'linux',
  `ssh_host` VARCHAR(253) NOT NULL COMMENT 'private SSH endpoint',
  `ssh_port` INT UNSIGNED NOT NULL DEFAULT 22,
  `ssh_user` VARCHAR(32) NOT NULL,
  `auth_type` VARCHAR(8) NOT NULL COMMENT 'password or key',
  `host_key` VARCHAR(2048) NOT NULL COMMENT 'pinned keytype + base64',
  `host_key_fp` VARCHAR(100) NOT NULL,
  `mgmt_ip` VARCHAR(253) NOT NULL COMMENT 'address the panel uses for the agent (private)',
  `public_ip` VARCHAR(45) NOT NULL DEFAULT '' COMMENT 'game IP players use',
  `panel_url` VARCHAR(255) NOT NULL COMMENT 'https address the installer enrolls against',
  `enable_sales` TINYINT(1) NOT NULL DEFAULT 0,
  `state` VARCHAR(10) NOT NULL DEFAULT 'queued' COMMENT 'queued, running, succeeded, failed',
  `step` VARCHAR(32) NOT NULL DEFAULT '',
  `steps_done` VARCHAR(255) NOT NULL DEFAULT '',
  `attempts` INT UNSIGNED NOT NULL DEFAULT 0,
  `locked_until` INT UNSIGNED NOT NULL DEFAULT 0,
  `claim_token` VARCHAR(32) NOT NULL DEFAULT '',
  `deadline` INT UNSIGNED NOT NULL DEFAULT 0,
  `log` MEDIUMTEXT NULL,
  `created_by` INT NOT NULL,
  `created_at` INT UNSIGNED NOT NULL,
  `updated_at` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`job_id`),
  KEY `idx_agent_deploy_state` (`state`, `locked_until`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
