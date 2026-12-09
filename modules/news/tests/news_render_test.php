<?php
// Run: php modules/news/tests/news_render_test.php
require_once(__DIR__ . '/../include/news_render.php');
require_once(__DIR__ . '/../include/library/HTMLPurifier.auto.php');

$failed = 0;
function check($name, $ok)
{
	global $failed;
	echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
	if (!$ok)
		$failed++;
}

$pasted = "<pre>Intro text.</pre>\n<pre>Here's what's new:\n\n**More control**\n\xE2\x80\xA2 **Ask AI:** Ask questions.\n\xE2\x80\xA2 Second item</pre>";
$out = news_body_convert($pasted);
check('pre-wrapped Markdown is converted', strpos($out, '<strong>More control</strong>') !== false);
check('bullets become a list', strpos($out, '<ul><li><strong>Ask AI:</strong> Ask questions.</li><li>Second item</li></ul>') !== false);
check('no literal markers or pre left', strpos($out, '**') === false && strpos($out, '<pre>') === false);

$rich = '<p>Hello <strong>world</strong></p>';
check('rich text is unchanged', news_body_convert($rich) === $rich);
$code = "<pre># comment\necho 2</pre>";
check('real code block is unchanged', news_body_convert($code) === $code);

$purifier = new HTMLPurifier();
$bad = $purifier->purify(news_body_convert('<p>**x** &lt;script&gt;alert(1)&lt;/script&gt; [a](javascript:alert(1))</p>'));
check('script and javascript links are not live', stripos($bad, '<script') === false && stripos($bad, 'href="javascript') === false);

check('title markers removed', news_title('**Big Upgrades**') === 'Big Upgrades');
check('heading marker removed', news_title('## News') === 'News');
check('bad color falls back', news_color('red;}', '#000000') === '#000000');

exit($failed ? 1 : 0);
