<?php
/*
 * What the update must never touch, and what it keeps once the owner has changed it.
 *
 * USER CONTENT is made by people while the panel runs: ticket attachments, news posts and their images, map pictures.
 * It is not in any release (the repository keeps these folders empty), and the update never writes it, deletes it,
 * backs it up or lists it as "edited". The guard files that make such a folder safe (.htaccess, index.php, index.html,
 * readme.txt) are code: they are still installed. So is a shipped default with the suffix .orig: the live file is made from it
 * the first time it is needed, and the live file is user content.
 *
 * CUSTOMISABLE FILES ship with the panel but are meant to be changed on a server (the game XML definitions). While a
 * file is the one the update installed, it is updated like any other. Once it has been changed on the server, the update
 * keeps that version and does not ask.
 *
 * Both lists are prefixes of release-relative paths. To protect another folder, add it here.
 */

function update_user_content_prefixes()
{
	return [
		'modules/news/data/',      // the news posts (made from the shipped listings.xml.orig)
		'modules/news/config.php', // the news settings (made from the shipped config.php.orig; its settings page rewrites it)
		'modules/news/uploads/',   // pictures added to news posts
		'modules/tickets/uploads/', // ticket attachments
		'uploads/',                // map pictures per server (also in update_protected_prefixes)
	];
}

function update_user_content_guard_files()
{
	return ['.htaccess', 'index.php', 'index.html', 'readme.txt'];
}

function update_customisable_prefixes()
{
	return [
		'modules/config_games/server_configs/', // game XML definitions
		'images/games/', // administrator-customized game artwork
		'modules/billing/images/games/', // preserve custom legacy artwork until reviewed
	];
}

function update_clean_rel($rel)
{
	$rel = str_replace('\\', '/', (string)$rel);
	while (strpos($rel, './') === 0) {
		$rel = substr($rel, 2);
	}
	return ltrim($rel, '/');
}

// True for a path that is user content (and not a guard file).
function update_is_user_content($rel)
{
	$rel = update_clean_rel($rel);
	if ($rel === '') {
		return false;
	}
	if (substr($rel, -5) === '.orig') {
		return false;
	}
	foreach (update_user_content_prefixes() as $prefix) {
		if ($rel === rtrim($prefix, '/')) {
			return true;
		}
		if (strpos($rel, $prefix) === 0) {
			return !in_array(basename($rel), update_user_content_guard_files(), true);
		}
	}
	return false;
}

// True for a path the owner may change on a server and the update must then keep.
function update_is_customisable($rel)
{
	$rel = update_clean_rel($rel);
	foreach (update_customisable_prefixes() as $prefix) {
		if (strpos($rel, $prefix) === 0) {
			return true;
		}
	}
	return false;
}
