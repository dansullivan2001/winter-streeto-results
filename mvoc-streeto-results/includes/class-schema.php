<?php
/**
 * Database schema and migrations.
 *
 * The design keeps three layers strictly separate:
 *
 *   raw       - `fetches` holds every MapRun response verbatim, never edited.
 *   overrides - `overrides` holds corrections as their own rows.
 *   computed  - event and league tables are derived from raw + overrides.
 *
 * This is what lets the co-ordinator re-fetch an event without losing the
 * corrections they have already made, and lets any published number be traced
 * back to the MapRun response it came from.
 *
 * @package MVOC_StreetO
 */

namespace MVOC\StreetO;

defined( 'ABSPATH' ) || exit;

/**
 * Table definitions, created and migrated with dbDelta.
 */
class Schema {

	/**
	 * Bumped whenever a table definition changes.
	 *
	 * 2: penalty columns on results, organiser on events, result_competitors
	 *    join table — all needed once the scoring rules were pinned down.
	 * 3: competitors.year_of_birth (written by the repo since M3 but never
	 *    added here), plus results.is_withdrawn and events.published_at.
	 *    resolved_penalty becomes nullable so that a penalty corrected *to*
	 *    zero is distinguishable from no correction at all.
	 * 4: results.raw_year_of_birth. Without it the Over-55 category could not
	 *    be derived when creating a competitor from an already-imported row,
	 *    because MapRun's YearOfBirth was parsed and then thrown away.
	 * 5: series.is_active, so a shortcode can name the current season without
	 *    every page having to be edited when the season rolls over.
	 * 7: event_sources gains a unique key on (event_id, course_label). Without
	 *    it a second row for the same course could exist, and clearing a name
	 *    would delete one and leave the other - which looks exactly like the
	 *    save being ignored.
	 * 6: no birth year is stored anywhere. Over-55 is derived from MapRun at
	 *    import and kept as a flag per season in series_competitors, so an
	 *    ageing runner joins the category from the season it applies rather
	 *    than retroactively across every season already published.
	 * 8: event_organisers join table replaces events.organiser_competitor_id,
	 *    so the rare event run jointly by two or more people can list them all
	 *    rather than forcing one name into a single column. Existing values
	 *    are migrated in before the column is dropped.
	 * 9: events.page_id — the WP page created for an event's results, if any.
	 * 10: results.raw_start_local, raw_finish_local and raw_course_revision.
	 *    The duplicate detector identifies a run by name, start, finish and
	 *    elapsed time, and MapRun supplied all four — but only the elapsed time
	 *    was ever stored, so on a stored row the detector found nothing to
	 *    compare and every event reported no duplicates. The revision goes with
	 *    them because it is the thing that tells the co-ordinator which of two
	 *    scorings is which.
	 * 11: no table change — the active series is moved onto the league points
	 *    ladder that now starts at 100 for first place. The whole config is
	 *    serialised onto the series row, so a series created before that change
	 *    carries the old ladder and would go on scoring 50 for a win however
	 *    many times the plugin was updated.
	 * 12: results.raw_track_start_utc. MapRun's only date field, and the sole
	 *    way to tell a run done on the night from one done months later on a
	 *    course that stayed live — every other moment in a row is a time of day
	 *    with no date attached. A real December event carried a row from the
	 *    following April, scored and ranked like any other.
	 * 13: results.is_checked. The zero-time and off-date warnings had no way to
	 *    be answered except by excluding the row, so a row the co-ordinator had
	 *    looked at and decided was genuine went on warning for the rest of the
	 *    season. A standing warning about a decision already made is what
	 *    teaches someone to ignore the colour, and then the next real one goes
	 *    unread. Defaults to 0, so nothing already imported is treated as
	 *    checked.
	 * 14: results.score_source — which field a row's score came from, or
	 *    `punches` where MapRun reported none and the plugin rebuilt it from
	 *    the control record. A rebuilt score is the plugin's arithmetic rather
	 *    than MapRun's answer, and a co-ordinator publishing it should be able
	 *    to see that on the row. Defaults to empty, which is the honest reading
	 *    of every row imported before the column existed: unrecorded, not
	 *    MapRun's.
	 * 16: start_entries — a Racesignup start list per event, one row per
	 *    runner and course, with the co-ordinator's DNS mark against it. A new
	 *    table rather than columns on results: a runner who did not start has
	 *    no result row to carry anything.
	 */
	public const DB_VERSION = 16;

	public const OPTION_DB_VERSION = 'mvoc_streeto_db_version';

	/**
	 * Table name (without prefix) => short description.
	 */
	private const TABLES = array(
		'series',
		'events',
		'event_organisers',
		'event_sources',
		'fetches',
		'competitors',
		'series_competitors',
		'aliases',
		'results',
		'result_competitors',
		'overrides',
		'scoring_rule_sets',
		'start_entries',
	);

	/**
	 * Fully qualified table name for a logical table.
	 *
	 * @param string $table Logical name, e.g. 'results'.
	 */
	public static function table( string $table ): string {
		global $wpdb;

		return $wpdb->prefix . 'mvoc_so_' . $table;
	}

	/**
	 * Create or migrate all tables.
	 */
	public static function install(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// A unique key cannot be added over existing duplicates, so any are
		// collapsed first - keeping the newest, which is what a co-ordinator
		// most recently typed.
		self::deduplicate_event_sources();

		foreach ( self::definitions() as $sql ) {
			dbDelta( $sql );
		}

		self::migrate_organisers();
		self::drop_retired_columns();
		self::backfill_run_identity();
		self::backfill_punches();
		self::migrate_points_ladder();

		update_option( self::OPTION_DB_VERSION, self::DB_VERSION );
	}

	/**
	 * Collapse duplicate MapRun sources for the same event and course.
	 *
	 * Runs before dbDelta so the unique key added in v7 can be applied. Keeps
	 * the highest id, on the basis that it is the most recent thing entered.
	 */
	private static function deduplicate_event_sources(): void {
		global $wpdb;

		$table = self::table( 'event_sources' );

		if ( ! $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			return;
		}

		$duplicates = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT event_id, course_label, MAX(id) AS keep
			 FROM `{$table}`
			 GROUP BY event_id, course_label
			 HAVING COUNT(*) > 1", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);

		foreach ( $duplicates ?: array() as $row ) {
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"DELETE FROM `{$table}` WHERE event_id = %d AND course_label = %s AND id <> %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$row['event_id'],
					$row['course_label'],
					$row['keep']
				)
			);
		}
	}

	/**
	 * Move existing single organisers into the new join table.
	 *
	 * Runs after dbDelta creates event_organisers but before the old column is
	 * dropped, so the one organiser every event already had is not lost. Safe
	 * to run more than once: the unique key on (event_id, competitor_id) makes
	 * a re-run a no-op once the row is already there.
	 */
	private static function migrate_organisers(): void {
		global $wpdb;

		$events_table = self::table( 'events' );

		if ( ! $wpdb->get_var( "SHOW COLUMNS FROM `{$events_table}` LIKE 'organiser_competitor_id'" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			return;
		}

		$organisers_table = self::table( 'event_organisers' );

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"INSERT IGNORE INTO `{$organisers_table}` (event_id, competitor_id)
			 SELECT id, organiser_competitor_id FROM `{$events_table}`
			 WHERE organiser_competitor_id IS NOT NULL" // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);
	}

	/**
	 * Fill in the run-identity columns added in v10 and v11 from the snapshots.
	 *
	 * Every MapRun response is kept verbatim in `fetches`, and each result row
	 * records the fetch it was written from — so the start, finish and course
	 * revision that v10 adds, and the track start date that v11 adds, can be
	 * recovered without asking the co-ordinator to re-import a season. Without
	 * this the duplicate detector would stay blind, and no past event could be
	 * checked for a run done on the wrong day, until every event had been
	 * fetched again — a step nobody would know they had to take.
	 *
	 * A row is selected when either generation of column is still empty, so a
	 * site already on v10 has its rows revisited for the v11 column alone.
	 *
	 * Touches only those four columns. No resolved value, exclusion or
	 * competitor link is written, so corrections already made are untouched.
	 *
	 * Rows are matched on (fetch_id, maprun_id), which is exact: MapRun ids are
	 * unique within a response, and the fetch id records which response this
	 * row came from.
	 */
	private static function backfill_run_identity(): void {
		global $wpdb;

		$results = self::table( 'results' );
		$fetches = self::table( 'fetches' );

		// Only rows not yet filled in, so a later upgrade normally costs one
		// query and nothing else. A row whose response carried no start time
		// stays selected and is retried, which is a bounded cost on an upgrade
		// and cheaper than a marker column to record that it was tried.
		$fetch_ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT DISTINCT fetch_id FROM `{$results}`
			 WHERE fetch_id > 0 AND maprun_id <> ''
			   AND ( raw_start_local = '' OR raw_track_start_utc = '' )" // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);

		foreach ( $fetch_ids ?: array() as $fetch_id ) {
			$payload = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT payload FROM `{$fetches}` WHERE id = %d", (int) $fetch_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);

			if ( ! is_string( $payload ) ) {
				continue;
			}

			// A snapshot that no longer parses is skipped rather than fatal:
			// the columns simply stay empty, which is where they started.
			foreach ( MapRun\Parser::identities( $payload ) as $maprun_id => $identity ) {
				$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$results,
					array(
						'raw_track_start_utc' => $identity['track_start_utc'],
						'raw_start_local'     => $identity['start_local'],
						'raw_finish_local'    => $identity['finish_local'],
						'raw_course_revision' => $identity['course_revision'],
					),
					array(
						'fetch_id'  => (int) $fetch_id,
						'maprun_id' => (string) $maprun_id,
					),
					array( '%s', '%s', '%s', '%d' ),
					array( '%d', '%s' )
				);
			}
		}
	}

	/**
	 * Give already-imported rows their punch record.
	 *
	 * Punches were parsed on every import but not kept, and a custom scoring
	 * scheme needs them. They are read back out of the snapshot each row's
	 * import kept, so an existing season is repaired without being fetched
	 * again. Only rows still without punches are touched, so a later upgrade
	 * costs one query; a row whose response carried none stays NULL.
	 */
	private static function backfill_punches(): void {
		global $wpdb;

		$results = self::table( 'results' );
		$fetches = self::table( 'fetches' );

		$fetch_ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT DISTINCT fetch_id FROM `{$results}`
			 WHERE fetch_id > 0 AND maprun_id <> '' AND raw_punches IS NULL" // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);

		foreach ( $fetch_ids ?: array() as $fetch_id ) {
			$payload = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT payload FROM `{$fetches}` WHERE id = %d", (int) $fetch_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);

			if ( ! is_string( $payload ) ) {
				continue;
			}

			foreach ( MapRun\Parser::punch_lists( $payload ) as $maprun_id => $punches ) {
				if ( ! $punches ) {
					continue;
				}

				$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$results,
					array( 'raw_punches' => wp_json_encode( $punches ) ),
					array(
						'fetch_id'  => (int) $fetch_id,
						'maprun_id' => (string) $maprun_id,
					),
					array( '%s' ),
					array( '%d', '%s' )
				);
			}
		}
	}

	/**
	 * Move the active series onto the current league points ladder.
	 *
	 * A series stores the whole scoring config as JSON, so the ladder it was
	 * created with is the ladder it keeps: updating the plugin changes what a
	 * new season scores and nothing about a season already under way. The
	 * ladder now starts at 100 for first place, and the season being run has to
	 * follow it, or the club would publish a table scoring 50 for a win from a
	 * plugin that documents 100.
	 *
	 * Only the active series. A completed season stays as it was published:
	 * every result in it would otherwise gain 50 points, and because a runner
	 * with five counting scores gains 250 where one with three gains 150, the
	 * order of a finished table could change months after the fact.
	 *
	 * Nothing is recomputed or stored: positions and league points are worked
	 * out from the config every time a table is rendered, so the new ladder
	 * applies to events already published as soon as the cache is dropped.
	 */
	private static function migrate_points_ladder(): void {
		global $wpdb;

		$table = self::table( 'series' );

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT id, scoring_config FROM `{$table}` WHERE is_active = 1 LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);

		if ( ! $row ) {
			return;
		}

		$migrated = self::series_config_on_current_ladder( (string) $row['scoring_config'] );

		if ( null === $migrated ) {
			return;
		}

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$table,
			array( 'scoring_config' => $migrated ),
			array( 'id' => (int) $row['id'] ),
			array( '%s' ),
			array( '%d' )
		);

		// Every cached table was built on the old ladder.
		League_Cache::bump();
	}

	/**
	 * A stored scoring config rewritten onto the current ladder.
	 *
	 * Replaces only a ladder that is exactly what the old default produced —
	 * 50 for first, falling by one to 1 for fiftieth. Anything else is either
	 * already current or a ladder somebody set deliberately, and overwriting
	 * either would be guessing. A config with no ladder of its own is likewise
	 * left alone: it already picks up whatever the code's default is.
	 *
	 * Kept separate from the query above, and public, so the decision can be
	 * tested without a database.
	 *
	 * @param string $json Stored `scoring_config` JSON.
	 * @return string|null Replacement JSON, or null to leave the row as it is.
	 */
	public static function series_config_on_current_ladder( string $json ): ?string {
		$stored = json_decode( $json, true );

		if ( ! is_array( $stored ) || ! isset( $stored['points_ladder'] ) || ! is_array( $stored['points_ladder'] ) ) {
			return null;
		}

		$retired = array();
		for ( $position = 1; $position <= 50; $position++ ) {
			$retired[] = 51 - $position;
		}

		if ( array_map( 'intval', array_values( $stored['points_ladder'] ) ) !== $retired ) {
			return null;
		}

		$stored['points_ladder'] = ( new Domain\Scoring_Config() )->points_ladder;

		// Plain json_encode, as Scoring_Config::to_json does and for the same
		// reason: this is stored data, with no output escaping to do.
		return (string) json_encode( $stored ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
	}

	/**
	 * Drop columns that no longer exist in the schema.
	 *
	 * dbDelta only ever adds and widens, so a column removed from the
	 * definitions above would otherwise sit in the database indefinitely. That
	 * matters here because these two held dates of birth: leaving them behind
	 * would mean the data was still there while the code claimed otherwise.
	 */
	private static function drop_retired_columns(): void {
		global $wpdb;

		$retired = array(
			'competitors' => array( 'year_of_birth', 'is_over55' ),
			'results'     => array( 'raw_year_of_birth' ),
			'events'      => array( 'organiser_competitor_id' ),
		);

		foreach ( $retired as $table_name => $columns ) {
			$table = self::table( $table_name );

			foreach ( $columns as $column ) {
				// A column name cannot be bound as a parameter, so it is checked
				// against a strict pattern first. The list above is hard-coded,
				// but an identifier being concatenated into DDL should never
				// depend on that staying true.
				if ( ! preg_match( '/^[a-z_][a-z0-9_]*$/', $column ) ) {
					continue;
				}

				$exists = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $column ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				);

				if ( $exists ) {
					$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `{$column}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
				}
			}
		}
	}

	/**
	 * Run migrations if the stored version is behind the code.
	 *
	 * Called on every load so that updating the plugin files is enough; the
	 * co-ordinator never has to remember to deactivate and reactivate.
	 */
	public static function maybe_upgrade(): void {
		if ( (int) get_option( self::OPTION_DB_VERSION, 0 ) === self::DB_VERSION ) {
			return;
		}

		self::install();
	}

	/**
	 * All CREATE TABLE statements, in dbDelta's required format.
	 *
	 * dbDelta is fussy: two spaces after PRIMARY KEY, one field per line, and
	 * KEY names must be present. Reformatting this casually will break it.
	 *
	 * @return string[]
	 */
	private static function definitions(): array {
		global $wpdb;

		$charset = $wpdb->get_charset_collate();
		$sql     = array();

		// A season, e.g. "Winter StreetO 2026-27", holding its scoring config.
		$table = self::table( 'series' );
		$sql[] = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			slug varchar(100) NOT NULL,
			name varchar(255) NOT NULL,
			scoring_config longtext NULL,
			is_active tinyint(1) NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY slug (slug)
		) {$charset};";

		// One club event, typically offering both a 60 and a 40 minute course.
		$table = self::table( 'events' );
		$sql[] = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			series_id bigint(20) unsigned NOT NULL,
			event_number smallint(5) unsigned NOT NULL,
			title varchar(255) NOT NULL,
			event_date date NULL,
			venue varchar(255) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'draft',
			last_fetched_at datetime NULL,
			published_at datetime NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			page_id bigint(20) unsigned NULL,
			scoring_rule_set_id bigint(20) unsigned NULL,
			scoring_rule_snapshot longtext NULL,
			PRIMARY KEY  (id),
			KEY series_id (series_id),
			UNIQUE KEY series_event (series_id,event_number)
		) {$charset};";

		// An event normally has one organiser. Modelled as a relationship rather
		// than a column - the same choice made for result_competitors below -
		// so the rare event run jointly by two or more people can list them all
		// rather than one name winning a single column.
		$table = self::table( 'event_organisers' );
		$sql[] = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id bigint(20) unsigned NOT NULL,
			competitor_id bigint(20) unsigned NOT NULL,
			PRIMARY KEY  (id),
			KEY event_id (event_id),
			KEY competitor_id (competitor_id),
			UNIQUE KEY event_organiser (event_id,competitor_id)
		) {$charset};";

		// One row per MapRun event feeding a club event. Two rows where the 60
		// and 45 are separate MapRun events; one row where they share an event.
		$table = self::table( 'event_sources' );
		$sql[] = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id bigint(20) unsigned NOT NULL,
			maprun_event_name varchar(255) NOT NULL,
			course_label varchar(20) NOT NULL,
			PRIMARY KEY  (id),
			KEY event_id (event_id),
			UNIQUE KEY event_course (event_id,course_label)
		) {$charset};";

		// Immutable snapshot of a MapRun response. Never updated, only inserted.
		$table = self::table( 'fetches' );
		$sql[] = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_source_id bigint(20) unsigned NOT NULL,
			payload longtext NOT NULL,
			source varchar(20) NOT NULL DEFAULT 'http',
			row_count int(10) unsigned NOT NULL DEFAULT 0,
			fetched_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			fetched_by bigint(20) unsigned NULL,
			PRIMARY KEY  (id),
			KEY event_source_id (event_source_id)
		) {$charset};";

		// Canonical competitor identity across the whole series.
		$table = self::table( 'competitors' );
		$sql[] = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			first_name varchar(100) NOT NULL DEFAULT '',
			surname varchar(100) NOT NULL DEFAULT '',
			display_name varchar(255) NOT NULL,
			club varchar(100) NOT NULL DEFAULT '',
			is_female tinyint(1) NOT NULL DEFAULT 0,
			notes text NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY surname (surname)
		) {$charset};";

		// A competitor's category for one season. Competitors are deliberately
		// global, so a name confirmed one year still resolves the next — but
		// age is not: everybody's changes every year. Holding Over-55 per
		// season means a runner joins the category when it applies and no
		// already-published season silently reclassifies them.
		$table = self::table( 'series_competitors' );
		$sql[] = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			series_id bigint(20) unsigned NOT NULL,
			competitor_id bigint(20) unsigned NOT NULL,
			is_over55 tinyint(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY series_id (series_id),
			UNIQUE KEY series_competitor (series_id,competitor_id)
		) {$charset};";

		// Confirmed name variants. Grows as the co-ordinator resolves names, so
		// each spelling costs one click once rather than every month.
		$table = self::table( 'aliases' );
		$sql[] = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			competitor_id bigint(20) unsigned NOT NULL,
			normalised_name varchar(255) NOT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY competitor_id (competitor_id),
			UNIQUE KEY normalised_name (normalised_name)
		) {$charset};";

		// One parsed result row. Raw columns hold what MapRun said; resolved
		// columns hold what will be published after any override is applied.
		$table = self::table( 'results' );
		$sql[] = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id bigint(20) unsigned NOT NULL,
			event_source_id bigint(20) unsigned NOT NULL,
			fetch_id bigint(20) unsigned NOT NULL,
			maprun_id varchar(64) NOT NULL DEFAULT '',
			competitor_id bigint(20) unsigned NULL,
			raw_first_name varchar(100) NOT NULL DEFAULT '',
			raw_surname varchar(100) NOT NULL DEFAULT '',
			raw_club varchar(100) NOT NULL DEFAULT '',
			raw_gender varchar(10) NOT NULL DEFAULT '',
			raw_is_over55 tinyint(1) NULL,
			raw_track_start_utc varchar(32) NOT NULL DEFAULT '',
			raw_start_local varchar(32) NOT NULL DEFAULT '',
			raw_finish_local varchar(32) NOT NULL DEFAULT '',
			raw_course_revision smallint(5) unsigned NULL,
			raw_punches longtext NULL,
			classifier varchar(20) NOT NULL DEFAULT '',
			course_label varchar(20) NOT NULL DEFAULT '',
			raw_score int(11) NULL,
			score_source varchar(20) NOT NULL DEFAULT '',
			raw_penalty int(11) NOT NULL DEFAULT 0,
			raw_time_secs int(10) unsigned NULL,
			resolved_score int(11) NULL,
			resolved_penalty int(11) NULL,
			resolved_time_secs int(10) unsigned NULL,
			resolved_course_label varchar(20) NOT NULL DEFAULT '',
			is_excluded tinyint(1) NOT NULL DEFAULT 0,
			is_manual tinyint(1) NOT NULL DEFAULT 0,
			is_withdrawn tinyint(1) NOT NULL DEFAULT 0,
			is_checked tinyint(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY event_id (event_id),
			KEY competitor_id (competitor_id),
			KEY maprun_id (maprun_id)
		) {$charset};";

		// RESERVED — NOT YET IMPLEMENTED. Nothing reads or writes this table.
		//
		// It is here for the rare shared-map case, where two people run one map
		// and both should take the row's league points. Modelling that as a
		// relationship would keep the scoring engine from special-casing pairs,
		// and the co-ordinator would establish the link explicitly rather than
		// it being guessed from an "&" in the name — but none of that is built:
		// there is no UI to make the link, and Scoring_Engine and League_Service
		// both read results.competitor_id only. Competitors_Repo::merge() is the
		// sole reference, and only so a merge cannot leave rows behind if the
		// table is ever populated.
		//
		// Kept rather than dropped because dropping it would cost a migration
		// on every site for a table that holds nothing. See docs/roadmap.md.
		$table = self::table( 'result_competitors' );
		$sql[] = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			result_id bigint(20) unsigned NOT NULL,
			competitor_id bigint(20) unsigned NOT NULL,
			PRIMARY KEY  (id),
			KEY result_id (result_id),
			KEY competitor_id (competitor_id),
			UNIQUE KEY result_competitor (result_id,competitor_id)
		) {$charset};";

		// Reusable custom scoring definitions (JSON). An event points at one by
		// id; on publish it also keeps a copy, so editing a shared definition
		// later cannot change a result that is already out.
		$table = self::table( 'scoring_rule_sets' );
		$sql[] = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(255) NOT NULL,
			definition longtext NOT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id)
		) {$charset};";

		// The start list imported from Racesignup, one row per runner and
		// course. entry_key is the normalised name, so a re-import finds the
		// same entry again and keeps its DNS mark. is_dns is the co-ordinator's
		// decision and is never written by an import.
		$table = self::table( 'start_entries' );
		$sql[] = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id bigint(20) unsigned NOT NULL,
			entry_key varchar(190) NOT NULL,
			first_name varchar(100) NOT NULL DEFAULT '',
			surname varchar(100) NOT NULL DEFAULT '',
			fed_id varchar(20) NOT NULL DEFAULT '',
			age_category varchar(10) NOT NULL DEFAULT '',
			course_label varchar(20) NOT NULL DEFAULT '',
			club varchar(100) NOT NULL DEFAULT '',
			entry_class varchar(50) NOT NULL DEFAULT '',
			start_time varchar(20) NOT NULL DEFAULT '',
			is_dns tinyint(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY event_id (event_id),
			UNIQUE KEY event_entry (event_id,entry_key,course_label)
		) {$charset};";

		// An audit trail of corrections. Kept separate from `results` so that a
		// re-fetch can rebuild the raw columns and replay these on top.
		$table = self::table( 'overrides' );
		$sql[] = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			result_id bigint(20) unsigned NOT NULL,
			field varchar(50) NOT NULL,
			new_value text NULL,
			reason varchar(255) NOT NULL DEFAULT '',
			author_id bigint(20) unsigned NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY result_id (result_id)
		) {$charset};";

		return $sql;
	}

	/**
	 * Logical table names, for uninstall.
	 *
	 * @return string[]
	 */
	public static function table_names(): array {
		return self::TABLES;
	}

	/**
	 * Empty every data table without dropping them.
	 *
	 * Unlike uninstall, this is reachable only from Admin\Tools_Screen, behind
	 * `manage_options` and a typed confirmation — it exists so a season's worth
	 * of test data can be cleared between runs without reinstalling the plugin.
	 */
	public static function truncate_all(): void {
		global $wpdb;

		foreach ( self::TABLES as $table_name ) {
			$table = self::table( $table_name );
			// Table names cannot be bound as parameters; self::TABLES is a
			// hard-coded constant, so there is no untrusted input in this statement.
			$wpdb->query( "TRUNCATE TABLE `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
	}
}
