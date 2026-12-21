<?php
/**
 * The start-list section of the event review screen.
 *
 * Upload the Racesignup export, see who entered and has no result, and mark
 * the ones who did not start as DNS. Nothing here changes a score or a
 * position: a DNS runner has no result row, so they were never ranked, and the
 * mark is a record of why — and a way of accounting for every name on the
 * sheet, so the ones still unexplained stand out.
 *
 * Rendered inside the review screen's form, which carries its nonce, and
 * handled from the screen's own post handler after the nonce has been checked.
 *
 * @package MVOC_StreetO
 */

namespace MVOC\StreetO\Admin;

use MVOC\StreetO\Domain\Start_List_Checker;
use MVOC\StreetO\Domain\Start_List_Reader;
use MVOC\StreetO\Repo\Competitors_Repo;
use MVOC\StreetO\Repo\Start_List_Repo;

defined( 'ABSPATH' ) || exit;

/**
 * Upload, check and answer a start list.
 */
class Start_List_Panel {

	/**
	 * Actions this panel answers.
	 */
	public const ACTIONS = array( 'import_start_list', 'save_dns', 'dns_all_missing', 'clear_start_list' );

	/**
	 * Largest workbook accepted. A start list is a few dozen rows.
	 */
	private const MAX_BYTES = 2097152;

	private Start_List_Repo $repo;

	private Competitors_Repo $competitors;

	/**
	 * @param Start_List_Repo|null  $repo        Start entries persistence.
	 * @param Competitors_Repo|null $competitors Competitor persistence, for confirmed names.
	 */
	public function __construct( ?Start_List_Repo $repo = null, ?Competitors_Repo $competitors = null ) {
		$this->repo        = $repo ?? new Start_List_Repo();
		$this->competitors = $competitors ?? new Competitors_Repo();
	}

	/**
	 * Whether an action belongs to this panel.
	 *
	 * @param string $action Posted action.
	 */
	public static function handles( string $action ): bool {
		return in_array( $action, self::ACTIONS, true );
	}

	/**
	 * Carry out one of the panel's actions. The caller has checked the nonce.
	 *
	 * @param string              $action Posted action.
	 * @param array<string,mixed> $event  Event row.
	 * @param array<int,array<string,mixed>> $effective Resolved result rows, for "mark all".
	 * @return array<string,mixed> Feedback for the screen.
	 */
	public function handle( string $action, array $event, array $effective ): array {
		$event_id = (int) $event['id'];

		if ( 'import_start_list' === $action ) {
			return $this->import( $event_id );
		}

		if ( 'clear_start_list' === $action ) {
			$this->repo->clear( $event_id );

			return array( 'notice' => __( 'Start list removed.', 'mvoc-streeto' ) );
		}

		if ( 'dns_all_missing' === $action ) {
			$checked = $this->check( $event_id, $effective );
			$shown   = array();
			$dns     = array();

			foreach ( $checked['entries'] as $entry ) {
				if ( Start_List_Checker::MISSING === $entry['status'] || Start_List_Checker::DNS === $entry['status'] ) {
					$shown[] = (int) $entry['id'];
					$dns[]   = (int) $entry['id'];
				}
			}

			$this->repo->set_dns( $event_id, $shown, $dns );

			return array(
				'notice' => sprintf(
					/* translators: %d: number of runners. */
					_n( '%d runner marked DNS.', '%d runners marked DNS.', count( $dns ), 'mvoc-streeto' ),
					count( $dns )
				),
			);
		}

		// save_dns. An unticked box submits nothing, so the ids that were on the
		// form travel separately — otherwise unticking could never be saved.
		$shown = isset( $_POST['dns_shown'] ) && is_array( $_POST['dns_shown'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
			? array_map( 'absint', wp_unslash( $_POST['dns_shown'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			: array();
		$dns   = isset( $_POST['dns'] ) && is_array( $_POST['dns'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
			? array_map( 'absint', array_keys( wp_unslash( $_POST['dns'] ) ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			: array();

		$this->repo->set_dns( $event_id, $shown, $dns );

		return array( 'notice' => __( 'DNS marks saved.', 'mvoc-streeto' ) );
	}

	/**
	 * Record that a start-list spelling is a confirmed competitor.
	 *
	 * Stores the entry's name as an alias of the competitor, which is what makes
	 * "Daniel Sullivan" on Racesignup meet "Dan Sullivan" in MapRun — here and
	 * at every later event. An alias already pointing at someone else is left
	 * alone: re-pointing one is a decision for the Competitors screen, not a
	 * side effect of a button on an event.
	 *
	 * @param int $event_id      Event id.
	 * @param int $entry_id      Start entry id.
	 * @param int $competitor_id Competitor the entry is the same person as.
	 * @return array<string,mixed>
	 */
	public function link( int $event_id, int $entry_id, int $competitor_id ): array {
		$entry = null;
		foreach ( $this->repo->for_event( $event_id ) as $candidate ) {
			if ( (int) $candidate['id'] === $entry_id ) {
				$entry = $candidate;
			}
		}

		$competitor = null;
		foreach ( $this->competitors->all() as $candidate ) {
			if ( (int) $candidate['id'] === $competitor_id ) {
				$competitor = $candidate;
			}
		}

		if ( ! $entry || ! $competitor ) {
			return array( 'errors' => array( __( 'That entry or competitor no longer exists.', 'mvoc-streeto' ) ) );
		}

		$existing = $this->competitors->aliases()[ $entry['entry_key'] ] ?? null;

		if ( null !== $existing && (int) $existing !== $competitor_id ) {
			return array(
				'errors' => array(
					__( 'That spelling is already linked to a different competitor. Correct it on the Competitors screen if that is a mistake.', 'mvoc-streeto' ),
				),
			);
		}

		$this->competitors->link_alias( (string) $entry['entry_key'], $competitor_id );

		return array(
			'notice' => sprintf(
				/* translators: 1: start list name, 2: competitor name. */
				__( '%1$s on the start list is now linked to %2$s.', 'mvoc-streeto' ),
				trim( $entry['first_name'] . ' ' . $entry['surname'] ),
				(string) $competitor['display_name']
			),
		);
	}

	/**
	 * Read an uploaded workbook and store its entries.
	 *
	 * @param int $event_id Event id.
	 * @return array<string,mixed>
	 */
	private function import( int $event_id ): array {
		$file = $_FILES['start_list'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotValidated

		if ( ! is_array( $file ) || UPLOAD_ERR_NO_FILE === (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) ) {
			return array( 'errors' => array( __( 'Choose the start list (.xlsx) first.', 'mvoc-streeto' ) ) );
		}

		$name = sanitize_file_name( (string) ( $file['name'] ?? '' ) );

		if ( UPLOAD_ERR_OK !== (int) $file['error'] || ! is_uploaded_file( (string) $file['tmp_name'] ) ) {
			return array( 'errors' => array( __( 'The upload did not complete. Try again.', 'mvoc-streeto' ) ) );
		}

		if ( 'xlsx' !== strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) ) {
			return array( 'errors' => array( __( 'That is not an Excel .xlsx file. Export the start list from Racesignup in Excel format.', 'mvoc-streeto' ) ) );
		}

		if ( (int) $file['size'] > self::MAX_BYTES ) {
			return array( 'errors' => array( __( 'That file is too large to be a start list.', 'mvoc-streeto' ) ) );
		}

		$read = Start_List_Reader::read( (string) $file['tmp_name'] );

		if ( $read['errors'] ) {
			return array( 'errors' => $read['errors'] );
		}

		$counts = $this->repo->replace_for_event( $event_id, $read['entries'] );

		return array(
			'notice' => sprintf(
				/* translators: 1: added, 2: updated, 3: removed. */
				__( 'Start list read: %1$d added, %2$d updated, %3$d removed. DNS marks on entries still listed were kept.', 'mvoc-streeto' ),
				$counts['added'],
				$counts['updated'],
				$counts['removed']
			),
		);
	}

	/**
	 * Check the stored start list against the event's results.
	 *
	 * @param int                            $event_id  Event id.
	 * @param array<int,array<string,mixed>> $effective Resolved result rows.
	 * @return array<string,mixed>
	 */
	private function check( int $event_id, array $effective ): array {
		return ( new Start_List_Checker() )->check(
			$this->repo->for_event( $event_id ),
			$effective,
			$this->competitors->aliases()
		);
	}

	/**
	 * Render the section.
	 *
	 * @param int                            $event_id  Event id.
	 * @param array<int,array<string,mixed>> $effective Resolved result rows.
	 */
	public function render( int $event_id, array $effective ): void {
		$entries = $this->repo->for_event( $event_id );

		?>
		<p class="description" style="max-width:55em;">
			<?php esc_html_e( 'Optional. Upload the start list exported from Racesignup (Excel format) to check the uploads against it. Runners who entered but have no result can be marked DNS. Nothing here changes a score or a position.', 'mvoc-streeto' ); ?>
		</p>
		<p>
			<input type="file" name="start_list" accept=".xlsx" />
			<button type="submit" name="mvoc_streeto_action" value="import_start_list" class="button">
				<?php echo $entries ? esc_html__( 'Replace start list', 'mvoc-streeto' ) : esc_html__( 'Upload start list', 'mvoc-streeto' ); ?>
			</button>
			<?php if ( $entries ) : ?>
				<button type="submit" name="mvoc_streeto_action" value="clear_start_list" class="button-link button-link-delete"
					onclick="return confirm('<?php echo esc_js( __( 'Remove this start list and its DNS marks?', 'mvoc-streeto' ) ); ?>');">
					<?php esc_html_e( 'Remove', 'mvoc-streeto' ); ?>
				</button>
			<?php endif; ?>
		</p>
		<?php

		if ( ! $entries ) {
			return;
		}

		$checked = $this->check( $event_id, $effective );
		$counts  = $checked['counts'];
		$attend  = array_filter(
			$checked['entries'],
			static fn( array $entry ): bool => in_array( $entry['status'], array( Start_List_Checker::MISSING, Start_List_Checker::DNS ), true ) || ! empty( $entry['conflict'] )
		);
		$wrong   = array_filter(
			$checked['entries'],
			static fn( array $entry ): bool => Start_List_Checker::WRONG === $entry['status']
		);

		?>
		<p>
			<strong>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: entries, 2: with a result, 3: DNS, 4: unexplained. */
						__( '%1$d entered · %2$d with a result · %3$d marked DNS · %4$d not accounted for', 'mvoc-streeto' ),
						count( $entries ),
						$counts[ Start_List_Checker::STARTED ] + $counts[ Start_List_Checker::WRONG ],
						$counts[ Start_List_Checker::DNS ],
						$counts[ Start_List_Checker::MISSING ]
					)
				);
				?>
			</strong>
		</p>

		<?php if ( $attend ) : ?>
			<h3><?php esc_html_e( 'Entered, no result', 'mvoc-streeto' ); ?></h3>
			<p class="description" style="max-width:55em;">
				<?php esc_html_e( 'Tick the runners who did not start. If someone did run, their upload is missing or filed under a different name — check Confirm names before ticking.', 'mvoc-streeto' ); ?>
			</p>
			<table class="widefat striped" style="max-width:60em;">
				<thead>
					<tr>
						<th style="width:5em;"><?php esc_html_e( 'DNS', 'mvoc-streeto' ); ?></th>
						<th><?php esc_html_e( 'Name', 'mvoc-streeto' ); ?></th>
						<th><?php esc_html_e( 'Course', 'mvoc-streeto' ); ?></th>
						<th><?php esc_html_e( 'Category', 'mvoc-streeto' ); ?></th>
						<th><?php esc_html_e( 'Club', 'mvoc-streeto' ); ?></th>
						<th></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $attend as $entry ) : ?>
						<tr>
							<td>
								<input type="hidden" name="dns_shown[]" value="<?php echo esc_attr( (string) $entry['id'] ); ?>" />
								<input type="checkbox" name="dns[<?php echo esc_attr( (string) $entry['id'] ); ?>]" value="1"
									<?php checked( ! empty( $entry['is_dns'] ) ); ?> />
							</td>
							<td><?php echo esc_html( trim( $entry['first_name'] . ' ' . $entry['surname'] ) ); ?></td>
							<td><?php echo esc_html( (string) $entry['course_label'] ); ?></td>
							<td><?php echo esc_html( (string) $entry['age_category'] ); ?></td>
							<td><?php echo esc_html( (string) $entry['club'] ); ?></td>
							<td>
								<?php if ( ! empty( $entry['conflict'] ) ) : ?>
									<strong style="color:#b32d2e;"><?php esc_html_e( 'Has a result — untick', 'mvoc-streeto' ); ?></strong>
								<?php elseif ( Start_List_Checker::DNS === $entry['status'] ) : ?>
									<?php esc_html_e( 'DNS', 'mvoc-streeto' ); ?>
								<?php else : ?>
									<span style="color:#996800;"><?php esc_html_e( 'Not accounted for', 'mvoc-streeto' ); ?></span>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<p>
				<button type="submit" name="mvoc_streeto_action" value="save_dns" class="button button-primary">
					<?php esc_html_e( 'Save DNS marks', 'mvoc-streeto' ); ?>
				</button>
				<?php if ( $counts[ Start_List_Checker::MISSING ] ) : ?>
					<button type="submit" name="mvoc_streeto_action" value="dns_all_missing" class="button"
						onclick="return confirm('<?php echo esc_js( __( 'Mark everyone not accounted for as DNS?', 'mvoc-streeto' ) ); ?>');">
						<?php esc_html_e( 'Mark everyone not accounted for as DNS', 'mvoc-streeto' ); ?>
					</button>
				<?php endif; ?>
			</p>
		<?php else : ?>
			<p><?php esc_html_e( 'Everyone on the start list has a result.', 'mvoc-streeto' ); ?></p>
		<?php endif; ?>

		<?php $this->render_suggestions( $checked ); ?>

		<?php if ( $wrong ) : ?>
			<h3><?php esc_html_e( 'Ran a different course from the one entered', 'mvoc-streeto' ); ?></h3>
			<ul>
				<?php foreach ( $wrong as $entry ) : ?>
					<li>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: name, 2: course entered, 3: course run. */
								__( '%1$s entered the %2$s and ran the %3$s.', 'mvoc-streeto' ),
								trim( $entry['first_name'] . ' ' . $entry['surname'] ),
								$entry['course_label'],
								(string) $entry['ran']
							)
						);
						?>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>

		<?php if ( $checked['unlisted'] ) : ?>
			<h3><?php esc_html_e( 'Ran but not on the start list', 'mvoc-streeto' ); ?></h3>
			<p class="description" style="max-width:55em;">
				<?php esc_html_e( 'Entered on the day, or entered under a different name. If a name here belongs to someone in the list above, confirm they are the same person on the Confirm names screen.', 'mvoc-streeto' ); ?>
			</p>
			<ul>
				<?php foreach ( $checked['unlisted'] as $row ) : ?>
					<li>
						<?php
						echo esc_html(
							trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['surname'] ?? '' ) )
							. ' (' . (string) ( $row['course_label'] ?? '' ) . ')'
						);
						?>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
		<?php
	}

	/**
	 * Entries and runners that look like the same person spelt two ways.
	 *
	 * @param array<string,mixed> $checked Output of the checker.
	 */
	private function render_suggestions( array $checked ): void {
		$pairs = ( new Start_List_Checker() )->suggest_links( $checked );

		if ( ! $pairs ) {
			return;
		}

		?>
		<h3><?php esc_html_e( 'Possibly the same person', 'mvoc-streeto' ); ?></h3>
		<p class="description" style="max-width:55em;">
			<?php esc_html_e( 'On the start list with no result, and in the results without being on the list — with the same surname and a similar first name. If they are the same person, link them: the start-list spelling is remembered for every event.', 'mvoc-streeto' ); ?>
		</p>
		<table class="widefat striped" style="max-width:60em;">
			<tbody>
				<?php foreach ( $pairs as $pair ) : ?>
					<tr>
						<td>
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: name on the start list, 2: name in MapRun. */
									__( 'Start list: %1$s — MapRun: %2$s', 'mvoc-streeto' ),
									trim( $pair['entry']['first_name'] . ' ' . $pair['entry']['surname'] ),
									trim( (string) ( $pair['run']['first_name'] ?? '' ) . ' ' . (string) ( $pair['run']['surname'] ?? '' ) )
								)
							);
							?>
						</td>
						<td>
							<?php if ( ! empty( $pair['run']['competitor_id'] ) ) : ?>
								<button type="submit" name="link_start" class="button"
									value="<?php echo esc_attr( (int) $pair['entry']['id'] . '-' . (int) $pair['run']['competitor_id'] ); ?>">
									<?php esc_html_e( 'Same person — link', 'mvoc-streeto' ); ?>
								</button>
							<?php else : ?>
								<a href="<?php echo esc_url( add_query_arg( 'page', Admin_Menu::SLUG . '-names', admin_url( 'admin.php' ) ) ); ?>">
									<?php esc_html_e( 'Confirm the MapRun name first', 'mvoc-streeto' ); ?>
								</a>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
}
