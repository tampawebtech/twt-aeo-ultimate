<?php
/**
 * FAQ detection in Details blocks. Runs without WordPress:
 *
 *     php tests/faq-detector/details-blocks.php
 */

define( 'ABSPATH', __DIR__ );

$meta   = array();
$stored = array();

function wp_strip_all_tags( $text ) {
	$text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text );
	return trim( strip_tags( $text ) );
}
function has_block( $name, $post ) {
	return false !== strpos( $post->post_content, '<!-- wp:' . preg_replace( '/^core\//', '', $name ) . ' ' );
}
function get_post_meta( $id, $key = '', $single = false ) {
	global $meta;
	return '' === $key ? array() : ( $meta[ $key ] ?? '' );
}
function update_post_meta( $id, $key, $value ) {
	global $meta;
	$meta[ $key ] = $value;
}
function get_permalink( $id ) {
	return 'https://example.com/page/';
}
function wp_json_encode( $data ) {
	return json_encode( $data );
}
function is_wp_error( $thing ) {
	return false;
}
class TWTAEO_Scan_Store {
	const META_SCHEMA = '_schema';
}
class TWTAEO_Custom_Schema_Writer {
	public static function get_by_type( $id, $type ) {
		return $GLOBALS['stored'];
	}
	public static function save( $id, $type, $json ) {
		$GLOBALS['stored'] = json_decode( $json, true );
		return true;
	}
}

require dirname( __DIR__, 2 ) . '/includes/class-faq-detector.php';

$fails = 0;
function check( $label, $ok ) {
	global $fails;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . "\n";
	$fails += $ok ? 0 : 1;
}
function page( $content ) {
	return (object) array( 'ID' => 1, 'post_type' => 'page', 'post_content' => $content );
}
function details( $q, $a ) {
	return "<!-- wp:details -->\n<details class=\"wp-block-details\"><summary>$q</summary><!-- wp:paragraph -->\n$a\n<!-- /wp:paragraph --></details>\n<!-- /wp:details -->\n";
}
function questions( $post ) {
	return array_column( TWTAEO_FAQ_Detector::extract_qa_pairs( $post ), 'question' );
}

$headings = "<h2>Is it the spindle or the belt?</h2>\n<p>The belt is usually the first suspect on this head.</p>\n<h2>Should you repair or replace it?</h2>\n<p>A rebuild is usually the better choice for most shops.</p>\n";
$faq      = details( 'How long does it take?', '<p>Most take 5 to 10 days.</p>' ) . details( 'Do you offer a warranty?', '<p>Yes.</p>' );

// Before this check existed, the two section titles were published as the FAQ.
$post = page( $headings . $faq );
check( 'Details questions win over question-style section titles', array( 'How long does it take?', 'Do you offer a warranty?' ) === questions( $post ) );
$pairs = TWTAEO_FAQ_Detector::extract_qa_pairs( $post );
check( 'short answers are kept', 'Yes.' === $pairs[1]['answer'] );
$scan = TWTAEO_FAQ_Detector::scan( $post );
check( 'scan reports the method and count', 'details' === $scan['method'] && 2 === $scan['qa_count'] && $scan['needs_schema'] );

$pairs = TWTAEO_FAQ_Detector::extract_qa_pairs( page( details( 'What&#8217;s <strong>included</strong> &amp; why?', "<p>First.</p><p>Second.</p><ul><li>One</li><li>Two</li></ul>" ) . details( 'Is it open?', '<p>Yes&nbsp;now.</p>' ) ) );
check( 'question is plain text with entities decoded', "What\u{2019}s included & why?" === $pairs[0]['question'] );
check( 'whole answer is read, words not run together', 'First. Second. One Two' === $pairs[0]['answer'] && 'Yes now.' === $pairs[1]['answer'] );

check( 'headings still work without Details blocks', 2 === count( questions( page( $headings ) ) ) );
check( 'one Details question is not a FAQ section', 'Is it the spindle or the belt?' === questions( page( $headings . details( 'Only one?', '<p>Yes.</p>' ) ) )[0] );
check( 'summaries that are not questions are ignored', array() === questions( page( details( 'Full specifications', '<p>Long list.</p>' ) . details( 'Shipping', '<p>Two days.</p>' ) ) ) );
check( 'nested: inner questions are read, the group is not', array( 'A one?', 'B two?' ) === questions( page( '<details open><summary>Questions?</summary>' . details( 'A one?', '<p>Aa.</p>' ) . details( 'B two?', '<p>Bb.</p>' ) . '</details>' ) ) );
check( 'unclosed or empty Details do no harm', array() === questions( page( '<details><summary>Broken?</summary><p>x' . '<details><summary>Empty?</summary></details>' ) ) );

// A stored FAQ is compared with, and kept in step with, the Details questions.
$drift = TWTAEO_FAQ_Detector::drift( $post );
check( 'no stored FAQ, no drift', 'none' === $drift['state'] );
TWTAEO_FAQ_Detector::save_generated( 1, array( array( 'question' => 'Is it the spindle or the belt?', 'answer' => 'Old.' ), array( 'question' => 'Should you repair or replace it?', 'answer' => 'Old.' ) ) );
$drift = TWTAEO_FAQ_Detector::drift( $post );
check( 'schema built from section titles is reported as changed, not gone', 'changed' === $drift['state'] && 2 === count( $drift['added'] ) && 2 === count( $drift['removed'] ) );
$drift = TWTAEO_FAQ_Detector::sync_generated( $post, true );
check( 'plugin-written schema is brought in step on save', 'in_sync' === $drift['state'] );
$stored['mainEntity'][0]['name'] = 'Written by hand?';
TWTAEO_FAQ_Detector::sync_generated( $post, true );
check( 'hand-edited schema is not overwritten', 'Written by hand?' === $stored['mainEntity'][0]['name'] );

// Optional: files or saved pages to read, for checking real content.
foreach ( array_slice( $argv, 1 ) as $file ) {
	echo "\n" . basename( $file ) . "\n  " . implode( "\n  ", questions( page( file_get_contents( $file ) ) ) ) . "\n";
}

echo $fails ? "\n$fails failed\n" : "\nAll passed\n";
exit( $fails ? 1 : 0 );
