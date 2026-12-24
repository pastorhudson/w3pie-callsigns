<?php
use W3PIE\RosterCheck\Roster_Print;

function w3pie_test_brand() {
	return array( 'club' => 'Uniontown Amateur Radio Club', 'call' => 'W3PIE', 'place' => 'Uniontown, Pennsylvania', 'site' => 'w3pie.org', 'date' => 'December 24, 2026' );
}

/** Text drawn in a PDF, from its compressed page streams. */
function w3pie_pdf_text( $pdf ) {
	$text = '';
	preg_match_all( '#stream\n(.*?)\nendstream#s', $pdf, $m );
	foreach ( $m[1] as $s ) {
		$raw = @gzuncompress( $s );
		if ( false !== $raw && preg_match_all( '#\((.*?)\) Tj#s', $raw, $t ) ) {
			$text .= implode( "\n", $t[1] ) . "\n";
		}
	}
	return $text;
}

/** A roster with $n members, the last of them silent keys when $sk. */
function w3pie_big_roster( $n, $sk = 0 ) {
	$rows = '';
	for ( $i = 1; $i <= $n; $i++ ) {
		$cat   = $i > $n - $sk ? 'Silent Key' : ( 0 === $i % 3 ? 'Extra' : 'General' );
		$rows .= sprintf( '<tr><td>%d</td><td>Last%03d</td><td>First</td><td>K3A%03d</td><td></td><td>%s</td><td></td></tr>', $i, $i, $i, $cat );
	}
	return '<table><thead><tr><th>#</th><th>Last</th><th>First</th><th>Call</th><th>GMRS</th><th>Category</th><th>Anniversary</th></tr></thead><tbody>' . $rows . '</tbody></table>';
}

return array(
	'makes a PDF of the roster' => function () {
		$print = new Roster_Print( w3pie_test_page(), w3pie_test_brand() );
		$pdf   = $print->render();
		T::same( '%PDF-1.4', substr( $pdf, 0, 8 ), 'is a PDF' );
		T::ok( false !== strpos( $pdf, '%%EOF' ), 'complete' );
		T::same( 6, $print->count(), 'members counted' );
		$text = w3pie_pdf_text( $pdf );
		foreach ( array( 'W3PIE Membership Roster', 'Aesoph', 'KC3GMG', 'WRWQ734', 'Printed December 24, 2026', 'Page 1 of 1', 'LAST', 'ANNIVERSARY', 'w3pie.org' ) as $want ) {
			T::ok( false !== strpos( $text, $want ), 'shows ' . $want );
		}
		T::ok( false === strpos( $text, '>#<' ) && false === strpos( $text, '(#)' ), 'no # column' );
		T::ok( false !== strpos( $text, "O\x92Neil" ), 'curly apostrophe kept' );
	},
	'carries on over pages with the headings again' => function () {
		$pdf  = ( new Roster_Print( w3pie_big_roster( 116 ), w3pie_test_brand() ) )->render();
		$text = w3pie_pdf_text( $pdf );
		T::ok( false !== strpos( $text, 'Page 3 of 3' ), 'three pages' );
		T::same( 3, substr_count( $text, 'ANNIVERSARY' ), 'headings on each page' );
		T::same( 2, substr_count( $text, 'continued' ), 'continued on later pages' );
		T::ok( false !== strpos( $text, 'Last116' ), 'last member' );
	},
	'lists silent keys at the end' => function () {
		$print = new Roster_Print( w3pie_big_roster( 20, 2 ), w3pie_test_brand() );
		$text  = w3pie_pdf_text( $print->render() );
		T::same( 18, $print->count(), 'silent keys not counted' );
		T::ok( false !== strpos( $text, 'SILENT KEYS' ), 'section' );
		T::ok( false !== strpos( $text, 'First Last019, K3A019' ), 'named with call' );
		T::ok( false === strpos( $text, "Last019\n" ), 'not in the table' );
	},
	'copes with no roster table' => function () {
		$pdf = ( new Roster_Print( '<p>Nothing here</p>', w3pie_test_brand() ) )->render();
		T::ok( false !== strpos( w3pie_pdf_text( $pdf ), 'No roster table was found' ), 'says so' );
	},
);
