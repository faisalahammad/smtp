<?php
/**
 * Class WordPress\SMTP\Plugin_Main
 *
 * @package smtp
 */

namespace WordPress\SMTP;

use WordPress\SMTP\Admin\Admin_Page;
use WordPress\SMTP\Admin\Alerts_Tab;
use WordPress\SMTP\Admin\Connections_Tab;
use WordPress\SMTP\Admin\Failure_Notice;
use WordPress\SMTP\Admin\Log_Actions;
use WordPress\SMTP\Admin\Network_Log_Page;
use WordPress\SMTP\Admin\Test_Email;
use WordPress\SMTP\Alerts\Alert_Channel_Registry;
use WordPress\SMTP\Alerts\Alert_Dispatcher;
use WordPress\SMTP\Alerts\Alert_Settings;
use WordPress\SMTP\CLI\Command;
use WordPress\SMTP\CLI\Settings_Command;
use WordPress\SMTP\Providers\Microsoft;
use WordPress\SMTP\REST\Log_Controller;

/**
 * Main class for the plugin.
 *
 * @since 1.2.0
 */
class Plugin_Main {

	/**
	 * Name of the cron event that purges old log entries.
	 *
	 * @since 1.2.0
	 */
	const PURGE_HOOK = 'smtp_purge_logs';

	/**
	 * Path to the main plugin file.
	 *
	 * @since 1.2.0
	 * @var string
	 */
	private $main_file;

	/**
	 * Constructor.
	 *
	 * @since 1.2.0
	 *
	 * @param string $main_file Absolute path to the main plugin file.
	 */
	public function __construct( string $main_file ) {
		$this->main_file = $main_file;
	}

	/**
	 * Registers the plugin hooks.
	 *
	 * @since 1.2.0
	 */
	public function add_hooks() {
		$registry    = new Provider_Registry();
		$credentials = new Credentials();
		$settings    = new Settings( $registry, $credentials );
		$repository  = new Log_Repository();

		$migration = new Migration( $credentials );
		$migration->add_hooks();

		$tracker = new Delivery_Tracker( $settings );
		$tracker->add_hooks();

		$connections = new Connections( $registry, $credentials, $settings );

		// Registered outside is_admin(): the admin screen reads the log through the REST API.
		$log_controller = new Log_Controller( $repository, $registry, $connections );
		$log_controller->add_hooks();

		$mailer = new Mailer( $settings, $registry, $tracker, $connections );
		$mailer->add_hooks();

		$microsoft = new Microsoft( $credentials, $connections );
		$microsoft->add_hooks();

		$log_settings = new Log_Settings();

		$logger = new Logger( $repository, $tracker, $log_settings );
		$logger->add_hooks();

		$alert_settings = new Alert_Settings( new Alert_Channel_Registry(), $credentials );

		$privacy = new Privacy( $repository, $alert_settings, $log_settings, $connections );
		$privacy->add_hooks();

		// Registered outside is_admin(): Site Health also runs its tests on a cron event and through the REST API.
		$site_health = new Site_Health( $connections, $registry, $repository, $tracker, $log_settings, $alert_settings );
		$site_health->add_hooks();

		$alert_dispatcher = new Alert_Dispatcher( $alert_settings );
		$alert_dispatcher->add_hooks();
		add_action( Microsoft::REFRESH_FAILED_HOOK, array( $alert_dispatcher, 'handle_failure' ) );

		// Sites updating from the 1.x plugin never run the activation hook, and cron or front-end
		// requests send mail without admin_init. Priority 0 creates the table before most mail is sent.
		// The settings first: they tell a new site from an existing one by the log table version.
		add_action( 'init', array( $settings, 'maybe_upgrade' ), 0 );
		add_action( 'init', array( $repository, 'maybe_upgrade' ), 0 );
		add_action( 'init', array( $this, 'schedule_purge' ) );

		if ( is_admin() ) {
			$alerts_tab = new Alerts_Tab( $alert_settings, $alert_dispatcher );
			$alerts_tab->add_hooks();

			$connections_tab = new Connections_Tab( $connections, $registry, $credentials );
			$connections_tab->add_hooks();

			$admin = new Admin_Page( $settings, $registry, $repository, $this->main_file, $tracker, $alerts_tab, $connections_tab, $log_settings );
			$admin->add_hooks();

			$test_email = new Test_Email( $settings, $tracker, $connections, new Connection_Test( $settings, $registry, $connections ) );
			$test_email->add_hooks();

			$log_actions = new Log_Actions( $repository );
			$log_actions->add_hooks();

			$failure_notice = new Failure_Notice( $repository );
			$failure_notice->add_hooks();

			if ( is_multisite() ) {
				( new Network_Log_Page( $repository, $registry ) )->add_hooks();
			}
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			$this->register_cli_commands( $settings, $registry, $tracker, $log_settings, $connections );
		}
	}

	/**
	 * Registers the WP-CLI commands.
	 *
	 * @since 1.2.0
	 * @since 1.4.0 Added the `$connections` parameter.
	 *
	 * @param Settings          $settings Settings.
	 * @param Provider_Registry $registry Provider registry.
	 * @param Delivery_Tracker  $tracker  Delivery tracker.
	 * @param Log_Settings|null $log_settings Optional. Log settings. Default the stored settings.
	 * @param Connections|null  $connections  Optional. Connections. Default null, which only tests the default connection.
	 */
	public function register_cli_commands( Settings $settings, Provider_Registry $registry, Delivery_Tracker $tracker, ?Log_Settings $log_settings = null, ?Connections $connections = null ) {
		$log_settings    = $log_settings ?? new Log_Settings();
		$connection_test = new Connection_Test( $settings, $registry, $connections );

		\WP_CLI::add_command( 'smtp', new Command( $settings, new Test_Email( $settings, $tracker, $connections, $connection_test ), $log_settings, $connection_test ) );
		\WP_CLI::add_command( 'smtp settings', new Settings_Command( $settings, $registry, null, $log_settings ) );
	}

	/**
	 * Ensures the daily log purge event is scheduled, and the daily renewal of the Microsoft refresh tokens.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 Also schedules the renewal of the Microsoft refresh tokens.
	 */
	public function schedule_purge() {
		self::schedule_daily_events();
	}

	/**
	 * Schedules the daily events that are not scheduled yet: the log purge and the renewal of the
	 * Microsoft refresh tokens.
	 *
	 * @since 1.3.0
	 */
	private static function schedule_daily_events() {
		foreach ( array( self::PURGE_HOOK, Microsoft::REFRESH_HOOK ) as $hook ) {
			if ( ! wp_next_scheduled( $hook ) ) {
				wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', $hook );
			}
		}
	}

	/**
	 * Runs on plugin activation.
	 *
	 * @since 1.2.0
	 */
	public static function activate() {
		( new Settings( new Provider_Registry(), new Credentials() ) )->maybe_upgrade();
		( new Log_Repository() )->maybe_upgrade();
		( new Migration( new Credentials() ) )->maybe_migrate();

		self::schedule_daily_events();
	}

	/**
	 * Runs on plugin deactivation.
	 *
	 * @since 1.2.0
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::PURGE_HOOK );
		wp_clear_scheduled_hook( Microsoft::REFRESH_HOOK );
		// Every pending alert has its own arguments.
		wp_unschedule_hook( Alert_Dispatcher::CRON_HOOK );
	}
}
