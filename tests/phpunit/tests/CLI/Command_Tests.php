<?php
/**
 * Tests for the CLI Command class.
 *
 * @package smtp
 */

use WordPress\SMTP\Admin\Test_Email;
use WordPress\SMTP\CLI\Command;
use WordPress\SMTP\Connection_Test;
use WordPress\SMTP\Connections;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Delivery_Tracker;
use WordPress\SMTP\Log_Settings;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Settings;
use WordPress\SMTP\Test_Utils\Traits\With_Log_Table;
use WordPress\SMTP\Test_Utils\Traits\With_SMTP_Server;

require_once TESTS_PLUGIN_DIR . '/tests/phpunit/utils/wp-cli-stub.php';

class Command_Tests extends WP_UnitTestCase {
	use With_Log_Table;
	use With_SMTP_Server;

	/**
	 * @var Credentials
	 */
	private $credentials;

	/**
	 * @var Command
	 */
	private $command;

	public function set_up() {
		parent::set_up();

		// The wp-env site runs on localhost, which makes the default From address invalid.
		add_filter( 'wp_mail_from', array( $this, 'get_valid_from_email' ) );

		$this->create_log_table();
		reset_phpmailer_instance();
		WP_CLI::reset();

		$this->credentials = new Credentials();
		$settings          = new Settings( new Provider_Registry(), $this->credentials );
		$this->command     = new Command( $settings, new Test_Email( $settings, new Delivery_Tracker( $settings ) ) );
	}

	public function get_valid_from_email() {
		return 'wordpress@example.org';
	}

	private function get_status_rows( array $assoc_args = array() ): array {
		$this->command->status( array(), $assoc_args );

		$rows = array();
		foreach ( WP_CLI::$logs[0][1] as $row ) {
			$rows[ $row['field'] ] = $row;
		}

		return $rows;
	}

	private function write_to_connection_log( string $message ) {
		add_action(
			'wp_mail_succeeded',
			static function () use ( $message ) {
				global $phpmailer;

				call_user_func( $phpmailer->Debugoutput, $message );
			}
		);
	}

	public function test_status_reports_an_unconfigured_site() {
		$rows = $this->get_status_rows();

		$this->assertSame( 'smtp', $rows['provider']['value'] );
		$this->assertSame( 'no', $rows['configured']['value'] );
		$this->assertSame( 'default', $rows['port']['source'] );
		$this->assertSame( 'not set', $rows['password']['value'] );
	}

	public function test_status_reports_saved_values_and_their_source() {
		update_option(
			Settings::OPTION,
			array(
				'host' => 'smtp.example.com',
				'auth' => false,
			)
		);

		$rows = $this->get_status_rows();

		$this->assertSame( 'yes', $rows['configured']['value'] );
		$this->assertSame( 'smtp.example.com', $rows['host']['value'] );
		$this->assertSame( 'database', $rows['host']['source'] );
		$this->assertSame( 'no', $rows['auth']['value'] );
	}

	public function test_status_reports_the_log_retention_and_its_source() {
		$rows = $this->get_status_rows();

		$this->assertSame( '30', $rows['log_retention_days']['value'] );
		$this->assertSame( 'default', $rows['log_retention_days']['source'] );

		update_option( Log_Settings::OPTION, array( 'retention_days' => 0 ) );
		WP_CLI::reset();

		$rows = $this->get_status_rows();

		$this->assertSame( '0', $rows['log_retention_days']['value'] );
		$this->assertSame( 'database', $rows['log_retention_days']['source'] );
	}

	public function test_status_reports_the_log_content_mode_and_its_source() {
		$rows = $this->get_status_rows();

		$this->assertSame( 'off', $rows['log_content']['value'] );
		$this->assertSame( '7', $rows['log_content_retention_days']['value'] );
		$this->assertSame( 'default', $rows['log_content']['source'] );

		update_option( Log_Settings::OPTION, array( 'content' => 'failed' ) );
		WP_CLI::reset();

		$rows = $this->get_status_rows();

		$this->assertSame( 'failed', $rows['log_content']['value'] );
		$this->assertSame( 'database', $rows['log_content']['source'] );
	}

	public function test_status_reports_the_effective_log_retention() {
		update_option( Log_Settings::OPTION, array( 'retention_days' => 90 ) );
		add_filter(
			'smtp_log_retention_days',
			static function () {
				return 5;
			}
		);

		$rows = $this->get_status_rows();

		$this->assertSame( '5', $rows['log_retention_days']['value'] );
		$this->assertSame( 'filter', $rows['log_retention_days']['source'] );
	}

	public function test_status_never_prints_the_password() {
		$this->credentials->set( 'password', 's3cret-value' );

		$rows = $this->get_status_rows();

		$this->assertSame( 'set', $rows['password']['value'] );
		$this->assertSame( 'database', $rows['password']['source'] );
		$this->assertStringNotContainsString( 's3cret-value', wp_json_encode( WP_CLI::$logs ) );
	}

	public function test_status_passes_the_format_on() {
		$this->command->status( array(), array( 'format' => 'json' ) );

		$this->assertSame( 'json', WP_CLI::$logs[0][0] );
		$this->assertSame( array( 'field', 'value', 'source' ), WP_CLI::$logs[0][2] );
	}

	public function test_test_sends_to_the_given_address() {
		$this->command->test( array( 'someone@example.com' ), array() );

		$this->assertSame( 'someone@example.com', tests_retrieve_phpmailer_instance()->get_recipient( 'to' )->address );
		$this->assertCount( 1, WP_CLI::$successes );
	}

	public function test_test_defaults_to_the_admin_email() {
		$this->command->test( array(), array() );

		$this->assertSame( get_option( 'admin_email' ), tests_retrieve_phpmailer_instance()->get_recipient( 'to' )->address );
	}

	public function test_test_warns_when_smtp_is_not_configured() {
		$this->command->test( array( 'someone@example.com' ), array() );

		$this->assertCount( 1, WP_CLI::$warnings );
	}

	public function test_test_does_not_warn_when_smtp_is_configured() {
		update_option(
			Settings::OPTION,
			array(
				'host' => 'smtp.example.com',
				'auth' => false,
			)
		);

		$this->command->test( array( 'someone@example.com' ), array() );

		$this->assertSame( array(), WP_CLI::$warnings );
	}

	public function test_test_fails_on_an_invalid_address_without_sending() {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Please enter a valid email address.' );

		$this->command->test( array( 'not-an-email' ), array() );
	}

	public function test_test_fails_when_the_email_can_not_be_sent() {
		add_filter(
			'pre_wp_mail',
			static function () {
				do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', 'SMTP connect() failed.' ) );

				return false;
			}
		);

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'SMTP connect() failed.' );

		$this->command->test( array( 'someone@example.com' ), array() );
	}

	public function test_test_prints_the_connection_log_only_when_asked() {
		$this->write_to_connection_log( 'CLIENT -> SERVER: EHLO' );

		$this->command->test( array( 'someone@example.com' ), array() );
		$this->assertSame( array(), WP_CLI::$logs );

		$this->command->test( array( 'someone@example.com' ), array( 'connection-log' => true ) );
		$this->assertSame( array( 'CLIENT -> SERVER: EHLO' ), WP_CLI::$logs );
	}

	public function test_test_removes_the_password_from_the_connection_log() {
		$this->credentials->set( 'password', 's3cret-value' );
		$this->write_to_connection_log( 'CLIENT -> SERVER: ' . base64_encode( 's3cret-value' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		$this->command->test( array( 'someone@example.com' ), array( 'connection-log' => true ) );

		$this->assertSame( array( 'CLIENT -> SERVER: [redacted]' ), WP_CLI::$logs );
	}

	private function fail_with_connection_log( string $message ) {
		// No recipients make PHPMailer throw, so wp_mail() fails the way a rejected login does.
		add_action(
			'phpmailer_init',
			static function ( $phpmailer ) {
				$phpmailer->clearAllRecipients();
			}
		);
		add_action(
			'wp_mail_failed',
			static function () use ( $message ) {
				global $phpmailer;

				call_user_func( $phpmailer->Debugoutput, $message );
			},
			1
		);
	}

	public function test_test_shows_a_hint_when_the_email_cannot_be_sent() {
		$this->fail_with_connection_log( 'SMTP ERROR: AUTH command failed: 530 5.7.0 Must issue a STARTTLS command first.' );

		try {
			$this->command->test( array( 'someone@example.com' ), array() );
			$this->fail( 'The command should exit with an error.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'only accepts a login over an encrypted connection', $e->getMessage() );
		}

		// The hint does not need --connection-log, and the log stays hidden without it.
		$this->assertSame( array(), WP_CLI::$logs );
	}

	public function test_test_shows_no_hint_for_an_unknown_problem() {
		$this->fail_with_connection_log( 'SERVER -> CLIENT: 421 Something unusual' );

		try {
			$this->command->test( array( 'someone@example.com' ), array() );
			$this->fail( 'The command should exit with an error.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringNotContainsString( "\n", $e->getMessage() );
		}
	}

	public function test_test_shows_the_connection_log_and_the_hint_together() {
		$this->fail_with_connection_log( 'SMTP ERROR: AUTH command failed: 530 5.7.0 Must issue a STARTTLS command first.' );

		try {
			$this->command->test( array( 'someone@example.com' ), array( 'connection-log' => true ) );
			$this->fail( 'The command should exit with an error.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'only accepts a login over an encrypted connection', $e->getMessage() );
		}

		$this->assertSame( array( 'SMTP ERROR: AUTH command failed: 530 5.7.0 Must issue a STARTTLS command first.' ), WP_CLI::$logs );
	}

	private function configure_server( int $port, array $settings = array() ) {
		update_option(
			Settings::OPTION,
			$settings + array(
				'host'       => '127.0.0.1',
				'port'       => $port,
				'encryption' => 'none',
				'auth'       => true,
				'username'   => 'user',
			)
		);
		$this->credentials->set( 'password', 's3cret-value' );
	}

	public function test_no_send_tests_the_connection_without_sending() {
		$this->configure_server( $this->start_smtp_server() );

		$this->command->test( array(), array( 'send' => false ) );

		$this->assertSame( array( 'The connection works. No email was sent.' ), WP_CLI::$successes );
		$this->assertCount( 4, WP_CLI::$logs );
		$this->assertStringStartsWith( 'Passed: Connect to the server: 220', WP_CLI::$logs[0] );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_recipient( 'to' ) );
	}

	public function test_no_send_says_when_no_login_was_tested() {
		$this->configure_server( $this->start_smtp_server(), array( 'auth' => false ) );

		$this->command->test( array(), array( 'send' => false ) );

		$this->assertStringContainsString( 'no login was tested', WP_CLI::$successes[0] );
	}

	public function test_no_send_fails_with_a_hint_and_without_the_password() {
		$this->configure_server( $this->start_smtp_server( array( 'AUTH' => '535 5.7.8 Bad s3cret-value' ) ) );

		try {
			$this->command->test(
				array(),
				array(
					'send'           => false,
					'connection-log' => true,
				)
			);
			$this->fail( 'The command should exit with an error.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'The server rejected the login.', $e->getMessage() );
			$this->assertStringNotContainsString( 's3cret-value', $e->getMessage() . implode( "\n", WP_CLI::$logs ) );
		}

		$this->assertContains( 'Failed: Log in (AUTH): 535 5.7.8 Bad [redacted]', WP_CLI::$logs );
		$this->assertSame( array(), WP_CLI::$successes );
	}

	public function test_an_unknown_connection_fails_without_sending() {
		try {
			$this->command->test( array( 'someone@example.com' ), array( 'connection' => 'missing' ) );
			$this->fail( 'The command should exit with an error.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'There is no connection with the ID "missing".', $e->getMessage() );
		}

		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_recipient( 'to' ) );
	}

	public function test_an_incomplete_connection_fails_without_sending_through_the_default_one() {
		$registry    = new Provider_Registry();
		$settings    = new Settings( $registry, $this->credentials );
		$connections = new Connections( $registry, $this->credentials, $settings );
		$connections->save( 'sponsors', 'Sponsors', array( 'provider' => 'smtp' ) );
		$command = new Command( $settings, new Test_Email( $settings, new Delivery_Tracker( $settings ), $connections ), null, new Connection_Test( $settings, $registry, $connections ) );

		try {
			$command->test( array( 'someone@example.com' ), array( 'connection' => 'sponsors' ) );
			$this->fail( 'The command should exit with an error.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'The connection "sponsors" is not configured yet.', $e->getMessage() );
		}

		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_recipient( 'to' ) );
	}

	public function test_no_send_tests_the_given_connection() {
		$registry    = new Provider_Registry();
		$settings    = new Settings( $registry, $this->credentials );
		$connections = new Connections( $registry, $this->credentials, $settings );
		$connections->save(
			'sponsors',
			'Sponsors',
			array(
				'provider'   => 'smtp',
				'host'       => '127.0.0.1',
				'port'       => (string) $this->start_smtp_server(),
				'encryption' => 'none',
			)
		);
		$tester  = new Connection_Test( $settings, $registry, $connections );
		$command = new Command( $settings, new Test_Email( $settings, new Delivery_Tracker( $settings ), $connections, $tester ), null, $tester );

		$command->test(
			array(),
			array(
				'send'       => false,
				'connection' => 'sponsors',
			)
		);

		$this->assertCount( 1, WP_CLI::$successes );
	}
}
