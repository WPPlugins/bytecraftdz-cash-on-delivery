<?php
/**
 * ByteCraftDZ COD order form.
 *
 * Override it by copying this file to: yourtheme/bytecraftdz-cod/form.php
 * Keep the `name` attributes and the `dzcod-*` classes used by the script.
 *
 * @var WC_Product $product
 * @var array      $settings
 * @var array      $product_data
 * @var string     $form_id
 * @var string     $dir
 * @var string     $wrap_classes
 */

defined( 'ABSPATH' ) || exit;

$g  = $settings['general'];
$t  = $settings['texts'];
$st = $settings['style'];
?>
<div id="<?php echo esc_attr( $form_id ); ?>" class="<?php echo esc_attr( $wrap_classes ); ?>" dir="<?php echo esc_attr( $dir ); ?>" data-product="<?php echo esc_attr( wp_json_encode( $product_data ) ); ?>">
	<form class="dzcod-form" method="post" novalidate>

		<?php do_action( 'dzcod_form_start', $product, $settings ); ?>

		<?php if ( '' !== $g['form_title'] ) : ?>
			<div class="dzcod-title"><?php echo esc_html( $g['form_title'] ); ?></div>
		<?php endif; ?>

		<?php if ( ! empty( $product_data['attributes'] ) ) : ?>
			<div class="dzcod-variations">
				<?php foreach ( $product_data['attributes'] as $attr ) : ?>
					<div class="dzcod-attr" data-attr="<?php echo esc_attr( $attr['key'] ); ?>" data-default="<?php echo esc_attr( $attr['default'] ); ?>">
						<div class="dzcod-attr-label">
							<?php echo esc_html( $attr['label'] ); ?>: <span class="dzcod-attr-value"></span>
						</div>

						<?php if ( 'select' === $g['variation_style'] ) : ?>
							<select class="dzcod-input dzcod-select dzcod-attr-select" name="attributes[<?php echo esc_attr( $attr['key'] ); ?>]">
								<option value=""><?php echo esc_html( $t['txt_choose'] . ' ' . $attr['label'] ); ?></option>
								<?php foreach ( $attr['options'] as $opt ) : ?>
									<option value="<?php echo esc_attr( $opt['value'] ); ?>"><?php echo esc_html( $opt['label'] ); ?></option>
								<?php endforeach; ?>
							</select>
						<?php else : ?>
							<input type="hidden" class="dzcod-attr-input" name="attributes[<?php echo esc_attr( $attr['key'] ); ?>]" value="">
							<div class="dzcod-swatches">
								<?php foreach ( $attr['options'] as $opt ) : ?>
									<button type="button" class="dzcod-swatch" data-value="<?php echo esc_attr( $opt['value'] ); ?>" title="<?php echo esc_attr( $opt['label'] ); ?>">
										<span class="dzcod-swatch-label"><?php echo esc_html( $opt['label'] ); ?></span>
									</button>
								<?php endforeach; ?>
							</div>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>
				<div class="dzcod-error dzcod-variation-error" aria-live="polite"></div>
			</div>
		<?php endif; ?>

		<?php if ( ! empty( $product_data['offers'] ) ) : ?>
			<div class="dzcod-offers" role="radiogroup">
				<?php if ( '' !== $t['txt_offers'] ) : ?>
					<div class="dzcod-attr-label"><?php echo esc_html( $t['txt_offers'] ); ?></div>
				<?php endif; ?>
				<?php foreach ( $product_data['offers'] as $i => $offer ) : ?>
					<label class="dzcod-delivery-option dzcod-offer<?php echo 0 === $i ? ' is-active' : ''; ?>" data-index="<?php echo esc_attr( $i ); ?>">
						<input type="radio" name="offer" value="<?php echo esc_attr( $i ); ?>"<?php checked( 0, $i ); ?>>
						<span class="dzcod-delivery-dot"></span>
						<span class="dzcod-delivery-label">
							<?php echo esc_html( str_replace( '%d', (string) $offer['qty'], $t['txt_offer_qty'] ) ); ?>
							<?php if ( '' !== $offer['label'] ) : ?>
								<span class="dzcod-offer-badge"><?php echo esc_html( $offer['label'] ); ?></span>
							<?php endif; ?>
						</span>
						<span class="dzcod-offer-prices">
							<span class="dzcod-delivery-price"><?php echo wp_kses_post( wc_price( $offer['price'] ) ); ?></span>
							<span class="dzcod-offer-save"></span>
						</span>
					</label>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<div class="dzcod-fields">
			<?php
			foreach ( $settings['fields'] as $key => $field ) {
				DZCOD_Frontend::render_field( $key, $field, $settings );
			}
			?>
		</div>

		<?php do_action( 'dzcod_before_submit', $product, $settings ); ?>

		<div class="dzcod-actions">
			<?php if ( ! empty( $product_data['offers'] ) ) : ?>
				<input type="hidden" name="quantity" value="<?php echo esc_attr( $product_data['offers'][0]['qty'] ); ?>">
			<?php elseif ( $g['show_quantity'] ) : ?>
				<div class="dzcod-qty" aria-label="<?php echo esc_attr( $t['txt_quantity'] ); ?>">
					<button type="button" class="dzcod-qty-btn" data-step="1" aria-label="+">+</button>
					<input type="number" name="quantity" class="dzcod-qty-input" value="1" min="1" step="1" inputmode="numeric">
					<button type="button" class="dzcod-qty-btn" data-step="-1" aria-label="-">&minus;</button>
				</div>
			<?php else : ?>
				<input type="hidden" name="quantity" value="1">
			<?php endif; ?>

			<button type="submit" class="dzcod-submit dzcod-anim-<?php echo esc_attr( $st['button_animation'] ); ?>">
				<span class="dzcod-submit-text"><?php echo esc_html( $g['button_text'] ); ?></span>
				<span class="dzcod-spinner" aria-hidden="true"></span>
			</button>

			<?php if ( $g['cart_enabled'] ) : ?>
				<button type="button" class="dzcod-add-cart">
					<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 4h2l2.2 11.2a1.5 1.5 0 0 0 1.5 1.2h8.6a1.5 1.5 0 0 0 1.5-1.1L21 8H6"/><circle cx="9.5" cy="20" r="1.3"/><circle cx="17.5" cy="20" r="1.3"/></svg>
					<span><?php echo esc_html( $g['cart_button_text'] ); ?></span>
				</button>
			<?php endif; ?>
		</div>

		<?php if ( $g['show_summary'] ) : ?>
			<div class="dzcod-summary">
				<div class="dzcod-summary-title"><?php echo esc_html( $t['txt_summary'] ); ?></div>
				<div class="dzcod-row">
					<span><?php echo esc_html( $t['txt_product'] ); ?> <span class="dzcod-sum-qty"></span></span>
					<span class="dzcod-sum-product"></span>
				</div>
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
		<?php endif; ?>

		<div class="dzcod-message" role="alert" hidden></div>

		<input type="hidden" name="product_id" value="<?php echo esc_attr( $product->get_id() ); ?>">
		<input type="hidden" name="variation_id" value="">
		<?php if ( $settings['security']['honeypot'] ) : ?>
			<div class="dzcod-hp" aria-hidden="true">
				<input type="text" name="dzcod_hp" value="" tabindex="-1" autocomplete="off">
			</div>
		<?php endif; ?>

		<?php do_action( 'dzcod_form_end', $product, $settings ); ?>
	</form>
</div>
