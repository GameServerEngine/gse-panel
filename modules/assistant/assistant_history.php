<?php
/*
 * Two different histories, kept apart on purpose.
 *  - The model's memory: the last few plain messages of each chat, in the PHP session. Sent to the model.
 *  - The person's own on-screen history: their rows in assistant_log. Shown on the page, NEVER sent to the model.
 */

require_once(__DIR__ . '/assistant_usage.php');

if (!defined('ASSISTANT_HISTORY_PAGE')) define('ASSISTANT_HISTORY_PAGE', 40); // exchanges shown at once

// ---- the model's memory (session) ----------------------------------------------------------------

function assistant_memory_get($scope_key)
{
	$all = isset($_SESSION['assistant_history']) && is_array($_SESSION['assistant_history']) ? $_SESSION['assistant_history'] : array();
	return isset($all[$scope_key]) ? $all[$scope_key] : array();
}

// Keeps only the plain words of each turn, not the tool blocks.
function assistant_memory_add($scope_key, $question, $answer)
{
	$all = isset($_SESSION['assistant_history']) && is_array($_SESSION['assistant_history']) ? $_SESSION['assistant_history'] : array();
	$history = isset($all[$scope_key]) ? $all[$scope_key] : array();
	$history[] = array('role' => 'user', 'content' => $question);
	$history[] = array('role' => 'assistant', 'content' => $answer);
	$all[$scope_key] = array_slice($history, -ASSISTANT_MAX_HISTORY);
	$_SESSION['assistant_history'] = $all;
}

// ---- the person's on-screen history (assistant_log) -----------------------------------------------

// "(deeper) [s52] why?" -> array(deeper, 'why?')
function assistant_history_split($stored)
{
	$deeper = strpos($stored, '(deeper) ') === 0;
	return array($deeper, preg_replace('/^(\(deeper\) )?\[[A-Za-z0-9]+\] /', '', $stored));
}

// Up to $limit exchanges of THIS user in the chat $scope_key, oldest first. $before (a log id) asks for the page before it.
// Returns array('items' => list of array(id, deeper, question, answer), 'more' => bool).
function assistant_history_fetch($db, $user_id, $scope_key, $before = 0, $limit = ASSISTANT_HISTORY_PAGE)
{
	if (!preg_match('/^[A-Za-z0-9]+$/', $scope_key)) {
		return array('items' => array(), 'more' => false);
	}
	$sql = 'SELECT id, question, answer FROM ' . assistant_table('log')
		. ' WHERE user_id = ' . (int)$user_id . " AND created > '2000-01-01 00:00:00'"
		. " AND (question LIKE '[" . $scope_key . "] %' OR question LIKE '(deeper) [" . $scope_key . "] %')"
		. " AND question NOT LIKE '%] [scheduled task %'"
		. ((int)$before > 0 ? ' AND id < ' . (int)$before : '')
		. ' ORDER BY id DESC LIMIT ' . ((int)$limit + 1);
	$rows = (array)$db->resultQuery($sql);
	$more = count($rows) > $limit;
	$items = array();
	foreach (array_reverse(array_slice($rows, 0, $limit)) as $row) {
		list($deeper, $question) = assistant_history_split((string)$row['question']);
		$items[] = array('id' => (int)$row['id'], 'deeper' => $deeper, 'question' => $question, 'answer' => (string)$row['answer']);
	}
	return array('items' => $items, 'more' => $more);
}
?>
