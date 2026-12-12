<?php
/**
 * Server-side renderer. This is the single source of truth for front-end
 * markup: the editor preview, the REST render endpoint and the live site all
 * use exactly the same code path.
 *
 * @package Ajs_Builder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Rendering engine.
 */
class Ajs_Builder_Render {

	/**
	 * Render a whole document.
	 *
	 * @param array $data Document data.
	 * @return string
	 */
	public static function document( $data ) {
		$sections = isset( $data['sections'] ) && is_array( $data['sections'] ) ? $data['sections'] : array();
		$html     = '';
		foreach ( $sections as $section ) {
			$html .= self::section( $section );
		}
		return self::optimize_images( $html );
	}

	/**
	 * Preload tags for the first section's background image.
	 *
	 * A CSS background is only discovered after the stylesheet is parsed, and
	 * fetchpriority can't be put on a CSS url(), so the image is preloaded
	 * with fetchpriority="high" from <head>. Only the first section is used:
	 * it is the one visible on load, and boosting every section would make
	 * them compete. Tablet/mobile swaps get their own media queries so each
	 * device downloads just the image it shows.
	 *
	 * @param array $data Document data.
	 * @return string
	 */
	public static function hero_bg_preloads( $data ) {
		$sections = isset( $data['sections'] ) && is_array( $data['sections'] ) ? $data['sections'] : array();
		$first    = reset( $sections );
		if ( ! is_array( $first ) || empty( $first['settings'] ) || ! is_array( $first['settings'] ) ) {
			return '';
		}
		$s = $first['settings'];

		$desktop = self::media_url( ajs_builder_get( $s, 'bg_image', array() ) );
		$tablet  = self::media_url( ajs_builder_get( $s, 'bg_image_tablet', array() ) );
		$mobile  = self::media_url( ajs_builder_get( $s, 'bg_image_mobile', array() ) );
		$tablet  = $tablet ? $tablet : $desktop;
		$mobile  = $mobile ? $mobile : $tablet;

		// Same ranges as the responsive CSS (tablet <=1024px, mobile <=767px).
		$devices = array(
			'desktop' => array( $desktop, '(min-width:1025px)' ),
			'tablet'  => array( $tablet, '(min-width:768px) and (max-width:1024px)' ),
			'mobile'  => array( $mobile, '(max-width:767px)' ),
		);

		$by_url = array();
		foreach ( $devices as $dev => $pair ) {
			if ( '' === $pair[0] || ajs_builder_get( $s, 'hide_' . $dev, false ) ) {
				continue;
			}
			$by_url[ $pair[0] ][] = $pair[1];
		}

		$out = '';
		foreach ( $by_url as $url => $queries ) {
			$media = 3 === count( $queries ) ? '' : ' media="' . esc_attr( implode( ', ', $queries ) ) . '"';
			$out  .= '<link rel="preload" as="image" href="' . esc_url( $url ) . '" fetchpriority="high"' . $media . ">\n";
		}
		return $out;
	}

	/**
	 * Add width/height, srcset/sizes and decoding hints to every <img> that
	 * points at the media library, so images don't shift the layout and
	 * browsers can pick a right-sized file.
	 *
	 * @param string $html Rendered HTML.
	 * @return string
	 */
	public static function optimize_images( $html ) {
		if ( false === stripos( $html, '<img' ) || ! apply_filters( 'ajs_builder_optimize_images', true ) ) {
			return $html;
		}
		$out = preg_replace_callback( '/<img\b[^>]*>/i', array( __CLASS__, 'optimize_img_tag' ), $html );
		return is_string( $out ) ? $out : $html;
	}

	/**
	 * Enhance one <img> tag (attributes already present are kept).
	 *
	 * @param array $m Regex match.
	 * @return string
	 */
	private static function optimize_img_tag( $m ) {
		$tag = $m[0];
		if ( ! preg_match( '/\ssrc\s*=\s*(["\'])(.*?)\1/i', $tag, $sm ) ) {
			return $tag;
		}
		$src  = html_entity_decode( $sm[2], ENT_QUOTES );
		$info = self::image_info( $src );

		$add = '';
		if ( $info && $info['w'] && $info['h'] && ! preg_match( '/\s(width|height)\s*=/i', $tag ) ) {
			$add .= ' width="' . (int) $info['w'] . '" height="' . (int) $info['h'] . '"';
		}

		if ( $info && $info['id'] && ! preg_match( '/\ssrcset\s*=/i', $tag ) ) {
			$meta = wp_get_attachment_metadata( $info['id'] );
			if ( is_array( $meta ) && $info['w'] && $info['h'] ) {
				$size   = array( (int) $info['w'], (int) $info['h'] );
				$srcset = wp_calculate_image_srcset( $size, $src, $meta, $info['id'] );
				if ( $srcset ) {
					// A fixed CSS width (e.g. a logo) means the browser only
					// ever needs that many pixels; otherwise use WP's default.
					if ( preg_match( '/\sstyle\s*=\s*(["\'])[^"\']*(?<![-\w])width\s*:\s*(\d+)px/i', $tag, $wm ) ) {
						$sizes = (int) $wm[2] . 'px';
					} else {
						$sizes = wp_calculate_image_sizes( $size, $src, $meta, $info['id'] );
					}
					$add .= ' srcset="' . esc_attr( $srcset ) . '"';
					if ( $sizes ) {
						$add .= ' sizes="' . esc_attr( $sizes ) . '"';
					}
				}
			}
		}

		if ( ! preg_match( '/\sdecoding\s*=/i', $tag ) ) {
			$add .= ' decoding="async"';
		}

		if ( '' === $add ) {
			return $tag;
		}
		return preg_replace( '/\s*\/?>$/', $add . '>', $tag, 1 );
	}

	/**
	 * Size and attachment id of an uploads image URL (cached).
	 *
	 * @param string $src Image URL.
	 * @return array{w:int,h:int,id:int}|null
	 */
	private static function image_info( $src ) {
		static $cache = array();

		$src = strtok( $src, '?#' );
		if ( ! $src || preg_match( '/\.svg$/i', $src ) ) {
			return null;
		}
		if ( array_key_exists( $src, $cache ) ) {
			return $cache[ $src ];
		}

		$uploads = wp_get_upload_dir();
		$base    = preg_replace( '#^https?:#i', '', $uploads['baseurl'] );
		$rel_src = preg_replace( '#^https?:#i', '', $src );
		if ( 0 !== strpos( $rel_src, $base . '/' ) ) {
			$cache[ $src ] = null; // Not a media-library file.
			return null;
		}
		$relative = ltrim( substr( $rel_src, strlen( $base ) ), '/' );

		$key    = 'ajs_builder_img_' . md5( $relative );
		$stored = get_transient( $key );
		if ( is_array( $stored ) ) {
			$cache[ $src ] = $stored;
			return $stored;
		}

		$info = array( 'w' => 0, 'h' => 0, 'id' => 0 );

		$id = attachment_url_to_postid( $src );
		if ( ! $id ) {
			// Resized copy such as photo-300x200.webp: look up the original.
			$orig = preg_replace( '/-\d+x\d+(\.[a-z0-9]+)$/i', '$1', $src );
			if ( $orig !== $src ) {
				$id = attachment_url_to_postid( $orig );
			}
		}
		$info['id'] = (int) $id;

		$file = wp_basename( $relative );
		$meta = $id ? wp_get_attachment_metadata( $id ) : null;
		if ( is_array( $meta ) ) {
			if ( ! empty( $meta['file'] ) && wp_basename( $meta['file'] ) === $file ) {
				$info['w'] = isset( $meta['width'] ) ? (int) $meta['width'] : 0;
				$info['h'] = isset( $meta['height'] ) ? (int) $meta['height'] : 0;
			} elseif ( ! empty( $meta['sizes'] ) ) {
				foreach ( $meta['sizes'] as $size ) {
					if ( isset( $size['file'] ) && $size['file'] === $file ) {
						$info['w'] = (int) $size['width'];
						$info['h'] = (int) $size['height'];
						break;
					}
				}
			}
		}

		// Not in the metadata (or not an attachment): read the file header.
		if ( ! $info['w'] || ! $info['h'] ) {
			$path = trailingslashit( $uploads['basedir'] ) . $relative;
			if ( is_readable( $path ) ) {
				$dims = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				if ( $dims ) {
					$info['w'] = (int) $dims[0];
					$info['h'] = (int) $dims[1];
				}
			}
		}

		set_transient( $key, $info, WEEK_IN_SECONDS );
		$cache[ $src ] = $info;
		return $info;
	}

	/**
	 * Sanitised section anchor, used as the section's HTML ID.
	 *
	 * Accepts both "about" and "#about" so editors can paste a link target.
	 *
	 * @param array $settings Section settings.
	 * @return string
	 */
	private static function section_anchor( $settings ) {
		$value = ajs_builder_get( $settings, 'anchor', '' );
		if ( '' === $value || null === $value ) {
			return '';
		}
		$value = trim( (string) $value );
		$value = ltrim( $value, '#' );
		if ( '' === $value ) {
			return '';
		}
		return sanitize_title( $value );
	}

	/**
	 * Render a section.
	 *
	 * @param array $section Section data.
	 * @return string
	 */
	public static function section( $section ) {
		$id       = isset( $section['id'] ) ? $section['id'] : '';
		$settings = isset( $section['settings'] ) ? $section['settings'] : array();

		$width = ajs_builder_get( $settings, 'content_width', Ajs_Builder_Settings::get( 'default_content_width', 'boxed' ) );

		$rules = self::box_rules( $settings );

		$bg_url   = self::media_url( ajs_builder_get( $settings, 'bg_image', array() ) );
		$bg_color = ajs_builder_get( $settings, 'bg_color', '' );

		// When a background opacity below 100% is requested the background is
		// painted on a dedicated layer so the section's content stays opaque.
		$bg_layer = self::section_bg_layer( $settings );

		$bg_rules = array();
		if ( $bg_color ) {
			$bg_rules['background-color'] = $bg_color;
		}
		if ( $bg_url ) {
			$bg_rules['background-image'] = 'url(' . esc_url_raw( $bg_url ) . ')';
			$bg_rules                     = array_merge( $bg_rules, self::bg_image_rules( $settings ) );
		}

		if ( ajs_builder_get( $settings, 'text_color', '' ) ) {
			$rules['color'] = ajs_builder_get( $settings, 'text_color', '' );
		}

		$rules['border-radius'] = self::radius_value( ajs_builder_get( $settings, 'radius', '' ) );

		if ( $bg_layer ) {
			$bg_rules['opacity'] = min( 100, max( 0, (float) ajs_builder_get( $settings, 'bg_opacity', 100 ) ) ) / 100;
		} else {
			$rules = array_merge( $rules, $bg_rules );
		}

		$class = 'ajs-b-section ajs-b-section--' . esc_attr( $width );
		if ( ajs_builder_get( $settings, 'css_class', '' ) ) {
			$class .= ' ' . sanitize_text_field( ajs_builder_get( $settings, 'css_class', '' ) );
		}
		$class .= self::visibility_class( $settings );

		$attrs = '';
		if ( $id ) {
			$attrs .= ' data-id="' . esc_attr( $id ) . '"';
			$attrs .= ' data-ajs-id="' . esc_attr( $id ) . '"';
		}
		$anchor = self::section_anchor( $settings );
		if ( $anchor ) {
			$attrs .= ' id="' . esc_attr( $anchor ) . '" data-ajs-anchor="1"';
		} elseif ( ajs_builder_get( $settings, 'css_id', '' ) ) {
			// CSS ID keeps working as a link target for sections saved before Anchor existed.
			$attrs .= ' id="' . esc_attr( sanitize_text_field( ajs_builder_get( $settings, 'css_id', '' ) ) ) . '"';
		}

		// Overlay layer.
		$overlay = '';
		$ov      = ajs_builder_get( $settings, 'bg_overlay', '' );
		$ov_op   = ajs_builder_get( $settings, 'bg_overlay_opacity', '' );
		// A gradient overlay is always rendered (it can tint a plain colour
		// background too); a solid overlay still needs a background image.
		$ov_grad = ajs_builder_is_gradient( $ov );
		if ( $ov_grad || ( $bg_url && ( $ov || '' !== $ov_op ) ) ) {
			$opacity = ( '' === $ov_op ) ? 0.5 : ( (float) $ov_op / 100 );
			// ajs_builder_style() moves a gradient from background-color to background-image.
			$overlay = '<span class="ajs-b-section__overlay"' . ajs_builder_style(
				array(
					'background-color' => $ov ? $ov : '#000000',
					'opacity'          => $opacity,
				)
			) . '></span>';
		}

		// Optional background layer (used when background opacity < 100%).
		$bg_html = $bg_layer ? '<span class="ajs-b-section__bg"' . ajs_builder_style( $bg_rules ) . '></span>' : '';

		$columns = isset( $section['columns'] ) && is_array( $section['columns'] ) ? $section['columns'] : array();

		// A sticky container that is alone in its section can't move inside it
		// (the section is exactly its height), so the section sticks instead.
		$sticky_section = false;
		if ( 1 === count( $columns ) ) {
			$only   = reset( $columns );
			$sticky = self::sticky_parts( isset( $only['settings'] ) ? $only['settings'] : array() );
			if ( '' !== $sticky['class'] ) {
				$sticky_section = true;
				$class         .= $sticky['class'];
				$rules          = array_merge( $rules, $sticky['rules'] );
			}
		}

		$cols = '';
		foreach ( $columns as $column ) {
			$cols .= self::column( $column, $sticky_section );
		}

		$container_rules = array();
		if ( 'boxed' === $width ) {
			$cw = ajs_builder_get( $settings, 'content_custom_width', '' );
			if ( '' !== $cw && null !== $cw && (float) $cw > 0 ) {
				$container_rules['max-width'] = (float) $cw . 'px';
			}
		}

		$row_rules = self::row_rules( $settings );

		$inner = '<div class="ajs-b-container ajs-b-container--' . esc_attr( $width ) . '"' . ajs_builder_style( $container_rules ) . '>'
			. '<div class="ajs-b-row"' . self::row_data_attrs( $settings )
			// Duplicated containers stack vertically inside the section.
			. ( ! empty( $settings['stack_containers'] ) && count( $columns ) > 1 ? ' data-ajs-containers="stack"' : '' )
			. ajs_builder_style( $row_rules ) . '>'
			. $cols
			. '</div></div>';

		return self::responsive_block( 'section', $id, $settings )
			. '<section class="' . esc_attr( $class ) . '" data-type="section" data-element="section"' . $attrs . ajs_builder_style( $rules ) . '>'
			. $bg_html . $overlay . $inner . '</section>';
	}

	/**
	 * Render a column.
	 *
	 * @param array $column Column data.
	 * @return string
	 */
	public static function column( $column, $sticky_on_parent = false ) {
		$id       = isset( $column['id'] ) ? $column['id'] : '';
		$settings = isset( $column['settings'] ) ? $column['settings'] : array();

		$rules = self::box_rules( $settings );
		$rules = array_merge( $rules, self::col_width_rules( $settings ) );

		if ( ajs_builder_get( $settings, 'bg_color', '' ) ) {
			$rules['background-color'] = ajs_builder_get( $settings, 'bg_color', '' );
		}
		if ( ajs_builder_get( $settings, 'text_color', '' ) ) {
			$rules['color'] = ajs_builder_get( $settings, 'text_color', '' );
		}

		$rules['border-radius'] = self::radius_value( ajs_builder_get( $settings, 'radius', '' ) );

		$col_bg_url = self::media_url( ajs_builder_get( $settings, 'bg_image', array() ) );
		if ( $col_bg_url ) {
			$rules['background-image'] = 'url(' . esc_url_raw( $col_bg_url ) . ')';
			$rules                     = array_merge( $rules, self::bg_image_rules( $settings ) );
		}

		$rules['--ajs-col-justify'] = self::col_justify_map( ajs_builder_get( $settings, 'v_align', '' ) );
		if ( ! empty( $settings['v_align_tablet'] ) ) {
			$rules['--ajs-col-justify-t'] = self::col_justify_map( $settings['v_align_tablet'] );
		}
		if ( ! empty( $settings['v_align_mobile'] ) ) {
			$rules['--ajs-col-justify-m'] = self::col_justify_map( $settings['v_align_mobile'] );
		}

		// Lay the column's modules out vertically (default) or side by side.
		if ( 'row' === ajs_builder_get( $settings, 'direction', '' ) ) {
			$rules = array_merge( $rules, self::col_dir_rules( 'row' ) );
		}

		$class = 'ajs-b-col';
		if ( ajs_builder_get( $settings, 'css_class', '' ) ) {
			$class .= ' ' . sanitize_text_field( ajs_builder_get( $settings, 'css_class', '' ) );
		}
		// When the section itself is made sticky the column must not be.
		if ( ! $sticky_on_parent ) {
			$sticky = self::sticky_parts( $settings );
			$class .= $sticky['class'];
			$rules  = array_merge( $rules, $sticky['rules'] );
		}
		$class .= self::visibility_class( $settings );
		$attrs = '';
		if ( $id ) {
			$attrs .= ' data-id="' . esc_attr( $id ) . '"';
			$attrs .= ' data-ajs-id="' . esc_attr( $id ) . '"';
		}
		if ( ajs_builder_get( $settings, 'css_id', '' ) ) {
			$attrs .= ' id="' . esc_attr( sanitize_text_field( ajs_builder_get( $settings, 'css_id', '' ) ) ) . '"';
		}

		$widgets = isset( $column['widgets'] ) && is_array( $column['widgets'] ) ? $column['widgets'] : array();
		$html    = '';
		foreach ( $widgets as $widget ) {
			$html .= self::widget( $widget );
		}
		if ( '' === $html ) {
			$html = '<div class="ajs-b-empty">' . esc_html__( 'Drag a module here', 'ajs-builder' ) . '</div>';
		}

		return self::responsive_block( 'column', $id, $settings )
			. '<div class="' . esc_attr( $class ) . '" data-type="column" data-element="column"' . $attrs . ajs_builder_style( $rules ) . '>' . $html . '</div>';
	}

	/**
	 * Render a widget.
	 *
	 * @param array $widget Widget data.
	 * @return string
	 */
	public static function widget( $widget ) {
		$id       = isset( $widget['id'] ) ? $widget['id'] : '';
		$type     = isset( $widget['type'] ) ? $widget['type'] : '';
		$settings = isset( $widget['settings'] ) ? $widget['settings'] : array();
		$settings = self::legacy_settings( $type, $settings );

		$inner = self::widget_inner( $type, $settings, $widget );
		if ( '' === $inner ) {
			return '';
		}

		$rules = self::box_rules( $settings );
		// Row widgets paint their own padding + background on the inner
		// .ajs-b-row so padding sits inside the background, not outside it.
		// Margin stays on the wrapper (outside the background by design).
		if ( 'row' === $type ) {
			unset( $rules['padding'] );
		}
		// Typography is applied at the widget wrapper so every module inherits
		// the chosen font family/size/weight across all of its text content.
		$typo = ajs_builder_typography_css( ajs_builder_get( $settings, 'typography', array() ) );
		if ( $typo ) {
			$rules = array_merge( $rules, $typo );
		}
		// ...but most modules declare their own font-size / font-weight on the
		// elements that actually hold the text. Such a declaration always beats
		// an inherited value, so the control silently did nothing there. This
		// scoped rule targets those elements directly.
		$typo_css = self::typography_style( $id, $type, $typo, $settings );
		if ( ajs_builder_get( $settings, 'text_color', '' ) && ! in_array( $type, array( 'heading', 'button', 'cta' ), true ) ) {
			$rules['color'] = ajs_builder_get( $settings, 'text_color', '' );
		}

		$class = 'ajs-b-widget ajs-b-widget--' . sanitize_html_class( $type );
		if ( ajs_builder_get( $settings, 'css_class', '' ) ) {
			$class .= ' ' . sanitize_text_field( ajs_builder_get( $settings, 'css_class', '' ) );
		}
		$class .= self::visibility_class( $settings );
		$attrs = ' data-type="widget" data-element="widget" data-widget="' . esc_attr( $type ) . '"';
		if ( $id ) {
			$attrs .= ' data-id="' . esc_attr( $id ) . '"';
			$attrs .= ' data-ajs-id="' . esc_attr( $id ) . '"';
		}
		if ( ajs_builder_get( $settings, 'css_id', '' ) ) {
			$attrs .= ' id="' . esc_attr( sanitize_text_field( ajs_builder_get( $settings, 'css_id', '' ) ) ) . '"';
		}

		// Content that cannot be expressed as a CSS override (text, image
		// source, links) is re-rendered once per device and toggled with CSS.
		$variants_css = '';
		list( $variant_html, $variants_css ) = self::content_variants( $type, $settings, $widget, $id );
		if ( '' !== $variant_html ) {
			$inner = $variant_html;
		}
		$inner = self::apply_link_targets( $inner, $type, $settings );

		return $typo_css
			. self::responsive_block( 'widget', $id, $settings, $type )
			. '<div class="' . esc_attr( $class ) . '"' . $attrs . ajs_builder_style( $rules ) . '>' . $inner . '</div>'
			. $variants_css;
	}

	/**
	 * The text elements inside a module that the Typography control reaches.
	 *
	 * 'font_only' => selectors that receive every other typography property
	 *                (family, weight, line-height, ...) but keep their own
	 *                font-size.
	 * 'size_roles' => role => selectors that receive a role-based font-size
	 *                from title_size/subtitle_size/content_size controls.
	 * Legacy 'size' kept for backwards compatibility.
	 *
	 * Icons, badges and counters are intentionally left out: they have their
	 * own size controls and are scaled with font-size.
	 *
	 * @param string $type Widget type.
	 * @return array Targets.
	 */
	private static function typography_targets( $type ) {
		$map = array(
			'heading'            => array(
				'size_roles' => array(
					'title'    => array( '.ajs-w-heading' ),
					'subtitle' => array( '.ajs-w-heading__subtitle' ),
				),
				'font_only'  => array(),
			),
			'text'               => array(
				'size_roles' => array(
					'content' => array( '.ajs-w-text' ),
				),
				'font_only'  => array( '.ajs-w-text > *' ),
			),
			'html'               => array(
				'size_roles' => array(
					'content' => array( '.ajs-w-html' ),
				),
				'font_only'  => array( '.ajs-w-html > *' ),
			),
			'shortcode'          => array(
				'size_roles' => array(
					'content' => array( '.ajs-w-shortcode' ),
				),
				'font_only'  => array( '.ajs-w-shortcode > *' ),
			),
			'image'              => array(
				'size_roles' => array(
					'content' => array( '.ajs-w-image__cap' ),
				),
				'font_only'  => array(),
			),
			'button'             => array(
				'size_roles' => array(
					'content' => array( '.ajs-btn' ),
				),
				'font_only'  => array( '.ajs-btn__label' ),
			),
			'icon-box'           => array(
				'size_roles' => array(
					'title'   => array( '.ajs-w-iconbox__title' ),
					'content' => array( '.ajs-w-iconbox__text' ),
				),
				'font_only'  => array(),
			),
			'image-box'          => array(
				'size_roles' => array(
					'title'   => array( '.ajs-w-imgbox__title' ),
					'content' => array( '.ajs-w-imgbox__text', '.ajs-w-imgbox__btn' ),
				),
				'font_only'  => array(),
			),
			'icon-list'          => array(
				'size_roles' => array(
					'content' => array( '.ajs-w-iconlist__text' ),
				),
				'font_only'  => array(),
			),
			'counter'            => array(
				'size_roles' => array(
					'title'   => array( '.ajs-w-counter__num' ),
					'content' => array( '.ajs-w-counter__title' ),
				),
				'font_only'  => array(),
			),
			'testimonial'        => array(
				'size_roles' => array(
					'title'   => array( '.ajs-testimonial__title' ),
					'content' => array( '.ajs-w-testimonial__quote', '.ajs-w-testimonial__name', '.ajs-w-testimonial__role' ),
				),
				// The slider title never followed the Typography size; keep it that way.
				'no_legacy_title' => true,
				'font_only'  => array(),
			),
			'cta'                => array(
				'size_roles' => array(
					'title'   => array( '.ajs-w-cta__title' ),
					'content' => array( '.ajs-w-cta__text' ),
				),
				'font_only'  => array( '.ajs-w-cta .ajs-btn' ),
			),
			'accordion'          => array(
				'size_roles' => array(
					'title' => array( '.ajs-acc__title' ),
				),
				'font_only'  => array(),
			),
			'tabs'               => array(
				'size_roles' => array(
					'title' => array( '.ajs-tabs__tab' ),
				),
				'font_only'  => array(),
			),
			'group-slider'       => array(
				'size_roles' => array(
					'title'   => array( '.ajs-gslider__title' ),
					'content' => array( '.ajs-gslider__text' ),
				),
				'font_only'  => array(),
			),
			'accordion-photo'    => array(
				'size_roles' => array(
					'title'   => array( '.ajs-accph__label' ),
					'content' => array( '.ajs-accph__text', '.ajs-accph__list' ),
				),
				'font_only'  => array( '.ajs-accph__title' ),
			),
			'progress'           => array(
				'size_roles' => array(
					'title'   => array( '.ajs-w-progress__title', '.ajs-w-progress__pct' ),
					'content' => array(),
				),
				'font_only'  => array(),
			),
			'products'           => array(
				'size_roles' => array(
					'content' => array( '.ajs-w-products' ),
				),
				'font_only'  => array( '.ajs-w-products .woocommerce-loop-product__title' ),
			),
			'products-carousel'  => array(
				'size_roles' => array(
					'content' => array( '.ajs-w-products' ),
				),
				'font_only'  => array( '.ajs-w-products .woocommerce-loop-product__title' ),
			),
			'product-tabs'       => array(
				'size_roles' => array(
					'title' => array( '.ajs-tabs__tab' ),
				),
				'font_only'  => array( '.ajs-w-ptabs .woocommerce-loop-product__title' ),
			),
			'featured-category'  => array(
				'size_roles' => array(
					'title'    => array( '.ajs-fcat__title' ),
					'subtitle' => array( '.ajs-fcat__subtitle' ),
					'name'     => array( '.ajs-w-fcat__name' ),
					'content'  => array( '.ajs-w-fcat__desc', '.ajs-w-fcat__count' ),
				),
				// Typography font size goes to the names (see legacy_settings()), not the heading.
				'no_legacy_title' => true,
				'font_only'  => array(),
			),
			'logo'               => array(
				'size_roles' => array(
					'content' => array( '.ajs-w-logo__text' ),
				),
				'font_only'  => array(),
			),
			'slider'             => array(
				'size_roles' => array(
					'title'   => array( '.ajs-w-slider__heading' ),
					'content' => array( '.ajs-w-slider__text' ),
				),
				'font_only'  => array( '.ajs-w-slider__btn' ),
			),
			'breadcrumb'         => array(
				'size_roles' => array(
					'content' => array( '.ajs-w-crumbs' ),
				),
				'font_only'  => array(
					'.ajs-w-crumbs__link',
					'.ajs-w-crumbs__label',
					'.ajs-w-crumbs__sep',
				),
			),
			'nav'                => array(
				'size_roles' => array(
					'content' => array( '.ajs-w-nav' ),
				),
				'font_only'  => array(
					'.ajs-w-nav__list a',
					'.ajs-w-nav .sub-menu a',
					'.ajs-w-nav__toggle',
				),
			),
			'wp-navigation'      => array(
				'size_roles' => array(
					'content' => array( '.ajs-w-nav' ),
				),
				'font_only'  => array(
					'.ajs-w-nav__list a',
					'.ajs-w-nav .sub-menu a',
					'.ajs-w-nav__toggle',
				),
			),
			'search'             => array(
				'size_roles' => array(
					'content' => array( '.ajs-w-search__input' ),
				),
				'font_only'  => array(),
			),
			'cart'               => array(
				'size_roles' => array(
					'content' => array( '.ajs-w-cart__label', '.ajs-w-cart__price' ),
				),
				'font_only'  => array(),
			),
			'account'            => array(
				'size_roles' => array(
					'content' => array( '.ajs-w-account__label' ),
				),
				'font_only'  => array(),
			),
			'compare'            => array(
				'size_roles' => array(
					'content' => array( '.ajs-w-compare__label' ),
				),
				'font_only'  => array(),
			),
			'posts'              => array(
				'size_roles' => array(
					'title'   => array( '.ajs-post__title' ),
					'content' => array( '.ajs-post__excerpt' ),
				),
				'font_only'  => array(
					'.ajs-post__meta',
					'.ajs-post__cat',
					'.ajs-post__more',
				),
			),
			'loop-carousel'      => array(
				'size_roles' => array(
					'title'   => array( '.ajs-post__title' ),
					'content' => array( '.ajs-post__excerpt' ),
				),
				'font_only'  => array(
					'.ajs-post__meta',
					'.ajs-post__cat',
					'.ajs-post__more',
				),
			),
			'author-box'         => array(
				'size_roles' => array(
					'title'   => array( '.ajs-authorbox__name' ),
					'content' => array( '.ajs-authorbox__bio' ),
				),
				'font_only'  => array(
					'.ajs-authorbox__heading',
					'.ajs-authorbox__role',
				),
			),
			'cf7'                => array(
				'size_roles' => array(
					'title' => array( '.ajs-w-cf7__title' ),
				),
				'font_only'  => array(
					'.ajs-w-cf7 input',
					'.ajs-w-cf7 textarea',
					'.ajs-w-cf7 button',
					'.ajs-w-cf7 label',
				),
			),
			'ajs-contact-form'   => array(
				'size_roles' => array(
					'title' => array( '.ajs-w-contact-form__title' ),
				),
				'font_only'  => array(
					'.ajs-w-contact-form .ajs-cf',
					'.ajs-w-contact-form input',
					'.ajs-w-contact-form textarea',
					'.ajs-w-contact-form select',
					'.ajs-w-contact-form button',
					'.ajs-w-contact-form label',
				),
			),
			// WordPress widgets all share the same markup.
			'wp'                 => array(
				'size_roles' => array(
					'title' => array( '.ajs-w-widget__title' ),
				),
				'font_only'  => array(
					'.ajs-w-widget__title a',
					'.ajs-w-widget nav',
					'.ajs-w-widget nav li',
					'.ajs-w-widget nav li a',
				),
			),
		);

		// WordPress widgets share one target map, but a dedicated module (such
		// as wp-navigation) keeps its own entry.
		if ( ! isset( $map[ $type ] ) && 0 === strpos( $type, 'wp-' ) ) {
			$type = 'wp';
		}

		return isset( $map[ $type ] ) ? $map[ $type ] : array();
	}

	/**
	 * How a link should open: '' (leave as rendered), '_self', '_blank' or
	 * 'window'. An unset choice falls back to the old "new tab" switch.
	 *
	 * @param array  $values Settings (or a repeater item).
	 * @param string $key    Link key.
	 * @param array  $def    The "{key}_open" control definition.
	 * @return string
	 */
	public static function link_open_mode( $values, $key, $def ) {
		$mode = isset( $values[ $key . '_open' ] ) ? (string) $values[ $key . '_open' ] : '';
		if ( '' === $mode && ! empty( $def['legacy'] ) && ! empty( $values[ $def['legacy'] ] ) ) {
			$mode = '_blank';
		}
		return in_array( $mode, array( '_self', '_blank', 'window' ), true ) ? $mode : '';
	}

	/**
	 * Collect [url, mode] pairs for a widget's link controls.
	 *
	 * @param array $controls Control definitions.
	 * @param array $values   Settings (or a repeater item).
	 * @param array $pairs    Accumulator.
	 * @return array
	 */
	private static function link_open_pairs( $controls, $values, $pairs = array() ) {
		foreach ( $controls as $key => $def ) {
			if ( isset( $def['type'] ) && 'repeater' === $def['type'] && ! empty( $def['fields'] ) && ! empty( $values[ $key ] ) && is_array( $values[ $key ] ) ) {
				foreach ( $values[ $key ] as $item ) {
					if ( is_array( $item ) ) {
						$pairs = self::link_open_pairs( $def['fields'], $item, $pairs );
					}
				}
				continue;
			}
			if ( ! Ajs_Builder_Widgets::is_link_control( $key, $def ) || empty( $values[ $key ] ) || ! is_string( $values[ $key ] ) ) {
				continue;
			}
			$mode = self::link_open_mode( $values, $key, isset( $controls[ $key . '_open' ] ) ? $controls[ $key . '_open' ] : array() );
			if ( '' !== $mode ) {
				$pairs[] = array( html_entity_decode( esc_url( $values[ $key ] ) ), $mode );
			}
		}
		return $pairs;
	}

	/**
	 * Apply each link's "Open link in" choice to the rendered anchors with
	 * that URL. "New window" opens a popup window via builder-frontend.js
	 * (and falls back to a new tab without JavaScript).
	 *
	 * @param string $html     Widget HTML.
	 * @param string $type     Widget type.
	 * @param array  $settings Settings.
	 * @return string
	 */
	public static function apply_link_targets( $html, $type, $settings ) {
		$def = Ajs_Builder_Widgets::get( $type );
		if ( '' === $html || empty( $def['controls'] ) || ! is_array( $settings ) || false === stripos( $html, '<a' ) ) {
			return $html;
		}
		$pairs = self::link_open_pairs( $def['controls'], $settings );
		if ( ! $pairs ) {
			return $html;
		}
		$modes = array();
		foreach ( $pairs as $pair ) {
			if ( ! isset( $modes[ $pair[0] ] ) ) {
				$modes[ $pair[0] ] = $pair[1];
			}
		}
		return preg_replace_callback(
			'/<a\b[^>]*>/i',
			static function ( $m ) use ( $modes ) {
				$tag = $m[0];
				if ( ! preg_match( '/\shref\s*=\s*(["\'])(.*?)\1/i', $tag, $h ) ) {
					return $tag;
				}
				$href = html_entity_decode( $h[2] );
				if ( ! isset( $modes[ $href ] ) ) {
					return $tag;
				}
				$mode = $modes[ $href ];
				// Drop any target / window flag the widget printed itself.
				$tag = preg_replace( '/\s(target|data-ajs-window)\s*=\s*(["\']).*?\2/i', '', $tag );
				$add = '';
				if ( '_blank' === $mode || 'window' === $mode ) {
					$add .= ' target="_blank"';
					if ( preg_match( '/\srel\s*=\s*(["\'])(.*?)\1/i', $tag, $r ) ) {
						if ( ! preg_match( '/\bnoopener\b/i', $r[2] ) ) {
							$tag = str_replace( $r[0], ' rel=' . $r[1] . trim( $r[2] . ' noopener' ) . $r[1], $tag );
						}
					} else {
						$add .= ' rel="noopener"';
					}
					if ( 'window' === $mode ) {
						$add .= ' data-ajs-window="1"';
					}
				}
				return preg_replace( '/^<a\b/i', '<a' . $add, $tag );
			},
			$html
		);
	}

	/**
	 * Keep older saved settings working after a control changed meaning.
	 *
	 * Featured Category: "Title size" used to size the category names. It now
	 * sizes the slider Title heading, and names have their own "Category name
	 * size". Grid widgets have no heading, so an old Title size there still
	 * goes to the names when no name size is set.
	 *
	 * @param string $type     Widget type.
	 * @param array  $settings Settings.
	 * @return array
	 */
	private static function legacy_settings( $type, $settings ) {
		if ( 'featured-category' !== $type || ! is_array( $settings ) ) {
			return $settings;
		}
		// The Typography font size used to fall back to the names; keep that.
		$typo = isset( $settings['typography'] ) && is_array( $settings['typography'] ) ? $settings['typography'] : array();
		if ( ( ! isset( $settings['name_size'] ) || '' === $settings['name_size'] ) && isset( $typo['font_size'] ) && '' !== $typo['font_size'] ) {
			$settings['name_size'] = $typo['font_size'];
		}

		$mode = isset( $settings['mode'] ) ? $settings['mode'] : 'grid';
		if ( 'slider' === $mode ) {
			return $settings;
		}
		foreach ( array( '', '_tablet', '_mobile' ) as $suffix ) {
			$name  = isset( $settings[ 'name_size' . $suffix ] ) ? $settings[ 'name_size' . $suffix ] : '';
			$title = isset( $settings[ 'title_size' . $suffix ] ) ? $settings[ 'title_size' . $suffix ] : '';
			if ( ( '' === $name || null === $name ) && '' !== $title && null !== $title ) {
				$settings[ 'name_size' . $suffix ] = $title;
			}
		}
		return $settings;
	}

	/**
	 * Get size role keys supported by a module type.
	 *
	 * @param string $type Widget type.
	 * @return array Role keys.
	 */
	public static function size_roles( $type ) {
		$targets = self::typography_targets( $type );
		if ( empty( $targets['size_roles'] ) || ! is_array( $targets['size_roles'] ) ) {
			return array();
		}
		return array_keys( $targets['size_roles'] );
	}

	/**
	 * Build font-size CSS value from a size setting.
	 *
	 * @param mixed $size Size value.
	 * @param string $unit Unit.
	 * @return string
	 */
	private static function size_value( $size, $unit = 'px' ) {
		$num = ajs_builder_css_number( $size );
		return '' === $num ? '' : $num . ajs_builder_css_unit( $unit );
	}

	/**
	 * Apply role-based sizes to selectors.
	 *
	 * @param array  $targets Targets.
	 * @param array  $settings Settings.
	 * @param array  $font     Font rules to merge.
	 * @param string $prefix   Setting key prefix ('' for base, '_tablet' etc not used here).
	 * @return array
	 */
	private static function role_size_rules( $targets, $settings, $font = array(), $suffix = '' ) {
		if ( empty( $targets['size_roles'] ) || ! is_array( $targets['size_roles'] ) ) {
			return array();
		}
		$out = array();
		foreach ( $targets['size_roles'] as $role => $sels ) {
			if ( ! is_array( $sels ) || empty( $sels ) ) {
				continue;
			}
			$key = $role . '_size' . $suffix;
			$size = isset( $settings[ $key ] ) ? $settings[ $key ] : '';
			if ( '' === $size || null === $size ) {
				// Legacy fallback for base only.
				if ( '' === $suffix && 'title' === $role && empty( $targets['no_legacy_title'] ) ) {
					$typo = isset( $settings['typography'] ) && is_array( $settings['typography'] ) ? $settings['typography'] : array();
					if ( isset( $typo['font_size'] ) && '' !== $typo['font_size'] ) {
						$size = $typo['font_size'];
					}
				}
			}
			if ( '' === $size || null === $size ) {
				continue;
			}
			$val = is_numeric( $size ) ? ajs_builder_css_number( $size ) . 'px' : ajs_builder_css_value( $size );
			if ( '' === $val || 'px' === $val ) {
				continue;
			}
			$rules = $font;
			$rules['font-size'] = $val;
			foreach ( $sels as $sel ) {
				if ( ! isset( $out[ $sel ] ) ) {
					$out[ $sel ] = $rules;
				} else {
					$out[ $sel ]['font-size'] = $val;
				}
			}
		}
		return $out;
	}

	/**
	 * Map typography rules onto the module's text elements.
	 *
	 * @param array $targets Typography targets.
	 * @param array $typo    Typography rules (CSS property => value).
	 * @return array Selector (module relative) => rules.
	 */
	private static function typography_rules( $targets, $typo ) {
		if ( ! $targets || ! $typo ) {
			return array();
		}

		$font = $typo;
		unset( $font['font-size'] );

		$out = array();
		if ( ! empty( $targets['size'] ) && is_array( $targets['size'] ) ) {
			$size = isset( $typo['font-size'] ) ? $typo['font-size'] : '';
			foreach ( $targets['size'] as $sel => $ratio ) {
				$rules = $font;
				if ( '' !== $size ) {
					$rules['font-size'] = ( null === $ratio ) ? $size : 'calc(' . $size . ' * ' . $ratio . ')';
				}
				$out[ $sel ] = $rules;
			}
		}
		if ( ! empty( $targets['font_only'] ) && is_array( $targets['font_only'] ) ) {
			foreach ( $targets['font_only'] as $sel ) {
				if ( ! isset( $out[ $sel ] ) ) {
					$out[ $sel ] = $font;
				}
			}
		}

		return $out;
	}

	/**
	 * Scoped typography rule for a single widget.
	 *
	 * @param string $id       Widget id.
	 * @param string $type     Widget type.
	 * @param array  $typo     Typography rules.
	 * @param array  $settings Settings.
	 * @return string Style tag.
	 */
	private static function typography_style( $id, $type, $typo, $settings = array() ) {
		if ( ! $id ) {
			return '';
		}
		$targets = self::typography_targets( $type );
		if ( ! $targets ) {
			return '';
		}
		$rules = array();
		if ( $typo ) {
			$rules = self::typography_rules( $targets, $typo );
		}
		$font_rules = $typo ? $typo : array();
		unset( $font_rules['font-size'] );
		$role_rules = self::role_size_rules( $targets, $settings, $font_rules, '' );
		foreach ( $role_rules as $sel => $decl ) {
			if ( isset( $rules[ $sel ] ) ) {
				$rules[ $sel ] = array_merge( $rules[ $sel ], $decl );
			} else {
				$rules[ $sel ] = $decl;
			}
		}
		if ( ! $rules ) {
			return '';
		}

		$root   = '[data-ajs-id="' . esc_attr( $id ) . '"]';
		$buckets = array();
		foreach ( $rules as $sel => $decl ) {
			$buckets = self::add_rules( $buckets, $root . ' ' . $sel, $decl );
		}

		return '<style>' . self::overrides_css( $buckets ) . '</style>';
	}

	/**
	 * Visibility classes for device-specific show/hide.
	 *
	 * @param array $settings Settings.
	 * @return string
	 */
	private static function visibility_class( $settings ) {
		$class = '';
		if ( ajs_builder_get( $settings, 'hide_desktop', false ) ) {
			$class .= ' ajs-hide-desktop';
		}
		if ( ajs_builder_get( $settings, 'hide_tablet', false ) ) {
			$class .= ' ajs-hide-tablet';
		}
		if ( ajs_builder_get( $settings, 'hide_mobile', false ) ) {
			$class .= ' ajs-hide-mobile';
		}
		return $class;
	}

	/**
	 * Merge per-device overrides (e.g. padding_tablet) back onto their base keys
	 * so the regular rule builders produce the values for that device.
	 *
	 * @param array  $settings Settings.
	 * @param string $device   tablet|mobile.
	 * @return array
	 */
	private static function device_settings( $settings, $device ) {
		if ( ! is_array( $settings ) ) {
			return array();
		}
		if ( 'tablet' !== $device && 'mobile' !== $device ) {
			return $settings;
		}
		$suffix = '_' . $device;
		$len    = strlen( $suffix );
		$out    = $settings;
		foreach ( $settings as $key => $value ) {
			if ( is_string( $key ) && strlen( $key ) > $len && substr( $key, -$len ) === $suffix ) {
				$out[ substr( $key, 0, -$len ) ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Compute the CSS value for every responsive setting key.
	 *
	 * The result is keyed by the *setting* (e.g. title_color, text_color)
	 * rather than by the CSS property so that two controls that share a
	 * property (title_color + text_color both map to `color`) no longer
	 * overwrite each other. Numeric controls that are stored as bare
	 * numbers get the unit declared in responsive_selectors().
	 *
	 * @param string $scope    section|column|widget.
	 * @param array  $settings Settings.
	 * @param string $type     Widget type (only used when scope is widget).
	 * @return array setting key => CSS value string.
	 */
	private static function responsive_device_values( $scope, $settings, $type = '' ) {
		$map   = self::responsive_control_map( $scope, $type );
		$sels  = ( 'widget' === $scope ) ? self::responsive_selectors( $type ) : array();
		$values = array();

		foreach ( $map as $setting_key => $css_prop ) {
			$value = ajs_builder_get( $settings, $setting_key, '' );
			if ( '' === $value ) {
				continue;
			}
			// Box model (padding/margin) is stored as an array.
			if ( in_array( $setting_key, array( 'padding', 'margin' ), true ) ) {
				$box = self::box_value( $value );
				if ( '' !== $box ) {
					$values[ $setting_key ] = $box;
				}
				continue;
			}
			// Image Box photo controls feed CSS variables that need translating.
			if ( 'image-box' === $type && in_array( $setting_key, array( 'img_fit', 'img_position', 'img_zoom', 'image' ), true ) ) {
				$value = 'image' === $setting_key ? self::imgbox_ratio( $value ) : self::imgbox_photo_value( $setting_key, $value );
				if ( '' !== $value ) {
					$values[ $setting_key ] = $value;
				}
				continue;
			}
			// Numeric controls store bare numbers; restore their unit.
			if ( isset( $sels[ $setting_key ]['unit'] ) && '' !== $sels[ $setting_key ]['unit'] && is_numeric( $value ) ) {
				$value = ajs_builder_css_number( $value ) . $sels[ $setting_key ]['unit'];
			}
			// Section/column radius is a bare px number with no selector entry.
			if ( 'radius' === $setting_key && 'widget' !== $scope ) {
				$value = self::radius_value( $value );
				if ( '' === $value ) {
					continue;
				}
			}
			$values[ $setting_key ] = $value;
		}

		return $values;
	}

	/**
	 * Target element (and optional CSS property/unit) for each responsive
	 * widget control.
	 *
	 * Desktop styles are written inline on the specific child element that
	 * carries them (e.g. title_color on .ajs-w-iconbox__title). A per-device
	 * override must therefore target that same element - emitting `color` on
	 * the widget wrapper would be ignored by the child (it has its own
	 * declaration) while unrelated children would inherit the colour.
	 *
	 * Keys without an entry keep the previous behaviour and are applied to
	 * the wrapper itself.
	 *
	 * @param string $type Widget type.
	 * @return array setting key => array( sel, prop?, unit? ).
	 */
	private static function responsive_selectors( $type ) {
		$map = array(
			'heading' => array(
				'color' => array( 'sel' => '.ajs-w-heading' ),
				'subtitle_color' => array( 'sel' => '.ajs-w-heading__subtitle' ),
			),
			'text' => array(
				'color' => array( 'sel' => '.ajs-w-text' ),
			),
			'image' => array(
				'width'   => array( 'sel' => '.ajs-w-image', 'unit' => '%' ),
				'radius'  => array( 'sel' => '.ajs-w-image__img', 'unit' => 'px' ),
				'opacity' => array( 'sel' => '.ajs-w-image__img' ),
				'height'  => array( 'sel' => '.ajs-w-image__img', 'prop' => 'height', 'unit' => 'px' ),
				'fit'     => array( 'sel' => '.ajs-w-image__img', 'prop' => 'object-fit' ),
				'caption_align' => array( 'sel' => '.ajs-w-image__cap', 'prop' => 'text-align' ),
				'caption_color' => array( 'sel' => '.ajs-w-image__cap', 'prop' => 'color' ),
			),
			'button' => array(
				'bg_color'   => array( 'sel' => '.ajs-btn' ),
				'text_color' => array( 'sel' => '.ajs-btn' ),
				'radius'     => array( 'sel' => '.ajs-btn', 'unit' => 'px' ),
			),
			'divider' => array(
				'weight' => array( 'sel' => '.ajs-w-divider__line', 'prop' => 'border-top-width', 'unit' => 'px' ),
				'width'  => array( 'sel' => '.ajs-w-divider__line', 'unit' => '%' ),
				'color'  => array( 'sel' => '.ajs-w-divider__line', 'prop' => 'border-color' ),
			),
			'spacer' => array(
				'space' => array( 'sel' => '.ajs-w-spacer', 'prop' => 'height', 'unit' => 'px' ),
			),
			'icon' => array(
				'color' => array( 'sel' => '.ajs-w-icon' ),
				'size'  => array( 'sel' => '.ajs-w-icon', 'unit' => 'px' ),
			),
			'icon-box' => array(
				'icon_color'   => array( 'sel' => '.ajs-w-iconbox__icon' ),
				'icon_size'    => array( 'sel' => '.ajs-w-iconbox__icon', 'unit' => 'px' ),
				'icon_bg'      => array( 'sel' => '.ajs-w-iconbox__icon' ),
				'icon_padding' => array( 'sel' => '.ajs-w-iconbox__icon', 'unit' => 'px' ),
				'title_color'  => array( 'sel' => '.ajs-w-iconbox__title' ),
				'text_color'   => array( 'sel' => '.ajs-w-iconbox__text' ),
			),
			'icon-list' => array(
				'icon_color' => array( 'sel' => '.ajs-w-iconlist__icon' ),
				'text_color' => array( 'sel' => '.ajs-w-iconlist__text' ),
				'space'      => array( 'sel' => '.ajs-w-iconlist', 'unit' => 'px' ),
			),
			'image-box' => array(
				'height'        => array( 'sel' => '.ajs-w-imgbox', 'prop' => 'height', 'unit' => 'px' ),
				'img_fit'       => array( 'sel' => '.ajs-w-imgbox', 'prop' => '--ajs-imgbox-fit' ),
				'img_position'  => array( 'sel' => '.ajs-w-imgbox', 'prop' => '--ajs-imgbox-pos' ),
				'img_pos_x'     => array( 'sel' => '.ajs-w-imgbox', 'prop' => '--ajs-imgbox-x', 'unit' => '%' ),
				'img_pos_y'     => array( 'sel' => '.ajs-w-imgbox', 'prop' => '--ajs-imgbox-y', 'unit' => '%' ),
				'img_zoom'      => array( 'sel' => '.ajs-w-imgbox', 'prop' => '--ajs-imgbox-zoom' ),
				'image'         => array( 'sel' => '.ajs-w-imgbox', 'prop' => '--ajs-imgbox-ratio' ),
				'img_brightness' => array( 'sel' => '.ajs-w-imgbox', 'prop' => '--ajs-imgbox-brightness', 'unit' => '%' ),
				'img_contrast'   => array( 'sel' => '.ajs-w-imgbox', 'prop' => '--ajs-imgbox-contrast', 'unit' => '%' ),
				'img_saturate'   => array( 'sel' => '.ajs-w-imgbox', 'prop' => '--ajs-imgbox-saturate', 'unit' => '%' ),
				'img_grayscale'  => array( 'sel' => '.ajs-w-imgbox', 'prop' => '--ajs-imgbox-grayscale', 'unit' => '%' ),
				'img_blur'       => array( 'sel' => '.ajs-w-imgbox', 'prop' => '--ajs-imgbox-blur', 'unit' => 'px' ),
				'radius'        => array( 'sel' => '.ajs-w-imgbox', 'prop' => 'border-radius', 'unit' => 'px' ),
				'overlay_color' => array( 'sel' => '.ajs-w-imgbox__overlay', 'prop' => 'background' ),
				'title_color'   => array( 'sel' => '.ajs-w-imgbox__title' ),
				'text_color'    => array( 'sel' => '.ajs-w-imgbox__text' ),
				'button_bg'     => array( 'sel' => '.ajs-w-imgbox__btn', 'prop' => 'background-color' ),
				'button_color'  => array( 'sel' => '.ajs-w-imgbox__btn' ),
			),
			'counter' => array(
				'number_color' => array( 'sel' => '.ajs-w-counter__num' ),
				'title_color'  => array( 'sel' => '.ajs-w-counter__title' ),
				'icon_color'   => array( 'sel' => '.ajs-w-counter__icon' ),
				'icon_size'    => array( 'sel' => '.ajs-w-counter__icon', 'unit' => 'px' ),
				'bg_color'     => array( 'sel' => '.ajs-w-counter' ),
				'radius'       => array( 'sel' => '.ajs-w-counter', 'unit' => 'px' ),
			),
			'testimonial' => array(
				'gap'         => array( 'sel' => '.ajs-w-testimonial--slider', 'prop' => '--ajs-testimonial-gap', 'unit' => 'px' ),
				'quote_color' => array( 'sel' => '.ajs-w-testimonial__quote' ),
				'name_color'  => array( 'sel' => '.ajs-w-testimonial__name' ),
			),
			'cta' => array(
				'radius' => array( 'sel' => '.ajs-w-cta', 'unit' => 'px' ),
			),
			'accordion' => array(
				'active_color' => array( 'sel' => '.ajs-w-acc', 'prop' => '--ajs-acc-active' ),
				'border_color' => array( 'sel' => '.ajs-w-acc', 'prop' => '--ajs-acc-border' ),
			),
			'tabs' => array(
				'active_color' => array( 'sel' => '.ajs-w-tabs', 'prop' => '--ajs-tabs-active' ),
				'border_color' => array( 'sel' => '.ajs-w-tabs', 'prop' => '--ajs-tabs-border' ),
			),
			'product-tabs' => array(
				'active_color' => array( 'sel' => '.ajs-w-ptabs', 'prop' => '--ajs-tabs-active' ),
				'border_color' => array( 'sel' => '.ajs-w-ptabs', 'prop' => '--ajs-tabs-border' ),
			),
			'logo-slider' => array(
				'gap'         => array( 'sel' => '.ajs-w-logos', 'prop' => '--ajs-ls-gap', 'unit' => 'px' ),
				'logo_height' => array( 'sel' => '.ajs-w-logos', 'prop' => '--ajs-ls-h', 'unit' => 'px' ),
				'box_bg'      => array( 'sel' => '.ajs-w-logos', 'prop' => '--ajs-ls-bg' ),
				'box_border'  => array( 'sel' => '.ajs-w-logos', 'prop' => '--ajs-ls-border' ),
				'box_padding' => array( 'sel' => '.ajs-w-logos', 'prop' => '--ajs-ls-pad', 'unit' => 'px' ),
				'box_radius'  => array( 'sel' => '.ajs-w-logos', 'prop' => '--ajs-ls-radius', 'unit' => 'px' ),
			),
			'slider' => array(
				'height'        => array( 'sel' => '.ajs-w-slider', 'prop' => '--ajs-slider-height', 'unit' => 'px' ),
				'radius'        => array( 'sel' => '.ajs-w-slider', 'prop' => '--ajs-slider-radius', 'unit' => 'px' ),
				'overlay_color' => array( 'sel' => '.ajs-w-slider__overlay' ),
				'heading_color' => array( 'sel' => '.ajs-w-slider__heading' ),
				'text_color'    => array( 'sel' => '.ajs-w-slider__text' ),
				'button_bg'     => array( 'sel' => '.ajs-w-slider__btn' ),
				'button_color'  => array( 'sel' => '.ajs-w-slider__btn' ),
			),
			// The Row paints padding/background on the inner .ajs-b-row, so its
			// per-device overrides must target that element too (margin stays on
			// the wrapper).
			'row' => array(
				'padding'  => array( 'sel' => '.ajs-b-row' ),
				'bg_color' => array( 'sel' => '.ajs-b-row' ),
				'gap'      => array( 'sel' => '.ajs-b-row', 'prop' => 'gap', 'unit' => 'px' ),
				'radius'   => array( 'sel' => '.ajs-b-row', 'unit' => 'px' ),
			),
			'breadcrumb' => array(
				'gap'             => array( 'sel' => '.ajs-w-crumbs', 'prop' => '--ajs-crumbs-gap', 'unit' => 'px' ),
				'color'           => array( 'sel' => '.ajs-w-crumbs' ),
				'hover_color'     => array( 'sel' => '.ajs-w-crumbs', 'prop' => '--ajs-crumbs-hover' ),
				'link_color'      => array( 'sel' => '.ajs-w-crumbs', 'prop' => '--ajs-crumbs-link' ),
				'current_color'   => array( 'sel' => '.ajs-w-crumbs', 'prop' => '--ajs-crumbs-current' ),
				'separator_color' => array( 'sel' => '.ajs-w-crumbs', 'prop' => '--ajs-crumbs-sep' ),
			),
			'nav' => array(
				'gap'         => array( 'sel' => '.ajs-w-nav', 'prop' => '--ajs-nav-gap', 'unit' => 'px' ),
				'color'       => array( 'sel' => '.ajs-w-nav' ),
				'hover_color' => array( 'sel' => '.ajs-w-nav', 'prop' => '--ajs-nav-hover' ),
			),
			'wp-navigation' => array(
				'gap'         => array( 'sel' => '.ajs-w-nav', 'prop' => '--ajs-nav-gap', 'unit' => 'px' ),
				'color'       => array( 'sel' => '.ajs-w-nav' ),
				'hover_color' => array( 'sel' => '.ajs-w-nav', 'prop' => '--ajs-nav-hover' ),
			),
			'search' => array(
				'color' => array( 'sel' => '.ajs-w-search' ),
			),
			'cart' => array(
				'color' => array( 'sel' => '.ajs-w-cart__link' ),
			),
			'account' => array(
				'color'       => array( 'sel' => '.ajs-w-account__link' ),
				'hover_color' => array( 'sel' => '.ajs-w-account__link', 'prop' => '--ajs-acc-hover' ),
			),
			'compare' => array(
				'color'       => array( 'sel' => '.ajs-w-compare__link' ),
				'hover_color' => array( 'sel' => '.ajs-w-compare__link', 'prop' => '--ajs-cmp-hover' ),
			),
			'google-map' => array(
				'radius' => array( 'sel' => '.ajs-w-gmap', 'unit' => 'px' ),
			),
			'posts' => array(
				'gap'         => array( 'sel' => '.ajs-w-posts', 'prop' => '--ajs-posts-gap', 'unit' => 'px' ),
				'radius'      => array( 'sel' => '.ajs-w-posts', 'prop' => '--ajs-posts-radius', 'unit' => 'px' ),
				'card_bg'     => array( 'sel' => '.ajs-post' ),
				'title_color' => array( 'sel' => '.ajs-post__title' ),
				'text_color'  => array( 'sel' => '.ajs-post__excerpt' ),
				'meta_color'  => array( 'sel' => '.ajs-post__meta' ),
			),
			'loop-carousel' => array(
				'gap'         => array( 'sel' => '.ajs-w-loop', 'prop' => '--ajs-loop-gap', 'unit' => 'px' ),
				'radius'      => array( 'sel' => '.ajs-w-loop', 'prop' => '--ajs-posts-radius', 'unit' => 'px' ),
				'card_bg'     => array( 'sel' => '.ajs-post' ),
				'title_color' => array( 'sel' => '.ajs-post__title' ),
				'text_color'  => array( 'sel' => '.ajs-post__excerpt' ),
				'meta_color'  => array( 'sel' => '.ajs-post__meta' ),
			),
			'author-box' => array(
				'bg_color'   => array( 'sel' => '.ajs-authorbox' ),
				'name_color' => array( 'sel' => '.ajs-authorbox__name' ),
				'text_color' => array( 'sel' => '.ajs-authorbox__bio' ),
				'radius'     => array( 'sel' => '.ajs-authorbox', 'unit' => 'px' ),
			),
		);

		return isset( $map[ $type ] ) ? $map[ $type ] : array();
	}

	/**
	 * Does a section paint its background on a dedicated opacity layer?
	 *
	 * Returns true when the Background opacity control is below 100%, in which
	 * case the background colour/image lives on `.ajs-b-section__bg` instead of
	 * on the <section> itself.
	 *
	 * @param array $settings Section settings.
	 * @return bool
	 */
	/**
	 * Sticky-on-scroll class + inline rules for a column (container).
	 *
	 * @param array $settings Column settings.
	 * @return array { class: string, rules: array } — empty class when not sticky.
	 */
	private static function sticky_parts( $settings ) {
		if ( ! is_array( $settings ) || empty( $settings['sticky'] ) ) {
			return array( 'class' => '', 'rules' => array() );
		}
		$class = ' ajs-sticky' . ( empty( $settings['sticky_mobile'] ) ? ' ajs-sticky--no-mobile' : '' );
		$off   = ajs_builder_get( $settings, 'sticky_offset', 0 );
		$rules = array( '--ajs-sticky-top' => max( 0, (float) $off ) . 'px' );
		return array( 'class' => $class, 'rules' => $rules );
	}

	/**
	 * Background image size / position / repeat, limited to known values.
	 *
	 * @param array $settings Section or column settings.
	 * @return array CSS rules.
	 */
	private static function bg_image_rules( $settings ) {
		$size = ajs_builder_get( $settings, 'bg_size', 'cover' );
		if ( 'custom' === $size ) {
			$pct  = min( 500, max( 1, (float) ajs_builder_get( $settings, 'bg_size_custom', 100 ) ) );
			$size = $pct . '% auto';
		} elseif ( 'stretch' === $size ) {
			$size = '100% 100%';
		} elseif ( ! in_array( $size, array( 'cover', 'contain', 'auto' ), true ) ) {
			$size = 'cover';
		}

		$pos = ajs_builder_get( $settings, 'bg_position', 'center center' );
		if ( ! is_string( $pos ) || ! preg_match( '/^(top|bottom|center|left|right)( (top|bottom|center|left|right))?$/', $pos ) ) {
			$pos = 'center center';
		}

		$repeat = ajs_builder_get( $settings, 'bg_repeat', 'no-repeat' );
		if ( ! in_array( $repeat, array( 'no-repeat', 'repeat', 'repeat-x', 'repeat-y' ), true ) ) {
			$repeat = 'no-repeat';
		}

		return array(
			'background-position' => $pos,
			'background-repeat'   => $repeat,
			'background-size'     => $size,
		);
	}

	private static function radius_value( $value ) {
		if ( '' === $value || null === $value || ! is_numeric( $value ) ) {
			return '';
		}
		return max( 0, (float) $value ) . 'px';
	}

	private static function section_bg_layer( $settings ) {
		if ( ! is_array( $settings ) ) {
			return false;
		}
		$op = ajs_builder_get( $settings, 'bg_opacity', '' );
		return ( '' !== $op && null !== $op && (float) $op < 100 );
	}

	/**
	 * Does the settings array contain any per-device override keys?
	 *
	 * @param array $settings Settings.
	 * @return bool
	 */
	private static function has_device_overrides( $settings ) {
		if ( ! is_array( $settings ) ) {
			return false;
		}
		foreach ( $settings as $key => $value ) {
			if ( is_string( $key ) && ( '_tablet' === substr( $key, -7 ) || '_mobile' === substr( $key, -7 ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Margin rules that reproduce the desktop alignment of the image widget.
	 *
	 * @param string $align left|center|right.
	 * @return array
	 */
	private static function image_align_rules( $align ) {
		if ( 'center' === $align ) {
			return array( 'margin-left' => 'auto', 'margin-right' => 'auto' );
		}
		if ( 'right' === $align ) {
			return array( 'margin-left' => 'auto', 'margin-right' => '0' );
		}
		if ( 'left' === $align ) {
			return array( 'margin-left' => '0', 'margin-right' => '0' );
		}
		return array();
	}

	/**
	 * Is a stored per-device override value a real value (not "inherit")?
	 *
	 * @param mixed $value Stored value.
	 * @return bool
	 */
	private static function has_override_value( $value ) {
		if ( is_array( $value ) ) {
			return ( ! empty( $value['url'] ) || ! empty( $value['id'] ) );
		}
		if ( is_bool( $value ) ) {
			return $value;
		}
		return ( '' !== $value && null !== $value );
	}

	/**
	 * Widget "Content" controls that must be re-rendered (not CSS-overridden)
	 * to change per device: text, media, links, icons, ...
	 *
	 * @param string $type Widget type.
	 * @return array Setting keys.
	 */
	private static function content_variant_keys( $type ) {
		static $cache = array();
		if ( isset( $cache[ $type ] ) ) {
			return $cache[ $type ];
		}
		$keys = array();
		$safe = Ajs_Builder_Widgets::content_variant_types();
		if ( in_array( $type, $safe, true ) ) {
			$def = Ajs_Builder_Widgets::get( $type );
			if ( $def && ! empty( $def['controls'] ) && is_array( $def['controls'] ) ) {
				foreach ( $def['controls'] as $key => $control ) {
					if ( Ajs_Builder_Widgets::is_content_variant_control( $type, $control ) ) {
						$keys[] = $key;
					}
				}
			}
		}
		$cache[ $type ] = $keys;
		return $keys;
	}

	/**
	 * Merge a content key's per-device value onto the base value.
	 *
	 * @param array  $settings Settings.
	 * @param array  $keys     Content keys.
	 * @param string $device   tablet|mobile.
	 * @return array
	 */
	private static function merge_content_overrides( $settings, $keys, $device ) {
		$suffix = '_' . $device;
		$out    = $settings;
		foreach ( $keys as $key ) {
			$dk = $key . $suffix;
			if ( isset( $settings[ $dk ] ) && self::has_override_value( $settings[ $dk ] ) ) {
				$out[ $key ] = $settings[ $dk ];
			}
		}
		return $out;
	}

	/**
	 * Render a widget's content once per device and emit visibility CSS so only
	 * the matching version shows. Used for content that cannot be expressed as
	 * a CSS override (text, image source, links, ...).
	 *
	 * @param string $type     Widget type.
	 * @param array  $settings Settings.
	 * @param array  $widget   Widget data.
	 * @param string $id       Widget id.
	 * @return array array( html, css ).
	 */
	private static function content_variants( $type, $settings, $widget, $id ) {
		$keys = self::content_variant_keys( $type );
		if ( ! $keys || ! $id ) {
			return array( '', '' );
		}

		$has_t = false;
		$has_m = false;
		foreach ( $keys as $key ) {
			if ( isset( $settings[ $key . '_tablet' ] ) && self::has_override_value( $settings[ $key . '_tablet' ] ) ) {
				$has_t = true;
			}
			if ( isset( $settings[ $key . '_mobile' ] ) && self::has_override_value( $settings[ $key . '_mobile' ] ) ) {
				$has_m = true;
			}
		}
		if ( ! $has_t && ! $has_m ) {
			return array( '', '' );
		}

		$html = '<div class="ajs-rv ajs-rv--desktop">' . self::widget_inner( $type, $settings, $widget ) . '</div>';
		if ( $has_t ) {
			$html .= '<div class="ajs-rv ajs-rv--tablet">' . self::widget_inner( $type, self::merge_content_overrides( $settings, $keys, 'tablet' ), $widget ) . '</div>';
		}
		if ( $has_m ) {
			$html .= '<div class="ajs-rv ajs-rv--mobile">' . self::widget_inner( $type, self::merge_content_overrides( self::merge_content_overrides( $settings, $keys, 'tablet' ), $keys, 'mobile' ), $widget ) . '</div>';
		}

		$sel  = '[data-ajs-id="' . esc_attr( $id ) . '"]';
		$hide = array();
		if ( $has_t ) {
			$hide[] = $sel . ' .ajs-rv--tablet';
		}
		if ( $has_m ) {
			$hide[] = $sel . ' .ajs-rv--mobile';
		}
		$css = implode( ',', $hide ) . '{display:none!important;}';

		if ( $has_t ) {
			$css .= '@media (max-width:1024px){'
				. $sel . ' .ajs-rv--desktop{display:none!important;}'
				. $sel . ' .ajs-rv--tablet{display:block!important;}'
				. '}';
		}
		if ( $has_m ) {
			$css .= '@media (max-width:767px){'
				. $sel . ' .ajs-rv--desktop{display:none!important;}'
				. ( $has_t ? $sel . ' .ajs-rv--tablet{display:none!important;}' : '' )
				. $sel . ' .ajs-rv--mobile{display:block!important;}'
				. '}';
		}

		return array( $html, '<style>' . $css . '</style>' );
	}

	/**
	 * Build a scoped <style> block that applies per-device overrides. The base
	 * (desktop) values stay inline on the element; the tablet/mobile rules are
	 * emitted as media queries and flagged !important so they win over the
	 * inline styles.
	 *
	 * @param string $scope    section|column|widget.
	 * @param string $id       Element id (used for the scoped selector).
	 * @param array  $settings Settings.
	 * @param string $type     Widget type (only used when scope is widget).
	 * @return string
	 */
	private static function responsive_block( $scope, $id, $settings, $type = '' ) {
		if ( ! $id || ! self::has_device_overrides( $settings ) ) {
			return '';
		}

		$map  = self::responsive_control_map( $scope, $type );
		$root = '[data-ajs-id="' . esc_attr( $id ) . '"]';

		if ( 'widget' === $scope ) {
			$sels = self::responsive_selectors( $type );
		} elseif ( 'section' === $scope && self::section_bg_layer( $settings ) ) {
			// The background lives on the opacity layer, so per-device
			// background colours must target that layer too.
			$sels = array( 'bg_color' => array( 'sel' => '.ajs-b-section__bg' ) );
		} else {
			$sels = array();
		}

		$tablet = self::responsive_device_values( $scope, self::device_settings( $settings, 'tablet' ), $type );
		$mobile = self::responsive_device_values( $scope, self::device_settings( $settings, 'mobile' ), $type );

		$t_over = self::collect_device_overrides( self::device_override_keys( $settings, 'tablet' ), $map, $tablet, $sels, $root );
		$m_over = self::collect_device_overrides( self::device_override_keys( $settings, 'mobile' ), $map, $mobile, $sels, $root );

		// Typography produces several CSS properties at once, so it is handled
		// separately from the flat key => property map.
		if ( 'widget' === $scope ) {
			$targets = self::typography_targets( $type );
			foreach ( array( 'tablet', 'mobile' ) as $device ) {
				if ( isset( $settings[ 'typography_' . $device ] ) ) {
					$typo = ajs_builder_typography_css( $settings[ 'typography_' . $device ] );
					if ( $typo ) {
						// The wrapper keeps the values for anything that simply inherits.
						if ( 'tablet' === $device ) {
							$t_over = self::add_rules( $t_over, $root, $typo );
						} else {
							$m_over = self::add_rules( $m_over, $root, $typo );
						}
						// ...and the module's own text elements need a direct rule,
						// otherwise their declared font-size / font-weight wins.
						foreach ( self::typography_rules( $targets, $typo ) as $sel => $decl ) {
							if ( 'tablet' === $device ) {
								$t_over = self::add_rules( $t_over, $root . ' ' . $sel, $decl );
							} else {
								$m_over = self::add_rules( $m_over, $root . ' ' . $sel, $decl );
							}
						}
					}
				}
				$suffix = '_' . $device;
				$font_rules = array();
				if ( isset( $settings[ 'typography_' . $device ] ) ) {
					$typo_d = ajs_builder_typography_css( $settings[ 'typography_' . $device ] );
					if ( is_array( $typo_d ) ) {
						unset( $typo_d['font-size'] );
						$font_rules = $typo_d;
					}
				}
				$role_rules = self::role_size_rules( $targets, $settings, $font_rules, $suffix );
				foreach ( $role_rules as $sel => $decl ) {
					if ( 'tablet' === $device ) {
						$t_over = self::add_rules( $t_over, $root . ' ' . $sel, $decl );
					} else {
						$m_over = self::add_rules( $m_over, $root . ' ' . $sel, $decl );
					}
				}
			}
		}

		// Column module direction maps to several flex properties, so it is
		// handled separately from the flat key => property map.
		if ( 'column' === $scope ) {
			if ( isset( $settings['direction_tablet'] ) ) {
				$t_over = self::add_rules( $t_over, $root, self::col_dir_rules( $settings['direction_tablet'] ) );
			}
			if ( isset( $settings['direction_mobile'] ) ) {
				$m_over = self::add_rules( $m_over, $root, self::col_dir_rules( $settings['direction_mobile'] ) );
			}
		}

		// Image alignment is stored as figure margins rather than a single
		// property, so it is handled separately for the image widget.
		if ( 'widget' === $scope && 'image' === $type ) {
			if ( ! empty( $settings['align_tablet'] ) ) {
				$t_over = self::add_rules( $t_over, $root . ' .ajs-w-image', self::image_align_rules( $settings['align_tablet'] ) );
			}
			if ( ! empty( $settings['align_mobile'] ) ) {
				$m_over = self::add_rules( $m_over, $root . ' .ajs-w-image', self::image_align_rules( $settings['align_mobile'] ) );
			}
		}

		// Section/column background images can be swapped per device.
		if ( 'section' === $scope || 'column' === $scope ) {
			$bg_sel = ( 'section' === $scope && self::section_bg_layer( $settings ) )
				? $root . ' .ajs-b-section__bg'
				: $root;
			foreach ( array( 'tablet', 'mobile' ) as $bg_dev ) {
				$bg_url = self::media_url( ajs_builder_get( $settings, 'bg_image_' . $bg_dev, array() ) );
				if ( ! $bg_url ) {
					continue;
				}
				$bg_rules = array_merge(
					array( 'background-image' => 'url(' . esc_url_raw( $bg_url ) . ')' ),
					self::bg_image_rules( $settings )
				);
				if ( 'tablet' === $bg_dev ) {
					$t_over = self::add_rules( $t_over, $bg_sel, $bg_rules );
				} else {
					$m_over = self::add_rules( $m_over, $bg_sel, $bg_rules );
				}
			}
		}

		if ( ! $t_over && ! $m_over ) {
			return '';
		}

		$css = '';
		if ( $t_over ) {
			$css .= '@media (max-width:1024px){' . self::overrides_css( $t_over ) . '}';
		}
		if ( $m_over ) {
			$css .= '@media (max-width:767px){' . self::overrides_css( $m_over ) . '}';
		}
		return '<style>' . $css . '</style>';
	}

	/**
	 * Merge a set of declarations onto a selector bucket.
	 *
	 * @param array  $buckets Selector => rules.
	 * @param string $selector Selector.
	 * @param array  $rules    Declarations.
	 * @return array
	 */
	private static function add_rules( $buckets, $selector, $rules ) {
		if ( ! $rules ) {
			return $buckets;
		}
		$buckets[ $selector ] = isset( $buckets[ $selector ] )
			? array_merge( $buckets[ $selector ], $rules )
			: $rules;
		return $buckets;
	}

	/**
	 * Turn selector buckets into a CSS string.
	 *
	 * @param array $buckets Selector => rules.
	 * @return string
	 */
	private static function overrides_css( $buckets ) {
		$out = '';
		foreach ( $buckets as $selector => $rules ) {
			$decl = self::css_declarations( $rules );
			if ( '' !== $decl ) {
				$out .= $selector . '{' . $decl . '}';
			}
		}
		return $out;
	}

	/**
	 * The base keys that have an explicit override for a device.
	 *
	 * @param array  $settings Settings.
	 * @param string $device   tablet|mobile.
	 * @return array Key => true.
	 */
	private static function device_override_keys( $settings, $device ) {
		if ( ! is_array( $settings ) ) {
			return array();
		}
		$suffix = '_' . $device;
		$len    = strlen( $suffix );
		$keys   = array();
		foreach ( $settings as $key => $value ) {
			if ( is_string( $key ) && strlen( $key ) > $len && substr( $key, -$len ) === $suffix ) {
				$keys[ substr( $key, 0, -$len ) ] = true;
			}
		}
		return $keys;
	}

	/**
	 * Map explicitly overridden settings to selector => declarations using the
	 * computed values for that device. Each setting keeps its own target
	 * element so controls that share a CSS property (title_color /
	 * text_color) do not clobber one another.
	 *
	 * @param array  $keys   Override keys (key => true).
	 * @param array  $map    settings key => CSS property map.
	 * @param array  $values settings key => CSS value for the device.
	 * @param array  $sels   settings key => target info (sel/prop/unit).
	 * @param string $root   Root selector for the element.
	 * @return array selectors => declarations.
	 */
	private static function collect_device_overrides( $keys, $map, $values, $sels, $root ) {
		$over = array();
		foreach ( $keys as $key => $unused ) {
			if ( ! isset( $map[ $key ] ) || ! isset( $values[ $key ] ) || '' === $values[ $key ] ) {
				continue;
			}
			$info = isset( $sels[ $key ] ) ? $sels[ $key ] : array();
			$prop = ! empty( $info['prop'] ) ? $info['prop'] : $map[ $key ];
			$sel  = ! empty( $info['sel'] ) ? $root . ' ' . $info['sel'] : $root;
			$over = self::add_rules( $over, $sel, array( $prop => $values[ $key ] ) );
		}
		return $over;
	}

	/**
	 * Comprehensive map of responsive control keys to CSS properties.
	 * Extends the base map with widget-specific style controls.
	 *
	 * @param string $scope Element scope (section|column|widget).
	 * @param string $type  Widget type (for widget scope).
	 * @return array
	 */
	private static function responsive_control_map( $scope, $type = '' ) {
		$map = array(
			// Box model
			'padding'     => 'padding',
			'margin'      => 'margin',
			// Colors
			'bg_color'    => 'background-color',
			'text_color'  => 'color',
			'heading_color' => 'color',
			'overlay_color' => 'background-color',
			// Widget-specific responsive controls
			// Heading
			'color'       => 'color',
			'subtitle_color' => 'color',
			// Typography is handled separately via ajs_builder_typography_css
			// Image
			'width'       => 'width',
			'radius'      => 'border-radius',
			'opacity'     => 'opacity',
			'fit'         => 'object-fit',
			// Button
			'bg_color'    => 'background-color',
			'text_color'  => 'color',
			// Divider
			'weight'      => 'border-width',
			'color'       => 'border-color',
			// Spacer
			'space'       => 'height',
			// Icon
			'color'       => 'color',
			'size'        => 'font-size',
			// Icon Box
			'icon_color'  => 'color',
			'icon_size'   => 'font-size',
			'icon_bg'     => 'background-color',
			'icon_padding'=> 'padding',
			'title_color' => 'color',
			// Icon List
			'icon_color'  => 'color',
			'text_color'  => 'color',
			'space'       => 'gap',
			// Counter
			'number_color'=> 'color',
			'title_color' => 'color',
			'icon_color'  => 'color',
			'icon_size'   => 'font-size',
			'bg_color'    => 'background-color',
			'radius'      => 'border-radius',
			// Testimonial
			'quote_color' => 'color',
			'name_color'  => 'color',
			// CTA
			'bg_color'    => 'background-color',
			'text_color'  => 'color',
			'button_bg'   => 'background-color',
			'button_color'=> 'color',
			'radius'      => 'border-radius',
			// Accordion/Tabs
			'active_color'=> 'color',
			'border_color'=> 'border-color',
			// Progress
			'bar_color'   => 'background-color',
			'track_color' => 'background-color',
			'height'      => 'height',
			// Social
			'color'       => 'color',
			'bg'          => 'background-color',
			// Gallery
			'radius'      => 'border-radius',
			// Breadcrumb
			'link_color'      => 'color',
			'current_color'   => 'color',
			'separator_color' => 'color',
			// Nav
			'gap'         => 'gap',
			'color'       => 'color',
			'hover_color' => 'color',
			// Search
			// Account/Compare
			'hover_color' => 'color',
			// Posts/Loop
			'gap'         => 'gap',
			'radius'      => 'border-radius',
			'card_bg'     => 'background-color',
			'title_color' => 'color',
			'meta_color'  => 'color',
			// Author Box
			'bg_color'    => 'background-color',
			'name_color'  => 'color',
			'radius'      => 'border-radius',
			// Google Map
			'height'      => 'height',
			'radius'      => 'border-radius',
			// Image Box photo (props come from responsive_selectors()).
			'img_fit'      => 'object-fit',
			'img_position' => 'object-position',
			'img_pos_x'    => '--ajs-imgbox-x',
			'img_pos_y'    => '--ajs-imgbox-y',
			'img_zoom'     => '--ajs-imgbox-zoom',
			'img_brightness' => '--ajs-imgbox-brightness',
			'img_contrast'   => '--ajs-imgbox-contrast',
			'img_saturate'   => '--ajs-imgbox-saturate',
			'img_grayscale'  => '--ajs-imgbox-grayscale',
			'img_blur'       => '--ajs-imgbox-blur',
			// Image caption
			'caption_align'  => 'text-align',
			'caption_color'  => 'color',
		);

		// A per-device Image Box photo carries its own proportions (auto height).
		if ( 'widget' === $scope && 'image-box' === $type ) {
			$map['image'] = '--ajs-imgbox-ratio';
		}

		return $map;
	}

	/**
	 * Render a rule map as !important CSS declarations.
	 *
	 * @param array $rules Rules.
	 * @return string
	 */
	private static function css_declarations( $rules ) {
		$out = '';
		foreach ( $rules as $prop => $value ) {
			if ( '' === $value || null === $value ) {
				continue;
			}
			$value = ajs_builder_css_value( $value );
			if ( '' === $value ) {
				continue;
			}
			if ( 'background-color' === $prop && ajs_builder_is_gradient( $value ) ) {
				$prop = 'background-image';
			}
			$out .= $prop . ':' . esc_attr( $value ) . '!important;';
		}
		return $out;
	}

	/**
	 * Box (margin/padding) rules for an element.
	 *
	 * @param array $settings Settings.
	 * @return array
	 */
	private static function box_rules( $settings ) {
		$rules = array();
		if ( ! empty( $settings['padding'] ) ) {
			$v = self::box_value( $settings['padding'] );
			if ( '' !== $v ) {
				$rules['padding'] = $v;
			}
		}
		if ( ! empty( $settings['margin'] ) ) {
			$v = self::box_value( $settings['margin'] );
			if ( '' !== $v ) {
				$rules['margin'] = $v;
			}
		}
		return $rules;
	}

	/**
	 * Box value shorthand.
	 *
	 * @param mixed $value Box value.
	 * @return string
	 */
	private static function box_value( $value ) {
		if ( ! is_array( $value ) ) {
			return '';
		}
		// Every side must be a number and the unit one of the known CSS
		// units, so a stored value can never add its own CSS.
		$unit = ajs_builder_css_unit( isset( $value['unit'] ) ? $value['unit'] : 'px' );
		$get  = function ( $k ) use ( $value, $unit ) {
			$num = isset( $value[ $k ] ) ? ajs_builder_css_number( $value[ $k ] ) : '';
			return ( '' === $num || '0' === $num ) ? '0' : $num . $unit;
		};
		$t = $get( 'top' );
		$r = $get( 'right' );
		$b = $get( 'bottom' );
		$l = $get( 'left' );
		if ( $t === '0' && $r === '0' && $b === '0' && $l === '0' ) {
			return '';
		}
		if ( $t === $r && $r === $b && $b === $l ) {
			return $t;
		}
		return $t . ' ' . $r . ' ' . $b . ' ' . $l;
	}

	/**
	 * Map a vertical-align choice to a CSS align-items value.
	 *
	 * "top" historically meant the browser default (stretch) — keep that so
	 * existing documents do not change appearance.
	 *
	 * @param string $value Choice.
	 * @return string
	 */
	private static function align_map( $value ) {
		$map = array(
			''        => 'stretch',
			'top'     => 'stretch',
			'stretch' => 'stretch',
			'middle'  => 'center',
			'center'  => 'center',
			'bottom'  => 'flex-end',
			'end'     => 'flex-end',
			'start'   => 'flex-start',
		);
		return isset( $map[ $value ] ) ? $map[ $value ] : 'stretch';
	}

	/**
	 * Map a horizontal-align choice to a CSS justify-content value.
	 *
	 * @param string $value Choice.
	 * @return string
	 */
	private static function justify_map( $value ) {
		$map = array(
			'start'   => 'flex-start',
			'center'  => 'center',
			'end'     => 'flex-end',
			'between' => 'space-between',
			'around'  => 'space-around',
			'evenly'  => 'space-evenly',
		);
		return isset( $map[ $value ] ) ? $map[ $value ] : 'flex-start';
	}

	/**
	 * CSS rules that lay the modules inside a column out vertically (stacked)
	 * or horizontally (inline). "column" is the stylesheet default, so the
	 * explicit reset values are only meaningful when overriding a desktop row
	 * from a per-device media query.
	 *
	 * @param string $dir column|row.
	 * @return array
	 */
	private static function col_dir_rules( $dir ) {
		if ( 'row' === $dir ) {
			return array(
				'flex-direction' => 'row',
				'flex-wrap'      => 'wrap',
				'align-items'    => 'flex-start',
				'column-gap'     => '16px',
				'row-gap'        => '16px',
			);
		}
		return array(
			'flex-direction' => 'column',
			'flex-wrap'      => 'nowrap',
			'align-items'    => 'stretch',
			'column-gap'     => '0',
			'row-gap'        => '0',
		);
	}

	/**
	 * Map a column content-align choice to a CSS justify-content value.
	 *
	 * @param string $value Choice.
	 * @return string
	 */
	private static function col_justify_map( $value ) {
		$map = array(
			''       => 'flex-start',
			'top'    => 'flex-start',
			'center' => 'center',
			'bottom' => 'flex-end',
		);
		return isset( $map[ $value ] ) ? $map[ $value ] : 'flex-start';
	}

	/**
	 * CSS custom properties that drive the responsive row layout. Values are
	 * consumed by the media queries in builder-frontend.css.
	 *
	 * @param array $settings Section settings.
	 * @return array
	 */
	private static function row_rules( $settings ) {
		$rules = array();

		$gap                    = ajs_builder_get( $settings, 'gap', 24 );
		$rules['--ajs-row-gap'] = (int) $gap . 'px';
		if ( isset( $settings['gap_tablet'] ) && '' !== $settings['gap_tablet'] ) {
			$rules['--ajs-row-gap-t'] = (int) $settings['gap_tablet'] . 'px';
		}
		if ( isset( $settings['gap_mobile'] ) && '' !== $settings['gap_mobile'] ) {
			$rules['--ajs-row-gap-m'] = (int) $settings['gap_mobile'] . 'px';
		}

		$rules['--ajs-row-align'] = self::align_map( ajs_builder_get( $settings, 'valign', 'top' ) );
		if ( ! empty( $settings['valign_tablet'] ) ) {
			$rules['--ajs-row-align-t'] = self::align_map( $settings['valign_tablet'] );
		}
		if ( ! empty( $settings['valign_mobile'] ) ) {
			$rules['--ajs-row-align-m'] = self::align_map( $settings['valign_mobile'] );
		}

		$rules['--ajs-row-justify'] = self::justify_map( ajs_builder_get( $settings, 'justify', 'start' ) );
		if ( ! empty( $settings['justify_tablet'] ) ) {
			$rules['--ajs-row-justify-t'] = self::justify_map( $settings['justify_tablet'] );
		}
		if ( ! empty( $settings['justify_mobile'] ) ) {
			$rules['--ajs-row-justify-m'] = self::justify_map( $settings['justify_mobile'] );
		}

		$wrap                    = ajs_builder_get( $settings, 'wrap', 'wrap' );
		$rules['--ajs-row-wrap'] = ( 'nowrap' === $wrap ) ? 'nowrap' : 'wrap';
		if ( isset( $settings['wrap_tablet'] ) && in_array( $settings['wrap_tablet'], array( 'wrap', 'nowrap' ), true ) ) {
			$rules['--ajs-row-wrap-t'] = $settings['wrap_tablet'];
		}
		if ( isset( $settings['wrap_mobile'] ) && in_array( $settings['wrap_mobile'], array( 'wrap', 'nowrap' ), true ) ) {
			$rules['--ajs-row-wrap-m'] = $settings['wrap_mobile'];
		}

		return $rules;
	}

	/**
	 * Per-device "stack columns" flags as data attributes on the row. Stacking
	 * on mobile defaults to on to preserve the previous behaviour.
	 *
	 * @param array $settings Section settings.
	 * @return string
	 */
	private static function row_data_attrs( $settings ) {
		$tablet = isset( $settings['stack_tablet'] ) ? (bool) $settings['stack_tablet'] : false;
		$mobile = isset( $settings['stack_mobile'] ) ? (bool) $settings['stack_mobile'] : true;
		return ' data-ajs-stack-t="' . ( $tablet ? '1' : '0' ) . '" data-ajs-stack-m="' . ( $mobile ? '1' : '0' ) . '"';
	}

	/**
	 * Responsive flex/max-width custom properties for a column.
	 *
	 * @param array $settings Column settings.
	 * @return array
	 */
	private static function col_width_rules( $settings ) {
		$rules = array();
		$width = ajs_builder_get( $settings, 'width', '' );
		if ( '' !== $width && (float) $width > 0 ) {
			$rules['--ajs-col-flex'] = '0 0 ' . (float) $width . '%';
			$rules['--ajs-col-max']  = (float) $width . '%';
		}
		if ( isset( $settings['width_tablet'] ) && '' !== $settings['width_tablet'] && (float) $settings['width_tablet'] > 0 ) {
			$rules['--ajs-col-flex-t'] = '0 0 ' . (float) $settings['width_tablet'] . '%';
			$rules['--ajs-col-max-t']  = (float) $settings['width_tablet'] . '%';
		}
		if ( isset( $settings['width_mobile'] ) && '' !== $settings['width_mobile'] && (float) $settings['width_mobile'] > 0 ) {
			$rules['--ajs-col-flex-m'] = '0 0 ' . (float) $settings['width_mobile'] . '%';
			$rules['--ajs-col-max-m']  = (float) $settings['width_mobile'] . '%';
		}
		return $rules;
	}

	/**
	 * Resolve a media control value to a URL.
	 *
	 * @param mixed $value Media value array.
	 * @return string
	 */
	private static function media_url( $value ) {
		if ( is_string( $value ) && $value ) {
			return $value;
		}
		if ( is_array( $value ) && ! empty( $value['url'] ) ) {
			return $value['url'];
		}
		return '';
	}

	/**
	 * Resolve a media value to an attachment id.
	 *
	 * @param mixed $value Media value array.
	 * @return int
	 */
	private static function media_id( $value ) {
		if ( is_array( $value ) && ! empty( $value['id'] ) ) {
			return (int) $value['id'];
		}
		return 0;
	}

	/* =====================================================================
	 * Widget renderers
	 * ===================================================================== */

	/**
	 * Dispatch a widget to its renderer.
	 *
	 * @param string $type     Widget type.
	 * @param array  $s        Settings.
	 * @param array  $widget   Widget data.
	 * @return string
	 */
	public static function widget_inner( $type, $s, $widget ) {
		$method = 'w_' . str_replace( '-', '_', $type );
		if ( method_exists( __CLASS__, $method ) ) {
			return (string) self::$method( $s, $widget );
		}
		return '';
	}

	private static function w_row( $s, $widget = array() ) {
		$rules = self::row_rules( $s );

		// Padding lives here (not on the widget wrapper) so it paints inside
		// the row background.
		$box = self::box_rules( $s );
		if ( ! empty( $box['padding'] ) ) {
			$rules['padding'] = $box['padding'];
		}

		if ( ajs_builder_get( $s, 'bg_color', '' ) ) {
			$rules['background-color'] = ajs_builder_get( $s, 'bg_color', '' );
			// A gradient cannot be painted by background-color.
			if ( ajs_builder_is_gradient( $rules['background-color'] ) ) {
				$rules['background-image'] = $rules['background-color'];
				unset( $rules['background-color'] );
			}
		}

		$rules['border-radius'] = self::radius_value( ajs_builder_get( $s, 'radius', '' ) );

		$columns = isset( $widget['columns'] ) && is_array( $widget['columns'] ) ? $widget['columns'] : array();
		$cols = '';
		foreach ( $columns as $column ) {
			$cols .= self::column( $column );
		}
		if ( '' === $cols ) {
			$cols = '<div class="ajs-b-empty">' . esc_html__( 'Drag a module here', 'ajs-builder' ) . '</div>';
		}

		return '<div class="ajs-b-row ajs-w-row"' . self::row_data_attrs( $s ) . ajs_builder_style( $rules ) . '>' . $cols . '</div>';
	}

	/**
	 * Inline HTML allowed inside headings and subtitles (no block tags, which
	 * are invalid inside <h1>–<h6> / <p>).
	 *
	 * @param bool $allow_links Whether <a> is allowed.
	 * @return array wp_kses allowed-tags map.
	 */
	private static function inline_html_tags( $allow_links = true ) {
		$common = array( 'class' => true, 'style' => true, 'id' => true, 'title' => true );
		$tags   = array();
		foreach ( array( 'span', 'strong', 'b', 'em', 'i', 'u', 's', 'mark', 'small', 'sup', 'sub', 'code' ) as $t ) {
			$tags[ $t ] = $common;
		}
		$tags['br'] = array( 'class' => true );
		if ( $allow_links ) {
			$tags['a'] = array_merge( $common, array( 'href' => true, 'target' => true, 'rel' => true ) );
		}
		return $tags;
	}

	private static function w_heading( $s ) {
		$text     = ajs_builder_get( $s, 'text', '' );
		$subtitle = ajs_builder_get( $s, 'subtitle', '' );
		$tag  = ajs_builder_get( $s, 'tag', 'h2' );
		if ( ! in_array( $tag, array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div', 'span', 'p' ), true ) ) {
			$tag = 'h2';
		}
		$align = ajs_builder_get( $s, 'align', 'left' );
		$rules = array( 'text-align' => $align );
		if ( ajs_builder_get( $s, 'color', '' ) ) {
			$rules['color'] = ajs_builder_get( $s, 'color', '' );
		}
		$rules = array_merge( $rules, ajs_builder_typography_css( ajs_builder_get( $s, 'typography', array() ) ) );

		$has_link = (bool) ajs_builder_get( $s, 'link', '' );
		// Links can't be nested, so <a> is only allowed when the heading has no link.
		$inner = wp_kses( $text, self::inline_html_tags( ! $has_link ) );
		if ( $has_link ) {
			$inner = '<a href="' . esc_url( ajs_builder_get( $s, 'link', '' ) ) . '">' . $inner . '</a>';
		}
		$heading = '<' . $tag . ' class="ajs-w-heading ajs-align-' . esc_attr( $align ) . '"' . ajs_builder_style( $rules ) . '>' . $inner . '</' . $tag . '>';

		if ( '' === (string) $subtitle ) {
			return $heading;
		}

		$sub_rules = array();
		if ( ajs_builder_get( $s, 'subtitle_color', '' ) ) {
			$sub_rules['color'] = ajs_builder_get( $s, 'subtitle_color', '' );
		}
		$sub = '<p class="ajs-w-heading__subtitle"' . ajs_builder_style( $sub_rules ) . '>' . wp_kses( $subtitle, self::inline_html_tags( true ) ) . '</p>';

		return '<div class="ajs-w-heading-wrap ajs-align-' . esc_attr( $align ) . '">' . $heading . $sub . '</div>';
	}

	private static function w_text( $s ) {
		$align = ajs_builder_get( $s, 'align', 'left' );
		$rules = array( 'text-align' => $align );
		if ( ajs_builder_get( $s, 'color', '' ) ) {
			$rules['color'] = ajs_builder_get( $s, 'color', '' );
		}
		return '<div class="ajs-w-text"' . ajs_builder_style( $rules ) . '>' . wpautop( wp_kses_post( ajs_builder_get( $s, 'text', '' ) ) ) . '</div>';
	}

	private static function w_image( $s ) {
		$url      = self::media_url( ajs_builder_get( $s, 'image', array() ) );
		$id       = self::media_id( ajs_builder_get( $s, 'image', array() ) );
		$align    = ajs_builder_get( $s, 'align', 'left' );
		$width    = (float) ajs_builder_get( $s, 'width', 100 );
		$px_width = (float) ajs_builder_get( $s, 'px_width', 0 );
		$height   = (float) ajs_builder_get( $s, 'height', 0 );
		$fit      = ajs_builder_get( $s, 'fit', 'cover' );
		$radius   = (int) ajs_builder_get( $s, 'radius', 12 );
		$opacity  = (float) ajs_builder_get( $s, 'opacity', 100 ) / 100;
		$caption  = ajs_builder_get( $s, 'caption', '' );
		$link     = ajs_builder_get( $s, 'link', '' );
		// Lazy load is on by default, also for images saved before the option existed.
		$lazy     = ajs_builder_get( $s, 'lazy', true );
		$lazy     = ! ( false === $lazy || 0 === $lazy || in_array( $lazy, array( '0', 'false', 'no', 'off' ), true ) );

		$alt = '';
		if ( $id ) {
			$stored = get_post_meta( $id, '_wp_attachment_image_alt', true );
			if ( $stored ) {
				$alt = $stored;
			}
			if ( '' === $alt ) {
				$attachment = get_post( $id );
				if ( $attachment && $attachment->post_title ) {
					$alt = $attachment->post_title;
				}
			}
		}
		if ( '' === $alt && $caption ) {
			$alt = $caption;
		}

		// Title attribute: typed title, else the Media Library title automatically.
		$img_title = trim( (string) ajs_builder_get( $s, 'img_title', '' ) );
		if ( '' === $img_title && $id ) {
			$img_title = trim( (string) get_the_title( $id ) );
		}
		if ( '' === $img_title ) {
			$img_title = $caption ? $caption : $alt;
		}

		$fig = array( 'max-width' => '100%' );
		if ( $px_width > 0 ) {
			$fig['width'] = $px_width . 'px';
		} else {
			$fig['width'] = $width . '%';
		}
		if ( 'center' === $align ) {
			$fig['margin-inline'] = 'auto';
		} elseif ( 'right' === $align ) {
			$fig['margin-left'] = 'auto';
		}

		$img_rules = array( 'border-radius' => $radius . 'px', 'opacity' => $opacity );
		if ( $px_width > 0 || $height > 0 ) {
			$img_rules['width'] = '100%';
		}
		if ( $height > 0 ) {
			$img_rules['height']    = $height . 'px';
			$img_rules['object-fit'] = $fit;
		}

		if ( $url ) {
			$img = '<img class="ajs-w-image__img" src="' . esc_url( $url ) . '" alt="' . esc_attr( $alt ) . '"'
				. ( '' !== $img_title ? ' title="' . esc_attr( wp_strip_all_tags( $img_title ) ) . '"' : '' )
				. ( $lazy ? ' loading="lazy"' : ' loading="eager" fetchpriority="high"' ) . ' decoding="async"' . ajs_builder_style( $img_rules ) . '>';
			if ( $link ) {
				$img = '<a class="ajs-w-image__link" href="' . esc_url( $link ) . '">' . $img . '</a>';
			}
		} else {
			$img = '<span class="ajs-w-image__ph" aria-hidden="true">' . Ajs_Builder_Icons::svg( 'grid' ) . '<em>' . esc_html__( 'Choose an image', 'ajs-builder' ) . '</em></span>';
		}
		$cap = '';
		if ( $caption ) {
			$cap_align = ajs_builder_get( $s, 'caption_align', 'left' );
			$cap_rules = array(
				'text-align' => in_array( $cap_align, array( 'left', 'center', 'right' ), true ) ? $cap_align : '',
				'color'      => ajs_builder_get( $s, 'caption_color', '' ),
			);
			$cap = '<figcaption class="ajs-w-image__cap"' . ajs_builder_style( $cap_rules ) . '>' . esc_html( $caption ) . '</figcaption>';
		}

		return '<figure class="ajs-w-image ajs-w-image--' . esc_attr( $align ) . '"' . ajs_builder_style( $fig ) . '>' . $img . $cap . '</figure>';
	}

	private static function w_button( $s ) {
		$text     = ajs_builder_get( $s, 'text', '' );
		$url      = ajs_builder_get( $s, 'link', '#' );
		$target   = ajs_builder_get( $s, 'target', false );
		$size     = ajs_builder_get( $s, 'size', 'md' );
		$variant  = ajs_builder_get( $s, 'variant', 'solid' );
		$radius   = (int) ajs_builder_get( $s, 'radius', 8 );
		$align    = ajs_builder_get( $s, 'align', 'left' );
		$icon     = ajs_builder_get( $s, 'icon', '' );
		$icon     = 'none' === $icon ? '' : $icon; // Removed in the editor (any device).
		$icon_pos = ajs_builder_get( $s, 'icon_position', 'right' );
		$full     = ajs_builder_get( $s, 'full_width', false );
		$bg       = ajs_builder_get( $s, 'bg_color', '' );
		$color    = ajs_builder_get( $s, 'text_color', '' );

		$rules = array( 'border-radius' => $radius . 'px' );
		if ( 'outline' === $variant ) {
			$rules['border']       = '2px solid ' . ( $bg ? $bg : 'currentColor' );
			$rules['background']   = 'transparent';
			$rules['color']        = $color ? $color : ( $bg ? $bg : '' );
		} elseif ( 'link' === $variant ) {
			$rules['color'] = $color ? $color : ( $bg ? $bg : '' );
		} else {
			if ( $bg ) {
				$rules['background-color'] = $bg;
			}
			if ( $color ) {
				$rules['color'] = $color;
			}
		}
		if ( $full ) {
			$rules['width']           = '100%';
			$rules['justify-content'] = 'center';
		}

		$ic    = $icon ? Ajs_Builder_Icons::svg( $icon, 'ajs-btn__icon' ) : '';
		$inner = ( 'left' === $icon_pos ) ? $ic . '<span class="ajs-btn__label">' . esc_html( $text ) . '</span>'
			: '<span class="ajs-btn__label">' . esc_html( $text ) . '</span>' . $ic;

		$t = $target ? ' target="_blank" rel="noopener noreferrer"' : '';

		return '<div class="ajs-w-button ajs-w-button--' . esc_attr( $align ) . '"><a class="ajs-btn ajs-btn--' . esc_attr( $variant ) . ' ajs-btn--' . esc_attr( $size ) . '" href="' . esc_url( $url ? $url : '#' ) . '"' . $t . ajs_builder_style( $rules ) . '>' . $inner . '</a></div>';
	}

	private static function w_divider( $s ) {
		$style  = ajs_builder_get( $s, 'style', 'solid' );
		$weight = (float) ajs_builder_get( $s, 'weight', 1 );
		$width  = (float) ajs_builder_get( $s, 'width', 100 );
		$color  = ajs_builder_get( $s, 'color', '#e5e7eb' );
		$align  = ajs_builder_get( $s, 'align', 'left' );

		$rules = array(
			'border-top-style' => $style,
			'border-top-width' => $weight . 'px',
			'border-color'     => $color,
			'width'            => $width . '%',
		);
		if ( 'center' === $align ) {
			$rules['margin-inline'] = 'auto';
		} elseif ( 'right' === $align ) {
			$rules['margin-left'] = 'auto';
		}
		return '<div class="ajs-w-divider"><span class="ajs-w-divider__line"' . ajs_builder_style( $rules ) . '></span></div>';
	}

	private static function w_spacer( $s ) {
		$space = (int) ajs_builder_get( $s, 'space', 40 );
		return '<div class="ajs-w-spacer"' . ajs_builder_style( array( 'height' => $space . 'px' ) ) . ' aria-hidden="true"></div>';
	}

	private static function w_icon( $s ) {
		$icon  = ajs_builder_get( $s, 'icon', 'star' );
		$align = ajs_builder_get( $s, 'align', 'left' );
		$color = ajs_builder_get( $s, 'color', 'var(--ajs-primary)' );
		$size  = (int) ajs_builder_get( $s, 'size', 40 );
		$link  = ajs_builder_get( $s, 'link', '' );

		$svg = Ajs_Builder_Icons::svg( $icon );
		if ( $link ) {
			$svg = '<a href="' . esc_url( $link ) . '">' . $svg . '</a>';
		}
		return '<div class="ajs-w-icon ajs-w-icon--' . esc_attr( $align ) . '"' . ajs_builder_style( array( 'color' => $color, 'font-size' => $size . 'px' ) ) . '>' . $svg . '</div>';
	}

	private static function w_html( $s ) {
		return '<div class="ajs-w-html">' . wp_kses_post( ajs_builder_get( $s, 'html', '' ) ) . '</div>';
	}

	private static function w_icon_box( $s ) {
		$icon_source = ajs_builder_get( $s, 'icon_source', 'icon' );
		// A cleared icon is a real value: use the letter instead of Icons::svg()'s star fallback.
		$icon        = ( is_array( $s ) && array_key_exists( 'icon', $s ) ) ? (string) $s['icon'] : 'truck';
		$letter      = ( is_array( $s ) && array_key_exists( 'letter', $s ) ) ? trim( (string) $s['letter'] ) : 'A';
		$title       = ajs_builder_get( $s, 'title', '' );
		$text        = ajs_builder_get( $s, 'text', '' );
		$link        = ajs_builder_get( $s, 'link', '' );
		$position    = ajs_builder_get( $s, 'position', 'top' );
		$align       = ajs_builder_get( $s, 'align', 'left' );
		$icon_color  = ajs_builder_get( $s, 'icon_color', 'var(--ajs-primary)' );
		$icon_size   = (int) ajs_builder_get( $s, 'icon_size', 34 );
		$icon_shape  = ajs_builder_get( $s, 'icon_shape', 'none' );
		$icon_bg     = ajs_builder_get( $s, 'icon_bg', '' );
		$icon_pad    = (int) ajs_builder_get( $s, 'icon_padding', 18 );
		$title_color = ajs_builder_get( $s, 'title_color', '' );
		$text_color  = ajs_builder_get( $s, 'text_color', '' );

		$icon_style = array(
			'color'     => $icon_color,
			'font-size' => $icon_size . 'px',
		);
		$icon_class = 'ajs-w-iconbox__icon';
		if ( in_array( $icon_shape, array( 'square', 'rounded', 'circle' ), true ) ) {
			$icon_class              .= ' ajs-w-iconbox__icon--' . $icon_shape;
			$icon_style['background'] = '' !== $icon_bg ? $icon_bg : 'color-mix(in srgb, var(--ajs-primary, #c8102e) 12%, transparent)';
			$icon_style['padding']    = $icon_pad . 'px';
		}

		$badge = '';
		if ( 'letter' === $icon_source ) {
			if ( '' !== $letter ) {
				$icon_class .= ' ajs-w-iconbox__icon--letter';
				$badge       = '<span class="' . esc_attr( $icon_class ) . '" aria-hidden="true"' . self::edit_attr( 'letter' ) . ajs_builder_style( $icon_style ) . '>' . esc_html( $letter ) . '</span>';
			}
		} elseif ( '' !== $icon ) {
			$badge = '<span class="' . esc_attr( $icon_class ) . '"' . self::edit_attr( 'icon' ) . ajs_builder_style( $icon_style ) . '>' . Ajs_Builder_Icons::svg( $icon ) . '</span>';
		} elseif ( '' !== $letter ) {
			// A cleared icon falls back to the letter instead of Icons::svg()'s star.
			$icon_class .= ' ajs-w-iconbox__icon--letter';
			$badge       = '<span class="' . esc_attr( $icon_class ) . '" aria-hidden="true"' . self::edit_attr( 'icon' ) . ajs_builder_style( $icon_style ) . '>' . esc_html( $letter ) . '</span>';
		}

		$body = '<div class="ajs-w-iconbox__body">';
		if ( $title ) {
			$body .= '<h3 class="ajs-w-iconbox__title"' . ajs_builder_style( array( 'color' => $title_color ) ) . '>' . esc_html( $title ) . '</h3>';
		}
		if ( $text ) {
			// Description allows safe HTML (same rules as post content).
			$body .= '<div class="ajs-w-iconbox__text"' . ajs_builder_style( array( 'color' => $text_color ) ) . '>' . wpautop( wp_kses_post( $text ) ) . '</div>';
		}
		$body .= '</div>';

		$inner = $badge . $body;
		if ( $link ) {
			$inner = '<a class="ajs-w-iconbox__link" href="' . esc_url( $link ) . '">' . $inner . '</a>';
		}

		return '<div class="ajs-w-iconbox ajs-w-iconbox--' . esc_attr( $position ) . ' ajs-align-' . esc_attr( $align ) . '">' . $inner . '</div>';
	}

	/**
	 * Turn an Image Box photo setting into a safe CSS variable value.
	 *
	 * @param string $key   img_fit | img_position | img_zoom.
	 * @param mixed  $value Stored value.
	 * @return string Empty when invalid.
	 */
	private static function imgbox_photo_value( $key, $value ) {
		switch ( $key ) {
			case 'img_fit':
				return in_array( $value, array( 'cover', 'contain', 'fill', 'none' ), true ) ? $value : '';

			case 'img_position':
				if ( 'custom' === $value ) {
					return 'var(--ajs-imgbox-x, 50%) var(--ajs-imgbox-y, 50%)';
				}
				return preg_match( '/^(left|center|right) (top|center|bottom)$/', (string) $value ) ? $value : '';

			case 'img_zoom':
				if ( ! is_numeric( $value ) ) {
					return '';
				}
				return (string) ( max( 100, min( 250, (float) $value ) ) / 100 );
		}
		return '';
	}

	/**
	 * A photo's width / height ratio for auto-height Image Boxes.
	 *
	 * @param mixed $media Media value.
	 * @return string e.g. "1500 / 1000", empty when unknown.
	 */
	private static function imgbox_ratio( $media ) {
		$id = self::media_id( $media );
		if ( ! $id ) {
			$url = self::media_url( $media );
			$id  = $url ? attachment_url_to_postid( $url ) : 0;
		}
		if ( ! $id ) {
			return '';
		}
		$meta = wp_get_attachment_metadata( $id );
		if ( empty( $meta['width'] ) || empty( $meta['height'] ) ) {
			return '';
		}
		return (int) $meta['width'] . ' / ' . (int) $meta['height'];
	}

	/**
	 * Image Box photo filters: setting key => CSS variable, default, range, unit.
	 *
	 * @return array
	 */
	private static function imgbox_filters() {
		return array(
			'img_brightness' => array( 'var' => '--ajs-imgbox-brightness', 'default' => 100, 'min' => 0, 'max' => 200, 'unit' => '%' ),
			'img_contrast'   => array( 'var' => '--ajs-imgbox-contrast', 'default' => 100, 'min' => 0, 'max' => 200, 'unit' => '%' ),
			'img_saturate'   => array( 'var' => '--ajs-imgbox-saturate', 'default' => 100, 'min' => 0, 'max' => 200, 'unit' => '%' ),
			'img_grayscale'  => array( 'var' => '--ajs-imgbox-grayscale', 'default' => 0, 'min' => 0, 'max' => 100, 'unit' => '%' ),
			'img_blur'       => array( 'var' => '--ajs-imgbox-blur', 'default' => 0, 'min' => 0, 'max' => 20, 'unit' => 'px' ),
		);
	}

	/**
	 * Image Box photo as a <picture>: optional tablet/mobile photos, each with
	 * a srcset so every device downloads a suitably sized file.
	 *
	 * A device without its own photo falls back to the next larger device.
	 *
	 * @param mixed  $desktop Desktop media value.
	 * @param mixed  $tablet  Tablet media value.
	 * @param mixed  $mobile  Mobile media value.
	 * @param string $alt     Alt text.
	 * @return string Empty when no photo is set at all.
	 */
	private static function imgbox_picture( $desktop, $tablet, $mobile, $alt ) {
		$src = function ( $media ) {
			$url = self::media_url( $media );
			$id  = self::media_id( $media );
			if ( $id ) {
				$full = wp_get_attachment_image_url( $id, 'full' );
				$url  = $full ? $full : $url;
			}
			$srcset = $id ? (string) wp_get_attachment_image_srcset( $id, 'full' ) : '';
			return array( 'url' => $url, 'srcset' => $srcset );
		};

		$d = $src( $desktop );
		$t = $src( $tablet );
		$m = $src( $mobile );

		// Fallback element: desktop photo, else the first smaller one set.
		$fallback = '' !== $d['url'] ? $d : ( '' !== $t['url'] ? $t : $m );
		if ( '' === $fallback['url'] ) {
			return '';
		}

		$source = function ( $img, $query ) {
			$set = '' !== $img['srcset'] ? $img['srcset'] : $img['url'];
			return '<source media="' . esc_attr( $query ) . '" srcset="' . esc_attr( $set ) . '" sizes="100vw">';
		};

		// What mobile would show without its own photo.
		$m_inherit = '' !== $t['url'] ? $t : $fallback;

		$sources = '';
		if ( '' !== $m['url'] && $m['url'] !== $m_inherit['url'] ) {
			$sources .= $source( $m, '(max-width:767px)' );
		}
		if ( '' !== $t['url'] && $t['url'] !== $fallback['url'] ) {
			$sources .= $source( $t, '(max-width:1024px)' );
		}

		$img = '<img class="ajs-w-imgbox__img" src="' . esc_url( $fallback['url'] ) . '"'
			. ( '' !== $fallback['srcset'] ? ' srcset="' . esc_attr( $fallback['srcset'] ) . '" sizes="100vw"' : '' )
			. ' alt="' . esc_attr( $alt ) . '" loading="lazy" decoding="async">';

		return '<picture class="ajs-w-imgbox__picture">' . $sources . $img . '</picture>';
	}

	/**
	 * Image Box: an image with title/description/button layered on top at one
	 * of nine content positions, or placed below the photo in normal flow.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_image_box( $s ) {
		$title     = ajs_builder_get( $s, 'title', '' );
		$text      = ajs_builder_get( $s, 'text', '' );
		$btn_text  = ajs_builder_get( $s, 'button_text', '' );
		$btn_link  = ajs_builder_get( $s, 'button_link', '' );
		$layout    = ajs_builder_get( $s, 'content_layout', 'overlay' );
		$layout    = in_array( $layout, array( 'overlay', 'below' ), true ) ? $layout : 'overlay';
		$below     = 'below' === $layout;
		$position  = ajs_builder_get( $s, 'content_position', 'bottom-left' );
		$align     = ajs_builder_get( $s, 'align', 'left' );
		$height    = (int) ajs_builder_get( $s, 'height', 340 );
		// An emptied Height box means auto height (older boxes without the key keep 340).
		$auto      = is_array( $s ) && array_key_exists( 'height', $s ) && ( '' === $s['height'] || null === $s['height'] );
		$radius    = (int) ajs_builder_get( $s, 'radius', 12 );
		$overlay   = ajs_builder_get( $s, 'overlay_color', 'rgba(15,23,42,.55)' );
		$overlay_o = max( 0, min( 100, (float) ajs_builder_get( $s, 'overlay_opacity', 100 ) ) ) / 100;

		$positions = array( 'top', 'top-left', 'top-right', 'middle', 'middle-left', 'middle-right', 'bottom', 'bottom-left', 'bottom-right' );
		if ( ! in_array( $position, $positions, true ) ) {
			$position = 'bottom-left';
		}

		/*
		 * Overlay text defaults to white so it stays readable on the photo.
		 * Below the photo those same values would be invisible, so drop them
		 * and let CSS apply the theme's normal ink/body colours instead.
		 */
		$default_title_color = '#ffffff';
		$default_text_color  = 'rgba(255,255,255,.88)';
		$title_color         = ajs_builder_get( $s, 'title_color', $default_title_color );
		$text_color          = ajs_builder_get( $s, 'text_color', $default_text_color );
		$same_color          = static function ( $a, $b ) {
			$norm = static function ( $value ) {
				return str_replace( '0.', '.', strtolower( preg_replace( '/\s+/', '', (string) $value ) ) );
			};
			return $norm( $a ) === $norm( $b );
		};
		if ( $below ) {
			$title_color = $same_color( $title_color, $default_title_color ) ? '' : $title_color;
			$text_color  = $same_color( $text_color, $default_text_color ) ? '' : $text_color;
		}

		// Photo filters, as CSS variables so tablet/mobile can override each one.
		// The filter rule only switches on when some device changes a filter.
		$filtered    = false;
		$filter_vars = array();
		foreach ( self::imgbox_filters() as $key => $f ) {
			foreach ( array( '', '_tablet', '_mobile' ) as $suffix ) {
				$raw = ajs_builder_get( $s, $key . $suffix, '' );
				if ( '' !== $raw && is_numeric( $raw ) && (float) $f['default'] !== (float) $raw ) {
					$filtered = true;
				}
			}
			$v = (float) max( $f['min'], min( $f['max'], (float) ajs_builder_get( $s, $key, $f['default'] ) ) );
			if ( (float) $f['default'] !== $v ) {
				$filter_vars[ $f['var'] ] = $v . $f['unit'];
			}
		}

		$media = self::imgbox_picture(
			ajs_builder_get( $s, 'image', array() ),
			ajs_builder_get( $s, 'image_tablet', array() ),
			ajs_builder_get( $s, 'image_mobile', array() ),
			$title
		);
		if ( '' === $media ) {
			$media = '<span class="ajs-w-imgbox__ph" aria-hidden="true">' . Ajs_Builder_Icons::svg( 'image' ) . '</span>';
		}

		$overlay_attr = '';
		if ( ! $below && '' !== $overlay && $overlay_o > 0 ) {
			$overlay_attr = ajs_builder_style(
				array(
					'background' => $overlay,
					'opacity'    => $overlay_o,
				)
			);
		}

		$content = '';
		if ( '' !== (string) $title ) {
			$content .= '<h3 class="ajs-w-imgbox__title"' . ajs_builder_style( array( 'color' => $title_color ) ) . '>' . esc_html( $title ) . '</h3>';
		}
		if ( '' !== (string) $text ) {
			$content .= '<p class="ajs-w-imgbox__text"' . ajs_builder_style( array( 'color' => $text_color ) ) . '>' . esc_html( $text ) . '</p>';
		}
		if ( '' !== (string) $btn_text ) {
			$btn = '<span class="ajs-w-imgbox__btn"' . ajs_builder_style(
				array(
					'background-color' => ajs_builder_get( $s, 'button_bg', '' ),
					'color'            => ajs_builder_get( $s, 'button_color', '' ),
				)
			) . '>' . esc_html( $btn_text ) . '</span>';
			if ( $btn_link ) {
				$btn = '<a class="ajs-w-imgbox__link" href="' . esc_url( $btn_link ) . '">' . $btn . '</a>';
			}
			$content .= $btn;
		}

		$ratio = '';
		if ( $auto ) {
			foreach ( array( 'image', 'image_tablet', 'image_mobile' ) as $key ) {
				$ratio = self::imgbox_ratio( ajs_builder_get( $s, $key, array() ) );
				if ( '' !== $ratio ) {
					break;
				}
			}
		}

		$rules = array(
			'height'           => ( $below || $auto ) ? '' : max( 0, $height ) . 'px',
			'--ajs-imgbox-ratio' => $ratio,
			'border-radius'    => max( 0, $radius ) . 'px',
			'--ajs-imgbox-fit'  => self::imgbox_photo_value( 'img_fit', ajs_builder_get( $s, 'img_fit', 'cover' ) ),
			'--ajs-imgbox-pos'  => self::imgbox_photo_value( 'img_position', ajs_builder_get( $s, 'img_position', 'center center' ) ),
			'--ajs-imgbox-x'    => max( 0, min( 100, (float) ajs_builder_get( $s, 'img_pos_x', 50 ) ) ) . '%',
			'--ajs-imgbox-y'    => max( 0, min( 100, (float) ajs_builder_get( $s, 'img_pos_y', 50 ) ) ) . '%',
			'--ajs-imgbox-zoom' => self::imgbox_photo_value( 'img_zoom', ajs_builder_get( $s, 'img_zoom', 100 ) ),
		) + $filter_vars;

		$classes = 'ajs-w-imgbox ajs-w-imgbox--' . ( $below ? 'below' : $position ) . ' ajs-align-' . $align;
		if ( $filtered ) {
			$classes .= ' ajs-w-imgbox--filtered';
		}
		if ( $auto ) {
			$classes .= ' ajs-w-imgbox--auto';
		}
		if ( ajs_builder_get( $s, 'img_hover_zoom', false ) ) {
			$classes .= ' ajs-w-imgbox--hover-zoom';
		}

		return '<div class="' . esc_attr( $classes ) . '"' . ajs_builder_style( $rules ) . '>'
			. '<div class="ajs-w-imgbox__media">' . $media
			. ( '' !== $overlay_attr ? '<span class="ajs-w-imgbox__overlay"' . $overlay_attr . '></span>' : '' )
			. '</div>'
			. ( '' !== $content ? '<div class="ajs-w-imgbox__content">' . $content . '</div>' : '' )
			. '</div>';
	}

	private static function w_icon_list( $s ) {
		$items      = ajs_builder_get( $s, 'items', array() );
		$icon_color = ajs_builder_get( $s, 'icon_color', 'var(--ajs-primary)' );
		$text_color = ajs_builder_get( $s, 'text_color', '' );
		$space      = (int) ajs_builder_get( $s, 'space', 12 );
		$align      = ajs_builder_get( $s, 'align', 'left' );
		$layout     = ajs_builder_get( $s, 'layout', 'vertical' );
		$columns    = max( 1, min( 6, (int) ajs_builder_get( $s, 'columns', 3 ) ) );

		if ( ! is_array( $items ) ) {
			return '';
		}
		$out = '';
		foreach ( $items as $item ) {
			$text = isset( $item['text'] ) ? $item['text'] : '';
			$link = isset( $item['link'] ) ? $item['link'] : '';
			$icon = isset( $item['icon'] ) ? $item['icon'] : 'check';
			$label = '<span class="ajs-w-iconlist__text"' . ajs_builder_style( array( 'color' => $text_color ) ) . '>' . esc_html( $text ) . '</span>';
			if ( $link ) {
				$label = '<a href="' . esc_url( $link ) . '">' . $label . '</a>';
			}
			$out .= '<li class="ajs-w-iconlist__item"><span class="ajs-w-iconlist__icon"' . ajs_builder_style( array( 'color' => $icon_color ) ) . '>' . Ajs_Builder_Icons::svg( $icon ) . '</span>' . $label . '</li>';
		}

		$rules = array( 'gap' => $space . 'px' );
		if ( 'horizontal' === $layout ) {
			$rules['--ajs-iconlist-cols'] = $columns;
		}

		return '<ul class="ajs-w-iconlist ajs-w-iconlist--' . esc_attr( $layout ) . ' ajs-align-' . esc_attr( $align ) . '"' . ajs_builder_style( $rules ) . '>' . $out . '</ul>';
	}

	private static function w_counter( $s ) {
		$end       = ajs_builder_get( $s, 'end', 250 );
		$start     = ajs_builder_get( $s, 'start', 0 );
		$prefix    = ajs_builder_get( $s, 'prefix', '' );
		$suffix    = ajs_builder_get( $s, 'suffix', '' );
		$title     = ajs_builder_get( $s, 'title', '' );
		$align     = ajs_builder_get( $s, 'align', 'left' );
		$num_col   = ajs_builder_get( $s, 'number_color', 'var(--ajs-ink)' );
		$ttl_col   = ajs_builder_get( $s, 'title_color', '' );
		$icon      = ajs_builder_get( $s, 'icon', '' );
		$icon_col  = ajs_builder_get( $s, 'icon_color', 'var(--ajs-primary)' );
		$icon_size = (int) ajs_builder_get( $s, 'icon_size', 32 );
		$icon_pos  = ajs_builder_get( $s, 'icon_position', 'top' );
		$duration  = max( 200, (int) ajs_builder_get( $s, 'duration', 1100 ) );
		$bg        = ajs_builder_get( $s, 'bg_color', '' );
		$radius    = (int) ajs_builder_get( $s, 'radius', 0 );

		$wrap_rules = array();
		if ( $bg ) {
			$wrap_rules['background-color'] = $bg;
		}
		if ( $radius > 0 ) {
			$wrap_rules['border-radius'] = $radius . 'px';
		}

		$ic = $icon
			? '<span class="ajs-w-counter__icon"' . ajs_builder_style( array( 'color' => $icon_col, 'font-size' => $icon_size . 'px' ) ) . '>' . Ajs_Builder_Icons::svg( $icon ) . '</span>'
			: '';

		$num = '<span class="ajs-w-counter__num" data-counter data-start="' . esc_attr( $start ) . '" data-end="' . esc_attr( $end ) . '" data-prefix="' . esc_attr( $prefix ) . '" data-suffix="' . esc_attr( $suffix ) . '" data-duration="' . esc_attr( $duration ) . '"' . ajs_builder_style( array( 'color' => $num_col ) ) . '>' . esc_html( $prefix . $end . $suffix ) . '</span>';

		$body = '<div class="ajs-w-counter__body">' . $num
			. ( $title ? '<span class="ajs-w-counter__title"' . ajs_builder_style( array( 'color' => $ttl_col ) ) . '>' . esc_html( $title ) . '</span>' : '' )
			. '</div>';

		return '<div class="ajs-w-counter ajs-w-counter--icon-' . esc_attr( $icon_pos ) . ' ajs-align-' . esc_attr( $align ) . '"' . ajs_builder_style( $wrap_rules ) . '>' . $ic . $body . '</div>';
	}

	
	/**
	 * Author avatar markup. Falls back to the author's first initial inside a
	 * circle when no photo is set.
	 *
	 * @param string $avatar Avatar URL.
	 * @param string $name   Author name.
	 * @return string
	 */
	private static function testimonial_avatar( $avatar, $name ) {
		if ( $avatar ) {
			return "<img class=\"ajs-w-testimonial__avatar\" src=\"" . esc_url( $avatar ) . "\" alt=\"" . esc_attr( $name ) . "\" loading=\"lazy\">";
		}
		$name = trim( (string) $name );
		if ( "" === $name ) {
			return "";
		}
		$initial = function_exists( "mb_substr" ) ? mb_substr( $name, 0, 1 ) : substr( $name, 0, 1 );
		return "<span class=\"ajs-w-testimonial__avatar ajs-w-testimonial__avatar--initial\" aria-hidden=\"true\">" . esc_html( $initial ) . "</span>";
	}

	private static function w_testimonial( $s ) {
		$mode        = ajs_builder_get( $s, "mode", "single" );
		$style       = ajs_builder_get( $s, "style", "classic" );
		$testimonials = ajs_builder_get( $s, "testimonials", array() );
		$align       = ajs_builder_get( $s, "align", "left" );
		$quote_color = ajs_builder_get( $s, "quote_color", "" );
		$name_color  = ajs_builder_get( $s, "name_color", "" );
		$typography  = ajs_builder_get( $s, "typography", array() );
		$title       = ajs_builder_get( $s, "title", "" );
		$subtitle    = ajs_builder_get( $s, "subtitle", "" );
		$title_color = ajs_builder_get( $s, "title_color", "" );
		$title_size  = ajs_builder_get( $s, "title_size", "" );
		$sub_color   = ajs_builder_get( $s, "subtitle_color", "" );
		$sub_size    = ajs_builder_get( $s, "subtitle_size", "" );
		$card_bg     = ajs_builder_get( $s, "card_bg", "" );

		// "Card" style = the Classic markup wrapped in a bordered card with a
		// decorative quote mark. "classic" keeps the original output.
		$is_card   = ( "card" === $style );
		$style_mod = $is_card ? " ajs-w-testimonial--card" : "";
		$mark      = $is_card ? '<span class="ajs-w-testimonial__mark" aria-hidden="true">&ldquo;</span>' : "";
		$card_attr = $is_card ? ajs_builder_style( array( "background" => $card_bg ) ) : "";

		$title_attr = ajs_builder_style(
			array(
				"color"     => $title_color,
				"font-size" => ( "" !== $title_size && is_numeric( $title_size ) ) ? ( (int) $title_size ) . "px" : "",
			)
		);
		$sub_attr   = ajs_builder_style(
			array(
				"color"     => $sub_color,
				"font-size" => ( "" !== $sub_size && is_numeric( $sub_size ) ) ? ( (int) $sub_size ) . "px" : "",
			)
		);

		// Slider options
		$slides_desk  = max( 1, min( 4, (int) ajs_builder_get( $s, "slides_desktop", 1 ) ) );
		$slides_tab   = max( 1, min( 3, (int) ajs_builder_get( $s, "slides_tablet", 1 ) ) );
		$slides_mob   = max( 1, min( 2, (int) ajs_builder_get( $s, "slides_mobile", 1 ) ) );
		$gap          = max( 0, (int) ajs_builder_get( $s, "gap", 24 ) );
		$autoplay     = ajs_builder_get( $s, "autoplay", true );
		$speed        = max( 1000, (int) ajs_builder_get( $s, "speed", 5000 ) );
		$loop         = ajs_builder_get( $s, "loop_slides", true );
		$pause_hover  = ajs_builder_get( $s, "pause_hover", true );
		$arrows       = ajs_builder_get( $s, "show_arrows", true );
		$dots         = ajs_builder_get( $s, "show_dots", true );

		if ( ! is_array( $testimonials ) ) {
			$testimonials = array();
		}
		// Backward compatibility: older testimonial widgets stored a single
		// quote in top-level content/name/role keys instead of the repeater.
		if ( empty( $testimonials ) ) {
			$legacy = array(
				'content' => ajs_builder_get( $s, 'content', '' ),
				'name'    => ajs_builder_get( $s, 'name', '' ),
				'role'    => ajs_builder_get( $s, 'role', '' ),
				'avatar'  => ajs_builder_get( $s, 'avatar', array() ),
				'rating'  => ajs_builder_get( $s, 'rating', 5 ),
			);
			if ( '' !== $legacy['content'] || '' !== $legacy['name'] ) {
				$testimonials = array( $legacy );
			}
		}
		if ( empty( $testimonials ) ) {
			return "<div class=\"ajs-w-notice\">" . esc_html__( "No testimonials added.", "ajs-builder" ) . "</div>";
		}

		$typo_css = ajs_builder_typography_css( $typography );

		if ( "slider" === $mode ) {
			$slider_rules = array(
				"--ajs-testimonial-gap"     => max( 0, (int) ajs_builder_get( $s, "gap", 24 ) ) . "px",
				"--ajs-slides-desktop"      => max( 1, min( 4, (int) ajs_builder_get( $s, "slides_desktop", 1 ) ) ),
				"--ajs-slides-tablet"       => max( 1, min( 3, (int) ajs_builder_get( $s, "slides_tablet", 1 ) ) ),
				"--ajs-slides-mobile"       => max( 1, min( 2, (int) ajs_builder_get( $s, "slides_mobile", 1 ) ) ),
				"--ajs-testimonial-autoplay" => $autoplay ? "1" : "0",
				"--ajs-testimonial-speed"   => max( 1000, (int) ajs_builder_get( $s, "speed", 5000 ) ),
				"--ajs-testimonial-loop"    => $loop ? "1" : "0",
				"--ajs-testimonial-pause"   => $pause_hover ? "1" : "0",
			);

			$slide_html = "";
			$dot_html = "";
			$i = 0;
			foreach ( $testimonials as $item ) {
				$content   = ajs_builder_get( $item, "content", "" );
				$name      = ajs_builder_get( $item, "name", "" );
				$role      = ajs_builder_get( $item, "role", "" );
				$rating    = (int) ajs_builder_get( $item, "rating", 5 );
				$avatar    = self::media_url( ajs_builder_get( $item, "avatar", array() ) );

				$stars = "";
				for ( $j = 0; $j < 5; $j++ ) {
					$stars .= "<span class=\"ajs-w-testimonial__star" . ( $j < $rating ? " is-on" : "" ) . "\">" . Ajs_Builder_Icons::svg( "star" ) . "</span>";
				}

				$ava = self::testimonial_avatar( $avatar, $name );

				$item_rules = array();
				if ( $typography ) {
					$item_rules = array_merge( $item_rules, ajs_builder_typography_css( $typography ) );
				}

				$slide_html .= "<div class=\"ajs-testimonial__slide\"" . ajs_builder_style( $item_rules ) . ">"
					. "<div class=\"ajs-w-testimonial" . $style_mod . " ajs-align-" . esc_attr( $align ) . "\"" . $card_attr . ">"
					. $mark
					. "<div class=\"ajs-w-testimonial__stars\">" . $stars . "</div>"
					. "<p class=\"ajs-w-testimonial__quote\"" . ajs_builder_style( array( "color" => $quote_color ) ) . ">" . esc_html( $content ) . "</p>"
					. "<footer class=\"ajs-w-testimonial__author\">" . $ava
					. "<span class=\"ajs-w-testimonial__meta\"><cite class=\"ajs-w-testimonial__name\"" . ajs_builder_style( array( "color" => $name_color ) ) . ">" . esc_html( $name ) . "</cite>"
					. ( $role ? "<span class=\"ajs-w-testimonial__role\">" . esc_html( $role ) . "</span>" : "" )
					. "</span></footer>"
					. "</div>"
					. "</div>";
				$dot_html .= "<button type=\"button\" class=\"ajs-testimonial__dot" . ( 0 === $i ? " is-active" : "" ) . "\" data-index=\"" . $i . "\" aria-label=\"" . esc_attr( sprintf( /* translators: %d: testimonial number. */ __( "Go to testimonial %d", "ajs-builder" ), $i + 1 ) ) . "\"></button>";
				$i++;
			}

			$has_arrows = ( $arrows && count( $testimonials ) > 1 );
			$has_dots   = ( $dots && count( $testimonials ) > 1 );

			$nav = "";
			if ( $has_arrows ) {
				$nav = "<button type=\"button\" class=\"ajs-testimonial__nav ajs-testimonial__nav--prev\" aria-label=\"" . esc_attr__( "Previous", "ajs-builder" ) . "\">" . Ajs_Builder_Icons::svg( "arrow-right" ) . "</button>"
					. "<button type=\"button\" class=\"ajs-testimonial__nav ajs-testimonial__nav--next\" aria-label=\"" . esc_attr__( "Next", "ajs-builder" ) . "\">" . Ajs_Builder_Icons::svg( "arrow-right" ) . "</button>";
			}

			$dot_html = $has_dots ? "<div class=\"ajs-testimonial__dots\">" . $dot_html . "</div>" : "";

			// Slider header: title/subtitle on the left and both arrows in the
			// top-right corner (aligned with the heading), slides underneath.
			$heading = ( "" !== $title ? "<h3 class=\"ajs-testimonial__title\"" . $title_attr . ">" . esc_html( $title ) . "</h3>" : "" )
				. ( "" !== $subtitle ? "<p class=\"ajs-testimonial__subtitle\"" . $sub_attr . ">" . esc_html( $subtitle ) . "</p>" : "" );
			$header  = "";
			if ( "" !== $heading || $has_arrows ) {
				$header = "<div class=\"ajs-testimonial__header\">"
					. ( "" !== $heading ? "<div class=\"ajs-testimonial__heading\">" . $heading . "</div>" : "" )
					. ( $has_arrows ? "<div class=\"ajs-testimonial__navwrap\">" . $nav . "</div>" : "" )
					. "</div>";
			}

			// The arrows live in the header (top-right) rather than floating on
			// the sides, so no side gutters are reserved.
			$mods = "";
			if ( $has_arrows ) {
				$mods .= " ajs-w-testimonial--nav-header";
			}
			if ( $has_dots ) {
				$mods .= " ajs-w-testimonial--dots";
			}

			$slider_rules["--ajs-slides-desktop"] = max( 1, min( 4, (int) ajs_builder_get( $s, "slides_desktop", 1 ) ) );
			$slider_rules["--ajs-slides-tablet"]  = max( 1, min( 3, (int) ajs_builder_get( $s, "slides_tablet", 1 ) ) );
			$slider_rules["--ajs-slides-mobile"]  = max( 1, min( 2, (int) ajs_builder_get( $s, "slides_mobile", 1 ) ) );
			$slider_rules["--ajs-testimonial-gap"] = max( 0, (int) ajs_builder_get( $s, "gap", 24 ) ) . "px";
			$slider_rules["--ajs-testimonial-autoplay"] = $autoplay ? "1" : "0";
			$slider_rules["--ajs-testimonial-speed"] = max( 1000, (int) ajs_builder_get( $s, "speed", 5000 ) );
			$slider_rules["--ajs-testimonial-loop"] = $loop ? "1" : "0";
			$slider_rules["--ajs-testimonial-pause"] = $pause_hover ? "1" : "0";

			return "<div class=\"ajs-w-testimonial ajs-w-testimonial--slider" . $mods . " ajs-align-" . esc_attr( $align ) . "\" data-testimonial-slider" . ajs_builder_style( $slider_rules ) . ">"
				. $header
				. "<div class=\"ajs-testimonial__viewport\"><div class=\"ajs-testimonial__track\">" . $slide_html . "</div></div>"
				. $dot_html
				. "</div>";
		}

		// Single mode (original behavior)
		$item = $testimonials[0] ?? array();
		$content     = ajs_builder_get( $item, "content", "" );
		$name        = ajs_builder_get( $item, "name", "" );
		$role        = ajs_builder_get( $item, "role", "" );
		$rating      = (int) ajs_builder_get( $item, "rating", 5 );
		$avatar      = self::media_url( ajs_builder_get( $item, "avatar", array() ) );

		$stars = "";
		for ( $i = 0; $i < 5; $i++ ) {
			$stars .= "<span class=\"ajs-w-testimonial__star" . ( $i < $rating ? " is-on" : "" ) . "\">" . Ajs_Builder_Icons::svg( "star" ) . "</span>";
		}

		$ava = self::testimonial_avatar( $avatar, $name );

		$item_rules = array();
		if ( $typography ) {
			$item_rules = ajs_builder_typography_css( $typography );
		}

		return "<div class=\"ajs-w-testimonial" . $style_mod . " ajs-align-" . esc_attr( $align ) . "\" data-testimonial" . $card_attr . ajs_builder_style( $item_rules ) . ">"
			. $mark
			. "<div class=\"ajs-w-testimonial__stars\">" . $stars . "</div>"
			. "<p class=\"ajs-w-testimonial__quote\"" . ajs_builder_style( array( "color" => $quote_color ) ) . ">" . esc_html( $content ) . "</p>"
			. "<footer class=\"ajs-w-testimonial__author\">" . $ava
			. "<span class=\"ajs-w-testimonial__meta\"><cite class=\"ajs-w-testimonial__name\"" . ajs_builder_style( array( "color" => $name_color ) ) . ">" . esc_html( $name ) . "</cite>"
			. ( $role ? "<span class=\"ajs-w-testimonial__role\">" . esc_html( $role ) . "</span>" : "" )
			. "</span></footer></div>";
	}
	private static function w_cta( $s ) {
		$title    = ajs_builder_get( $s, 'title', '' );
		$text     = ajs_builder_get( $s, 'text', '' );
		$btn      = ajs_builder_get( $s, 'button_text', '' );
		$link     = ajs_builder_get( $s, 'button_link', '#' );
		$align    = ajs_builder_get( $s, 'align', 'left' );
		$bg       = ajs_builder_get( $s, 'bg_color', 'var(--ajs-dark)' );
		$color    = ajs_builder_get( $s, 'text_color', '#ffffff' );
		$btn_bg   = ajs_builder_get( $s, 'button_bg', 'var(--ajs-primary)' );
		$btn_col  = ajs_builder_get( $s, 'button_color', '#ffffff' );
		$radius   = (int) ajs_builder_get( $s, 'radius', 16 );

		$rules = array( 'background-color' => $bg, 'color' => $color, 'border-radius' => $radius . 'px', 'text-align' => $align );

		$html = '<div class="ajs-w-cta"' . ajs_builder_style( $rules ) . '><div class="ajs-w-cta__content">';
		if ( $title ) {
			$html .= '<h3 class="ajs-w-cta__title">' . esc_html( $title ) . '</h3>';
		}
		if ( $text ) {
			$html .= '<p class="ajs-w-cta__text">' . esc_html( $text ) . '</p>';
		}
		if ( $btn ) {
			$html .= '<a class="ajs-btn ajs-btn--md" href="' . esc_url( $link ? $link : '#' ) . '"' . ajs_builder_style( array( 'background-color' => $btn_bg, 'color' => $btn_col ) ) . '>' . esc_html( $btn ) . '</a>';
		}
		$html .= '</div></div>';
		return $html;
	}

	private static function w_accordion( $s ) {
		$items        = ajs_builder_get( $s, 'items', array() );
		$open_first   = ajs_builder_get( $s, 'open_first', true );
		$active_color = ajs_builder_get( $s, 'active_color', 'var(--ajs-primary)' );
		$border_color = ajs_builder_get( $s, 'border_color', '#e5e7eb' );

		if ( ! is_array( $items ) ) {
			return '';
		}
		$out = '';
		$i   = 0;
		foreach ( $items as $item ) {
			$title   = isset( $item['title'] ) ? $item['title'] : '';
			$content = isset( $item['content'] ) ? $item['content'] : '';
			$open    = ( 0 === $i && $open_first );
			$out    .= '<div class="ajs-acc__item' . ( $open ? ' is-open' : '' ) . '">'
				. '<button type="button" class="ajs-acc__head"><span class="ajs-acc__title">' . esc_html( $title ) . '</span><span class="ajs-acc__chev">' . Ajs_Builder_Icons::svg( 'arrow-right' ) . '</span></button>'
				. '<div class="ajs-acc__body"><div class="ajs-acc__inner">' . wpautop( wp_kses_post( $content ) ) . '</div></div>'
				. '</div>';
			$i++;
		}
		return '<div class="ajs-w-acc" data-accordion' . ajs_builder_style( array( '--ajs-acc-active' => $active_color, '--ajs-acc-border' => $border_color ) ) . '>' . $out . '</div>';
	}

	private static function w_tabs( $s ) {
		$items        = ajs_builder_get( $s, 'items', array() );
		$align        = ajs_builder_get( $s, 'align', 'left' );
		$active_color = ajs_builder_get( $s, 'active_color', 'var(--ajs-primary)' );
		$border_color = ajs_builder_get( $s, 'border_color', '#e5e7eb' );

		if ( ! is_array( $items ) || ! $items ) {
			return '';
		}
		$nav   = '';
		$panes = '';
		$i     = 0;
		foreach ( $items as $item ) {
			$title   = isset( $item['title'] ) ? $item['title'] : '';
			$content = isset( $item['content'] ) ? $item['content'] : '';
			$active  = ( 0 === $i );
			$nav    .= '<button type="button" class="ajs-tabs__tab' . ( $active ? ' is-active' : '' ) . '" data-tab="' . $i . '">' . esc_html( $title ) . '</button>';
			$panes  .= '<div class="ajs-tabs__pane' . ( $active ? ' is-active' : '' ) . '" data-pane="' . $i . '">' . wpautop( wp_kses_post( $content ) ) . '</div>';
			$i++;
		}
		return '<div class="ajs-w-tabs" data-tabs' . ajs_builder_style( array( '--ajs-tabs-active' => $active_color, '--ajs-tabs-border' => $border_color ) ) . '>'
			. '<div class="ajs-tabs__nav ajs-tabs__nav--' . esc_attr( $align ) . '" role="tablist">' . $nav . '</div>'
			. '<div class="ajs-tabs__panes">' . $panes . '</div></div>';
	}

	/**
	 * Accordion with photo: tab list on the left, photo + text panel on the
	 * right. On phones the panels drop under their own tab (accordion).
	 *
	 * Tabs and panes are siblings in one CSS grid: tabs fill column 1, every
	 * pane sits in column 2 spanning all tab rows. Below 768px the grid is a
	 * single column, so each pane naturally follows its tab.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_accordion_photo( $s ) {
		$items = ajs_builder_get( $s, 'items', array() );
		if ( ! is_array( $items ) || ! $items ) {
			return '';
		}
		$items   = array_values( $items );
		$count   = count( $items );
		$trigger = 'hover' === ajs_builder_get( $s, 'trigger', 'click' ) ? 'hover' : 'click';
		$layout  = 'accordion' === ajs_builder_get( $s, 'layout', 'tabs' ) ? 'accordion' : 'tabs';
		$img_pos = 'right' === ajs_builder_get( $s, 'image_position', 'left' ) ? 'right' : 'left';
		$icon_on = ajs_builder_get( $s, 'icon_display', 'always' );
		$icon_on = in_array( $icon_on, array( 'open', 'none' ), true ) ? ' ajs-w-accph--icon-' . $icon_on : '';
		$toggle  = ajs_builder_get( $s, 'toggle_icon', 'plus' );
		$toggle  = in_array( $toggle, array( 'plus', 'chevron', 'none' ), true ) ? $toggle : 'plus';
		$tog_svg = 'none' === $toggle ? '' : '<span class="ajs-accph__toggle ajs-accph__toggle--' . $toggle . '" aria-hidden="true">' . Ajs_Builder_Icons::svg( 'plus' === $toggle ? 'plus' : 'chevron-down' ) . '</span>';

		$nav_w = min( 50, max( 15, (float) ajs_builder_get( $s, 'nav_width', 25 ) ) );
		$img_w = min( 70, max( 20, (float) ajs_builder_get( $s, 'image_width', 50 ) ) );

		$vars = array(
			'--ajs-accph-nav'       => $nav_w . '%',
			'--ajs-accph-img'       => $img_w . '%',
			'--ajs-accph-minh'      => max( 0, (int) ajs_builder_get( $s, 'min_height', 340 ) ) . 'px',
			'--ajs-accph-radius'    => max( 0, (float) ajs_builder_get( $s, 'radius', 12 ) ) . 'px',
			'--ajs-accph-active-bg' => ajs_builder_get( $s, 'active_bg', 'linear-gradient(90deg, #a8eea0, #7fdc8f)' ),
			'--ajs-accph-tab-bg'    => ajs_builder_get( $s, 'tab_bg', '#ffffff' ),
			'--ajs-accph-tab-color' => ajs_builder_get( $s, 'tab_color', '#1f2937' ),
			'--ajs-accph-icon'      => ajs_builder_get( $s, 'icon_color', '#1f2937' ),
			'--ajs-accph-panel-bg'  => ajs_builder_get( $s, 'panel_bg', '#ffffff' ),
			'--ajs-accph-title'     => ajs_builder_get( $s, 'title_color', '#1f2937' ),
			'--ajs-accph-text'      => ajs_builder_get( $s, 'text_color', '#6b7280' ),
			'--ajs-accph-check'     => ajs_builder_get( $s, 'check_color', '#5fcf6b' ),
			'--ajs-accph-toggle'    => ajs_builder_get( $s, 'toggle_color', '#1f2937' ),
			'--ajs-accph-btn-bg'    => ajs_builder_get( $s, 'btn_bg', 'var(--ajs-primary)' ),
			'--ajs-accph-btn-color' => ajs_builder_get( $s, 'btn_color', '#ffffff' ),
			// Tab rows, then a filler row that absorbs extra pane height.
			'grid-template-rows'    => 'repeat(' . $count . ', auto) 1fr',
		);

		$uid  = 'ajs-accph-' . wp_unique_id();
		$html = '';
		foreach ( $items as $i => $item ) {
			$item    = is_array( $item ) ? $item : array();
			$title   = isset( $item['title'] ) ? (string) $item['title'] : '';
			$heading = ! empty( $item['heading'] ) ? (string) $item['heading'] : $title;
			$icon    = ! empty( $item['icon'] ) ? $item['icon'] : 'chart';
			$content = isset( $item['content'] ) ? (string) $item['content'] : '';
			$list    = isset( $item['list'] ) ? (string) $item['list'] : '';
			$img_url = self::media_url( isset( $item['image'] ) ? $item['image'] : array() );
			$active  = ( 0 === $i );
			$tab_id  = $uid . '-t' . $i;
			$pane_id = $uid . '-p' . $i;

			$html .= '<button type="button" class="ajs-accph__tab' . ( $active ? ' is-active' : '' ) . '" id="' . esc_attr( $tab_id ) . '" data-tab="' . $i . '" role="tab" aria-selected="' . ( $active ? 'true' : 'false' ) . '" aria-controls="' . esc_attr( $pane_id ) . '" style="grid-row:' . ( $i + 1 ) . '">'
				. ( ' ajs-w-accph--icon-none' === $icon_on ? '' : '<span class="ajs-accph__icon">' . Ajs_Builder_Icons::svg( $icon ) . '</span>' )
				. '<span class="ajs-accph__label">' . wp_kses( $title, self::inline_html_tags( false ) ) . '</span>'
				. $tog_svg
				. '</button>';

			$media = '';
			if ( $img_url ) {
				$media = '<div class="ajs-accph__media"><img src="' . esc_url( $img_url ) . '" alt="' . esc_attr( wp_strip_all_tags( $heading ) ) . '" loading="lazy" decoding="async"></div>';
			}

			$checks = '';
			foreach ( preg_split( '/\r\n|\r|\n/', $list ) as $line ) {
				$line = trim( $line );
				if ( '' === $line ) {
					continue;
				}
				$checks .= '<li><span class="ajs-accph__check">' . Ajs_Builder_Icons::svg( 'check' ) . '</span><span>' . wp_kses( $line, self::inline_html_tags( true ) ) . '</span></li>';
			}

			$body = '<div class="ajs-accph__body">';
			if ( '' !== trim( $heading ) ) {
				$body .= '<h3 class="ajs-accph__title">' . wp_kses( $heading, self::inline_html_tags( true ) ) . '</h3>';
			}
			if ( '' !== trim( $content ) ) {
				$body .= '<div class="ajs-accph__text">' . wpautop( wp_kses_post( $content ) ) . '</div>';
			}
			if ( '' !== $checks ) {
				$body .= '<ul class="ajs-accph__list">' . $checks . '</ul>';
			}
			$btn_text = isset( $item['btn_text'] ) ? trim( (string) $item['btn_text'] ) : '';
			if ( '' !== $btn_text ) {
				$btn_link = ! empty( $item['btn_link'] ) ? (string) $item['btn_link'] : '#';
				$btn_tab  = ! empty( $item['btn_new_tab'] ) ? ' target="_blank" rel="noopener"' : '';
				$body    .= '<div class="ajs-accph__actions"><a class="ajs-btn ajs-btn--md ajs-accph__btn" href="' . esc_url( $btn_link ) . '"' . $btn_tab . '>' . esc_html( $btn_text ) . '</a></div>';
			}
			$body .= '</div>';

			$html .= '<div class="ajs-accph__pane' . ( $active ? ' is-active' : '' ) . ( $media ? '' : ' ajs-accph__pane--no-media' ) . '" id="' . esc_attr( $pane_id ) . '" data-pane="' . $i . '" role="tabpanel" aria-labelledby="' . esc_attr( $tab_id ) . '" style="grid-row:1 / span ' . ( $count + 1 ) . '">'
				. $media . $body . '</div>';
		}

		return '<div class="ajs-w-accph ajs-w-accph--' . $layout . ' ajs-w-accph--img-' . $img_pos . $icon_on . '" data-accph data-trigger="' . esc_attr( $trigger ) . '" role="tablist"' . ajs_builder_style( $vars ) . '>' . $html . '</div>';
	}

	/**
	 * Group slider: a row of dark cards (title + icon, optional description,
	 * photo) that scrolls card by card with side arrows.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_group_slider( $s ) {
		$items = ajs_builder_get( $s, 'items', array() );
		if ( ! is_array( $items ) || ! $items ) {
			return '';
		}

		$pv = function ( $key, $fallback ) use ( $s ) {
			$v = ajs_builder_get( $s, $key, '' );
			return ( '' === $v || null === $v ) ? $fallback : max( 1, min( 6, (int) $v ) );
		};
		$per_view = $pv( 'per_view', 3 );
		$per_tab  = $pv( 'per_view_tablet', min( 2, $per_view ) );
		$per_mob  = $pv( 'per_view_mobile', 1 );

		$mode = ajs_builder_get( $s, 'desc_mode', 'hover' );
		if ( ! in_array( $mode, array( 'hover', 'always', 'never' ), true ) ) {
			$mode = 'hover';
		}

		$vars = array(
			'--ajs-gs-pv'      => $per_view,
			'--ajs-gs-pv-t'    => $per_tab,
			'--ajs-gs-pv-m'    => $per_mob,
			'--ajs-gs-gap'     => max( 0, (int) ajs_builder_get( $s, 'gap', 24 ) ) . 'px',
			'--ajs-gs-h'       => max( 200, (int) ajs_builder_get( $s, 'card_height', 420 ) ) . 'px',
			'--ajs-gs-radius'  => max( 0, (float) ajs_builder_get( $s, 'radius', 14 ) ) . 'px',
			'--ajs-gs-bg'      => ajs_builder_get( $s, 'card_bg', '#1c1d1f' ),
			'--ajs-gs-border'  => ajs_builder_get( $s, 'card_border', 'rgba(255,255,255,0.08)' ),
			'--ajs-gs-title'   => ajs_builder_get( $s, 'title_color', '#ffffff' ),
			'--ajs-gs-text'    => ajs_builder_get( $s, 'text_color', '#9ca3af' ),
			'--ajs-gs-icon'    => ajs_builder_get( $s, 'icon_color', '#ffffff' ),
			'--ajs-gs-accent'  => ajs_builder_get( $s, 'accent_color', '#7fdc8f' ),
			'--ajs-gs-divider' => ajs_builder_get( $s, 'divider_color', 'rgba(255,255,255,0.6)' ),
			'--ajs-gs-arrow'   => ajs_builder_get( $s, 'arrow_color', '#ffffff' ),
			'--ajs-gs-arrow-bg' => ajs_builder_get( $s, 'arrow_bg', '#1c1d1f' ),
			'--ajs-gs-head'    => ajs_builder_get( $s, 'head_title_color', '#ffffff' ),
			'--ajs-gs-head-size' => max( 12, (int) ajs_builder_get( $s, 'head_title_size', 36 ) ) . 'px',
			'--ajs-gs-sub'     => ajs_builder_get( $s, 'head_sub_color', '#7fdc8f' ),
		);

		$cards = '';
		foreach ( $items as $item ) {
			$item    = is_array( $item ) ? $item : array();
			$title   = isset( $item['title'] ) ? (string) $item['title'] : '';
			$icon    = ! empty( $item['icon'] ) ? $item['icon'] : 'settings';
			$content = isset( $item['content'] ) ? (string) $item['content'] : '';
			$link    = isset( $item['link'] ) ? (string) $item['link'] : '';
			$img_url = self::media_url( isset( $item['image'] ) ? $item['image'] : array() );

			$inner  = '<div class="ajs-gslider__head">'
				. '<h3 class="ajs-gslider__title">' . wp_kses( $title, self::inline_html_tags( false ) ) . '</h3>'
				. '<span class="ajs-gslider__icon">' . Ajs_Builder_Icons::svg( $icon ) . '</span>'
				. '</div>';
			if ( 'never' !== $mode && '' !== trim( $content ) ) {
				$inner .= '<div class="ajs-gslider__reveal"><div class="ajs-gslider__reveal-inner">'
					. '<span class="ajs-gslider__divider"></span>'
					. '<p class="ajs-gslider__text">' . wp_kses( $content, self::inline_html_tags( '' === $link ) ) . '</p>'
					. '</div></div>';
			}
			$inner .= '<div class="ajs-gslider__media">'
				. ( $img_url ? '<img src="' . esc_url( $img_url ) . '" alt="' . esc_attr( wp_strip_all_tags( $title ) ) . '" loading="lazy" decoding="async">' : '' )
				. '</div>';

			$cards .= $link
				? '<a class="ajs-gslider__card" href="' . esc_url( $link ) . '">' . $inner . '</a>'
				: '<div class="ajs-gslider__card" tabindex="0">' . $inner . '</div>';
		}

		$arrows = (bool) ajs_builder_get( $s, 'arrows', true );
		$prev   = $arrows ? '<button type="button" class="ajs-gslider__nav ajs-gslider__nav--prev" aria-label="' . esc_attr__( 'Previous', 'ajs-builder' ) . '">' . Ajs_Builder_Icons::svg( 'arrow-left' ) . '</button>' : '';
		$next   = $arrows ? '<button type="button" class="ajs-gslider__nav ajs-gslider__nav--next" aria-label="' . esc_attr__( 'Next', 'ajs-builder' ) . '">' . Ajs_Builder_Icons::svg( 'arrow-right' ) . '</button>' : '';

		$head_sub   = (string) ajs_builder_get( $s, 'head_subtitle', '' );
		$head_title = (string) ajs_builder_get( $s, 'head_title', '' );
		$head       = '';
		if ( '' !== trim( $head_sub ) || '' !== trim( $head_title ) ) {
			$head = '<div class="ajs-gslider__header">'
				. ( '' !== trim( $head_sub ) ? '<p class="ajs-gslider__subtitle">' . wp_kses( $head_sub, self::inline_html_tags( true ) ) . '</p>' : '' )
				. ( '' !== trim( $head_title ) ? '<h2 class="ajs-gslider__heading">' . wp_kses( $head_title, self::inline_html_tags( true ) ) . '</h2>' : '' )
				. '</div>';
		}
		$classes = 'ajs-w-gslider ajs-gslider--desc-' . esc_attr( $mode )
			. ( $arrows ? '' : ' ajs-gslider--no-arrows' )
			. ( ( $arrows || $head ) ? '' : ' ajs-gslider--bare' );

		return '<div class="' . $classes . '" data-gslider'
			. ' data-autoplay="' . ( ajs_builder_get( $s, 'autoplay', false ) ? '1' : '0' ) . '"'
			. ' data-speed="' . max( 1500, (int) ajs_builder_get( $s, 'speed', 5000 ) ) . '"'
			. ajs_builder_style( $vars ) . '>'
			. $head
			. $prev
			. '<div class="ajs-gslider__track">' . $cards . '</div>'
			. $next
			. '</div>';
	}

	private static function w_progress( $s ) {
		$title   = ajs_builder_get( $s, 'title', '' );
		$percent = (int) ajs_builder_get( $s, 'percent', 75 );
		$show    = ajs_builder_get( $s, 'show_percent', true );
		$bar     = ajs_builder_get( $s, 'bar_color', 'var(--ajs-primary)' );
		$track   = ajs_builder_get( $s, 'track_color', '#eef0f3' );
		$height  = (int) ajs_builder_get( $s, 'height', 10 );

		$head = '<div class="ajs-w-progress__head">';
		if ( $title ) {
			$head .= '<span class="ajs-w-progress__title">' . esc_html( $title ) . '</span>';
		}
		if ( $show ) {
			$head .= '<span class="ajs-w-progress__pct">' . (int) $percent . '%</span>';
		}
		$head .= '</div>';

		return '<div class="ajs-w-progress">' . $head
			. '<div class="ajs-w-progress__track"' . ajs_builder_style( array( 'height' => $height . 'px', 'background-color' => $track ) ) . '>'
			. '<span class="ajs-w-progress__bar" data-percent="' . esc_attr( $percent ) . '"' . ajs_builder_style( array( 'width' => $percent . '%', 'background-color' => $bar ) ) . '></span>'
			. '</div></div>';
	}

	private static function w_social( $s ) {
		$items = ajs_builder_get( $s, 'items', array() );
		$align = ajs_builder_get( $s, 'align', 'left' );
		$shape = ajs_builder_get( $s, 'shape', 'circle' );
		$color = ajs_builder_get( $s, 'color', '#ffffff' );
		$bg    = ajs_builder_get( $s, 'bg', 'var(--ajs-primary)' );
		$size  = (int) ajs_builder_get( $s, 'size', 40 );

		if ( ! is_array( $items ) ) {
			return '';
		}
		$labels = Ajs_Builder_Icons::labels();
		$out    = '';
		foreach ( $items as $item ) {
			$icon  = isset( $item['icon'] ) ? $item['icon'] : 'globe';
			$link  = isset( $item['link'] ) ? $item['link'] : '';
			$label = isset( $item['label'] ) ? trim( (string) $item['label'] ) : '';
			if ( '' === $label ) {
				$label = isset( $labels[ $icon ] ) ? $labels[ $icon ] : ucwords( str_replace( array( '-', '_' ), ' ', $icon ) );
			}
			$out .= '<li class="ajs-w-social__item"><a class="ajs-w-social__link ajs-w-social__link--' . esc_attr( $shape ) . '" href="' . esc_url( $link ? $link : '#' ) . '" aria-label="' . esc_attr( $label ) . '"' . ajs_builder_style( array( 'color' => $color, 'background-color' => ( 'none' === $shape ? 'transparent' : $bg ), 'width' => $size . 'px', 'height' => $size . 'px' ) ) . '>' . Ajs_Builder_Icons::svg( $icon ) . '</a></li>';
		}
		return '<ul class="ajs-w-social ajs-w-social--' . esc_attr( $align ) . '">' . $out . '</ul>';
	}

	private static function w_gallery( $s ) {
		$images  = ajs_builder_get( $s, 'images', array() );
		$columns = (int) ajs_builder_get( $s, 'columns', 3 );
		$gap     = (int) ajs_builder_get( $s, 'gap', 12 );
		$radius  = (int) ajs_builder_get( $s, 'radius', 10 );
		$link    = ajs_builder_get( $s, 'link', 'lightbox' );

		if ( ! is_array( $images ) ) {
			return '';
		}
		$out = '';
		foreach ( $images as $item ) {
			$img = isset( $item['image'] ) ? $item['image'] : array();
			$url = self::media_url( $img );
			$id  = self::media_id( $img );
			$alt = $id ? get_post_meta( $id, '_wp_attachment_image_alt', true ) : '';
			if ( $url ) {
				$inner = '<img src="' . esc_url( $url ) . '" alt="' . esc_attr( $alt ) . '" loading="lazy"' . ajs_builder_style( array( 'border-radius' => $radius . 'px' ) ) . '>';
				if ( 'lightbox' === $link || 'media' === $link ) {
					$inner = '<a href="' . esc_url( $url ) . '" class="ajs-gal__link" ' . ( 'lightbox' === $link ? 'data-lightbox' : '' ) . '>' . $inner . '</a>';
				}
			} else {
				$inner = '<span class="ajs-gal__ph" aria-hidden="true">' . Ajs_Builder_Icons::svg( 'grid' ) . '</span>';
			}
			$out .= '<figure class="ajs-gal__item"' . ajs_builder_style( array( 'border-radius' => $radius . 'px' ) ) . '>' . $inner . '</figure>';
		}
		return '<div class="ajs-w-gallery ajs-w-gallery--c' . $columns . '"' . ajs_builder_style( array( '--ajs-gal-gap' => $gap . 'px' ) ) . '>' . $out . '</div>';
	}

	private static function w_video( $s ) {
		$url      = ajs_builder_get( $s, 'url', '' );
		$ratio    = ajs_builder_get( $s, 'ratio', '16:9' );
		$autoplay = ajs_builder_get( $s, 'autoplay', false );

		$ratios = array( '16:9' => 56.25, '4:3' => 75, '1:1' => 100, '21:9' => 42.85 );
		$pt     = isset( $ratios[ $ratio ] ) ? $ratios[ $ratio ] : 56.25;

		if ( ! $url ) {
			return '<div class="ajs-w-video ajs-w-video--empty"' . ajs_builder_style( array( 'padding-top' => $pt . '%' ) ) . '><span>' . Ajs_Builder_Icons::svg( 'download' ) . '</span></div>';
		}

		$embed = '';
		if ( preg_match( '#(?:youtube\.com/(?:watch\?v=|embed/)|youtu\.be/)([\w-]+)#i', $url, $m ) ) {
			$src   = 'https://www.youtube.com/embed/' . $m[1] . ( $autoplay ? '?autoplay=1&mute=1' : '' );
			$embed = '<iframe src="' . esc_url( $src ) . '" title="' . esc_attr__( 'Video', 'ajs-builder' ) . '" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" allowfullscreen></iframe>';
		} elseif ( preg_match( '#vimeo\.com/(\d+)#i', $url, $m ) ) {
			$src   = 'https://player.vimeo.com/video/' . $m[1] . ( $autoplay ? '?autoplay=1&muted=1' : '' );
			$embed = '<iframe src="' . esc_url( $src ) . '" title="' . esc_attr__( 'Video', 'ajs-builder' ) . '" allow="autoplay; fullscreen" allowfullscreen></iframe>';
		} elseif ( preg_match( '#\.(mp4|webm|ogg)(\?.*)?$#i', $url ) ) {
			$embed = '<video src="' . esc_url( $url ) . '" controls' . ( $autoplay ? ' autoplay muted loop playsinline' : '' ) . '></video>';
		} else {
			$embed = '<iframe src="' . esc_url( $url ) . '" title="' . esc_attr__( 'Video', 'ajs-builder' ) . '" allowfullscreen></iframe>';
		}

		return '<div class="ajs-w-video"' . ajs_builder_style( array( 'padding-top' => $pt . '%' ) ) . '>' . $embed . '</div>';
	}

	private static function w_products( $s ) {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return self::woo_notice();
		}
		return '<div class="ajs-w-products woocommerce">' . self::products_shortcode( $s ) . '</div>';
	}

	/**
	 * WooCommerce is not active notice.
	 *
	 * @return string
	 */
	private static function woo_notice() {
		return '<div class="ajs-w-notice">' . esc_html__( 'WooCommerce is not active.', 'ajs-builder' ) . '</div>';
	}

	/**
	 * Build and run the WooCommerce [products] shortcode.
	 *
	 * WooCommerce's products shortcode reads the global $post; make sure it
	 * exists while the shortcode runs and restore it afterwards.
	 *
	 * @param array $s         Settings source.
	 * @param array $overrides Extra shortcode attributes.
	 * @return string
	 */
	private static function products_shortcode( $s, $overrides = array() ) {
		$args = array(
			'limit'   => (int) ajs_builder_get( $s, 'limit', 4 ),
			'columns' => (int) ajs_builder_get( $s, 'columns', 4 ),
			'orderby' => ajs_builder_get( $s, 'orderby', 'date' ),
			'order'   => ajs_builder_get( $s, 'order', 'DESC' ),
		);
		$cat = ajs_builder_get( $s, 'category', '' );
		if ( $cat ) {
			$args['category'] = $cat;
		}
		$args = array_merge( $args, $overrides );

		$sc = '[products';
		foreach ( $args as $key => $value ) {
			$sc .= ' ' . $key . '="' . esc_attr( $value ) . '"';
		}
		$sc .= ']';

		$had_post      = array_key_exists( 'post', $GLOBALS );
		$previous_post = $had_post ? $GLOBALS['post'] : null;

		$html = do_shortcode( $sc );

		if ( $had_post ) {
			$GLOBALS['post'] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the post the shortcode/widget may have changed.
		} else {
			unset( $GLOBALS['post'] );
		}

		return $html;
	}

	/**
	 * Product carousel with grid / slider layouts.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_products_carousel( $s ) {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return self::woo_notice();
		}
		if ( 'slider' !== ajs_builder_get( $s, 'layout', 'grid' ) ) {
			return self::w_products( $s );
		}

		$columns  = max( 1, min( 6, (int) ajs_builder_get( $s, 'columns', 4 ) ) );
		$arrows   = ajs_builder_get( $s, 'arrows', true );
		$autoplay = ajs_builder_get( $s, 'autoplay', false );
		$speed    = (int) ajs_builder_get( $s, 'speed', 4000 );
		$speed    = $speed < 1000 ? 1000 : $speed;

		$inner = self::products_shortcode( $s, array( 'columns' => $columns ) );

		$nav = '';
		if ( $arrows ) {
			$nav = '<button type="button" class="ajs-pslider__nav ajs-pslider__nav--prev" aria-label="' . esc_attr__( 'Previous', 'ajs-builder' ) . '">' . Ajs_Builder_Icons::svg( 'arrow-right' ) . '</button>'
				. '<button type="button" class="ajs-pslider__nav ajs-pslider__nav--next" aria-label="' . esc_attr__( 'Next', 'ajs-builder' ) . '">' . Ajs_Builder_Icons::svg( 'arrow-right' ) . '</button>';
		}

		return '<div class="ajs-w-pslider ajs-w-pslider--c' . $columns . ' woocommerce" data-pslider data-autoplay="' . ( $autoplay ? '1' : '0' ) . '" data-speed="' . esc_attr( $speed ) . '">'
			. '<div class="ajs-w-pslider__track">' . $inner . '</div>'
			. $nav
			. '</div>';
	}

	/**
	 * Product category tabs.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_product_tabs( $s ) {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return self::woo_notice();
		}
		if ( ! taxonomy_exists( 'product_cat' ) ) {
			return self::woo_notice();
		}

		$mode    = ajs_builder_get( $s, 'mode', 'auto' );
		$columns = max( 1, min( 6, (int) ajs_builder_get( $s, 'columns', 4 ) ) );
		$limit   = (int) ajs_builder_get( $s, 'limit', 4 );
		$orderby = ajs_builder_get( $s, 'orderby', 'date' );
		$order   = ajs_builder_get( $s, 'order', 'DESC' );
		$active  = ajs_builder_get( $s, 'active_color', 'var(--ajs-primary)' );
		$border  = ajs_builder_get( $s, 'border_color', '#e5e7eb' );

		$terms = array();
		if ( 'manual' === $mode ) {
			$slugs = array_filter( array_map( 'trim', explode( ',', (string) ajs_builder_get( $s, 'categories', '' ) ) ) );
			foreach ( $slugs as $slug ) {
				$term = get_term_by( 'slug', $slug, 'product_cat' );
				if ( $term && ! is_wp_error( $term ) ) {
					$terms[] = $term;
				}
			}
		} else {
			$found = get_terms(
				array(
					'taxonomy'   => 'product_cat',
					'hide_empty' => true,
					'parent'     => 0,
					'number'     => 6,
					'orderby'    => 'name',
				)
			);
			if ( ! is_wp_error( $found ) ) {
				$terms = $found;
			}
		}

		if ( ! $terms ) {
			return '';
		}

		$nav   = '';
		$panes = '';
		$i     = 0;
		foreach ( $terms as $term ) {
			$is_active = ( 0 === $i );
			$nav      .= '<button type="button" class="ajs-tabs__tab' . ( $is_active ? ' is-active' : '' ) . '" data-tab="' . $i . '">' . esc_html( $term->name ) . '</button>';
			$products  = self::products_shortcode(
				array(
					'limit'   => $limit,
					'columns' => $columns,
					'orderby' => $orderby,
					'order'   => $order,
				),
				array( 'category' => $term->slug )
			);
			$panes    .= '<div class="ajs-tabs__pane' . ( $is_active ? ' is-active' : '' ) . '" data-pane="' . $i . '">' . $products . '</div>';
			$i++;
		}

		return '<div class="ajs-w-ptabs ajs-w-tabs woocommerce" data-tabs' . ajs_builder_style( array( '--ajs-tabs-active' => $active, '--ajs-tabs-border' => $border ) ) . '>'
			. '<div class="ajs-tabs__nav ajs-tabs__nav--left" role="tablist">' . $nav . '</div>'
			. '<div class="ajs-tabs__panes">' . $panes . '</div></div>';
	}

	/**
	 * Featured product categories, laid out as a grid or a carousel.
	 *
	 * The card mirrors the Testimonial card: media on top, then the name and
	 * supporting lines underneath, with the avatar/quote replaced by the
	 * category thumbnail, name, product count and description.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_featured_category( $s ) {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return self::woo_notice();
		}
		if ( ! taxonomy_exists( 'product_cat' ) ) {
			return self::woo_notice();
		}

		$mode    = ajs_builder_get( $s, 'mode', 'grid' );
		$style   = ajs_builder_get( $s, 'style', 'card' );
		$source  = ajs_builder_get( $s, 'source', 'auto' );
		$align   = ajs_builder_get( $s, 'align', 'center' );
		$gap     = max( 0, (int) ajs_builder_get( $s, 'gap', 24 ) );
		$img_h   = max( 0, (int) ajs_builder_get( $s, 'image_height', 200 ) );
		$radius  = (int) ajs_builder_get( $s, 'image_radius', 12 );

		$show_img   = ajs_builder_get( $s, 'show_image', true );
		$show_count = ajs_builder_get( $s, 'show_count', true );
		$show_desc  = ajs_builder_get( $s, 'show_description', false );
		$desc_len   = max( 3, (int) ajs_builder_get( $s, 'description_length', 18 ) );
		$show_btn   = ajs_builder_get( $s, 'show_button', false );
		$btn_text   = ajs_builder_get( $s, 'button_text', __( 'Shop now', 'ajs-builder' ) );

		$name_color  = ajs_builder_get( $s, 'name_color', '' );
		$count_color = ajs_builder_get( $s, 'count_color', '' );
		$desc_color  = ajs_builder_get( $s, 'description_color', '' );
		$card_bg     = ajs_builder_get( $s, 'card_bg', '' );
		$card_radius = (int) ajs_builder_get( $s, 'card_radius', 16 );
		$btn_bg      = ajs_builder_get( $s, 'button_bg', '' );
		$btn_color   = ajs_builder_get( $s, 'button_color', '' );

		$is_card   = ( 'card' === $style );
		$is_slider = ( 'slider' === $mode );

		// Resolve the terms, mirroring Product Category Tabs.
		$terms = array();
		if ( 'manual' === $source ) {
			$slugs = array_filter( array_map( 'trim', explode( ',', (string) ajs_builder_get( $s, 'categories', '' ) ) ) );
			foreach ( $slugs as $slug ) {
				$term = get_term_by( 'slug', $slug, 'product_cat' );
				if ( $term && ! is_wp_error( $term ) ) {
					$terms[] = $term;
				}
			}
		} else {
			$found = get_terms(
				array(
					'taxonomy'   => 'product_cat',
					'hide_empty' => true,
					'parent'     => 0,
					'number'     => max( 1, min( 24, (int) ajs_builder_get( $s, 'limit', 6 ) ) ),
					'orderby'    => ajs_builder_get( $s, 'orderby', 'count' ),
					'order'      => ajs_builder_get( $s, 'order', 'DESC' ),
				)
			);
			if ( ! is_wp_error( $found ) ) {
				$terms = $found;
			}
		}

		if ( ! $terms ) {
			return '<div class="ajs-w-notice">' . esc_html__( 'No product categories found.', 'ajs-builder' ) . '</div>';
		}

		$card_attr = $is_card
			? ajs_builder_style(
				array(
					'background-color' => $card_bg ? $card_bg : '#ffffff',
					'border-radius'    => $card_radius . 'px',
				)
			)
			: '';

		$name_attr  = ajs_builder_style( array( 'color' => $name_color ) );
		$count_attr = ajs_builder_style( array( 'color' => $count_color ) );
		$desc_attr  = ajs_builder_style( array( 'color' => $desc_color ) );
		$btn_attr   = ajs_builder_style(
			array(
				'background-color' => $btn_bg,
				'color'            => $btn_color,
			)
		);

		$items   = '';
		$dots    = '';
		$i       = 0;
		$count_n = count( $terms );

		foreach ( $terms as $term ) {
			$name = $term->name;
			$link = get_term_link( $term );
			if ( is_wp_error( $link ) ) {
				$link = '';
			}

			$media = '';
			if ( $show_img ) {
				$thumb_id = (int) get_term_meta( $term->term_id, 'thumbnail_id', true );
				$src      = $thumb_id ? wp_get_attachment_image_url( $thumb_id, 'large' ) : '';
				$inner    = $src
					? '<img class="ajs-w-fcat__img" src="' . esc_url( $src ) . '" alt="' . esc_attr( $name ) . '" loading="lazy" decoding="async">'
					: '<span class="ajs-w-fcat__ph" aria-hidden="true">' . Ajs_Builder_Icons::svg( 'grid' ) . '</span>';
				$media    = '<span class="ajs-w-fcat__media"' . ajs_builder_style( array( 'height' => $img_h . 'px', 'border-radius' => $radius . 'px' ) ) . '>' . $inner . '</span>';
			}

			$count = (int) $term->count;
			$meta  = '';
			if ( $show_count ) {
				$meta .= '<span class="ajs-w-fcat__count"' . $count_attr . '>'
					. esc_html( sprintf( /* translators: %s: number of products. */ _n( '%s product', '%s products', $count, 'ajs-builder' ), number_format_i18n( $count ) ) )
					. '</span>';
			}
			if ( $show_desc && $term->description ) {
				$desc = wp_trim_words( wp_strip_all_tags( (string) $term->description ), $desc_len, '…' );
				if ( $desc ) {
					$meta .= '<span class="ajs-w-fcat__desc"' . $desc_attr . '>' . esc_html( $desc ) . '</span>';
				}
			}
			if ( $show_btn && $link && $btn_text ) {
				$meta .= '<span class="ajs-w-fcat__btn"' . $btn_attr . '>' . esc_html( $btn_text ) . Ajs_Builder_Icons::svg( 'arrow-right', 'ajs-w-fcat__btnicon' ) . '</span>';
			}

			$card = '<div class="ajs-w-fcat__card' . ( $is_card ? ' ajs-w-fcat__card--card' : ' ajs-w-fcat__card--classic' ) . '"' . $card_attr . '>'
				. $media
				. '<div class="ajs-w-fcat__body">'
				. '<span class="ajs-w-fcat__name"' . $name_attr . '>' . esc_html( $name ) . '</span>'
				. ( $meta ? '<div class="ajs-w-fcat__meta">' . $meta . '</div>' : '' )
				. '</div></div>';

			$item = $link
				? '<a class="ajs-w-fcat__item ajs-w-fcat__item--link" href="' . esc_url( $link ) . '">' . $card . '</a>'
				: '<div class="ajs-w-fcat__item">' . $card . '</div>';

			if ( $is_slider ) {
				$items .= '<div class="ajs-fcat__slide">' . $item . '</div>';
				$dots  .= '<button type="button" class="ajs-fcat__dot' . ( 0 === $i ? ' is-active' : '' ) . '" data-index="' . $i . '" aria-label="' . esc_attr( sprintf( /* translators: %d: category number. */ __( 'Go to category %d', 'ajs-builder' ), $i + 1 ) ) . '"></button>';
			} else {
				$items .= $item;
			}
			$i++;
		}

		if ( $is_slider ) {
			$slides_desk = max( 1, min( 4, (int) ajs_builder_get( $s, 'slides_desktop', 4 ) ) );
			$slides_tab  = max( 1, min( 3, (int) ajs_builder_get( $s, 'slides_tablet', 2 ) ) );
			$slides_mob  = max( 1, min( 2, (int) ajs_builder_get( $s, 'slides_mobile', 1 ) ) );
			$autoplay    = ajs_builder_get( $s, 'autoplay', true );
			$loop        = ajs_builder_get( $s, 'loop_slides', true );
			$pause       = ajs_builder_get( $s, 'pause_hover', true );
			$arrows      = ajs_builder_get( $s, 'show_arrows', true );
			$dots_on     = ajs_builder_get( $s, 'show_dots', true );

			$rules = array(
				'--ajs-fcat-gap'       => $gap . 'px',
				'--ajs-slides-desktop' => $slides_desk,
				'--ajs-slides-tablet'  => $slides_tab,
				'--ajs-slides-mobile'  => $slides_mob,
			);

			// mountCarousel() reads its runtime options from data attributes.
			$speed = max( 1000, (int) ajs_builder_get( $s, 'speed', 5000 ) );
			$data  = ' data-autoplay="' . ( $autoplay ? '1' : '0' ) . '"'
				. ' data-speed="' . esc_attr( $speed ) . '"'
				. ' data-loop="' . ( $loop ? '1' : '0' ) . '"'
				. ' data-pause="' . ( $pause ? '1' : '0' ) . '"';

			$has_arrows = ( $arrows && $count_n > 1 );
			$has_dots   = ( $dots_on && $count_n > 1 );

			$nav = '';
			if ( $has_arrows ) {
				$nav = '<button type="button" class="ajs-fcat__nav ajs-fcat__nav--prev" aria-label="' . esc_attr__( 'Previous', 'ajs-builder' ) . '">' . Ajs_Builder_Icons::svg( 'arrow-right' ) . '</button>'
					. '<button type="button" class="ajs-fcat__nav ajs-fcat__nav--next" aria-label="' . esc_attr__( 'Next', 'ajs-builder' ) . '">' . Ajs_Builder_Icons::svg( 'arrow-right' ) . '</button>';
			}

			$title    = ajs_builder_get( $s, 'title', '' );
			$subtitle = ajs_builder_get( $s, 'subtitle', '' );
			$heading  = ( '' !== $title ? '<h3 class="ajs-fcat__title">' . esc_html( $title ) . '</h3>' : '' )
				. ( '' !== $subtitle ? '<p class="ajs-fcat__subtitle">' . esc_html( $subtitle ) . '</p>' : '' );
			$header   = '';
			if ( '' !== $heading || $has_arrows ) {
				$header = '<div class="ajs-fcat__header">'
					. ( '' !== $heading ? '<div class="ajs-fcat__heading">' . $heading . '</div>' : '' )
					. ( $has_arrows ? '<div class="ajs-fcat__navwrap">' . $nav . '</div>' : '' )
					. '</div>';
			}

			$mods = '';
			if ( $has_arrows ) {
				$mods .= ' ajs-w-fcat--nav-header';
			}
			if ( $has_dots ) {
				$mods .= ' ajs-w-fcat--dots';
			}

			return '<div class="ajs-w-fcat ajs-w-fcat--' . esc_attr( $style ) . ' ajs-w-fcat--slider' . $mods . ' ajs-align-' . esc_attr( $align ) . '" data-fcat-slider' . $data . ajs_builder_style( $rules ) . '>'
				. $header
				. '<div class="ajs-fcat__viewport"><div class="ajs-fcat__track">' . $items . '</div></div>'
				. ( $has_dots ? '<div class="ajs-fcat__dots">' . $dots . '</div>' : '' )
				. '</div>';
		}

		$rules = array(
			'--ajs-fcat-gap'        => $gap . 'px',
			'--ajs-fcat-cols'       => max( 1, min( 6, (int) ajs_builder_get( $s, 'columns', 4 ) ) ),
			'--ajs-fcat-cols-tablet' => max( 1, min( 4, (int) ajs_builder_get( $s, 'columns_tablet', 3 ) ) ),
			'--ajs-fcat-cols-mobile' => max( 1, min( 3, (int) ajs_builder_get( $s, 'columns_mobile', 2 ) ) ),
		);

		return '<div class="ajs-w-fcat ajs-w-fcat--' . esc_attr( $style ) . ' ajs-w-fcat--grid ajs-align-' . esc_attr( $align ) . '"' . ajs_builder_style( $rules ) . '>'
			. '<div class="ajs-fcat__grid">' . $items . '</div>'
			. '</div>';
	}

	/**
	 * Logo with a resize option.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_logo( $s ) {
		$source  = ajs_builder_get( $s, 'source', 'site' );
		$width   = (int) ajs_builder_get( $s, 'width', 150 );
		$width   = $width < 10 ? 10 : $width;
		$align   = ajs_builder_get( $s, 'align', 'left' );
		$link    = ajs_builder_get( $s, 'link', '' );
		$new_tab = ajs_builder_get( $s, 'new_tab', false );

		$url = '';
		$id  = 0;
		if ( 'custom' === $source ) {
			$url = self::media_url( ajs_builder_get( $s, 'image', array() ) );
			$id  = self::media_id( ajs_builder_get( $s, 'image', array() ) );
		}
		if ( ! $url && function_exists( 'ajs_opt' ) ) {
			$theme_logo = ajs_opt( 'header_logo_image' );
			if ( $theme_logo ) {
				$url = $theme_logo;
				$tid = attachment_url_to_postid( $theme_logo );
				if ( $tid ) {
					$id = $tid;
				}
			}
		}
		if ( ! $url ) {
			$logo_id = (int) get_theme_mod( 'custom_logo' );
			if ( $logo_id ) {
				$url = wp_get_attachment_image_url( $logo_id, 'full' );
				$id  = $logo_id;
			}
		}

		$name = get_bloginfo( 'name' );
		$text = function_exists( 'ajs_opt' ) ? ajs_opt( 'header_logo_text', $name ) : $name;
		if ( ! $text ) {
			$text = $name;
		}
		if ( $url ) {
			$alt = $id ? get_post_meta( $id, '_wp_attachment_image_alt', true ) : '';
			if ( '' === $alt && $id ) {
				$att = get_post( $id );
				if ( $att && $att->post_title ) {
					$alt = $att->post_title;
				}
			}
			if ( ! $alt ) {
				$alt = $name;
			}
			$media = '<img class="ajs-w-logo__img" src="' . esc_url( $url ) . '" alt="' . esc_attr( $alt ) . '"' . ajs_builder_style( array( 'width' => $width . 'px' ) ) . '>';
		} else {
			$media = '<span class="ajs-w-logo__text">' . esc_html( $text ) . '</span>';
		}

		if ( ! $link ) {
			$link = home_url( '/' );
		}
		$target = $new_tab ? ' target="_blank" rel="noopener noreferrer"' : '';

		return '<div class="ajs-w-logo ajs-w-logo--' . esc_attr( $align ) . '">'
			. '<a class="ajs-w-logo__link" href="' . esc_url( $link ) . '"' . $target . '>' . $media . '</a>'
			. '</div>';
	}

	/**
	 * In the editor preview, mark an element with the setting path it shows
	 * (e.g. "images.0.heading") so a click can open that field. Empty on the site.
	 *
	 * @param string $path Dot path: repeater key, item index, field, ...
	 * @return string
	 */
	private static function edit_attr( $path ) {
		if ( ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return '';
		}
		return ' data-ajs-edit="' . esc_attr( $path ) . '"';
	}

	/**
	 * Logo slider: a continuous marquee or a step carousel of brand logos.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_logo_slider( $s ) {
		$logos = ajs_builder_get( $s, 'logos', array() );
		if ( ! is_array( $logos ) || ! $logos ) {
			return '';
		}
		$mode    = 'step' === ajs_builder_get( $s, 'mode', 'marquee' ) ? 'step' : 'marquee';
		$per_d   = max( 1, min( 8, (int) ajs_builder_get( $s, 'logos_desktop', 5 ) ) );
		$per_t   = max( 1, min( 6, (int) ajs_builder_get( $s, 'logos_tablet', 4 ) ) );
		$per_m   = max( 1, min( 4, (int) ajs_builder_get( $s, 'logos_mobile', 2 ) ) );
		$pause   = (bool) ajs_builder_get( $s, 'pause_hover', true );
		$effect  = ajs_builder_get( $s, 'hover_effect', 'scale' );
		$effect  = in_array( $effect, array( 'none', 'scale', 'lift' ), true ) ? $effect : 'scale';
		$opacity   = max( 10, min( 100, (int) ajs_builder_get( $s, 'opacity', 70 ) ) );
		$show_name = (bool) ajs_builder_get( $s, 'show_name', false );

		$items = array();
		foreach ( $logos as $logo_index => $logo ) {
			if ( ! is_array( $logo ) ) {
				continue;
			}
			$edit = self::edit_attr( 'logos.' . (int) $logo_index . '.image' );
			$media = isset( $logo['image'] ) ? $logo['image'] : array();
			$url   = self::media_url( $media );
			$name  = isset( $logo['name'] ) ? (string) $logo['name'] : '';
			$alt   = $name;
			$mid   = self::media_id( $media );
			if ( '' === $alt && $mid ) {
				$alt = (string) get_post_meta( $mid, '_wp_attachment_image_alt', true );
			}
			if ( $url ) {
				$inner = '<img class="ajs-w-logos__img" src="' . esc_url( $url ) . '" alt="' . esc_attr( $alt ) . '" loading="lazy" decoding="async">';
				if ( $show_name && '' !== $name ) {
					$inner .= '<span class="ajs-w-logos__name">' . esc_html( $name ) . '</span>';
				}
			} elseif ( '' !== $name ) {
				$inner = '<span class="ajs-w-logos__name">' . esc_html( $name ) . '</span>';
			} else {
				continue;
			}
			$link = isset( $logo['link'] ) ? (string) $logo['link'] : '';
			if ( $link ) {
				$target = ! empty( $logo['link_target'] ) ? ' target="_blank" rel="noopener"' : '';
				$inner  = '<a class="ajs-w-logos__box"' . $edit . ' href="' . esc_url( $link ) . '"' . $target . '>' . $inner . '</a>';
			} else {
				$inner = '<span class="ajs-w-logos__box"' . $edit . '>' . $inner . '</span>';
			}
			$items[] = $inner;
		}
		if ( ! $items ) {
			return '';
		}

		$rules = array(
			'--ajs-ls-d'       => $per_d,
			'--ajs-ls-t'       => $per_t,
			'--ajs-ls-m'       => $per_m,
			'--ajs-ls-gap'     => max( 0, (int) ajs_builder_get( $s, 'gap', 32 ) ) . 'px',
			'--ajs-ls-h'       => max( 10, (int) ajs_builder_get( $s, 'logo_height', 60 ) ) . 'px',
			'--ajs-ls-opacity' => $opacity / 100,
			'--ajs-ls-pad'     => max( 0, (int) ajs_builder_get( $s, 'box_padding', 0 ) ) . 'px',
			'--ajs-ls-radius'  => max( 0, (int) ajs_builder_get( $s, 'box_radius', 8 ) ) . 'px',
		);
		$bg     = ajs_builder_get( $s, 'box_bg', '' );
		$border = ajs_builder_get( $s, 'box_border', '' );
		if ( $bg ) {
			$rules['--ajs-ls-bg'] = $bg;
		}
		if ( $border ) {
			$rules['--ajs-ls-border'] = $border;
		}

		$cls = 'ajs-w-logos ajs-w-logos--' . $mode . ' ajs-w-logos--fx-' . $effect;
		if ( ajs_builder_get( $s, 'grayscale', true ) ) {
			$cls .= ' ajs-w-logos--gray';
		}
		if ( ajs_builder_get( $s, 'hover_color', true ) ) {
			$cls .= ' ajs-w-logos--hover-color';
		}
		if ( $show_name ) {
			$cls .= ' ajs-w-logos--name';
		}
		if ( $pause ) {
			$cls .= ' ajs-w-logos--pause';
		}

		if ( 'marquee' === $mode ) {
			// Repeat the set until it is at least one screen wide, then render it
			// twice so the loop is seamless (the second copy is hidden from readers).
			$set = $items;
			while ( count( $set ) < max( $per_d, 6 ) ) {
				$set = array_merge( $set, $items );
			}
			$per_logo = max( 1, (float) ajs_builder_get( $s, 'marquee_speed', 3 ) );
			$rules['--ajs-ls-duration'] = ( count( $set ) * $per_logo ) . 's';
			if ( 'right' === ajs_builder_get( $s, 'direction', 'left' ) ) {
				$cls .= ' ajs-w-logos--rtl';
			}
			if ( ajs_builder_get( $s, 'fade_edges', true ) ) {
				$cls .= ' ajs-w-logos--fade';
			}
			$first  = '';
			$second = '';
			foreach ( $set as $n => $html ) {
				$hidden  = $n >= count( $items ) ? ' aria-hidden="true"' : '';
				$first  .= '<li class="ajs-w-logos__item"' . $hidden . '>' . $html . '</li>';
				$second .= '<li class="ajs-w-logos__item" aria-hidden="true">' . $html . '</li>';
			}
			// Links in the hidden copy should not be reachable by keyboard.
			$second = str_replace( '<a class="ajs-w-logos__box"', '<a tabindex="-1" class="ajs-w-logos__box"', $second );
			$first  = preg_replace( '/(<li class="ajs-w-logos__item" aria-hidden="true"><a) /', '$1 tabindex="-1" ', $first );

			return '<div class="' . esc_attr( $cls ) . '"' . ajs_builder_style( $rules ) . '>'
				. '<div class="ajs-w-logos__viewport"><ul class="ajs-w-logos__track">' . $first . $second . '</ul></div>'
				. '</div>';
		}

		// Step carousel (shares the front-end carousel script).
		$arrows = (bool) ajs_builder_get( $s, 'show_arrows', false );
		$dots   = (bool) ajs_builder_get( $s, 'show_dots', false );
		$slides = '';
		$dotbtn = '';
		foreach ( $items as $n => $html ) {
			$slides .= '<li class="ajs-w-logos__item' . ( 0 === $n ? ' is-active' : '' ) . '">' . $html . '</li>';
			/* translators: %d: logo number. */
			$dot_label = sprintf( __( 'Go to logo %d', 'ajs-builder' ), $n + 1 );
			$dotbtn   .= '<button type="button" class="ajs-w-logos__dot' . ( 0 === $n ? ' is-active' : '' ) . '" data-index="' . (int) $n . '" aria-label="' . esc_attr( $dot_label ) . '"></button>';
		}
		$nav = '';
		if ( $arrows && count( $items ) > 1 ) {
			$cls .= ' ajs-w-logos--arrows';
			$nav  = '<button type="button" class="ajs-w-logos__nav ajs-w-logos__nav--prev" aria-label="' . esc_attr__( 'Previous logos', 'ajs-builder' ) . '">' . Ajs_Builder_Icons::svg( 'arrow-right' ) . '</button>'
				. '<button type="button" class="ajs-w-logos__nav ajs-w-logos__nav--next" aria-label="' . esc_attr__( 'Next logos', 'ajs-builder' ) . '">' . Ajs_Builder_Icons::svg( 'arrow-right' ) . '</button>';
		}
		if ( $dots && count( $items ) > 1 ) {
			$cls .= ' ajs-w-logos--dots';
		}

		return '<div class="' . esc_attr( $cls ) . '" data-logo-slider'
			. ' data-autoplay="' . ( ajs_builder_get( $s, 'autoplay', true ) ? '1' : '0' ) . '"'
			. ' data-speed="' . esc_attr( max( 1000, (int) ajs_builder_get( $s, 'speed', 3000 ) ) ) . '"'
			. ' data-loop="' . ( ajs_builder_get( $s, 'loop', true ) ? '1' : '0' ) . '"'
			. ' data-pause="' . ( $pause ? '1' : '0' ) . '"'
			. ajs_builder_style( $rules ) . '>'
			. '<div class="ajs-w-logos__viewport"><ul class="ajs-w-logos__track">' . $slides . '</ul></div>'
			. $nav
			. ( $dots && count( $items ) > 1 ? '<div class="ajs-w-logos__dots">' . $dotbtn . '</div>' : '' )
			. '</div>';
	}

	/**
	 * Image slider.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_slider( $s ) {
		$images       = ajs_builder_get( $s, 'images', array() );
		$width_mode   = ajs_builder_get( $s, 'width_mode', 'full' );
		$fixed_width  = (int) ajs_builder_get( $s, 'fixed_width', 1200 );
		$height       = (int) ajs_builder_get( $s, 'height', 0 );
		$image_fit    = ajs_builder_get( $s, 'image_fit', 'cover' );
		$ratio        = ajs_builder_get( $s, 'ratio', '16:9' );
		$radius       = (int) ajs_builder_get( $s, 'radius', 12 );
		$align        = ajs_builder_get( $s, 'content_align', 'center' );
		$pos          = ajs_builder_get( $s, 'content_position', 'middle' );
		$positions    = array( 'top', 'top-left', 'top-right', 'top-center', 'middle', 'middle-left', 'middle-right', 'bottom', 'bottom-left', 'bottom-right', 'bottom-center' );
		if ( ! in_array( $pos, $positions, true ) ) {
			$pos = 'middle';
		}

		$content_width    = ajs_builder_get( $s, 'content_width', 'full' );
		$content_max_w    = (int) ajs_builder_get( $s, 'content_max_width', 640 );
		$inner_boxed      = ( 'boxed' === $content_width && $content_max_w >= 180 );
		$overlay      = ajs_builder_get( $s, 'overlay_color', '' );
		$overlay_opac = (int) ajs_builder_get( $s, 'overlay_opacity', 0 );
		$heading_col  = ajs_builder_get( $s, 'heading_color', '' );
		$text_col     = ajs_builder_get( $s, 'text_color', '' );
		$btn_bg       = ajs_builder_get( $s, 'button_bg', '' );
		$btn_col      = ajs_builder_get( $s, 'button_color', '' );
		$transition   = ajs_builder_get( $s, 'transition', 'slide' );
		$autoplay     = ajs_builder_get( $s, 'autoplay', true );
		$speed        = max( 1000, (int) ajs_builder_get( $s, 'speed', 4000 ) );
		$loop         = ajs_builder_get( $s, 'loop', true );
		$pause_hover  = ajs_builder_get( $s, 'pause_hover', true );
		$arrows       = ajs_builder_get( $s, 'arrows', true );
		$dots         = ajs_builder_get( $s, 'dots', true );
		$typography   = ajs_builder_get( $s, 'typography', array() );
		$grid_gap     = max( 0, (int) ajs_builder_get( $s, 'grid_gap', 32 ) );
		$grid_stack   = (bool) ajs_builder_get( $s, 'grid_stack', true );
		$btn_layout   = ajs_builder_get( $s, 'buttons_layout', 'list' );
		$btn_layout   = in_array( $btn_layout, array( 'list', 'inline' ), true ) ? $btn_layout : 'list';

		if ( ! is_array( $images ) ) {
			$images = array();
		}

		// Height wins over Aspect ratio. The ratio is only honoured while no
		// explicit height is set (base or per-device); otherwise the fixed
		// height would be silently overridden by `aspect-ratio` in CSS.
		$has_custom_height = ( $height > 0 );
		foreach ( array( 'height_tablet', 'height_mobile' ) as $hkey ) {
			$hval = ajs_builder_get( $s, $hkey, '' );
			if ( '' !== $hval && null !== $hval && (int) $hval > 0 ) {
				$has_custom_height = true;
			}
		}
		$use_ratio = ( ! $has_custom_height && 'auto' !== $ratio && '' !== $ratio );

		$typo_css = ajs_builder_typography_css( $typography );

		$slides  = '';
		$dotbtns = '';
		$i       = 0;
		foreach ( $images as $item ) {
			$media       = isset( $item['image'] ) ? $item['image'] : array();
			$is_grid     = isset( $item['layout'] ) && 'grid' === $item['layout'];
			$heading     = isset( $item['heading'] ) ? $item['heading'] : '';
			$url         = self::media_url( $media );
			$mid         = self::media_id( $media );
			$alt         = $mid ? get_post_meta( $mid, '_wp_attachment_image_alt', true ) : '';
			if ( '' === $alt && $mid ) {
				$att = get_post( $mid );
				if ( $att && $att->post_title ) {
					$alt = $att->post_title;
				}
			}
			if ( '' === $alt && ! $is_grid ) {
				$alt = $heading;
			}
			$text        = isset( $item['text'] ) ? $item['text'] : '';
			$btn_text    = isset( $item['btn_text'] ) ? $item['btn_text'] : '';
			$btn_link    = isset( $item['btn_link'] ) ? $item['btn_link'] : '';
			$btn_target  = ! empty( $item['btn_target'] );
			$img_link    = isset( $item['link'] ) ? $item['link'] : '';
			$img_target  = ! empty( $item['link_target'] );

			if ( $url ) {
				// First slide is usually the hero image: load it straight away.
				$load = 0 === $i ? ' loading="eager" fetchpriority="high"' : ' loading="lazy"';
				$pic  = '<img src="' . esc_url( $url ) . '" alt="' . esc_attr( $alt ) . '"' . $load . ' decoding="async">';
			} elseif ( $is_grid ) {
				$pic = '';
			} else {
				$pic = '<span class="ajs-w-slider__ph" aria-hidden="true">' . Ajs_Builder_Icons::svg( 'grid' ) . '</span>';
			}
			if ( $url && $img_link ) {
				$t   = $img_target ? ' target="_blank" rel="noopener"' : '';
				$pic = '<a class="ajs-w-slider__media"' . self::edit_attr( 'images.' . $i . '.image' ) . ' href="' . esc_url( $img_link ) . '"' . $t . '>' . $pic . '</a>';
			} else {
				$pic = '<span class="ajs-w-slider__media"' . self::edit_attr( 'images.' . $i . '.image' ) . '>' . $pic . '</span>';
			}

			$overlay_html = '';
			if ( $overlay && $overlay_opac > 0 ) {
				$overlay_html = '<span class="ajs-w-slider__overlay"' . ajs_builder_style(
					array(
						'background-color' => $overlay,
						'opacity'          => $overlay_opac / 100,
					)
				) . '></span>';
			}

			$content = '';
			if ( $is_grid ) {
				$grid_args = array(
					'typo'        => $typo_css,
					'heading_col' => $heading_col,
					'text_col'    => $text_col,
					'btn_bg'      => $btn_bg,
					'btn_col'     => $btn_col,
					'stack'       => $grid_stack,
					'buttons_layout' => $btn_layout,
					'max_width'   => $inner_boxed ? $content_max_w : 0,
				);
				$grid_args['path'] = 'images.' . $i;
				$content   = self::slider_grid( $item, $grid_args );
			} elseif ( $heading || $text || ( $btn_text && $btn_link ) ) {
				$content = '<div class="ajs-w-slider__content ajs-align-' . esc_attr( $align ) . ' ajs-w-slider__content--' . esc_attr( $pos ) . ( $inner_boxed ? ' ajs-w-slider__content--boxed' : '' ) . '"' . ( $inner_boxed ? ajs_builder_style( array( 'max-width' => $content_max_w . 'px' ) ) : '' ) . '>';
				if ( $heading ) {
					$hs = array( 'color' => $heading_col );
					if ( $typo_css ) {
						$hs = array_merge( $hs, $typo_css );
					}
					$content .= '<h3 class="ajs-w-slider__heading"' . self::edit_attr( 'images.' . $i . '.heading' ) . ajs_builder_style( $hs ) . '>' . esc_html( $heading ) . '</h3>';
				}
				if ( $text ) {
					$ts = array( 'color' => $text_col );
					if ( $typo_css ) {
						$ts = array_merge( $ts, $typo_css );
					}
					$content .= '<p class="ajs-w-slider__text"' . self::edit_attr( 'images.' . $i . '.text' ) . ajs_builder_style( $ts ) . '>' . wp_kses_post( $text ) . '</p>';
				}
				if ( $btn_text && $btn_link ) {
					$bs = array();
					if ( $btn_bg ) {
						$bs['background-color'] = $btn_bg;
					}
					if ( $btn_col ) {
						$bs['color'] = $btn_col;
					}
					$bt = $btn_target ? ' target="_blank" rel="noopener"' : '';
					$content .= '<a class="ajs-btn ajs-btn--md ajs-w-slider__btn"' . self::edit_attr( 'images.' . $i . '.btn_text' ) . ' href="' . esc_url( $btn_link ) . '"' . $bt . ajs_builder_style( $bs ) . '>' . esc_html( $btn_text ) . '</a>';
				}
				$content .= '</div>';
			}

			$slides  .= '<div class="ajs-w-slider__slide' . ( 0 === $i ? ' is-active' : '' ) . '"' . self::edit_attr( 'images.' . $i . '.layout' ) . '>' . $pic . $overlay_html . $content . '</div>';
			$dotbtns .= '<button type="button" class="ajs-w-slider__dot' . ( 0 === $i ? ' is-active' : '' ) . '" data-slide="' . $i . '" aria-label="' . esc_attr( sprintf( /* translators: %d: slide number. */ __( 'Go to slide %d', 'ajs-builder' ), $i + 1 ) ) . '"></button>';
			$i++;
		}

		if ( '' === $slides ) {
			return '';
		}

		$nav = '';
		if ( $arrows && $i > 1 ) {
			$nav .= '<button type="button" class="ajs-w-slider__nav ajs-w-slider__nav--prev" aria-label="' . esc_attr__( 'Previous slide', 'ajs-builder' ) . '">' . Ajs_Builder_Icons::svg( 'arrow-right' ) . '</button>';
			$nav .= '<button type="button" class="ajs-w-slider__nav ajs-w-slider__nav--next" aria-label="' . esc_attr__( 'Next slide', 'ajs-builder' ) . '">' . Ajs_Builder_Icons::svg( 'arrow-right' ) . '</button>';
		}
		$dots_align = ajs_builder_get( $s, 'dots_align', 'center' );
		$dots_align = in_array( $dots_align, array( 'left', 'center', 'right' ), true ) ? $dots_align : 'center';
		$dots_html  = ( $dots && $i > 1 ) ? '<div class="ajs-w-slider__dots ajs-w-slider__dots--' . $dots_align . '">' . $dotbtns . '</div>' : '';

		$rules = array(
			'--ajs-slider-fit'    => $image_fit,
			'--ajs-slider-radius' => $radius . 'px',
			'--ajs-sg-gap'        => $grid_gap . 'px',
		);
		if ( ! $use_ratio && $height > 0 ) {
			$rules['--ajs-slider-height'] = $height . 'px';
		}
		if ( $use_ratio ) {
			$rules['--ajs-slider-ratio'] = str_replace( ':', ' / ', $ratio );
		}
		if ( 'fixed' === $width_mode ) {
			$rules['max-width']    = $fixed_width . 'px';
			$rules['margin-left']  = 'auto';
			$rules['margin-right'] = 'auto';
		}

		return '<div class="ajs-w-slider" data-slider data-transition="' . esc_attr( $transition ) . '" data-ratio="' . esc_attr( $use_ratio ? $ratio : 'auto' ) . '"'
			. ' data-autoplay="' . ( $autoplay ? '1' : '0' ) . '" data-speed="' . esc_attr( $speed ) . '"'
			. ' data-loop="' . ( $loop ? '1' : '0' ) . '" data-pause="' . ( $pause_hover ? '1' : '0' ) . '"'
			. ajs_builder_style( $rules ) . '>'
			. '<div class="ajs-w-slider__slides">' . $slides . '</div>'
			. $nav . $dots_html
			. '</div>';
	}

	/**
	 * Two-column grid content for one Image Slider slide.
	 *
	 * @param array $item Slide settings.
	 * @param array $args Shared slider styles (typo, colours, stack, max_width).
	 * @return string
	 */
	private static function slider_grid( $item, $args ) {
		$splits = array(
			'50-50' => array( 1, 1 ),
			'60-40' => array( 3, 2 ),
			'40-60' => array( 2, 3 ),
			'67-33' => array( 2, 1 ),
			'33-67' => array( 1, 2 ),
		);
		$split  = isset( $item['col_split'] ) && isset( $splits[ $item['col_split'] ] ) ? $splits[ $item['col_split'] ] : $splits['50-50'];
		$valign = array(
			'top'    => 'flex-start',
			'middle' => 'center',
			'bottom' => 'flex-end',
		);
		$va     = isset( $item['valign'] ) && isset( $valign[ $item['valign'] ] ) ? $valign[ $item['valign'] ] : 'center';

		$cols = '';
		foreach ( array( 1, 2 ) as $n ) {
			$list = isset( $item[ 'col' . $n ] ) && is_array( $item[ 'col' . $n ] ) ? $item[ 'col' . $n ] : Ajs_Builder_Widgets::slider_column_defaults( $n );

			$align = isset( $item[ 'col' . $n . '_align' ] ) ? $item[ 'col' . $n . '_align' ] : ( 1 === $n ? 'left' : 'center' );
			if ( ! in_array( $align, array( 'left', 'center', 'right' ), true ) ) {
				$align = 'left';
			}

			$inner       = '';
			$inline_mode = isset( $args['buttons_layout'] ) && 'inline' === $args['buttons_layout'];
			$button_run  = '';
			foreach ( $list as $entry_index => $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}
				$args['item_path'] = ( isset( $args['path'] ) ? $args['path'] : 'images.0' ) . '.col' . $n . '.' . (int) $entry_index;
				$item_html         = self::slider_grid_item( $entry, $args );

				// Consecutive buttons can be grouped in one inline row.
				if ( $inline_mode && isset( $entry['type'] ) && 'button' === $entry['type'] ) {
					$button_run .= $item_html;
					continue;
				}
				if ( '' !== $button_run ) {
					$inner   .= '<div class="ajs-w-slider__gbtns ajs-w-slider__gbtns--inline">' . $button_run . '</div>';
					$button_run = '';
				}
				$inner .= $item_html;
			}
			if ( '' !== $button_run ) {
				$inner .= '<div class="ajs-w-slider__gbtns ajs-w-slider__gbtns--inline">' . $button_run . '</div>';
			}
			$cols .= '<div class="ajs-w-slider__gcol ajs-align-' . esc_attr( $align ) . '">' . $inner . '</div>';
		}

		$grid_rules = array(
			'--ajs-sg-c1' => $split[0] . 'fr',
			'--ajs-sg-c2' => $split[1] . 'fr',
			'align-items' => $va,
		);
		$reverse    = isset( $item['col_reverse'] ) && in_array( $item['col_reverse'], array( 'all', 'tablet', 'mobile' ), true ) ? $item['col_reverse'] : '';
		if ( $args['max_width'] ) {
			$grid_rules['max-width'] = (int) $args['max_width'] . 'px';
		}

		return '<div class="ajs-w-slider__gwrap">'
			. '<div class="ajs-w-slider__grid' . ( $args['stack'] ? ' ajs-w-slider__grid--stack' : '' ) . ( $reverse ? ' ajs-w-slider__grid--rev-' . $reverse : '' ) . '"' . ajs_builder_style( $grid_rules ) . '>'
			. $cols
			. '</div></div>';
	}

	/**
	 * One item (heading, text, button, icon, image or spacer) in a slider grid column.
	 *
	 * @param array $it   Item settings.
	 * @param array $args Shared slider styles.
	 * @return string
	 */
	private static function slider_grid_item( $it, $args ) {
		$type   = isset( $it['type'] ) ? $it['type'] : 'text';
		$link   = isset( $it['link'] ) ? (string) $it['link'] : '';
		$target = ! empty( $it['link_target'] ) ? ' target="_blank" rel="noopener"' : '';
		$color  = isset( $it['color'] ) ? (string) $it['color'] : '';
		$html   = '';

		// Wrapper: device visibility, per-device font size and text transform.
		$wrap_cls = 'ajs-w-slider__gitem ajs-w-slider__gitem--' . sanitize_html_class( $type );
		foreach ( array( 'desktop', 'tablet', 'mobile' ) as $device ) {
			if ( ! empty( $it[ 'hide_' . $device ] ) ) {
				$wrap_cls .= ' ajs-hide-' . $device;
			}
		}
		$sizes = array();
		foreach ( array( 'd' => 'font_size', 't' => 'font_size_tablet', 'm' => 'font_size_mobile' ) as $short => $key ) {
			if ( isset( $it[ $key ] ) && is_numeric( $it[ $key ] ) && (float) $it[ $key ] > 0 ) {
				$sizes[ $short ] = (float) $it[ $key ] . 'px';
			}
		}
		$typo = $args['typo'];
		if ( $sizes && isset( $typo['font-size'] ) ) {
			// Item sizes are applied by CSS, so the slider-wide size becomes the desktop value.
			if ( ! isset( $sizes['d'] ) ) {
				$sizes['d'] = $typo['font-size'];
			}
			unset( $typo['font-size'] );
		}
		$wrap_rules = array();
		foreach ( $sizes as $short => $size ) {
			$wrap_cls .= ' has-fs-' . $short;
			$wrap_rules[ '--ajs-sgi-fs-' . $short ] = $size;
		}
		$transform = isset( $it['text_transform'] ) && in_array( $it['text_transform'], array( 'none', 'uppercase', 'lowercase', 'capitalize' ), true ) ? $it['text_transform'] : '';
		if ( $transform ) {
			$wrap_rules['--ajs-sgi-tt'] = $transform;
			$wrap_cls .= ' has-tt';
			unset( $typo['text-transform'] );
		}
		$font_style = isset( $it['font_style'] ) && in_array( $it['font_style'], array( 'normal', 'italic', 'oblique' ), true ) ? $it['font_style'] : '';
		if ( $font_style ) {
			$wrap_rules['--ajs-sgi-fst'] = $font_style;
			$wrap_cls .= ' has-fst';
			unset( $typo['font-style'] );
		}
		// Field to jump to when this item is clicked in the editor.
		$fields    = array(
			'heading' => 'heading',
			'text'    => 'content',
			'button'  => 'btn_text',
			'icon'    => 'icon',
			'image'   => 'image',
			'spacer'  => 'height',
		);
		$edit      = isset( $args['item_path'] ) ? self::edit_attr( $args['item_path'] . '.' . ( isset( $fields[ $type ] ) ? $fields[ $type ] : 'type' ) ) : '';
		$wrap_open = '<div class="' . esc_attr( $wrap_cls ) . '"' . $edit . ajs_builder_style( $wrap_rules ) . '>';

		switch ( $type ) {
			case 'heading':
				$text = isset( $it['heading'] ) ? (string) $it['heading'] : '';
				if ( '' === $text ) {
					return '';
				}
				$tag = isset( $it['tag'] ) ? $it['tag'] : 'h2';
				if ( ! in_array( $tag, array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p' ), true ) ) {
					$tag = 'h2';
				}
				$st = array( 'color' => $color ? $color : $args['heading_col'] );
				if ( $typo ) {
					$st = array_merge( $st, $typo );
				}
				$html = '<' . $tag . ' class="ajs-w-slider__heading"' . ajs_builder_style( $st ) . '>' . esc_html( $text ) . '</' . $tag . '>';
				break;

			case 'text':
				$text = isset( $it['content'] ) ? (string) $it['content'] : '';
				if ( '' === trim( $text ) ) {
					return '';
				}
				$st = array( 'color' => $color ? $color : $args['text_col'] );
				if ( $typo ) {
					$st = array_merge( $st, $typo );
				}
				$html = '<div class="ajs-w-slider__text"' . ajs_builder_style( $st ) . '>' . wp_kses_post( wpautop( $text ) ) . '</div>';
				break;

			case 'button':
				$text = isset( $it['btn_text'] ) ? (string) $it['btn_text'] : '';
				if ( '' === $text ) {
					return '';
				}
				$outline = isset( $it['btn_style'] ) && 'outline' === $it['btn_style'];
				$bg      = ! empty( $it['bg'] ) ? (string) $it['bg'] : $args['btn_bg'];
				$st      = array();
				if ( $bg && ! $outline ) {
					$st['background-color'] = $bg;
				}
				if ( $color || $args['btn_col'] ) {
					$st['color'] = $color ? $color : $args['btn_col'];
				}
				$cls  = 'ajs-btn ajs-btn--md ajs-w-slider__btn' . ( $outline ? ' ajs-btn--outline' : '' );
				$html = $link
					? '<a class="' . $cls . '" href="' . esc_url( $link ) . '"' . $target . ajs_builder_style( $st ) . '>' . esc_html( $text ) . '</a>'
					: '<span class="' . $cls . '"' . ajs_builder_style( $st ) . '>' . esc_html( $text ) . '</span>';
				break;

			case 'icon':
				$icon = isset( $it['icon'] ) && $it['icon'] ? (string) $it['icon'] : 'star';
				$size = isset( $it['icon_size'] ) && (int) $it['icon_size'] > 0 ? (int) $it['icon_size'] : 48;
				$st   = array(
					'font-size' => $size . 'px',
					'color'     => $color,
				);
				$svg  = Ajs_Builder_Icons::svg( $icon );
				$html = $link
					? '<a class="ajs-w-slider__gicon" href="' . esc_url( $link ) . '"' . $target . ajs_builder_style( $st ) . '>' . $svg . '</a>'
					: '<span class="ajs-w-slider__gicon"' . ajs_builder_style( $st ) . '>' . $svg . '</span>';
				break;

			case 'image':
				$media = isset( $it['image'] ) ? $it['image'] : array();
				$url   = self::media_url( $media );
				$width = isset( $it['image_width'] ) ? (int) $it['image_width'] : 0;
				$st    = $width > 0 ? array( 'max-width' => $width . 'px' ) : array();
				if ( ! $url ) {
					// Show an empty box only in the editor preview so the slot can be found.
					if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
						return $wrap_open . '<span class="ajs-w-slider__gph"' . ajs_builder_style( $st ) . '>' . Ajs_Builder_Icons::svg( 'grid' ) . '</span></div>';
					}
					return '';
				}
				$mid = self::media_id( $media );
				$alt = $mid ? (string) get_post_meta( $mid, '_wp_attachment_image_alt', true ) : '';
				$img = '<img class="ajs-w-slider__gimg" src="' . esc_url( $url ) . '" alt="' . esc_attr( $alt ) . '" loading="lazy" decoding="async"' . ajs_builder_style( $st ) . '>';
				$html = $link ? '<a href="' . esc_url( $link ) . '"' . $target . '>' . $img . '</a>' : $img;
				break;

			case 'spacer':
				$height = isset( $it['height'] ) ? max( 0, (int) $it['height'] ) : 24;
				return '<div class="' . esc_attr( $wrap_cls ) . '" aria-hidden="true"' . $edit . ajs_builder_style( array( 'height' => $height . 'px' ) ) . '></div>';

			default:
				return '';
		}

		return $wrap_open . $html . '</div>';
	}

	/**
	 * Breadcrumb module.
	 *
	 * Builds a trail from the current WordPress query. The editor preview has
	 * no real query context, so it renders a short sample trail that can be
	 * styled immediately.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_breadcrumb( $s ) {
		$preview = is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST );
		if ( ! $preview && ajs_builder_get( $s, 'hide_on_front', false ) && is_front_page() ) {
			return '';
		}

		$items = $preview ? self::breadcrumb_preview_items( $s ) : self::breadcrumb_items( $s );
		if ( ! $items ) {
			return '';
		}

		$align = ajs_builder_get( $s, 'align', 'left' );
		if ( ! in_array( $align, array( 'left', 'center', 'right' ), true ) ) {
			$align = 'left';
		}
		// An explicitly empty separator hides it; a missing one uses the default.
		$sep  = ( is_array( $s ) && array_key_exists( 'separator', $s ) ) ? (string) $s['separator'] : '›';
		$gap  = max( 0, (int) ajs_builder_get( $s, 'gap', 8 ) );
		$link = (bool) ajs_builder_get( $s, 'link_items', true );

		$rules = array(
			'--ajs-crumbs-gap'   => $gap . 'px',
			'--ajs-crumbs-hover' => ajs_builder_get( $s, 'hover_color', 'var(--ajs-primary)' ),
		);
		$colors = array(
			'color'           => '',
			'link_color'      => '--ajs-crumbs-link',
			'current_color'   => '--ajs-crumbs-current',
			'separator_color' => '--ajs-crumbs-sep',
		);
		foreach ( $colors as $key => $var ) {
			$value = ajs_builder_get( $s, $key, '' );
			if ( '' === $value || null === $value ) {
				continue;
			}
			if ( '' === $var ) {
				$rules['color'] = $value;
			} else {
				$rules[ $var ] = $value;
			}
		}

		$html = '<ol class="ajs-w-crumbs__list">';
		foreach ( $items as $i => $item ) {
			if ( $i > 0 && '' !== $sep ) {
				$html .= '<li class="ajs-w-crumbs__sep" aria-hidden="true">' . esc_html( $sep ) . '</li>';
			}
			$label   = isset( $item['label'] ) ? (string) $item['label'] : '';
			$url     = isset( $item['url'] ) ? (string) $item['url'] : '';
			$current = ! empty( $item['current'] );
			if ( $url && $link && ! $current ) {
				$html .= '<li class="ajs-w-crumbs__item"><a class="ajs-w-crumbs__link" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></li>';
			} else {
				$html .= '<li class="ajs-w-crumbs__item"><span class="ajs-w-crumbs__label"' . ( $current ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</span></li>';
			}
		}
		$html .= '</ol>';

		$schema = '';
		if ( ! $preview ) {
			$schema_items = array();
			$position     = 1;
			foreach ( $items as $item ) {
				$label = isset( $item['label'] ) ? wp_strip_all_tags( (string) $item['label'] ) : '';
				if ( '' === $label ) {
					continue;
				}
				$url = isset( $item['url'] ) ? (string) $item['url'] : '';
				if ( '' === $url ) {
					$url = self::breadcrumb_current_url();
				}
				$schema_items[] = array(
					'@type'    => 'ListItem',
					'position' => $position++,
					'name'     => $label,
					'item'     => esc_url_raw( $url ),
				);
			}
			if ( $schema_items ) {
				$json = wp_json_encode(
					array(
						'@context'        => 'https://schema.org',
						'@type'           => 'BreadcrumbList',
						'itemListElement' => $schema_items,
					),
					JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
				);
				if ( $json ) {
					$schema = '<script type="application/ld+json">' . $json . '</script>';
				}
			}
		}

		return '<nav class="ajs-w-crumbs ajs-align-' . esc_attr( $align ) . '" aria-label="' . esc_attr__( 'Breadcrumb', 'ajs-builder' ) . '"' . ajs_builder_style( $rules ) . '>'
			. $html
			. '</nav>'
			. $schema;
	}

	/**
	 * Sample trail shown in the builder preview.
	 *
	 * @param array $s Settings.
	 * @return array
	 */
	private static function breadcrumb_preview_items( $s ) {
		$items = array();
		if ( ajs_builder_get( $s, 'show_home', true ) ) {
			$items[] = array(
				'label' => self::breadcrumb_home_label( $s ),
				'url'   => home_url( '/' ),
			);
		}
		$items[] = array(
			'label' => __( 'Products', 'ajs-builder' ),
			'url'   => '#',
		);
		if ( ajs_builder_get( $s, 'show_current', true ) ) {
			$label   = trim( (string) ajs_builder_get( $s, 'current_label', '' ) );
			$items[] = array(
				'label'   => '' !== $label ? $label : __( 'Current page', 'ajs-builder' ),
				'url'     => '',
				'current' => true,
			);
		}
		return $items;
	}

	/**
	 * Home item label from the settings.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function breadcrumb_home_label( $s ) {
		$label = trim( (string) ajs_builder_get( $s, 'home_label', __( 'Home', 'ajs-builder' ) ) );
		return '' !== $label ? $label : __( 'Home', 'ajs-builder' );
	}

	/**
	 * Build the real breadcrumb trail from the current query.
	 *
	 * @param array $s Settings.
	 * @return array
	 */
	private static function breadcrumb_items( $s ) {
		$show_home    = (bool) ajs_builder_get( $s, 'show_home', true );
		$show_current = (bool) ajs_builder_get( $s, 'show_current', true );
		$items        = array();

		if ( is_front_page() ) {
			if ( $show_home ) {
				$items[] = array(
					'label'   => self::breadcrumb_home_label( $s ),
					'url'     => home_url( '/' ),
					'current' => $show_current,
				);
			} elseif ( $show_current ) {
				$items[] = self::breadcrumb_current_item( $s );
			}
			return self::breadcrumb_clean_items( $items );
		}

		if ( $show_home ) {
			$items[] = array(
				'label' => self::breadcrumb_home_label( $s ),
				'url'   => home_url( '/' ),
			);
		}

		$items = array_merge( $items, self::breadcrumb_parent_items() );

		if ( $show_current ) {
			$current = self::breadcrumb_current_item( $s );
			if ( $current ) {
				$items[] = $current;
			}
		}

		return self::breadcrumb_clean_items( $items );
	}

	/**
	 * Linked ancestors for the current singular or taxonomy view.
	 *
	 * @return array
	 */
	private static function breadcrumb_parent_items() {
		$items = array();

		if ( is_singular() ) {
			$post = get_queried_object();
			if ( ! $post instanceof WP_Post ) {
				return $items;
			}

			if ( 'post' === $post->post_type ) {
				$blog = (int) get_option( 'page_for_posts' );
				if ( $blog ) {
					$items[] = array(
						'label' => get_the_title( $blog ),
						'url'   => get_permalink( $blog ),
					);
				}
				$cats = get_the_category( $post->ID );
				if ( is_array( $cats ) && $cats ) {
					$cat = $cats[0];
					foreach ( $cats as $candidate ) {
						if ( ! empty( $candidate->parent ) ) {
							$cat = $candidate;
							break;
						}
					}
					$ancestors = array_reverse( get_ancestors( $cat->term_id, 'category' ) );
					foreach ( $ancestors as $term_id ) {
						$term = get_category( $term_id );
						if ( $term && ! is_wp_error( $term ) ) {
							$items[] = array(
								'label' => $term->name,
								'url'   => get_category_link( $term->term_id ),
							);
						}
					}
					$items[] = array(
						'label' => $cat->name,
						'url'   => get_category_link( $cat->term_id ),
					);
				}
			} else {
				$type = get_post_type_object( $post->post_type );
				if ( $type && $type->public && ! $type->hierarchical ) {
					$archive = get_post_type_archive_link( $post->post_type );
					if ( $archive ) {
						$items[] = array(
							'label' => $type->labels->name,
							'url'   => $archive,
						);
					}
				}
			}

			if ( is_post_type_hierarchical( $post->post_type ) ) {
				$ancestors = array_reverse( get_post_ancestors( $post->ID ) );
				foreach ( $ancestors as $id ) {
					$items[] = array(
						'label' => get_the_title( $id ),
						'url'   => get_permalink( $id ),
					);
				}
			}
			return $items;
		}

		if ( is_category() || is_tag() || is_tax() ) {
			$term = get_queried_object();
			if ( $term instanceof WP_Term ) {
				$ancestors = array_reverse( get_ancestors( $term->term_id, $term->taxonomy ) );
				foreach ( $ancestors as $term_id ) {
					$parent = get_term( $term_id, $term->taxonomy );
					if ( $parent && ! is_wp_error( $parent ) ) {
						$link = get_term_link( $parent );
						if ( ! is_wp_error( $link ) ) {
							$items[] = array(
								'label' => $parent->name,
								'url'   => $link,
							);
						}
					}
				}
			}
		}

		return $items;
	}

	/**
	 * The unlinked current item.
	 *
	 * @param array $s Settings.
	 * @return array
	 */
	private static function breadcrumb_current_item( $s ) {
		$label = '';
		if ( is_singular() ) {
			$label = get_the_title( get_queried_object_id() );
		} elseif ( is_category() || is_tag() || is_tax() ) {
			$label = single_term_title( '', false );
			if ( '' === $label ) {
				$term = get_queried_object();
				if ( $term instanceof WP_Term ) {
					$label = $term->name;
				}
			}
		} elseif ( is_post_type_archive() ) {
			$type = get_queried_object();
			if ( $type instanceof WP_Post_Type && isset( $type->labels->name ) ) {
				$label = $type->labels->name;
			}
			if ( '' === $label ) {
				$type = get_post_type_object( get_post_type() );
				if ( $type && isset( $type->labels->name ) ) {
					$label = $type->labels->name;
				}
			}
		} elseif ( is_author() ) {
			$label = get_the_author_meta( 'display_name', get_queried_object_id() );
		} elseif ( is_search() ) {
			/* translators: %s: search query. */
			$label = sprintf( __( 'Search: %s', 'ajs-builder' ), get_search_query() );
		} elseif ( is_404() ) {
			$label = __( 'Page not found', 'ajs-builder' );
		} elseif ( is_home() && ! is_front_page() ) {
			$label = __( 'Blog', 'ajs-builder' );
		} elseif ( is_date() ) {
			$label = __( 'Archive', 'ajs-builder' );
		}

		$override = trim( (string) ajs_builder_get( $s, 'current_label', '' ) );
		if ( '' !== $override ) {
			$label = $override;
		}
		if ( '' === $label ) {
			$label = __( 'Current page', 'ajs-builder' );
		}

		return array(
			'label'   => $label,
			'url'     => self::breadcrumb_current_url(),
			'current' => true,
		);
	}

	/**
	 * URL of the current view, used for breadcrumb schema markup.
	 *
	 * @return string
	 */
	private static function breadcrumb_current_url() {
		if ( is_singular() ) {
			$url = get_permalink( get_queried_object_id() );
			return $url ? $url : home_url( '/' );
		}
		global $wp;
		if ( isset( $wp->request ) && '' !== $wp->request ) {
			return home_url( '/' . ltrim( $wp->request, '/' ) );
		}
		return home_url( '/' );
	}

	/**
	 * Remove empty and repeated crumbs and keep only one current item.
	 *
	 * @param array $items Trail items.
	 * @return array
	 */
	private static function breadcrumb_clean_items( $items ) {
		$out = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || empty( $item['label'] ) ) {
				continue;
			}
			$item['url']     = isset( $item['url'] ) ? (string) $item['url'] : '';
			$item['current'] = ! empty( $item['current'] );
			$previous        = $out ? $out[ count( $out ) - 1 ] : array();
			if ( $previous && $previous['label'] === $item['label'] && $previous['url'] === $item['url'] ) {
				continue;
			}
			$out[] = $item;
		}
		if ( $out ) {
			$last = count( $out ) - 1;
			foreach ( $out as $i => $item ) {
				$out[ $i ]['current'] = ( $i === $last && $item['current'] );
			}
		}
		return array_values( $out );
	}

	/**
	 * Navigation menu module.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_nav( $s ) {
		$menu  = ajs_builder_get( $s, 'menu', '' );
		$extra = $menu ? array( 'menu' => $menu ) : array();
		return self::nav_wrap( $s, self::nav_list( $extra ) );
	}

	/**
	 * WordPress default navigation module.
	 *
	 * Renders the menu WordPress itself resolves for the site: the Primary
	 * theme location, then any other assigned location, then the first menu.
	 * When the site has no menus at all the published pages are listed, which
	 * is what WordPress does by default.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_wp_navigation( $s ) {
		return self::nav_wrap( $s, self::nav_list() );
	}

	/**
	 * Arguments for the default WordPress menu.
	 *
	 * @return array
	 */
	private static function default_nav_args() {
		if ( function_exists( 'has_nav_menu' ) && has_nav_menu( 'primary' ) ) {
			return array( 'theme_location' => 'primary' );
		}
		$locations = function_exists( 'get_nav_menu_locations' ) ? (array) get_nav_menu_locations() : array();
		foreach ( $locations as $location => $term_id ) {
			if ( $term_id && has_nav_menu( $location ) ) {
				return array( 'theme_location' => $location );
			}
		}
		$menus = wp_get_nav_menus();
		if ( ! empty( $menus ) && isset( $menus[0] ) ) {
			return array( 'menu' => $menus[0]->slug );
		}
		return array();
	}

	/**
	 * Build the <ul> markup for a navigation module.
	 *
	 * @param array $extra Extra wp_nav_menu() arguments that win over defaults.
	 * @return string
	 */
	private static function nav_list( $extra = array() ) {
		$args = array_merge(
			array(
				'echo'        => false,
				'container'   => false,
				'menu_class'  => 'ajs-w-nav__list',
				'fallback_cb' => false,
				'depth'       => 3,
			),
			self::default_nav_args(),
			$extra
		);

		$html = wp_nav_menu( $args );
		if ( $html ) {
			return $html;
		}

		return self::nav_pages_list();
	}

	/**
	 * Fallback navigation built from published pages (WordPress default).
	 *
	 * @return string
	 */
	private static function nav_pages_list() {
		$items = '';
		if ( function_exists( 'wp_list_pages' ) ) {
			$items = wp_list_pages(
				array(
					'title_li' => '',
					'echo'     => false,
					'depth'    => 3,
				)
			);
			$items = is_string( $items ) ? trim( $items ) : '';
		}

		$home = '<li class="menu-item"><a href="' . esc_url( home_url( '/' ) ) . '">' . esc_html__( 'Home', 'ajs-builder' ) . '</a></li>';
		// Do not duplicate the front page when it is itself a page.
		if ( '' !== $items && false !== strpos( $items, 'href="' . esc_url( home_url( '/' ) ) . '"' ) ) {
			$home = '';
		}
		$items = str_replace( array( "class='children'", 'class="children"' ), 'class="sub-menu"', $items );
		return '<ul class="ajs-w-nav__list">' . $home . $items . '</ul>';
	}

	/**
	 * Navigation wrapper shared by the Navigation and WordPress Navigation
	 * modules: validates layout/alignment, applies the gap/colour variables
	 * and renders the mobile toggle.
	 *
	 * @param array  $s    Settings.
	 * @param string $html Inner <ul> markup.
	 * @return string
	 */
	private static function nav_wrap( $s, $html ) {
		$layout  = ajs_builder_get( $s, 'layout', 'horizontal' );
		$submenu = ajs_builder_get( $s, 'submenu', 'dropdown' );
		$align   = ajs_builder_get( $s, 'align', 'left' );
		$gap     = max( 0, (int) ajs_builder_get( $s, 'gap', 26 ) );
		$color   = ajs_builder_get( $s, 'color', '' );
		$hover   = ajs_builder_get( $s, 'hover_color', 'var(--ajs-primary)' );

		if ( ! in_array( $layout, array( 'horizontal', 'vertical' ), true ) ) {
			$layout = 'horizontal';
		}
		if ( ! in_array( $submenu, array( 'dropdown', 'inline' ), true ) ) {
			$submenu = 'dropdown';
		}
		if ( ! in_array( $align, array( 'left', 'center', 'right' ), true ) ) {
			$align = 'left';
		}

		// When the menu collapses into a button. Older vertical menus (usually
		// footer links) never collapsed, so they keep that unless set.
		$bp = isset( $s['breakpoint'] ) ? $s['breakpoint'] : ( 'vertical' === $layout ? 'never' : 'tablet' );
		if ( ! in_array( $bp, array( 'tablet', 'mobile', 'never' ), true ) ) {
			$bp = 'tablet';
		}
		$mega = ajs_builder_get( $s, 'mega', 'all' );
		if ( ! in_array( $mega, array( 'off', 'all', 'class' ), true ) ) {
			$mega = 'all';
		}
		$mobile = 'dropdown' === ajs_builder_get( $s, 'mobile_style', 'drawer' ) ? 'dropdown' : 'drawer';
		$side   = 'left' === ajs_builder_get( $s, 'drawer_side', 'right' ) ? 'left' : 'right';
		$label  = trim( (string) ajs_builder_get( $s, 'toggle_label', '' ) );
		$label  = '' !== $label ? $label : __( 'Menu', 'ajs-builder' );

		$rules = array( '--ajs-nav-gap' => $gap . 'px', '--ajs-nav-hover' => $hover );
		if ( $color ) {
			$rules['color'] = $color;
		}
		foreach ( array( 'dropdown_bg' => '--ajs-nav-dd-bg', 'dropdown_color' => '--ajs-nav-dd-color', 'mobile_bg' => '--ajs-nav-m-bg', 'mobile_color' => '--ajs-nav-m-color' ) as $key => $var ) {
			$val = ajs_builder_get( $s, $key, '' );
			if ( $val ) {
				$rules[ $var ] = $val;
			}
		}

		$cls = 'ajs-w-nav ajs-w-nav--' . $layout . ' ajs-w-nav--' . $submenu . ' ajs-align-' . $align
			. ' ajs-w-nav--bp-' . $bp . ' ajs-w-nav--m-' . $mobile . ' ajs-w-nav--drawer-' . $side;
		if ( 'icon' === ajs_builder_get( $s, 'toggle_style', 'pill' ) ) {
			$cls .= ' ajs-w-nav--toggle-icon';
		}
		if ( 'off' !== $mega ) {
			$cls  .= ' ajs-w-nav--mega-' . $mega;
			$cols  = ajs_builder_get( $s, 'mega_columns', 'auto' );
			$width = (int) ajs_builder_get( $s, 'mega_width', 0 );
			if ( is_numeric( $cols ) && (int) $cols >= 2 && (int) $cols <= 6 ) {
				$cls .= ' ajs-w-nav--mega-cols';
				$rules['--ajs-mega-cols'] = (int) $cols;
			}
			if ( $width > 0 ) {
				$cls .= ' ajs-w-nav--mega-fixed';
				$rules['--ajs-mega-w'] = $width . 'px';
			}
		}

		$id = function_exists( 'wp_unique_id' ) ? wp_unique_id( 'ajs-nav-' ) : 'ajs-nav-' . wp_rand();

		$toggle = '';
		$head   = '';
		$after  = '';
		if ( 'never' !== $bp ) {
			$toggle = '<button type="button" class="ajs-w-nav__toggle" aria-expanded="false" aria-controls="' . esc_attr( $id ) . '">' . Ajs_Builder_Icons::svg( 'menu' ) . '<span>' . esc_html( $label ) . '</span></button>';
			$head   = '<div class="ajs-w-nav__panel-head"><span class="ajs-w-nav__panel-title">' . esc_html( $label ) . '</span>'
				. '<button type="button" class="ajs-w-nav__close" aria-label="' . esc_attr__( 'Close menu', 'ajs-builder' ) . '">' . Ajs_Builder_Icons::svg( 'close' ) . '</button></div>';
			$after  = '<div class="ajs-w-nav__backdrop" aria-hidden="true"></div>';
		}

		return '<nav class="' . esc_attr( $cls ) . '" aria-label="' . esc_attr( $label ) . '" data-sub-label="' . esc_attr__( 'Show sub-menu', 'ajs-builder' ) . '"' . ajs_builder_style( $rules ) . '>'
			. $toggle
			. '<div class="ajs-w-nav__panel" id="' . esc_attr( $id ) . '">' . $head . $html . '</div>'
			. $after
			. '</nav>';
	}

	/**
	 * Search module.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_search( $s ) {
		$placeholder   = ajs_builder_get( $s, 'placeholder', __( 'Search products…', 'ajs-builder' ) );
		$mode          = ajs_builder_get( $s, 'mode', 'inline' );
		$size          = ajs_builder_get( $s, 'size', 'md' );
		$align         = ajs_builder_get( $s, 'align', 'left' );
		$products_only = ajs_builder_get( $s, 'products_only', true );
		$color         = ajs_builder_get( $s, 'color', '' );

		$pt = ( $products_only && class_exists( 'WooCommerce' ) ) ? '<input type="hidden" name="post_type" value="product" />' : '';

		$field = '<input type="search" name="s" class="ajs-w-search__input" placeholder="' . esc_attr( $placeholder ) . '" value="' . esc_attr( get_search_query() ) . '" aria-label="' . esc_attr__( 'Search', 'ajs-builder' ) . '" />'
			. $pt
			. '<button type="submit" class="ajs-w-search__btn" aria-label="' . esc_attr__( 'Submit search', 'ajs-builder' ) . '">' . Ajs_Builder_Icons::svg( 'search' ) . '</button>';

		$rules = array();
		if ( $color ) {
			$rules['color'] = $color;
		}

		if ( 'icon' === $mode ) {
			$inner = '<button type="button" class="ajs-w-search__toggle" data-ajs-search-toggle aria-expanded="false" aria-label="' . esc_attr__( 'Open search', 'ajs-builder' ) . '">' . Ajs_Builder_Icons::svg( 'search' ) . '</button>'
				. '<form class="ajs-w-search__panel" role="search" method="get" action="' . esc_url( home_url( '/' ) ) . '">' . $field . '</form>';
			return '<div class="ajs-w-search ajs-w-search--icon ajs-w-search--' . esc_attr( $size ) . ' ajs-align-' . esc_attr( $align ) . '"' . ajs_builder_style( $rules ) . '>' . $inner . '</div>';
		}

		return '<div class="ajs-w-search ajs-w-search--inline ajs-w-search--' . esc_attr( $size ) . ' ajs-align-' . esc_attr( $align ) . '"' . ajs_builder_style( $rules ) . '>'
			. '<form role="search" method="get" class="ajs-w-search__form" action="' . esc_url( home_url( '/' ) ) . '">' . $field . '</form>'
			. '</div>';
	}

	/**
	 * Cart module.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_cart( $s ) {
		$layout     = ajs_builder_get( $s, 'layout', 'icon' );
		$label      = ajs_builder_get( $s, 'label', __( 'Cart', 'ajs-builder' ) );
		$show_count = ajs_builder_get( $s, 'show_count', true );
		$show_price = ajs_builder_get( $s, 'show_price', false );
		$align      = ajs_builder_get( $s, 'align', 'left' );
		$color      = ajs_builder_get( $s, 'color', '' );

		$has_woo = class_exists( 'WooCommerce' ) && function_exists( 'WC' ) && WC() && WC()->cart;

		$url = function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : '';
		if ( ! $url ) {
			$url = home_url( '/' );
		}

		$count = $has_woo ? (int) WC()->cart->get_cart_contents_count() : 0;
		$total = $has_woo ? WC()->cart->get_cart_subtotal() : '';

		$badge = $show_count ? '<span class="ajs-w-cart__count">' . $count . '</span>' : '';

		$rules = array();
		if ( $color ) {
			$rules['color'] = $color;
		}

		$link = '<a class="ajs-w-cart__link" href="' . esc_url( $url ) . '"' . ajs_builder_style( $rules ) . '>';
		$price = ( $show_price && $total ) ? '<span class="ajs-w-cart__price">' . wp_kses_post( $total ) . '</span>' : '';

		if ( 'inline' === $layout ) {
			$inner = $link . '<span class="ajs-w-cart__ic">' . Ajs_Builder_Icons::svg( 'cart' ) . $badge . '</span>'
				. '<span class="ajs-w-cart__label">' . esc_html( $label ) . '</span>'
				. $price . '</a>';
		} elseif ( 'stacked' === $layout ) {
			$inner = $link . '<span class="ajs-w-cart__top">' . Ajs_Builder_Icons::svg( 'cart' ) . $badge . '</span>'
				. '<span class="ajs-w-cart__label">' . esc_html( $label ) . '</span>'
				. $price . '</a>';
		} else {
			$inner = $link . '<span class="ajs-w-cart__ic">' . Ajs_Builder_Icons::svg( 'cart' ) . $badge . '</span>' . $price . '</a>';
		}

		return '<div class="ajs-w-cart ajs-w-cart--' . esc_attr( $layout ) . ' ajs-align-' . esc_attr( $align ) . '">' . $inner . '</div>';
	}

	/**
	 * My Account module.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_account( $s ) {
		$layout     = ajs_builder_get( $s, 'layout', 'icon' );
		$logged_in  = ajs_builder_get( $s, 'logged_in', __( 'My Account', 'ajs-builder' ) );
		$logged_out = ajs_builder_get( $s, 'logged_out', __( 'Login / Register', 'ajs-builder' ) );
		$align      = ajs_builder_get( $s, 'align', 'left' );
		$color      = ajs_builder_get( $s, 'color', '' );
		$hover      = ajs_builder_get( $s, 'hover_color', 'var(--ajs-primary)' );

		$url = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : '';
		if ( ! $url ) {
			$url = is_user_logged_in() ? admin_url( 'profile.php' ) : wp_login_url();
		}

		$rules = array( '--ajs-acc-hover' => $hover );
		if ( $color ) {
			$rules['color'] = $color;
		}

		$label = is_user_logged_in() ? $logged_in : $logged_out;

		return '<div class="ajs-w-account ajs-w-account--' . esc_attr( $layout ) . ' ajs-align-' . esc_attr( $align ) . '">'
			. '<a class="ajs-w-account__link" href="' . esc_url( $url ) . '"' . ajs_builder_style( $rules ) . '>'
			. '<span class="ajs-w-account__ic">' . Ajs_Builder_Icons::svg( 'user' ) . '</span>'
			. ( 'inline' === $layout ? '<span class="ajs-w-account__label">' . esc_html( $label ) . '</span>' : '' )
			. '</a></div>';
	}

	/**
	 * Compare module.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_compare( $s ) {
		$link       = ajs_builder_get( $s, 'link', '' );
		$label      = ajs_builder_get( $s, 'label', __( 'Compare', 'ajs-builder' ) );
		$layout     = ajs_builder_get( $s, 'layout', 'icon' );
		$show_count = ajs_builder_get( $s, 'show_count', true );
		$align      = ajs_builder_get( $s, 'align', 'left' );
		$color      = ajs_builder_get( $s, 'color', '' );
		$hover      = ajs_builder_get( $s, 'hover_color', 'var(--ajs-primary)' );

		if ( ! $link ) {
			$compare = get_page_by_path( 'compare' );
			$link    = $compare ? get_permalink( $compare ) : '';
		}
		if ( ! $link ) {
			$link = home_url( '/' );
		}

		$count = 0;
		if ( $show_count && isset( $_COOKIE['ajs_compare'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification
			$ids   = array_filter( array_map( 'absint', explode( ',', (string) wp_unslash( $_COOKIE['ajs_compare'] ) ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification
			$count = count( $ids );
		}
		$badge = $show_count ? '<span class="ajs-w-compare__count">' . $count . '</span>' : '';

		$rules = array( '--ajs-cmp-hover' => $hover );
		if ( $color ) {
			$rules['color'] = $color;
		}

		return '<div class="ajs-w-compare ajs-w-compare--' . esc_attr( $layout ) . ' ajs-align-' . esc_attr( $align ) . '">'
			. '<a class="ajs-w-compare__link" href="' . esc_url( $link ) . '"' . ajs_builder_style( $rules ) . '>'
			. '<span class="ajs-w-compare__ic">' . Ajs_Builder_Icons::svg( 'compare' ) . $badge . '</span>'
			. ( 'inline' === $layout ? '<span class="ajs-w-compare__label">' . esc_html( $label ) . '</span>' : '' )
			. '</a></div>';
	}

	/* =====================================================================
	 * Google Map
	 * ===================================================================== */

	/**
	 * Google Map embed (no API key required).
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_google_map( $s ) {
		$address   = trim( (string) ajs_builder_get( $s, 'address', '' ) );
		$title     = ajs_builder_get( $s, 'title', __( 'Our location', 'ajs-builder' ) );
		$zoom      = max( 1, min( 21, (int) ajs_builder_get( $s, 'zoom', 14 ) ) );
		$map_type  = ajs_builder_get( $s, 'map_type', 'roadmap' );
		$height    = max( 80, (int) ajs_builder_get( $s, 'height', 400 ) );
		$radius    = (int) ajs_builder_get( $s, 'radius', 12 );
		$grayscale = ajs_builder_get( $s, 'grayscale', false );

		$types = array( 'roadmap' => 'm', 'satellite' => 'k', 'hybrid' => 'h', 'terrain' => 'p' );
		$t     = isset( $types[ $map_type ] ) ? $types[ $map_type ] : 'm';

		$rules = array(
			'height'        => $height . 'px',
			'border-radius' => $radius . 'px',
		);
		if ( $grayscale ) {
			$rules['filter'] = 'grayscale(1) contrast(1.05)';
		}

		if ( '' === $address ) {
			return '<div class="ajs-w-gmap ajs-w-gmap--empty"' . ajs_builder_style( $rules ) . '>'
				. '<span class="ajs-w-gmap__ph">' . Ajs_Builder_Icons::svg( 'map-pin' ) . '<em>' . esc_html__( 'Enter an address to show the map', 'ajs-builder' ) . '</em></span></div>';
		}

		if ( preg_match( '#^https?://#i', $address ) ) {
			$src = $address;
		} else {
			$src = 'https://www.google.com/maps?q=' . rawurlencode( $address ) . '&z=' . $zoom . '&t=' . $t . '&output=embed';
		}

		return '<div class="ajs-w-gmap"' . ajs_builder_style( $rules ) . '>'
			. '<iframe class="ajs-w-gmap__frame" src="' . esc_url( $src ) . '" title="' . esc_attr( $title ) . '" loading="lazy" referrerpolicy="no-referrer-when-downgrade" allowfullscreen></iframe>'
			. '</div>';
	}

	/* =====================================================================
	 * Posts / Loop Carousel (shared query + card)
	 * ===================================================================== */

	/**
	 * Resolve the taxonomy used by a category/tag source for a post type.
	 *
	 * @param string $post_type Post type.
	 * @param string $source    category|tag.
	 * @return string
	 */
	private static function source_taxonomy( $post_type, $source ) {
		$preferred = ( 'tag' === $source ) ? array( 'post_tag', 'product_tag' ) : array( 'category', 'product_cat' );
		foreach ( $preferred as $tax ) {
			if ( taxonomy_exists( $tax ) && is_object_in_taxonomy( $post_type, $tax ) ) {
				return $tax;
			}
		}
		$taxes = get_object_taxonomies( $post_type );
		return $taxes ? $taxes[0] : '';
	}

	/**
	 * Build a WP_Query from a Posts / Loop Carousel settings array.
	 *
	 * @param array  $s            Settings.
	 * @param string $default_type Default post type.
	 * @return WP_Query
	 */
	private static function post_query( $s, $default_type = 'post' ) {
		$post_type = ajs_builder_get( $s, 'post_type', $default_type );
		if ( ! post_type_exists( $post_type ) ) {
			$post_type = $default_type;
		}

		$source  = ajs_builder_get( $s, 'source', 'latest' );
		$limit   = max( 1, (int) ajs_builder_get( $s, 'limit', 6 ) );
		$orderby = ajs_builder_get( $s, 'orderby', 'date' );
		$order   = strtoupper( (string) ajs_builder_get( $s, 'order', 'DESC' ) );
		$order   = ( 'ASC' === $order ) ? 'ASC' : 'DESC';

		$allowed = array( 'date', 'title', 'menu_order', 'comment_count', 'rand', 'ID', 'modified' );
		if ( ! in_array( $orderby, $allowed, true ) ) {
			$orderby = 'date';
		}

		$args = array(
			'post_type'           => $post_type,
			'post_status'         => 'publish',
			'posts_per_page'      => $limit,
			'orderby'             => $orderby,
			'order'               => $order,
			'ignore_sticky_posts' => true,
			'no_found_rows'       => true,
		);

		if ( 'ids' === $source ) {
			$ids = array_filter( array_map( 'absint', explode( ',', (string) ajs_builder_get( $s, 'ids', '' ) ) ) );
			if ( $ids ) {
				$args['post__in'] = $ids;
				$args['orderby']  = 'post__in';
			}
		} elseif ( 'category' === $source || 'tag' === $source ) {
			$key   = ( 'tag' === $source ) ? 'tag' : 'category';
			$slugs = array_filter( array_map( 'trim', explode( ',', (string) ajs_builder_get( $s, $key, '' ) ) ) );
			$tax   = $slugs ? self::source_taxonomy( $post_type, $source ) : '';
			if ( $tax ) {
				$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					array(
						'taxonomy' => $tax,
						'field'    => 'slug',
						'terms'    => $slugs,
					),
				);
			}
		}

		return new WP_Query( $args );
	}

	/**
	 * Render one post card shared by the Posts and Loop Carousel modules.
	 *
	 * @param int    $post_id Post id.
	 * @param array  $s       Settings.
	 * @param string $layout  Layout override.
	 * @return string
	 */
	private static function post_card( $post_id, $s, $layout = '' ) {
		$layout    = $layout ? $layout : ajs_builder_get( $s, 'layout', 'grid' );
		$ratio     = ajs_builder_get( $s, 'image_ratio', '16:9' );
		$permalink = get_permalink( $post_id );
		$title     = get_the_title( $post_id );

		$title_color = ajs_builder_get( $s, 'title_color', '' );
		$text_color  = ajs_builder_get( $s, 'text_color', '' );
		$meta_color  = ajs_builder_get( $s, 'meta_color', '' );

		$media = '';
		if ( ajs_builder_get( $s, 'show_image', true ) && 'minimal' !== $layout ) {
			$ar = esc_attr( str_replace( ':', ' / ', $ratio ) );
			$img = get_the_post_thumbnail( $post_id, 'large', array( 'class' => 'ajs-post__img', 'loading' => 'lazy', 'decoding' => 'async' ) );
			if ( $img ) {
				$media = '<a class="ajs-post__media" href="' . esc_url( $permalink ) . '" style="aspect-ratio:' . $ar . '">' . $img . '</a>';
			} else {
				$media = '<a class="ajs-post__media ajs-post__media--ph" href="' . esc_url( $permalink ) . '" style="aspect-ratio:' . $ar . '">' . Ajs_Builder_Icons::svg( 'grid' ) . '</a>';
			}
		}

		$bits = array();
		if ( ajs_builder_get( $s, 'show_category', true ) ) {
			$cats = get_the_category_list( ' / ', '', $post_id );
			if ( ! $cats ) {
				$terms = get_the_terms( $post_id, self::source_taxonomy( get_post_type( $post_id ), 'category' ) );
				if ( $terms && ! is_wp_error( $terms ) ) {
					$links = array();
					foreach ( $terms as $term ) {
						$tlink = get_term_link( $term );
						if ( is_wp_error( $tlink ) ) {
							continue;
						}
						$links[] = '<a href="' . esc_url( $tlink ) . '">' . esc_html( $term->name ) . '</a>';
					}
					$cats = implode( ' / ', $links );
				}
			}
			if ( $cats ) {
				$bits[] = '<span class="ajs-post__cat">' . wp_kses_post( $cats ) . '</span>';
			}
		}
		if ( ajs_builder_get( $s, 'show_date', true ) ) {
			$bits[] = '<span class="ajs-post__date">' . esc_html( get_the_date( '', $post_id ) ) . '</span>';
		}
		if ( ajs_builder_get( $s, 'show_author', false ) ) {
			$bits[] = '<span class="ajs-post__author">' . esc_html( get_the_author_meta( 'display_name', (int) get_post_field( 'post_author', $post_id ) ) ) . '</span>';
		}
		if ( ajs_builder_get( $s, 'show_comments', false ) ) {
			$count  = (int) get_comments_number( $post_id );
			$bits[] = '<span class="ajs-post__comments">' . esc_html( sprintf( /* translators: %s: comment count. */ _n( '%s comment', '%s comments', $count, 'ajs-builder' ), number_format_i18n( $count ) ) ) . '</span>';
		}

		$meta = '';
		if ( $bits ) {
			$meta = '<div class="ajs-post__meta"' . ajs_builder_style( array( 'color' => $meta_color ) ) . '>'
				. implode( '<span class="ajs-post__sep" aria-hidden="true">·</span>', $bits ) . '</div>';
		}

		$excerpt = '';
		if ( ajs_builder_get( $s, 'show_excerpt', true ) ) {
			$len  = max( 3, (int) ajs_builder_get( $s, 'excerpt_length', 18 ) );
			$text = get_the_excerpt( $post_id );
			if ( '' === trim( (string) $text ) ) {
				$text = wp_strip_all_tags( (string) get_post_field( 'post_content', $post_id ) );
			}
			$excerpt = '<p class="ajs-post__excerpt"' . ajs_builder_style( array( 'color' => $text_color ) ) . '>' . esc_html( wp_trim_words( $text, $len, '…' ) ) . '</p>';
		}

		$readmore = ajs_builder_get( $s, 'readmore', '' );
		$more     = $readmore
			? '<a class="ajs-post__more" href="' . esc_url( $permalink ) . '">' . esc_html( $readmore ) . Ajs_Builder_Icons::svg( 'arrow-right' ) . '</a>'
			: '';

		$title_html = '<h3 class="ajs-post__title"' . ajs_builder_style( array( 'color' => $title_color ) ) . '><a href="' . esc_url( $permalink ) . '">' . esc_html( $title ) . '</a></h3>';

		$body = '<div class="ajs-post__body">' . $meta . $title_html . $excerpt . $more . '</div>';

		$style = array();
		$bg    = ajs_builder_get( $s, 'card_bg', '' );
		if ( $bg ) {
			$style['background-color'] = $bg;
		}
		if ( ajs_builder_get( $s, 'card_border', false ) ) {
			$style['border'] = '1px solid #e5e7eb';
		}

		return '<article class="ajs-post ajs-post--' . esc_attr( $layout ) . '"' . ajs_builder_style( $style ) . '>' . $media . $body . '</article>';
	}

	/**
	 * Posts module — grid, list, overlay and minimal layouts.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_posts( $s ) {
		$q = self::post_query( $s, 'post' );
		if ( ! $q->have_posts() ) {
			return '<div class="ajs-w-notice">' . esc_html__( 'No posts found.', 'ajs-builder' ) . '</div>';
		}

		$layout  = ajs_builder_get( $s, 'layout', 'grid' );
		$columns = max( 1, min( 4, (int) ajs_builder_get( $s, 'columns', 3 ) ) );
		$gap     = max( 0, (int) ajs_builder_get( $s, 'gap', 24 ) );
		$radius  = (int) ajs_builder_get( $s, 'radius', 12 );
		$align   = ajs_builder_get( $s, 'align', 'left' );

		$out = '';
		while ( $q->have_posts() ) {
			$q->the_post();
			$out .= self::post_card( get_the_ID(), $s, $layout );
		}
		wp_reset_postdata();

		return '<div class="ajs-w-posts ajs-w-posts--' . esc_attr( $layout ) . ' ajs-w-posts--c' . $columns . ' ajs-align-' . esc_attr( $align ) . '"'
			. ajs_builder_style( array( '--ajs-posts-gap' => $gap . 'px', '--ajs-posts-radius' => $radius . 'px' ) ) . '>' . $out . '</div>';
	}

	/**
	 * Loop Carousel module — a scroll-snapping carousel of post cards.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_loop_carousel( $s ) {
		$q = self::post_query( $s, 'post' );
		if ( ! $q->have_posts() ) {
			return '<div class="ajs-w-notice">' . esc_html__( 'No items found.', 'ajs-builder' ) . '</div>';
		}

		$desktop  = max( 1, min( 6, (int) ajs_builder_get( $s, 'slides', 3 ) ) );
		$tablet   = max( 1, min( 6, (int) ajs_builder_get( $s, 'slides_tablet', 2 ) ) );
		$mobile   = max( 1, min( 6, (int) ajs_builder_get( $s, 'slides_mobile', 1 ) ) );
		$gap      = max( 0, (int) ajs_builder_get( $s, 'gap', 20 ) );
		$autoplay = ajs_builder_get( $s, 'autoplay', true );
		$speed    = max( 1000, (int) ajs_builder_get( $s, 'speed', 4000 ) );
		$loop     = ajs_builder_get( $s, 'loop', true );
		$pause    = ajs_builder_get( $s, 'pause', true );
		$arrows   = ajs_builder_get( $s, 'arrows', true );
		$dots     = ajs_builder_get( $s, 'dots', true );
		$align    = ajs_builder_get( $s, 'align', 'left' );

		$count = 0;
		$items = '';
		while ( $q->have_posts() ) {
			$q->the_post();
			$items .= '<div class="ajs-loop__item">' . self::post_card( get_the_ID(), $s, 'grid' ) . '</div>';
			$count++;
		}
		wp_reset_postdata();

		$nav = '';
		if ( $arrows && $count > 1 ) {
			$nav = '<button type="button" class="ajs-loop__nav ajs-loop__nav--prev" aria-label="' . esc_attr__( 'Previous', 'ajs-builder' ) . '">' . Ajs_Builder_Icons::svg( 'arrow-right' ) . '</button>'
				. '<button type="button" class="ajs-loop__nav ajs-loop__nav--next" aria-label="' . esc_attr__( 'Next', 'ajs-builder' ) . '">' . Ajs_Builder_Icons::svg( 'arrow-right' ) . '</button>';
		}

		$dots_html = '';
		if ( $dots && $count > 1 ) {
			$d = '';
			for ( $i = 0; $i < $count; $i++ ) {
				$d .= '<button type="button" class="ajs-loop__dot' . ( 0 === $i ? ' is-active' : '' ) . '" data-index="' . $i . '" aria-label="' . esc_attr( sprintf( /* translators: %d: item number. */ __( 'Go to item %d', 'ajs-builder' ), $i + 1 ) ) . '"></button>';
			}
			$dots_html = '<div class="ajs-loop__dots">' . $d . '</div>';
		}

		$rules = array(
			'--ajs-loop-cols'        => $desktop,
			'--ajs-loop-cols-tablet' => $tablet,
			'--ajs-loop-cols-mobile' => $mobile,
			'--ajs-loop-gap'         => $gap . 'px',
			'--ajs-posts-radius'      => (int) ajs_builder_get( $s, 'radius', 12 ) . 'px',
		);

		return '<div class="ajs-w-loop ajs-align-' . esc_attr( $align ) . '" data-loop data-autoplay="' . ( $autoplay ? '1' : '0' ) . '" data-speed="' . esc_attr( $speed ) . '" data-loop-scroll="' . ( $loop ? '1' : '0' ) . '" data-pause="' . ( $pause ? '1' : '0' ) . '"' . ajs_builder_style( $rules ) . '>'
			. '<div class="ajs-loop__track">' . $items . '</div>'
			. $nav . $dots_html
			. '</div>';
	}

	/**
	 * Author Box module.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_author_box( $s ) {
		$source  = ajs_builder_get( $s, 'source', 'current' );
		$heading = ajs_builder_get( $s, 'heading', '' );
		$layout  = ajs_builder_get( $s, 'layout', 'left' );
		$align   = ajs_builder_get( $s, 'align', 'left' );
		$shape   = ajs_builder_get( $s, 'avatar_shape', 'circle' );
		$size    = max( 40, min( 200, (int) ajs_builder_get( $s, 'avatar_size', 96 ) ) );

		$name   = '';
		$role   = '';
		$bio    = '';
		$link   = '';
		$avatar = '';

		if ( 'current' === $source ) {
			$author_id = (int) get_post_field( 'post_author', get_the_ID() );
			if ( ! $author_id ) {
				$author_id = get_current_user_id();
			}
			if ( $author_id ) {
				$name   = (string) get_the_author_meta( 'display_name', $author_id );
				$bio    = (string) get_the_author_meta( 'description', $author_id );
				$link   = get_author_posts_url( $author_id );
				$avatar = (string) get_avatar_url( $author_id, array( 'size' => $size ) );
			}
		}

		if ( 'manual' === $source || ( '' === $name && '' === $role ) ) {
			if ( '' === $name ) {
				$name = ajs_builder_get( $s, 'name', '' );
			}
			$role = ajs_builder_get( $s, 'role', '' );
			if ( '' === $bio ) {
				$bio = ajs_builder_get( $s, 'bio', '' );
			}
			if ( '' === $link ) {
				$link = ajs_builder_get( $s, 'link', '' );
			}
			$manual_avatar = self::media_url( ajs_builder_get( $s, 'avatar', array() ) );
			if ( $manual_avatar ) {
				$avatar = $manual_avatar;
			}
		}

		if ( $avatar ) {
			$alt_ava = $name;
			$mid     = self::media_id( ajs_builder_get( $s, 'avatar', array() ) );
			if ( ! $mid && 'wordpress' === $source ) {
				$user_id = (int) ajs_builder_get( $s, 'user_id', 0 );
				if ( $user_id ) {
					$mid = (int) get_user_meta( $user_id, 'ajs_avatar', true );
					if ( ! $mid ) {
						$mid = (int) get_user_meta( $user_id, 'avatar', true );
					}
				}
			}
			if ( $mid ) {
				$alt_meta = get_post_meta( $mid, '_wp_attachment_image_alt', true );
				if ( '' !== $alt_meta ) {
					$alt_ava = $alt_meta;
				} else {
					$att = get_post( $mid );
					if ( $att && $att->post_title ) {
						$alt_ava = $att->post_title;
					}
				}
			}
			$ava_html = '<img class="ajs-authorbox__avatar ajs-authorbox__avatar--' . esc_attr( $shape ) . '" src="' . esc_url( $avatar ) . '" alt="' . esc_attr( $alt_ava ) . '" loading="lazy"'
				. ajs_builder_style( array( 'width' => $size . 'px', 'height' => $size . 'px' ) ) . '>';
		} else {
			$ava_html = '<span class="ajs-authorbox__avatar ajs-authorbox__avatar--' . esc_attr( $shape ) . ' ajs-authorbox__avatar--ph"' . ajs_builder_style( array( 'width' => $size . 'px', 'height' => $size . 'px' ) ) . '>' . Ajs_Builder_Icons::svg( 'user' ) . '</span>';
		}

		$name_html = '';
		if ( $name ) {
			$inner     = $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $name ) . '</a>' : esc_html( $name );
			$name_html = '<h3 class="ajs-authorbox__name"' . ajs_builder_style( array( 'color' => ajs_builder_get( $s, 'name_color', '' ) ) ) . '>' . $inner . '</h3>';
		}

		$social = '';
		if ( ajs_builder_get( $s, 'show_social', false ) ) {
			$items = ajs_builder_get( $s, 'social', array() );
			if ( is_array( $items ) && $items ) {
				$labels = Ajs_Builder_Icons::labels();
				$links  = '';
				foreach ( $items as $item ) {
					$icon  = isset( $item['icon'] ) ? $item['icon'] : 'globe';
					$url   = isset( $item['link'] ) ? $item['link'] : '';
					$label = isset( $labels[ $icon ] ) ? $labels[ $icon ] : $icon;
					$links .= '<a class="ajs-authorbox__social" href="' . esc_url( $url ? $url : '#' ) . '" aria-label="' . esc_attr( $label ) . '">' . Ajs_Builder_Icons::svg( $icon ) . '</a>';
				}
				$social = '<div class="ajs-authorbox__socials">' . $links . '</div>';
			}
		}

		$rules = array( 'border-radius' => (int) ajs_builder_get( $s, 'radius', 16 ) . 'px' );
		if ( ajs_builder_get( $s, 'bg_color', '' ) ) {
			$rules['background-color'] = ajs_builder_get( $s, 'bg_color', '' );
		}

		return '<div class="ajs-authorbox ajs-authorbox--' . esc_attr( $layout ) . ' ajs-align-' . esc_attr( $align ) . '"' . ajs_builder_style( $rules ) . '>'
			. '<div class="ajs-authorbox__avatar-wrap">' . $ava_html . '</div>'
			. '<div class="ajs-authorbox__body">'
			. ( $heading ? '<span class="ajs-authorbox__heading">' . esc_html( $heading ) . '</span>' : '' )
			. $name_html
			. ( $role ? '<span class="ajs-authorbox__role">' . esc_html( $role ) . '</span>' : '' )
			. ( $bio ? '<p class="ajs-authorbox__bio"' . ajs_builder_style( array( 'color' => ajs_builder_get( $s, 'text_color', '' ) ) ) . '>' . esc_html( $bio ) . '</p>' : '' )
			. $social
			. '</div></div>';
	}

	/* =====================================================================
	 * WordPress widgets (core) + Contact Form 7
	 *
	 * These modules render the output of a registered WordPress widget by
	 * calling its own widget() method, so any core (or plugin) widget keeps
	 * working with its native markup.
	 * ===================================================================== */

	/**
	 * Find a registered widget instance by its id_base.
	 *
	 * @param string $id_base Widget id base (e.g. "archives").
	 * @return WP_Widget|null
	 */
	private static function find_wp_widget( $id_base ) {
		global $wp_widget_factory;
		if ( empty( $wp_widget_factory ) || empty( $wp_widget_factory->widgets ) ) {
			return null;
		}
		foreach ( $wp_widget_factory->widgets as $widget ) {
			if ( is_object( $widget ) && isset( $widget->id_base ) && $widget->id_base === $id_base ) {
				return $widget;
			}
		}
		return null;
	}

	/**
	 * Render a registered WordPress widget.
	 *
	 * @param string $id_base Widget id base.
	 * @param array  $instance Instance settings.
	 * @param string $label   Human readable label for notices.
	 * @return string
	 */
	private static function render_wp_widget( $id_base, $instance, $label = '' ) {
		$widget = self::find_wp_widget( $id_base );
		if ( ! $widget ) {
			if ( '' === $label ) {
				$label = $id_base;
			}
			return '<div class="ajs-w-notice">' . sprintf( /* translators: %s: widget name. */ esc_html__( 'The %s widget is not available.', 'ajs-builder' ), esc_html( $label ) ) . '</div>';
		}

		$instance = is_array( $instance ) ? $instance : array();

		$args = array(
			'name'          => __( 'Sidebar', 'ajs-builder' ),
			'id'            => 'ajs-builder',
			'description'   => '',
			'class'         => '',
			'before_widget' => '<div class="ajs-w-widget ajs-w-widget--' . esc_attr( $id_base ) . '">',
			'after_widget'  => '</div>',
			'before_title'  => '<h2 class="ajs-w-widget__title">',
			'after_title'   => '</h2>',
			'widget_id'     => 'ajs-w-' . $id_base,
			'widget_name'   => isset( $widget->name ) ? $widget->name : $id_base,
		);

		$had_post      = array_key_exists( 'post', $GLOBALS );
		$previous_post = $had_post ? $GLOBALS['post'] : null;

		ob_start();
		try {
			$widget->widget( $args, $instance );
		} catch ( \Throwable $e ) {
			// Never let a single widget break the whole page.
			if ( ob_get_level() > 0 ) {
				ob_end_clean();
			}
			return '<div class="ajs-w-notice">' . esc_html__( 'This widget could not be displayed.', 'ajs-builder' ) . '</div>';
		}
		$html = ob_get_clean();

		if ( $had_post ) {
			$GLOBALS['post'] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the post the shortcode/widget may have changed.
		} elseif ( isset( $GLOBALS['post'] ) ) {
			unset( $GLOBALS['post'] );
		}

		if ( '' === trim( (string) $html ) ) {
			return '';
		}

		return $html;
	}

	/**
	 * Archives widget.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_wp_archives( $s ) {
		return self::render_wp_widget(
			'archives',
			array(
				'title'    => ajs_builder_get( $s, 'title', '' ),
				'dropdown' => ajs_builder_get( $s, 'dropdown', false ) ? 1 : 0,
				'count'    => ajs_builder_get( $s, 'count', false ) ? 1 : 0,
			),
			__( 'Archives', 'ajs-builder' )
		);
	}

	/**
	 * Calendar widget.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_wp_calendar( $s ) {
		return self::render_wp_widget(
			'calendar',
			array( 'title' => ajs_builder_get( $s, 'title', '' ) ),
			__( 'Calendar', 'ajs-builder' )
		);
	}

	/**
	 * Categories widget.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_wp_categories( $s ) {
		return self::render_wp_widget(
			'categories',
			array(
				'title'        => ajs_builder_get( $s, 'title', '' ),
				'dropdown'     => ajs_builder_get( $s, 'dropdown', false ) ? 1 : 0,
				'count'        => ajs_builder_get( $s, 'count', false ) ? 1 : 0,
				'hierarchical' => ajs_builder_get( $s, 'hierarchical', false ) ? 1 : 0,
			),
			__( 'Categories', 'ajs-builder' )
		);
	}

	/**
	 * Pages widget.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_wp_pages( $s ) {
		return self::render_wp_widget(
			'pages',
			array(
				'title'   => ajs_builder_get( $s, 'title', '' ),
				'sortby'  => ajs_builder_get( $s, 'sortby', 'menu_order' ),
				'exclude' => ajs_builder_get( $s, 'exclude', '' ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- core Pages widget instance key, not a get_posts() argument.
			),
			__( 'Pages', 'ajs-builder' )
		);
	}

	/**
	 * Meta widget.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_wp_meta( $s ) {
		return self::render_wp_widget(
			'meta',
			array( 'title' => ajs_builder_get( $s, 'title', '' ) ),
			__( 'Meta', 'ajs-builder' )
		);
	}

	/**
	 * Recent Posts widget.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_wp_recent_posts( $s ) {
		return self::render_wp_widget(
			'recent-posts',
			array(
				'title'     => ajs_builder_get( $s, 'title', '' ),
				'number'    => max( 1, min( 20, (int) ajs_builder_get( $s, 'number', 5 ) ) ),
				'show_date' => ajs_builder_get( $s, 'show_date', false ) ? 1 : 0,
			),
			__( 'Recent Posts', 'ajs-builder' )
		);
	}

	/**
	 * Recent Comments widget.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_wp_recent_comments( $s ) {
		return self::render_wp_widget(
			'recent-comments',
			array(
				'title'  => ajs_builder_get( $s, 'title', '' ),
				'number' => max( 1, min( 20, (int) ajs_builder_get( $s, 'number', 5 ) ) ),
			),
			__( 'Recent Comments', 'ajs-builder' )
		);
	}

	/**
	 * Tag Cloud widget.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_wp_tag_cloud( $s ) {
		return self::render_wp_widget(
			'tag_cloud',
			array(
				'title'    => ajs_builder_get( $s, 'title', '' ),
				'taxonomy' => ajs_builder_get( $s, 'taxonomy', 'post_tag' ),
				'count'    => ajs_builder_get( $s, 'count', false ) ? 1 : 0,
			),
			__( 'Tag Cloud', 'ajs-builder' )
		);
	}

	/**
	 * RSS widget.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_wp_rss( $s ) {
		$url = ajs_builder_get( $s, 'url', '' );
		if ( '' === $url ) {
			return '<div class="ajs-w-notice">' . esc_html__( 'Add a feed URL to display this RSS widget.', 'ajs-builder' ) . '</div>';
		}
		return self::render_wp_widget(
			'rss',
			array(
				'title'        => ajs_builder_get( $s, 'title', '' ),
				'url'          => $url,
				'items'        => max( 1, min( 20, (int) ajs_builder_get( $s, 'items', 5 ) ) ),
				'show_summary' => ajs_builder_get( $s, 'show_summary', false ) ? 1 : 0,
				'show_author'  => ajs_builder_get( $s, 'show_author', false ) ? 1 : 0,
				'show_date'    => ajs_builder_get( $s, 'show_date', false ) ? 1 : 0,
			),
			__( 'RSS', 'ajs-builder' )
		);
	}

	/**
	 * Contact Form 7 module.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_shortcode( $s ) {
		$code      = trim( (string) ajs_builder_get( $s, 'shortcode', '' ) );
		$align     = ajs_builder_get( $s, 'align', 'left' );
		$max_width = (int) ajs_builder_get( $s, 'max_width', 0 );
		$link      = ajs_builder_get( $s, 'link', '' );
		$new_tab   = (bool) ajs_builder_get( $s, 'new_tab', false );

		$rules = array();
		if ( $max_width > 0 ) {
			$rules['max-width'] = $max_width . 'px';
		}
		if ( ajs_builder_get( $s, 'color', '' ) ) {
			$rules['color'] = ajs_builder_get( $s, 'color', '' );
		}
		$rules = array_merge( $rules, ajs_builder_typography_css( ajs_builder_get( $s, 'typography', array() ) ) );

		// Nothing entered yet: tell editors, keep the live site clean.
		if ( '' === $code ) {
			$body = current_user_can( 'edit_posts' )
				? '<div class="ajs-w-notice">' . esc_html__( 'Enter a shortcode to display.', 'ajs-builder' ) . '</div>'
				: '';
			return '<div class="ajs-w-shortcode ajs-align-' . esc_attr( $align ) . '"' . ajs_builder_style( $rules ) . '>' . $body . '</div>';
		}

		// Render the shortcode in the context of the current post so post-aware
		// shortcodes behave exactly as they would on the front end.
		$had_post      = array_key_exists( 'post', $GLOBALS );
		$previous_post = $had_post ? $GLOBALS['post'] : null;

		$html = do_shortcode( $code );

		if ( $had_post ) {
			$GLOBALS['post'] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the post the shortcode/widget may have changed.
		} else {
			unset( $GLOBALS['post'] );
		}

		if ( '' === trim( (string) $html ) ) {
			$html = current_user_can( 'edit_posts' )
				? '<div class="ajs-w-notice">' . esc_html__( 'This shortcode produced no output.', 'ajs-builder' ) . '</div>'
				: '';
		}

		if ( '' !== (string) $link ) {
			$html = '<a class="ajs-w-shortcode__link" href="' . esc_url( $link ) . '"'
				. ( $new_tab ? ' target="_blank" rel="noopener noreferrer"' : '' ) . '>' . $html . '</a>';
		}

		return '<div class="ajs-w-shortcode ajs-align-' . esc_attr( $align ) . '"' . ajs_builder_style( $rules ) . '>' . $html . '</div>';
	}

	private static function w_cf7( $s ) {		$active = defined( 'WPCF7_VERSION' ) || class_exists( 'WPCF7' ) || function_exists( 'wpcf7' );
		$form   = ajs_builder_get( $s, 'form', '' );
		$title  = ajs_builder_get( $s, 'title', '' );
		$align  = ajs_builder_get( $s, 'align', 'left' );

		$heading = '' !== $title ? '<h3 class="ajs-w-cf7__title">' . esc_html( $title ) . '</h3>' : '';

		if ( ! $active ) {
			// Only tell editors that the plugin is missing; keep the live site clean.
			$body = current_user_can( 'edit_posts' )
				? '<div class="ajs-w-notice">' . esc_html__( 'Contact Form 7 is not active. Install and activate the plugin to use this module.', 'ajs-builder' ) . '</div>'
				: '';
			return '<div class="ajs-w-cf7 ajs-align-' . esc_attr( $align ) . '">' . $heading . $body . '</div>';
		}

		if ( '' === $form ) {
			$body = current_user_can( 'edit_posts' )
				? '<div class="ajs-w-notice">' . esc_html__( 'Select a Contact Form 7 form.', 'ajs-builder' ) . '</div>'
				: '';
			return '<div class="ajs-w-cf7 ajs-align-' . esc_attr( $align ) . '">' . $heading . $body . '</div>';
		}

		$shortcode = '[contact-form-7 id="' . absint( $form ) . '"]';
		$html      = do_shortcode( $shortcode );

		return '<div class="ajs-w-cf7 ajs-align-' . esc_attr( $align ) . '">' . $heading . $html . '</div>';
	}

	/**
	 * AJS Contact Form module.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function w_ajs_contact_form( $s ) {
		$active = defined( 'AJS_CF_VERSION' ) || class_exists( 'Ajs_Contact_Form_Forms' );
		$form   = absint( ajs_builder_get( $s, 'form', 0 ) );
		$title  = ajs_builder_get( $s, 'title', '' );
		$align  = ajs_builder_get( $s, 'align', 'left' );

		$heading = '' !== $title ? '<h3 class="ajs-w-contact-form__title">' . esc_html( $title ) . '</h3>' : '';
		$open    = '<div class="ajs-w-contact-form ajs-align-' . esc_attr( $align ) . '">' . $heading;

		if ( ! $active ) {
			// Only tell editors that the plugin is missing; keep the live site clean.
			$body = current_user_can( 'edit_posts' )
				? '<div class="ajs-w-notice">' . esc_html__( 'AJS Contact Form is not active. Install and activate the plugin to use this module.', 'ajs-builder' ) . '</div>'
				: '';
			return $open . $body . '</div>';
		}

		if ( 0 === $form ) {
			$body = current_user_can( 'edit_posts' )
				? '<div class="ajs-w-notice">' . esc_html__( 'Select an AJS Contact Form form.', 'ajs-builder' ) . '</div>'
				: '';
			return $open . $body . '</div>';
		}

		if ( ! Ajs_Contact_Form_Forms::get( $form ) ) {
			$body = current_user_can( 'edit_posts' )
				? '<div class="ajs-w-notice">' . esc_html__( 'The selected AJS Contact Form form no longer exists.', 'ajs-builder' ) . '</div>'
				: '';
			return $open . $body . '</div>';
		}

		$shortcode = '[ajs_contact_form id="' . $form . '"]';

		// Render in the current post context, like the generic shortcode module.
		$had_post      = array_key_exists( 'post', $GLOBALS );
		$previous_post = $had_post ? $GLOBALS['post'] : null;

		$html = do_shortcode( $shortcode );

		if ( $had_post ) {
			$GLOBALS['post'] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the post the shortcode/widget may have changed.
		} else {
			unset( $GLOBALS['post'] );
		}

		if ( '' === trim( (string) $html ) && current_user_can( 'edit_posts' ) ) {
			$html = '<div class="ajs-w-notice">' . esc_html__( 'This form produced no output.', 'ajs-builder' ) . '</div>';
		}

		return $open . $html . '</div>';
	}
}
