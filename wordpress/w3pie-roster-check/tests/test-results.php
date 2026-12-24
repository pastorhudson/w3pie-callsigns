<?php
use W3PIE\RosterCheck\Results;
use W3PIE\RosterCheck\Report_Page;

function w3pie_test_doc() {
	return array(
		'version'       => 1,
		'generated'     => '2026-12-28T14:10:00Z',
		'fcc_data_date' => '2026-12-27',
		'counts'        => array( 'members' => 116, 'updates' => 2, 'checks' => 1 ),
		'items'         => array(
			array( 'section' => 'update', 'kind' => 'call_changed', 'name' => 'Richard McKinney', 'text' => 'Richard McKinney: new call sign W5RTM → NI3N', 'fcc_url' => 'https://wireless2.fcc.gov/UlsApp/UlsSearch/license.jsp?licKey=5274451' ),
			array( 'section' => 'update', 'kind' => 'class_changed', 'name' => 'Eric Bachinski', 'text' => 'Eric Bachinski (KC3QBT): Technician → General <script>', 'fcc_url' => 'https://evil.example/x' ),
			array( 'section' => 'check', 'kind' => 'not_found', 'name' => 'Carl Fry', 'text' => "Carl Fry: KC3NONE isn't in the FCC amateur license data", 'fcc_url' => '' ),
			array( 'section' => 'bogus', 'text' => 'dropped' ),
			'not an item',
		),
		'not_checked'   => array( 'Cathy Hart' ),
		'edits'         => array(
			array( 'row' => 50, 'last' => 'McKinney', 'first' => 'Richard', 'column' => 'Call', 'from' => 'W5RTM', 'to' => 'NI3N' ),
			array( 'last' => '', 'column' => 'Call' ),
		),
	);
}

return array(
	'parse keeps only what it uses' => function () {
		$r = Results::parse( w3pie_test_doc() );
		T::same( 3, count( $r['items'] ), 'bad items dropped' );
		T::same( 1, count( $r['edits'] ), 'bad edit dropped' );
		T::same( '', $r['items'][1]['fcc_url'], 'non-FCC link dropped' );
		T::same( 116, $r['members'], 'members' );
		T::same( null, Results::parse( array( 'version' => 2 ) ), 'wrong version' );
		T::same( null, Results::parse( 'x' ), 'not an array' );
	},
	'edit kinds, with a fallback for older files' => function () {
		$doc            = w3pie_test_doc();
		$doc['edits']   = array(
			array( 'group' => 'gmrs', 'last' => 'A', 'column' => 'GMRS', 'from' => '', 'to' => 'WR1' ),
			array( 'last' => 'B', 'column' => 'Call', 'from' => 'K3X', 'to' => 'W3X' ),
			array( 'last' => 'C', 'column' => 'Category', 'from' => 'Technitian', 'to' => 'Technician' ),
			array( 'last' => 'D', 'column' => 'Category', 'from' => 'Technician', 'to' => 'General' ),
			array( 'last' => 'E', 'column' => 'Category', 'from' => '', 'to' => 'Extra' ),
			array( 'last' => 'F', 'column' => 'GMRS', 'from' => 'WR2', 'to' => 'WR3' ),
			array( 'group' => 'bogus', 'last' => 'G', 'column' => 'Call', 'from' => 'K3Y', 'to' => 'K3Z' ),
		);
		$r = Results::parse( $doc );
		T::same( array( 'gmrs', 'call', 'spelling', 'class', 'class', 'gmrs', 'call' ), array_column( $r['edits'], 'group' ), 'groups' );
	},
	'marks new items' => function () {
		$old           = Results::parse( w3pie_test_doc() );
		$first         = Results::mark_new( $old, array() );
		T::same( false, $first['items'][0]['new'], 'nothing is new the first time' );
		$doc           = w3pie_test_doc();
		$doc['generated'] = '2027-01-04T14:10:00Z';
		$doc['items'][] = array( 'section' => 'check', 'text' => 'Valerie Sesler: N3YSX expires 2027-02-21' );
		$next          = Results::mark_new( Results::parse( $doc ), $first );
		T::same( array( false, false, false, true ), array_column( $next['items'], 'new' ), 'only the new one' );
		$again = Results::mark_new( Results::parse( $doc ), $next );
		T::same( array( false, false, false, true ), array_column( $again['items'], 'new' ), 'kept on a refetch of the same results' );
	},
	'report page html' => function () {
		$r    = Results::mark_new( Results::parse( w3pie_test_doc() ), array() );
		$r['items'][2]['new'] = true;
		$html = Report_Page::render( $r, 'https://example.test/wp-admin/tools.php?page=w3pie-roster-check' );
		T::ok( 0 === strpos( $html, "<!-- wp:html -->\n" ), 'custom html block' );
		T::ok( false !== strpos( $html, '<h2>Update the roster (2)</h2>' ), 'section heading' );
		T::ok( false !== strpos( $html, 'Technician → General &lt;script&gt;' ), 'escaped' );
		T::ok( false !== strpos( $html, '<li><strong>New:</strong> Carl Fry' ), 'new mark' );
		T::ok( false !== strpos( $html, 'licKey=5274451" target="_blank"' ), 'fcc link' );
		T::ok( false !== strpos( $html, 'Not checked (no call sign on the roster): Cathy Hart.' ), 'not checked' );
		T::ok( false !== strpos( $html, 'tools.php?page=w3pie-roster-check">Review and apply' ), 'apply link' );
		T::ok( false !== strpos( Report_Page::render( array() ), 'No results from the roster check yet.' ), 'empty' );
	},
	'fetch stores results and keeps the page private' => function () {
		wp_test_reset();
		$GLOBALS['wp_test']['response'] = array( 'code' => 200, 'body' => json_encode( w3pie_test_doc() ), 'headers' => array() );
		T::same( true, Results::fetch(), 'fetched' );
		T::same( Results::DEFAULT_URL, $GLOBALS['wp_test']['requests'][0][0], 'default url' );
		$id   = get_option( Report_Page::OPTION );
		$page = get_post( $id );
		T::same( 'private', $page->post_status, 'private page' );
		T::same( 'AA Roster Changes', $page->post_title, 'title' );
		T::ok( false !== strpos( $page->post_content, 'W5RTM → NI3N' ), 'content written' );
		T::ok( false !== strpos( $page->post_content, 'data/roster.csv' ), 'roster csv linked on the report page' );
		$writes = count( $GLOBALS['wp_test']['actions'] );
		T::same( Report_Page::LAYOUT, get_option( Report_Page::OPTION . '_layout' ), 'layout stored' );
		// Someone publishes it by mistake; the same results come again: no rewrite.
		$page->post_status = 'publish';
		Results::fetch();
		T::same( $writes, count( $GLOBALS['wp_test']['actions'] ), 'no new revision for the same results' );
		$doc              = w3pie_test_doc();
		$doc['generated'] = '2027-01-04T14:10:00Z';
		$GLOBALS['wp_test']['response']['body'] = json_encode( $doc );
		Results::fetch();
		T::same( 'private', get_post( $id )->post_status, 'made private again' );
		T::ok( in_array( array( 'litespeed_purge_post', $id ), $GLOBALS['wp_test']['actions'], true ), 'cache purged' );
	},
	'renames the old title, keeps a chosen one' => function () {
		wp_test_reset();
		$id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'private', 'post_title' => 'Roster Changes', 'post_content' => '' ) );
		update_option( Report_Page::OPTION, $id );
		$GLOBALS['wp_test']['response'] = array( 'code' => 200, 'body' => json_encode( w3pie_test_doc() ), 'headers' => array() );
		Results::fetch();
		T::same( 'AA Roster Changes', get_post( $id )->post_title, 'old title renamed' );
		// The same results again still renames a page someone set back.
		get_post( $id )->post_title = 'Roster Changes';
		Results::fetch();
		T::same( 'AA Roster Changes', get_post( $id )->post_title, 'renamed on a refetch too' );
		get_post( $id )->post_title = 'Club roster report';
		$doc              = w3pie_test_doc();
		$doc['generated'] = '2027-01-04T14:10:00Z';
		$GLOBALS['wp_test']['response']['body'] = json_encode( $doc );
		Results::fetch();
		T::same( 'Club roster report', get_post( $id )->post_title, 'chosen title kept' );
	},
	'redraws a page from an older layout' => function () {
		wp_test_reset();
		$GLOBALS['wp_test']['response'] = array( 'code' => 200, 'body' => json_encode( w3pie_test_doc() ), 'headers' => array() );
		Results::fetch();
		$id = get_option( Report_Page::OPTION );
		get_post( $id )->post_content = 'old layout';
		update_option( Report_Page::OPTION . '_layout', 1 );
		Results::fetch();
		T::ok( false !== strpos( get_post( $id )->post_content, 'data/roster.csv' ), 'redrawn with the same results' );
	},
	'fetch failures are remembered' => function () {
		wp_test_reset();
		$GLOBALS['wp_test']['response'] = array( 'code' => 404, 'body' => '', 'headers' => array() );
		T::ok( is_wp_error( Results::fetch() ), 'error' );
		T::same( 'GitHub answered with status 404 for the roster check results.', get_option( Results::STATUS )['error'], 'message' );
		$GLOBALS['wp_test']['response'] = array( 'code' => 200, 'body' => '{"hello":1}', 'headers' => array() );
		T::ok( is_wp_error( Results::fetch() ), 'not a results file' );
		T::same( array(), Results::stored(), 'nothing stored' );
	},
	'silent keys on the report page' => function () {
		$doc                = w3pie_test_doc();
		$doc['silent_keys'] = array( 'Bob Evans', array( 'bad' ) );
		$r                  = Results::parse( $doc );
		T::same( array( 'Bob Evans' ), $r['silent_keys'], 'parsed' );
		T::ok( false !== strpos( Report_Page::render( $r ), '<p>Silent keys (not checked): Bob Evans.</p>' ), 'shown' );
	},
	'roster csv links' => function () {
		T::same(
			array(
				'view'     => 'https://github.com/pastorhudson/w3pie-callsigns/blob/main/data/roster.csv',
				'download' => 'https://raw.githubusercontent.com/pastorhudson/w3pie-callsigns/main/data/roster.csv',
			),
			Results::roster_csv_links( Results::DEFAULT_URL ),
			'default'
		);
		T::same( array( 'view' => 'https://example.test/r/roster.csv', 'download' => 'https://example.test/r/roster.csv' ), Results::roster_csv_links( 'https://example.test/r/findings.json' ), 'other host' );
		T::same( array(), Results::roster_csv_links( 'https://example.test/other.json' ), 'not findings.json' );
		$html = Report_Page::render( Results::parse( w3pie_test_doc() ), '', Results::roster_csv_links( Results::DEFAULT_URL ) );
		T::ok( false !== strpos( $html, 'blob/main/data/roster.csv" target="_blank" rel="noopener">view roster.csv on GitHub</a> or <a href="https://raw.githubusercontent.com/pastorhudson/w3pie-callsigns/main/data/roster.csv">download it</a>' ), 'links on the page' );
		T::ok( false === strpos( Report_Page::render( Results::parse( w3pie_test_doc() ) ), 'roster.csv' ), 'no links when none given' );
	},
	'only https results urls' => function () {
		wp_test_reset();
		update_option( 'w3pie_roster_check_url', 'http://example.test/x.json' );
		T::same( Results::DEFAULT_URL, Results::url(), 'http refused' );
		update_option( 'w3pie_roster_check_url', 'https://example.test/x.json' );
		T::same( 'https://example.test/x.json', Results::url(), 'https kept' );
	},
);
