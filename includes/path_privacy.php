<?php
// Helpers that keep a server's real filesystem path away from non-admin users.
// Used for read-only output (logs, console text) and for the "other game server path" start option.
// Never use these on text the user edits (file editor): that would change the file.

// Regex that matches one home_path in any style: /home/x/1, \home\x\1, C:\GSE\x\1, /cygdrive/c/GSE/x/1.
// An optional /gamefiles folder after it is matched too.
function path_privacy_pattern($home_path)
{
	$home_path = trim((string)$home_path);
	$prefix = '';
	if (preg_match('#^([A-Za-z]):[\\\\/]*(.*)$#', $home_path, $match))
	{
		$prefix = '(?:/cygdrive/' . $match[1] . '|' . $match[1] . ':)';
		$home_path = $match[2];
	}
	elseif (preg_match('#^/cygdrive/([A-Za-z])(?:/(.*))?$#i', $home_path, $match))
	{
		$prefix = '(?:/cygdrive/' . $match[1] . '|' . $match[1] . ':)';
		$home_path = isset($match[2]) ? $match[2] : '';
	}

	$pattern = $prefix;
	foreach (preg_split('#[\\\\/]+#', $home_path, -1, PREG_SPLIT_NO_EMPTY) as $part)
		$pattern .= '[\\\\/]+' . preg_quote($part, '#');
	if ($pattern === '' or $pattern === $prefix)
		return '';

	// Do not stop in the middle of a longer name (/home/gs/12 inside /home/gs/123).
	return '#' . $pattern . '(?:[\\\\/]+gamefiles)?(?![A-Za-z0-9_.\-])#i';
}

// Removes the server path (and /gamefiles under it) from text shown to a non-admin.
function path_privacy_strip($text, $home_path)
{
	$pattern = path_privacy_pattern($home_path);
	if ($pattern === '')
		return $text;
	return preg_replace($pattern, '', (string)$text);
}

// Same, but admins always get the text unchanged.
function path_privacy_for_user($text, $home_path, $is_admin)
{
	if ($is_admin)
		return $text;
	return path_privacy_strip($text, $home_path);
}

// The value a non-admin sees in the "other game server path" list: the home id, not the path.
function path_privacy_token($home_id)
{
	return 'home:' . (int)$home_id;
}

// What a non-admin may post for "other game server path": a token, or a path saved before tokens
// existed. A saved path is only kept when it is inside one of $homes. Returns '' when not allowed.
function path_privacy_allowed_path($value, $homes)
{
	$value = (string)$value;
	if (strncmp($value, 'home:', 5) === 0)
		return path_privacy_resolve_token($value, $homes);
	foreach ((array)$homes as $home)
	{
		$home_path = rtrim($home['home_path'], '/') . '/';
		if (strncasecmp($value, $home_path, strlen($home_path)) === 0 and strpos($value, '..') === false)
			return $value;
	}
	return '';
}

// Turns a posted token back into the real path (ending with /). Only homes in $homes are allowed,
// so a user can only pick a server they can access. Returns '' when the token is not usable.
function path_privacy_resolve_token($value, $homes)
{
	if (!preg_match('/^home:(\d+)$/', (string)$value, $match))
		return '';
	foreach ((array)$homes as $home)
	{
		if ((int)$home['home_id'] === (int)$match[1])
			return rtrim($home['home_path'], '/') . '/';
	}
	return '';
}
