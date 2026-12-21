<?php
/**
 * Checking an event's uploads against its start list.
 *
 * @package MVOC_StreetO
 */

use MVOC\StreetO\Domain\Name_Matcher;
use MVOC\StreetO\Domain\Start_List_Checker;
use PHPUnit\Framework\TestCase;

/**
 * @covers \MVOC\StreetO\Domain\Start_List_Checker
 */
class StartListCheckerTest extends TestCase {

	private function entry( int $id, string $first, string $surname, string $course = '60', bool $dns = false ): array {
		return array(
			'id'           => $id,
			'entry_key'    => Name_Matcher::alias_key( $first, $surname ),
			'first_name'   => $first,
			'surname'      => $surname,
			'course_label' => $course,
			'is_dns'       => $dns,
		);
	}

	private function result( int $id, string $first, string $surname, string $course = '60', ?int $competitor = null, bool $withdrawn = false ): array {
		return array(
			'result_id'     => $id,
			'first_name'    => $first,
			'surname'       => $surname,
			'course_label'  => $course,
			'competitor_id' => $competitor,
			'is_withdrawn'  => $withdrawn,
		);
	}

	/**
	 * Status of each entry by surname.
	 *
	 * @param array<string,mixed> $checked Output of check().
	 * @return array<string,string>
	 */
	private function statuses( array $checked ): array {
		return array_column( $checked['entries'], 'status', 'surname' );
	}

	public function test_a_runner_with_a_result_started(): void {
		$checked = ( new Start_List_Checker() )->check(
			array( $this->entry( 1, 'Ada', 'Lovelace' ) ),
			array( $this->result( 10, 'Ada', 'Lovelace' ) ),
			array()
		);

		$this->assertSame( array( 'Lovelace' => 'started' ), $this->statuses( $checked ) );
		$this->assertSame( 10, $checked['entries'][0]['result'] );
		$this->assertSame( array(), $checked['unlisted'] );
	}

	public function test_an_entry_with_no_result_is_missing_until_marked_dns(): void {
		$entries = array(
			$this->entry( 1, 'Ada', 'Lovelace' ),
			$this->entry( 2, 'Alan', 'Turing', '60', true ),
		);

		$checked = ( new Start_List_Checker() )->check( $entries, array(), array() );

		$this->assertSame( array( 'Lovelace' => 'missing', 'Turing' => 'dns' ), $this->statuses( $checked ) );
		$this->assertSame( 1, $checked['counts']['missing'] );
		$this->assertSame( 1, $checked['counts']['dns'] );
	}

	public function test_a_runner_marked_dns_who_has_a_result_is_a_conflict_and_counts_as_started(): void {
		$checked = ( new Start_List_Checker() )->check(
			array( $this->entry( 1, 'Ada', 'Lovelace', '60', true ) ),
			array( $this->result( 10, 'Ada', 'Lovelace' ) ),
			array()
		);

		$this->assertSame( 'started', $checked['entries'][0]['status'] );
		$this->assertTrue( $checked['entries'][0]['conflict'] );
		$this->assertSame( 1, $checked['counts']['dns_but_ran'] );
		$this->assertSame( 0, $checked['counts']['dns'] );
	}

	public function test_a_withdrawn_result_is_not_a_start(): void {
		$checked = ( new Start_List_Checker() )->check(
			array( $this->entry( 1, 'Ada', 'Lovelace' ) ),
			array( $this->result( 10, 'Ada', 'Lovelace', '60', null, true ) ),
			array()
		);

		$this->assertSame( 'missing', $checked['entries'][0]['status'] );
	}

	public function test_a_failed_upload_still_counts_as_having_started(): void {
		$row                = $this->result( 10, 'Ada', 'Lovelace' );
		$row['is_failed']   = true;
		$row['is_excluded'] = true;

		$checked = ( new Start_List_Checker() )->check( array( $this->entry( 1, 'Ada', 'Lovelace' ) ), array( $row ), array() );

		$this->assertSame( 'started', $checked['entries'][0]['status'] );
	}

	public function test_someone_who_ran_without_entering_is_listed_as_unlisted(): void {
		$checked = ( new Start_List_Checker() )->check(
			array( $this->entry( 1, 'Ada', 'Lovelace' ) ),
			array(
				$this->result( 10, 'Ada', 'Lovelace' ),
				$this->result( 11, 'Grace', 'Hopper' ),
			),
			array()
		);

		$this->assertCount( 1, $checked['unlisted'] );
		$this->assertSame( 'Hopper', $checked['unlisted'][0]['surname'] );
	}

	public function test_a_second_upload_by_a_listed_runner_is_not_unlisted(): void {
		$checked = ( new Start_List_Checker() )->check(
			array( $this->entry( 1, 'Ada', 'Lovelace' ) ),
			array(
				$this->result( 10, 'Ada', 'Lovelace' ),
				$this->result( 11, 'Ada', 'Lovelace' ),
			),
			array()
		);

		$this->assertSame( array(), $checked['unlisted'] );
	}

	public function test_a_different_course_is_reported_not_treated_as_dns(): void {
		$checked = ( new Start_List_Checker() )->check(
			array( $this->entry( 1, 'Ada', 'Lovelace', '60' ) ),
			array( $this->result( 10, 'Ada', 'Lovelace', '40' ) ),
			array()
		);

		$this->assertSame( 'other_course', $checked['entries'][0]['status'] );
		$this->assertSame( '40', $checked['entries'][0]['ran'] );
	}

	public function test_entering_both_courses_and_running_one_leaves_the_other_missing(): void {
		$checked = ( new Start_List_Checker() )->check(
			array(
				$this->entry( 1, 'Ada', 'Lovelace', '60' ),
				$this->entry( 2, 'Ada', 'Lovelace', '40' ),
			),
			array( $this->result( 10, 'Ada', 'Lovelace', '60' ) ),
			array()
		);

		$this->assertSame( 'started', $checked['entries'][0]['status'] );
		$this->assertSame( 'missing', $checked['entries'][1]['status'] );
	}

	public function test_a_confirmed_competitor_links_a_different_spelling(): void {
		// "Dave" entered, "David" ran; the co-ordinator has confirmed both
		// spellings are competitor 7. Until then they would not match.
		$aliases = array(
			Name_Matcher::alias_key( 'Dave', 'Smith' ) => 7,
		);

		$checker = new Start_List_Checker();
		$entries = array( $this->entry( 1, 'Dave', 'Smith' ) );
		$results = array( $this->result( 10, 'Davidson', 'Smith', '60', 7 ) );

		$this->assertSame( 'started', $checker->check( $entries, $results, $aliases )['entries'][0]['status'] );
		$this->assertSame( 'missing', $checker->check( $entries, array( $this->result( 10, 'Davidson', 'Smith', '60', null ) ), array() )['entries'][0]['status'] );
	}

	public function test_a_nickname_is_not_matched_until_the_names_are_confirmed(): void {
		// Matching by name is exact on purpose: guessing that Dave is David is
		// the automatic merge the plugin refuses to make anywhere else.
		$checked = ( new Start_List_Checker() )->check(
			array( $this->entry( 1, 'Dave', 'Smith' ) ),
			array( $this->result( 10, 'David', 'Smith' ) ),
			array()
		);

		$this->assertSame( 'missing', $checked['entries'][0]['status'] );
		$this->assertCount( 1, $checked['unlisted'] );
	}

	/**
	 * Pairs suggested for a set of entries and results.
	 *
	 * @param array<int,array<string,mixed>> $entries Start entries.
	 * @param array<int,array<string,mixed>> $results Result rows.
	 * @return string[] "entry name > run name".
	 */
	private function suggestions( array $entries, array $results ): array {
		$checker = new Start_List_Checker();

		return array_map(
			static fn( array $pair ): string => $pair['entry']['first_name'] . ' > ' . $pair['run']['first_name'],
			$checker->suggest_links( $checker->check( $entries, $results, array() ) )
		);
	}

	public function test_a_short_form_of_a_first_name_is_suggested(): void {
		$this->assertSame(
			array( 'Daniel > Dan' ),
			$this->suggestions(
				array( $this->entry( 1, 'Daniel', 'Sullivan' ) ),
				array( $this->result( 10, 'Dan', 'Sullivan', '60', 5 ) )
			)
		);
	}

	public function test_a_name_that_begins_the_other_or_is_near_a_misspelling_is_suggested(): void {
		$this->assertSame(
			array( 'Christopher > Chris' ),
			$this->suggestions( array( $this->entry( 1, 'Christopher', 'Marsh' ) ), array( $this->result( 10, 'Chris', 'Marsh' ) ) )
		);
		$this->assertSame(
			array( 'Catherine > Katherine' ),
			$this->suggestions( array( $this->entry( 1, 'Catherine', 'Marsh' ) ), array( $this->result( 10, 'Katherine', 'Marsh' ) ) )
		);
	}

	public function test_a_different_surname_or_unrelated_first_name_is_not_suggested(): void {
		$this->assertSame( array(), $this->suggestions( array( $this->entry( 1, 'Daniel', 'Sullivan' ) ), array( $this->result( 10, 'Dan', 'Smith' ) ) ) );
		$this->assertSame( array(), $this->suggestions( array( $this->entry( 1, 'Daniel', 'Sullivan' ) ), array( $this->result( 10, 'Peter', 'Sullivan' ) ) ) );
	}

	public function test_an_entry_marked_dns_is_not_suggested_a_link(): void {
		$this->assertSame(
			array(),
			$this->suggestions(
				array( $this->entry( 1, 'Daniel', 'Sullivan', '60', true ) ),
				array( $this->result( 10, 'Dan', 'Sullivan' ) )
			)
		);
	}

	public function test_linking_the_start_list_spelling_makes_the_pair_match(): void {
		// What the Same person button does: alias the start-list spelling to
		// the competitor the MapRun name is confirmed as.
		$aliases = array( Name_Matcher::alias_key( 'Daniel', 'Sullivan' ) => 5 );

		$checked = ( new Start_List_Checker() )->check(
			array( $this->entry( 1, 'Daniel', 'Sullivan' ) ),
			array( $this->result( 10, 'Dan', 'Sullivan', '60', 5 ) ),
			$aliases
		);

		$this->assertSame( 'started', $checked['entries'][0]['status'] );
		$this->assertSame( array(), $checked['unlisted'] );
	}
}
