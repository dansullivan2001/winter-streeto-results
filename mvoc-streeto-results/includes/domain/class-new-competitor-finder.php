<?php
/**
 * Finds who is new to a season at each event.
 *
 * A runner is "new" at the first event of the season they enter, whatever they
 * did in earlier seasons — so event 1 lists the whole field, and every later
 * event lists the people who have not been seen before this season. That is
 * the list the league co-ordinator wants to look through: Ladies, M55 and W55
 * are decided from a runner's competitor record, and the record of someone
 * seen for the first time this season is the one most likely to be wrong,
 * because it was either just created from MapRun's own data or carried over
 * from last year when everyone's age moved on.
 *
 * Each person comes with the evidence to check them against — what MapRun said
 * about their gender and age at that event, what the start list said, and what
 * the plugin has recorded — and with a note wherever those disagree. Whether a
 * returning runner was in an earlier season is shown too, so the list can be
 * narrowed to people the club has never seen.
 *
 * "Entered" means has a result row, of any kind: a failed upload still shows
 * someone turned up. Withdrawn rows are ignored, as everywhere else.
 *
 * Free of WordPress dependencies so it can be unit-tested with plain PHPUnit.
 *
 * @package MVOC_StreetO
 */

namespace MVOC\StreetO\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Lists first appearances in a season, event by event.
 */
class New_Competitor_Finder {

	/**
	 * Find the new competitors at each event.
	 *
	 * @param array<int,array{event:array<string,mixed>,rows:array<int,array<string,mixed>>,start_entries?:array<int,array<string,mixed>>}> $events
	 *        The season's events in running order, each with its stored result rows and, where one was imported, its start entries.
	 * @param array<int,array<string,mixed>> $competitors  Competitors with `is_female` and this season's `is_over55`.
	 * @param array<string,int>              $aliases      Confirmed name => competitor id.
	 * @param array<int,bool>                $earlier      Competitor ids with a result in an earlier season.
	 * @return array<int,array{event:array<string,mixed>,runners:array<int,array<string,mixed>>}>
	 */
	public function find( array $events, array $competitors, array $aliases, array $earlier ): array {
		$by_id = array_column( $competitors, null, 'id' );
		$seen  = array();
		$found = array();

		foreach ( $events as $item ) {
			$entries = self::entries_by_person( $item['start_entries'] ?? array(), $aliases );
			$runners = array();

			foreach ( $item['rows'] as $row ) {
				if ( ! empty( $row['is_withdrawn'] ) ) {
					continue;
				}

				$key = self::person_key( $row, $aliases );

				if ( isset( $seen[ $key ] ) ) {
					continue;
				}

				$seen[ $key ] = true;

				$competitor_id = self::competitor_of( $row, $aliases );
				$competitor    = null === $competitor_id ? null : ( $by_id[ $competitor_id ] ?? null );
				$name_key      = 'n:' . Name_Matcher::alias_key( (string) ( $row['raw_first_name'] ?? '' ), (string) ( $row['raw_surname'] ?? '' ) );
				$entry         = $entries[ $key ] ?? $entries[ $name_key ] ?? null;

				$runners[] = $this->describe( $row, $competitor, $entry, $earlier );
			}

			usort(
				$runners,
				static fn( array $a, array $b ): int => strcasecmp( (string) $a['surname'] . ' ' . $a['first_name'], (string) $b['surname'] . ' ' . $b['first_name'] )
			);

			$found[] = array(
				'event'   => $item['event'],
				'runners' => $runners,
			);
		}

		return $found;
	}

	/**
	 * One runner, with what each source says and where they disagree.
	 *
	 * @param array<string,mixed>      $row         Their first result row.
	 * @param array<string,mixed>|null $competitor  Their competitor record, if confirmed.
	 * @param array<string,mixed>|null $entry       Their start-list entry, if any.
	 * @param array<int,bool>          $earlier     Competitor ids seen in earlier seasons.
	 * @return array<string,mixed>
	 */
	private function describe( array $row, ?array $competitor, ?array $entry, array $earlier ): array {
		$gender    = (string) ( $row['raw_gender'] ?? '' );
		$maprun_55 = isset( $row['raw_is_over55'] ) && null !== $row['raw_is_over55'] ? (bool) $row['raw_is_over55'] : null;
		$sheet     = $entry ? Start_List_Reader::describe_category( (string) ( $entry['age_category'] ?? '' ) ) : null;
		$confirmed = null !== $competitor;
		$is_female = $confirmed && ! empty( $competitor['is_female'] );
		$is_over55 = $confirmed && ! empty( $competitor['is_over55'] );
		$notes     = array();

		if ( ! $confirmed ) {
			$notes[] = 'Name not confirmed yet, so no category is held for this runner.';
		} else {
			if ( 'F' === $gender && ! $is_female ) {
				$notes[] = 'MapRun says female, but not marked Ladies.';
			}

			if ( 'M' === $gender && $is_female ) {
				$notes[] = 'MapRun says male, but marked Ladies.';
			}

			if ( true === $maprun_55 && ! $is_over55 ) {
				$notes[] = 'MapRun\'s year of birth makes them Over-55, but they are not marked so this season.';
			}

			if ( false === $maprun_55 && $is_over55 ) {
				$notes[] = 'Marked Over-55 this season, but MapRun\'s year of birth does not make them so.';
			}

			if ( $sheet && $sheet['known'] ) {
				if ( $sheet['is_female'] !== $is_female ) {
					$notes[] = sprintf( 'Start list says %s, which disagrees with Ladies.', $entry['age_category'] );
				}

				if ( $sheet['is_over55'] !== $is_over55 ) {
					$notes[] = sprintf( 'Start list says %s, which disagrees with Over-55.', $entry['age_category'] );
				}
			}
		}

		return array(
			'first_name'    => (string) ( $row['raw_first_name'] ?? '' ),
			'surname'       => (string) ( $row['raw_surname'] ?? '' ),
			'club'          => (string) ( $row['raw_club'] ?? '' ),
			'course'        => '' !== (string) ( $row['resolved_course_label'] ?? '' )
				? (string) $row['resolved_course_label']
				: (string) ( $row['course_label'] ?? '' ),
			'competitor_id' => $confirmed ? (int) $competitor['id'] : null,
			'confirmed'     => $confirmed,
			'is_female'     => $is_female,
			'is_over55'     => $is_over55,
			'maprun_gender' => $gender,
			'maprun_over55' => $maprun_55,
			'start_list'    => $entry ? (string) ( $entry['age_category'] ?? '' ) : null,
			'returning'     => $confirmed && isset( $earlier[ (int) $competitor['id'] ] ),
			'notes'         => $notes,
		);
	}

	/**
	 * Who a result row belongs to, as a comparable key.
	 *
	 * The confirmed competitor where there is one, else the name — resolved
	 * through the aliases so a name confirmed after the fact still lines up
	 * with the same person's earlier, then-unconfirmed, appearance.
	 *
	 * @param array<string,mixed> $row     Stored result row.
	 * @param array<string,int>   $aliases Confirmed name => competitor id.
	 */
	private static function person_key( array $row, array $aliases ): string {
		$competitor_id = self::competitor_of( $row, $aliases );

		if ( null !== $competitor_id ) {
			return 'c:' . $competitor_id;
		}

		return 'n:' . Name_Matcher::alias_key( (string) ( $row['raw_first_name'] ?? '' ), (string) ( $row['raw_surname'] ?? '' ) );
	}

	/**
	 * The competitor a row is linked to, directly or by a confirmed alias.
	 *
	 * @param array<string,mixed> $row     Stored result row.
	 * @param array<string,int>   $aliases Confirmed name => competitor id.
	 */
	private static function competitor_of( array $row, array $aliases ): ?int {
		if ( ! empty( $row['competitor_id'] ) ) {
			return (int) $row['competitor_id'];
		}

		$key = Name_Matcher::alias_key( (string) ( $row['raw_first_name'] ?? '' ), (string) ( $row['raw_surname'] ?? '' ) );

		return isset( $aliases[ $key ] ) ? (int) $aliases[ $key ] : null;
	}

	/**
	 * An event's start entries keyed the same way as its result rows.
	 *
	 * @param array<int,array<string,mixed>> $entries Start entries.
	 * @param array<string,int>              $aliases Confirmed name => competitor id.
	 * @return array<string,array<string,mixed>>
	 */
	private static function entries_by_person( array $entries, array $aliases ): array {
		$keyed = array();

		foreach ( $entries as $entry ) {
			$name = Name_Matcher::alias_key( (string) $entry['first_name'], (string) $entry['surname'] );
			$key  = isset( $aliases[ $name ] ) ? 'c:' . (int) $aliases[ $name ] : 'n:' . $name;

			$keyed[ $key ] = $keyed[ $key ] ?? $entry;
		}

		return $keyed;
	}
}
