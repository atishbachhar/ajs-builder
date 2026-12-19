<?php
/**
 * Front-end template for builder pages using the blank "canvas" layout
 * (no theme header/footer, nothing but wp_head/wp_footer).
 *
 * @package AJSB_Builder
 */

defined( 'ABSPATH' ) || exit;

$ajsb_builder_id = get_queried_object_id();
if ( is_front_page() && ! $ajsb_builder_id ) {
	$ajsb_builder_id = (int) get_option( 'page_on_front' );
}
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>" />
	<meta name="viewport" content="width=device-width, initial-scale=1" />
	<?php wp_head(); ?>
</head>
<body <?php body_class( 'ajsb-builder-canvas' ); ?>>
<?php wp_body_open(); ?>
<a class="skip-link ajsb-skip-link" href="#main"><?php esc_html_e( 'Skip to content', 'ajs-builder' ); ?></a>

<main id="main" class="ajsb-main ajsb-builder-page ajsb-builder-page--canvas">
	<div class="ajsb-builder-content" data-ajs-canvas>
		<?php echo Ajsb_Builder_Render::document( Ajsb_Builder_Document::get( $ajsb_builder_id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
	</div>
</main>

<?php wp_footer(); ?>
</body>
</html>
