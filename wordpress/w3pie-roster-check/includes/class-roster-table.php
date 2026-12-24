<?php
/**
 * Finds the roster table in a page's content and changes single cells in it.
 *
 * Only the text inside the cells being changed is replaced. Everything else in
 * the page stays exactly as it was, byte for byte, so the block editor still
 * sees a valid Table block.
 *
 * @package W3PIE_Roster_Check
 */

namespace W3PIE\RosterCheck;

defined( 'ABSPATH' ) || exit;

/**
 * Pure functions: no WordPress calls, so they can be tested on their own.
 */
final class Roster_Table {

	const CALL_HEADINGS = array( 'call', 'call sign', 'callsign' );

	/**
	 * Normalize text for comparing: no tags, entities decoded, single spaces, lower case.
	 *
	 * @param string $html Cell HTML or plain text.
	 * @return string
	 */
	public static function text( $html ) {
		$text = html_entity_decode( strip_tags( str_ireplace( array( '<br>', '<br/>', '<br />' ), ' ', (string) $html ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( '/[\s\x{00A0}]+/u', ' ', $text );
		return trim( (string) $text );
	}

	/**
	 * Name text for matching rows: letters and digits only, lower case.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function key( $text ) {
		return (string) preg_replace( '/[^a-z0-9]/', '', strtolower( self::text( $text ) ) );
	}

	/**
	 * The cells of every row of one table.
	 *
	 * @param string $content Page content.
	 * @param int    $start   Offset of the table's opening tag.
	 * @param int    $end     Offset just after its closing tag.
	 * @return array List of rows; each row a list of cells with keys start, end (inner HTML offsets in $content), html, text.
	 */
	public static function rows( $content, $start, $end ) {
		$table = substr( $content, $start, $end - $start );
		$rows  = array();
		if ( ! preg_match_all( '#<tr\b[^>]*>(.*?)</tr\s*>#is', $table, $trs, PREG_OFFSET_CAPTURE ) ) {
			return $rows;
		}
		foreach ( $trs[1] as $tr ) {
			list( $inner, $offset ) = $tr;
			$cells                  = array();
			if ( preg_match_all( '#<(td|th)\b[^>]*>(.*?)</\1\s*>#is', $inner, $tds, PREG_OFFSET_CAPTURE ) ) {
				foreach ( $tds[2] as $td ) {
					$cell_start = $start + $offset + $td[1];
					$cells[]    = array(
						'start' => $cell_start,
						'end'   => $cell_start + strlen( $td[0] ),
						'html'  => $td[0],
						'text'  => self::text( $td[0] ),
					);
				}
			}
			$rows[] = $cells;
		}
		return $rows;
	}

	/**
	 * The first table whose heading row has a Call column.
	 *
	 * @param string $content Page content.
	 * @return array|null Keys start, end, rows, headings (lower-case heading => column index).
	 */
	public static function find( $content ) {
		if ( ! preg_match_all( '#<table\b.*?</table\s*>#is', (string) $content, $tables, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		foreach ( $tables[0] as $t ) {
			$start = $t[1];
			$end   = $start + strlen( $t[0] );
			$rows  = self::rows( $content, $start, $end );
			if ( ! $rows ) {
				continue;
			}
			$headings = array();
			foreach ( $rows[0] as $i => $cell ) {
				$h = strtolower( $cell['text'] );
				if ( '' !== $h && ! isset( $headings[ $h ] ) ) {
					$headings[ $h ] = $i;
				}
			}
			foreach ( self::CALL_HEADINGS as $call ) {
				if ( isset( $headings[ $call ] ) ) {
					return array(
						'start'    => $start,
						'end'      => $end,
						'rows'     => $rows,
						'headings' => $headings,
					);
				}
			}
		}
		return null;
	}

	/**
	 * The row index of the member named in an edit, or null when no row, or
	 * more than one, matches.
	 *
	 * @param array $table Result of find().
	 * @param array $edit  Edit with last and first.
	 * @return int|null
	 */
	public static function row_for( $table, $edit ) {
		$h     = $table['headings'];
		$last  = self::key( isset( $edit['last'] ) ? $edit['last'] : '' );
		$first = self::key( isset( $edit['first'] ) ? $edit['first'] : '' );
		if ( '' === $last ) {
			return null;
		}
		$found = array();
		foreach ( $table['rows'] as $i => $cells ) {
			if ( 0 === $i ) {
				continue;
			}
			if ( isset( $h['last'] ) ) {
				$row_last  = isset( $cells[ $h['last'] ] ) ? self::key( $cells[ $h['last'] ]['text'] ) : '';
				$row_first = isset( $h['first'], $cells[ $h['first'] ] ) ? self::key( $cells[ $h['first'] ]['text'] ) : '';
				$match     = $row_last === $last && $row_first === $first;
			} elseif ( isset( $h['name'] ) && isset( $cells[ $h['name'] ] ) ) {
				$match = self::key( $cells[ $h['name'] ]['text'] ) === $first . $last;
			} else {
				return null;
			}
			if ( $match ) {
				$found[] = $i;
			}
		}
		return 1 === count( $found ) ? $found[0] : null;
	}

	/**
	 * Apply cell edits to the page content.
	 *
	 * A cell is changed only when it still holds the value the check saw, so a
	 * change someone already made by hand is never overwritten.
	 *
	 * @param string $content Page content.
	 * @param array  $edits   Edits: last, first, column, from, to.
	 * @return array Keys content (new content) and results (one per edit: status applied, done or skipped, and a reason).
	 */
	public static function apply( $content, $edits ) {
		$results = array();
		$table   = self::find( $content );
		$changes = array();
		foreach ( $edits as $n => $edit ) {
			$results[ $n ] = array(
				'status' => 'skipped',
				'reason' => '',
			);
			if ( null === $table ) {
				$results[ $n ]['reason'] = 'no roster table with a Call column on the page';
				continue;
			}
			$col_name = strtolower( trim( (string) ( isset( $edit['column'] ) ? $edit['column'] : '' ) ) );
			if ( ! isset( $table['headings'][ $col_name ] ) ) {
				$results[ $n ]['reason'] = 'the table has no "' . $edit['column'] . '" column';
				continue;
			}
			$row = self::row_for( $table, $edit );
			if ( null === $row ) {
				$results[ $n ]['reason'] = 'no single row for this member';
				continue;
			}
			$col = $table['headings'][ $col_name ];
			if ( ! isset( $table['rows'][ $row ][ $col ] ) ) {
				$results[ $n ]['reason'] = 'the row has no cell in that column';
				continue;
			}
			$cell = $table['rows'][ $row ][ $col ];
			$from = self::text( isset( $edit['from'] ) ? $edit['from'] : '' );
			if ( 0 === strcasecmp( $cell['text'], self::text( (string) $edit['to'] ) ) && 0 !== strcasecmp( $cell['text'], $from ) ) {
				$results[ $n ]['status'] = 'done';
				$results[ $n ]['reason'] = 'the page already has this';
				continue;
			}
			if ( 0 !== strcasecmp( $cell['text'], $from ) ) {
				$results[ $n ]['reason'] = 'the page now has "' . $cell['text'] . '"';
				continue;
			}
			$key = $cell['start'];
			if ( isset( $changes[ $key ] ) ) {
				$results[ $n ]['reason'] = 'another change already updates this cell';
				continue;
			}
			$changes[ $key ]          = array( $cell, self::cell_html( $cell['html'], $from, (string) $edit['to'] ) );
			$results[ $n ]['status'] = 'applied';
		}
		// Replace from the end so earlier offsets stay right.
		krsort( $changes );
		foreach ( $changes as $change ) {
			list( $cell, $html ) = $change;
			$content             = substr( $content, 0, $cell['start'] ) . $html . substr( $content, $cell['end'] );
		}
		return array(
			'content' => $content,
			'results' => $results,
		);
	}

	/**
	 * New inner HTML for a cell: plain text is replaced outright; text inside
	 * formatting (bold, a link) keeps its formatting.
	 *
	 * @param string $html Current inner HTML.
	 * @param string $from Current text.
	 * @param string $to   New text.
	 * @return string
	 */
	public static function cell_html( $html, $from, $to ) {
		$escaped = htmlspecialchars( $to, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( false === strpos( $html, '<' ) || '' === $from ) {
			return $escaped;
		}
		$pos = stripos( $html, htmlspecialchars( $from, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( false === $pos ) {
			return $escaped;
		}
		return substr( $html, 0, $pos ) . $escaped . substr( $html, $pos + strlen( htmlspecialchars( $from, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}
}
