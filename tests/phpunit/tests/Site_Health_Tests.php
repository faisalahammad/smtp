<?php
/**
 * Tests for the Site_Health class.
 *
 * @package smtp
 */

use WordPress\SMTP\Alerts\Alert_Channel_Registry;
use WordPress\SMTP\Alerts\Alert_Settings;
use WordPress\SMTP\Connections;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Delivery_Tracker;
use WordPress\SMTP\Log_Repository;
use WordPress\SMTP\Log_Settings;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Settings;
use WordPress\SMTP\Site_Health;
use WordPress\SMTP\Test_Utils\Alerts\Fake_Channel;
use WordPress\SMTP\Test_Utils\Traits\With_Log_Table;

class Site_Health_Tests extends WP_UnitTestCase {
	use With_Log_Table;

	/**
	 * @var Connections
	 */
	private $connections;

	/**
	 * @var Log_Repository
	 */
	private $repository;

	/**
	 * @var Site_Health
	 */
	private $site_health;

	/**
	 * @var resource[]
	 */
	private $sockets = array();

	public function set_up() {
		parent::set_up();

		$this->create_log_table();

		$this->repository  = new Log_Repository();
		$this->site_health = $this->create_site_health();
	}

	public function tear_down() {
		array_map( 'fclose', $this->sockets );
		$this->sockets             = array();
		$GLOBALS['wp_rest_server'] = null;

		parent::tear_down();
	}

	private function create_site_health( string $wp_mail_owner = '' ): Site_Health {
		$registry    = new Provider_Registry();
		$credentials = new Credentials();
		$settings    = new Settings( $registry, $credentials );
		$tracker     = new class( $settings, $wp_mail_owner ) extends Delivery_Tracker {
			private $owner;

			public function __construct( Settings $settings, string $owner ) {
				parent::__construct( $settings );
				$this->owner = $owner;
			}

			public function get_wp_mail_owner(): string {
				return $this->owner;
			}
		};

		$this->connections = new Connections( $registry, $credentials, $settings );

		return new Site_Health( $this->connections, $registry, $this->repository, $tracker, new Log_Settings(), new Alert_Settings( new Alert_Channel_Registry(), $credentials ) );
	}

	private function configure_default( array $values = array() ) {
		update_option(
			Settings::OPTION,
			array_merge(
				array(
					'provider' => 'smtp',
					'host'     => 'smtp.example.org',
					'auth'     => false,
				),
				$values
			)
		);
	}

	private function add_connection( string $id, array $values = array() ) {
		$this->connections->save(
			$id,
			'Shop <b>',
			array_merge(
				array(
					'provider'   => 'smtp',
					'host'       => 'smtp.shop.example',
					'port'       => 2525,
					'encryption' => 'none',
					'auth'       => '1',
					'username'   => 'shop-username',
					'password'   => 'shop-secret',
					'from_email' => 'shop@example.org',
				),
				$values
			)
		);
	}

	private function log( string $status, string $provider = 'smtp', int $age_in_seconds = 0 ) {
		global $wpdb;

		$this->repository->insert(
			array(
				'recipient' => 'to@example.org',
				'subject'   => 'Subject',
				'status'    => $status,
				'error'     => '',
				'provider'  => $provider,
			)
		);

		if ( $age_in_seconds > 0 ) {
			$wpdb->update(
				$this->repository->get_table_name(),
				array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - $age_in_seconds ) ),
				array( 'id' => $wpdb->insert_id )
			);
		}
	}

	/**
	 * Opens a local port. Closing it again gives a port nothing listens on.
	 */
	private function open_port( bool $keep_open = true ): int {
		// phpcs:ignore WordPress.WP.AlternativeFunctions
		$socket = stream_socket_server( 'tcp://127.0.0.1:0' );
		$name   = explode( ':', stream_socket_get_name( $socket, false ) );

		if ( $keep_open ) {
			$this->sockets[] = $socket;
		} else {
			fclose( $socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}

		return (int) end( $name );
	}

	private function assert_result( string $status, array $result ) {
		$this->assertSame( $status, $result['status'], $result['label'] . ' ' . $result['description'] );
		$this->assertSame( array( 'label', 'status', 'badge', 'description', 'actions', 'test' ), array_keys( $result ) );
		$this->assertNotSame( '', $result['label'] );
		$this->assertNotSame( '', $result['description'] );
	}

	private function request( string $connection ): WP_REST_Response {
		$GLOBALS['wp_rest_server'] = null;
		remove_all_actions( 'rest_api_init' );
		add_action( 'rest_api_init', array( $this->site_health, 'register_route' ) );

		$request = new WP_REST_Request( 'GET', '/smtp/v1/site-health/connection' );
		$request->set_param( 'connection', $connection );

		return rest_get_server()->dispatch( $request );
	}

	private function log_in_as_admin() {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $user_id );
		}
		wp_set_current_user( $user_id );
	}

	public function test_add_hooks_registers_the_hooks() {
		$this->site_health->add_hooks();

		$this->assertSame( 10, has_filter( 'site_status_tests', array( $this->site_health, 'add_tests' ) ) );
		$this->assertSame( 10, has_filter( 'debug_information', array( $this->site_health, 'add_debug_information' ) ) );
		$this->assertSame( 10, has_action( 'rest_api_init', array( $this->site_health, 'register_route' ) ) );
	}

	public function test_add_tests_keeps_the_tests_of_others_and_adds_callable_direct_tests() {
		$tests = $this->site_health->add_tests( array( 'direct' => array( 'other' => array() ) ) );

		$this->assertSame( array( 'other', 'smtp_configured', 'smtp_failed_emails', 'smtp_other_mailer', 'smtp_microsoft_365' ), array_keys( $tests['direct'] ) );
		unset( $tests['direct']['other'] );
		foreach ( $tests['direct'] as $id => $test ) {
			$this->assertSame( $id, call_user_func( $test['test'] )['test'] );
		}
	}

	public function test_an_empty_default_connection_is_reported() {
		$this->assert_result( 'recommended', $this->site_health->test_configured() );
		$this->assertStringContainsString( 'page=smtp', $this->site_health->test_configured()['actions'] );
	}

	public function test_a_configured_default_connection_is_good() {
		$this->configure_default();

		$this->assert_result( 'good', $this->site_health->test_configured() );
	}

	public function test_the_missing_setup_is_not_reported_when_another_plugin_replaces_wp_mail() {
		$tests = $this->create_site_health( 'Other Mailer' )->add_tests( array() )['direct'];

		$this->assertArrayNotHasKey( 'smtp_configured', $tests );
		$this->assertArrayHasKey( 'smtp_other_mailer', $tests );
	}

	public function test_a_configured_setup_is_still_reported_when_another_plugin_replaces_wp_mail() {
		$this->configure_default();

		$this->assertArrayHasKey( 'smtp_configured', $this->create_site_health( 'Other Mailer' )->add_tests( array() )['direct'] );
	}

	public function test_the_link_of_an_unreachable_server_opens_its_connection() {
		$port   = $this->open_port( false );
		$server = array(
			'host' => '127.0.0.1',
			'port' => $port,
		);
		$this->configure_default( $server );
		$this->add_connection( 'shop', $server );

		$this->assertStringNotContainsString( 'connection=', $this->site_health->test_connection( 'default' )['actions'] );
		$this->assertStringContainsString( 'connection=shop', $this->site_health->test_connection( 'shop' )['actions'] );
	}

	public function test_failed_emails_of_the_last_day_are_counted() {
		$this->log( 'failed' );
		$this->log( 'failed', 'smtp', HOUR_IN_SECONDS );
		$this->log( 'failed', 'smtp', 2 * DAY_IN_SECONDS );
		$this->log( 'sent' );

		$result = $this->site_health->test_failed_emails();

		$this->assert_result( 'recommended', $result );
		$this->assertStringContainsString( '2 emails failed', $result['label'] );
		$this->assertStringContainsString( 'status=failed', $result['actions'] );
	}

	public function test_old_failures_and_sent_emails_are_good() {
		$this->log( 'failed', 'smtp', 2 * DAY_IN_SECONDS );
		$this->log( 'sent' );

		$this->assert_result( 'good', $this->site_health->test_failed_emails() );
	}

	public function test_a_plugin_that_replaces_wp_mail_is_named_and_escaped() {
		$result = $this->create_site_health( 'Mailer <b>' )->test_other_mailer();

		$this->assert_result( 'recommended', $result );
		$this->assertStringContainsString( 'Mailer &lt;b&gt;', $result['description'] );
	}

	public function test_a_last_email_delivered_by_another_plugin_is_reported() {
		$this->log( 'sent', Delivery_Tracker::PROVIDER_OTHER );

		$this->assert_result( 'recommended', $this->site_health->test_other_mailer() );
	}

	public function test_no_other_mailer_is_good() {
		$this->log( 'sent' );

		$this->assert_result( 'good', $this->site_health->test_other_mailer() );
	}

	/**
	 * @dataProvider data_microsoft_hosts
	 */
	public function test_generic_smtp_with_a_microsoft_365_host_is_reported( string $host, string $status ) {
		$this->configure_default( array( 'host' => $host ) );

		$this->assert_result( $status, $this->site_health->test_microsoft_365() );
	}

	public function data_microsoft_hosts(): array {
		return array(
			'current host'    => array( 'smtp.office365.com', 'recommended' ),
			'legacy host'     => array( 'smtp-legacy.office365.com', 'recommended' ),
			'uppercase'       => array( 'SMTP.Office365.com', 'recommended' ),
			'prefix and port' => array( 'tls://smtp.office365.com:587', 'recommended' ),
			'second host'     => array( 'smtp.example.org;smtp.office365.com', 'recommended' ),
			'other host'      => array( 'smtp.example.org', 'good' ),
			'similar host'    => array( 'smtp.office365.com.example.org', 'good' ),
		);
	}

	public function test_microsoft_365_names_the_extra_connection() {
		$this->configure_default();
		$this->add_connection( 'shop', array( 'host' => 'smtp.office365.com' ) );

		$result = $this->site_health->test_microsoft_365();

		$this->assert_result( 'recommended', $result );
		$this->assertStringContainsString( 'Shop', $result['description'] );
		$this->assertStringNotContainsString( '<b>', $result['description'] );
		$this->assertStringContainsString( 'connection=shop', $result['actions'] );
	}

	public function test_every_configured_smtp_connection_gets_its_own_async_test() {
		$this->configure_default();
		$this->add_connection( 'shop' );
		$this->add_connection( 'incomplete', array( 'host' => '' ) );
		$this->add_connection(
			'api',
			array(
				'provider'      => 'brevo',
				'brevo_api_key' => 'key',
			)
		);
		$this->assertTrue( $this->connections->get_settings( 'api' )->is_configured() );

		$tests = $this->site_health->add_tests( array() )['async'];

		$this->assertSame( array( 'smtp_connection_default', 'smtp_connection_shop' ), array_keys( $tests ) );
		$this->assertTrue( $tests['smtp_connection_shop']['has_rest'] );
		$this->assertStringContainsString( 'connection=shop', $tests['smtp_connection_shop']['test'] );
		$this->assertStringContainsString( 'smtp/v1/site-health/connection', rawurldecode( $tests['smtp_connection_shop']['test'] ) );
	}

	public function test_the_async_test_can_run_directly_for_cron() {
		$this->configure_default(
			array(
				'host' => '127.0.0.1',
				'port' => $this->open_port(),
			)
		);

		$tests = $this->site_health->add_tests( array() )['async'];

		$this->assert_result( 'good', call_user_func( $tests['smtp_connection_default']['async_direct_test'] ) );
	}

	public function test_a_closed_port_is_critical() {
		$port = $this->open_port( false );
		$this->configure_default(
			array(
				'host' => '127.0.0.1',
				'port' => $port,
			)
		);

		$result = $this->site_health->test_connection( 'default' );

		$this->assert_result( 'critical', $result );
		$this->assertStringContainsString( '127.0.0.1:' . $port, $result['description'] );
	}

	public function test_one_reachable_host_of_a_list_is_enough() {
		$this->configure_default(
			array(
				'host' => 'tls://127.0.0.1:' . $this->open_port( false ) . ';127.0.0.1',
				'port' => $this->open_port(),
			)
		);

		$this->assert_result( 'good', $this->site_health->test_connection( 'default' ) );
	}

	/**
	 * @dataProvider data_invalid_ports
	 */
	public function test_an_invalid_port_in_the_host_is_ignored_like_phpmailer_does( string $port ) {
		$this->configure_default(
			array(
				'host' => '127.0.0.1:' . $port,
				'port' => $this->open_port(),
			)
		);

		$this->assert_result( 'good', $this->site_health->test_connection( 'default' ) );
	}

	public function data_invalid_ports(): array {
		return array( array( '0' ), array( '65536' ) );
	}

	public function test_the_host_a_provider_sets_in_code_is_checked() {
		$port = $this->open_port( false );
		add_filter(
			'smtp_providers',
			static function ( $providers ) use ( $port ) {
				$providers['fixed'] = array(
					'label'     => 'Fixed',
					'fields'    => array(),
					'configure' => static function ( $phpmailer ) use ( $port ) {
						$phpmailer->isSMTP();
						$phpmailer->Host = '127.0.0.1';
						$phpmailer->Port = $port;
					},
				);
				return $providers;
			}
		);
		$this->configure_default( array( 'provider' => 'fixed' ) );

		$this->assertStringContainsString( '127.0.0.1:' . $port, $this->site_health->test_connection( 'default' )['description'] );
	}

	public function test_a_provider_can_use_the_smtp_class_like_when_an_email_is_sent() {
		add_filter(
			'smtp_providers',
			static function ( $providers ) {
				$providers['with_smtp_class'] = array(
					'label'     => 'With SMTP class',
					'fields'    => array(),
					'configure' => static function ( $phpmailer ) {
						$phpmailer->isSMTP();
						$phpmailer->Host = 'smtp.example.org';
						$phpmailer->setSMTPInstance( new \PHPMailer\PHPMailer\SMTP() );
					},
				);
				return $providers;
			}
		);
		$this->configure_default( array( 'provider' => 'with_smtp_class' ) );

		$this->assertArrayHasKey( 'smtp_connection_default', $this->site_health->add_tests( array() )['async'] );
	}

	public function test_no_other_mailer_does_not_claim_that_smtp_is_in_use() {
		$this->assertStringNotContainsString( 'uses the settings', $this->site_health->test_other_mailer()['description'] );
	}

	public function test_a_provider_that_throws_does_not_break_site_health() {
		add_filter(
			'smtp_providers',
			static function ( $providers ) {
				$providers['broken'] = array(
					'label'     => 'Broken',
					'fields'    => array(),
					'configure' => static function () {
						throw new Error( 'Broken provider' );
					},
				);
				return $providers;
			}
		);
		$this->configure_default( array( 'provider' => 'broken' ) );

		$this->assertSame( array(), $this->site_health->add_tests( array() )['async'] );
		$this->assertArrayHasKey( 'smtp', $this->site_health->add_debug_information( array() ) );
	}

	public function test_the_route_returns_the_test_result() {
		$this->log_in_as_admin();
		$this->configure_default(
			array(
				'host' => '127.0.0.1',
				'port' => $this->open_port(),
			)
		);

		$response = $this->request( 'default' );

		$this->assertSame( 200, $response->get_status() );
		$this->assert_result( 'good', $response->get_data() );
	}

	public function test_the_route_rejects_visitors_and_editors() {
		$this->configure_default();

		$this->assertSame( 401, $this->request( 'default' )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->request( 'default' )->get_status() );
	}

	public function test_the_route_only_accepts_known_smtp_connections() {
		$this->log_in_as_admin();

		$this->assertSame( 404, $this->request( '127.0.0.1:80' )->get_status() );
		$this->assertSame( 404, $this->request( 'default' )->get_status(), 'Not configured.' );
	}

	public function test_debug_information_describes_every_connection_without_credentials() {
		$this->configure_default(
			array(
				'from_email' => 'site@example.org',
				'encryption' => 'ssl',
				'port'       => 465,
			)
		);
		$this->add_connection( 'shop' );

		$info   = $this->site_health->add_debug_information( array( 'other' => array() ) );
		$fields = $info['smtp']['fields'];

		$this->assertArrayHasKey( 'other', $info );
		$this->assertSame(
			array(
				'Provider'       => 'Generic SMTP',
				'Configured'     => 'Yes',
				'From email'     => 'site@example.org',
				'Host'           => 'smtp.example.org',
				'Port'           => 465,
				'Encryption'     => 'SSL',
				'Authentication' => 'Off',
			),
			$fields['connection_default']['value']
		);
		$this->assertSame( 'None', $fields['connection_shop']['value']['Encryption'] );
		$this->assertSame( 'On', $fields['connection_shop']['value']['Authentication'] );

		$json = wp_json_encode( $info );
		$this->assertStringNotContainsString( 'shop-username', $json );
		$this->assertStringNotContainsString( 'shop-secret', $json );
	}

	public function test_debug_information_of_an_empty_connection() {
		$value = $this->site_health->add_debug_information( array() )['smtp']['fields']['connection_default']['value'];

		$this->assertSame( 'No', $value['Configured'] );
		$this->assertArrayNotHasKey( 'Host', $value );
	}

	public function test_debug_information_shows_the_log_retention_and_the_alert_channels() {
		add_filter(
			'smtp_alert_channels',
			static function () {
				return array( 'fake' => new Fake_Channel() );
			}
		);

		$fields = $this->site_health->add_debug_information( array() )['smtp']['fields'];
		$this->assertSame( 'Entries are kept for 30 days', $fields['log']['value'] );
		$this->assertSame( 'Off', $fields['alerts']['value'] );

		update_option( Alert_Settings::OPTION, array( 'channels' => array( 'fake' => array( 'enabled' => '1' ) ) ) );
		( new Credentials() )->set( 'alert_fake_token', 'fake-secret' );
		add_filter( 'smtp_log_retention_days', '__return_zero' );

		$fields = $this->site_health->add_debug_information( array() )['smtp']['fields'];
		$this->assertSame( 'Entries are kept forever', $fields['log']['value'] );
		$this->assertStringNotContainsString( 'fake-secret', wp_json_encode( $fields ) );
		$this->assertSame( 'Fake', $fields['alerts']['value'] );
	}
}
