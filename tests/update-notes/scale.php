<?php
/**
 * Test 28: 20,000 posts and 30 phrases, in batches as WP-Cron runs them.
 * Local sites only. Rows are inserted directly, marked by post_name, and
 * removed at the end.
 *
 *   wp eval-file tests/update-notes/scale.php --user=<admin>
 */

if ( ! defined( 'ABSPATH' ) || false === strpos( home_url(), '.local' ) ) {
	exit( "Local sites only.\n" );
}
add_filter( 'pre_http_request', static function () {
	return new WP_Error( 'blocked', 'blocked in tests' );
} );

global $wpdb;
$N    = 'TWTAEO_Update_Notes';
$C    = 'TWTAEO_Stale_Claims';
$keep = array( $C::INDEX => get_option( $C::INDEX, null ), $C::STATE => get_option( $C::STATE, null ) );
$drop = static function () use ( $wpdb ) {
	$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_name LIKE 'un-scale-%'" );
};
$drop();
$expected = 0;
try {
	$lorem = str_repeat( 'Plain words about plans, prices and service with a number like 2049 or $149 in them. ', 40 );
	for ( $i = 0; $i < 20000; $i += 500 ) {
		$values = array();
		for ( $j = $i; $j < $i + 500; $j++ ) {
			$old = 0 === $j % 100; // 200 posts state one of the retired prices.
			$expected += $old ? 1 : 0;
			$values[] = $wpdb->prepare( "( 1, %s, %s, 'UN scale', '', 'publish', %s, 'page', %s, %s, '', '', '' )", '2025-01-01 00:00:00', '2025-01-01 00:00:00', 'un-scale-' . $j, '2025-01-01 00:00:00', '2025-01-01 00:00:00' );
			$values[ count( $values ) - 1 ] = str_replace( "'UN scale'", "'UN scale', " . $wpdb->prepare( '%s', $lorem . ( $old ? 'It is $' . ( 301 + ( $j / 100 ) % 30 ) . ' now.' : '' ) ), $values[ count( $values ) - 1 ] );
		}
		$wpdb->query( "INSERT INTO {$wpdb->posts} ( post_author, post_date, post_date_gmt, post_title, post_content, post_excerpt, post_status, post_name, post_type, post_modified, post_modified_gmt, to_ping, pinged, post_content_filtered ) VALUES " . implode( ',', $values ) ); // phpcs:ignore
	}
	echo 'posts: ' . $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_name LIKE 'un-scale-%'" ) . ' ' . $wpdb->last_error . "\n";

	$src = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'UN scale source', 'post_content' => 'x' ) );
	for ( $g = 0; $g < 3; $g++ ) {
		$phrases = array();
		for ( $k = 0; $k < 10; $k++ ) {
			$phrases[] = '$' . ( 301 + 10 * $g + $k );
		}
		$N::add_note( $src, 'Prices ' . $g, '', $phrases );
	}
	$C::settle();
	echo 'phrases: ' . count( $C::index() ) . "\n";

	$total = microtime( true );
	$longest = 0;
	$batches = 0;
	while ( 'running' === $C::state()['status'] && $batches < 60 ) {
		$t = microtime( true );
		$C::run_batch( 5 ); // A tight budget, so batches really have to hand over.
		$longest = max( $longest, microtime( true ) - $t );
		++$batches;
		echo TWTAEO_Page_Update_Notes::progress_percent( $C::state() ) . '% ';
	}
	printf( "\n%s in %d batches, %.1f s, longest batch %.1f s (budget 5), peak %d MB\n", $C::state()['status'], $batches, microtime( true ) - $total, $longest, memory_get_peak_usage() / 1048576 );
	echo 'matches: ' . $C::count() . ", expected $expected\n";

	$one = (int) $wpdb->get_var( "SELECT ID FROM {$wpdb->posts} WHERE post_name = 'un-scale-100'" );
	$t   = microtime( true );
	$C::check_post( $one );
	printf( "check on save, 30 phrases: %.1f ms\n", 1000 * ( microtime( true ) - $t ) );
} finally {
	if ( ! empty( $src ) ) {
		wp_delete_post( $src, true );
	}
	$drop();
	$C::settle();
	$C::stop();
	foreach ( $keep as $o => $v ) {
		null === $v ? delete_option( $o ) : update_option( $o, $v );
	}
	$wpdb->query( 'TRUNCATE ' . $C::table() );
	delete_transient( 'twtaeo_stale_posts' );
	wp_cache_flush();
}
