<?php
/**
 * Duplicate FAQ schema alert, in a real WordPress.
 *
 *   wp eval-file tests/faq-detector/duplicates.php --user=<admin>
 *
 * Needs a site that answers its own URL, the FAQ Detector module on, and
 * Schema & Structured Data for WP active for the parts that use it. Creates
 * pages and deletes them at the end.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
$fails = 0;
$ids   = array();
$check = function ( $label, $ok, $more = '' ) use ( &$fails ) {
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . ( $ok ? '' : ' ' . wp_json_encode( $more ) ) . "\n";
	$fails += $ok ? 0 : 1;
};
$json = function ( $q ) {
	return wp_json_encode( array( '@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => array( array( '@type' => 'Question', 'name' => $q, 'acceptedAnswer' => array( '@type' => 'Answer', 'text' => 'Yes.' ) ) ) ) );
};
$html = function ( $q ) use ( $json ) {
	return "<!-- wp:html -->\n<script type=\"application/ld+json\">" . $json( $q ) . "</script>\n<!-- /wp:html -->";
};
$page = function ( $content ) use ( &$ids ) {
	$id    = wp_insert_post( wp_slash( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Dup test ' . count( $ids ), 'post_content' => $content ) ) );
	$ids[] = $id;
	TWTAEO_FAQ_Duplicates::check_touched(); // As at the end of a request.
	return $id;
};
$dup  = function ( $id ) {
	$all = TWTAEO_FAQ_Duplicates::open();
	return isset( $all[ $id ] ) ? $all[ $id ] : null;
};
$end  = array( 'TWTAEO_FAQ_Duplicates', 'check_touched' );
$pair = array( array( 'question' => 'One?', 'answer' => 'Yes.' ), array( 'question' => 'Two?', 'answer' => 'No.' ) );
$text = '<!-- wp:details --><details class="wp-block-details"><summary>One?</summary><p>Yes.</p></details><!-- /wp:details --><!-- wp:details --><details class="wp-block-details"><summary>Two?</summary><p>No.</p></details><!-- /wp:details -->';

$id = $page( $text );
$check( 'a visible FAQ without schema is no duplicate', null === $dup( $id ) );
TWTAEO_FAQ_Detector::save_generated( $id, $pair );
$end();
$check( 'one schema is no duplicate', null === $dup( $id ) );
$check( 'the live page agrees', TWTAEO_FAQ_Duplicates::check_page( $id ) && null === $dup( $id ), $dup( $id ) );

// Ours first, then a second one in a Custom HTML block.
wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $text . $html( 'Second?' ) ) ) );
$end();
$d = $dup( $id );
$check( 'ours, then Custom HTML: warned on save', $d && array( 'aeo' => 1, 'content' => 1 ) === $d['sources'] && ! $d['confirmed'], $d );
$ok = TWTAEO_FAQ_Duplicates::check_page( $id );
$d  = $dup( $id );
$check( 'confirmed on the live page', $ok && $d && array( 'aeo' => 1, 'content' => 1 ) === $d['sources'] && $d['confirmed'], array( $ok, $d ) );
$end();
wp_update_post( array( 'ID' => $id, 'post_title' => 'Renamed' ) );
$end();
$check( 'an unrelated save keeps what the live page showed', $dup( $id ) && $dup( $id )['confirmed'] );
$check( 'the menu shows a mark', false !== strpos( TWTAEO_FAQ_Duplicates::menu_badge(), '>!</span>' ) );
$check( 'and the menu title still gives the same screen IDs', sanitize_title( 'TWT AEO' . TWTAEO_FAQ_Duplicates::menu_badge() ) === 'twt-aeo' );
TWTAEO_Custom_Schema_Writer::delete( $id, 'FAQPage' );
$end();
$check( 'removing ours clears it', null === $dup( $id ), $dup( $id ) );

// Another one first, then ours.
$id = $page( $text . $html( 'First?' ) );
$check( 'Custom HTML alone is no duplicate', null === $dup( $id ) );
TWTAEO_FAQ_Detector::save_generated( $id, $pair );
$end();
$check( 'Custom HTML, then ours: warned', null !== $dup( $id ) );
wp_trash_post( $id );
$end();
$check( 'a trashed page is dropped', null === $dup( $id ) );

$id = $page( $html( 'A?' ) . $html( 'B?' ) );
$check( 'two in the content', $dup( $id ) && array( 'content' => 2 ) === $dup( $id )['sources'], $dup( $id ) );
$id = $page( '<!-- <script type="application/ld+json">' . $json( 'Old?' ) . '</script> -->' . $html( 'New?' ) );
$check( 'commented-out schema does not count', null === $dup( $id ), $dup( $id ) );
$id = $page( '<div itemscope itemtype="https://schema.org/FAQPage"><p>x</p></div>' . $html( 'New?' ) );
$check( 'microdata counts', $dup( $id ) && array( 'content' => 2 ) === $dup( $id )['sources'], $dup( $id ) );

// Printed by something no known place shows.
$post = get_post( $page( $text ) );
$seen = TWTAEO_FAQ_Duplicates::read_html( '<script type="application/ld+json">' . $json( 'X?' ) . '</script><script class="yoast-schema-graph" type="application/ld+json">{"@graph":[{"@type":["WebPage","FAQPage"],"mainEntity":[{"@id":"#q"}]},{"@type":"Thing","isPartOf":{"@type":"FAQPage","@id":"#f"}}]}</script>', $post );
$check( 'unknown and Yoast copies are told apart, references skipped', array( 'other' => 1, 'yoast' => 1 ) === $seen, $seen );

if ( defined( 'SASWP_VERSION' ) ) {
	$id = $page( $text . $html( 'Mine?' ) );
	update_post_meta( $id, 'saswp_custom_schema_field', wp_slash( $json( 'Theirs?' ) ) );
	$end();
	$check( 'schema plugin and Custom HTML', $dup( $id ) && array( 'content' => 1, 'saswp' => 1 ) === $dup( $id )['sources'], $dup( $id ) );
	$ok = TWTAEO_FAQ_Duplicates::check_page( $id );
	$check( 'confirmed on the live page', $ok && $dup( $id ) && $dup( $id )['confirmed'] && array( 'content' => 1, 'saswp' => 1 ) === $dup( $id )['sources'], array( $ok, $dup( $id ) ) );
	delete_post_meta( $id, 'saswp_custom_schema_field' );
	$end();
	$check( 'emptying the schema plugin\'s box clears it', null === $dup( $id ) );

	$id = $page( $text );
	update_post_meta( $id, 'saswp_custom_schema_field', wp_slash( '<script type="application/ld+json">' . $json( 'A?' ) . '</script><script type="application/ld+json">' . $json( 'B?' ) . '</script>' ) );
	$end();
	$check( 'the box with two script tags', $dup( $id ) && array( 'saswp' => 2 ) === $dup( $id )['sources'], $dup( $id ) );
	$preview = TWTAEO_Owner_Actions::faq_preview( array( 'post_id' => $id ) );
	$check( 'connector warns before adding another', is_array( $preview ) && ! empty( $preview['duplicate_warning'] ), $preview );
	$status = TWTAEO_Abilities::faq_schema_status( array() );
	$check( 'connector lists duplicates', in_array( $id, wp_list_pluck( $status['duplicate_faq_schema'], 'post_id' ), true ) );
} else {
	echo "skip Schema & Structured Data for WP is not active\n";
}

// The weekly sweep finds what was there before the plugin looked.
update_option( TWTAEO_FAQ_Duplicates::OPTION, array() );
delete_option( TWTAEO_FAQ_Duplicates::STATE );
TWTAEO_FAQ_Duplicates::maybe_sweep();
for ( $i = 0; $i < 40; $i++ ) {
	TWTAEO_FAQ_Duplicates::run();
	$state = get_option( TWTAEO_FAQ_Duplicates::STATE );
	if ( null === $state['cursor'] && ! $state['queue'] ) {
		break;
	}
}
$check( 'the sweep finds existing pages and finishes', $dup( $id ) || ! defined( 'SASWP_VERSION' ), array( $i, $state ) );
$check( 'nothing left scheduled forever', null === $state['cursor'] && ! $state['queue'], $state );

foreach ( $ids as $id ) {
	wp_delete_post( $id, true );
}
$end();
$check( 'deleted pages are dropped', ! array_intersect( $ids, array_keys( TWTAEO_FAQ_Duplicates::open() ) ) );
echo $fails ? "\n$fails failed\n" : "\nAll passed\n";
