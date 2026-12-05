<?php
/*
 * Retrieval over our own knowledge. Game facts, product facts and the pages in docs/kb/ are cut into short
 * chunks, each chunk gets an embedding from the local Ollama (nomic-embed-text), and a question is matched
 * to the closest chunks by cosine score. The hits go to the cloud model as "Reference notes".
 *
 * Down or off, every function here gives an empty result and nothing else changes.
 * Chunks from docs/kb/admin/ have source 'kb_admin': only the admin chat may see them.
 */

require_once(dirname(__DIR__, 2) . '/includes/game_knowledge.php');
require_once(__DIR__ . '/assistant_triage.php');
require_once(__DIR__ . '/assistant_usage.php'); // assistant_table()

if (!defined('ASSISTANT_KB_CHUNK_CHARS')) define('ASSISTANT_KB_CHUNK_CHARS', 1200);
if (!defined('ASSISTANT_KB_BATCH')) define('ASSISTANT_KB_BATCH', 32);
if (!defined('ASSISTANT_KB_CONNECT_SECONDS')) define('ASSISTANT_KB_CONNECT_SECONDS', 3); // the indexer
if (!defined('ASSISTANT_KB_CHAT_CONNECT_SECONDS')) define('ASSISTANT_KB_CHAT_CONNECT_SECONDS', 1); // while a customer waits
if (!defined('ASSISTANT_KB_CHAT_SECONDS')) define('ASSISTANT_KB_CHAT_SECONDS', 2);
if (!defined('ASSISTANT_KB_DOWN_SECONDS')) define('ASSISTANT_KB_DOWN_SECONDS', 60);

// The database for these functions: the one given to assistant_kb_db($db) first, else the panel's global $db.
function assistant_kb_db($use = null)
{
	static $held = null;
	if ($use !== null) {
		$held = $use;
	}
	if ($held === null && isset($GLOBALS['db'])) {
		return $GLOBALS['db'];
	}
	return $held;
}

function assistant_kb_table($db)
{
	return assistant_table('kb_chunks');
}

// ---- chunking --------------------------------------------------------------------------------------

// Packs lines into blocks of at most $max characters. A single longer line is cut.
function assistant_kb_pack_lines($lines, $max)
{
	$blocks = array();
	$current = '';
	foreach ($lines as $line) {
		foreach (mb_str_split($line, $max) as $piece) {
			if ($current !== '' && mb_strlen($current) + 1 + mb_strlen($piece) > $max) {
				$blocks[] = $current;
				$current = '';
			}
			$current .= ($current === '' ? '' : "\n") . $piece;
		}
	}
	if ($current !== '') {
		$blocks[] = $current;
	}
	return $blocks;
}

function assistant_kb_chunk($source, $ref, $title, $body)
{
	return array('source' => $source, 'ref' => $ref, 'title' => $title, 'body' => $body);
}

// Several chunks from one titled list of lines. Refs get a number when there is more than one.
function assistant_kb_chunks_from_lines($source, $ref, $title, $lines)
{
	$blocks = assistant_kb_pack_lines($lines, ASSISTANT_KB_CHUNK_CHARS);
	$chunks = array();
	foreach ($blocks as $i => $block) {
		$chunks[] = assistant_kb_chunk($source, count($blocks) > 1 ? $ref . '#' . ($i + 1) : $ref, $title, $block);
	}
	return $chunks;
}

// A fact value as plain text: lists are joined, empty values give ''.
function assistant_kb_value_text($value)
{
	if (is_array($value)) {
		$parts = array();
		foreach ($value as $inner) {
			$text = assistant_kb_value_text($inner);
			if ($text !== '') {
				$parts[] = $text;
			}
		}
		return implode('; ', $parts);
	}
	return $value === null || $value === false ? '' : trim((string)$value);
}

// One fact item (an array of fields, or a plain text) as one line: "- field: value; field: value".
function assistant_kb_item_line($item)
{
	if (!is_array($item)) {
		return '- ' . assistant_kb_value_text($item);
	}
	$parts = array();
	foreach ($item as $field => $value) {
		$text = assistant_kb_value_text($value);
		if ($text !== '' && !in_array($field, array('sources', 'verified'), true)) {
			$parts[] = (is_int($field) ? '' : $field . ': ') . $text;
		}
	}
	// A weakly verified fact keeps a visible tag, so an answer built from it can say so.
	$verified = isset($item['verified']) ? assistant_kb_value_text($item['verified']) : '';
	if ($verified === 'one_source' || $verified === 'unverified') {
		$parts[] = '[' . $verified . ']';
	}
	return '- ' . implode('; ', $parts);
}

// The chunks of one game's facts: an overview, then one or more chunks for each section that has content.
function assistant_kb_game_chunks($facts)
{
	$key = (string)$facts['game_key'];
	$name = isset($facts['name']) ? (string)$facts['name'] : $key;
	$overview = array();
	foreach (array('engine', 'platforms', 'aliases') as $field) {
		$text = isset($facts[$field]) ? assistant_kb_value_text($facts[$field]) : '';
		if ($text !== '') {
			$overview[] = $field . ': ' . $text;
		}
	}
	if (!empty($facts['steam']['server_app_id'])) {
		$overview[] = 'steam server app id: ' . (int)$facts['steam']['server_app_id'];
	}
	$chunks = assistant_kb_chunks_from_lines('game', 'game/' . $key . '/overview', $name . ' (' . $key . ') overview', array_merge(array($name . ' game key: ' . $key), $overview));
	$sections = array('ports' => 'ports', 'parameters' => 'start parameters', 'config_files' => 'config files', 'query' => 'query info',
		'known_problems' => 'known issues', 'players' => 'player problems', 'logs' => 'logs', 'admin' => 'admin');
	foreach ($sections as $section => $label) {
		$data = isset($facts[$section]) ? $facts[$section] : null;
		if (!is_array($data) || $data === array()) {
			continue;
		}
		$items = $data === array_values($data) ? $data : array($data);
		$lines = array();
		foreach ($items as $item) {
			$line = assistant_kb_item_line($item);
			if ($line !== '- ') {
				$lines[] = $line;
			}
		}
		$source = $section === 'admin' ? 'kb_admin' : 'game'; // admin facts are for admins only, like docs/kb/admin/
		$chunks = array_merge($chunks, assistant_kb_chunks_from_lines($source, 'game/' . $key . '/' . $section, $name . ' (' . $key . ') ' . $label, $lines));
	}
	return $chunks;
}

// product_facts.txt: blocks separated by a blank line; a first line that is not a "- " item is the heading.
function assistant_kb_text_chunks($source, $ref_prefix, $text, $default_title)
{
	$chunks = array();
	foreach (preg_split('/\R\s*\R/', trim($text)) as $n => $block) {
		$lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $block)), 'strlen'));
		if (!$lines) {
			continue;
		}
		$title = $default_title;
		if (strncmp($lines[0], '- ', 2) !== 0 && count($lines) > 1) {
			$title = $default_title . ': ' . array_shift($lines);
		}
		$chunks = array_merge($chunks, assistant_kb_chunks_from_lines($source, $ref_prefix . '/' . ($n + 1), $title, $lines));
	}
	return $chunks;
}

// A markdown page: one chunk (or more when long) for each "## " section. The "# " line is the page title.
function assistant_kb_markdown_chunks($source, $ref_prefix, $markdown)
{
	$page = $ref_prefix;
	$heading = '';
	$sections = array('' => array());
	foreach (preg_split('/\R/', $markdown) as $line) {
		if (preg_match('/^# (.+)$/', $line, $m)) {
			$page = trim($m[1]);
		} elseif (preg_match('/^## (.+)$/', $line, $m)) {
			$heading = trim($m[1]);
			if (!isset($sections[$heading])) {
				$sections[$heading] = array();
			}
		} elseif (trim($line) !== '') {
			$sections[$heading][] = rtrim($line);
		}
	}
	$chunks = array();
	$n = 0;
	foreach ($sections as $name => $lines) {
		if ($lines) {
			$n++;
			$chunks = array_merge($chunks, assistant_kb_chunks_from_lines($source, $ref_prefix . '/' . $n, $name === '' ? $page : $page . ': ' . $name, $lines));
		}
	}
	return $chunks;
}

// Every markdown file under docs/kb/ (the README excluded). Files under docs/kb/admin/ are admin only.
function assistant_kb_page_chunks($root)
{
	$chunks = array();
	$base = $root . '/docs/kb';
	if (!is_dir($base)) {
		return $chunks;
	}
	$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
	$paths = array();
	foreach ($files as $file) {
		if (strtolower($file->getExtension()) === 'md' && $file->getFilename() !== 'README.md') {
			$paths[] = $file->getPathname();
		}
	}
	sort($paths);
	foreach ($paths as $path) {
		$relative = substr($path, strlen($base) + 1);
		$source = strncmp(strtolower($relative), 'admin/', 6) === 0 ? 'kb_admin' : 'kb';
		$chunks = array_merge($chunks, assistant_kb_markdown_chunks($source, 'kb/' . $relative, (string)file_get_contents($path)));
	}
	return $chunks;
}

// All chunks we know about, in a stable order. $root is the panel folder.
function assistant_kb_collect($root = null)
{
	$root = $root !== null ? $root : (defined('ASSISTANT_KB_ROOT') ? ASSISTANT_KB_ROOT : dirname(__DIR__, 2)); // the constant is for tests
	$chunks = array();
	foreach (gk_index() as $entry) {
		$facts = isset($entry['game_key']) ? gk_get($entry['game_key']) : null;
		if ($facts !== null) {
			$chunks = array_merge($chunks, assistant_kb_game_chunks($facts));
		}
	}
	$product = @file_get_contents(__DIR__ . '/product_facts.txt');
	if (is_string($product)) {
		$chunks = array_merge($chunks, assistant_kb_text_chunks('product', 'product', $product, 'GSE product facts'));
	}
	return array_merge($chunks, assistant_kb_page_chunks($root));
}

// ---- Ollama ----------------------------------------------------------------------------------------

// The default HTTP function: same as the triage call, with a 3 second connect timeout.
function assistant_kb_http($url, $body, $seconds)
{
	return assistant_triage_http($url, $body, $seconds, ASSISTANT_KB_CONNECT_SECONDS);
}

// The chat-time HTTP function: 1 second to connect, so a dead server costs a question very little.
function assistant_kb_chat_http($url, $body, $seconds)
{
	return assistant_triage_http($url, $body, $seconds, ASSISTANT_KB_CHAT_CONNECT_SECONDS);
}

// A failed chat-time embed is remembered for ASSISTANT_KB_DOWN_SECONDS so later questions skip retrieval.
// APCu when it is there, else a small file under uploads/tmp (or the system temp folder).
function assistant_kb_down_file()
{
	$dir = dirname(__DIR__, 2) . '/uploads/tmp';
	if (!is_dir($dir) || !is_writable($dir)) {
		$dir = sys_get_temp_dir();
	}
	return $dir . '/gse_assistant_kb_down_' . md5(dirname(__DIR__, 2));
}

function assistant_kb_apcu()
{
	return function_exists('apcu_store') && filter_var(ini_get('apc.enabled'), FILTER_VALIDATE_BOOLEAN)
		&& (PHP_SAPI !== 'cli' || filter_var(ini_get('apc.enable_cli'), FILTER_VALIDATE_BOOLEAN));
}

function assistant_kb_mark_down()
{
	if (assistant_kb_apcu()) {
		apcu_store('gse_assistant_kb_down', 1, ASSISTANT_KB_DOWN_SECONDS);
		return;
	}
	@file_put_contents(assistant_kb_down_file(), (string)(time() + ASSISTANT_KB_DOWN_SECONDS));
}

function assistant_kb_is_down()
{
	if (assistant_kb_apcu()) {
		return apcu_exists('gse_assistant_kb_down');
	}
	$until = @file_get_contents(assistant_kb_down_file());
	return $until !== false && (int)$until > time();
}

function assistant_kb_clear_down()
{
	if (assistant_kb_apcu()) {
		apcu_delete('gse_assistant_kb_down');
	}
	@unlink(assistant_kb_down_file());
}

// Embeds a list of texts. Returns a list of float lists in the same order, or null on any failure.
function assistant_kb_embed($cfg, $texts, $http, $seconds)
{
	$base = assistant_triage_base_url($cfg);
	if ($base === '' || $cfg['assistant_embed_model'] === '') {
		return null;
	}
	list($code, $data) = $http($base . '/api/embed', array('model' => $cfg['assistant_embed_model'], 'input' => array_values($texts), 'keep_alive' => -1), $seconds);
	if ($code !== 200 || !is_array($data) || !isset($data['embeddings']) || count($data['embeddings']) !== count($texts)) {
		return null;
	}
	return $data['embeddings'];
}

// The local AI is used for retrieval only when the local switch is on.
function assistant_kb_enabled($cfg)
{
	return $cfg['assistant_local_enabled'] === '1' && assistant_triage_base_url($cfg) !== '' && $cfg['assistant_embed_model'] !== '';
}

// A vector as packed little-endian float32, scaled to length 1 so the score is a plain dot product.
function assistant_kb_pack($vector)
{
	$length = sqrt(array_sum(array_map(function ($x) { return $x * $x; }, $vector)));
	$scale = $length > 0 ? 1 / $length : 1;
	return pack('g*', ...array_map(function ($x) use ($scale) { return $x * $scale; }, $vector));
}

function assistant_kb_unpack($blob)
{
	return array_values(unpack('g*', $blob));
}

// ---- the index -------------------------------------------------------------------------------------

function assistant_kb_hash($chunk)
{
	return sha1($chunk['title'] . "\n" . $chunk['body']);
}

// The stored rows without their vectors, by ref.
function assistant_kb_stored($db)
{
	$rows = $db->resultQuery('SELECT id, ref, hash, model FROM ' . assistant_kb_table($db));
	$by_ref = array();
	foreach (is_array($rows) ? $rows : array() as $row) {
		$by_ref[$row['ref']] = $row;
	}
	return $by_ref;
}

function assistant_kb_delete($db, $ids)
{
	if ($ids) {
		$db->query('DELETE FROM ' . assistant_kb_table($db) . ' WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')');
	}
}

function assistant_kb_insert($db, $chunk, $model, $vector)
{
	$q = function ($text) use ($db) { return "'" . $db->real_escape_string((string)$text) . "'"; };
	$db->query('INSERT INTO ' . assistant_kb_table($db) . ' (source, ref, title, body, hash, model, dim, vec, updated_at) VALUES ('
		. $q($chunk['source']) . ', ' . $q($chunk['ref']) . ', ' . $q($chunk['title']) . ', ' . $q($chunk['body']) . ', ' . $q(assistant_kb_hash($chunk)) . ', '
		. $q($model) . ', ' . count($vector) . ', 0x' . bin2hex(assistant_kb_pack($vector)) . ', NOW())');
}

// Embeds the chunks whose text (or embedding model) changed, and removes chunks whose source is gone.
// $force embeds everything again. Returns array(ok, added, kept, removed, error).
function assistant_kb_index($cfg, $http = null, $force = false)
{
	$result = array('ok' => false, 'added' => 0, 'kept' => 0, 'removed' => 0, 'error' => '');
	$db = assistant_kb_db();
	if (!assistant_kb_enabled($cfg) || $db === null) {
		$result['error'] = 'Local AI is switched off or has no address.';
		return $result;
	}
	$http = $http === null ? 'assistant_kb_http' : $http;
	$model = $cfg['assistant_embed_model'];
	$chunks = assistant_kb_collect();
	$stored = assistant_kb_stored($db);
	$todo = array();
	foreach ($chunks as $chunk) {
		$old = isset($stored[$chunk['ref']]) ? $stored[$chunk['ref']] : null;
		if ($force || $old === null || $old['hash'] !== assistant_kb_hash($chunk) || $old['model'] !== $model) {
			$todo[] = $chunk;
		} else {
			$result['kept']++;
		}
	}
	foreach (array_chunk($todo, ASSISTANT_KB_BATCH) as $batch) {
		$vectors = assistant_kb_embed($cfg, array_map(function ($c) { return $c['title'] . "\n" . $c['body']; }, $batch), $http, 60);
		if ($vectors === null) {
			$result['error'] = 'The embedding model did not answer. Is ' . $model . ' installed on the local AI server?';
			return $result;
		}
		foreach ($batch as $i => $chunk) {
			if (isset($stored[$chunk['ref']])) {
				assistant_kb_delete($db, array($stored[$chunk['ref']]['id']));
			}
			assistant_kb_insert($db, $chunk, $model, $vectors[$i]);
			$result['added']++;
		}
	}
	$live = array();
	foreach ($chunks as $chunk) {
		$live[$chunk['ref']] = true;
	}
	$gone = array();
	foreach ($stored as $ref => $row) {
		if (!isset($live[$ref])) {
			$gone[] = $row['id'];
		}
	}
	assistant_kb_delete($db, $gone);
	$result['removed'] = count($gone);
	$result['ok'] = true;
	return $result;
}

// Chunk count and the time of the last index run (for the admin page). Zero when the table is not there yet.
function assistant_kb_counts($db)
{
	$rows = $db->resultQuery('SELECT COUNT(*) AS n, MAX(updated_at) AS last FROM ' . assistant_kb_table($db));
	return is_array($rows) && isset($rows[0]['n']) ? array((int)$rows[0]['n'], isset($rows[0]['last']) ? (string)$rows[0]['last'] : '') : array(0, '');
}

// ---- search ----------------------------------------------------------------------------------------

// The best $k chunks for a question with a score of at least assistant_kb_min_score, best first.
// Each hit: source, ref, title, body, score. $admin lets admin-only pages in. $ready is set to true when
// the search could run (index not empty, embedding answered), so a caller can tell "nothing found" from "no AI".
function assistant_kb_search($query, $cfg, $k = 5, $http = null, $admin = false, &$ready = null)
{
	$ready = false;
	$db = assistant_kb_db();
	if (!assistant_kb_enabled($cfg) || $db === null || trim($query) === '' || assistant_kb_is_down() || assistant_kb_counts($db)[0] === 0) {
		return array();
	}
	$vectors = assistant_kb_embed($cfg, array(mb_substr($query, 0, 500)), $http === null ? 'assistant_kb_chat_http' : $http, ASSISTANT_KB_CHAT_SECONDS);
	if ($vectors === null) {
		assistant_kb_mark_down();
		return array();
	}
	$ready = true;
	$asked = assistant_kb_unpack(assistant_kb_pack($vectors[0]));
	$rows = $db->resultQuery('SELECT id, source, vec FROM ' . assistant_kb_table($db) . " WHERE model = '" . $db->real_escape_string($cfg['assistant_embed_model']) . "'" . ($admin ? '' : " AND source <> 'kb_admin'"));
	$hits = array();
	foreach (is_array($rows) ? $rows : array() as $row) {
		if ($row['source'] === 'kb_admin' && !$admin) {
			continue;
		}
		$vec = assistant_kb_unpack($row['vec']);
		if (count($vec) !== count($asked)) {
			continue; // made with another model size
		}
		$score = 0.0;
		foreach ($vec as $i => $x) {
			$score += $x * $asked[$i];
		}
		if ($score >= (float)$cfg['assistant_kb_min_score']) {
			$hits[(int)$row['id']] = round($score, 4);
		}
	}
	arsort($hits);
	$hits = array_slice($hits, 0, $k, true);
	if (!$hits) {
		return array();
	}
	$full = $db->resultQuery('SELECT id, source, ref, title, body FROM ' . assistant_kb_table($db) . ' WHERE id IN (' . implode(',', array_keys($hits)) . ')');
	$by_id = array();
	foreach (is_array($full) ? $full : array() as $row) {
		$by_id[(int)$row['id']] = $row;
	}
	$out = array();
	foreach ($hits as $id => $score) {
		if (isset($by_id[$id])) {
			$row = $by_id[$id];
			$out[] = array('source' => $row['source'], 'ref' => $row['ref'], 'title' => $row['title'], 'body' => $row['body'], 'score' => $score);
		}
	}
	return $out;
}

// ---- use in a request ------------------------------------------------------------------------------

// The "Reference notes" text for the cloud model's instructions. '' when there are no hits.
function assistant_kb_notes_block($hits)
{
	if (!$hits) {
		return '';
	}
	$text = "Reference notes from our own documentation. Use them when they answer the question; they can be incomplete, so do not stretch them.\n";
	foreach ($hits as $i => $hit) {
		$text .= '[' . ($i + 1) . '] ' . $hit['title'] . ' (' . $hit['ref'] . ")\n" . $hit['body'] . "\n";
	}
	return $text;
}

// Searches for one question and words the notes. Returns array(notes_text, ready, hits).
function assistant_kb_notes($question, $cfg, $is_admin_chat, $http = null)
{
	$hits = assistant_kb_search($question, $cfg, 5, $http, $is_admin_chat, $ready);
	return array(assistant_kb_notes_block($hits), $ready, $hits);
}

// A how-to question the documentation has nothing for is not answered from the how-to hint (which tells the
// cloud model to answer from what it knows): the hint is dropped so the cloud model starts clean.
// Only when the search really ran; with no local AI the hint stays as it was.
function assistant_kb_check_hint($hint, $hits, $ready)
{
	if ($ready && !$hits && $hint !== null && $hint['route'] === 'howto') {
		return array('route' => 'escalate', 'home_id' => $hint['home_id'], 'text' => '');
	}
	return $hint;
}

// Status for the admin page: array(reachable, models, chunks, last_index).
function assistant_kb_status($cfg, $db, $http = null)
{
	$http = $http === null ? 'assistant_kb_http' : $http;
	$reachable = assistant_triage_reachable($cfg, $http);
	$models = array();
	if ($reachable) {
		list($code, $data) = $http(assistant_triage_base_url($cfg) . '/api/tags', null, 3);
		foreach ($code === 200 && isset($data['models']) ? $data['models'] : array() as $model) {
			$models[] = (string)$model['name'];
		}
	}
	list($chunks, $last) = assistant_kb_counts($db);
	return array('reachable' => $reachable, 'models' => $models, 'chunks' => $chunks, 'last_index' => $last);
}
?>
