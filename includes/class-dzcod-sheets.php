<?php
/**
 * Google Sheets sync (through a Google Apps Script web app) and CSV export of orders.
 */

defined( 'ABSPATH' ) || exit;

class DZCOD_Sheets {

	public static function init() {
		add_action( 'dzcod_order_created', array( __CLASS__, 'on_order_created' ), 20, 1 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 20, 4 );
		add_action( 'dzcod_tracking_updated', array( __CLASS__, 'push' ) );

		if ( is_admin() ) {
			add_action( 'admin_post_dzcod_export_csv', array( __CLASS__, 'export_csv' ) );
			add_action( 'admin_post_dzcod_sheets_test', array( __CLASS__, 'send_test' ) );
		}
	}

	private static function settings() {
		return DZCOD_Settings::get( 'sheets' );
	}

	public static function enabled() {
		$s = self::settings();
		return $s['enabled'] && '' !== $s['webhook_url'];
	}

	// ---------------------------------------------------------------------
	// Order data
	// ---------------------------------------------------------------------

	/** One row of order data, shared by the sheet and the CSV export. */
	public static function order_row( WC_Order $order ) {
		$shipping = DZCOD_Settings::get( 'shipping' );
		$dtype    = $order->get_meta( '_dzcod_delivery_type' );
		$wilaya   = (int) $order->get_meta( '_dzcod_wilaya' );
		$products = array();
		$qty      = 0;
		foreach ( $order->get_items() as $item ) {
			$products[] = $item->get_name() . ( $item->get_quantity() > 1 ? ' x' . $item->get_quantity() : '' );
			$qty       += $item->get_quantity();
		}
		$date = $order->get_date_created();

		return array(
			'order'    => $order->get_order_number(),
			'date'     => $date ? $date->date_i18n( 'Y-m-d H:i' ) : '',
			'status'   => wc_get_order_status_name( $order->get_status() ),
			'name'     => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
			'phone'    => $order->get_billing_phone(),
			'phone2'   => (string) $order->get_meta( '_dzcod_phone2' ),
			'wilaya'   => $wilaya ? DZCOD_Settings::wilaya_label( $wilaya ) : $order->get_billing_state(),
			'commune'  => $order->get_billing_city(),
			'address'  => $order->get_billing_address_1(),
			'delivery' => $dtype ? ( 'home' === $dtype ? $shipping['home_label'] : $shipping['desk_label'] ) : '',
			'company'  => (string) $order->get_meta( '_dzcod_company' ),
			'products' => implode( ', ', $products ),
			'quantity' => $qty,
			'shipping' => (float) $order->get_shipping_total(),
			'total'    => (float) $order->get_total(),
			'note'     => $order->get_customer_note(),
			'tracking' => (string) $order->get_meta( '_dzcod_tracking' ),
		);
	}

	/** Column titles, in the order of order_row(). */
	public static function headers() {
		return array(
			__( 'Order', 'bytecraftdz-cash-on-delivery' ),
			__( 'Date', 'bytecraftdz-cash-on-delivery' ),
			__( 'Status', 'bytecraftdz-cash-on-delivery' ),
			__( 'Name', 'bytecraftdz-cash-on-delivery' ),
			__( 'Phone', 'bytecraftdz-cash-on-delivery' ),
			__( 'Phone 2', 'bytecraftdz-cash-on-delivery' ),
			__( 'Wilaya', 'bytecraftdz-cash-on-delivery' ),
			__( 'Commune', 'bytecraftdz-cash-on-delivery' ),
			__( 'Address', 'bytecraftdz-cash-on-delivery' ),
			__( 'Delivery', 'bytecraftdz-cash-on-delivery' ),
			__( 'Company', 'bytecraftdz-cash-on-delivery' ),
			__( 'Products', 'bytecraftdz-cash-on-delivery' ),
			__( 'Quantity', 'bytecraftdz-cash-on-delivery' ),
			__( 'Shipping', 'bytecraftdz-cash-on-delivery' ),
			__( 'Total', 'bytecraftdz-cash-on-delivery' ),
			__( 'Note', 'bytecraftdz-cash-on-delivery' ),
			__( 'Tracking', 'bytecraftdz-cash-on-delivery' ),
		);
	}

	// ---------------------------------------------------------------------
	// Google Sheets
	// ---------------------------------------------------------------------

	public static function on_order_created( $order ) {
		if ( self::enabled() && $order instanceof WC_Order ) {
			self::push( $order );
		}
	}

	public static function on_status_changed( $order_id, $from, $to, $order ) {
		if ( self::enabled() && self::settings()['send_updates'] && $order instanceof WC_Order && 'dzcod' === $order->get_created_via() ) {
			self::push( $order );
		}
	}

	/**
	 * Send an order to the Apps Script web app (adds the row, or updates it by order number).
	 *
	 * @param WC_Order $order    Order.
	 * @param bool     $blocking Wait for the answer.
	 * @return array|WP_Error
	 */
	public static function push( $order, $blocking = false ) {
		if ( ! self::enabled() || ! $order instanceof WC_Order ) {
			return new WP_Error( 'dzcod_sheets_off', __( 'Google Sheets sync is off.', 'bytecraftdz-cash-on-delivery' ) );
		}
		$s    = self::settings();
		$body = array(
			'secret'  => $s['secret'],
			'headers' => self::headers(),
			'row'     => array_values( self::order_row( $order ) ),
		);
		return wp_remote_post(
			$s['webhook_url'],
			array(
				'timeout'  => $blocking ? 15 : 5,
				'blocking' => $blocking,
				'headers'  => array( 'Content-Type' => 'application/json' ),
				'body'     => wp_json_encode( $body ),
			)
		);
	}

	public static function send_test() {
		check_admin_referer( 'dzcod_sheets_test' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'bytecraftdz-cash-on-delivery' ) );
		}
		$orders = wc_get_orders(
			array(
				'limit'   => 1,
				'orderby' => 'date',
				'order'   => 'DESC',
				'type'    => 'shop_order',
			)
		);
		$result = $orders ? self::push( $orders[0], true ) : new WP_Error( 'dzcod_no_order', __( 'No order to send yet.', 'bytecraftdz-cash-on-delivery' ) );
		$ok     = ! is_wp_error( $result ) && false !== strpos( (string) wp_remote_retrieve_body( $result ), 'ok' );
		$msg    = is_wp_error( $result ) ? $result->get_error_message() : ( $ok ? '' : wp_strip_all_tags( substr( (string) wp_remote_retrieve_body( $result ), 0, 200 ) ) );
		set_transient( 'dzcod_sheets_test_' . get_current_user_id(), array( $ok, $msg ), 60 );
		wp_safe_redirect( admin_url( 'admin.php?page=' . DZCOD_Admin::PAGE . '&tab=sheets' ) );
		exit;
	}

	/** Apps Script code the store owner pastes in Extensions > Apps Script. */
	public static function apps_script( $secret ) {
		return <<<JS
// ByteCraftDZ COD - Google Sheets sync.
// Deploy > New deployment > Web app > Execute as: Me > Who has access: Anyone.
const SECRET = '{$secret}';

function doPost(e) {
  const data = JSON.parse(e.postData.contents);
  if (SECRET && data.secret !== SECRET) {
    return ContentService.createTextOutput('forbidden');
  }
  const lock = LockService.getScriptLock();
  lock.waitLock(20000);
  try {
    const sheet = SpreadsheetApp.getActiveSpreadsheet().getSheets()[0];
    if (sheet.getLastRow() === 0) {
      sheet.appendRow(data.headers);
      sheet.setFrozenRows(1);
    }
    const row = data.row.map(function (v, i) {
      return (i === 4 || i === 5) && v ? "'" + v : v; // Keep the leading 0 of phone numbers.
    });
    const last = sheet.getLastRow();
    const ids = last > 1 ? sheet.getRange(2, 1, last - 1, 1).getValues() : [];
    for (let i = 0; i < ids.length; i++) {
      if (String(ids[i][0]) === String(row[0])) {
        sheet.getRange(i + 2, 1, 1, row.length).setValues([row]);
        return ContentService.createTextOutput('ok');
      }
    }
    sheet.appendRow(row);
    return ContentService.createTextOutput('ok');
  } finally {
    lock.releaseLock();
  }
}
JS;
	}

	// ---------------------------------------------------------------------
	// CSV export
	// ---------------------------------------------------------------------

	public static function export_csv() {
		check_admin_referer( 'dzcod_export_csv' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'bytecraftdz-cash-on-delivery' ) );
		}
		$days = isset( $_GET['days'] ) ? absint( $_GET['days'] ) : 30;
		$args = array(
			'limit'       => 5000,
			'orderby'     => 'date',
			'order'       => 'DESC',
			'type'        => 'shop_order',
			'created_via' => 'dzcod',
		);
		if ( $days > 0 ) {
			$args['date_created'] = '>' . ( time() - $days * DAY_IN_SECONDS );
		}
		$orders = wc_get_orders( $args );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=cod-orders-' . gmdate( 'Y-m-d' ) . '.csv' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming the download.
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- UTF-8 BOM so Excel shows Arabic.
		fputcsv( $out, self::headers() );
		foreach ( $orders as $order ) {
			$row = array_values( self::order_row( $order ) );
			foreach ( $row as $i => $value ) {
				// Neutralize spreadsheet formulas.
				if ( is_string( $value ) && '' !== $value && in_array( $value[0], array( '=', '+', '-', '@' ), true ) ) {
					$row[ $i ] = "'" . $value;
				}
			}
			fputcsv( $out, $row );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	// ---------------------------------------------------------------------
	// Admin tab
	// ---------------------------------------------------------------------

	public static function admin_tab( $s ) {
		$sh = $s['sheets'];

		$test = get_transient( 'dzcod_sheets_test_' . get_current_user_id() );
		if ( $test ) {
			delete_transient( 'dzcod_sheets_test_' . get_current_user_id() );
			if ( $test[0] ) {
				echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Test sent: the last order was written to the sheet.', 'bytecraftdz-cash-on-delivery' ) . '</p></div>';
			} else {
				echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The sheet did not answer "ok". Check the web app URL and that access is set to "Anyone".', 'bytecraftdz-cash-on-delivery' ) . ' ' . esc_html( $test[1] ) . '</p></div>';
			}
		}

		echo '<h2>' . esc_html__( 'Google Sheets', 'bytecraftdz-cash-on-delivery' ) . '</h2>';
		echo '<p>' . esc_html__( 'Each new order is added as a row in your Google Sheet, and the row is updated when the order status changes. Your call-center team can work from the sheet.', 'bytecraftdz-cash-on-delivery' ) . '</p>';
		echo '<table class="form-table">';
		DZCOD_Admin::print_row( __( 'Sync orders', 'bytecraftdz-cash-on-delivery' ), DZCOD_Admin::field( 'checkbox', 'sheets', 'enabled', $sh['enabled'], __( 'Send orders to Google Sheets', 'bytecraftdz-cash-on-delivery' ) ) );
		DZCOD_Admin::print_row( __( 'Web app URL', 'bytecraftdz-cash-on-delivery' ), DZCOD_Admin::field( 'text', 'sheets', 'webhook_url', $sh['webhook_url'] ), __( 'Starts with https://script.google.com/macros/s/', 'bytecraftdz-cash-on-delivery' ) );
		DZCOD_Admin::print_row( __( 'Secret', 'bytecraftdz-cash-on-delivery' ), DZCOD_Admin::field( 'text', 'sheets', 'secret', $sh['secret'] ), __( 'Any password you choose. The same value is written in the script below, so only your store can write to the sheet.', 'bytecraftdz-cash-on-delivery' ) );
		DZCOD_Admin::print_row( __( 'Status updates', 'bytecraftdz-cash-on-delivery' ), DZCOD_Admin::field( 'checkbox', 'sheets', 'send_updates', $sh['send_updates'], __( 'Update the row when the order status or tracking number changes', 'bytecraftdz-cash-on-delivery' ) ) );
		echo '</table>';

		echo '<h3>' . esc_html__( 'Setup', 'bytecraftdz-cash-on-delivery' ) . '</h3><ol>';
		echo '<li>' . esc_html__( 'Create a Google Sheet, then open Extensions > Apps Script.', 'bytecraftdz-cash-on-delivery' ) . '</li>';
		echo '<li>' . esc_html__( 'Replace the code with the script below and save.', 'bytecraftdz-cash-on-delivery' ) . '</li>';
		echo '<li>' . esc_html__( 'Deploy > New deployment > Web app. Execute as: Me. Who has access: Anyone. Copy the web app URL into the field above.', 'bytecraftdz-cash-on-delivery' ) . '</li>';
		echo '<li>' . esc_html__( 'Save the settings, then click "Send a test".', 'bytecraftdz-cash-on-delivery' ) . '</li>';
		echo '</ol>';
		echo '<textarea readonly rows="12" class="large-text code" onclick="this.select()">' . esc_textarea( self::apps_script( str_replace( array( '\\', "'" ), '', $sh['secret'] ) ) ) . '</textarea>';

		$test_url = wp_nonce_url( admin_url( 'admin-post.php?action=dzcod_sheets_test' ), 'dzcod_sheets_test' );
		echo '<p><a class="button" href="' . esc_url( $test_url ) . '">' . esc_html__( 'Send a test (last order)', 'bytecraftdz-cash-on-delivery' ) . '</a></p>';

		echo '<h2>' . esc_html__( 'Export to CSV', 'bytecraftdz-cash-on-delivery' ) . '</h2>';
		echo '<p>' . esc_html__( 'Download the orders placed with the form. The file opens in Excel and Google Sheets.', 'bytecraftdz-cash-on-delivery' ) . '</p><p>';
		foreach ( array( 1 => __( 'Today', 'bytecraftdz-cash-on-delivery' ), 7 => __( 'Last 7 days', 'bytecraftdz-cash-on-delivery' ), 30 => __( 'Last 30 days', 'bytecraftdz-cash-on-delivery' ), 0 => __( 'All', 'bytecraftdz-cash-on-delivery' ) ) as $days => $label ) {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=dzcod_export_csv&days=' . $days ), 'dzcod_export_csv' );
			echo '<a class="button" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a> ';
		}
		echo '</p>';
	}
}
