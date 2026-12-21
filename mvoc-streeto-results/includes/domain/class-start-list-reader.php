<?php
/**
 * Reads a Racesignup start list exported as an Excel workbook.
 *
 * Racesignup's export is a single sheet with one row per entry — Course,
 * Firstname, Surname, Fed ID, Age Category (M55, W21 …), Affiliated Club,
 * Class (MVOC Member / Other) and the start window. Only the columns the
 * league needs are read; the rest are ignored, and columns are found by their
 * heading rather than their position, so a reordered or extended export still
 * reads.
 *
 * An .xlsx file is a zip of XML parts, so it is read with ZipArchive and
 * SimpleXML rather than a spreadsheet library: the plugin ships without
 * dependencies and needs four fields from a flat sheet. Both ways Excel stores
 * text are handled — inline strings, which is what Racesignup writes, and the
 * shared-string table, which is what Excel writes if the file has been opened
 * and saved again.
 *
 * Free of WordPress dependencies so it can be unit-tested with plain PHPUnit.
 *
 * @package MVOC_StreetO
 */

namespace MVOC\StreetO\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a start-list workbook into entry rows.
 */
class Start_List_Reader {

	private const NS_MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
	private const NS_REL  = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

	/**
	 * Heading (lower-cased, letters and digits only) => the field it fills.
	 *
	 * @var array<string,string>
	 */
	private const HEADINGS = array(
		'firstname'         => 'first_name',
		'surname'           => 'surname',
		'name'              => 'name',
		'fedid'             => 'fed_id',
		'agecategory'       => 'age_category',
		'course'            => 'course',
		'affiliatedclub'    => 'club',
		'class'             => 'entry_class',
		'actualstarttime'   => 'start_time',
		'selectedstarttime' => 'selected_time',
	);

	/**
	 * Read a workbook from disk.
	 *
	 * @param string $path Path to an .xlsx file.
	 * @return array{entries:array<int,array<string,string>>,errors:string[],skipped:int}
	 */
	public static function read( string $path ): array {
		if ( ! class_exists( '\ZipArchive' ) ) {
			return self::failure( 'This server cannot open Excel files (the PHP zip extension is missing). Ask your host to enable it.' );
		}

		$zip = new \ZipArchive();

		if ( true !== $zip->open( $path ) ) {
			return self::failure( 'That file is not an Excel workbook (.xlsx). Export the start list from Racesignup in Excel format.' );
		}

		$sheet = self::first_sheet_xml( $zip );
		$text  = self::shared_strings( $zip );
		$zip->close();

		if ( null === $sheet ) {
			return self::failure( 'The workbook has no worksheet to read.' );
		}

		return self::parse( self::grid( $sheet, $text ) );
	}

	/**
	 * Turn a grid of cells into entries. Public so tests need no workbook.
	 *
	 * @param array<int,array<string,string>> $grid Rows of column letter => text, header first.
	 * @return array{entries:array<int,array<string,string>>,errors:string[],skipped:int}
	 */
	public static function parse( array $grid ): array {
		$grid = array_values( $grid );

		if ( ! $grid ) {
			return self::failure( 'The workbook is empty.' );
		}

		$columns = array();
		foreach ( $grid[0] as $letter => $heading ) {
			$key = (string) preg_replace( '/[^a-z0-9]+/', '', strtolower( $heading ) );

			if ( isset( self::HEADINGS[ $key ] ) && ! isset( $columns[ self::HEADINGS[ $key ] ] ) ) {
				$columns[ self::HEADINGS[ $key ] ] = $letter;
			}
		}

		$has_names = ( isset( $columns['first_name'] ) && isset( $columns['surname'] ) ) || isset( $columns['name'] );

		if ( ! $has_names || ! isset( $columns['course'] ) ) {
			return self::failure(
				'The first row must carry the headings Course and either Firstname and Surname or Name. '
				. 'Found: ' . implode( ', ', array_filter( array_map( 'trim', $grid[0] ) ) ) . '.'
			);
		}

		$entries = array();
		$skipped = 0;

		foreach ( array_slice( $grid, 1 ) as $row ) {
			$cell = static function ( string $field ) use ( $row, $columns ): string {
				return isset( $columns[ $field ] ) ? trim( (string) ( $row[ $columns[ $field ] ] ?? '' ) ) : '';
			};

			$first   = $cell( 'first_name' );
			$surname = $cell( 'surname' );

			if ( '' === $first && '' === $surname && '' !== $cell( 'name' ) ) {
				list( $first, $surname ) = self::split_name( $cell( 'name' ) );
			}

			if ( '' === $first && '' === $surname ) {
				++$skipped;
				continue;
			}

			$entries[] = array(
				'first_name'   => $first,
				'surname'      => $surname,
				'fed_id'       => preg_replace( '/\.0+$/', '', $cell( 'fed_id' ) ),
				'age_category' => strtoupper( $cell( 'age_category' ) ),
				'course_label' => self::course_label( $cell( 'course' ) ),
				'club'         => $cell( 'club' ),
				'entry_class'  => $cell( 'entry_class' ),
				'start_time'   => '' !== $cell( 'start_time' ) ? $cell( 'start_time' ) : $cell( 'selected_time' ),
			);
		}

		$errors = array();
		if ( ! $entries ) {
			$errors[] = 'No entries were found under the headings.';
		}

		return array(
			'entries' => $entries,
			'errors'  => $errors,
			'skipped' => $skipped,
		);
	}

	/**
	 * The course as the plugin names it: "60 minute Score" is course "60".
	 *
	 * @param string $course Course as Racesignup writes it.
	 */
	public static function course_label( string $course ): string {
		return preg_match( '/\d+/', $course, $match ) ? $match[0] : trim( $course );
	}

	/**
	 * What an age category says about a runner.
	 *
	 * "W55" is a woman in the 55-and-over class, so she belongs in Ladies and in
	 * W55; "M21" is a man in the open class and belongs in neither. Anything
	 * unrecognised says nothing rather than guessing.
	 *
	 * @param string $category Age category, e.g. W55.
	 * @return array{known:bool,is_female:bool,is_over55:bool}
	 */
	public static function describe_category( string $category ): array {
		if ( ! preg_match( '/^([MWF])\s*(\d+)/i', trim( $category ), $match ) ) {
			return array(
				'known'     => false,
				'is_female' => false,
				'is_over55' => false,
			);
		}

		return array(
			'known'     => true,
			'is_female' => 'M' !== strtoupper( $match[1] ),
			'is_over55' => (int) $match[2] >= 55,
		);
	}

	/**
	 * Split "Dave Smith" into first name and surname.
	 *
	 * @param string $name Full name.
	 * @return array{0:string,1:string}
	 */
	private static function split_name( string $name ): array {
		$parts   = preg_split( '/\s+/', trim( $name ) ) ?: array();
		$surname = (string) array_pop( $parts );

		return array( implode( ' ', $parts ), $surname );
	}

	/**
	 * A failed read.
	 *
	 * @param string $message What went wrong.
	 * @return array{entries:array<int,array<string,string>>,errors:string[],skipped:int}
	 */
	private static function failure( string $message ): array {
		return array(
			'entries' => array(),
			'errors'  => array( $message ),
			'skipped' => 0,
		);
	}

	/**
	 * The XML of the workbook's first sheet.
	 *
	 * @param \ZipArchive $zip Open workbook.
	 */
	private static function first_sheet_xml( \ZipArchive $zip ): ?string {
		$target = null;

		$workbook = $zip->getFromName( 'xl/workbook.xml' );
		$rels     = $zip->getFromName( 'xl/_rels/workbook.xml.rels' );

		if ( false !== $workbook && false !== $rels ) {
			$book = self::xml( $workbook );
			$map  = self::xml( $rels );

			if ( $book && $map && isset( $book->sheets->sheet[0] ) ) {
				$id = (string) $book->sheets->sheet[0]->attributes( self::NS_REL )['id'];

				foreach ( $map->Relationship as $relationship ) {
					if ( (string) $relationship['Id'] === $id ) {
						$path   = (string) $relationship['Target'];
						$target = 0 === strpos( $path, '/' ) ? ltrim( $path, '/' ) : 'xl/' . $path;
					}
				}
			}
		}

		foreach ( array_filter( array( $target, 'xl/worksheets/sheet1.xml' ) ) as $candidate ) {
			$xml = $zip->getFromName( $candidate );

			if ( false !== $xml ) {
				return $xml;
			}
		}

		return null;
	}

	/**
	 * The shared-string table, if the workbook has one.
	 *
	 * @param \ZipArchive $zip Open workbook.
	 * @return string[]
	 */
	private static function shared_strings( \ZipArchive $zip ): array {
		$xml = $zip->getFromName( 'xl/sharedStrings.xml' );
		$doc = false === $xml ? null : self::xml( $xml );

		if ( ! $doc ) {
			return array();
		}

		$strings = array();
		foreach ( $doc->si as $item ) {
			$strings[] = self::text_of( $item );
		}

		return $strings;
	}

	/**
	 * A worksheet as rows of column letter => text.
	 *
	 * @param string   $xml     Worksheet XML.
	 * @param string[] $strings Shared strings.
	 * @return array<int,array<string,string>>
	 */
	private static function grid( string $xml, array $strings ): array {
		$doc = self::xml( $xml );
		if ( ! $doc ) {
			return array();
		}

		$grid = array();

		foreach ( $doc->sheetData->row as $row ) {
			$cells = array();
			$next  = 0;

			foreach ( $row->c as $cell ) {
				// Columns come from the cell reference, not the position:
				// empty cells are simply absent from the XML.
				$letter = preg_match( '/^[A-Z]+/', (string) $cell['r'], $match )
					? $match[0]
					: self::letter( $next );
				$next   = self::index( $letter ) + 1;
				$type   = (string) $cell['t'];

				if ( 'inlineStr' === $type ) {
					$value = self::text_of( $cell->is );
				} elseif ( 's' === $type ) {
					$value = $strings[ (int) $cell->v ] ?? '';
				} else {
					$value = isset( $cell->v ) ? (string) $cell->v : '';
				}

				if ( '' !== trim( $value ) ) {
					$cells[ $letter ] = $value;
				}
			}

			$grid[] = $cells;
		}

		return $grid;
	}

	/**
	 * All the text in a string item, including rich-text runs.
	 *
	 * @param \SimpleXMLElement $item An `is` or `si` element.
	 */
	private static function text_of( \SimpleXMLElement $item ): string {
		$text = '';

		foreach ( $item->xpath( './/*[local-name()="t"]' ) ?: array() as $node ) {
			$text .= (string) $node;
		}

		return $text;
	}

	/**
	 * Parse XML without ever fetching an external entity.
	 *
	 * @param string $xml XML text.
	 */
	private static function xml( string $xml ): ?\SimpleXMLElement {
		$previous = libxml_use_internal_errors( true );
		$doc      = simplexml_load_string( $xml, \SimpleXMLElement::class, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		return false === $doc ? null : $doc;
	}

	/**
	 * Column letters to a zero-based index.
	 *
	 * @param string $letter Column letters, e.g. "AB".
	 */
	private static function index( string $letter ): int {
		$index = 0;

		foreach ( str_split( $letter ) as $char ) {
			$index = $index * 26 + ( ord( $char ) - 64 );
		}

		return $index - 1;
	}

	/**
	 * Zero-based index to column letters.
	 *
	 * @param int $index Column index.
	 */
	private static function letter( int $index ): string {
		$letter = '';

		for ( ++$index; $index > 0; $index = intdiv( $index - 1, 26 ) ) {
			$letter = chr( 65 + ( $index - 1 ) % 26 ) . $letter;
		}

		return $letter;
	}
}
