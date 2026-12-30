<?php
/** wp eval-file tests/update-notes/matcher.php (also runs without WordPress). */
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}
if ( ! class_exists( 'TWTAEO_Stale_Matcher' ) ) {
	require dirname( __DIR__, 2 ) . '/includes/class-stale-matcher.php';
}
$fail = 0;
$n    = 0;
foreach ( json_decode( file_get_contents( __DIR__ . '/matcher-cases.json' ), true ) as $c ) {
	++$n;
	if ( TWTAEO_Stale_Matcher::contains( $c['phrase'], $c['html'] ) !== $c['match'] ) {
		++$fail;
		echo 'FAIL ', wp_json_like( $c ), ' ', TWTAEO_Stale_Matcher::compile( $c['phrase'] )['regex'] ?? 'null', "\n";
	}
}
foreach ( array( '49' => 'number', '1,299' => 'number', '$5' => 'short', '$49' => '', '  ' => 'empty', '???' => 'empty', str_repeat( 'a', 201 ) => 'long' ) as $p => $want ) {
	++$n;
	if ( TWTAEO_Stale_Matcher::problem( (string) $p ) !== $want ) {
		++$fail;
		echo "FAIL problem($p)\n";
	}
}
$text = str_repeat( 'word ', 2500 ) . 'It costs $49 a month today. ' . str_repeat( 'word ', 2500 );
$norm = TWTAEO_Stale_Matcher::normalize( $text );
$hit  = TWTAEO_Stale_Matcher::find( TWTAEO_Stale_Matcher::compile( '$49 a month' ), $norm );
$snip = TWTAEO_Stale_Matcher::snippet( $norm, $hit );
++$n;
if ( false === strpos( $snip, '$49 a month' ) || mb_strlen( $snip ) > 130 ) {
	++$fail;
	echo "FAIL snippet: $snip\n";
}
$t = microtime( true );
for ( $i = 0; $i < 100; $i++ ) {
	TWTAEO_Stale_Matcher::find( TWTAEO_Stale_Matcher::compile( "word plan $i costs \$4$i a month" ), $norm, strtolower( $norm ) );
}
$norm = TWTAEO_Stale_Matcher::normalize( $text );
printf( "%d cases, %d failed; 100 phrases on 5,000 words: %.1f ms\n", $n, $fail, 1000 * ( microtime( true ) - $t ) );
function wp_json_like( $v ) {
	return json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
}
