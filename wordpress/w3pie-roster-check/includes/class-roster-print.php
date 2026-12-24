<?php
/**
 * The roster as a printable handout: a masthead in the style of the W3PIE
 * Crossword's printed page, then the members in a ruled table that carries
 * on over as many pages as it needs, with the headings repeated on each.
 * Silent keys get a short section of their own at the end.
 *
 * Pure PHP apart from the PDF writer, so it can be tested without WordPress.
 *
 * @package W3PIE_Roster_Check
 */

namespace W3PIE\RosterCheck;

use W3PIE\RosterCheck\Pdf\Pdf_Document;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the printed roster.
 */
final class Roster_Print {

	const MARGIN  = 36;
	const ROW_H   = 15.5;
	const TEXT_PT = 9.5;
	const PAD     = 5;

	/** @var Pdf_Document */
	private $pdf;

	/** @var array Club details. */
	private $brand;

	/** @var array[] Columns: heading (as on the page), key, font, width. */
	private $columns = array();

	/** @var array[] Members to list. */
	private $members = array();

	/** @var array[] Silent keys. */
	private $silent = array();

	/**
	 * @param string $content Roster page content.
	 * @param array  $brand   club (name), call (call sign), place, site (address
	 *                        to show), logo (picture file path or ''), date
	 *                        (date printed, as text).
	 */
	public function __construct( $content, array $brand ) {
		$this->brand = array_merge(
			array(
				'club'  => '',
				'call'  => 'W3PIE',
				'place' => '',
				'site'  => '',
				'logo'  => '',
				'date'  => '',
			),
			$brand
		);
		$this->pdf   = new Pdf_Document();

		$table = Roster_Table::find( $content );
		if ( null === $table ) {
			return;
		}
		$class = Roster_Table::class_heading( $table );
		foreach ( Roster_Table::heading_names( $table ) as $label ) {
			$key = strtolower( $label );
			if ( '' === $key || '#' === $key ) {
				continue;
			}
			$this->columns[] = array(
				'heading' => $label,
				'key'     => $key,
				'font'    => in_array( $key, array_merge( Roster_Table::CALL_HEADINGS, array( 'gmrs', 'gmrs call' ) ), true ) ? 'Helvetica-Bold' : 'Times-Roman',
			);
		}
		foreach ( Roster_Table::members( $content ) as $m ) {
			if ( '' === trim( $m['_last'] . $m['_first'] ) ) {
				continue;
			}
			if ( '' !== $class && isset( $m[ $class ] ) && preg_match( '/^\s*(silent\s*key|sk)\s*$/i', $m[ $class ] ) ) {
				$this->silent[] = $m;
			} else {
				$this->members[] = $m;
			}
		}
		$this->size_columns();
	}

	/**
	 * Number of members listed (not counting silent keys).
	 *
	 * @return int
	 */
	public function count() {
		return count( $this->members );
	}

	/**
	 * The finished PDF.
	 *
	 * @return string
	 */
	public function render() {
		$p = $this->pdf;
		$p->set_title( $this->brand['call'] . ' Membership Roster' . ( '' !== $this->brand['date'] ? ', ' . $this->brand['date'] : '' ) );
		$p->add_page();
		$y      = $this->masthead();
		$bottom = $p->height - self::MARGIN - 22;

		if ( ! $this->columns ) {
			$p->set_font( 'Times-Italic', 11 );
			$p->text( self::MARGIN, $y + 20, 'No roster table was found on the roster page.' );
		} else {
			$y = $this->table_head( $y );
			foreach ( $this->members as $i => $m ) {
				if ( $y + self::ROW_H > $bottom ) {
					$p->add_page();
					$y = $this->table_head( $this->continued() );
				}
				$this->row( $y, $m, 1 === $i % 2 );
				$y += self::ROW_H;
			}
			$p->line( self::MARGIN, $y, $p->width - self::MARGIN, $y, 1.2 );
			if ( $this->silent ) {
				$this->silent_keys( $y + 22, $bottom );
			}
		}

		$total = $p->page_count();
		for ( $n = 1; $n <= $total; $n++ ) {
			$p->go_to_page( $n );
			$this->footer( $n, $total );
		}
		return $p->output();
	}

	/**
	 * Widths of the columns: each as wide as its longest entry, then spread
	 * or squeezed to fill the page.
	 */
	private function size_columns() {
		$p     = $this->pdf;
		$space = $p->width - 2 * self::MARGIN;
		$total = 0;
		foreach ( $this->columns as $i => $col ) {
			$w = $p->text_width( strtoupper( $col['heading'] ), 'Times-Bold', 7.5 ) + 1.2 * strlen( $col['heading'] );
			foreach ( $this->members as $m ) {
				$text = isset( $m[ $col['key'] ] ) ? $m[ $col['key'] ] : '';
				$w    = max( $w, $p->text_width( $text, $col['font'], self::TEXT_PT ) );
			}
			$w                            = min( $w, 170 ) + 2 * self::PAD;
			$this->columns[ $i ]['width'] = $w;
			$total                       += $w;
		}
		if ( $total <= 0 ) {
			return;
		}
		$scale = $space / $total;
		foreach ( $this->columns as $i => $col ) {
			$this->columns[ $i ]['width'] = $col['width'] * $scale;
		}
	}

	/**
	 * Masthead across the top of the first page.
	 *
	 * @return float Y where the body starts.
	 */
	private function masthead() {
		$p     = $this->pdf;
		$left  = self::MARGIN;
		$right = $p->width - self::MARGIN;
		$mid   = $p->width / 2;
		$y     = self::MARGIN;

		$p->set_font( 'Times-Italic', 8.5 );
		$p->text( $left, $y + 8, 'Members\' Edition' );
		$p->text( $mid, $y + 8, 'Amateur Radio Club Roster', 'center' );
		$p->text( $right, $y + 8, '' !== $this->brand['date'] ? 'Printed ' . $this->brand['date'] : '', 'right' );
		$p->line( $left, $y + 12, $right, $y + 12, 0.5 );

		// Ears: logo on the left, member count on the right.
		$ear_w = 86;
		$ear_t = $y + 18;
		$ear_h = 64;
		$p->rect( $left, $ear_t, $ear_w, $ear_h, null, 0.75 );
		if ( ! $this->brand['logo'] || ! $p->image( $this->brand['logo'], $left + 6, $ear_t + 5, $ear_w - 12, $ear_h - 10 ) ) {
			$p->set_font( 'Times-Bold', 17 );
			$p->text( $left + $ear_w / 2, $ear_t + 30, $this->brand['call'], 'center' );
			$p->set_font( 'Times-Italic', 7.5 );
			$p->text( $left + $ear_w / 2, $ear_t + 44, 'Amateur Radio', 'center' );
		}
		$p->rect( $right - $ear_w, $ear_t, $ear_w, $ear_h, null, 0.75 );
		$p->set_font( 'Times-Roman', 7 );
		$p->spaced_text_center( $right - $ear_w / 2, $ear_t + 13, 'MEMBERS', 1.2 );
		$p->set_font( 'Times-Bold', 24 );
		$p->text( $right - $ear_w / 2, $ear_t + 39, (string) $this->count(), 'center' );
		$p->set_font( 'Times-Italic', 7.5 );
		$p->text( $right - $ear_w / 2, $ear_t + 53, $this->classes_line(), 'center' );

		// Nameplate.
		$title = $this->brand['call'] . ' Membership Roster';
		$size  = 36;
		$space = $right - $left - 2 * $ear_w - 20;
		while ( $size > 18 && $p->text_width( $title, 'Times-Bold', $size ) > $space ) {
			--$size;
		}
		$p->set_font( 'Times-Bold', $size );
		$p->text( $mid, $ear_t + 38, $title, 'center' );
		if ( '' !== $this->brand['club'] ) {
			$line = strtoupper( $this->brand['club'] . ( '' !== $this->brand['place'] ? ' · ' . $this->brand['place'] : '' ) );
			$pt   = 8.5;
			while ( $pt > 6 && $p->text_width( $line, 'Times-Roman', $pt ) + 1.5 * strlen( $line ) > $space ) {
				$pt -= 0.25;
			}
			$p->set_font( 'Times-Roman', $pt );
			$p->spaced_text_center( $mid, $ear_t + 56, $line, 1.5 );
		}

		// Double rule and dateline.
		$y = $ear_t + $ear_h + 8;
		$p->line( $left, $y, $right, $y, 2.2 );
		$p->line( $left, $y + 3, $right, $y + 3, 0.5 );
		$p->set_font( 'Times-Roman', 9 );
		$p->text( $left, $y + 14, $this->count() . ' members, in order by last name' );
		$p->set_font( 'Times-Bold', 9 );
		$p->text( $mid, $y + 14, 'Membership Roster', 'center' );
		$p->set_font( 'Times-Roman', 9 );
		$p->text( $right, $y + 14, $this->brand['site'], 'right' );
		$p->line( $left, $y + 19, $right, $y + 19, 0.5 );
		return $y + 30;
	}

	/**
	 * How many members hold a license class, such as "108 licensed".
	 *
	 * @return string
	 */
	private function classes_line() {
		$classes = array( '/^ex/i', '/^gen/i', '/^tec/i', '/^adv/i', '/^nov/i' );
		$key     = '';
		foreach ( $this->columns as $col ) {
			if ( in_array( $col['key'], array( 'category', 'class', 'license class', 'license', 'grade' ), true ) ) {
				$key = $col['key'];
				break;
			}
		}
		if ( '' === $key ) {
			return 'on the roster';
		}
		$licensed = 0;
		foreach ( $this->members as $m ) {
			foreach ( $classes as $pattern ) {
				if ( isset( $m[ $key ] ) && preg_match( $pattern, trim( $m[ $key ] ) ) ) {
					++$licensed;
					break;
				}
			}
		}
		return $licensed . ' licensed';
	}

	/**
	 * Small heading at the top of later pages.
	 *
	 * @return float Y where the table starts.
	 */
	private function continued() {
		$p = $this->pdf;
		$y = self::MARGIN;
		$p->set_font( 'Times-Bold', 11 );
		$p->text( self::MARGIN, $y + 10, $this->brand['call'] . ' Membership Roster' );
		$p->set_font( 'Times-Italic', 9 );
		$p->text( $p->width - self::MARGIN, $y + 10, 'continued', 'right' );
		$p->line( self::MARGIN, $y + 15, $p->width - self::MARGIN, $y + 15, 1.2 );
		$p->line( self::MARGIN, $y + 17.5, $p->width - self::MARGIN, $y + 17.5, 0.4 );
		return $y + 26;
	}

	/**
	 * The row of column headings.
	 *
	 * @param float $y Top.
	 * @return float Y below it.
	 */
	private function table_head( $y ) {
		$p = $this->pdf;
		$h = 18;
		$p->rect( self::MARGIN, $y, $p->width - 2 * self::MARGIN, $h, 0.0, null );
		$x = self::MARGIN;
		foreach ( $this->columns as $col ) {
			$p->set_font( 'Times-Bold', 7.5 );
			$this->white_text( $x + self::PAD, $y + 12, strtoupper( $col['heading'] ), 1.2 );
			$x += $col['width'];
		}
		return $y + $h;
	}

	/**
	 * Letter-spaced white text, for the black heading band.
	 *
	 * @param float  $x       Left.
	 * @param float  $y       Baseline.
	 * @param string $text    Text.
	 * @param float  $spacing Extra points between letters.
	 */
	private function white_text( $x, $y, $text, $spacing ) {
		$chars = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		$width = $this->pdf->text_width( $text ) + $spacing * max( 0, count( $chars ) - 1 );
		$this->pdf->raw( '1 g' );
		$this->pdf->spaced_text_center( $x + $width / 2, $y, $text, $spacing );
		$this->pdf->raw( '0 g' );
	}

	/**
	 * One member's row.
	 *
	 * @param float $y      Top.
	 * @param array $m      Member, by lower-case heading.
	 * @param bool  $shaded Every other row is shaded.
	 */
	private function row( $y, array $m, $shaded ) {
		$p = $this->pdf;
		if ( $shaded ) {
			$p->rect( self::MARGIN, $y, $p->width - 2 * self::MARGIN, self::ROW_H, 0.92, null );
		}
		$p->line( self::MARGIN, $y + self::ROW_H, $p->width - self::MARGIN, $y + self::ROW_H, 0.25, 0.6 );
		$x = self::MARGIN;
		foreach ( $this->columns as $i => $col ) {
			$text = isset( $m[ $col['key'] ] ) ? trim( $m[ $col['key'] ] ) : '';
			$font = 0 === $i ? 'Times-Bold' : $col['font'];
			$pt   = 'Helvetica-Bold' === $font ? self::TEXT_PT - 1 : self::TEXT_PT;
			$text = $this->fit( $text, $col['width'] - 2 * self::PAD, $font, $pt );
			$p->set_font( $font, $pt );
			$p->text( $x + self::PAD, $y + self::ROW_H - 4.5, $text );
			$x += $col['width'];
		}
	}

	/**
	 * Shorten text with an ellipsis until it fits.
	 *
	 * @param string $text  Text.
	 * @param float  $width Room.
	 * @param string $font  Font.
	 * @param float  $pt    Size.
	 * @return string
	 */
	private function fit( $text, $width, $font, $pt ) {
		if ( $this->pdf->text_width( $text, $font, $pt ) <= $width ) {
			return $text;
		}
		$chars = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		while ( $chars && $this->pdf->text_width( implode( '', $chars ) . '…', $font, $pt ) > $width ) {
			array_pop( $chars );
		}
		return rtrim( implode( '', $chars ) ) . '…';
	}

	/**
	 * The silent keys, remembered at the end.
	 *
	 * @param float $y      Top.
	 * @param float $bottom Lowest line on a page.
	 */
	private function silent_keys( $y, $bottom ) {
		$p    = $this->pdf;
		$call = '';
		foreach ( Roster_Table::CALL_HEADINGS as $h ) {
			foreach ( $this->columns as $col ) {
				if ( $col['key'] === $h ) {
					$call = $h;
					break 2;
				}
			}
		}
		$names = array();
		foreach ( $this->silent as $m ) {
			$names[] = trim( $m['_first'] . ' ' . $m['_last'] ) . ( '' !== $call && '' !== trim( $m[ $call ] ) ? ', ' . trim( $m[ $call ] ) : '' );
		}
		$lines = $p->wrap( implode( '   ·   ', $names ), $p->width - 2 * self::MARGIN - 40, 'Times-Italic', 10 );
		if ( $y + 30 + 13 * count( $lines ) > $bottom ) {
			$p->add_page();
			$y = $this->continued() + 6;
		}
		$p->set_font( 'Times-Roman', 8 );
		$p->spaced_text_center( $p->width / 2, $y + 8, 'SILENT KEYS', 2 );
		$p->line( $p->width / 2 - 70, $y + 13, $p->width / 2 + 70, $y + 13, 0.5 );
		$p->set_font( 'Times-Italic', 10 );
		$y += 28;
		foreach ( $lines as $line ) {
			$p->text( $p->width / 2, $y, $line, 'center' );
			$y += 13;
		}
	}

	/**
	 * Footer on every page.
	 *
	 * @param int $n     Page number.
	 * @param int $total Pages.
	 */
	private function footer( $n, $total ) {
		$p = $this->pdf;
		$y = $p->height - self::MARGIN - 10;
		$p->line( self::MARGIN, $y, $p->width - self::MARGIN, $y, 0.5 );
		$p->set_font( 'Times-Italic', 8 );
		$p->text( self::MARGIN, $y + 11, $this->brand['call'] . ' Membership Roster' . ( '' !== $this->brand['date'] ? ' · ' . $this->brand['date'] : '' ) );
		$p->text( $p->width - self::MARGIN, $y + 11, sprintf( 'Page %d of %d', $n, $total ), 'right' );
		if ( '' !== $this->brand['site'] ) {
			$p->text( $p->width / 2, $y + 11, $this->brand['site'], 'center' );
		}
	}
}
