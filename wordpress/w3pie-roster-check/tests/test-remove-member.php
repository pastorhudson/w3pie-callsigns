<?php
use W3PIE\RosterCheck\Roster_Table;

return array(
	'picks tell same-named rows apart' => function () {
		$picks = array_column( Roster_Table::choices( w3pie_test_page() ), '_pick' );
		T::same( 'aesoph|michael|1', $picks[0], 'first' );
		T::same( array( 'poland|harold|1', 'poland|harold|2' ), array_slice( $picks, 4 ), 'two rows for one name' );
	},
	'removes a member and renumbers' => function () {
		$out = Roster_Table::remove_row( w3pie_test_page(), 'alviar|tony|1', 'KA3VOR' );
		T::same( '', $out['error'], 'no error' );
		T::same( 'Tony Alviar', $out['name'], 'name' );
		$m = Roster_Table::members( $out['content'] );
		T::same( array( 'Aesoph', 'Barchiesi', "O\u{2019}Neil", 'Poland', 'Poland' ), array_column( $m, '_last' ), 'row gone' );
		T::same( array( '1', '2', '3', '4', '5' ), array_column( $m, '#' ), 'renumbered' );
		T::ok( false === strpos( $out['content'], 'KA3VOR' ), 'call gone' );
		T::ok( false !== strpos( $out['content'], '<!-- /wp:table -->' ) && false !== strpos( $out['content'], 'Not all members are pictured.' ), 'rest of the page kept' );
	},
	'removes the second of two same-named rows' => function () {
		$out = Roster_Table::remove_row( w3pie_test_page(), 'poland|harold|2' );
		T::same( '', $out['error'], 'no error' );
		T::same( 5, count( Roster_Table::members( $out['content'] ) ), 'one left' );
	},
	'leaves the page alone when the row changed' => function () {
		$out = Roster_Table::remove_row( w3pie_test_page(), 'alviar|tony|1', 'W3OLD' );
		T::same( w3pie_test_page(), $out['content'], 'unchanged' );
		T::ok( false !== strpos( $out['error'], 'another call sign (KA3VOR)' ), 'says why' );
		$out = Roster_Table::remove_row( w3pie_test_page(), 'nobody|here|1' );
		T::same( 'that member is no longer on the roster page', $out['error'], 'missing' );
		T::same( w3pie_test_page(), $out['content'], 'unchanged' );
		$out = Roster_Table::remove_row( 'no table', 'alviar|tony|1' );
		T::ok( '' !== $out['error'], 'no table' );
	},
);
