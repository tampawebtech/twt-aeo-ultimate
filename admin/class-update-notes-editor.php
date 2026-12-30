<?php
/**
 * Update Notes in the post editor: a document panel in the block editor, a
 * meta box in the classic one, and the AJAX calls both share with the Stale
 * claims report.
 *
 * The block editor saves notes with the post, through the REST meta field
 * (TWTAEO_Update_Notes::register_meta). A post type that has no meta in REST
 * gets the meta box in the block editor as well.
 *
 * @package TWT_AEO_Ultimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TWTAEO_Update_Notes_Editor {

	const BOX_ID = 'twt-aeo-update-notes';
	const FIELD  = 'twtaeo_un';
	const NONCE  = 'twtaeo_un_nonce';

	private function __construct() {}

	public static function register_hooks() {
		if ( ! TWTAEO_Update_Notes::is_active() ) {
			return;
		}
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_boxes' ) );
		// Before the freshness record (15) and the AEO Score (20) read the post.
		add_action( 'save_post', array( __CLASS__, 'save_classic' ), 8, 2 );
		add_action( 'admin_notices', array( __CLASS__, 'show_error' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );

		add_action( 'wp_ajax_twtaeo_notes_panel', array( __CLASS__, 'ajax_panel' ) );
		add_action( 'wp_ajax_twtaeo_stale_ignore', array( __CLASS__, 'ajax_ignore' ) );
		add_action( 'wp_ajax_twtaeo_stale_scan', array( __CLASS__, 'ajax_scan' ) );
		add_action( 'wp_ajax_twtaeo_stale_price', array( __CLASS__, 'ajax_price' ) );
	}

	/** Link to a page's editor with the panel open. */
	public static function edit_url( $post_id ) {
		$url = get_edit_post_link( $post_id, 'raw' );
		return $url ? add_query_arg( 'twtaeo_note', 1, $url ) . '#' . self::BOX_ID : '';
	}

	// ── Classic editor ───────────────────────────────────────────────────────

	public static function add_meta_boxes() {
		foreach ( (array) TWTAEO_Update_Notes::settings( 'post_types' ) as $type ) {
			add_meta_box(
				self::BOX_ID,
				__( 'Update notes', 'twt-aeo-ultimate' ),
				array( __CLASS__, 'render_box' ),
				$type,
				'normal',
				'default',
				// Left out of the block editor where the panel does the job.
				array( '__back_compat_meta_box' => TWTAEO_Update_Notes::rest_ready( $type ) )
			);
		}
	}

	/**
	 * @param WP_Post $post
	 */
	public static function render_box( $post ) {
		wp_nonce_field( 'twtaeo_un_' . $post->ID, self::NONCE );
		$notes  = TWTAEO_Update_Notes::get_notes( $post->ID );
		$old    = TWTAEO_Update_Notes::get_old_wording( $post->ID );
		$counts = TWTAEO_Stale_Claims::is_active() ? TWTAEO_Stale_Claims::counts_by_entry( $post->ID ) : array();
		?>
		<div class="twtaeo-un" id="twtaeo-un-box">
			<?php self::render_matches( $post->ID ); ?>
			<p class="description"><?php esc_html_e( 'When a fact on this page changes, say so in one sentence. Visitors and AI assistants see the note with its date, and it counts as a meaningful update.', 'twt-aeo-ultimate' ); ?></p>
			<div class="twtaeo-un__new">
				<?php
				self::render_row(
					'new0',
					array(
						'date' => wp_date( 'Y-m-d' ),
						'note' => '',
					),
					array(),
					true
				);
				?>
			</div>
			<p class="twtaeo-un__more" hidden><button type="button" class="button"><?php esc_html_e( 'Add another note', 'twt-aeo-ultimate' ); ?></button></p>
			<?php if ( $notes ) : ?>
				<p class="twtaeo-un__head"><strong><?php esc_html_e( 'Saved notes', 'twt-aeo-ultimate' ); ?></strong></p>
				<?php foreach ( $notes as $e ) : ?>
					<details class="twtaeo-un__entry">
						<summary>
							<strong><?php echo esc_html( TWTAEO_Update_Notes::display_date( $e['date'] ) ); ?></strong>
							<?php echo esc_html( $e['note'] ); ?>
							<?php if ( ! empty( $counts[ $e['id'] ] ) ) : ?>
								<span class="twtaeo-un__count"><?php echo esc_html( self::count_text( $counts[ $e['id'] ] ) ); ?></span>
							<?php endif; ?>
						</summary>
						<?php self::render_row( $e['id'], $e, $old[ $e['id'] ] ?? array(), false ); ?>
					</details>
				<?php endforeach; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_row( $key, array $e, array $phrases, $is_new ) {
		$name = self::FIELD . '[' . $key . ']';
		$id   = 'twtaeo-un-' . $key;
		?>
		<div class="twtaeo-un__row" data-twtaeo-un-row="<?php echo esc_attr( $key ); ?>">
			<p>
				<label for="<?php echo esc_attr( $id ); ?>-date"><?php esc_html_e( 'Date', 'twt-aeo-ultimate' ); ?></label><br>
				<input type="date" id="<?php echo esc_attr( $id ); ?>-date" name="<?php echo esc_attr( $name ); ?>[date]" value="<?php echo esc_attr( $e['date'] ); ?>" max="<?php echo esc_attr( wp_date( 'Y-m-d' ) ); ?>">
			</p>
			<p>
				<label for="<?php echo esc_attr( $id ); ?>-note"><?php esc_html_e( 'What changed', 'twt-aeo-ultimate' ); ?></label><br>
				<input type="text" class="widefat" id="<?php echo esc_attr( $id ); ?>-note" name="<?php echo esc_attr( $name ); ?>[note]" value="<?php echo esc_attr( $e['note'] ); ?>" maxlength="<?php echo (int) TWTAEO_Update_Notes::MAX_NOTE; ?>" data-twtaeo-un-note>
			</p>
			<p>
				<label for="<?php echo esc_attr( $id ); ?>-old"><?php esc_html_e( 'Old wording to check for', 'twt-aeo-ultimate' ); ?></label><br>
				<textarea class="widefat" rows="2" id="<?php echo esc_attr( $id ); ?>-old" name="<?php echo esc_attr( $name ); ?>[old]" data-twtaeo-un-old><?php echo esc_textarea( implode( "\n", $phrases ) ); ?></textarea>
				<span class="description"><?php echo esc_html( self::strings()['oldHelp'] . ' ' . self::strings()['oldFormat'] ); ?></span>
			</p>
			<div class="twtaeo-un__warn" data-twtaeo-un-warn></div>
			<?php if ( ! $is_new ) : ?>
				<p><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[delete]" value="1"> <?php esc_html_e( 'Delete this note when I save', 'twt-aeo-ultimate' ); ?></label></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/** What this page still says that a note has retired. */
	private static function render_matches( $post_id ) {
		if ( ! TWTAEO_Stale_Claims::is_active() ) {
			return;
		}
		foreach ( self::panel_matches( $post_id ) as $m ) {
			echo '<div class="notice notice-warning inline" data-twtaeo-un-match="' . (int) $m['id'] . '"><p>' . esc_html( $m['text'] ) . ' <span class="description">' . esc_html( $m['where'] ) . '</span> <button type="button" class="button-link" data-twtaeo-un-ignore="' . (int) $m['id'] . '">' . esc_html__( 'Ignore', 'twt-aeo-ultimate' ) . '</button></p></div>';
		}
	}

	/**
	 * Merge the form over the stored notes: a note the form does not mention
	 * (added elsewhere since the page was opened) is kept.
	 *
	 * @param int     $post_id
	 * @param WP_Post $post
	 */
	public static function save_classic( $post_id, $post ) {
		if ( ! isset( $_POST[ self::FIELD ], $_POST[ self::NONCE ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ), 'twtaeo_un_' . $post_id ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) || ! TWTAEO_Update_Notes::applies_to( $post->post_type ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field is sanitized below and in TWTAEO_Update_Notes::prepare().
		$form = (array) wp_unslash( $_POST[ self::FIELD ] );
		$old  = TWTAEO_Update_Notes::get_old_wording( $post_id );
		$list = array();

		foreach ( $form as $key => $row ) {
			if ( 0 !== strpos( (string) $key, 'new' ) || ! is_array( $row ) ) {
				continue;
			}
			$note    = sanitize_text_field( $row['note'] ?? '' );
			$phrases = sanitize_textarea_field( $row['old'] ?? '' );
			if ( '' === $note && '' === $phrases ) {
				continue; // The empty form.
			}
			$id         = wp_generate_password( 12, false );
			$old[ $id ] = $phrases;
			$list[]     = array(
				'id'   => $id,
				'date' => sanitize_text_field( $row['date'] ?? '' ),
				'note' => $note,
			);
		}
		foreach ( TWTAEO_Update_Notes::get_notes( $post_id ) as $e ) {
			$row = isset( $form[ $e['id'] ] ) && is_array( $form[ $e['id'] ] ) ? $form[ $e['id'] ] : null;
			if ( $row ) {
				if ( ! empty( $row['delete'] ) ) {
					continue;
				}
				$e['note']       = sanitize_text_field( $row['note'] ?? $e['note'] );
				$e['date']       = sanitize_text_field( $row['date'] ?? $e['date'] );
				$old[ $e['id'] ] = sanitize_textarea_field( $row['old'] ?? '' );
			}
			$list[] = $e;
		}

		$saved = TWTAEO_Update_Notes::save( $post_id, $list, $old );
		if ( is_wp_error( $saved ) ) {
			set_transient( 'twtaeo_un_error_' . get_current_user_id(), $saved->get_error_message(), 5 * MINUTE_IN_SECONDS );
		}
	}

	/** The page itself was saved; say why its notes were not. */
	public static function show_error() {
		$screen = get_current_screen();
		if ( ! $screen || 'post' !== $screen->base ) {
			return;
		}
		$key     = 'twtaeo_un_error_' . get_current_user_id();
		$message = get_transient( $key );
		if ( $message ) {
			delete_transient( $key );
			echo '<div class="notice notice-error is-dismissible"><p><strong>' . esc_html__( 'Update notes were not saved.', 'twt-aeo-ultimate' ) . '</strong> ' . esc_html( $message ) . '</p></div>';
		}
	}

	// ── Assets ───────────────────────────────────────────────────────────────

	private static function asset( $path ) {
		$file = TWTAEO_PLUGIN_DIR . $path;
		return array( TWTAEO_PLUGIN_URL . $path, TWTAEO_VERSION . '.' . ( file_exists( $file ) ? filemtime( $file ) : 0 ) );
	}

	/**
	 * @param string $hook
	 */
	public static function enqueue_assets( $hook ) {
		$post = in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ? get_post() : null;
		if ( ! $post || ! TWTAEO_Update_Notes::applies_to( $post->post_type ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		$screen = get_current_screen();
		$panel  = $screen && $screen->is_block_editor() && TWTAEO_Update_Notes::rest_ready( $post->post_type );

		list( $url, $ver ) = self::asset( 'admin/assets/css/update-notes.css' );
		wp_enqueue_style( 'twt-aeo-update-notes-admin', $url, array(), $ver );
		list( $url, $ver ) = self::asset( 'admin/assets/js/stale-matcher.js' );
		wp_enqueue_script( 'twt-aeo-stale-matcher', $url, array(), $ver, true );

		$handle            = $panel ? 'twt-aeo-update-notes-editor' : 'twt-aeo-update-notes-classic';
		list( $url, $ver ) = self::asset( $panel ? 'admin/assets/js/update-notes-editor.js' : 'admin/assets/js/update-notes-classic.js' );
		wp_enqueue_script(
			$handle,
			$url,
			$panel
				? array( 'twt-aeo-stale-matcher', 'wp-plugins', 'wp-editor', 'wp-edit-post', 'wp-element', 'wp-components', 'wp-data', 'wp-blocks', 'wp-block-editor', 'wp-date' )
				: array( 'twt-aeo-stale-matcher' ),
			$ver,
			true
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only opens a panel.
		$open = isset( $_GET['twtaeo_note'] );
		wp_localize_script(
			$handle,
			'twtaeoUpdateNotesData',
			array(
				'postId'     => $post->ID,
				'ajax'       => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( 'twtaeo_notes' ),
				'meta'       => TWTAEO_Update_Notes::META,
				'metaOld'    => TWTAEO_Update_Notes::META_OLD,
				'block'      => TWTAEO_Update_Notes::BLOCK,
				'today'      => wp_date( 'Y-m-d' ),
				'dateFormat' => get_option( 'date_format' ),
				'maxNote'    => TWTAEO_Update_Notes::MAX_NOTE,
				'maxEntries' => TWTAEO_Update_Notes::MAX_ENTRIES,
				'maxPhrases' => TWTAEO_Update_Notes::MAX_PHRASES,
				'open'       => $open ? 1 : 0,
				'stale'      => TWTAEO_Stale_Claims::is_active() ? 1 : 0,
				'panel'      => self::panel_data( $post->ID ),
				'i18n'       => self::strings(),
			)
		);
	}

	private static function strings() {
		return array(
			'title'       => __( 'Update notes', 'twt-aeo-ultimate' ),
			'intro'       => __( 'When a fact on this page changes, say so in one sentence. Visitors and AI assistants see the note with its date, and it counts as a meaningful update.', 'twt-aeo-ultimate' ),
			'date'        => __( 'Date', 'twt-aeo-ultimate' ),
			'note'        => __( 'What changed', 'twt-aeo-ultimate' ),
			'old'         => __( 'Old wording to check for', 'twt-aeo-ultimate' ),
			'oldHelp'     => __( 'Never shown on the page. Used only to find the old fact elsewhere on your site.', 'twt-aeo-ultimate' ),
			'oldFormat'   => __( 'One phrase per line, such as $49 a month. Put a phrase in double quotes to match it exactly as typed.', 'twt-aeo-ultimate' ),
			'add'         => __( 'Add note', 'twt-aeo-ultimate' ),
			'save'        => __( 'Change note', 'twt-aeo-ultimate' ),
			'cancel'      => __( 'Cancel', 'twt-aeo-ultimate' ),
			'edit'        => __( 'Edit', 'twt-aeo-ultimate' ),
			'delete'      => __( 'Delete', 'twt-aeo-ultimate' ),
			'ignore'      => __( 'Ignore', 'twt-aeo-ultimate' ),
			'pending'     => __( 'Saved when you update the page.', 'twt-aeo-ultimate' ),
			'notAdded'    => __( 'This note is not added yet. Click "Add note", then save the page.', 'twt-aeo-ultimate' ),
			'needNote'    => __( 'Write what changed first.', 'twt-aeo-ultimate' ),
			'needDate'    => __( 'Choose a date that is not in the future.', 'twt-aeo-ultimate' ),
			'full'        => __( 'This page has the most notes it can hold. Delete an old one first.', 'twt-aeo-ultimate' ),
			'tooMany'     => __( 'Old wording can have up to 10 phrases.', 'twt-aeo-ultimate' ),
			/* translators: %s: the phrase. */
			'number'      => __( '"%s" is a bare number and would match too much. Add its currency or unit, such as $49 or 49 seats.', 'twt-aeo-ultimate' ),
			/* translators: %s: the phrase. */
			'badPhrase'   => __( '"%s" cannot be checked. Use 3 to 200 characters.', 'twt-aeo-ultimate' ),
			/* translators: %s: the phrase. */
			'short'       => __( 'Short phrase: "%s" may match unrelated text.', 'twt-aeo-ultimate' ),
			/* translators: 1: the phrase, 2: where, such as Paragraph or Excerpt. */
			'stillHere'   => __( 'This old wording still appears on this page: "%1$s" (%2$s).', 'twt-aeo-ultimate' ),
			/* translators: %s: the phrase. */
			'inNote'      => __( 'Your note repeats the old wording "%s".', 'twt-aeo-ultimate' ),
			'whereTitle'  => __( 'Title', 'twt-aeo-ultimate' ),
			'whereExcerpt' => __( 'Excerpt', 'twt-aeo-ultimate' ),
			'whereText'   => __( 'Page text', 'twt-aeo-ultimate' ),
			'blockEmpty'  => __( 'Update notes appear here once this page has one. The old wording is never shown.', 'twt-aeo-ultimate' ),
			'blockLabel'  => __( 'Updated', 'twt-aeo-ultimate' ),
			'failed'      => __( 'That did not work. Reload the page and try again.', 'twt-aeo-ultimate' ),
		);
	}

	/** "2 pages still say it", for a note. */
	public static function count_text( $count ) {
		/* translators: %d: number of places. */
		return sprintf( _n( '%d stale match', '%d stale matches', $count, 'twt-aeo-ultimate' ), $count );
	}

	// ── AJAX ─────────────────────────────────────────────────────────────────

	private static function panel_matches( $post_id ) {
		$out = array();
		foreach ( TWTAEO_Stale_Claims::matches_on( $post_id ) as $row ) {
			$out[] = array(
				'id'    => (int) $row->id,
				'text'  => TWTAEO_Stale_Claims::sentence( $row ),
				'where' => TWTAEO_Stale_Claims::location_label( $row->location ),
			);
		}
		return $out;
	}

	private static function panel_data( $post_id ) {
		if ( ! TWTAEO_Stale_Claims::is_active() ) {
			return array(
				'matches' => array(),
				'counts'  => new stdClass(),
			);
		}
		return array(
			'matches' => self::panel_matches( $post_id ),
			'counts'  => (object) array_map( array( __CLASS__, 'count_text' ), TWTAEO_Stale_Claims::counts_by_entry( $post_id ) ),
		);
	}

	/** After a save in the block editor: what the page still says, and each note's matches. */
	public static function ajax_panel() {
		check_ajax_referer( 'twtaeo_notes', 'nonce' );
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( null, 403 );
		}
		wp_send_json_success( self::panel_data( $post_id ) );
	}

	public static function ajax_ignore() {
		check_ajax_referer( 'twtaeo_notes', 'nonce' );
		$row = TWTAEO_Stale_Claims::get_match( isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0 );
		if ( ! $row || ! TWTAEO_Stale_Claims::can_ignore( $row ) ) {
			wp_send_json_error( null, 403 );
		}
		TWTAEO_Stale_Claims::set_ignored( $row->id, empty( $_POST['undo'] ) );
		wp_send_json_success( array( 'open' => TWTAEO_Stale_Claims::count() ) );
	}

	/** The answer to "which price is correct?", or taking it back (undo=1). */
	public static function ajax_price() {
		check_ajax_referer( 'twtaeo_notes', 'nonce' );
		if ( ! TWTAEO_Stale_Claims::can_manage() || ! TWTAEO_Stale_Claims::is_active() ) {
			wp_send_json_error( null, 403 );
		}
		$id = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		$ok = empty( $_POST['undo'] )
			? TWTAEO_Price_Conflicts::answer( $id, isset( $_POST['pick'] ) ? sanitize_text_field( wp_unslash( $_POST['pick'] ) ) : '' )
			: TWTAEO_Price_Conflicts::undo( $id );
		if ( ! $ok ) {
			wp_send_json_error();
		}
		TWTAEO_Stale_Claims::run_batch( 5 ); // List the places right away; the background has the rest.
		wp_send_json_success();
	}

	/**
	 * Start a scan (start=1), or move the running one along while the report is
	 * open, so it does not depend on the site's cron.
	 */
	public static function ajax_scan() {
		check_ajax_referer( 'twtaeo_notes', 'nonce' );
		if ( ! TWTAEO_Stale_Claims::can_manage() || ! TWTAEO_Stale_Claims::is_active() ) {
			wp_send_json_error( null, 403 );
		}
		if ( ! empty( $_POST['start'] ) ) {
			TWTAEO_Stale_Claims::sync_index();
			$state = TWTAEO_Stale_Claims::start_scan( 'full' );
		} else {
			$state = TWTAEO_Stale_Claims::run_batch( 5 );
		}
		wp_send_json_success(
			array(
				'running' => 'running' === $state['status'],
				'text'    => TWTAEO_Page_Update_Notes::progress_text( $state ),
				'percent' => TWTAEO_Page_Update_Notes::progress_percent( $state ),
			)
		);
	}
}
