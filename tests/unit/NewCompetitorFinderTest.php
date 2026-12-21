<?php
/**
 * Finding who is new to a season at each event.
 *
 * @package MVOC_StreetO
 */

use MVOC\StreetO\Domain\Name_Matcher;
use MVOC\StreetO\Domain\New_Competitor_Finder;
use PHPUnit\Framework\TestCase;

/**
 * @covers \MVOC\StreetO\Domain\New_Competitor_Finder
 */
class NewCompetitorFinderTest extends TestCase {

	private function row( string $first, string $surname, ?int $competitor, string $gender = '', ?int $over55 = null, bool $withdrawn = false ): array {
		return array(
			'raw_first_name'        => $first,
			'raw_surname'           => $surname,
			'raw_club'              => 'MV',
			'raw_gender'            => $gender,
			'raw_is_over55'         => $over55,
			'competitor_id'         => $competitor,
			'course_label'          => '60',
			'resolved_course_label' => '',
			'is_withdrawn'          => $withdrawn,
		);
	}

	private function event( int $number, array $rows, array $start = array() ): array {
		return array(
			'event'         => array( 'id' => $number, 'event_number' => $number ),
			'rows'          => $rows,
			'start_entries' => $start,
		);
	}

	private function competitor( int $id, bool $female, bool $over55 ): array {
		return array(
			'id'        => $id,
			'is_female' => $female,
			'is_over55' => $over55,
		);
	}

	/**
	 * Surnames listed at each event.
	 *
	 * @param array<int,array<string,mixed>> $found Finder output.
	 * @return array<int,string[]>
	 */
	private function names( array $found ): array {
		return array_map( static fn( array $item ): array => array_column( $item['runners'], 'surname' ), $found );
	}

	public function test_a_runner_appears_only_at_the_first_event_they_entered(): void {
		$found = ( new New_Competitor_Finder() )->find(
			array(
				$this->event( 1, array( $this->row( 'Ada', 'Lovelace', 1 ) ) ),
				$this->event( 2, array( $this->row( 'Ada', 'Lovelace', 1 ), $this->row( 'Alan', 'Turing', 2 ) ) ),
				$this->event( 3, array( $this->row( 'Alan', 'Turing', 2 ) ) ),
			),
			array( $this->competitor( 1, true, false ), $this->competitor( 2, false, false ) ),
			array(),
			array()
		);

		$this->assertSame( array( array( 'Lovelace' ), array( 'Turing' ), array() ), $this->names( $found ) );
	}

	public function test_someone_who_ran_in_an_earlier_season_is_new_this_season_but_marked_returning(): void {
		$found = ( new New_Competitor_Finder() )->find(
			array( $this->event( 1, array( $this->row( 'Ada', 'Lovelace', 1 ), $this->row( 'Alan', 'Turing', 2 ) ) ) ),
			array( $this->competitor( 1, true, false ), $this->competitor( 2, false, false ) ),
			array(),
			array( 1 => true )
		);

		$this->assertTrue( $found[0]['runners'][0]['returning'] );
		$this->assertFalse( $found[0]['runners'][1]['returning'] );
	}

	public function test_a_withdrawn_row_does_not_count_as_entering(): void {
		$found = ( new New_Competitor_Finder() )->find(
			array(
				$this->event( 1, array( $this->row( 'Ada', 'Lovelace', 1, '', null, true ) ) ),
				$this->event( 2, array( $this->row( 'Ada', 'Lovelace', 1 ) ) ),
			),
			array( $this->competitor( 1, true, false ) ),
			array(),
			array()
		);

		$this->assertSame( array( array(), array( 'Lovelace' ) ), $this->names( $found ) );
	}

	public function test_an_unconfirmed_name_is_listed_and_flagged(): void {
		$found = ( new New_Competitor_Finder() )->find(
			array( $this->event( 1, array( $this->row( 'Ada', 'Lovelace', null, 'F' ) ) ) ),
			array(),
			array(),
			array()
		);

		$runner = $found[0]['runners'][0];

		$this->assertFalse( $runner['confirmed'] );
		$this->assertStringContainsString( 'not confirmed', $runner['notes'][0] );
	}

	public function test_a_name_confirmed_later_is_not_listed_twice(): void {
		// Unlinked at event 1 but now an alias of competitor 1, who is linked at event 2.
		$aliases = array( Name_Matcher::alias_key( 'Ada', 'Lovelace' ) => 1 );

		$found = ( new New_Competitor_Finder() )->find(
			array(
				$this->event( 1, array( $this->row( 'Ada', 'Lovelace', null ) ) ),
				$this->event( 2, array( $this->row( 'Ada', 'Lovelace', 1 ) ) ),
			),
			array( $this->competitor( 1, true, false ) ),
			$aliases,
			array()
		);

		$this->assertSame( array( array( 'Lovelace' ), array() ), $this->names( $found ) );
	}

	public function test_a_disagreement_with_maprun_is_noted(): void {
		$found = ( new New_Competitor_Finder() )->find(
			array(
				$this->event(
					1,
					array(
						$this->row( 'Ada', 'Lovelace', 1, 'F', 1 ),
						$this->row( 'Alan', 'Turing', 2, 'M', 0 ),
						$this->row( 'Grace', 'Hopper', 3, 'F', 1 ),
					)
				),
			),
			array(
				$this->competitor( 1, false, false ),
				$this->competitor( 2, true, true ),
				$this->competitor( 3, true, true ),
			),
			array(),
			array()
		);

		$by = array_column( $found[0]['runners'], 'notes', 'surname' );

		$this->assertCount( 2, $by['Lovelace'] );
		$this->assertStringContainsString( 'not marked Ladies', $by['Lovelace'][0] );
		$this->assertStringContainsString( 'Over-55', $by['Lovelace'][1] );
		$this->assertCount( 2, $by['Turing'] );
		$this->assertSame( array(), $by['Hopper'] );
	}

	public function test_the_start_list_category_is_shown_and_checked(): void {
		$found = ( new New_Competitor_Finder() )->find(
			array(
				$this->event(
					1,
					array( $this->row( 'Ada', 'Lovelace', 1 ) ),
					array(
						array(
							'first_name'   => 'Ada',
							'surname'      => 'Lovelace',
							'age_category' => 'W55',
						),
					)
				),
			),
			array( $this->competitor( 1, true, false ) ),
			array(),
			array()
		);

		$runner = $found[0]['runners'][0];

		$this->assertSame( 'W55', $runner['start_list'] );
		$this->assertCount( 1, $runner['notes'] );
		$this->assertStringContainsString( 'W55', $runner['notes'][0] );
		$this->assertStringContainsString( 'Over-55', $runner['notes'][0] );
	}

	public function test_runners_are_sorted_by_surname(): void {
		$found = ( new New_Competitor_Finder() )->find(
			array( $this->event( 1, array( $this->row( 'Alan', 'Turing', 2 ), $this->row( 'Ada', 'Lovelace', 1 ) ) ) ),
			array( $this->competitor( 1, true, false ), $this->competitor( 2, false, false ) ),
			array(),
			array()
		);

		$this->assertSame( array( array( 'Lovelace', 'Turing' ) ), $this->names( $found ) );
	}
}
