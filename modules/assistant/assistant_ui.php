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

// The two radio groups of the admin chat: Brain (Smart, Smarter, Smartest) and Effort (Medium, High).
// They apply to one request and the page resets them to Smart + Medium after sending. The server validates the values.
// Each group is a div with a title span, not a fieldset with a legend: panel themes restyle legend (Bootstrap makes it a
// large, full-width, underlined heading), which stacked the two groups and broke the layout. The look is in assistant_chat.css.
require_once(__DIR__ . '/assistant_settings.php');

function assistant_render_choice()
{
	$warn = '<span class="assistant-warn" title="Costs much more - use rarely" aria-label="Costs much more - use rarely" role="img"><svg viewBox="0 0 16 16" width="13" height="13" aria-hidden="true" focusable="false"><path fill="currentColor" d="M8 1.2 15.4 14H.6L8 1.2zm-.75 4.6v4.1h1.5V5.8h-1.5zm0 5.3v1.5h1.5v-1.5h-1.5z"/></svg></span>';
	$groups = array(
		array('brain', 'Brain', assistant_brains(), 'smart', array('smartest')),
		array('effort', 'Effort', assistant_effort_choices(), 'average', array('dietrying')),
	);
	$html = '<div class="assistant-choice">';
	foreach ($groups as $group) {
		list($name, $label, $options, $default, $costly) = $group;
		$title_id = 'assistant-choice-' . $name;
		$html .= '<div class="assistant-choice-group" role="radiogroup" aria-labelledby="' . $title_id . '">'
			. '<span class="assistant-choice-title" id="' . $title_id . '">' . $label . '</span>'
			. '<div class="assistant-choice-options">';
		foreach ($options as $value => $text) {
			$html .= '<label><input type="radio" name="assistant-' . $name . '" value="' . $value . '"' . ($value === $default ? ' checked' : '') . '> ' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</label>'
				. (in_array($value, $costly, true) ? $warn : '');
		}
		$html .= '</div></div>';
	}
	return $html . '</div>';
}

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
	echo '<button type="submit" id="assistant-send" class="monitorbutton assistant-btn assistant-primary">Ask</button>';
	if ($scope_token === 'admin') {
		echo assistant_render_choice();
	}
	echo '</form>';
	echo '</div>';
	echo '<script>window.assistantChatConfig = ' . json_encode($config, $json_flags) . ';</script>';
	echo '<script>' . file_get_contents(__DIR__ . '/assistant_chat.js') . '</script>';
}
?>
