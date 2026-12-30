<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Merged Schema Detector page — FAQ, Service, and Contact tabs.
 */
class TWTAEO_Page_Schema_Detector {

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'twt-aeo-ultimate' ) );
		}

		global $twtaeo_plugin;
		$modules         = $twtaeo_plugin ? $twtaeo_plugin->modules : null;
		$faq_active      = $modules ? $modules->is_active( 'faq-detector' )     : true;
		$service_active  = $modules ? $modules->is_active( 'service-detector' ) : true;
		$contact_active  = $modules ? $modules->is_active( 'contact-detector' ) : true;

		$valid_tabs  = array();
		if ( $faq_active )     $valid_tabs[] = 'faq';
		if ( $service_active ) $valid_tabs[] = 'service';
		if ( $contact_active ) $valid_tabs[] = 'contact';
		$valid_tabs[] = 'conflicts';

		$default_tab = $valid_tabs[0] ?? 'faq';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$active_tab  = ( isset( $_GET['tab'] ) && in_array( sanitize_key( wp_unslash( $_GET['tab'] ) ), $valid_tabs, true ) )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			? sanitize_key( wp_unslash( $_GET['tab'] ) )
			: $default_tab;

		$base_url = admin_url( 'admin.php?page=twt-aeo-schema-detector' );

		// Service and Contact tabs need jQuery UI dialog.
		if ( $active_tab === 'service' || $active_tab === 'contact' ) {
			wp_enqueue_script( 'jquery-ui-dialog' );
			wp_enqueue_style( 'wp-jquery-ui-dialog' );
		}
		?>
		<div class="wrap twt-aeo-wrap">

			<div class="twt-aeo-header">
				<div class="twt-aeo-header__inner">
					<h1 class="twt-aeo-header__title">
						<span class="twt-aeo-logo">AEO</span>
						<?php esc_html_e( 'Schema Detector', 'twt-aeo-ultimate' ); ?>
					</h1>
					<a href="<?php echo esc_url( add_query_arg( array( 'tab' => $active_tab, 'rescanned' => time() ), $base_url ) ); ?>"
					   class="twt-aeo-btn twt-aeo-btn--primary" style="margin-left:auto;text-decoration:none;">
						&#8635; <?php esc_html_e( 'Rescan', 'twt-aeo-ultimate' ); ?>
					</a>
				</div>
			</div>

			<?php if ( isset( $_GET['rescanned'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only UI confirmation, no state change. ?>
			<div class="notice notice-success is-dismissible" style="margin:0 0 16px;">
				<p><?php esc_html_e( 'Rescan complete — schema detection refreshed.', 'twt-aeo-ultimate' ); ?></p>
			</div>
			<?php endif; ?>

			<nav class="twt-aeo-tabs">
				<?php if ( $faq_active ) : ?>
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'faq', $base_url ) ); ?>"
				   class="twt-aeo-tab <?php echo $active_tab === 'faq' ? 'twt-aeo-tab--active' : ''; ?>">
					<span class="dashicons dashicons-editor-help"></span>
					<?php esc_html_e( 'FAQ', 'twt-aeo-ultimate' ); ?>
				</a>
				<?php endif; ?>
				<?php if ( $service_active ) : ?>
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'service', $base_url ) ); ?>"
				   class="twt-aeo-tab <?php echo $active_tab === 'service' ? 'twt-aeo-tab--active' : ''; ?>">
					<span class="dashicons dashicons-admin-tools"></span>
					<?php esc_html_e( 'Service', 'twt-aeo-ultimate' ); ?>
				</a>
				<?php endif; ?>
				<?php if ( $contact_active ) : ?>
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'contact', $base_url ) ); ?>"
				   class="twt-aeo-tab <?php echo $active_tab === 'contact' ? 'twt-aeo-tab--active' : ''; ?>">
					<span class="dashicons dashicons-phone"></span>
					<?php esc_html_e( 'Contact', 'twt-aeo-ultimate' ); ?>
				</a>
				<?php endif; ?>
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'conflicts', $base_url ) ); ?>"
				   class="twt-aeo-tab twt-aeo-tab--conflicts <?php echo $active_tab === 'conflicts' ? 'twt-aeo-tab--active' : ''; ?>">
					<span class="dashicons dashicons-warning"></span>
					<?php esc_html_e( 'Conflicts', 'twt-aeo-ultimate' ); ?>
				</a>
			</nav>

			<?php
			if ( $active_tab === 'faq' && $faq_active ) {
				self::render_faq();
			} elseif ( $active_tab === 'service' && $service_active ) {
				self::render_service( $base_url );
			} elseif ( $active_tab === 'contact' && $contact_active ) {
				self::render_contact();
			} elseif ( $active_tab === 'conflicts' ) {
				// Who else writes each output, with a switch for each. Built for the
				// standalone conflicts page, which is no longer on the menu, so this
				// tab is the only place a merchant can see and resolve it.
				TWTAEO_Page_Schema_Conflicts::render_output_control();
				TWTAEO_Page_Schema_Conflicts::render_tab_content();
			}
			?>

		</div>
		<?php
	}

	// ── FAQ tab ──────────────────────────────────────────────────────────────

	private static function render_faq() {
		$total_items = TWTAEO_FAQ_Detector::total_items();
		$block       = TWTAEO_Scan_Pager::current_block( $total_items, TWTAEO_FAQ_Detector::SCAN_BLOCK );
		$results     = TWTAEO_FAQ_Detector::scan_all( $block );
		$summary     = TWTAEO_FAQ_Detector::get_summary( $results );
		$pager_url   = add_query_arg(
			array( 'page' => 'twt-aeo-schema-detector', 'tab' => 'faq' ),
			admin_url( 'admin.php' )
		);
		$duplicates  = TWTAEO_FAQ_Duplicates::open();
		if ( isset( $_GET['rescanned'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only queues a read-only check.
			TWTAEO_FAQ_Duplicates::sweep();
		}
		self::render_faq_duplicates( $duplicates );
		?>

		<section class="twt-aeo-section">
			<div class="twt-aeo-summary-grid">

				<div class="twt-aeo-summary-card">
					<div class="twt-aeo-summary-card__number"><?php echo esc_html( $summary['total_with_faq'] ); ?></div>
					<div class="twt-aeo-summary-card__label"><?php esc_html_e( 'Pages with FAQ Content', 'twt-aeo-ultimate' ); ?></div>
				</div>

				<div class="twt-aeo-summary-card <?php echo $summary['needs_schema'] > 0 ? 'twt-aeo-summary-card--alert' : 'twt-aeo-summary-card--good'; ?>">
					<div class="twt-aeo-summary-card__number"><?php echo esc_html( $summary['needs_schema'] ); ?></div>
					<div class="twt-aeo-summary-card__label"><?php esc_html_e( 'Missing FAQPage Schema', 'twt-aeo-ultimate' ); ?></div>
				</div>

				<div class="twt-aeo-summary-card twt-aeo-summary-card--good">
					<div class="twt-aeo-summary-card__number"><?php echo esc_html( $summary['has_schema'] ); ?></div>
					<div class="twt-aeo-summary-card__label"><?php esc_html_e( 'FAQPage Schema Present', 'twt-aeo-ultimate' ); ?></div>
				</div>

				<div class="twt-aeo-summary-card <?php echo $summary['out_of_date'] > 0 ? 'twt-aeo-summary-card--alert' : 'twt-aeo-summary-card--good'; ?>">
					<div class="twt-aeo-summary-card__number"><?php echo esc_html( $summary['out_of_date'] ); ?></div>
					<div class="twt-aeo-summary-card__label"><?php esc_html_e( 'FAQ Schema Out of Date', 'twt-aeo-ultimate' ); ?></div>
				</div>

			</div>
			<p style="margin:12px 0 0;font-size:13px;color:#646970;max-width:820px;">
				<?php esc_html_e( 'FAQ schema is a saved copy of the questions and answers on the page. When you save a page, FAQ schema this plugin generated is updated to match automatically. FAQ schema you edited by hand, or that was added before this check existed, is flagged here instead so your edits are never overwritten.', 'twt-aeo-ultimate' ); ?>
			</p>
		</section>

		<section class="twt-aeo-section">
			<h2 class="twt-aeo-section__title"><?php esc_html_e( 'Detection Methods', 'twt-aeo-ultimate' ); ?></h2>
			<div class="twt-aeo-card">
				<p class="twt-aeo-card__note"><?php esc_html_e( 'This detector looks for FAQ-style content using seven strategies, in order:', 'twt-aeo-ultimate' ); ?></p>
				<ul class="twt-aeo-checklist">
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'Gutenberg FAQ blocks (core, Rank Math, Yoast)', 'twt-aeo-ultimate' ); ?></li>
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'Details blocks: click-to-open questions (2+ required)', 'twt-aeo-ultimate' ); ?></li>
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'Accordion blocks (GenerateBlocks, Kadence, Stackable, Otter, and others)', 'twt-aeo-ultimate' ); ?></li>
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'Yoast FAQ block in post content', 'twt-aeo-ultimate' ); ?></li>
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'H3/H4 heading followed by paragraph — classic Q&A layout (2+ pairs required)', 'twt-aeo-ultimate' ); ?></li>
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'Question-word headings: What, How, Why, Can, Is, Are, Do, Does, Will, Should (2+ required)', 'twt-aeo-ultimate' ); ?></li>
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'Numbered Q&A paragraphs: Q1:, Q2:, Q: prefix pattern (2+ required)', 'twt-aeo-ultimate' ); ?></li>
				</ul>
			</div>
		</section>

		<?php $generate_nonce = wp_create_nonce( TWTAEO_FAQ_Detector::NONCE_GENERATE ); ?>
		<section class="twt-aeo-section">
			<div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:8px;">
				<h2 class="twt-aeo-section__title" style="margin:0;"><?php esc_html_e( 'Pages with FAQ Content', 'twt-aeo-ultimate' ); ?></h2>
				<?php if ( $summary['needs_schema'] > 0 ) : ?>
				<button type="button" id="twt-aeo-faq-gen-all"
					data-nonce="<?php echo esc_attr( $generate_nonce ); ?>"
					class="button button-primary">
					<?php
					printf(
						// translators: %d: number of pages missing this schema type.
						esc_html__( 'Generate All (%d missing)', 'twt-aeo-ultimate' ),
						absint( $summary['needs_schema'] )
					);
					?>
				</button>
				<span id="twt-aeo-faq-gen-all-status" style="font-size:13px;"></span>
				<?php endif; ?>
			</div>
			<?php if ( $summary['needs_schema'] > 0 ) : ?>
			<p style="margin:0 0 12px;font-size:13px;color:#646970;max-width:820px;">
				<?php esc_html_e( 'Generate All builds FAQPage schema from the Q&A content already detected on each page — free and instant, no AI calls, nothing is billed. Pages where the Q&A pairs cannot be extracted cleanly are skipped and keep their per-row button.', 'twt-aeo-ultimate' ); ?>
			</p>
			<?php endif; ?>

			<?php if ( empty( $results ) ) : ?>
				<div class="twt-aeo-card">
					<p class="twt-aeo-empty"><?php esc_html_e( 'No pages with FAQ-style content were detected. Once you add FAQ blocks, accordion sections, or Q&A-style headings to a page, it will appear here.', 'twt-aeo-ultimate' ); ?></p>
				</div>
			<?php else : ?>
			<?php TWTAEO_Scan_Pager::render( $block, $total_items, TWTAEO_FAQ_Detector::SCAN_BLOCK, $pager_url ); ?>
			<div class="twt-aeo-page-table-wrap">
				<table class="twt-aeo-page-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Page', 'twt-aeo-ultimate' ); ?></th>
							<th><?php esc_html_e( 'Detection Method', 'twt-aeo-ultimate' ); ?></th>
							<th><?php esc_html_e( 'Q&A Pairs', 'twt-aeo-ultimate' ); ?></th>
							<th><?php esc_html_e( 'FAQPage Schema', 'twt-aeo-ultimate' ); ?></th>
							<th><?php esc_html_e( 'Status', 'twt-aeo-ultimate' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'twt-aeo-ultimate' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $results as $item ) :
						$post    = $item['post'];
						$faq     = $item['faq_data'];
						$drift   = isset( $faq['drift'] ) ? $faq['drift'] : array( 'state' => 'none', 'origin' => '', 'added' => array(), 'removed' => array(), 'edited' => array() );
						$row_cls = ( $faq['needs_schema'] || ! empty( $faq['out_of_date'] ) || isset( $duplicates[ $post->ID ] ) ) ? 'twt-aeo-page-row--issues' : 'twt-aeo-page-row--ok';
						$method_labels = array(
							'block'             => 'FAQ Block',
							'accordion'         => 'Accordion Block',
							'yoast-faq-block'   => 'Yoast FAQ Block',
							'details'           => 'Details Blocks',
							'heading-qa'        => 'Heading Q&A',
							'question-headings' => 'Question Headings',
							'numbered-qa'       => 'Numbered Q&A',
						);
						$method_label = $method_labels[ $faq['method'] ] ?? $faq['method'];
						if ( '' === $method_label ) {
							$method_label = __( 'None found', 'twt-aeo-ultimate' );
						}
					?>
						<tr class="twt-aeo-page-row <?php echo esc_attr( $row_cls ); ?>">
							<td class="twt-aeo-page-row__title">
								<a href="<?php echo esc_url( get_edit_post_link( $post->ID ) ); ?>"><?php echo esc_html( get_the_title( $post ) ); ?></a>
								<span class="twt-aeo-page-row__type"><?php echo esc_html( $post->post_type ); ?></span>
							</td>
							<td><span class="twt-aeo-intent-pill"><?php echo esc_html( $method_label ); ?></span></td>
							<td>
								<?php if ( $faq['qa_count'] > 0 ) : ?>
									<span class="twt-aeo-badge twt-aeo-badge--page"><?php echo esc_html( $faq['qa_count'] ); ?></span>
								<?php else : ?>
									<span class="twt-aeo-muted">—</span>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( $faq['has_faq_schema'] ) : ?>
									<span class="twt-aeo-status-ok">✓ <?php esc_html_e( 'Present', 'twt-aeo-ultimate' ); ?></span>
								<?php else : ?>
									<span class="twt-aeo-tag twt-aeo-tag--missing"><?php esc_html_e( 'Missing', 'twt-aeo-ultimate' ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( isset( $duplicates[ $post->ID ] ) ) : ?>
									<div class="twt-aeo-faq-dup-tag" data-post-id="<?php echo esc_attr( $post->ID ); ?>" style="margin-bottom:4px;"><span class="twt-aeo-badge twt-aeo-badge--warn"><?php esc_html_e( 'Duplicate FAQ schema', 'twt-aeo-ultimate' ); ?></span></div>
								<?php endif; ?>
								<?php if ( 'orphaned' === $drift['state'] ) : ?>
									<span class="twt-aeo-badge twt-aeo-badge--warn"><?php esc_html_e( 'FAQ section removed', 'twt-aeo-ultimate' ); ?></span>
									<div style="font-size:12px;color:#646970;margin-top:4px;max-width:320px;"><?php esc_html_e( 'The page no longer shows questions and answers, but its FAQ schema still does. Google requires FAQ content to be visible on the page: remove the schema, or add the FAQ back.', 'twt-aeo-ultimate' ); ?></div>
								<?php elseif ( 'changed' === $drift['state'] ) : ?>
									<span class="twt-aeo-badge twt-aeo-badge--warn"><?php esc_html_e( 'Out of date', 'twt-aeo-ultimate' ); ?></span>
									<div style="font-size:12px;color:#646970;margin-top:4px;max-width:320px;">
										<?php
										$parts = array();
										if ( $drift['added'] ) {
											/* translators: %d: number of questions. */
											$parts[] = sprintf( _n( '%d question added on the page', '%d questions added on the page', count( $drift['added'] ), 'twt-aeo-ultimate' ), count( $drift['added'] ) );
										}
										if ( $drift['removed'] ) {
											/* translators: %d: number of questions. */
											$parts[] = sprintf( _n( '%d question no longer on the page', '%d questions no longer on the page', count( $drift['removed'] ), 'twt-aeo-ultimate' ), count( $drift['removed'] ) );
										}
										if ( $drift['edited'] ) {
											/* translators: %d: number of answers. */
											$parts[] = sprintf( _n( '%d answer reworded', '%d answers reworded', count( $drift['edited'] ), 'twt-aeo-ultimate' ), count( $drift['edited'] ) );
										}
										echo esc_html( implode( '; ', $parts ) );
										if ( 'edited' === $drift['origin'] ) {
											echo '<br>' . esc_html__( 'The schema was edited by hand, so it was not updated automatically.', 'twt-aeo-ultimate' );
										}
										?>
										<?php if ( $drift['removed'] ) : ?>
										<details style="margin-top:4px;"><summary><?php esc_html_e( 'Questions no longer on the page', 'twt-aeo-ultimate' ); ?></summary>
											<ul style="margin:4px 0 0 16px;list-style:disc;">
												<?php foreach ( array_slice( $drift['removed'], 0, 10 ) as $q ) : ?>
													<li><?php echo esc_html( $q ); ?></li>
												<?php endforeach; ?>
											</ul>
										</details>
										<?php endif; ?>
									</div>
								<?php elseif ( $faq['needs_schema'] ) : ?>
									<span class="twt-aeo-badge twt-aeo-badge--warn"><?php esc_html_e( 'Add FAQPage schema', 'twt-aeo-ultimate' ); ?></span>
								<?php elseif ( ! isset( $duplicates[ $post->ID ] ) ) : ?>
									<span class="twt-aeo-badge" style="background:rgba(22,163,74,.1);color:#16a34a;"><?php esc_html_e( 'Good', 'twt-aeo-ultimate' ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<a href="<?php echo esc_url( get_permalink( $post->ID ) ); ?>" target="_blank" class="twt-aeo-link"><?php esc_html_e( 'View', 'twt-aeo-ultimate' ); ?></a>
								·
								<a href="<?php echo esc_url( get_edit_post_link( $post->ID ) ); ?>" class="twt-aeo-link"><?php esc_html_e( 'Edit', 'twt-aeo-ultimate' ); ?></a>
								<?php if ( $faq['needs_schema'] ) : ?>
								·
								<button type="button" class="twt-aeo-link twt-aeo-faq-gen-one"
									data-post-id="<?php echo esc_attr( $post->ID ); ?>"
									data-nonce="<?php echo esc_attr( $generate_nonce ); ?>"
									style="background:none;border:none;cursor:pointer;padding:0;">
									<?php esc_html_e( 'Add FAQ Schema', 'twt-aeo-ultimate' ); ?>
								</button>
								<span class="twt-aeo-faq-gen-one-result" data-post-id="<?php echo esc_attr( $post->ID ); ?>"></span>
								<?php elseif ( 'changed' === $drift['state'] ) : ?>
								·
								<button type="button" class="twt-aeo-link twt-aeo-faq-update"
									data-post-id="<?php echo esc_attr( $post->ID ); ?>"
									data-nonce="<?php echo esc_attr( $generate_nonce ); ?>"
									data-edited="<?php echo 'edited' === $drift['origin'] ? '1' : '0'; ?>"
									style="background:none;border:none;cursor:pointer;padding:0;">
									<?php esc_html_e( 'Update from page', 'twt-aeo-ultimate' ); ?>
								</button>
								<span class="twt-aeo-faq-drift-result" data-post-id="<?php echo esc_attr( $post->ID ); ?>"></span>
								<?php elseif ( 'orphaned' === $drift['state'] ) : ?>
								·
								<button type="button" class="twt-aeo-link twt-aeo-faq-remove"
									data-post-id="<?php echo esc_attr( $post->ID ); ?>"
									data-nonce="<?php echo esc_attr( $generate_nonce ); ?>"
									style="background:none;border:none;cursor:pointer;padding:0;color:#dc2626;">
									<?php esc_html_e( 'Remove FAQ schema', 'twt-aeo-ultimate' ); ?>
								</button>
								<span class="twt-aeo-faq-drift-result" data-post-id="<?php echo esc_attr( $post->ID ); ?>"></span>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php endif; ?>
			<?php TWTAEO_Scan_Pager::render( $block, $total_items, TWTAEO_FAQ_Detector::SCAN_BLOCK, $pager_url ); ?>
		</section>

		<?php if ( $summary['needs_schema'] > 0 ) : ?>
		<section class="twt-aeo-section">
			<h2 class="twt-aeo-section__title"><?php esc_html_e( 'How to Add FAQPage Schema', 'twt-aeo-ultimate' ); ?></h2>
			<div class="twt-aeo-card">
				<p class="twt-aeo-card__note"><?php esc_html_e( 'FAQPage schema tells AI systems and search engines that this page directly answers questions.', 'twt-aeo-ultimate' ); ?></p>
				<ul class="twt-aeo-checklist">
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'Click "Add FAQ Schema" on a page above, or "Generate All" to do every page at once. AEO Ultimate builds the schema from the questions and answers already on the page: free, no AI calls.', 'twt-aeo-ultimate' ); ?></li>
					<?php if ( defined( 'RANK_MATH_VERSION' ) ) : ?>
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'Already using the Rank Math FAQ block on a page? It writes its own FAQPage schema, so leave that page to Rank Math and use the Conflicts tab to keep one version.', 'twt-aeo-ultimate' ); ?></li>
					<?php elseif ( defined( 'WPSEO_VERSION' ) ) : ?>
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'Already using the Yoast FAQ block on a page? It writes its own FAQPage schema, so leave that page to Yoast and use the Conflicts tab to keep one version.', 'twt-aeo-ultimate' ); ?></li>
					<?php elseif ( defined( 'SASWP_VERSION' ) ) : ?>
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'Already added a FAQPage schema type in Schema & Structured Data for WP & AMP? Leave that page to it and use the Conflicts tab to keep one version.', 'twt-aeo-ultimate' ); ?></li>
					<?php endif; ?>
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'When you edit a page later, schema AEO Ultimate generated is updated to match. Schema you edited by hand is flagged here instead, so your edits are never overwritten.', 'twt-aeo-ultimate' ); ?></li>
				</ul>
			</div>
		</section>
		<?php endif; ?>

		<?php
		ob_start();
		?>
		(function($){
			var ajaxurl = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;

			// After a save, show the row as done without waiting for a reload.
			function markFaqRowDone( postId ) {
				var $row = $('.twt-aeo-faq-gen-one[data-post-id="' + postId + '"]').closest('tr');
				var $tds = $row.children('td');
				$tds.eq(3).html('<span class="twt-aeo-status-ok">✓ <?php echo esc_js( __( 'Present', 'twt-aeo-ultimate' ) ); ?></span>');
				$tds.eq(4).html('<span class="twt-aeo-badge" style="background:rgba(22,163,74,.1);color:#16a34a;"><?php echo esc_js( __( 'Good', 'twt-aeo-ultimate' ) ); ?></span>');
				$row.removeClass('twt-aeo-page-row--issues').addClass('twt-aeo-page-row--ok');
			}

			function warnIfDuplicate( r, result ) {
				if ( r.data.duplicate ) {
					$('<div style="color:#b91c1c;max-width:320px;"></div>').text(<?php echo wp_json_encode( __( 'This page already had FAQ schema from somewhere else, so it now has two. Reload to see where.', 'twt-aeo-ultimate' ) ); ?>).appendTo( result );
				}
			}

			$('#twt-aeo-faq-gen-all').on('click', function(){
				var btn    = $(this);
				var nonce  = btn.data('nonce');
				var status = $('#twt-aeo-faq-gen-all-status');

				// Collect post IDs for all rows that still need schema.
				var ids = [];
				$('.twt-aeo-faq-gen-one').each(function(){
					ids.push( $(this).data('post-id') );
				});

				if ( ! ids.length ) {
					status.css('color','#16a34a').text('<?php echo esc_js( __( 'Nothing to generate.', 'twt-aeo-ultimate' ) ); ?>');
					return;
				}

				btn.prop('disabled', true);
				var done = 0, skipped = 0, total = ids.length;

				function processNext() {
					if ( ! ids.length ) {
						btn.prop('disabled', false);
						status.css('color','#16a34a').text(
							'<?php echo esc_js( __( 'Done', 'twt-aeo-ultimate' ) ); ?> — ' +
							done + ' <?php echo esc_js( __( 'saved', 'twt-aeo-ultimate' ) ); ?>' +
							( skipped ? ', ' + skipped + ' <?php echo esc_js( __( 'skipped', 'twt-aeo-ultimate' ) ); ?>' : '' )
						);
						return;
					}

					var postId = ids.shift();
					status.css('color','').text(
						'<?php echo esc_js( __( 'Processing', 'twt-aeo-ultimate' ) ); ?> ' +
						( total - ids.length ) + ' / ' + total + '…'
					);

					$.post( ajaxurl, {
						action:  'twtaeo_faq_generate_batch',
						nonce:   nonce,
						post_id: postId
					}, function(r){
						if ( r.success && ! r.data.skipped ) {
							done++;
							var rowBtn    = $('.twt-aeo-faq-gen-one[data-post-id="' + postId + '"]');
							var rowResult = $('.twt-aeo-faq-gen-one-result[data-post-id="' + postId + '"]');
							rowBtn.text('<?php echo esc_js( __( 'Regenerate', 'twt-aeo-ultimate' ) ); ?>');
							rowResult.css('color','#16a34a').text(' ✓ ' + r.data.qa_count + ' Q&A saved');
							markFaqRowDone( postId );
						} else {
							skipped++;
						}
						processNext();
					}).fail(function(){
						skipped++;
						processNext();
					});
				}

				processNext();
			});

			$(document).on('click', '.twt-aeo-faq-gen-one', function(){
				var btn    = $(this);
				var postId = btn.data('post-id');
				var nonce  = btn.data('nonce');
				var result = $('.twt-aeo-faq-gen-one-result[data-post-id="' + postId + '"]');
				btn.prop('disabled', true).text('<?php echo esc_js( __( 'Saving…', 'twt-aeo-ultimate' ) ); ?>');
				result.text('').removeAttr('style');
				$.post(ajaxurl, { action: 'twtaeo_faq_generate_one', nonce: nonce, post_id: postId }, function(r){
					if (r.success) {
						btn.prop('disabled', false).text('<?php echo esc_js( __( 'Regenerate', 'twt-aeo-ultimate' ) ); ?>');
						result.css('color','#16a34a').text(' ✓ ' + r.data.qa_count + ' Q&A saved');
						markFaqRowDone( postId );
						warnIfDuplicate( r, result );
					} else {
						btn.prop('disabled', false).text('<?php echo esc_js( __( 'Add FAQ Schema', 'twt-aeo-ultimate' ) ); ?>');
						result.css('color','#dc2626').text(' ✗ ' + (r.data.message || 'Error'));
					}
				}).fail(function(){
					btn.prop('disabled', false).text('<?php echo esc_js( __( 'Add FAQ Schema', 'twt-aeo-ultimate' ) ); ?>');
					result.css('color','#dc2626').text(' ✗ Request failed');
				});
			});

			$(document).on('click', '.twt-aeo-faq-update', function(){
				var btn    = $(this);
				var postId = btn.data('post-id');
				var result = $('.twt-aeo-faq-drift-result[data-post-id="' + postId + '"]');
				if ( String(btn.data('edited')) === '1' && ! window.confirm(<?php echo wp_json_encode( __( 'This FAQ schema was edited by hand. Updating it from the page replaces your edits. Continue?', 'twt-aeo-ultimate' ) ); ?>) ) {
					return;
				}
				btn.prop('disabled', true);
				result.text('').removeAttr('style');
				$.post(ajaxurl, { action: 'twtaeo_faq_generate_one', nonce: btn.data('nonce'), post_id: postId }, function(r){
					if (r.success) {
						btn.remove();
						result.css('color','#16a34a').text(' ✓ ' + r.data.qa_count + ' ' + <?php echo wp_json_encode( __( 'Q&A updated from the page', 'twt-aeo-ultimate' ) ); ?>);
						warnIfDuplicate( r, result );
					} else {
						btn.prop('disabled', false);
						result.css('color','#dc2626').text(' ✗ ' + (r.data.message || 'Error'));
					}
				}).fail(function(){
					btn.prop('disabled', false);
					result.css('color','#dc2626').text(' ✗ Request failed');
				});
			});

			$(document).on('click', '.twt-aeo-faq-dup-btn', function(){
				var btn    = $(this);
				var row    = btn.closest('.twt-aeo-faq-dup');
				var id     = row.data('post-id');
				var out    = row.find('.twt-aeo-faq-dup__result');
				var act    = btn.data('do');
				var nonce  = $('#twt-aeo-faq-dups').data('nonce');
				if ( act === 'remove' && ! window.confirm(<?php echo wp_json_encode( __( 'Remove the FAQ schema AEO Ultimate saved for this page? The questions on the page and the other FAQ schema stay as they are.', 'twt-aeo-ultimate' ) ); ?>) ) {
					return;
				}
				function failed( text ) {
					row.find('button').prop('disabled', false);
					out.css('color','#b91c1c').text( text || <?php echo wp_json_encode( __( 'That did not work. Try again.', 'twt-aeo-ultimate' ) ); ?> );
				}
				// Take the page off the list, and the marks off the menu with the last one.
				function settled( text ) {
					row.find('button').remove();
					row.removeClass('twt-aeo-faq-dup');
					out.css('color','#15803d').text( '✓ ' + text );
					$('.twt-aeo-faq-dup-tag[data-post-id="' + id + '"]').remove();
					if ( ! $('.twt-aeo-faq-dup').length ) {
						$('.twt-aeo-faq-mark').remove();
					}
				}
				function check() {
					$.post(ajaxurl, { action: 'twtaeo_faq_dup_check', nonce: nonce, post_id: id }, function(r){
						if ( ! r.success ) { failed( r.data && r.data.message ); }
						else if ( r.data.open ) { failed( r.data.message ); }
						else { settled( r.data.message ); }
					}).fail(function(){ failed(); });
				}
				row.find('button').prop('disabled', true);
				out.removeAttr('style').text(<?php echo wp_json_encode( __( 'Checking…', 'twt-aeo-ultimate' ) ); ?>);
				if ( act === 'check' ) { check(); return; }
				$.post(ajaxurl, { action: act === 'remove' ? 'twtaeo_faq_remove_schema' : 'twtaeo_faq_dup_ignore', nonce: nonce, post_id: id }, function(r){
					if ( ! r.success ) { failed( r.data && r.data.message ); }
					else if ( act === 'remove' ) { check(); }
					else { settled(<?php echo wp_json_encode( __( 'Ignored until this page\'s FAQ schema changes.', 'twt-aeo-ultimate' ) ); ?>); }
				}).fail(function(){ failed(); });
			});

			$(document).on('click', '.twt-aeo-faq-remove', function(){
				var btn    = $(this);
				var postId = btn.data('post-id');
				var result = $('.twt-aeo-faq-drift-result[data-post-id="' + postId + '"]');
				if ( ! window.confirm(<?php echo wp_json_encode( __( 'Remove the FAQ schema from this page? Only FAQ schema saved by AEO Ultimate is removed.', 'twt-aeo-ultimate' ) ); ?>) ) {
					return;
				}
				btn.prop('disabled', true);
				$.post(ajaxurl, { action: 'twtaeo_faq_remove_schema', nonce: btn.data('nonce'), post_id: postId }, function(r){
					if (r.success) {
						btn.remove();
						result.css('color','#16a34a').text(' ✓ ' + <?php echo wp_json_encode( __( 'FAQ schema removed', 'twt-aeo-ultimate' ) ); ?>);
					} else {
						btn.prop('disabled', false);
						result.css('color','#dc2626').text(' ✗ ' + (r.data.message || 'Error'));
					}
				}).fail(function(){
					btn.prop('disabled', false);
					result.css('color','#dc2626').text(' ✗ Request failed');
				});
			});
		})(jQuery);
		<?php
		$js = ob_get_clean();
		wp_add_inline_script( 'twt-aeo-admin', $js );
	}

	/**
	 * The pages behind the exclamation mark in the menu, with what to do.
	 *
	 * @param array $duplicates From TWTAEO_FAQ_Duplicates::open().
	 */
	private static function render_faq_duplicates( array $duplicates ) {
		if ( ! $duplicates ) {
			return;
		}
		$shown = array_slice( $duplicates, 0, 50, true );
		_prime_post_caches( array_keys( $shown ), false, true );
		?>
		<section class="twt-aeo-section" id="twt-aeo-faq-dups" data-nonce="<?php echo esc_attr( wp_create_nonce( TWTAEO_FAQ_Detector::NONCE_GENERATE ) ); ?>">
			<div class="twt-aeo-card" style="border-left:4px solid #dc2626;">
				<h2 style="margin:0 0 6px;font-size:16px;">
					<span class="dashicons dashicons-warning" style="color:#dc2626;" aria-hidden="true"></span>
					<?php
					/* translators: %d: number of pages. */
					echo esc_html( sprintf( _n( '%d page may have duplicate FAQ schema', '%d pages may have duplicate FAQ schema', count( $duplicates ), 'twt-aeo-ultimate' ), count( $duplicates ) ) );
					?>
				</h2>
				<p style="margin:0 0 4px;max-width:820px;"><?php esc_html_e( 'Google expects one FAQPage schema per page. Keep the one that matches the questions on the page, and remove the others where they were added.', 'twt-aeo-ultimate' ); ?></p>
				<?php foreach ( $shown as $id => $dup ) : ?>
				<div class="twt-aeo-faq-dup" data-post-id="<?php echo esc_attr( $id ); ?>" style="padding:12px 0;border-top:1px solid #e5e7eb;margin-top:12px;">
					<strong><?php echo esc_html( get_the_title( $id ) ); ?></strong>
					<div style="margin:4px 0 8px;">
						<?php
						echo esc_html(
							$dup['confirmed']
								/* translators: 1: number of copies, 2: list of places the schema comes from. */
								? sprintf( __( '%1$d on the live page, from: %2$s.', 'twt-aeo-ultimate' ), array_sum( $dup['sources'] ), implode( '; ', TWTAEO_FAQ_Duplicates::describe( $dup['sources'] ) ) )
								/* translators: 1: number of copies, 2: list of places the schema comes from. */
								: sprintf( __( '%1$d saved, from: %2$s. The live page has not been checked yet.', 'twt-aeo-ultimate' ), array_sum( $dup['sources'] ), implode( '; ', TWTAEO_FAQ_Duplicates::describe( $dup['sources'] ) ) )
						);
						?>
					</div>
					<a class="button button-small" href="<?php echo esc_url( (string) get_edit_post_link( $id ) ); ?>"><?php esc_html_e( 'Edit page', 'twt-aeo-ultimate' ); ?></a>
					<?php if ( isset( $dup['sources']['aeo'] ) ) : ?>
					<button type="button" class="button button-small twt-aeo-faq-dup-btn" data-do="remove"><?php esc_html_e( 'Remove AEO Ultimate\'s copy', 'twt-aeo-ultimate' ); ?></button>
					<?php endif; ?>
					<button type="button" class="button button-small twt-aeo-faq-dup-btn" data-do="check"><?php esc_html_e( 'Check again', 'twt-aeo-ultimate' ); ?></button>
					<button type="button" class="button button-small twt-aeo-faq-dup-btn" data-do="ignore"><?php esc_html_e( 'Ignore', 'twt-aeo-ultimate' ); ?></button>
					<span class="twt-aeo-faq-dup__result" role="status" style="margin-left:6px;"></span>
				</div>
				<?php endforeach; ?>
			</div>
		</section>
		<?php
	}

	// ── Service tab ──────────────────────────────────────────────────────────

	private static function render_service( $base_url ) {
		$include_posts = isset( $_GET['include_posts'] ) && '1' === sanitize_key( wp_unslash( $_GET['include_posts'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$total_items   = TWTAEO_Service_Detector::total_items( $include_posts );
		$block         = TWTAEO_Scan_Pager::current_block( $total_items, TWTAEO_Service_Detector::SCAN_BLOCK );
		$results       = TWTAEO_Service_Detector::scan_all( $include_posts, $block );
		$summary       = TWTAEO_Service_Detector::get_summary( $include_posts, $results );

		$tab_url     = add_query_arg( 'tab', 'service', $base_url );
		$pager_url   = $include_posts ? add_query_arg( 'include_posts', '1', $tab_url ) : $tab_url;
		$toggle_url  = $include_posts ? $tab_url : add_query_arg( 'include_posts', '1', $tab_url );
		$toggle_text = $include_posts
			? __( 'Showing Pages + Posts — Show Pages Only', 'twt-aeo-ultimate' )
			: __( 'Show Blog Posts Too', 'twt-aeo-ultimate' );
		?>

		<section class="twt-aeo-section">
			<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
				<p class="twt-aeo-header__sub" style="margin:0;">
					<?php
				printf(
					// translators: %1$d: count of pages/posts. %2$s: 'pages' or 'pages/posts'. %3$d: count missing schema.
					esc_html__( '%1$d %2$s with service content — %3$d missing Service schema', 'twt-aeo-ultimate' ),
					absint( $summary['total_with_service'] ),
					$include_posts ? esc_html__( 'pages/posts', 'twt-aeo-ultimate' ) : esc_html__( 'pages', 'twt-aeo-ultimate' ),
					absint( $summary['needs_schema'] )
				); ?>
				</p>
				<a href="<?php echo esc_url( $toggle_url ); ?>" class="button <?php echo $include_posts ? 'button-primary' : ''; ?>">
					<?php echo esc_html( $toggle_text ); ?>
				</a>
			</div>
			<div class="twt-aeo-summary-grid">

				<div class="twt-aeo-summary-card">
					<div class="twt-aeo-summary-card__number"><?php echo esc_html( $summary['total_with_service'] ); ?></div>
					<div class="twt-aeo-summary-card__label"><?php esc_html_e( 'Pages with Service Content', 'twt-aeo-ultimate' ); ?></div>
				</div>

				<div class="twt-aeo-summary-card <?php echo $summary['needs_schema'] > 0 ? 'twt-aeo-summary-card--alert' : 'twt-aeo-summary-card--good'; ?>">
					<div class="twt-aeo-summary-card__number"><?php echo esc_html( $summary['needs_schema'] ); ?></div>
					<div class="twt-aeo-summary-card__label"><?php esc_html_e( 'Missing Service Schema', 'twt-aeo-ultimate' ); ?></div>
				</div>

				<div class="twt-aeo-summary-card twt-aeo-summary-card--good">
					<div class="twt-aeo-summary-card__number"><?php echo esc_html( $summary['has_schema'] ); ?></div>
					<div class="twt-aeo-summary-card__label"><?php esc_html_e( 'Service Schema Present', 'twt-aeo-ultimate' ); ?></div>
				</div>

			</div>
		</section>

		<section class="twt-aeo-section">
			<h2 class="twt-aeo-section__title"><?php esc_html_e( 'Detection Methods', 'twt-aeo-ultimate' ); ?></h2>
			<div class="twt-aeo-card">
				<p class="twt-aeo-card__note"><?php esc_html_e( 'This detector identifies service-oriented content using four strategies, in order:', 'twt-aeo-ultimate' ); ?></p>
				<ul class="twt-aeo-checklist">
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'Page intent classifier — pages classified as Service Page or Product-Service Page', 'twt-aeo-ultimate' ); ?></li>
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'URL slug — contains service, repair, install, maintenance, consulting', 'twt-aeo-ultimate' ); ?></li>
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'Content keywords — service-related terms in headings and first 300 words (3+ required)', 'twt-aeo-ultimate' ); ?></li>
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'WooCommerce products — only products whose title, slug, or content contains service keywords (not all products)', 'twt-aeo-ultimate' ); ?></li>
				</ul>
			</div>
		</section>

		<section class="twt-aeo-section">
			<div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:8px;">
				<h2 class="twt-aeo-section__title" style="margin:0;">
					<?php echo $include_posts
						? esc_html__( 'Pages & Posts with Service Content', 'twt-aeo-ultimate' )
						: esc_html__( 'Pages with Service Content', 'twt-aeo-ultimate' );
					?>
				</h2>
				<?php if ( $summary['needs_schema'] > 0 ) : ?>
				<button type="button" id="twt-aeo-service-gen-all" class="button button-primary">
					<?php
					printf(
						// translators: %d: number of pages missing this schema type.
						esc_html__( 'Generate All (%d missing)', 'twt-aeo-ultimate' ),
						absint( $summary['needs_schema'] )
					);
					?>
				</button>
				<span id="twt-aeo-service-gen-all-status" style="font-size:13px;"></span>
				<?php endif; ?>
			</div>
			<?php if ( $summary['needs_schema'] > 0 ) : ?>
			<p style="margin:0 0 12px;font-size:13px;color:#646970;max-width:820px;">
				<?php esc_html_e( 'Generate All auto-fills each page\'s Service schema from its own title and content plus your business info — free and instant, no AI calls, nothing is billed. You can open any page\'s "Edit Schema" afterwards to refine the wording.', 'twt-aeo-ultimate' ); ?>
			</p>
			<?php endif; ?>

			<?php if ( empty( $results ) ) : ?>
				<div class="twt-aeo-card">
					<p class="twt-aeo-empty"><?php esc_html_e( 'No pages with service content were detected. Pages with service-related slugs, keywords, or intent classification will appear here.', 'twt-aeo-ultimate' ); ?></p>
				</div>
			<?php else : ?>
			<?php TWTAEO_Scan_Pager::render( $block, $total_items, TWTAEO_Service_Detector::SCAN_BLOCK, $pager_url ); ?>
			<div class="twt-aeo-page-table-wrap">
				<table class="twt-aeo-page-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Page', 'twt-aeo-ultimate' ); ?></th>
							<th><?php esc_html_e( 'Detection Method', 'twt-aeo-ultimate' ); ?></th>
							<th><?php esc_html_e( 'Keyword Hits', 'twt-aeo-ultimate' ); ?></th>
							<th><?php esc_html_e( 'Service Schema', 'twt-aeo-ultimate' ); ?></th>
							<th><?php esc_html_e( 'Status', 'twt-aeo-ultimate' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'twt-aeo-ultimate' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $results as $item ) :
						$post        = $item['post'];
						$service     = $item['service_data'];
						$row_cls     = $service['needs_schema'] ? 'twt-aeo-page-row--issues' : 'twt-aeo-page-row--ok';
						$has_written = (bool) get_post_meta( $post->ID, TWTAEO_Service_Schema_Writer::META_KEY, true );
						$method_labels = array(
							'intent'      => 'Page Intent',
							'slug'        => 'URL Slug',
							'keywords'    => 'Content Keywords',
							'woocommerce' => 'WooCommerce Product',
						);
						$method_label = $method_labels[ $service['method'] ] ?? $service['method'];
					?>
						<tr class="twt-aeo-page-row <?php echo esc_attr( $row_cls ); ?>" id="twt-aeo-row-<?php echo esc_attr( $post->ID ); ?>">
							<td class="twt-aeo-page-row__title">
								<a href="<?php echo esc_url( get_edit_post_link( $post->ID ) ); ?>"><?php echo esc_html( get_the_title( $post ) ); ?></a>
								<span class="twt-aeo-page-row__type"><?php echo esc_html( $post->post_type ); ?></span>
								<?php if ( $has_written ) : ?>
									<span class="twt-aeo-badge" style="background:rgba(99,102,241,.1);color:#6366f1;margin-left:4px;"><?php esc_html_e( 'TWT Schema', 'twt-aeo-ultimate' ); ?></span>
								<?php endif; ?>
							</td>
							<td><span class="twt-aeo-intent-pill"><?php echo esc_html( $method_label ); ?></span></td>
							<td>
								<?php if ( $service['keyword_hits'] > 0 ) : ?>
									<span class="twt-aeo-badge twt-aeo-badge--page"><?php echo esc_html( $service['keyword_hits'] ); ?></span>
								<?php else : ?>
									<span class="twt-aeo-muted">—</span>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( $service['has_service_schema'] ) : ?>
									<span class="twt-aeo-status-ok">✓ <?php esc_html_e( 'Present', 'twt-aeo-ultimate' ); ?></span>
								<?php else : ?>
									<span class="twt-aeo-tag twt-aeo-tag--missing"><?php esc_html_e( 'Missing', 'twt-aeo-ultimate' ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( $service['needs_schema'] ) : ?>
									<span class="twt-aeo-badge twt-aeo-badge--warn"><?php esc_html_e( 'Add Service schema', 'twt-aeo-ultimate' ); ?></span>
								<?php else : ?>
									<span class="twt-aeo-badge" style="background:rgba(22,163,74,.1);color:#16a34a;"><?php esc_html_e( 'Good', 'twt-aeo-ultimate' ); ?></span>
								<?php endif; ?>
							</td>
							<td style="white-space:nowrap;">
								<a href="<?php echo esc_url( get_permalink( $post->ID ) ); ?>" target="_blank" class="twt-aeo-link"><?php esc_html_e( 'View', 'twt-aeo-ultimate' ); ?></a>
								·
								<a href="<?php echo esc_url( get_edit_post_link( $post->ID ) ); ?>" class="twt-aeo-link"><?php esc_html_e( 'Edit', 'twt-aeo-ultimate' ); ?></a>
								·
								<button type="button" class="button button-small twt-aeo-generate-schema"
									data-post-id="<?php echo esc_attr( $post->ID ); ?>"
									data-post-title="<?php echo esc_attr( get_the_title( $post ) ); ?>"
									data-needs-schema="<?php echo $service['needs_schema'] ? '1' : '0'; ?>">
									<?php echo $has_written ? esc_html__( 'Edit Schema', 'twt-aeo-ultimate' ) : esc_html__( 'Generate Schema', 'twt-aeo-ultimate' ); ?>
								</button>
								<?php if ( $has_written ) : ?>
								<button type="button" class="button button-small twt-aeo-delete-schema"
									data-post-id="<?php echo esc_attr( $post->ID ); ?>"
									style="margin-left:4px;color:#b32d2e;">
									<?php esc_html_e( 'Remove', 'twt-aeo-ultimate' ); ?>
								</button>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php endif; ?>
			<?php TWTAEO_Scan_Pager::render( $block, $total_items, TWTAEO_Service_Detector::SCAN_BLOCK, $pager_url ); ?>
		</section>

		<!-- Service Schema Modal -->
		<div id="twt-aeo-schema-modal" title="<?php esc_attr_e( 'Generate Service Schema', 'twt-aeo-ultimate' ); ?>" style="display:none;">
			<p style="margin-top:0;color:#646970;font-size:13px;">
				<?php esc_html_e( 'Fill in the fields below. The schema will be output as JSON-LD on the frontend and will not conflict with your SEO plugin.', 'twt-aeo-ultimate' ); ?>
			</p>
			<input type="hidden" id="twt-aeo-modal-post-id" value="" />
			<table class="form-table" style="margin-top:0;">
				<tbody>
					<tr>
						<th scope="row"><label for="twt-aeo-field-name"><?php esc_html_e( 'Service Name', 'twt-aeo-ultimate' ); ?> <span style="color:red;">*</span></label></th>
						<td><input type="text" id="twt-aeo-field-name" class="regular-text" placeholder="<?php esc_attr_e( 'e.g. CNC Spindle Repair', 'twt-aeo-ultimate' ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="twt-aeo-field-description"><?php esc_html_e( 'Description', 'twt-aeo-ultimate' ); ?></label></th>
						<td><textarea id="twt-aeo-field-description" class="large-text" rows="3" placeholder="<?php esc_attr_e( 'Describe what this service offers...', 'twt-aeo-ultimate' ); ?>"></textarea></td>
					</tr>
					<tr>
						<th scope="row"><label for="twt-aeo-field-service-type"><?php esc_html_e( 'Service Type', 'twt-aeo-ultimate' ); ?></label></th>
						<td><input type="text" id="twt-aeo-field-service-type" class="regular-text" placeholder="<?php esc_attr_e( 'e.g. Repair, Installation, Consulting', 'twt-aeo-ultimate' ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="twt-aeo-field-area-served"><?php esc_html_e( 'Area Served', 'twt-aeo-ultimate' ); ?></label></th>
						<td><input type="text" id="twt-aeo-field-area-served" class="regular-text" placeholder="<?php esc_attr_e( 'e.g. Florida, United States', 'twt-aeo-ultimate' ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="twt-aeo-field-provider-name"><?php esc_html_e( 'Business Name', 'twt-aeo-ultimate' ); ?></label></th>
						<td><input type="text" id="twt-aeo-field-provider-name" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="twt-aeo-field-phone"><?php esc_html_e( 'Phone Number', 'twt-aeo-ultimate' ); ?></label></th>
						<td><input type="text" id="twt-aeo-field-phone" class="regular-text" placeholder="<?php esc_attr_e( 'e.g. +1-813-555-0100', 'twt-aeo-ultimate' ); ?>" /></td>
					</tr>
				</tbody>
			</table>
			<p id="twt-aeo-modal-message" style="display:none;padding:8px 12px;border-radius:4px;margin-top:12px;"></p>
		</div>

		<?php
		ob_start();
		?>
		jQuery(document).ready(function($) {
			var nonce = '<?php echo esc_js( wp_create_nonce( 'twtaeo_service_schema_nonce' ) ); ?>';

			// Bulk: one-click Service schema for every page still missing it.
			// Reuses the same auto-prefill endpoint the editor metabox uses.
			$('#twt-aeo-service-gen-all').on('click', function(){
				var btn    = $(this);
				var status = $('#twt-aeo-service-gen-all-status');

				var ids = [];
				$('.twt-aeo-generate-schema[data-needs-schema="1"]').each(function(){
					ids.push( $(this).data('post-id') );
				});

				if ( ! ids.length ) {
					status.css('color','#16a34a').text('<?php echo esc_js( __( 'Nothing to generate.', 'twt-aeo-ultimate' ) ); ?>');
					return;
				}

				btn.prop('disabled', true);
				var done = 0, failed = 0, total = ids.length;

				function processNext() {
					if ( ! ids.length ) {
						status.css('color','#16a34a').text(
							'<?php echo esc_js( __( 'Done', 'twt-aeo-ultimate' ) ); ?> — ' +
							done + ' <?php echo esc_js( __( 'saved', 'twt-aeo-ultimate' ) ); ?>' +
							( failed ? ', ' + failed + ' <?php echo esc_js( __( 'skipped', 'twt-aeo-ultimate' ) ); ?>' : '' ) +
							' — <?php echo esc_js( __( 'reloading…', 'twt-aeo-ultimate' ) ); ?>'
						);
						setTimeout(function(){ location.reload(); }, 1200);
						return;
					}

					var postId = ids.shift();
					status.css('color','').text(
						'<?php echo esc_js( __( 'Processing', 'twt-aeo-ultimate' ) ); ?> ' +
						( total - ids.length ) + ' / ' + total + '…'
					);

					$.post(ajaxurl, {
						action:  'twtaeo_service_generate_one',
						nonce:   nonce,
						post_id: postId
					}, function(r){
						if ( r.success ) { done++; } else { failed++; }
						processNext();
					}).fail(function(){
						failed++;
						processNext();
					});
				}

				processNext();
			});

			$('#twt-aeo-schema-modal').dialog({
				autoOpen:  false,
				modal:     true,
				width:     620,
				resizable: false,
				buttons: [
					{
						text: '<?php echo esc_js( __( 'Save Schema', 'twt-aeo-ultimate' ) ); ?>',
						'class': 'button button-primary',
						click: function() { saveSchema(); }
					},
					{
						text: '<?php echo esc_js( __( 'Cancel', 'twt-aeo-ultimate' ) ); ?>',
						'class': 'button',
						click: function() { $(this).dialog('close'); }
					}
				]
			});

			$(document).on('click', '.twt-aeo-generate-schema', function() {
				var postId    = $(this).data('post-id');
				var postTitle = $(this).data('post-title');
				$('#twt-aeo-modal-post-id').val(postId);
				$('#twt-aeo-modal-message').hide();
				$('#twt-aeo-field-name').val(postTitle);
				$('#twt-aeo-field-description, #twt-aeo-field-service-type, #twt-aeo-field-area-served, #twt-aeo-field-provider-name, #twt-aeo-field-phone').val('');
				$.post(ajaxurl, { action: 'twtaeo_get_service_prefill', nonce: nonce, post_id: postId }, function(response) {
					if (response.success) {
						var d = response.data;
						if (d.name)          $('#twt-aeo-field-name').val(d.name);
						if (d.description)   $('#twt-aeo-field-description').val(d.description);
						if (d.service_type)  $('#twt-aeo-field-service-type').val(d.service_type);
						if (d.area_served)   $('#twt-aeo-field-area-served').val(d.area_served);
						if (d.provider_name) $('#twt-aeo-field-provider-name').val(d.provider_name);
						if (d.phone)         $('#twt-aeo-field-phone').val(d.phone);
					}
				});
				$('#twt-aeo-schema-modal').dialog('option', 'title', '<?php echo esc_js( __( 'Generate Service Schema', 'twt-aeo-ultimate' ) ); ?>: ' + postTitle).dialog('open');
			});

			function saveSchema() {
				var postId = $('#twt-aeo-modal-post-id').val();
				var name   = $('#twt-aeo-field-name').val().trim();
				if (!name) { showMessage('<?php echo esc_js( __( 'Service Name is required.', 'twt-aeo-ultimate' ) ); ?>', 'error'); return; }
				$.post(ajaxurl, {
					action: 'twtaeo_save_service_schema', nonce: nonce, post_id: postId,
					name: name, description: $('#twt-aeo-field-description').val(),
					service_type: $('#twt-aeo-field-service-type').val(), area_served: $('#twt-aeo-field-area-served').val(),
					provider_name: $('#twt-aeo-field-provider-name').val(), phone: $('#twt-aeo-field-phone').val()
				}, function(response) {
					if (response.success) {
						showMessage('<?php echo esc_js( __( 'Schema saved. It will now appear on the frontend.', 'twt-aeo-ultimate' ) ); ?>', 'success');
						setTimeout(function() { $('#twt-aeo-schema-modal').dialog('close'); location.reload(); }, 1200);
					} else {
						showMessage(response.data || '<?php echo esc_js( __( 'Save failed. Please try again.', 'twt-aeo-ultimate' ) ); ?>', 'error');
					}
				});
			}

			$(document).on('click', '.twt-aeo-delete-schema', function() {
				if (!confirm('<?php echo esc_js( __( 'Remove the TWT-generated Service schema from this page?', 'twt-aeo-ultimate' ) ); ?>')) return;
				var postId = $(this).data('post-id');
				$.post(ajaxurl, { action: 'twtaeo_delete_service_schema', nonce: nonce, post_id: postId }, function(response) {
					if (response.success) location.reload();
				});
			});

			function showMessage(msg, type) {
				$('#twt-aeo-modal-message').text(msg)
					.css('background', type === 'success' ? '#ecfdf5' : '#fef2f2')
					.css('color', type === 'success' ? '#065f46' : '#991b1b')
					.css('border', '1px solid ' + (type === 'success' ? '#a7f3d0' : '#fecaca'))
					.show();
			}
		});
		<?php
		$js = ob_get_clean();
		wp_add_inline_script( 'twt-aeo-admin', $js );
	}

	// ── Contact tab ──────────────────────────────────────────────────────────

	private static function render_contact() {
		$total_items = TWTAEO_Contact_Detector::total_items();
		$block       = TWTAEO_Scan_Pager::current_block( $total_items, TWTAEO_Contact_Detector::SCAN_BLOCK );
		$results     = TWTAEO_Contact_Detector::scan_all( $block );
		$summary     = TWTAEO_Contact_Detector::get_summary( $results );
		$pager_url   = add_query_arg(
			array( 'page' => 'twt-aeo-schema-detector', 'tab' => 'contact' ),
			admin_url( 'admin.php' )
		);

		// Business profile defaults for the top panel (shared with Local Pack).
		$lp = class_exists( 'TWTAEO_Local_Pack' ) ? TWTAEO_Local_Pack::get_settings() : array();
		$bp = array(
			'name'           => $lp['business_name']  ?? get_bloginfo( 'name' ),
			'phone'          => $lp['phone']          ?? '',
			'email'          => $lp['email']          ?? get_bloginfo( 'admin_email' ),
			'street_address' => $lp['street_address'] ?? '',
			'city'           => $lp['city']           ?? '',
			'state'          => $lp['state']          ?? '',
			'zip'            => $lp['zip']             ?? '',
			'country'        => $lp['country']        ?? 'US',
		);
		?>

		<section class="twt-aeo-section">
			<div class="twt-aeo-summary-grid">

				<div class="twt-aeo-summary-card">
					<div class="twt-aeo-summary-card__number"><?php echo esc_html( $summary['total'] ); ?></div>
					<div class="twt-aeo-summary-card__label"><?php esc_html_e( 'Contact Pages', 'twt-aeo-ultimate' ); ?></div>
				</div>

				<div class="twt-aeo-summary-card <?php echo $summary['needs_work'] > 0 ? 'twt-aeo-summary-card--alert' : 'twt-aeo-summary-card--good'; ?>">
					<div class="twt-aeo-summary-card__number"><?php echo esc_html( $summary['needs_work'] ); ?></div>
					<div class="twt-aeo-summary-card__label"><?php esc_html_e( 'Need Attention', 'twt-aeo-ultimate' ); ?></div>
				</div>

				<div class="twt-aeo-summary-card twt-aeo-summary-card--good">
					<div class="twt-aeo-summary-card__number"><?php echo esc_html( $summary['complete'] ); ?></div>
					<div class="twt-aeo-summary-card__label"><?php esc_html_e( 'Complete', 'twt-aeo-ultimate' ); ?></div>
				</div>

			</div>
		</section>

		<section class="twt-aeo-section">
			<h2 class="twt-aeo-section__title"><?php esc_html_e( 'Your Business Info', 'twt-aeo-ultimate' ); ?></h2>
			<div class="twt-aeo-card">
				<p class="twt-aeo-card__note">
					<?php esc_html_e( 'Fill this in once. Use "Create from this info" on any contact page below to add complete Organization, PostalAddress, and ContactPoint schema instantly — no editor needed. Saving also updates your central Local Pack business profile.', 'twt-aeo-ultimate' ); ?>
				</p>
				<?php if ( $summary['needs_work'] > 0 ) : ?>
				<div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-top:10px;">
					<button type="button" id="twt-aeo-contact-create-all" class="button button-primary">
						<?php
						printf(
							// translators: %d: number of contact pages needing schema work.
							esc_html__( 'Create for All (%d need attention)', 'twt-aeo-ultimate' ),
							absint( $summary['needs_work'] )
						);
						?>
					</button>
					<span id="twt-aeo-contact-create-all-status" style="font-size:13px;"></span>
				</div>
				<p style="margin:8px 0 0;font-size:13px;color:#646970;max-width:820px;">
					<?php esc_html_e( 'Applies the business info above to every contact page that still needs attention — free and instant, no AI calls, nothing is billed.', 'twt-aeo-ultimate' ); ?>
				</p>
				<?php endif; ?>
				<table class="form-table" style="margin-top:8px;">
					<tbody>
						<tr>
							<th scope="row"><label for="twt-aeo-bp-name"><?php esc_html_e( 'Business Name', 'twt-aeo-ultimate' ); ?> <span style="color:red;">*</span></label></th>
							<td><input type="text" id="twt-aeo-bp-name" class="regular-text" value="<?php echo esc_attr( $bp['name'] ); ?>" /></td>
						</tr>
						<tr>
							<th scope="row"><label for="twt-aeo-bp-business-type"><?php esc_html_e( 'Entity Type', 'twt-aeo-ultimate' ); ?></label></th>
							<td>
								<select id="twt-aeo-bp-business-type" class="regular-text">
									<option value="Organization"><?php esc_html_e( 'Organization', 'twt-aeo-ultimate' ); ?></option>
									<option value="LocalBusiness"><?php esc_html_e( 'LocalBusiness', 'twt-aeo-ultimate' ); ?></option>
									<option value="Corporation"><?php esc_html_e( 'Corporation', 'twt-aeo-ultimate' ); ?></option>
									<option value="ProfessionalService"><?php esc_html_e( 'ProfessionalService', 'twt-aeo-ultimate' ); ?></option>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="twt-aeo-bp-phone"><?php esc_html_e( 'Phone', 'twt-aeo-ultimate' ); ?></label></th>
							<td><input type="text" id="twt-aeo-bp-phone" class="regular-text" value="<?php echo esc_attr( $bp['phone'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. +1-813-555-0100', 'twt-aeo-ultimate' ); ?>" /></td>
						</tr>
						<tr>
							<th scope="row"><label for="twt-aeo-bp-email"><?php esc_html_e( 'Email', 'twt-aeo-ultimate' ); ?></label></th>
							<td><input type="email" id="twt-aeo-bp-email" class="regular-text" value="<?php echo esc_attr( $bp['email'] ); ?>" /></td>
						</tr>
						<tr>
							<th scope="row"><label for="twt-aeo-bp-street"><?php esc_html_e( 'Street Address', 'twt-aeo-ultimate' ); ?></label></th>
							<td><input type="text" id="twt-aeo-bp-street" class="regular-text" value="<?php echo esc_attr( $bp['street_address'] ); ?>" /></td>
						</tr>
						<tr>
							<th scope="row"><label><?php esc_html_e( 'City / State / ZIP / Country', 'twt-aeo-ultimate' ); ?></label></th>
							<td>
								<input type="text" id="twt-aeo-bp-city"    style="width:30%;" value="<?php echo esc_attr( $bp['city'] ); ?>"    placeholder="<?php esc_attr_e( 'City', 'twt-aeo-ultimate' ); ?>" />
								<input type="text" id="twt-aeo-bp-state"   style="width:14%;" value="<?php echo esc_attr( $bp['state'] ); ?>"   placeholder="<?php esc_attr_e( 'State', 'twt-aeo-ultimate' ); ?>" />
								<input type="text" id="twt-aeo-bp-zip"     style="width:18%;" value="<?php echo esc_attr( $bp['zip'] ); ?>"     placeholder="<?php esc_attr_e( 'ZIP', 'twt-aeo-ultimate' ); ?>" />
								<input type="text" id="twt-aeo-bp-country" style="width:14%;" value="<?php echo esc_attr( $bp['country'] ); ?>" placeholder="<?php esc_attr_e( 'Country', 'twt-aeo-ultimate' ); ?>" />
							</td>
						</tr>
					</tbody>
				</table>
			</div>
		</section>

		<section class="twt-aeo-section">
			<h2 class="twt-aeo-section__title"><?php esc_html_e( 'What This Checks', 'twt-aeo-ultimate' ); ?></h2>
			<div class="twt-aeo-card">
				<p class="twt-aeo-card__note"><?php esc_html_e( 'For each contact page, the detector validates:', 'twt-aeo-ultimate' ); ?></p>
				<ul class="twt-aeo-checklist">
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'Organization or LocalBusiness schema — confirms your business entity is defined', 'twt-aeo-ultimate' ); ?></li>
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'PostalAddress — street, city, state, zip, country', 'twt-aeo-ultimate' ); ?></li>
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'ContactPoint — phone number and/or email address', 'twt-aeo-ultimate' ); ?></li>
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'Entity consolidation — only one Organization entity across the page', 'twt-aeo-ultimate' ); ?></li>
				</ul>
			</div>
		</section>

		<section class="twt-aeo-section">
			<h2 class="twt-aeo-section__title"><?php esc_html_e( 'Contact Pages', 'twt-aeo-ultimate' ); ?></h2>

			<?php if ( empty( $results ) ) : ?>
				<div class="twt-aeo-card">
					<p class="twt-aeo-empty"><?php esc_html_e( 'No contact pages detected. Pages with "contact" in the slug, title, or content will appear here.', 'twt-aeo-ultimate' ); ?></p>
				</div>
			<?php else : ?>
			<?php TWTAEO_Scan_Pager::render( $block, $total_items, TWTAEO_Contact_Detector::SCAN_BLOCK, $pager_url ); ?>
			<div class="twt-aeo-page-table-wrap">
				<table class="twt-aeo-page-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Page', 'twt-aeo-ultimate' ); ?></th>
							<th><?php esc_html_e( 'Organization', 'twt-aeo-ultimate' ); ?></th>
							<th><?php esc_html_e( 'Address', 'twt-aeo-ultimate' ); ?></th>
							<th><?php esc_html_e( 'Contact Point', 'twt-aeo-ultimate' ); ?></th>
							<th><?php esc_html_e( 'Entity', 'twt-aeo-ultimate' ); ?></th>
							<th><?php esc_html_e( 'Status', 'twt-aeo-ultimate' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'twt-aeo-ultimate' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $results as $item ) :
						$post        = $item['post'];
						$contact     = $item['contact_data'];
						$row_cls     = empty( $contact['missing'] ) ? 'twt-aeo-page-row--ok' : 'twt-aeo-page-row--issues';
						$has_written = (bool) TWTAEO_Contact_Schema_Writer::get( $post->ID );
					?>
						<tr class="twt-aeo-page-row <?php echo esc_attr( $row_cls ); ?>" id="twt-aeo-contact-row-<?php echo esc_attr( $post->ID ); ?>">
							<td class="twt-aeo-page-row__title">
								<a href="<?php echo esc_url( get_edit_post_link( $post->ID ) ); ?>"><?php echo esc_html( get_the_title( $post ) ); ?></a>
								<span class="twt-aeo-page-row__type"><?php echo esc_html( $post->post_type ); ?></span>
								<?php if ( $has_written ) : ?>
									<span class="twt-aeo-badge" style="background:rgba(99,102,241,.1);color:#6366f1;margin-left:4px;"><?php esc_html_e( 'TWT Schema', 'twt-aeo-ultimate' ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( $contact['has_organization'] || $contact['has_local_business'] ) : ?>
									<span class="twt-aeo-status-ok">✓</span>
								<?php else : ?>
									<span class="twt-aeo-tag twt-aeo-tag--missing"><?php esc_html_e( 'Missing', 'twt-aeo-ultimate' ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( $contact['has_postal_address'] ) : ?>
									<span class="twt-aeo-status-ok">✓</span>
								<?php else : ?>
									<span class="twt-aeo-tag twt-aeo-tag--missing"><?php esc_html_e( 'Missing', 'twt-aeo-ultimate' ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( $contact['has_contact_point'] ) : ?>
									<span class="twt-aeo-status-ok">✓</span>
								<?php else : ?>
									<span class="twt-aeo-tag twt-aeo-tag--missing"><?php esc_html_e( 'Missing', 'twt-aeo-ultimate' ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( $contact['entity_consolidated'] ) : ?>
									<span class="twt-aeo-status-ok">✓ <?php esc_html_e( 'Consolidated', 'twt-aeo-ultimate' ); ?></span>
								<?php else : ?>
									<span class="twt-aeo-tag twt-aeo-tag--missing"><?php esc_html_e( 'Duplicate', 'twt-aeo-ultimate' ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( empty( $contact['missing'] ) ) : ?>
									<span class="twt-aeo-badge" style="background:rgba(22,163,74,.1);color:#16a34a;"><?php esc_html_e( 'Good', 'twt-aeo-ultimate' ); ?></span>
								<?php else : ?>
									<span class="twt-aeo-badge twt-aeo-badge--warn">
										<?php echo esc_html( count( $contact['missing'] ) . ' ' . _n( 'issue', 'issues', count( $contact['missing'] ), 'twt-aeo-ultimate' ) ); ?>
									</span>
								<?php endif; ?>
							</td>
							<td style="white-space:nowrap;">
								<a href="<?php echo esc_url( get_permalink( $post->ID ) ); ?>" target="_blank" class="twt-aeo-link"><?php esc_html_e( 'View', 'twt-aeo-ultimate' ); ?></a>
								·
								<a href="<?php echo esc_url( get_edit_post_link( $post->ID ) ); ?>" class="twt-aeo-link"><?php esc_html_e( 'Edit', 'twt-aeo-ultimate' ); ?></a>
								<br />
								<button type="button" class="button button-small button-primary twt-aeo-contact-create"
									data-post-id="<?php echo esc_attr( $post->ID ); ?>"
									data-needs-work="<?php echo empty( $contact['missing'] ) ? '0' : '1'; ?>"
									style="margin-top:4px;">
									<?php echo $has_written ? esc_html__( 'Recreate from info', 'twt-aeo-ultimate' ) : esc_html__( 'Create from this info', 'twt-aeo-ultimate' ); ?>
								</button>
								<button type="button" class="button button-small twt-aeo-contact-edit"
									data-post-id="<?php echo esc_attr( $post->ID ); ?>"
									data-post-title="<?php echo esc_attr( get_the_title( $post ) ); ?>"
									style="margin-top:4px;">
									<?php esc_html_e( 'Edit in modal', 'twt-aeo-ultimate' ); ?>
								</button>
								<?php if ( $has_written ) : ?>
								<button type="button" class="button button-small twt-aeo-contact-delete"
									data-post-id="<?php echo esc_attr( $post->ID ); ?>"
									style="margin-top:4px;color:#b32d2e;">
									<?php esc_html_e( 'Remove', 'twt-aeo-ultimate' ); ?>
								</button>
								<?php endif; ?>
								<div class="twt-aeo-contact-row-msg" data-post-id="<?php echo esc_attr( $post->ID ); ?>" style="margin-top:4px;font-size:12px;"></div>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php endif; ?>
			<?php TWTAEO_Scan_Pager::render( $block, $total_items, TWTAEO_Contact_Detector::SCAN_BLOCK, $pager_url ); ?>
		</section>

		<?php if ( $summary['needs_work'] > 0 ) : ?>
		<section class="twt-aeo-section">
			<h2 class="twt-aeo-section__title"><?php esc_html_e( 'How to Fix Contact Page Schema', 'twt-aeo-ultimate' ); ?></h2>
			<div class="twt-aeo-card">
				<ul class="twt-aeo-checklist">
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'Fill in Your Business Info above, then click "Create from this info" on a contact page, or "Create for All". AEO Ultimate adds Organization, PostalAddress, and ContactPoint schema right away: free, no AI calls, no editor needed.', 'twt-aeo-ultimate' ); ?></li>
					<?php if ( defined( 'RANK_MATH_VERSION' ) ) : ?>
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'Prefer to keep this in Rank Math? Fill in Rank Math → Titles & Meta → Local SEO instead, and use the Conflicts tab so only one version is output.', 'twt-aeo-ultimate' ); ?></li>
					<?php elseif ( defined( 'WPSEO_VERSION' ) ) : ?>
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'Prefer to keep this in Yoast SEO? Fill in Yoast → Company Info instead, and use the Conflicts tab so only one version is output.', 'twt-aeo-ultimate' ); ?></li>
					<?php elseif ( defined( 'SASWP_VERSION' ) ) : ?>
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'Prefer to keep this in Schema & Structured Data for WP & AMP? Add an Organization or LocalBusiness schema type from the Schema tab in the post editor instead, and use the Conflicts tab so only one version is output.', 'twt-aeo-ultimate' ); ?></li>
					<?php endif; ?>
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'For entity consolidation — make sure all schema on the page uses the same @id value for your Organization so AI systems recognize them as the same entity.', 'twt-aeo-ultimate' ); ?></li>
					<li class="twt-aeo-checklist__item twt-aeo-checklist__item--ok"><span class="dashicons dashicons-yes-alt"></span> <?php esc_html_e( 'Once saved, TWT AEO Ultimate will automatically rescan and update the status here.', 'twt-aeo-ultimate' ); ?></li>
				</ul>
			</div>
		</section>
		<?php endif; ?>

		<!-- Contact Schema Modal -->
		<div id="twt-aeo-contact-modal" title="<?php esc_attr_e( 'Edit Contact Schema', 'twt-aeo-ultimate' ); ?>" style="display:none;">
			<p style="margin-top:0;color:#646970;font-size:13px;">
				<?php esc_html_e( 'These fields are pre-filled from your business info. Saving writes Organization, PostalAddress, and ContactPoint schema to this page and updates your Local Pack profile.', 'twt-aeo-ultimate' ); ?>
			</p>
			<input type="hidden" id="twt-aeo-cm-post-id" value="" />
			<table class="form-table" style="margin-top:0;">
				<tbody>
					<tr>
						<th scope="row"><label for="twt-aeo-cm-name"><?php esc_html_e( 'Business Name', 'twt-aeo-ultimate' ); ?> <span style="color:red;">*</span></label></th>
						<td><input type="text" id="twt-aeo-cm-name" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="twt-aeo-cm-business-type"><?php esc_html_e( 'Entity Type', 'twt-aeo-ultimate' ); ?></label></th>
						<td>
							<select id="twt-aeo-cm-business-type" class="regular-text">
								<option value="Organization"><?php esc_html_e( 'Organization', 'twt-aeo-ultimate' ); ?></option>
								<option value="LocalBusiness"><?php esc_html_e( 'LocalBusiness', 'twt-aeo-ultimate' ); ?></option>
								<option value="Corporation"><?php esc_html_e( 'Corporation', 'twt-aeo-ultimate' ); ?></option>
								<option value="ProfessionalService"><?php esc_html_e( 'ProfessionalService', 'twt-aeo-ultimate' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="twt-aeo-cm-phone"><?php esc_html_e( 'Phone', 'twt-aeo-ultimate' ); ?></label></th>
						<td><input type="text" id="twt-aeo-cm-phone" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="twt-aeo-cm-email"><?php esc_html_e( 'Email', 'twt-aeo-ultimate' ); ?></label></th>
						<td><input type="email" id="twt-aeo-cm-email" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="twt-aeo-cm-contact-type"><?php esc_html_e( 'Contact Type', 'twt-aeo-ultimate' ); ?></label></th>
						<td><input type="text" id="twt-aeo-cm-contact-type" class="regular-text" placeholder="<?php esc_attr_e( 'e.g. customer service, sales, support', 'twt-aeo-ultimate' ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="twt-aeo-cm-street"><?php esc_html_e( 'Street Address', 'twt-aeo-ultimate' ); ?></label></th>
						<td><input type="text" id="twt-aeo-cm-street" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label><?php esc_html_e( 'City / State / ZIP / Country', 'twt-aeo-ultimate' ); ?></label></th>
						<td>
							<input type="text" id="twt-aeo-cm-city"    style="width:30%;" placeholder="<?php esc_attr_e( 'City', 'twt-aeo-ultimate' ); ?>" />
							<input type="text" id="twt-aeo-cm-state"   style="width:14%;" placeholder="<?php esc_attr_e( 'State', 'twt-aeo-ultimate' ); ?>" />
							<input type="text" id="twt-aeo-cm-zip"     style="width:18%;" placeholder="<?php esc_attr_e( 'ZIP', 'twt-aeo-ultimate' ); ?>" />
							<input type="text" id="twt-aeo-cm-country" style="width:14%;" placeholder="<?php esc_attr_e( 'Country', 'twt-aeo-ultimate' ); ?>" />
						</td>
					</tr>
				</tbody>
			</table>
			<p id="twt-aeo-cm-message" style="display:none;padding:8px 12px;border-radius:4px;margin-top:12px;"></p>
		</div>

		<?php
		ob_start();
		?>
		jQuery(document).ready(function($) {
			var nonce = '<?php echo esc_js( wp_create_nonce( 'twtaeo_contact_schema_nonce' ) ); ?>';

			// Collect the shared "Your Business Info" panel values.
			function panelData() {
				return {
					name:           $('#twt-aeo-bp-name').val(),
					business_type:  $('#twt-aeo-bp-business-type').val(),
					phone:          $('#twt-aeo-bp-phone').val(),
					email:          $('#twt-aeo-bp-email').val(),
					contact_type:   'customer service',
					street_address: $('#twt-aeo-bp-street').val(),
					city:           $('#twt-aeo-bp-city').val(),
					state:          $('#twt-aeo-bp-state').val(),
					zip:            $('#twt-aeo-bp-zip').val(),
					country:        $('#twt-aeo-bp-country').val()
				};
			}

			function rowMsg(postId, msg, ok) {
				$('.twt-aeo-contact-row-msg[data-post-id="' + postId + '"]')
					.css('color', ok ? '#16a34a' : '#dc2626').text(msg);
			}

			// Bulk: apply the top-panel business info to every contact page
			// that still needs attention, one save at a time, reload at the end.
			$('#twt-aeo-contact-create-all').on('click', function() {
				var btn    = $(this);
				var status = $('#twt-aeo-contact-create-all-status');
				var data   = panelData();

				if ( ! data.name ) {
					status.css('color','#dc2626').text('<?php echo esc_js( __( 'Business Name is required (top panel).', 'twt-aeo-ultimate' ) ); ?>');
					return;
				}

				var ids = [];
				$('.twt-aeo-contact-create[data-needs-work="1"]').each(function(){
					ids.push( $(this).data('post-id') );
				});

				if ( ! ids.length ) {
					status.css('color','#16a34a').text('<?php echo esc_js( __( 'Nothing to create.', 'twt-aeo-ultimate' ) ); ?>');
					return;
				}

				btn.prop('disabled', true);
				var done = 0, failed = 0, total = ids.length;

				function processNext() {
					if ( ! ids.length ) {
						status.css('color','#16a34a').text(
							'<?php echo esc_js( __( 'Done', 'twt-aeo-ultimate' ) ); ?> — ' +
							done + ' <?php echo esc_js( __( 'saved', 'twt-aeo-ultimate' ) ); ?>' +
							( failed ? ', ' + failed + ' <?php echo esc_js( __( 'failed', 'twt-aeo-ultimate' ) ); ?>' : '' ) +
							' — <?php echo esc_js( __( 'reloading…', 'twt-aeo-ultimate' ) ); ?>'
						);
						setTimeout(function(){ location.reload(); }, 1200);
						return;
					}

					var postId  = ids.shift();
					status.css('color','').text(
						'<?php echo esc_js( __( 'Processing', 'twt-aeo-ultimate' ) ); ?> ' +
						( total - ids.length ) + ' / ' + total + '…'
					);

					var payload     = panelData();
					payload.action  = 'twtaeo_save_contact_schema';
					payload.nonce   = nonce;
					payload.post_id = postId;

					$.post(ajaxurl, payload, function(r) {
						if ( r.success ) { done++; } else { failed++; }
						processNext();
					}).fail(function() {
						failed++;
						processNext();
					});
				}

				processNext();
			});

			// "Create from this info" — save straight from the top panel, no modal.
			$(document).on('click', '.twt-aeo-contact-create', function() {
				var btn    = $(this);
				var postId = btn.data('post-id');
				var data   = panelData();
				if (!data.name) { rowMsg(postId, '<?php echo esc_js( __( 'Business Name is required (top panel).', 'twt-aeo-ultimate' ) ); ?>', false); return; }
				data.action  = 'twtaeo_save_contact_schema';
				data.nonce   = nonce;
				data.post_id = postId;
				btn.prop('disabled', true);
				rowMsg(postId, '<?php echo esc_js( __( 'Saving…', 'twt-aeo-ultimate' ) ); ?>', true);
				$.post(ajaxurl, data, function(r) {
					if (r.success) {
						rowMsg(postId, '<?php echo esc_js( __( '✓ Schema added — reloading…', 'twt-aeo-ultimate' ) ); ?>', true);
						setTimeout(function() { location.reload(); }, 900);
					} else {
						btn.prop('disabled', false);
						rowMsg(postId, '✗ ' + (r.data || '<?php echo esc_js( __( 'Save failed.', 'twt-aeo-ultimate' ) ); ?>'), false);
					}
				}).fail(function() {
					btn.prop('disabled', false);
					rowMsg(postId, '<?php echo esc_js( __( '✗ Request failed.', 'twt-aeo-ultimate' ) ); ?>', false);
				});
			});

			// Modal dialog.
			$('#twt-aeo-contact-modal').dialog({
				autoOpen:  false,
				modal:     true,
				width:     620,
				resizable: false,
				buttons: [
					{
						text: '<?php echo esc_js( __( 'Save Schema', 'twt-aeo-ultimate' ) ); ?>',
						'class': 'button button-primary',
						click: function() { saveContactSchema(); }
					},
					{
						text: '<?php echo esc_js( __( 'Cancel', 'twt-aeo-ultimate' ) ); ?>',
						'class': 'button',
						click: function() { $(this).dialog('close'); }
					}
				]
			});

			$(document).on('click', '.twt-aeo-contact-edit', function() {
				var postId    = $(this).data('post-id');
				var postTitle = $(this).data('post-title');
				$('#twt-aeo-cm-post-id').val(postId);
				$('#twt-aeo-cm-message').hide();

				// Seed from the top panel immediately, then let the server merge saved/Local Pack values.
				var p = panelData();
				$('#twt-aeo-cm-name').val(p.name);
				$('#twt-aeo-cm-business-type').val(p.business_type);
				$('#twt-aeo-cm-phone').val(p.phone);
				$('#twt-aeo-cm-email').val(p.email);
				$('#twt-aeo-cm-contact-type').val(p.contact_type);
				$('#twt-aeo-cm-street').val(p.street_address);
				$('#twt-aeo-cm-city').val(p.city);
				$('#twt-aeo-cm-state').val(p.state);
				$('#twt-aeo-cm-zip').val(p.zip);
				$('#twt-aeo-cm-country').val(p.country);

				$.post(ajaxurl, { action: 'twtaeo_get_contact_prefill', nonce: nonce, post_id: postId }, function(r) {
					if (r.success) {
						var d = r.data;
						if (d.name)           $('#twt-aeo-cm-name').val(d.name);
						if (d.business_type)  $('#twt-aeo-cm-business-type').val(d.business_type);
						if (d.phone)          $('#twt-aeo-cm-phone').val(d.phone);
						if (d.email)          $('#twt-aeo-cm-email').val(d.email);
						if (d.contact_type)   $('#twt-aeo-cm-contact-type').val(d.contact_type);
						if (d.street_address) $('#twt-aeo-cm-street').val(d.street_address);
						if (d.city)           $('#twt-aeo-cm-city').val(d.city);
						if (d.state)          $('#twt-aeo-cm-state').val(d.state);
						if (d.zip)            $('#twt-aeo-cm-zip').val(d.zip);
						if (d.country)        $('#twt-aeo-cm-country').val(d.country);
					}
				});

				$('#twt-aeo-contact-modal')
					.dialog('option', 'title', '<?php echo esc_js( __( 'Edit Contact Schema', 'twt-aeo-ultimate' ) ); ?>: ' + postTitle)
					.dialog('open');
			});

			function saveContactSchema() {
				var name = $('#twt-aeo-cm-name').val().trim();
				if (!name) { showCmMessage('<?php echo esc_js( __( 'Business Name is required.', 'twt-aeo-ultimate' ) ); ?>', 'error'); return; }
				$.post(ajaxurl, {
					action: 'twtaeo_save_contact_schema', nonce: nonce,
					post_id:        $('#twt-aeo-cm-post-id').val(),
					name:           name,
					business_type:  $('#twt-aeo-cm-business-type').val(),
					phone:          $('#twt-aeo-cm-phone').val(),
					email:          $('#twt-aeo-cm-email').val(),
					contact_type:   $('#twt-aeo-cm-contact-type').val(),
					street_address: $('#twt-aeo-cm-street').val(),
					city:           $('#twt-aeo-cm-city').val(),
					state:          $('#twt-aeo-cm-state').val(),
					zip:            $('#twt-aeo-cm-zip').val(),
					country:        $('#twt-aeo-cm-country').val()
				}, function(r) {
					if (r.success) {
						showCmMessage('<?php echo esc_js( __( 'Schema saved. It will now appear on the frontend.', 'twt-aeo-ultimate' ) ); ?>', 'success');
						setTimeout(function() { $('#twt-aeo-contact-modal').dialog('close'); location.reload(); }, 1200);
					} else {
						showCmMessage(r.data || '<?php echo esc_js( __( 'Save failed. Please try again.', 'twt-aeo-ultimate' ) ); ?>', 'error');
					}
				});
			}

			$(document).on('click', '.twt-aeo-contact-delete', function() {
				if (!confirm('<?php echo esc_js( __( 'Remove the TWT-generated contact schema from this page?', 'twt-aeo-ultimate' ) ); ?>')) return;
				var postId = $(this).data('post-id');
				$.post(ajaxurl, { action: 'twtaeo_delete_contact_schema', nonce: nonce, post_id: postId }, function(r) {
					if (r.success) location.reload();
				});
			});

			function showCmMessage(msg, type) {
				$('#twt-aeo-cm-message').text(msg)
					.css('background', type === 'success' ? '#ecfdf5' : '#fef2f2')
					.css('color', type === 'success' ? '#065f46' : '#991b1b')
					.css('border', '1px solid ' + (type === 'success' ? '#a7f3d0' : '#fecaca'))
					.show();
			}
		});
		<?php
		$js = ob_get_clean();
		wp_add_inline_script( 'twt-aeo-admin', $js );
		?>
		<?php
	}
}
