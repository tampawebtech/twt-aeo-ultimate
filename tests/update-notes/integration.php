<?php
/**
 * Update Notes and Stale Claims against a real WordPress. Local sites only:
 *
 *   wp eval-file tests/update-notes/integration.php --user=<admin>
 *
 * Creates posts, checks them (also over HTTP, as a visitor), deletes them and
 * puts the module's options back. Outside requests are blocked.
 */

if ( ! defined( 'ABSPATH' ) || 'local' !== wp_get_environment_type() && false === strpos( home_url(), '.local' ) ) {
	exit( "Local sites only.\n" );
}

$GLOBALS['un_fail'] = 0;
$GLOBALS['un_pass'] = 0;
function un_ok( $ok, $what, $detail = '' ) {
	$ok ? ++$GLOBALS['un_pass'] : ++$GLOBALS['un_fail'];
	if ( ! $ok ) {
		echo 'FAIL ' . $what . ( '' === $detail ? '' : '  -> ' . ( is_scalar( $detail ) ? $detail : wp_json_encode( $detail ) ) ) . "\n";
	}
}
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) {
	return 0 === strpos( $url, home_url() ) ? $pre : new WP_Error( 'blocked', 'blocked in tests' );
}, 1, 3 );

$N    = 'TWTAEO_Update_Notes';
$C    = 'TWTAEO_Stale_Claims';
$keep = array();
foreach ( array( $N::OPTION, $C::INDEX, $C::STATE, 'twtaeo_company', 'blogdescription' ) as $o ) {
	$keep[ $o ] = get_option( $o, null );
}
$made = array();
$terms = array();
$make = static function ( array $p ) use ( &$made ) {
	$id     = wp_insert_post( wp_slash( $p + array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'UN test' ) ), true );
	$made[] = $id;
	return $id;
};
$get = static function ( $url, $headers = array() ) {
	$r = wp_remote_get( $url, array( 'timeout' => 60, 'headers' => $headers ) );
	return is_wp_error( $r ) ? $r->get_error_message() : wp_remote_retrieve_body( $r );
};
$rows = static function ( $object_id, $status = 'open' ) use ( $C ) {
	global $wpdb;
	return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . $C::table() . ' WHERE object_id = %d AND status = %s ORDER BY id', $object_id, $status ) );
};
$scan = static function () use ( $C ) {
	$n = 0;
	while ( 'running' === $C::state()['status'] && $n++ < 200 ) {
		$C::run_batch( 5 );
	}
	return $C::state();
};
$rest = static function ( $method, $id, $body = null, $context = 'edit' ) {
	$r = new WP_REST_Request( $method, '/wp/v2/pages/' . $id );
	$r->set_param( 'context', $context );
	foreach ( (array) $body as $k => $v ) {
		$r->set_param( $k, $v );
	}
	return rest_do_request( $r );
};
$today = wp_date( 'Y-m-d' );
$long   = '';
for ( $i = 1; $i <= 250; $i++ ) {
	$long .= 'word' . $i . ' '; // Long enough that one changed word is a typo, not a rewrite.
}
$SECRET = '$49.77 a month';

try {
	$N::save_settings( array( 'post_types' => array( 'page', 'post' ), 'position' => 'top', 'entries' => 1, 'styles' => 1, 'markdown' => 1, 'stale' => 1, 'weekly' => 1, 'dated_history' => 1 ) );
	un_ok( $C::is_active(), 'module and check are on' );

	// 1-4: data.
	$page = $make( array( 'post_title' => 'UN pricing', 'post_content' => "<!-- wp:paragraph -->\n<p>Plans start at $59.88 a month for every seat. We changed this lately and it covers support, updates and hosting for one site.</p>\n<!-- /wp:paragraph -->\n<!-- wp:paragraph -->\n<p>" . $long . "</p>\n<!-- /wp:paragraph -->" ) );
	un_ok( is_wp_error( $N::add_note( $page, 'Tomorrow', wp_date( 'Y-m-d', time() + 2 * DAY_IN_SECONDS ) ) ) && ! $N::get_notes( $page ), '1 future date rejected' );
	un_ok( is_wp_error( $N::add_note( $page, 'x', '', array( '49' ) ) ) && ! $N::get_notes( $page ), '3 bare number rejected' );
	$made_many = array();
	for ( $i = 0; $i < 51; $i++ ) {
		$made_many[] = array( 'note' => 'n' . $i, 'date' => $today );
	}
	un_ok( is_wp_error( $N::save( $page, $made_many, array() ) ) && ! $N::get_notes( $page ), '4 51st entry rejected' );
	un_ok( true === $N::add_note( $page, 'The <b>Pro</b> plan is now $59.88 & up <img src=x onerror=alert(1)>', '', array( $SECRET ) ), 'note saved' );
	$note = $N::get_notes( $page )[0];
	un_ok( false === strpos( $note['note'], '<' ), '2 stored as text', $note['note'] );
	un_ok( false === strpos( $N::render( $page ), '<b>' ) && false === strpos( $N::render( $page ), '<img' ), '2 rendered escaped' );
	un_ok( array( $note['id'] => array( $SECRET ) ) === $N::get_old_wording( $page ), 'old wording stored', $N::get_old_wording( $page ) );

	// 5-6: REST.
	$me = get_current_user_id();
	$r  = $rest( 'GET', $page )->get_data();
	un_ok( isset( $r['meta'][ $N::META ][0]['note'], $r['meta'][ $N::META_OLD ] ), '6 editor sees both keys' );
	wp_set_current_user( 0 );
	$r = $rest( 'GET', $page, null, 'view' );
	un_ok( 200 === $r->get_status() && false === strpos( wp_json_encode( $r->get_data() ), '49.77' ) && ! isset( $r->get_data()['meta'][ $N::META_OLD ] ), '5 logged-out REST has no old wording' );
	un_ok( $rest( 'POST', $page, array( 'meta' => array( $N::META => array() ) ) )->get_status() >= 401, '5 logged-out cannot write' );
	wp_set_current_user( $me );
	$body = $get( rest_url( 'wp/v2/pages/' . $page ) );
	un_ok( false === strpos( $body, '49.77' ) && false !== strpos( $body, 'UN pricing' ), '5 over HTTP too' );
	$r = $rest( 'POST', $page, array( 'meta' => array( $N::META => array( array( 'id' => $note['id'], 'date' => '2999-01-01', 'note' => 'x' ) ) ), 'title' => 'SHOULD NOT SAVE' ) );
	un_ok( 400 === $r->get_status() && 'UN pricing' === get_post( $page )->post_title, 'REST rejects a bad note before saving anything', $r->get_status() );
	$new = array( 'id' => 'abcdefghijkl', 'date' => $today, 'note' => 'Second note' );
	$r   = $rest( 'POST', $page, array( 'meta' => array( $N::META => array( $new, $note ), $N::META_OLD => array( 'abcdefghijkl' => array( '30 day trial' ), $note['id'] => array( $SECRET ) ) ) ) );
	un_ok( 200 === $r->get_status() && 2 === count( $N::get_notes( $page ) ) && isset( $N::get_old_wording( $page )['abcdefghijkl'] ), '6 editor writes both keys', $r->get_data() );
	$r = $rest( 'POST', $page, array( 'meta' => array( $N::META => array( $note ), $N::META_OLD => array( $note['id'] => array( $SECRET ) ) ) ) );
	un_ok( 200 === $r->get_status() && 1 === count( $N::get_notes( $page ) ), 'REST deletes a note' );

	// 7, 9, 10, 12, 16: the page.
	$url  = get_permalink( $page );
	$html = $get( $url );
	un_ok( 1 === substr_count( $html, '<aside class="twt-aeo-update-note"' ), '7 one aside', substr_count( $html, '<aside class="twt-aeo-update-note"' ) );
	un_ok( false !== strpos( $html, wp_date( get_option( 'date_format' ) ) . '</time>' ), '7 date in site format' );
	un_ok( strpos( $html, '<aside class="twt-aeo-update-note"' ) < strrpos( $html, 'Plans start at' ), '7 at the top' );
	un_ok( false === strpos( $html, '49.77' ), '10 old wording not in the source' );
	$expect = wp_date( 'c', $N::timestamp( $N::get_notes( $page )[0] ) );
	preg_match_all( '/"dateModified"\s*:\s*"([^"]+)"/', $html, $m );
	un_ok( $m[1] && array( strtotime( $expect ) ) === array_values( array_unique( array_map( 'strtotime', $m[1] ) ) ), '12 every dateModified is the note time', array( $expect, $m[1] ) );
	un_ok( (bool) preg_match( '/[+-]\d\d:\d\d$/', $m[1][0] ?? '' ), '12 ISO with offset', $m[1] );
	foreach ( array( 'Yoast' => 'wordpress-seo/wp-seo.php', 'Rank Math' => 'seo-by-rank-math/rank-math.php' ) as $label => $file ) {
		echo $label . ( is_plugin_active( $file ) ? ' active' : ' inactive' ) . ', ' . count( $m[1] ) . " dateModified on the page\n";
	}
	$manual = $make( array( 'post_title' => 'UN manual', 'post_content' => "<!-- wp:paragraph --><p>First words.</p><!-- /wp:paragraph -->\n\n<!-- wp:twtaeo/update-notes /-->" ) );
	$N::add_note( $manual, 'Manual spot' );
	$html = $get( get_permalink( $manual ) );
	un_ok( 1 === substr_count( $html, '<aside class="twt-aeo-update-note"' ) && strpos( $html, 'First words' ) < strpos( $html, '<aside class="twt-aeo-update-note"' ), '9 block only' );

	// 8: lists and excerpts.
	$post = $make( array( 'post_type' => 'post', 'post_title' => 'UN blog', 'post_content' => '<p>A post body with some words in it.</p>', 'post_date' => wp_date( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
	$N::add_note( $post, 'UNIQUENOTE' );
	un_ok( false === strpos( get_the_excerpt( $post ), 'UNIQUENOTE' ), '8 excerpt' );
	$feed = $get( get_feed_link() );
	un_ok( false !== strpos( $feed, 'UN blog' ) && false === strpos( $feed, 'UNIQUENOTE' ), '8 feed' );
	un_ok( false === strpos( $get( home_url( '/?s=UN+blog' ) ), 'UNIQUENOTE' ), '8 search results' );

	// 11, 29: Markdown.
	$md = $get( $url, array( 'Accept' => 'text/markdown' ) );
	un_ok( (bool) preg_match( '/^# UN pricing\s+\*\*Updated ' . $today . ':\*\* The Pro plan/m', $md ), '11 note under the H1', substr( $md, 0, 500 ) );
	un_ok( false === strpos( $md, '49.77' ), '11 no old wording' );
	$rest( 'POST', $page, array( 'meta' => array( $N::META => array( array( 'note' => 'Edited over REST' ) + $note ) ) ) );
	un_ok( false !== strpos( $get( $url, array( 'Accept' => 'text/markdown' ) ), 'Edited over REST' ), '29 Markdown follows a REST-only change' );
	un_ok( false !== strpos( $get( $url ), 'Edited over REST' ), '29 page follows a REST-only change' );

	// 13-15: dates.
	$F  = 'TWTAEO_Freshness_Check';
	$at = $F::changed_at( get_post( $page ) );
	wp_update_post( wp_slash( array( 'ID' => $page, 'post_content' => str_replace( 'every seat', 'each seat', get_post( $page )->post_content ) ) ) );
	un_ok( $F::changed_at( get_post( $page ) ) === $at && strtotime( $F::modified_time( 'c', true, $page ) ) === $at, '13 typo edit keeps the date' );
	$N::add_note( $page, 'Back then', '2024-05-01' );
	un_ok( $F::changed_at( get_post( $page ) ) === $at && 2 === count( $N::get_notes( $page ) ), '14 backdated note keeps the date' );
	$old_page = $make( array( 'post_title' => 'UN old', 'post_content' => '<p>Body text that never changes at all, long enough to be a page.</p>', 'post_date' => '2024-01-10 10:00:00' ) );
	$before   = $F::changed_at( get_post( $old_page ) );
	$N::add_note( $old_page, 'New fact' );
	$with = $F::changed_at( get_post( $old_page ) );
	$N::save( $old_page, array(), array() );
	un_ok( $with >= $before && $F::changed_at( get_post( $old_page ) ) === $before, '15 deleting the note restores the date', array( $before, $with ) );

	// 18: badge.
	$b = $N::badge( get_post( $page ) );
	un_ok( $b && $b['label'] === $N::display_date( $today ), '18 badge date' );

	// 19-24: matches. The source page has $49.77 retired; use a round price too.
	$src = $make( array( 'post_title' => 'UN source', 'post_content' => '<p>Now $59.</p>' ) );
	$hit = $make( array( 'post_title' => 'UN hit', 'post_content' => "<!-- wp:paragraph --><p>It costs <strong>\$49</strong> per seat.</p><!-- /wp:paragraph -->" ) );
	$dot = $make( array( 'post_title' => 'UN dot', 'post_content' => '<p>It costs $49.00 per seat.</p>' ) );
	$no  = $make( array( 'post_title' => 'UN no', 'post_content' => '<p>It costs $149 since 2049.</p>' ) );
	$dash = $make( array( 'post_type' => 'post', 'post_title' => 'UN history', 'post_content' => '<p>We launched at $49.</p>', 'post_date' => '2024-02-02 10:00:00' ) );
	$faq = $make( array( 'post_title' => 'UN faq', 'post_content' => '<p>Fixed text.</p>' ) );
	update_post_meta( $faq, '_twtaeo_custom_schemas', wp_slash( wp_json_encode( array( 'FAQPage' => array( '@type' => 'FAQPage', 'mainEntity' => array( array( '@type' => 'Question', 'name' => 'Price?', 'acceptedAnswer' => array( '@type' => 'Answer', 'text' => 'It is $49.' ) ) ) ) ) ) ) );
	$seo = $make( array( 'post_title' => 'UN seo', 'post_content' => '<p>Fixed text.</p>' ) );
	update_post_meta( $seo, '_yoast_wpseo_metadesc', 'Only $49 today' );
	update_post_meta( $seo, 'rank_math_description', 'Only $49 today' );
	$el = $make( array( 'post_title' => 'UN elementor', 'post_content' => '<p>Old copy $49</p>' ) );
	update_post_meta( $el, '_elementor_edit_mode', 'builder' );
	update_post_meta( $el, '_elementor_data', wp_slash( wp_json_encode( array( array( 'elType' => 'widget', 'widgetType' => 'price-table', 'settings' => array( 'heading' => 'Pro', 'currency_symbol' => 'dollar', 'price' => '49' ) ) ) ) ) );
	$faqb = $make( array( 'post_title' => 'UN faq block', 'post_content' => "<!-- wp:details --><details class=\"wp-block-details\"><summary>Price?</summary><!-- wp:paragraph --><p>It is \$49.</p><!-- /wp:paragraph --></details><!-- /wp:details -->" ) );
	$draft = $make( array( 'post_title' => 'UN draft', 'post_content' => '<p>$49</p>', 'post_status' => 'draft' ) );
	$t = wp_insert_term( 'UN term', 'category', array( 'description' => 'From $49.' ) );
	$terms[] = $t['term_id'];
	update_option( 'blogdescription', 'Sites from $49' );
	$C::settle();
	un_ok( 0 === count( $rows( $hit ) ), 'nothing before the note' );
	$N::add_note( $src, 'Now $59, it was $49 before', '', array( '$49' ) );
	$C::settle(); // End of the request.
	un_ok( 'running' === $C::state()['status'], 'saving the note starts a scan', $C::state() );
	$state = $scan();
	un_ok( 'done' === $state['status'], 'scan finishes' );
	$m = $rows( $hit );
	un_ok( 1 === count( $m ) && 'content' === $m[0]->location && 2 === (int) $m[0]->severity && false !== strpos( TWTAEO_Stale_Matcher::highlight( $m[0]->snippet, '$49' ), '<mark>$49</mark>' ), '19 content match', $m );
	un_ok( 1 === count( $rows( $dot ) ), '21 $49.00 matches' );
	un_ok( 0 === count( $rows( $no ) ), '20 $149 and 2049 do not', $rows( $no ) );
	$m = $rows( $faq );
	un_ok( 1 === count( $m ) && 'faq_schema' === $m[0]->location, '22 FAQ schema only', $m );
	$m = $rows( $seo );
	un_ok( 2 === count( $m ) && array( '_yoast_wpseo_metadesc', 'rank_math_description' ) === array_map( static function ( $x ) { return $x->field_key; }, $m ), '23 both SEO plugins', $m );
	$m = $rows( $dash );
	un_ok( 1 === count( $m ) && 1 === (int) $m[0]->severity, '24 older post is severity 1', $m );
	$m = $rows( $el );
	un_ok( 1 === count( $m ) && 'page_builder' === $m[0]->location, 'Elementor price widget, not its stale post_content', $m );
	$m = $rows( $faqb );
	un_ok( 1 === count( $m ) && 'faq_block' === $m[0]->location, 'FAQ block location', $m );
	un_ok( 0 === count( $rows( $draft ) ), 'drafts are not scanned' );
	un_ok( 1 === count( array_filter( $rows( $t['term_id'] ), static function ( $x ) { return 'term' === $x->object_type; } ) ), 'term description' );
	un_ok( 1 === count( array_filter( $rows( 0 ), static function ( $x ) { return 'option' === $x->object_type; } ) ), 'site tagline' );
	un_ok( 0 === count( $rows( $src ) ), '27 the note itself is not a match', $rows( $src ) );

	// AEO Score entry.
	TWTAEO_Scan_Store::scan_and_store( get_post( $hit ) );
	$score = TWTAEO_Aeo_Score::get_breakdown( $hit );
	$found = array();
	foreach ( $score['categories'] as $cat ) {
		foreach ( $cat['items'] as $item ) {
			if ( 'stale_claims' === ( $item['id'] ?? '' ) ) {
				$found[] = $item;
			}
		}
	}
	un_ok( 1 === count( $found ) && 0 === $found[0]['max'], 'score lists it without points', $found );

	// 25: fix and save.
	wp_update_post( wp_slash( array( 'ID' => $hit, 'post_content' => '<p>It costs $59 per seat.</p>' ) ) );
	un_ok( 0 === count( $rows( $hit ) ) && 1 === count( $rows( $hit, 'fixed' ) ), '25 fixed during the save' );
	wp_update_post( wp_slash( array( 'ID' => $hit, 'post_content' => '<p>It costs $49 per seat.</p>' ) ) );
	un_ok( 1 === count( $rows( $hit ) ) && 0 === count( $rows( $hit, 'fixed' ) ), 'comes back as open' );
	update_post_meta( $seo, 'rank_math_description', 'Only $59 today' );
	$C::settle();
	un_ok( 1 === count( $rows( $seo ) ), 'a meta-only fix is noticed' );

	// 26: ignore.
	$C::set_ignored( $rows( $dot )[0]->id, true );
	$C::start_scan( 'full' );
	$scan();
	un_ok( 1 === count( $rows( $dot, 'ignored' ) ) && 0 === count( $rows( $dot ) ), '26 stays ignored' );
	wp_update_post( array( 'ID' => $dot ) );
	un_ok( 1 === count( $rows( $dot, 'ignored' ) ), '26 also after a save' );

	// A direct database edit is noticed by the scan.
	global $wpdb;
	$wpdb->update( $wpdb->posts, array( 'post_content' => '<p>$59</p>' ), array( 'ID' => $hit ) );
	clean_post_cache( $hit );
	sleep( 1 );
	$C::start_scan( 'full' );
	$scan();
	un_ok( 0 === count( $rows( $hit ) ), 'scan marks an outside fix' );

	// Trash, note removal, lock, schedule.
	wp_trash_post( $faqb );
	un_ok( 0 === count( $rows( $faqb ) ), 'trashed pages leave the list' );
	$N::save( $src, array(), array() );
	$C::settle();
	un_ok( 0 === count( $rows( $seo ) ) && 0 === count( $rows( $dash ) ), 'removing the note clears its matches' );
	add_option( $C::LOCK, time(), '', false );
	$C::start_scan( 'full' );
	$s1 = $C::state();
	$C::run_batch( 5 );
	un_ok( $C::state()['pos'] === $s1['pos'] && 'running' === $C::state()['status'], 'a second batch cannot run at once' );
	delete_option( $C::LOCK );
	$scan();
	$at = wp_next_scheduled( $C::HOOK_WEEKLY );
	un_ok( $at && '0 03:00' === wp_date( 'w H:i', $at ), 'weekly scan is Sunday 03:00 site time', $at ? wp_date( 'c', $at ) : 'none' );

	// 17: products, simulated: no WooCommerce on this site.
	if ( ! post_type_exists( 'product' ) ) {
		register_post_type( 'product', array( 'public' => true, 'show_in_rest' => true, 'supports' => array( 'title', 'editor', 'excerpt', 'custom-fields' ) ) );
		echo "Products are simulated; WooCommerce is not active here.\n";
	}
	$N::save_settings( array( 'post_types' => array( 'page', 'post', 'product' ), 'position' => 'top', 'entries' => 1, 'styles' => 1, 'markdown' => 1, 'stale' => 1, 'weekly' => 1, 'dated_history' => 1 ) );
	$prod = $make( array( 'post_type' => 'product', 'post_title' => 'UN product', 'post_content' => '<p>Long text.</p>', 'post_excerpt' => 'Was sold with a 2 year warranty.', 'post_date' => '2024-01-10 10:00:00' ) );
	$N::add_note( $prod, 'Warranty is now 5 years', '', array( '2 year warranty' ) );
	un_ok( strtotime( $F::modified_time( 'c', true, $prod ) ) >= time() - 60, '17 product date moves' );
	$C::settle();
	$scan();
	$m = $rows( $prod );
	un_ok( 1 === count( $m ) && 'short_description' === $m[0]->location, 'product short description, on the note\'s own page', $m );
	un_ok( false !== strpos( $C::sentence( $C::matches_on( $prod )[0] ), 'its own note' ), 'own-page sentence' );

	// Module off: silent everywhere, data kept.
	$N::save_settings( array( 'post_types' => array( 'page', 'post' ), 'position' => 'top', 'entries' => 1, 'styles' => 1 ) );
	un_ok( ! $C::is_active() && ! wp_next_scheduled( $C::HOOK_WEEKLY ), 'turning the check off unschedules it' );
} catch ( Throwable $e ) {
	un_ok( false, 'exception', $e->getMessage() . ' ' . $e->getFile() . ':' . $e->getLine() );
} finally {
	foreach ( $made as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( $terms as $id ) {
		wp_delete_term( $id, 'category' );
	}
	$C::settle();
	$C::stop();
	foreach ( $keep as $o => $v ) {
		null === $v ? delete_option( $o ) : update_option( $o, $v );
	}
	$left = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $C::table() . " WHERE object_type = 'post' AND object_id IN (" . implode( ',', array_map( 'intval', $made ) ) . ')' );
	un_ok( 0 === $left, 'deleted posts leave no matches', $left );
	$wpdb->query( 'TRUNCATE ' . $C::table() );
}
echo $GLOBALS['un_pass'] . ' passed, ' . $GLOBALS['un_fail'] . " failed\n";
