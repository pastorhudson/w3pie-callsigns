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
		foreach ( $trs[1] as $k => $tr ) {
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
			self::$spans[] = array( $start + $trs[0][ $k ][1], $start + $trs[0][ $k ][1] + strlen( $trs[0][ $k ][0] ) );
		}
		return $rows;
	}

	/** @var array <tr> spans of the rows from the last rows() call. */
	private static $spans = array();

	/**
	 * The first table whose heading row has a Call column.
	 *
	 * @param string $content Page content.
	 * @return array|null Keys start, end, rows, spans (each row's <tr> offsets), headings (lower-case heading => column index).
	 */
	public static function find( $content ) {
		if ( ! preg_match_all( '#<table\b.*?</table\s*>#is', (string) $content, $tables, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		foreach ( $tables[0] as $t ) {
			$start       = $t[1];
			$end         = $start + strlen( $t[0] );
			self::$spans = array();
			$rows        = self::rows( $content, $start, $end );
			$spans       = self::$spans;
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
						'spans'    => $spans,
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
	 * A member whose last name a name correction changed is still found by the
	 * corrected name, so their other changes and an already-made correction
	 * are recognised.
	 *
	 * @param string     $content Page content.
	 * @param array      $edits   Edits: last, first, column, from, to.
	 * @param array|null $all     Every edit in the results (for name corrections
	 *                            already made); defaults to $edits.
	 * @return array Keys content (new content) and results (one per edit: status applied, done or skipped, and a reason).
	 */
	public static function apply( $content, $edits, $all = null ) {
		$results = array();
		$table   = self::find( $content );
		$changes = array();
		$renamed = array();
		foreach ( null === $all ? $edits : $all as $e ) {
			if ( 'last' === strtolower( trim( (string) ( isset( $e['column'] ) ? $e['column'] : '' ) ) ) && isset( $e['last'], $e['to'] ) ) {
				$renamed[ self::key( $e['last'] ) . '|' . self::key( isset( $e['first'] ) ? $e['first'] : '' ) ] = (string) $e['to'];
			}
		}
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
			$who = self::key( isset( $edit['last'] ) ? $edit['last'] : '' ) . '|' . self::key( isset( $edit['first'] ) ? $edit['first'] : '' );
			if ( null === $row && isset( $renamed[ $who ] ) ) {
				$row = self::row_for( $table, array( 'last' => $renamed[ $who ], 'first' => isset( $edit['first'] ) ? $edit['first'] : '' ) );
			}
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
	 * The column headings as written on the page, in order.
	 *
	 * @param array $table Result of find().
	 * @return array
	 */
	public static function heading_names( $table ) {
		$names = array();
		foreach ( $table['rows'][0] as $cell ) {
			$names[] = $cell['text'];
		}
		return $names;
	}

	/**
	 * The heading of the class column (Category or Class), lower case, or ''.
	 *
	 * @param array $table Result of find().
	 * @return string
	 */
	public static function class_heading( $table ) {
		foreach ( array( 'category', 'class', 'license class', 'license' ) as $h ) {
			if ( isset( $table['headings'][ $h ] ) ) {
				return $h;
			}
		}
		return '';
	}

	/**
	 * The members on the page: one entry per data row with its cells by
	 * lower-case heading, plus last and first.
	 *
	 * @param string $content Page content.
	 * @return array
	 */
	public static function members( $content ) {
		$table = self::find( $content );
		if ( null === $table ) {
			return array();
		}
		$out = array();
		foreach ( $table['rows'] as $i => $cells ) {
			if ( 0 === $i ) {
				continue;
			}
			$row = array();
			foreach ( $table['headings'] as $h => $col ) {
				$row[ $h ] = isset( $cells[ $col ] ) ? $cells[ $col ]['text'] : '';
			}
			if ( isset( $row['last'] ) ) {
				$row['_last']  = $row['last'];
				$row['_first'] = isset( $row['first'] ) ? $row['first'] : '';
			} else {
				$parts         = preg_split( '/\s+/', isset( $row['name'] ) ? $row['name'] : '' );
				$row['_last']  = (string) array_pop( $parts );
				$row['_first'] = implode( ' ', $parts );
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * Add a member's row, in alphabetical order by last then first name,
	 * copying the markup of the rows around it. A "#" column that numbers
	 * the rows 1, 2, 3... is renumbered.
	 *
	 * @param string $content Page content.
	 * @param array  $values  Cell text by lower-case heading (last, first, call...).
	 * @return array Keys content and error ('' when added).
	 */
	public static function add_row( $content, $values ) {
		$fail  = static function ( $why ) use ( $content ) {
			return array(
				'content' => $content,
				'error'   => $why,
			);
		};
		$table = self::find( $content );
		if ( null === $table ) {
			return $fail( 'no roster table with a Call column on the page' );
		}
		$values = array_change_key_case( array_map( 'strval', $values ), CASE_LOWER );
		$h      = $table['headings'];
		$last   = isset( $values['last'] ) ? trim( $values['last'] ) : '';
		$first  = isset( $values['first'] ) ? trim( $values['first'] ) : '';
		if ( ! isset( $h['last'] ) && isset( $h['name'] ) ) {
			$values['name'] = trim( $first . ' ' . $last );
		}
		if ( '' === $last ) {
			return $fail( 'a last name is needed' );
		}
		if ( null !== self::row_for( $table, array( 'last' => $last, 'first' => $first ) ) || self::row_count( $table, $last, $first ) > 0 ) {
			return $fail( $first . ' ' . $last . ' is already on the roster' );
		}
		$count = count( $table['rows'] ) - 1;
		if ( $count < 1 ) {
			return $fail( 'the roster table has no rows to copy' );
		}
		// Where it goes: before the first row that sorts after it.
		$key = self::key( $last ) . '|' . self::key( $first );
		$at  = $count + 1;
		foreach ( self::members( $content ) as $n => $m ) {
			if ( strcmp( self::key( $m['_last'] ) . '|' . self::key( $m['_first'] ), $key ) > 0 ) {
				$at = $n + 1;
				break;
			}
		}
		$template = $at <= $count ? $at : $count;
		list( $tr_start, $tr_end ) = $table['spans'][ $template ];
		$row_html                  = substr( $content, $tr_start, $tr_end - $tr_start );
		$cells                     = $table['rows'][ $template ];
		$by_col                    = array_flip( $table['headings'] );
		for ( $col = count( $cells ) - 1; $col >= 0; $col-- ) {
			$heading  = isset( $by_col[ $col ] ) ? $by_col[ $col ] : '';
			$text     = isset( $values[ $heading ] ) ? trim( $values[ $heading ] ) : '';
			$cell     = $cells[ $col ];
			$rel      = $cell['start'] - $tr_start;
			$row_html = substr( $row_html, 0, $rel ) . htmlspecialchars( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . substr( $row_html, $rel + ( $cell['end'] - $cell['start'] ) );
		}
		$insert_at = $at <= $count ? $table['spans'][ $at ][0] : $table['spans'][ $count ][1];
		$content   = substr( $content, 0, $insert_at ) . $row_html . substr( $content, $insert_at );
		return array(
			'content' => self::renumber( $content ),
			'error'   => '',
		);
	}

	/**
	 * How many rows have this last and first name.
	 *
	 * @param array  $table Result of find().
	 * @param string $last  Last name.
	 * @param string $first First name.
	 * @return int
	 */
	private static function row_count( $table, $last, $first ) {
		$n = 0;
		foreach ( self::members_of( $table ) as $m ) {
			$n += ( self::key( $m['_last'] ) === self::key( $last ) && self::key( $m['_first'] ) === self::key( $first ) ) ? 1 : 0;
		}
		return $n;
	}

	/**
	 * Each member with the value a form uses to pick them: "last|first|n",
	 * where n counts rows with the same name (1 for the first), so two rows
	 * for one person can still be told apart.
	 *
	 * @param string $content Page content.
	 * @return array[] Each member() row with a "_pick" key added.
	 */
	public static function choices( $content ) {
		$seen = array();
		$out  = array();
		foreach ( self::members( $content ) as $m ) {
			$key          = self::key( $m['_last'] ) . '|' . self::key( $m['_first'] );
			$seen[ $key ] = isset( $seen[ $key ] ) ? $seen[ $key ] + 1 : 1;
			$m['_pick']   = $key . '|' . $seen[ $key ];
			$out[]        = $m;
		}
		return $out;
	}

	/**
	 * Take one member's row out of the roster table and renumber the rest.
	 *
	 * @param string $content Page content.
	 * @param string $pick    The member's "_pick" value from choices().
	 * @param string $call    Call sign the form showed, if any. When the row
	 *                        now holds another call, nothing is removed, so a
	 *                        page edited meanwhile can't lose the wrong person.
	 * @return array Keys content, error ('' when removed) and name.
	 */
	public static function remove_row( $content, $pick, $call = '' ) {
		$out   = array(
			'content' => $content,
			'error'   => '',
			'name'    => '',
		);
		$table = self::find( $content );
		if ( null === $table ) {
			$out['error'] = 'no roster table with a Call column on the page';
			return $out;
		}
		$call_col = null;
		foreach ( self::CALL_HEADINGS as $h ) {
			if ( isset( $table['headings'][ $h ] ) ) {
				$call_col = $table['headings'][ $h ];
				break;
			}
		}
		$seen = array();
		foreach ( self::members_of( $table ) as $n => $m ) {
			$key          = self::key( $m['_last'] ) . '|' . self::key( $m['_first'] );
			$seen[ $key ] = isset( $seen[ $key ] ) ? $seen[ $key ] + 1 : 1;
			if ( $key . '|' . $seen[ $key ] !== (string) $pick ) {
				continue;
			}
			$row         = $n + 1;
			$out['name'] = trim( $m['_first'] . ' ' . $m['_last'] );
			$now         = null !== $call_col && isset( $table['rows'][ $row ][ $call_col ] ) ? $table['rows'][ $row ][ $call_col ]['text'] : '';
			if ( '' !== (string) $call && 0 !== strcasecmp( $now, (string) $call ) ) {
				$out['error'] = 'their row now shows another call sign (' . ( '' === $now ? 'none' : $now ) . '), so it was left alone';
				return $out;
			}
			if ( count( $table['rows'] ) < 3 ) {
				$out['error'] = 'they are the only member left in the table';
				return $out;
			}
			list( $start, $end ) = $table['spans'][ $row ];
			$out['content']      = self::renumber( substr( $content, 0, $start ) . substr( $content, $end ) );
			return $out;
		}
		$out['error'] = 'that member is no longer on the roster page';
		return $out;
	}

	/**
	 * Correct a member's name in the roster table: the Last and First cells,
	 * or the Name cell when the table has one name column.
	 *
	 * @param string $content Page content.
	 * @param string $pick    The member's "_pick" value from choices().
	 * @param string $last    New last name.
	 * @param string $first   New first name.
	 * @param string $call    Call sign the form showed, if any (see remove_row()).
	 * @return array Keys content, error ('' when changed or nothing to change), name (old) and changed (bool).
	 */
	public static function rename( $content, $pick, $last, $first, $call = '' ) {
		$out   = array(
			'content' => $content,
			'error'   => '',
			'name'    => '',
			'changed' => false,
		);
		$last  = trim( preg_replace( '/\s+/u', ' ', (string) $last ) );
		$first = trim( preg_replace( '/\s+/u', ' ', (string) $first ) );
		$table = self::find( $content );
		if ( null === $table ) {
			$out['error'] = 'no roster table with a Call column on the page';
			return $out;
		}
		if ( '' === $last ) {
			$out['error'] = 'a last name is needed';
			return $out;
		}
		$h        = $table['headings'];
		$call_col = null;
		foreach ( self::CALL_HEADINGS as $c ) {
			if ( isset( $h[ $c ] ) ) {
				$call_col = $h[ $c ];
				break;
			}
		}
		$seen   = array();
		$target = null;
		$new    = self::key( $last ) . '|' . self::key( $first );
		foreach ( self::members_of( $table ) as $n => $m ) {
			$key          = self::key( $m['_last'] ) . '|' . self::key( $m['_first'] );
			$seen[ $key ] = isset( $seen[ $key ] ) ? $seen[ $key ] + 1 : 1;
			if ( null === $target && $key . '|' . $seen[ $key ] === (string) $pick ) {
				$target      = $n + 1;
				$out['name'] = trim( $m['_first'] . ' ' . $m['_last'] );
				$old_key     = $key;
			}
		}
		if ( null === $target ) {
			$out['error'] = 'that member is no longer on the roster page';
			return $out;
		}
		$now = null !== $call_col && isset( $table['rows'][ $target ][ $call_col ] ) ? $table['rows'][ $target ][ $call_col ]['text'] : '';
		if ( '' !== (string) $call && 0 !== strcasecmp( $now, (string) $call ) ) {
			$out['error'] = 'their row now shows another call sign (' . ( '' === $now ? 'none' : $now ) . '), so it was left alone';
			return $out;
		}
		if ( $new !== $old_key && isset( $seen[ $new ] ) ) {
			$out['error'] = trim( $first . ' ' . $last ) . ' is already on the roster';
			return $out;
		}
		if ( isset( $h['last'] ) ) {
			$cells = array( $h['last'] => $last );
			if ( isset( $h['first'] ) ) {
				$cells[ $h['first'] ] = $first;
			}
		} elseif ( isset( $h['name'] ) ) {
			$cells = array( $h['name'] => trim( $first . ' ' . $last ) );
		} else {
			$out['error'] = 'the table has no Last or Name column';
			return $out;
		}
		krsort( $cells );
		foreach ( $cells as $col => $text ) {
			if ( ! isset( $table['rows'][ $target ][ $col ] ) ) {
				continue;
			}
			$cell = $table['rows'][ $target ][ $col ];
			if ( $cell['text'] === $text ) {
				continue;
			}
			$content        = substr( $content, 0, $cell['start'] ) . self::cell_html( $cell['html'], $cell['text'], $text ) . substr( $content, $cell['end'] );
			$out['changed'] = true;
		}
		$out['content'] = $content;
		return $out;
	}

	/**
	 * members() for an already-found table.
	 *
	 * @param array $table Result of find().
	 * @return array
	 */
	private static function members_of( $table ) {
		$out = array();
		$h   = $table['headings'];
		foreach ( $table['rows'] as $i => $cells ) {
			if ( 0 === $i ) {
				continue;
			}
			if ( isset( $h['last'] ) ) {
				$out[] = array(
					'_last'  => isset( $cells[ $h['last'] ] ) ? $cells[ $h['last'] ]['text'] : '',
					'_first' => isset( $h['first'], $cells[ $h['first'] ] ) ? $cells[ $h['first'] ]['text'] : '',
				);
			} else {
				$parts = preg_split( '/\s+/', isset( $h['name'], $cells[ $h['name'] ] ) ? $cells[ $h['name'] ]['text'] : '' );
				$out[] = array(
					'_last'  => (string) array_pop( $parts ),
					'_first' => implode( ' ', $parts ),
				);
			}
		}
		return $out;
	}

	/**
	 * Renumber a "#" column 1, 2, 3... when every row's # is a whole number.
	 *
	 * @param string $content Page content.
	 * @return string
	 */
	public static function renumber( $content ) {
		$table = self::find( $content );
		if ( null === $table || ! isset( $table['headings']['#'] ) ) {
			return $content;
		}
		$col   = $table['headings']['#'];
		$cells = array();
		foreach ( $table['rows'] as $i => $row ) {
			if ( 0 === $i ) {
				continue;
			}
			if ( ! isset( $row[ $col ] ) || ( '' !== $row[ $col ]['text'] && ! ctype_digit( $row[ $col ]['text'] ) ) ) {
				return $content;
			}
			$cells[ $i ] = $row[ $col ];
		}
		krsort( $cells );
		foreach ( $cells as $i => $cell ) {
			$content = substr( $content, 0, $cell['start'] ) . self::cell_html( $cell['html'], $cell['text'], (string) $i ) . substr( $content, $cell['end'] );
		}
		return $content;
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
