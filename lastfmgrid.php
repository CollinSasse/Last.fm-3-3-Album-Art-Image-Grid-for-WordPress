<?php
/**
 * Plugin Name: Last.fm 3×3 Album Art Image Grid for WordPress
 * Plugin URI:  https://collinsasse.com/wordpress-plugins/last-fm-3x3-album-art-image-grid-for-wordpress/
 * Description: Create a 3x3 grid of album art from your Last.fm top albums.
 * Author:      Collin Sasse
 * Author URI:  https://collinsasse.com/wordpress-plugins/last-fm-3x3-album-art-image-grid-for-wordpress/
 * Version:     1.1.3
 * Requires at least: 5.2
 * Requires PHP: 5.6
 * License:     GPL-3.0
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: lastfm-3x3-grid
 * Update URI:  https://collinsasse.com/wordpress-plugins/last-fm-3x3-album-art-image-grid-for-wordpress/
 */

if (!defined('ABSPATH')) {
	exit;
}

final class CS_LastFM_3x3_Grid_Plugin {
	const VERSION      = '1.1.3';
	const SHORTCODE    = 'show_lastfm_3x3_grid';
	const STYLE_HANDLE = 'cs-lastfm-3x3-grid';

	const OPTION_NAME  = 'cs_lastfm_grid_settings';
	const MENU_SLUG    = 'cs-lastfm-grid-settings';

	// Plugin defaults (also used as defaults for new installs).
	const DEFAULT_SIZE   = 'medium';
	const DEFAULT_PERIOD = '1month';

	// Cache housekeeping.
	const TRANSIENT_PREFIX   = 'cs_lastfm_3x3_';
	const CACHE_EPOCH_OPTION = 'cs_lastfm_3x3_cache_epoch'; // bump to invalidate all cached variants.
	const RETRY_INTERVAL     = 300; // seconds to wait before retrying after an unsuccessful lookup.

	private static $allowed_sizes   = array('small', 'medium', 'large');
	private static $allowed_periods = array('overall', '7day', '1month', '3month', '6month', '12month');

	public static function init() {
		add_action('wp_enqueue_scripts', array(__CLASS__, 'register_assets'));
		add_shortcode(self::SHORTCODE, array(__CLASS__, 'render_shortcode'));

		// Clear cache whenever this plugin's option is updated.
		add_action('update_option_' . self::OPTION_NAME, array(__CLASS__, 'bump_cache_epoch'), 10, 2);
		add_action('add_option_' . self::OPTION_NAME, array(__CLASS__, 'bump_cache_epoch'), 10, 2);

		if (is_admin()) {
			add_action('admin_menu', array(__CLASS__, 'admin_menu'));
			add_action('admin_init', array(__CLASS__, 'register_settings'));
			add_action('admin_init', array(__CLASS__, 'register_uninstall'));
			add_filter('plugin_action_links_' . plugin_basename(__FILE__), array(__CLASS__, 'action_links'));
		}
	}

	/* ---------------------------
	 * Frontend assets + shortcode
	 * --------------------------*/

public static function register_assets() {
	wp_register_style(self::STYLE_HANDLE, false, array(), self::VERSION);

	$css = '
		.cs-lastfm-grid{
			/* Natural (desktop) tile size comes from --cs-lastfm-tile-natural */
			--cs-lastfm-tile: var(--cs-lastfm-tile-natural, 64px);

			display:inline-grid;
			grid-template-columns:repeat(3, var(--cs-lastfm-tile));
			gap:6px;
			max-width:100%;
		}

		.cs-lastfm-grid__img{
			width:var(--cs-lastfm-tile);
			height:var(--cs-lastfm-tile);
			display:block;
			border-radius:6px;
			object-fit:cover;
		}

		.cs-lastfm-grid__note{
			font-size:0.95em;
			opacity:.85;
		}
		@media (max-width: 480px){
			.cs-lastfm-grid{
				/*
				 * Available width ≈ 100vw - 24px (page padding guess) - 2 gaps (12px)
				 * Divide by 3 columns => per-tile max that fits without overflow.
				 */
				--cs-lastfm-tile: clamp(
					24px,
					calc((100vw - 36px) / 3),
					var(--cs-lastfm-tile-natural, 64px)
				);
			}
		}
	';

	wp_add_inline_style(self::STYLE_HANDLE, $css);
}


	public static function render_shortcode($atts) {
		wp_enqueue_style(self::STYLE_HANDLE);

		$settings = self::get_settings();

		// Shortcode allows overriding size/period, but username/key come from admin settings.
		$atts = shortcode_atts(
			array(
				'size'   => $settings['default_size'],
				'period' => $settings['default_period'],
			),
			(array) $atts,
			self::SHORTCODE
		);

		$size   = sanitize_text_field($atts['size']);
		$period = sanitize_text_field($atts['period']);

		if (!in_array($size, self::$allowed_sizes, true)) {
			$size = $settings['default_size'];
		}
		if (!in_array($period, self::$allowed_periods, true)) {
			$period = $settings['default_period'];
		}

		$username = $settings['username'];
		$api_key  = $settings['api_key'];

		if ($username === '' || $api_key === '') {
			return self::render_note(__('Last.fm grid: set your username and API key in Settings → Last.fm Grid.', 'lastfm-3x3-grid'));
		}

		$epoch = self::get_cache_epoch();

		// Cache is keyed by user + size + period + epoch. When settings change, epoch bumps => cache invalidates.
		$cache_key = self::TRANSIENT_PREFIX . md5($username . '|' . $size . '|' . $period . '|' . $epoch . '|' . self::VERSION);
		$cached = get_transient($cache_key);
		if (is_string($cached) && $cached !== '') {
			return $cached;
		}

		$retry_key = $cache_key . '_retry';
		$note      = get_transient($retry_key);
		if (is_string($note) && $note !== '') {
			return self::render_note($note);
		}

		$data = self::fetch_top_albums($username, $api_key, $period, 9);
		if (is_wp_error($data)) {
			/* translators: %s: error message. */
			$note = sprintf(__('Last.fm grid error: %s', 'lastfm-3x3-grid'), $data->get_error_message());
			set_transient($retry_key, $note, self::RETRY_INTERVAL);
			return self::render_note($note);
		}

		$albums = array();
		if (isset($data['topalbums']['album']) && is_array($data['topalbums']['album'])) {
			$albums = $data['topalbums']['album'];
		}

		if (!$albums) {
			$note = __('Last.fm grid: no albums found.', 'lastfm-3x3-grid');
			set_transient($retry_key, $note, self::RETRY_INTERVAL);
			return self::render_note($note);
		}

		$tile_px = self::size_to_pixels($size);

		$imgs  = array();
		$count = 0;

		foreach ($albums as $album) {
			if ($count >= 9) {
				break;
			}
			if (!is_array($album)) {
				continue;
			}

			// Choose the correct API-provided URL for the requested size
			$img_url = self::get_album_image_url_by_size($album, $size);
			$img_url = esc_url(set_url_scheme($img_url, 'https'), array('https'));
			if ($img_url === '') {
				continue;
			}

			$album_name  = self::get_string($album, 'name');
			$artist_name = isset($album['artist']) && is_array($album['artist'])
				? self::get_string($album['artist'], 'name')
				: self::get_string($album, 'artist');

			$alt = trim($artist_name . ' — ' . $album_name);
			if ($alt === '' || $alt === '—') {
				$alt = __('Last.fm album art', 'lastfm-3x3-grid');
			}

			$imgs[] = sprintf(
				'<img class="cs-lastfm-grid__img" src="%s" alt="%s" loading="lazy" decoding="async" referrerpolicy="no-referrer" />',
				$img_url, // Escaped above.
				esc_attr($alt)
			);

			$count++;
		}

		if (!$imgs) {
			$note = __('Last.fm grid: album images unavailable.', 'lastfm-3x3-grid');
			set_transient($retry_key, $note, self::RETRY_INTERVAL);
			return self::render_note($note);
		}

		$html = sprintf(
			'<div class="cs-lastfm-grid" style="--cs-lastfm-tile-natural:%dpx" aria-label="%s">%s</div>',
			(int) $tile_px,
			esc_attr__('Last.fm top albums', 'lastfm-3x3-grid'),
			implode('', $imgs)
		);

		$ttl = (int) apply_filters('cs_lastfm_3x3_grid_cache_ttl', HOUR_IN_SECONDS);
		if ($ttl < 60) {
			$ttl = 60;
		}
		set_transient($cache_key, $html, $ttl);

		return $html;
	}

	/**
	 * Placeholder shown when the grid can't be displayed. Site managers see the details.
	 */
	private static function render_note($details) {
		$text = current_user_can('manage_options')
			? $details
			: __('Album art is currently unavailable.', 'lastfm-3x3-grid');

		return '<span class="cs-lastfm-grid__note">' . esc_html($text) . '</span>';
	}

	/**
	 * Read a string from API data, or '' when it is missing or not a simple value.
	 */
	private static function get_string(array $data, $key) {
		return isset($data[$key]) && is_scalar($data[$key]) ? (string) $data[$key] : '';
	}

	private static function fetch_top_albums($username, $api_key, $period, $limit) {
		$endpoint = 'https://ws.audioscrobbler.com/2.0/';

		$url = add_query_arg(
			array(
				'method'  => 'user.getTopAlbums',
				'user'    => rawurlencode($username),
				'api_key' => rawurlencode($api_key),
				'format'  => 'json',
				'period'  => rawurlencode($period),
				'limit'   => (int) $limit,
			),
			$endpoint
		);

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 10,
				'redirection'         => 3,
				'limit_response_size' => MB_IN_BYTES,
				'user-agent'          => 'CS-LastFM-3x3-Grid/' . self::VERSION . '; ' . home_url('/'),
			)
		);

		if (is_wp_error($response)) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code($response);
		$body = (string) wp_remote_retrieve_body($response);

		if ($code < 200 || $code >= 300) {
			/* translators: %d: HTTP status code. */
			return new WP_Error('lastfm_http_error', sprintf(__('HTTP %d from Last.fm.', 'lastfm-3x3-grid'), $code));
		}

		$data = json_decode($body, true);
		if (!is_array($data)) {
			return new WP_Error('lastfm_bad_json', __('Invalid JSON returned from Last.fm.', 'lastfm-3x3-grid'));
		}

		if (isset($data['error'])) {
			$message = self::get_string($data, 'message');
			return new WP_Error('lastfm_api_error', $message !== '' ? $message : __('Unknown error.', 'lastfm-3x3-grid'));
		}

		return $data;
	}

	private static function size_to_pixels($size) {
		// Matches Last.fm typical returns: small=34s, medium=64s, large=174s.
		switch ($size) {
			case 'small':
				return 34;
			case 'large':
				return 174;
			case 'medium':
			default:
				return 64;
		}
	}

	/**
	 * Select the correct image URL by matching the API's image[].size field.
	 */
	private static function get_album_image_url_by_size(array $album, $requested_size) {
		if (!isset($album['image']) || !is_array($album['image'])) {
			return '';
		}

		$urls = array();
		foreach ($album['image'] as $img) {
			if (!is_array($img)) {
				continue;
			}
			$url  = self::get_string($img, '#text');
			$size = self::get_string($img, 'size');
			if ($url !== '' && !isset($urls[$size])) {
				$urls[$size] = $url;
			}
		}

		// Exact match first, then large -> medium -> small -> any non-empty.
		foreach (array($requested_size, 'large', 'medium', 'small') as $size) {
			if (isset($urls[$size])) {
				return $urls[$size];
			}
		}

		return $urls ? reset($urls) : '';
	}

	/* ---------------------------
	 * Cache invalidation
	 * --------------------------*/

	private static function get_cache_epoch() {
		$epoch = (int) get_option(self::CACHE_EPOCH_OPTION, 1);
		return $epoch > 0 ? $epoch : 1;
	}

	public static function bump_cache_epoch($old_value = null, $new_value = null) {
		// Incrementing an epoch option invalidates all transients without needing DB-wide wildcard deletion.
		$epoch = self::get_cache_epoch();
		update_option(self::CACHE_EPOCH_OPTION, $epoch + 1, false);
	}

	/* ---------------------------
	 * Uninstall
	 * --------------------------*/

	public static function register_uninstall() {
		register_uninstall_hook(__FILE__, array(__CLASS__, 'uninstall'));
	}

	/**
	 * Remove everything this plugin stored, on every site of a network.
	 */
	public static function uninstall() {
		if (!is_multisite()) {
			self::delete_site_data();
			return;
		}

		foreach (get_sites(array('fields' => 'ids', 'number' => 0)) as $site_id) {
			switch_to_blog($site_id);
			self::delete_site_data();
			restore_current_blog();
		}
	}

	private static function delete_site_data() {
		global $wpdb;

		delete_option(self::OPTION_NAME);
		delete_option(self::CACHE_EPOCH_OPTION);

		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like('_transient_' . self::TRANSIENT_PREFIX) . '%',
				$wpdb->esc_like('_transient_timeout_' . self::TRANSIENT_PREFIX) . '%'
			)
		);
		foreach ($names as $name) {
			delete_option($name);
		}
	}

	/* ---------------------------
	 * Admin settings page
	 * --------------------------*/

	public static function action_links($links) {
		$url = admin_url('options-general.php?page=' . self::MENU_SLUG);
		$links[] = '<a href="' . esc_url($url) . '">' . esc_html__('Settings', 'lastfm-3x3-grid') . '</a>';
		return $links;
	}

	public static function admin_menu() {
		add_options_page(
			__('Last.fm Grid', 'lastfm-3x3-grid'),
			__('Last.fm Grid', 'lastfm-3x3-grid'),
			'manage_options',
			self::MENU_SLUG,
			array(__CLASS__, 'render_settings_page')
		);
	}

	public static function register_settings() {
		register_setting(
			'cs_lastfm_grid_group',
			self::OPTION_NAME,
			array(
				'type'              => 'array',
				'sanitize_callback' => array(__CLASS__, 'sanitize_settings'),
				'default'           => self::default_settings(),
			)
		);

		add_settings_section(
			'cs_lastfm_grid_main',
			__('Last.fm Settings', 'lastfm-3x3-grid'),
			function () {
				$help = 'https://collinsasse.com/wordpress-plugins/last-fm-3x3-album-art-image-grid-for-wordpress/';
				echo '<p>' . esc_html__('Enter your Last.fm username and API key once, then use the shortcode anywhere.', 'lastfm-3x3-grid') . '</p>';
				echo '<p><a href="' . esc_url($help) . '">' . esc_html__('View setup directions', 'lastfm-3x3-grid') . '</a></p>';
				echo '<p><code>[show_lastfm_3x3_grid size="medium" period="1month"]</code></p>';
			},
			self::MENU_SLUG
		);

		add_settings_field(
			'cs_lastfm_grid_username',
			__('Last.fm Username', 'lastfm-3x3-grid'),
			array(__CLASS__, 'field_username'),
			self::MENU_SLUG,
			'cs_lastfm_grid_main'
		);

		add_settings_field(
			'cs_lastfm_grid_api_key',
			__('Last.fm API Key', 'lastfm-3x3-grid'),
			array(__CLASS__, 'field_api_key'),
			self::MENU_SLUG,
			'cs_lastfm_grid_main'
		);

		add_settings_field(
			'cs_lastfm_grid_default_size',
			__('Default Image Size', 'lastfm-3x3-grid'),
			array(__CLASS__, 'field_default_size'),
			self::MENU_SLUG,
			'cs_lastfm_grid_main'
		);

		add_settings_field(
			'cs_lastfm_grid_default_period',
			__('Default Period', 'lastfm-3x3-grid'),
			array(__CLASS__, 'field_default_period'),
			self::MENU_SLUG,
			'cs_lastfm_grid_main'
		);
	}

	private static function default_settings() {
		return array(
			'username'       => '',
			'api_key'        => '',
			'default_size'   => self::DEFAULT_SIZE,   // medium
			'default_period' => self::DEFAULT_PERIOD, // 1month
		);
	}

	private static function get_settings() {
		$raw = get_option(self::OPTION_NAME);
		$raw = is_array($raw) ? $raw : array();

		$defaults = self::default_settings();
		$settings = array_merge($defaults, $raw);

		$settings['username'] = sanitize_text_field($settings['username']);
		$settings['api_key']  = sanitize_text_field($settings['api_key']);

		$settings['default_size']   = sanitize_text_field($settings['default_size']);
		$settings['default_period'] = sanitize_text_field($settings['default_period']);

		if (!in_array($settings['default_size'], self::$allowed_sizes, true)) {
			$settings['default_size'] = self::DEFAULT_SIZE;
		}
		if (!in_array($settings['default_period'], self::$allowed_periods, true)) {
			$settings['default_period'] = self::DEFAULT_PERIOD;
		}

		return $settings;
	}

	public static function sanitize_settings($raw) {
		$raw = is_array($raw) ? $raw : array();

		$username = isset($raw['username']) ? sanitize_text_field($raw['username']) : '';
		$api_key  = isset($raw['api_key']) ? sanitize_text_field($raw['api_key']) : '';

		// Last.fm API keys are 32 hexadecimal characters; keep the saved one if this isn't.
		if ($api_key !== '' && !preg_match('/^[a-f0-9]{32}$/iD', $api_key)) {
			$saved   = self::get_settings();
			$api_key = $saved['api_key'];
			add_settings_error(
				self::OPTION_NAME,
				'cs_lastfm_grid_api_key',
				__('That does not look like a Last.fm API key, so the key was not changed. It should be 32 letters and numbers.', 'lastfm-3x3-grid')
			);
		}

		$default_size   = isset($raw['default_size']) ? sanitize_text_field($raw['default_size']) : self::DEFAULT_SIZE;
		$default_period = isset($raw['default_period']) ? sanitize_text_field($raw['default_period']) : self::DEFAULT_PERIOD;

		if (!in_array($default_size, self::$allowed_sizes, true)) {
			$default_size = self::DEFAULT_SIZE;
		}
		if (!in_array($default_period, self::$allowed_periods, true)) {
			$default_period = self::DEFAULT_PERIOD;
		}

		return array(
			'username'       => $username,
			'api_key'        => $api_key,
			'default_size'   => $default_size,
			'default_period' => $default_period,
		);
	}

	public static function field_username() {
		$s = self::get_settings();
		printf(
			'<input type="text" class="regular-text" name="%s[username]" value="%s" />',
			esc_attr(self::OPTION_NAME),
			esc_attr($s['username'])
		);
	}

	public static function field_api_key() {
		$s = self::get_settings();
		$help = 'https://collinsasse.com/wordpress-plugins/last-fm-3x3-album-art-image-grid-for-wordpress/';
		printf(
			'<input type="password" class="regular-text" name="%s[api_key]" value="%s" autocomplete="new-password" spellcheck="false" />',
			esc_attr(self::OPTION_NAME),
			esc_attr($s['api_key'])
		);
		echo '<p class="description">' . esc_html__('This is your API key, not the shared secret.', 'lastfm-3x3-grid');
		echo ' <a href="' . esc_url($help) . '">' . esc_html__('Get directions and a key', 'lastfm-3x3-grid') . '</a></p>';
	}

	public static function field_default_size() {
		$s = self::get_settings();
		echo '<select name="' . esc_attr(self::OPTION_NAME) . '[default_size]">';
		foreach (self::$allowed_sizes as $size) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr($size),
				selected($s['default_size'], $size, false),
				esc_html(ucfirst($size))
			);
		}
		echo '</select>';
	}

	public static function field_default_period() {
		$s = self::get_settings();
		echo '<select name="' . esc_attr(self::OPTION_NAME) . '[default_period]">';
		foreach (self::$allowed_periods as $period) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr($period),
				selected($s['default_period'], $period, false),
				esc_html($period)
			);
		}
		echo '</select>';
	}

	public static function render_settings_page() {
		if (!current_user_can('manage_options')) {
			return;
		}

		$help = 'https://collinsasse.com/wordpress-plugins/last-fm-3x3-album-art-image-grid-for-wordpress/';

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__('Last.fm Grid', 'lastfm-3x3-grid') . '</h1>';
		echo '<form method="post" action="options.php">';
		settings_fields('cs_lastfm_grid_group');
		do_settings_sections(self::MENU_SLUG);
		submit_button(__('Save Settings', 'lastfm-3x3-grid'));
		echo '</form>';

		echo '<hr />';
		echo '<h2>' . esc_html__('Shortcode', 'lastfm-3x3-grid') . '</h2>';
		echo '<p>' . esc_html__('Use anywhere:', 'lastfm-3x3-grid') . '</p>';
		echo '<p><code>[show_lastfm_3x3_grid]</code></p>';
		echo '<p>' . esc_html__('Or override defaults per instance:', 'lastfm-3x3-grid') . '</p>';
		echo '<p><code>[show_lastfm_3x3_grid size="large" period="7day"]</code></p>';
		/* translators: %s: comma-separated list of values. */
		echo '<p class="description">' . esc_html(sprintf(__('Accepted size: %s.', 'lastfm-3x3-grid'), implode(', ', self::$allowed_sizes)));
		/* translators: %s: comma-separated list of values. */
		echo '<br>' . esc_html(sprintf(__('Accepted period: %s.', 'lastfm-3x3-grid'), implode(', ', self::$allowed_periods))) . '</p>';

		echo '<hr />';
		echo '<p>' . esc_html__('If you are using this plugin, please consider buying me a coffee as a thank-you. Also, this plugin does not auto-update, so please check my website every now and then for updates, fixes, and changes.', 'lastfm-3x3-grid');
		echo ' <a href="' . esc_url($help) . '">' . esc_html__('Visit my website', 'lastfm-3x3-grid') . '</a></p>';
		echo '</div>';
	}
}

CS_LastFM_3x3_Grid_Plugin::init();
