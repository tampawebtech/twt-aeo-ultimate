<?php
/**
 * YouTube Questions page: the question list, the comments behind it, and the
 * settings. Buttons work through admin-ajax and get a fresh card back.
 *
 * @package TWT_AEO_Ultimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TWTAEO_Page_YouTube_Questions {

	const SECTION  = 'youtube';
	const NONCE    = 'twtaeo_yt';
	const PER_PAGE = 100;

	public static function register_hooks() {
		if ( TWTAEO_YouTube_Questions::is_active() ) {
			add_action( 'wp_ajax_twtaeo_yt_run', array( __CLASS__, 'ajax_run' ) );
			add_action( 'wp_ajax_twtaeo_yt_act', array( __CLASS__, 'ajax_act' ) );
			add_action( 'wp_ajax_twtaeo_yt_test', array( __CLASS__, 'ajax_test' ) );
			add_action( 'wp_ajax_twtaeo_yt_suggest', array( __CLASS__, 'ajax_suggest' ) );
		}
	}

	public static function url( $args = array() ) {
		return add_query_arg(
			array(
				'page'    => TWTAEO_Visibility_Types::PAGE_SLUG,
				'section' => self::SECTION,
			) + $args,
			admin_url( 'admin.php' )
		);
	}

	/** Whether AI Visibility should show this screen: it was asked for, or the board itself is switched off. */
	public static function is_requested() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which view to show.
		$asked = isset( $_GET['section'] ) && self::SECTION === $_GET['section'];
		return TWTAEO_YouTube_Questions::is_active() && ( $asked || ! self::has_board() );
	}

	private static function has_board() {
		return ( new TWTAEO_Module_Loader() )->is_active( TWTAEO_Visibility_Types::MODULE_SLUG );
	}

	// ── Requests ─────────────────────────────────────────────────────────────

	private static function guard() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! TWTAEO_YouTube_Questions::can_manage() ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'twt-aeo-ultimate' ) ), 403 );
		}
	}

	/** Start or continue a run, and move it along while the page is open. */
	public static function ajax_run() {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked it.
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		if ( 'start' === $do ) {
			$ok = TWTAEO_YouTube_Questions::start();
			if ( is_wp_error( $ok ) ) {
				wp_send_json_error( array( 'message' => $ok->get_error_message() ) );
			}
		} elseif ( 'resume' === $do ) {
			TWTAEO_YouTube_Questions::resume();
		} else {
			TWTAEO_YouTube_Questions::run_batch( 5 );
		}
		$state = TWTAEO_YouTube_Questions::state();
		wp_send_json_success(
			array(
				'running' => 'running' === $state['status'],
				'text'    => self::progress_text( $state ),
				'percent' => self::progress_percent( $state ),
			)
		);
	}

	/** Test key: the one in the field, or the saved one. Nothing is saved. */
	public static function ajax_test() {
		self::guard();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() checked it.
		$key = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		if ( ! TWTAEO_YouTube_Questions::settings( 'accepted' ) && empty( $_POST['accept'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Accept YouTube\'s terms first.', 'twt-aeo-ultimate' ) ) );
		}
		// phpcs:enable
		if ( '' === $key && '' === TWTAEO_Key_Resolver::get( 'youtube' ) ) {
			wp_send_json_error( array( 'message' => __( 'Paste your API key first.', 'twt-aeo-ultimate' ) ) );
		}
		$ok = TWTAEO_YouTube_API::test( $key );
		if ( is_wp_error( $ok ) ) {
			wp_send_json_error( array( 'message' => $ok->get_error_message() ) );
		}
		wp_send_json_success( array( 'message' => '' === $key ? __( 'The key works.', 'twt-aeo-ultimate' ) : __( 'The key works. Save the settings to keep it.', 'twt-aeo-ultimate' ) ) );
	}

	/** Search ideas from the service pages. One AI request, on the owner's click. */
	public static function ajax_suggest() {
		self::guard();
		if ( ! TWTAEO_YouTube_Questions::has_provider() ) {
			wp_send_json_error( array( 'message' => __( 'Needs an AI provider key, which you add under AEO Ultimate, Settings.', 'twt-aeo-ultimate' ) ) );
		}
		$list = TWTAEO_YouTube_AI::keywords();
		if ( is_wp_error( $list ) ) {
			wp_send_json_error( array( 'message' => $list->get_error_message() ) );
		}
		wp_send_json_success(
			array(
				'keywords' => $list,
				'max'      => TWTAEO_YouTube_Questions::MAX_KEYWORDS,
				'message'  => __( 'Added. Edit the list, then save.', 'twt-aeo-ultimate' ),
			)
		);
	}

	/** This server's public address as far as PHP can tell, or ''. */
	private static function server_ip() {
		$ip = isset( $_SERVER['SERVER_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_ADDR'] ) ) : '';
		return filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ? $ip : '';
	}

	/** Check a video against its pasted transcript, or take it off the list. Ends the request. */
	private static function act_on_video( $do, $id, $text ) {
		if ( 'skip' === $do ) {
			TWTAEO_YouTube_Questions::close_watch( $id );
			wp_send_json_success( array( 'html' => '' ) );
		}
		$ok = TWTAEO_YouTube_Questions::check_video( $id, $text );
		if ( is_wp_error( $ok ) ) {
			wp_send_json_error( array( 'message' => $ok->get_error_message() ) );
		}
		$row  = TWTAEO_YouTube_Questions::get( $ok['question'] );
		$args = array( 'checked' => time() . ( $ok['cut'] ? '-cut' : '' ) );
		if ( $row && in_array( $row->status, array( 'tracked', 'dismissed' ), true ) ) {
			$args['view'] = $row->status;
		} elseif ( $row && $row->briefed ) {
			$args['view'] = 'briefs';
		}
		wp_send_json_success( array( 'go' => self::url( $args ) . '#twtaeo-yt-q' . $ok['question'] ) );
	}

	/** One button on a question. Answers with the card as it is now. */
	public static function ajax_act() {
		self::guard();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() checked it.
		$do  = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		if ( 'watch' === $do || 'skip' === $do ) {
			self::act_on_video(
				$do,
				isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '',
				isset( $_POST['text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['text'] ) ) : ''
			);
		}
		$row = TWTAEO_YouTube_Questions::get( isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0 );
		if ( ! $row ) {
			wp_send_json_error( array( 'message' => __( 'This question is no longer in the list. Reload the page.', 'twt-aeo-ultimate' ) ) );
		}
		$text = isset( $_POST['text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['text'] ) ) : '';
		// Only sent with the draft; null leaves the saved facts alone.
		$facts = isset( $_POST['facts'] ) ? sanitize_textarea_field( wp_unslash( $_POST['facts'] ) ) : null;
		$ok    = true;
		$note  = '';
		switch ( $do ) {
			case 'track':
				$ok   = TWTAEO_YouTube_Questions::track( $row, isset( $_POST['wording'] ) ? absint( $_POST['wording'] ) : 0 );
				$note = __( 'Added to your tracked questions. The next AI Visibility check will ask it.', 'twt-aeo-ultimate' );
				break;
			case 'dismiss':
			case 'restore':
				$ok = TWTAEO_YouTube_Questions::set_status( $row->id, 'dismiss' === $do ? 'dismissed' : 'open' );
				break;
			case 'negative':
				$ok = TWTAEO_YouTube_Questions::add_negative( $row, $text );
				if ( ! is_wp_error( $ok ) ) {
					$more = count( $ok['ids'] ) - 1;
					/* translators: %s: a word or phrase. */
					$note = sprintf( __( 'Added the negative keyword "%s" and dismissed this question. Later runs leave out videos, comments and questions with it.', 'twt-aeo-ultimate' ), $ok['word'] );
					if ( $more ) {
						/* translators: %d: number of questions. */
						$note .= ' ' . sprintf( _n( '%d other question with it was dismissed too.', '%d other questions with it were dismissed too.', $more, 'twt-aeo-ultimate' ), $more );
					}
					wp_send_json_success(
						array(
							'counts'  => self::counts(),
							'removed' => array_merge( array_map( 'strval', $ok['ids'] ), $ok['videos'] ),
							'note'    => $note,
							'error'   => false,
						)
					);
				}
				break;
			case 'brief':
				TWTAEO_YouTube_Questions::brief( $row );
				break;
			case 'draft':
				$ok = TWTAEO_YouTube_Questions::has_provider()
					? TWTAEO_YouTube_Questions::make_draft( $row, $text )
					: new WP_Error( 'no_ai', __( 'Add an AI provider key in Settings to draft answers.', 'twt-aeo-ultimate' ) );
				break;
			case 'prompt':
				TWTAEO_YouTube_Questions::make_prompt( $row, $text );
				$note = __( 'The prompt is ready below. Copy it into your AI program.', 'twt-aeo-ultimate' );
				break;
			case 'check':
				TWTAEO_YouTube_Questions::edit_draft( $row, $text, $facts );
				break;
			case 'save':
				if ( ! current_user_can( 'edit_posts' ) ) {
					$ok = new WP_Error( 'cap', __( 'You do not have permission to do this.', 'twt-aeo-ultimate' ) );
					break;
				}
				TWTAEO_YouTube_Questions::edit_draft( $row, $text, $facts ); // What is on screen is what gets checked and saved.
				$ok   = TWTAEO_YouTube_Questions::save_as_post( TWTAEO_YouTube_Questions::get( $row->id ), ! empty( $_POST['approved'] ), ! empty( $_POST['confirmed'] ) );
				$note = __( 'Saved as a WordPress draft. Nothing is published.', 'twt-aeo-ultimate' );
				break;
			default:
				$ok = new WP_Error( 'twtaeo_yt_do', __( 'That did not work. Reload the page and try again.', 'twt-aeo-ultimate' ) );
		}
		// phpcs:enable
		$row = TWTAEO_YouTube_Questions::get( $row->id );
		wp_send_json_success(
			array(
				'html'   => $row ? self::card( $row ) : '',
				'counts' => self::counts(),
				'note'  => is_wp_error( $ok ) ? $ok->get_error_message() : $note,
				'error' => is_wp_error( $ok ),
			)
		);
	}

	/** How many questions each list holds, for the numbers above them. */
	private static function counts() {
		$out = array();
		foreach ( array( 'open', 'tracked', 'briefs', 'dismissed' ) as $view ) {
			$out[ $view ] = TWTAEO_YouTube_Questions::count( $view );
		}
		return $out;
	}

	// ── Page ─────────────────────────────────────────────────────────────────

	public static function render() {
		if ( ! TWTAEO_YouTube_Questions::can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'twt-aeo-ultimate' ) );
		}
		$notice   = '';
		$problems = array();
		if ( isset( $_POST['twtaeo_yt_settings'] ) && check_admin_referer( 'twtaeo_yt_settings' ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- save_settings() sanitizes every field.
			$problems = TWTAEO_YouTube_Questions::save_settings( (array) wp_unslash( $_POST['twtaeo_yt_settings'] ) );
			$notice   = __( 'Settings saved.', 'twt-aeo-ultimate' );
		}
		if ( isset( $_POST['twtaeo_yt_purge'] ) && check_admin_referer( 'twtaeo_yt_purge' ) ) {
			$what = sanitize_text_field( wp_unslash( $_POST['twtaeo_yt_purge'] ) );
			if ( 'all' === $what ) {
				TWTAEO_YouTube_Questions::purge_all();
				$notice = __( 'Everything from YouTube was deleted. Questions you tracked or worked on stay.', 'twt-aeo-ultimate' );
			} else {
				TWTAEO_YouTube_Questions::purge_video( $what );
				$notice = __( 'That video\'s comments were deleted, and it will not be read again.', 'twt-aeo-ultimate' );
			}
		}
		TWTAEO_YouTube_Questions::purge_old();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which view to show.
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'questions';
		$tabs = array(
			'questions' => __( 'Questions', 'twt-aeo-ultimate' ),
			'comments'  => __( 'Comments', 'twt-aeo-ultimate' ),
			'settings'  => __( 'Settings', 'twt-aeo-ultimate' ),
		);
		if ( TWTAEO_YouTube_Questions::ai_ready() ) {
			unset( $tabs['comments'] ); // The AI's questions replace the comments.
		}
		$tab = isset( $tabs[ $tab ] ) ? $tab : 'questions';
		?>
		<div class="wrap twt-aeo-wrap">
			<div class="twt-aeo-header">
				<div class="twt-aeo-header__inner">
					<h1 class="twt-aeo-header__title">
						<span class="twt-aeo-logo">AEO</span>
						<?php esc_html_e( 'YouTube Questions', 'twt-aeo-ultimate' ); ?>
						<span class="twtaeo-yt__beta"><?php esc_html_e( 'Beta', 'twt-aeo-ultimate' ); ?></span>
					</h1>
					<p class="twt-aeo-header__sub"><?php esc_html_e( 'See the questions your industry asks on YouTube, then track whether AI answers cite you for them.', 'twt-aeo-ultimate' ); ?></p>
				</div>
			</div>

			<?php if ( '' !== $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $notice ); ?></p></div>
			<?php endif; ?>
			<?php foreach ( $problems as $problem ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( $problem ); ?></p></div>
			<?php endforeach; ?>

			<p class="twtaeo-yt__nav">
				<?php if ( self::has_board() ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . TWTAEO_Visibility_Types::PAGE_SLUG . '#twt-aeo-vis-questions' ) ); ?>">&larr; <?php esc_html_e( 'Back to AI Visibility', 'twt-aeo-ultimate' ); ?></a>
				<?php endif; ?>
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<a href="<?php echo esc_url( self::url( 'questions' === $slug ? array() : array( 'tab' => $slug ) ) ); ?>"<?php echo $slug === $tab ? ' class="current" aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</p>
			<?php
			if ( 'settings' === $tab ) {
				self::render_settings();
			} elseif ( 'comments' === $tab ) {
				self::render_comments();
			} else {
				self::render_questions();
			}
			?>
		</div>
		<?php
	}

	// ── Questions ────────────────────────────────────────────────────────────

	private static function render_questions() {
		$views = array(
			'open'      => __( 'New', 'twt-aeo-ultimate' ),
			'tracked'   => __( 'Tracked', 'twt-aeo-ultimate' ),
			'briefs'    => __( 'Briefs', 'twt-aeo-ultimate' ),
			'dismissed' => __( 'Dismissed', 'twt-aeo-ultimate' ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which view to show.
		$view  = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'open';
		$view  = isset( $views[ $view ] ) ? $view : 'open';
		$state = TWTAEO_YouTube_Questions::state();
		$rows  = TWTAEO_YouTube_Questions::questions( $view );
		self::render_run( $state );
		self::render_watch();
		?>
		<ul class="subsubsub">
			<?php foreach ( $views as $slug => $label ) : ?>
				<li><a href="<?php echo esc_url( self::url( 'open' === $slug ? array() : array( 'view' => $slug ) ) ); ?>"<?php echo $slug === $view ? ' class="current" aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?> <span class="count" data-yt-count="<?php echo esc_attr( $slug ); ?>">(<?php echo (int) TWTAEO_YouTube_Questions::count( $slug ); ?>)</span></a><?php echo 'dismissed' === $slug ? '' : ' |'; ?></li>
			<?php endforeach; ?>
		</ul>
		<br class="clear">
		<?php
		if ( ! $rows ) {
			if ( 'open' !== $view ) {
				$text = __( 'Nothing here.', 'twt-aeo-ultimate' );
			} elseif ( ! $state['started'] ) {
				$text = __( 'No questions yet. A run searches YouTube for your keywords, reads the top comments of up to 25 videos and lists what people ask. It takes a few minutes.', 'twt-aeo-ultimate' );
			} elseif ( 'done' === $state['status'] && $state['asking'] && ! $state['analyzed'] ) {
				$text = __( 'The comments were read but not grouped into questions, because no AI provider is set up or grouping is switched off. You can read them under Comments.', 'twt-aeo-ultimate' );
			} else {
				$text = __( 'No new questions.', 'twt-aeo-ultimate' );
			}
			echo '<div class="twt-aeo-section"><div class="twt-aeo-card"><p>' . esc_html( $text ) . '</p></div></div>';
			return;
		}
		echo '<p class="description">' . esc_html__( 'Generated from YouTube comments: similar comments summed up as one question, in new words, by AI. The comments themselves are not kept. Questions that came up most are first.', 'twt-aeo-ultimate' ) . '</p>';
		foreach ( $rows as $row ) {
			echo self::card( $row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- card() escapes everything it prints.
		}
	}

	/** Up to five videos to hold against their transcript. The owner copies it: YouTube gives it to people, not to plugins. */
	private static function render_watch() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which message to show.
		$done = isset( $_GET['checked'] ) ? sanitize_key( wp_unslash( $_GET['checked'] ) ) : '';
		if ( '' !== $done ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html( __( 'Checked. The result is on the questions this video belongs to. The transcript was not saved.', 'twt-aeo-ultimate' ) . ( false !== strpos( $done, 'cut' ) ? ' ' . __( 'It was very long, so only the first part was read.', 'twt-aeo-ultimate' ) : '' ) ) . '</p></div>';
		}
		$list = TWTAEO_YouTube_Questions::watch();
		if ( ! $list ) {
			return;
		}
		?>
		<div class="twt-aeo-section twtaeo-yt__watch">
			<h2><?php esc_html_e( 'Videos worth checking', 'twt-aeo-ultimate' ); ?> (<?php echo count( $list ); ?>)</h2>
			<p class="description"><?php esc_html_e( 'AI answers cite these videos, or commenters say they are wrong or incomplete. Check what the video really says: open it, open its description, click "Show transcript" and copy the text. The AEO Ultimate Chrome extension copies it in one click. The list stays until your next run, four weeks at most.', 'twt-aeo-ultimate' ); ?></p>
			<?php foreach ( $list as $id => $item ) : ?>
				<div class="twt-aeo-card twtaeo-yt__card" data-id="<?php echo esc_attr( $id ); ?>">
					<h3><?php echo esc_html( '' !== $item['title'] ? $item['title'] : $id ); ?></h3>
					<p class="twtaeo-yt__meta">
						<?php if ( $item['cited'] ) : ?>
							<span class="twtaeo-yt__tag"><?php /* translators: %s: AI engines, such as "Grok, Gemini". */ echo esc_html( sprintf( __( 'Cited by %s', 'twt-aeo-ultimate' ), implode( ', ', $item['cited'] ) ) ); ?></span>
						<?php endif; ?>
						<?php
						$names = array();
						foreach ( $item['questions'] as $q ) {
							$names[] = TWTAEO_YouTube_Questions::get( $q )->question;
						}
						echo esc_html( __( 'For:', 'twt-aeo-ultimate' ) . ' ' . implode( ' ', array_slice( $names, 0, 3 ) ) );
						?>
					</p>
					<label>
						<?php esc_html_e( 'Transcript', 'twt-aeo-ultimate' ); ?>
						<textarea class="large-text" rows="3" data-transcript placeholder="<?php esc_attr_e( 'Paste the transcript here. Times are removed for you.', 'twt-aeo-ultimate' ); ?>"></textarea>
					</label>
					<p class="twtaeo-yt__actions">
						<a class="button" href="<?php echo esc_url( 'https://www.youtube.com/watch?v=' . rawurlencode( $id ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open video', 'twt-aeo-ultimate' ); ?></a>
						<button type="button" class="button button-primary" data-do="watch"><?php esc_html_e( 'Check this video', 'twt-aeo-ultimate' ); ?></button>
						<button type="button" class="button" data-do="skip"><?php esc_html_e( 'Dismiss', 'twt-aeo-ultimate' ); ?></button>
						<span class="twtaeo-yt__note" data-note role="status"></span>
					</p>
				</div>
			<?php endforeach; ?>
			<p class="description"><?php esc_html_e( 'Each check is one request to your AI provider, which receives the transcript. It is not saved on your site.', 'twt-aeo-ultimate' ); ?></p>
		</div>
		<?php
	}

	/** What a transcript showed, on the question. */
	private static function render_checked( array $checked ) {
		$labels = array(
			'gap'     => array(
				'right'   => __( 'Really left out:', 'twt-aeo-ultimate' ),
				'wrong'   => __( 'The video does cover this:', 'twt-aeo-ultimate' ),
				'unclear' => __( 'Not clear from the transcript:', 'twt-aeo-ultimate' ),
			),
			'dispute' => array(
				'right'   => __( 'The video does say this:', 'twt-aeo-ultimate' ),
				'wrong'   => __( 'The video does not say this:', 'twt-aeo-ultimate' ),
				'unclear' => __( 'Not clear from the transcript:', 'twt-aeo-ultimate' ),
			),
		);
		foreach ( $checked as $check ) :
			?>
			<div class="twtaeo-yt__checked">
				<strong><?php esc_html_e( 'Checked against the video\'s transcript', 'twt-aeo-ultimate' ); ?></strong>
				<p><?php echo esc_html( '' !== $check['says'] ? __( 'The video says:', 'twt-aeo-ultimate' ) . ' ' . $check['says'] : __( 'No clear statement on this question was found in the video.', 'twt-aeo-ultimate' ) ); ?></p>
				<?php if ( $check['claims'] ) : ?>
					<ul>
						<?php foreach ( $check['claims'] as $claim ) : ?>
							<li><strong><?php echo esc_html( $labels[ $claim['type'] ][ $claim['verdict'] ] ); ?></strong> <?php echo esc_html( $claim['text'] . ( '' !== $claim['note'] ? ' (' . $claim['note'] . ')' : '' ) ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<?php if ( $check['missing'] ) : ?>
					<p><strong><?php esc_html_e( 'Your page can add what the video never covers:', 'twt-aeo-ultimate' ); ?></strong> <?php echo esc_html( implode( '; ', $check['missing'] ) ); ?></p>
				<?php endif; ?>
				<em><?php esc_html_e( 'Read by AI. Check it before you rely on it.', 'twt-aeo-ultimate' ); ?></em>
			</div>
			<?php
		endforeach;
	}

	private static function render_run( array $state ) {
		$missing = TWTAEO_YouTube_Questions::missing();
		$busy    = in_array( $state['status'], array( 'running', 'waiting' ), true );
		?>
		<div class="twt-aeo-section">
			<div class="twt-aeo-card" id="twtaeo-yt-run" data-running="<?php echo 'running' === $state['status'] ? 1 : 0; ?>">
				<p>
					<button type="button" class="button button-primary" data-run="start"<?php disabled( '' !== $missing || $busy ); ?>><?php esc_html_e( 'Run now', 'twt-aeo-ultimate' ); ?></button>
					<?php if ( 'error' === $state['status'] ) : ?>
						<button type="button" class="button" data-run="resume"><?php esc_html_e( 'Continue this run', 'twt-aeo-ultimate' ); ?></button>
					<?php endif; ?>
					<span class="description" data-text role="status"><?php echo esc_html( self::progress_text( $state ) ); ?></span>
				</p>
				<div class="twtaeo-yt__bar"<?php echo 'running' === $state['status'] ? '' : ' hidden'; ?>><span style="width:<?php echo (int) self::progress_percent( $state ); ?>%"></span></div>
				<?php if ( '' !== $missing ) : ?>
					<p><strong><?php echo esc_html( $missing ); ?></strong> <a href="<?php echo esc_url( self::url( array( 'tab' => 'settings' ) ) ); ?>"><?php esc_html_e( 'Open Settings', 'twt-aeo-ultimate' ); ?></a></p>
				<?php elseif ( ! TWTAEO_YouTube_Questions::ai_ready() ) : ?>
					<p class="description"><?php esc_html_e( 'Grouping comments into questions needs an AI provider key and the AI switch in this page\'s Settings. Without them, a run only collects comments.', 'twt-aeo-ultimate' ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/** Where the run is, in one line. */
	public static function progress_text( array $state ) {
		if ( in_array( $state['status'], array( 'waiting', 'error' ), true ) ) {
			return $state['message'];
		}
		if ( 'running' === $state['status'] ) {
			$videos = count( $state['videos'] );
			switch ( $state['stage'] ) {
				case 'comments':
					/* translators: 1: videos done, 2: videos in total, 3: comments read. */
					return sprintf( __( 'Reading comments: %1$d of %2$d videos done, %3$d comments read.', 'twt-aeo-ultimate' ), $state['pos'], $videos, $state['read'] );
				case 'rivals':
					return __( 'Looking for your competitors\' channels…', 'twt-aeo-ultimate' );
				case 'pick':
					return __( 'Leaving out videos that do not fit your business…', 'twt-aeo-ultimate' );
				case 'analyze':
					/* translators: 1: comments done, 2: comments in total. */
					return sprintf( __( 'Finding the questions: %1$d of %2$d comments done.', 'twt-aeo-ultimate' ), $state['analyzed'], min( $state['asking'], TWTAEO_YouTube_Questions::MAX_ANALYZED ) );
				case 'merge':
					return __( 'Merging questions that ask the same thing…', 'twt-aeo-ultimate' );
			}
			return __( 'Looking for videos…', 'twt-aeo-ultimate' );
		}
		if ( ! $state['finished'] ) {
			return __( 'No run yet.', 'twt-aeo-ultimate' );
		}
		$text = sprintf(
			/* translators: 1: date and time, 2: number of videos, 3: comments read, 4: comments that ask something. */
			__( 'Last run finished %1$s: %2$d videos, %3$d comments read, %4$d of them ask something or correct the video.', 'twt-aeo-ultimate' ),
			wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $state['finished'] ),
			count( $state['videos'] ),
			$state['read'],
			$state['asking']
		);
		if ( $state['analyzed'] && $state['analyzed'] < $state['asking'] ) {
			/* translators: %d: number of comments. */
			$text .= ' ' . sprintf( __( 'The first %d were analyzed.', 'twt-aeo-ultimate' ), $state['analyzed'] );
		}
		if ( $state['offtopic'] ) {
			/* translators: %d: number of videos. */
			$text .= ' ' . sprintf( _n( '%d other video was left out because it does not fit your business.', '%d other videos were left out because they do not fit your business.', $state['offtopic'], 'twt-aeo-ultimate' ), $state['offtopic'] );
		}
		if ( $state['negative'] ) {
			/* translators: %d: number of videos and comments. */
			$text .= ' ' . sprintf( _n( '%d video or comment was left out by your negative keywords.', '%d videos and comments were left out by your negative keywords.', $state['negative'], 'twt-aeo-ultimate' ), $state['negative'] );
		}
		if ( $state['dropped'] ) {
			/* translators: %d: number of questions. */
			$text .= ' ' . sprintf( _n( '%d question was left out because it repeated a comment word for word.', '%d questions were left out because they repeated a comment word for word.', $state['dropped'], 'twt-aeo-ultimate' ), $state['dropped'] );
		}
		return trim( $text . ' ' . $state['message'] );
	}

	public static function progress_percent( array $state ) {
		if ( 'running' !== $state['status'] ) {
			return 'done' === $state['status'] ? 100 : 0;
		}
		$part = static fn( $done, $all ) => $all ? min( 1, $done / $all ) : 0;
		switch ( $state['stage'] ) {
			case 'search':
				return (int) ( 10 * $part( $state['pos'], count( $state['jobs'] ) ) );
			case 'rivals':
				return 1;
			case 'videos':
			case 'pick':
				return 10;
			case 'comments':
				return (int) ( 12 + 48 * $part( $state['pos'], count( $state['videos'] ) ) );
			case 'analyze':
				return (int) ( 60 + 30 * $part( $state['analyzed'], min( $state['asking'], TWTAEO_YouTube_Questions::MAX_ANALYZED ) ) );
		}
		return 92;
	}

	/** One question, with everything the owner can do about it. */
	private static function card( $row ) {
		$kinds = array(
			'question'   => __( 'Question', 'twt-aeo-ultimate' ),
			'symptom'    => __( 'Symptom', 'twt-aeo-ultimate' ),
			'complaint'  => __( 'Complaint', 'twt-aeo-ultimate' ),
			'correction' => __( 'Correction', 'twt-aeo-ultimate' ),
		);
		$gone  = 'dismissed' === $row->status;
		ob_start();
		?>
		<div class="twt-aeo-card twtaeo-yt__card" id="twtaeo-yt-q<?php echo (int) $row->id; ?>" data-id="<?php echo (int) $row->id; ?>">
			<h3><?php echo esc_html( $row->question ); ?></h3>
			<p class="twtaeo-yt__meta">
				<span class="twtaeo-yt__tag"><?php echo esc_html( $kinds[ $row->kind ] ?? $kinds['question'] ); ?></span>
				<?php if ( $row->details['cited'] ) : ?>
					<span class="twtaeo-yt__tag"><?php /* translators: %s: AI engines, such as "Grok, Gemini". */ echo esc_html( sprintf( __( 'From a video cited by %s', 'twt-aeo-ultimate' ), implode( ', ', $row->details['cited'] ) ) ); ?></span>
				<?php endif; ?>
				<?php if ( 'tracked' === $row->status ) : ?>
					<span class="twtaeo-yt__tag twtaeo-yt__tag--ok"><?php esc_html_e( 'Tracked', 'twt-aeo-ultimate' ); ?></span>
				<?php endif; ?>
				<?php
				if ( $row->comments ) {
					echo esc_html(
						sprintf(
							/* translators: 1: "3 comments", 2: "2 videos". */
							__( 'Raised by %1$s on %2$s.', 'twt-aeo-ultimate' ),
							/* translators: %d: number of comments. */
							sprintf( _n( '%d comment', '%d comments', $row->comments, 'twt-aeo-ultimate' ), $row->comments ),
							/* translators: %d: number of videos. */
							sprintf( _n( '%d video', '%d videos', $row->videos, 'twt-aeo-ultimate' ), $row->videos )
						)
					);
				}
				echo ' ';
				self::coverage( $row );
				?>
			</p>

			<?php if ( $row->details['gaps'] && ! $gone ) : ?>
				<p><strong><?php esc_html_e( 'Commenters say the video left out:', 'twt-aeo-ultimate' ); ?></strong> <?php echo esc_html( implode( '; ', $row->details['gaps'] ) ); ?></p>
			<?php endif; ?>
			<?php if ( $row->details['disputes'] && ! $gone ) : ?>
				<div class="twtaeo-yt__dispute">
					<strong><?php esc_html_e( 'Commenters disagree with the video:', 'twt-aeo-ultimate' ); ?></strong>
					<ul>
						<?php foreach ( $row->details['disputes'] as $line ) : ?>
							<li><?php echo esc_html( $line ); ?></li>
						<?php endforeach; ?>
					</ul>
					<em><?php esc_html_e( 'Either side can be wrong. You know the trade: say on your page which is right, and why.', 'twt-aeo-ultimate' ); ?></em>
				</div>
			<?php endif; ?>
			<?php
			if ( ! $gone ) {
				self::render_checked( $row->details['checked'] );
			}
			?>
			<?php if ( '' !== $row->details['idea'] && ! $gone ) : ?>
				<p class="description"><strong><?php esc_html_e( 'A reply proposes an answer:', 'twt-aeo-ultimate' ); ?></strong> <?php echo esc_html( $row->details['idea'] ); ?> <em><?php esc_html_e( 'A lead to check, not a fact.', 'twt-aeo-ultimate' ); ?></em></p>
			<?php endif; ?>

			<p class="twtaeo-yt__actions">
				<?php if ( $gone ) : ?>
					<button type="button" class="button" data-do="restore"><?php esc_html_e( 'List again', 'twt-aeo-ultimate' ); ?></button>
				<?php else : ?>
					<button type="button" class="button button-primary" data-do="track"<?php disabled( 'tracked' === $row->status ); ?>><?php esc_html_e( 'Track this question', 'twt-aeo-ultimate' ); ?></button>
					<?php if ( ! $row->briefed ) : ?>
						<button type="button" class="button" data-do="brief"><?php esc_html_e( 'Make a content brief', 'twt-aeo-ultimate' ); ?></button>
					<?php endif; ?>
					<button type="button" class="button" data-do="dismiss"><?php esc_html_e( 'Dismiss', 'twt-aeo-ultimate' ); ?></button>
					<?php if ( 'open' === $row->status ) : ?>
						<button type="button" class="button" data-yt-negative aria-expanded="false" aria-controls="twtaeo-yt-neg<?php echo (int) $row->id; ?>"><?php esc_html_e( 'Add negative keyword', 'twt-aeo-ultimate' ); ?></button>
					<?php endif; ?>
				<?php endif; ?>
				<span class="twtaeo-yt__note" data-note role="status"></span>
			</p>
			<?php if ( 'open' === $row->status ) : ?>
				<div class="twtaeo-yt__negative" id="twtaeo-yt-neg<?php echo (int) $row->id; ?>" hidden>
					<label><?php esc_html_e( 'Word or phrase to leave out', 'twt-aeo-ultimate' ); ?>
						<input type="text" class="regular-text" maxlength="100" data-negative></label>
					<button type="button" class="button" data-do="negative"><?php esc_html_e( 'Add and dismiss', 'twt-aeo-ultimate' ); ?></button>
					<p class="description"><?php esc_html_e( 'Dismisses this question and other new ones with that word, and leaves out videos and comments with it from the next run on. You can change the list in Settings.', 'twt-aeo-ultimate' ); ?></p>
				</div>
			<?php endif; ?>
			<?php
			if ( $row->briefed && ! $gone ) {
				self::render_brief( $row );
				self::render_draft( $row );
			}
			?>
		</div>
		<?php
		return ob_get_clean();
	}

	private static function coverage( $row ) {
		$title = $row->page_id && 'publish' === get_post_status( $row->page_id ) ? wp_strip_all_tags( get_the_title( $row->page_id ) ) : '';
		if ( '' === $title ) {
			echo '<strong>' . esc_html__( 'No page on your site covers this.', 'twt-aeo-ultimate' ) . '</strong>';
			return;
		}
		$link = '<a href="' . esc_url( get_permalink( $row->page_id ) ) . '">' . esc_html( $title ) . '</a>';
		$edit = get_edit_post_link( $row->page_id );
		if ( $edit ) {
			$link .= ' (<a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit', 'twt-aeo-ultimate' ) . '</a>)';
		}
		/* translators: %s: link to a page. */
		$text = 'covered' === $row->coverage ? __( 'This page may answer it: %s', 'twt-aeo-ultimate' ) : __( 'This page touches on it: %s', 'twt-aeo-ultimate' );
		echo wp_kses( sprintf( esc_html( $text ), $link ), array( 'a' => array( 'href' => true ) ) );
	}

	private static function render_purge() {
		?>
		<form method="post" action="<?php echo esc_url( self::url( array( 'tab' => 'settings' ) ) ); ?>">
			<?php wp_nonce_field( 'twtaeo_yt_purge' ); ?>
			<button class="button" name="twtaeo_yt_purge" value="all" data-confirm="<?php esc_attr_e( 'Delete everything read from YouTube? New questions you have not worked on go too.', 'twt-aeo-ultimate' ); ?>"><?php esc_html_e( 'Delete everything from YouTube', 'twt-aeo-ultimate' ); ?></button>
		</form>
		<?php
	}

	private static function comment_table( array $comments ) {
		?>
		<table class="widefat striped twtaeo-yt__comments">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Comment', 'twt-aeo-ultimate' ); ?></th>
					<th style="width:28%"><?php esc_html_e( 'Video', 'twt-aeo-ultimate' ); ?></th>
					<th style="width:8%"><?php esc_html_e( 'Likes', 'twt-aeo-ultimate' ); ?></th>
					<th style="width:8%"><?php esc_html_e( 'Replies', 'twt-aeo-ultimate' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $comments as $c ) : ?>
					<tr>
						<td><?php echo esc_html( wp_html_excerpt( $c->body, 220, '…' ) ); ?></td>
						<td><a href="<?php echo esc_url( 'https://www.youtube.com/watch?v=' . rawurlencode( $c->video_id ) . '&lc=' . rawurlencode( $c->comment_id ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( (string) $c->title !== '' ? $c->title : $c->video_id ); ?></a></td>
						<td><?php echo esc_html( number_format_i18n( $c->likes ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $c->replies ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description"><?php esc_html_e( 'Source: YouTube. Likes and replies as YouTube reported them. Use them for research and answer in your own words.', 'twt-aeo-ultimate' ); ?></p>
		<?php
	}

	private static function render_brief( $row ) {
		$d = $row->details;
		?>
		<div class="twtaeo-yt__brief">
			<h4><?php esc_html_e( 'Content brief', 'twt-aeo-ultimate' ); ?></h4>
			<table class="form-table" role="presentation">
				<tr><th scope="row"><?php esc_html_e( 'Suggested heading', 'twt-aeo-ultimate' ); ?></th><td><?php echo esc_html( $row->question ); ?></td></tr>
				<?php if ( $d['variants'] ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Other ways people ask it', 'twt-aeo-ultimate' ); ?></th>
						<td>
							<ul>
								<?php foreach ( $d['variants'] as $i => $variant ) : ?>
									<li><?php echo esc_html( $variant ); ?> <button type="button" class="button-link" data-do="track" data-wording="<?php echo (int) $i + 1; ?>"><?php esc_html_e( 'Track this wording', 'twt-aeo-ultimate' ); ?></button></li>
								<?php endforeach; ?>
							</ul>
							<p class="description"><?php esc_html_e( 'Use these as FAQ entries or subheadings.', 'twt-aeo-ultimate' ); ?></p>
						</td>
					</tr>
				<?php endif; ?>
				<?php if ( $d['symptoms'] ) : ?>
					<tr><th scope="row"><?php esc_html_e( 'Symptoms people describe', 'twt-aeo-ultimate' ); ?></th><td><?php echo esc_html( implode( '; ', $d['symptoms'] ) ); ?></td></tr>
				<?php endif; ?>
				<?php if ( $d['causes'] ) : ?>
					<tr><th scope="row"><?php esc_html_e( 'Causes they mention', 'twt-aeo-ultimate' ); ?></th><td><?php echo esc_html( implode( '; ', $d['causes'] ) ); ?> <em><?php esc_html_e( 'Check before you repeat them.', 'twt-aeo-ultimate' ); ?></em></td></tr>
				<?php endif; ?>
				<tr><th scope="row"><?php esc_html_e( 'Where to answer it', 'twt-aeo-ultimate' ); ?></th><td><?php self::coverage( $row ); ?></td></tr>
			</table>
		</div>
		<?php
	}

	private static function render_draft( $row ) {
		$draft  = $row->draft;
		$text   = (string) ( $draft['text'] ?? '' );
		$checks = '' === $text ? array() : TWTAEO_YouTube_Questions::check( $text, $draft['sources'] ?? array() );
		$claims = false;
		?>
		<div class="twtaeo-yt__brief">
			<h4><?php esc_html_e( 'Draft answer', 'twt-aeo-ultimate' ); ?></h4>
			<p class="description"><?php esc_html_e( 'Built only from your pages, your documents, your company profile and the facts you add here. With Draft an answer, your AI provider receives those texts and the question, not the comments. Create a prompt makes no request: it gives you the same job as text to paste into Claude, ChatGPT or any other AI program.', 'twt-aeo-ultimate' ); ?></p>
			<?php if ( $draft && '' === $text && empty( $draft['prompt'] ) ) : ?>
				<p><strong><?php esc_html_e( 'Your site does not answer this yet. Add the facts below and draft again.', 'twt-aeo-ultimate' ); ?></strong></p>
			<?php endif; ?>
			<?php if ( ! empty( $draft['needs'] ) ) : ?>
				<p><?php echo esc_html( __( 'Still missing:', 'twt-aeo-ultimate' ) . ' ' . $draft['needs'] ); ?></p>
			<?php endif; ?>

			<label>
				<?php esc_html_e( 'Facts you know (optional)', 'twt-aeo-ultimate' ); ?>
				<textarea class="large-text" rows="2" data-facts><?php echo esc_textarea( $draft['facts'] ?? '' ); ?></textarea>
			</label>
			<p><button type="button" class="button" data-do="draft"><?php echo esc_html( '' === $text ? __( 'Draft an answer', 'twt-aeo-ultimate' ) : __( 'Draft again', 'twt-aeo-ultimate' ) ); ?></button>
				<button type="button" class="button" data-do="prompt"><?php esc_html_e( 'Create a prompt', 'twt-aeo-ultimate' ); ?></button></p>

			<?php if ( ! empty( $draft['prompt'] ) ) : ?>
				<div class="twtaeo-yt__prompt">
					<label for="twtaeo-yt-prompt<?php echo (int) $row->id; ?>"><?php esc_html_e( 'Prompt for your AI program', 'twt-aeo-ultimate' ); ?></label>
					<textarea class="large-text" rows="8" readonly id="twtaeo-yt-prompt<?php echo (int) $row->id; ?>"><?php echo esc_textarea( TWTAEO_YouTube_AI::prompt( $row ) ); ?></textarea>
					<p><button type="button" class="button button-primary" data-yt-copy-prompt data-done="<?php esc_attr_e( 'Copied', 'twt-aeo-ultimate' ); ?>"><?php esc_html_e( 'Copy prompt', 'twt-aeo-ultimate' ); ?></button></p>
					<p class="description"><?php esc_html_e( 'It holds extracts of your pages and documents, so look it over before you paste it elsewhere. To check the answer you get, paste it below, add any facts you gave the AI above, and press Check my edits.', 'twt-aeo-ultimate' ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $draft && ( '' !== $text || ! empty( $draft['sources'] ) || ! empty( $draft['prompt'] ) ) ) : ?>
				<label>
					<?php esc_html_e( 'Answer', 'twt-aeo-ultimate' ); ?>
					<textarea class="large-text" rows="4" data-answer><?php echo esc_textarea( $text ); ?></textarea>
				</label>
				<?php if ( $checks ) : ?>
					<ul class="twtaeo-yt__checks">
						<?php
						foreach ( $checks as $c ) :
							$bad    = '' === $c['source'];
							$claims = $claims || $c['claims'];
							?>
							<li class="<?php echo $bad ? 'is-bad' : 'is-ok'; ?>">
								<?php echo esc_html( $c['text'] ); ?>
								<br><span class="description">
									<?php
									if ( '' === $c['source'] ) {
										esc_html_e( 'No source found on your site. Remove it, or add the fact above and press Check my edits.', 'twt-aeo-ultimate' );
									} else {
										/* translators: %s: title of a page or document. */
										echo esc_html( sprintf( __( 'Closest source: %s.', 'twt-aeo-ultimate' ), $c['source'] ) );
									}
									if ( $c['claims'] ) {
										/* translators: %s: numbers and words such as "warranty". */
										echo ' <strong>' . esc_html( sprintf( __( 'Confirm: %s', 'twt-aeo-ultimate' ), implode( ', ', $c['claims'] ) ) ) . '</strong>';
									}
									?>
								</span>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<p><button type="button" class="button" data-do="check"><?php esc_html_e( 'Check my edits', 'twt-aeo-ultimate' ); ?></button></p>
				<p>
					<label><input type="checkbox" data-approved> <?php esc_html_e( 'I read this answer and it is correct.', 'twt-aeo-ultimate' ); ?></label>
					<?php if ( $claims ) : ?>
						<br><label><input type="checkbox" data-confirmed> <?php esc_html_e( 'I checked the numbers, safety advice and promises marked above.', 'twt-aeo-ultimate' ); ?></label>
					<?php endif; ?>
				</p>
				<p>
					<button type="button" class="button button-primary" data-do="save"><?php esc_html_e( 'Save as a WordPress draft', 'twt-aeo-ultimate' ); ?></button>
					<?php $saved = $row->draft_id ? get_edit_post_link( $row->draft_id ) : ''; ?>
					<?php if ( $saved ) : ?>
						<a href="<?php echo esc_url( $saved ); ?>"><?php esc_html_e( 'Open the saved draft', 'twt-aeo-ultimate' ); ?></a>
					<?php endif; ?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	// ── Comments ─────────────────────────────────────────────────────────────

	private static function render_comments() {
		$total = TWTAEO_YouTube_Questions::count_raw();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which page to show.
		$page  = max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 );
		$rows  = TWTAEO_YouTube_Questions::raw_comments( self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE );
		?>
		<div class="twt-aeo-section"><div class="twt-aeo-card">
			<p><?php esc_html_e( 'Comments that ask something or describe a problem, by video, in YouTube\'s own order. Names are never collected. The list is deleted after 7 days or replaced by the next run. With an AI provider you get a list of questions instead, and no comments are kept.', 'twt-aeo-ultimate' ); ?></p>
		</div></div>
		<?php
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No comments stored.', 'twt-aeo-ultimate' ) . '</p>';
			return;
		}
		$videos = array();
		foreach ( $rows as $row ) {
			$videos[ $row->video_id . ' ' ][] = $row; // The space keeps an all-digit ID a string.
		}
		foreach ( $videos as $comments ) {
			?>
			<div class="twt-aeo-card twtaeo-yt__card">
				<form method="post" action="<?php echo esc_url( self::url( array( 'tab' => 'comments' ) ) ); ?>" class="twtaeo-yt__purge">
					<?php wp_nonce_field( 'twtaeo_yt_purge' ); ?>
					<button class="button button-small" name="twtaeo_yt_purge" value="<?php echo esc_attr( $comments[0]->video_id ); ?>" data-confirm="<?php esc_attr_e( 'Delete this video\'s comments and never read it again?', 'twt-aeo-ultimate' ); ?>"><?php esc_html_e( 'Delete and exclude', 'twt-aeo-ultimate' ); ?></button>
				</form>
				<h3><?php echo esc_html( (string) $comments[0]->title !== '' ? $comments[0]->title : $comments[0]->video_id ); ?></h3>
				<?php self::comment_table( $comments ); ?>
			</div>
			<?php
		}
		if ( $total > self::PER_PAGE ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(
				(string) paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%', self::url( array( 'tab' => 'comments' ) ) ),
						'format'  => '',
						'current' => $page,
						'total'   => (int) ceil( $total / self::PER_PAGE ),
					)
				)
			) . '</div></div>';
		}
	}

	// ── Settings ─────────────────────────────────────────────────────────────

	private static function render_settings() {
		$s         = TWTAEO_YouTube_Questions::settings();
		$f         = 'twtaeo_yt_settings';
		$key       = TWTAEO_Key_Resolver::get( 'youtube' );
		$protected = TWTAEO_Key_Resolver::is_protected( 'youtube' );
		$suggested = $s['keywords'] ? array() : TWTAEO_YouTube_Questions::suggest_keywords();
		$usage     = TWTAEO_YouTube_API::usage();
		$link      = static fn( $url, $text ) => '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $text ) . '</a>';
		?>
		<div class="twt-aeo-section"><div class="twt-aeo-card">
		<form method="post" action="<?php echo esc_url( self::url( array( 'tab' => 'settings' ) ) ); ?>">
			<?php wp_nonce_field( 'twtaeo_yt_settings' ); ?>
			<h2><?php esc_html_e( 'Connect YouTube', 'twt-aeo-ultimate' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'YouTube\'s terms', 'twt-aeo-ultimate' ); ?></th>
					<td>
						<?php if ( $s['accepted'] ) : ?>
							<?php /* translators: %s: date. */ echo esc_html( sprintf( __( 'Accepted on %s.', 'twt-aeo-ultimate' ), wp_date( get_option( 'date_format' ), $s['accepted'] ) ) ); ?>
						<?php else : ?>
							<label><input type="checkbox" name="<?php echo esc_attr( $f ); ?>[accept]" value="1"> <?php esc_html_e( 'I accept YouTube\'s Terms of Service and have read Google\'s Privacy Policy.', 'twt-aeo-ultimate' ); ?></label>
						<?php endif; ?>
						<p class="description">
							<?php echo wp_kses_post( $link( 'https://www.youtube.com/t/terms', __( 'YouTube Terms of Service', 'twt-aeo-ultimate' ) ) . ' | ' . $link( 'https://policies.google.com/privacy', __( 'Google Privacy Policy', 'twt-aeo-ultimate' ) ) ); ?><br>
							<?php esc_html_e( 'This feature uses YouTube API Services. YouTube also asks for a privacy policy on your site: suggested text is under Settings, Privacy, Policy Guide.', 'twt-aeo-ultimate' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="twtaeo-yt-key"><?php esc_html_e( 'YouTube Data API key', 'twt-aeo-ultimate' ); ?></label>
						<button type="button" class="twtaeo-yt__help" aria-expanded="false" aria-controls="twtaeo-yt-help" aria-label="<?php esc_attr_e( 'How to get a key', 'twt-aeo-ultimate' ); ?>">?</button></th>
					<td>
						<?php if ( $protected ) : ?>
							<?php /* translators: %s: PHP constant name. */ echo esc_html( sprintf( __( 'Set on the server with %s.', 'twt-aeo-ultimate' ), TWTAEO_Key_Resolver::constant_name( 'youtube' ) ) ); ?>
						<?php else : ?>
							<input type="password" id="twtaeo-yt-key" class="regular-text" name="<?php echo esc_attr( $f ); ?>[key]" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( TWTAEO_Key_Resolver::saved_hint( $key ) ); ?>">
							<?php TWTAEO_Key_Resolver::remove_checkbox( $f . '[remove_key]', $key ); ?>
							<p class="description"><?php esc_html_e( 'Stored encrypted. Removing it also deletes everything read from YouTube.', 'twt-aeo-ultimate' ); ?></p>
						<?php endif; ?>
						<p><button type="button" class="button" data-yt-test><?php esc_html_e( 'Test key', 'twt-aeo-ultimate' ); ?></button> <span role="status" data-yt-test-note></span></p>
						<div id="twtaeo-yt-help" class="twtaeo-yt__helpbox" hidden>
							<p><strong><?php esc_html_e( 'Get a free YouTube API key in about 5 minutes', 'twt-aeo-ultimate' ); ?></strong></p>
							<ol>
								<li><?php echo wp_kses_post( sprintf( /* translators: %s: link to Google Cloud. */ __( 'Open %s and create a project, for example "My Site YouTube". It is free and needs no card.', 'twt-aeo-ultimate' ), $link( 'https://console.cloud.google.com/projectcreate', __( 'the Google Cloud console', 'twt-aeo-ultimate' ) ) ) ); ?></li>
								<li><?php echo wp_kses_post( sprintf( /* translators: %s: link to the API. */ __( 'Open %s in the API library and press Enable.', 'twt-aeo-ultimate' ), $link( 'https://console.cloud.google.com/apis/library/youtube.googleapis.com', 'YouTube Data API v3' ) ) ); ?></li>
								<li><?php echo wp_kses_post( sprintf( /* translators: %s: link to the credentials screen. */ __( 'On the %s screen, choose Create credentials, then API key, and copy it.', 'twt-aeo-ultimate' ), $link( 'https://console.cloud.google.com/apis/credentials', __( 'Credentials', 'twt-aeo-ultimate' ) ) ) ); ?></li>
								<li><?php esc_html_e( 'Edit the key. Under API restrictions choose Restrict key and tick only YouTube Data API v3. Under Application restrictions choose IP addresses and add your server\'s address, shown below.', 'twt-aeo-ultimate' ); ?></li>
								<li><?php esc_html_e( 'Paste the key here and press Test key.', 'twt-aeo-ultimate' ); ?></li>
							</ol>
							<?php $ip = self::server_ip(); ?>
							<p>
								<?php if ( '' !== $ip ) : ?>
									<?php esc_html_e( 'Your server\'s IP address (best guess):', 'twt-aeo-ultimate' ); ?> <code data-yt-ip><?php echo esc_html( $ip ); ?></code>
									<button type="button" class="button button-small" data-yt-copy data-done="<?php esc_attr_e( 'Copied', 'twt-aeo-ultimate' ); ?>"><?php esc_html_e( 'Copy', 'twt-aeo-ultimate' ); ?></button>
								<?php else : ?>
									<?php esc_html_e( 'Your server\'s public IP address could not be detected. Leave the application restriction at None, and keep the API restriction.', 'twt-aeo-ultimate' ); ?>
								<?php endif; ?>
							</p>
						</div>
						<p class="description"><?php /* translators: 1: searches made today, 2: other requests made today. */ echo esc_html( sprintf( __( 'Used today: %1$d of 100 searches and %2$d of 10,000 other requests in Google\'s free quota. A run needs one search per keyword or channel and up to about 280 other requests.', 'twt-aeo-ultimate' ), $usage['search'], $usage['other'] ) ); ?></p>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'What to look for', 'twt-aeo-ultimate' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Works best for trades, repair, equipment and how-to businesses, whose customers watch videos to solve a problem. Services that people seldom look up on YouTube bring fewer questions.', 'twt-aeo-ultimate' ); ?></p>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="twtaeo-yt-keywords"><?php esc_html_e( 'Keywords', 'twt-aeo-ultimate' ); ?></label></th>
					<td>
						<textarea id="twtaeo-yt-keywords" class="large-text" rows="5" name="<?php echo esc_attr( $f ); ?>[keywords]"><?php echo esc_textarea( implode( "\n", $s['keywords'] ? $s['keywords'] : $suggested ) ); ?></textarea>
						<p class="description">
							<?php esc_html_e( 'One YouTube search per line, up to 10. Problems and how-to searches bring the most questions. Write abbreviations out: on YouTube they often mean something else.', 'twt-aeo-ultimate' ); ?>
							<?php if ( $suggested ) : ?>
								<strong><?php esc_html_e( 'These are suggestions from your business type, service pages and tracked questions. Edit them, then save.', 'twt-aeo-ultimate' ); ?></strong>
							<?php endif; ?>
						</p>
						<?php if ( TWTAEO_YouTube_Questions::has_provider() ) : ?>
							<p><button type="button" class="button" data-yt-suggest><?php esc_html_e( 'Suggest more from my service pages', 'twt-aeo-ultimate' ); ?></button> <span class="description" role="status" data-yt-suggest-note><?php esc_html_e( 'One AI request.', 'twt-aeo-ultimate' ); ?></span></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="twtaeo-yt-negative"><?php esc_html_e( 'Negative keywords', 'twt-aeo-ultimate' ); ?></label></th>
					<td><textarea id="twtaeo-yt-negative" class="large-text" rows="3" name="<?php echo esc_attr( $f ); ?>[negative]"><?php echo esc_textarea( implode( "\n", $s['negative'] ) ); ?></textarea>
					<p class="description"><?php esc_html_e( 'Optional: one word or phrase per line, up to 50. Videos with it in the title, and comments and questions that contain it, are left out. Only whole words count: "hobby" does not leave out "hobbies".', 'twt-aeo-ultimate' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="twtaeo-yt-channels"><?php esc_html_e( 'Channels to include', 'twt-aeo-ultimate' ); ?></label></th>
					<td><textarea id="twtaeo-yt-channels" class="large-text" rows="2" name="<?php echo esc_attr( $f ); ?>[channels]"><?php echo esc_textarea( implode( "\n", $s['channels'] ) ); ?></textarea>
					<p class="description"><?php esc_html_e( 'Optional: @names or links, one per line, such as a manufacturer or a trade educator.', 'twt-aeo-ultimate' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Competitors\' channels', 'twt-aeo-ultimate' ); ?></th>
					<td>
						<?php $rivals = TWTAEO_YouTube_Questions::rival_sites(); ?>
						<?php foreach ( $rivals as $domain ) : ?>
							<?php $rival = TWTAEO_YouTube_Questions::rival( $domain, $s['rivals'] ); ?>
							<input type="hidden" name="<?php echo esc_attr( $f ); ?>[rivals_shown][]" value="<?php echo esc_attr( $domain ); ?>">
							<label><input type="checkbox" name="<?php echo esc_attr( $f ); ?>[rivals][]" value="<?php echo esc_attr( $domain ); ?>"<?php checked( $rival['on'] ); ?>> <?php echo esc_html( $domain ); ?></label>
							<span class="description">
								<?php
								if ( $rival['id'] ) {
									echo wp_kses_post( $link( 'https://www.youtube.com/' . ( '@' === substr( $rival['name'], 0, 1 ) ? $rival['name'] : 'channel/' . $rival['id'] ), $rival['name'] ) );
								} else {
									$looked = null === $rival['id'] ? __( 'looked up on the next run', 'twt-aeo-ultimate' ) : __( 'no YouTube channel found', 'twt-aeo-ultimate' );
									echo esc_html( null === $rival['id'] && ! $rival['on'] ? '' : $looked );
								}
								?>
							</span><br>
						<?php endforeach; ?>
						<p class="description"><?php echo esc_html( $rivals ? __( 'Sites AI answers cite instead of yours. A run opens each home page once to find its YouTube channel, or looks it up on YouTube by name, then reads the comments there too. Untick any you do not want. Directories such as bbb.org start unticked. Videos that AI answers link to are read whatever their number of comments, unless a negative keyword is in the title. When an answer names YouTube without saying which video, YouTube is searched for that question, up to 5 of your tracked questions a run.', 'twt-aeo-ultimate' ) : __( 'After an AI Visibility run, the sites cited instead of yours are listed here and their channels are included.', 'twt-aeo-ultimate' ) ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="twtaeo-yt-exclude"><?php esc_html_e( 'Channels to leave out', 'twt-aeo-ultimate' ); ?></label></th>
					<td><textarea id="twtaeo-yt-exclude" class="large-text" rows="2" name="<?php echo esc_attr( $f ); ?>[exclude]"><?php echo esc_textarea( implode( "\n", $s['exclude'] ) ); ?></textarea></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Videos', 'twt-aeo-ultimate' ); ?></th>
					<td>
						<label><?php esc_html_e( 'From the last', 'twt-aeo-ultimate' ); ?>
							<select name="<?php echo esc_attr( $f ); ?>[months]">
								<option value="12"<?php selected( $s['months'], 12 ); ?>><?php esc_html_e( '12 months', 'twt-aeo-ultimate' ); ?></option>
								<option value="24"<?php selected( $s['months'], 24 ); ?>><?php esc_html_e( '24 months', 'twt-aeo-ultimate' ); ?></option>
							</select></label>
						<label><?php esc_html_e( 'with at least', 'twt-aeo-ultimate' ); ?> <input type="number" class="small-text" min="1" max="10000" name="<?php echo esc_attr( $f ); ?>[min]" value="<?php echo (int) $s['min']; ?>"> <?php esc_html_e( 'comments', 'twt-aeo-ultimate' ); ?></label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Country and language', 'twt-aeo-ultimate' ); ?></th>
					<td>
						<label><?php esc_html_e( 'Country code', 'twt-aeo-ultimate' ); ?> <input type="text" class="small-text" maxlength="2" placeholder="US" name="<?php echo esc_attr( $f ); ?>[country]" value="<?php echo esc_attr( $s['country'] ); ?>"></label>
						<label><?php esc_html_e( 'Language code', 'twt-aeo-ultimate' ); ?> <input type="text" class="small-text" maxlength="2" placeholder="en" name="<?php echo esc_attr( $f ); ?>[language]" value="<?php echo esc_attr( $s['language'] ); ?>"></label>
						<p class="description"><?php esc_html_e( 'Two letters each. Leave the country empty for everywhere.', 'twt-aeo-ultimate' ); ?></p>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Runs', 'twt-aeo-ultimate' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="twtaeo-yt-schedule"><?php esc_html_e( 'Run automatically', 'twt-aeo-ultimate' ); ?></label></th>
					<td>
						<select id="twtaeo-yt-schedule" name="<?php echo esc_attr( $f ); ?>[schedule]">
							<option value="weekly"<?php selected( $s['schedule'], 'weekly' ); ?>><?php esc_html_e( 'Every week', 'twt-aeo-ultimate' ); ?></option>
							<option value="monthly"<?php selected( $s['schedule'], 'monthly' ); ?>><?php esc_html_e( 'Every four weeks', 'twt-aeo-ultimate' ); ?></option>
							<option value="off"<?php selected( $s['schedule'], 'off' ); ?>><?php esc_html_e( 'Only when I press Run now', 'twt-aeo-ultimate' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'Starts after your first own run.', 'twt-aeo-ultimate' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'AI', 'twt-aeo-ultimate' ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $f ); ?>[ai]" value="1"<?php checked( $s['ai'] ); ?>> <?php esc_html_e( 'Group the comments into questions with my AI provider', 'twt-aeo-ultimate' ); ?></label>
						<p class="description">
							<?php
							if ( TWTAEO_YouTube_Questions::has_provider() ) {
								/* translators: %s: provider name, such as Claude. */
								echo esc_html( sprintf( __( 'Each run sends up to 150 comments, without names, the videos\' titles and descriptions, and short extracts of your own pages to %s on your own key, in at most 3 requests. Your provider bills you for them. The comments are deleted when the questions are ready.', 'twt-aeo-ultimate' ), ucfirst( TWTAEO_AI_Client::enrich_provider() ) ) );
							} else {
								esc_html_e( 'Needs an AI provider key, which you add under AEO Ultimate, Settings. Without one, runs are free and list the comments that ask something.', 'twt-aeo-ultimate' );
							}
							?>
						</p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Save settings', 'twt-aeo-ultimate' ) ); ?>
		</form>
		<?php self::render_purge(); ?>
		</div></div>
		<?php
	}
}
