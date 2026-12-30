// node tests/update-notes/matcher.test.js
const m = require( '../../admin/assets/js/stale-matcher.js' );
const cases = require( './matcher-cases.json' );
m.decode = ( t ) => t.replace( /&#36;/g, '$' ).replace( /&nbsp;/g, '\u00a0' ).replace( /&eacute;/g, 'é' );
let fail = 0;
for ( const c of cases ) {
	if ( m.contains( c.phrase, c.html ) !== c.match ) {
		fail++;
		console.log( 'FAIL', JSON.stringify( c ), String( m.compile( c.phrase ) ) );
	}
}
console.log( cases.length + ' cases, ' + fail + ' failed' );
process.exit( fail ? 1 : 0 );
