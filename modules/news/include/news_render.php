<?php
// Shared display code for news articles: Markdown, titles and the text box colors.
// Used by the news pages and by the dashboard Latest News card.

// Returns the color if it looks like #rrggbb, otherwise the fallback.
function news_color($value, $fallback)
{
	if (preg_match('/^#[0-9a-fA-F]{6}$/', (string)$value))
		return strtolower($value);
	return $fallback;
}

// The text box colors from modules/news/config.php. Dark is the default.
function news_colors()
{
	$file = __DIR__ . '/../config.php';
	$settings = file_exists($file) ? parse_ini_file($file, true) : array();
	$website = isset($settings['website']) ? $settings['website'] : array();

	return array(
		'background' => news_color(isset($website['body_background']) ? $website['body_background'] : '', '#1b2028'),
		'text' => news_color(isset($website['body_text']) ? $website['body_text'] : '', '#e6e9ee'),
	);
}

// Removes Markdown markers from a single line of plain text.
function news_strip_markers($text)
{
	$text = preg_replace('/^\s*#{1,6}\s+/', '', $text);
	return str_replace('**', '', $text);
}

// A title that is safe to print.
function news_title($raw)
{
	$title = strip_tags(html_entity_decode((string)$raw));
	return htmlspecialchars(trim(news_strip_markers($title)));
}

// True when the editor only wrapped pasted Markdown in plain blocks.
// Articles formatted with the editor's own buttons are left alone.
function news_is_markdown($html)
{
	if (strip_tags($html, '<pre><code><p><br><div><span>') !== $html)
		return false;

	$text = news_editor_text($html);
	return preg_match('/\*\*[^*\n]+\*\*/', $text) === 1 || preg_match('/^#{2,3} \S/m', $text) === 1;
}

// Turns the editor's HTML back into the plain text that was pasted.
function news_editor_text($html)
{
	$text = str_replace("\r", '', $html);
	$text = preg_replace('/<br\s*\/?>\n?/i', "\n", $text);
	$text = preg_replace('/<\/(p|div|pre)>/i', "\n\n", $text);
	$text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
	return str_replace("\xC2\xA0", ' ', $text);
}

// Bold, italic and links inside one line.
function news_markdown_line($line)
{
	$line = htmlspecialchars(trim($line), ENT_QUOTES, 'UTF-8');
	$line = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $line);
	$line = preg_replace('/(?<![*\w])\*(?!\s)([^*]+?)(?<!\s)\*(?![*\w])/', '<em>$1</em>', $line);
	$line = preg_replace('/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/', '<a href="$2">$1</a>', $line);
	// Bare addresses. The look-behind skips the ones already inside a link.
	return preg_replace('/(?<![">])\bhttps?:\/\/[^\s<]*[^\s<.,!?)]/', '<a href="$0">$0</a>', $line);
}

// Headings, lists and paragraphs, one line at a time.
function news_markdown($text)
{
	$html = '';
	$open = ''; // the block we are inside: '', 'p', 'ul' or 'ol'

	foreach (explode("\n", $text) as $line)
	{
		if (trim($line) === '')
		{
			$type = '';
			$content = '';
		}
		elseif (preg_match('/^\s*(#{1,3})\s+(.*)$/', $line, $match))
		{
			$type = '';
			$level = strlen($match[1]) + 2;
			$content = "<h$level>" . news_markdown_line($match[2]) . "</h$level>";
		}
		elseif (preg_match('/^\s*(?:[-*]|\x{2022})\s+(.*)$/u', $line, $match))
		{
			$type = 'ul';
			$content = '<li>' . news_markdown_line($match[1]) . '</li>';
		}
		elseif (preg_match('/^\s*\d+\.\s+(.*)$/', $line, $match))
		{
			$type = 'ol';
			$content = '<li>' . news_markdown_line($match[1]) . '</li>';
		}
		else
		{
			$type = 'p';
			$content = news_markdown_line($line);
		}

		if ($type === 'p' && $open === 'p')
			$html .= '<br /> ';
		if ($type !== $open)
		{
			if ($open !== '')
				$html .= "</$open>";
			if ($type !== '')
				$html .= "<$type>";
			$open = $type;
		}
		$html .= $content;
	}

	if ($open !== '')
		$html .= "</$open>";
	return $html;
}

// The article body as HTML. The caller still runs it through HTMLPurifier.
function news_body_convert($html)
{
	$html = (string)$html;
	if (news_is_markdown($html))
		return news_markdown(news_editor_text($html));
	return $html;
}

// Puts a finished article body in the colored text box.
function news_body_box($html, $class = '')
{
	static $stylesheet_added = false;
	$out = '';
	if (!$stylesheet_added)
	{
		$out .= '<link rel="stylesheet" href="modules/news/news_body.css">';
		$stylesheet_added = true;
	}
	$colors = news_colors();
	$out .= '<div class="news-body ' . $class . '" style="--news-background:' . $colors['background']
		. ';--news-text:' . $colors['text'] . ';">' . $html . '</div>';
	return $out;
}
