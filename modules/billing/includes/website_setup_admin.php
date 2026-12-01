<?php
/*
 * Billing > Website > First-time setup: a seven-step checklist that links to the pages that do each step.
 * Nothing is required, nothing is written, and no sample company, price, testimonial or location is added.
 * A step is "Done" only when the draft has something set for it.
 */

if (!function_exists('billing_setup_has_published')) {
    /** True once an administrator has published the website at least once. */
    function billing_setup_has_published(mysqli $db, string $prefix): bool
    {
        try {
            $row = $db->query("SELECT COUNT(*) AS n FROM `{$prefix}billing_website_documents` WHERE doc_state = 'published'")->fetch_assoc();
            return (int)($row['n'] ?? 0) > 0;
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('billing_setup_steps')) {
    /**
     * The seven steps from the handoff, each with: title, whether the draft has it done, the Website page to open.
     * "Review" steps have no done state: they are for reading the page.
     */
    function billing_setup_steps(array $settings, bool $published): array
    {
        $general = $settings['general'];
        $images = $settings['images'];
        return array(
            array('Enter company and website information', $general['company_name'] !== '' || $general['site_name'] !== '', 'general'),
            array('Upload the company logo and choose brand colours', isset($images['logo_main']), 'media'),
            array('Choose homepage imagery and visual style', isset($images['hero_background']), 'homepage'),
            array('Select featured games from the enabled catalog', $settings['featured']['games'] !== array(), 'featured'),
            array('Review the customer features', null, 'customer'),
            array('Review contact information and legal pages', !empty($settings['pages']['legal_reviewed']), 'company'),
            array('Preview and publish the website', $published, 'publish'),
        );
    }
}

if (!function_exists('billing_setup_page')) {
    /** The checklist. Status words: Done, Review, or Optional (not set yet). Every step can be skipped. */
    function billing_setup_page(array $settings, bool $published): string
    {
        $html = '<h4>First-time setup</h4>'
            . '<p class="muted">Work through these steps in any order, or skip any of them. Nothing is required. '
            . 'Until you enter a value, the website shows neutral placeholders, never made-up company details, prices, testimonials, locations or legal policies.</p>'
            . '<ol>';
        foreach (billing_setup_steps($settings, $published) as $step) {
            list($title, $done, $page) = $step;
            if ($done === null) {
                $status = 'Review';
            } else {
                $status = $done ? 'Done' : 'Optional, not set yet';
            }
            $html .= '<li style="margin-bottom:8px;"><strong>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</strong> — '
                . htmlspecialchars($status, ENT_QUOTES, 'UTF-8') . ' '
                . '<a href="home.php?m=billing&amp;p=billing&amp;s=website&amp;w=' . htmlspecialchars($page, ENT_QUOTES, 'UTF-8') . '">Open</a></li>';
        }
        return $html . '</ol>';
    }
}
