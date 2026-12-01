<?php
/**
 * Admin settings page + product option.
 */

defined( 'ABSPATH' ) || exit;

class DZCOD_Admin {

	const PAGE = 'dzcod';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_post' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );

		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'product_option' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save_product_option' ) );
	}

	public static function tabs() {
		return array(
			'general'  => __( 'General', 'bytecraftdz-cash-on-delivery' ),
			'fields'   => __( 'Form fields', 'bytecraftdz-cash-on-delivery' ),
			'texts'    => __( 'Texts', 'bytecraftdz-cash-on-delivery' ),
			'shipping' => __( 'Shipping', 'bytecraftdz-cash-on-delivery' ),
			'communes' => __( 'Communes', 'bytecraftdz-cash-on-delivery' ),
			'style'    => __( 'Style', 'bytecraftdz-cash-on-delivery' ),
			'security' => __( 'Anti-spam', 'bytecraftdz-cash-on-delivery' ),
			'leads'    => __( 'Abandoned orders', 'bytecraftdz-cash-on-delivery' ),
			'courier'  => __( 'Courier API', 'bytecraftdz-cash-on-delivery' ),
			'sheets'   => __( 'Google Sheets', 'bytecraftdz-cash-on-delivery' ),
			'tools'    => __( 'Import / Export', 'bytecraftdz-cash-on-delivery' ),
		);
	}

	/** Settings sections saved from the tabs and kept in imports. */
	const SECTIONS = array( 'general', 'fields', 'texts', 'shipping', 'style', 'security', 'leads', 'courier', 'sheets' );

	private static function tab_leads( $s ) {
		DZCOD_Leads::admin_tab( $s );
	}

	private static function tab_courier( $s ) {
		DZCOD_Courier::admin_tab( $s );
	}

	private static function tab_sheets( $s ) {
		DZCOD_Sheets::admin_tab( $s );
	}

	/** Shared row/field helpers for the tabs printed by other classes. */
	public static function field( $type, $section, $key, $value, $extra = null ) {
		switch ( $type ) {
			case 'checkbox':
				return self::checkbox( $section, $key, $value, (string) $extra );
			case 'number':
				return self::number( $section, $key, $value, $extra ? $extra : 'min="0"' );
			case 'select':
				return self::select( $section, $key, $value, (array) $extra );
			case 'textarea':
				return self::textarea( $section, $key, $value, 4, 'large-text code' );
			case 'password':
				return self::text( $section, $key, $value, 'regular-text', 'password', 'autocomplete="off"' );
			default:
				return self::text( $section, $key, $value, 'large-text' );
		}
	}

	public static function print_row( $label, $html, $desc = '' ) {
		self::row( $label, $html, $desc );
	}

	public static function menu() {
		add_menu_page(
			__( 'ByteCraftDZ Cash on Delivery for WooCommerce', 'bytecraftdz-cash-on-delivery' ),
			__( 'ByteCraftDZ COD', 'bytecraftdz-cash-on-delivery' ),
			'manage_woocommerce',
			self::PAGE,
			array( __CLASS__, 'page' ),
			'dashicons-cart',
			56
		);
	}

	public static function assets( $hook ) {
		if ( 'toplevel_page_' . self::PAGE !== $hook ) {
			return;
		}
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_style( 'dzcod-admin', DZCOD_URL . 'assets/css/dzcod-admin.css', array(), DZCOD_VERSION );
		wp_enqueue_script( 'dzcod-admin', DZCOD_URL . 'assets/js/dzcod-admin.js', array( 'jquery', 'jquery-ui-sortable', 'wp-color-picker' ), DZCOD_VERSION, true );
	}

	private static function current_tab() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'general'; // phpcs:ignore WordPress.Security.NonceVerification
		return array_key_exists( $tab, self::tabs() ) ? $tab : 'general';
	}

	// ---------------------------------------------------------------------
	// Saving
	// ---------------------------------------------------------------------

	public static function handle_post() {
		if ( empty( $_POST['dzcod_action'] ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		check_admin_referer( 'dzcod_settings' );

		$action = sanitize_key( wp_unslash( $_POST['dzcod_action'] ) );
		$tab    = self::current_tab();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized recursively by clean_deep(), then per setting in sanitize_section().
		$input  = isset( $_POST['dzcod'] ) && is_array( $_POST['dzcod'] ) ? self::clean_deep( wp_unslash( $_POST['dzcod'] ) ) : array();
		$saved  = DZCOD_Settings::raw();
		$notice = 'saved';

		switch ( $action ) {
			case 'save':
				if ( 'communes' === $tab ) {
					$text = isset( $_POST['dzcod_communes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['dzcod_communes'] ) ) : '';
					update_option( DZCOD_Settings::COMMUNES_OPTION, DZCOD_Settings::parse_communes( $text ), false );
					break;
				}
				if ( in_array( $tab, self::SECTIONS, true ) ) {
					$saved[ $tab ] = self::sanitize_section( $tab, isset( $input[ $tab ] ) ? $input[ $tab ] : array() );
					update_option( DZCOD_Settings::OPTION, $saved );
				}
				break;

			case 'import':
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON text: every decoded value is sanitized right below.
				$json = isset( $_POST['dzcod_import'] ) && is_string( $_POST['dzcod_import'] ) ? json_decode( wp_unslash( $_POST['dzcod_import'] ), true ) : null;
				$json = is_array( $json ) ? self::clean_deep( $json ) : null;
				if ( ! is_array( $json ) || ! isset( $json['settings'] ) || ! is_array( $json['settings'] ) ) {
					$notice = 'import_error';
					break;
				}
				$clean = array();
				foreach ( self::SECTIONS as $section ) {
					if ( isset( $json['settings'][ $section ] ) && is_array( $json['settings'][ $section ] ) ) {
						$clean[ $section ] = self::sanitize_section( $section, $json['settings'][ $section ], true );
					}
				}
				// Exports have no credentials: keep the ones already saved.
				foreach ( self::SECRET_KEYS as $section => $keys ) {
					foreach ( $keys as $key ) {
						if ( isset( $saved[ $section ][ $key ] ) && '' !== $saved[ $section ][ $key ] && ( ! isset( $clean[ $section ][ $key ] ) || '' === $clean[ $section ][ $key ] ) ) {
							$clean[ $section ]         = isset( $clean[ $section ] ) ? $clean[ $section ] : $saved[ $section ];
							$clean[ $section ][ $key ] = $saved[ $section ][ $key ];
						}
					}
				}
				update_option( DZCOD_Settings::OPTION, $clean );
				if ( isset( $json['communes'] ) && is_array( $json['communes'] ) ) {
					$text = '';
					foreach ( $json['communes'] as $code => $names ) {
						foreach ( (array) $names as $name ) {
							$text .= absint( $code ) . ',' . sanitize_text_field( (string) $name ) . "\n";
						}
					}
					update_option( DZCOD_Settings::COMMUNES_OPTION, DZCOD_Settings::parse_communes( $text ), false );
				}
				$notice = 'imported';
				break;

			case 'reset':
				delete_option( DZCOD_Settings::OPTION );
				$notice = 'reset';
				break;
		}

		DZCOD_Settings::flush_cache();
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'tab' => $tab, 'dzcod_notice' => $notice ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Recursively sanitize submitted / imported settings.
	 *
	 * Keys become plain text, the success message keeps basic HTML (wp_kses_post),
	 * every other value is sanitized as plain (multi-line) text. Each setting is
	 * then validated with its own rule in sanitize_section().
	 *
	 * @param mixed  $value Raw value.
	 * @param string $key   Key of the value.
	 * @return mixed
	 */
	private static function clean_deep( $value, $key = '' ) {
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $k => $v ) {
				$k         = sanitize_text_field( (string) $k );
				$out[ $k ] = self::clean_deep( $v, $k );
			}
			return $out;
		}
		if ( null === $value ) {
			return null;
		}
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		if ( 'success_message' === $key ) {
			return wp_kses_post( (string) $value );
		}
		return sanitize_textarea_field( (string) $value );
	}

	/**
	 * @param string $section  Section key.
	 * @param array  $in       Raw input.
	 * @param bool   $imported Checkbox values are explicit (0/1) in imports.
	 */
	private static function sanitize_section( $section, $in, $imported = false ) {
		$defaults = DZCOD_Settings::defaults()[ $section ];
		$in       = (array) $in;

		if ( 'fields' === $section ) {
			return self::sanitize_fields( $in );
		}

		$out   = array();
		$boxes = isset( DZCOD_Settings::CHECKBOXES[ $section ] ) ? DZCOD_Settings::CHECKBOXES[ $section ] : array();

		foreach ( $defaults as $key => $default ) {
			$v = isset( $in[ $key ] ) ? $in[ $key ] : null;

			if ( in_array( $key, $boxes, true ) ) {
				$out[ $key ] = empty( $v ) ? 0 : 1;
			} elseif ( 'companies' === $key ) {
				$out[ $key ] = self::sanitize_companies( is_array( $v ) ? $v : array() );
			} elseif ( 'default_company' === $key ) {
				$out[ $key ] = sanitize_key( (string) $v );
			} elseif ( 'rates' === $key ) {
				$out[ $key ] = self::sanitize_rates( is_array( $v ) ? $v : array() );
			} elseif ( is_int( $default ) || is_float( $default ) ) {
				$out[ $key ] = is_numeric( $v ) ? max( 0, 0 + $v ) : $default;
			} elseif ( null === $v ) {
				$out[ $key ] = $default;
			} elseif ( 'success_message' === $key ) {
				$out[ $key ] = wp_kses_post( (string) $v );
			} elseif ( in_array( $key, array( 'redirect_url', 'webhook_url', 'ecotrack_url' ), true ) ) {
				$out[ $key ] = esc_url_raw( (string) $v );
			} elseif ( in_array( $key, DZCOD_Settings::COLORS, true ) ) {
				$out[ $key ] = (string) sanitize_hex_color( (string) $v );
			} elseif ( in_array( $key, DZCOD_Settings::TEXTAREAS, true ) ) {
				$out[ $key ] = sanitize_textarea_field( (string) $v );
			} else {
				$out[ $key ] = sanitize_text_field( (string) $v );
			}
		}

		// Enumerated values.
		$enums = array(
			'general' => array(
				'placement'       => array( 'before_cart', 'after_cart', 'after_summary', 'atc_form', 'shortcode' ),
				'variation_style' => array( 'buttons', 'select' ),
				'cart_after_add'  => array( 'stay', 'cart' ),
				'wilaya_set'      => array( '69', '58' ),
				'wilaya_lang'     => array( 'ar', 'fr', 'both' ),
				'order_status'    => array( 'processing', 'on-hold', 'pending' ),
				'after_submit'    => array( 'thankyou', 'message', 'redirect' ),
			),
			'shipping' => array( 'default_type' => array( 'home', 'desk' ) ),
			'security' => array( 'duplicate_action' => array( 'flag', 'block' ) ),
			'courier'  => array(
				'provider'        => array_merge( array( '' ), array_keys( DZCOD_Courier::providers() ) ),
				'auto_send'       => array( '', 'processing', 'on-hold', 'completed' ),
				'delivered_status' => array( 'completed', 'processing', 'on-hold' ),
				'returned_status' => array( 'failed', 'cancelled' ),
			),
			'style'    => array(
				'direction'        => array( 'rtl', 'ltr', 'auto' ),
				'label_mode'       => array( 'above', 'hidden' ),
				'button_animation' => array( 'none', 'shake', 'pulse', 'bounce' ),
			),
		);
		if ( isset( $enums[ $section ] ) ) {
			foreach ( $enums[ $section ] as $key => $allowed ) {
				if ( ! in_array( $out[ $key ], $allowed, true ) ) {
					$out[ $key ] = $defaults[ $key ];
				}
			}
		}

		return $out;
	}

	/** Wilayas delivered (active flags only). */
	private static function sanitize_rates( $in ) {
		$out = array();
		foreach ( DZCOD_Settings::wilayas() as $code => $w ) {
			$out[ $code ] = array( 'active' => empty( $in[ $code ]['active'] ) ? 0 : 1 );
		}
		return $out;
	}

	/** Delivery companies and their price tables. */
	private static function sanitize_companies( $in ) {
		$out = array();
		foreach ( (array) $in as $key => $c ) {
			$c    = (array) $c;
			$name = isset( $c['name'] ) ? sanitize_text_field( $c['name'] ) : '';
			if ( '' === $name || ! empty( $c['delete'] ) ) {
				continue;
			}
			$key   = 'new' === $key ? 'c' . substr( md5( $name . microtime() ), 0, 8 ) : sanitize_key( $key );
			$rates = array();
			foreach ( DZCOD_Settings::all_wilayas() as $code => $w ) {
				$r              = isset( $c['rates'][ $code ] ) ? (array) $c['rates'][ $code ] : array();
				$rates[ $code ] = array(
					'home' => isset( $r['home'] ) && is_numeric( $r['home'] ) ? max( 0, 0 + $r['home'] ) : '',
					'desk' => isset( $r['desk'] ) && is_numeric( $r['desk'] ) ? max( 0, 0 + $r['desk'] ) : '',
				);
			}
			if ( ! empty( $c['paste'] ) ) {
				$rates = array_replace( $rates, DZCOD_Settings::parse_price_table( $c['paste'] ) );
			}
			$out[ $key ] = array(
				'name'     => $name,
				'rates'    => $rates,
				'communes' => DZCOD_Settings::parse_commune_prices( isset( $c['commune_prices'] ) ? $c['commune_prices'] : '' ),
			);
		}
		return $out;
	}

	private static function sanitize_fields( $in ) {
		$defaults = DZCOD_Settings::defaults()['fields'];
		$out      = array();

		foreach ( $in as $key => $f ) {
			$key = sanitize_key( $key );
			$f   = (array) $f;

			$is_custom = 0 === strpos( $key, 'custom_' );
			if ( ! $is_custom && ! isset( $defaults[ $key ] ) ) {
				continue;
			}

			$field = array(
				'enabled'     => empty( $f['enabled'] ) ? 0 : 1,
				'required'    => empty( $f['required'] ) ? 0 : 1,
				'label'       => isset( $f['label'] ) ? sanitize_text_field( $f['label'] ) : '',
				'placeholder' => isset( $f['placeholder'] ) ? sanitize_text_field( $f['placeholder'] ) : '',
				'width'       => isset( $f['width'] ) && 'half' === $f['width'] ? 'half' : 'full',
			);

			if ( $is_custom ) {
				$field['custom']  = 1;
				$field['type']    = isset( $f['type'] ) && in_array( $f['type'], DZCOD_Settings::CUSTOM_TYPES, true ) ? $f['type'] : 'text';
				$field['options'] = isset( $f['options'] ) ? sanitize_textarea_field( $f['options'] ) : '';
				if ( '' === $field['label'] ) {
					continue; // Drop empty custom rows.
				}
			}

			if ( 'phone' === $key ) {
				$field['enabled']  = 1;
				$field['required'] = 1;
			}
			$out[ $key ] = $field;
		}
		return $out;
	}

	// ---------------------------------------------------------------------
	// Page
	// ---------------------------------------------------------------------

	public static function page() {
		$tab = self::current_tab();
		$s   = DZCOD_Settings::get();
		?>
		<div class="wrap dzcod-admin">
			<h1><?php esc_html_e( 'ByteCraftDZ Cash on Delivery for WooCommerce', 'bytecraftdz-cash-on-delivery' ); ?></h1>
			<?php self::brand_panel(); ?>
			<?php self::notice(); ?>

			<nav class="nav-tab-wrapper">
				<?php foreach ( self::tabs() as $key => $label ) : ?>
					<a class="nav-tab <?php echo esc_attr( $tab === $key ? 'nav-tab-active' : '' ); ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE . '&tab=' . $key ) ); ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE . '&tab=' . $tab ) ); ?>" class="dzcod-settings-form">
				<?php wp_nonce_field( 'dzcod_settings' ); ?>
				<?php call_user_func( array( __CLASS__, 'tab_' . $tab ), $s ); ?>
				<?php if ( 'tools' !== $tab ) : ?>
					<p class="submit"><button type="submit" name="dzcod_action" value="save" class="button button-primary"><?php esc_html_e( 'Save changes', 'bytecraftdz-cash-on-delivery' ); ?></button></p>
				<?php endif; ?>
			</form>
		</div>
		<?php
	}

	/** ByteCraftDZ links, shown on this plugin's settings page only. */
	const LINKS = array(
		'facebook'  => 'https://www.facebook.com/bytecraftdz',
		'messenger' => 'https://m.me/bytecraftdz',
		'youtube'   => 'https://www.youtube.com/@bytecraftdz',
		'tiktok'    => 'https://www.tiktok.com/@bytecraftdz',
		'website'   => 'https://bytecraftdz.freedev.app/',
		'hanuti'    => 'https://bytecraftdz.freedev.app/apps/hanuti/',
	);

	private static function brand_panel() {
		$link = function ( $url, $label, $icon, $class = 'button' ) {
			if ( '' === $url ) {
				return;
			}
			echo '<a class="' . esc_attr( $class ) . '" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">';
			if ( $icon ) {
				echo '<span class="dashicons ' . esc_attr( $icon ) . '" aria-hidden="true"></span> ';
			}
			echo esc_html( $label ) . '</a>';
		};
		?>
		<div class="dzcod-brand">
			<img class="dzcod-brand-logo" src="<?php echo esc_url( DZCOD_URL . 'assets/img/bytecraftdz-logo.svg' ); ?>" width="48" height="48" alt="ByteCraftDZ">
			<div class="dzcod-brand-text">
				<strong><?php esc_html_e( 'Made by ByteCraftDZ', 'bytecraftdz-cash-on-delivery' ); ?></strong>
				<span><?php esc_html_e( 'A question, an idea or a problem? Write to us, we answer on Facebook.', 'bytecraftdz-cash-on-delivery' ); ?></span>
			</div>
			<div class="dzcod-brand-links">
				<?php
				$link( self::LINKS['facebook'], __( 'Like our Facebook page', 'bytecraftdz-cash-on-delivery' ), 'dashicons-facebook', 'button button-primary' );
				$link( self::LINKS['messenger'], __( 'Contact us', 'bytecraftdz-cash-on-delivery' ), 'dashicons-format-chat' );
				$link( self::LINKS['youtube'], __( 'YouTube tutorials', 'bytecraftdz-cash-on-delivery' ), 'dashicons-youtube' );
				$link( self::LINKS['tiktok'], 'TikTok', 'dashicons-video-alt3' );
				$link( self::LINKS['website'], __( 'Our website', 'bytecraftdz-cash-on-delivery' ), 'dashicons-admin-site-alt3' );
				?>
			</div>
			<div class="dzcod-hanuti">
				<span class="dashicons dashicons-store" aria-hidden="true"></span>
				<div class="dzcod-hanuti-text">
					<strong><?php esc_html_e( 'Do you also run a shop? Try Hanuti', 'bytecraftdz-cash-on-delivery' ); ?></strong>
					<span><?php esc_html_e( 'Our point of sale software for Algerian shops: till, stock, customer credit, suppliers and reports. Arabic and French, works without internet on Windows.', 'bytecraftdz-cash-on-delivery' ); ?></span>
				</div>
				<?php $link( self::LINKS['hanuti'], __( 'Free 30-day trial', 'bytecraftdz-cash-on-delivery' ), '' ); ?>
			</div>
		</div>
		<?php
	}

	private static function notice() {
		$n = isset( $_GET['dzcod_notice'] ) ? sanitize_key( wp_unslash( $_GET['dzcod_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$messages = array(
			'saved'        => array( 'success', __( 'Settings saved.', 'bytecraftdz-cash-on-delivery' ) ),
			'imported'     => array( 'success', __( 'Settings imported.', 'bytecraftdz-cash-on-delivery' ) ),
			'reset'        => array( 'success', __( 'Settings reset to defaults.', 'bytecraftdz-cash-on-delivery' ) ),
			'import_error' => array( 'error', __( 'Invalid import data.', 'bytecraftdz-cash-on-delivery' ) ),
		);
		if ( isset( $messages[ $n ] ) ) {
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $messages[ $n ][0] ), esc_html( $messages[ $n ][1] ) );
		}
	}

	// --- Field helpers ---------------------------------------------------

	private static function name( $section, $key ) {
		return 'dzcod[' . $section . '][' . $key . ']';
	}

	/** Tags and attributes allowed in the settings controls printed by row(). */
	private static function allowed_html() {
		$attrs = array(
			'type'               => true,
			'name'               => true,
			'value'              => true,
			'class'              => true,
			'id'                 => true,
			'checked'            => true,
			'selected'           => true,
			'disabled'           => true,
			'readonly'           => true,
			'min'                => true,
			'max'                => true,
			'step'               => true,
			'placeholder'        => true,
			'rows'               => true,
			'list'               => true,
			'dir'                => true,
			'data-alpha-enabled' => true,
		);
		return array(
			'input'    => $attrs,
			'select'   => $attrs,
			'option'   => $attrs,
			'textarea' => $attrs,
			'label'    => array(
				'for'   => true,
				'class' => true,
			),
			'span'     => array( 'class' => true ),
			'br'       => array(),
			'code'     => array(),
			'strong'   => array(),
		);
	}

	private static function row( $label, $html, $desc = '' ) {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . wp_kses( $html, self::allowed_html() );
		if ( $desc ) {
			echo '<p class="description">' . wp_kses_post( $desc ) . '</p>';
		}
		echo '</td></tr>';
	}

	private static function checkbox( $section, $key, $value, $label ) {
		return '<label><input type="hidden" name="' . esc_attr( self::name( $section, $key ) ) . '" value="0"><input type="checkbox" name="' . esc_attr( self::name( $section, $key ) ) . '" value="1"' . checked( $value, 1, false ) . '> ' . esc_html( $label ) . '</label>';
	}

	private static function text( $section, $key, $value, $class = 'regular-text', $type = 'text', $extra = '' ) {
		return '<input type="' . esc_attr( $type ) . '" class="' . esc_attr( $class ) . '" name="' . esc_attr( self::name( $section, $key ) ) . '" value="' . esc_attr( $value ) . '" ' . $extra . '>';
	}

	private static function number( $section, $key, $value, $extra = 'min="0" step="any"' ) {
		return self::text( $section, $key, $value, 'small-text', 'number', $extra );
	}

	private static function color( $section, $key, $value ) {
		return self::text( $section, $key, $value, 'dzcod-color', 'text', 'data-alpha-enabled="false"' );
	}

	private static function select( $section, $key, $value, $options ) {
		$html = '<select name="' . esc_attr( self::name( $section, $key ) ) . '">';
		foreach ( $options as $k => $label ) {
			$html .= '<option value="' . esc_attr( $k ) . '"' . selected( $value, $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $html . '</select>';
	}

	private static function textarea( $section, $key, $value, $rows = 4, $class = 'large-text' ) {
		return '<textarea class="' . esc_attr( $class ) . '" rows="' . absint( $rows ) . '" name="' . esc_attr( self::name( $section, $key ) ) . '">' . esc_textarea( $value ) . '</textarea>';
	}

	// --- Tabs --------------------------------------------------------------

	private static function tab_general( $s ) {
		$g = $s['general'];
		echo '<table class="form-table">';
		self::row( __( 'Enable form', 'bytecraftdz-cash-on-delivery' ), self::checkbox( 'general', 'enabled', $g['enabled'], __( 'Show the COD form on product pages', 'bytecraftdz-cash-on-delivery' ) ) );
		self::row(
			__( 'Placement', 'bytecraftdz-cash-on-delivery' ),
			self::select(
				'general',
				'placement',
				$g['placement'],
				array(
					'before_cart'   => __( 'Product summary - before the add to cart button', 'bytecraftdz-cash-on-delivery' ),
					'after_cart'    => __( 'Product summary - after the add to cart button', 'bytecraftdz-cash-on-delivery' ),
					'after_summary' => __( 'Below the product summary (full width)', 'bytecraftdz-cash-on-delivery' ),
					'atc_form'      => __( 'Before the add to cart form (some page builders)', 'bytecraftdz-cash-on-delivery' ),
					'shortcode'     => __( 'Shortcode only', 'bytecraftdz-cash-on-delivery' ),
				)
			),
			__( 'You can always place the form manually with the shortcode <code>[dzcod_form]</code> or <code>[dzcod_form product_id="123"]</code> (Elementor, landing pages...).', 'bytecraftdz-cash-on-delivery' )
		);
		self::row( __( 'Add to cart button', 'bytecraftdz-cash-on-delivery' ), self::checkbox( 'general', 'hide_add_to_cart', $g['hide_add_to_cart'], __( 'Hide the WooCommerce add to cart button / cart form', 'bytecraftdz-cash-on-delivery' ) ) );
		self::row( __( 'Form title', 'bytecraftdz-cash-on-delivery' ), self::text( 'general', 'form_title', $g['form_title'], 'large-text' ), __( 'Leave empty to hide.', 'bytecraftdz-cash-on-delivery' ) );
		self::row( __( 'Button text', 'bytecraftdz-cash-on-delivery' ), self::text( 'general', 'button_text', $g['button_text'] ) );
		self::row( __( 'Quantity', 'bytecraftdz-cash-on-delivery' ), self::checkbox( 'general', 'show_quantity', $g['show_quantity'], __( 'Show the quantity selector', 'bytecraftdz-cash-on-delivery' ) ) );
		self::row( __( 'Order summary', 'bytecraftdz-cash-on-delivery' ), self::checkbox( 'general', 'show_summary', $g['show_summary'], __( 'Show product price, shipping and total under the product form', 'bytecraftdz-cash-on-delivery' ) ), __( 'The cart page always shows its totals.', 'bytecraftdz-cash-on-delivery' ) );
		self::row(
			__( 'Cart (several products)', 'bytecraftdz-cash-on-delivery' ),
			self::checkbox( 'general', 'cart_enabled', $g['cart_enabled'], __( 'Enable the cart: "Add to cart" button in the form + COD form on the cart page', 'bytecraftdz-cash-on-delivery' ) )
			. '<br>' . esc_html__( 'Button text', 'bytecraftdz-cash-on-delivery' ) . ' ' . self::text( 'general', 'cart_button_text', $g['cart_button_text'] )
			. '<br>' . esc_html__( 'Cart page button', 'bytecraftdz-cash-on-delivery' ) . ' ' . self::text( 'general', 'cart_submit_text', $g['cart_submit_text'] )
			. '<br>' . esc_html__( 'After adding', 'bytecraftdz-cash-on-delivery' ) . ' ' . self::select( 'general', 'cart_after_add', $g['cart_after_add'], array( 'stay' => __( 'Stay on the product (show a message)', 'bytecraftdz-cash-on-delivery' ), 'cart' => __( 'Go to the cart page', 'bytecraftdz-cash-on-delivery' ) ) ),
			__( 'The cart page shows the cart items with the same fields, shipping and anti-spam as the product form, and creates one order for all items. The WooCommerce checkout page redirects to it. Shortcode: <code>[dzcod_cart]</code>.', 'bytecraftdz-cash-on-delivery' )
		);
		self::row(
			__( 'Variations display', 'bytecraftdz-cash-on-delivery' ),
			self::select( 'general', 'variation_style', $g['variation_style'], array( 'buttons' => __( 'Buttons', 'bytecraftdz-cash-on-delivery' ), 'select' => __( 'Dropdowns', 'bytecraftdz-cash-on-delivery' ) ) )
			. '<br>' . self::checkbox( 'general', 'variation_images', $g['variation_images'], __( 'Show variation images inside the buttons (when the variation has an image)', 'bytecraftdz-cash-on-delivery' ) )
			. '<br>' . self::checkbox( 'general', 'update_gallery_image', $g['update_gallery_image'], __( 'Swap the main product image when a variation is selected', 'bytecraftdz-cash-on-delivery' ) )
		);
		self::row(
			__( 'Wilaya list', 'bytecraftdz-cash-on-delivery' ),
			self::select(
				'general',
				'wilaya_set',
				$g['wilaya_set'],
				array(
					'69' => __( '69 wilayas (law n° 26-06 of 2026)', 'bytecraftdz-cash-on-delivery' ),
					'58' => __( '58 wilayas (previous division)', 'bytecraftdz-cash-on-delivery' ),
				)
			),
			__( 'The 11 new wilayas (59 Aflou to 69 El Abiodh Sidi Cheikh) are fully operational from 1 January 2027. Use 58 if your delivery company does not support them yet. Set their shipping prices in the Shipping tab.', 'bytecraftdz-cash-on-delivery' )
		);
		self::row(
			__( 'Wilaya names', 'bytecraftdz-cash-on-delivery' ),
			self::select( 'general', 'wilaya_lang', $g['wilaya_lang'], array( 'both' => 'العربية - Français', 'ar' => 'العربية', 'fr' => 'Français' ) )
			. '<br>' . self::checkbox( 'general', 'wilaya_numbers', $g['wilaya_numbers'], __( 'Prefix with the wilaya number (16 - Alger)', 'bytecraftdz-cash-on-delivery' ) )
		);
		self::row( __( 'Phone validation', 'bytecraftdz-cash-on-delivery' ), self::checkbox( 'general', 'phone_validation', $g['phone_validation'], __( 'Only accept Algerian mobile numbers (05/06/07 + 8 digits, +213 accepted)', 'bytecraftdz-cash-on-delivery' ) ) );
		self::row(
			__( 'New order status', 'bytecraftdz-cash-on-delivery' ),
			self::select( 'general', 'order_status', $g['order_status'], array( 'processing' => __( 'Processing', 'bytecraftdz-cash-on-delivery' ), 'on-hold' => __( 'On hold', 'bytecraftdz-cash-on-delivery' ), 'pending' => __( 'Pending payment', 'bytecraftdz-cash-on-delivery' ) ) ),
			__( 'Processing / On hold reduce stock and send the "new order" email.', 'bytecraftdz-cash-on-delivery' )
		);
		self::row(
			__( 'After submit', 'bytecraftdz-cash-on-delivery' ),
			self::select(
				'general',
				'after_submit',
				$g['after_submit'],
				array(
					'thankyou' => __( 'Go to the WooCommerce thank you page', 'bytecraftdz-cash-on-delivery' ),
					'message'  => __( 'Show the success message in the form', 'bytecraftdz-cash-on-delivery' ),
					'redirect' => __( 'Redirect to a custom URL', 'bytecraftdz-cash-on-delivery' ),
				)
			) . '<br>' . self::text( 'general', 'redirect_url', $g['redirect_url'], 'regular-text', 'url', 'placeholder="https://"' ),
			__( 'For the custom URL, <code>?order=ID</code> is appended.', 'bytecraftdz-cash-on-delivery' )
		);
		self::row( __( 'Sticky button', 'bytecraftdz-cash-on-delivery' ), self::checkbox( 'general', 'sticky_button', $g['sticky_button'], __( 'Show a sticky "order" button at the bottom of the screen when the form is not visible (mobile)', 'bytecraftdz-cash-on-delivery' ) ) );
		self::row(
			__( 'Tracking pixels', 'bytecraftdz-cash-on-delivery' ),
			self::checkbox( 'general', 'fb_pixel', $g['fb_pixel'], __( 'Send a Facebook Pixel "Purchase" event (if the pixel is installed)', 'bytecraftdz-cash-on-delivery' ) )
			. '<br>' . self::checkbox( 'general', 'tiktok_pixel', $g['tiktok_pixel'], __( 'Send a TikTok Pixel "CompletePayment" event (if the pixel is installed)', 'bytecraftdz-cash-on-delivery' ) )
		);
		echo '</table>';
		echo '<p class="description">' . esc_html__( 'Tip: you can disable the form for a single product in Product data > General.', 'bytecraftdz-cash-on-delivery' ) . '</p>';
	}

	private static function tab_fields( $s ) {
		$core_names = array(
			'name'          => __( 'Full name', 'bytecraftdz-cash-on-delivery' ),
			'phone'         => __( 'Phone', 'bytecraftdz-cash-on-delivery' ),
			'phone2'        => __( 'Second phone', 'bytecraftdz-cash-on-delivery' ),
			'email'         => __( 'Email', 'bytecraftdz-cash-on-delivery' ),
			'wilaya'        => __( 'Wilaya', 'bytecraftdz-cash-on-delivery' ),
			'commune'       => __( 'Commune', 'bytecraftdz-cash-on-delivery' ),
			'address'       => __( 'Address', 'bytecraftdz-cash-on-delivery' ),
			'delivery_type' => __( 'Delivery type (home / stop desk)', 'bytecraftdz-cash-on-delivery' ),
			'note'          => __( 'Order note', 'bytecraftdz-cash-on-delivery' ),
		);
		?>
		<p><?php esc_html_e( 'Drag rows to reorder. Two consecutive "half" fields share a line.', 'bytecraftdz-cash-on-delivery' ); ?></p>
		<table class="widefat dzcod-fields-table">
			<thead>
				<tr>
					<th class="dzcod-handle-col"></th>
					<th><?php esc_html_e( 'Field', 'bytecraftdz-cash-on-delivery' ); ?></th>
					<th><?php esc_html_e( 'Enabled', 'bytecraftdz-cash-on-delivery' ); ?></th>
					<th><?php esc_html_e( 'Required', 'bytecraftdz-cash-on-delivery' ); ?></th>
					<th><?php esc_html_e( 'Label', 'bytecraftdz-cash-on-delivery' ); ?></th>
					<th><?php esc_html_e( 'Placeholder', 'bytecraftdz-cash-on-delivery' ); ?></th>
					<th><?php esc_html_e( 'Width', 'bytecraftdz-cash-on-delivery' ); ?></th>
					<th></th>
				</tr>
			</thead>
			<tbody class="dzcod-sortable">
				<?php
				foreach ( $s['fields'] as $key => $f ) {
					self::field_row( $key, $f, isset( $core_names[ $key ] ) ? $core_names[ $key ] : '' );
				}
				?>
			</tbody>
		</table>
		<p><button type="button" class="button dzcod-add-field"><?php esc_html_e( '+ Add custom field', 'bytecraftdz-cash-on-delivery' ); ?></button></p>
		<script type="text/html" id="tmpl-dzcod-field-row">
			<?php self::field_row( '__KEY__', DZCOD_Settings::custom_field_defaults(), '' ); ?>
		</script>
		<?php
	}

	private static function field_row( $key, $f, $core_name ) {
		$n      = 'dzcod[fields][' . $key . ']';
		$custom = ! empty( $f['custom'] );
		$locked = 'phone' === $key;
		?>
		<tr class="dzcod-field-row<?php echo esc_attr( $custom ? ' dzcod-custom-row' : '' ); ?>">
			<td class="dzcod-handle"><span class="dashicons dashicons-menu"></span></td>
			<td>
				<?php if ( $custom ) : ?>
					<select name="<?php echo esc_attr( $n ); ?>[type]" class="dzcod-custom-type">
						<?php
						$types = array(
							'text'     => __( 'Text', 'bytecraftdz-cash-on-delivery' ),
							'textarea' => __( 'Textarea', 'bytecraftdz-cash-on-delivery' ),
							'number'   => __( 'Number', 'bytecraftdz-cash-on-delivery' ),
							'select'   => __( 'Dropdown', 'bytecraftdz-cash-on-delivery' ),
							'radio'    => __( 'Radio buttons', 'bytecraftdz-cash-on-delivery' ),
						);
						foreach ( $types as $tk => $tl ) {
							echo '<option value="' . esc_attr( $tk ) . '"' . selected( $f['type'], $tk, false ) . '>' . esc_html( $tl ) . '</option>';
						}
						?>
					</select>
					<textarea name="<?php echo esc_attr( $n ); ?>[options]" rows="3" class="dzcod-custom-options" placeholder="<?php esc_attr_e( 'One option per line', 'bytecraftdz-cash-on-delivery' ); ?>"><?php echo esc_textarea( $f['options'] ); ?></textarea>
				<?php else : ?>
					<strong><?php echo esc_html( $core_name ); ?></strong>
				<?php endif; ?>
			</td>
			<td>
				<?php if ( $locked ) : ?>
					<input type="checkbox" checked disabled>
					<input type="hidden" name="<?php echo esc_attr( $n ); ?>[enabled]" value="1">
				<?php else : ?>
					<input type="checkbox" name="<?php echo esc_attr( $n ); ?>[enabled]" value="1" <?php checked( $f['enabled'], 1 ); ?>>
				<?php endif; ?>
			</td>
			<td>
				<?php if ( $locked ) : ?>
					<input type="checkbox" checked disabled>
					<input type="hidden" name="<?php echo esc_attr( $n ); ?>[required]" value="1">
				<?php elseif ( 'delivery_type' === $key ) : ?>
					&mdash;<input type="hidden" name="<?php echo esc_attr( $n ); ?>[required]" value="1">
				<?php else : ?>
					<input type="checkbox" name="<?php echo esc_attr( $n ); ?>[required]" value="1" <?php checked( $f['required'], 1 ); ?>>
				<?php endif; ?>
			</td>
			<td><input type="text" name="<?php echo esc_attr( $n ); ?>[label]" value="<?php echo esc_attr( $f['label'] ); ?>" class="regular-text"></td>
			<td>
				<?php if ( 'delivery_type' === $key ) : ?>
					&mdash;<input type="hidden" name="<?php echo esc_attr( $n ); ?>[placeholder]" value="">
				<?php else : ?>
					<input type="text" name="<?php echo esc_attr( $n ); ?>[placeholder]" value="<?php echo esc_attr( $f['placeholder'] ); ?>" class="regular-text">
				<?php endif; ?>
			</td>
			<td>
				<select name="<?php echo esc_attr( $n ); ?>[width]">
					<option value="full" <?php selected( $f['width'], 'full' ); ?>><?php esc_html_e( 'Full', 'bytecraftdz-cash-on-delivery' ); ?></option>
					<option value="half" <?php selected( $f['width'], 'half' ); ?>><?php esc_html_e( 'Half', 'bytecraftdz-cash-on-delivery' ); ?></option>
				</select>
			</td>
			<td>
				<?php if ( $custom ) : ?>
					<button type="button" class="button-link dzcod-remove-field" aria-label="<?php esc_attr_e( 'Remove', 'bytecraftdz-cash-on-delivery' ); ?>"><span class="dashicons dashicons-trash"></span></button>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	private static function tab_texts( $s ) {
		$labels = array(
			'txt_summary'        => __( 'Summary title', 'bytecraftdz-cash-on-delivery' ),
			'txt_product'        => __( 'Product price label', 'bytecraftdz-cash-on-delivery' ),
			'txt_shipping'       => __( 'Shipping label', 'bytecraftdz-cash-on-delivery' ),
			'txt_total'          => __( 'Total label', 'bytecraftdz-cash-on-delivery' ),
			'txt_quantity'       => __( 'Quantity label', 'bytecraftdz-cash-on-delivery' ),
			'txt_free'           => __( 'Free shipping text', 'bytecraftdz-cash-on-delivery' ),
			'txt_select_wilaya'  => __( '"Select wilaya" (shipping placeholder)', 'bytecraftdz-cash-on-delivery' ),
			'txt_select_commune' => __( '"Select commune"', 'bytecraftdz-cash-on-delivery' ),
			'txt_choose'         => __( '"Choose" (variations)', 'bytecraftdz-cash-on-delivery' ),
			'txt_unavailable'    => __( 'Delivery unavailable', 'bytecraftdz-cash-on-delivery' ),
			'txt_out_of_stock'   => __( 'Out of stock', 'bytecraftdz-cash-on-delivery' ),
			'success_message'    => __( 'Success message', 'bytecraftdz-cash-on-delivery' ),
			'msg_required'       => __( 'Error: required field', 'bytecraftdz-cash-on-delivery' ),
			'msg_phone'          => __( 'Error: invalid phone', 'bytecraftdz-cash-on-delivery' ),
			'msg_email'          => __( 'Error: invalid email', 'bytecraftdz-cash-on-delivery' ),
			'msg_variation'      => __( 'Error: variation not selected', 'bytecraftdz-cash-on-delivery' ),
			'msg_fix_errors'     => __( 'Error: fix the fields', 'bytecraftdz-cash-on-delivery' ),
			'msg_error'          => __( 'Error: generic', 'bytecraftdz-cash-on-delivery' ),
			'msg_blocked'        => __( 'Error: blocked customer', 'bytecraftdz-cash-on-delivery' ),
			'msg_limit'          => __( 'Error: too many orders', 'bytecraftdz-cash-on-delivery' ),
			'msg_duplicate'      => __( 'Error: duplicate order', 'bytecraftdz-cash-on-delivery' ),
			'txt_offers'         => __( 'Quantity offers: title', 'bytecraftdz-cash-on-delivery' ),
			'txt_offer_qty'      => __( 'Quantity offers: quantity (%d = number)', 'bytecraftdz-cash-on-delivery' ),
			'txt_save'           => __( 'Quantity offers: "save" label', 'bytecraftdz-cash-on-delivery' ),
			'txt_consent'        => __( 'Abandoned orders: consent notice under the form', 'bytecraftdz-cash-on-delivery' ),
			'txt_added'          => __( 'Cart: product added', 'bytecraftdz-cash-on-delivery' ),
			'txt_view_cart'      => __( 'Cart: "view cart" link', 'bytecraftdz-cash-on-delivery' ),
			'txt_cart_items'     => __( 'Cart: items title', 'bytecraftdz-cash-on-delivery' ),
			'txt_delivery_info'  => __( 'Cart: form title', 'bytecraftdz-cash-on-delivery' ),
			'txt_subtotal'       => __( 'Cart: subtotal', 'bytecraftdz-cash-on-delivery' ),
			'txt_remove'         => __( 'Cart: remove', 'bytecraftdz-cash-on-delivery' ),
			'txt_cart_empty'     => __( 'Cart: empty', 'bytecraftdz-cash-on-delivery' ),
			'txt_continue'       => __( 'Cart: continue shopping', 'bytecraftdz-cash-on-delivery' ),
		);
		echo '<table class="form-table">';
		foreach ( $labels as $key => $label ) {
			if ( 'success_message' === $key ) {
				self::row( $label, self::textarea( 'texts', $key, $s['texts'][ $key ], 3 ), __( 'Basic HTML allowed.', 'bytecraftdz-cash-on-delivery' ) );
			} else {
				self::row( $label, self::text( 'texts', $key, $s['texts'][ $key ], 'large-text' ) );
			}
		}
		echo '</table>';
	}

	private static function tab_shipping( $s ) {
		$sh = $s['shipping'];
		echo '<table class="form-table">';
		self::row(
			__( 'Delivery types', 'bytecraftdz-cash-on-delivery' ),
			self::checkbox( 'shipping', 'enable_home', $sh['enable_home'], __( 'Home delivery', 'bytecraftdz-cash-on-delivery' ) ) . ' &nbsp; ' . self::text( 'shipping', 'home_label', $sh['home_label'] )
			. '<br>' . self::checkbox( 'shipping', 'enable_desk', $sh['enable_desk'], __( 'Stop desk (office pickup)', 'bytecraftdz-cash-on-delivery' ) ) . ' &nbsp; ' . self::text( 'shipping', 'desk_label', $sh['desk_label'] )
		);
		self::row( __( 'Selected by default', 'bytecraftdz-cash-on-delivery' ), self::select( 'shipping', 'default_type', $sh['default_type'], array( 'home' => __( 'Home', 'bytecraftdz-cash-on-delivery' ), 'desk' => __( 'Stop desk', 'bytecraftdz-cash-on-delivery' ) ) ) );
		echo '</table>';

		// Wilayas delivered.
		echo '<h2>' . esc_html__( 'Wilayas you deliver to', 'bytecraftdz-cash-on-delivery' ) . '</h2><p><label><input type="checkbox" class="dzcod-toggle-all" checked> ' . esc_html__( 'All', 'bytecraftdz-cash-on-delivery' ) . '</label></p><div class="dzcod-wilaya-grid">';
		$active = DZCOD_Settings::active_wilayas();
		foreach ( DZCOD_Settings::wilayas() as $code => $w ) {
			printf(
				'<label><input type="checkbox" class="dzcod-rate-active" name="dzcod[shipping][rates][%1$d][active]" value="1" %2$s> %3$s</label>',
				(int) $code,
				checked( in_array( (int) $code, $active, true ), true, false ),
				esc_html( sprintf( '%02d - %s', $code, $w['fr'] ) )
			);
		}
		echo '</div>';

		// Prices.
		echo '<h2>' . esc_html__( 'Delivery prices', 'bytecraftdz-cash-on-delivery' ) . '</h2><table class="form-table">';
		self::row(
			__( 'Delivery prices', 'bytecraftdz-cash-on-delivery' ),
			self::checkbox( 'shipping', 'enable_prices', $sh['enable_prices'], __( 'Enable delivery prices (shown to the customer and added to the order)', 'bytecraftdz-cash-on-delivery' ) ),
			__( 'Off: no price is shown and the order has no shipping line; you tell the price on the confirmation call.', 'bytecraftdz-cash-on-delivery' )
		);
		echo '</table><div class="dzcod-prices-section"' . ( $sh['enable_prices'] ? '' : ' style="display:none"' ) . '><table class="form-table">';
		$companies = DZCOD_Settings::companies();
		$names     = array();
		foreach ( $companies as $key => $c ) {
			$names[ $key ] = $c['name'];
		}
		self::row( __( 'Default company', 'bytecraftdz-cash-on-delivery' ), self::select( 'shipping', 'default_company', DZCOD_Settings::company_key(), $names ) . '<br>' . self::checkbox( 'shipping', 'choose_company', $sh['choose_company'], __( 'Let the customer choose the company in the form', 'bytecraftdz-cash-on-delivery' ) ) );
		self::row( __( 'Price in delivery options', 'bytecraftdz-cash-on-delivery' ), self::checkbox( 'shipping', 'show_delivery_price', $sh['show_delivery_price'], __( 'Show the price next to "Home" / "Stop desk"', 'bytecraftdz-cash-on-delivery' ) ) );
		self::row( __( 'Free shipping from', 'bytecraftdz-cash-on-delivery' ), self::number( 'shipping', 'free_over', $sh['free_over'] ), __( '0 = disabled.', 'bytecraftdz-cash-on-delivery' ) );
		self::row( __( 'Default prices', 'bytecraftdz-cash-on-delivery' ), esc_html__( 'Home', 'bytecraftdz-cash-on-delivery' ) . ' ' . self::number( 'shipping', 'default_home', $sh['default_home'] ) . ' ' . esc_html__( 'Desk', 'bytecraftdz-cash-on-delivery' ) . ' ' . self::number( 'shipping', 'default_desk', $sh['default_desk'] ), __( 'Pre-fill new companies.', 'bytecraftdz-cash-on-delivery' ) );
		echo '</table>';

		echo '<datalist id="dzcod-company-names"><option value="Yalidine"><option value="ZR Express"><option value="Maystro Delivery"><option value="Noest Express"><option value="Ecotrack"><option value="Guepex"><option value="E-com Delivery"><option value="World Express"><option value="Procolis"></datalist>';
		$companies['new'] = array( 'name' => '', 'rates' => array() );
		foreach ( $companies as $key => $c ) {
			$n      = 'dzcod[shipping][companies][' . $key . ']';
			$is_new = 'new' === $key;
			echo '<details class="dzcod-company"' . ( $is_new ? '' : ' open' ) . '><summary>' . esc_html( $is_new ? __( '+ Add a delivery company', 'bytecraftdz-cash-on-delivery' ) : $c['name'] ) . '</summary>';
			echo '<p>' . esc_html__( 'Name', 'bytecraftdz-cash-on-delivery' ) . ' <input type="text" list="dzcod-company-names" name="' . esc_attr( $n ) . '[name]" value="' . esc_attr( $c['name'] ) . '" class="regular-text">';
			if ( ! $is_new ) {
				echo ' &nbsp; <label><input type="checkbox" name="' . esc_attr( $n ) . '[delete]" value="1"> ' . esc_html__( 'Delete this company', 'bytecraftdz-cash-on-delivery' ) . '</label>';
			}
			echo '</p><p>' . esc_html__( 'Paste a price table (one line per wilaya: number,home,desk; "-" = not offered). It replaces the lines it contains.', 'bytecraftdz-cash-on-delivery' ) . '<br><textarea name="' . esc_attr( $n ) . '[paste]" rows="3" class="large-text code" placeholder="16,400,250&#10;31,700,450"></textarea></p>';
			echo '<p><strong>' . esc_html__( 'Commune exceptions', 'bytecraftdz-cash-on-delivery' ) . '</strong><br>' . esc_html__( 'Communes whose price differs from their wilaya, one per line: wilaya,commune,home,desk ("-" = not offered). The commune must be written like in the Communes tab (or like customers type it).', 'bytecraftdz-cash-on-delivery' ) . '<br><textarea name="' . esc_attr( $n ) . '[commune_prices]" rows="4" class="large-text code" dir="auto" placeholder="16,Hydra - حيدرة,500,300&#10;11,In Amguel,1800,-">' . esc_textarea( DZCOD_Settings::commune_prices_to_text( isset( $c['communes'] ) ? $c['communes'] : array() ) ) . '</textarea></p>';
			echo '<table class="widefat striped dzcod-rates"><thead><tr><th>' . esc_html__( 'Wilaya', 'bytecraftdz-cash-on-delivery' ) . '</th><th>' . esc_html__( 'Home', 'bytecraftdz-cash-on-delivery' ) . '</th><th>' . esc_html__( 'Stop desk', 'bytecraftdz-cash-on-delivery' ) . '</th></tr></thead><tbody>';
			foreach ( DZCOD_Settings::wilayas() as $code => $w ) {
				$r = isset( $c['rates'][ $code ] ) ? $c['rates'][ $code ] : array( 'home' => $sh['default_home'], 'desk' => $sh['default_desk'] );
				printf(
					'<tr><td>%1$s</td><td><input type="number" min="0" step="any" class="small-text" name="%2$s[rates][%3$d][home]" value="%4$s"></td><td><input type="number" min="0" step="any" class="small-text" name="%2$s[rates][%3$d][desk]" value="%5$s"></td></tr>',
					esc_html( sprintf( '%02d - %s - %s', $code, $w['fr'], $w['ar'] ) ),
					esc_attr( $n ),
					(int) $code,
					esc_attr( $r['home'] ),
					esc_attr( $r['desk'] )
				);
			}
			echo '</tbody></table></details>';
		}
		echo '</div>';
	}

	private static function tab_communes( $s ) {
		$communes = DZCOD_Settings::communes();
		$total    = array_sum( array_map( 'count', $communes ) );
		?>
		<p>
			<?php esc_html_e( 'One commune per line, in the format: wilaya_number,commune name. Comma, semicolon or tab separators are accepted, so you can paste from Excel.', 'bytecraftdz-cash-on-delivery' ); ?><br>
			<?php esc_html_e( 'When a wilaya has no communes here, the customer types the commune in a text field.', 'bytecraftdz-cash-on-delivery' ); ?>
		</p>
		<p><code>16,Bab Ezzouar - باب الزوار</code><br><code>16,Hydra - حيدرة</code><br><code>31,Bir El Djir - بئر الجير</code></p>
		<p><strong><?php echo esc_html( sprintf( /* translators: 1: communes, 2: wilayas */ __( '%1$d communes in %2$d wilayas.', 'bytecraftdz-cash-on-delivery' ), $total, count( $communes ) ) ); ?></strong></p>
		<textarea name="dzcod_communes" rows="20" class="large-text code" dir="auto"><?php echo esc_textarea( DZCOD_Settings::communes_to_text( $communes ) ); ?></textarea>
		<?php
	}

	private static function tab_style( $s ) {
		$st = $s['style'];
		echo '<table class="form-table">';
		self::row( __( 'Default stylesheet', 'bytecraftdz-cash-on-delivery' ), self::checkbox( 'style', 'load_default_css', $st['load_default_css'], __( 'Load the plugin stylesheet (uncheck to style the form 100% yourself)', 'bytecraftdz-cash-on-delivery' ) ) );
		self::row( __( 'Direction', 'bytecraftdz-cash-on-delivery' ), self::select( 'style', 'direction', $st['direction'], array( 'rtl' => __( 'Right to left (Arabic)', 'bytecraftdz-cash-on-delivery' ), 'ltr' => __( 'Left to right (French)', 'bytecraftdz-cash-on-delivery' ), 'auto' => __( 'Same as the site', 'bytecraftdz-cash-on-delivery' ) ) ) );
		self::row( __( 'Main color', 'bytecraftdz-cash-on-delivery' ), self::color( 'style', 'primary', $st['primary'] ) );
		self::row( __( 'Button background', 'bytecraftdz-cash-on-delivery' ), self::color( 'style', 'button_bg', $st['button_bg'] ), __( 'Empty = main color.', 'bytecraftdz-cash-on-delivery' ) );
		self::row( __( 'Button text', 'bytecraftdz-cash-on-delivery' ), self::color( 'style', 'button_text', $st['button_text'] ) );
		self::row( __( 'Form background', 'bytecraftdz-cash-on-delivery' ), self::color( 'style', 'form_bg', $st['form_bg'] ) );
		self::row( __( 'Text color', 'bytecraftdz-cash-on-delivery' ), self::color( 'style', 'text_color', $st['text_color'] ) );
		self::row( __( 'Input background', 'bytecraftdz-cash-on-delivery' ), self::color( 'style', 'input_bg', $st['input_bg'] ) );
		self::row( __( 'Input border', 'bytecraftdz-cash-on-delivery' ), self::color( 'style', 'input_border', $st['input_border'] ) );
		self::row( __( 'Border radius', 'bytecraftdz-cash-on-delivery' ), self::number( 'style', 'radius', $st['radius'], 'min="0" max="40"' ) . ' px' );
		self::row( __( 'Font size', 'bytecraftdz-cash-on-delivery' ), self::number( 'style', 'font_size', $st['font_size'], 'min="10" max="30"' ) . ' px' );
		self::row( __( 'Input height', 'bytecraftdz-cash-on-delivery' ), self::number( 'style', 'input_height', $st['input_height'], 'min="30" max="80"' ) . ' px' );
		self::row(
			__( 'Form box', 'bytecraftdz-cash-on-delivery' ),
			self::checkbox( 'style', 'form_border', $st['form_border'], __( 'Border', 'bytecraftdz-cash-on-delivery' ) ) . ' &nbsp; ' . self::checkbox( 'style', 'form_shadow', $st['form_shadow'], __( 'Shadow', 'bytecraftdz-cash-on-delivery' ) )
		);
		self::row( __( 'Labels', 'bytecraftdz-cash-on-delivery' ), self::select( 'style', 'label_mode', $st['label_mode'], array( 'above' => __( 'Above the fields', 'bytecraftdz-cash-on-delivery' ), 'hidden' => __( 'Hidden (placeholders only)', 'bytecraftdz-cash-on-delivery' ) ) ) );
		self::row( __( 'Button animation', 'bytecraftdz-cash-on-delivery' ), self::select( 'style', 'button_animation', $st['button_animation'], array( 'none' => __( 'None', 'bytecraftdz-cash-on-delivery' ), 'shake' => __( 'Shake', 'bytecraftdz-cash-on-delivery' ), 'pulse' => __( 'Pulse', 'bytecraftdz-cash-on-delivery' ), 'bounce' => __( 'Bounce', 'bytecraftdz-cash-on-delivery' ) ) ) );
		echo '</table>';
		echo '<p class="description">' . wp_kses_post( __( 'To add your own styles, use Appearance > Customize > Additional CSS (or the Site Editor). Main classes: <code>.dzcod-wrap</code>, <code>.dzcod-title</code>, <code>.dzcod-field</code>, <code>.dzcod-input</code>, <code>.dzcod-swatch</code>, <code>.dzcod-delivery-option</code>, <code>.dzcod-submit</code>, <code>.dzcod-qty</code>, <code>.dzcod-summary</code>, <code>.dzcod-sticky</code>. You can also override the template by copying <code>templates/form.php</code> to <code>yourtheme/bytecraftdz-cod/form.php</code>.', 'bytecraftdz-cash-on-delivery' ) ) . '</p>';
	}

	private static function tab_security( $s ) {
		$sec = $s['security'];
		echo '<table class="form-table">';
		self::row( __( 'Honeypot', 'bytecraftdz-cash-on-delivery' ), self::checkbox( 'security', 'honeypot', $sec['honeypot'], __( 'Add a hidden field that blocks bots', 'bytecraftdz-cash-on-delivery' ) ) );
		self::row( __( 'Minimum fill time', 'bytecraftdz-cash-on-delivery' ), self::number( 'security', 'min_seconds', $sec['min_seconds'], 'min="0" max="60"' ) . ' ' . esc_html__( 'seconds', 'bytecraftdz-cash-on-delivery' ), __( 'Reject orders submitted faster than this (bots). 0 = off.', 'bytecraftdz-cash-on-delivery' ) );
		self::row( __( 'Security nonce', 'bytecraftdz-cash-on-delivery' ), self::checkbox( 'security', 'verify_nonce', $sec['verify_nonce'], __( 'Verify the WordPress nonce', 'bytecraftdz-cash-on-delivery' ) ), __( 'Leave off if you use page caching (LiteSpeed, WP Rocket...), cached nonces expire and would block real orders.', 'bytecraftdz-cash-on-delivery' ) );
		self::row(
			__( 'Orders per phone', 'bytecraftdz-cash-on-delivery' ),
			self::number( 'security', 'limit_orders', $sec['limit_orders'], 'min="0"' ) . ' ' . esc_html__( 'orders every', 'bytecraftdz-cash-on-delivery' ) . ' ' . self::number( 'security', 'limit_hours', $sec['limit_hours'], 'min="0"' ) . ' ' . esc_html__( 'hours', 'bytecraftdz-cash-on-delivery' ),
			__( '0 = unlimited.', 'bytecraftdz-cash-on-delivery' )
		);
		self::row(
			__( 'Auto-block', 'bytecraftdz-cash-on-delivery' ),
			esc_html__( 'Block a phone after', 'bytecraftdz-cash-on-delivery' ) . ' ' . self::number( 'security', 'auto_block_after', $sec['auto_block_after'], 'min="0" max="20"' ) . ' ' . esc_html__( 'refused or cancelled orders', 'bytecraftdz-cash-on-delivery' ),
			__( 'Counts orders with the Failed or Cancelled status. The phone is added to the blocked phones below. 0 = off.', 'bytecraftdz-cash-on-delivery' )
		);
		$dup_select = self::select(
			'security',
			'duplicate_action',
			$sec['duplicate_action'],
			array(
				'flag'  => __( 'Create the order and flag it as a possible duplicate', 'bytecraftdz-cash-on-delivery' ),
				'block' => __( 'Refuse the new order', 'bytecraftdz-cash-on-delivery' ),
			)
		);
		self::row(
			__( 'Duplicate orders', 'bytecraftdz-cash-on-delivery' ),
			esc_html__( 'Same phone and same product within', 'bytecraftdz-cash-on-delivery' ) . ' ' . self::number( 'security', 'duplicate_hours', $sec['duplicate_hours'], 'min="0"' ) . ' ' . esc_html__( 'hours', 'bytecraftdz-cash-on-delivery' ) . '<br>' . $dup_select,
			__( '0 = off. Refused or cancelled orders are ignored.', 'bytecraftdz-cash-on-delivery' )
		);
		self::row( __( 'Blocked phones', 'bytecraftdz-cash-on-delivery' ), self::textarea( 'security', 'blocked_phones', $sec['blocked_phones'], 5, 'large-text code' ), __( 'One per line.', 'bytecraftdz-cash-on-delivery' ) );
		self::row( __( 'Blocked IPs', 'bytecraftdz-cash-on-delivery' ), self::textarea( 'security', 'blocked_ips', $sec['blocked_ips'], 5, 'large-text code' ), __( 'One per line. Careful: Algerian mobile operators share IPs between many customers.', 'bytecraftdz-cash-on-delivery' ) );
		echo '</table>';
	}

	/** Settings that are never exported (API credentials). */
	const SECRET_KEYS = array(
		'courier' => array( 'api_id', 'api_token', 'api_key' ),
		'sheets'  => array( 'secret' ),
	);

	private static function tab_tools( $s ) {
		foreach ( self::SECRET_KEYS as $section => $keys ) {
			foreach ( $keys as $key ) {
				$s[ $section ][ $key ] = '';
			}
		}
		$export = wp_json_encode(
			array(
				'plugin'   => 'bytecraftdz-cod',
				'version'  => DZCOD_VERSION,
				'settings' => $s,
				'communes' => DZCOD_Settings::communes(),
			),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
		?>
		<h2><?php esc_html_e( 'Export', 'bytecraftdz-cash-on-delivery' ); ?></h2>
		<p><?php esc_html_e( 'Copy this JSON to back up your settings or move them to another store.', 'bytecraftdz-cash-on-delivery' ); ?></p>
		<textarea readonly rows="10" class="large-text code" onclick="this.select()"><?php echo esc_textarea( $export ); ?></textarea>

		<h2><?php esc_html_e( 'Import', 'bytecraftdz-cash-on-delivery' ); ?></h2>
		<textarea name="dzcod_import" rows="8" class="large-text code" placeholder="{ ... }"></textarea>
		<p><button type="submit" name="dzcod_action" value="import" class="button button-primary"><?php esc_html_e( 'Import settings', 'bytecraftdz-cash-on-delivery' ); ?></button></p>

		<h2><?php esc_html_e( 'Reset', 'bytecraftdz-cash-on-delivery' ); ?></h2>
		<p><button type="submit" name="dzcod_action" value="reset" class="button" onclick="return confirm('<?php echo esc_js( __( 'Reset all settings to defaults? Communes are kept.', 'bytecraftdz-cash-on-delivery' ) ); ?>')"><?php esc_html_e( 'Reset to defaults', 'bytecraftdz-cash-on-delivery' ); ?></button></p>
		<?php
	}

	// ---------------------------------------------------------------------
	// Product option
	// ---------------------------------------------------------------------

	public static function product_option() {
		echo '<div class="options_group">';
		woocommerce_wp_checkbox(
			array(
				'id'          => '_dzcod_disable',
				'label'       => __( 'ByteCraftDZ COD form', 'bytecraftdz-cash-on-delivery' ),
				'description' => __( 'Disable the cash on delivery form for this product', 'bytecraftdz-cash-on-delivery' ),
			)
		);
		woocommerce_wp_textarea_input(
			array(
				'id'          => '_dzcod_offers',
				'label'       => __( 'Quantity offers', 'bytecraftdz-cash-on-delivery' ),
				'placeholder' => "1 | 2500\n2 | 4500 | Best seller\n3 | 6000",
				'description' => __( 'One offer per line: quantity | total price | label (optional). Example: 2 | 4500 | Best seller. Leave empty to show the normal quantity selector.', 'bytecraftdz-cash-on-delivery' ),
				'desc_tip'    => false,
				'rows'        => 4,
				'style'       => 'height:90px',
			)
		);
		echo '</div>';
	}

	public static function save_product_option( $product ) {
		// phpcs:disable WordPress.Security.NonceVerification -- WooCommerce verifies the product form nonce.
		$product->update_meta_data( '_dzcod_disable', isset( $_POST['_dzcod_disable'] ) ? 'yes' : 'no' );
		if ( isset( $_POST['_dzcod_offers'] ) ) {
			$offers = DZCOD_Settings::parse_offers( sanitize_textarea_field( wp_unslash( $_POST['_dzcod_offers'] ) ) );
			$lines  = array();
			foreach ( $offers as $offer ) {
				$lines[] = $offer['qty'] . ' | ' . wc_format_decimal( $offer['price'] ) . ( '' !== $offer['label'] ? ' | ' . $offer['label'] : '' );
			}
			$product->update_meta_data( '_dzcod_offers', implode( "\n", $lines ) );
		}
		// phpcs:enable
	}
}
