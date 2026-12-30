<?php
/** php tests/update-notes/prices.php (runs without WordPress). What the price reader finds, and what it must leave alone. */
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}
foreach ( array( 'TWTAEO_Stale_Matcher' => 'stale-matcher', 'TWTAEO_Price_Reader' => 'price-reader' ) as $c => $f ) {
	if ( ! class_exists( $c ) ) {
		require dirname( __DIR__, 2 ) . "/includes/class-{$f}.php";
	}
}
$known = array();
foreach ( array( 'Pro Plan', 'Basic', 'Agency Plan', 'Drain Cleaning', 'Water Heater Repair', 'Logo design' ) as $n ) {
	$e = TWTAEO_Price_Reader::name( $n );
	$known[ $e[0] ] = array( $e[1], $e[2] );
}
$e = TWTAEO_Price_Reader::name( 'Hoodie', true );
$known[ $e[0] ] = array( $e[1], $e[2] );

// html => "key currency amount unit from", sorted, comma separated.
$cases = array(
	'<p>The Pro Plan is $49 a month.</p>'                                      => 'pro $49 month 0',
	'<p>Pro Plan: $49/mo</p>'                                                  => 'pro $49 month 0',
	'<h3>Pro</h3><p>$49/month</p><ul><li>5 sites</li></ul>'                    => 'pro $49 month 0',
	'<h3>Pro Plan</h3><p>For teams.</p><p><strong>$49</strong> per month</p>' => 'pro $49 month 0',
	'<p>Basic Plan is $19, the Pro Plan is $49 and the Agency Plan is $99.</p>' => 'agency $99  0,basic $19  0,pro $49  0',
	'<p>Get $49 for the Pro Plan today.</p>'                                   => 'pro $49  0',
	'<p>Only $49 per month for the Pro Plan.</p>'                              => 'pro $49 month 0',
	'<p>Pro Plan was $59, now $49.</p>'                                        => 'pro $49  0',
	'<p>Pro Plan <del>$59</del> $49</p>'                                       => 'pro $49  0',
	'<p>Pro Plan: $49/mo billed annually</p>'                                  => 'pro $49 month paid yearly 0',
	'<p>Drain cleaning starts at $99.</p>'                                     => 'drain cleaning $99  1',
	'<p>Water heater repair costs $1,299.00 one-time.</p>'                     => 'water heater repair $1299 once 0',
	'<p>Pro Plan 49,99 € pro Monat</p>'                                        => 'pro €49.99  0',
	'<p>Pro Plan: EUR 49</p>'                                                  => 'pro €49  0',
	'<p>Pro Plan: $49 CAD</p>'                                                 => 'pro C$49  0',
	'<h2>How much does the Pro Plan cost?</h2><p>It costs $49 per month.</p>'  => 'pro $49 month 0',
	'<table><tr><th>Plan</th><th>Price</th></tr><tr><td>Basic</td><td>$19</td></tr><tr><td>Pro</td><td>$49</td></tr></table>' => 'basic $19  0,pro $49  0',
	'<table><tr><th></th><th>Basic</th><th>Pro</th></tr><tr><td>Price</td><td>$19/mo</td><td>$49/mo</td></tr></table>' => 'basic $19 month 0,pro $49 month 0',
	'<table><tr><th>Plan</th><th>Monthly</th><th>Yearly</th></tr><tr><td>Pro</td><td>$49</td><td>$490</td></tr></table>' => 'pro $49 month 0,pro $490 year 0',
	'<p>Hoodie for $45 in the shop.</p>'                                       => 'hoodie $45  0',
	'<p>AEO Ultimate Pro Plan is $49.</p>'                                     => 'pro $49  0',
	'<p>Pro Plan - $49 - our best seller</p>'                                  => 'pro $49  0',
	'<p>&#36;49 Pro Plan</p>'                                                  => 'pro $49  0',
	// Nothing to report.
	'<p>Rivalsoft offers more. The Rivalsoft Pro Plan is $139.</p>'            => '',
	'<p>Pro Plan customers save $20.</p>'                                      => '',
	'<p>The Pro Plan includes a $99 audit.</p>'                                => '',
	'<p>Pro Plan: $49 off</p>'                                                 => '',
	'<p>Pro Plan setup fee: $99</p>'                                           => '',
	'<p>Pro Plan $49-$99</p>'                                                  => '',
	'<p>Pro Plan costs $49 to $99.</p>'                                        => '',
	'<p>Drain cleaning is popular. A call-out is $80.</p>'                     => '',
	'<p>Pro results for $49.</p>'                                              => '',
	'<p>Free shipping on orders over $50. Drain Cleaning.</p>'                 => '',
	'<h3>Pro Plan</h3><p>Great.</p><h3>Audit</h3><p>$500</p>'                  => '',
	'<p>Logo design clients raised $2 million.</p>'                            => '',
	'<p>In 2024 the Pro Plan had 49 users.</p>'                                => '',
);
$fail = 0;
foreach ( $cases as $html => $want ) {
	$got = array();
	foreach ( TWTAEO_Price_Reader::read( $html, $known, array( 'aeo ultimate' ) ) as $m ) {
		$got[] = $m['key'] . ' ' . $m['currency'] . $m['amount'] . ' ' . $m['unit'] . ' ' . $m['from'];
	}
	sort( $got );
	$got = implode( ',', $got );
	if ( $got !== $want ) {
		++$fail;
		echo "FAIL {$html}\n   got [{$got}]\n  want [{$want}]\n";
	}
}
$names = array(
	'<h3>Pro</h3><p>$49/month</p>'                    => 'pro',
	'<p>Website Care Plan: $99/mo</p>'                => 'website care',
	'<p>Our Growth Plan is $49 a month.</p>'          => 'growth',
	'<p>Audit - $250</p>'                             => 'audit',
	'<h2>Our pricing</h2><p>$49</p>'                  => '',
	'<h2>Why choose us?</h2><p>$49</p>'               => '',
	'<table><tr><td>Sitemap audit</td><td>$250</td></tr></table>' => 'sitemap audit',
	'<p>No prices here. Pro Plan.</p>'                => '',
);
foreach ( $names as $html => $want ) {
	$got = implode( ',', array_keys( TWTAEO_Price_Reader::discover( $html ) ) );
	if ( $got !== $want ) {
		++$fail;
		echo "FAIL discover {$html}\n   got [{$got}] want [{$want}]\n";
	}
}
$t = microtime( true );
TWTAEO_Price_Reader::read( str_repeat( '<p>The Pro Plan is $49 a month and drain cleaning starts at $99 for most homes in town.</p>', 2000 ), $known );
$ms = round( 1000 * ( microtime( true ) - $t ) );
echo count( $cases ) + count( $names ) - $fail, ' passed, ', $fail, " failed; 2,000 priced paragraphs in {$ms} ms\n";
