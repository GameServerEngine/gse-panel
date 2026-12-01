<?php
/*
 * Billing > Website > SEO: search engine and social settings, per-page title and description,
 * canonical addresses, the sitemap and the noindex rule. Stored in the 'seo' key of the website
 * settings (website_settings.php). Nothing in here is secret.
 */

require_once __DIR__ . '/website_product.php';

if (!function_exists('billing_seo_page_keys')) {
    /** Pages that can have their own title and description: the homepage, the game list and the Company and Legal pages. */
    function billing_seo_page_keys(): array
    {
        return array_merge(array('home' => 'Homepage', 'servers' => 'Game server list'), billing_pages_keys());
    }
}

if (!function_exists('billing_seo_defaults')) {
    /** No SEO text: the pages use their built-in titles and descriptions. Indexing is allowed. */
    function billing_seo_defaults(): array
    {
        return array(
            'site_title' => '',
            'description' => '',
            'social_title' => '',
            'social_description' => '',
            'indexing' => 'index',
            'pages' => array(),
        );
    }
}

if (!function_exists('billing_seo_clean_pages')) {
    /** Keep the overrides that have a title or description. Pages not on the list are dropped. */
    function billing_seo_clean_pages($input): array
    {
        $input = is_array($input) ? $input : array();
        $pages = array();
        foreach (array_keys(billing_seo_page_keys()) as $key) {
            $row = is_array($input[$key] ?? null) ? $input[$key] : array();
            $title = billing_website_clean_text((string)($row['title'] ?? ''), 70);
            $description = billing_website_clean_text((string)($row['description'] ?? ''), 160);
            if ($title !== '' || $description !== '') {
                $pages[$key] = array('title' => $title, 'description' => $description);
            }
        }
        return $pages;
    }
}

if (!function_exists('billing_seo_clean')) {
    /** Check the SEO form. Lengths are cut to the limits shown in the form. Indexing is 'index' or 'noindex'. */
    function billing_seo_clean($input): array
    {
        $input = is_array($input) ? $input : array();
        return array(
            'site_title' => billing_website_clean_text((string)($input['site_title'] ?? ''), 70),
            'description' => billing_website_clean_text((string)($input['description'] ?? ''), 160),
            'social_title' => billing_website_clean_text((string)($input['social_title'] ?? ''), 90),
            'social_description' => billing_website_clean_text((string)($input['social_description'] ?? ''), 200),
            'indexing' => ($input['indexing'] ?? '') === 'noindex' ? 'noindex' : 'index',
            'pages' => billing_seo_clean_pages($input['pages'] ?? array()),
        );
    }
}

if (!function_exists('billing_seo_page_value')) {
    /** The override for one page and field ('title' or 'description'), or the fallback when none is written. */
    function billing_seo_page_value(array $seo, string $pageKey, string $field, string $fallback): string
    {
        $value = (string)($seo['pages'][$pageKey][$field] ?? '');
        return $value !== '' ? $value : $fallback;
    }
}

if (!function_exists('billing_seo_title')) {
    /**
     * The <title> text for a page. A page override wins. The homepage then uses the site title, and
     * other pages keep the fallback they already had.
     */
    function billing_seo_title(array $settings, string $pageKey, string $fallback): string
    {
        $seo = $settings['seo'] ?? billing_seo_defaults();
        $title = billing_seo_page_value($seo, $pageKey, 'title', '');
        if ($title === '' && $pageKey === 'home') {
            $title = (string)($seo['site_title'] ?? '');
        }
        return $title !== '' ? $title : $fallback;
    }
}

if (!function_exists('billing_seo_canonical_url')) {
    /** A page address on the configured website domain. '' when no website address is set (then no canonical link). */
    function billing_seo_canonical_url(array $general, string $path): string
    {
        $base = rtrim((string)($general['website_url'] ?? ''), '/');
        if (!preg_match('#^https?://#i', $base)) {
            return '';
        }
        return $base . '/' . ltrim($path, '/');
    }
}

if (!function_exists('billing_seo_e')) {
    function billing_seo_e($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('billing_seo_head_html')) {
    /**
     * Meta tags for one page: description, canonical link, social sharing tags and robots.
     * $preview is true for the administrator's draft preview, which is never indexed.
     */
    function billing_seo_head_html(array $settings, string $pageKey, string $path, string $description, bool $preview = false): string
    {
        $seo = $settings['seo'] ?? billing_seo_defaults();
        $general = $settings['general'] ?? array();
        // The homepage uses the site description when the page has no override of its own.
        if ($pageKey === 'home' && $seo['description'] !== '') {
            $description = $seo['description'];
        }
        $description = billing_seo_page_value($seo, $pageKey, 'description', $description);
        $socialTitle = $seo['social_title'] !== '' ? $seo['social_title'] : billing_seo_title($settings, $pageKey, '');
        $socialDescription = $seo['social_description'] !== '' ? $seo['social_description'] : $description;
        $html = '<meta name="description" content="' . billing_seo_e($description) . '">' . "\n";
        $canonical = billing_seo_canonical_url($general, $path);
        if ($canonical !== '') {
            $html .= '<link rel="canonical" href="' . billing_seo_e($canonical) . '">' . "\n";
        }
        $html .= '<meta property="og:title" content="' . billing_seo_e($socialTitle) . '">' . "\n";
        $html .= '<meta property="og:description" content="' . billing_seo_e($socialDescription) . '">' . "\n";
        if ($canonical !== '') {
            $html .= '<meta property="og:url" content="' . billing_seo_e($canonical) . '">' . "\n";
        }
        if ($preview || $seo['indexing'] === 'noindex') {
            $html .= '<meta name="robots" content="noindex, nofollow">' . "\n";
        }
        return $html;
    }
}

if (!function_exists('billing_seo_sitemap_paths')) {
    /**
     * The public pages for the sitemap. Account, cart, checkout, order, login, register and admin pages are never
     * listed. A legal page is listed only when its text is written.
     */
    function billing_seo_sitemap_paths(array $pages): array
    {
        $paths = array('', 'serverlist.php', 'company.php');
        $legal = array('terms' => 'tos.php', 'privacy' => 'privacy.php', 'refund' => 'policy.php?p=refund', 'acceptable_use' => 'policy.php?p=acceptable_use');
        foreach ($legal as $key => $path) {
            if (trim((string)($pages[$key] ?? '')) !== '') {
                $paths[] = $path;
            }
        }
        return $paths;
    }
}

if (!function_exists('billing_seo_sitemap_xml')) {
    /**
     * The sitemap document for the published website. When indexing is off, or no website address is set,
     * the list is empty so search engines are told nothing to index.
     */
    function billing_seo_sitemap_xml(array $settings): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        if (($settings['seo']['indexing'] ?? 'index') === 'index') {
            foreach (billing_seo_sitemap_paths($settings['pages'] ?? array()) as $path) {
                $url = billing_seo_canonical_url($settings['general'] ?? array(), $path);
                if ($url !== '') {
                    $xml .= '  <url><loc>' . htmlspecialchars($url, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc></url>' . "\n";
                }
            }
        }
        return $xml . '</urlset>' . "\n";
    }
}
