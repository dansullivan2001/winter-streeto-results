<?php
/**
 * Checks an event's uploads against its start list.
 *
 * The start list says who entered; the MapRun import says who ran. Putting the
 * two side by side answers three questions the co-ordinator otherwise answers
 * by eye:
 *
 *   Who entered and has no result? Some of them did not start — those are
 *   DNS — and some of them did, and their upload is missing or filed under a
 *   different name. The checker cannot tell which, so it only lists them; the
 *   co-ordinator marks the ones who did not start.
 *
 *   Who ran without being on the list? Entries on the day, or a name that
 *   does not match the one entered.
 *
 *   Who ran a different course from the one they entered?
 *
 * Names are matched the way the rest of the plugin matches them — through the
 * confirmed competitor where there is one, otherwise by normalised name — so a
 * "Dave" on the start list and a "David" in MapRun meet once the co-ordinator
 * has confirmed they are the same person, and not before. Nothing is ever
 * merged automatically.
 *
 * Free of WordPress dependencies so it can be unit-tested with plain PHPUnit.
 *
 * @package MVOC_StreetO
 */

namespace MVOC\StreetO\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Compares start-list entries with imported result rows.
 */
class Start_List_Checker {

	public const STARTED  = 'started';
	public const WRONG    = 'other_course';
	public const DNS      = 'dns';
	public const MISSING  = 'missing';
	public const CONFLICT = 'dns_but_ran';

	/**
	 * Check the entries against the results.
	 *
	 * @param array<int,array<string,mixed>> $entries Stored start entries: id, entry_key, first_name, surname, course_label, is_dns.
	 * @param array<int,array<string,mixed>> $results Result rows: competitor_id, first_name, surname, course_label, is_withdrawn.
	 * @param array<string,int>              $aliases Confirmed name => competitor id.
	 * @return array{
	 *     entries:array<int,array<string,mixed>>,
	 *     unlisted:array<int,array<string,mixed>>,
	 *     counts:array<string,int>
	 * }
	 */
	public function check( array $entries, array $results, array $aliases ): array {
		$runs = array();

		foreach ( $results as $result ) {
			if ( ! empty( $result['is_withdrawn'] ) ) {
				continue;
			}

			$runs[] = array(
				'row'    => $result,
				'ids'    => self::identities(
					isset( $result['competitor_id'] ) ? (int) $result['competitor_id'] : null,
					Name_Matcher::alias_key( (string) ( $result['first_name'] ?? '' ), (string) ( $result['surname'] ?? '' ) ),
					$aliases
				),
				'used'   => false,
				'listed' => false,
			);
		}

		$checked = array();

		foreach ( $entries as $index => $entry ) {
			$checked[ $index ] = $entry + array(
				'status'   => self::MISSING,
				'result'   => null,
				'ran'      => null,
			);

			$checked[ $index ]['ids'] = self::identities(
				null,
				(string) ( $entry['entry_key'] ?? Name_Matcher::alias_key( (string) $entry['first_name'], (string) $entry['surname'] ) ),
				$aliases
			);
		}

		// A run on the entered course first, so a runner who entered both
		// courses and ran both is matched to the right run each time; only then
		// is a run on another course taken to be theirs.
		foreach ( array( true, false ) as $same_course ) {
			foreach ( $checked as $index => $entry ) {
				if ( self::STARTED === $entry['status'] || self::WRONG === $entry['status'] ) {
					continue;
				}

				foreach ( $runs as $position => $run ) {
					if ( $run['used'] || ! array_intersect( $entry['ids'], $run['ids'] ) ) {
						continue;
					}

					$ran_course = (string) ( $run['row']['course_label'] ?? '' );
					$is_same    = $ran_course === (string) $entry['course_label'];

					if ( $same_course !== $is_same ) {
						continue;
					}

					$runs[ $position ]['used'] = true;
					$checked[ $index ]['status'] = $is_same ? self::STARTED : self::WRONG;
					$checked[ $index ]['result'] = $run['row']['result_id'] ?? null;
					$checked[ $index ]['ran']    = $ran_course;
					break;
				}
			}
		}

		// Anyone with a run who is on the list at all is "listed", used or not:
		// a second upload by someone already matched is not an unlisted runner.
		foreach ( $runs as $position => $run ) {
			foreach ( $checked as $entry ) {
				if ( array_intersect( $entry['ids'], $run['ids'] ) ) {
					$runs[ $position ]['listed'] = true;
					break;
				}
			}
		}

		$counts = array(
			self::STARTED  => 0,
			self::WRONG    => 0,
			self::DNS      => 0,
			self::MISSING  => 0,
			self::CONFLICT => 0,
		);

		foreach ( $checked as $index => $entry ) {
			$ran = self::STARTED === $entry['status'] || self::WRONG === $entry['status'];

			if ( ! $ran ) {
				$checked[ $index ]['status'] = ! empty( $entry['is_dns'] ) ? self::DNS : self::MISSING;
			}

			// Marked DNS, yet there is a result: the result wins, because a
			// runner cannot both have started and not. Said out loud so the
			// stale mark is cleared rather than quietly ignored.
			$checked[ $index ]['conflict'] = $ran && ! empty( $entry['is_dns'] );

			if ( $checked[ $index ]['conflict'] ) {
				++$counts[ self::CONFLICT ];
			}

			++$counts[ $checked[ $index ]['status'] ];
			unset( $checked[ $index ]['ids'] );
		}

		$unlisted = array();
		foreach ( $runs as $run ) {
			if ( ! $run['listed'] ) {
				$unlisted[] = $run['row'];
			}
		}

		return array(
			'entries'  => array_values( $checked ),
			'unlisted' => $unlisted,
			'counts'   => $counts,
		);
	}

	/**
	 * Pairs that look like one person spelt two ways.
	 *
	 * An entry with no result and a runner who is not on the list, sharing a
	 * surname and a first name that is the same or a known short form of the
	 * other (Dan and Daniel), or one that begins the other, or a near
	 * misspelling. Only ever a suggestion: the co-ordinator decides, and
	 * nothing is linked here.
	 *
	 * @param array<string,mixed> $checked Output of check().
	 * @return array<int,array{entry:array<string,mixed>,run:array<string,mixed>}>
	 */
	public function suggest_links( array $checked ): array {
		$pairs = array();

		foreach ( $checked['entries'] as $entry ) {
			if ( self::MISSING !== $entry['status'] ) {
				continue;
			}

			foreach ( $checked['unlisted'] as $run ) {
				if ( self::same_person_spelt_differently(
					(string) $entry['first_name'],
					(string) $entry['surname'],
					(string) ( $run['first_name'] ?? '' ),
					(string) ( $run['surname'] ?? '' )
				) ) {
					$pairs[] = array(
						'entry' => $entry,
						'run'   => $run,
					);
				}
			}
		}

		return $pairs;
	}

	/**
	 * Whether two spellings are close enough to be worth asking about.
	 *
	 * @param string $first_a   First name on one side.
	 * @param string $surname_a Surname on one side.
	 * @param string $first_b   First name on the other.
	 * @param string $surname_b Surname on the other.
	 */
	private static function same_person_spelt_differently( string $first_a, string $surname_a, string $first_b, string $surname_b ): bool {
		if ( Name_Matcher::normalise( $surname_a ) !== Name_Matcher::normalise( $surname_b ) ) {
			return false;
		}

		$a = Name_Matcher::normalise( $first_a );
		$b = Name_Matcher::normalise( $first_b );

		if ( '' === $a || '' === $b ) {
			return false;
		}

		return Name_Matcher::canonical_first_name( $first_a ) === Name_Matcher::canonical_first_name( $first_b )
			|| ( min( strlen( $a ), strlen( $b ) ) >= 3 && ( 0 === strpos( $a, $b ) || 0 === strpos( $b, $a ) ) )
			|| Name_Matcher::similarity( $a, $b ) >= 80.0;
	}

	/**
	 * Every way a person can be recognised: their competitor id and their name.
	 *
	 * A name that has a confirmed alias also stands for that competitor, which
	 * is how a start-list "Dave" finds a result already confirmed as "David".
	 *
	 * @param int|null          $competitor_id Confirmed competitor, if any.
	 * @param string            $name_key      Normalised "first surname".
	 * @param array<string,int> $aliases       Confirmed name => competitor id.
	 * @return string[]
	 */
	private static function identities( ?int $competitor_id, string $name_key, array $aliases ): array {
		$ids = array();

		if ( null !== $competitor_id && $competitor_id > 0 ) {
			$ids[] = 'c:' . $competitor_id;
		}

		if ( '' !== $name_key ) {
			$ids[] = 'n:' . $name_key;

			if ( isset( $aliases[ $name_key ] ) ) {
				$ids[] = 'c:' . (int) $aliases[ $name_key ];
			}
		}

		return $ids;
	}
}
