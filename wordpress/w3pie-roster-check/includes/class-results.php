<?php
/**
 * Fetches the weekly results that GitHub's Roster check publishes, and keeps
 * the latest copy in the database.
 *
 * @package W3PIE_Roster_Check
 */

namespace W3PIE\RosterCheck;

defined( 'ABSPATH' ) || exit;

/**
 * Results of the FCC roster check.
 */
final class Results {

	const DEFAULT_URL = 'https://raw.githubusercontent.com/pastorhudson/w3pie-callsigns/main/data/findings.json';
	const OPTION      = 'w3pie_roster_check_results';
	const STATUS      = 'w3pie_roster_check_status';
	const SECTIONS    = array( 'update', 'check', 'tidy', 'names' );

	/** Kinds of roster page change, in the order the Tools screen lists them. */
	const GROUPS = array(
		'call'     => 'New call signs',
		'class'    => 'License class changes',
		'gmrs'     => 'GMRS calls',
		'spelling' => 'Category spelling fixes',
		'name'     => 'Name corrections',
	);

	/**
	 * Check a decoded results document and keep only the fields we use, as
	 * plain strings. Anything else in the file is ignored.
	 *
	 * @param mixed $data Decoded JSON.
	 * @return array|null Clean results, or null when it isn't a results file.
	 */
	public static function parse( $data ) {
		if ( ! is_array( $data ) || ! isset( $data['version'], $data['generated'], $data['items'], $data['edits'] ) || 1 !== (int) $data['version'] ) {
			return null;
		}
		if ( ! is_array( $data['items'] ) || ! is_array( $data['edits'] ) ) {
			return null;
		}
		$str = static function ( $a, $k, $max = 300 ) {
			return isset( $a[ $k ] ) && is_scalar( $a[ $k ] ) ? substr( trim( (string) $a[ $k ] ), 0, $max ) : '';
		};
		$items = array();
		foreach ( array_slice( $data['items'], 0, 2000 ) as $item ) {
			if ( ! is_array( $item ) || ! in_array( $str( $item, 'section' ), self::SECTIONS, true ) || '' === $str( $item, 'text' ) ) {
				continue;
			}
			$url     = $str( $item, 'fcc_url', 500 );
			$items[] = array(
				'section' => $str( $item, 'section' ),
				'kind'    => $str( $item, 'kind', 40 ),
				'name'    => $str( $item, 'name', 120 ),
				'text'    => $str( $item, 'text', 500 ),
				'fcc_url' => self::is_fcc_url( $url ) ? $url : '',
			);
		}
		$edits = array();
		foreach ( array_slice( $data['edits'], 0, 2000 ) as $edit ) {
			if ( ! is_array( $edit ) || '' === $str( $edit, 'last', 120 ) || '' === $str( $edit, 'column', 60 ) ) {
				continue;
			}
			$clean   = array(
				'group'  => $str( $edit, 'group', 20 ),
				'row'    => isset( $edit['row'] ) ? (int) $edit['row'] : 0,
				'last'   => $str( $edit, 'last', 120 ),
				'first'  => $str( $edit, 'first', 120 ),
				'column' => $str( $edit, 'column', 60 ),
				'from'   => $str( $edit, 'from', 120 ),
				'to'     => $str( $edit, 'to', 120 ),
			);
			if ( ! isset( self::GROUPS[ $clean['group'] ] ) ) {
				$clean['group'] = self::group_for( $clean );
			}
			$edits[] = $clean;
		}
		$counts     = isset( $data['counts'] ) && is_array( $data['counts'] ) ? $data['counts'] : array();
		$not_listed = array();
		if ( isset( $data['not_checked'] ) && is_array( $data['not_checked'] ) ) {
			foreach ( array_slice( $data['not_checked'], 0, 200 ) as $name ) {
				if ( is_scalar( $name ) && '' !== trim( (string) $name ) ) {
					$not_listed[] = substr( trim( (string) $name ), 0, 120 );
				}
			}
		}
		$silent = array();
		if ( isset( $data['silent_keys'] ) && is_array( $data['silent_keys'] ) ) {
			foreach ( array_slice( $data['silent_keys'], 0, 200 ) as $name ) {
				if ( is_scalar( $name ) && '' !== trim( (string) $name ) ) {
					$silent[] = substr( trim( (string) $name ), 0, 120 );
				}
			}
		}
		return array(
			'silent_keys'    => $silent,
			'generated'      => $str( $data, 'generated', 40 ),
			'fcc_data_date'  => $str( $data, 'fcc_data_date', 20 ),
			'gmrs_data_date' => $str( $data, 'gmrs_data_date', 20 ),
			'members'        => isset( $counts['members'] ) ? (int) $counts['members'] : 0,
			'items'          => $items,
			'not_checked'    => $not_listed,
			'edits'          => $edits,
		);
	}

	/**
	 * The kind of an edit from a results file made before edits carried one.
	 *
	 * @param array $edit Edit.
	 * @return string One of the GROUPS keys.
	 */
	public static function group_for( $edit ) {
		$column = strtolower( $edit['column'] );
		if ( in_array( trim( $column ), array( 'last', 'first', 'name', 'last name', 'first name' ), true ) ) {
			return 'name';
		}
		if ( false !== strpos( $column, 'gmrs' ) ) {
			return 'gmrs';
		}
		if ( false !== strpos( $column, 'call' ) ) {
			return 'call';
		}
		$from = strtolower( preg_replace( '/[^a-z]/i', '', $edit['from'] ) );
		$to   = strtolower( preg_replace( '/[^a-z]/i', '', $edit['to'] ) );
		return ( strlen( $from ) >= 3 && 0 === strpos( $to, substr( $from, 0, 3 ) ) ) ? 'spelling' : 'class';
	}

	/**
	 * Only links to the FCC's own license pages are shown.
	 *
	 * @param string $url Address.
	 * @return bool
	 */
	public static function is_fcc_url( $url ) {
		return 1 === preg_match( '#^https://wireless2\.fcc\.gov/UlsApp/UlsSearch/license\.jsp\?licKey=\d+$#', (string) $url );
	}

	/**
	 * Mark each item as new or not, by comparing with the items seen before.
	 *
	 * @param array $results  Clean results.
	 * @param array $previous Previous clean results, or an empty array.
	 * @return array Results with 'new' => bool on each item.
	 */
	public static function mark_new( $results, $previous ) {
		$seen = array();
		if ( ! empty( $previous['items'] ) ) {
			foreach ( $previous['items'] as $item ) {
				$seen[ $item['text'] ] = true;
			}
		}
		$first = empty( $previous['items'] );
		foreach ( $results['items'] as &$item ) {
			// Carry the "new" mark forward while the same results are fetched again.
			if ( ! empty( $previous['generated'] ) && $previous['generated'] === $results['generated'] ) {
				$item['new'] = false;
				foreach ( $previous['items'] as $old ) {
					if ( $old['text'] === $item['text'] ) {
						$item['new'] = ! empty( $old['new'] );
						break;
					}
				}
			} else {
				$item['new'] = ! $first && ! isset( $seen[ $item['text'] ] );
			}
		}
		unset( $item );
		return $results;
	}

	/**
	 * The results URL to use.
	 *
	 * @return string
	 */
	public static function url() {
		$url = (string) get_option( 'w3pie_roster_check_url', '' );
		return '' !== $url && 0 === strpos( $url, 'https://' ) ? $url : self::DEFAULT_URL;
	}

	/**
	 * Links to the updated roster CSV that each check saves next to the
	 * results file: a page to view it on GitHub and a direct download.
	 *
	 * @param string $results_url Results file address.
	 * @return array Keys view and download; empty when the results file isn't findings.json.
	 */
	public static function roster_csv_links( $results_url = null ) {
		$url = null === $results_url ? self::url() : (string) $results_url;
		if ( ! preg_match( '#^(https://.+/)findings\.json$#', $url, $m ) ) {
			return array();
		}
		$download = $m[1] . 'roster.csv';
		$view     = $download;
		// raw.githubusercontent.com/OWNER/REPO/BRANCH/path -> github.com/OWNER/REPO/blob/BRANCH/path
		if ( preg_match( '#^https://raw\.githubusercontent\.com/([^/]+)/([^/]+)/([^/]+)/(.+)$#', $download, $g ) ) {
			$view = 'https://github.com/' . $g[1] . '/' . $g[2] . '/blob/' . $g[3] . '/' . $g[4];
		}
		return array(
			'view'     => $view,
			'download' => $download,
		);
	}

	/**
	 * The stored results, or an empty array before the first fetch.
	 *
	 * @return array
	 */
	public static function stored() {
		$results = get_option( self::OPTION, array() );
		return is_array( $results ) ? $results : array();
	}

	/**
	 * Download the latest results and store them.
	 *
	 * @return true|\WP_Error
	 */
	public static function fetch() {
		$headers = array( 'Accept' => 'application/json' );
		if ( defined( 'W3PIE_ROSTER_CHECK_GITHUB_TOKEN' ) && is_string( W3PIE_ROSTER_CHECK_GITHUB_TOKEN ) && '' !== W3PIE_ROSTER_CHECK_GITHUB_TOKEN && 0 === strpos( self::url(), 'https://raw.githubusercontent.com/' ) ) {
			$headers['Authorization'] = 'token ' . W3PIE_ROSTER_CHECK_GITHUB_TOKEN;
		}
		$response = wp_remote_get(
			self::url(),
			array(
				'timeout' => 20,
				'headers' => $headers,
			)
		);
		if ( is_wp_error( $response ) ) {
			return self::failed( __( 'Couldn\'t reach GitHub for the roster check results.', 'w3pie-roster-check' ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			/* translators: %d: HTTP status code */
			return self::failed( sprintf( __( 'GitHub answered with status %d for the roster check results.', 'w3pie-roster-check' ), $code ) );
		}
		$results = self::parse( json_decode( wp_remote_retrieve_body( $response ), true ) );
		if ( null === $results ) {
			return self::failed( __( 'The roster check results file wasn\'t in the expected form.', 'w3pie-roster-check' ) );
		}
		$previous = self::stored();
		$results  = self::mark_new( $results, $previous );
		$changed  = $results !== $previous;
		update_option( self::OPTION, $results, false );
		update_option(
			self::STATUS,
			array(
				'fetched' => time(),
				'error'   => '',
			),
			false
		);
		// Rewrite the report page only when the results changed, so each
		// twice-daily fetch doesn't add a page revision.
		if ( $changed || ! Report_Page::exists() || Report_Page::needs_rename() || Report_Page::outdated() ) {
			Report_Page::refresh( $results );
		}
		return true;
	}

	/**
	 * Remember a failed fetch.
	 *
	 * @param string $message What went wrong.
	 * @return \WP_Error
	 */
	private static function failed( $message ) {
		$status          = get_option( self::STATUS, array() );
		$status          = is_array( $status ) ? $status : array();
		$status['error'] = $message;
		$status['tried'] = time();
		update_option( self::STATUS, $status, false );
		return new \WP_Error( 'w3pie_roster_check_fetch', $message );
	}
}
