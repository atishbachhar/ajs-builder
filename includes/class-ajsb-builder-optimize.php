<?php
/**
 * Front-end output optimisation: minify HTML, minify/merge CSS and GZIP
 * compression.
 *
 * Built to never change how a page looks or behaves:
 * - Original files are never modified. Optimised stylesheet copies are
 *   written to uploads/ajsb-builder/cache/, so switching an option off simply
 *   goes back to the original files. Only CSS is ever written; JavaScript is
 *   never copied, merged or rewritten.
 * - Stylesheets are merged only with their direct neighbours in the print
 *   order, so the cascade stays exactly the same.
 * - Anything another component customises is left alone: stylesheets whose
 *   <link> tag is changed by a filter, CSS with @import or a non-"all" media.
 * - HTML minification uses the template enhancement output buffer that
 *   WordPress 6.9+ opens and closes itself (no buffer is opened here). It
 *   keeps one whitespace character wherever there was whitespace (so inline
 *   spacing is unchanged) and never touches tags, attributes, <pre>,
 *   <textarea>, <code>, <script> or <style>.
 * - Any error falls back to the original output.
 *
 * Add ?ajsb_builder_nooptimize=1 to a URL to view it without optimisation.
 *
 * @package AJSB_Builder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Output optimiser.
 */
class Ajsb_Builder_Optimize {

	/**
	 * .htaccess marker for the compression rules.
	 */
	const COMPRESS_MARKER = 'AJSB Builder Compression';

	/**
	 * Option caching per-file scan results.
	 */
	const SCAN_OPTION = 'ajsb_builder_opt_scan';

	/**
	 * Per-file flags (keyed by md5 of the path).
	 *
	 * @var array|null
	 */
	private static $scan = null;

	/**
	 * Whether $scan changed this request.
	 *
	 * @var bool
	 */
	private static $scan_dirty = false;

	/**
	 * Handles already optimised this request, per type.
	 *
	 * @var array
	 */
	private static $processed = array(
		'css' => array(),
	);

	/**
	 * Parsed exclude list.
	 *
	 * @var string[]|null
	 */
	private static $exclude = null;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'start' ), PHP_INT_MAX );
	}

	/**
	 * Is a boolean setting on?
	 *
	 * @param string $key Setting key.
	 * @return bool
	 */
	private static function on( $key ) {
		return (bool) Ajsb_Builder_Settings::get( $key, false );
	}

	/**
	 * Log a swallowed error when debugging (the original output is used instead).
	 *
	 * @param Throwable $e Error.
	 */
	private static function log( $e ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'AJSB Builder optimize: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * Should this request be optimised?
	 *
	 * @return bool
	 */
	private static function should_run() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		if ( defined( 'DONOTMINIFY' ) && DONOTMINIFY ) {
			return false;
		}
		if ( isset( $_GET['ajsb_builder_nooptimize'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return false;
		}
		if ( is_feed() || is_robots() || is_favicon() || is_trackback() || is_embed() ) {
			return false;
		}
		if ( is_customize_preview() || Ajsb_Builder_Frontend::is_preview() ) {
			return false;
		}
		if ( function_exists( 'amp_is_request' ) && amp_is_request() ) {
			return false;
		}

		/**
		 * Filter whether the current request is optimised.
		 *
		 * @param bool $run Run flag.
		 */
		return (bool) apply_filters( 'ajsb_builder_optimize', true );
	}

	/**
	 * Hook the optimisers for this request.
	 */
	public static function start() {
		if ( ! self::should_run() ) {
			return;
		}
		if ( self::on( 'opt_minify_css' ) || self::on( 'opt_merge_css' ) ) {
			add_filter( 'print_styles_array', array( __CLASS__, 'styles' ), PHP_INT_MAX );
			add_action( 'shutdown', array( __CLASS__, 'save_scan' ) );
		}
		if ( self::on( 'opt_minify_html' ) && self::html_supported() ) {
			// WordPress opens, finalises and closes this buffer itself.
			add_filter( 'wp_template_enhancement_output_buffer', array( __CLASS__, 'html_buffer' ) );
		}
	}

	/**
	 * Does this WordPress version provide the template enhancement output
	 * buffer (6.9+)? HTML minification is only offered when it does.
	 *
	 * @return bool
	 */
	public static function html_supported() {
		return function_exists( 'wp_start_template_enhancement_output_buffer' );
	}

	/* ------------------------------------------------------------------ */
	/* CSS                                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Rewrite the style print queue.
	 *
	 * @param array $todo Handles about to print.
	 * @return array
	 */
	public static function styles( $todo ) {
		global $wp_styles;
		if ( ! $wp_styles instanceof WP_Styles || ! is_array( $todo ) ) {
			return $todo;
		}
		try {
			return self::process( $wp_styles, array_values( $todo ), 'css' );
		} catch ( Throwable $e ) {
			self::log( $e );
			return $todo;
		}
	}

	/**
	 * Replace runs of neighbouring eligible files with optimised copies.
	 *
	 * @param WP_Styles $deps Styles.
	 * @param array     $todo Ordered handles.
	 * @param string    $type Always css.
	 * @return array
	 */
	private static function process( $deps, $todo, $type ) {
		if ( 'css' !== $type ) {
			return $todo;
		}
		$merge  = self::on( 'opt_merge_css' );
		$minify = self::on( 'opt_minify_css' );

		$out = array();
		$run = array();
		foreach ( $todo as $handle ) {
			$file = self::eligible( $deps, $handle, $type, $merge );
			if ( ! $file ) {
				$out   = array_merge( $out, self::flush( $deps, $run, $type, $minify ) );
				$run   = array();
				$out[] = $handle;
				continue;
			}

			$run[] = array_merge( $file, array( 'handle' => $handle ) );

			// A stylesheet's inline CSS must print right after it, so it ends the run.
			if ( ! $merge || $deps->get_data( $handle, 'after' ) ) {
				$out = array_merge( $out, self::flush( $deps, $run, $type, $minify ) );
				$run = array();
			}
		}
		return array_merge( $out, self::flush( $deps, $run, $type, $minify ) );
	}

	/**
	 * Can this handle be optimised? Returns its file path and URL, or null.
	 *
	 * @param WP_Styles $deps   Styles.
	 * @param string    $handle Handle.
	 * @param string    $type   Always css.
	 * @param bool      $merge  Merging on.
	 * @return array{path:string,url:string}|null
	 */
	private static function eligible( $deps, $handle, $type, $merge ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( empty( $deps->registered[ $handle ] ) || in_array( $handle, $deps->done, true ) || isset( self::$processed[ $type ][ $handle ] ) ) {
			return null;
		}
		$obj = $deps->registered[ $handle ];
		if ( empty( $obj->src ) || ! is_string( $obj->src ) ) {
			return null; // Alias or inline-only handle.
		}
		$src = $obj->src;
		if ( self::excluded( $handle, $src ) ) {
			return null;
		}

		if ( 'css' !== $type || ! in_array( $obj->args ? $obj->args : 'all', array( 'all' ), true ) ) {
			return null;
		}
		foreach ( array( 'conditional', 'alt', 'title' ) as $key ) {
			if ( $deps->get_data( $handle, $key ) ) {
				return null;
			}
		}
		if ( is_rtl() && $deps->get_data( $handle, 'rtl' ) ) {
			return null;
		}

		$file = self::local_file( $src, $deps, $type );
		if ( ! $file || self::tag_is_filtered( $handle, $file['url'], $type ) ) {
			return null;
		}

		$flags = self::flags( $file['path'] );
		if ( $flags['import'] ) {
			return null;
		}
		return $file;
	}

	/**
	 * Is the handle on the user's exclude list (by handle or URL fragment)?
	 *
	 * @param string $handle Handle.
	 * @param string $src    Source URL.
	 * @return bool
	 */
	private static function excluded( $handle, $src ) {
		if ( null === self::$exclude ) {
			$raw           = (string) Ajsb_Builder_Settings::get( 'opt_exclude', '' );
			self::$exclude = array_filter( array_map( 'trim', preg_split( '/[\r\n,]+/', $raw ) ) );
		}
		foreach ( self::$exclude as $item ) {
			if ( $item === $handle || false !== strpos( $src, $item ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Does another theme/plugin change this stylesheet's tag (inline, preload…)?
	 *
	 * @param string $handle Handle.
	 * @param string $src    URL.
	 * @param string $type   Always css.
	 * @return bool
	 */
	private static function tag_is_filtered( $handle, $src, $type ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( ! has_filter( 'style_loader_tag' ) ) {
			return false;
		}
		// Never printed: a copy of what WordPress builds for an enqueued
		// stylesheet, so we can see whether a filter would change it.
		$tag = "<link rel='stylesheet' id='" . $handle . "-css' href='" . $src . "' media='all' />\n"; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Comparison only, not output.
		return apply_filters( 'style_loader_tag', $tag, $handle, $src, 'all' ) !== $tag; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook, not one of ours.
	}

	/**
	 * Map an asset URL to a readable file on this site.
	 *
	 * @param string          $src  Source as registered.
	 * @param WP_Styles $deps Styles.
	 * @param string    $type Always css.
	 * @return array{path:string,url:string}|null
	 */
	private static function local_file( $src, $deps, $type ) {
		if ( 0 === strpos( $src, '//' ) ) {
			$src = ( is_ssl() ? 'https:' : 'http:' ) . $src;
		} elseif ( ! preg_match( '#^https?://#i', $src ) ) {
			if ( '/' !== substr( $src, 0, 1 ) ) {
				return null;
			}
			$src = $deps->base_url . $src;
		}

		$url = (string) strtok( $src, '?#' );
		$ext = '.' . $type;
		if ( strtolower( substr( $url, -strlen( $ext ) ) ) !== $ext ) {
			return null;
		}

		$strip   = function ( $u ) {
			return preg_replace( '#^https?:#i', '', untrailingslashit( $u ) );
		};
		$uploads = wp_get_upload_dir();
		$map     = array(
			array( $strip( plugins_url() ), WP_PLUGIN_DIR ),
			array( $strip( $uploads['baseurl'] ), $uploads['basedir'] ),
			array( $strip( content_url() ), WP_CONTENT_DIR ),
			array( $strip( includes_url() ), ABSPATH . WPINC ),
			array( $strip( site_url() ), untrailingslashit( ABSPATH ) ),
		);
		$rel = $strip( $url );
		foreach ( $map as $pair ) {
			if ( 0 !== strpos( $rel, $pair[0] . '/' ) ) {
				continue;
			}
			$path = realpath( $pair[1] . rawurldecode( substr( $rel, strlen( $pair[0] ) ) ) );
			if ( ! $path || ! is_file( $path ) || ! is_readable( $path ) ) {
				return null;
			}
			$path = wp_normalize_path( $path );
			foreach ( array( ABSPATH, WP_CONTENT_DIR, WP_PLUGIN_DIR, $uploads['basedir'] ) as $root ) {
				$root = realpath( $root );
				if ( $root && 0 === strpos( $path, trailingslashit( wp_normalize_path( $root ) ) ) ) {
					return array(
						'path' => $path,
						'url'  => $url,
					);
				}
			}
			return null;
		}
		return null;
	}

	/**
	 * Scan a file once (re-scanned when it changes) for things that make it
	 * unsafe to optimise.
	 *
	 * @param string $path Stylesheet.
	 * @return array
	 */
	private static function flags( $path ) {
		if ( null === self::$scan ) {
			$saved      = get_option( self::SCAN_OPTION, array() );
			self::$scan = is_array( $saved ) ? $saved : array();
		}
		$key   = md5( $path );
		$mtime = (int) filemtime( $path );
		if ( isset( self::$scan[ $key ]['m'] ) && self::$scan[ $key ]['m'] === $mtime ) {
			return self::$scan[ $key ];
		}

		$code  = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$flags = array(
			'm'      => $mtime,
			'import' => (bool) preg_match( '/@import\b/i', $code ),
		);

		if ( count( self::$scan ) > 1000 ) {
			self::$scan = array();
		}
		self::$scan[ $key ] = $flags;
		self::$scan_dirty   = true;
		return $flags;
	}

	/**
	 * Persist scan results.
	 */
	public static function save_scan() {
		if ( self::$scan_dirty ) {
			update_option( self::SCAN_OPTION, self::$scan, false );
		}
	}

	/**
	 * Turn a run of handles into one optimised file.
	 *
	 * @param WP_Styles $deps   Styles.
	 * @param array     $run    Items (handle, path, url).
	 * @param string    $type   Always css.
	 * @param bool      $minify Minify.
	 * @return array Handles to print in place of the run.
	 */
	private static function flush( $deps, $run, $type, $minify ) {
		if ( ! $run || 'css' !== $type ) {
			return array();
		}
		$handles = wp_list_pluck( $run, 'handle' );
		if ( 1 === count( $run ) && ! $minify ) {
			return $handles;
		}

		$sig = $type . '|' . (int) $minify . '|' . Ajsb_Builder_Cache::version() . '|' . AJSB_BUILDER_VERSION;
		foreach ( $run as $item ) {
			$sig .= '|' . $item['path'] . ':' . filemtime( $item['path'] ) . ':' . filesize( $item['path'] );
		}
		$hash = substr( md5( $sig ), 0, 16 );
		$name = 'ajsb-' . $hash . '.css';

		$url = Ajsb_Builder_Cache::stored_url( $name );
		if ( '' === $url ) {
			$code = self::build( $run, $type, $minify );
			if ( '' === trim( $code ) ) {
				return $handles;
			}
			$url = Ajsb_Builder_Cache::store( $name, $code );
			if ( '' === $url ) {
				return $handles;
			}
		}

		// The first handle loads the optimised file, so its id, group and tag
		// filters stay exactly as before; the rest are marked as printed.
		$first = $handles[0];
		$last  = end( $handles );
		$deps->registered[ $first ]->src = $url;
		$deps->registered[ $first ]->ver = null;
		self::$processed[ $type ][ $first ] = true;

		$keep = array( $first );
		foreach ( array_slice( $handles, 1 ) as $handle ) {
			self::$processed[ $type ][ $handle ] = true;
			if ( $handle === $last && $deps->get_data( $handle, 'after' ) ) {
				// Print only its inline CSS (same id as before), right after the merged file.
				$deps->registered[ $handle ]->src = false;
				$keep[] = $handle;
				continue;
			}
			$deps->done[] = $handle;
		}
		return $keep;
	}

	/**
	 * Build the optimised file contents.
	 *
	 * @param array  $run    Items.
	 * @param string $type   Always css.
	 * @param bool   $minify Minify.
	 * @return string
	 */
	private static function build( $run, $type, $minify ) {
		if ( 'css' !== $type ) {
			return '';
		}
		$parts = array();
		foreach ( $run as $item ) {
			$code = file_get_contents( $item['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false === $code ) {
				return '';
			}
			$code   = preg_replace( '/^\xEF\xBB\xBF/', '', $code );
			$is_min = (bool) preg_match( '/[.-]min\.css$/i', $item['path'] );

			$code = preg_replace( '/@charset\s+[^;]+;/i', '', $code );
			$code = preg_replace( '~/\*#\s*sourceMappingURL=[^*]*\*/~', '', $code );
			$code = self::rebase_urls( $code, $item['url'] );
			if ( $minify && ! $is_min ) {
				$code = self::minify_css( $code );
			}
			$parts[] = $code;
		}
		return implode( "\n", $parts );
	}

	/**
	 * Point relative url(...) references at the original file's folder.
	 *
	 * @param string $css      CSS.
	 * @param string $file_url Original stylesheet URL.
	 * @return string
	 */
	private static function rebase_urls( $css, $file_url ) {
		$base = trailingslashit( dirname( $file_url ) );
		return preg_replace_callback(
			'/url\(\s*([\'"]?)([^\'")]+)\1\s*\)/i',
			function ( $m ) use ( $base ) {
				$u = trim( $m[2] );
				if ( '' === $u || preg_match( '#^(?:[a-z][a-z0-9+.-]*:|//|/|\#)#i', $u ) ) {
					return $m[0];
				}
				return 'url(' . $m[1] . $base . $u . $m[1] . ')';
			},
			$css
		);
	}

	/**
	 * Conservative CSS minifier. Strings and url() are kept byte-for-byte;
	 * only comments and whitespace that can't matter are removed.
	 *
	 * @param string $css CSS.
	 * @return string
	 */
	public static function minify_css( $css ) {
		$len = strlen( $css );
		$out = '';
		$i   = 0;
		$ws  = " \t\n\r\f";

		while ( $i < $len ) {
			$c = $css[ $i ];

			if ( '/' === $c && isset( $css[ $i + 1 ] ) && '*' === $css[ $i + 1 ] ) {
				$end = strpos( $css, '*/', $i + 2 );
				if ( false === $end ) {
					return $css;
				}
				if ( isset( $css[ $i + 2 ] ) && '!' === $css[ $i + 2 ] ) {
					$out .= substr( $css, $i, $end + 2 - $i ) . "\n"; // Keep /*! licence */ comments.
				}
				$i = $end + 2;
				// "0/**/auto" must not become "0auto".
				if ( $i < $len && preg_match( '/[\w-]$/', $out ) && preg_match( '/[\w-]/', $css[ $i ] ) ) {
					$out .= ' ';
				}
				continue;
			}

			if ( '"' === $c || "'" === $c ) {
				$j = self::string_end( $css, $i, $c );
				if ( false === $j ) {
					return $css;
				}
				$out .= substr( $css, $i, $j - $i );
				$i    = $j;
				continue;
			}

			if ( ( 'u' === $c || 'U' === $c ) && 0 === strncasecmp( substr( $css, $i, 4 ), 'url(', 4 ) ) {
				$j = $i + 4;
				while ( $j < $len && ')' !== $css[ $j ] ) {
					if ( '"' === $css[ $j ] || "'" === $css[ $j ] ) {
						$j = self::string_end( $css, $j, $css[ $j ] );
						if ( false === $j ) {
							return $css;
						}
						continue;
					}
					if ( '\\' === $css[ $j ] ) {
						++$j;
					}
					++$j;
				}
				$out .= substr( $css, $i, $j + 1 - $i );
				$i    = $j + 1;
				continue;
			}

			if ( false !== strpos( $ws, $c ) ) {
				$j = $i;
				while ( $j < $len && false !== strpos( $ws, $css[ $j ] ) ) {
					++$j;
				}
				$prev = '' === $out ? '' : substr( $out, -1 );
				$next = $j < $len ? $css[ $j ] : '';
				$i    = $j;
				if ( '' === $prev || '' === $next || ' ' === $prev || "\n" === $prev ) {
					continue;
				}
				if ( ':' === $prev && ( ';' === $next || '}' === $next ) ) {
					$out .= ' '; // Keep "--empty: ;" valid.
					continue;
				}
				if ( false !== strpos( '{};,:(', $prev ) || false !== strpos( '{};,)', $next ) ) {
					continue;
				}
				$out .= ' ';
				continue;
			}

			if ( '}' === $c && ';' === substr( $out, -1 ) && ':' !== substr( $out, -2, 1 ) ) {
				$out = substr( $out, 0, -1 );
			}
			$out .= $c;
			++$i;
		}
		return trim( $out );
	}

	/**
	 * Index just past a quoted string starting at $i, or false if unterminated.
	 *
	 * @param string $s     Source.
	 * @param int    $i     Index of the opening quote.
	 * @param string $quote Quote char.
	 * @return int|false
	 */
	private static function string_end( $s, $i, $quote ) {
		$len = strlen( $s );
		for ( $j = $i + 1; $j < $len; $j++ ) {
			$c = $s[ $j ];
			if ( '\\' === $c ) {
				++$j;
				continue;
			}
			if ( $c === $quote ) {
				return $j + 1;
			}
			if ( "\n" === $c ) {
				return false;
			}
		}
		return false;
	}

	/* ------------------------------------------------------------------ */
	/* HTML                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Filter for the template enhancement output buffer (WordPress 6.9+).
	 * WordPress collects the whole page, passes it here once, and closes
	 * the buffer itself.
	 *
	 * @param string $html Page HTML (possibly already changed by other filters).
	 * @return string
	 */
	public static function html_buffer( $html ) {
		if ( ! is_string( $html ) || '' === $html ) {
			return $html;
		}
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'content-type:' ) && false === stripos( $header, 'text/html' ) ) {
				return $html;
			}
		}
		try {
			$min = self::minify_html( $html );
			return '' === trim( $min ) ? $html : $min;
		} catch ( Throwable $e ) {
			self::log( $e );
			return $html;
		}
	}

	/**
	 * Safe HTML minifier.
	 *
	 * @param string $html HTML document.
	 * @return string
	 */
	public static function minify_html( $html ) {
		$orig = $html;
		$head = substr( $html, 0, 1000 );
		if ( false === stripos( $head, '<html' ) && false === stripos( $head, '<!doctype html' ) ) {
			return $html;
		}

		$keep  = array();
		$stash = function ( $m ) use ( &$keep ) {
			$keep[] = $m[0];
			return "\x1A" . ( count( $keep ) - 1 ) . "\x1A";
		};

		// 1. Blocks whose content must stay exactly as written.
		$html = preg_replace_callback( '#<!--\s*noptimize\s*-->.*?<!--\s*/noptimize\s*-->#is', $stash, $html );
		$html = preg_replace_callback( '#<(pre|textarea|script|style|code)\b[^>]*>.*?</\1\s*>#is', $stash, $html );
		if ( null === $html ) {
			return $orig;
		}

		// 2. Comments, except conditional comments and server-side markers.
		$html = preg_replace_callback(
			'#<!--(.*?)-->#s',
			function ( $m ) use ( $stash ) {
				if ( preg_match( '#^\s*(\[if|<!|\[endif|esi|/?noindex|google_ad|/?ko\b)#i', $m[1] ) ) {
					return $stash( $m );
				}
				return '';
			},
			$html
		);
		if ( null === $html ) {
			return $orig;
		}

		// 3. Collapse whitespace in text only (tags and attributes untouched).
		//    A run with a line break becomes one line break, otherwise one space,
		//    so the rendered spacing is identical.
		$parts = preg_split( '#(<(?:[^>"\']|"[^"]*"|\'[^\']*\')*>)#', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( false === $parts ) {
			return $orig;
		}
		foreach ( $parts as $k => $part ) {
			if ( 0 === $k % 2 ) {
				$parts[ $k ] = preg_replace_callback(
					'/[ \t\n\r\f]+/',
					function ( $m ) {
						return false !== strpos( $m[0], "\n" ) ? "\n" : ' ';
					},
					$part
				);
			}
		}
		$html = implode( '', $parts );

		// 4. Restore protected blocks (nested placeholders resolve too).
		for ( $pass = 0; $pass < 3 && false !== strpos( $html, "\x1A" ); $pass++ ) {
			$html = preg_replace_callback(
				"/\x1A(\d+)\x1A/",
				function ( $m ) use ( $keep ) {
					return isset( $keep[ (int) $m[1] ] ) ? $keep[ (int) $m[1] ] : $m[0];
				},
				$html
			);
		}
		return trim( $html );
	}

	/* ------------------------------------------------------------------ */
	/* Compression                                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * Path to the site's root .htaccess.
	 *
	 * @return string
	 */
	private static function root_htaccess() {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		return get_home_path() . '.htaccess';
	}

	/**
	 * Write or remove the GZIP rules to match the setting.
	 *
	 * @return bool False when the rules should be there but couldn't be written.
	 */
	public static function sync_compression() {
		$file = self::root_htaccess();

		if ( self::on( 'opt_compress' ) && Ajsb_Builder_Cache::server_reads_htaccess() ) {
			if ( ! function_exists( 'insert_with_markers' ) ) {
				require_once ABSPATH . 'wp-admin/includes/misc.php';
			}
			$writable = file_exists( $file ) ? is_writable( $file ) : is_writable( dirname( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
			return $writable && insert_with_markers( $file, self::COMPRESS_MARKER, self::compress_rules() );
		}

		self::remove_compression();
		return true;
	}

	/**
	 * Remove the GZIP block (markers included) from .htaccess.
	 */
	public static function remove_compression() {
		$file = self::root_htaccess();
		if ( ! is_file( $file ) || ! is_writable( $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
			return;
		}
		$code = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$mark = preg_quote( self::COMPRESS_MARKER, '/' );
		$new  = preg_replace( '/\R*# BEGIN ' . $mark . '.*?# END ' . $mark . '\R?/s', "\n", $code );
		if ( null !== $new && $new !== $code ) {
			file_put_contents( $file, ltrim( $new, "\r\n" ), LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}

	/**
	 * Are the GZIP rules in place?
	 *
	 * @return bool
	 */
	public static function compression_active() {
		$file = self::root_htaccess();
		return is_file( $file ) && false !== strpos( (string) file_get_contents( $file ), 'AddOutputFilterByType DEFLATE' ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			&& false !== strpos( (string) file_get_contents( $file ), '# BEGIN ' . self::COMPRESS_MARKER ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/**
	 * GZIP rules (Apache mod_deflate; skipped silently when the module is missing).
	 *
	 * @return string[]
	 */
	private static function compress_rules() {
		return array(
			'<IfModule mod_deflate.c>',
			'	<IfModule mod_filter.c>',
			'		AddOutputFilterByType DEFLATE text/html text/plain text/css text/xml text/javascript application/javascript application/x-javascript application/json application/ld+json application/xml application/rss+xml application/atom+xml image/svg+xml font/ttf font/otf application/vnd.ms-fontobject',
			'	</IfModule>',
			'</IfModule>',
		);
	}

	/**
	 * Plugin deactivation.
	 */
	public static function on_deactivate() {
		self::remove_compression();
		delete_option( self::SCAN_OPTION );
	}
}
