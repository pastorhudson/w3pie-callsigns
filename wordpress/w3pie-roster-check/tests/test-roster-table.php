<?php
use W3PIE\RosterCheck\Roster_Table;

function w3pie_test_page() {
	return <<<HTML
<!-- wp:heading -->
<h2 class="wp-block-heading">Members of UARC – W3PIE</h2>
<!-- /wp:heading -->

<!-- wp:table {"className":"is-style-stripes"} -->
<figure class="wp-block-table is-style-stripes"><table class="has-fixed-layout"><thead><tr><th>#</th><th>Last</th><th>First</th><th>Call</th><th>GMRS</th><th>Category</th><th>Anniversary</th></tr></thead><tbody><tr><td>1</td><td>Aesoph</td><td>Michael</td><td>KC3GMG</td><td></td><td>General</td><td></td></tr><tr><td>2</td><td>Alviar</td><td>Tony</td><td>KA3VOR</td><td>WRWQ734</td><td>Extra</td><td></td></tr><tr><td>3</td><td>Barchiesi</td><td>Stephen</td><td><strong>KB3IVK</strong></td><td></td><td>Genera;</td><td>2/4/2026</td></tr><tr><td>4</td><td>O&#8217;Neil</td><td>Mary&nbsp;Ann</td><td>KD3ONE</td><td></td><td>Technitian</td><td></td></tr><tr><td>5</td><td>Poland</td><td>Harold</td><td>KB3OQH</td><td></td><td>Advanced</td><td></td></tr><tr><td>6</td><td>Poland</td><td>Harold</td><td>KB3OQH</td><td></td><td>Advanced</td><td></td></tr></tbody></table></figure>
<!-- /wp:table -->

<!-- wp:paragraph -->
<p>Not all members are pictured.</p>
<!-- /wp:paragraph -->
HTML;
}

return array(
	'finds the table and headings' => function () {
		$t = Roster_Table::find( w3pie_test_page() );
		T::ok( null !== $t, 'table found' );
		T::same( 3, $t['headings']['call'], 'call column' );
		T::same( 7, count( $t['rows'] ), 'rows with heading' );
		T::same( "O’Neil", $t['rows'][4][1]['text'], 'entity decoded' );
		T::same( 'Mary Ann', $t['rows'][4][2]['text'], 'nbsp to space' );
	},
	'skips a table without a Call column' => function () {
		$html = '<table><tr><th>Date</th><th>Event</th></tr><tr><td>1</td><td>x</td></tr></table>' . w3pie_test_page();
		$t    = Roster_Table::find( $html );
		T::ok( null !== $t && $t['start'] > 0, 'second table chosen' );
		T::same( null, Roster_Table::find( '<p>No table</p>' ), 'no table' );
	},
	'changes only the edited cells' => function () {
		$page = w3pie_test_page();
		$out  = Roster_Table::apply(
			$page,
			array(
				array( 'last' => 'Aesoph', 'first' => 'Michael', 'column' => 'GMRS', 'from' => '', 'to' => 'WRBB222' ),
				array( 'last' => 'Barchiesi', 'first' => 'Stephen', 'column' => 'Call', 'from' => 'KB3IVK', 'to' => 'W3SB' ),
				array( 'last' => 'Barchiesi', 'first' => 'Stephen', 'column' => 'Category', 'from' => 'Genera;', 'to' => 'Extra' ),
				array( 'last' => "O’Neil", 'first' => 'Mary Ann', 'column' => 'Category', 'from' => 'Technitian', 'to' => 'Technician' ),
			)
		);
		foreach ( $out['results'] as $n => $r ) {
			T::same( 'applied', $r['status'], "edit $n " . $r['reason'] );
		}
		$want = str_replace(
			array(
				'<td>KC3GMG</td><td></td>',
				'<td><strong>KB3IVK</strong></td><td></td><td>Genera;</td>',
				'<td>KD3ONE</td><td></td><td>Technitian</td>',
			),
			array(
				'<td>KC3GMG</td><td>WRBB222</td>',
				'<td><strong>W3SB</strong></td><td></td><td>Extra</td>',
				'<td>KD3ONE</td><td></td><td>Technician</td>',
			),
			$page
		);
		T::same( $want, $out['content'], 'only those cells changed, formatting kept' );
	},
	'never overwrites a hand edit' => function () {
		$out = Roster_Table::apply(
			w3pie_test_page(),
			array( array( 'last' => 'Alviar', 'first' => 'Tony', 'column' => 'Category', 'from' => 'General', 'to' => 'Extra' ) )
		);
		T::same( 'done', $out['results'][0]['status'], 'already says Extra' );
		$out = Roster_Table::apply(
			w3pie_test_page(),
			array( array( 'last' => 'Alviar', 'first' => 'Tony', 'column' => 'Category', 'from' => 'Technician', 'to' => 'General' ) )
		);
		T::same( 'skipped', $out['results'][0]['status'], 'page has something else' );
		T::same( 'the page now has "Extra"', $out['results'][0]['reason'], 'reason' );
		T::same( w3pie_test_page(), $out['content'], 'page unchanged' );
	},
	'skips unclear rows and columns' => function () {
		$out = Roster_Table::apply(
			w3pie_test_page(),
			array(
				array( 'last' => 'Poland', 'first' => 'Harold', 'column' => 'Call', 'from' => 'KB3OQH', 'to' => 'W3HP' ),
				array( 'last' => 'Nobody', 'first' => 'Here', 'column' => 'Call', 'from' => 'K3X', 'to' => 'K3Y' ),
				array( 'last' => 'Aesoph', 'first' => 'Michael', 'column' => 'Phone', 'from' => '', 'to' => '1' ),
			)
		);
		T::same( 'no single row for this member', $out['results'][0]['reason'], 'two Harold Polands' );
		T::same( 'no single row for this member', $out['results'][1]['reason'], 'not on page' );
		T::same( 'the table has no "Phone" column', $out['results'][2]['reason'], 'no column' );
		T::same( w3pie_test_page(), $out['content'], 'page unchanged' );
	},
	'escapes new text' => function () {
		$out = Roster_Table::apply(
			w3pie_test_page(),
			array( array( 'last' => 'Aesoph', 'first' => 'Michael', 'column' => 'Call', 'from' => 'KC3GMG', 'to' => '<b>x</b>' ) )
		);
		T::ok( false !== strpos( $out['content'], '<td>&lt;b&gt;x&lt;/b&gt;</td>' ), 'escaped' );
	},
	'name column instead of last and first' => function () {
		$html = '<table><tr><th>Name</th><th>Call Sign</th></tr><tr><td>Ron Hudson</td><td>N3RON</td></tr></table>';
		$out  = Roster_Table::apply( $html, array( array( 'last' => 'Hudson', 'first' => 'Ron', 'column' => 'Call Sign', 'from' => 'N3RON', 'to' => 'W3RH' ) ) );
		T::same( '<table><tr><th>Name</th><th>Call Sign</th></tr><tr><td>Ron Hudson</td><td>W3RH</td></tr></table>', $out['content'], 'name column' );
	},
);
