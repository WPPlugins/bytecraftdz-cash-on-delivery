<?php
/**
 * Front-end: form placement, rendering and assets.
 */

defined( 'ABSPATH' ) || exit;

class DZCOD_Frontend {

	/** @var int[] Products already rendered automatically on this request. */
	private static $rendered = array();

	/** @var string Current form id, used to build unique field ids. */
	private static $form_id = '';

	public static function init() {
		add_shortcode( 'dzcod_form', array( __CLASS__, 'shortcode' ) );
		add_action( 'wp', array( __CLASS__, 'setup_product_hooks' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		add_filter( 'body_class', array( __CLASS__, 'body_class' ) );
	}

	/** Is the form active for this product? */
	public static function is_enabled_for( $product ) {
		if ( ! $product instanceof WC_Product ) {
			return false;
		}
		$enabled = in_array( $product->get_type(), array( 'simple', 'variable' ), true )
			&& 'yes' !== $product->get_meta( '_dzcod_disable' );

		return (bool) apply_filters( 'dzcod_enabled_for_product', $enabled, $product );
	}

	public static function setup_product_hooks() {
		if ( ! is_product() ) {
			return;
		}
		$g = DZCOD_Settings::get( 'general' );
		if ( ! $g['enabled'] ) {
			return;
		}

		$product = wc_get_product( get_queried_object_id() );
		if ( ! self::is_enabled_for( $product ) ) {
			return;
		}

		if ( $g['hide_add_to_cart'] ) {
			remove_action( 'woocommerce_single_product_summary', 'woocommerce_template_single_add_to_cart', 30 );
		}

		$map = array(
			'before_cart'   => array( 'woocommerce_single_product_summary', 29 ),
			'after_cart'    => array( 'woocommerce_single_product_summary', 31 ),
			'after_summary' => array( 'woocommerce_after_single_product_summary', 5 ),
			'atc_form'      => array( 'woocommerce_before_add_to_cart_form', 10 ),
		);

		if ( isset( $map[ $g['placement'] ] ) ) {
			add_action( $map[ $g['placement'] ][0], array( __CLASS__, 'render_auto' ), $map[ $g['placement'] ][1] );
		}
	}

	public static function body_class( $classes ) {
		if ( is_product() ) {
			$g       = DZCOD_Settings::get( 'general' );
			$product = wc_get_product( get_queried_object_id() );
			if ( $g['enabled'] && $g['hide_add_to_cart'] && self::is_enabled_for( $product ) ) {
				$classes[] = 'dzcod-hide-atc';
			}
		}
		return $classes;
	}

	public static function render_auto() {
		global $product;
		if ( ! $product instanceof WC_Product || in_array( $product->get_id(), self::$rendered, true ) ) {
			return;
		}
		self::$rendered[] = $product->get_id();
		self::output( $product );
	}

	/**
	 * [dzcod_form product_id="123"]
	 */
	public static function shortcode( $atts ) {
		$atts = shortcode_atts( array( 'product_id' => 0 ), $atts, 'dzcod_form' );

		$product = null;
		if ( $atts['product_id'] ) {
			$product = wc_get_product( absint( $atts['product_id'] ) );
		} elseif ( isset( $GLOBALS['product'] ) && $GLOBALS['product'] instanceof WC_Product ) {
			$product = $GLOBALS['product'];
		} elseif ( is_product() ) {
			$product = wc_get_product( get_queried_object_id() );
		}

		if ( ! $product ) {
			return '';
		}
		self::$rendered[] = $product->get_id();
		return self::render( $product );
	}

	/** Plugin version + file time, so browsers never keep an outdated file. */
	private static function asset_version( $file ) {
		$mtime = @filemtime( DZCOD_PATH . $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return DZCOD_VERSION . ( $mtime ? '.' . $mtime : '' );
	}

	/** Register the handles (safe to call several times, e.g. before wp_head with block themes). */
	private static function register_handles() {
		if ( wp_script_is( 'dzcod-form', 'registered' ) ) {
			return;
		}
		$st = DZCOD_Settings::get( 'style' );

		if ( $st['load_default_css'] ) {
			wp_register_style( 'dzcod-form', DZCOD_URL . 'assets/css/dzcod-form.css', array(), self::asset_version( 'assets/css/dzcod-form.css' ) );
		} else {
			wp_register_style( 'dzcod-form', false, array(), DZCOD_VERSION );
		}
		wp_register_script( 'dzcod-form', DZCOD_URL . 'assets/js/dzcod-form.js', array(), self::asset_version( 'assets/js/dzcod-form.js' ), true );
	}

	public static function register_assets() {
		self::register_handles();

		$g = DZCOD_Settings::get( 'general' );

		// Enqueue early (in <head>) where we know the form will be shown.
		if ( $g['enabled'] ) {
			$post = get_post();
			if ( ( is_product() && self::is_enabled_for( wc_get_product( get_queried_object_id() ) ) )
				|| ( is_singular() && $post && ( has_shortcode( $post->post_content, 'dzcod_form' ) || has_shortcode( $post->post_content, 'dzcod_cart' ) ) )
				|| ( $g['cart_enabled'] && is_cart() ) ) {
				self::enqueue_assets();
			}
		}

		// Hide the WooCommerce add-to-cart form even with page builders.
		if ( $g['enabled'] && $g['hide_add_to_cart'] ) {
			wp_register_style( 'dzcod-hide-atc', false, array(), DZCOD_VERSION );
			wp_enqueue_style( 'dzcod-hide-atc' );
			wp_add_inline_style( 'dzcod-hide-atc', 'body.dzcod-hide-atc.single-product form.cart:not(.dzcod-form){display:none!important}' );
		}
	}

	public static function enqueue_assets() {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		self::register_handles();

		$s  = DZCOD_Settings::get();
		$st = $s['style'];

		wp_enqueue_style( 'dzcod-form' );
		wp_add_inline_style( 'dzcod-form', self::inline_css( $st ) );
		wp_enqueue_script( 'dzcod-form' );

		// Delivery companies and their prices (only sent when prices are enabled).
		$companies = array();
		if ( DZCOD_Settings::prices_enabled() ) {
			foreach ( DZCOD_Settings::companies() as $key => $c ) {
				$rates = array();
				foreach ( $c['rates'] as $code => $r ) {
					$rates[ $code ] = array(
						'home' => '' === $r['home'] ? null : (float) $r['home'],
						'desk' => '' === $r['desk'] ? null : (float) $r['desk'],
					);
				}
				// Code 0 = wilaya field disabled, use the default prices.
				$rates[0] = array(
					'home' => (float) $s['shipping']['default_home'],
					'desk' => (float) $s['shipping']['default_desk'],
				);
				$communes = array();
				foreach ( $c['communes'] as $code => $list ) {
					foreach ( $list as $ckey => $cp ) {
						$communes[ $code ][ $ckey ] = array(
							'home' => '' === $cp['home'] ? null : (float) $cp['home'],
							'desk' => '' === $cp['desk'] ? null : (float) $cp['desk'],
						);
					}
				}
				$companies[ $key ] = array(
					'name'     => $c['name'],
					'rates'    => $rates,
					'communes' => (object) $communes,
				);
			}
		}

		$communes = ! empty( $s['fields']['commune']['enabled'] ) ? DZCOD_Settings::communes() : array();

		wp_localize_script(
			'dzcod-form',
			'dzcodData',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( DZCOD_Settings::NONCE_ACTION ),
				'currency' => array(
					'symbol'    => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
					'code'      => get_woocommerce_currency(),
					'position'  => get_option( 'woocommerce_currency_pos', 'right_space' ),
					'decimals'  => wc_get_price_decimals(),
					'decSep'    => wc_get_price_decimal_separator(),
					'thousSep'  => wc_get_price_thousand_separator(),
				),
				'shipping' => array(
					'enabled'  => (int) $s['shipping']['enable_prices'],
					'companies' => $companies,
					'defaultCompany' => DZCOD_Settings::company_key(),
					'freeOver' => (float) $s['shipping']['free_over'],
					'types'    => DZCOD_Settings::delivery_types(),
					'showPrice' => (int) $s['shipping']['show_delivery_price'],
				),
				'communes' => $communes,
				'settings' => array(
					'phoneValidation'    => (int) $s['general']['phone_validation'],
					'stickyButton'       => (int) $s['general']['sticky_button'],
					'buttonText'         => $s['general']['button_text'],
					'variationImages'    => (int) $s['general']['variation_images'],
					'updateGalleryImage' => (int) $s['general']['update_gallery_image'],
					'fbPixel'            => (int) $s['general']['fb_pixel'],
					'tiktokPixel'        => (int) $s['general']['tiktok_pixel'],
					'cartEnabled'        => (int) $s['general']['cart_enabled'],
					'leads'              => (int) $s['leads']['enabled'],
					'cartAfterAdd'       => $s['general']['cart_after_add'],
					'cartUrl'            => wc_get_cart_url(),
					'cartCountSelector'  => apply_filters( 'dzcod_cart_count_selector', '.cart-count, .cart-contents-count, .dzcod-cart-count' ),
				),
				'i18n'     => $s['texts'],
			)
		);
	}

	/** CSS variables built from the Style tab settings (hex colors and pixel sizes only). */
	private static function inline_css( $st ) {
		$vars = array(
			'--dzcod-primary'      => (string) sanitize_hex_color( $st['primary'] ),
			'--dzcod-form-bg'      => (string) sanitize_hex_color( $st['form_bg'] ),
			'--dzcod-text'         => (string) sanitize_hex_color( $st['text_color'] ),
			'--dzcod-input-bg'     => (string) sanitize_hex_color( $st['input_bg'] ),
			'--dzcod-input-border' => (string) sanitize_hex_color( $st['input_border'] ),
			'--dzcod-btn-bg'       => (string) sanitize_hex_color( $st['button_bg'] ? $st['button_bg'] : $st['primary'] ),
			'--dzcod-btn-text'     => (string) sanitize_hex_color( $st['button_text'] ),
			'--dzcod-radius'       => absint( $st['radius'] ) . 'px',
			'--dzcod-font-size'    => absint( $st['font_size'] ) . 'px',
			'--dzcod-input-height' => absint( $st['input_height'] ) . 'px',
		);
		$css = '.dzcod-wrap,.dzcod-sticky{';
		foreach ( $vars as $k => $v ) {
			if ( '' !== $v ) {
				$css .= $k . ':' . $v . ';';
			}
		}
		$css .= '}';

		return $css;
	}

	/** Data passed to JS for one product. */
	public static function product_data( WC_Product $product ) {
		$data = array(
			'id'    => $product->get_id(),
			'type'  => $product->get_type(),
			'name'  => $product->get_name(),
			'price' => (float) wc_get_price_to_display( $product ),
			'maxQty' => $product->managing_stock() && ! $product->backorders_allowed() ? (int) $product->get_stock_quantity() : 0,
			'offers' => DZCOD_Settings::product_offers( $product ),
		);

		if ( $product->is_type( 'variable' ) ) {
			$attributes = array();
			foreach ( $product->get_variation_attributes() as $attr_name => $options ) {
				$opts = array();
				if ( taxonomy_exists( $attr_name ) ) {
					$terms = wc_get_product_terms( $product->get_id(), $attr_name, array( 'fields' => 'all' ) );
					foreach ( $terms as $term ) {
						if ( in_array( $term->slug, $options, true ) ) {
							$opts[] = array(
								'value' => $term->slug,
								'label' => apply_filters( 'woocommerce_variation_option_name', $term->name, $term, $attr_name, $product ),
							);
						}
					}
				} else {
					foreach ( $options as $option ) {
						$opts[] = array(
							'value' => $option,
							'label' => apply_filters( 'woocommerce_variation_option_name', $option, null, $attr_name, $product ),
						);
					}
				}

				$attributes[] = array(
					'key'     => 'attribute_' . sanitize_title( $attr_name ),
					'label'   => wc_attribute_label( $attr_name, $product ),
					'options' => $opts,
					'default' => $product->get_variation_default_attribute( $attr_name ),
				);
			}

			$variations = array();
			foreach ( $product->get_available_variations() as $v ) {
				$variations[] = array(
					'id'          => $v['variation_id'],
					'attributes'  => $v['attributes'],
					'price'       => (float) $v['display_price'],
					'regular'     => (float) $v['display_regular_price'],
					'inStock'     => (bool) $v['is_in_stock'],
					'purchasable' => (bool) $v['is_purchasable'],
					'maxQty'      => '' === $v['max_qty'] ? 0 : (int) $v['max_qty'],
					'image'       => isset( $v['image']['src'] ) ? $v['image']['src'] : '',
					'srcset'      => isset( $v['image']['srcset'] ) ? $v['image']['srcset'] : '',
					'thumb'       => isset( $v['image']['gallery_thumbnail_src'] ) ? $v['image']['gallery_thumbnail_src'] : ( isset( $v['image']['thumb_src'] ) ? $v['image']['thumb_src'] : '' ),
					// Price HTML of the variation (with the old price when on sale), shown in place of the range.
					'priceHtml'   => ( $variation_obj = wc_get_product( $v['variation_id'] ) ) ? $variation_obj->get_price_html() : '',
				);
			}

			$data['attributes'] = $attributes;
			$data['variations'] = $variations;
		}

		return apply_filters( 'dzcod_product_data', $data, $product );
	}

	/**
	 * Render the form for a product.
	 *
	 * @return string HTML.
	 */
	public static function render( WC_Product $product ) {
		ob_start();
		self::output( $product );
		return ob_get_clean();
	}

	/** Print the form of a product (every value is escaped in the template). */
	public static function output( WC_Product $product ) {
		$settings = DZCOD_Settings::get();
		if ( ! $settings['general']['enabled'] || ! self::is_enabled_for( $product ) ) {
			return;
		}

		if ( ! $product->is_purchasable() || ! $product->is_in_stock() ) {
			echo '<div class="dzcod-out-of-stock">' . esc_html( $settings['texts']['txt_out_of_stock'] ) . '</div>';
			return;
		}

		self::enqueue_assets();

		$wrap = self::begin_form( 'dzcod-' . $product->get_id(), array(), $product );

		$args = array(
			'product'      => $product,
			'settings'     => $settings,
			'product_data' => self::product_data( $product ),
			'form_id'      => self::$form_id,
			'dir'          => $wrap['dir'],
			'wrap_classes' => $wrap['classes'],
		);

		self::template( 'form.php', $args );
	}

	/**
	 * Start a form (product form or cart form): unique id, assets, wrapper attributes.
	 *
	 * @param string          $prefix  Id prefix.
	 * @param string[]        $classes Extra wrapper classes.
	 * @param WC_Product|null $product Product, for the filter.
	 * @return array{id: string, dir: string, classes: string}
	 */
	public static function begin_form( $prefix, $classes = array(), $product = null ) {
		static $count = 0;
		++$count;
		self::$form_id = $prefix . '-' . $count;
		self::enqueue_assets();

		$st  = DZCOD_Settings::get( 'style' );
		$dir = 'auto' === $st['direction'] ? ( is_rtl() ? 'rtl' : 'ltr' ) : $st['direction'];

		$wrap_classes = array_merge( array( 'dzcod-wrap', 'dzcod-labels-' . $st['label_mode'] ), $classes );
		if ( $st['form_border'] ) {
			$wrap_classes[] = 'dzcod-bordered';
		}
		if ( $st['form_shadow'] ) {
			$wrap_classes[] = 'dzcod-shadow';
		}

		return array(
			'id'      => self::$form_id,
			'dir'     => $dir,
			'classes' => implode( ' ', apply_filters( 'dzcod_wrap_classes', $wrap_classes, $product ) ),
		);
	}

	/** Load a template; themes can override it in `yourtheme/bytecraftdz-cod/`. */
	public static function template( $name, $args = array() ) {
		$file = locate_template( 'bytecraftdz-cod/' . $name );
		if ( ! $file ) {
			$file = DZCOD_PATH . 'templates/' . $name;
		}
		$file = apply_filters( 'dzcod_template', $file, $name, $args );
		extract( $args, EXTR_SKIP ); // phpcs:ignore WordPress.PHP.DontExtract
		include $file;
	}

	/** Output one form field. */
	public static function render_field( $key, $f, $settings ) {
		$t        = $settings['texts'];
		$shipping = $settings['shipping'];
		$types    = DZCOD_Settings::delivery_types();

		if ( 'delivery_type' === $key && ( empty( $f['enabled'] ) || count( $types ) < 2 ) ) {
			$default = in_array( $shipping['default_type'], $types, true ) ? $shipping['default_type'] : $types[0];
			echo '<input type="hidden" name="delivery_type" value="' . esc_attr( $default ) . '">';
			return;
		}
		if ( empty( $f['enabled'] ) ) {
			return;
		}
		// The company is only asked when customers may choose it (prices on, 2+ companies).
		if ( 'company' === $key && ! DZCOD_Settings::customer_chooses_company() ) {
			return;
		}

		$id       = self::$form_id . '-' . $key;
		$required = ! empty( $f['required'] );
		$req_attr = $required ? ' required' : '';
		$type     = ! empty( $f['custom'] ) ? $f['type'] : $key;
		$classes  = array( 'dzcod-field', 'dzcod-field-' . $key, 'dzcod-type-' . $type, 'dzcod-w-' . ( 'half' === $f['width'] ? 'half' : 'full' ) );

		echo '<div class="' . esc_attr( implode( ' ', $classes ) ) . '" data-field="' . esc_attr( $key ) . '">';

		if ( '' !== $f['label'] ) {
			echo '<label class="dzcod-label" for="' . esc_attr( $id ) . '">' . esc_html( $f['label'] );
			if ( $required ) {
				echo ' <span class="dzcod-req">*</span>';
			}
			echo '</label>';
		}

		switch ( $type ) {
			case 'name':
				echo '<input type="text" id="' . esc_attr( $id ) . '" name="name" class="dzcod-input" placeholder="' . esc_attr( $f['placeholder'] ) . '" autocomplete="name"' . esc_attr( $req_attr ) . '>';
				break;

			case 'phone':
			case 'phone2':
				echo '<input type="tel" id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '" class="dzcod-input" placeholder="' . esc_attr( $f['placeholder'] ) . '" inputmode="tel" autocomplete="tel" dir="ltr"' . esc_attr( $req_attr ) . '>';
				break;

			case 'email':
				echo '<input type="email" id="' . esc_attr( $id ) . '" name="email" class="dzcod-input" placeholder="' . esc_attr( $f['placeholder'] ) . '" autocomplete="email" dir="ltr"' . esc_attr( $req_attr ) . '>';
				break;

			case 'wilaya':
				echo '<select id="' . esc_attr( $id ) . '" name="wilaya" class="dzcod-input dzcod-select"' . esc_attr( $req_attr ) . '>';
				echo '<option value="">' . esc_html( $f['placeholder'] ? $f['placeholder'] : $t['txt_select_wilaya'] ) . '</option>';
				foreach ( DZCOD_Settings::active_wilayas() as $code ) {
					echo '<option value="' . esc_attr( $code ) . '">' . esc_html( DZCOD_Settings::wilaya_label( $code ) ) . '</option>';
				}
				echo '</select>';
				break;

			case 'commune':
				// JS shows the select when communes are known for the wilaya, the text input otherwise.
				echo '<select id="' . esc_attr( $id ) . '-select" name="commune" class="dzcod-input dzcod-select dzcod-commune-select" hidden disabled' . esc_attr( $req_attr ) . '>';
				echo '<option value="">' . esc_html( $t['txt_select_commune'] ) . '</option></select>';
				echo '<input type="text" id="' . esc_attr( $id ) . '" name="commune" class="dzcod-input dzcod-commune-text" placeholder="' . esc_attr( $f['placeholder'] ) . '"' . esc_attr( $req_attr ) . '>';
				break;

			case 'delivery_type':
				echo '<div class="dzcod-delivery" role="radiogroup">';
				$default = in_array( $shipping['default_type'], $types, true ) ? $shipping['default_type'] : $types[0];
				foreach ( $types as $dt ) {
					$label = 'home' === $dt ? $shipping['home_label'] : $shipping['desk_label'];
					echo '<label class="dzcod-delivery-option" data-type="' . esc_attr( $dt ) . '">';
					echo '<input type="radio" name="delivery_type" value="' . esc_attr( $dt ) . '"' . checked( $default, $dt, false ) . '>';
					echo '<span class="dzcod-delivery-dot"></span>';
					echo '<span class="dzcod-delivery-label">' . esc_html( $label ) . '</span>';
					echo '<span class="dzcod-delivery-price"></span>';
					echo '</label>';
				}
				echo '</div>';
				break;

			case 'company':
				echo '<div class="dzcod-delivery dzcod-companies" role="radiogroup">';
				$default = DZCOD_Settings::company_key();
				foreach ( DZCOD_Settings::companies() as $ckey => $company ) {
					echo '<label class="dzcod-delivery-option dzcod-company-option" data-company="' . esc_attr( $ckey ) . '">';
					echo '<input type="radio" name="company" value="' . esc_attr( $ckey ) . '"' . checked( $default, $ckey, false ) . '>';
					echo '<span class="dzcod-delivery-dot"></span>';
					echo '<span class="dzcod-delivery-label">' . esc_html( $company['name'] ) . '</span>';
					echo '<span class="dzcod-delivery-price"></span>';
					echo '</label>';
				}
				echo '</div>';
				break;

			case 'address':
				echo '<input type="text" id="' . esc_attr( $id ) . '" name="address" class="dzcod-input" placeholder="' . esc_attr( $f['placeholder'] ) . '" autocomplete="street-address"' . esc_attr( $req_attr ) . '>';
				break;

			case 'note':
			case 'textarea':
				echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '" class="dzcod-input dzcod-textarea" rows="3" placeholder="' . esc_attr( $f['placeholder'] ) . '"' . esc_attr( $req_attr ) . '></textarea>';
				break;

			case 'number':
				echo '<input type="number" id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '" class="dzcod-input" placeholder="' . esc_attr( $f['placeholder'] ) . '"' . esc_attr( $req_attr ) . '>';
				break;

			case 'select':
				echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '" class="dzcod-input dzcod-select"' . esc_attr( $req_attr ) . '>';
				echo '<option value="">' . esc_html( $f['placeholder'] ? $f['placeholder'] : $t['txt_choose'] ) . '</option>';
				foreach ( DZCOD_Settings::field_options( $f ) as $opt ) {
					echo '<option value="' . esc_attr( $opt ) . '">' . esc_html( $opt ) . '</option>';
				}
				echo '</select>';
				break;

			case 'radio':
				echo '<div class="dzcod-radios">';
				foreach ( DZCOD_Settings::field_options( $f ) as $opt ) {
					echo '<label class="dzcod-radio"><input type="radio" name="' . esc_attr( $key ) . '" value="' . esc_attr( $opt ) . '"> <span>' . esc_html( $opt ) . '</span></label>';
				}
				echo '</div>';
				break;

			default:
				echo '<input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '" class="dzcod-input" placeholder="' . esc_attr( $f['placeholder'] ) . '"' . esc_attr( $req_attr ) . '>';
		}

		echo '<div class="dzcod-error" aria-live="polite"></div>';
		echo '</div>';
	}
}
