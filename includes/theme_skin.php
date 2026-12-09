<?php
/*
 * Per-theme skin: the colours, the brand block (logo size, distance from the left edge, site name, header layout)
 * and the custom CSS an administrator sets for ONE theme on Settings > Themes.
 *
 * One place for the panel and the storefront: the panel takes the skin of the theme it is showing, the storefront
 * takes the colours and brand block of the default theme (so both look like one site).
 *
 * A theme supports a skin when its folder has a skin.json. The skins are stored in the table theme_skins (one row
 * per theme, JSON), created on first use. Nothing here writes to a theme's own files, so a deploy never loses a skin.
 */

if (!function_exists('theme_skin_color_keys')) {
	/** The colours a skin can hold: key => label. A blank colour means "the theme's own colour". */
	function theme_skin_color_keys(): array
	{
		return array(
			'primary' => 'Primary (links, buttons, highlights)',
			'secondary' => 'Secondary',
			'accent' => 'Accent',
			'header_bg' => 'Header background',
			'footer_bg' => 'Footer background',
			'page_bg' => 'Page background',
			'button' => 'Button',
			'text' => 'Text',
		);
	}
}

if (!function_exists('theme_skin_brand_defaults')) {
	/** show_name: site name beside the logo; scale: percent of the normal logo height; offset: pixels from the left edge; wide: logo at the page edge. */
	function theme_skin_brand_defaults(): array
	{
		return array('show_name' => 1, 'scale' => 100, 'offset' => 20, 'wide' => 1);
	}
}

if (!function_exists('theme_skin_manifest')) {
	/** The theme's skin.json (label, the colours it uses, sample colours), or null when the theme has no skin support. */
	function theme_skin_manifest(string $theme): ?array
	{
		static $cache = array();
		if (!preg_match('/^[A-Za-z0-9_-]+$/', $theme)) {
			return null;
		}
		if (!array_key_exists($theme, $cache)) {
			$file = dirname(__DIR__) . '/themes/' . $theme . '/skin.json';
			$data = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
			$cache[$theme] = is_array($data) ? $data : null;
		}
		return $cache[$theme];
	}
}

if (!function_exists('theme_skin_supported_themes')) {
	/** Names of the themes that have a skin.json, sorted. */
	function theme_skin_supported_themes(): array
	{
		$names = array();
		foreach ((array)glob(dirname(__DIR__) . '/themes/*/skin.json') as $file) {
			$names[] = basename(dirname($file));
		}
		sort($names);
		return $names;
	}
}

if (!function_exists('theme_skin_default_theme')) {
	/** The theme chosen as the default (setting "theme"), or the first theme with skin support when that one has none. */
	function theme_skin_default_theme(array $panelSettings): string
	{
		$theme = (string)($panelSettings['theme'] ?? '');
		if ($theme !== '' && theme_skin_manifest($theme) !== null) {
			return $theme;
		}
		$supported = theme_skin_supported_themes();
		return $supported ? $supported[0] : '';
	}
}

if (!function_exists('theme_skin_available_themes')) {
	/** Themes users may pick: setting "theme_available" (comma list) limited to supported themes; the default always counts. */
	function theme_skin_available_themes(array $panelSettings): array
	{
		$supported = theme_skin_supported_themes();
		$listed = (string)($panelSettings['theme_available'] ?? '');
		$available = $listed === '' ? $supported : array_values(array_intersect($supported, array_map('trim', explode(',', $listed))));
		$default = theme_skin_default_theme($panelSettings);
		if ($default !== '' && !in_array($default, $available, true)) {
			$available[] = $default;
		}
		return $available;
	}
}

if (!function_exists('theme_skin_user_may_choose')) {
	/** Users may pick their own theme unless setting "theme_user_choice" is 0. */
	function theme_skin_user_may_choose(array $panelSettings): bool
	{
		return (string)($panelSettings['theme_user_choice'] ?? '1') !== '0';
	}
}

if (!function_exists('theme_skin_theme_for_user')) {
	/** The theme to show: the user's own pick when allowed and available, else the default theme. Empty when no theme has a skin. */
	function theme_skin_theme_for_user(string $userTheme, array $panelSettings): string
	{
		if ($userTheme !== '' && theme_skin_user_may_choose($panelSettings) && in_array($userTheme, theme_skin_available_themes($panelSettings), true)) {
			return $userTheme;
		}
		return theme_skin_default_theme($panelSettings);
	}
}

if (!function_exists('theme_skin_db_config')) {
	/**
	 * The database settings (host, user, pass, name, port, prefix): the page's own variables when it has them, else
	 * read as text from includes/config.inc.php. Pages that load only billing_bootstrap.php never get these as globals
	 * (that bootstrap includes the config inside a function), so the config file is the one reliable source.
	 */
	function theme_skin_db_config(?string $configFile = null): array
	{
		static $files = array();
		$path = $configFile ?? __DIR__ . '/config.inc.php';
		if (!isset($files[$path])) {
			$file = array();
			$text = is_readable($path) ? (string)file_get_contents($path) : '';
			foreach (array('db_host', 'db_user', 'db_pass', 'db_name', 'db_port', 'table_prefix') as $var) {
				if (preg_match('/^\s*\$' . $var . '\s*=\s*"((?:[^"\\\\]|\\\\.)*)"\s*;/m', $text, $m)
					|| preg_match("/^\s*\\\$" . $var . "\s*=\s*'((?:[^'\\\\]|\\\\.)*)'\s*;/m", $text, $m)) {
					$file[$var] = stripcslashes($m[1]);
				}
			}
			$files[$path] = $file;
		}
		$file = $files[$path];
		$out = array();
		foreach (array('db_host', 'db_user', 'db_pass', 'db_name', 'db_port', 'table_prefix') as $var) {
			if (isset($GLOBALS[$var]) && $GLOBALS[$var] !== '' && is_scalar($GLOBALS[$var])) {
				$out[$var] = (string)$GLOBALS[$var];
			} elseif (isset($file[$var])) {
				$out[$var] = $file[$var];
			} else {
				$out[$var] = '';
			}
		}
		return $out;
	}
}

if (!function_exists('theme_skin_connection')) {
	/** A mysqli connection: the page's own (billing_db / db) or one opened from theme_skin_db_config(), or null. A failure is not remembered. */
	function theme_skin_connection(): ?mysqli
	{
		foreach (array('billing_db', 'db') as $name) {
			if (isset($GLOBALS[$name]) && $GLOBALS[$name] instanceof mysqli) {
				return $GLOBALS[$name];
			}
		}
		static $link = null;
		if ($link instanceof mysqli) {
			return $link;
		}
		$cfg = theme_skin_db_config();
		if ($cfg['db_host'] === '' || $cfg['db_name'] === '') {
			return null;
		}
		try {
			$made = mysqli_connect($cfg['db_host'], $cfg['db_user'], $cfg['db_pass'], $cfg['db_name'], $cfg['db_port'] !== '' ? (int)$cfg['db_port'] : 3306);
			$link = $made instanceof mysqli ? $made : null;
		} catch (Throwable $e) {
			$link = null;
		}
		return $link;
	}
}

if (!function_exists('theme_skin_table')) {
	function theme_skin_table(): string
	{
		return preg_replace('/[^A-Za-z0-9_]/', '', theme_skin_db_config()['table_prefix']) . 'theme_skins';
	}
}

if (!function_exists('theme_skin_query')) {
	/**
	 * Runs one query. PHP 8.1+ throws mysqli_sql_exception on a failed query (a missing table, say) and an @ does not
	 * stop that, so the failure is caught here and shown as false, the way the callers expect.
	 */
	function theme_skin_query(mysqli $link, string $sql)
	{
		try {
			return mysqli_query($link, $sql);
		} catch (Throwable $e) {
			return false;
		}
	}
}

if (!function_exists('theme_skin_create_table')) {
	function theme_skin_create_table(mysqli $link): void
	{
		theme_skin_query($link, 'CREATE TABLE IF NOT EXISTS `' . theme_skin_table() . '` ('
			. '`theme` varchar(63) NOT NULL, `skin` mediumtext NOT NULL, `updated` int(11) NOT NULL DEFAULT 0, PRIMARY KEY (`theme`)'
			. ') ENGINE=MyISAM DEFAULT CHARSET=utf8mb4');
	}
}

if (!function_exists('theme_skin_sanitize')) {
	/** Clean skin data from a form or a stored row. Only checked values survive, so nothing typed can break out of the style block. */
	function theme_skin_sanitize(array $in): array
	{
		$brandDefaults = theme_skin_brand_defaults();
		$colors = array();
		foreach (array_keys(theme_skin_color_keys()) as $key) {
			$value = (string)($in['colors'][$key] ?? '');
			$colors[$key] = preg_match('/^#[0-9a-fA-F]{6}$/', $value) ? strtolower($value) : '';
		}
		$brandIn = is_array($in['brand'] ?? null) ? $in['brand'] : array();
		$brand = array(
			'show_name' => !empty($brandIn['show_name']) ? 1 : 0,
			'scale' => max(10, min(300, is_numeric($brandIn['scale'] ?? null) ? (int)round((float)$brandIn['scale']) : $brandDefaults['scale'])),
			'offset' => max(0, min(400, is_numeric($brandIn['offset'] ?? null) ? (int)round((float)$brandIn['offset']) : $brandDefaults['offset'])),
			'wide' => !empty($brandIn['wide']) ? 1 : 0,
		);
		$css = (string)($in['css'] ?? '');
		$css = str_replace(array("\0", '<'), '', $css);
		$css = preg_replace('/@import\b[^;]*;?/i', '', $css);
		$css = preg_replace('/expression\s*\(|javascript\s*:|behavior\s*:|-moz-binding\s*:/i', '', $css);
		return array('colors' => $colors, 'brand' => $brand, 'css' => substr($css, 0, 30000));
	}
}

if (!function_exists('theme_skin_row')) {
	/** The saved skin of a theme (cleaned), or null when none is saved. Cached for the request. */
	function theme_skin_row(string $theme, bool $refresh = false): ?array
	{
		static $cache = array();
		if (!$refresh && array_key_exists($theme, $cache)) {
			return $cache[$theme];
		}
		unset($cache[$theme]);
		$link = theme_skin_connection();
		if (!$link) {
			return null;
		}
		$result = theme_skin_query($link, "SELECT `skin` FROM `" . theme_skin_table() . "` WHERE `theme` = '" . mysqli_real_escape_string($link, $theme) . "'");
		if ($result === false) {
			theme_skin_create_table($link);
			return null;
		}
		// Only a successful read is cached; an unreadable database is asked again next time.
		$row = mysqli_fetch_row($result);
		$data = $row ? json_decode((string)$row[0], true) : null;
		$cache[$theme] = is_array($data) ? theme_skin_sanitize($data) : null;
		return $cache[$theme];
	}
}

if (!function_exists('theme_skin_save')) {
	/** Save the skin of one theme. Returns the cleaned skin, or null when the theme has no skin support or the save failed. */
	function theme_skin_save(string $theme, array $input): ?array
	{
		$link = theme_skin_connection();
		if (!$link || theme_skin_manifest($theme) === null) {
			return null;
		}
		$skin = theme_skin_sanitize($input);
		theme_skin_create_table($link);
		$json = json_encode($skin);
		$ok = theme_skin_query($link, 'REPLACE INTO `' . theme_skin_table() . "` (`theme`, `skin`, `updated`) VALUES ('"
			. mysqli_real_escape_string($link, $theme) . "', '" . mysqli_real_escape_string($link, (string)$json) . "', " . time() . ')');
		if (!$ok) {
			return null;
		}
		theme_skin_row($theme, true);
		return $skin;
	}
}

if (!function_exists('theme_skin_reset')) {
	/** Remove the saved skin of one theme, so the theme's own look returns. */
	function theme_skin_reset(string $theme): bool
	{
		$link = theme_skin_connection();
		if (!$link) {
			return false;
		}
		$ok = theme_skin_query($link, 'DELETE FROM `' . theme_skin_table() . "` WHERE `theme` = '" . mysqli_real_escape_string($link, $theme) . "'");
		theme_skin_row($theme, true);
		return (bool)$ok;
	}
}

if (!function_exists('theme_skin_website_colors')) {
	/** The colours published on Billing > Website (the storefront's old palette), used once to start a skin. Empty when unavailable. */
	function theme_skin_website_colors(): array
	{
		if (!function_exists('billing_website_published')) {
			$file = __DIR__ . '/../modules/billing/includes/website_settings.php';
			if (is_file($file)) {
				try {
					@include_once $file;
				} catch (Throwable $e) {
					return array();
				}
			}
		}
		if (!function_exists('billing_website_published')) {
			return array();
		}
		try {
			$colors = billing_website_published()['theme']['colors'] ?? array();
		} catch (Throwable $e) {
			return array();
		}
		return is_array($colors) ? $colors : array();
	}
}

if (!function_exists('theme_skin_get')) {
	/**
	 * The skin to use for a theme: array('colors' =>, 'brand' =>, 'css' =>), or null when the theme has no skin support.
	 * With nothing saved yet the theme starts from what the admin already had: the Settings > Panel logo size and
	 * site-name switch, and (for the default theme only) the colours published on Billing > Website.
	 */
	function theme_skin_get(string $theme, array $panelSettings = array()): ?array
	{
		if (theme_skin_manifest($theme) === null) {
			return null;
		}
		$saved = theme_skin_row($theme);
		if ($saved !== null) {
			return $saved;
		}
		$seed = array('colors' => array(), 'brand' => array(), 'css' => '');
		if (isset($panelSettings['panel_logo_size'])) {
			$seed['brand']['scale'] = $panelSettings['panel_logo_size'];
		}
		if (isset($panelSettings['panel_show_site_name'])) {
			$seed['brand']['show_name'] = (string)$panelSettings['panel_show_site_name'] !== '0' ? 1 : 0;
		} else {
			$seed['brand']['show_name'] = 1;
		}
		$seed['brand']['offset'] = theme_skin_brand_defaults()['offset'];
		$seed['brand']['wide'] = 1;
		if ($theme === theme_skin_default_theme($panelSettings)) {
			$seed['colors'] = theme_skin_website_colors();
		}
		return theme_skin_sanitize($seed);
	}
}

if (!function_exists('theme_skin_shade')) {
	/** A darker copy of a #rrggbb colour (factor 0.75 = a quarter darker). */
	function theme_skin_shade(string $hex, float $factor): string
	{
		$parts = array(hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2)));
		return sprintf('#%02x%02x%02x', (int)round($parts[0] * $factor), (int)round($parts[1] * $factor), (int)round($parts[2] * $factor));
	}
}

if (!function_exists('theme_skin_logo_height')) {
	/** Logo height in pixels: 112px (the header height less 20px) scaled by the percentage. */
	function theme_skin_logo_height(array $skin): float
	{
		return round(112 * max(10, min(300, (int)$skin['brand']['scale'])) / 100, 1);
	}
}

if (!function_exists('theme_skin_panel_style')) {
	/**
	 * The <style> block for the panel: colour variables for the colours this theme uses (its skin.json "applies"),
	 * the logo offset, and the custom CSS last so it wins over the theme's own stylesheet. Empty when there is nothing to say.
	 */
	function theme_skin_panel_style(string $theme, array $skin): string
	{
		$manifest = theme_skin_manifest($theme) ?? array();
		$applies = (array)($manifest['applies'] ?? array());
		$vars = '';
		foreach ($skin['colors'] as $key => $value) {
			if ($value === '' || !in_array($key, $applies, true)) {
				continue;
			}
			$vars .= '--skin-' . str_replace('_', '-', $key) . ':' . $value . ';';
			if ($key === 'primary') {
				$vars .= '--skin-primary-dark:' . theme_skin_shade($value, 0.75) . ';';
			}
		}
		$rules = $vars === '' ? '' : ':root{' . $vars . '}' . "\n";
		$rules .= '.logo{padding-left:' . (int)$skin['brand']['offset'] . 'px}' . "\n";
		$rules .= $skin['css'];
		return '<style id="gse-skin">' . "\n" . $rules . "\n</style>\n";
	}
}

if (!function_exists('theme_skin_storefront_style')) {
	/** The storefront colour variables (css/header.css) from a skin, plus the header layout of its brand block. */
	function theme_skin_storefront_style(array $skin): string
	{
		$map = array('primary' => '--orange', 'secondary' => '--cyan', 'accent' => '--orange-strong', 'header_bg' => '--midnight', 'footer_bg' => '--ink', 'page_bg' => '--page');
		$vars = '';
		foreach ($map as $key => $variable) {
			if (($skin['colors'][$key] ?? '') !== '') {
				$vars .= $variable . ':' . $skin['colors'][$key] . ';';
			}
		}
		$rules = $vars === '' ? '' : ':root{' . $vars . '}';
		$offset = (int)$skin['brand']['offset'];
		if (!empty($skin['brand']['wide'])) {
			// Logo at the page edge, menu at the opposite edge, each the same distance in.
			$rules .= '.gsw-header-inner{width:calc(100% - ' . (2 * $offset) . 'px);max-width:none;margin:0 ' . $offset . 'px}';
		}
		return $rules === '' ? '' : '<style id="gse-skin">' . $rules . '</style>';
	}
}

if (!function_exists('theme_skin_storefront')) {
	/** The skin the storefront uses: the default theme's skin, or null when no theme has skin support. */
	function theme_skin_storefront(array $panelSettings): ?array
	{
		$theme = theme_skin_default_theme($panelSettings);
		return $theme === '' ? null : theme_skin_get($theme, $panelSettings);
	}
}
