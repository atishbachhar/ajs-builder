<?php
/**
 * Admin: menu, editor screen and assets.
 *
 * @package AJSB_Builder
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin UI.
 */
class Ajsb_Builder_Admin {

	/**
	 * Editor page slug.
	 */
	const SLUG = 'ajsb-builder';

	/**
	 * Hook registration.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
		add_filter( 'page_row_actions', array( __CLASS__, 'row_action' ), 10, 2 );
		add_filter( 'post_row_actions', array( __CLASS__, 'row_action' ), 10, 2 );
		add_action( 'post_submitbox_misc_actions', array( __CLASS__, 'submitbox' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'register_meta_boxes' ) );
		add_action( 'admin_action_ajsb_builder_switch_editor', array( __CLASS__, 'switch_editor' ) );
		add_filter( 'get_edit_post_link', array( __CLASS__, 'filter_edit_post_link' ), 10, 3 );
		// Runs before the footer scripts are printed, so the app markup exists
		// in the DOM before builder-admin.js initialises on it.
		add_action( 'admin_footer', array( __CLASS__, 'render_embed' ), 5 );
		add_action( 'admin_post_ajsb_builder_new', array( __CLASS__, 'handle_new' ) );
		add_action( 'admin_post_ajsb_builder_new_template', array( __CLASS__, 'handle_new_template' ) );
		add_action( 'admin_post_ajsb_builder_delete_template', array( __CLASS__, 'handle_delete_template' ) );
		add_action( 'admin_post_ajsb_builder_toggle_template', array( __CLASS__, 'handle_toggle_template' ) );
		add_action( 'admin_post_ajsb_builder_export_template', array( __CLASS__, 'handle_export_template' ) );
		add_action( 'admin_post_ajsb_builder_import_template', array( __CLASS__, 'handle_import_template' ) );
		add_action( 'admin_post_ajsb_builder_save_settings', array( __CLASS__, 'handle_save_settings' ) );
		add_action( 'admin_post_ajsb_builder_clear_cache', array( __CLASS__, 'handle_clear_cache' ) );
		add_action( 'admin_post_ajsb_builder_send_message', array( __CLASS__, 'handle_send_message' ) );
	}

	/**
	 * Editor URL for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public static function editor_url( $post_id ) {
		return add_query_arg(
			array(
				'page'   => self::SLUG,
				'action' => 'edit',
				'post'   => (int) $post_id,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Get the preferred editor for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return string builder|classic
	 */
	public static function preferred_editor( $post_id ) {
		$per_post = get_post_meta( $post_id, '_ajsb_builder_editor_mode', true );
		if ( in_array( $per_post, array( 'builder', 'classic' ), true ) ) {
			return $per_post;
		}
		return Ajsb_Builder_Settings::get( 'default_editor', 'builder' );
	}

	/**
	 * Register the admin menu.
	 */
	public static function menu() {
		add_menu_page(
			__( 'AJSB Builder', 'ajs-builder' ),
			__( 'AJSB Builder', 'ajs-builder' ),
			'edit_pages',
			self::SLUG,
			array( __CLASS__, 'render_page' ),
			'dashicons-layout',
			58
		);

		add_submenu_page(
			self::SLUG,
			__( 'Builder Pages', 'ajs-builder' ),
			__( 'Builder Pages', 'ajs-builder' ),
			'edit_pages',
			self::SLUG,
			array( __CLASS__, 'render_page' )
		);

		add_submenu_page(
			self::SLUG,
			__( 'Headers & Footers', 'ajs-builder' ),
			__( 'Headers & Footers', 'ajs-builder' ),
			'edit_pages',
			self::SLUG . '-templates',
			array( __CLASS__, 'render_templates' )
		);

		add_submenu_page(
			self::SLUG,
			__( 'Sections', 'ajs-builder' ),
			__( 'Sections', 'ajs-builder' ),
			'edit_pages',
			self::SLUG . '-sections',
			array( __CLASS__, 'render_sections' )
		);

		add_submenu_page(
			self::SLUG,
			__( 'AJSB Builder Settings', 'ajs-builder' ),
			__( 'Settings', 'ajs-builder' ),
			'manage_options',
			self::SLUG . '-settings',
			array( __CLASS__, 'render_settings' )
		);

		add_submenu_page(
			self::SLUG,
			__( 'About the Author', 'ajs-builder' ),
			__( 'About', 'ajs-builder' ),
			'manage_options',
			self::SLUG . '-about',
			array( __CLASS__, 'render_about' )
		);
	}

	/**
	 * Is the current screen the builder editor?
	 *
	 * @return bool
	 */
	private static function is_editor() {
		return isset( $_GET['page'] ) && self::SLUG === $_GET['page'] && isset( $_GET['action'] ) && 'edit' === $_GET['action']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Post ID being edited on the native post edit screen, if any.
	 *
	 * @return int
	 */
	private static function edit_screen_post_id() {
		global $pagenow;
		if ( 'post.php' !== $pagenow ) {
			return 0;
		}
		return isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Is the current screen the native post edit screen for a builder post type?
	 *
	 * @return bool
	 */
	private static function is_edit_screen() {
		$post_id = self::edit_screen_post_id();
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}
		$post = get_post( $post_id );
		if ( ! $post ) {
			return false;
		}
		return in_array( $post->post_type, Ajsb_Builder_Plugin::post_types(), true );
	}

	/**
	 * Add a body class on the editor screen.
	 *
	 * @param string $classes Classes.
	 * @return string
	 */
	public static function body_class( $classes ) {
		if ( self::is_editor() ) {
			$classes .= ' ajsb-builder-editor';
		}
		return $classes;
	}

	/**
	 * Render the routed admin page.
	 */
	public static function render_page() {
		$action = isset( $_GET['action'] ) ? sanitize_key( $_GET['action'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'edit' === $action ) {
			self::render_editor();
			return;
		}
		self::render_list();
	}

	/**
	 * Editor screen.
	 */
	public static function render_editor() {
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$post    = $post_id ? get_post( $post_id ) : null;

		if ( ! $post || ! current_user_can( 'edit_post', $post_id ) ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'Page not found', 'ajs-builder' ) . '</h1><p><a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Back to Builder Pages', 'ajs-builder' ) . '</a></p></div>';
			return;
		}

		$is_template = ( Ajsb_Builder_Templates::POST_TYPE === $post->post_type );
		$layout      = get_post_meta( $post_id, '_ajsb_builder_layout', true );
		$layout      = $layout ? $layout : ( $is_template ? 'canvas' : 'default' );

		self::render_app( $post, $is_template, $layout, false );
	}

	/**
	 * Render the builder app.
	 *
	 * Shared by the standalone editor screen and the embedded mode that lives
	 * inside the native post edit screen.
	 *
	 * @param WP_Post $post        Post being edited.
	 * @param bool    $is_template Whether this is an AJSB header/footer/section template.
	 * @param string  $layout      Layout meta value.
	 * @param bool    $embedded    Whether the app is embedded in the native edit screen.
	 */
	private static function render_app( $post, $is_template, $layout, $embedded = false ) {
		$post_id = (int) $post->ID;
		?>
		<div id="ajsb-app" class="ajsb-app" data-post="<?php echo esc_attr( $post_id ); ?>" data-layout="<?php echo esc_attr( $layout ); ?>"<?php echo $embedded ? ' data-embedded="1"' : ''; ?>>
			<header class="ajsb-bar">
				<div class="ajsb-bar__left">
					<a class="ajsb-bar__logo" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ); ?>" title="<?php esc_attr_e( 'AJSB Builder', 'ajs-builder' ); ?>">
						<span class="ajsb-bar__mark" aria-hidden="true">
							<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><line x1="3" y1="9" x2="21" y2="9"/><line x1="9" y1="9" x2="9" y2="21"/></svg>
						</span>
						<span class="screen-reader-text"><?php esc_html_e( 'AJSB Builder', 'ajs-builder' ); ?></span>
					</a>
					<?php if ( $embedded ) : ?>
						<a class="ajsb-embed-close" id="ajsb-embed-close" href="<?php echo esc_url( get_edit_post_link( $post_id ) ); ?>">
							<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
							<span><?php esc_html_e( 'Back to editor', 'ajs-builder' ); ?></span>
						</a>
					<?php endif; ?>
					<button type="button" class="ajsb-bar__btn" id="ajsb-toggle-panel" title="<?php esc_attr_e( 'Toggle panel', 'ajs-builder' ); ?>">
						<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><line x1="9" y1="3" x2="9" y2="21"/></svg>
					</button>
					<input type="text" class="ajsb-bar__title" id="ajsb-title" value="<?php echo esc_attr( $post->post_title ); ?>" aria-label="<?php esc_attr_e( 'Title', 'ajs-builder' ); ?>" />
				</div>
				<div class="ajsb-bar__right">
					<div class="ajsb-devices" id="ajsb-devices">
						<button type="button" class="is-active" data-device="desktop" title="<?php esc_attr_e( 'Desktop', 'ajs-builder' ); ?>">
							<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="4" width="20" height="13" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>
						</button>
						<button type="button" data-device="tablet" title="<?php esc_attr_e( 'Tablet', 'ajs-builder' ); ?>">
							<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2"><rect x="5" y="2" width="14" height="20" rx="2"/><line x1="12" y1="18" x2="12" y2="18"/></svg>
						</button>
						<button type="button" data-device="mobile" title="<?php esc_attr_e( 'Mobile', 'ajs-builder' ); ?>">
							<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2"><rect x="7" y="2" width="10" height="20" rx="2"/><line x1="12" y1="18" x2="12" y2="18"/></svg>
						</button>
					</div>
					<label class="ajsb-layout"<?php echo $is_template ? ' style="display:none"' : ''; ?>>
						<span><?php esc_html_e( 'Layout', 'ajs-builder' ); ?></span>
						<select id="ajsb-layout">
							<option value="default" <?php selected( $layout, 'default' ); ?>><?php esc_html_e( 'Theme header & footer', 'ajs-builder' ); ?></option>
							<option value="canvas" <?php selected( $layout, 'canvas' ); ?>><?php esc_html_e( 'Canvas (blank)', 'ajs-builder' ); ?></option>
						</select>
					</label>
					<button type="button" class="ajsb-bar__btn" id="ajsb-structure-toggle" title="<?php esc_attr_e( 'Structure', 'ajs-builder' ); ?>" aria-pressed="false">
						<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><line x1="9" y1="6" x2="20" y2="6"/><line x1="9" y1="12" x2="20" y2="12"/><line x1="9" y1="18" x2="20" y2="18"/><circle cx="4" cy="6" r="1.4"/><circle cx="4" cy="12" r="1.4"/><circle cx="4" cy="18" r="1.4"/></svg>
					</button>
					<?php if ( ! $is_template ) : ?>
					<button type="button" class="ajsb-bar__btn" id="ajsb-templates-toggle" title="<?php esc_attr_e( 'Templates', 'ajs-builder' ); ?>" aria-pressed="false">
						<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg>
					</button>
					<?php endif; ?>
					<a class="ajsb-bar__btn" id="ajsb-preview" href="<?php echo esc_url( get_permalink( $post_id ) ); ?>" target="_blank" rel="noopener" title="<?php esc_attr_e( 'Preview', 'ajs-builder' ); ?>">
						<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
					</a>
					<span class="ajsb-save-state" id="ajsb-state"></span>
					<button type="button" class="ajsb-bar__save" id="ajsb-save">
						<?php esc_html_e( 'Save', 'ajs-builder' ); ?>
					</button>
				</div>
			</header>

			<?php if ( $is_template ) : ?>
				<?php
				$ajsb_builder_tpl_type = Ajsb_Builder_Templates::type( $post_id );
				$ajsb_builder_tpl_hf   = ( 'section' !== $ajsb_builder_tpl_type );
				$ajsb_builder_tpl_on   = Ajsb_Builder_Templates::is_enabled( $post_id );
				?>
				<div class="ajsb-tplbar" id="ajsb-tplbar" data-tpl-type="<?php echo esc_attr( $ajsb_builder_tpl_type ); ?>">
					<span class="ajsb-tplbar__badge" id="ajsb-tpl-badge">
						<?php
						if ( 'footer' === $ajsb_builder_tpl_type ) {
							esc_html_e( 'Footer template', 'ajs-builder' );
						} elseif ( 'section' === $ajsb_builder_tpl_type ) {
							esc_html_e( 'Section template', 'ajs-builder' );
						} else {
							esc_html_e( 'Header template', 'ajs-builder' );
						}
						?>
					</span>
					<?php if ( $ajsb_builder_tpl_hf ) : ?>
						<div class="ajsb-tplbar__field ajsb-tplbar__enabled" id="ajsb-tpl-enabled-wrap">
							<span><?php esc_html_e( 'Enabled', 'ajs-builder' ); ?></span>
							<label class="ajsb-switch" title="<?php esc_attr_e( 'Turn this template on or off across the site.', 'ajs-builder' ); ?>">
								<input type="checkbox" id="ajsb-tpl-enabled" <?php checked( $ajsb_builder_tpl_on ); ?> />
								<span class="ajsb-switch__track"></span>
								<span><?php esc_html_e( 'Active', 'ajs-builder' ); ?></span>
							</label>
						</div>
						<label class="ajsb-tplbar__field">
							<span><?php esc_html_e( 'Type', 'ajs-builder' ); ?></span>
							<select id="ajsb-tpl-type">
								<option value="header" <?php selected( $ajsb_builder_tpl_type, 'header' ); ?>><?php esc_html_e( 'Header', 'ajs-builder' ); ?></option>
								<option value="footer" <?php selected( $ajsb_builder_tpl_type, 'footer' ); ?>><?php esc_html_e( 'Footer', 'ajs-builder' ); ?></option>
							</select>
						</label>
						<label class="ajsb-tplbar__field">
							<span><?php esc_html_e( 'Display on', 'ajs-builder' ); ?></span>
							<select id="ajsb-tpl-display">
								<?php $ajsb_builder_cond = Ajsb_Builder_Templates::conditions( $post_id ); ?>
								<?php foreach ( Ajsb_Builder_Templates::displays() as $ajsb_builder_key => $ajsb_builder_lab ) : ?>
									<option value="<?php echo esc_attr( $ajsb_builder_key ); ?>" <?php selected( $ajsb_builder_cond['display'], $ajsb_builder_key ); ?>><?php echo esc_html( $ajsb_builder_lab ); ?></option>
								<?php endforeach; ?>
							</select>
						</label>
						<div class="ajsb-tplbar__field ajsb-tplbar__pages" id="ajsb-tpl-pages-wrap" hidden>
							<span><?php esc_html_e( 'Pages', 'ajs-builder' ); ?></span>
							<div class="ajsb-dd" id="ajsb-tpl-pages">
								<button type="button" class="ajsb-dd__toggle" id="ajsb-tpl-pages-toggle" aria-expanded="false" aria-haspopup="true">
									<span class="ajsb-dd__value" id="ajsb-tpl-pages-label"><?php esc_html_e( 'Select pages…', 'ajs-builder' ); ?></span>
									<svg class="ajsb-dd__chev" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"/></svg>
								</button>
								<div class="ajsb-dd__menu" id="ajsb-tpl-pages-menu" hidden>
									<input type="search" class="ajsb-dd__search" id="ajsb-tpl-pages-search" placeholder="<?php esc_attr_e( 'Search pages…', 'ajs-builder' ); ?>" />
									<div class="ajsb-dd__list">
										<?php foreach ( Ajsb_Builder_Templates::choices() as $ajsb_builder_group => $ajsb_builder_items ) : ?>
											<div class="ajsb-dd__groupblock">
												<div class="ajsb-dd__group"><?php echo esc_html( $ajsb_builder_group ); ?></div>
												<?php foreach ( $ajsb_builder_items as $ajsb_builder_item ) : ?>
													<label class="ajsb-dd__opt" data-label="<?php echo esc_attr( strtolower( $ajsb_builder_item->post_title ) ); ?>">
														<input type="checkbox" value="<?php echo esc_attr( $ajsb_builder_item->ID ); ?>" <?php checked( in_array( (int) $ajsb_builder_item->ID, $ajsb_builder_cond['ids'], true ) ); ?> />
														<span><?php echo esc_html( $ajsb_builder_item->post_title ? $ajsb_builder_item->post_title : __( '(no title)', 'ajs-builder' ) ); ?></span>
													</label>
												<?php endforeach; ?>
											</div>
										<?php endforeach; ?>
									</div>
								</div>
							</div>
						</div>
						<div class="ajsb-tplbar__field ajsb-tplbar__sticky" id="ajsb-tpl-sticky-wrap"<?php echo 'header' === $ajsb_builder_tpl_type ? '' : ' hidden'; ?>>
							<span><?php esc_html_e( 'Sticky', 'ajs-builder' ); ?></span>
							<label class="ajsb-switch" title="<?php esc_attr_e( 'Keep this header pinned to the top while scrolling', 'ajs-builder' ); ?>">
								<input type="checkbox" id="ajsb-tpl-sticky" <?php checked( Ajsb_Builder_Templates::sticky( $post_id ) ); ?> />
								<span class="ajsb-switch__track"></span>
								<span><?php esc_html_e( 'Stick to top', 'ajs-builder' ); ?></span>
							</label>
						</div>
						<label class="ajsb-tplbar__field ajsb-tplbar__class">
							<span><?php esc_html_e( 'CSS class', 'ajs-builder' ); ?></span>
							<input type="text" id="ajsb-tpl-class" value="<?php echo esc_attr( Ajsb_Builder_Templates::classes( $post_id ) ); ?>" placeholder="<?php esc_attr_e( 'e.g. site-header, is-dark', 'ajs-builder' ); ?>" spellcheck="false" />
						</label>
						<span class="ajsb-tplbar__hint"><?php esc_html_e( 'Design the template below, choose where it appears, then Save to apply.', 'ajs-builder' ); ?></span>
					<?php else : ?>
						<span class="ajsb-tplbar__hint"><?php esc_html_e( 'A reusable block. Save it, then insert it from the Templates panel on any page.', 'ajs-builder' ); ?></span>
					<?php endif; ?>
				</div>

			<?php endif; ?>

			<div class="ajsb-body">
				<aside class="ajsb-panel" id="ajsb-panel">
					<div class="ajsb-panel__head">
						<button type="button" class="ajsb-panel__back" id="ajsb-back" hidden>
							<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
						</button>
						<span class="ajsb-panel__title" id="ajsb-panel-title"><?php esc_html_e( 'Modules', 'ajs-builder' ); ?></span>
						<input type="search" class="ajsb-panel__search" id="ajsb-search" placeholder="<?php esc_attr_e( 'Search…', 'ajs-builder' ); ?>" />
					</div>
					<div class="ajsb-panel__body" id="ajsb-panel-body"></div>
				</aside>

				<main class="ajs-canvas" id="ajs-canvas">
					<div class="ajs-canvas__frame" id="ajsb-frame-wrap">
						<iframe id="ajsb-frame" title="<?php esc_attr_e( 'Page preview', 'ajs-builder' ); ?>"></iframe>
						<div class="ajs-canvas__loading" id="ajsb-loading"><span class="ajsb-spinner"></span></div>
					</div>
				</main>

				<div class="ajsb-structure" id="ajsb-structure" hidden>
					<div class="ajsb-structure__head">
						<span class="ajsb-structure__title"><?php esc_html_e( 'Structure', 'ajs-builder' ); ?></span>
						<button type="button" class="ajsb-structure__close" id="ajsb-structure-close" aria-label="<?php esc_attr_e( 'Close', 'ajs-builder' ); ?>">
							<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><line x1="6" y1="6" x2="18" y2="18"/><line x1="18" y1="6" x2="6" y2="18"/></svg>
						</button>
					</div>
					<div class="ajsb-structure__body" id="ajsb-structure-body"></div>
				</div>

				<?php if ( ! $is_template ) : ?>
				<div class="ajsb-lib" id="ajsb-lib" hidden>
					<div class="ajsb-lib__head">
						<span class="ajsb-lib__title"><?php esc_html_e( 'Templates', 'ajs-builder' ); ?></span>
						<button type="button" class="ajsb-lib__close" id="ajsb-lib-close" aria-label="<?php esc_attr_e( 'Close', 'ajs-builder' ); ?>">
							<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><line x1="6" y1="6" x2="18" y2="18"/><line x1="18" y1="6" x2="6" y2="18"/></svg>
						</button>
					</div>
					<div class="ajsb-lib__hint"><?php esc_html_e( 'Insert a saved template into this page, save or export this whole page, or import a JSON file.', 'ajs-builder' ); ?></div>
					<div class="ajsb-lib__body" id="ajsb-lib-body"></div>
					<div class="ajsb-lib__page">
						<span class="ajsb-lib__pagetitle"><?php esc_html_e( 'This page', 'ajs-builder' ); ?></span>
						<div class="ajsb-lib__pageacts">
							<?php if ( current_user_can( 'publish_pages' ) ) : ?>
							<button type="button" class="ajsb-lib__pagebtn" id="ajsb-page-save-tpl"><?php esc_html_e( 'Save as template', 'ajs-builder' ); ?></button>
							<?php endif; ?>
							<button type="button" class="ajsb-lib__pagebtn" id="ajsb-page-export"><?php esc_html_e( 'Export', 'ajs-builder' ); ?></button>
							<label class="ajsb-lib__pagebtn">
								<input type="file" id="ajsb-page-import" accept="application/json,.json" hidden />
								<?php esc_html_e( 'Import', 'ajs-builder' ); ?>
							</label>
						</div>
					</div>
					<?php if ( current_user_can( 'publish_pages' ) ) : ?>
					<div class="ajsb-lib__foot">
						<label class="ajsb-lib__import">
							<input type="file" id="ajsb-lib-import" accept="application/json,.json" hidden />
							<span class="ajsb-lib__importbtn"><?php esc_html_e( 'Import JSON…', 'ajs-builder' ); ?></span>
						</label>
					</div>
					<?php endif; ?>
				</div>
				<?php endif; ?>
			</div>

			<div class="ajsb-toast" id="ajsb-toast" hidden></div>
		</div>
		<?php
	}

	/**
	 * List screen.
	 */
	public static function render_list() {
		$types = Ajsb_Builder_Plugin::post_types();
		$pages = get_posts(
			array(
				'post_type'      => $types,
				'posts_per_page' => 100,
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'orderby'        => 'modified',
				'order'          => 'DESC',
			)
		);
		?>
		<div class="wrap ajsb-list">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'AJSB Builder', 'ajs-builder' ); ?></h1>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ajsb-list__new">
				<input type="hidden" name="action" value="ajsb_builder_new" />
				<?php wp_nonce_field( 'ajsb_builder_new' ); ?>
				<input type="text" name="title" placeholder="<?php esc_attr_e( 'New page title…', 'ajs-builder' ); ?>" required />
				<button type="submit" class="page-title-action"><?php esc_html_e( 'Create & edit', 'ajs-builder' ); ?></button>
			</form>
			<hr class="wp-header-end" />

			<p class="ajsb-list__intro"><?php esc_html_e( 'Build beautiful pages visually with drag & drop modules. Click a page below to open the visual editor.', 'ajs-builder' ); ?></p>

			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Title', 'ajs-builder' ); ?></th>
						<th><?php esc_html_e( 'Type', 'ajs-builder' ); ?></th>
						<th><?php esc_html_e( 'Builder', 'ajs-builder' ); ?></th>
						<th><?php esc_html_e( 'Modified', 'ajs-builder' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'ajs-builder' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( ! $pages ) : ?>
						<tr><td colspan="5"><?php esc_html_e( 'No pages yet. Create one above to get started.', 'ajs-builder' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $pages as $page ) : ?>
							<?php $on = Ajsb_Builder_Document::is_enabled( $page->ID ); ?>
							<tr>
								<td><strong><a href="<?php echo esc_url( self::editor_url( $page->ID ) ); ?>"><?php echo esc_html( $page->post_title ? $page->post_title : __( '(no title)', 'ajs-builder' ) ); ?></a></strong></td>
								<td><?php echo esc_html( $page->post_type ); ?></td>
								<td>
									<?php if ( $on ) : ?>
										<span class="ajsb-badge ajsb-badge--on"><?php esc_html_e( 'Active', 'ajs-builder' ); ?></span>
									<?php else : ?>
										<span class="ajsb-badge"><?php esc_html_e( 'Not built', 'ajs-builder' ); ?></span>
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( get_the_modified_date( 'M j, Y', $page ) ); ?></td>
								<td>
									<a class="button button-primary button-small" href="<?php echo esc_url( self::editor_url( $page->ID ) ); ?>"><?php esc_html_e( 'Edit with Builder', 'ajs-builder' ); ?></a>
									<?php if ( $on ) : ?>
										<a class="button button-small" href="<?php echo esc_url( get_permalink( $page->ID ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View', 'ajs-builder' ); ?></a>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Settings screen.
	 */
	public static function render_settings() {
		$s             = Ajsb_Builder_Settings::all();
		$post_types    = Ajsb_Builder_Settings::available_post_types();
		$enabled_types = (array) $s['post_types'];
		$disabled      = (array) $s['disabled_modules'];
		$modules       = Ajsb_Builder_Widgets::all();
		$groups        = Ajsb_Builder_Widgets::groups();
		$updated       = isset( $_GET['updated'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$cleared       = isset( $_GET['cache_cleared'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$cache_on      = ! empty( $s['browser_cache'] );
		$cache_ok      = Ajsb_Builder_Cache::rules_active();
		$last_cleared  = Ajsb_Builder_Cache::last_cleared();
		$clear_url     = wp_nonce_url( admin_url( 'admin-post.php?action=ajsb_builder_clear_cache' ), 'ajsb_builder_clear_cache' );
		?>
		<div class="wrap ajsb-admin">
			<h1><?php esc_html_e( 'AJSB Builder — Settings', 'ajs-builder' ); ?></h1>

			<?php if ( $updated ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'ajs-builder' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $cleared ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Cache cleared. Visitors will download fresh copies of the builder CSS and JavaScript.', 'ajs-builder' ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! empty( $s['opt_compress'] ) && ! Ajsb_Builder_Optimize::compression_active() ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'GZIP compression is on, but the rules could not be added to the site .htaccess (the file is not writable, or the server does not use .htaccess). Enable compression in the server config instead.', 'ajs-builder' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $cache_on && ! $cache_ok ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'Browser cache is on, but the cache rules could not be written. Check that wp-content/uploads/ajsb-builder/cache is writable, then save the settings again.', 'ajs-builder' ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="ajsb_builder_save_settings" />
				<?php wp_nonce_field( 'ajsb_builder_settings' ); ?>

				<div class="ajsb-savebar">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save settings', 'ajs-builder' ); ?></button>
				</div>

				<div class="ajsb-card">
					<h2><?php esc_html_e( 'General', 'ajs-builder' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="ajsb-container-width"><?php esc_html_e( 'Site container width', 'ajs-builder' ); ?></label></th>
							<td>
								<input type="number" min="0" max="4000" step="10" id="ajsb-container-width" name="container_width" value="<?php echo esc_attr( $s['container_width'] ); ?>" class="small-text" placeholder="1200" />
								<span class="ajsb-unit">px</span>
								<p class="description"><?php esc_html_e( 'Max width of the "boxed" area used by builder sections. Set to 0 to keep the theme default (1200px).', 'ajs-builder' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="ajsb-default-width"><?php esc_html_e( 'Default content width', 'ajs-builder' ); ?></label></th>
							<td>
								<select id="ajsb-default-width" name="default_content_width">
									<option value="boxed" <?php selected( 'boxed', $s['default_content_width'] ); ?>><?php esc_html_e( 'Boxed', 'ajs-builder' ); ?></option>
									<option value="full" <?php selected( 'full', $s['default_content_width'] ); ?>><?php esc_html_e( 'Full width', 'ajs-builder' ); ?></option>
								</select>
								<p class="description"><?php esc_html_e( 'Applied to new sections when no content width is chosen.', 'ajs-builder' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Custom CSS', 'ajs-builder' ); ?></th>
							<td>
								<p class="description"><?php esc_html_e( 'Add your own CSS with the WordPress tools: Appearance > Customize > Additional CSS, or Appearance > Editor > Styles > Additional CSS in block themes. Builder elements can be targeted with the CSS class and CSS ID fields in each element\'s Advanced tab.', 'ajs-builder' ); ?></p>
							</td>
						</tr>
					</table>
				</div>

				<div class="ajsb-card">
					<h2><?php esc_html_e( 'Performance', 'ajs-builder' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Browser cache', 'ajs-builder' ); ?></th>
							<td>
								<label class="ajsb-check">
									<input type="checkbox" name="browser_cache" value="1" <?php checked( $cache_on ); ?> />
									<span><?php esc_html_e( 'Let browsers keep builder CSS and JavaScript', 'ajs-builder' ); ?></span>
								</label>
								<p class="description"><?php esc_html_e( 'Visitors download the builder files once and reuse them for up to a year. The global style is also served as a cached file instead of inside every page. Files still update right away when they change.', 'ajs-builder' ); ?></p>
								<?php if ( ! Ajsb_Builder_Cache::server_reads_htaccess() ) : ?>
									<p class="description"><strong><?php esc_html_e( 'Note:', 'ajs-builder' ); ?></strong> <?php esc_html_e( 'This server does not appear to use .htaccess files (e.g. Nginx). Add a long Cache-Control header for /wp-content/uploads/ajsb-builder/cache/ in the server config instead.', 'ajs-builder' ); ?></p>
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Optimize output', 'ajs-builder' ); ?></th>
							<td>
								<?php
								$opt_fields = array(
									'opt_minify_html' => array( __( 'Minify HTML', 'ajs-builder' ), __( 'Removes comments and extra spaces from the page. Spacing you can see is kept, and code, pre and textarea blocks are left as written. Requires WordPress 6.9 or later.', 'ajs-builder' ) ),
									'opt_minify_css'  => array( __( 'Minify CSS', 'ajs-builder' ), __( 'Serves smaller copies of local stylesheets with comments and spaces removed.', 'ajs-builder' ) ),
									'opt_merge_css'   => array( __( 'Merge CSS files', 'ajs-builder' ), __( 'Joins neighbouring stylesheets into one file, keeping their order.', 'ajs-builder' ) ),
									'opt_compress'    => array( __( 'GZIP compression', 'ajs-builder' ), __( 'Compresses pages, CSS, JavaScript, SVG and fonts on the way to the browser (adds rules to the site .htaccess).', 'ajs-builder' ) ),
								);
								?>
								<?php foreach ( $opt_fields as $opt_key => $opt_field ) : ?>
									<label class="ajsb-check">
										<input type="checkbox" name="<?php echo esc_attr( $opt_key ); ?>" value="1" <?php checked( ! empty( $s[ $opt_key ] ) ); ?> />
										<span><?php echo esc_html( $opt_field[0] ); ?></span>
									</label>
									<p class="description" style="margin:2px 0 10px 26px;"><?php echo esc_html( $opt_field[1] ); ?></p>
								<?php endforeach; ?>
								<p class="description">
									<?php esc_html_e( 'Your original files are never changed. Untick an option and save to go straight back to the original output.', 'ajs-builder' ); ?>
									<?php esc_html_e( 'Files that another plugin or the theme loads in a special way (inline, async, deferred, translated or with inline data) are always left alone.', 'ajs-builder' ); ?>
								</p>
								<p class="description">
									<?php
									printf(
										/* translators: %s: query string. */
										esc_html__( 'To compare, open any page with %s added to the URL to see it without optimization.', 'ajs-builder' ),
										'<code>?ajsb_builder_nooptimize=1</code>'
									);
									?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="ajsb-opt-exclude"><?php esc_html_e( 'Exclude files', 'ajs-builder' ); ?></label></th>
							<td>
								<textarea id="ajsb-opt-exclude" name="opt_exclude" rows="4" class="large-text code" spellcheck="false" placeholder="contact-form-7&#10;/plugins/some-plugin/"><?php echo esc_textarea( (string) $s['opt_exclude'] ); ?></textarea>
								<p class="description"><?php esc_html_e( 'One per line: a stylesheet handle or part of a file URL. These files are never minified or merged. Use it if something looks different with optimization on.', 'ajs-builder' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Clear cache', 'ajs-builder' ); ?></th>
							<td>
								<a class="button" href="<?php echo esc_url( $clear_url ); ?>"><?php esc_html_e( 'Clear cache', 'ajs-builder' ); ?></a>
								<p class="description">
									<?php esc_html_e( 'Deletes generated, minified and merged files and stored image sizes, and makes every browser download fresh builder files. Use it if a page looks out of date. If you also use a page-cache plugin, clear that cache too.', 'ajs-builder' ); ?>
									<?php if ( $last_cleared ) : ?>
										<br />
										<?php
										/* translators: %s: human-readable time difference, e.g. "5 mins". */
										printf( esc_html__( 'Last cleared %s ago.', 'ajs-builder' ), esc_html( human_time_diff( $last_cleared ) ) );
										?>
									<?php endif; ?>
								</p>
							</td>
						</tr>
					</table>
				</div>

				<?php self::render_design_presets_card(); ?>

				<?php self::render_styling_cards(); ?>

				<div class="ajsb-card">
					<h2><?php esc_html_e( 'Post types', 'ajs-builder' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Choose where the builder and its modules can be used. The "Edit with Builder" link appears for these.', 'ajs-builder' ); ?></p>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Use builder for', 'ajs-builder' ); ?></th>
							<td>
								<div class="ajsb-posttypes">
									<?php foreach ( $post_types as $slug => $label ) : ?>
										<label class="ajsb-check">
											<input type="checkbox" name="post_types[]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( in_array( $slug, $enabled_types, true ) ); ?> />
											<span><?php echo esc_html( $label ); ?> <code><?php echo esc_html( $slug ); ?></code></span>
										</label>
									<?php endforeach; ?>
								</div>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="ajsb-default-editor"><?php esc_html_e( 'Default editor', 'ajs-builder' ); ?></label></th>
							<td>
								<select id="ajsb-default-editor" name="default_editor">
									<option value="builder" <?php selected( 'builder', Ajsb_Builder_Settings::get( 'default_editor', 'builder' ) ); ?>><?php esc_html_e( 'AJSB Builder', 'ajs-builder' ); ?></option>
									<option value="classic" <?php selected( 'classic', Ajsb_Builder_Settings::get( 'default_editor', 'builder' ) ); ?>><?php esc_html_e( 'Classic / Block Editor', 'ajs-builder' ); ?></option>
								</select>
								<p class="description"><?php esc_html_e( 'Choose which editor opens by default when you click "Edit" on a supported post type. You can always switch using the "AJSB Builder" box on the edit screen.', 'ajs-builder' ); ?></p>
							</td>
						</tr>
					</table>
				</div>

				<div class="ajsb-card">
					<h2><?php esc_html_e( 'Available modules', 'ajs-builder' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Uncheck a module to hide it from the editor. Pages already using it keep rendering it.', 'ajs-builder' ); ?></p>
					<?php foreach ( $groups as $gkey => $glabel ) : ?>
						<?php
						$in_group = array();
						foreach ( $modules as $type => $def ) {
							$def_group = isset( $def['group'] ) ? $def['group'] : 'layout';
							if ( $def_group === $gkey ) {
								$in_group[ $type ] = $def;
							}
						}
						if ( ! $in_group ) {
							continue;
						}
						?>
						<details class="ajsb-modgroup" open>
							<summary class="ajsb-modgroup__summary">
								<span class="ajsb-modgroup__title"><?php echo esc_html( $glabel ); ?></span>
								<span class="ajsb-modgroup__count"><?php echo (int) count( $in_group ); ?></span>
								<span class="ajsb-modgroup__chev" aria-hidden="true"></span>
							</summary>
							<div class="ajsb-modgrid">
								<?php foreach ( $in_group as $type => $def ) : ?>
									<?php $on = ! in_array( $type, $disabled, true ); ?>
									<label class="ajsb-modcard<?php echo $on ? '' : ' is-off'; ?>">
										<input type="checkbox" name="enabled_modules[]" value="<?php echo esc_attr( $type ); ?>" <?php checked( $on ); ?> />
										<span class="ajsb-modcard__ico"><?php echo Ajsb_Builder_Icons::module_svg( $type ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
										<span class="ajsb-modcard__name"><?php echo esc_html( $def['title'] ); ?></span>
										<span class="ajsb-modcard__dot" aria-hidden="true"></span>
									</label>
								<?php endforeach; ?>
							</div>
						</details>
					<?php endforeach; ?>
				</div>

				<button type="submit" class="button button-primary"><?php esc_html_e( 'Save settings', 'ajs-builder' ); ?></button>
			</form>
		</div>
		<?php
	}

	/**
	 * Render the "Design Presets" settings card.
	 */
	private static function render_design_presets_card() {
		?>
		<div class="ajsb-card">
			<h2><?php esc_html_e( 'Design Presets', 'ajs-builder' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Apply a ready-made look to every field below, then click Save. You can also save your current styling as a reusable preset.', 'ajs-builder' ); ?></p>
			<div class="ajsb-flex-row">
				<select id="ajsb-style-preset" class="regular-text">
					<option value=""><?php esc_html_e( '— Apply a preset —', 'ajs-builder' ); ?></option>
					<?php foreach ( Ajsb_Builder_Styles::presets() as $name => $preset ) : ?>
						<option value="<?php echo esc_attr( $name ); ?>" data-tokens="<?php echo esc_attr( wp_json_encode( $preset ) ); ?>"><?php echo esc_html( $name ); ?></option>
					<?php endforeach; ?>
				</select>
				<input type="text" name="preset_name" class="regular-text" placeholder="<?php esc_attr_e( 'New preset name', 'ajs-builder' ); ?>" />
				<label class="ajsb-inline-check"><input type="checkbox" name="save_preset" value="1" /> <?php esc_html_e( 'Save current styling as this preset', 'ajs-builder' ); ?></label>
			</div>
			<?php
			$saved = Ajsb_Builder_Settings::get( 'style_presets', array() );
			if ( is_array( $saved ) && $saved ) :
				?>
				<div class="ajsb-flex-row">
					<select id="ajsb-delete-preset" name="delete_preset">
						<option value=""><?php esc_html_e( '— Delete a saved preset —', 'ajs-builder' ); ?></option>
						<?php foreach ( array_keys( $saved ) as $name ) : ?>
							<option value="<?php echo esc_attr( $name ); ?>"><?php echo esc_html( $name ); ?></option>
						<?php endforeach; ?>
					</select>
					<span class="description"><?php esc_html_e( 'Selected preset is removed when you save.', 'ajs-builder' ); ?></span>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render the "Global Styling" settings cards.
	 */
	private static function render_styling_cards() {
		$tokens = Ajsb_Builder_Styles::tokens();

		$colors = array(
			'style_color_primary'      => __( 'Primary', 'ajs-builder' ),
			'style_color_primary_dark' => __( 'Primary dark / hover', 'ajs-builder' ),
			'style_color_accent'       => __( 'Accent', 'ajs-builder' ),
			'style_color_ink'          => __( 'Headings', 'ajs-builder' ),
			'style_color_body'         => __( 'Body text', 'ajs-builder' ),
			'style_color_muted'        => __( 'Muted text', 'ajs-builder' ),
			'style_color_bg'           => __( 'Page background', 'ajs-builder' ),
			'style_color_surface'      => __( 'Surfaces / cards', 'ajs-builder' ),
			'style_color_border'       => __( 'Borders', 'ajs-builder' ),
			'style_color_dark'         => __( 'Dark / footer', 'ajs-builder' ),
			'style_color_dark_soft'    => __( 'Dark soft', 'ajs-builder' ),
		);

		$weights = array( 300 => '300', 400 => '400', 500 => '500', 600 => '600', 700 => '700', 800 => '800', 900 => '900' );

		$font_stacks = array(
			'system-ui, -apple-system, "Segoe UI", Roboto, Helvetica, Arial, sans-serif',
			'Georgia, "Times New Roman", Times, serif',
			'"Helvetica Neue", Helvetica, Arial, sans-serif',
			'Verdana, Geneva, Tahoma, sans-serif',
			'ui-monospace, SFMono-Regular, Menlo, Consolas, monospace',
		);
		?>
		<datalist id="ajsb-font-stacks">
			<?php foreach ( $font_stacks as $stack ) : ?>
				<option value="<?php echo esc_attr( $stack ); ?>"></option>
			<?php endforeach; ?>
		</datalist>

		<div class="ajsb-card">
			<h2><?php esc_html_e( 'Global Colors', 'ajs-builder' ); ?></h2>
			<p class="description"><?php esc_html_e( 'These colors become the site palette for builder pages and header/footer templates (buttons, links, accents, borders and more).', 'ajs-builder' ); ?></p>
			<div class="ajsb-style-grid">
				<?php foreach ( $colors as $key => $label ) : ?>
					<div class="ajsb-style-field">
						<label for="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label>
						<input
							type="text"
							class="ajsb-color-field"
							id="<?php echo esc_attr( $key ); ?>"
							name="<?php echo esc_attr( $key ); ?>"
							value="<?php echo esc_attr( $tokens[ $key ] ); ?>"
							data-default-color="<?php echo esc_attr( Ajsb_Builder_Styles::default_for( $key ) ); ?>"
						/>
					</div>
				<?php endforeach; ?>
			</div>
		</div>

		<div class="ajsb-card">
			<h2><?php esc_html_e( 'Typography', 'ajs-builder' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="style_font_body"><?php esc_html_e( 'Body font family', 'ajs-builder' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" id="style_font_body" name="style_font_body" list="ajsb-font-stacks" value="<?php echo esc_attr( $tokens['style_font_body'] ); ?>" placeholder="<?php esc_attr_e( 'Inherit from theme', 'ajs-builder' ); ?>" />
						<p class="description"><?php esc_html_e( 'Leave blank to use the theme font. Pick a safe stack from the list or paste your own.', 'ajs-builder' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="style_font_heading"><?php esc_html_e( 'Heading font family', 'ajs-builder' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" id="style_font_heading" name="style_font_heading" list="ajsb-font-stacks" value="<?php echo esc_attr( $tokens['style_font_heading'] ); ?>" placeholder="<?php esc_attr_e( 'Inherit from body', 'ajs-builder' ); ?>" />
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="style_font_size"><?php esc_html_e( 'Base font size', 'ajs-builder' ); ?></label></th>
					<td>
						<input type="number" min="8" max="72" step="1" class="small-text" id="style_font_size" name="style_font_size" value="<?php echo esc_attr( $tokens['style_font_size'] ); ?>" />
						<span class="ajsb-unit">px</span>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Font weight & line height', 'ajs-builder' ); ?></th>
					<td>
						<div class="ajsb-inline-fields">
							<label class="ajsb-inline-field">
								<span><?php esc_html_e( 'Body weight', 'ajs-builder' ); ?></span>
								<select name="style_font_weight_body">
									<?php foreach ( $weights as $value => $text ) : ?>
										<option value="<?php echo esc_attr( $value ); ?>" <?php selected( (int) $tokens['style_font_weight_body'], $value ); ?>><?php echo esc_html( $text ); ?></option>
									<?php endforeach; ?>
								</select>
							</label>
							<label class="ajsb-inline-field">
								<span><?php esc_html_e( 'Heading weight', 'ajs-builder' ); ?></span>
								<select name="style_font_weight_heading">
									<?php foreach ( $weights as $value => $text ) : ?>
										<option value="<?php echo esc_attr( $value ); ?>" <?php selected( (int) $tokens['style_font_weight_heading'], $value ); ?>><?php echo esc_html( $text ); ?></option>
									<?php endforeach; ?>
								</select>
							</label>
							<label class="ajsb-inline-field">
								<span><?php esc_html_e( 'Body line height', 'ajs-builder' ); ?></span>
								<input type="number" min="0.8" max="3" step="0.05" name="style_line_height_body" value="<?php echo esc_attr( $tokens['style_line_height_body'] ); ?>" />
							</label>
							<label class="ajsb-inline-field">
								<span><?php esc_html_e( 'Heading line height', 'ajs-builder' ); ?></span>
								<input type="number" min="0.8" max="3" step="0.05" name="style_line_height_heading" value="<?php echo esc_attr( $tokens['style_line_height_heading'] ); ?>" />
							</label>
						</div>
					</td>
				</tr>
			</table>
		</div>

		<div class="ajsb-card">
			<h2><?php esc_html_e( 'Links & Buttons', 'ajs-builder' ); ?></h2>
			<div class="ajsb-style-grid">
				<div class="ajsb-style-field">
					<label for="style_link"><?php esc_html_e( 'Link', 'ajs-builder' ); ?></label>
					<input type="text" class="ajsb-color-field" id="style_link" name="style_link" value="<?php echo esc_attr( $tokens['style_link'] ); ?>" data-default-color="<?php echo esc_attr( Ajsb_Builder_Styles::default_for( 'style_link' ) ); ?>" />
				</div>
				<div class="ajsb-style-field">
					<label for="style_link_hover"><?php esc_html_e( 'Link hover', 'ajs-builder' ); ?></label>
					<input type="text" class="ajsb-color-field" id="style_link_hover" name="style_link_hover" value="<?php echo esc_attr( $tokens['style_link_hover'] ); ?>" data-default-color="<?php echo esc_attr( Ajsb_Builder_Styles::default_for( 'style_link_hover' ) ); ?>" />
				</div>
				<div class="ajsb-style-field">
					<label for="style_button_bg"><?php esc_html_e( 'Button background', 'ajs-builder' ); ?></label>
					<input type="text" class="ajsb-color-field" id="style_button_bg" name="style_button_bg" value="<?php echo esc_attr( $tokens['style_button_bg'] ); ?>" data-default-color="<?php echo esc_attr( Ajsb_Builder_Styles::default_for( 'style_button_bg' ) ); ?>" />
				</div>
				<div class="ajsb-style-field">
					<label for="style_button_hover_bg"><?php esc_html_e( 'Button hover', 'ajs-builder' ); ?></label>
					<input type="text" class="ajsb-color-field" id="style_button_hover_bg" name="style_button_hover_bg" value="<?php echo esc_attr( $tokens['style_button_hover_bg'] ); ?>" data-default-color="<?php echo esc_attr( Ajsb_Builder_Styles::default_for( 'style_button_hover_bg' ) ); ?>" />
				</div>
				<div class="ajsb-style-field">
					<label for="style_button_text"><?php esc_html_e( 'Button text', 'ajs-builder' ); ?></label>
					<input type="text" class="ajsb-color-field" id="style_button_text" name="style_button_text" value="<?php echo esc_attr( $tokens['style_button_text'] ); ?>" data-default-color="<?php echo esc_attr( Ajsb_Builder_Styles::default_for( 'style_button_text' ) ); ?>" />
				</div>
				<div class="ajsb-style-field">
					<label for="style_button_radius"><?php esc_html_e( 'Button radius', 'ajs-builder' ); ?></label>
					<input type="number" min="0" max="80" step="1" id="style_button_radius" name="style_button_radius" value="<?php echo esc_attr( $tokens['style_button_radius'] ); ?>" />
					<span class="ajsb-unit">px</span>
				</div>
			</div>
		</div>

		<div class="ajsb-card">
			<h2><?php esc_html_e( 'Borders, Shadow & Spacing', 'ajs-builder' ); ?></h2>
			<div class="ajsb-style-grid">
				<div class="ajsb-style-field">
					<label for="style_radius"><?php esc_html_e( 'Corner radius', 'ajs-builder' ); ?></label>
					<input type="number" min="0" max="80" step="1" id="style_radius" name="style_radius" value="<?php echo esc_attr( $tokens['style_radius'] ); ?>" />
					<span class="ajsb-unit">px</span>
				</div>
				<div class="ajsb-style-field">
					<label for="style_space"><?php esc_html_e( 'Base spacing', 'ajs-builder' ); ?></label>
					<input type="number" min="0" max="200" step="1" id="style_space" name="style_space" value="<?php echo esc_attr( $tokens['style_space'] ); ?>" />
					<span class="ajsb-unit">px</span>
				</div>
				<div class="ajsb-style-field">
					<label for="style_shadow"><?php esc_html_e( 'Shadow', 'ajs-builder' ); ?></label>
					<select id="style_shadow" name="style_shadow">
						<?php foreach ( Ajsb_Builder_Styles::shadows() as $slug => $value ) : ?>
							<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $tokens['style_shadow'], $slug ); ?>><?php echo esc_html( ucfirst( $slug ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
			</div>
		</div>

		<div class="ajsb-card">
			<h2><?php esc_html_e( 'Google Fonts', 'ajs-builder' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="style_google_fonts"><?php esc_html_e( 'Font families', 'ajs-builder' ); ?></label></th>
					<td>
						<input type="text" class="large-text" id="style_google_fonts" name="style_google_fonts" value="<?php echo esc_attr( $tokens['style_google_fonts'] ); ?>" placeholder="Inter, Playfair Display" />
						<p class="description"><?php esc_html_e( 'Optional. Names of up to five Google Fonts families, separated by commas. They are loaded from Google on pages that use the builder; leave empty to load nothing. Then use the same name in the font fields above.', 'ajs-builder' ); ?></p>
					</td>
				</tr>
			</table>
		</div>
		<?php
	}

	/**
	 * About screen: plugin intro, author details and contact form.
	 */
	public static function render_about() {
		$sent   = isset( $_GET['sent'] ) ? sanitize_key( wp_unslash( $_GET['sent'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$author = array(
			'name'  => 'Atish Bachhar',
			'role'  => 'Web Developer',
			'email' => 'atishbachhar@gmail.com',
			'url'   => 'https://atish.co.in',
			'phone' => '+91 7362977273',
		);
		$to     = 'atishbachhar@gmail.com';
		?>
		<div class="wrap ajsb-admin">
			<h1><?php esc_html_e( 'About', 'ajs-builder' ); ?></h1>

			<div class="ajsb-card ajsb-about-intro">
				<h2><?php esc_html_e( 'About Plugin', 'ajs-builder' ); ?></h2>
				<p><?php esc_html_e( 'AJSB Builder is a lightweight, dependency-free visual page builder for WordPress. Drag sections, columns and modules onto a live canvas and design pages visually — no shortcodes, no coding and no external services.', 'ajs-builder' ); ?></p>
				<p><a href="<?php echo esc_url( AJSB_BUILDER_URL . 'docs/index.html' ); ?>" class="button button-primary" target="_blank" rel="noopener"><?php esc_html_e( 'View Documentation', 'ajs-builder' ); ?></a></p>
				<ul class="ajsb-about-features">
					<li><?php esc_html_e( 'Drag & drop sections, columns and 24+ ready-made modules', 'ajs-builder' ); ?></li>
					<li><?php esc_html_e( 'Live preview with per-device visibility controls', 'ajs-builder' ); ?></li>
					<li><?php esc_html_e( 'Reusable headers & footers with display conditions', 'ajs-builder' ); ?></li>
					<li><?php esc_html_e( 'WooCommerce modules: product grid, carousel and category tabs', 'ajs-builder' ); ?></li>
					<li><?php esc_html_e( 'Global colors, typography, buttons and reusable design presets', 'ajs-builder' ); ?></li>
					<li><?php esc_html_e( 'Global container width, performance options and module on/off controls', 'ajs-builder' ); ?></li>
					<li><?php esc_html_e( 'Works with pages, posts and custom post types', 'ajs-builder' ); ?></li>
				</ul>
			</div>

			<div class="ajsb-about">
				<div class="ajsb-about__card">
					<div class="ajsb-about__avatar"><?php echo esc_html( strtoupper( substr( $author['name'], 0, 1 ) ) ); ?></div>
					<h2><?php echo esc_html( $author['name'] ); ?></h2>
					<p class="ajsb-about__role"><?php echo esc_html( $author['role'] ); ?></p>
					<ul class="ajsb-about__list">
						<li><span class="dashicons dashicons-email"></span><a href="mailto:<?php echo esc_attr( $author['email'] ); ?>"><?php echo esc_html( $author['email'] ); ?></a></li>
						<li><span class="dashicons dashicons-admin-links"></span><a href="<?php echo esc_url( $author['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $author['url'] ); ?></a></li>
						<li><span class="dashicons dashicons-phone"></span><a href="tel:<?php echo esc_attr( preg_replace( '/[^0-9+]/', '', $author['phone'] ) ); ?>"><?php echo esc_html( $author['phone'] ); ?></a></li>
					</ul>
					<p class="ajsb-about__version"><?php printf( /* translators: %s: plugin version. */ esc_html__( 'AJSB Builder v%s', 'ajs-builder' ), esc_html( AJSB_BUILDER_VERSION ) ); ?></p>
				</div>

				<div class="ajsb-card">
					<h2><?php esc_html_e( 'Send a message', 'ajs-builder' ); ?></h2>
					<p class="description">
						<?php
						printf(
							/* translators: %s: recipient email address. */
							esc_html__( 'Messages are emailed to %s.', 'ajs-builder' ),
							'<strong>' . esc_html( $to ) . '</strong>'
						);
						?>
					</p>
					<?php if ( '1' === $sent ) : ?>
						<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Thanks! Your message was sent.', 'ajs-builder' ); ?></p></div>
					<?php elseif ( '0' === $sent ) : ?>
						<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The message could not be sent. Please check the site email configuration.', 'ajs-builder' ); ?></p></div>
					<?php endif; ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ajsb-contact">
						<input type="hidden" name="action" value="ajsb_builder_send_message" />
						<?php wp_nonce_field( 'ajsb_builder_contact' ); ?>
						<div class="ajsb-contact__grid">
							<label><?php esc_html_e( 'Your name', 'ajs-builder' ); ?><input type="text" name="msg_name" required /></label>
							<label><?php esc_html_e( 'Your email', 'ajs-builder' ); ?><input type="email" name="msg_email" required /></label>
						</div>
						<label><?php esc_html_e( 'Subject', 'ajs-builder' ); ?><input type="text" name="msg_subject" required /></label>
						<label><?php esc_html_e( 'Message', 'ajs-builder' ); ?><textarea name="msg_body" rows="6" required></textarea></label>
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Send message', 'ajs-builder' ); ?></button>
					</form>
				</div>
			</div>
		</div>
		<?php
	}
	/**
	 * Persist the settings form.
	 */
	public static function handle_save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ajs-builder' ) );
		}
		check_admin_referer( 'ajsb_builder_settings' );

		$all      = array_keys( Ajsb_Builder_Widgets::all() );
		$enabled  = isset( $_POST['enabled_modules'] ) ? array_map( 'sanitize_key', (array) $_POST['enabled_modules'] ) : array();
		$disabled = array_values( array_diff( $all, $enabled ) );

		$style = array();
		foreach ( array_keys( Ajsb_Builder_Styles::schema() ) as $style_key ) {
			if ( isset( $_POST[ $style_key ] ) ) {
				$style[ $style_key ] = wp_unslash( $_POST[ $style_key ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised in Settings::sanitize().
			}
		}

		$presets = Ajsb_Builder_Settings::get( 'style_presets', array() );
		$presets = is_array( $presets ) ? $presets : array();

		$delete = isset( $_POST['delete_preset'] ) ? sanitize_text_field( wp_unslash( $_POST['delete_preset'] ) ) : '';
		if ( '' !== $delete && isset( $presets[ $delete ] ) ) {
			unset( $presets[ $delete ] );
		}

		$preset_name = isset( $_POST['preset_name'] ) ? sanitize_text_field( wp_unslash( $_POST['preset_name'] ) ) : '';
		$want_save   = ! empty( $_POST['save_preset'] );
		if ( $want_save && '' !== $preset_name ) {
			$presets[ $preset_name ] = $style;
		}
		$style['style_presets'] = $presets;

		Ajsb_Builder_Settings::update(
			array_merge(
				$style,
				array(
					'container_width'       => isset( $_POST['container_width'] ) ? wp_unslash( $_POST['container_width'] ) : 0, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised in Settings::sanitize().
					'default_content_width' => isset( $_POST['default_content_width'] ) ? wp_unslash( $_POST['default_content_width'] ) : 'boxed', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised in Settings::sanitize().
					'post_types'            => isset( $_POST['post_types'] ) ? wp_unslash( (array) $_POST['post_types'] ) : array(), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised in Settings::sanitize().
					'default_editor'        => isset( $_POST['default_editor'] ) ? wp_unslash( $_POST['default_editor'] ) : 'builder', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised in Settings::sanitize().
					'disabled_modules'      => $disabled,
					'browser_cache'         => ! empty( $_POST['browser_cache'] ),
					'opt_minify_html'       => ! empty( $_POST['opt_minify_html'] ),
					'opt_minify_css'        => ! empty( $_POST['opt_minify_css'] ),
					'opt_merge_css'         => ! empty( $_POST['opt_merge_css'] ),
					'opt_compress'          => ! empty( $_POST['opt_compress'] ),
					'opt_exclude'           => isset( $_POST['opt_exclude'] ) ? wp_unslash( $_POST['opt_exclude'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised in Settings::sanitize().
				)
			)
		);

		// Write or remove the cache/compression rules to match the new settings.
		Ajsb_Builder_Cache::sync();
		Ajsb_Builder_Optimize::sync_compression();

		wp_safe_redirect( add_query_arg( 'updated', '1', admin_url( 'admin.php?page=' . self::SLUG . '-settings' ) ) );
		exit;
	}

	/**
	 * Clear the builder cache.
	 */
	public static function handle_clear_cache() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ajs-builder' ) );
		}
		check_admin_referer( 'ajsb_builder_clear_cache' );

		Ajsb_Builder_Cache::clear();

		wp_safe_redirect( add_query_arg( 'cache_cleared', '1', admin_url( 'admin.php?page=' . self::SLUG . '-settings' ) ) );
		exit;
	}

	/**
	 * Send the About contact message.
	 */
	public static function handle_send_message() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ajs-builder' ) );
		}
		check_admin_referer( 'ajsb_builder_contact' );

		$name    = isset( $_POST['msg_name'] ) ? sanitize_text_field( wp_unslash( $_POST['msg_name'] ) ) : '';
		$email   = isset( $_POST['msg_email'] ) ? sanitize_email( wp_unslash( $_POST['msg_email'] ) ) : '';
		$subject = isset( $_POST['msg_subject'] ) ? sanitize_text_field( wp_unslash( $_POST['msg_subject'] ) ) : '';
		$body    = isset( $_POST['msg_body'] ) ? sanitize_textarea_field( wp_unslash( $_POST['msg_body'] ) ) : '';

		$to = Ajsb_Builder_Settings::get( 'contact_email' );
		if ( ! $to ) {
			$to = get_option( 'admin_email' );
		}

		$headers  = array( 'Content-Type: text/plain; charset=UTF-8' );
		$from     = $email ? $name . ' <' . $email . '>' : get_option( 'admin_email' );
		$headers[] = 'Reply-To: ' . $from;

		$message = sprintf(
			"%s\n%s\n\n%s",
			$name,
			$email,
			$body
		);

		$sent = wp_mail( $to, $subject ? $subject : __( 'Message from AJSB Builder', 'ajs-builder' ), $message, $headers );

		wp_safe_redirect( add_query_arg( 'sent', $sent ? '1' : '0', admin_url( 'admin.php?page=' . self::SLUG . '-about' ) ) );
		exit;
	}

	/**
	 * Headers & Footers list screen.
	 */
	public static function render_templates() {
		$templates = Ajsb_Builder_Templates::all();
		// Section templates live on the dedicated Sections screen.
		$hf = array_values(
			array_filter(
				$templates,
				function ( $tpl ) {
					return 'section' !== Ajsb_Builder_Templates::type( $tpl->ID );
				}
			)
		);

		$notice = isset( $_GET['ajsb_builder_notice'] ) ? sanitize_key( wp_unslash( $_GET['ajsb_builder_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="wrap ajsb-admin ajsb-templates">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Headers & Footers', 'ajs-builder' ); ?></h1>
			<hr class="wp-header-end" />

			<?php if ( 'imported' === $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Template imported.', 'ajs-builder' ); ?></p></div>
			<?php elseif ( 'import_error' === $notice ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The template could not be imported. Please check the file and try again.', 'ajs-builder' ); ?></p></div>
			<?php elseif ( 'file_error' === $notice ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The uploaded file is not a valid template export.', 'ajs-builder' ); ?></p></div>
			<?php endif; ?>

			<p class="ajsb-list__intro"><?php esc_html_e( 'Design custom headers and footers with the visual builder, then choose which pages each one appears on. Templates with more specific rules win over broad ones. For reusable content blocks, use the Sections screen instead.', 'ajs-builder' ); ?></p>

			<?php if ( current_user_can( 'publish_pages' ) ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ajsb-list__new">
				<input type="hidden" name="action" value="ajsb_builder_new_template" />
				<?php wp_nonce_field( 'ajsb_builder_new_template' ); ?>
				<input type="text" name="title" placeholder="<?php esc_attr_e( 'Template name…', 'ajs-builder' ); ?>" required />
				<select name="type">
					<option value="header"><?php esc_html_e( 'Header', 'ajs-builder' ); ?></option>
					<option value="footer"><?php esc_html_e( 'Footer', 'ajs-builder' ); ?></option>
				</select>
				<select name="display">
					<?php foreach ( Ajsb_Builder_Templates::displays() as $ajsb_builder_key => $ajsb_builder_lab ) : ?>
						<option value="<?php echo esc_attr( $ajsb_builder_key ); ?>"><?php echo esc_html( $ajsb_builder_lab ); ?></option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="page-title-action"><?php esc_html_e( 'Create & design', 'ajs-builder' ); ?></button>
			</form>
			<?php endif; ?>

			<!-- Existing templates -->
			<div class="ajsb-card">
				<h2><?php esc_html_e( 'Your templates', 'ajs-builder' ); ?></h2>
				<table class="wp-list-table widefat fixed striped">
					<thead>
								<tr>
									<th><?php esc_html_e( 'Name', 'ajs-builder' ); ?></th>
									<th><?php esc_html_e( 'Type', 'ajs-builder' ); ?></th>
									<th><?php esc_html_e( 'Status', 'ajs-builder' ); ?></th>
									<th><?php esc_html_e( 'Display on', 'ajs-builder' ); ?></th>
									<th><?php esc_html_e( 'Modified', 'ajs-builder' ); ?></th>
								</tr>
					</thead>
					<tbody>
						<?php if ( ! $hf ) : ?>
							<tr><td colspan="5"><?php esc_html_e( 'No templates yet. Create one above, or import a template file below.', 'ajs-builder' ); ?></td></tr>
						<?php else : ?>
							<?php foreach ( $hf as $tpl ) : ?>
								<?php
								$export_url = wp_nonce_url( admin_url( 'admin-post.php?action=ajsb_builder_export_template&id=' . (int) $tpl->ID ), 'ajsb_builder_export_template_' . (int) $tpl->ID );
								$tpl_type   = Ajsb_Builder_Templates::type( $tpl->ID );
								$tpl_on     = Ajsb_Builder_Templates::is_enabled( $tpl->ID );
								$tpl_toggle = wp_nonce_url( admin_url( 'admin-post.php?action=ajsb_builder_toggle_template&id=' . (int) $tpl->ID ), 'ajsb_builder_toggle_template_' . (int) $tpl->ID );
								?>
								<tr>
									<td>
										<strong><a href="<?php echo esc_url( self::editor_url( $tpl->ID ) ); ?>"><?php echo esc_html( $tpl->post_title ? $tpl->post_title : __( '(no title)', 'ajs-builder' ) ); ?></a></strong>
									</td>
									<td>
										<?php if ( 'footer' === $tpl_type ) : ?>
											<span class="ajsb-badge"><?php esc_html_e( 'Footer', 'ajs-builder' ); ?></span>
										<?php elseif ( 'section' === $tpl_type ) : ?>
											<span class="ajsb-badge ajsb-badge--section"><?php esc_html_e( 'Section', 'ajs-builder' ); ?></span>
										<?php else : ?>
											<span class="ajsb-badge ajsb-badge--on"><?php esc_html_e( 'Header', 'ajs-builder' ); ?></span>
										<?php endif; ?>
									</td>
									<td>
										<?php if ( 'section' === $tpl_type ) : ?>
											<span class="ajsb-badge ajsb-badge--section"><?php esc_html_e( 'Reusable block', 'ajs-builder' ); ?></span>
										<?php elseif ( $tpl_on ) : ?>
											<span class="ajsb-badge ajsb-badge--on"><?php esc_html_e( 'Enabled', 'ajs-builder' ); ?></span>
											<a class="button-link" href="<?php echo esc_url( $tpl_toggle ); ?>"><?php esc_html_e( 'Disable', 'ajs-builder' ); ?></a>
										<?php else : ?>
											<span class="ajsb-badge ajsb-badge--muted"><?php esc_html_e( 'Disabled', 'ajs-builder' ); ?></span>
											<a class="button-link" href="<?php echo esc_url( $tpl_toggle ); ?>"><?php esc_html_e( 'Enable', 'ajs-builder' ); ?></a>
										<?php endif; ?>
									</td>
									<td><?php echo 'section' === $tpl_type ? esc_html__( 'Reusable block', 'ajs-builder' ) : esc_html( Ajsb_Builder_Templates::describe( $tpl->ID ) ); ?></td>
									<td><?php echo esc_html( get_the_modified_date( 'M j, Y', $tpl ) ); ?></td>
									<td>
										<a class="button button-primary button-small" href="<?php echo esc_url( self::editor_url( $tpl->ID ) ); ?>"><?php esc_html_e( 'Edit with Builder', 'ajs-builder' ); ?></a>
										<a class="button button-small" href="<?php echo esc_url( $export_url ); ?>"><?php esc_html_e( 'Export', 'ajs-builder' ); ?></a>
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline" onsubmit="return confirm('<?php echo esc_js( __( 'Delete this template?', 'ajs-builder' ) ); ?>');">
											<input type="hidden" name="action" value="ajsb_builder_delete_template" />
											<input type="hidden" name="id" value="<?php echo esc_attr( $tpl->ID ); ?>" />
											<?php wp_nonce_field( 'ajsb_builder_delete_template_' . $tpl->ID ); ?>
											<button type="submit" class="button button-small"><?php esc_html_e( 'Delete', 'ajs-builder' ); ?></button>
										</form>
									</td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>
			</div>

			<?php if ( current_user_can( 'publish_pages' ) ) : ?>
			<!-- Import from file -->
			<div class="ajsb-card">
				<h2><?php esc_html_e( 'Import a template', 'ajs-builder' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Upload a template exported from another site (.json). It is added as a new template — nothing existing is changed.', 'ajs-builder' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="ajsb-import">
					<input type="hidden" name="action" value="ajsb_builder_import_template" />
					<?php wp_nonce_field( 'ajsb_builder_import_template' ); ?>
					<input type="file" name="template_file" accept="application/json,.json" required />
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Upload & import', 'ajs-builder' ); ?></button>
				</form>
			</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Sections (reusable blocks) list screen.
	 */
	public static function render_sections() {
		$sections = Ajsb_Builder_Templates::sections();

		$notice = isset( $_GET['ajsb_builder_notice'] ) ? sanitize_key( wp_unslash( $_GET['ajsb_builder_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="wrap ajsb-admin ajsb-templates">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Sections', 'ajs-builder' ); ?></h1>
			<hr class="wp-header-end" />

			<?php if ( 'imported' === $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Section imported.', 'ajs-builder' ); ?></p></div>
			<?php elseif ( 'import_error' === $notice ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The section could not be imported. Please check the file and try again.', 'ajs-builder' ); ?></p></div>
			<?php elseif ( 'file_error' === $notice ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The uploaded file is not a valid template export.', 'ajs-builder' ); ?></p></div>
			<?php endif; ?>

			<p class="ajsb-list__intro"><?php esc_html_e( 'Reusable section templates you can insert into any page from the builder’s Templates panel. Create one here, or save a section from the Structure panel while editing a page.', 'ajs-builder' ); ?></p>

			<?php if ( current_user_can( 'publish_pages' ) ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ajsb-list__new">
				<input type="hidden" name="action" value="ajsb_builder_new_template" />
				<input type="hidden" name="type" value="section" />
				<?php wp_nonce_field( 'ajsb_builder_new_template' ); ?>
				<input type="text" name="title" placeholder="<?php esc_attr_e( 'Section name…', 'ajs-builder' ); ?>" required />
				<button type="submit" class="page-title-action"><?php esc_html_e( 'Create & design', 'ajs-builder' ); ?></button>
			</form>
			<?php endif; ?>

			<!-- Existing sections -->
			<div class="ajsb-card">
				<h2><?php esc_html_e( 'Your sections', 'ajs-builder' ); ?></h2>
				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Name', 'ajs-builder' ); ?></th>
							<th><?php esc_html_e( 'Sections', 'ajs-builder' ); ?></th>
							<th><?php esc_html_e( 'Modified', 'ajs-builder' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'ajs-builder' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( ! $sections ) : ?>
							<tr><td colspan="4"><?php esc_html_e( 'No sections yet. Create one above, or import one below.', 'ajs-builder' ); ?></td></tr>
						<?php else : ?>
							<?php foreach ( $sections as $tpl ) : ?>
								<?php
								$export_url  = wp_nonce_url( admin_url( 'admin-post.php?action=ajsb_builder_export_template&id=' . (int) $tpl->ID ), 'ajsb_builder_export_template_' . (int) $tpl->ID );
								$doc         = Ajsb_Builder_Document::get( $tpl->ID );
								$sec_count   = isset( $doc['sections'] ) && is_array( $doc['sections'] ) ? count( $doc['sections'] ) : 0;
								?>
								<tr>
									<td><strong><a href="<?php echo esc_url( self::editor_url( $tpl->ID ) ); ?>"><?php echo esc_html( $tpl->post_title ? $tpl->post_title : __( '(no title)', 'ajs-builder' ) ); ?></a></strong></td>
									<td><?php echo esc_html( sprintf( /* translators: %d: number of sections. */ _n( '%d section', '%d sections', $sec_count, 'ajs-builder' ), $sec_count ) ); ?></td>
									<td><?php echo esc_html( get_the_modified_date( 'M j, Y', $tpl ) ); ?></td>
									<td>
										<a class="button button-primary button-small" href="<?php echo esc_url( self::editor_url( $tpl->ID ) ); ?>"><?php esc_html_e( 'Edit with Builder', 'ajs-builder' ); ?></a>
										<a class="button button-small" href="<?php echo esc_url( $export_url ); ?>"><?php esc_html_e( 'Export', 'ajs-builder' ); ?></a>
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline" onsubmit="return confirm('<?php echo esc_js( __( 'Delete this section?', 'ajs-builder' ) ); ?>');">
											<input type="hidden" name="action" value="ajsb_builder_delete_template" />
											<input type="hidden" name="id" value="<?php echo esc_attr( $tpl->ID ); ?>" />
											<?php wp_nonce_field( 'ajsb_builder_delete_template_' . $tpl->ID ); ?>
											<button type="submit" class="button button-small"><?php esc_html_e( 'Delete', 'ajs-builder' ); ?></button>
										</form>
									</td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>
			</div>

			<?php if ( current_user_can( 'publish_pages' ) ) : ?>
			<!-- Import -->
			<div class="ajsb-card">
				<h2><?php esc_html_e( 'Import a section', 'ajs-builder' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Upload a section exported from another site (.json). It is added as a new section — nothing existing is changed.', 'ajs-builder' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="ajsb-import">
					<input type="hidden" name="action" value="ajsb_builder_import_template" />
					<?php wp_nonce_field( 'ajsb_builder_import_template' ); ?>
					<input type="file" name="template_file" accept="application/json,.json" required />
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Upload & import', 'ajs-builder' ); ?></button>
				</form>
			</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Create a header/footer template and open the editor.
	 */
	public static function handle_new_template() {
		if ( ! current_user_can( 'publish_pages' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ajs-builder' ) );
		}
		check_admin_referer( 'ajsb_builder_new_template' );

		$title   = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		$type    = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : 'header';
		$display = isset( $_POST['display'] ) ? sanitize_key( wp_unslash( $_POST['display'] ) ) : 'entire_site';

		if ( ! in_array( $type, array( 'header', 'footer', 'section' ), true ) ) {
			$type = 'header';
		}
		if ( ! array_key_exists( $display, Ajsb_Builder_Templates::displays() ) ) {
			$display = 'entire_site';
		}
		if ( '' === $title ) {
			if ( 'footer' === $type ) {
				$title = __( 'Footer template', 'ajs-builder' );
			} elseif ( 'section' === $type ) {
				$title = __( 'Section template', 'ajs-builder' );
			} else {
				$title = __( 'Header template', 'ajs-builder' );
			}
		}

		$id = wp_insert_post(
			array(
				'post_title'  => $title,
				'post_type'   => Ajsb_Builder_Templates::POST_TYPE,
				'post_status' => 'publish',
			)
		);

		if ( is_wp_error( $id ) ) {
			wp_die( esc_html( $id->get_error_message() ) );
		}

		update_post_meta( $id, Ajsb_Builder_Templates::META_TYPE, $type );
		update_post_meta(
			$id,
			Ajsb_Builder_Templates::META_COND,
			array(
				'display' => 'section' === $type ? 'entire_site' : $display,
				'ids'     => array(),
			)
		);
		update_post_meta( $id, '_ajsb_builder_layout', 'canvas' );

		wp_safe_redirect( self::editor_url( $id ) );
		exit;
	}

	/**
	 * Delete a header/footer template.
	 */
	public static function handle_delete_template() {
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;

		if ( ! $id || Ajsb_Builder_Templates::POST_TYPE !== get_post_type( $id ) ) {
			wp_die( esc_html__( 'Template not found.', 'ajs-builder' ) );
		}
		if ( ! current_user_can( 'delete_post', $id ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ajs-builder' ) );
		}
		check_admin_referer( 'ajsb_builder_delete_template_' . $id );

		$is_section = ( 'section' === Ajsb_Builder_Templates::type( $id ) );
		wp_delete_post( $id, true );

		wp_safe_redirect(
			admin_url( 'admin.php?page=' . self::SLUG . ( $is_section ? '-sections' : '-templates' ) )
		);
		exit;
	}

	/**
	 * Toggle a header/footer template on or off.
	 */
	public static function handle_toggle_template() {
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;

		if ( ! $id || Ajsb_Builder_Templates::POST_TYPE !== get_post_type( $id ) ) {
			wp_die( esc_html__( 'Template not found.', 'ajs-builder' ) );
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ajs-builder' ) );
		}
		check_admin_referer( 'ajsb_builder_toggle_template_' . $id );

		Ajsb_Builder_Templates::set_enabled( $id, ! Ajsb_Builder_Templates::is_enabled( $id ) );

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '-templates' ) );
		exit;
	}

	/**
	 * Export a template as a downloadable JSON file.
	 */
	public static function handle_export_template() {
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;

		if ( ! $id || Ajsb_Builder_Templates::POST_TYPE !== get_post_type( $id ) ) {
			wp_die( esc_html__( 'Template not found.', 'ajs-builder' ) );
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ajs-builder' ) );
		}
		check_admin_referer( 'ajsb_builder_export_template_' . $id );

		$json = Ajsb_Builder_Templates::export_json( $id );
		if ( '' === $json ) {
			wp_die( esc_html__( 'Nothing to export.', 'ajs-builder' ) );
		}

		$slug     = sanitize_title( get_the_title( $id ) );
		$filename = ( '' !== $slug ? $slug : 'ajsb-template' ) . '.json';

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . strlen( $json ) );
		echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw JSON download.
		exit;
	}

	/**
	 * Import a template from an uploaded JSON export.
	 */
	public static function handle_import_template() {
		if ( ! current_user_can( 'publish_pages' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ajs-builder' ) );
		}
		check_admin_referer( 'ajsb_builder_import_template' );

		if ( empty( $_FILES['template_file']['tmp_name'] ) || ! is_uploaded_file( $_FILES['template_file']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- $_FILES tmp_name is a server-provided path validated by is_uploaded_file().
			self::redirect_templates( 'file_error' );
		}

		$file = $_FILES['template_file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

		// Guard against absurdly large uploads (a template document is tiny).
		if ( isset( $file['size'] ) && (int) $file['size'] > 2 * MB_IN_BYTES ) {
			self::redirect_templates( 'import_error' );
		}

		$raw = file_get_contents( $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $raw ) {
			self::redirect_templates( 'file_error' );
		}

		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			self::redirect_templates( 'file_error' );
		}

		$id = Ajsb_Builder_Templates::import( $data );
		if ( is_wp_error( $id ) ) {
			self::redirect_templates( 'import_error' );
		}

		wp_safe_redirect( self::editor_url( $id ) );
		exit;
	}

	/**
	 * Redirect back to the templates screen with a notice flag.
	 *
	 * @param string $notice Notice key.
	 */
	private static function redirect_templates( $notice ) {
		wp_safe_redirect(
			add_query_arg(
				'ajsb_builder_notice',
				sanitize_key( $notice ),
				admin_url( 'admin.php?page=' . self::SLUG . '-templates' )
			)
		);
		exit;
	}

	/**
	 * Row action link.
	 *
	 * @param array   $actions Actions.
	 * @param WP_Post $post    Post.
	 * @return array
	 */
	public static function row_action( $actions, $post ) {
		if ( in_array( $post->post_type, Ajsb_Builder_Plugin::post_types(), true ) && current_user_can( 'edit_post', $post->ID ) ) {
			$actions['ajsb_builder'] = '<a href="' . esc_url( self::editor_url( $post->ID ) ) . '">' . esc_html__( 'Edit with Builder', 'ajs-builder' ) . '</a>';
		}
		return $actions;
	}

	/**
	 * Button in the classic submit box.
	 */
	public static function submitbox() {
		$post = get_post();
		if ( ! $post || ! in_array( $post->post_type, Ajsb_Builder_Plugin::post_types(), true ) ) {
			return;
		}
		$on         = Ajsb_Builder_Document::is_enabled( $post->ID );
		$pref       = self::preferred_editor( $post->ID );
		$editor_url = self::editor_url( $post->ID );
		$switch_to  = 'classic' === $pref ? 'builder' : 'classic';
		$switch_url = wp_nonce_url(
			add_query_arg(
				array(
					'action'  => 'ajsb_builder_switch_editor',
					'post'    => $post->ID,
					'editor'  => $switch_to,
					'redirect' => get_edit_post_link( $post->ID, 'raw' ),
				),
				admin_url( 'admin.php' )
			),
			'ajsb_builder_switch_editor_' . $post->ID
		);
		?>
		<div class="misc-pub-section ajsb-submitbox">
			<?php if ( 'classic' === $pref ) : ?>
				<a class="button button-primary button-large" style="width:100%;text-align:center;" href="<?php echo esc_url( $editor_url ); ?>">
					<?php esc_html_e( 'Edit with AJSB Builder', 'ajs-builder' ); ?>
				</a>
			<?php else : ?>
				<a class="button button-primary button-large" style="width:100%;text-align:center;" href="<?php echo esc_url( $editor_url ); ?>" data-ajsb-open="1">
					<?php echo $on ? esc_html__( 'Edit with AJSB Builder', 'ajs-builder' ) : esc_html__( 'Build with AJSB Builder', 'ajs-builder' ); ?>
				</a>
			<?php endif; ?>
			<p style="margin:8px 0 0;text-align:center;">
				<a href="<?php echo esc_url( $switch_url ); ?>">
					<?php echo 'classic' === $pref ? esc_html__( 'Switch to AJSB Builder', 'ajs-builder' ) : esc_html__( 'Switch to Classic / Block Editor', 'ajs-builder' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Register the "AJSB Builder" switch meta box on builder post types.
	 */
	public static function register_meta_boxes() {
		foreach ( Ajsb_Builder_Plugin::post_types() as $type ) {
			add_meta_box(
				'ajsb-builder-switch',
				__( 'AJSB Builder', 'ajs-builder' ),
				array( __CLASS__, 'render_switch_box' ),
				$type,
				'side',
				'high'
			);
		}
	}

	/**
	 * Meta box: switch to the visual builder from the native edit screen.
	 *
	 * @param WP_Post $post Post object.
	 */
	public static function render_switch_box( $post ) {
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		if ( ! $post->ID || 'auto-draft' === $post->post_status ) {
			echo '<div class="ajsb-switch-box"><p class="ajsb-switch-box__status">' . esc_html__( 'Save this draft to start building with AJSB Builder.', 'ajs-builder' ) . '</p></div>';
			return;
		}
		$on         = Ajsb_Builder_Document::is_enabled( $post->ID );
		$editor_url = self::editor_url( $post->ID );
		$pref       = self::preferred_editor( $post->ID );
		$switch_to  = 'classic' === $pref ? 'builder' : 'classic';
		$switch_url = wp_nonce_url(
			add_query_arg(
				array(
					'action'  => 'ajsb_builder_switch_editor',
					'post'    => $post->ID,
					'editor'  => $switch_to,
					'redirect' => get_edit_post_link( $post->ID, 'raw' ),
				),
				admin_url( 'admin.php' )
			),
			'ajsb_builder_switch_editor_' . $post->ID
		);
		?>
		<div class="ajsb-switch-box">
			<p class="ajsb-switch-box__status">
				<span class="ajsb-switch-box__dot<?php echo $on ? ' is-on' : ''; ?>" aria-hidden="true"></span>
				<?php echo $on ? esc_html__( 'Builder layout is live', 'ajs-builder' ) : esc_html__( 'Not built yet', 'ajs-builder' ); ?>
			</p>
			<?php if ( 'classic' === $pref ) : ?>
				<a class="button button-primary button-large" href="<?php echo esc_url( $editor_url ); ?>">
					<?php esc_html_e( 'Edit with AJSB Builder', 'ajs-builder' ); ?>
				</a>
			<?php else : ?>
				<a class="button button-primary button-large" href="<?php echo esc_url( $editor_url ); ?>" data-ajsb-open="1">
					<?php echo $on ? esc_html__( 'Edit with AJSB Builder', 'ajs-builder' ) : esc_html__( 'Build with AJSB Builder', 'ajs-builder' ); ?>
				</a>
			<?php endif; ?>
			<p class="ajsb-switch-box__more">
				<a href="<?php echo esc_url( $editor_url ); ?>"><?php esc_html_e( 'Open full screen', 'ajs-builder' ); ?></a>
			</p>
			<p class="ajsb-switch-box__more">
				<a href="<?php echo esc_url( $switch_url ); ?>">
					<?php echo 'classic' === $pref ? esc_html__( 'Use AJSB Builder by default', 'ajs-builder' ) : esc_html__( 'Use Classic / Block Editor', 'ajs-builder' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Render the embedded builder app in the native edit screen footer.
	 */
	public static function render_embed() {
		if ( ! self::is_edit_screen() ) {
			return;
		}
		$post_id = self::edit_screen_post_id();
		$post    = get_post( $post_id );
		if ( ! $post ) {
			return;
		}
		$layout = get_post_meta( $post_id, '_ajsb_builder_layout', true );
		$layout = $layout ? $layout : 'default';
		echo '<div id="ajsb-embed" class="ajsb-embed" hidden>';
		self::render_app( $post, false, $layout, true );
		echo '</div>';
	}

	/**
	 * Switch editor mode per post.
	 */
	public static function switch_editor() {
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		$editor  = isset( $_GET['editor'] ) ? sanitize_key( $_GET['editor'] ) : 'classic';
		$redirect = isset( $_GET['redirect'] ) ? wp_validate_redirect( esc_url_raw( wp_unslash( $_GET['redirect'] ) ), get_edit_post_link( $post_id, 'raw' ) ) : get_edit_post_link( $post_id, 'raw' );

		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ajs-builder' ) );
		}
		check_admin_referer( 'ajsb_builder_switch_editor_' . $post_id );

		if ( 'builder' === $editor ) {
			delete_post_meta( $post_id, '_ajsb_builder_editor_mode' );
		} else {
			update_post_meta( $post_id, '_ajsb_builder_editor_mode', 'classic' );
		}

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Redirect the native "Edit" link to the builder when builder is the default.
	 *
	 * @param string $link    Edit post link.
	 * @param int    $post_id Post ID.
	 * @param string $context Context.
	 * @return string
	 */
	public static function filter_edit_post_link( $link, $post_id, $context ) {
		if ( ! $post_id || 'display' !== $context ) {
			return $link;
		}
		$post = get_post( $post_id );
		if ( ! $post || ! in_array( $post->post_type, Ajsb_Builder_Plugin::post_types(), true ) ) {
			return $link;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return $link;
		}
		if ( self::preferred_editor( $post_id ) !== 'builder' ) {
			return $link;
		}
		// If already in builder mode or opening the builder UI explicitly, don't loop.
		if ( isset( $_GET['page'] ) && self::SLUG === $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return $link;
		}
		if ( isset( $_GET['action'] ) && 'ajsb_builder_switch_editor' === $_GET['action'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return $link;
		}
		return self::editor_url( $post_id );
	}

	/**
	 * Handle "create & edit".
	 */
	public static function handle_new() {
		if ( ! current_user_can( 'edit_pages' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ajs-builder' ) );
		}
		check_admin_referer( 'ajsb_builder_new' );

		$title = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		if ( '' === $title ) {
			$title = __( 'Untitled', 'ajs-builder' );
		}

		$id = wp_insert_post(
			array(
				'post_title'  => $title,
				'post_type'   => 'page',
				'post_status' => 'draft',
			)
		);

		if ( is_wp_error( $id ) ) {
			wp_die( esc_html( $id->get_error_message() ) );
		}

		wp_safe_redirect( self::editor_url( $id ) );
		exit;
	}

	/**
	 * Enqueue editor assets.
	 */
	public static function enqueue() {
		if ( self::is_editor() ) {
			$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			self::enqueue_editor( $post_id, false );
			return;
		}

		if ( self::is_edit_screen() ) {
			self::enqueue_editor( self::edit_screen_post_id(), true );
			return;
		}

		$page = isset( $_GET['page'] ) ? sanitize_key( $_GET['page'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( in_array( $page, array( self::SLUG . '-settings', self::SLUG . '-about', self::SLUG . '-templates', self::SLUG . '-sections' ), true ) ) {
			wp_enqueue_style( 'ajsb-builder-settings', AJSB_BUILDER_URL . 'assets/css/builder-settings.css', array(), Ajsb_Builder_Cache::asset_ver( 'assets/css/builder-settings.css' ) );
		}
		if ( self::SLUG . '-settings' === $page ) {
			wp_enqueue_style( 'wp-color-picker' );
			wp_enqueue_script( 'wp-color-picker' );
			wp_enqueue_script( 'ajsb-builder-settings', AJSB_BUILDER_URL . 'assets/js/builder-settings.js', array( 'jquery', 'wp-color-picker' ), Ajsb_Builder_Cache::asset_ver( 'assets/js/builder-settings.js' ), true );
		}
	}

	/**
	 * Enqueue the visual editor assets.
	 *
	 * @param int  $post_id  Post ID being edited.
	 * @param bool $embedded Whether the app is embedded in the native edit screen.
	 */
	private static function enqueue_editor( $post_id, $embedded = false ) {
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_media();
		wp_enqueue_editor();
		$admin_css_ver = Ajsb_Builder_Cache::asset_ver( 'assets/css/builder-admin.css' );
		$admin_js_ver  = Ajsb_Builder_Cache::asset_ver( 'assets/js/builder-admin.js' );
		wp_enqueue_style( 'ajsb-builder-admin', AJSB_BUILDER_URL . 'assets/css/builder-admin.css', array( 'wp-color-picker', 'editor-buttons' ), $admin_css_ver );
		wp_enqueue_script( 'ajsb-builder-admin', AJSB_BUILDER_URL . 'assets/js/builder-admin.js', array( 'jquery', 'wp-color-picker', 'editor', 'quicktags', 'wplink' ), $admin_js_ver, true );

		if ( $embedded ) {
			$embed_js_ver = Ajsb_Builder_Cache::asset_ver( 'assets/js/builder-embed.js' );
			wp_enqueue_script( 'ajsb-builder-embed', AJSB_BUILDER_URL . 'assets/js/builder-embed.js', array( 'ajsb-builder-admin' ), $embed_js_ver, true );
		}

		$icons = array(
			'labels' => Ajsb_Builder_Icons::labels(),
			'paths'  => Ajsb_Builder_Icons::paths(),
		);

		wp_localize_script(
			'ajsb-builder-admin',
			'ajsbBuilderData',
			array(
				'restUrl'      => esc_url_raw( rest_url( 'ajsb-builder/v1' ) ),
				'version'      => AJSB_BUILDER_VERSION,
				'nonce'        => wp_create_nonce( 'wp_rest' ),
				'postId'       => $post_id,
				'widgets'      => Ajsb_Builder_Widgets::export(),
				'groups'       => Ajsb_Builder_Widgets::groups(),
				'moduleIcons'  => Ajsb_Builder_Icons::module_icons(),
				'icons'        => $icons,
				'elements'     => self::element_controls(),
				'advanced'     => self::advanced_controls(),
				'previewUrl'   => add_query_arg( Ajsb_Builder_Frontend::PREVIEW_VAR, 'preview', get_permalink( $post_id ) ),
				'frontUrl'     => get_permalink( $post_id ),
				'adminUrl'     => admin_url(),
				'builderUrl'   => admin_url( 'admin.php?page=' . self::SLUG ),
				'canHtml'      => current_user_can( 'unfiltered_html' ),
				'canSaveTpl'   => current_user_can( 'publish_pages' ),
				'isTemplate'   => ( Ajsb_Builder_Templates::POST_TYPE === get_post_type( $post_id ) ),
				'embedded'     => (bool) $embedded,
				'i18n'         => array(
					'saved'          => __( 'All changes saved', 'ajs-builder' ),
					'saving'         => __( 'Saving…', 'ajs-builder' ),
					'unsaved'        => __( 'Unsaved changes', 'ajs-builder' ),
					'error'          => __( 'Something went wrong. Please try again.', 'ajs-builder' ),
					'modules'        => __( 'Modules', 'ajs-builder' ),
					'settings'       => __( 'Settings', 'ajs-builder' ),
					'edit'           => __( 'Edit', 'ajs-builder' ),
					'duplicate'      => __( 'Duplicate', 'ajs-builder' ),
					'delete'         => __( 'Delete', 'ajs-builder' ),
					'addSection'     => __( 'Add Section', 'ajs-builder' ),
					'addColumn'      => __( 'Add Column', 'ajs-builder' ),
					'addRow'         => __( 'Add Row', 'ajs-builder' ),
					'rowOnly'        => __( 'A section is a single container. Add a Row module to create columns.', 'ajs-builder' ),
					'maxColumns'     => /* translators: %d: maximum number of columns. */ __( 'A section can have up to %d columns.', 'ajs-builder' ),
					'deleteSection'  => __( 'Delete section?', 'ajs-builder' ),
					'deleteColumn'   => __( 'Delete column?', 'ajs-builder' ),
					'duplicateSection' => __( 'Duplicate section', 'ajs-builder' ),
					'deleteWidget'   => __( 'Delete module?', 'ajs-builder' ),
					'moveLeft'       => __( 'Move column left', 'ajs-builder' ),
					'moveRight'      => __( 'Move column right', 'ajs-builder' ),
					'deviceDesktop'  => __( 'Desktop', 'ajs-builder' ),
					'deviceTablet'   => __( 'Tablet', 'ajs-builder' ),
					'deviceMobile'   => __( 'Mobile', 'ajs-builder' ),
					'responsiveHint' => /* translators: %s: device name. */ __( 'You are editing %s values. Switch device in the top bar to set tablet and mobile.', 'ajs-builder' ),
					'inherit'        => __( 'Inherit', 'ajs-builder' ),
					'emptyCanvas'    => __( 'Add your first section to start building this page.', 'ajs-builder' ),
					'chooseImage'    => __( 'Choose image', 'ajs-builder' ),
					'replaceImage'   => __( 'Replace', 'ajs-builder' ),
					'removeImage'    => __( 'Remove', 'ajs-builder' ),
					'chooseIcon'     => __( 'Choose icon', 'ajs-builder' ),
					'searchIcons'    => __( 'Search icons…', 'ajs-builder' ),
					'noIconsFound'   => __( 'No icons found.', 'ajs-builder' ),
					'addItem'        => __( 'Add item', 'ajs-builder' ),
					'reset'          => __( 'Reset', 'ajs-builder' ),
					'resetColor'     => __( 'Reset to default colour', 'ajs-builder' ),
					'noModules'      => __( 'No modules match your search.', 'ajs-builder' ),
					'columnsTitle'   => __( 'Choose column layout', 'ajs-builder' ),
					'link'           => __( 'Link', 'ajs-builder' ),
					'content'        => __( 'Content', 'ajs-builder' ),
					'style'          => __( 'Style', 'ajs-builder' ),
					'advanced'       => __( 'Advanced', 'ajs-builder' ),
					'layout'         => __( 'Layout', 'ajs-builder' ),
					'addingTo'       => __( 'New modules go into the selected column.', 'ajs-builder' ),
					'newSectionHint' => __( 'New section', 'ajs-builder' ),
					'dragHint'       => __( 'Tip: drag a module onto the page, or click to add it.', 'ajs-builder' ),
					'headerTemplate' => __( 'Header template', 'ajs-builder' ),
					'footerTemplate' => __( 'Footer template', 'ajs-builder' ),
					'pagesSelected'  => /* translators: %d: number of pages. */ __( '%d pages selected', 'ajs-builder' ),
					'pageSelected'   => __( '1 page selected', 'ajs-builder' ),
					'section'        => __( 'Section', 'ajs-builder' ),
					'column'         => __( 'Column', 'ajs-builder' ),
					'container'      => __( 'Container', 'ajs-builder' ),
					'deleteContainer' => __( 'Delete this container and everything in it?', 'ajs-builder' ),
					'templates'      => __( 'Templates', 'ajs-builder' ),
					'saveTemplate'   => __( 'Save as template', 'ajs-builder' ),
					'templateName'   => __( 'Name this template', 'ajs-builder' ),
					'templateSaved'  => __( 'Template saved', 'ajs-builder' ),
					'insertTemplate' => __( 'Insert', 'ajs-builder' ),
					'inserted'       => __( 'Template inserted', 'ajs-builder' ),
					'export'         => __( 'Export', 'ajs-builder' ),
					'exported'       => __( 'Template exported', 'ajs-builder' ),
					'exportError'    => __( 'Could not export that template.', 'ajs-builder' ),
					'noTemplates'    => __( 'No templates yet. Save this page below, or save a section from the Structure panel, to reuse it here.', 'ajs-builder' ),
					'deleteTemplateConfirm' => __( 'Delete this template?', 'ajs-builder' ),
					'sectionCount'   => /* translators: %d: number of sections. */ __( '%d sections', 'ajs-builder' ),
					'importTemplate' => __( 'Import JSON…', 'ajs-builder' ),
					'importError'    => __( 'That file is not a valid template.', 'ajs-builder' ),
					'pageEmpty'      => __( 'This page has no sections yet.', 'ajs-builder' ),
					'pageExported'   => __( 'Page exported', 'ajs-builder' ),
					'pageImported'   => __( 'Page imported — click Save to keep it', 'ajs-builder' ),
					'pageReplace'    => __( 'Replace the current page content with the imported file? Click Cancel to add it below the existing content instead.', 'ajs-builder' ),
					'pageTplDefault' => __( 'Page template', 'ajs-builder' ),
					'enabled'       => __( 'Enabled', 'ajs-builder' ),
				),
			)
		);
	}

	/**
	 * Prepend an "Inherit" choice to a set of editor choices.
	 *
	 * @param array $choices Choices map.
	 * @return array
	 */
	private static function inherit_choices( array $choices ) {
		return array_merge( array( '' => __( 'Inherit', 'ajs-builder' ) ), $choices );
	}

	/**
	 * Section & column control schemas (drive the editor and match the renderer).
	 *
	 * @return array
	 */
	public static function element_controls() {
		$controls = array(
			'section' => array(
				'columns_count' => array(
					'type'    => 'select',
					'label'   => __( 'Columns', 'ajs-builder' ),
					'group'   => 'Layout',
					'default' => '1',
					'choices' => array( '1' => '1', '2' => '2', '3' => '3', '4' => '4', '5' => '5', '6' => '6' ),
					// New sections are one container (columns come from the Row module).
					// Older multi-column sections still see this so they can be reduced.
					'show_if' => array( 'columns_count' => array( '2', '3', '4', '5', '6' ) ),
					'hint'    => __( 'Sections are now a single container. Use the Row module for columns.', 'ajs-builder' ),
				),
				'content_width' => array(
					'type'    => 'choose',
					'label'   => __( 'Content width', 'ajs-builder' ),
					'group'   => 'Layout',
					'default' => Ajsb_Builder_Settings::get( 'default_content_width', 'boxed' ),
					'choices' => array( 'boxed' => __( 'Boxed', 'ajs-builder' ), 'full' => __( 'Full', 'ajs-builder' ) ),
				),
				'content_custom_width' => array(
					'type'        => 'number',
					'label'       => __( 'Custom width (px)', 'ajs-builder' ),
					'group'       => 'Layout',
					'placeholder' => __( 'e.g. 1140', 'ajs-builder' ),
					'show_if'     => array( 'content_width' => 'boxed' ),
					'hint'        => __( 'Leave empty to use the site container width.', 'ajs-builder' ),
				),
				'gap'           => array(
					'type'    => 'number',
					'label'   => __( 'Columns gap (px)', 'ajs-builder' ),
					'group'   => 'Layout',
					'default' => 24,
				),
				'gap_tablet'    => array(
					'type'        => 'number',
					'label'       => __( 'Gap – tablet (px)', 'ajs-builder' ),
					'group'       => 'Layout',
					'device'      => 'tablet',
					'placeholder' => __( 'inherit', 'ajs-builder' ),
				),
				'gap_mobile'    => array(
					'type'        => 'number',
					'label'       => __( 'Gap – mobile (px)', 'ajs-builder' ),
					'group'       => 'Layout',
					'device'      => 'mobile',
					'placeholder' => __( 'inherit', 'ajs-builder' ),
				),
				'valign'        => array(
					'type'    => 'choose',
					'label'   => __( 'Vertical align', 'ajs-builder' ),
					'group'   => 'Layout',
					'default' => 'top',
					'choices' => array( 'top' => __( 'Top', 'ajs-builder' ), 'middle' => __( 'Middle', 'ajs-builder' ), 'bottom' => __( 'Bottom', 'ajs-builder' ) ),
				),
				'valign_tablet' => array(
					'type'    => 'choose',
					'label'   => __( 'Vertical align – tablet', 'ajs-builder' ),
					'group'   => 'Layout',
					'device'  => 'tablet',
					'default' => '',
					'choices' => self::inherit_choices( array( 'top' => __( 'Top', 'ajs-builder' ), 'middle' => __( 'Middle', 'ajs-builder' ), 'bottom' => __( 'Bottom', 'ajs-builder' ) ) ),
				),
				'valign_mobile' => array(
					'type'    => 'choose',
					'label'   => __( 'Vertical align – mobile', 'ajs-builder' ),
					'group'   => 'Layout',
					'device'  => 'mobile',
					'default' => '',
					'choices' => self::inherit_choices( array( 'top' => __( 'Top', 'ajs-builder' ), 'middle' => __( 'Middle', 'ajs-builder' ), 'bottom' => __( 'Bottom', 'ajs-builder' ) ) ),
				),
				'justify'       => array(
					'type'    => 'choose',
					'label'   => __( 'Horizontal align', 'ajs-builder' ),
					'group'   => 'Layout',
					'default' => 'start',
					'choices' => array( 'start' => __( 'Start', 'ajs-builder' ), 'center' => __( 'Center', 'ajs-builder' ), 'end' => __( 'End', 'ajs-builder' ), 'between' => __( 'Space between', 'ajs-builder' ), 'around' => __( 'Space around', 'ajs-builder' ), 'evenly' => __( 'Space evenly', 'ajs-builder' ) ),
				),
				'justify_tablet' => array(
					'type'    => 'choose',
					'label'   => __( 'Horizontal align – tablet', 'ajs-builder' ),
					'group'   => 'Layout',
					'device'  => 'tablet',
					'default' => '',
					'choices' => self::inherit_choices( array( 'start' => __( 'Start', 'ajs-builder' ), 'center' => __( 'Center', 'ajs-builder' ), 'end' => __( 'End', 'ajs-builder' ), 'between' => __( 'Space between', 'ajs-builder' ), 'around' => __( 'Space around', 'ajs-builder' ), 'evenly' => __( 'Space evenly', 'ajs-builder' ) ) ),
				),
				'justify_mobile' => array(
					'type'    => 'choose',
					'label'   => __( 'Horizontal align – mobile', 'ajs-builder' ),
					'group'   => 'Layout',
					'device'  => 'mobile',
					'default' => '',
					'choices' => self::inherit_choices( array( 'start' => __( 'Start', 'ajs-builder' ), 'center' => __( 'Center', 'ajs-builder' ), 'end' => __( 'End', 'ajs-builder' ), 'between' => __( 'Space between', 'ajs-builder' ), 'around' => __( 'Space around', 'ajs-builder' ), 'evenly' => __( 'Space evenly', 'ajs-builder' ) ) ),
				),
				'wrap'          => array(
					'type'    => 'choose',
					'label'   => __( 'Wrapping', 'ajs-builder' ),
					'group'   => 'Layout',
					'default' => 'wrap',
					'choices' => array( 'wrap' => __( 'Wrap', 'ajs-builder' ), 'nowrap' => __( 'No wrap', 'ajs-builder' ) ),
				),
				'wrap_tablet'   => array(
					'type'    => 'choose',
					'label'   => __( 'Wrapping – tablet', 'ajs-builder' ),
					'group'   => 'Layout',
					'device'  => 'tablet',
					'default' => '',
					'choices' => self::inherit_choices( array( 'wrap' => __( 'Wrap', 'ajs-builder' ), 'nowrap' => __( 'No wrap', 'ajs-builder' ) ) ),
				),
				'wrap_mobile'   => array(
					'type'    => 'choose',
					'label'   => __( 'Wrapping – mobile', 'ajs-builder' ),
					'group'   => 'Layout',
					'device'  => 'mobile',
					'default' => '',
					'choices' => self::inherit_choices( array( 'wrap' => __( 'Wrap', 'ajs-builder' ), 'nowrap' => __( 'No wrap', 'ajs-builder' ) ) ),
				),
				'stack_tablet'  => array(
					'type'    => 'switch',
					'label'   => __( 'Stack columns on tablet', 'ajs-builder' ),
					'group'   => 'Layout',
					'device'  => 'tablet',
					'default' => false,
					'hint'    => __( 'When off, columns stay side by side on tablet.', 'ajs-builder' ),
				),
				'stack_mobile'  => array(
					'type'    => 'switch',
					'label'   => __( 'Stack columns on mobile', 'ajs-builder' ),
					'group'   => 'Layout',
					'device'  => 'mobile',
					'default' => true,
					'hint'    => __( 'Turn off to keep 2–3 columns inline on phones.', 'ajs-builder' ),
				),
				'bg_color'      => array(
					'type'       => 'color',
					'label'      => __( 'Background colour', 'ajs-builder' ),
					'group'      => 'Style',
					'gradient'   => true,
					'responsive' => true,
				),
				'bg_image'      => array(
					'type'       => 'media',
					'label'      => __( 'Background image', 'ajs-builder' ),
					'group'      => 'Style',
					'default'    => array( 'id' => 0, 'url' => '' ),
					'responsive' => true,
				),
				'bg_size'       => array(
					'type'    => 'select',
					'label'   => __( 'Background image size', 'ajs-builder' ),
					'group'   => 'Style',
					'default' => 'cover',
					'choices' => array(
						'cover'   => __( 'Cover (fill, may crop)', 'ajs-builder' ),
						'contain' => __( 'Contain (whole image)', 'ajs-builder' ),
						'auto'    => __( 'Original size', 'ajs-builder' ),
						'stretch' => __( 'Stretch (100% × 100%)', 'ajs-builder' ),
						'custom'  => __( 'Custom width (%)', 'ajs-builder' ),
					),
				),
				'bg_size_custom' => array(
					'type'    => 'slider',
					'label'   => __( 'Image width (%)', 'ajs-builder' ),
					'group'   => 'Style',
					'default' => 100,
					'min'     => 5,
					'max'     => 300,
					'show_if' => array( 'bg_size' => 'custom' ),
				),
				'bg_position'   => array(
					'type'    => 'select',
					'label'   => __( 'Background image position', 'ajs-builder' ),
					'group'   => 'Style',
					'default' => 'center center',
					'choices' => array(
						'center center' => __( 'Center', 'ajs-builder' ),
						'top center'    => __( 'Top', 'ajs-builder' ),
						'bottom center' => __( 'Bottom', 'ajs-builder' ),
						'center left'   => __( 'Left', 'ajs-builder' ),
						'center right'  => __( 'Right', 'ajs-builder' ),
						'top left'      => __( 'Top left', 'ajs-builder' ),
						'top right'     => __( 'Top right', 'ajs-builder' ),
						'bottom left'   => __( 'Bottom left', 'ajs-builder' ),
						'bottom right'  => __( 'Bottom right', 'ajs-builder' ),
					),
				),
				'bg_repeat'     => array(
					'type'    => 'select',
					'label'   => __( 'Background image repeat', 'ajs-builder' ),
					'group'   => 'Style',
					'default' => 'no-repeat',
					'choices' => array(
						'no-repeat' => __( 'No repeat', 'ajs-builder' ),
						'repeat'    => __( 'Tile', 'ajs-builder' ),
						'repeat-x'  => __( 'Repeat horizontally', 'ajs-builder' ),
						'repeat-y'  => __( 'Repeat vertically', 'ajs-builder' ),
					),
				),
				'bg_opacity'    => array(
					'type'    => 'slider',
					'label'   => __( 'Background opacity (%)', 'ajs-builder' ),
					'group'   => 'Style',
					'default' => 100,
					'min'     => 0,
					'max'     => 100,
					'hint'    => __( 'Fades the background colour/image only — the section content stays fully opaque.', 'ajs-builder' ),
				),
				'bg_overlay'    => array(
					'type'     => 'color',
					'label'    => __( 'Background overlay', 'ajs-builder' ),
					'group'    => 'Style',
					'gradient' => true,
					'hint'     => __( 'Solid colour or gradient painted over the background image. Gradient overlays also show without an image.', 'ajs-builder' ),
				),
				'bg_overlay_opacity' => array(
					'type'    => 'slider',
					'label'   => __( 'Overlay opacity (%)', 'ajs-builder' ),
					'group'   => 'Style',
					'default' => 50,
					'min'     => 0,
					'max'     => 100,
				),
				'radius'        => array(
					'type'       => 'number',
					'label'      => __( 'Border radius (px)', 'ajs-builder' ),
					'group'      => 'Style',
					'min'        => 0,
					'responsive' => true,
				),
				'text_color'    => array(
					'type'       => 'color',
					'label'      => __( 'Text colour', 'ajs-builder' ),
					'group'      => 'Style',
					'responsive' => true,
				),
				'padding'       => array(
					'type'           => 'dimensions',
					'label'          => __( 'Padding', 'ajs-builder' ),
					'group'          => 'Style',
					'responsive'     => true,
					'device_control' => true,
					'default'        => array( 'unit' => 'px', 'top' => 48, 'right' => 0, 'bottom' => 48, 'left' => 0 ),
				),
				'margin'        => array(
					'type'           => 'dimensions',
					'label'          => __( 'Margin', 'ajs-builder' ),
					'group'          => 'Advanced',
					'responsive'     => true,
					'device_control' => true,
					'default'        => array( 'unit' => 'px', 'top' => 0, 'right' => 0, 'bottom' => 0, 'left' => 0 ),
				),
				'anchor'        => array(
					'type'        => 'text',
					'label'       => __( 'Anchor', 'ajs-builder' ),
					'group'       => 'Advanced',
					'placeholder' => 'about-us',
					'hint'        => __( 'Adds an ID to this section. Link to it with #about-us from a button, menu item or any link; same-page links scroll smoothly.', 'ajs-builder' ),
				),
				'css_class'     => array(
					'type'  => 'text',
					'label' => __( 'CSS class', 'ajs-builder' ),
					'group' => 'Advanced',
				),
				'css_id'        => array(
					'type'  => 'text',
					'label' => __( 'CSS ID', 'ajs-builder' ),
					'group' => 'Advanced',
					'hint'  => __( 'For styling with the theme\'s Additional CSS. Use Anchor above for one-page links.', 'ajs-builder' ),
				),
			),
			'column'  => array(
				'width'      => array(
					'type'        => 'number',
					'label'       => __( 'Column width (%)', 'ajs-builder' ),
					'group'       => 'Layout',
					'placeholder' => __( 'auto', 'ajs-builder' ),
				),
				'width_tablet' => array(
					'type'        => 'number',
					'label'       => __( 'Width – tablet (%)', 'ajs-builder' ),
					'group'       => 'Layout',
					'device'      => 'tablet',
					'placeholder' => __( 'inherit', 'ajs-builder' ),
				),
				'width_mobile' => array(
					'type'        => 'number',
					'label'       => __( 'Width – mobile (%)', 'ajs-builder' ),
					'group'       => 'Layout',
					'device'      => 'mobile',
					'placeholder' => __( 'inherit', 'ajs-builder' ),
				),
				'v_align'    => array(
					'type'    => 'choose',
					'label'   => __( 'Content align', 'ajs-builder' ),
					'group'   => 'Layout',
					'default' => '',
					'choices' => array( '' => __( 'Default', 'ajs-builder' ), 'top' => __( 'Top', 'ajs-builder' ), 'center' => __( 'Middle', 'ajs-builder' ), 'bottom' => __( 'Bottom', 'ajs-builder' ) ),
				),
				'v_align_tablet' => array(
					'type'    => 'choose',
					'label'   => __( 'Content align – tablet', 'ajs-builder' ),
					'group'   => 'Layout',
					'device'  => 'tablet',
					'default' => '',
					'choices' => self::inherit_choices( array( 'top' => __( 'Top', 'ajs-builder' ), 'center' => __( 'Middle', 'ajs-builder' ), 'bottom' => __( 'Bottom', 'ajs-builder' ) ) ),
				),
				'v_align_mobile' => array(
					'type'    => 'choose',
					'label'   => __( 'Content align – mobile', 'ajs-builder' ),
					'group'   => 'Layout',
					'device'  => 'mobile',
					'default' => '',
					'choices' => self::inherit_choices( array( 'top' => __( 'Top', 'ajs-builder' ), 'center' => __( 'Middle', 'ajs-builder' ), 'bottom' => __( 'Bottom', 'ajs-builder' ) ) ),
				),
				'direction'  => array(
					'type'         => 'choose',
					'label'        => __( 'Modules layout', 'ajs-builder' ),
					'group'        => 'Layout',
					'default'      => 'column',
					'responsive'   => true,
					'min_children' => 2,
					'hint'         => __( 'Stack the modules vertically or place them side by side (inline).', 'ajs-builder' ),
					'choices'      => array(
						'column' => __( 'Vertical', 'ajs-builder' ),
						'row'    => __( 'Horizontal', 'ajs-builder' ),
					),
				),
				'sticky'     => array(
					'type'    => 'switch',
					'label'   => __( 'Sticky on scroll', 'ajs-builder' ),
					'group'   => 'Layout',
					'default' => false,
					'hint'    => __( 'Stays pinned to the top while the page scrolls. A container alone in its section makes the whole section sticky; side-by-side containers stick within their section.', 'ajs-builder' ),
				),
				'sticky_offset' => array(
					'type'    => 'number',
					'label'   => __( 'Sticky offset from top (px)', 'ajs-builder' ),
					'group'   => 'Layout',
					'default' => 0,
					'min'     => 0,
					'hint'    => __( 'Gap above the container while stuck, e.g. the height of a sticky header.', 'ajs-builder' ),
					'show_if' => array( 'sticky' => true ),
				),
				'sticky_mobile' => array(
					'type'    => 'switch',
					'label'   => __( 'Keep sticky on mobile', 'ajs-builder' ),
					'group'   => 'Layout',
					'default' => false,
					'show_if' => array( 'sticky' => true ),
				),
				'bg_color'   => array(
					'type'       => 'color',
					'label'      => __( 'Background colour', 'ajs-builder' ),
					'group'      => 'Style',
					'gradient'   => true,
					'responsive' => true,
				),
				'bg_image'   => array(
					'type'       => 'media',
					'label'      => __( 'Background image', 'ajs-builder' ),
					'group'      => 'Style',
					'default'    => array( 'id' => 0, 'url' => '' ),
					'responsive' => true,
				),
				'radius'     => array(
					'type'       => 'number',
					'label'      => __( 'Border radius (px)', 'ajs-builder' ),
					'group'      => 'Style',
					'min'        => 0,
					'responsive' => true,
				),
				'text_color' => array(
					'type'       => 'color',
					'label'      => __( 'Text colour', 'ajs-builder' ),
					'group'      => 'Style',
					'responsive' => true,
				),
				'padding'    => array(
					'type'           => 'dimensions',
					'label'          => __( 'Padding', 'ajs-builder' ),
					'group'          => 'Style',
					'responsive'     => true,
					'device_control' => true,
					'default'        => array( 'unit' => 'px', 'top' => 0, 'right' => 0, 'bottom' => 0, 'left' => 0 ),
				),
				'margin'     => array(
					'type'           => 'dimensions',
					'label'          => __( 'Margin', 'ajs-builder' ),
					'group'          => 'Advanced',
					'responsive'     => true,
					'device_control' => true,
					'default'        => array( 'unit' => 'px', 'top' => 0, 'right' => 0, 'bottom' => 0, 'left' => 0 ),
				),
				'css_class'  => array(
					'type'  => 'text',
					'label' => __( 'CSS class', 'ajs-builder' ),
					'group' => 'Advanced',
				),
				'css_id'     => array(
					'type'  => 'text',
					'label' => __( 'CSS ID', 'ajs-builder' ),
					'group' => 'Advanced',
				),
			),
		);

		foreach ( array( 'section', 'column' ) as $ajsb_builder_type ) {
			$controls[ $ajsb_builder_type ] = array_merge( $controls[ $ajsb_builder_type ], self::visibility_fields() );
		}

		return $controls;
	}

	/**
	 * Device visibility switches shared by every element.
	 *
	 * @return array
	 */
	public static function visibility_fields() {
		return array(
			'hide_desktop' => array(
				'type'    => 'switch',
				'label'   => __( 'Hide on desktop', 'ajs-builder' ),
				'group'   => 'Responsive',
				'default' => false,
			),
			'hide_tablet'  => array(
				'type'    => 'switch',
				'label'   => __( 'Hide on tablet', 'ajs-builder' ),
				'group'   => 'Responsive',
				'default' => false,
			),
			'hide_mobile'  => array(
				'type'    => 'switch',
				'label'   => __( 'Hide on mobile', 'ajs-builder' ),
				'group'   => 'Responsive',
				'default' => false,
			),
		);
	}

	/**
	 * Shared "Advanced" controls added to every widget.
	 *
	 * @return array
	 */
	public static function advanced_controls() {
		return array_merge(
			array(
				'padding'   => array(
					'type'           => 'dimensions',
					'label'          => __( 'Padding', 'ajs-builder' ),
					'group'          => 'Advanced',
					'responsive'     => true,
					'device_control' => true,
					'default'        => array( 'unit' => 'px', 'top' => 0, 'right' => 0, 'bottom' => 0, 'left' => 0 ),
				),
				'margin'    => array(
					'type'           => 'dimensions',
					'label'          => __( 'Margin', 'ajs-builder' ),
					'group'          => 'Advanced',
					'responsive'     => true,
					'device_control' => true,
					'default'        => array( 'unit' => 'px', 'top' => 0, 'right' => 0, 'bottom' => 0, 'left' => 0 ),
				),
				'css_class' => array(
					'type'  => 'text',
					'label' => __( 'CSS class', 'ajs-builder' ),
					'group' => 'Advanced',
				),
				'css_id'    => array(
					'type'  => 'text',
					'label' => __( 'CSS ID', 'ajs-builder' ),
					'group' => 'Advanced',
				),
			),
			self::visibility_fields()
		);
	}
}
