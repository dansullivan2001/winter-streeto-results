<?php
/**
 * Persistence for imported start lists.
 *
 * @package MVOC_StreetO
 */

namespace MVOC\StreetO\Repo;

use MVOC\StreetO\Domain\Name_Matcher;
use MVOC\StreetO\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes start entries.
 */
class Start_List_Repo {

	/**
	 * Every entry for an event, in surname order.
	 *
	 * @param int $event_id Event id.
	 * @return array<int,array<string,mixed>>
	 */
	public function for_event( int $event_id ): array {
		global $wpdb;

		$table = Schema::table( 'start_entries' );
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT * FROM `{$table}` WHERE event_id = %d ORDER BY surname, first_name, course_label", $event_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		return array_map(
			static function ( array $row ): array {
				$row['id']     = (int) $row['id'];
				$row['is_dns'] = (bool) $row['is_dns'];

				return $row;
			},
			$rows ?: array()
		);
	}

	/**
	 * Replace an event's start list with a fresh export, keeping every DNS mark.
	 *
	 * Entries are matched on name and course, so exporting the list again after
	 * late entries have come in adds the new ones, refreshes the rest and drops
	 * anyone who has since withdrawn their entry — without losing a decision the
	 * co-ordinator already made.
	 *
	 * @param int                            $event_id Event id.
	 * @param array<int,array<string,string>> $entries  Rows from Start_List_Reader.
	 * @return array{added:int,updated:int,removed:int}
	 */
	public function replace_for_event( int $event_id, array $entries ): array {
		global $wpdb;

		$table    = Schema::table( 'start_entries' );
		$existing = array();

		foreach ( $this->for_event( $event_id ) as $row ) {
			$existing[ $row['entry_key'] . '|' . $row['course_label'] ] = $row;
		}

		$counts = array(
			'added'   => 0,
			'updated' => 0,
			'removed' => 0,
		);
		$kept   = array();

		foreach ( $entries as $entry ) {
			$key    = Name_Matcher::alias_key( $entry['first_name'], $entry['surname'] );
			$slot   = $key . '|' . $entry['course_label'];
			$values = array(
				'first_name'   => $entry['first_name'],
				'surname'      => $entry['surname'],
				'fed_id'       => $entry['fed_id'],
				'age_category' => $entry['age_category'],
				'club'         => $entry['club'],
				'entry_class'  => $entry['entry_class'],
				'start_time'   => $entry['start_time'],
			);

			if ( isset( $kept[ $slot ] ) ) {
				// The same person twice on one course: one entry, not two.
				continue;
			}

			$kept[ $slot ] = true;

			if ( isset( $existing[ $slot ] ) ) {
				$wpdb->update( $table, $values, array( 'id' => $existing[ $slot ]['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				++$counts['updated'];
				continue;
			}

			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$table,
				$values + array(
					'event_id'     => $event_id,
					'entry_key'    => $key,
					'course_label' => $entry['course_label'],
				)
			);
			++$counts['added'];
		}

		foreach ( $existing as $slot => $row ) {
			if ( ! isset( $kept[ $slot ] ) ) {
				$wpdb->delete( $table, array( 'id' => $row['id'] ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				++$counts['removed'];
			}
		}

		return $counts;
	}

	/**
	 * Record which of the entries on screen are DNS.
	 *
	 * Only the entries that were shown are touched: an entry that was not on
	 * the form is not one the co-ordinator answered.
	 *
	 * @param int   $event_id  Event id.
	 * @param int[] $shown_ids Entry ids that were on the form.
	 * @param int[] $dns_ids   Those among them that were ticked.
	 */
	public function set_dns( int $event_id, array $shown_ids, array $dns_ids ): void {
		global $wpdb;

		$table = Schema::table( 'start_entries' );

		foreach ( array_unique( array_map( 'intval', $shown_ids ) ) as $id ) {
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$table,
				array( 'is_dns' => in_array( $id, $dns_ids, true ) ? 1 : 0 ),
				array(
					'id'       => $id,
					'event_id' => $event_id,
				)
			);
		}
	}

	/**
	 * Remove an event's start list.
	 *
	 * @param int $event_id Event id.
	 */
	public function clear( int $event_id ): void {
		global $wpdb;

		$wpdb->delete( Schema::table( 'start_entries' ), array( 'event_id' => $event_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
