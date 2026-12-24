<?php
/**
 * A small PDF writer: pages, lines, boxes, text in the standard PDF fonts and
 * JPEG or PNG pictures. Pure PHP with no extensions beyond zlib, so it works
 * on ordinary hosting. Copied from the W3PIE Games plugin.
 *
 * Positions are in points (1/72 inch) from the top-left corner of the page.
 *
 * @package W3PIE_Roster_Check
 */

namespace W3PIE\RosterCheck\Pdf;

defined( 'ABSPATH' ) || exit;

/**
 * Builds one PDF file in memory.
 */
class Pdf_Document {

	/** US Letter, in points. */
	const LETTER = array( 612, 792 );

	/**
	 * Fonts this writer can use, by PDF base font name.
	 *
	 * @var string[]
	 */
	const FONTS = array( 'Times-Roman', 'Times-Bold', 'Times-Italic', 'Times-BoldItalic', 'Helvetica', 'Helvetica-Bold' );

	/** @var float Page width. */
	public $width;

	/** @var float Page height. */
	public $height;

	/** @var string[] Content stream of each page. */
	private $pages = array();

	/** @var int Page that drawing goes on, counted from 0. */
	private $current = -1;

	/** @var array Picture XObjects: name => array of PDF dictionary parts. */
	private $images = array();

	/** @var string Current font. */
	private $font = 'Times-Roman';

	/** @var float Current font size. */
	private $size = 10;

	/** @var array|null Widths, loaded once. */
	private static $metrics = null;

	/** @var string Title saved in the file's properties. */
	private $title = '';

	/**
	 * @param float[] $size Page width and height in points.
	 */
	public function __construct( array $size = self::LETTER ) {
		$this->width  = (float) $size[0];
		$this->height = (float) $size[1];
	}

	/**
	 * Title shown by PDF readers.
	 *
	 * @param string $title Title.
	 */
	public function set_title( $title ) {
		$this->title = (string) $title;
	}

	/**
	 * Start a new page; later drawing goes on it.
	 */
	public function add_page() {
		$this->pages[] = '';
		$this->current = count( $this->pages ) - 1;
	}

	/**
	 * Go back to an earlier page to draw on it, such as for footers.
	 *
	 * @param int $number Page number, from 1.
	 */
	public function go_to_page( $number ) {
		$number = (int) $number;
		if ( $number >= 1 && $number <= count( $this->pages ) ) {
			$this->current = $number - 1;
		}
	}

	/**
	 * Number of pages so far.
	 *
	 * @return int
	 */
	public function page_count() {
		return count( $this->pages );
	}

	/**
	 * Choose the font for text().
	 *
	 * @param string $font One of FONTS.
	 * @param float  $size Size in points.
	 */
	public function set_font( $font, $size ) {
		$this->font = in_array( $font, self::FONTS, true ) ? $font : 'Times-Roman';
		$this->size = (float) $size;
	}

	/**
	 * Width of a string in a font, in points.
	 *
	 * @param string     $text UTF-8 text.
	 * @param string     $font Font, or null for the current one.
	 * @param float|null $size Size, or null for the current one.
	 * @return float
	 */
	public function text_width( $text, $font = null, $size = null ) {
		$font = $font ? $font : $this->font;
		$size = null === $size ? $this->size : (float) $size;
		if ( null === self::$metrics ) {
			self::$metrics = require __DIR__ . '/font-metrics.php';
		}
		$widths = self::$metrics[ $font ];
		$bytes  = self::encode( $text );
		$total  = 0;
		$len    = strlen( $bytes );
		for ( $i = 0; $i < $len; $i++ ) {
			$total += $widths[ ord( $bytes[ $i ] ) ];
		}
		return $total * $size / 1000;
	}

	/**
	 * Split text into lines no wider than $width.
	 *
	 * @param string     $text  UTF-8 text.
	 * @param float      $width Width in points.
	 * @param string     $font  Font, or null for the current one.
	 * @param float|null $size  Size, or null for the current one.
	 * @param float      $first Width taken from the first line (for a hanging number).
	 * @return string[]
	 */
	public function wrap( $text, $width, $font = null, $size = null, $first = 0.0 ) {
		$words = preg_split( '/\s+/u', trim( (string) $text ) );
		$lines = array();
		$line  = '';
		foreach ( $words as $word ) {
			if ( '' === $word ) {
				continue;
			}
			$try   = '' === $line ? $word : $line . ' ' . $word;
			$avail = $width - ( $lines ? 0 : $first );
			if ( '' !== $line && $this->text_width( $try, $font, $size ) > $avail ) {
				$lines[] = $line;
				$line    = $word;
			} else {
				$line = $try;
			}
		}
		if ( '' !== $line || ! $lines ) {
			$lines[] = $line;
		}
		return $lines;
	}

	/**
	 * Draw text with its baseline at $y.
	 *
	 * @param float  $x     Left edge, or the centre or right edge with $align.
	 * @param float  $y     Baseline, from the top.
	 * @param string $text  UTF-8 text.
	 * @param string $align left, center or right.
	 */
	public function text( $x, $y, $text, $align = 'left' ) {
		$text = (string) $text;
		if ( '' === $text ) {
			return;
		}
		if ( 'center' === $align ) {
			$x -= $this->text_width( $text ) / 2;
		} elseif ( 'right' === $align ) {
			$x -= $this->text_width( $text );
		}
		$this->out(
			sprintf(
				'BT /F%d %s Tf %s %s Td (%s) Tj ET',
				array_search( $this->font, self::FONTS, true ) + 1,
				self::num( $this->size ),
				self::num( $x ),
				self::num( $this->height - $y ),
				self::escape( self::encode( $text ) )
			)
		);
	}

	/**
	 * Draw text with letters spread apart, for small-capital style headings.
	 *
	 * @param float  $x       Centre.
	 * @param float  $y       Baseline.
	 * @param string $text    Text.
	 * @param float  $spacing Extra points between letters.
	 */
	public function spaced_text_center( $x, $y, $text, $spacing ) {
		$text  = (string) $text;
		$chars = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		$width = $this->text_width( $text ) + $spacing * max( 0, count( $chars ) - 1 );
		$this->out(
			sprintf(
				'BT /F%d %s Tf %s Tc %s %s Td (%s) Tj 0 Tc ET',
				array_search( $this->font, self::FONTS, true ) + 1,
				self::num( $this->size ),
				self::num( $spacing ),
				self::num( $x - $width / 2 ),
				self::num( $this->height - $y ),
				self::escape( self::encode( $text ) )
			)
		);
	}

	/**
	 * Straight line.
	 *
	 * @param float $x1    Start x.
	 * @param float $y1    Start y.
	 * @param float $x2    End x.
	 * @param float $y2    End y.
	 * @param float $width Line width.
	 * @param float $gray  0 black to 1 white.
	 */
	public function line( $x1, $y1, $x2, $y2, $width = 0.5, $gray = 0.0 ) {
		$this->out(
			sprintf(
				'%s G %s w %s %s m %s %s l S',
				self::num( $gray ),
				self::num( $width ),
				self::num( $x1 ),
				self::num( $this->height - $y1 ),
				self::num( $x2 ),
				self::num( $this->height - $y2 )
			)
		);
	}

	/**
	 * Rectangle.
	 *
	 * @param float      $x      Left.
	 * @param float      $y      Top.
	 * @param float      $w      Width.
	 * @param float      $h      Height.
	 * @param float|null $fill   Fill gray (0 black to 1 white), or null for none.
	 * @param float|null $stroke Line width, or null for no outline.
	 */
	public function rect( $x, $y, $w, $h, $fill = null, $stroke = 0.5 ) {
		$ops = '';
		if ( null !== $fill ) {
			$ops .= self::num( $fill ) . ' g ';
		}
		if ( null !== $stroke ) {
			$ops .= '0 G ' . self::num( $stroke ) . ' w ';
		}
		$ops .= sprintf( '%s %s %s %s re ', self::num( $x ), self::num( $this->height - $y - $h ), self::num( $w ), self::num( $h ) );
		if ( null !== $fill && null !== $stroke ) {
			$ops .= 'B';
		} elseif ( null !== $fill ) {
			$ops .= 'f';
		} else {
			$ops .= 'S';
		}
		$this->out( $ops . ' 0 g' );
	}

	/**
	 * Draw a JPEG or PNG file, fitted inside a box and centred in it.
	 *
	 * @param string $file Path to the picture.
	 * @param float  $x    Box left.
	 * @param float  $y    Box top.
	 * @param float  $w    Box width.
	 * @param float  $h    Box height.
	 * @return bool False when the file can't be read or used.
	 */
	public function image( $file, $x, $y, $w, $h ) {
		$key = 'Im' . md5( (string) $file );
		if ( ! isset( $this->images[ $key ] ) ) {
			$info = self::load_image( $file );
			if ( ! $info ) {
				return false;
			}
			$this->images[ $key ] = $info;
		}
		$info  = $this->images[ $key ];
		$scale = min( $w / $info['w'], $h / $info['h'] );
		$dw    = $info['w'] * $scale;
		$dh    = $info['h'] * $scale;
		$dx    = $x + ( $w - $dw ) / 2;
		$dy    = $y + ( $h - $dh ) / 2;
		$this->out( sprintf( 'q %s 0 0 %s %s %s cm /%s Do Q', self::num( $dw ), self::num( $dh ), self::num( $dx ), self::num( $this->height - $dy - $dh ), $key ) );
		return true;
	}

	/**
	 * Add PDF operators as they are, such as "1 g" for white text.
	 *
	 * @param string $ops PDF operators.
	 */
	public function raw( $ops ) {
		$this->out( (string) $ops );
	}

	/**
	 * The finished PDF file.
	 *
	 * @return string
	 */
	public function output() {
		if ( ! $this->pages ) {
			$this->add_page();
		}
		$objects = array();
		$add     = function ( $body ) use ( &$objects ) {
			$objects[] = $body;
			return count( $objects );
		};

		$catalog = $add( '' ); // Filled in below.
		$pages   = $add( '' );

		$font_ids = array();
		foreach ( self::FONTS as $i => $name ) {
			$font_ids[ $i + 1 ] = $add( '<< /Type /Font /Subtype /Type1 /BaseFont /' . $name . ' /Encoding /WinAnsiEncoding >>' );
		}

		$image_ids = array();
		foreach ( $this->images as $key => $info ) {
			$smask = '';
			if ( isset( $info['alpha'] ) ) {
				$alpha_id = $add( self::stream( '/Type /XObject /Subtype /Image /Width ' . $info['w'] . ' /Height ' . $info['h'] . ' /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode /DecodeParms << /Predictor 15 /Colors 1 /BitsPerComponent 8 /Columns ' . $info['w'] . ' >>', $info['alpha'] ) );
				$smask    = ' /SMask ' . $alpha_id . ' 0 R';
			}
			$image_ids[ $key ] = $add( self::stream( '/Type /XObject /Subtype /Image /Width ' . $info['w'] . ' /Height ' . $info['h'] . ' /ColorSpace ' . $info['cs'] . ' /BitsPerComponent ' . $info['bpc'] . ' /Filter ' . $info['filter'] . ( $info['parms'] ? ' /DecodeParms ' . $info['parms'] : '' ) . $smask, $info['data'] ) );
		}

		$fonts = '';
		foreach ( $font_ids as $n => $id ) {
			$fonts .= '/F' . $n . ' ' . $id . ' 0 R ';
		}
		$xobjects = '';
		foreach ( $image_ids as $key => $id ) {
			$xobjects .= '/' . $key . ' ' . $id . ' 0 R ';
		}
		$resources = $add( '<< /ProcSet [/PDF /Text /ImageC /ImageB] /Font << ' . $fonts . '>>' . ( $xobjects ? ' /XObject << ' . $xobjects . '>>' : '' ) . ' >>' );

		$kids = array();
		foreach ( $this->pages as $content ) {
			$data    = function_exists( 'gzcompress' ) ? gzcompress( $content ) : $content;
			$filter  = function_exists( 'gzcompress' ) ? '/Filter /FlateDecode' : '';
			$stream  = $add( self::stream( $filter, $data ) );
			$kids[]  = $add( '<< /Type /Page /Parent ' . $pages . ' 0 R /MediaBox [0 0 ' . self::num( $this->width ) . ' ' . self::num( $this->height ) . '] /Resources ' . $resources . ' 0 R /Contents ' . $stream . ' 0 R >>' );
		}
		$objects[ $pages - 1 ]   = '<< /Type /Pages /Kids [' . implode( ' ', array_map( function ( $id ) { return $id . ' 0 R'; }, $kids ) ) . '] /Count ' . count( $kids ) . ' >>';
		$objects[ $catalog - 1 ] = '<< /Type /Catalog /Pages ' . $pages . ' 0 R >>';
		$info                    = $add( '<< /Producer (W3PIE Roster Manager) /Title (' . self::escape( self::encode( $this->title ) ) . ') >>' );

		$pdf     = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offsets = array();
		foreach ( $objects as $i => $body ) {
			$offsets[] = strlen( $pdf );
			$pdf      .= ( $i + 1 ) . " 0 obj\n" . $body . "\nendobj\n";
		}
		$xref = strlen( $pdf );
		$pdf .= 'xref' . "\n0 " . ( count( $objects ) + 1 ) . "\n0000000000 65535 f \n";
		foreach ( $offsets as $off ) {
			$pdf .= sprintf( "%010d 00000 n \n", $off );
		}
		$pdf .= 'trailer' . "\n<< /Size " . ( count( $objects ) + 1 ) . ' /Root ' . $catalog . ' 0 R /Info ' . $info . " 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
		return $pdf;
	}

	/* ------------------------------------------------------------------ */

	/**
	 * Add drawing commands to the current page.
	 *
	 * @param string $ops PDF operators.
	 */
	private function out( $ops ) {
		if ( ! $this->pages ) {
			$this->add_page();
		}
		$this->pages[ $this->current ] .= $ops . "\n";
	}

	/**
	 * A stream object.
	 *
	 * @param string $dict Dictionary entries.
	 * @param string $data Stream bytes.
	 * @return string
	 */
	private static function stream( $dict, $data ) {
		return '<< ' . trim( $dict ) . ' /Length ' . strlen( $data ) . " >>\nstream\n" . $data . "\nendstream";
	}

	/**
	 * Number for a PDF operator.
	 *
	 * @param float $n Number.
	 * @return string
	 */
	private static function num( $n ) {
		$s = rtrim( rtrim( sprintf( '%.3F', $n ), '0' ), '.' );
		return '-0' === $s ? '0' : $s;
	}

	/**
	 * UTF-8 to the Windows-1252 bytes the standard fonts use. Characters the
	 * fonts lack become their nearest plain form, or a question mark.
	 *
	 * @param string $text UTF-8 text.
	 * @return string
	 */
	public static function encode( $text ) {
		$text = (string) $text;
		if ( function_exists( 'mb_convert_encoding' ) ) {
			$out = @mb_convert_encoding( $text, 'Windows-1252', 'UTF-8' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		} elseif ( function_exists( 'iconv' ) ) {
			$out = @iconv( 'UTF-8', 'Windows-1252//TRANSLIT', $text ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		} else {
			$out = preg_replace( '/[^\x20-\x7E]/', '?', $text );
		}
		return false === $out ? preg_replace( '/[^\x20-\x7E]/', '?', $text ) : $out;
	}

	/**
	 * Escape bytes for a PDF string.
	 *
	 * @param string $bytes Bytes.
	 * @return string
	 */
	private static function escape( $bytes ) {
		return strtr(
			$bytes,
			array(
				'\\' => '\\\\',
				'('  => '\\(',
				')'  => '\\)',
				"\r" => '\\r',
				"\n" => '\\n',
			)
		);
	}

	/**
	 * Read a JPEG or PNG for embedding.
	 *
	 * @param string $file Path.
	 * @return array|null
	 */
	private static function load_image( $file ) {
		if ( ! is_string( $file ) || '' === $file || ! is_file( $file ) || ! is_readable( $file ) || filesize( $file ) > 5 * 1024 * 1024 ) {
			return null;
		}
		$data = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( false === $data ) {
			return null;
		}
		if ( "\xFF\xD8" === substr( $data, 0, 2 ) ) {
			return self::load_jpeg( $data );
		}
		if ( "\x89PNG\r\n\x1a\n" === substr( $data, 0, 8 ) ) {
			return self::load_png( $data );
		}
		return null;
	}

	/**
	 * JPEG: passed through as it is.
	 *
	 * @param string $data File bytes.
	 * @return array|null
	 */
	private static function load_jpeg( $data ) {
		$size = function_exists( 'getimagesizefromstring' ) ? getimagesizefromstring( $data ) : false;
		if ( ! $size || IMAGETYPE_JPEG !== $size[2] ) {
			return null;
		}
		$channels = isset( $size['channels'] ) ? (int) $size['channels'] : 3;
		if ( 4 === $channels ) {
			return null; // CMYK pictures print oddly; skip them.
		}
		return array(
			'w'      => (int) $size[0],
			'h'      => (int) $size[1],
			'cs'     => 1 === $channels ? '/DeviceGray' : '/DeviceRGB',
			'bpc'    => 8,
			'filter' => '/DCTDecode',
			'parms'  => '',
			'data'   => $data,
		);
	}

	/**
	 * PNG: 8-bit grey, colour or palette, with or without transparency.
	 *
	 * @param string $data File bytes.
	 * @return array|null
	 */
	private static function load_png( $data ) {
		$pos     = 8;
		$len     = strlen( $data );
		$idat    = '';
		$palette = '';
		$w       = 0;
		$h       = 0;
		$bits    = 0;
		$type    = -1;
		$interl  = 0;
		while ( $pos + 8 <= $len ) {
			$n     = unpack( 'N', substr( $data, $pos, 4 ) )[1];
			$chunk = substr( $data, $pos + 4, 4 );
			$body  = substr( $data, $pos + 8, $n );
			$pos  += 12 + $n;
			if ( 'IHDR' === $chunk ) {
				$hdr    = unpack( 'Nw/Nh/Cbits/Ctype/Ccomp/Cfilter/Cinterlace', $body );
				$w      = $hdr['w'];
				$h      = $hdr['h'];
				$bits   = $hdr['bits'];
				$type   = $hdr['type'];
				$interl = $hdr['interlace'];
			} elseif ( 'PLTE' === $chunk ) {
				$palette = $body;
			} elseif ( 'IDAT' === $chunk ) {
				$idat .= $body;
			} elseif ( 'IEND' === $chunk ) {
				break;
			}
		}
		if ( ! $w || ! $h || 8 !== $bits || $interl || '' === $idat || $w * $h > 4000000 ) {
			return null;
		}
		$base = array(
			'w'      => $w,
			'h'      => $h,
			'bpc'    => 8,
			'filter' => '/FlateDecode',
		);
		if ( 0 === $type || 2 === $type || 3 === $type ) {
			$colors = 2 === $type ? 3 : 1;
			if ( 3 === $type ) {
				if ( '' === $palette ) {
					return null;
				}
				$cs = '[/Indexed /DeviceRGB ' . ( strlen( $palette ) / 3 - 1 ) . ' <' . bin2hex( $palette ) . '>]';
			} else {
				$cs = 2 === $type ? '/DeviceRGB' : '/DeviceGray';
			}
			return $base + array(
				'cs'    => $cs,
				'parms' => '<< /Predictor 15 /Colors ' . $colors . ' /BitsPerComponent 8 /Columns ' . $w . ' >>',
				'data'  => $idat,
			);
		}
		if ( 4 !== $type && 6 !== $type ) {
			return null;
		}
		// Split colour and transparency. PNG row filters work byte by byte on
		// the same channel, so the filtered bytes can be split as they are.
		$raw = function_exists( 'gzuncompress' ) ? @gzuncompress( $idat ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $raw ) {
			return null;
		}
		$colors = 6 === $type ? 3 : 1;
		$bpp    = $colors + 1;
		$row    = $w * $bpp + 1;
		if ( strlen( $raw ) < $row * $h ) {
			return null;
		}
		$color = '';
		$alpha = '';
		for ( $y = 0; $y < $h; $y++ ) {
			$line   = substr( $raw, $y * $row, $row );
			$color .= $line[0];
			$alpha .= $line[0];
			for ( $x = 1; $x < $row; $x += $bpp ) {
				$color .= substr( $line, $x, $colors );
				$alpha .= $line[ $x + $colors ];
			}
		}
		return $base + array(
			'cs'    => 6 === $type ? '/DeviceRGB' : '/DeviceGray',
			'parms' => '<< /Predictor 15 /Colors ' . $colors . ' /BitsPerComponent 8 /Columns ' . $w . ' >>',
			'data'  => gzcompress( $color ),
			'alpha' => gzcompress( $alpha ),
		);
	}
}
