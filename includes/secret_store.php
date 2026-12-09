<?php
/*
 * Encrypts a secret before it goes into the settings table, so a copy of the database alone does not show it.
 *
 * AES-256-GCM. The key is derived from the database login in includes/config.inc.php (a secret file, mode 0660,
 * never in the database), so the encrypted value is only readable by code that can read that file.
 * Limits: someone who has both the database and config.inc.php can decrypt it, and changing the database password
 * or database name makes stored secrets unreadable (they read as "not set" and must be entered again).
 *
 * Stored form: "enc:v1:" . base64(iv[12] . tag[16] . ciphertext). A value without that prefix is an old plain
 * value: secret_store_decrypt() returns it unchanged, so nothing stops working before it is saved again.
 */

const SECRET_STORE_PREFIX = 'enc:v1:';

// $material overrides the config values (tests only).
function secret_store_key($material = null)
{
	if ($material === null) {
		global $db_user, $db_pass, $db_name;
		$material = (string)$db_user . "\n" . (string)$db_pass . "\n" . (string)$db_name;
		if (trim($material) === '') {
			return false;
		}
	}
	return hash('sha256', 'gse-panel-secret-store-v1|' . $material, true);
}

function secret_store_is_encrypted($stored)
{
	return is_string($stored) && strncmp($stored, SECRET_STORE_PREFIX, strlen(SECRET_STORE_PREFIX)) === 0;
}

// Returns the encrypted form, or the plain value unchanged when encryption is unavailable (no openssl or no key).
function secret_store_encrypt($plain, $material = null)
{
	$plain = (string)$plain;
	if ($plain === '' || secret_store_is_encrypted($plain)) {
		return $plain;
	}
	$key = secret_store_key($material);
	if ($key === false || !function_exists('openssl_encrypt') || !in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) {
		return $plain;
	}
	$iv = random_bytes(12);
	$tag = '';
	$cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
	if ($cipher === false || strlen($tag) !== 16) {
		return $plain;
	}
	return SECRET_STORE_PREFIX . base64_encode($iv . $tag . $cipher);
}

// Returns the plain secret. An old plain value is returned as is; an unreadable encrypted value gives ''.
function secret_store_decrypt($stored, $material = null)
{
	$stored = (string)$stored;
	if (!secret_store_is_encrypted($stored)) {
		return $stored;
	}
	$key = secret_store_key($material);
	$raw = base64_decode(substr($stored, strlen(SECRET_STORE_PREFIX)), true);
	if ($key === false || $raw === false || strlen($raw) < 29 || !function_exists('openssl_decrypt')) {
		return '';
	}
	$plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
	return $plain === false ? '' : $plain;
}
