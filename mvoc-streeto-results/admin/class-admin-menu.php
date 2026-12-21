<?php
/**
 * Admin menu registration.
 *
 * @package MVOC_StreetO
 */

namespace MVOC\StreetO\Admin;

use MVOC\StreetO\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the StreetO Results menu.
 */
class Admin_Menu {

	public const SLUG = 'mvoc-streeto';

	/**
	 * Hook into the admin menu.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_pages' ) );
	}

	/**
	 * Register menu and submenu pages.
	 */
	public function add_pages(): void {
		$events = new Events_Screen();

		// Series and events is the landing page: it is where a season starts
		// and where every event's results are reached from.
		add_menu_page(
			__( 'StreetO Results', 'mvoc-streeto' ),
			__( 'StreetO Results', 'mvoc-streeto' ),
			Plugin::CAPABILITY,
			self::SLUG,
			array( $events, 'render' ),
			'dashicons-list-view',
			30
		);

		add_submenu_page(
			self::SLUG,
			__( 'Series and events', 'mvoc-streeto' ),
			__( 'Series and events', 'mvoc-streeto' ),
			Plugin::CAPABILITY,
			self::SLUG,
			array( $events, 'render' )
		);

		$review = new Event_Review_Screen();

		add_submenu_page(
			self::SLUG,
			__( 'Event results', 'mvoc-streeto' ),
			__( 'Event results', 'mvoc-streeto' ),
			Plugin::CAPABILITY,
			self::SLUG . '-review',
			array( $review, 'render' )
		);

		add_submenu_page(
			self::SLUG,
			__( 'Custom scoring', 'mvoc-streeto' ),
			__( 'Custom scoring', 'mvoc-streeto' ),
			Plugin::CAPABILITY,
			self::SLUG . '-scoring',
			array( new Scoring_Screen(), 'render' )
		);

		$unmatched = new Unmatched_Screen();

		add_submenu_page(
			self::SLUG,
			__( 'Confirm names', 'mvoc-streeto' ),
			__( 'Confirm names', 'mvoc-streeto' ),
			Plugin::CAPABILITY,
			self::SLUG . '-names',
			array( $unmatched, 'render' )
		);

		$competitors = new Competitors_Screen();

		add_submenu_page(
			self::SLUG,
			__( 'Competitors', 'mvoc-streeto' ),
			__( 'Competitors', 'mvoc-streeto' ),
			Plugin::CAPABILITY,
			self::SLUG . '-competitors',
			array( $competitors, 'render' )
		);

		// Beside Competitors, where its corrections are made: the season's first
		// appearances, to check Ladies, M55 and W55 against.
		add_submenu_page(
			self::SLUG,
			__( 'New competitors', 'mvoc-streeto' ),
			__( 'New competitors', 'mvoc-streeto' ),
			Plugin::CAPABILITY,
			self::SLUG . '-new',
			array( new New_Competitors_Screen(), 'render' )
		);

		// Last of the daily-work screens, and deliberately after Competitors:
		// the standings are only worth checking once the names behind them are
		// confirmed, which is the screen above.
		add_submenu_page(
			self::SLUG,
			__( 'League table', 'mvoc-streeto' ),
			__( 'League table', 'mvoc-streeto' ),
			Plugin::CAPABILITY,
			self::SLUG . '-league',
			array( new League_Screen(), 'render' )
		);

		// After the daily-work screens above: a setup and diagnostic tool
		// rather than daily work.
		add_submenu_page(
			self::SLUG,
			__( 'MapRun Explorer', 'mvoc-streeto' ),
			__( 'MapRun Explorer', 'mvoc-streeto' ),
			Plugin::CAPABILITY,
			self::SLUG . '-explorer',
			array( new MapRun_Explorer_Screen(), 'render' )
		);

		// After the working screens and the setup tool, before the
		// administrator-only Tools below: a reference page, not daily work.
		add_submenu_page(
			self::SLUG,
			__( 'Help & FAQ', 'mvoc-streeto' ),
			__( 'Help & FAQ', 'mvoc-streeto' ),
			Plugin::CAPABILITY,
			self::SLUG . '-help',
			array( new Help_Screen(), 'render' )
		);

		// Capability is 'manage_options' rather than Plugin::CAPABILITY: a
		// League Co-ordinator must never see the full data scrub below.
		add_submenu_page(
			self::SLUG,
			__( 'Tools', 'mvoc-streeto' ),
			__( 'Tools', 'mvoc-streeto' ),
			'manage_options',
			self::SLUG . '-tools',
			array( new Tools_Screen(), 'render' )
		);
	}
}
