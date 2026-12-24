<?php
use W3PIE\RosterCheck\Roster_Table;

return array(
	'lists members' => function () {
		$m = Roster_Table::members( w3pie_test_page() );
		T::same( 6, count( $m ), 'six rows' );
		T::same( array( 'Barchiesi', 'Stephen', 'KB3IVK', 'Genera;' ), array( $m[2]['_last'], $m[2]['_first'], $m[2]['call'], $m[2]['category'] ), 'cells by heading' );
	},
	'adds a member in order and renumbers' => function () {
		$out = Roster_Table::add_row(
			w3pie_test_page(),
			array( 'last' => 'Baker', 'first' => 'Ann', 'call' => 'KC3NEW', 'gmrs' => '', 'category' => 'Technician', 'anniversary' => '12/24/2026' )
		);
		T::same( '', $out['error'], 'no error' );
		$m = Roster_Table::members( $out['content'] );
		T::same( 7, count( $m ), 'seven rows' );
		T::same( array( 'Aesoph', 'Alviar', 'Baker', 'Barchiesi' ), array_slice( array_column( $m, '_last' ), 0, 4 ), 'alphabetical' );
		T::same( array( '1', '2', '3', '4', '5', '6', '7' ), array_column( $m, '#' ), 'renumbered' );
		T::same( array( 'KC3NEW', 'Technician', '12/24/2026' ), array( $m[2]['call'], $m[2]['category'], $m[2]['anniversary'] ), 'values' );
		T::ok( false !== strpos( $out['content'], '<tr><td>3</td><td>Baker</td><td>Ann</td><td>KC3NEW</td><td></td><td>Technician</td><td>12/24/2026</td></tr>' ), 'same markup as its neighbors' );
		T::ok( false !== strpos( $out['content'], '<!-- /wp:table -->' ), 'block kept' );
	},
	'adds at the end' => function () {
		$out = Roster_Table::add_row( w3pie_test_page(), array( 'last' => 'Zook', 'first' => 'Al', 'call' => 'W3ZZ' ) );
		$m   = Roster_Table::members( $out['content'] );
		T::same( 'Zook', $m[6]['_last'], 'last row' );
		T::same( '7', $m[6]['#'], 'numbered' );
	},
	'escapes and refuses duplicates' => function () {
		$out = Roster_Table::add_row( w3pie_test_page(), array( 'last' => 'Aesoph', 'first' => 'Michael', 'call' => 'K3X' ) );
		T::same( 'Michael Aesoph is already on the roster', $out['error'], 'duplicate' );
		T::same( w3pie_test_page(), $out['content'], 'unchanged' );
		$out = Roster_Table::add_row( w3pie_test_page(), array( 'last' => '', 'first' => 'Al' ) );
		T::same( 'a last name is needed', $out['error'], 'needs last' );
		$out = Roster_Table::add_row( w3pie_test_page(), array( 'last' => 'Evil<script>', 'first' => 'X' ) );
		T::ok( false !== strpos( $out['content'], '<td>Evil&lt;script&gt;</td>' ), 'escaped' );
	},
	'silent key sets the category' => function () {
		$out = Roster_Table::apply( w3pie_test_page(), array( array( 'last' => 'Alviar', 'first' => 'Tony', 'column' => 'Category', 'from' => 'Extra', 'to' => 'Silent Key' ) ) );
		T::same( 'applied', $out['results'][0]['status'], 'applied' );
		T::ok( false !== strpos( $out['content'], '<td>KA3VOR</td><td>WRWQ734</td><td>Silent Key</td>' ), 'category set' );
	},
	'leaves a # column with other text alone' => function () {
		$page = str_replace( '<td>2</td><td>Alviar</td>', '<td>2a</td><td>Alviar</td>', w3pie_test_page() );
		T::same( $page, Roster_Table::renumber( $page ), 'not renumbered' );
	},
);
