<?php
/**
 * Settings storage, defaults and shared helpers.
 */

defined( 'ABSPATH' ) || exit;

class DZCOD_Settings {

	const OPTION          = 'dzcod_settings';
	const COMMUNES_OPTION = 'dzcod_communes';

	/** Built-in field keys (custom fields use the `custom_` prefix). */
	const CORE_FIELDS = array( 'name', 'phone', 'phone2', 'email', 'wilaya', 'commune', 'address', 'delivery_type', 'company', 'note' );

	/** Types available for custom fields. */
	const CUSTOM_TYPES = array( 'text', 'textarea', 'number', 'select', 'radio' );

	/** Keys stored as 0/1 flags, per section. */
	const CHECKBOXES = array(
		'general'  => array( 'enabled', 'hide_add_to_cart', 'show_quantity', 'show_summary', 'variation_images', 'update_gallery_image', 'wilaya_numbers', 'phone_validation', 'sticky_button', 'fb_pixel', 'tiktok_pixel', 'cart_enabled' ),
		'shipping' => array( 'enable_home', 'enable_desk', 'show_delivery_price', 'enable_prices', 'choose_company' ),
		'style'    => array( 'load_default_css', 'form_border', 'form_shadow' ),
		'security' => array( 'honeypot', 'verify_nonce' ),
		'leads'    => array( 'enabled', 'show_consent' ),
		'courier'  => array( 'sync_status' ),
		'sheets'   => array( 'enabled', 'send_updates' ),
	);

	/** Keys that hold multi-line text. */
	const TEXTAREAS = array( 'blocked_phones', 'blocked_ips' );

	/** Keys that hold colors. */
	const COLORS = array( 'primary', 'form_bg', 'text_color', 'input_bg', 'input_border', 'button_bg', 'button_text' );

	/** @var array|null */
	private static $cache = null;

	public static function defaults() {
		return array(
			'general'  => array(
				'enabled'              => 1,
				'placement'            => 'after_cart',
				'hide_add_to_cart'     => 1,
				'form_title'           => 'للطلب، يرجى ملء المعلومات التالية',
				'button_text'          => 'اطلب الآن',
				'show_quantity'        => 1,
				'show_summary'         => 0,
				'variation_style'      => 'buttons',
				'variation_images'     => 1,
				'update_gallery_image' => 1,
				'wilaya_set'           => '69',
				'wilaya_lang'          => 'both',
				'wilaya_numbers'       => 1,
				'phone_validation'     => 1,
				'order_status'         => 'processing',
				'after_submit'         => 'thankyou',
				'redirect_url'         => '',
				'sticky_button'        => 1,
				'fb_pixel'             => 0,
				'tiktok_pixel'         => 0,
				'cart_enabled'         => 1,
				'cart_button_text'     => 'أضف إلى السلة',
				'cart_submit_text'     => 'تأكيد الطلب',
				'cart_after_add'       => 'stay',
			),
			'fields'   => array(
				'name'          => array( 'enabled' => 1, 'required' => 1, 'label' => 'الاسم الكامل', 'placeholder' => 'الاسم الكامل', 'width' => 'full' ),
				'phone'         => array( 'enabled' => 1, 'required' => 1, 'label' => 'رقم الهاتف', 'placeholder' => '05 / 06 / 07 XX XX XX XX', 'width' => 'full' ),
				'phone2'        => array( 'enabled' => 0, 'required' => 0, 'label' => 'رقم هاتف ثاني', 'placeholder' => 'اختياري', 'width' => 'full' ),
				'email'         => array( 'enabled' => 0, 'required' => 0, 'label' => 'البريد الإلكتروني', 'placeholder' => 'email@example.com', 'width' => 'full' ),
				'wilaya'        => array( 'enabled' => 1, 'required' => 1, 'label' => 'الولاية', 'placeholder' => 'اختر الولاية', 'width' => 'half' ),
				'commune'       => array( 'enabled' => 1, 'required' => 1, 'label' => 'البلدية', 'placeholder' => 'البلدية', 'width' => 'half' ),
				'address'       => array( 'enabled' => 1, 'required' => 0, 'label' => 'العنوان', 'placeholder' => 'العنوان بالتفصيل', 'width' => 'full' ),
				'delivery_type' => array( 'enabled' => 1, 'required' => 1, 'label' => 'طريقة التوصيل', 'placeholder' => '', 'width' => 'full' ),
				'company'       => array( 'enabled' => 1, 'required' => 1, 'label' => 'شركة التوصيل', 'placeholder' => '', 'width' => 'full' ),
				'note'          => array( 'enabled' => 0, 'required' => 0, 'label' => 'ملاحظة', 'placeholder' => 'ملاحظات إضافية (اختياري)', 'width' => 'full' ),
			),
			'texts'    => array(
				'txt_summary'         => 'ملخص الطلب',
				'txt_product'         => 'سعر المنتج',
				'txt_shipping'        => 'سعر التوصيل',
				'txt_total'           => 'المجموع',
				'txt_quantity'        => 'الكمية',
				'txt_free'            => 'مجاني',
				'txt_select_wilaya'   => 'اختر الولاية',
				'txt_select_commune'  => 'اختر البلدية',
				'txt_choose'          => 'اختر',
				'txt_unavailable'     => 'غير متوفر',
				'txt_out_of_stock'    => 'هذا المنتج غير متوفر حالياً',
				'success_message'     => 'شكراً لك! تم استلام طلبك بنجاح، سنتصل بك قريباً لتأكيد الطلب.',
				'msg_required'        => 'هذا الحقل مطلوب',
				'msg_phone'           => 'رقم الهاتف غير صحيح',
				'msg_email'           => 'البريد الإلكتروني غير صحيح',
				'msg_variation'       => 'يرجى اختيار خيارات المنتج',
				'msg_fix_errors'      => 'يرجى تصحيح الأخطاء أعلاه',
				'msg_error'           => 'حدث خطأ، يرجى المحاولة مرة أخرى',
				'msg_blocked'         => 'لا يمكن إتمام طلبك حالياً، يرجى الاتصال بنا',
				'msg_limit'           => 'لقد تجاوزت عدد الطلبات المسموح به، يرجى المحاولة لاحقاً',
				'msg_duplicate'       => 'لقد طلبت هذا المنتج مسبقاً، سنتصل بك قريباً لتأكيد طلبك',
				'txt_offers'          => 'اختر العرض',
				'txt_offer_qty'       => 'الكمية: %d',
				'txt_save'            => 'وفّر',
				'txt_consent'         => 'بإدخال رقم هاتفك، توافق على أن نتصل بك بخصوص هذا الطلب.',
				'txt_added'           => 'تمت إضافة المنتج إلى السلة',
				'txt_view_cart'       => 'عرض السلة وإتمام الطلب',
				'txt_cart_items'      => 'منتجات السلة',
				'txt_delivery_info'   => 'معلومات التوصيل',
				'txt_subtotal'        => 'المجموع الفرعي',
				'txt_remove'          => 'حذف',
				'txt_cart_empty'      => 'سلة التسوق فارغة',
				'txt_continue'        => 'مواصلة التسوق',
			),
			'shipping' => array(
				'enable_home'   => 1,
				'enable_desk'   => 1,
				'home_label'    => 'التوصيل للمنزل',
				'desk_label'    => 'التوصيل للمكتب (Stop Desk)',
				'default_type'  => 'home',
				'rates'         => array(), // Wilayas you deliver to: [code => ['active' => 0|1]].

				// Delivery prices (off = no price shown, no shipping line in the order).
				'enable_prices'       => 0,
				'show_delivery_price' => 0,
				'free_over'           => 0,
				'method_title'        => 'التوصيل',
				'companies'           => array(), // [key => ['name' => '', 'rates' => [code => ['home' => x, 'desk' => y]]]].
				'default_company'     => '',
				'choose_company'      => 0,
				'default_home'        => 600,
				'default_desk'        => 400,
			),
			'style'    => array(
				'load_default_css' => 1,
				'direction'        => 'rtl',
				'primary'          => '#16a34a',
				'form_bg'          => '#ffffff',
				'text_color'       => '#1f2937',
				'input_bg'         => '#ffffff',
				'input_border'     => '#d1d5db',
				'button_bg'        => '',
				'button_text'      => '#ffffff',
				'radius'           => 8,
				'font_size'        => 15,
				'input_height'     => 46,
				'form_border'      => 1,
				'form_shadow'      => 1,
				'label_mode'       => 'above',
				'button_animation' => 'shake',
			),
			'security' => array(
				'honeypot'       => 1,
				'verify_nonce'   => 0,
				'min_seconds'    => 3,
				'limit_orders'   => 3,
				'limit_hours'      => 24,
				'auto_block_after' => 0,
				'duplicate_hours'  => 24,
				'duplicate_action' => 'flag',
				'blocked_phones'   => '',
				'blocked_ips'    => '',
			),
			'leads'    => array(
				'enabled'      => 0,
				'show_consent' => 1,
				'keep_days'    => 30,
			),
			'courier'  => array(
				'provider'         => '',
				'api_id'           => '',
				'api_token'        => '',
				'api_key'          => '',
				'ecotrack_url'     => '',
				'from_wilaya'      => 16,
				'weight'           => 1,
				'auto_send'        => '',
				'sync_status'      => 1,
				'delivered_status' => 'completed',
				'returned_status'  => 'failed',
			),
			'sheets'   => array(
				'enabled'      => 0,
				'webhook_url'  => '',
				'secret'       => '',
				'send_updates' => 1,
			),
		);
	}

	/** Defaults for a user-created custom field. */
	public static function custom_field_defaults() {
		return array(
			'enabled'     => 1,
			'required'    => 0,
			'label'       => '',
			'placeholder' => '',
			'width'       => 'full',
			'custom'      => 1,
			'type'        => 'text',
			'options'     => '',
		);
	}

	/**
	 * Full settings, merged with defaults.
	 *
	 * @param string|null $section Optional section key.
	 * @return array
	 */
	public static function get( $section = null ) {
		if ( null === self::$cache ) {
			$saved    = get_option( self::OPTION, array() );
			$saved    = is_array( $saved ) ? $saved : array();
			$defaults = self::defaults();
			$out      = array();

			foreach ( $defaults as $key => $values ) {
				$s = isset( $saved[ $key ] ) && is_array( $saved[ $key ] ) ? $saved[ $key ] : array();

				if ( 'fields' === $key ) {
					// Keep the saved order, merge defaults in, append new core fields.
					$fields = array();
					foreach ( $s as $fkey => $f ) {
						if ( isset( $values[ $fkey ] ) ) {
							$fields[ $fkey ] = wp_parse_args( (array) $f, $values[ $fkey ] );
						} elseif ( 0 === strpos( $fkey, 'custom_' ) ) {
							$fields[ $fkey ] = wp_parse_args( (array) $f, self::custom_field_defaults() );
						}
					}
					foreach ( $values as $fkey => $f ) {
						if ( ! isset( $fields[ $fkey ] ) ) {
							$fields[ $fkey ] = $f;
						}
					}
					$fields['phone']['enabled']  = 1;
					$fields['phone']['required'] = 1;
					$out['fields']              = $fields;
				} else {
					$out[ $key ] = wp_parse_args( $s, $values );
				}
			}

			self::$cache = apply_filters( 'dzcod_settings', $out );
		}

		if ( null !== $section ) {
			return isset( self::$cache[ $section ] ) ? self::$cache[ $section ] : array();
		}
		return self::$cache;
	}

	public static function flush_cache() {
		self::$cache = null;
	}

	/** Nonce action shared by the public form and cart AJAX requests. */
	const NONCE_ACTION = 'dzcod_public';

	/**
	 * One posted scalar value, unslashed and sanitized.
	 *
	 * @param string $key       POST key.
	 * @param bool   $multiline Keep line breaks (textarea values).
	 * @return string
	 */
	public static function posted( $key, $multiline = false ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- callers run verify_public_nonce() first.
		if ( ! isset( $_POST[ $key ] ) || ! is_scalar( $_POST[ $key ] ) ) {
			return '';
		}
		if ( $multiline ) {
			return sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) );
		}
		return sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
		// phpcs:enable
	}

	/**
	 * Posted variation attributes, sanitized.
	 *
	 * @return array<string, string>
	 */
	public static function posted_attributes() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers run verify_public_nonce() first.
		if ( ! isset( $_POST['attributes'] ) || ! is_array( $_POST['attributes'] ) ) {
			return array();
		}
		$out = array();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers run verify_public_nonce() first.
		foreach ( wp_unslash( $_POST['attributes'] ) as $name => $value ) {
			if ( is_scalar( $value ) ) {
				$out[ sanitize_text_field( (string) $name ) ] = sanitize_text_field( $value );
			}
		}
		return $out;
	}

	/**
	 * Verify the nonce of a public AJAX request.
	 *
	 * Always checked for logged-in users. For guests it is checked when the
	 * "Security nonce" option is on (off by default, because full-page caches
	 * serve expired nonces to guests and would block real orders).
	 *
	 * @return bool
	 */
	public static function verify_public_nonce() {
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( ! is_user_logged_in() && ! self::get( 'security' )['verify_nonce'] ) {
			return true;
		}
		return false !== wp_verify_nonce( $nonce, self::NONCE_ACTION );
	}

	/** Raw saved option (no defaults merged). */
	public static function raw() {
		$saved = get_option( self::OPTION, array() );
		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * @return array<int, array{ar:string, fr:string}>
	 */
	public static function wilayas() {
		static $wilayas = null;
		if ( null === $wilayas ) {
			$wilayas = self::all_wilayas();
			if ( '58' === (string) self::get( 'general' )['wilaya_set'] ) {
				$wilayas = array_filter(
					$wilayas,
					function ( $code ) {
						return $code <= 58;
					},
					ARRAY_FILTER_USE_KEY
				);
			}
			$wilayas = apply_filters( 'dzcod_wilayas', $wilayas );
		}
		return $wilayas;
	}

	/**
	 * Add the wilayas WooCommerce doesn't know yet (59-69) to its DZ states,
	 * so orders show "Aflou" instead of "DZ-59".
	 */
	public static function woocommerce_states( $states ) {
		if ( ! isset( $states['DZ'] ) || ! is_array( $states['DZ'] ) ) {
			return $states;
		}
		foreach ( self::wilayas() as $code => $w ) {
			$key = sprintf( 'DZ-%02d', $code );
			if ( ! isset( $states['DZ'][ $key ] ) ) {
				$states['DZ'][ $key ] = $w['fr'];
			}
		}
		return $states;
	}

	/** All 69 wilayas, whatever the setting. */
	public static function all_wilayas() {
		static $all = null;
		if ( null === $all ) {
			$all = require DZCOD_PATH . 'includes/data/wilayas.php';
		}
		return $all;
	}

	public static function wilaya_label( $code ) {
		$wilayas = self::all_wilayas();
		if ( ! isset( $wilayas[ $code ] ) ) {
			return '';
		}
		$g = self::get( 'general' );
		$w = $wilayas[ $code ];

		switch ( $g['wilaya_lang'] ) {
			case 'ar':
				$name = $w['ar'];
				break;
			case 'fr':
				$name = $w['fr'];
				break;
			default:
				$name = $w['ar'] . ' - ' . $w['fr'];
		}

		return $g['wilaya_numbers'] ? sprintf( '%02d - %s', $code, $name ) : $name;
	}

	/**
	 * Wilayas the store delivers to.
	 *
	 * @return int[]
	 */
	public static function active_wilayas() {
		$saved  = self::get( 'shipping' )['rates'];
		$saved  = is_array( $saved ) ? $saved : array();
		$active = array();
		foreach ( self::wilayas() as $code => $w ) {
			if ( ! isset( $saved[ $code ] ) || ! empty( $saved[ $code ]['active'] ) ) {
				$active[] = (int) $code;
			}
		}
		return $active;
	}

	public static function is_active_wilaya( $code ) {
		return in_array( (int) $code, self::active_wilayas(), true );
	}

	public static function prices_enabled() {
		return (bool) self::get( 'shipping' )['enable_prices'];
	}

	/**
	 * Delivery companies with a price for every wilaya.
	 * A price of '' means that delivery type is not offered in the wilaya.
	 * Old single price tables (before companies) become the first company.
	 *
	 * @return array<string, array{name: string, rates: array<int, array{home: float|string, desk: float|string}>}>
	 */
	public static function companies() {
		$shipping = self::get( 'shipping' );
		$saved    = is_array( $shipping['companies'] ) ? $shipping['companies'] : array();

		if ( ! $saved ) {
			$legacy = is_array( $shipping['rates'] ) ? $shipping['rates'] : array();
			$saved  = array(
				'default' => array(
					'name'  => 'شركة التوصيل',
					'rates' => $legacy,
				),
			);
		}

		$out = array();
		foreach ( $saved as $key => $company ) {
			$rates = isset( $company['rates'] ) && is_array( $company['rates'] ) ? $company['rates'] : array();
			$full  = array();
			foreach ( self::all_wilayas() as $code => $w ) {
				$r             = isset( $rates[ $code ] ) && is_array( $rates[ $code ] ) ? $rates[ $code ] : array();
				$full[ $code ] = array(
					'home' => array_key_exists( 'home', $r ) ? $r['home'] : $shipping['default_home'],
					'desk' => array_key_exists( 'desk', $r ) ? $r['desk'] : $shipping['default_desk'],
				);
			}
			$out[ (string) $key ] = array(
				'name'     => isset( $company['name'] ) && '' !== $company['name'] ? $company['name'] : (string) $key,
				'rates'    => $full,
				// Commune exceptions: [wilaya => [commune_key => ['name' => '', 'home' => x, 'desk' => y]]].
				'communes' => isset( $company['communes'] ) && is_array( $company['communes'] ) ? $company['communes'] : array(),
			);
		}
		return apply_filters( 'dzcod_companies', $out );
	}

	/** The company to use: the customer's choice when allowed, else the default one. */
	public static function company_key( $requested = '' ) {
		$shipping  = self::get( 'shipping' );
		$companies = self::companies();
		if ( $shipping['choose_company'] && '' !== $requested && isset( $companies[ $requested ] ) ) {
			return $requested;
		}
		if ( isset( $companies[ $shipping['default_company'] ] ) ) {
			return $shipping['default_company'];
		}
		return (string) array_key_first( $companies );
	}

	/** Can the customer pick the delivery company in the form? */
	public static function customer_chooses_company() {
		$shipping = self::get( 'shipping' );
		return $shipping['enable_prices'] && $shipping['choose_company'] && count( self::companies() ) > 1;
	}

	/** Is this delivery type offered for the wilaya / commune (and company, when prices are on)? */
	public static function type_available( $wilaya, $type, $company = '', $commune = '' ) {
		if ( ! in_array( $type, self::delivery_types(), true ) ) {
			return false;
		}
		if ( ! self::prices_enabled() || ! $wilaya ) {
			return true;
		}
		$price = self::rate_for( self::company_key( $company ), $wilaya, $commune, $type );
		return null !== $price && '' !== $price;
	}

	/** Key used to match commune names ("Hydra - حيدرة" = "hydra  - حيدرة "). */
	public static function commune_key( $name ) {
		return mb_strtolower( trim( preg_replace( '/\s+/u', ' ', (string) $name ) ), 'UTF-8' );
	}

	/**
	 * Price of a company for a wilaya and commune: the commune exception when there is one,
	 * else the wilaya price. '' = not offered, null = unknown company / wilaya.
	 *
	 * @return float|string|null
	 */
	public static function rate_for( $company_key, $wilaya, $commune, $type ) {
		$companies = self::companies();
		if ( ! isset( $companies[ $company_key ]['rates'][ $wilaya ] ) ) {
			return null;
		}
		$c   = $companies[ $company_key ];
		$ckey = self::commune_key( $commune );
		if ( '' !== $ckey && isset( $c['communes'][ $wilaya ][ $ckey ] ) && array_key_exists( $type, $c['communes'][ $wilaya ][ $ckey ] ) ) {
			return $c['communes'][ $wilaya ][ $ckey ][ $type ];
		}
		return $c['rates'][ $wilaya ][ $type ];
	}

	/** Enabled delivery types, e.g. ['home', 'desk']. */
	public static function delivery_types() {
		$shipping = self::get( 'shipping' );
		$types    = array();
		if ( $shipping['enable_home'] ) {
			$types[] = 'home';
		}
		if ( $shipping['enable_desk'] ) {
			$types[] = 'desk';
		}
		return $types ? $types : array( 'home' );
	}

	/**
	 * Shipping cost for a wilaya and delivery type, or null when unavailable.
	 * Always 0 when delivery prices are disabled.
	 *
	 * @param int    $wilaya   Wilaya code (0 when the wilaya field is disabled).
	 * @param string $type     home|desk.
	 * @param float  $subtotal Products subtotal (for free shipping threshold).
	 * @param string $company  Company key (customer's choice, when allowed).
	 * @param string $commune  Commune name (for commune exceptions).
	 * @return float|null
	 */
	public static function shipping_cost( $wilaya, $type, $subtotal = 0, $company = '', $commune = '' ) {
		$shipping = self::get( 'shipping' );

		if ( ! in_array( $type, self::delivery_types(), true ) || ( $wilaya && ! self::is_active_wilaya( $wilaya ) ) ) {
			return null;
		}
		if ( ! $shipping['enable_prices'] ) {
			return 0.0;
		}

		if ( $wilaya ) {
			$price = self::rate_for( self::company_key( $company ), $wilaya, $commune, $type );
		} else {
			$price = 'home' === $type ? $shipping['default_home'] : $shipping['default_desk'];
		}

		if ( '' === $price || null === $price ) {
			return null;
		}

		$cost = (float) $price;
		if ( $shipping['free_over'] > 0 && $subtotal >= $shipping['free_over'] ) {
			$cost = 0.0;
		}

		return (float) apply_filters( 'dzcod_shipping_cost', $cost, $wilaya, $type, $subtotal, $company, $commune );
	}

	/** "600", "600 DA", "1 200 د.ج" => number; "-" or empty => '' (not offered). */
	public static function parse_price( $v ) {
		$v = str_replace( array( ' ', "\xc2\xa0", 'DA', 'da', 'دج', 'د.ج' ), '', (string) $v );
		return is_numeric( $v ) ? max( 0, 0 + $v ) : '';
	}

	/**
	 * Parse commune exceptions: "wilaya,commune,home,desk" per line.
	 *
	 * @return array<int, array<string, array{name: string, home: float|string, desk: float|string}>>
	 */
	public static function parse_commune_prices( $text ) {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
			$cells = array_map( 'trim', preg_split( '/[,;\t]/', trim( $line ) ) );
			if ( count( $cells ) < 3 || ! is_numeric( $cells[0] ) || '' === $cells[1] ) {
				continue;
			}
			$code = (int) $cells[0];
			if ( ! isset( self::all_wilayas()[ $code ] ) ) {
				continue;
			}
			$name = sanitize_text_field( $cells[1] );
			$out[ $code ][ self::commune_key( $name ) ] = array(
				'name' => $name,
				'home' => self::parse_price( $cells[2] ),
				'desk' => isset( $cells[3] ) ? self::parse_price( $cells[3] ) : '',
			);
		}
		ksort( $out );
		return $out;
	}

	public static function commune_prices_to_text( $communes ) {
		$lines = array();
		foreach ( (array) $communes as $code => $list ) {
			foreach ( (array) $list as $c ) {
				$lines[] = $code . ',' . $c['name'] . ',' . ( '' === $c['home'] ? '-' : $c['home'] ) . ',' . ( '' === $c['desk'] ? '-' : $c['desk'] );
			}
		}
		return implode( "\n", $lines );
	}

	/**
	 * Parse a pasted price table: "wilaya,home,desk" per line (comma, semicolon or tab).
	 * "-" or empty = not offered.
	 *
	 * @return array<int, array{home: float|string, desk: float|string}>
	 */
	public static function parse_price_table( $text ) {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
			$cells = array_map( 'trim', preg_split( '/[,;\t]/', trim( $line ) ) );
			if ( count( $cells ) < 2 || ! is_numeric( $cells[0] ) ) {
				continue;
			}
			$code = (int) $cells[0];
			if ( ! isset( self::all_wilayas()[ $code ] ) ) {
				continue;
			}
			$out[ $code ] = array(
				'home' => self::parse_price( $cells[1] ),
				'desk' => isset( $cells[2] ) ? self::parse_price( $cells[2] ) : '',
			);
		}
		return $out;
	}

	/**
	 * Communes keyed by wilaya code.
	 *
	 * @return array<int, string[]>
	 */
	public static function communes() {
		$communes = get_option( self::COMMUNES_OPTION, null );
		if ( ! is_array( $communes ) ) { // Never edited: bundled list of the 1,541 communes.
			$communes = require DZCOD_PATH . 'includes/data/communes.php';
		}
		return apply_filters( 'dzcod_communes', $communes );
	}

	/**
	 * Parse "code,name" lines (comma, semicolon or tab separated).
	 *
	 * @return array<int, string[]>
	 */
	public static function parse_communes( $text ) {
		$out   = array();
		$lines = preg_split( '/\r\n|\r|\n/', (string) $text );
		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$parts = preg_split( '/\s*[,;\t]\s*/', $line, 2 );
			if ( count( $parts ) < 2 ) {
				continue;
			}
			$code = absint( $parts[0] );
			$name = sanitize_text_field( $parts[1] );
			if ( $code && '' !== $name && isset( self::all_wilayas()[ $code ] ) ) {
				$out[ $code ][] = $name;
			}
		}
		foreach ( $out as $code => $names ) {
			$out[ $code ] = array_values( array_unique( $names ) );
		}
		ksort( $out );
		return $out;
	}

	public static function communes_to_text( $communes ) {
		$lines = array();
		foreach ( $communes as $code => $names ) {
			foreach ( $names as $name ) {
				$lines[] = $code . ',' . $name;
			}
		}
		return implode( "\n", $lines );
	}

	/**
	 * Normalise an Algerian phone number to 0XXXXXXXXX.
	 */
	public static function normalize_phone( $phone ) {
		$phone = preg_replace( '/[^\d+]/', '', (string) $phone );
		$phone = preg_replace( '/^(\+213|00213|213)/', '0', $phone );
		return $phone;
	}

	public static function is_valid_phone( $phone ) {
		return (bool) preg_match( apply_filters( 'dzcod_phone_regex', '/^0[567]\d{8}$/' ), $phone );
	}

	/**
	 * Parse quantity offers written as "quantity | total price | label", one per line.
	 *
	 * @param string $text Raw text.
	 * @return array<int, array{qty:int, price:float, label:string}>
	 */
	public static function parse_offers( $text ) {
		$offers = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
			$parts = array_map( 'trim', explode( '|', $line ) );
			if ( count( $parts ) < 2 ) {
				continue;
			}
			$qty   = absint( $parts[0] );
			$price = (float) str_replace( array( ' ', ',' ), array( '', '.' ), $parts[1] );
			if ( $qty < 1 || $price <= 0 ) {
				continue;
			}
			$offers[] = array(
				'qty'   => $qty,
				'price' => $price,
				'label' => isset( $parts[2] ) ? sanitize_text_field( $parts[2] ) : '',
			);
		}
		return $offers;
	}

	/**
	 * Quantity offers of a product (variations use their parent's offers).
	 *
	 * @param WC_Product $product Product or variation.
	 * @return array<int, array{qty:int, price:float, label:string}>
	 */
	public static function product_offers( $product ) {
		if ( ! $product instanceof WC_Product ) {
			return array();
		}
		$parent = $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : $product;
		$offers = $parent ? self::parse_offers( $parent->get_meta( '_dzcod_offers' ) ) : array();
		return (array) apply_filters( 'dzcod_product_offers', $offers, $product );
	}

	/**
	 * Price of a cart line with the quantity offers: the biggest offer that fits the
	 * quantity, plus the remaining pieces at the normal price.
	 *
	 * @param WC_Product $product Product or variation.
	 * @param int        $qty     Quantity.
	 * @return array{total: float, offer: array}|null Null when no offer lowers the price.
	 */
	public static function offer_price( $product, $qty ) {
		$qty = (int) $qty;
		if ( ! $product instanceof WC_Product || $qty < 1 ) {
			return null;
		}
		$best = null;
		foreach ( self::product_offers( $product ) as $offer ) {
			if ( $offer['qty'] <= $qty && ( null === $best || $offer['qty'] > $best['qty'] ) ) {
				$best = $offer;
			}
		}
		if ( null === $best ) {
			return null;
		}
		// Fresh copy: the cart may already have changed the price of this object.
		$fresh = wc_get_product( $product->get_id() );
		$unit  = (float) wc_get_price_to_display( $fresh ? $fresh : $product );
		$total = (float) $best['price'] + ( $qty - $best['qty'] ) * $unit;
		if ( $total >= $unit * $qty ) {
			return null;
		}
		return array(
			'total' => $total,
			'offer' => $best,
		);
	}

	/** Custom field options (one per line) as an array. */
	public static function field_options( $field ) {
		if ( empty( $field['options'] ) ) {
			return array();
		}
		return array_values( array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', $field['options'] ) ), 'strlen' ) );
	}
}
