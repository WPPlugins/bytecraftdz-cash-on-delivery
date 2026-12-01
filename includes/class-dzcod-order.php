<?php
/**
 * AJAX order creation + order admin display.
 */

defined( 'ABSPATH' ) || exit;

class DZCOD_Order {

	public static function init() {
		add_action( 'wp_ajax_dzcod_place_order', array( __CLASS__, 'place_order' ) );
		add_action( 'wp_ajax_nopriv_dzcod_place_order', array( __CLASS__, 'place_order' ) );
		add_action( 'woocommerce_admin_order_data_after_shipping_address', array( __CLASS__, 'admin_order_details' ) );
		add_filter( 'woocommerce_email_order_meta_fields', array( __CLASS__, 'email_meta_fields' ), 10, 3 );
	}

	private static function fail( $message, $fields = array() ) {
		wp_send_json_error(
			array(
				'message' => $message,
				'fields'  => (object) $fields,
			)
		);
	}

	/**
	 * Resolve the product posted by the product form (fails with a JSON error).
	 *
	 * @return array{product: WC_Product, qty: int, args: array}
	 */
	private static function item_from_request( $in ) {
		$s = DZCOD_Settings::get();
		$t = $s['texts'];

		$product = wc_get_product( $in['product_id'] );
		if ( ! DZCOD_Frontend::is_enabled_for( $product ) || ! $product->is_purchasable() ) {
			self::fail( $t['msg_error'] );
		}

		$qty  = $s['general']['show_quantity'] ? max( 1, $in['quantity'] ) : 1;
		$item = $product;
		$args = array();

		if ( $product->is_type( 'variable' ) ) {
			$variation = wc_get_product( $in['variation_id'] );
			if ( ! $variation || ! $variation->is_type( 'variation' ) || $variation->get_parent_id() !== $product->get_id() || ! $variation->is_purchasable() ) {
				self::fail( $t['msg_variation'] );
			}

			$posted = $in['attributes'];
			$attrs  = array();
			foreach ( $variation->get_variation_attributes() as $akey => $aval ) {
				if ( '' === $aval ) { // "Any" attribute: take the customer's choice.
					$aval = isset( $posted[ $akey ] ) ? $posted[ $akey ] : '';
					if ( '' === $aval ) {
						self::fail( $t['msg_variation'] );
					}
				}
				$attrs[ $akey ] = $aval;
			}
			$item              = $variation;
			$args['variation'] = $attrs;
		}

		if ( ! $item->is_in_stock() ) {
			self::fail( $t['txt_out_of_stock'] );
		}

		// Quantity offer: fixed quantity and total price, computed here from the product settings.
		$total  = null;
		$offers = DZCOD_Settings::product_offers( $product );
		if ( $offers ) {
			$index = '' === $in['offer'] ? 0 : absint( $in['offer'] );
			if ( ! isset( $offers[ $index ] ) ) {
				self::fail( $t['msg_error'] );
			}
			$qty   = $offers[ $index ]['qty'];
			$total = (float) $offers[ $index ]['price'];
			if ( $item->managing_stock() && ! $item->backorders_allowed() && $qty > (int) $item->get_stock_quantity() ) {
				self::fail( $t['txt_out_of_stock'] );
			}
		} elseif ( $item->managing_stock() && ! $item->backorders_allowed() && $qty > (int) $item->get_stock_quantity() ) {
			$qty = max( 1, (int) $item->get_stock_quantity() );
		}

		return array(
			'product' => $item,
			'qty'     => $qty,
			'args'    => $args,
			'total'   => $total,
		);
	}

	/**
	 * Lines of the WooCommerce cart (fails when empty or not orderable).
	 *
	 * @return array<int, array{product: WC_Product, qty: int, args: array}>
	 */
	private static function items_from_cart() {
		$t = DZCOD_Settings::get( 'texts' );
		if ( ! WC()->cart || WC()->cart->is_empty() ) {
			self::fail( $t['txt_cart_empty'] );
		}

		$items = array();
		foreach ( WC()->cart->get_cart() as $line ) {
			$product = $line['data'];
			if ( ! $product instanceof WC_Product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
				self::fail( $t['txt_out_of_stock'] . ( $product instanceof WC_Product ? ': ' . $product->get_name() : '' ) );
			}
			$qty = max( 1, (int) $line['quantity'] );
			if ( $product->managing_stock() && ! $product->backorders_allowed() && $qty > (int) $product->get_stock_quantity() ) {
				self::fail( $t['txt_out_of_stock'] . ': ' . $product->get_name() );
			}
			$offer   = DZCOD_Settings::offer_price( $product, $qty );
			$items[] = array(
				'product' => $product,
				'qty'     => $qty,
				'args'    => ! empty( $line['variation'] ) ? array( 'variation' => $line['variation'] ) : array(),
				'total'   => $offer ? $offer['total'] : null,
			);
		}
		return $items;
	}

	public static function place_order() {
		$s   = DZCOD_Settings::get();
		$g   = $s['general'];
		$t   = $s['texts'];
		$sec = $s['security'];

		if ( ! $g['enabled'] ) {
			self::fail( $t['msg_error'] );
		}

		// --- Nonce & anti-spam ---------------------------------------------
		if ( ! DZCOD_Settings::verify_public_nonce() ) {
			self::fail( $t['msg_error'] );
		}

		// Every value is sanitized as it is read from the request.
		$in = array(
			'product_id'    => absint( DZCOD_Settings::posted( 'product_id' ) ),
			'variation_id'  => absint( DZCOD_Settings::posted( 'variation_id' ) ),
			'quantity'      => absint( DZCOD_Settings::posted( 'quantity' ) ),
			'attributes'    => DZCOD_Settings::posted_attributes(),
			'mode'          => sanitize_key( DZCOD_Settings::posted( 'mode' ) ),
			'delivery_type' => sanitize_key( DZCOD_Settings::posted( 'delivery_type' ) ),
			'company'       => sanitize_key( DZCOD_Settings::posted( 'company' ) ),
			'offer'         => sanitize_text_field( DZCOD_Settings::posted( 'offer' ) ),
		);

		if ( $sec['honeypot'] && '' !== DZCOD_Settings::posted( 'dzcod_hp' ) ) {
			self::fail( $t['msg_error'] );
		}
		if ( $sec['min_seconds'] > 0 && absint( DZCOD_Settings::posted( 'dzcod_elapsed' ) ) < (int) $sec['min_seconds'] ) {
			self::fail( $t['msg_error'] );
		}

		// --- Products: the whole cart, or the product of the form ------------
		$is_cart = 'cart' === $in['mode'];
		$items   = $is_cart ? self::items_from_cart() : array( self::item_from_request( $in ) );

		// --- Fields --------------------------------------------------------
		$data   = array();
		$custom = array();
		$errors = array();

		foreach ( $s['fields'] as $key => $f ) {
			if ( empty( $f['enabled'] ) || 'delivery_type' === $key || 'company' === $key ) {
				continue;
			}
			$type       = ! empty( $f['custom'] ) ? $f['type'] : $key;
			$val        = trim( DZCOD_Settings::posted( $key, in_array( $type, array( 'note', 'textarea' ), true ) ) );
			$in[ $key ] = $val;

			if ( '' === $val ) {
				if ( ! empty( $f['required'] ) ) {
					$errors[ $key ] = $t['msg_required'];
				}
				$data[ $key ] = '';
				continue;
			}

			switch ( $type ) {
				case 'phone':
				case 'phone2':
					$val = DZCOD_Settings::normalize_phone( $val );
					if ( $g['phone_validation'] && ! DZCOD_Settings::is_valid_phone( $val ) ) {
						$errors[ $key ] = $t['msg_phone'];
					}
					break;
				case 'email':
					if ( ! is_email( $val ) ) {
						$errors[ $key ] = $t['msg_email'];
					}
					break;
				case 'wilaya':
					$val   = absint( $val );
					if ( ! DZCOD_Settings::is_active_wilaya( $val ) ) {
						$errors[ $key ] = $t['msg_required'];
					}
					break;
				case 'select':
				case 'radio':
					if ( ! in_array( $val, DZCOD_Settings::field_options( $f ), true ) ) {
						$errors[ $key ] = $t['msg_required'];
					}
					break;
				case 'number':
					if ( ! is_numeric( $val ) ) {
						$errors[ $key ] = $t['msg_required'];
					}
					break;
			}

			$data[ $key ] = $val;
			if ( ! empty( $f['custom'] ) ) {
				$custom[ $f['label'] ? $f['label'] : $key ] = $val;
			}
		}

		$wilaya = ! empty( $data['wilaya'] ) ? (int) $data['wilaya'] : 0;
		$dtype  = $in['delivery_type'];
		if ( ! in_array( $dtype, DZCOD_Settings::delivery_types(), true ) ) {
			$errors['delivery_type'] = $t['msg_required'];
		}
		$company = DZCOD_Settings::company_key( $in['company'] );
		if ( ! isset( $errors['delivery_type'] ) && ! DZCOD_Settings::type_available( $wilaya, $dtype, $company, isset( $data['commune'] ) ? $data['commune'] : '' ) ) {
			$errors['delivery_type'] = $t['txt_unavailable'];
		}

		$errors = apply_filters( 'dzcod_validate_order', $errors, $data, $in );
		if ( $errors ) {
			self::fail( $t['msg_fix_errors'], $errors );
		}

		// --- Blocklists & rate limit --------------------------------------
		$phone = $data['phone'];
		$ip    = WC_Geolocation::get_ip_address();

		$blocked_ips = preg_split( '/\s+/', $sec['blocked_ips'], -1, PREG_SPLIT_NO_EMPTY );
		if ( DZCOD_Risk::is_blocked( $phone ) || ( $ip && in_array( $ip, $blocked_ips, true ) ) ) {
			self::fail( $t['msg_blocked'] );
		}
		if ( DZCOD_Risk::over_bad_threshold( $phone ) ) {
			DZCOD_Risk::set_blocked( $phone, true );
			self::fail( $t['msg_blocked'] );
		}

		// --- Duplicate orders ---------------------------------------------
		$duplicate = DZCOD_Risk::find_duplicate( $phone, wp_list_pluck( $items, 'product' ) );
		if ( $duplicate && 'block' === $sec['duplicate_action'] ) {
			self::fail( $t['msg_duplicate'] );
		}

		$rl_key = 'dzcod_rl_' . md5( $phone );
		$recent = array();
		if ( $sec['limit_orders'] > 0 && $sec['limit_hours'] > 0 ) {
			$window = (int) $sec['limit_hours'] * HOUR_IN_SECONDS;
			$recent = array_filter(
				(array) get_transient( $rl_key ),
				function ( $ts ) use ( $window ) {
					return is_numeric( $ts ) && $ts > time() - $window;
				}
			);
			if ( count( $recent ) >= (int) $sec['limit_orders'] ) {
				self::fail( $t['msg_limit'] );
			}
		}

		// --- Create the order ---------------------------------------------
		try {
			$order = wc_create_order(
				array(
					'status'      => 'pending',
					'customer_id' => get_current_user_id(),
					'created_via' => 'dzcod',
				)
			);
			if ( is_wp_error( $order ) ) {
				throw new Exception( $order->get_error_message() );
			}

			$offer_notes = array();
			foreach ( $items as $line ) {
				$args = $line['args'];
				if ( isset( $line['total'] ) && null !== $line['total'] ) {
					$args['subtotal'] = $line['total'];
					$args['total']    = $line['total'];
				}
				$order->add_product( $line['product'], $line['qty'], $args );
				if ( isset( $args['total'] ) ) {
					$offer_notes[] = ( count( $items ) > 1 ? $line['product']->get_name() . ': ' : '' ) . $line['qty'] . ' / ' . wc_format_decimal( $line['total'] );
				}
			}
			if ( $offer_notes ) {
				$order->update_meta_data( '_dzcod_offer', implode( ', ', $offer_notes ) );
			}

			$commune = isset( $data['commune'] ) ? $data['commune'] : '';
			$address = array(
				'first_name' => isset( $data['name'] ) ? $data['name'] : '',
				'phone'      => $phone,
				'email'      => isset( $data['email'] ) ? $data['email'] : '',
				'country'    => 'DZ',
				'state'      => $wilaya ? sprintf( 'DZ-%02d', $wilaya ) : '',
				'city'       => $commune,
				'address_1'  => isset( $data['address'] ) ? $data['address'] : '',
			);
			$address = apply_filters( 'dzcod_order_address', $address, $data );

			foreach ( $address as $prop => $value ) {
				if ( is_callable( array( $order, 'set_billing_' . $prop ) ) ) {
					$order->{'set_billing_' . $prop}( $value );
				}
				if ( 'email' !== $prop && is_callable( array( $order, 'set_shipping_' . $prop ) ) ) {
					$order->{'set_shipping_' . $prop}( $value );
				}
			}

			$order->set_customer_ip_address( $ip );
			$order->set_customer_user_agent( wc_get_user_agent() );
			if ( ! empty( $data['note'] ) ) {
				$order->set_customer_note( $data['note'] );
			}

			$gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
			$order->set_payment_method( 'cod' );
			$order->set_payment_method_title( isset( $gateways['cod'] ) ? $gateways['cod']->get_title() : __( 'Cash on delivery', 'bytecraftdz-cash-on-delivery' ) );

			// Shipping line, only when delivery prices are enabled (computed server side, never trusted from the browser).
			$type_label = 'home' === $dtype ? $s['shipping']['home_label'] : $s['shipping']['desk_label'];
			if ( DZCOD_Settings::prices_enabled() ) {
				$order->calculate_totals( false );
				$cost = DZCOD_Settings::shipping_cost( $wilaya, $dtype, (float) $order->get_subtotal(), $company, $commune );
				if ( null === $cost ) {
					$order->delete( true );
					self::fail( $t['msg_fix_errors'], array( 'wilaya' => $t['txt_unavailable'] ) );
				}
				$companies    = DZCOD_Settings::companies();
				$company_name = isset( $companies[ $company ] ) ? $companies[ $company ]['name'] : '';
				$ship         = new WC_Order_Item_Shipping();
				$ship->set_method_title( ( $company_name ? $company_name : $s['shipping']['method_title'] ) . ' - ' . $type_label );
				$ship->set_method_id( 'dzcod_' . $dtype );
				$ship->set_total( $cost );
				$order->add_item( $ship );
				$order->update_meta_data( '_dzcod_company', $company_name );
			}

			$order->update_meta_data( '_dzcod_delivery_type', $dtype );
			$order->update_meta_data( '_dzcod_wilaya', $wilaya );
			$order->update_meta_data( '_dzcod_commune', $commune );
			if ( ! empty( $data['phone2'] ) ) {
				$order->update_meta_data( '_dzcod_phone2', $data['phone2'] );
			}
			if ( $custom ) {
				$order->update_meta_data( '_dzcod_custom', $custom );
			}
			if ( $duplicate ) {
				$order->update_meta_data( '_dzcod_duplicate_of', $duplicate->get_id() );
			}

			$order->calculate_totals( wc_tax_enabled() );
			do_action( 'dzcod_before_order_status', $order, $data );

			$status = in_array( $g['order_status'], array( 'processing', 'on-hold', 'pending' ), true ) ? $g['order_status'] : 'processing';
			$order->update_status( $status, __( 'Order placed from the ByteCraftDZ COD form.', 'bytecraftdz-cash-on-delivery' ) );
			if ( $duplicate ) {
				$order->add_order_note(
					sprintf(
						/* translators: %s: order number. */
						__( 'ByteCraftDZ COD: possible duplicate of order #%s (same phone and product).', 'bytecraftdz-cash-on-delivery' ),
						$duplicate->get_order_number()
					)
				);
			}
		} catch ( Exception $e ) {
			wc_get_logger()->error( 'ByteCraftDZ COD order failed: ' . $e->getMessage(), array( 'source' => 'bytecraftdz-cod' ) );
			self::fail( $t['msg_error'] );
		}

		if ( $sec['limit_orders'] > 0 && $sec['limit_hours'] > 0 ) {
			$recent[] = time();
			set_transient( $rl_key, array_values( $recent ), (int) $sec['limit_hours'] * HOUR_IN_SECONDS );
		}

		if ( $is_cart && WC()->cart ) {
			WC()->cart->empty_cart();
		}

		do_action( 'dzcod_order_created', $order, $data );

		$redirect = '';
		if ( 'thankyou' === $g['after_submit'] ) {
			$redirect = $order->get_checkout_order_received_url();
		} elseif ( 'redirect' === $g['after_submit'] && $g['redirect_url'] ) {
			$redirect = add_query_arg( 'order', $order->get_id(), $g['redirect_url'] );
		}

		wp_send_json_success(
			apply_filters(
				'dzcod_order_response',
				array(
					'orderId'  => $order->get_id(),
					'total'    => (float) $order->get_total(),
					'currency' => $order->get_currency(),
					'redirect' => $redirect,
					'message'  => wp_kses_post( $t['success_message'] ),
				),
				$order
			)
		);
	}

	/** Extra info in the order edit screen. */
	public static function admin_order_details( $order ) {
		$dtype = $order->get_meta( '_dzcod_delivery_type' );
		if ( ! $dtype ) {
			return;
		}
		$s      = DZCOD_Settings::get( 'shipping' );
		$wilaya = (int) $order->get_meta( '_dzcod_wilaya' );

		echo '<div class="dzcod-order-info" style="clear:both;padding-top:8px"><h3>' . esc_html__( 'ByteCraftDZ COD', 'bytecraftdz-cash-on-delivery' ) . '</h3><p>';
		echo '<strong>' . esc_html__( 'Delivery:', 'bytecraftdz-cash-on-delivery' ) . '</strong> ' . esc_html( 'home' === $dtype ? $s['home_label'] : $s['desk_label'] ) . '<br>';
		if ( $order->get_meta( '_dzcod_company' ) ) {
			echo '<strong>' . esc_html__( 'Company:', 'bytecraftdz-cash-on-delivery' ) . '</strong> ' . esc_html( $order->get_meta( '_dzcod_company' ) ) . '<br>';
		}
		if ( $wilaya ) {
			echo '<strong>' . esc_html__( 'Wilaya:', 'bytecraftdz-cash-on-delivery' ) . '</strong> ' . esc_html( DZCOD_Settings::wilaya_label( $wilaya ) ) . '<br>';
		}
		if ( $order->get_meta( '_dzcod_commune' ) ) {
			echo '<strong>' . esc_html__( 'Commune:', 'bytecraftdz-cash-on-delivery' ) . '</strong> ' . esc_html( $order->get_meta( '_dzcod_commune' ) ) . '<br>';
		}
		if ( $order->get_meta( '_dzcod_phone2' ) ) {
			echo '<strong>' . esc_html__( 'Phone 2:', 'bytecraftdz-cash-on-delivery' ) . '</strong> ' . esc_html( $order->get_meta( '_dzcod_phone2' ) ) . '<br>';
		}
		if ( $order->get_meta( '_dzcod_offer' ) ) {
			echo '<strong>' . esc_html__( 'Quantity offer (qty / price):', 'bytecraftdz-cash-on-delivery' ) . '</strong> ' . esc_html( $order->get_meta( '_dzcod_offer' ) ) . '<br>';
		}
		$custom = $order->get_meta( '_dzcod_custom' );
		if ( is_array( $custom ) ) {
			foreach ( $custom as $label => $value ) {
				echo '<strong>' . esc_html( $label ) . ':</strong> ' . esc_html( $value ) . '<br>';
			}
		}
		echo '</p></div>';
	}

	/** Show delivery details in WooCommerce emails. */
	public static function email_meta_fields( $fields, $sent_to_admin, $order ) {
		$dtype = $order->get_meta( '_dzcod_delivery_type' );
		if ( ! $dtype ) {
			return $fields;
		}
		$s = DZCOD_Settings::get( 'shipping' );

		$fields['dzcod_delivery'] = array(
			'label' => __( 'Delivery', 'bytecraftdz-cash-on-delivery' ),
			'value' => 'home' === $dtype ? $s['home_label'] : $s['desk_label'],
		);
		if ( $order->get_meta( '_dzcod_company' ) ) {
			$fields['dzcod_company'] = array(
				'label' => __( 'Delivery company', 'bytecraftdz-cash-on-delivery' ),
				'value' => $order->get_meta( '_dzcod_company' ),
			);
		}
		if ( $order->get_meta( '_dzcod_phone2' ) ) {
			$fields['dzcod_phone2'] = array(
				'label' => __( 'Phone 2', 'bytecraftdz-cash-on-delivery' ),
				'value' => $order->get_meta( '_dzcod_phone2' ),
			);
		}
		$custom = $order->get_meta( '_dzcod_custom' );
		if ( is_array( $custom ) ) {
			foreach ( $custom as $label => $value ) {
				$fields[ 'dzcod_' . md5( $label ) ] = array(
					'label' => $label,
					'value' => $value,
				);
			}
		}
		return $fields;
	}
}
