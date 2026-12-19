<?php
/**
 * Front-end template for builder pages (theme header + footer).
 *
 * @package AJSB_Builder
 */

defined( 'ABSPATH' ) || exit;

$ajsb_builder_id = get_queried_object_id();
if ( is_front_page() && ! $ajsb_builder_id ) {
	$ajsb_builder_id = (int) get_option( 'page_on_front' );
}

get_header();
?>

<main id="main" class="ajsb-main ajsb-builder-page ajsb-builder-main">
	<div class="ajsb-builder-content" data-ajs-canvas>
		<?php echo Ajsb_Builder_Render::document( Ajsb_Builder_Document::get( $ajsb_builder_id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
	</div>
</main>

<?php
get_footer();
