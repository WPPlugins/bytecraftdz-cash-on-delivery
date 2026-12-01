<?php
/**
 * Abandoned orders: customers who typed their phone number but did not submit the form.
 */

defined( 'ABSPATH' ) || exit;

class DZCOD_Leads {

	const POST_TYPE = 'dzcod_lead';
	const CRON_HOOK = 'dzcod_purge_leads';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_post_type' ) );
		add_action( 'wp_ajax_dzcod_save_lead', array( __CLASS__, 'save_lead' ) );
		add_action( 'wp_ajax_nopriv_dzcod_save_lead', array( __CLASS__, 'save_lead' ) );
		add_action( 'dzcod_order_created', array( __CLASS__, 'on_order_created' ), 10, 2 );
		add_action( self::CRON_HOOK, array( __CLASS__, 'purge' ) );
		add_action( 'dzcod_before_submit', array( __CLASS__, 'consent_notice' ), 20, 0 );
		add_action( 'dzcod_cart_form_end', array( __CLASS__, 'consent_notice' ), 20, 0 );
		add_action( 'admin_post_dzcod_lead', array( __CLASS__, 'handle_admin_action' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );

		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	public static function enabled() {
		return (bool) DZCOD_Settings::get( 'leads' )['enabled'];
	}

	public static function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'public'              => false,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'can_export'          => false,
				'supports'            => array( 'title' ),
				'label'               => __( 'Abandoned orders', 'bytecraftdz-cash-on-delivery' ),
			)
		);
	}

	/** Notice shown under the form when capture is on. */
	public static function consent_notice() {
		$leads = DZCOD_Settings::get( 'leads' );
		$text  = DZCOD_Settings::get( 'texts' )['txt_consent'];
		if ( $leads['enabled'] && $leads['show_consent'] && '' !== $text ) {
			echo '<p class="dzcod-consent">' . esc_html( $text ) . '</p>';
		}
	}

	// ---------------------------------------------------------------------
	// Capture (AJAX)
	// ---------------------------------------------------------------------

	public static function save_lead() {
		if ( ! self::enabled() || ! DZCOD_Settings::verify_public_nonce() ) {
			wp_send_json_error();
		}
		$sec = DZCOD_Settings::get( 'security' );
		if ( $sec['honeypot'] && '' !== DZCOD_Settings::posted( 'dzcod_hp' ) ) {
			wp_send_json_error();
		}

		$phone = DZCOD_Settings::normalize_phone( DZCOD_Settings::posted( 'phone' ) );
		if ( ! DZCOD_Settings::is_valid_phone( $phone ) || DZCOD_Risk::is_blocked( $phone ) ) {
			wp_send_json_error();
		}

		// At most 20 saves per IP and hour.
		$ip     = WC_Geolocation::get_ip_address();
		$rl_key = 'dzcod_lead_rl_' . md5( (string) $ip );
		$count  = (int) get_transient( $rl_key );
		if ( $count >= 20 ) {
			wp_send_json_error();
		}
		set_transient( $rl_key, $count + 1, HOUR_IN_SECONDS );

		// A save that arrives just after the order went through is not an abandoned order.
		$recent = wc_get_orders(
			array(
				'billing_phone' => $phone,
				'date_created'  => '>' . ( time() - 10 * MINUTE_IN_SECONDS ),
				'limit'         => 1,
				'return'        => 'ids',
				'type'          => 'shop_order',
			)
		);
		if ( $recent ) {
			wp_send_json_success();
		}

		$product_id = absint( DZCOD_Settings::posted( 'product_id' ) );
		$product    = $product_id ? wc_get_product( $product_id ) : null;
		$data       = array(
			'phone'        => $phone,
			'name'         => DZCOD_Settings::posted( 'name' ),
			'wilaya'       => absint( DZCOD_Settings::posted( 'wilaya' ) ),
			'commune'      => DZCOD_Settings::posted( 'commune' ),
			'address'      => DZCOD_Settings::posted( 'address' ),
			'product_id'   => $product ? $product->get_id() : 0,
			'variation_id' => absint( DZCOD_Settings::posted( 'variation_id' ) ),
			'quantity'     => max( 1, absint( DZCOD_Settings::posted( 'quantity' ) ) ),
			'cart'         => 'cart' === DZCOD_Settings::posted( 'mode' ) ? 1 : 0,
		);
		if ( $data['cart'] ) {
			$data['cart_items'] = self::cart_summary();
		}

		$existing = self::find( $phone, $data['product_id'] );
		$post     = array(
			'post_type'   => self::POST_TYPE,
			'post_status' => 'publish',
			'post_title'  => $phone,
		);
		if ( $existing ) {
			$post['ID'] = $existing;
			$id         = wp_update_post( $post, true );
		} else {
			$id = wp_insert_post( $post, true );
		}
		if ( is_wp_error( $id ) || ! $id ) {
			wp_send_json_error();
		}
		foreach ( $data as $key => $value ) {
			update_post_meta( $id, '_' . $key, $value );
		}
		wp_send_json_success();
	}

	/** "Name × qty, Name × qty" for the current cart. */
	private static function cart_summary() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return '';
		}
		$parts = array();
		foreach ( WC()->cart->get_cart() as $line ) {
			if ( empty( $line['data'] ) || ! $line['data'] instanceof WC_Product ) {
				continue;
			}
			$qty     = (int) $line['quantity'];
			$parts[] = wp_strip_all_tags( $line['data']->get_name() ) . ( $qty > 1 ? ' × ' . $qty : '' );
		}
		return implode( ', ', $parts );
	}

	/** Lead id for a phone (and product), or 0. */
	private static function find( $phone, $product_id = null ) {
		$meta = array(
			array(
				'key'   => '_phone',
				'value' => $phone,
			),
		);
		if ( null !== $product_id ) {
			$meta[] = array(
				'key'   => '_product_id',
				'value' => (int) $product_id,
			);
		}
		$ids = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- small private table of leads.
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/** The customer ordered: remove their abandoned orders. */
	public static function on_order_created( $order, $data ) {
		$phone = DZCOD_Settings::normalize_phone( $order->get_billing_phone() );
		if ( '' === $phone ) {
			return;
		}
		while ( $id = self::find( $phone ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition
			wp_delete_post( $id, true );
		}
	}

	/** Daily: delete leads older than the retention period. */
	public static function purge() {
		$days = max( 1, (int) DZCOD_Settings::get( 'leads' )['keep_days'] );
		$ids  = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => 500,
				'fields'         => 'ids',
				'date_query'     => array(
					array(
						'before' => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ),
						'column' => 'post_date_gmt',
					),
				),
			)
		);
		foreach ( $ids as $id ) {
			wp_delete_post( $id, true );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	// ---------------------------------------------------------------------
	// Privacy: Tools > Erase Personal Data (matches by phone number given as the request)
	// ---------------------------------------------------------------------

	public static function register_eraser( $erasers ) {
		$erasers['bytecraftdz-cod-leads'] = array(
			'eraser_friendly_name' => __( 'ByteCraftDZ COD abandoned orders', 'bytecraftdz-cash-on-delivery' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	public static function erase( $email_or_phone, $page = 1 ) {
		$removed = false;
		$phone   = DZCOD_Settings::normalize_phone( $email_or_phone );
		if ( DZCOD_Settings::is_valid_phone( $phone ) ) {
			while ( $id = self::find( $phone ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition
				wp_delete_post( $id, true );
				$removed = true;
			}
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	// ---------------------------------------------------------------------
	// Admin tab
	// ---------------------------------------------------------------------

	public static function admin_tab( $s ) {
		$l = $s['leads'];
		echo '<table class="form-table">';
		DZCOD_Admin::print_row( __( 'Capture abandoned orders', 'bytecraftdz-cash-on-delivery' ), DZCOD_Admin::field( 'checkbox', 'leads', 'enabled', $l['enabled'], __( 'Save the phone number and details when a customer fills the form without submitting it', 'bytecraftdz-cash-on-delivery' ) ), __( 'Saved when a valid phone number is typed. Removed automatically when the customer places the order.', 'bytecraftdz-cash-on-delivery' ) );
		DZCOD_Admin::print_row( __( 'Consent notice', 'bytecraftdz-cash-on-delivery' ), DZCOD_Admin::field( 'checkbox', 'leads', 'show_consent', $l['show_consent'], __( 'Show the consent notice under the form', 'bytecraftdz-cash-on-delivery' ) ), __( 'Edit the text in the Texts tab. Keep it on: customers must know their number is saved before they submit.', 'bytecraftdz-cash-on-delivery' ) );
		DZCOD_Admin::print_row( __( 'Keep for', 'bytecraftdz-cash-on-delivery' ), DZCOD_Admin::field( 'number', 'leads', 'keep_days', $l['keep_days'], 'min="1" max="365"' ) . ' ' . esc_html__( 'days', 'bytecraftdz-cash-on-delivery' ), __( 'Older entries are deleted every day.', 'bytecraftdz-cash-on-delivery' ) );
		echo '</table>';

		$ids = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => 200,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'fields'         => 'ids',
			)
		);

		echo '<h2>' . esc_html__( 'Abandoned orders', 'bytecraftdz-cash-on-delivery' ) . ' (' . esc_html( (string) count( $ids ) ) . ')</h2>';
		if ( ! $ids ) {
			echo '<p>' . esc_html__( 'No abandoned orders.', 'bytecraftdz-cash-on-delivery' ) . '</p>';
			return;
		}

		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Date', 'bytecraftdz-cash-on-delivery' ), __( 'Name', 'bytecraftdz-cash-on-delivery' ), __( 'Phone', 'bytecraftdz-cash-on-delivery' ), __( 'Wilaya / commune', 'bytecraftdz-cash-on-delivery' ), __( 'Product', 'bytecraftdz-cash-on-delivery' ), __( 'Actions', 'bytecraftdz-cash-on-delivery' ) ) as $col ) {
			echo '<th>' . esc_html( $col ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $ids as $id ) {
			$phone   = (string) get_post_meta( $id, '_phone', true );
			$wilaya  = (int) get_post_meta( $id, '_wilaya', true );
			$commune = (string) get_post_meta( $id, '_commune', true );
			$pid     = (int) get_post_meta( $id, '_variation_id', true );
			$pid     = $pid ? $pid : (int) get_post_meta( $id, '_product_id', true );
			$product = $pid ? wc_get_product( $pid ) : null;
			$qty     = (int) get_post_meta( $id, '_quantity', true );
			$intl    = '213' . substr( $phone, 1 );

			echo '<tr>';
			echo '<td>' . esc_html( get_the_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $id ) ) . '</td>';
			echo '<td>' . esc_html( (string) get_post_meta( $id, '_name', true ) ) . '</td>';
			echo '<td dir="ltr"><a href="' . esc_url( 'tel:' . $phone ) . '">' . esc_html( $phone ) . '</a> &middot; <a href="' . esc_url( 'https://wa.me/' . $intl ) . '" target="_blank" rel="noopener noreferrer">WhatsApp</a></td>';
			echo '<td>' . esc_html( trim( ( $wilaya ? DZCOD_Settings::wilaya_label( $wilaya ) : '' ) . ( $commune ? ' / ' . $commune : '' ), ' /' ) ) . '</td>';
			echo '<td>';
			if ( get_post_meta( $id, '_cart', true ) ) {
				esc_html_e( 'Cart', 'bytecraftdz-cash-on-delivery' );
				$items = (string) get_post_meta( $id, '_cart_items', true );
				if ( '' !== $items ) {
					echo ': ' . esc_html( $items );
				}
			} elseif ( $product ) {
				echo '<a href="' . esc_url( get_permalink( $product->get_parent_id() ? $product->get_parent_id() : $product->get_id() ) ) . '" target="_blank">' . esc_html( $product->get_name() ) . '</a>' . ( $qty > 1 ? ' &times; ' . esc_html( (string) $qty ) : '' );
			}
			echo '</td>';
			$del = wp_nonce_url( add_query_arg( array( 'action' => 'dzcod_lead', 'do' => 'delete', 'lead' => $id ), admin_url( 'admin-post.php' ) ), 'dzcod_lead_' . $id );
			echo '<td><a class="button button-small" href="' . esc_url( $del ) . '">' . esc_html__( 'Delete', 'bytecraftdz-cash-on-delivery' ) . '</a></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';

		$all = wp_nonce_url( add_query_arg( array( 'action' => 'dzcod_lead', 'do' => 'delete_all', 'lead' => 0 ), admin_url( 'admin-post.php' ) ), 'dzcod_lead_0' );
		echo '<p><a class="button" href="' . esc_url( $all ) . '" onclick="return confirm(\'' . esc_js( __( 'Delete all abandoned orders?', 'bytecraftdz-cash-on-delivery' ) ) . '\');">' . esc_html__( 'Delete all', 'bytecraftdz-cash-on-delivery' ) . '</a></p>';
	}

	public static function handle_admin_action() {
		$lead = isset( $_GET['lead'] ) ? absint( $_GET['lead'] ) : 0;
		check_admin_referer( 'dzcod_lead_' . $lead );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'bytecraftdz-cash-on-delivery' ) );
		}
		$do = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		if ( 'delete' === $do && $lead && self::POST_TYPE === get_post_type( $lead ) ) {
			wp_delete_post( $lead, true );
		} elseif ( 'delete_all' === $do ) {
			$ids = get_posts(
				array(
					'post_type'      => self::POST_TYPE,
					'post_status'    => 'any',
					'posts_per_page' => -1,
					'fields'         => 'ids',
				)
			);
			foreach ( $ids as $id ) {
				wp_delete_post( $id, true );
			}
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . DZCOD_Admin::PAGE . '&tab=leads' ) );
		exit;
	}
}
