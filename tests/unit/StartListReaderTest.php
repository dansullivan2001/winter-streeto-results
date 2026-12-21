<?php
/**
 * Reading a Racesignup start list from an Excel workbook.
 *
 * The workbooks are built here rather than committed, in the two shapes Excel
 * files come in: inline strings, which is what Racesignup writes, and a
 * shared-string table, which is what Excel writes once the file has been
 * opened and saved again. The names are invented.
 *
 * @package MVOC_StreetO
 */

use MVOC\StreetO\Domain\Start_List_Reader;
use PHPUnit\Framework\TestCase;

/**
 * @covers \MVOC\StreetO\Domain\Start_List_Reader
 */
class StartListReaderTest extends TestCase {

	/**
	 * Files to remove afterwards.
	 *
	 * @var string[]
	 */
	private array $files = array();

	protected function tearDown(): void {
		foreach ( $this->files as $file ) {
			@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
	}

	/**
	 * Build a workbook with the given rows.
	 *
	 * @param array<int,array<string,string>> $rows   Column letter => text; header first.
	 * @param bool                            $shared Whether to store text in a shared-string table.
	 */
	private function workbook( array $rows, bool $shared = false ): string {
		$path = tempnam( sys_get_temp_dir(), 'sl' ) . '.xlsx';
		$zip  = new ZipArchive();
		$zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );

		$strings = array();
		$sheet   = '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';

		foreach ( $rows as $number => $row ) {
			$sheet .= '<row r="' . ( $number + 1 ) . '">';

			foreach ( $row as $letter => $text ) {
				$ref = $letter . ( $number + 1 );

				if ( is_int( $text ) ) {
					$sheet .= '<c r="' . $ref . '"><v>' . $text . '</v></c>';
				} elseif ( $shared ) {
					$strings[] = $text;
					$sheet    .= '<c r="' . $ref . '" t="s"><v>' . ( count( $strings ) - 1 ) . '</v></c>';
				} else {
					$sheet .= '<c r="' . $ref . '" t="inlineStr"><is><t>' . htmlspecialchars( $text ) . '</t></is></c>';
				}
			}

			$sheet .= '</row>';
		}

		$sheet .= '</sheetData></worksheet>';

		$zip->addFromString( 'xl/worksheets/sheet1.xml', $sheet );
		$zip->addFromString(
			'xl/workbook.xml',
			'<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>'
		);
		$zip->addFromString(
			'xl/_rels/workbook.xml.rels',
			'<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="worksheet" Target="worksheets/sheet1.xml"/></Relationships>'
		);

		if ( $shared ) {
			$table = '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
			foreach ( $strings as $string ) {
				$table .= '<si><r><t>' . htmlspecialchars( $string ) . '</t></r></si>';
			}
			$zip->addFromString( 'xl/sharedStrings.xml', $table . '</sst>' );
		}

		$zip->close();
		$this->files[] = $path;

		return $path;
	}

	/**
	 * The columns Racesignup writes, in its order, plus one the plugin ignores.
	 *
	 * @return array<string,string>
	 */
	private static function header(): array {
		return array(
			'A' => 'Phase',
			'B' => 'Start Lane',
			'E' => 'Course',
			'G' => 'Name',
			'H' => 'Firstname',
			'I' => 'Surname',
			'J' => 'Fed ID',
			'K' => 'Age Category',
			'M' => 'Class',
			'P' => 'Affiliated Club',
			'D' => 'Actual Start Time',
		);
	}

	public function test_a_racesignup_workbook_is_read(): void {
		$read = Start_List_Reader::read(
			$this->workbook(
				array(
					self::header(),
					array(
						'E' => '60 minute Score',
						'G' => 'Ada Lovelace',
						'H' => 'Ada',
						'I' => 'Lovelace',
						'J' => 398941,
						'K' => 'w55',
						'M' => 'MVOC Member',
						'P' => 'MV',
						'D' => '18:30:00',
					),
					array(
						'E' => '40 minute Score',
						'H' => 'Alan',
						'I' => 'Turing',
						'K' => 'M45',
					),
				)
			)
		);

		$this->assertSame( array(), $read['errors'] );
		$this->assertCount( 2, $read['entries'] );
		$this->assertSame(
			array(
				'first_name'   => 'Ada',
				'surname'      => 'Lovelace',
				'fed_id'       => '398941',
				'age_category' => 'W55',
				'course_label' => '60',
				'club'         => 'MV',
				'entry_class'  => 'MVOC Member',
				'start_time'   => '18:30:00',
			),
			$read['entries'][0]
		);
		$this->assertSame( '40', $read['entries'][1]['course_label'] );
	}

	public function test_a_workbook_saved_again_by_excel_reads_the_same(): void {
		$rows = array(
			self::header(),
			array(
				'E' => '60 minute Score',
				'H' => 'Ada',
				'I' => 'Lovelace',
				'K' => 'W55',
			),
		);

		$this->assertSame(
			Start_List_Reader::read( $this->workbook( $rows ) ),
			Start_List_Reader::read( $this->workbook( $rows, true ) )
		);
	}

	public function test_columns_are_found_by_heading_not_position(): void {
		$read = Start_List_Reader::read(
			$this->workbook(
				array(
					array(
						'A' => 'surname',
						'B' => 'COURSE',
						'C' => 'Nickname',
						'D' => 'Firstname',
					),
					array(
						'A' => 'Lovelace',
						'B' => '40',
						'C' => 'ignored',
						'D' => 'Ada',
					),
				)
			)
		);

		$this->assertSame( 'Ada', $read['entries'][0]['first_name'] );
		$this->assertSame( 'Lovelace', $read['entries'][0]['surname'] );
		$this->assertSame( '40', $read['entries'][0]['course_label'] );
	}

	public function test_a_full_name_column_is_split_when_there_are_no_name_parts(): void {
		$read = Start_List_Reader::parse(
			array(
				array(
					'A' => 'Course',
					'B' => 'Name',
				),
				array(
					'A' => '60 minute Score',
					'B' => 'Mary Ann Smith-Jones',
				),
			)
		);

		$this->assertSame( 'Mary Ann', $read['entries'][0]['first_name'] );
		$this->assertSame( 'Smith-Jones', $read['entries'][0]['surname'] );
	}

	public function test_blank_rows_are_counted_and_skipped(): void {
		$read = Start_List_Reader::parse(
			array(
				array(
					'A' => 'Course',
					'B' => 'Firstname',
					'C' => 'Surname',
				),
				array( 'A' => '60' ),
				array(
					'A' => '60',
					'B' => 'Ada',
					'C' => 'Lovelace',
				),
			)
		);

		$this->assertCount( 1, $read['entries'] );
		$this->assertSame( 1, $read['skipped'] );
	}

	public function test_missing_headings_are_explained(): void {
		$read = Start_List_Reader::parse(
			array(
				array(
					'A' => 'Foo',
					'B' => 'Bar',
				),
			)
		);

		$this->assertSame( array(), $read['entries'] );
		$this->assertStringContainsString( 'Foo, Bar', $read['errors'][0] );
	}

	public function test_a_file_that_is_not_a_workbook_is_refused(): void {
		$path = tempnam( sys_get_temp_dir(), 'sl' );
		file_put_contents( $path, 'name,course' );
		$this->files[] = $path;

		$read = Start_List_Reader::read( $path );

		$this->assertSame( array(), $read['entries'] );
		$this->assertNotEmpty( $read['errors'] );
	}

	/**
	 * @dataProvider category_provider
	 */
	public function test_an_age_category_says_who_is_ladies_and_over_55( string $category, bool $known, bool $female, bool $over55 ): void {
		$this->assertSame(
			array(
				'known'     => $known,
				'is_female' => $female,
				'is_over55' => $over55,
			),
			Start_List_Reader::describe_category( $category )
		);
	}

	public function category_provider(): array {
		return array(
			'W55'           => array( 'W55', true, true, true ),
			'M55'           => array( 'M55', true, false, true ),
			'M65 is over'   => array( 'M65', true, false, true ),
			'W50 is not'    => array( 'W50', true, true, false ),
			'M21'           => array( 'M21', true, false, false ),
			'lower case'    => array( 'w60', true, true, true ),
			'blank'         => array( '', false, false, false ),
			'not a class'   => array( 'Open', false, false, false ),
		);
	}
}
