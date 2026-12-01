<?php
/**
 * Cart mode: "Add to cart" from the COD form + a COD form on the cart page
 * that turns the whole cart into one order.
 */

defined( 'ABSPATH' ) || exit;

class DZCOD_Cart {

	public static function init() {
		add_action( 'wp_ajax_dzcod_add_to_cart', array( __CLASS__, 'ajax_add' ) );
		add_action( 'wp_ajax_nopriv_dzcod_add_to_cart', array( __CLASS__, 'ajax_add' ) );
		add_action( 'wp_ajax_dzcod_cart_update', array( __CLASS__, 'ajax_update' ) );
		add_action( 'wp_ajax_nopriv_dzcod_cart_update', array( __CLASS__, 'ajax_update' ) );

		add_shortcode( 'dzcod_cart', array( __CLASS__, 'shortcode' ) );
		add_filter( 'the_content', array( __CLASS__, 'cart_page_content' ), 20 );
		add_action( 'template_redirect', array( __CLASS__, 'redirect_checkout' ) );
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'apply_offers' ), 20 );
	}

	/** Quantity offers also count in the WooCommerce cart totals (mini cart, blocks). */
	public static function apply_offers( $cart ) {
		if ( ! self::enabled() || ! $cart instanceof WC_Cart ) {
			return;
		}
		foreach ( $cart->get_cart() as $line ) {
			$price = DZCOD_Settings::offer_price( $line['data'], $line['quantity'] );
			if ( $price ) {
				$line['data']->set_price( $price['total'] / (int) $line['quantity'] );
			}
		}
	}

	/** Value of the pieces just added (for the pixels), offers included. */
	private static function added_value( $product, $qty ) {
		$offer = DZCOD_Settings::offer_price( $product, $qty );
		return $offer ? $offer['total'] : (float) wc_get_price_to_display( $product ) * $qty;
	}

	/** Displayed total of a cart line, offers included. */
	public static function line_total( $line ) {
		$price = DZCOD_Settings::offer_price( $line['data'], $line['quantity'] );
		if ( $price ) {
			return $price['total'];
		}
		return (float) wc_get_price_to_display( $line['data'] ) * (int) $line['quantity'];
	}

	public static function enabled() {
		$g = DZCOD_Settings::get( 'general' );
		return $g['enabled'] && $g['cart_enabled'];
	}

	/** The cart page shows our cart + COD form instead of the WooCommerce cart. */
	public static function cart_page_content( $content ) {
		if ( self::enabled() && is_cart() && in_the_loop() && is_main_query() ) {
			return self::shortcode();
		}
		return $content;
	}

	/** Checkout is replaced by the cart page (the thank-you and pay pages stay). */
	public static function redirect_checkout() {
		if ( self::enabled() && is_checkout() && ! is_wc_endpoint_url( 'order-received' ) && ! is_wc_endpoint_url( 'order-pay' )
			&& apply_filters( 'dzcod_redirect_checkout', true ) ) {
			wp_safe_redirect( wc_get_cart_url() );
			exit;
		}
	}

	// ---------------------------------------------------------------------
	// AJAX
	// ---------------------------------------------------------------------

	public static function ajax_add() {
		$t = DZCOD_Settings::get( 'texts' );

		if ( ! self::enabled() || ! WC()->cart || ! DZCOD_Settings::verify_public_nonce() ) {
			wp_send_json_error( array( 'message' => $t['msg_error'] ) );
		}

		$product = wc_get_product( absint( DZCOD_Settings::posted( 'product_id' ) ) );
		if ( ! DZCOD_Frontend::is_enabled_for( $product ) || ! $product->is_purchasable() ) {
			wp_send_json_error( array( 'message' => $t['msg_error'] ) );
		}

		$qty          = max( 1, absint( DZCOD_Settings::posted( 'quantity' ) ) );
		$variation_id = 0;
		$attrs        = array();

		if ( $product->is_type( 'variable' ) ) {
			$variation = wc_get_product( absint( DZCOD_Settings::posted( 'variation_id' ) ) );
			if ( ! $variation || $variation->get_parent_id() !== $product->get_id() ) {
				wp_send_json_error( array( 'message' => $t['msg_variation'] ) );
			}
			$variation_id = $variation->get_id();
			$posted       = DZCOD_Settings::posted_attributes();
			foreach ( $variation->get_variation_attributes() as $key => $value ) {
				$attrs[ $key ] = '' === $value ? ( isset( $posted[ $key ] ) ? $posted[ $key ] : '' ) : $value;
				if ( '' === $attrs[ $key ] ) {
					wp_send_json_error( array( 'message' => $t['msg_variation'] ) );
				}
			}
		}

		$key = WC()->cart->add_to_cart( $product->get_id(), $qty, $variation_id, $attrs );
		if ( ! $key ) {
			// WooCommerce explains why (stock...) in its notices.
			$notices = wc_get_notices( 'error' );
			wc_clear_notices();
			$message = $notices ? wp_strip_all_tags( $notices[0]['notice'] ) : $t['msg_error'];
			wp_send_json_error( array( 'message' => $message ) );
		}
		wc_clear_notices();

		wp_send_json_success(
			array(
				'count'    => WC()->cart->get_cart_contents_count(),
				'cartUrl'  => wc_get_cart_url(),
				'message'  => $t['txt_added'],
				'value'    => self::added_value( $variation_id ? wc_get_product( $variation_id ) : $product, $qty ),
				'currency' => get_woocommerce_currency(),
			)
		);
	}

	/** Change a line quantity (0 = remove). */
	public static function ajax_update() {
		if ( ! WC()->cart || ! DZCOD_Settings::verify_public_nonce() ) {
			wp_send_json_error();
		}
		$key = sanitize_key( DZCOD_Settings::posted( 'key' ) );
		$qty = absint( DZCOD_Settings::posted( 'quantity' ) );

		if ( $key && WC()->cart->get_cart_item( $key ) ) {
			if ( $qty > 0 ) {
				$line    = WC()->cart->get_cart_item( $key );
				$product = $line['data'];
				if ( $product->managing_stock() && ! $product->backorders_allowed() ) {
					$qty = min( $qty, max( 1, (int) $product->get_stock_quantity() ) );
				}
				WC()->cart->set_quantity( $key, $qty, true );
			} else {
				WC()->cart->remove_cart_item( $key );
			}
		}
		WC()->cart->calculate_totals();
		wc_clear_notices();

		wp_send_json_success( self::state() );
	}

	/** Items HTML + numbers after a change. */
	private static function state() {
		ob_start();
		self::items();
		return array(
			'html'     => ob_get_clean(),
			'subtotal' => self::subtotal(),
			'count'    => WC()->cart->get_cart_contents_count(),
			'empty'    => WC()->cart->is_empty(),
		);
	}

	/** Products subtotal as displayed (same rule as the product form). */
	private static function subtotal() {
		$total = 0.0;
		foreach ( WC()->cart->get_cart() as $line ) {
			$total += self::line_total( $line );
		}
		return $total;
	}

	// ---------------------------------------------------------------------
	// Rendering
	// ---------------------------------------------------------------------

	public static function shortcode() {
		if ( ! WC()->cart ) {
			return '';
		}
		$settings = DZCOD_Settings::get();
		$t        = $settings['texts'];

		if ( WC()->cart->is_empty() ) {
			return '<div class="dzcod-cart-empty"><p>' . esc_html( $t['txt_cart_empty'] ) . '</p><a class="button dzcod-continue" href="' . esc_url( wc_get_page_permalink( 'shop' ) ) . '">' . esc_html( $t['txt_continue'] ) . '</a></div>';
		}

		$wrap = DZCOD_Frontend::begin_form( 'dzcod-cart', array( 'dzcod-cart-wrap' ) );

		ob_start();
		DZCOD_Frontend::template(
			'cart.php',
			array(
				'settings'     => $settings,
				'form_id'      => $wrap['id'],
				'dir'          => $wrap['dir'],
				'wrap_classes' => $wrap['classes'],
				'cart_data'    => array(
					'type'     => 'cart',
					'subtotal' => self::subtotal(),
					'count'    => WC()->cart->get_cart_contents_count(),
				),
			)
		);
		return ob_get_clean();
	}

	/** Cart lines. */
	public static function items() {
		$t = DZCOD_Settings::get( 'texts' );
		foreach ( WC()->cart->get_cart() as $key => $line ) {
			$product = $line['data'];
			if ( ! $product instanceof WC_Product ) {
				continue;
			}
			$link  = $product->is_visible() ? $product->get_permalink( $line ) : '';
			$meta  = wc_get_formatted_cart_item_data( $line, true );
			$max   = $product->managing_stock() && ! $product->backorders_allowed() ? (int) $product->get_stock_quantity() : 0;
			$offer = DZCOD_Settings::offer_price( $product, $line['quantity'] );
			$fresh = $offer ? wc_get_product( $product->get_id() ) : null;
			$price = (float) wc_get_price_to_display( $fresh ? $fresh : $product );
			$full  = $price * (int) $line['quantity'];
			$total = $offer ? $offer['total'] : $full;
			?>
			<div class="dzcod-cart-item" data-key="<?php echo esc_attr( $key ); ?>">
				<div class="dzcod-cart-thumb"><?php echo wp_kses_post( $product->get_image( 'woocommerce_gallery_thumbnail' ) ); ?></div>
				<div class="dzcod-cart-info">
					<div class="dzcod-cart-name">
						<?php if ( $link ) : ?>
							<a href="<?php echo esc_url( $link ); ?>"><?php echo esc_html( $product->get_name() ); ?></a>
						<?php else : ?>
							<?php echo esc_html( $product->get_name() ); ?>
						<?php endif; ?>
					</div>
					<?php if ( $meta ) : ?>
						<div class="dzcod-cart-meta"><?php echo esc_html( trim( preg_replace( '/\s+/', ' ', $meta ) ) ); ?></div>
					<?php endif; ?>
					<div class="dzcod-cart-unit"><?php echo wp_kses_post( wc_price( $price ) ); ?></div>
				</div>
				<div class="dzcod-cart-controls">
					<div class="dzcod-qty dzcod-cart-qty">
						<button type="button" class="dzcod-qty-btn" data-step="1" aria-label="+">+</button>
						<input type="number" class="dzcod-qty-input" value="<?php echo esc_attr( $line['quantity'] ); ?>" min="1" <?php echo $max ? 'max="' . esc_attr( $max ) . '"' : ''; ?> inputmode="numeric" aria-label="<?php echo esc_attr( $t['txt_quantity'] ); ?>">
						<button type="button" class="dzcod-qty-btn" data-step="-1" aria-label="-">&minus;</button>
					</div>
					<div class="dzcod-cart-line">
						<?php if ( $offer ) : ?>
							<del><?php echo wp_kses_post( wc_price( $full ) ); ?></del>
						<?php endif; ?>
						<?php echo wp_kses_post( wc_price( $total ) ); ?>
					</div>
					<button type="button" class="dzcod-cart-remove" aria-label="<?php echo esc_attr( $t['txt_remove'] ); ?>" title="<?php echo esc_attr( $t['txt_remove'] ); ?>">&times;</button>
				</div>
			</div>
			<?php
		}
	}
}
