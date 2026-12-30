<?php
/**
 * wp eval-file tests/update-notes/conflicts.php --user=<admin>
 *
 * Conflicting prices from page to question to stale claim. Easy Digital
 * Downloads is simulated. Creates posts and removes them again.
 */
if ( ! current_user_can( 'manage_options' ) ) {
	exit( "Run this with --user=<admin>.\n" );
}
$pass = 0;
$fail = 0;
$ok   = static function ( $what, $yes, $detail = '' ) use ( &$pass, &$fail ) {
	$yes ? ++$pass : ++$fail;
	if ( ! $yes ) {
		echo 'FAIL ' . $what . ( '' === $detail ? '' : '  -> ' . ( is_scalar( $detail ) ? $detail : wp_json_encode( $detail ) ) ) . "\n";
	}
};
add_filter( 'pre_http_request', static fn( $pre, $args, $url ) => 0 === strpos( $url, home_url() ) ? $pre : new WP_Error( 'blocked', 'blocked in tests' ), 1, 3 );

$N    = 'TWTAEO_Update_Notes';
$C    = 'TWTAEO_Stale_Claims';
$P    = 'TWTAEO_Price_Conflicts';
$keep = array();
foreach ( array( $N::OPTION, $C::INDEX, $C::STATE, $P::NAMES, $P::ANSWERS, $P::BUILD ) as $o ) {
	$keep[ $o ] = get_option( $o, null );
}
delete_option( $P::ANSWERS );
register_post_type( 'download', array( 'public' => true, 'label' => 'Downloads' ) );
$GLOBALS['edd_test'] = array();
if ( ! function_exists( 'edd_get_download_price' ) ) {
	function edd_get_download_price( $id ) {
		return $GLOBALS['edd_test'][ $id ] ?? '';
	}
	function edd_get_currency() {
		return 'USD';
	}
}
$types = array_unique( array_merge( (array) $N::settings( 'post_types' ), array( 'page', 'post', 'download' ) ) );
update_option( $N::OPTION, array( 'post_types' => $types ) + (array) $keep[ $N::OPTION ] );
$N::reset();

$made = array();
$make = static function ( $title, $html, $more = array() ) use ( &$made ) {
	$id     = wp_insert_post( wp_slash( $more + array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => $title, 'post_content' => $html ) ), true );
	$made[] = $id;
	return $id;
};
$edit = static fn( $id, $html ) => wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $html ) ) );
$scan = static function () use ( $C ) {
	$C::sync_index();
	$C::start_scan( 'full' );
	$n = 0;
	while ( 'running' === $C::state()['status'] && $n++ < 300 ) {
		$C::run_batch( 5 );
	}
	$C::settle();
	return $C::state();
};
$drain = static function () use ( $C ) {
	$n = 0;
	while ( 'running' === $C::state()['status'] && $n++ < 300 ) {
		$C::run_batch( 5 );
	}
};
$ask  = static function ( $key ) use ( $P ) {
	foreach ( $P::open() as $id => $c ) {
		if ( $c['key'] === $key ) {
			return array( $id, implode( ' ', array_keys( $c['amounts'] ) ), $c );
		}
	}
	return null;
};
$stale = static function ( $id, $status = 'open' ) use ( $C ) {
	global $wpdb;
	return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . $C::table() . ' WHERE object_id = %d AND status = %s', $id, $status ) );
};

$done    = false;
$cleanup = static function () use ( &$done, &$made, $keep, $N, $C ) { // Also when the run dies halfway.
	if ( $done ) {
		return;
	}
	$done = true;
	foreach ( $made as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( $keep as $o => $v ) {
		null === $v ? delete_option( $o ) : update_option( $o, $v, false );
	}
	$N::reset();
	$C::sync_index();
	global $wpdb;
	foreach ( $made as $id ) {
		$wpdb->delete( $C::table(), array( 'object_id' => $id ) );
	}
};
register_shutdown_function( $cleanup );

try {
	$pricing  = $make( 'Zqtest Pricing', '<h2>Zorbix Plan</h2><p>$49 a month</p><h2>Quellor Plan</h2><p>$99 a month</p>' );
	$services = $make( 'Zqtest Services', '<p>Our Zorbix plan costs $59 per month. The Quellor Plan is $99 a month.</p>' );
	$other    = $make( 'Zqtest Yearly', '<p>Zorbix Plan: $490 a year.</p>' );
	$state    = $scan();
	$ok( 'scan finishes', 'done' === $state['status'], $state );

	$q = $ask( 'zorbix' );
	$ok( 'same plan, two prices: asked', $q && '49.00 59.00' === $q[1], $q ? $q[1] : 'none' );
	wp_set_current_user( 0 );
	$ok( 'same price everywhere: not asked', null === $ask( 'quellor' ) );
	$ok( 'the yearly price is not in it', $q && ! isset( $q[2]['amounts']['490.00'] ) );
	ob_start();
	TWTAEO_Page_Update_Notes::render();
	$html = ob_get_clean();
	wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
	$ok( 'hidden without permission', '' === $html, strlen( $html ) );
	ob_start();
	TWTAEO_Page_Update_Notes::render();
	$html = ob_get_clean();
	$ok( 'the question', false !== strpos( $html, 'Zorbix Plan shows $49 a month on Zqtest Pricing and $59 a month on Zqtest Services. Which is correct?' ), substr( wp_strip_all_tags( $html ), 0, 900 ) );
	$ok( 'the price is marked', false !== strpos( $html, '<mark>$59</mark>' ) );

	$ok( 'a made-up amount is refused', ! $P::answer( $q[0], '12.00' ) );
	$ok( 'answering', $P::answer( $q[0], '49.00' ) );
	$drain();
	$ok( 'question gone', null === $ask( 'zorbix' ) );
	$s = $stale( $services );
	$ok( 'the other price is a stale claim', 1 === count( $s ) && false !== strpos( $s[0]->snippet, '$59' ), $s );
	$ok( 'the right page is not', ! $stale( $pricing ) );
	$row = $C::matches_on( $services );
	$ok( 'sentence', $row && false !== strpos( $C::sentence( $row[0] ), 'is $49 a month' ), $row ? $C::sentence( $row[0] ) : '' );
	ob_start();
	TWTAEO_Page_Update_Notes::render();
	$html = ob_get_clean();
	$ok( 'group heading', false !== strpos( $html, 'Zorbix Plan is $49 a month' ) && false !== strpos( $html, 'Change my answer' ) );

	$edit( $services, '<h3>Zorbix</h3><p>Only $59/mo</p>' );
	$ok( 'caught in other words too', 1 === count( $stale( $services ) ) );
	$late = $make( 'Zqtest Late', '<p>Get the Zorbix Plan for $59 a month.</p>' );
	$ok( 'caught on a new page at once', 1 === count( $stale( $late ) ) );
	$edit( $services, '<h3>Zorbix</h3><p>Only $49/mo</p>' );
	$ok( 'fixed page leaves the list', ! $stale( $services ) && 1 === count( $stale( $services, 'fixed' ) ) );

	// The price really changes: a third amount is a new question, and the answer turns.
	$edit( $pricing, '<h2>Zorbix Plan</h2><p>$69 a month</p>' );
	$q = $ask( 'zorbix' );
	$ok( 'new price asks again', $q && '49.00 69.00' === $q[1], $q ? $q[1] : 'none' );
	$P::answer( $q[0], '69.00' );
	$drain();
	$ok( 'now $49 is stale', 1 === count( $stale( $services ) ) && 1 === count( $stale( $late ) ), $stale( $services ) );
	$ids = array_keys( $P::answers() );
	$ok( 'one answer per name', 1 === count( $ids ), $ids );

	// Ignoring, taking back, and "all correct".
	$C::set_ignored( $stale( $services )[0]->id, true );
	$C::check_post( $services );
	$ok( 'an ignored place stays ignored', 1 === count( $stale( $services, 'ignored' ) ) );
	$P::undo( $ids[0] );
	$drain();
	$ok( 'taking the answer back asks again', null !== $ask( 'zorbix' ) && ! $stale( $late ) );
	$P::answer( $ask( 'zorbix' )[0], 'both' );
	$ok( 'all correct: no question, nothing stale', null === $ask( 'zorbix' ) && ! $stale( $late ) );
	$edit( $late, '<p>Get the Zorbix Plan for $39 a month.</p>' );
	$ok( 'a price it was not told about asks again', null !== $ask( 'zorbix' ) );

	// One page against itself: text and meta description.
	$self = $make( 'Zqtest Drain Unclogging', '<p>Zqtest Drain Unclogging costs $120.</p>' );
	update_post_meta( $self, '_twtaeo_meta_description', 'Zqtest Drain Unclogging for $95 in Tampa.' );
	$C::settle();
	$q = $ask( 'zqtest drain unclogging' );
	$ok( 'page text against meta description', $q && '95.00 120.00' === $q[1], $q ? $q[1] : 'none' );

	// Schema, FAQ, Elementor.
	$sch = $make( 'Zqtest Schema', '<h2>How much is the Mirvane Plan?</h2><p>It is $20 a month.</p><script type="application/ld+json">{"@type":"Product","name":"Mirvane Plan","offers":{"@type":"Offer","price":"25","priceCurrency":"USD"}}</script>' );
	$sc2 = $make( 'Zqtest Mirvane', '<h3>Mirvane Plan</h3><p>$20 a month</p>' );
	$P::check_post( $sch );
	$q = $ask( 'mirvane' );
	$ok( 'schema against text', $q && '20.00 25.00' === $q[1], $q ? $q[1] : wp_json_encode( $P::mentions( $sch ) ) );
	$el = $make( 'Zqtest Elementor', 'old copy' );
	update_post_meta( $el, '_elementor_edit_mode', 'builder' );
	update_post_meta( $el, '_elementor_data', wp_slash( wp_json_encode( array( array( 'elType' => 'section', 'elements' => array(
		array( 'widgetType' => 'price-table', 'settings' => array( 'heading' => 'Mirvane Plan', 'currency_symbol' => 'dollar', 'price' => '30', 'period' => 'Monthly' ) ),
		array( 'widgetType' => 'heading', 'settings' => array( 'title' => 'Quellor Plan', 'align' => 'center' ) ),
		array( 'widgetType' => 'text-editor', 'settings' => array( 'editor' => '<p>$88 a month</p>' ) ),
	) ) ) ) ) );
	$C::settle();
	$q = $ask( 'mirvane' );
	$ok( 'Elementor price table', $q && false !== strpos( $q[1], '30.00' ), $P::mentions( $el ) );
	$ok( 'Elementor heading and text', in_array( 'quellor', array_column( $P::mentions( $el ), 'name_key' ), true ), $P::mentions( $el ) );

	// The store's price.
	$dl = $make( 'Zqtest Audit Kit', '<p>All you need.</p>', array( 'post_type' => 'download' ) );
	$GLOBALS['edd_test'][ $dl ] = '250.00';
	$P::check_post( $dl );
	$say = $make( 'Zqtest Offer', '<p>The Zqtest Audit Kit is $199.</p>' );
	$q   = $ask( 'zqtest audit kit' );
	$ok( 'store against page', $q && '199.00 250.00' === $q[1], $q ? $q[1] : 'none' );
	ob_start();
	TWTAEO_Page_Update_Notes::render();
	$html = ob_get_clean();
	$ok( 'store named in the question', false !== strpos( $html, '$199 on Zqtest Offer and $250 in your store' ) );
	$P::answer( $q[0], '199.00' );
	$drain();
	$s = $stale( $dl );
	$ok( 'picking the page\'s price lists the product', 1 === count( $s ) && 'store' === $s[0]->location, $s );
	$GLOBALS['edd_test'][ $dl ] = '199.00';
	update_post_meta( $dl, 'edd_price', '199.00' );
	$C::settle();
	$ok( 'and changing the store price clears it', ! $stale( $dl ) && null === $ask( 'zqtest audit kit' ) );
	$desc = update_post_meta( $dl, '_twtaeo_meta_description', 'Yours for $149 today.' );
	$C::settle();
	$q = $ask( 'zqtest audit kit' );
	$ok( 'a product\'s own description needs no name', $q && '149.00 199.00' === $q[1], $q ? $q[1] : 'none' );

	// Going away.
	wp_update_post( array( 'ID' => $say, 'post_status' => 'draft' ) );
	$ok( 'a draft is not read', ! $P::mentions( $say ) );
	wp_delete_post( $sch, true );
	$ok( 'a deleted page is forgotten', ! $P::mentions( $sch ) );
	$t = microtime( true );
	$scan();
	$ok( 'a full scan agrees', null !== $ask( 'zorbix' ) && null !== $ask( 'zqtest audit kit' ) );
	echo 'Full scan: ' . round( microtime( true ) - $t, 1 ) . " s\n";
	foreach ( $P::open() as $c ) {
		if ( ! preg_match( '/zorbix|mirvane|quellor|zqtest/', $c['key'] ) ) {
			echo 'On this site: ' . $c['name'] . ' ' . implode( ' / ', array_keys( $c['amounts'] ) ) . "\n";
		}
	}
} finally {
	$cleanup();
}
echo "{$pass} passed, {$fail} failed\n";
