<?php
use W3PIE\RosterCheck\Roster_Table;
use W3PIE\RosterCheck\Results;

return array(
	'name corrections are their own kind' => function () {
		T::same( 'Name corrections', Results::GROUPS['name'], 'label' );
		T::same( 'name', Results::group_for( array( 'column' => 'Last', 'from' => 'Mathews', 'to' => 'Matthews' ) ), 'Last column' );
		T::same( 'name', Results::group_for( array( 'column' => 'Name', 'from' => 'Bill Mathews', 'to' => 'Bill Matthews' ) ), 'Name column' );
	},
	'applies a name correction' => function () {
		$edit = array( 'group' => 'name', 'last' => 'Aesoph', 'first' => 'Michael', 'column' => 'Last', 'from' => 'Aesoph', 'to' => 'Aesophe' );
		$out  = Roster_Table::apply( w3pie_test_page(), array( $edit ) );
		T::same( 'applied', $out['results'][0]['status'], 'applied' );
		T::ok( false !== strpos( $out['content'], '<td>1</td><td>Aesophe</td><td>Michael</td>' ), 'cell changed' );
		$again = Roster_Table::apply( $out['content'], array( $edit ) );
		T::same( 'done', $again['results'][0]['status'], 'already done is recognised' );
	},
	'finds a renamed member for their other changes' => function () {
		$name = array( 'group' => 'name', 'last' => 'Aesoph', 'first' => 'Michael', 'column' => 'Last', 'from' => 'Aesoph', 'to' => 'Aesophe' );
		$call = array( 'group' => 'call', 'last' => 'Aesoph', 'first' => 'Michael', 'column' => 'Call', 'from' => 'KC3GMG', 'to' => 'W3MA' );
		$page = Roster_Table::apply( w3pie_test_page(), array( $name ) )['content'];
		$out  = Roster_Table::apply( $page, array( 1 => $call ), array( $name, $call ) );
		T::same( 'applied', $out['results'][1]['status'], 'call applied after the rename' );
		$both = Roster_Table::apply( w3pie_test_page(), array( $name, $call ) );
		T::same( array( 'applied', 'applied' ), array_column( $both['results'], 'status' ), 'both at once' );
		T::ok( false !== strpos( $both['content'], '<td>Aesophe</td><td>Michael</td><td>W3MA</td>' ), 'both cells' );
	},
	'fixes a name by hand' => function () {
		$out = Roster_Table::rename( w3pie_test_page(), 'alviar|tony|1', 'Alvear', 'Anthony', 'KA3VOR' );
		T::same( '', $out['error'], 'no error' );
		T::ok( $out['changed'], 'changed' );
		T::same( 'Tony Alviar', $out['name'], 'old name' );
		T::ok( false !== strpos( $out['content'], '<td>2</td><td>Alvear</td><td>Anthony</td><td>KA3VOR</td>' ), 'cells' );
		$m = Roster_Table::rename( w3pie_test_page(), 'barchiesi|stephen|1', 'Barchiesi', 'Steve' );
		T::ok( false !== strpos( $m['content'], '<td>Barchiesi</td><td>Steve</td><td><strong>KB3IVK</strong></td>' ), 'other cells untouched' );
		$same = Roster_Table::rename( w3pie_test_page(), 'alviar|tony|1', 'Alviar', 'Tony' );
		T::ok( ! $same['changed'] && '' === $same['error'], 'no change' );
	},
	'refuses a bad name change' => function () {
		$out = Roster_Table::rename( w3pie_test_page(), 'alviar|tony|1', 'Aesoph', 'Michael' );
		T::same( 'Michael Aesoph is already on the roster', $out['error'], 'duplicate' );
		T::same( w3pie_test_page(), $out['content'], 'unchanged' );
		$out = Roster_Table::rename( w3pie_test_page(), 'alviar|tony|1', ' ', 'Tony' );
		T::same( 'a last name is needed', $out['error'], 'needs last' );
		$out = Roster_Table::rename( w3pie_test_page(), 'alviar|tony|1', 'Alvear', 'Tony', 'W3OLD' );
		T::ok( false !== strpos( $out['error'], 'another call sign' ), 'row changed' );
		$out = Roster_Table::rename( w3pie_test_page(), 'alviar|tony|1', 'Evil<b>', 'X' );
		T::ok( false !== strpos( $out['content'], '<td>Evil&lt;b&gt;</td>' ), 'escaped' );
	},
);
