<?php
/*
 * Brand text for the storefront.
 *
 * Name: set it in the panel under Settings > Panel name. The storefront header shows it only
 *       while Settings > Show site name next to the logo is on. Emails and invoices always use it.
 *       If it is empty, the 'brand' name in site_config is used for page text.
 * Company: set 'brand' => ['company' => '...'] in site_config.local.php.
 * Support contact: Billing > Website > General (support email, Discord invite, Discord server and channel ids),
 *       or 'brand' => ['email' => '...', 'discord_url' => '...'] in site_config.local.php.
 * Logo: set it in the panel under Settings > Panel logo (images/logo.png).
 */

// The panel settings helpers live in panel_bridge.php, which normal storefront pages do not load.
require_once __DIR__ . '/panel_bridge.php';
require_once __DIR__ . '/website_settings.php';

if (!function_exists('billing_brand')) {
    function billing_brand(string $key): string
    {
        // A value the administrator published on Billing > Website wins over everything below.
        $websiteFields = array('name' => 'site_name', 'company' => 'company_name', 'tagline' => 'tagline', 'email' => 'support_email',
            'discord_url' => 'discord_invite', 'discord_guild_id' => 'discord_guild_id', 'discord_channel_id' => 'discord_channel_id');
        $general = billing_website_published()['general'] ?? array();
        if (isset($websiteFields[$key]) && (string)($general[$websiteFields[$key]] ?? '') !== '') {
            return (string)$general[$websiteFields[$key]];
        }

        static $panelName = null;
        if ($key === 'name') {
            if ($panelName === null) {
                $panelName = '';
                if (function_exists('billing_get_panel_settings')) {
                    $settings = @billing_get_panel_settings();
                    if (is_array($settings) && !empty($settings['panel_name'])) {
                        $panelName = (string)$settings['panel_name'];
                    }
                }
            }
            if ($panelName !== '') {
                return $panelName;
            }
        }

        $defaults = array(
            'name'    => 'GameServer Engine',
            'company' => 'Run Level Systems',
            'tagline' => 'Game server hosting with human support from Run Level Systems.',
            'email'   => 'runlevelsystems@gmail.com',
            'discord_url' => 'https://discord.gg/vStZSvcM',
            'discord_guild_id' => '',
            'discord_channel_id' => '',
        );
        $cfg = (isset($GLOBALS['billing_runtime_site_config']['brand']) && is_array($GLOBALS['billing_runtime_site_config']['brand']))
            ? $GLOBALS['billing_runtime_site_config']['brand'] : array();
        if (isset($cfg[$key]) && (string)$cfg[$key] !== '') {
            return (string)$cfg[$key];
        }
        return isset($defaults[$key]) ? $defaults[$key] : '';
    }
}

if (!function_exists('billing_brand_e')) {
    function billing_brand_e(string $key): string
    {
        return htmlspecialchars(billing_brand($key), ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('billing_header_site_name')) {
    /**
     * The site name beside the logo in the storefront header: the Panel name, shown only while
     * Settings > Show site name next to the logo is on. Empty when hidden or not set.
     */
    function billing_header_site_name(): string
    {
        $skin = billing_skin();
        if ($skin !== null && empty($skin['brand']['show_name'])) {
            return '';
        }
        return trim(billing_brand('name'));
    }
}

if (!function_exists('billing_skin')) {
    /**
     * The skin (Settings > Themes) of the default theme: colours and the logo block the panel and the storefront share.
     * Null when no installed theme has a skin.
     */
    function billing_skin(): ?array
    {
        // Not cached here: theme_skin_row() caches a saved row, and a failed database read must be retried.
        require_once dirname(__DIR__, 3) . '/includes/theme_skin.php';
        $settings = function_exists('billing_get_panel_settings') ? (array)@billing_get_panel_settings() : array();
        return theme_skin_storefront($settings);
    }
}

if (!function_exists('billing_logo_html')) {
    /**
     * The panel logo, scaled by the logo size of the default theme's skin (a percentage of its normal size).
     * Falls back to the bundled storefront mark when no panel logo has been uploaded.
     */
    function billing_logo_html(string $class, int $width, int $height): string
    {
        // brand.php lives in modules/billing/includes, so the panel root is three levels up.
        $panelLogo = dirname(__DIR__, 3) . '/images/logo.png';
        $zoom = 1;
        if (is_file($panelLogo)) {
            $src = billing_url('panel_logo.php') . '?v=' . filemtime($panelLogo);
            $skin = billing_skin();
            $zoom = max(10, min(300, (int)($skin['brand']['scale'] ?? 100))) / 100;
        } else {
            $src = billing_url('images/brand/gse-logo-full.png');
        }
        return '<img src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '" alt="" class="' . $class . '" width="' . $width . '" height="' . $height . '" style="zoom:' . $zoom . '">';
    }
}
