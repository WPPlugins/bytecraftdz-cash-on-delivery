<?php
/**
 * Courier APIs: send orders to Yalidine, Guepex, ZR Express, NOEST, Maystro or an Ecotrack
 * platform, then read the delivery status back and update the order.
 *
 * Delivered parcels move the order to the "delivered" status, returned parcels to the
 * "returned" status, which feeds the customer history and the auto-block (DZCOD_Risk).
 */

defined( 'ABSPATH' ) || exit;

class DZCOD_Courier {

	const SYNC_HOOK = 'dzcod_courier_sync';
	const SEND_HOOK = 'dzcod_courier_send';

	public static function init() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'maybe_auto_send' ), 30, 4 );
		add_action( self::SEND_HOOK, array( __CLASS__, 'send_async' ) );
		add_action( self::SYNC_HOOK, array( __CLASS__, 'sync' ) );

		if ( ! wp_next_scheduled( self::SYNC_HOOK ) ) {
			wp_schedule_event( time() + 10 * MINUTE_IN_SECONDS, 'hourly', self::SYNC_HOOK );
		}

		if ( is_admin() ) {
			add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ), 10, 2 );
			add_action( 'admin_post_dzcod_courier', array( __CLASS__, 'handle_admin_action' ) );
			add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
			foreach ( array( 'edit-shop_order', 'woocommerce_page_wc-orders' ) as $screen ) {
				add_filter( 'bulk_actions-' . $screen, array( __CLASS__, 'bulk_actions' ) );
				add_filter( 'handle_bulk_actions-' . $screen, array( __CLASS__, 'handle_bulk_action' ), 10, 3 );
			}
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::SYNC_HOOK );
	}

	/** @return array<string, string> Provider key => name. */
	public static function providers() {
		return array(
			'yalidine' => 'Yalidine',
			'guepex'   => 'Guepex',
			'zr'       => 'ZR Express (Procolis)',
			'noest'    => 'NOEST Express',
			'maystro'  => 'Maystro Delivery',
			'ecotrack' => 'Ecotrack (DHD, Anderson, World Express, Conexlog...)',
		);
	}

	private static function settings() {
		return DZCOD_Settings::get( 'courier' );
	}

	public static function provider() {
		$p = self::settings()['provider'];
		return isset( self::providers()[ $p ] ) ? $p : '';
	}

	public static function provider_name( $key = null ) {
		$key       = null === $key ? self::provider() : $key;
		$providers = self::providers();
		return isset( $providers[ $key ] ) ? $providers[ $key ] : '';
	}

	// ---------------------------------------------------------------------
	// HTTP
	// ---------------------------------------------------------------------

	/**
	 * @return array{code:int, body:mixed, raw:string}|WP_Error
	 */
	private static function request( $method, $url, $headers = array(), $body = null ) {
		$args = array(
			'method'  => $method,
			'timeout' => 25,
			'headers' => array_merge( array( 'Accept' => 'application/json' ), $headers ),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$res = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$raw = (string) wp_remote_retrieve_body( $res );
		return array(
			'code' => (int) wp_remote_retrieve_response_code( $res ),
			'body' => json_decode( $raw, true ),
			'raw'  => $raw,
		);
	}

	/** Error from an HTTP answer. */
	private static function http_error( $res, $fallback ) {
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$body = $res['body'];
		$msg  = '';
		if ( is_array( $body ) ) {
			foreach ( array( 'message', 'error', 'Retour', 'MessageRetour' ) as $k ) {
				if ( isset( $body[ $k ] ) ) {
					$msg = is_array( $body[ $k ] ) ? ( isset( $body[ $k ]['message'] ) ? $body[ $k ]['message'] : wp_json_encode( $body[ $k ] ) ) : $body[ $k ];
					break;
				}
			}
			if ( '' === $msg && isset( $body['errors'] ) ) {
				$msg = wp_json_encode( $body['errors'], JSON_UNESCAPED_UNICODE );
			}
		}
		if ( '' === $msg ) {
			$msg = substr( wp_strip_all_tags( $res['raw'] ), 0, 200 );
		}
		return new WP_Error( 'dzcod_courier', sprintf( '%s (HTTP %d) %s', $fallback, $res['code'], $msg ) );
	}

	/** Cached GET returning the decoded body, or null. */
	private static function cached_get( $cache_key, $url, $headers, $ttl = WEEK_IN_SECONDS ) {
		$key    = 'dzcod_c_' . md5( self::provider() . '|' . $cache_key . '|' . $url );
		$cached = get_transient( $key );
		if ( false !== $cached ) {
			return $cached;
		}
		$res = self::request( 'GET', $url, $headers );
		if ( is_wp_error( $res ) || $res['code'] >= 300 || ! is_array( $res['body'] ) ) {
			return null;
		}
		set_transient( $key, $res['body'], $ttl );
		return $res['body'];
	}

	// ---------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------

	/** Lowercase, no accents, letters and digits only: to compare names across spellings. */
	public static function key( $text ) {
		$text = strtolower( remove_accents( (string) $text ) );
		return preg_replace( '/[^a-z0-9]/', '', $text );
	}

	/** Latin part of "Bab El Oued - باب الوادي". */
	private static function latin( $name ) {
		$parts = explode( ' - ', (string) $name );
		return trim( $parts[0] );
	}

	/** Pick the item whose $field matches the commune name (exact key, then prefix). */
	private static function match( $items, $field, $name ) {
		$want = self::key( self::latin( $name ) );
		if ( '' === $want ) {
			return null;
		}
		foreach ( $items as $item ) {
			if ( is_array( $item ) && isset( $item[ $field ] ) && self::key( $item[ $field ] ) === $want ) {
				return $item;
			}
		}
		foreach ( $items as $item ) {
			if ( is_array( $item ) && isset( $item[ $field ] ) ) {
				$k = self::key( $item[ $field ] );
				if ( '' !== $k && ( 0 === strpos( $k, $want ) || 0 === strpos( $want, $k ) ) ) {
					return $item;
				}
			}
		}
		return null;
	}

	/** Data of an order, in a neutral shape. */
	private static function parcel( WC_Order $order ) {
		$s      = self::settings();
		$wilaya = (int) $order->get_meta( '_dzcod_wilaya' );
		if ( ! $wilaya && preg_match( '/(\d+)$/', (string) $order->get_billing_state(), $m ) ) {
			$wilaya = (int) $m[1];
		}
		$products = array();
		foreach ( $order->get_items() as $item ) {
			$products[] = $item->get_name() . ( $item->get_quantity() > 1 ? ' x' . $item->get_quantity() : '' );
		}
		$name  = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		$parts = preg_split( '/\s+/', $name, 2 );

		return array(
			'reference' => (string) $order->get_order_number(),
			'name'      => $name,
			'firstname' => $parts[0],
			'lastname'  => isset( $parts[1] ) ? $parts[1] : $parts[0],
			'phone'     => DZCOD_Settings::normalize_phone( $order->get_billing_phone() ),
			'phone2'    => DZCOD_Settings::normalize_phone( (string) $order->get_meta( '_dzcod_phone2' ) ),
			'address'   => $order->get_billing_address_1() ? $order->get_billing_address_1() : self::latin( $order->get_billing_city() ),
			'wilaya'    => (int) apply_filters( 'dzcod_courier_wilaya_code', $wilaya, $order ),
			'commune'   => self::latin( $order->get_billing_city() ),
			'amount'    => (int) round( (float) $order->get_total() ),
			'products'  => mb_substr( implode( ', ', $products ), 0, 240 ),
			'desk'      => 'desk' === $order->get_meta( '_dzcod_delivery_type' ),
			'note'      => mb_substr( (string) $order->get_customer_note(), 0, 240 ),
			'weight'    => max( 1, (int) $s['weight'] ),
		);
	}

	// ---------------------------------------------------------------------
	// Send an order
	// ---------------------------------------------------------------------

	/**
	 * Create the parcel at the courier and save the tracking number.
	 *
	 * @return string|WP_Error Tracking number.
	 */
	public static function send( WC_Order $order ) {
		$provider = self::provider();
		if ( ! $provider ) {
			return new WP_Error( 'dzcod_courier', __( 'Choose a courier in ByteCraftDZ COD > Courier API.', 'bytecraftdz-cash-on-delivery' ) );
		}
		if ( $order->get_meta( '_dzcod_tracking' ) ) {
			return new WP_Error( 'dzcod_courier', __( 'This order already has a tracking number.', 'bytecraftdz-cash-on-delivery' ) );
		}
		$p = self::parcel( $order );
		if ( $p['wilaya'] < 1 || $p['wilaya'] > 58 ) {
			return new WP_Error( 'dzcod_courier', __( 'Couriers only accept the 58 wilaya codes. Wilayas 59-69 need the dzcod_courier_wilaya_code filter.', 'bytecraftdz-cash-on-delivery' ) );
		}
		if ( ! DZCOD_Settings::is_valid_phone( $p['phone'] ) ) {
			return new WP_Error( 'dzcod_courier', __( 'The order has no valid Algerian phone number.', 'bytecraftdz-cash-on-delivery' ) );
		}

		switch ( $provider ) {
			case 'yalidine':
			case 'guepex':
				$result = self::yalidine_create( $p );
				break;
			case 'zr':
				$result = self::zr_create( $p );
				break;
			case 'noest':
				$result = self::noest_create( $p );
				break;
			case 'maystro':
				$result = self::maystro_create( $p );
				break;
			default:
				$result = self::ecotrack_create( $p );
		}

		if ( is_wp_error( $result ) ) {
			$order->add_order_note(
				/* translators: 1: courier name, 2: error message. */
				sprintf( __( 'ByteCraftDZ COD: sending to %1$s failed: %2$s', 'bytecraftdz-cash-on-delivery' ), self::provider_name(), $result->get_error_message() )
			);
			return $result;
		}

		$order->update_meta_data( '_dzcod_courier', $provider );
		$order->update_meta_data( '_dzcod_tracking', $result['tracking'] );
		$order->update_meta_data( '_dzcod_courier_synced', time() );
		foreach ( array( 'ref', 'label' ) as $k ) {
			if ( ! empty( $result[ $k ] ) ) {
				$order->update_meta_data( '_dzcod_courier_' . $k, $result[ $k ] );
			}
		}
		$order->save();
		$order->add_order_note(
			/* translators: 1: courier name, 2: tracking number. */
			sprintf( __( 'ByteCraftDZ COD: sent to %1$s, tracking %2$s.', 'bytecraftdz-cash-on-delivery' ), self::provider_name(), $result['tracking'] )
		);
		do_action( 'dzcod_tracking_updated', $order );
		return $result['tracking'];
	}

	// --- Yalidine / Guepex -------------------------------------------------

	private static function yalidine_base() {
		return 'guepex' === self::provider() ? 'https://api.guepex.app/v1/' : 'https://api.yalidine.app/v1/';
	}

	private static function yalidine_headers() {
		$s = self::settings();
		return array(
			'X-API-ID'    => $s['api_id'],
			'X-API-TOKEN' => $s['api_token'],
		);
	}

	private static function yalidine_list( $path ) {
		$body = self::cached_get( 'list', self::yalidine_base() . $path, self::yalidine_headers() );
		return is_array( $body ) && isset( $body['data'] ) && is_array( $body['data'] ) ? $body['data'] : array();
	}

	private static function yalidine_wilaya_name( $code ) {
		foreach ( self::yalidine_list( 'wilayas/' ) as $w ) {
			if ( isset( $w['id'], $w['name'] ) && (int) $w['id'] === (int) $code ) {
				return $w['name'];
			}
		}
		$all = DZCOD_Settings::wilayas();
		return isset( $all[ $code ]['fr'] ) ? $all[ $code ]['fr'] : '';
	}

	private static function yalidine_create( $p ) {
		$from    = (int) self::settings()['from_wilaya'];
		$to_name = self::yalidine_wilaya_name( $p['wilaya'] );
		$commune = self::match( self::yalidine_list( 'communes/?wilaya_id=' . $p['wilaya'] . '&page_size=1000' ), 'name', $p['commune'] );
		$parcel  = array(
			'order_id'         => $p['reference'],
			'from_wilaya_name' => self::yalidine_wilaya_name( $from ? $from : 16 ),
			'firstname'        => $p['firstname'],
			'familyname'       => $p['lastname'],
			'contact_phone'    => $p['phone'] . ( $p['phone2'] ? ',' . $p['phone2'] : '' ),
			'address'          => $p['address'],
			'to_commune_name'  => $commune ? $commune['name'] : $p['commune'],
			'to_wilaya_name'   => $to_name,
			'product_list'     => $p['products'],
			'price'            => $p['amount'],
			'do_insurance'     => false,
			'declared_value'   => $p['amount'],
			'length'           => 0,
			'width'            => 0,
			'height'           => 0,
			'weight'           => $p['weight'],
			'freeshipping'     => true, // The amount already includes the delivery fee paid by the customer.
			'is_stopdesk'      => $p['desk'],
			'has_exchange'     => false,
		);
		if ( $p['desk'] ) {
			$centers = self::yalidine_list( 'centers/?wilaya_id=' . $p['wilaya'] );
			$center  = self::match( $centers, 'commune_name', $p['commune'] );
			$center  = $center ? $center : ( $centers ? $centers[0] : null );
			if ( ! $center || empty( $center['center_id'] ) ) {
				return new WP_Error( 'dzcod_courier', __( 'No stop-desk found in this wilaya.', 'bytecraftdz-cash-on-delivery' ) );
			}
			$parcel['stopdesk_id']     = $center['center_id'];
			$parcel['to_commune_name'] = isset( $center['commune_name'] ) ? $center['commune_name'] : $parcel['to_commune_name'];
			$parcel['to_wilaya_name']  = isset( $center['wilaya_name'] ) ? $center['wilaya_name'] : $to_name;
		}

		$res = self::request( 'POST', self::yalidine_base() . 'parcels/', self::yalidine_headers(), array( $parcel ) );
		if ( is_wp_error( $res ) || $res['code'] >= 300 || ! is_array( $res['body'] ) ) {
			return self::http_error( $res, __( 'Courier error', 'bytecraftdz-cash-on-delivery' ) );
		}
		$row = isset( $res['body'][ $p['reference'] ] ) ? $res['body'][ $p['reference'] ] : reset( $res['body'] );
		if ( ! is_array( $row ) || empty( $row['success'] ) || empty( $row['tracking'] ) ) {
			return new WP_Error( 'dzcod_courier', is_array( $row ) && ! empty( $row['message'] ) ? $row['message'] : __( 'No tracking number returned.', 'bytecraftdz-cash-on-delivery' ) );
		}
		return array(
			'tracking' => $row['tracking'],
			'label'    => isset( $row['label'] ) ? esc_url_raw( $row['label'] ) : '',
		);
	}

	// --- ZR Express (Procolis) ----------------------------------------------

	private static function zr_headers() {
		$s = self::settings();
		return array(
			'token' => $s['api_token'],
			'key'   => $s['api_key'],
		);
	}

	private static function zr_create( $p ) {
		$colis = array(
			'Tracking'      => '',
			'TypeLivraison' => $p['desk'] ? '1' : '0',
			'TypeColis'     => '0',
			'Confrimee'     => '',
			'Client'        => $p['name'],
			'MobileA'       => $p['phone'],
			'MobileB'       => $p['phone2'],
			'Adresse'       => $p['address'],
			'IDWilaya'      => (string) $p['wilaya'],
			'Commune'       => $p['commune'],
			'Total'         => (string) $p['amount'],
			'Note'          => $p['note'],
			'TProduit'      => $p['products'],
			'id_Externe'    => $p['reference'],
			'Source'        => '',
		);
		$res = self::request( 'POST', 'https://procolis.com/api_v1/add_colis', self::zr_headers(), array( 'Colis' => array( $colis ) ) );
		if ( is_wp_error( $res ) || $res['code'] >= 300 || ! is_array( $res['body'] ) ) {
			return self::http_error( $res, __( 'Courier error', 'bytecraftdz-cash-on-delivery' ) );
		}
		$row = isset( $res['body']['Colis'][0] ) ? $res['body']['Colis'][0] : null;
		if ( ! $row || ! isset( $row['MessageRetour'] ) || 'Good' !== $row['MessageRetour'] || empty( $row['Tracking'] ) ) {
			return self::http_error( $res, __( 'Parcel refused', 'bytecraftdz-cash-on-delivery' ) );
		}
		return array( 'tracking' => $row['Tracking'] );
	}

	// --- NOEST --------------------------------------------------------------

	private static function noest_headers() {
		return array( 'Authorization' => 'Bearer ' . self::settings()['api_token'] );
	}

	private static function noest_create( $p ) {
		$s       = self::settings();
		$base    = 'https://app.noest-dz.com/api/public/';
		$headers = self::noest_headers();

		$communes = self::cached_get( 'communes', $base . 'get/communes/' . $p['wilaya'], $headers );
		$commune  = is_array( $communes ) ? self::match( $communes, 'nom', $p['commune'] ) : null;

		$order = array(
			'api_token' => $s['api_token'],
			'user_guid' => $s['api_key'],
			'reference' => str_pad( $p['reference'], 5, '0', STR_PAD_LEFT ),
			'client'    => $p['name'],
			'phone'     => $p['phone'],
			'phone_2'   => $p['phone2'],
			'adresse'   => $p['address'],
			'wilaya_id' => $p['wilaya'],
			'commune'   => $commune ? $commune['nom'] : $p['commune'],
			'montant'   => $p['amount'],
			'produit'   => $p['products'],
			'remarque'  => $p['note'],
			'type_id'   => 1,
			'poids'     => $p['weight'],
			'stop_desk' => $p['desk'] ? 1 : 0,
		);
		if ( $p['desk'] ) {
			$desks   = self::cached_get( 'desks', $base . 'desks', $headers, DAY_IN_SECONDS );
			$in_wil  = array();
			foreach ( is_array( $desks ) ? $desks : array() as $d ) {
				if ( is_array( $d ) && isset( $d['code'] ) && preg_match( '/^(\d{1,2})/', (string) $d['code'], $m ) && (int) $m[1] === $p['wilaya'] ) {
					$in_wil[] = $d;
				}
			}
			$desk = self::match( $in_wil, 'commune', $p['commune'] );
			$desk = $desk ? $desk : ( $in_wil ? $in_wil[0] : null );
			if ( ! $desk ) {
				return new WP_Error( 'dzcod_courier', __( 'No stop-desk found in this wilaya.', 'bytecraftdz-cash-on-delivery' ) );
			}
			$order['station_code'] = $desk['code'];
		}

		$res = self::request( 'POST', $base . 'create/order', $headers, $order );
		if ( is_wp_error( $res ) || $res['code'] >= 300 || empty( $res['body']['tracking'] ) ) {
			return self::http_error( $res, __( 'Parcel refused', 'bytecraftdz-cash-on-delivery' ) );
		}
		$tracking = $res['body']['tracking'];
		// Hand the order over for pickup.
		self::request(
			'POST',
			$base . 'valid/order',
			$headers,
			array(
				'api_token' => $s['api_token'],
				'user_guid' => $s['api_key'],
				'tracking'  => $tracking,
			)
		);
		return array( 'tracking' => $tracking );
	}

	// --- Maystro ------------------------------------------------------------

	private static function maystro_headers() {
		$token = trim( self::settings()['api_token'] );
		return array( 'Authorization' => preg_match( '/^token\s/i', $token ) ? $token : 'Token ' . $token );
	}

	private static function maystro_create( $p ) {
		$base     = 'https://orders-management.maystro-delivery.com/';
		$headers  = self::maystro_headers();
		$wilayas  = self::cached_get( 'wilayas', $base . 'api/base/wilayas/?language=fr&country=1', $headers );
		$wilayas  = is_array( $wilayas ) && isset( $wilayas['results'] ) ? $wilayas['results'] : $wilayas;
		$wil_name = '';
		foreach ( is_array( $wilayas ) ? $wilayas : array() as $w ) {
			$code = isset( $w['code'] ) ? $w['code'] : ( isset( $w['display_id'] ) ? $w['display_id'] : ( isset( $w['id'] ) ? $w['id'] : 0 ) );
			if ( (int) $code === $p['wilaya'] ) {
				$wil_name = isset( $w['name_lt'] ) ? $w['name_lt'] : ( isset( $w['name'] ) ? $w['name'] : '' );
				break;
			}
		}
		$communes = self::cached_get( 'communes', $base . 'api/base/communes/?wilaya=' . $p['wilaya'], $headers );
		$communes = is_array( $communes ) && isset( $communes['results'] ) ? $communes['results'] : $communes;
		$commune  = is_array( $communes ) ? self::match( $communes, 'name', $p['commune'] ) : null;
		if ( ! $commune || empty( $commune['id'] ) ) {
			return new WP_Error( 'dzcod_courier', __( 'Commune not found at the courier. Check the commune spelling on the order.', 'bytecraftdz-cash-on-delivery' ) );
		}

		$order = array(
			'customer_name'    => $p['name'],
			'customer_phone'   => $p['phone'],
			'destination_text' => $p['address'],
			'total_price'      => $p['amount'],
			'wilaya'           => $wil_name ? $wil_name : (string) $p['wilaya'],
			'commune'          => is_numeric( $commune['id'] ) ? (int) $commune['id'] : $commune['id'],
			'delivery_type'    => $p['desk'] ? 2 : 1,
			'express'          => false,
			'details'          => array(
				array(
					'product'     => '',
					'description' => $p['products'],
					'quantity'    => 1,
				),
			),
			'external_id'      => $p['reference'],
		);
		if ( $p['phone2'] ) {
			$order['customer_phone2'] = $p['phone2'];
		}
		if ( $p['note'] ) {
			$order['note_to_driver'] = $p['note'];
		}

		$res = self::request( 'POST', $base . 'api/orders/', $headers, array( $order ) );
		if ( is_wp_error( $res ) || $res['code'] >= 300 || ! is_array( $res['body'] ) ) {
			return self::http_error( $res, __( 'Parcel refused', 'bytecraftdz-cash-on-delivery' ) );
		}
		$row = isset( $res['body'][0] ) ? $res['body'][0] : $res['body'];
		if ( empty( $row['success'] ) || empty( $row['tracking'] ) ) {
			return new WP_Error( 'dzcod_courier', ! empty( $row['errors'] ) ? wp_json_encode( $row['errors'] ) : __( 'No tracking number returned.', 'bytecraftdz-cash-on-delivery' ) );
		}
		return array(
			'tracking' => (string) $row['tracking'],
			'ref'      => isset( $row['id'] ) ? (string) $row['id'] : '',
		);
	}

	// --- Ecotrack -----------------------------------------------------------

	private static function ecotrack_base() {
		$url = trim( (string) self::settings()['ecotrack_url'] );
		if ( '' === $url ) {
			return '';
		}
		if ( ! preg_match( '#^https?://#', $url ) ) {
			$url = 'https://' . $url;
		}
		$url = untrailingslashit( preg_replace( '#/api/v1/?$#', '', $url ) );
		return $url . '/api/v1/';
	}

	private static function ecotrack_headers() {
		return array( 'Authorization' => 'Bearer ' . self::settings()['api_token'] );
	}

	private static function ecotrack_create( $p ) {
		$base = self::ecotrack_base();
		if ( '' === $base ) {
			return new WP_Error( 'dzcod_courier', __( 'Enter the platform URL of your Ecotrack courier.', 'bytecraftdz-cash-on-delivery' ) );
		}
		$headers  = self::ecotrack_headers();
		$communes = self::cached_get( 'communes', $base . 'get/communes?wilaya_id=' . $p['wilaya'], $headers );
		$communes = is_array( $communes ) ? array_values( $communes ) : array();
		$commune  = self::match( $communes, 'nom', $p['commune'] );

		$query = array(
			'reference'   => $p['reference'],
			'nom_client'  => $p['name'],
			'telephone'   => $p['phone'],
			'adresse'     => $p['address'],
			'code_wilaya' => $p['wilaya'],
			'commune'     => $commune ? $commune['nom'] : $p['commune'],
			'montant'     => $p['amount'],
			'produit'     => $p['products'],
			'remarque'    => $p['note'],
			'type'        => 1,
			'stop_desk'   => $p['desk'] ? 1 : 0,
			'weight'      => $p['weight'],
		);
		if ( $p['phone2'] ) {
			$query['telephone_2'] = $p['phone2'];
		}
		if ( $p['desk'] ) {
			$desk = ( $commune && ! empty( $commune['has_stop_desk'] ) ) ? $commune : null;
			if ( ! $desk ) {
				foreach ( $communes as $c ) {
					if ( ! empty( $c['has_stop_desk'] ) ) {
						$desk = $c;
						break;
					}
				}
			}
			if ( ! $desk || empty( $desk['code_postal'] ) ) {
				return new WP_Error( 'dzcod_courier', __( 'No stop-desk found in this wilaya.', 'bytecraftdz-cash-on-delivery' ) );
			}
			$query['code_postal'] = $desk['code_postal'];
		}

		$res = self::request( 'POST', $base . 'create/order?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ), $headers );
		if ( is_wp_error( $res ) || $res['code'] >= 300 || ! is_array( $res['body'] ) ) {
			return self::http_error( $res, __( 'Parcel refused', 'bytecraftdz-cash-on-delivery' ) );
		}
		$body     = $res['body'];
		$tracking = isset( $body['tracking'] ) ? $body['tracking'] : ( isset( $body['data']['tracking'] ) ? $body['data']['tracking'] : '' );
		if ( ( isset( $body['success'] ) && false === $body['success'] ) || '' === $tracking ) {
			return self::http_error( $res, __( 'Parcel refused', 'bytecraftdz-cash-on-delivery' ) );
		}
		self::request( 'POST', $base . 'valid/order?' . http_build_query( array( 'tracking' => $tracking ) ), $headers );
		return array( 'tracking' => $tracking );
	}

	// ---------------------------------------------------------------------
	// Test credentials
	// ---------------------------------------------------------------------

	/** @return true|WP_Error */
	public static function test() {
		switch ( self::provider() ) {
			case 'yalidine':
			case 'guepex':
				$res = self::request( 'GET', self::yalidine_base() . 'wilayas/', self::yalidine_headers() );
				break;
			case 'zr':
				$res = self::request( 'GET', 'https://procolis.com/api_v1/token', self::zr_headers() );
				if ( ! is_wp_error( $res ) && ( ! isset( $res['body']['Statut'] ) || false === stripos( remove_accents( $res['body']['Statut'] ), 'active' ) ) ) {
					return self::http_error( $res, __( 'Invalid credentials', 'bytecraftdz-cash-on-delivery' ) );
				}
				break;
			case 'noest':
				$s   = self::settings();
				$res = self::request(
					'POST',
					'https://app.noest-dz.com/api/public/get/trackings/info',
					self::noest_headers(),
					array(
						'api_token' => $s['api_token'],
						'user_guid' => $s['api_key'],
						'trackings' => array( 'TEST00000' ),
					)
				);
				// An unknown tracking answers 404 "Trackings non trouvés": the credentials are fine.
				if ( ! is_wp_error( $res ) && 404 === $res['code'] && false !== stripos( $res['raw'], 'tracking' ) ) {
					return true;
				}
				break;
			case 'maystro':
				$res = self::request( 'GET', 'https://backend.maystro-delivery.com/api/base/wilayas/?country=1', self::maystro_headers() );
				break;
			case 'ecotrack':
				if ( '' === self::ecotrack_base() ) {
					return new WP_Error( 'dzcod_courier', __( 'Enter the platform URL of your Ecotrack courier.', 'bytecraftdz-cash-on-delivery' ) );
				}
				$res = self::request( 'GET', self::ecotrack_base() . 'get/wilayas', self::ecotrack_headers() );
				break;
			default:
				return new WP_Error( 'dzcod_courier', __( 'Choose a courier first.', 'bytecraftdz-cash-on-delivery' ) );
		}
		if ( is_wp_error( $res ) || $res['code'] >= 300 ) {
			return self::http_error( $res, __( 'Invalid credentials', 'bytecraftdz-cash-on-delivery' ) );
		}
		return true;
	}

	// ---------------------------------------------------------------------
	// Status
	// ---------------------------------------------------------------------

	/**
	 * Read the current status of parcels.
	 *
	 * @param WC_Order[] $orders Orders of the current provider.
	 * @return array<int, string> Order id => raw courier status.
	 */
	private static function fetch_statuses( $orders ) {
		$out      = array();
		$provider = self::provider();
		$by_track = array();
		foreach ( $orders as $o ) {
			$by_track[ (string) $o->get_meta( '_dzcod_tracking' ) ] = $o->get_id();
		}

		switch ( $provider ) {
			case 'yalidine':
			case 'guepex':
				foreach ( array_chunk( array_keys( $by_track ), 50 ) as $chunk ) {
					$res = self::request( 'GET', self::yalidine_base() . 'parcels/?page_size=100&tracking=' . rawurlencode( implode( ',', $chunk ) ), self::yalidine_headers() );
					if ( is_wp_error( $res ) || empty( $res['body']['data'] ) ) {
						continue;
					}
					foreach ( $res['body']['data'] as $row ) {
						if ( isset( $row['tracking'], $row['last_status'], $by_track[ $row['tracking'] ] ) ) {
							$out[ $by_track[ $row['tracking'] ] ] = (string) $row['last_status'];
						}
					}
				}
				break;

			case 'zr':
				foreach ( array_chunk( array_keys( $by_track ), 50 ) as $chunk ) {
					$colis = array_map(
						function ( $t ) {
							return array( 'Tracking' => $t );
						},
						$chunk
					);
					$res   = self::request( 'POST', 'https://procolis.com/api_v1/lire', self::zr_headers(), array( 'Colis' => $colis ) );
					if ( is_wp_error( $res ) || empty( $res['body']['Colis'] ) ) {
						continue;
					}
					foreach ( $res['body']['Colis'] as $row ) {
						if ( isset( $row['Tracking'], $row['Situation'], $by_track[ $row['Tracking'] ] ) ) {
							$out[ $by_track[ $row['Tracking'] ] ] = (string) $row['Situation'];
						}
					}
				}
				break;

			case 'noest':
				$s = self::settings();
				foreach ( array_chunk( array_keys( $by_track ), 50 ) as $chunk ) {
					$res = self::request(
						'POST',
						'https://app.noest-dz.com/api/public/get/trackings/info',
						self::noest_headers(),
						array(
							'api_token' => $s['api_token'],
							'user_guid' => $s['api_key'],
							'trackings' => $chunk,
						)
					);
					if ( is_wp_error( $res ) || ! is_array( $res['body'] ) ) {
						continue;
					}
					foreach ( $res['body'] as $tracking => $info ) {
						if ( ! isset( $by_track[ $tracking ] ) || empty( $info['activity'] ) || ! is_array( $info['activity'] ) ) {
							continue;
						}
						$last = end( $info['activity'] );
						if ( isset( $last['event_key'] ) ) {
							$out[ $by_track[ $tracking ] ] = (string) $last['event_key'];
						}
					}
				}
				break;

			case 'maystro':
				foreach ( array_slice( array_keys( $by_track ), 0, 30 ) as $tracking ) {
					$res  = self::request( 'GET', 'https://backend.maystro-delivery.com/api/stores/orders/?display_id=' . rawurlencode( $tracking ), self::maystro_headers() );
					$body = is_wp_error( $res ) ? null : $res['body'];
					$rows = isset( $body['list']['results'] ) ? $body['list']['results'] : ( isset( $body['results'] ) ? $body['results'] : array() );
					foreach ( (array) $rows as $row ) {
						if ( isset( $row['status'] ) && ( ( isset( $row['display_id'] ) && (string) $row['display_id'] === $tracking ) || ( isset( $row['tracking'] ) && (string) $row['tracking'] === $tracking ) ) ) {
							$out[ $by_track[ $tracking ] ] = (string) $row['status'];
						}
					}
				}
				break;

			case 'ecotrack':
				$base = self::ecotrack_base();
				foreach ( array_slice( array_keys( $by_track ), 0, 30 ) as $tracking ) {
					$res  = self::request( 'GET', $base . 'get/tracking/info?tracking=' . rawurlencode( $tracking ), self::ecotrack_headers() );
					$body = is_wp_error( $res ) ? null : $res['body'];
					$info = isset( $body['activity'] ) ? $body : ( isset( $body['data'] ) ? $body['data'] : ( isset( $body[ $tracking ] ) ? $body[ $tracking ] : null ) );
					if ( ! empty( $info['activity'] ) && is_array( $info['activity'] ) ) {
						$last = end( $info['activity'] );
						if ( isset( $last['status'] ) ) {
							$out[ $by_track[ $tracking ] ] = (string) $last['status'];
						}
					}
				}
				break;
		}
		return $out;
	}

	/**
	 * Is a courier status final?
	 *
	 * @return string delivered|returned|'' (still moving)
	 */
	public static function classify( $provider, $status ) {
		$k = strtolower( remove_accents( trim( (string) $status ) ) );
		switch ( $provider ) {
			case 'yalidine':
			case 'guepex':
				if ( 'livre' === $k ) {
					return 'delivered';
				}
				if ( 0 === strpos( $k, 'retour' ) || in_array( $k, array( 'echange echoue', 'colis abandonne' ), true ) ) {
					return 'returned';
				}
				break;
			case 'zr':
				if ( 0 === strpos( $k, 'livree' ) || 0 === strpos( $k, 'colis livree' ) ) {
					return 'delivered';
				}
				if ( false !== strpos( $k, 'retour' ) || false !== strpos( $k, 'annuler' ) ) {
					return 'returned';
				}
				break;
			case 'noest':
				if ( in_array( $k, array( 'livre', 'livred', 'verssement_admin_cust', 'validation_reception_cash_by_partener', 'echange_valide' ), true ) ) {
					return 'delivered';
				}
				if ( in_array( $k, array( 'return_asked_by_customer', 'return_asked_by_hub', 'return_dispatched_to_partenaire', 'return_validated_by_partener', 'retour_dispatched_to_partenaires', 'colis_retour_transmit_to_partner', 'livraison_echoue_recu' ), true ) ) {
					return 'returned';
				}
				break;
			case 'maystro':
				if ( '41' === $k ) {
					return 'delivered';
				}
				if ( in_array( $k, array( '10', '50', '51', '52', '53' ), true ) ) {
					return 'returned';
				}
				break;
			case 'ecotrack':
				if ( in_array( $k, array( 'livred', 'encaissed', 'payed', 'livre_non_encaisse', 'encaisse_non_paye', 'paiements_prets', 'paye_et_archive' ), true ) ) {
					return 'delivered';
				}
				if ( in_array( $k, array( 'return_asked', 'return_in_transit', 'return_received', 'retour_chez_livreur', 'retour_transit_entrepot', 'retour_en_traitement', 'retour_recu', 'retour_archive' ), true ) ) {
					return 'returned';
				}
				break;
		}
		return (string) apply_filters( 'dzcod_courier_classify', '', $provider, $status );
	}

	/** Save a status and move the order when the parcel is delivered or returned. */
	private static function apply_status( WC_Order $order, $status ) {
		$s        = self::settings();
		$provider = (string) $order->get_meta( '_dzcod_courier' );
		$order->update_meta_data( '_dzcod_courier_synced', time() );
		$changed = (string) $order->get_meta( '_dzcod_courier_status' ) !== $status;
		$order->update_meta_data( '_dzcod_courier_status', $status );

		$final = self::classify( $provider, $status );
		if ( $final ) {
			$order->update_meta_data( '_dzcod_courier_final', $final );
		}
		$order->save();

		if ( 'delivered' === $final && $order->get_status() !== $s['delivered_status'] ) {
			/* translators: %s: courier status. */
			$order->update_status( $s['delivered_status'], sprintf( __( 'ByteCraftDZ COD: delivered (courier status: %s).', 'bytecraftdz-cash-on-delivery' ), $status ) );
		} elseif ( 'returned' === $final && $order->get_status() !== $s['returned_status'] ) {
			/* translators: %s: courier status. */
			$order->update_status( $s['returned_status'], sprintf( __( 'ByteCraftDZ COD: returned or refused (courier status: %s).', 'bytecraftdz-cash-on-delivery' ), $status ) );
		} elseif ( $changed ) {
			do_action( 'dzcod_tracking_updated', $order );
		}
	}

	/** Hourly: read the status of open parcels. */
	public static function sync( $orders = null, $force = false ) {
		$provider = self::provider();
		if ( ! $provider || ( null === $orders && ! $force && ! self::settings()['sync_status'] ) ) {
			return 0;
		}
		if ( null === $orders ) {
			$orders = wc_get_orders(
				array(
					'limit'        => 100,
					'type'         => 'shop_order',
					'orderby'      => 'modified',
					'order'        => 'ASC',
					'date_created' => '>' . ( time() - 60 * DAY_IN_SECONDS ),
					'meta_query'   => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- hourly background job.
						array(
							'key'   => '_dzcod_courier',
							'value' => $provider,
						),
						array(
							'key'     => '_dzcod_courier_final',
							'compare' => 'NOT EXISTS',
						),
					),
				)
			);
		}
		$orders = array_filter(
			$orders,
			function ( $o ) use ( $provider ) {
				return $o instanceof WC_Order && $o->get_meta( '_dzcod_tracking' ) && $o->get_meta( '_dzcod_courier' ) === $provider;
			}
		);
		if ( ! $orders ) {
			return 0;
		}
		$statuses = self::fetch_statuses( $orders );
		foreach ( $orders as $order ) {
			if ( isset( $statuses[ $order->get_id() ] ) ) {
				self::apply_status( $order, $statuses[ $order->get_id() ] );
			}
		}
		return count( $statuses );
	}

	// ---------------------------------------------------------------------
	// Automatic sending
	// ---------------------------------------------------------------------

	public static function maybe_auto_send( $order_id, $from, $to, $order ) {
		$s = self::settings();
		if ( ! self::provider() || '' === $s['auto_send'] || $to !== $s['auto_send'] || ! $order instanceof WC_Order ) {
			return;
		}
		if ( $order->get_meta( '_dzcod_tracking' ) || 'dzcod' !== $order->get_created_via() ) {
			return;
		}
		// In the background, so the customer or the admin never waits for the courier.
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::SEND_HOOK, array( $order_id ), 'bytecraftdz-cod' );
		} else {
			wp_schedule_single_event( time(), self::SEND_HOOK, array( $order_id ) );
		}
	}

	public static function send_async( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order && ! $order->get_meta( '_dzcod_tracking' ) ) {
			self::send( $order );
		}
	}

	// ---------------------------------------------------------------------
	// Admin: order box, bulk action, tab
	// ---------------------------------------------------------------------

	public static function add_meta_box( $post_type, $post_or_order = null ) {
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}
		add_meta_box( 'dzcod-courier', __( 'Courier (ByteCraftDZ COD)', 'bytecraftdz-cash-on-delivery' ), array( __CLASS__, 'render_meta_box' ), array_unique( $screens ), 'side', 'default' );
	}

	private static function action_url( $order_id, $do ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'   => 'dzcod_courier',
					'do'       => $do,
					'order_id' => $order_id,
				),
				admin_url( 'admin-post.php' )
			),
			'dzcod_courier_' . $do . '_' . $order_id
		);
	}

	public static function render_meta_box( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order instanceof WP_Post ? $post_or_order->ID : 0 );
		if ( ! $order ) {
			return;
		}
		$tracking = (string) $order->get_meta( '_dzcod_tracking' );
		if ( ! $tracking ) {
			if ( ! self::provider() ) {
				echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=' . DZCOD_Admin::PAGE . '&tab=courier' ) ) . '">' . esc_html__( 'Connect a courier', 'bytecraftdz-cash-on-delivery' ) . '</a></p>';
				return;
			}
			/* translators: %s: courier name. */
			echo '<p><a class="button button-primary" href="' . esc_url( self::action_url( $order->get_id(), 'send' ) ) . '">' . esc_html( sprintf( __( 'Send to %s', 'bytecraftdz-cash-on-delivery' ), self::provider_name() ) ) . '</a></p>';
			return;
		}
		$synced = (int) $order->get_meta( '_dzcod_courier_synced' );
		echo '<p><strong>' . esc_html( self::provider_name( (string) $order->get_meta( '_dzcod_courier' ) ) ) . '</strong></p>';
		echo '<p>' . esc_html__( 'Tracking:', 'bytecraftdz-cash-on-delivery' ) . ' <code>' . esc_html( $tracking ) . '</code></p>';
		if ( $order->get_meta( '_dzcod_courier_status' ) ) {
			echo '<p>' . esc_html__( 'Status:', 'bytecraftdz-cash-on-delivery' ) . ' <strong>' . esc_html( (string) $order->get_meta( '_dzcod_courier_status' ) ) . '</strong></p>';
		}
		if ( $synced ) {
			/* translators: %s: time ago. */
			echo '<p class="description">' . esc_html( sprintf( __( 'Checked %s ago', 'bytecraftdz-cash-on-delivery' ), human_time_diff( $synced ) ) ) . '</p>';
		}
		if ( $order->get_meta( '_dzcod_courier_label' ) ) {
			echo '<p><a href="' . esc_url( (string) $order->get_meta( '_dzcod_courier_label' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Print the label', 'bytecraftdz-cash-on-delivery' ) . '</a></p>';
		}
		echo '<p><a class="button" href="' . esc_url( self::action_url( $order->get_id(), 'refresh' ) ) . '">' . esc_html__( 'Refresh status', 'bytecraftdz-cash-on-delivery' ) . '</a> ';
		echo '<a class="button-link" href="' . esc_url( self::action_url( $order->get_id(), 'forget' ) ) . '" onclick="return confirm(\'' . esc_js( __( 'Remove the tracking number from this order? The parcel stays at the courier.', 'bytecraftdz-cash-on-delivery' ) ) . '\');">' . esc_html__( 'Remove tracking', 'bytecraftdz-cash-on-delivery' ) . '</a></p>';
	}

	public static function handle_admin_action() {
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		$do       = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		check_admin_referer( 'dzcod_courier_' . $do . '_' . $order_id );
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'bytecraftdz-cash-on-delivery' ) );
		}

		if ( 'test' === $do ) {
			$result = self::test();
			set_transient( 'dzcod_courier_msg_' . get_current_user_id(), is_wp_error( $result ) ? array( 'error', $result->get_error_message() ) : array( 'success', __( 'Connection works.', 'bytecraftdz-cash-on-delivery' ) ), 60 );
			wp_safe_redirect( admin_url( 'admin.php?page=' . DZCOD_Admin::PAGE . '&tab=courier' ) );
			exit;
		}
		if ( 'sync' === $do ) {
			$count = self::sync( null, true );
			/* translators: %d: number of parcels. */
			set_transient( 'dzcod_courier_msg_' . get_current_user_id(), array( 'success', sprintf( __( 'Status read for %d parcels.', 'bytecraftdz-cash-on-delivery' ), $count ) ), 60 );
			wp_safe_redirect( admin_url( 'admin.php?page=' . DZCOD_Admin::PAGE . '&tab=courier' ) );
			exit;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wp_die( esc_html__( 'Order not found.', 'bytecraftdz-cash-on-delivery' ) );
		}
		$msg = array( 'success', '' );
		if ( 'send' === $do ) {
			$result = self::send( $order );
			/* translators: %s: tracking number. */
			$msg = is_wp_error( $result ) ? array( 'error', $result->get_error_message() ) : array( 'success', sprintf( __( 'Sent. Tracking: %s', 'bytecraftdz-cash-on-delivery' ), $result ) );
		} elseif ( 'refresh' === $do ) {
			$order->delete_meta_data( '_dzcod_courier_final' );
			$order->save();
			$count = $order->get_meta( '_dzcod_courier' ) === self::provider() ? self::sync( array( $order ) ) : 0;
			$msg   = $count ? array( 'success', __( 'Status updated.', 'bytecraftdz-cash-on-delivery' ) ) : array( 'error', __( 'The courier did not return a status for this parcel.', 'bytecraftdz-cash-on-delivery' ) );
		} elseif ( 'forget' === $do ) {
			foreach ( array( '_dzcod_courier', '_dzcod_tracking', '_dzcod_courier_status', '_dzcod_courier_synced', '_dzcod_courier_final', '_dzcod_courier_ref', '_dzcod_courier_label' ) as $key ) {
				$order->delete_meta_data( $key );
			}
			$order->save();
			$order->add_order_note( __( 'ByteCraftDZ COD: tracking number removed.', 'bytecraftdz-cash-on-delivery' ) );
		}
		set_transient( 'dzcod_courier_msg_' . get_current_user_id(), $msg, 60 );
		wp_safe_redirect( $order->get_edit_order_url() );
		exit;
	}

	public static function admin_notice() {
		$msg = get_transient( 'dzcod_courier_msg_' . get_current_user_id() );
		if ( ! $msg || '' === $msg[1] ) {
			return;
		}
		delete_transient( 'dzcod_courier_msg_' . get_current_user_id() );
		echo '<div class="notice notice-' . esc_attr( 'error' === $msg[0] ? 'error' : 'success' ) . ' is-dismissible"><p>' . esc_html( $msg[1] ) . '</p></div>';
	}

	public static function bulk_actions( $actions ) {
		if ( self::provider() ) {
			/* translators: %s: courier name. */
			$actions['dzcod_send_courier'] = sprintf( __( 'Send to %s', 'bytecraftdz-cash-on-delivery' ), self::provider_name() );
		}
		return $actions;
	}

	public static function handle_bulk_action( $redirect, $action, $ids ) {
		if ( 'dzcod_send_courier' !== $action ) {
			return $redirect;
		}
		$sent   = 0;
		$errors = array();
		foreach ( array_slice( (array) $ids, 0, 50 ) as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order || $order->get_meta( '_dzcod_tracking' ) ) {
				continue;
			}
			$result = self::send( $order );
			if ( is_wp_error( $result ) ) {
				$errors[] = '#' . $order->get_order_number() . ': ' . $result->get_error_message();
			} else {
				++$sent;
			}
		}
		/* translators: %d: number of orders. */
		$text = sprintf( __( '%d orders sent to the courier.', 'bytecraftdz-cash-on-delivery' ), $sent ) . ( $errors ? ' ' . implode( ' | ', array_slice( $errors, 0, 5 ) ) : '' );
		set_transient( 'dzcod_courier_msg_' . get_current_user_id(), array( $errors ? 'error' : 'success', $text ), 60 );
		return $redirect;
	}

	public static function admin_tab( $s ) {
		$c = $s['courier'];

		$statuses = array();
		foreach ( wc_get_order_statuses() as $key => $label ) {
			$statuses[ substr( $key, 3 ) ] = $label;
		}

		echo '<p>' . esc_html__( 'Send orders to your delivery company in one click, then the plugin reads the delivery status every hour. Delivered parcels complete the order. Returned parcels mark it as failed, which counts in the customer risk and the auto-block.', 'bytecraftdz-cash-on-delivery' ) . '</p>';
		echo '<table class="form-table">';
		DZCOD_Admin::print_row( __( 'Courier', 'bytecraftdz-cash-on-delivery' ), DZCOD_Admin::field( 'select', 'courier', 'provider', $c['provider'], array( '' => __( 'None', 'bytecraftdz-cash-on-delivery' ) ) + self::providers() ) );
		DZCOD_Admin::print_row( __( 'API ID', 'bytecraftdz-cash-on-delivery' ), DZCOD_Admin::field( 'password', 'courier', 'api_id', $c['api_id'] ), __( 'Yalidine and Guepex only.', 'bytecraftdz-cash-on-delivery' ) );
		DZCOD_Admin::print_row( __( 'API token', 'bytecraftdz-cash-on-delivery' ), DZCOD_Admin::field( 'password', 'courier', 'api_token', $c['api_token'] ), __( 'Yalidine / Guepex: API token. ZR Express: Token. NOEST: API token. Maystro: token. Ecotrack: API token.', 'bytecraftdz-cash-on-delivery' ) );
		DZCOD_Admin::print_row( __( 'Key / user GUID', 'bytecraftdz-cash-on-delivery' ), DZCOD_Admin::field( 'password', 'courier', 'api_key', $c['api_key'] ), __( 'ZR Express: Key. NOEST: user GUID.', 'bytecraftdz-cash-on-delivery' ) );
		DZCOD_Admin::print_row( __( 'Ecotrack platform URL', 'bytecraftdz-cash-on-delivery' ), DZCOD_Admin::field( 'text', 'courier', 'ecotrack_url', $c['ecotrack_url'] ), __( 'Ecotrack only, for example https://anderson-ecommerce.ecotrack.dz or https://platform.dhd-dz.com', 'bytecraftdz-cash-on-delivery' ) );
		DZCOD_Admin::print_row( __( 'Ship from wilaya', 'bytecraftdz-cash-on-delivery' ), DZCOD_Admin::field( 'number', 'courier', 'from_wilaya', $c['from_wilaya'], 'min="1" max="58"' ), __( 'Code of the wilaya where parcels are picked up (Yalidine and Guepex).', 'bytecraftdz-cash-on-delivery' ) );
		DZCOD_Admin::print_row( __( 'Parcel weight', 'bytecraftdz-cash-on-delivery' ), DZCOD_Admin::field( 'number', 'courier', 'weight', $c['weight'], 'min="1" max="30"' ) . ' kg' );
		DZCOD_Admin::print_row(
			__( 'Send automatically', 'bytecraftdz-cash-on-delivery' ),
			DZCOD_Admin::field(
				'select',
				'courier',
				'auto_send',
				$c['auto_send'],
				array(
					''           => __( 'No, I send orders myself', 'bytecraftdz-cash-on-delivery' ),
					'processing' => __( 'When the order becomes Processing', 'bytecraftdz-cash-on-delivery' ),
					'on-hold'    => __( 'When the order becomes On hold', 'bytecraftdz-cash-on-delivery' ),
					'completed'  => __( 'When the order becomes Completed', 'bytecraftdz-cash-on-delivery' ),
				)
			),
			__( 'Tip: create orders as On hold (General tab), confirm them by phone, then move them to Processing to send them.', 'bytecraftdz-cash-on-delivery' )
		);
		DZCOD_Admin::print_row( __( 'Delivery status', 'bytecraftdz-cash-on-delivery' ), DZCOD_Admin::field( 'checkbox', 'courier', 'sync_status', $c['sync_status'], __( 'Read the delivery status every hour and update the orders', 'bytecraftdz-cash-on-delivery' ) ) );
		DZCOD_Admin::print_row( __( 'Delivered parcel', 'bytecraftdz-cash-on-delivery' ), DZCOD_Admin::field( 'select', 'courier', 'delivered_status', $c['delivered_status'], array_intersect_key( $statuses, array_flip( array( 'completed', 'processing', 'on-hold' ) ) ) ) );
		DZCOD_Admin::print_row( __( 'Returned parcel', 'bytecraftdz-cash-on-delivery' ), DZCOD_Admin::field( 'select', 'courier', 'returned_status', $c['returned_status'], array_intersect_key( $statuses, array_flip( array( 'failed', 'cancelled' ) ) ) ) );
		echo '</table>';

		$test = self::action_url( 0, 'test' );
		$sync = self::action_url( 0, 'sync' );
		echo '<p><a class="button" href="' . esc_url( $test ) . '">' . esc_html__( 'Test the connection', 'bytecraftdz-cash-on-delivery' ) . '</a> ';
		echo '<a class="button" href="' . esc_url( $sync ) . '">' . esc_html__( 'Read statuses now', 'bytecraftdz-cash-on-delivery' ) . '</a></p>';
		echo '<p class="description">' . esc_html__( 'Save the settings before testing. To send several orders at once, select them in WooCommerce > Orders and choose "Send to ..." in Bulk actions.', 'bytecraftdz-cash-on-delivery' ) . '</p>';
	}
}
