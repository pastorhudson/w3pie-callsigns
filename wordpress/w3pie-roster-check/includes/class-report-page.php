<?php
/**
 * The private "AA Roster Changes" page: only logged-in editors and
 * administrators can see it.
 *
 * @package W3PIE_Roster_Check
 */

namespace W3PIE\RosterCheck;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the private report page up to date.
 */
final class Report_Page {

	const OPTION = 'w3pie_roster_check_page';

	/** "AA" sorts the page first in the Pages list. */
	const TITLE = 'AA Roster Changes';

	/** Bump when the page's layout changes, so pages written before are redrawn. */
	const LAYOUT = 3;

	/** The title used before; a page still called this is renamed. */
	const OLD_TITLE = 'Roster Changes';

	const TITLES = array(
		'update' => 'Update the roster',
		'check'  => 'Please check',
		'tidy'   => 'Spelling fixed in the updated roster',
		'names'  => 'Name spelled differently at the FCC (roster not changed)',
	);

	/**
	 * The report as HTML, wrapped in one Custom HTML block so the block editor
	 * accepts it as it is.
	 *
	 * @param array  $results   Clean results.
	 * @param string $admin_url Address of the Tools screen, for the apply link.
	 * @param array  $csv       Links to the updated roster CSV (view, download).
	 * @return string
	 */
	public static function render( $results, $admin_url = '', $csv = array() ) {
		$h   = static function ( $s ) {
			return htmlspecialchars( (string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		};
		$out = array();
		if ( empty( $results['items'] ) && empty( $results['generated'] ) ) {
			$out[] = '<p>No results from the roster check yet.</p>';
		} else {
			$facts = array();
			if ( ! empty( $results['generated'] ) ) {
				$facts[] = 'Checked ' . $h( substr( $results['generated'], 0, 10 ) );
			}
			if ( ! empty( $results['members'] ) ) {
				$facts[] = $h( $results['members'] ) . ' roster rows';
			}
			if ( ! empty( $results['fcc_data_date'] ) ) {
				$facts[] = 'FCC data of ' . $h( $results['fcc_data_date'] );
			}
			$out[] = '<p>' . implode( ', ', $facts ) . '. This page is private: only signed-in editors and administrators can see it.</p>';
			$any   = false;
			foreach ( self::TITLES as $section => $title ) {
				$lines = array();
				foreach ( $results['items'] as $item ) {
					if ( $item['section'] !== $section ) {
						continue;
					}
					$text = $h( $item['text'] );
					if ( ! empty( $item['new'] ) ) {
						$text = '<strong>New:</strong> ' . $text;
					}
					if ( '' !== $item['fcc_url'] ) {
						$text .= ' (<a href="' . $h( $item['fcc_url'] ) . '" target="_blank" rel="noopener">FCC</a>)';
					}
					$lines[] = '<li>' . $text . '</li>';
				}
				if ( $lines ) {
					$any   = true;
					$out[] = '<h2>' . $h( $title ) . ' (' . count( $lines ) . ')</h2>';
					$out[] = "<ul>\n" . implode( "\n", $lines ) . "\n</ul>";
				}
			}
			if ( ! $any ) {
				$out[] = '<p>Everyone on the roster matches the FCC data.</p>';
			}
			if ( ! empty( $results['not_checked'] ) ) {
				$out[] = '<p>Not checked (no call sign on the roster): ' . $h( implode( ', ', $results['not_checked'] ) ) . '.</p>';
			}
			if ( ! empty( $results['silent_keys'] ) ) {
				$out[] = '<p>Silent keys (not checked): ' . $h( implode( ', ', $results['silent_keys'] ) ) . '.</p>';
			}
			if ( ! empty( $csv['view'] ) && ! empty( $csv['download'] ) ) {
				$out[] = '<p>The whole roster with these changes applied: <a href="' . $h( $csv['view'] ) . '" target="_blank" rel="noopener">view roster.csv on GitHub</a> or <a href="' . $h( $csv['download'] ) . '">download it</a>.</p>';
			}
			if ( ! empty( $results['edits'] ) && '' !== $admin_url ) {
				$out[] = '<p><a href="' . $h( $admin_url ) . '">Review and apply these changes to the roster page</a> (Tools &gt; Roster Manager).</p>';
			}
		}
		return "<!-- wp:html -->\n" . implode( "\n", $out ) . "\n<!-- /wp:html -->";
	}

	/**
	 * Is the report page there (not missing or in the trash)?
	 *
	 * @return bool
	 */
	public static function exists() {
		$id   = (int) get_option( self::OPTION, 0 );
		$post = $id ? get_post( $id ) : null;
		return $post && 'page' === $post->post_type && 'trash' !== $post->post_status;
	}

	/**
	 * Does the page still have the old title?
	 *
	 * @return bool
	 */
	public static function needs_rename() {
		$post = self::exists() ? get_post( (int) get_option( self::OPTION, 0 ) ) : null;
		return $post && self::OLD_TITLE === $post->post_title;
	}

	/**
	 * Was the page written by an older layout of this plugin?
	 *
	 * @return bool
	 */
	public static function outdated() {
		return (int) get_option( self::OPTION . '_layout', 1 ) < self::LAYOUT;
	}

	/**
	 * The report page's ID, making the page (private) if it's missing.
	 *
	 * @return int 0 when it couldn't be made.
	 */
	public static function page_id() {
		if ( self::exists() ) {
			return (int) get_option( self::OPTION, 0 );
		}
		$id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'private',
				'post_title'   => self::TITLE,
				'post_name'    => 'roster-changes',
				'post_content' => self::render( array() ),
			),
			true
		);
		if ( is_wp_error( $id ) || ! $id ) {
			return 0;
		}
		update_option( self::OPTION, (int) $id, false );
		return (int) $id;
	}

	/**
	 * Write the latest results to the page. The page is always kept private,
	 * even if someone published it by mistake.
	 *
	 * @param array $results Clean results.
	 */
	public static function refresh( $results ) {
		$id = self::page_id();
		if ( ! $id ) {
			return;
		}
		$update = array(
			'ID'           => $id,
			'post_status'  => 'private',
			'post_content' => self::render( $results, admin_url( 'tools.php?page=w3pie-roster-check' ), Results::roster_csv_links() ),
		);
		// Rename a page that still has the old title. A title someone chose
		// themselves is left alone.
		$post = get_post( $id );
		if ( $post && self::OLD_TITLE === $post->post_title ) {
			$update['post_title'] = self::TITLE;
		}
		wp_update_post( $update );
		update_option( self::OPTION . '_layout', self::LAYOUT, false );
		do_action( 'litespeed_purge_post', $id );
	}
}
