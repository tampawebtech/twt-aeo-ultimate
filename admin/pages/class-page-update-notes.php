<?php
/**
 * Update Notes on the E-E-A-T screen: stale claims, conflicting prices, and the
 * module's settings.
 *
 * @package TWT_AEO_Ultimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TWTAEO_Page_Update_Notes {

	/** The section is part of the E-E-A-T screen. */
	const PAGE   = 'twt-aeo-eeat';
	const ANCHOR = 'twtaeo-stale';
	const LIMIT  = 500;

	public static function url( $args = array() ) {
		return add_query_arg( array( 'page' => self::PAGE ) + $args, admin_url( 'admin.php' ) ) . '#' . self::ANCHOR;
	}

	public static function render() {
		if ( ! TWTAEO_Update_Notes::is_active() || ! TWTAEO_Stale_Claims::can_manage() ) {
			return;
		}

		$saved = false;
		if ( isset( $_POST['twtaeo_un_settings'] ) && check_admin_referer( 'twtaeo_un_settings' ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- save_settings() sanitizes every field.
			TWTAEO_Update_Notes::save_settings( (array) wp_unslash( $_POST['twtaeo_un_settings'] ) );
			$saved = true;
		}

		$status = isset( $_GET['claims'] ) ? sanitize_key( wp_unslash( $_GET['claims'] ) ) : 'open'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which view to show.
		$status = in_array( $status, array( 'open', 'ignored', 'fixed' ), true ) ? $status : 'open';
		?>
		<section class="twt-aeo-section" id="<?php echo esc_attr( self::ANCHOR ); ?>">
			<h2 class="twt-aeo-section__title"><?php esc_html_e( 'Stale claims and conflicting prices', 'twt-aeo-ultimate' ); ?></h2>
			<?php if ( $saved ) : ?>
				<div class="notice notice-success inline"><p><?php esc_html_e( 'Settings saved.', 'twt-aeo-ultimate' ); ?></p></div>
			<?php endif; ?>
			<?php self::render_claims( $status ); ?>
			<details class="twt-aeo-card twtaeo-stale__settings"<?php echo $saved ? ' open' : ''; ?>>
				<summary><?php esc_html_e( 'Update note and stale claim settings', 'twt-aeo-ultimate' ); ?></summary>
				<?php self::render_settings(); ?>
			</details>
		</section>
		<?php
	}

	// ── Report ───────────────────────────────────────────────────────────────

	private static function render_claims( $status ) {
		if ( ! TWTAEO_Stale_Claims::is_active() ) {
			echo '<div class="twt-aeo-card"><p>' . esc_html__( 'The stale claim check is off. Turn it on in the settings below.', 'twt-aeo-ultimate' ) . '</p></div>';
			return;
		}

		$state     = TWTAEO_Stale_Claims::state();
		$rows      = TWTAEO_Stale_Claims::matches( $status, self::LIMIT );
		$conflicts = 'open' === $status ? TWTAEO_Price_Conflicts::open() : array();
		$agreed    = 'ignored' === $status ? array_filter( TWTAEO_Price_Conflicts::answers(), static fn( $a ) => (bool) $a['both'] ) : array();
		$views     = array(
			'open'    => array( __( 'Open', 'twt-aeo-ultimate' ), TWTAEO_Stale_Claims::count() + TWTAEO_Price_Conflicts::count() ),
			'ignored' => array( __( 'Ignored', 'twt-aeo-ultimate' ), TWTAEO_Stale_Claims::count( 'ignored' ) + count( array_filter( TWTAEO_Price_Conflicts::answers(), static fn( $a ) => (bool) $a['both'] ) ) ),
			'fixed'   => array( __( 'Fixed', 'twt-aeo-ultimate' ), TWTAEO_Stale_Claims::count( 'fixed' ) ),
		);
		?>
		<div class="twt-aeo-card">
			<p><?php esc_html_e( 'Finds pages that still state a fact you have changed, and products or plans whose price differs from page to page. It reads page text, FAQs, schema, SEO descriptions and share text on your own server, without AI.', 'twt-aeo-ultimate' ); ?></p>
			<div id="twtaeo-stale-scan" data-running="<?php echo 'running' === $state['status'] ? 1 : 0; ?>">
				<p>
					<button type="button" class="button button-primary"<?php disabled( 'running' === $state['status'] ); ?>><?php esc_html_e( 'Scan now', 'twt-aeo-ultimate' ); ?></button>
					<span class="description" data-text role="status"><?php echo esc_html( self::progress_text( $state ) ); ?></span>
				</p>
				<div class="twtaeo-stale__bar"<?php echo 'running' === $state['status'] ? '' : ' hidden'; ?>><span style="width:<?php echo (int) self::progress_percent( $state ); ?>%"></span></div>
			</div>
			<?php if ( TWTAEO_Update_Notes::settings( 'weekly' ) && TWTAEO_Stale_Claims::is_large_site() ) : ?>
				<p class="description"><?php esc_html_e( 'This site has more than 50,000 pages, so the weekly scan runs a part each night until it is done.', 'twt-aeo-ultimate' ); ?></p>
			<?php endif; ?>
		</div>

		<ul class="subsubsub">
			<?php foreach ( $views as $view => $v ) : ?>
				<li>
					<a href="<?php echo esc_url( self::url( 'open' === $view ? array() : array( 'claims' => $view ) ) ); ?>"<?php echo $view === $status ? ' class="current" aria-current="page"' : ''; ?>><?php echo esc_html( $v[0] ); ?> <span class="count">(<?php echo (int) $v[1]; ?>)</span></a><?php echo 'fixed' === $view ? '' : ' |'; ?>
				</li>
			<?php endforeach; ?>
		</ul>
		<br class="clear">

		<?php
		if ( ! $rows && ! $conflicts && ! $agreed ) {
			self::render_empty( $status, (bool) $state['finished'] );
			return;
		}
		foreach ( array_slice( $conflicts, 0, 100, true ) as $id => $conflict ) {
			self::render_conflict( $id, $conflict );
		}
		foreach ( $agreed as $id => $answer ) {
			$prices = array_map( static fn( $a ) => TWTAEO_Price_Conflicts::money( $answer['currency'], $a, $answer['unit'], $answer['from'] ), $answer['both'] );
			?>
			<div class="twtaeo-stale__group twt-aeo-card">
				<h3><?php echo esc_html( $answer['name'] . ': ' . implode( ', ', $prices ) ); ?></h3>
				<p><?php esc_html_e( 'You said these prices are all correct.', 'twt-aeo-ultimate' ); ?> <button type="button" class="button-link" data-price-undo="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Ask again', 'twt-aeo-ultimate' ); ?></button></p>
			</div>
			<?php
		}
		if ( count( $rows ) >= self::LIMIT ) {
			/* translators: %d: number of rows. */
			echo '<p>' . esc_html( sprintf( __( 'Showing the first %d. The rest appear as you work through these.', 'twt-aeo-ultimate' ), self::LIMIT ) ) . '</p>';
		}

		$groups = array();
		foreach ( $rows as $row ) {
			$groups[ $row->source_post_id . '|' . $row->entry_id ][] = $row;
		}
		foreach ( $groups as $group ) {
			self::render_group( $group, $status );
		}
	}

	private static function render_empty( $status, $scanned ) {
		if ( 'open' !== $status ) {
			$text = __( 'Nothing here.', 'twt-aeo-ultimate' );
		} elseif ( $scanned ) {
			$text = __( 'No stale claims and no conflicting prices found. New ones appear here when a page is saved and after each scan. To retire a fact yourself, edit the page where it changed, open Update notes, and list the old wording (such as "$49 a month").', 'twt-aeo-ultimate' );
		} else {
			$text = __( 'Not scanned yet. Click Scan now.', 'twt-aeo-ultimate' );
		}
		echo '<div class="twt-aeo-card"><p>' . esc_html( $text ) . '</p></div>';
	}

	/** One name with different prices, and the question which is right. */
	private static function render_conflict( $id, array $c ) {
		$parts = array();
		foreach ( $c['amounts'] as $amount => $rows ) {
			$price = TWTAEO_Price_Conflicts::money( $c['currency'], $amount, $c['unit'], $c['from'] );
			$first = $rows[0];
			foreach ( $rows as $row ) {
				$first = 'store' === $row->location ? $row : $first; // The store's own price leads.
			}
			if ( 'store' === $first->location ) {
				/* translators: %s: a price. */
				$parts[] = sprintf( __( '%s in your store', 'twt-aeo-ultimate' ), $price );
			} else {
				$title = wp_strip_all_tags( get_the_title( (int) $first->object_id ) );
				$title = 'content' === $first->location || 'page_builder' === $first->location ? $title : $title . ' (' . TWTAEO_Stale_Claims::location_label( $first->location ) . ')';
				/* translators: 1: a price, 2: a page title. */
				$parts[] = sprintf( __( '%1$s on %2$s', 'twt-aeo-ultimate' ), $price, $title );
			}
		}
		?>
		<div class="twtaeo-stale__group twtaeo-stale__group--ask twt-aeo-card">
			<h3>
				<?php
				/* translators: 1: product or plan name, 2: a list such as "$49 on Pricing and $59 on Services". */
				echo esc_html( sprintf( __( '%1$s shows %2$s. Which is correct?', 'twt-aeo-ultimate' ), $c['name'], wp_sprintf( '%l', $parts ) ) );
				?>
			</h3>
			<p class="twtaeo-stale__actions" data-price="<?php echo esc_attr( $id ); ?>">
				<?php foreach ( array_keys( $c['amounts'] ) as $amount ) : ?>
					<button type="button" class="button" data-price-pick="<?php echo esc_attr( $amount ); ?>"><?php echo esc_html( TWTAEO_Price_Conflicts::money( $c['currency'], $amount, $c['unit'], $c['from'] ) ); ?></button>
				<?php endforeach; ?>
				<button type="button" class="button-link" data-price-pick="both"><?php esc_html_e( 'They are all correct', 'twt-aeo-ultimate' ); ?></button>
			</p>
			<p class="description"><?php esc_html_e( 'Pick one and every place with another price is listed for you to fix. Nothing on your site is changed.', 'twt-aeo-ultimate' ); ?></p>
			<table class="widefat striped">
				<thead>
					<tr>
						<th style="width:16%"><?php esc_html_e( 'Price', 'twt-aeo-ultimate' ); ?></th>
						<th style="width:24%"><?php esc_html_e( 'Page', 'twt-aeo-ultimate' ); ?></th>
						<th style="width:16%"><?php esc_html_e( 'Where', 'twt-aeo-ultimate' ); ?></th>
						<th><?php esc_html_e( 'What it says', 'twt-aeo-ultimate' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $c['amounts'] as $amount => $rows ) : ?>
						<?php
						foreach ( array_slice( $rows, 0, 10 ) as $row ) :
							$row->object_type    = 'post';
							$row->source_post_id = 0;
							$object              = self::describe( $row );
							?>
							<tr>
								<td><strong><?php echo esc_html( TWTAEO_Price_Conflicts::money( $c['currency'], $amount, $row->unit, $c['from'] ) ); ?></strong></td>
								<td>
									<?php echo esc_html( $object['title'] ); ?><br>
									<?php if ( $object['view'] ) : ?>
										<a href="<?php echo esc_url( $object['view'] ); ?>"><?php esc_html_e( 'View', 'twt-aeo-ultimate' ); ?></a>
									<?php endif; ?>
									<?php if ( $object['edit'] ) : ?>
										<a href="<?php echo esc_url( $object['edit'] ); ?>"><?php esc_html_e( 'Edit', 'twt-aeo-ultimate' ); ?></a>
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( TWTAEO_Stale_Claims::location_label( $row->location ) ); ?></td>
								<td><?php echo wp_kses( TWTAEO_Stale_Matcher::highlight( $row->snippet, $row->price ), array( 'mark' => array() ) ); ?></td>
							</tr>
						<?php endforeach; ?>
						<?php if ( count( $rows ) > 10 ) : ?>
							<?php /* translators: %d: number of places. */ ?>
							<tr><td colspan="4"><?php echo esc_html( sprintf( __( 'And %d more places with this price.', 'twt-aeo-ultimate' ), count( $rows ) - 10 ) ); ?></td></tr>
						<?php endif; ?>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/** One note, and every place that still states what it retired. */
	private static function render_group( array $rows, $status ) {
		$source = (int) $rows[0]->source_post_id;
		$note   = '';
		foreach ( TWTAEO_Update_Notes::get_notes( $source ) as $e ) {
			if ( $e['id'] === $rows[0]->entry_id ) {
				$note = $e['note'];
			}
		}
		$answer = $source ? null : ( TWTAEO_Price_Conflicts::answers()[ $rows[0]->entry_id ] ?? null );
		$title  = wp_strip_all_tags( get_the_title( $source ) );
		$edit   = current_user_can( 'edit_post', $source ) ? TWTAEO_Update_Notes_Editor::edit_url( $source ) : '';
		usort(
			$rows,
			static function ( $a, $b ) {
				return array( $b->severity, $a->object_type, $a->object_id ) <=> array( $a->severity, $b->object_type, $b->object_id );
			}
		);
		$last = '';
		?>
		<div class="twtaeo-stale__group twt-aeo-card">
			<h3>
				<?php
				if ( $answer ) {
					/* translators: 1: product or plan name, 2: a price. */
					echo esc_html( sprintf( __( '%1$s is %2$s', 'twt-aeo-ultimate' ), $answer['name'], TWTAEO_Price_Conflicts::money( $answer['currency'], $answer['right'], $answer['unit'], $answer['from'] ) ) );
				} else {
					echo esc_html( TWTAEO_Update_Notes::display_date( $rows[0]->entry_date ) . ': ' . $note );
				}
				?>
			</h3>
			<p class="description">
				<?php if ( $answer ) : ?>
					<?php
					/* translators: %s: date. */
					echo esc_html( sprintf( __( 'You picked this price on %s. These places say something else.', 'twt-aeo-ultimate' ), TWTAEO_Update_Notes::display_date( $answer['date'] ) ) );
					?>
					<button type="button" class="button-link" data-price-undo="<?php echo esc_attr( $rows[0]->entry_id ); ?>"><?php esc_html_e( 'Change my answer', 'twt-aeo-ultimate' ); ?></button>
				<?php else : ?>
					<?php esc_html_e( 'Update note on', 'twt-aeo-ultimate' ); ?>
				<?php endif; ?>
				<?php if ( $edit ) : ?>
					<a href="<?php echo esc_url( $edit ); ?>"><?php echo esc_html( $title ); ?></a>
				<?php else : ?>
					<?php echo esc_html( $title ); ?>
				<?php endif; ?>
			</p>
			<table class="widefat striped">
				<thead>
					<tr>
						<th style="width:22%"><?php esc_html_e( 'Page', 'twt-aeo-ultimate' ); ?></th>
						<th style="width:16%"><?php esc_html_e( 'Where', 'twt-aeo-ultimate' ); ?></th>
						<th><?php esc_html_e( 'What it says', 'twt-aeo-ultimate' ); ?></th>
						<th style="width:14%"><?php esc_html_e( 'Kind', 'twt-aeo-ultimate' ); ?></th>
						<th style="width:20%"><?php esc_html_e( 'Actions', 'twt-aeo-ultimate' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach ( $rows as $row ) :
						$object = self::describe( $row );
						$same   = $row->object_type . $row->object_id === $last;
						$last   = $row->object_type . $row->object_id;
						?>
						<tr data-id="<?php echo (int) $row->id; ?>">
							<td>
								<?php if ( ! $same ) : ?>
									<strong><?php echo esc_html( $object['title'] ); ?></strong>
									<?php if ( $object['view'] ) : ?>
										<br><a href="<?php echo esc_url( $object['view'] ); ?>"><?php esc_html_e( 'View', 'twt-aeo-ultimate' ); ?></a>
									<?php endif; ?>
								<?php endif; ?>
							</td>
							<td>
								<?php echo esc_html( TWTAEO_Stale_Claims::location_label( $row->location ) ); ?>
								<?php if ( '' !== $row->field_key ) : ?>
									<br><code><?php echo esc_html( $row->field_key ); ?></code>
								<?php endif; ?>
							</td>
							<td><?php echo wp_kses( TWTAEO_Stale_Matcher::highlight( $row->snippet, $row->price ? TWTAEO_Price_Conflicts::money( $row->price[1], $row->price[4] ) : $row->phrase ), array( 'mark' => array() ) ); ?></td>
							<td>
								<?php if ( 1 === (int) $row->severity ) : ?>
									<?php esc_html_e( 'Older post', 'twt-aeo-ultimate' ); ?>
									<br><span class="description"><?php esc_html_e( 'It was true when published. Add an update note instead of rewriting it.', 'twt-aeo-ultimate' ); ?></span>
								<?php else : ?>
									<strong><?php esc_html_e( 'Current', 'twt-aeo-ultimate' ); ?></strong>
								<?php endif; ?>
							</td>
							<td class="twtaeo-stale__actions">
								<?php if ( 'fixed' !== $status && $object['edit'] ) : ?>
									<a class="button button-small" href="<?php echo esc_url( $object['edit'] ); ?>"><?php esc_html_e( 'Edit', 'twt-aeo-ultimate' ); ?></a>
								<?php endif; ?>
								<?php if ( 'fixed' !== $status && $object['note'] ) : ?>
									<a class="button button-small" href="<?php echo esc_url( $object['note'] ); ?>"><?php esc_html_e( 'Add update note', 'twt-aeo-ultimate' ); ?></a>
								<?php endif; ?>
								<?php if ( 'open' === $status ) : ?>
									<button type="button" class="button button-small" data-ignore="1"><?php esc_html_e( 'Ignore', 'twt-aeo-ultimate' ); ?></button>
								<?php elseif ( 'ignored' === $status ) : ?>
									<button type="button" class="button button-small" data-ignore="0"><?php esc_html_e( 'List again', 'twt-aeo-ultimate' ); ?></button>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/** Name and links for the thing a match is on. */
	private static function describe( $row ) {
		$id  = (int) $row->object_id;
		$out = array(
			'title' => '',
			'view'  => '',
			'edit'  => '',
			'note'  => '',
		);
		if ( 'term' === $row->object_type ) {
			$term = get_term( $id );
			if ( $term instanceof WP_Term ) {
				$link         = get_term_link( $term );
				$out['title'] = $term->name;
				$out['view']  = is_wp_error( $link ) ? '' : $link;
				$out['edit']  = (string) get_edit_term_link( $term );
			}
		} elseif ( 'option' === $row->object_type ) {
			$screens      = array(
				'twtaeo_company'    => array( __( 'Company Profile', 'twt-aeo-ultimate' ), 'admin.php?page=twt-aeo-eeat' ),
				'twtaeo_local_pack' => array( __( 'Local Pack', 'twt-aeo-ultimate' ), 'admin.php?page=twt-aeo-local-pack' ),
				'blogdescription'   => array( __( 'Site tagline', 'twt-aeo-ultimate' ), 'options-general.php' ),
			);
			$screen       = $screens[ $row->field_key ] ?? array( $row->field_key, '' );
			$out['title'] = $screen[0];
			$out['edit']  = $screen[1] ? admin_url( $screen[1] ) : '';
		} else {
			$post = get_post( $id );
			if ( $post ) {
				$can          = current_user_can( 'edit_post', $id );
				$out['title'] = wp_strip_all_tags( get_the_title( $post ) );
				$out['title'] = '' !== $out['title'] ? $out['title'] : '#' . $id;
				$out['view']  = is_post_type_viewable( $post->post_type ) ? (string) get_permalink( $post ) : '';
				$out['edit']  = $can ? (string) get_edit_post_link( $id, 'raw' ) : '';
				$out['note']  = $can && $id !== (int) $row->source_post_id && TWTAEO_Update_Notes::applies_to( $post->post_type ) ? TWTAEO_Update_Notes_Editor::edit_url( $id ) : '';
			}
		}
		return $out;
	}

	/** Where the scan is, in one line. */
	public static function progress_text( array $state ) {
		if ( 'running' === $state['status'] || 'paused' === $state['status'] ) {
			$jobs = (int) in_array( TWTAEO_Price_Conflicts::JOB, $state['queue'], true );
			if ( TWTAEO_Price_Conflicts::JOB === ( $state['queue'][ $state['pos'] ] ?? '' ) ) {
				/* translators: %d: pages read. */
				$text = $state['stage'] ? __( 'Scanning: comparing prices.', 'twt-aeo-ultimate' ) : sprintf( __( 'Scanning: reading prices, %d pages so far.', 'twt-aeo-ultimate' ), $state['objects'] );
			} else {
				$text = sprintf(
					/* translators: 1: phrases finished, 2: phrases in total. */
					__( 'Scanning: %1$d of %2$d old phrases done.', 'twt-aeo-ultimate' ),
					max( 0, $state['pos'] - $jobs ),
					count( $state['queue'] ) - $jobs
				);
			}
			return 'paused' === $state['status'] ? $text . ' ' . __( 'Continues tonight.', 'twt-aeo-ultimate' ) : $text;
		}
		if ( ! $state['finished'] ) {
			return __( 'No scan yet.', 'twt-aeo-ultimate' );
		}
		return sprintf(
			/* translators: 1: date and time, 2: number of stale places, 3: number of names. */
			__( 'Last scan finished %1$s. Stale places: %2$d. Conflicting prices: %3$d.', 'twt-aeo-ultimate' ),
			wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $state['finished'] ),
			TWTAEO_Stale_Claims::count(),
			TWTAEO_Price_Conflicts::count()
		);
	}

	public static function progress_percent( array $state ) {
		$total = count( $state['queue'] ) * count( TWTAEO_Stale_Claims::STAGES );
		return 'done' === $state['status'] || ! $total ? 100 : (int) floor( 100 * ( $state['pos'] * count( TWTAEO_Stale_Claims::STAGES ) + $state['stage'] ) / $total );
	}

	// ── Settings ─────────────────────────────────────────────────────────────

	private static function render_settings() {
		global $wp_locale;
		$s     = TWTAEO_Update_Notes::settings();
		$types = get_post_types( array( 'public' => true ), 'objects' );
		unset( $types['attachment'] );
		$f = 'twtaeo_un_settings';
		?>
				<form method="post" action="<?php echo esc_url( self::url() ); ?>">
					<?php wp_nonce_field( 'twtaeo_un_settings' ); ?>
					<input type="hidden" name="<?php echo esc_attr( $f ); ?>[sent]" value="1">
					<h3><?php esc_html_e( 'Update notes', 'twt-aeo-ultimate' ); ?></h3>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Post types', 'twt-aeo-ultimate' ); ?></th>
							<td>
								<fieldset>
									<?php foreach ( $types as $type ) : ?>
										<label><input type="checkbox" name="<?php echo esc_attr( $f ); ?>[post_types][]" value="<?php echo esc_attr( $type->name ); ?>" <?php checked( in_array( $type->name, $s['post_types'], true ) ); ?>> <?php echo esc_html( $type->labels->name ); ?></label><br>
									<?php endforeach; ?>
								</fieldset>
								<p class="description"><?php esc_html_e( 'These get the Update notes panel in the editor, and are searched for old wording.', 'twt-aeo-ultimate' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="twtaeo-un-position"><?php esc_html_e( 'Show on the page', 'twt-aeo-ultimate' ); ?></label></th>
							<td>
								<select id="twtaeo-un-position" name="<?php echo esc_attr( $f ); ?>[position]">
									<option value="top" <?php selected( $s['position'], 'top' ); ?>><?php esc_html_e( 'Top of the content', 'twt-aeo-ultimate' ); ?></option>
									<option value="bottom" <?php selected( $s['position'], 'bottom' ); ?>><?php esc_html_e( 'Bottom of the content', 'twt-aeo-ultimate' ); ?></option>
									<option value="off" <?php selected( $s['position'], 'off' ); ?>><?php esc_html_e( 'Off', 'twt-aeo-ultimate' ); ?></option>
								</select>
								<p class="description"><?php esc_html_e( 'On products, the note is in the product summary. To choose the spot yourself, use the Update notes block or the [aeo_update_notes] shortcode. With Off, the date and the Markdown still update.', 'twt-aeo-ultimate' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="twtaeo-un-entries"><?php esc_html_e( 'Notes shown', 'twt-aeo-ultimate' ); ?></label></th>
							<td>
								<select id="twtaeo-un-entries" name="<?php echo esc_attr( $f ); ?>[entries]">
									<option value="1" <?php selected( $s['entries'], 1 ); ?>><?php esc_html_e( 'Newest only', 'twt-aeo-ultimate' ); ?></option>
									<option value="3" <?php selected( $s['entries'], 3 ); ?>>3</option>
									<option value="5" <?php selected( $s['entries'], 5 ); ?>>5</option>
									<option value="0" <?php selected( $s['entries'], 0 ); ?>><?php esc_html_e( 'All', 'twt-aeo-ultimate' ); ?></option>
								</select>
								<p class="description"><?php esc_html_e( 'Older notes go in a closed "Update history" under the newest.', 'twt-aeo-ultimate' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="twtaeo-un-label"><?php esc_html_e( 'Label', 'twt-aeo-ultimate' ); ?></label></th>
							<td><input type="text" id="twtaeo-un-label" name="<?php echo esc_attr( $f ); ?>[label]" value="<?php echo esc_attr( $s['label'] ); ?>" placeholder="<?php esc_attr_e( 'Updated', 'twt-aeo-ultimate' ); ?>" maxlength="40"></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Output', 'twt-aeo-ultimate' ); ?></th>
							<td>
								<label><input type="checkbox" name="<?php echo esc_attr( $f ); ?>[markdown]" value="1" <?php checked( $s['markdown'] ); ?>> <?php esc_html_e( 'Include notes in the AI-ready Markdown', 'twt-aeo-ultimate' ); ?></label><br>
								<label><input type="checkbox" name="<?php echo esc_attr( $f ); ?>[styles]" value="1" <?php checked( $s['styles'] ); ?>> <?php esc_html_e( 'Load the small stylesheet (turn off to style the note in your theme)', 'twt-aeo-ultimate' ); ?></label>
							</td>
						</tr>
					</table>

					<h3><?php esc_html_e( 'Stale claim check', 'twt-aeo-ultimate' ); ?></h3>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Check', 'twt-aeo-ultimate' ); ?></th>
							<td>
								<label><input type="checkbox" name="<?php echo esc_attr( $f ); ?>[stale]" value="1" <?php checked( $s['stale'] ); ?>> <?php esc_html_e( 'Find old wording and conflicting prices on the site', 'twt-aeo-ultimate' ); ?></label>
								<p class="description"><?php esc_html_e( 'Runs on your own server. Nothing is sent anywhere.', 'twt-aeo-ultimate' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Weekly full scan', 'twt-aeo-ultimate' ); ?></th>
							<td>
								<label><input type="checkbox" name="<?php echo esc_attr( $f ); ?>[weekly]" value="1" <?php checked( $s['weekly'] ); ?>> <?php esc_html_e( 'On', 'twt-aeo-ultimate' ); ?></label>
								<select name="<?php echo esc_attr( $f ); ?>[weekly_day]" aria-label="<?php esc_attr_e( 'Day', 'twt-aeo-ultimate' ); ?>">
									<?php for ( $d = 0; $d < 7; $d++ ) : ?>
										<option value="<?php echo (int) $d; ?>" <?php selected( $s['weekly_day'], $d ); ?>><?php echo esc_html( $wp_locale->get_weekday( $d ) ); ?></option>
									<?php endfor; ?>
								</select>
								<select name="<?php echo esc_attr( $f ); ?>[weekly_hour]" aria-label="<?php esc_attr_e( 'Hour', 'twt-aeo-ultimate' ); ?>">
									<?php for ( $h = 0; $h < 24; $h++ ) : ?>
										<option value="<?php echo (int) $h; ?>" <?php selected( $s['weekly_hour'], $h ); ?>><?php echo esc_html( gmdate( get_option( 'time_format' ), $h * HOUR_IN_SECONDS ) ); ?></option>
									<?php endfor; ?>
								</select>
								<p class="description"><?php esc_html_e( 'Site time. Catches changes made outside the editor, such as imports.', 'twt-aeo-ultimate' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Older blog posts', 'twt-aeo-ultimate' ); ?></th>
							<td><label><input type="checkbox" name="<?php echo esc_attr( $f ); ?>[dated_history]" value="1" <?php checked( $s['dated_history'] ); ?>> <?php esc_html_e( 'Treat posts published before the note as history, and list them lower', 'twt-aeo-ultimate' ); ?></label></td>
						</tr>
						<tr>
							<th scope="row"><label for="twtaeo-un-keys"><?php esc_html_e( 'Extra meta keys to scan', 'twt-aeo-ultimate' ); ?></label></th>
							<td>
								<textarea id="twtaeo-un-keys" name="<?php echo esc_attr( $f ); ?>[meta_keys]" rows="3" class="large-text code"><?php echo esc_textarea( $s['meta_keys'] ); ?></textarea>
								<p class="description"><?php esc_html_e( 'One per line, for custom fields that hold visible text. Page text, FAQ schema, SEO and share descriptions and Elementor are already covered.', 'twt-aeo-ultimate' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Who sees the report', 'twt-aeo-ultimate' ); ?></th>
							<td><p class="description"><?php echo wp_kses( sprintf( /* translators: %s: link to the Access & Roles screen. */ __( 'Administrators, and the roles allowed under %s.', 'twt-aeo-ultimate' ), '<a href="' . esc_url( TWTAEO_Roles::url() ) . '">' . esc_html__( 'Access & Roles', 'twt-aeo-ultimate' ) . '</a>' ), array( 'a' => array( 'href' => array() ) ) ); ?></p></td>
						</tr>
					</table>
					<?php submit_button(); ?>
				</form>
		<?php
	}
}
