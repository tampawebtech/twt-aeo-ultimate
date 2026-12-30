<?php
/**
 * "SEO titles and descriptions" on the AEO Dashboard.
 *
 * The same two fields the editor's "Finish this page" panel shows, for every
 * published page in one list. Reads through TWTAEO_Publish_Ready and saves
 * through the panel's own REST route, so there is one stored value and one set
 * of rules however it is edited.
 *
 * @package TWT_AEO_Ultimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TWTAEO_SEO_Fields_List {

	const PER_PAGE = 10;
	const ANCHOR   = 'twtaeo-seo-fields';

	private function __construct() {}

	public static function register_hooks() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	/** @param string $hook */
	public static function enqueue_assets( $hook ) {
		if ( 'toplevel_page_twt-aeo' !== $hook ) {
			return;
		}
		$css = 'admin/assets/css/seo-fields.css';
		$js  = 'admin/assets/js/seo-fields.js';
		wp_enqueue_style( 'twt-aeo-seo-fields', TWTAEO_PLUGIN_URL . $css, array( 'twt-aeo-admin' ), TWTAEO_VERSION . '.' . filemtime( TWTAEO_PLUGIN_DIR . $css ) );
		wp_enqueue_script( 'twt-aeo-seo-fields', TWTAEO_PLUGIN_URL . $js, array( 'wp-api-fetch' ), TWTAEO_VERSION . '.' . filemtime( TWTAEO_PLUGIN_DIR . $js ), true );
		wp_localize_script(
			'twt-aeo-seo-fields',
			'twtAeoSeoFields',
			array(
				'path'     => '/aeo/v1/publish-ready/save',
				'generate' => '/aeo/v1/publish-ready/generate',
				'missing'  => '/aeo/v1/publish-ready/missing',
				'i18n' => array(
					/* translators: 1: characters typed, 2: suggested number of characters. */
					'count'   => __( '%1$d of about %2$d characters', 'twt-aeo-ultimate' ),
					'saving'  => __( 'Saving…', 'twt-aeo-ultimate' ),
					'saved'   => __( 'Saved', 'twt-aeo-ultimate' ),
					'unsaved' => __( 'Not saved yet', 'twt-aeo-ultimate' ),
					'failed'  => __( 'That did not go through. Try again.', 'twt-aeo-ultimate' ),
					'pickPages'  => __( 'Tick at least one page first.', 'twt-aeo-ultimate' ),
					'pickFields' => __( 'Choose titles, descriptions or both.', 'twt-aeo-ultimate' ),
					'allFilled'  => __( 'Every ticked page already has these. Tick "Also rewrite text that is already there" to write new ones.', 'twt-aeo-ultimate' ),
					'noneLeft'   => __( 'Nothing to write: no page on the site is missing these.', 'twt-aeo-ultimate' ),
					'looking'    => __( 'Looking for pages without them…', 'twt-aeo-ultimate' ),
					/* translators: 1: number of titles and descriptions, 2: number of pages. */
					'askDraft'   => __( 'Titles and descriptions to write: %1$d, on %2$d page(s). Each is one AI call on your own API key. They go into the boxes below for you to check; nothing is saved until you save it.', 'twt-aeo-ultimate' ),
					/* translators: 1: number of titles and descriptions, 2: number of pages. */
					'askSite'    => __( 'Titles and descriptions to write: %1$d, on %2$d page(s). Each is one AI call on your own API key. They are saved as they are written, and only empty fields are filled. Keep this page open until it finishes.', 'twt-aeo-ultimate' ),
					/* translators: 1: number done, 2: total number. */
					'writing'    => __( 'Writing: %1$d of %2$d', 'twt-aeo-ultimate' ),
					'stopping'   => __( 'Stopping after the ones being written now…', 'twt-aeo-ultimate' ),
					/* translators: %d: number written. */
					'doneDraft'  => __( 'Written: %d. Check them below, then click "Save all changes".', 'twt-aeo-ultimate' ),
					/* translators: %d: number written and saved. */
					'doneSite'   => __( 'Written and saved: %d.', 'twt-aeo-ultimate' ),
					/* translators: %d: number skipped. */
					'skipped'    => __( 'Skipped: %d (too little text on the page to work from, already filled in, or no usable answer).', 'twt-aeo-ultimate' ),
					'stopped'    => __( 'Stopped.', 'twt-aeo-ultimate' ),
					/* translators: %s: error message from the AI provider. */
					'halted'     => __( 'Stopped because of an error: %s', 'twt-aeo-ultimate' ),
					'draft'      => __( 'Written by AI, not saved yet', 'twt-aeo-ultimate' ),
					'savedAll'   => __( 'All changes saved.', 'twt-aeo-ultimate' ),
					'someFailed' => __( 'Some pages were not saved. Look for the red message beside them.', 'twt-aeo-ultimate' ),
				),
			)
		);
	}

	public static function render() {
		// Read-only list navigation.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$search = isset( $_GET['twtaeo_seo_s'] ) ? sanitize_text_field( wp_unslash( $_GET['twtaeo_seo_s'] ) ) : '';
		$paged  = isset( $_GET['twtaeo_seo_p'] ) ? max( 1, absint( wp_unslash( $_GET['twtaeo_seo_p'] ) ) ) : 1;
		// phpcs:enable

		$query = new WP_Query(
			array(
				'post_type'           => TWTAEO_Scan_Store::get_scannable_post_types(),
				'post_status'         => 'publish',
				'posts_per_page'      => self::PER_PAGE,
				'paged'               => $paged,
				's'                   => $search,
				'search_columns'      => array( 'post_title' ),
				'orderby'             => array( 'modified' => 'DESC', 'ID' => 'DESC' ),
				'ignore_sticky_posts' => true,
			)
		);
		$base        = admin_url( 'admin.php?page=twt-aeo' );
		$unreachable = TWTAEO_Publish_Ready::unreachable_seo_plugin();
		?>
		<div class="twt-aeo-section" id="<?php echo esc_attr( self::ANCHOR ); ?>">
			<h2><?php esc_html_e( 'SEO titles and descriptions', 'twt-aeo-ultimate' ); ?></h2>
			<p class="description" style="max-width:820px;margin-top:-4px">
				<?php esc_html_e( 'The title and description each page gives search engines and AI assistants. These are the same fields as in the page editor, under "Finish this page": change one and the other follows. Leave a field empty to use the automatic one.', 'twt-aeo-ultimate' ); ?>
			</p>

			<?php if ( $unreachable ) : ?>
				<div class="notice notice-warning inline"><p>
					<?php
					/* translators: %s: name of an SEO plugin. */
					echo esc_html( sprintf( __( '%s prints the title and description on your site, so set them there. Values saved here will not show.', 'twt-aeo-ultimate' ), $unreachable ) );
					?>
				</p></div>
			<?php endif; ?>

			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) . '#' . self::ANCHOR ); ?>" class="twtaeo-seof__search">
				<input type="hidden" name="page" value="twt-aeo">
				<label class="screen-reader-text" for="twtaeo-seo-s"><?php esc_html_e( 'Search pages by title', 'twt-aeo-ultimate' ); ?></label>
				<input type="search" id="twtaeo-seo-s" name="twtaeo_seo_s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search pages by title', 'twt-aeo-ultimate' ); ?>">
				<button type="submit" class="button"><?php esc_html_e( 'Search', 'twt-aeo-ultimate' ); ?></button>
				<?php if ( '' !== $search ) : ?>
					<a href="<?php echo esc_url( $base . '#' . self::ANCHOR ); ?>"><?php esc_html_e( 'Show all', 'twt-aeo-ultimate' ); ?></a>
				<?php endif; ?>
			</form>

			<?php if ( ! $query->posts ) : ?>
				<div class="twt-aeo-card"><p style="margin:0"><?php esc_html_e( 'No published pages found.', 'twt-aeo-ultimate' ); ?></p></div>
			<?php else : ?>
				<?php self::render_bulk( (bool) $unreachable ); ?>
				<div class="twt-aeo-card twtaeo-seof">
					<?php array_map( array( __CLASS__, 'render_row' ), $query->posts ); ?>
				</div>
				<?php
				$links = paginate_links(
					array(
						'base'         => $base . '%_%',
						'format'       => '&twtaeo_seo_p=%#%',
						'add_args'     => '' !== $search ? array( 'twtaeo_seo_s' => rawurlencode( $search ) ) : false,
						'add_fragment' => '#' . self::ANCHOR,
						'current'      => $paged,
						'total'        => $query->max_num_pages,
					)
				);
				if ( $links ) {
					echo '<div class="twt-aeo-pagination">' . wp_kses_post( $links ) . '</div>';
				}
				?>
			<?php endif; ?>
		</div>
		<?php
	}

	/** The bulk AI writer above the list. */
	private static function render_bulk( $unreachable ) {
		// Nothing written here would reach the site, so do not offer to pay for it.
		if ( $unreachable ) {
			return;
		}
		if ( ! TWTAEO_AI_Description::can_generate() ) {
			?>
			<p class="description">
				<?php esc_html_e( 'Add an AI key to have titles and descriptions written for you in bulk.', 'twt-aeo-ultimate' ); ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=twt-aeo-settings' ) ); ?>"><?php esc_html_e( 'Open Settings', 'twt-aeo-ultimate' ); ?></a>
			</p>
			<?php
			return;
		}
		?>
		<div class="twt-aeo-card twtaeo-seof__bulk" data-bulk>
			<h3><?php esc_html_e( 'Write with AI, in bulk', 'twt-aeo-ultimate' ); ?></h3>
			<div class="twtaeo-seof__options">
				<label><input type="checkbox" data-bulk-field="seo_title" checked> <?php esc_html_e( 'SEO titles', 'twt-aeo-ultimate' ); ?></label>
				<?php if ( TWTAEO_Publish_Ready::writes_descriptions() ) : ?>
					<label><input type="checkbox" data-bulk-field="meta_description" checked> <?php esc_html_e( 'Meta descriptions', 'twt-aeo-ultimate' ); ?></label>
				<?php endif; ?>
			</div>
			<div class="twtaeo-seof__options">
				<label><input type="checkbox" data-bulk-all> <?php esc_html_e( 'Tick every page in this list', 'twt-aeo-ultimate' ); ?></label>
				<label><input type="checkbox" data-bulk-rewrite> <?php esc_html_e( 'Also rewrite text that is already there (ticked pages only)', 'twt-aeo-ultimate' ); ?></label>
			</div>
			<div class="twtaeo-seof__options">
				<button type="button" class="button button-primary" data-bulk-ticked><?php esc_html_e( 'Write for ticked pages', 'twt-aeo-ultimate' ); ?></button>
				<button type="button" class="button" data-bulk-site><?php esc_html_e( 'Write all missing on the site', 'twt-aeo-ultimate' ); ?></button>
				<button type="button" class="button" data-bulk-save disabled><?php esc_html_e( 'Save all changes', 'twt-aeo-ultimate' ); ?></button>
			</div>
			<div class="twtaeo-seof__confirm" data-bulk-confirm hidden>
				<p data-bulk-ask></p>
				<button type="button" class="button button-primary" data-bulk-go><?php esc_html_e( 'Write them', 'twt-aeo-ultimate' ); ?></button>
				<button type="button" class="button" data-bulk-cancel><?php esc_html_e( 'Cancel', 'twt-aeo-ultimate' ); ?></button>
			</div>
			<div class="twtaeo-seof__options">
				<span role="status" data-bulk-status></span>
				<button type="button" class="button" data-bulk-stop hidden><?php esc_html_e( 'Stop', 'twt-aeo-ultimate' ); ?></button>
			</div>
		</div>
		<?php
	}

	private static function render_row( WP_Post $post ) {
		$name     = get_the_title( $post );
		$name     = '' !== $name ? $name : __( '(no title)', 'twt-aeo-ultimate' );
		$can_edit = current_user_can( 'edit_post', $post->ID );
		$type     = get_post_type_object( $post->post_type );
		?>
		<div class="twtaeo-seof__row" data-post-id="<?php echo (int) $post->ID; ?>">
			<div class="twtaeo-seof__page">
				<strong>
					<?php if ( $can_edit ) : ?>
						<input type="checkbox" data-pick aria-label="<?php /* translators: %s: page title. */ echo esc_attr( sprintf( __( 'Write with AI: %s', 'twt-aeo-ultimate' ), $name ) ); ?>">
					<?php endif; ?>
					<?php echo esc_html( $name ); ?>
				</strong>
				<span class="description"><?php echo esc_html( $type ? $type->labels->singular_name : $post->post_type ); ?></span>
				<span>
					<?php if ( $can_edit ) : ?>
						<a href="<?php echo esc_url( (string) get_edit_post_link( $post->ID, 'raw' ) ); ?>"><?php esc_html_e( 'Edit page', 'twt-aeo-ultimate' ); ?></a> ·
					<?php endif; ?>
					<a href="<?php echo esc_url( get_permalink( $post ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View', 'twt-aeo-ultimate' ); ?></a>
				</span>
			</div>
			<div class="twtaeo-seof__fields">
				<?php
				if ( ! $can_edit ) {
					echo '<p class="description">' . esc_html__( 'You cannot edit this page.', 'twt-aeo-ultimate' ) . '</p></div></div>';
					return;
				}
				foreach ( TWTAEO_Publish_Ready::search_fields( $post ) as $field ) :
					$inherited = TWTAEO_Publish_Ready::INHERITED === $field['state'];
					$value     = $inherited ? '' : $field['value'];
					$hint      = $inherited ? $field['value'] : $field['fallback'];
					$id        = 'twtaeo-seof-' . $post->ID . '-' . $field['id'];
					?>
					<div class="twtaeo-seof__field">
						<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $field['label'] ); ?></label>
						<?php if ( 'seo_title' === $field['id'] ) : ?>
							<input type="text" id="<?php echo esc_attr( $id ); ?>" data-field="seo_title" data-target="<?php echo (int) $field['target']; ?>" value="<?php echo esc_attr( $value ); ?>" placeholder="<?php echo esc_attr( $hint ); ?>">
						<?php else : ?>
							<textarea rows="2" id="<?php echo esc_attr( $id ); ?>" data-field="<?php echo esc_attr( $field['id'] ); ?>" data-target="<?php echo (int) $field['target']; ?>" placeholder="<?php echo esc_attr( $hint ); ?>"><?php echo esc_textarea( $value ); ?></textarea>
						<?php endif; ?>
						<span class="description" data-count></span>
						<?php if ( TWTAEO_Publish_Ready::TEMPLATED === $field['state'] ) : ?>
							<span class="description" data-warn><?php esc_html_e( 'Your SEO plugin builds this from a pattern. Writing one here replaces the pattern for this page only.', 'twt-aeo-ultimate' ); ?></span>
						<?php elseif ( TWTAEO_Publish_Ready::UNKNOWN === $field['state'] ) : ?>
							<span class="description" data-warn><?php esc_html_e( 'This plugin cannot read where your SEO plugin keeps this field, so it may already be set.', 'twt-aeo-ultimate' ); ?></span>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>
				<div class="twtaeo-seof__actions">
					<button type="button" class="button button-primary" data-save disabled aria-label="<?php /* translators: %s: page title. */ echo esc_attr( sprintf( __( 'Save title and description for %s', 'twt-aeo-ultimate' ), $name ) ); ?>"><?php esc_html_e( 'Save', 'twt-aeo-ultimate' ); ?></button>
					<span role="status" data-status></span>
				</div>
			</div>
		</div>
		<?php
	}
}
