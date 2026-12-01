<?php
/**
 * ByteCraftDZ COD cart page: cart items + COD form.
 *
 * Override it by copying this file to: yourtheme/bytecraftdz-cod/cart.php
 *
 * @var array  $settings
 * @var string $form_id
 * @var string $dir
 * @var string $wrap_classes
 * @var array  $cart_data
 */

defined( 'ABSPATH' ) || exit;

$g  = $settings['general'];
$t  = $settings['texts'];
$st = $settings['style'];
?>
<div id="<?php echo esc_attr( $form_id ); ?>" class="<?php echo esc_attr( $wrap_classes ); ?>" dir="<?php echo esc_attr( $dir ); ?>" data-product="<?php echo esc_attr( wp_json_encode( $cart_data ) ); ?>">
	<div class="dzcod-cart-layout">
		<section class="dzcod-cart-box">
			<div class="dzcod-title"><?php echo esc_html( $t['txt_cart_items'] ); ?> (<span class="dzcod-cart-count"><?php echo (int) $cart_data['count']; ?></span>)</div>
			<div class="dzcod-cart-items"><?php DZCOD_Cart::items(); ?></div>
			<a class="dzcod-continue-link" href="<?php echo esc_url( wc_get_page_permalink( 'shop' ) ); ?>"><?php echo esc_html( $t['txt_continue'] ); ?></a>
		</section>

		<form class="dzcod-form dzcod-cart-form" method="post" novalidate>
			<?php do_action( 'dzcod_cart_form_start', $settings ); ?>

			<div class="dzcod-title"><?php echo esc_html( $t['txt_delivery_info'] ); ?></div>

			<div class="dzcod-fields">
				<?php
				foreach ( $settings['fields'] as $key => $field ) {
					DZCOD_Frontend::render_field( $key, $field, $settings );
				}
				?>
			</div>

			<div class="dzcod-summary">
				<?php if ( $settings['shipping']['enable_prices'] ) : ?>
				<div class="dzcod-row">
					<span><?php echo esc_html( $t['txt_subtotal'] ); ?></span>
					<span class="dzcod-sum-product"></span>
				</div>
				<?php endif; ?>
				<?php if ( $settings['shipping']['enable_prices'] ) : ?>
				<div class="dzcod-row">
					<span><?php echo esc_html( $t['txt_shipping'] ); ?></span>
					<span class="dzcod-sum-shipping"></span>
				</div>
				<?php endif; ?>
				<div class="dzcod-row dzcod-row-total">
					<span><?php echo esc_html( $t['txt_total'] ); ?></span>
					<span class="dzcod-sum-total"></span>
				</div>
			</div>

			<div class="dzcod-actions">
				<button type="submit" class="dzcod-submit dzcod-anim-<?php echo esc_attr( $st['button_animation'] ); ?>">
					<span class="dzcod-submit-text"><?php echo esc_html( $g['cart_submit_text'] ); ?></span>
					<span class="dzcod-spinner" aria-hidden="true"></span>
				</button>
			</div>

			<div class="dzcod-message" role="alert" hidden></div>

			<input type="hidden" name="mode" value="cart">
			<?php if ( $settings['security']['honeypot'] ) : ?>
				<div class="dzcod-hp" aria-hidden="true">
					<input type="text" name="dzcod_hp" value="" tabindex="-1" autocomplete="off">
				</div>
			<?php endif; ?>

			<?php do_action( 'dzcod_cart_form_end', $settings ); ?>
		</form>
	</div>
</div>
