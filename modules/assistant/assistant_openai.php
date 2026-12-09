<?php
/*
 * The OpenAI-compatible provider (ChatGPT or any server that speaks Chat Completions). The assistant's tool loop
 * works in the Anthropic message format, so this file translates: assistant_openai_request() turns one Anthropic-style
 * request body into a Chat Completions body, assistant_openai_response() turns the reply back. assistant_openai_post_for()
 * wraps both into the same (key, body) -> (http code, data) function assistant_api_post() is, so nothing else changes.
 * Subscription logins (Claude/Codex CLI) are NOT used for customer answers; see docs/plans/AI_LOCAL_FIRST.md.
 */

// Anthropic-style body (model, max_tokens, system, messages, tools, tool_choice, output_config) -> Chat Completions body.
function assistant_openai_request($body, $base_url = '')
{
	$messages = array();
	if (!empty($body['system'])) {
		$messages[] = array('role' => 'system', 'content' => (string)$body['system']);
	}
	foreach ($body['messages'] as $message) {
		$content = $message['content'];
		if (is_string($content)) {
			$messages[] = array('role' => $message['role'], 'content' => $content);
			continue;
		}
		$text = '';
		$calls = array();
		foreach ($content as $block) {
			if ($block['type'] === 'text') {
				$text .= $block['text'];
			} elseif ($block['type'] === 'tool_use') {
				$calls[] = array('id' => $block['id'], 'type' => 'function', 'function' => array('name' => $block['name'],
					'arguments' => json_encode(empty($block['input']) ? new stdClass() : $block['input'])));
			} elseif ($block['type'] === 'tool_result') {
				$messages[] = array('role' => 'tool', 'tool_call_id' => $block['tool_use_id'], 'content' => (string)$block['content']);
			}
		}
		if ($message['role'] === 'assistant') {
			$out = array('role' => 'assistant', 'content' => $text === '' && $calls ? null : $text);
			if ($calls) {
				$out['tool_calls'] = $calls;
			}
			$messages[] = $out;
		} elseif ($text !== '') {
			$messages[] = array('role' => 'user', 'content' => $text);
		}
	}
	$request = array('model' => $body['model'], 'messages' => $messages);
	// OpenAI's own models want max_completion_tokens; other compatible servers still take max_tokens.
	$request[strpos((string)$base_url, '://api.openai.com') !== false ? 'max_completion_tokens' : 'max_tokens'] = (int)$body['max_tokens'];
	if (!empty($body['tools'])) {
		$tools = array();
		foreach ($body['tools'] as $tool) {
			$tools[] = array('type' => 'function', 'function' => array('name' => $tool['name'], 'description' => isset($tool['description']) ? $tool['description'] : '', 'parameters' => $tool['input_schema']));
		}
		$request['tools'] = $tools;
		if (isset($body['tool_choice']['type']) && $body['tool_choice']['type'] === 'none') {
			$request['tool_choice'] = 'none';
		}
	}
	// Reasoning effort exists on the reasoning models only; others reject the field.
	if (!empty($body['output_config']['effort']) && preg_match('/^(o[0-9]|gpt-5)/i', (string)$body['model'])
		&& in_array($body['output_config']['effort'], array('low', 'medium', 'high'), true)) {
		$request['reasoning_effort'] = $body['output_config']['effort'];
	}
	return $request;
}

// Chat Completions reply -> array(code, Anthropic-style data: content blocks, stop_reason, usage). A failure gives data null.
function assistant_openai_response($code, $data)
{
	if ($code !== 200 || !is_array($data) || !isset($data['choices'][0]['message'])) {
		return array($code, null);
	}
	$choice = $data['choices'][0];
	$message = $choice['message'];
	$blocks = array();
	if (isset($message['content']) && is_string($message['content']) && $message['content'] !== '') {
		$blocks[] = array('type' => 'text', 'text' => $message['content']);
	}
	$has_calls = false;
	if (!empty($message['tool_calls']) && is_array($message['tool_calls'])) {
		foreach ($message['tool_calls'] as $call) {
			$input = json_decode(isset($call['function']['arguments']) ? (string)$call['function']['arguments'] : '', true);
			$blocks[] = array('type' => 'tool_use', 'id' => (string)$call['id'], 'name' => (string)$call['function']['name'], 'input' => is_array($input) ? $input : array());
			$has_calls = true;
		}
	}
	$finish = isset($choice['finish_reason']) ? $choice['finish_reason'] : '';
	return array(200, array('content' => $blocks, 'stop_reason' => $has_calls ? 'tool_use' : ($finish === 'length' ? 'max_tokens' : 'end_turn'),
		'usage' => array('input_tokens' => isset($data['usage']['prompt_tokens']) ? (int)$data['usage']['prompt_tokens'] : 0,
			'output_tokens' => isset($data['usage']['completion_tokens']) ? (int)$data['usage']['completion_tokens'] : 0)));
}

// One HTTP call. Returns array(code, decoded json or null). Only http(s) addresses are called.
function assistant_openai_http($url, $key, $body)
{
	if (!preg_match('#^https?://#', $url)) {
		return array(0, null);
	}
	$ch = curl_init($url);
	curl_setopt_array($ch, array(
		CURLOPT_POST => true,
		CURLOPT_POSTFIELDS => json_encode($body),
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
		CURLOPT_TIMEOUT => 120,
		CURLOPT_HTTPHEADER => array('Authorization: Bearer ' . $key, 'content-type: application/json'),
	));
	$raw = curl_exec($ch);
	$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);
	return array($code, is_string($raw) ? json_decode($raw, true) : null);
}

// The (key, anthropic-style body) -> (code, anthropic-style data) function for the configured endpoint.
// $http(url, key, body) -> array(code, data) is the transport (a fake one in tests).
function assistant_openai_post_for($cfg, $http = 'assistant_openai_http')
{
	$base = rtrim((string)$cfg['assistant_openai_base_url'], '/');
	return function ($key, $body) use ($base, $http) {
		list($code, $data) = call_user_func($http, $base . '/chat/completions', $key, assistant_openai_request($body, $base));
		return assistant_openai_response($code, $data);
	};
}
?>
