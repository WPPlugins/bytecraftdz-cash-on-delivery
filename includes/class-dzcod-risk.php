<?php
/**
 * Fake-order protection: customer history, blocking, auto-block and duplicates.
 */

defined( 'ABSPATH' ) || exit;

class DZCOD_Risk {

	/** @var array<string, array> Per-request cache of phone histories. */
	private static $history = array();

	public static function init() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 10, 4 );

		if ( is_admin() ) {
			add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ), 10, 2 );
			add_action( 'admin_post_dzcod_block_phone', array( __CLASS__, 'handle_block_action' ) );
			add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
		}
	}

	// ---------------------------------------------------------------------
	// Statuses
	// ---------------------------------------------------------------------

	/** Statuses that count as a refused / fake order (without the wc- prefix). */
	public static function bad_statuses() {
		return (array) apply_filters( 'dzcod_bad_statuses', array( 'failed', 'cancelled' ) );
	}

	/** Statuses that count as a delivered order. */
	public static function good_statuses() {
		return (array) apply_filters( 'dzcod_good_statuses', array( 'completed' ) );
	}

	// ---------------------------------------------------------------------
	// History
	// ---------------------------------------------------------------------

	/**
	 * Past orders placed with a phone number.
	 *
	 * @param string $phone Normalized phone.
	 * @return array{total:int, good:int, bad:int, open:int, orders:WC_Order[]}
	 */
	public static function history( $phone ) {
		$phone = DZCOD_Settings::normalize_phone( $phone );
		if ( isset( self::$history[ $phone ] ) ) {
			return self::$history[ $phone ];
		}

		$out = array(
			'total'  => 0,
			'good'   => 0,
			'bad'    => 0,
			'open'   => 0,
			'orders' => array(),
		);
		if ( '' === $phone ) {
			return $out;
		}

		$orders = wc_get_orders(
			array(
				'billing_phone' => $phone,
				'limit'         => 200,
				'orderby'       => 'date',
				'order'         => 'DESC',
				'type'          => 'shop_order',
				'status'        => array_keys( wc_get_order_statuses() ),
			)
		);

		$bad  = self::bad_statuses();
		$good = self::good_statuses();
		foreach ( $orders as $order ) {
			$status = $order->get_status();
			if ( 'trash' === $status || 'checkout-draft' === $status ) {
				continue;
			}
			++$out['total'];
			if ( in_array( $status, $bad, true ) ) {
				++$out['bad'];
			} elseif ( in_array( $status, $good, true ) ) {
				++$out['good'];
			} else {
				++$out['open'];
			}
			$out['orders'][] = $order;
		}

		self::$history[ $phone ] = $out;
		return $out;
	}

	/**
	 * Risk level from a history.
	 *
	 * @return string new|trusted|caution|high
	 */
	public static function level( $h ) {
		if ( $h['bad'] > 0 && $h['bad'] >= $h['good'] ) {
			return 'high';
		}
		if ( $h['bad'] > 0 ) {
			return 'caution';
		}
		if ( $h['good'] > 0 ) {
			return 'trusted';
		}
		return 'new';
	}

	// ---------------------------------------------------------------------
	// Blocklist
	// ---------------------------------------------------------------------

	/** @return string[] Normalized blocked phones. */
	public static function blocked_phones() {
		$list = preg_split( '/\s+/', (string) DZCOD_Settings::get( 'security' )['blocked_phones'], -1, PREG_SPLIT_NO_EMPTY );
		return array_values( array_unique( array_map( array( 'DZCOD_Settings', 'normalize_phone' ), $list ) ) );
	}

	public static function is_blocked( $phone ) {
		$phone = DZCOD_Settings::normalize_phone( $phone );
		return '' !== $phone && in_array( $phone, self::blocked_phones(), true );
	}

	/**
	 * Add or remove a phone in the blocklist.
	 *
	 * @param string $phone Phone.
	 * @param bool   $block True to block, false to unblock.
	 * @return bool Whether the list changed.
	 */
	public static function set_blocked( $phone, $block ) {
		$phone = DZCOD_Settings::normalize_phone( $phone );
		if ( '' === $phone ) {
			return false;
		}
		$list = self::blocked_phones();
		$has  = in_array( $phone, $list, true );
		if ( $block === $has ) {
			return false;
		}
		$list = $block ? array_merge( $list, array( $phone ) ) : array_diff( $list, array( $phone ) );

		$saved = DZCOD_Settings::raw();
		if ( ! isset( $saved['security'] ) || ! is_array( $saved['security'] ) ) {
			$saved['security'] = DZCOD_Settings::get( 'security' );
		}
		$saved['security']['blocked_phones'] = implode( "\n", $list );
		update_option( DZCOD_Settings::OPTION, $saved );
		DZCOD_Settings::flush_cache();
		return true;
	}

	// ---------------------------------------------------------------------
	// Checks used when an order is placed
	// ---------------------------------------------------------------------

	/** True when the phone reached the auto-block threshold of refused orders. */
	public static function over_bad_threshold( $phone ) {
		$max = (int) DZCOD_Settings::get( 'security' )['auto_block_after'];
		return $max > 0 && self::history( $phone )['bad'] >= $max;
	}

	/**
	 * Recent open or delivered order from the same phone with one of the same products.
	 *
	 * @param string       $phone       Normalized phone.
	 * @param WC_Product[] $products    Ordered products (variations or simple).
	 * @return WC_Order|null
	 */
	public static function find_duplicate( $phone, $products ) {
		$hours = (int) DZCOD_Settings::get( 'security' )['duplicate_hours'];
		if ( $hours <= 0 || '' === $phone ) {
			return null;
		}

		$ids = array();
		foreach ( $products as $product ) {
			$ids[] = $product->get_id();
			if ( $product->get_parent_id() ) {
				$ids[] = $product->get_parent_id();
			}
		}

		$since = time() - $hours * HOUR_IN_SECONDS;
		$bad   = self::bad_statuses();
		foreach ( self::history( $phone )['orders'] as $order ) {
			$created = $order->get_date_created();
			if ( ! $created || $created->getTimestamp() < $since ) {
				break; // Orders are newest first.
			}
			if ( in_array( $order->get_status(), $bad, true ) ) {
				continue;
			}
			foreach ( $order->get_items() as $item ) {
				if ( in_array( (int) $item->get_product_id(), $ids, true ) || in_array( (int) $item->get_variation_id(), $ids, true ) ) {
					return $order;
				}
			}
		}
		return null;
	}

	// ---------------------------------------------------------------------
	// Auto-block when an order is refused
	// ---------------------------------------------------------------------

	public static function on_status_changed( $order_id, $from, $to, $order ) {
		if ( ! in_array( $to, self::bad_statuses(), true ) || ! $order instanceof WC_Order ) {
			return;
		}
		$phone = DZCOD_Settings::normalize_phone( $order->get_billing_phone() );
		if ( '' === $phone || self::is_blocked( $phone ) ) {
			return;
		}
		unset( self::$history[ $phone ] );
		if ( self::over_bad_threshold( $phone ) && self::set_blocked( $phone, true ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: phone number, 2: number of refused orders. */
					__( 'ByteCraftDZ COD: %1$s was blocked automatically after %2$d refused or cancelled orders.', 'bytecraftdz-cash-on-delivery' ),
					$phone,
					self::history( $phone )['bad']
				)
			);
		}
	}

	// ---------------------------------------------------------------------
	// Order screen: "Customer risk" box
	// ---------------------------------------------------------------------

	public static function add_meta_box( $post_type, $post_or_order = null ) {
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}
		add_meta_box( 'dzcod-risk', __( 'Customer risk (ByteCraftDZ COD)', 'bytecraftdz-cash-on-delivery' ), array( __CLASS__, 'render_meta_box' ), array_unique( $screens ), 'side', 'high' );
	}

	public static function render_meta_box( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order instanceof WP_Post ? $post_or_order->ID : 0 );
		if ( ! $order ) {
			return;
		}
		$phone = DZCOD_Settings::normalize_phone( $order->get_billing_phone() );
		if ( '' === $phone ) {
			echo '<p>' . esc_html__( 'No phone number on this order.', 'bytecraftdz-cash-on-delivery' ) . '</p>';
			return;
		}

		$h       = self::history( $phone );
		$level   = self::level( $h );
		$blocked = self::is_blocked( $phone );
		$labels  = array(
			'new'     => array( __( 'New customer', 'bytecraftdz-cash-on-delivery' ), '#646970' ),
			'trusted' => array( __( 'Trusted customer', 'bytecraftdz-cash-on-delivery' ), '#008a20' ),
			'caution' => array( __( 'Caution', 'bytecraftdz-cash-on-delivery' ), '#dba617' ),
			'high'    => array( __( 'High risk', 'bytecraftdz-cash-on-delivery' ), '#d63638' ),
		);

		echo '<p><strong>' . esc_html( $phone ) . '</strong></p>';
		echo '<p><span style="display:inline-block;padding:2px 10px;border-radius:12px;color:#fff;font-weight:600;background:' . esc_attr( $labels[ $level ][1] ) . '">' . esc_html( $labels[ $level ][0] ) . '</span>';
		if ( $blocked ) {
			echo ' <span style="display:inline-block;padding:2px 10px;border-radius:12px;color:#fff;font-weight:600;background:#1d2327">' . esc_html__( 'Blocked', 'bytecraftdz-cash-on-delivery' ) . '</span>';
		}
		echo '</p>';

		echo '<table class="widefat striped" style="margin-bottom:10px"><tbody>';
		$rows = array(
			__( 'Orders', 'bytecraftdz-cash-on-delivery' )             => $h['total'],
			__( 'Delivered', 'bytecraftdz-cash-on-delivery' )          => $h['good'],
			__( 'Refused / cancelled', 'bytecraftdz-cash-on-delivery' ) => $h['bad'],
			__( 'In progress', 'bytecraftdz-cash-on-delivery' )        => $h['open'],
		);
		foreach ( $rows as $label => $count ) {
			echo '<tr><td>' . esc_html( $label ) . '</td><td style="text-align:end"><strong>' . esc_html( (string) $count ) . '</strong></td></tr>';
		}
		echo '</tbody></table>';

		$dup = (int) $order->get_meta( '_dzcod_duplicate_of' );
		if ( $dup ) {
			$dup_order = wc_get_order( $dup );
			echo '<p style="color:#d63638">' . esc_html__( 'Possible duplicate of', 'bytecraftdz-cash-on-delivery' ) . ' ';
			if ( $dup_order ) {
				echo '<a href="' . esc_url( $dup_order->get_edit_order_url() ) . '">#' . esc_html( $dup_order->get_order_number() ) . '</a>';
			} else {
				echo '#' . esc_html( (string) $dup );
			}
			echo '</p>';
		}

		$others = array_filter(
			$h['orders'],
			function ( $o ) use ( $order ) {
				return $o->get_id() !== $order->get_id();
			}
		);
		if ( $others ) {
			echo '<p><strong>' . esc_html__( 'Other orders', 'bytecraftdz-cash-on-delivery' ) . '</strong></p><ul style="margin-top:0">';
			foreach ( array_slice( $others, 0, 5 ) as $o ) {
				$date = $o->get_date_created();
				echo '<li><a href="' . esc_url( $o->get_edit_order_url() ) . '">#' . esc_html( $o->get_order_number() ) . '</a> &middot; ' . esc_html( wc_get_order_status_name( $o->get_status() ) ) . ( $date ? ' &middot; ' . esc_html( $date->date_i18n( get_option( 'date_format' ) ) ) : '' ) . '</li>';
			}
			echo '</ul>';
		}

		$url = wp_nonce_url(
			add_query_arg(
				array(
					'action'   => 'dzcod_block_phone',
					'order_id' => $order->get_id(),
					'block'    => $blocked ? 0 : 1,
				),
				admin_url( 'admin-post.php' )
			),
			'dzcod_block_phone_' . $order->get_id()
		);
		if ( $blocked ) {
			echo '<a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Unblock this phone', 'bytecraftdz-cash-on-delivery' ) . '</a>';
		} else {
			echo '<a class="button button-link-delete" style="border:1px solid #d63638;padding:0 10px" href="' . esc_url( $url ) . '" onclick="return confirm(\'' . esc_js( __( 'Block this phone number? New orders from it will be refused.', 'bytecraftdz-cash-on-delivery' ) ) . '\');">' . esc_html__( 'Block this phone', 'bytecraftdz-cash-on-delivery' ) . '</a>';
		}
	}

	public static function handle_block_action() {
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		check_admin_referer( 'dzcod_block_phone_' . $order_id );
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'bytecraftdz-cash-on-delivery' ) );
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wp_die( esc_html__( 'Order not found.', 'bytecraftdz-cash-on-delivery' ) );
		}

		$block = ! empty( $_GET['block'] );
		$phone = DZCOD_Settings::normalize_phone( $order->get_billing_phone() );
		if ( self::set_blocked( $phone, $block ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: phone number. */
					$block ? __( 'ByteCraftDZ COD: %s was added to the blocked phones.', 'bytecraftdz-cash-on-delivery' ) : __( 'ByteCraftDZ COD: %s was removed from the blocked phones.', 'bytecraftdz-cash-on-delivery' ),
					$phone
				),
				0,
				true
			);
		}

		wp_safe_redirect( add_query_arg( 'dzcod_blocked', $block ? 1 : 0, $order->get_edit_order_url() ) );
		exit;
	}

	public static function admin_notice() {
		if ( ! isset( $_GET['dzcod_blocked'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
			return;
		}
		$blocked = '1' === sanitize_text_field( wp_unslash( $_GET['dzcod_blocked'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $blocked ? __( 'The phone number was blocked.', 'bytecraftdz-cash-on-delivery' ) : __( 'The phone number was unblocked.', 'bytecraftdz-cash-on-delivery' ) ) . '</p></div>';
	}
}
