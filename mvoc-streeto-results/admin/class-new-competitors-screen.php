<?php
/**
 * New competitors: who appeared for the first time this season, event by event.
 *
 * The list the co-ordinator checks Ladies, M55 and W55 against. Read-only —
 * corrections are made on the Competitors screen, which this links to — and
 * nothing here is visible on the website.
 *
 * @package MVOC_StreetO
 */

namespace MVOC\StreetO\Admin;

use MVOC\StreetO\Domain\New_Competitor_Finder;
use MVOC\StreetO\Plugin;
use MVOC\StreetO\Repo\Competitors_Repo;
use MVOC\StreetO\Repo\Events_Repo;
use MVOC\StreetO\Repo\Results_Repo;
use MVOC\StreetO\Repo\Start_List_Repo;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the new-competitors check.
 */
class New_Competitors_Screen {

	/**
	 * Where each user's last-viewed series is remembered; shared with the other screens.
	 */
	private const LAST_SERIES_META = 'mvoc_streeto_last_series';

	private Events_Repo $events;

	private Results_Repo $results;

	private Competitors_Repo $competitors;

	private Start_List_Repo $start_lists;

	/**
	 * @param Events_Repo|null      $events      Events persistence.
	 * @param Results_Repo|null     $results     Results persistence.
	 * @param Competitors_Repo|null $competitors Competitor persistence.
	 * @param Start_List_Repo|null  $start_lists Start list persistence.
	 */
	public function __construct(
		?Events_Repo $events = null,
		?Results_Repo $results = null,
		?Competitors_Repo $competitors = null,
		?Start_List_Repo $start_lists = null
	) {
		$this->events      = $events ?? new Events_Repo();
		$this->results     = $results ?? new Results_Repo();
		$this->competitors = $competitors ?? new Competitors_Repo();
		$this->start_lists = $start_lists ?? new Start_List_Repo();
	}

	/**
	 * Render the screen.
	 */
	public function render(): void {
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'mvoc-streeto' ) );
		}

		$all_series = $this->events->all_series();
		$series     = $this->current_series( $all_series );
		$never_seen = isset( $_GET['never_seen'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'New competitors', 'mvoc-streeto' ); ?></h1>
			<p class="description" style="max-width:55em;">
				<?php esc_html_e( 'Everyone appears under the first event of the season they entered. Check each person\'s Ladies, M55 and W55 against what MapRun and the start list say; where the sources disagree a note says how. Nothing here is public, and nothing here changes any data.', 'mvoc-streeto' ); ?>
			</p>
		<?php

		if ( ! $series ) {
			echo '<p>' . esc_html__( 'No season yet.', 'mvoc-streeto' ) . '</p></div>';

			return;
		}

		$this->render_controls( $series, $all_series, $never_seen );

		$events   = $this->events->events( (int) $series['id'] );
		$flags    = $this->competitors->all_for_series( (int) $series['id'] );
		$dates    = array_filter( array_column( $events, 'event_date' ) );
		$earlier  = $this->results->competitors_before_series( (int) $series['id'], $dates ? min( $dates ) : null );
		$payload  = array();

		foreach ( $events as $event ) {
			$payload[] = array(
				'event'         => $event,
				'rows'          => $this->results->for_event( (int) $event['id'] ),
				'start_entries' => $this->start_lists->for_event( (int) $event['id'] ),
			);
		}

		$found = ( new New_Competitor_Finder() )->find( $payload, $flags, $this->competitors->aliases(), $earlier );

		foreach ( $found as $item ) {
			$this->render_event( $item['event'], $item['runners'], $never_seen );
		}

		echo '</div>';
	}

	/**
	 * Season picker and the "never seen before" filter.
	 *
	 * @param array<string,mixed>            $series     Season being viewed.
	 * @param array<int,array<string,mixed>> $all_series Every season.
	 * @param bool                           $never_seen Whether returning runners are hidden.
	 */
	private function render_controls( array $series, array $all_series, bool $never_seen ): void {
		?>
		<form method="get" style="margin:1em 0;">
			<input type="hidden" name="page" value="<?php echo esc_attr( Admin_Menu::SLUG . '-new' ); ?>" />
			<label for="mvoc-new-series"><strong><?php esc_html_e( 'Season', 'mvoc-streeto' ); ?></strong></label>
			<select id="mvoc-new-series" name="series" onchange="this.form.submit()">
				<?php foreach ( $all_series as $option ) : ?>
					<option value="<?php echo esc_attr( $option['slug'] ); ?>" <?php selected( $series['slug'], $option['slug'] ); ?>>
						<?php echo esc_html( $option['name'] ); ?>
					</option>
				<?php endforeach; ?>
			</select>
			<label style="margin-left:1.5em;">
				<input type="checkbox" name="never_seen" value="1" <?php checked( $never_seen ); ?> onchange="this.form.submit()" />
				<?php esc_html_e( 'Hide anyone who ran in an earlier season', 'mvoc-streeto' ); ?>
			</label>
			<noscript><button class="button"><?php esc_html_e( 'Show', 'mvoc-streeto' ); ?></button></noscript>
		</form>
		<?php
	}

	/**
	 * One event's table.
	 *
	 * @param array<string,mixed>            $event      Event row.
	 * @param array<int,array<string,mixed>> $runners    Who first appears there.
	 * @param bool                           $never_seen Whether returning runners are hidden.
	 */
	private function render_event( array $event, array $runners, bool $never_seen ): void {
		if ( $never_seen ) {
			$runners = array_values( array_filter( $runners, static fn( array $runner ): bool => ! $runner['returning'] ) );
		}

		$review = add_query_arg(
			array(
				'page'  => Admin_Menu::SLUG . '-review',
				'event' => (int) $event['id'],
			),
			admin_url( 'admin.php' )
		);

		?>
		<h2>
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: event number, 2: event title, 3: how many new runners. */
					_n( 'Event %1$d — %2$s: %3$d new competitor', 'Event %1$d — %2$s: %3$d new competitors', count( $runners ), 'mvoc-streeto' ),
					(int) $event['event_number'],
					(string) $event['label'],
					count( $runners )
				)
			);
			?>
			<a class="page-title-action" href="<?php echo esc_url( $review ); ?>"><?php esc_html_e( 'Open event', 'mvoc-streeto' ); ?></a>
		</h2>
		<?php

		if ( ! $runners ) {
			echo '<p class="description">' . esc_html__( 'Nobody first appears at this event.', 'mvoc-streeto' ) . '</p>';

			return;
		}

		?>
		<table class="widefat striped" style="max-width:75em;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Name', 'mvoc-streeto' ); ?></th>
					<th><?php esc_html_e( 'Course', 'mvoc-streeto' ); ?></th>
					<th><?php esc_html_e( 'Club', 'mvoc-streeto' ); ?></th>
					<th><?php esc_html_e( 'Ladies', 'mvoc-streeto' ); ?></th>
					<th><?php esc_html_e( 'M55', 'mvoc-streeto' ); ?></th>
					<th><?php esc_html_e( 'W55', 'mvoc-streeto' ); ?></th>
					<th><?php esc_html_e( 'MapRun says', 'mvoc-streeto' ); ?></th>
					<th><?php esc_html_e( 'Start list', 'mvoc-streeto' ); ?></th>
					<th><?php esc_html_e( 'Check', 'mvoc-streeto' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $runners as $runner ) : ?>
					<?php $this->render_runner( $runner ); ?>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * One runner's row.
	 *
	 * @param array<string,mixed> $runner Runner as described by the finder.
	 */
	private function render_runner( array $runner ): void {
		$confirmed = $runner['confirmed'];
		$yes       = '<strong>✓</strong>';
		$none      = '<span aria-hidden="true">—</span>';

		$maprun = array();
		if ( '' !== $runner['maprun_gender'] ) {
			$maprun[] = 'F' === $runner['maprun_gender'] ? __( 'Female', 'mvoc-streeto' ) : __( 'Male', 'mvoc-streeto' );
		}
		if ( null !== $runner['maprun_over55'] ) {
			$maprun[] = $runner['maprun_over55'] ? __( 'Over 55', 'mvoc-streeto' ) : __( 'Under 55', 'mvoc-streeto' );
		}

		?>
		<tr<?php echo $runner['notes'] ? ' style="background:#fcf3e3;"' : ''; ?>>
			<td>
				<?php echo esc_html( trim( $runner['first_name'] . ' ' . $runner['surname'] ) ); ?>
				<?php if ( $runner['returning'] ) : ?>
					<br /><span class="description"><?php esc_html_e( 'ran in an earlier season', 'mvoc-streeto' ); ?></span>
				<?php endif; ?>
			</td>
			<td><?php echo esc_html( $runner['course'] ); ?></td>
			<td><?php echo esc_html( $runner['club'] ); ?></td>
			<td><?php echo $confirmed ? ( $runner['is_female'] ? $yes : $none ) : '?'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
			<td><?php echo $confirmed ? ( $runner['is_over55'] && ! $runner['is_female'] ? $yes : $none ) : '?'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
			<td><?php echo $confirmed ? ( $runner['is_over55'] && $runner['is_female'] ? $yes : $none ) : '?'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
			<td><?php echo esc_html( implode( ', ', $maprun ) ); ?></td>
			<td><?php echo esc_html( null === $runner['start_list'] ? '' : $runner['start_list'] ); ?></td>
			<td>
				<?php foreach ( $runner['notes'] as $note ) : ?>
					<div><?php echo esc_html( $note ); ?></div>
				<?php endforeach; ?>
				<?php if ( ! $confirmed ) : ?>
					<a href="<?php echo esc_url( add_query_arg( 'page', Admin_Menu::SLUG . '-names', admin_url( 'admin.php' ) ) ); ?>">
						<?php esc_html_e( 'Confirm names', 'mvoc-streeto' ); ?>
					</a>
				<?php else : ?>
					<a href="<?php echo esc_url( add_query_arg( 'page', Admin_Menu::SLUG . '-competitors', admin_url( 'admin.php' ) ) ); ?>">
						<?php esc_html_e( 'Edit on Competitors', 'mvoc-streeto' ); ?>
					</a>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * The season being viewed: asked for, last used, active, or the first.
	 *
	 * @param array<int,array<string,mixed>> $all_series Every season.
	 * @return array<string,mixed>|null
	 */
	private function current_series( array $all_series ): ?array {
		$slug = isset( $_GET['series'] ) ? sanitize_title( wp_unslash( $_GET['series'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( $slug ) {
			foreach ( $all_series as $series ) {
				if ( $series['slug'] === $slug ) {
					update_user_meta( get_current_user_id(), self::LAST_SERIES_META, $slug );

					return $series;
				}
			}
		}

		$remembered = (string) get_user_meta( get_current_user_id(), self::LAST_SERIES_META, true );
		foreach ( $all_series as $series ) {
			if ( $series['slug'] === $remembered ) {
				return $series;
			}
		}

		foreach ( $all_series as $series ) {
			if ( ! empty( $series['is_active'] ) ) {
				return $series;
			}
		}

		return $all_series[0] ?? null;
	}
}
