<?php
/*
 * Public text for the Company, Legal and policy pages. The text is plain text with light Markdown:
 *   "# " or "## " start headings, "- " starts a list, **bold** and [text](address) are allowed.
 * Every piece of text is escaped first, so HTML or script typed into the editor is shown as text.
 * A link is kept only when billing_product_safe_url() allows its address.
 */

require_once __DIR__ . '/website_product.php';

if (!function_exists('billing_pages_e')) {
    function billing_pages_e($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('billing_pages_href')) {
    /** A safe address as it goes into href: other sites stay as they are, pages on this site go through billing_url(). */
    function billing_pages_href(string $url): string
    {
        return preg_match('#^(https?:|mailto:)#i', $url) ? $url : billing_url($url);
    }
}

if (!function_exists('billing_pages_inline_html')) {
    /** One line of text: escape it, then turn **bold** and [text](address) into tags. */
    function billing_pages_inline_html(string $line): string
    {
        $parts = preg_split('/(\*\*[^*]+\*\*|\[[^\]]+\]\([^)\s]+\))/', $line, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        $html = '';
        foreach ($parts as $part) {
            if (preg_match('/^\*\*([^*]+)\*\*$/', $part, $m)) {
                $html .= '<strong>' . billing_pages_e($m[1]) . '</strong>';
            } elseif (preg_match('/^\[([^\]]+)\]\(([^)\s]+)\)$/', $part, $m)) {
                $url = billing_product_safe_url($m[2]);
                $html .= $url === ''
                    ? billing_pages_e($part)
                    : '<a href="' . billing_pages_e(billing_pages_href($url)) . '">' . billing_pages_e($m[1]) . '</a>';
            } else {
                $html .= billing_pages_e($part);
            }
        }
        return $html;
    }
}

if (!function_exists('billing_pages_markdown_html')) {
    /** The whole text as HTML: paragraphs, headings and lists. Returns '' for an empty text. */
    function billing_pages_markdown_html(string $text): string
    {
        $html = '';
        $inList = false;
        foreach (preg_split('/\R/', $text) as $raw) {
            $line = trim($raw);
            if (strpos($line, '- ') === 0) {
                if (!$inList) {
                    $html .= '<ul>';
                    $inList = true;
                }
                $html .= '<li>' . billing_pages_inline_html(substr($line, 2)) . '</li>';
                continue;
            }
            if ($inList) {
                $html .= '</ul>';
                $inList = false;
            }
            if ($line === '') {
                continue;
            }
            if (strpos($line, '## ') === 0) {
                $html .= '<h3>' . billing_pages_inline_html(substr($line, 3)) . '</h3>';
            } elseif (strpos($line, '# ') === 0) {
                $html .= '<h2>' . billing_pages_inline_html(substr($line, 2)) . '</h2>';
            } else {
                $html .= '<p>' . billing_pages_inline_html($line) . '</p>';
            }
        }
        return $inList ? $html . '</ul>' : $html;
    }
}

if (!function_exists('billing_pages_published_text')) {
    /** The published text for one page key ('' when the administrator has not written it). */
    function billing_pages_published_text(string $key): string
    {
        $pages = billing_website_published()['pages'] ?? array();
        return (string)($pages[$key] ?? '');
    }
}
