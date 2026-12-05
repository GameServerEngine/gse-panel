<?php
/*
 * The chat box used by every surface: a server's page, the dashboard card (administrators and customers),
 * the Admin page and the product questions page. They all call assistant_render_chat(), so one change here
 * changes all of them. The look is in assistant_chat.css and the behaviour in assistant_chat.js.
 * All text from the model is put on the page as plain text, never as HTML.
 * Buttons the model offers are a link to the panel's own server pages, a password reset or a
 * file change (both ask the person to confirm first), or a patch download for administrators.
 *
 * $options: 'ask' => a question to ask as soon as the page opens (from a link such as the Try AI page).
 * 'compact' => true when the box sits inside a card (the dashboard): no heading, no intro, full width.
 */

function assistant_render_chat($scope_token, $heading, $intro, $placeholder, $ai_name = 'AI', $options = array())
{
	$max_chars = defined('ASSISTANT_MAX_QUESTION_CHARS') ? ASSISTANT_MAX_QUESTION_CHARS : 2000;
	$ask_now = isset($options['ask']) ? mb_substr(trim((string)$options['ask']), 0, $max_chars) : '';
	if (empty($_SESSION['assistant_csrf'])) {
		$_SESSION['assistant_csrf'] = bin2hex(random_bytes(16));
	}
	$json_flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
	$config = array('aiName' => (string)$ai_name, 'csrf' => $_SESSION['assistant_csrf'], 'scope' => (string)$scope_token, 'askNow' => $ask_now);

	if (empty($options['compact'])) {
		echo '<h2>' . htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') . '</h2>';
	}
	echo '<style>' . file_get_contents(__DIR__ . '/assistant_chat.css') . '</style>';
	echo '<div class="assistant-chat' . (!empty($options['compact']) ? ' assistant-compact' : '') . '">';
	echo '<div id="assistant-log" class="assistant-log"></div>';
	echo '<form id="assistant-form" class="assistant-form">';
	echo '<textarea id="assistant-input" class="assistant-input" rows="2" maxlength="' . (int)$max_chars . '" autocomplete="off" placeholder="' . htmlspecialchars($placeholder, ENT_QUOTES, 'UTF-8') . '"></textarea>';
	if ($scope_token === 'admin') {
		echo '<label class="assistant-think" title="Run the next question on the stronger model with high thinking effort"><input type="checkbox" id="assistant-think"> Think harder</label>';
	}
	echo '<button type="submit" id="assistant-send" class="monitorbutton assistant-btn assistant-primary">Ask</button>';
	echo '</form>';
	echo '</div>';
	echo '<script>window.assistantChatConfig = ' . json_encode($config, $json_flags) . ';</script>';
	echo '<script>' . file_get_contents(__DIR__ . '/assistant_chat.js') . '</script>';
}
?>
