<?php
/**
 * Register Settings.
 *
 * @since 1.0.0
 *
 * @package WebberZone\Image_Optimizer
 */

namespace WebberZone\Image_Optimizer\Admin;

use WebberZone\Image_Optimizer\Capabilities;
use WebberZone\Image_Optimizer\Frontend\Server_Rules;
use WebberZone\Image_Optimizer\Options_API;
use WebberZone\Image_Optimizer\Scanner;
use WebberZone\Image_Optimizer\Util\Hook_Registry;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Registers plugin settings.
 *
 * @since 1.0.0
 */
class Settings {


	/**
	 * Settings API.
	 *
	 * @since 1.0.0
	 *
	 * @var object Settings API.
	 */
	public $settings_api;

	/**
	 * Prefix which is used for creating the unique filters and actions.
	 *
	 * Initialised at declaration rather than only in the constructor: the static methods on
	 * this class are reachable on the frontend where the Settings object is never
	 * instantiated, and a null prefix there fires `_settings_defaults` instead of
	 * `wzio_settings_defaults`.
	 *
	 * @since 1.0.0
	 *
	 * @var string Prefix.
	 */
	public static $prefix = 'wzio';

	/**
	 * Settings Key.
	 *
	 * @since 1.0.0
	 *
	 * @var string Settings Key.
	 */
	public $settings_key;

	/**
	 * The slug name to refer to this menu by.
	 *
	 * @since 1.0.1
	 * @var string
	 */
	const MENU_SLUG = 'wzio-settings';

	/**
	 * The slug name to refer to this menu by.
	 *
	 * @since 1.0.0
	 *
	 * @var string Menu slug.
	 */
	public $menu_slug;

	/**
	 * Main constructor class.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->settings_key = 'wzio_settings';
		self::$prefix       = 'wzio';
		$this->menu_slug    = self::MENU_SLUG;

		Hook_Registry::add_action( 'admin_menu', array( $this, 'initialise_settings' ) );
		Hook_Registry::add_filter( 'plugin_row_meta', array( $this, 'plugin_row_meta' ), 11, 2 );
		Hook_Registry::add_filter( 'plugin_action_links_' . plugin_basename( WZIO_PLUGIN_FILE ), array( $this, 'plugin_actions_links' ) );

		Hook_Registry::add_filter( self::$prefix . '_settings_sanitize', array( $this, 'change_settings_on_save' ), 99 );
		Hook_Registry::add_action( 'update_option_' . self::$prefix . '_settings', array( $this, 'maybe_requeue_png_skips' ), 10, 2 );

		Hook_Registry::add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_htaccess_assets' ) );
		Hook_Registry::add_action( 'wp_ajax_wzio_install_htaccess', array( $this, 'ajax_install_htaccess' ) );
		Hook_Registry::add_action( 'wp_ajax_wzio_remove_htaccess', array( $this, 'ajax_remove_htaccess' ) );
	}

	/**
	 * Enqueue the .htaccess install/remove button script on the settings screen.
	 *
	 * @since 1.0.0
	 *
	 * @param  string $hook_suffix Current admin page.
	 * @return void
	 */
	public function enqueue_htaccess_assets( $hook_suffix ): void {
		if ( 'media_page_' . $this->menu_slug !== $hook_suffix || ! Server_Rules::can_manage_apache_rules() ) {
			return;
		}

		$minimize = ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) ? '' : '.min';

		// Core's .button display rule beats the hidden attribute.
		wp_register_style( 'wzio-htaccess', false, array(), WZIO_VERSION );
		wp_enqueue_style( 'wzio-htaccess' );
		wp_add_inline_style( 'wzio-htaccess', '.wzio-htaccess-controls [hidden]{display:none}' );

		wp_enqueue_script(
			'wzio-htaccess',
			WZIO_PLUGIN_URL . 'includes/admin/js/htaccess' . $minimize . '.js',
			array(),
			WZIO_VERSION,
			true
		);

		wp_localize_script(
			'wzio-htaccess',
			'wzioHtaccess',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'strings' => array(
					'installed' => esc_html__( 'Currently installed.', 'webberzone-image-optimizer' ),
					'working'   => esc_html__( 'Working…', 'webberzone-image-optimizer' ),
					'error'     => esc_html__( 'Something went wrong. Add the block by hand instead.', 'webberzone-image-optimizer' ),
				),
			)
		);
	}

	/**
	 * Write the Apache rules into `.htaccess`.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function ajax_install_htaccess(): void {
		check_ajax_referer( 'wzio_htaccess', 'nonce' );

		if ( ! Server_Rules::can_manage_apache_rules() ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'webberzone-image-optimizer' ) ), 403 );
		}

		if ( ! Server_Rules::install_apache_rules() ) {
			wp_send_json_error( array( 'message' => __( 'Could not write to .htaccess. Add the block above by hand instead.', 'webberzone-image-optimizer' ) ) );
		}

		wp_send_json_success();
	}

	/**
	 * Remove this plugin's block from `.htaccess`.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function ajax_remove_htaccess(): void {
		check_ajax_referer( 'wzio_htaccess', 'nonce' );

		if ( ! Server_Rules::can_manage_apache_rules() ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'webberzone-image-optimizer' ) ), 403 );
		}

		if ( ! Server_Rules::remove_apache_rules() ) {
			wp_send_json_error( array( 'message' => __( 'Could not update .htaccess. Remove the block by hand instead.', 'webberzone-image-optimizer' ) ) );
		}

		wp_send_json_success();
	}

	/**
	 * Initialise the settings API.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function initialise_settings() {
		$props = array(
			'default_tab'       => 'general',
			'help_sidebar'      => $this->get_help_sidebar(),
			'help_tabs'         => $this->get_help_tabs(),
			'admin_footer_text' => $this->get_admin_footer_text(),
			'menus'             => $this->get_menus(),
		);

		$args = array(
			'props'               => $props,
			'translation_strings' => $this->get_translation_strings(),
			'settings_sections'   => $this->get_settings_sections(),
			'registered_settings' => $this->get_registered_settings(),
			'upgraded_settings'   => array(),
		);

		$this->settings_api = new Settings\Settings_API( $this->settings_key, self::$prefix, $args );
	}

	/**
	 * Get settings defaults.
	 *
	 * @since 1.0.0
	 *
	 * @return array Default settings.
	 */
	public static function settings_defaults() {
		$defaults = array();

		$settings      = self::get_registered_settings();
		$default_types = array(
			'color',
			'css',
			'csv',
			'file',
			'html',
			'multicheck',
			'number',
			'numbercsv',
			'password',
			'postids',
			'posttypes',
			'radio',
			'radiodesc',
			'repeater',
			'select',
			'sensitive',
			'taxonomies',
			'text',
			'textarea',
			'thumbsizes',
			'url',
			'wysiwyg',
		);

		foreach ( $settings as $section_settings ) {
			foreach ( $section_settings as $setting ) {
				if ( ! isset( $setting['id'] ) ) {
					continue;
				}

				$setting_id    = $setting['id'];
				$setting_type  = $setting['type'] ?? '';
				$default_value = '';

				if ( 'checkbox' === $setting_type ) {
					$default_value = isset( $setting['default'] ) ? (int) (bool) $setting['default'] : 0;
				} elseif ( isset( $setting['default'] ) && in_array( $setting_type, $default_types, true ) ) {
					$default_value = $setting['default'];
				}

				$defaults[ $setting_id ] = $default_value;
			}
		}

		return apply_filters( self::$prefix . '_settings_defaults', $defaults ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
	}

	/**
	 * Array containing the translation strings.
	 *
	 * @since 1.0.0
	 *
	 * @return array Translation strings.
	 */
	public function get_translation_strings() {
		$strings = array(
			'page_title'            => esc_html__( 'WebberZone Image Optimizer Settings', 'webberzone-image-optimizer' ),
			'menu_title'            => esc_html__( 'Settings', 'webberzone-image-optimizer' ),
			'page_header'           => esc_html__( 'WebberZone Image Optimizer Settings', 'webberzone-image-optimizer' ),
			'reset_message'         => esc_html__( 'Settings have been reset to their default values. Reload this page to view the updated settings.', 'webberzone-image-optimizer' ),
			'success_message'       => esc_html__( 'Settings updated.', 'webberzone-image-optimizer' ),
			'save_changes'          => esc_html__( 'Save Changes', 'webberzone-image-optimizer' ),
			'reset_settings'        => esc_html__( 'Reset all settings', 'webberzone-image-optimizer' ),
			'reset_button_confirm'  => esc_html__( 'Do you really want to reset all these settings to their default values?', 'webberzone-image-optimizer' ),
			'reset_button_title'    => __( 'Reset settings?', 'webberzone-image-optimizer' ),
			'reset_confirm_label'   => __( 'Reset all settings', 'webberzone-image-optimizer' ),
			'cancel_label'          => __( 'Cancel' ),
			'modified_field'        => esc_html__( 'Modified from default setting', 'webberzone-image-optimizer' ),
			'modified_legend'       => esc_html__( 'Setting modified from its default value', 'webberzone-image-optimizer' ),
			'default_label'         => esc_html__( 'Default', 'webberzone-image-optimizer' ),
			'default_none'          => esc_html__( 'None', 'webberzone-image-optimizer' ),
			'button_label'          => esc_html__( 'Choose File', 'webberzone-image-optimizer' ),
			'previous_saved'        => esc_html__( 'Previously saved', 'webberzone-image-optimizer' ),
			'repeater_move_up'      => esc_html__( 'Move item up', 'webberzone-image-optimizer' ),
			'repeater_move_down'    => esc_html__( 'Move item down', 'webberzone-image-optimizer' ),
			'repeater_remove_item'  => esc_html__( 'Remove item', 'webberzone-image-optimizer' ),
			'repeater_new_item'     => esc_html__( 'New Item', 'webberzone-image-optimizer' ),
			'required_label'        => esc_html__( 'Required', 'webberzone-image-optimizer' ),
			/* translators: %s: Search query. */
			'tom_select_no_results' => __( 'No results found for "%s"', 'webberzone-image-optimizer' ),
			'search_placeholder'    => esc_attr__( 'Search settings', 'webberzone-image-optimizer' ),
			'search_no_results'     => esc_html__( 'No settings found. Try a different search term.', 'webberzone-image-optimizer' ),
			'search_clear'          => esc_attr__( 'Clear search', 'webberzone-image-optimizer' ),
			/* translators: %d: Number of settings. */
			'search_results_single' => esc_html__( '%d setting found.', 'webberzone-image-optimizer' ),
			/* translators: %d: Number of settings. */
			'search_results_plural' => esc_html__( '%d settings found.', 'webberzone-image-optimizer' ),
			'search_matches_label'  => esc_html__( 'matching settings', 'webberzone-image-optimizer' ),
		);

		return apply_filters( self::$prefix . '_translation_strings', $strings ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
	}

	/**
	 * Get the admin menus.
	 *
	 * @since 1.0.0
	 *
	 * @return array Admin menus.
	 */
	public function get_menus() {
		$menus = array();

		$menus[] = array(
			'settings_page' => true,
			'type'          => 'submenu',
			'parent_slug'   => 'upload.php',
			'page_title'    => esc_html__( 'WebberZone Image Optimizer Settings', 'webberzone-image-optimizer' ),
			'menu_title'    => esc_html__( 'Image Optimizer', 'webberzone-image-optimizer' ),
			'menu_slug'     => $this->menu_slug,
		);

		return apply_filters( self::$prefix . '_settings_menus', $menus ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
	}

	/**
	 * Raw default values for every setting, keyed by option ID.
	 *
	 * Deliberately contains no translation calls, so it is safe to invoke before `init`.
	 * Values are pre-normalised (checkboxes as 1/0) and the array is intentionally
	 * unfiltered — consumers apply the `wzio_settings_defaults` filter themselves.
	 *
	 * @since 0.10.0
	 *
	 * @return array Raw default values keyed by option ID.
	 */
	public static function get_defaults() {
		return array(
			// General.
			'formats'                     => 'webp',
			'convert_on_upload'           => 1,
			'convert_sizes'               => '',
			'maximum_image_dimension'     => 0,
			'compress_originals'          => 0,
			'keep_original_backups'       => 1,
			'original_jpeg_quality'       => 82,
			'compress_png_originals'      => 0,
			'resize_existing_originals'   => 0,
			'disable_image_scaling'       => 0,
			'min_saving'                  => 5,
			'sidecar_naming'              => 'append',
			'original_metadata'           => 'keep',

			// Quality.
			'quality_webp'                => 82,
			'quality_avif'                => 50,
			'effort_webp'                 => 6,
			'effort_avif'                 => 4,
			'strip_metadata'              => 1,
			'lossless_png'                => 1,
			'png_lossy_quality'           => 95,

			// Delivery.
			'enable_delivery'             => 1,
			'rewrite_content'             => 1,
			'rewrite_template'            => 1,
			'rewrite_buffer'              => 0,
			'rewrite_backgrounds'         => 1,

			// Advanced.
			'batch_size'                  => 10,
			'background_queue'            => 1,
			'lazy_convert'                => 1,
			'exclude_paths'               => '',
			'delete_files_on_uninstall'   => 0,
			'delete_data_on_uninstall'    => 0,
			'delete_backups_on_uninstall' => 0,
		);
	}

	/**
	 * Array containing the settings' sections.
	 *
	 * @since 1.0.0
	 *
	 * @return array Settings sections.
	 */
	public static function get_settings_sections() {
		$settings_sections = array(
			'general'  => esc_html__( 'General', 'webberzone-image-optimizer' ),
			'quality'  => esc_html__( 'Quality', 'webberzone-image-optimizer' ),
			'delivery' => esc_html__( 'Delivery', 'webberzone-image-optimizer' ),
			'advanced' => esc_html__( 'Advanced', 'webberzone-image-optimizer' ),
		);

		return apply_filters( self::$prefix . '_settings_sections', $settings_sections ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
	}

	/**
	 * Array containing the settings' fields.
	 *
	 * @since 1.0.0
	 *
	 * @return array Settings fields.
	 */
	public static function get_registered_settings() {
		$settings = array(
			'general'  => self::settings_general(),
			'quality'  => self::settings_quality(),
			'delivery' => self::settings_delivery(),
			'advanced' => self::settings_advanced(),
		);

		return apply_filters( self::$prefix . '_registered_settings', $settings ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
	}

	/**
	 * General settings.
	 *
	 * @since 1.0.0
	 *
	 * @return array General settings.
	 */
	public static function settings_general() {
		$defaults = self::get_defaults();
		$settings = array(
			'formats'                 => array(
				'id'      => 'formats',
				'name'    => esc_html__( 'Formats to generate', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'AVIF is smaller than WebP but unsupported by a few older browsers. Enable both to serve each browser its smallest option. AVIF costs a few times more CPU than WebP and runs on every image size, so if uploads slow down, turn off Convert new uploads to move the work to the background queue.', 'webberzone-image-optimizer' ),
				'type'    => 'multicheck',
				'default' => $defaults['formats'],
				'options' => self::get_format_options(),
			),
			'convert_on_upload'       => array(
				'id'      => 'convert_on_upload',
				'name'    => esc_html__( 'Convert new uploads', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'Convert as soon as an image is uploaded or its thumbnails are regenerated. Turn this off to convert through the background queue instead, keeping the work out of the upload request.', 'webberzone-image-optimizer' ),
				'type'    => 'checkbox',
				'default' => $defaults['convert_on_upload'],
			),
			'convert_sizes'           => array(
				'id'      => 'convert_sizes',
				'name'    => esc_html__( 'Image sizes to convert', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'Leave every box unchecked to convert all sizes. If you do tick some, include the smallest and the largest: a format is withheld when an edge size is missing.', 'webberzone-image-optimizer' ),
				'type'    => 'multicheck',
				'default' => $defaults['convert_sizes'],
				'options' => self::get_size_options(),
			),
			'maximum_image_dimension' => array(
				'id'      => 'maximum_image_dimension',
				'name'    => esc_html__( 'Maximum image dimension', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'Maximum width or height in pixels for new uploads supported by WordPress scaling. The unscaled upload is kept. Use 1920 for most blogs or 2560 for photography. Leave empty or use 0 to keep the WordPress default. Existing images are unchanged.', 'webberzone-image-optimizer' ),
				'type'    => 'number',
				'default' => 0,
				'min'     => 0,
				'size'    => 'small',
			),
			'disable_image_scaling'   => array(
				'id'      => 'disable_image_scaling',
				'name'    => esc_html__( 'Disable upload scaling', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'Turn off WordPress large-image scaling for new uploads. This takes precedence over Maximum image dimension.', 'webberzone-image-optimizer' ),
				'type'    => 'checkbox',
				'default' => 0,
			),
			'min_saving'              => array(
				'id'      => 'min_saving',
				'name'    => esc_html__( 'Minimum saving (%)', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'Discard an optimized copy unless it is at least this much smaller. Small or already-compressed images often grow when re-encoded.', 'webberzone-image-optimizer' ),
				'type'    => 'number',
				'default' => $defaults['min_saving'],
				'min'     => 0,
				'max'     => 90,
				'size'    => 'small',
			),
			'sidecar_naming'          => array(
				'id'      => 'sidecar_naming',
				'name'    => esc_html__( 'Optimized file naming', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'Append gives photo.jpg.webp and is the safe default. Replace gives photo.webp, which silently overwrites when photo.jpg and photo.png share a folder.', 'webberzone-image-optimizer' ),
				'type'    => 'radio',
				'default' => $defaults['sidecar_naming'],
				'options' => array(
					'append'  => esc_html__( 'Append the new extension (photo.jpg.webp) — safe', 'webberzone-image-optimizer' ),
					'replace' => esc_html__( 'Replace the extension (photo.webp) — can collide', 'webberzone-image-optimizer' ),
				),
			),
			'original_metadata'       => array(
				'id'      => 'original_metadata',
				'name'    => esc_html__( 'Original image metadata', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'Applies to new uploads only and cannot be undone. The plugin does not keep an unsanitized copy of the file. Remove all personal and descriptive metadata also removes embedded captions, credits and copyright. Supported formats: JPEG, PNG and WebP, up to 50 MB; larger images are rejected while removal is on. GIF, AVIF, HEIC and other formats are uploaded unchanged. JPEG motion-photo and HDR extras after the primary image end are removed in both privacy modes. Camera MakerNotes may still contain private data.', 'webberzone-image-optimizer' ),
				'type'    => 'radio',
				'default' => $defaults['original_metadata'],
				'options' => array(
					'keep'     => esc_html__( 'Keep metadata', 'webberzone-image-optimizer' ),
					'location' => esc_html__( 'Remove location data only', 'webberzone-image-optimizer' ),
					'all'      => esc_html__( 'Remove all personal and descriptive metadata', 'webberzone-image-optimizer' ),
				),
			),
		);

		$settings['compress_originals']     = array(
			'id'      => 'compress_originals',
			'name'    => esc_html__( 'Compress original images', 'webberzone-image-optimizer' ),
			'desc'    => esc_html__( 'Recompress served JPEG files before generating modern copies. The unscaled WordPress original is untouched. Avoid enabling this alongside another original-image optimizer.', 'webberzone-image-optimizer' ),
			'type'    => 'checkbox',
			'default' => 0,
		);
		$settings['keep_original_backups']  = array(
			'id'      => 'keep_original_backups',
			'name'    => esc_html__( 'Keep backups of compressed originals', 'webberzone-image-optimizer' ),
			'desc'    => esc_html__( 'Turn this off to save disk space. Files first compressed or resized without a backup cannot be restored by the plugin, even if you turn backups on again. Existing backups are kept.', 'webberzone-image-optimizer' ),
			'type'    => 'checkbox',
			'default' => 1,
		);
		$settings['original_jpeg_quality']  = array(
			'id'      => 'original_jpeg_quality',
			'name'    => esc_html__( 'JPEG quality for originals', 'webberzone-image-optimizer' ),
			'desc'    => esc_html__( 'JPEGs with a detected quality at or below this value are kept. Changes are encoded from the first backup to avoid repeated quality loss.', 'webberzone-image-optimizer' ),
			'type'    => 'number',
			'default' => 82,
			'min'     => 1,
			'max'     => 100,
			'size'    => 'small',
		);
		$capabilities                       = Capabilities::get_originals();
		$settings['compress_png_originals'] = array(
			'id'       => 'compress_png_originals',
			'name'     => esc_html__( 'Compress PNG originals', 'webberzone-image-optimizer' ),
			'desc'     => $capabilities['png']
				? esc_html__( 'Use an available local PNG tool. oxipng is lossless; pngquant reduces the palette and may change colors.', 'webberzone-image-optimizer' )
				: esc_html__( 'Unavailable: install oxipng (lossless, recommended) or pngquant on the server. PHP must be allowed to run it; see the wzio_png_tool_paths filter for custom locations.', 'webberzone-image-optimizer' ),
			'type'     => 'checkbox',
			'default'  => 0,
			'disabled' => ! $capabilities['png'],
		);
		if ( ! $capabilities['png'] ) {
			// Show the effective state rather than a stored value the plugin ignores.
			$settings['compress_png_originals']['value'] = 0;
		}
		if ( ( $capabilities['jpeg'] || $capabilities['png'] ) && (int) \wzio_get_option( 'maximum_image_dimension', 0 ) > 0 && ! \wzio_get_option( 'disable_image_scaling', false ) ) {
			$settings['resize_existing_originals'] = array(
				'id'      => 'resize_existing_originals',
				'name'    => esc_html__( 'Resize existing originals', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'Apply Maximum image dimension to served main files during optimization. Requires Compress original images and a positive maximum dimension. Restoring a backup also restores the previous dimensions. Existing thumbnail files and directly embedded thumbnail URLs stay unchanged.', 'webberzone-image-optimizer' ),
				'type'    => 'checkbox',
				'default' => 0,
			);
		}
		return apply_filters( self::$prefix . '_settings_general', $settings ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
	}

	/**
	 * Quality settings.
	 *
	 * @since 1.0.0
	 *
	 * @return array Quality settings.
	 */
	public static function settings_quality() {
		$defaults = self::get_defaults();
		$settings = array(
			'quality_webp'      => array(
				'id'      => 'quality_webp',
				'name'    => esc_html__( 'WebP quality', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'Between 1 and 100. The default of 82 is visually lossless for most photographs; above 90 mostly adds bytes.', 'webberzone-image-optimizer' ),
				'type'    => 'number',
				'default' => $defaults['quality_webp'],
				'min'     => 1,
				'max'     => 100,
				'size'    => 'small',
			),
			'quality_avif'      => array(
				'id'      => 'quality_avif',
				'name'    => esc_html__( 'AVIF quality', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'Between 1 and 100. Not comparable to WebP: AVIF at 50 looks like WebP at 82 but produces a smaller file.', 'webberzone-image-optimizer' ),
				'type'    => 'number',
				'default' => $defaults['quality_avif'],
				'min'     => 1,
				'max'     => 100,
				'size'    => 'small',
			),
			'effort_webp'       => array(
				'id'      => 'effort_webp',
				'name'    => esc_html__( 'WebP encoder effort', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'Between 0 and 6. Higher spends more CPU for a smaller file at the same quality. Lower it if bulk runs time out.', 'webberzone-image-optimizer' )
					. ( 'gd' === ( Capabilities::get()['formats']['webp'] ?? '' )
						? ' ' . esc_html__( 'This server encodes WebP with GD, which offers no effort control, so this setting has no effect here.', 'webberzone-image-optimizer' )
						: '' ),
				'type'    => 'number',
				'default' => $defaults['effort_webp'],
				'min'     => 0,
				'max'     => 6,
				'size'    => 'small',
			),
			'effort_avif'       => array(
				'id'      => 'effort_avif',
				'name'    => esc_html__( 'AVIF encoder effort', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'Between 0 and 6. The default is the best measured balance; above it files shrink very little for a lot more CPU. The speed this maps to depends on which encoder your server has.', 'webberzone-image-optimizer' ),
				'type'    => 'number',
				'default' => $defaults['effort_avif'],
				'min'     => 0,
				'max'     => 6,
				'size'    => 'small',
			),
			'strip_metadata'    => array(
				'id'      => 'strip_metadata',
				'name'    => esc_html__( 'Strip metadata', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'Remove EXIF, GPS and embedded thumbnails from the optimized WebP and AVIF copies. Color profiles are kept. This is separate from Original image metadata, which edits new uploads before conversion. Strip metadata also applies when optional original compression re-encodes a served JPEG or PNG.', 'webberzone-image-optimizer' ),
				'type'    => 'checkbox',
				'default' => $defaults['strip_metadata'],
			),
			'lossless_png'      => array(
				'id'      => 'lossless_png',
				'name'    => esc_html__( 'Lossless for PNG sources', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'Encode the WebP copy of a PNG source with no quality loss. Right for logos and line art, much larger for photographs saved as PNG. AVIF ignores this, because a lossless AVIF is usually bigger than the PNG it came from.', 'webberzone-image-optimizer' ),
				'type'    => 'checkbox',
				'default' => $defaults['lossless_png'],
			),
			'png_lossy_quality' => array(
				'id'      => 'png_lossy_quality',
				'name'    => esc_html__( 'PNG lossy fallback quality', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'When a lossless WebP copy of a PNG does not reach the minimum saving, try once more as lossy WebP at this quality. PNGs already reduced to a small color palette usually need this. Applies only when Lossless for PNG sources is on. Set to 0 to never encode a PNG lossily; lossy copies made earlier stay until you re-optimize.', 'webberzone-image-optimizer' ),
				'type'    => 'number',
				'default' => $defaults['png_lossy_quality'],
				'min'     => 0,
				'max'     => 100,
				'size'    => 'small',
			),
		);

		return apply_filters( self::$prefix . '_settings_quality', $settings ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
	}

	/**
	 * Delivery settings.
	 *
	 * @since 1.0.0
	 *
	 * @return array Delivery settings.
	 */
	public static function settings_delivery() {
		$defaults = self::get_defaults();
		$settings = array(
			'enable_delivery'     => array(
				'id'      => 'enable_delivery',
				'name'    => esc_html__( 'Serve optimized images', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'Wrap images in a picture element so the browser picks the format. The server never varies its response, so this is safe behind caches and CDNs.', 'webberzone-image-optimizer' ),
				'type'    => 'checkbox',
				'default' => $defaults['enable_delivery'],
			),
			'rewrite_content'     => array(
				'id'      => 'rewrite_content',
				'name'    => esc_html__( 'Post content images', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'Rewrite images embedded in post and page content.', 'webberzone-image-optimizer' ),
				'type'    => 'checkbox',
				'default' => $defaults['rewrite_content'],
			),
			'rewrite_template'    => array(
				'id'      => 'rewrite_template',
				'name'    => esc_html__( 'Theme and block images', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'Rewrite featured images, galleries and anything rendered through the WordPress image functions.', 'webberzone-image-optimizer' ),
				'type'    => 'checkbox',
				'default' => $defaults['rewrite_template'],
			),
			'rewrite_backgrounds' => array(
				'id'      => 'rewrite_backgrounds',
				'name'    => esc_html__( 'Block background images', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'Add an image-set() alternative to background images set in block styles, such as Group and Cover blocks, so the browser picks the format. Browsers without image-set() support keep the original.', 'webberzone-image-optimizer' ),
				'type'    => 'checkbox',
				'default' => $defaults['rewrite_backgrounds'],
			),
			'rewrite_buffer'      => array(
				'id'       => 'rewrite_buffer',
				'name'     => esc_html__( 'Whole page (buffered)', 'webberzone-image-optimizer' ),
				'desc'     => \WebberZone\Image_Optimizer\Frontend\Rewriter::has_template_enhancement_buffer()
					? esc_html__( 'Rewrite the whole page to catch images printed directly by a page builder or hard-coded template. Costs a little memory per request, so leave it off unless the options above are missing images.', 'webberzone-image-optimizer' )
					: esc_html__( 'Requires WordPress 6.9 or later.', 'webberzone-image-optimizer' ),
				'type'     => 'checkbox',
				'default'  => $defaults['rewrite_buffer'],
				'disabled' => ! \WebberZone\Image_Optimizer\Frontend\Rewriter::has_template_enhancement_buffer(),
			),
			'server_rules'        => array(
				'id'   => 'server_rules',
				'name' => esc_html__( 'CSS background images', 'webberzone-image-optimizer' ),
				'desc' => Server_Rules::get_settings_description(),
				'type' => 'descriptive_text',
			),
		);

		return apply_filters( self::$prefix . '_settings_delivery', $settings ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
	}

	/**
	 * Advanced settings.
	 *
	 * @since 1.0.0
	 *
	 * @return array Advanced settings.
	 */
	public static function settings_advanced() {
		$defaults = self::get_defaults();
		$settings = array(
			'batch_size'                  => array(
				'id'      => 'batch_size',
				'name'    => esc_html__( 'Images per batch', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'Attachments per bulk step. Lower this if bulk runs time out.', 'webberzone-image-optimizer' ),
				'type'    => 'number',
				'default' => $defaults['batch_size'],
				'min'     => 1,
				'max'     => 200,
				'size'    => 'small',
			),
			'background_queue'            => array(
				'id'      => 'background_queue',
				'name'    => esc_html__( 'Process the queue in the background', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'Keep working through the queue on a schedule even when the bulk screen is closed.', 'webberzone-image-optimizer' ),
				'type'    => 'checkbox',
				'default' => $defaults['background_queue'],
			),
			'lazy_convert'                => array(
				'id'      => 'lazy_convert',
				'name'    => esc_html__( 'Queue images on first view', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'Queue an unconverted image the first time a page references it, serving the original meanwhile. Nothing is ever encoded during a page render.', 'webberzone-image-optimizer' ),
				'type'    => 'checkbox',
				'default' => $defaults['lazy_convert'],
			),
			'exclude_paths'               => array(
				'id'      => 'exclude_paths',
				'name'    => esc_html__( 'Exclude paths', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'One fragment per line, for example 2019/07 or /logos/. Matching paths inside the uploads folder are left alone.', 'webberzone-image-optimizer' ),
				'type'    => 'textarea',
				'default' => $defaults['exclude_paths'],
			),
			'delete_files_on_uninstall'   => array(
				'id'      => 'delete_files_on_uninstall',
				'name'    => esc_html__( 'Delete optimized files on uninstall', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'Remove every generated WebP and AVIF file when the plugin is deleted. Compressed original images are left as they are.', 'webberzone-image-optimizer' ),
				'type'    => 'checkbox',
				'default' => $defaults['delete_files_on_uninstall'],
			),
			'delete_data_on_uninstall'    => array(
				'id'      => 'delete_data_on_uninstall',
				'name'    => esc_html__( 'Delete settings and records on uninstall', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'Remove the settings, queue table and per-image records when the plugin is deleted. Restore records for original backups are kept while the backups exist.', 'webberzone-image-optimizer' ),
				'type'    => 'checkbox',
				'default' => $defaults['delete_data_on_uninstall'],
			),
			'delete_backups_on_uninstall' => array(
				'id'      => 'delete_backups_on_uninstall',
				'name'    => esc_html__( 'Delete original backups on uninstall', 'webberzone-image-optimizer' ),
				'desc'    => esc_html__( 'Permanently delete the backup folder and its restore records when the plugin is deleted. Uninstalling never restores images, so the untouched originals of compressed images are lost for good. Restore any you want back first. Default: off.', 'webberzone-image-optimizer' ),
				'type'    => 'checkbox',
				'default' => $defaults['delete_backups_on_uninstall'],
			),
		);

		return apply_filters( self::$prefix . '_settings_advanced', $settings ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
	}

	/**
	 * Get the selectable target formats, flagging any this server cannot encode.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string> Format slug to label.
	 */
	public static function get_format_options(): array {
		$labels = array(
			'webp' => esc_html__( 'WebP', 'webberzone-image-optimizer' ),
			'avif' => esc_html__( 'AVIF', 'webberzone-image-optimizer' ),
		);

		$options = array();

		foreach ( $labels as $format => $label ) {
			if ( ! Capabilities::supports( $format ) ) {
				/* translators: %s: image format name. */
				$label = sprintf( esc_html__( '%s (not available on this server)', 'webberzone-image-optimizer' ), $label );
			}

			$options[ $format ] = $label;
		}

		return $options;
	}

	/**
	 * Get the registered image sizes as checkbox options.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string> Size name to label.
	 */
	public static function get_size_options(): array {
		$options = array();

		foreach ( get_intermediate_image_sizes() as $size ) {
			$options[ $size ] = $size;
		}

		ksort( $options );

		return $options;
	}

	/**
	 * Modify settings on save.
	 *
	 * @since 1.0.0
	 *
	 * @param  array $settings Settings array.
	 * @return array Modified settings array.
	 */
	public function change_settings_on_save( $settings ) {
		foreach ( array( 'compress_originals', 'keep_original_backups', 'compress_png_originals', 'resize_existing_originals' ) as $key ) {
			if ( array_key_exists( $key, $settings ) ) {
				$settings[ $key ] = empty( $settings[ $key ] ) ? 0 : 1;
			}
		}
		if ( array_key_exists( 'original_jpeg_quality', $settings ) ) {
			$settings['original_jpeg_quality'] = is_scalar( $settings['original_jpeg_quality'] ) ? max( 1, min( 100, absint( $settings['original_jpeg_quality'] ) ) ) : 82;
		}

		if ( array_key_exists( 'maximum_image_dimension', $settings ) ) {
			$settings['maximum_image_dimension'] = is_scalar( $settings['maximum_image_dimension'] ) ? absint( $settings['maximum_image_dimension'] ) : 0;
		}
		if ( array_key_exists( 'disable_image_scaling', $settings ) ) {
			$settings['disable_image_scaling'] = empty( $settings['disable_image_scaling'] ) ? 0 : 1;
		}

		// A format the server cannot encode would queue work that always fails.
		if ( ! empty( $settings['formats'] ) ) {
			$requested = wp_parse_list( $settings['formats'] );
			$supported = array_intersect( $requested, Capabilities::get_supported_formats() );

			$settings['formats'] = implode( ',', $supported );
		}

		return $settings;
	}

	/**
	 * Retry skipped PNG copies when the PNG encoding settings change.
	 *
	 * @since 1.1.1
	 *
	 * @param mixed $old_value Previous settings.
	 * @param mixed $value     New settings.
	 * @return void
	 */
	public function maybe_requeue_png_skips( $old_value, $value ): void {
		$old_value = is_array( $old_value ) ? $old_value : array();
		$value     = is_array( $value ) ? $value : array();

		foreach ( array( 'lossless_png', 'png_lossy_quality' ) as $key ) {
			if ( (string) ( $old_value[ $key ] ?? '' ) !== (string) ( $value[ $key ] ?? '' ) ) {
				Options_API::flush_cache();
				Scanner::requeue_png_skips( true );
				return;
			}
		}
	}

	/**
	 * Get the help sidebar.
	 *
	 * @since 1.0.0
	 *
	 * @return string Help sidebar content.
	 */
	public function get_help_sidebar() {
		$help_sidebar =
		'<p><strong>' . esc_html__( 'For more information:', 'webberzone-image-optimizer' ) . '</strong></p>' .
		'<p><a href="https://webberzone.com/plugins/webberzone-image-optimizer/" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Plugin Homepage', 'webberzone-image-optimizer' ) . '</a></p>' .
		'<p><a href="https://webberzone.com/support/" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Support', 'webberzone-image-optimizer' ) . '</a></p>';

		return apply_filters( self::$prefix . '_settings_help_sidebar', $help_sidebar ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
	}

	/**
	 * Get the help tabs.
	 *
	 * @since 1.0.0
	 *
	 * @return array Help tabs.
	 */
	public function get_help_tabs() {
		$help_tabs = array(
			array(
				'id'      => 'wzio-settings-general',
				'title'   => esc_html__( 'General', 'webberzone-image-optimizer' ),
				'content' =>
				'<p>' . esc_html__( 'Originals are changed only by original compression, which keeps a backup by default, or by the Original image metadata setting, which edits new uploads permanently. Each converted copy is written alongside the original with the new extension appended, so photo.jpg gains photo.jpg.webp.', 'webberzone-image-optimizer' ) . '</p>' .
				'<p>' . esc_html__( 'Turning the plugin off, or deactivating it, immediately returns your site to serving the original files.', 'webberzone-image-optimizer' ) . '</p>',
			),
			array(
				'id'      => 'wzio-settings-bulk',
				'title'   => esc_html__( 'Bulk conversion', 'webberzone-image-optimizer' ),
				'content' =>
							'<p>' . esc_html__( 'Existing images are converted from the Bulk Optimize screen under the Media menu. The run is resumable: you can close the page and come back, and nothing is converted twice.', 'webberzone-image-optimizer' ) . '</p>',
			),
		);

		return apply_filters( self::$prefix . '_settings_help_tabs', $help_tabs ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
	}

	/**
	 * Get the admin footer text.
	 *
	 * @since 1.0.0
	 *
	 * @return string Admin footer text.
	 */
	public function get_admin_footer_text() {
		return sprintf(
		/* translators: 1: Plugin homepage link, 2: GitHub repository link */
			__( 'Thank you for using <a href="%1$s" target="_blank" rel="noopener noreferrer">WebberZone Image Optimizer</a>! Please <a href="%2$s" target="_blank" rel="noopener noreferrer">star us</a> on GitHub', 'webberzone-image-optimizer' ),
			'https://webberzone.com/plugins/webberzone-image-optimizer/',
			'https://github.com/WebberZone/webberzone-image-optimizer'
		);
	}

	/**
	 * Add plugin action links.
	 *
	 * @since 1.0.0
	 *
	 * @param  array $links Array of links.
	 * @return array Modified array of links.
	 */
	public function plugin_actions_links( $links ) {
		return array_merge(
			array(
				'settings' => '<a href="' . admin_url( 'upload.php?page=' . $this->menu_slug ) . '">' . esc_html__( 'Settings', 'webberzone-image-optimizer' ) . '</a>',
				'bulk'     => '<a href="' . admin_url( 'upload.php?page=wzio-bulk' ) . '">' . esc_html__( 'Bulk Optimize', 'webberzone-image-optimizer' ) . '</a>',
			),
			$links
		);
	}

	/**
	 * Add plugin row meta.
	 *
	 * @since 1.0.0
	 *
	 * @param  array  $links Array of links.
	 * @param  string $file  Plugin file.
	 * @return array Modified array of links.
	 */
	public function plugin_row_meta( $links, $file ) {
		if ( false !== strpos( $file, 'webberzone-image-optimizer.php' ) ) {
			$new_links = array(
				'support' => '<a href="https://webberzone.com/support/" target="_blank">' . esc_html__( 'Support', 'webberzone-image-optimizer' ) . '</a>',
				'donate'  => '<a href="https://webberzone.com/go/donate-wz" target="_blank">' . esc_html__( 'Donate', 'webberzone-image-optimizer' ) . '</a>',
			);

			$links = array_merge( $links, $new_links );
		}

		return $links;
	}
}
