<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Template part for displaying posts
 *
 * @link https://codex.wordpress.org/Template_Hierarchy
 *
 * @package WordPress
 * @subpackage Twenty_Seventeen
 * @since 1.0
 * @version 1.0
 */
global $ife_events;
$start_date_str      = get_post_meta( get_the_ID(), 'start_ts', true );
$start_date_formated = date_i18n( 'F j, Y ', $start_date_str );
$event_address = get_post_meta( get_the_ID(), 'venue_name', true );
$venue_address = get_post_meta( get_the_ID(), 'venue_address', true );
if ( $event_address != '' && $venue_address != '' ) {
	$event_address .= ' - ' . $venue_address;
} elseif ( $venue_address != '' ) {
	$event_address = $venue_address;
}

$ife_options  = get_option( IFE_OPTIONS );
$accent_color = isset( $ife_options['accent_color'] ) ? sanitize_hex_color( $ife_options['accent_color'] ) : '';
if ( empty( $accent_color ) ) {
	$accent_color = '#039ED7';
}
$time_format  = isset( $ife_options['time_format'] ) ? $ife_options['time_format'] : '12hours';
if($time_format == '12hours' ){
    $start_time          = date_i18n( 'h:i a', $start_date_str );
}elseif($time_format == '24hours' ){
    $start_time          = date_i18n( 'H:i', $start_date_str );
}else{
    $start_time          = date_i18n( get_option( 'time_format' ), $start_date_str );
}

$image_url = array();
if ( '' !== get_the_post_thumbnail() ) {
	$image_url = wp_get_attachment_image_src( get_post_thumbnail_id( get_the_ID() ), 'full' );
} elseif ( ! empty( $ife_ed_image ) ) {
	$image_url = wp_get_attachment_image_src( absint( $ife_ed_image ), 'full' );
}
if ( empty( $image_url ) || ! is_array( $image_url ) || empty( $image_url[0] ) ) {
	$image_date = date_i18n( 'F+d', ! empty( $start_date_str ) ? $start_date_str : time() );
	$image_url  = array( 'https://dummyimage.com/420x210/ccc/969696.png?text=' . $image_date );
}
$event_url = get_permalink();
if ( 'yes' === $direct_link ){
	$event_url = get_post_meta( get_the_ID(), 'ife_event_link', true );
}

$eve_cats = array();
$event_categories = wp_get_post_terms( get_the_ID(), $ife_events->cpt->get_event_categroy_taxonomy() );
if ( ! empty( $event_categories ) && ! is_wp_error( $event_categories ) ) {
	foreach ( $event_categories as $event_category ) {
		$term_link = get_term_link( $event_category->term_id );
		if ( ! is_wp_error( $term_link ) ) {
			$eve_cats[] = '<a class="ife_event_cat" style="background-color:' . esc_attr( $accent_color ) . ';" href="' . esc_url( $term_link ) . '">' . esc_html( $event_category->name ) . '</a>';
		}
	}
}

?>
<div <?php post_class( array( $css_class, 'archive-event' ) ); ?> >
	<div class="ife-style2">
		<div class="ife_event_style2">
			<div class="ife_event_thumbnail">
				<a href="<?php echo esc_url( $event_url ); ?>" <?php if ( 'yes' === $direct_link ) : ?>target="_blank" rel="noopener noreferrer"<?php endif; ?> >
					<div class="ife_img_placeholder" style=" background: url('<?php echo esc_url( $image_url[0] ); ?>') no-repeat left top;"></div>
				</a>
				<span class="ife_event_meta_cat">
					<?php
						foreach( $eve_cats as $eve_cat ){
							echo wp_kses_post( $eve_cat );
						}
					?>
				</span>
			</div>
			<div class="ife_event_detail_style2">
				<h2 class="ife_event_title_style2">
					<a style="color:<?php echo esc_attr( $accent_color ); ?>" href="<?php echo esc_url( $event_url ); ?>" <?php if ( 'yes' === $direct_link ) : ?>target="_blank" rel="noopener noreferrer"<?php endif; ?>><?php the_title(); ?></a>
				</h2>
				<div class="ife_event_location_time">
					<div class="ife_event_time">
						<span class="ife_time">
							<i style="color:<?php echo esc_attr( $accent_color ); ?>" class="fa fa-clock-o" aria-hidden="true"></i> <?php echo esc_html( $start_date_formated . ' ' . $start_time ); ?>
						</span>
					</div>
					<div class="ife_location_style2">
						<div class="ife_event_location">
							<?php if ( $event_address != '' ) { ?>
								<i style="color:<?php echo esc_attr( $accent_color ); ?>" class="fa fa-map-marker"></i> <?php echo esc_html( ucfirst( $event_address ) ); ?>
							<?php } ?>
						</div>
					</div>
				</div>
			</div>
		</div>
	</div>
</div>