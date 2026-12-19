<?php
/**
 * Shared helper functions.
 *
 * @package AJSB_Builder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Read a value from a settings array with a fallback for empty values.
 *
 * @param array  $settings Settings array.
 * @param string $key      Key.
 * @param mixed  $default  Default.
 * @return mixed
 */
function ajsb_builder_get( $settings, $key, $default = '' ) {
	if ( is_array( $settings ) && isset( $settings[ $key ] ) && '' !== $settings[ $key ] && null !== $settings[ $key ] && array() !== $settings[ $key ] ) {
		return $settings[ $key ];
	}
	return $default;
}

/**
 * Whether a value is a CSS gradient function.
 *
 * Background colour controls may hold either a plain colour or a gradient
 * (stored as a genuine CSS value so it can be pasted/read as text). A gradient
 * is an image, so it can never be painted by `background-color`.
 *
 * @param mixed $value Value.
 * @return bool
 */
function ajsb_builder_is_gradient( $value ) {
	return is_string( $value ) && (bool) preg_match( '/^\s*(?:repeating-)?(?:linear|radial|conic)-gradient\s*\(/i', $value );
}

/**
 * Promote a gradient stored in a background colour to `background-image`.
 *
 * A gradient value can't be painted by `background-color`, so it is moved to
 * `background-image`. When an image is already present the gradient is layered
 * underneath it, mirroring how a flat background colour sits behind a
 * background image.
 *
 * @param array $rules Map of property => value.
 * @return array
 */
function ajsb_builder_bg_rules( array $rules ) {
	if ( isset( $rules['background-color'] ) && ajsb_builder_is_gradient( $rules['background-color'] ) ) {
		$gradient = $rules['background-color'];
		unset( $rules['background-color'] );
		$rules['background-image'] = ( isset( $rules['background-image'] ) && '' !== $rules['background-image'] )
			? $rules['background-image'] . ', ' . $gradient
			: $gradient;
	}
	return $rules;
}

/**
 * Build an inline style attribute from a map of CSS rules.
 *
 * @param array $rules Map of property => value.
 * @return string
 */
function ajsb_builder_style( array $rules ) {
	$rules = ajsb_builder_bg_rules( $rules );
	$out   = array();
	foreach ( $rules as $prop => $value ) {
		$value = ajsb_builder_css_value( $value );
		if ( '' === $value || ! preg_match( '/^-{0,2}[a-z][a-z0-9-]*$/i', (string) $prop ) ) {
			continue;
		}
		$out[] = $prop . ':' . $value;
	}
	if ( ! $out ) {
		return '';
	}
	return ' style="' . esc_attr( implode( ';', $out ) ) . '"';
}

/**
 * CSS length units the builder accepts.
 *
 * @return string[]
 */
function ajsb_builder_css_units() {
	return array( 'px', '%', 'em', 'rem', 'vw', 'vh', 'vmin', 'vmax', 'ch', 'ex', 'pt', 'fr', 'deg', 's', 'ms' );
}

/**
 * Validate a CSS unit against the allowed list.
 *
 * @param mixed  $unit     Raw unit.
 * @param string $fallback Unit to use when the value is not allowed.
 * @return string
 */
function ajsb_builder_css_unit( $unit, $fallback = 'px' ) {
	$unit = is_string( $unit ) ? strtolower( trim( $unit ) ) : '';
	return in_array( $unit, ajsb_builder_css_units(), true ) ? $unit : $fallback;
}

/**
 * Validate a CSS number. Returns the number as a string, or '' when the
 * value is empty or not numeric (so it can never carry extra CSS).
 *
 * @param mixed $value Raw value.
 * @return string
 */
function ajsb_builder_css_number( $value ) {
	if ( is_string( $value ) ) {
		$value = trim( $value );
	}
	if ( '' === $value || null === $value || is_bool( $value ) || ! is_numeric( $value ) ) {
		return '';
	}
	$num = (float) $value;
	if ( ! is_finite( $num ) ) {
		return '';
	}
	// Plain decimal notation (no exponent), without trailing zeros.
	$str = rtrim( rtrim( number_format( $num, 4, '.', '' ), '0' ), '.' );
	return ( '' === $str || '-0' === $str ) ? '0' : $str;
}

/**
 * Make a single CSS declaration value safe to print inside a style
 * attribute or a <style> block: a value can never close the declaration,
 * the rule or the tag, or open a comment.
 *
 * @param mixed $value Raw value.
 * @return string
 */
function ajsb_builder_css_value( $value ) {
	if ( is_int( $value ) || is_float( $value ) ) {
		return (string) $value;
	}
	if ( ! is_string( $value ) ) {
		return '';
	}
	$value = wp_strip_all_tags( $value );
	$value = str_replace( array( '{', '}', ';', '<', '>', '\\', '/*', '*/' ), '', $value );
	if ( preg_match( '/expression\s*\(|javascript\s*:|behavior\s*:|@import/i', $value ) ) {
		return '';
	}
	return trim( $value );
}

/**
 * Turn a box control value into a CSS shorthand string.
 *
 * @param mixed  $value    Array with top/right/bottom/left/unit.
 * @param string $property CSS property name.
 * @return string
 */
function ajsb_builder_box_css( $value, $property = 'padding' ) {
	if ( ! is_array( $value ) ) {
		return '';
	}
	$unit = ajsb_builder_css_unit( isset( $value['unit'] ) ? $value['unit'] : 'px' );
	$t    = isset( $value['top'] ) ? ajsb_builder_css_number( $value['top'] ) : '';
	$r    = isset( $value['right'] ) ? ajsb_builder_css_number( $value['right'] ) : '';
	$b    = isset( $value['bottom'] ) ? ajsb_builder_css_number( $value['bottom'] ) : '';
	$l    = isset( $value['left'] ) ? ajsb_builder_css_number( $value['left'] ) : '';

	if ( '' === $t && '' === $r && '' === $b && '' === $l ) {
		return '';
	}

	$t = ( '' === $t ) ? '0' : $t . $unit;
	$r = ( '' === $r ) ? '0' : $r . $unit;
	$b = ( '' === $b ) ? '0' : $b . $unit;
	$l = ( '' === $l ) ? '0' : $l . $unit;

	if ( $t === $r && $r === $b && $b === $l ) {
		return $property . ':' . $t;
	}
	return $property . ':' . $t . ' ' . $r . ' ' . $b . ' ' . $l;
}

/**
 * Build typography CSS rules from a typography control value.
 *
 * @param mixed $value Typography value.
 * @return array
 */
function ajsb_builder_typography_css( $value ) {
	$rules = array();
	if ( ! is_array( $value ) ) {
		return $rules;
	}
	$map = array(
		'font_family'    => 'font-family',
		'font_weight'    => 'font-weight',
		'line_height'    => 'line-height',
		'letter_spacing' => 'letter-spacing',
	);
	foreach ( $map as $key => $prop ) {
		if ( empty( $value[ $key ] ) ) {
			continue;
		}
		if ( 'letter_spacing' === $key ) {
			$num = ajsb_builder_css_number( $value[ $key ] );
			if ( '' !== $num ) {
				$rules[ $prop ] = $num . ajsb_builder_css_unit( isset( $value[ $key . '_unit' ] ) ? $value[ $key . '_unit' ] : 'px' );
			}
			continue;
		}
		$clean = ajsb_builder_css_value( $value[ $key ] );
		if ( '' !== $clean ) {
			$rules[ $prop ] = $clean;
		}
	}
	if ( ! empty( $value['text_transform'] ) && in_array( $value['text_transform'], array( 'none', 'uppercase', 'lowercase', 'capitalize' ), true ) ) {
		$rules['text-transform'] = $value['text_transform'];
	}
	if ( ! empty( $value['font_style'] ) && in_array( $value['font_style'], array( 'normal', 'italic', 'oblique' ), true ) ) {
		$rules['font-style'] = $value['font_style'];
	}
	return $rules;
}

/**
 * Sanitize a spacing/box value coming from the editor.
 *
 * @param mixed $value Raw value.
 * @return array
 */
function ajsb_builder_sanitize_box( $value ) {
	$value = is_array( $value ) ? $value : array();
	$out   = array( 'unit' => ajsb_builder_css_unit( isset( $value['unit'] ) ? $value['unit'] : 'px' ) );
	foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
		$num          = isset( $value[ $side ] ) ? ajsb_builder_css_number( $value[ $side ] ) : '';
		$out[ $side ] = ( '' === $num ) ? '' : (float) $num;
	}
	return $out;
}
