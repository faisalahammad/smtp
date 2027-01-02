<?php
/**
 * Tests for the CLI Settings_Command class.
 *
 * @package smtp
 */

use WordPress\SMTP\CLI\Settings_Command;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Log_Settings;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Settings;

require_once TESTS_PLUGIN_DIR . '/tests/phpunit/utils/wp-cli-stub.php';

class Settings_Command_Tests extends WP_UnitTestCase {

	/**
	 * @var Credentials
	 */
	private $credentials;

	/**
	 * @var Settings
	 */
	private $settings;

	public function set_up() {
		parent::set_up();

		WP_CLI::reset();

		$this->credentials = new Credentials();
		$this->settings    = new Settings( new Provider_Registry(), $this->credentials );
	}

	private function run_set( array $args, string $stdin = '', array $assoc_args = array() ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- An in-memory stream, not a file.
		$input = fopen( 'php://memory', 'r+' );
		fwrite( $input, $stdin );
		// phpcs:enable WordPress.WP.AlternativeFunctions
		rewind( $input );

		( new Settings_Command( $this->settings, new Provider_Registry(), $input ) )->set( $args, $assoc_args );
	}

	private function assert_set_fails( array $args, string $message, string $stdin = '', array $assoc_args = array() ) {
		$before  = get_option( Settings::OPTION );
		$secrets = get_option( Credentials::OPTION );

		try {
			$this->run_set( $args, $stdin, $assoc_args );
			$this->fail( 'Expected the command to fail.' );
		} catch ( RuntimeException $error ) {
			$this->assertStringContainsString( $message, $error->getMessage() );
		}

		$this->assertSame( $before, get_option( Settings::OPTION ), 'Nothing should be saved.' );
		$this->assertSame( $secrets, get_option( Credentials::OPTION ), 'No secret should change.' );
	}

	private function add_provider_with_two_secrets() {
		add_filter(
			'smtp_providers',
			static function ( $providers ) {
				$providers['two'] = array(
					'label'     => 'Two',
					'fields'    => array(
						'key_a' => array( 'type' => 'password' ),
						'key_b' => array( 'type' => 'password' ),
					),
					'configure' => '__return_null',
				);

				return $providers;
			}
		);
	}

	private function add_locked_provider() {
		if ( ! defined( 'SMTP_TESTS_CLI_LOCKED' ) ) {
			define( 'SMTP_TESTS_CLI_LOCKED', 'from-constant' );
		}

		add_filter(
			'smtp_providers',
			static function ( $providers ) {
				$providers['locked'] = array(
					'label'     => 'Locked',
					'fields'    => array(
						'token' => array( 'constant' => 'SMTP_TESTS_CLI_LOCKED' ),
					),
					'configure' => '__return_null',
				);

				return $providers;
			}
		);
	}

	public function test_set_saves_the_values() {
		$this->run_set( array( 'host=smtp.example.com', 'port=2525', 'encryption=ssl', 'auth=no', 'from_name=My site' ) );

		$this->assertSame( 'smtp.example.com', $this->settings->get( 'host' ) );
		$this->assertSame( 2525, $this->settings->get( 'port' ) );
		$this->assertSame( 'ssl', $this->settings->get( 'encryption' ) );
		$this->assertFalse( $this->settings->get( 'auth' ) );
		$this->assertSame( 'My site', $this->settings->get( 'from_name' ) );
		$this->assertCount( 1, WP_CLI::$successes );
	}

	public function test_set_keeps_the_other_settings() {
		$this->run_set( array( 'host=smtp.example.com', 'port=2525', 'username=me', 'auth=no', 'force_from_email=yes' ) );
		$this->run_set( array( 'host=other.example.com' ) );

		$this->assertSame( 'other.example.com', $this->settings->get( 'host' ) );
		$this->assertSame( 2525, $this->settings->get( 'port' ) );
		$this->assertSame( 'me', $this->settings->get( 'username' ) );
		$this->assertFalse( $this->settings->get( 'auth' ) );
		$this->assertTrue( $this->settings->get( 'force_from_email' ) );
	}

	public function test_set_keeps_an_equals_sign_in_the_value() {
		$this->run_set( array( 'username=a=b' ) );

		$this->assertSame( 'a=b', $this->settings->get( 'username' ) );
	}

	public function test_set_can_clear_a_text_value() {
		$this->run_set( array( 'host=smtp.example.com', 'username=me' ) );
		$this->run_set( array( 'username=' ) );

		$this->assertSame( '', $this->settings->get( 'username' ) );
	}

	public function test_set_warns_while_required_settings_are_missing() {
		$this->run_set( array( 'port=2525' ) );

		$this->assertCount( 1, WP_CLI::$warnings );
	}

	public function test_set_does_not_warn_once_configured() {
		$this->run_set( array( 'host=smtp.example.com', 'auth=0' ) );

		$this->assertSame( array(), WP_CLI::$warnings );
	}

	public function test_set_reads_the_password_from_stdin() {
		$this->run_set( array( 'password=-' ), "s3cret-value\n" );

		$this->assertSame( 's3cret-value', $this->credentials->get( 'password' ) );
		$this->assertArrayNotHasKey( 'password', get_option( Settings::OPTION ) );
	}

	public function test_set_keeps_the_password_when_it_is_not_passed() {
		$this->credentials->set( 'password', 's3cret-value' );

		$this->run_set( array( 'host=smtp.example.com' ) );

		$this->assertSame( 's3cret-value', $this->credentials->get( 'password' ) );
	}

	public function test_set_never_prints_the_password() {
		$this->run_set( array( 'password=-' ), 's3cret-value' );

		$output = wp_json_encode( array( WP_CLI::$logs, WP_CLI::$warnings, WP_CLI::$successes ) );

		$this->assertStringNotContainsString( 's3cret-value', $output );
	}

	public function test_set_rejects_a_password_as_an_argument() {
		$this->assert_set_fails( array( 'host=smtp.example.com', 'password=s3cret-value' ), 'cannot be passed as arguments' );
		$this->assertSame( '', $this->credentials->get( 'password' ) );
	}

	public function test_set_rejects_an_empty_stdin() {
		$this->assert_set_fails( array( 'host=smtp.example.com', 'password=-' ), 'No password received' );
	}

	public function test_set_rejects_two_passwords_from_stdin() {
		$this->add_provider_with_two_secrets();

		$this->assert_set_fails( array( 'provider=two', 'key_a=-', 'key_b=-' ), 'Only one password', 's3cret-value' );
		$this->assertSame( '', $this->credentials->get( 'key_a' ) );
	}

	public function test_set_rejects_an_argument_without_a_value() {
		$this->assert_set_fails( array( 'host' ), 'Use key=value' );
	}

	public function test_set_rejects_an_unknown_setting() {
		$this->assert_set_fails( array( 'host=smtp.example.com', 'nope=1' ), 'Unknown setting "nope"' );
	}

	public function test_set_lists_the_log_retention_in_the_unknown_setting_error() {
		$this->assert_set_fails( array( 'nope=1' ), 'log_retention_days' );
	}

	public function test_set_saves_the_log_retention() {
		$this->run_set( array( 'log_retention_days=90' ) );

		$this->assertSame( array( 'retention_days' => 90 ), get_option( Log_Settings::OPTION ) );
		$this->assertCount( 1, WP_CLI::$successes );
	}

	public function test_set_saves_zero_log_retention() {
		$this->run_set( array( 'log_retention_days=0' ) );

		$this->assertSame( array( 'retention_days' => 0 ), get_option( Log_Settings::OPTION ) );
	}

	public function test_set_saves_the_log_retention_with_other_settings() {
		$this->run_set( array( 'host=smtp.example.com', 'log_retention_days=14' ) );

		$this->assertSame( 'smtp.example.com', $this->settings->get( 'host' ) );
		$this->assertSame( array( 'retention_days' => 14 ), get_option( Log_Settings::OPTION ) );
	}

	/**
	 * @dataProvider data_invalid_retention
	 */
	public function test_set_rejects_an_invalid_log_retention( string $value ) {
		$this->assert_set_fails( array( 'host=smtp.example.com', 'log_retention_days=' . $value ), 'Invalid value for "log_retention_days"' );
		$this->assertFalse( get_option( Log_Settings::OPTION ) );
	}

	public function data_invalid_retention(): array {
		return array(
			'negative' => array( '-1' ),
			'text'     => array( 'abc' ),
			'decimal'  => array( '1.5' ),
			'empty'    => array( '' ),
			'too long' => array( '123456' ),
		);
	}

	public function test_set_rejects_a_log_retention_defined_by_a_constant() {
		define( 'SMTP_TESTS_CLI_RETENTION_LOCKED', 7 );

		$before = get_option( Log_Settings::OPTION );

		try {
			( new Settings_Command( $this->settings, new Provider_Registry(), null, new Log_Settings( 'SMTP_TESTS_CLI_RETENTION_LOCKED' ) ) )->set( array( 'log_retention_days=90' ) );
			$this->fail( 'Expected the command to fail.' );
		} catch ( RuntimeException $error ) {
			$this->assertStringContainsString( Log_Settings::RETENTION_CONSTANT, $error->getMessage() );
		}

		$this->assertSame( $before, get_option( Log_Settings::OPTION ) );
	}

	public function test_set_saves_the_content_retention() {
		$this->run_set( array( 'log_content_retention_days=30' ) );

		$this->assertSame( array( 'content_retention_days' => 30 ), get_option( Log_Settings::OPTION ) );
	}

	/**
	 * @dataProvider data_invalid_content_retention
	 */
	public function test_set_rejects_an_invalid_content_retention( string $value ) {
		$this->assert_set_fails( array( 'host=smtp.example.com', 'log_content_retention_days=' . $value ), 'Invalid value for "log_content_retention_days"' );
		$this->assertFalse( get_option( Log_Settings::OPTION ) );
	}

	public function data_invalid_content_retention(): array {
		return array(
			'zero'  => array( '0' ),
			'above' => array( '31' ),
			'text'  => array( 'week' ),
			'empty' => array( '' ),
		);
	}

	public function test_set_rejects_a_content_retention_defined_by_a_constant() {
		define( 'SMTP_TESTS_CLI_CONTENT_DAYS', 5 );

		try {
			( new Settings_Command( $this->settings, new Provider_Registry(), null, new Log_Settings( Log_Settings::RETENTION_CONSTANT, Log_Settings::CONTENT_CONSTANT, 'SMTP_TESTS_CLI_CONTENT_DAYS' ) ) )->set( array( 'log_content_retention_days=9' ) );
			$this->fail( 'Expected an error.' );
		} catch ( RuntimeException $error ) {
			$this->assertStringContainsString( Log_Settings::CONTENT_RETENTION_CONSTANT, $error->getMessage() );
		}
	}

	public function test_set_lists_the_log_content_in_the_unknown_setting_error() {
		$this->assert_set_fails( array( 'nope=1' ), 'log_content' );
	}

	/**
	 * @dataProvider data_content_modes
	 */
	public function test_set_saves_the_log_content_mode( string $mode ) {
		$this->run_set( array( 'log_content=' . $mode ) );

		$this->assertSame( array( 'content' => $mode ), get_option( Log_Settings::OPTION ) );
		$this->assertCount( 1, WP_CLI::$successes );
	}

	public function data_content_modes(): array {
		return array(
			'off'    => array( 'off' ),
			'failed' => array( 'failed' ),
		);
	}

	public function test_set_saves_the_log_content_mode_with_the_retention() {
		$this->run_set( array( 'log_retention_days=14', 'log_content=failed' ) );

		$this->assertSame(
			array(
				'retention_days' => 14,
				'content'        => 'failed',
			),
			get_option( Log_Settings::OPTION )
		);
	}

	/**
	 * @dataProvider data_invalid_content_modes
	 */
	public function test_set_rejects_an_invalid_log_content_mode( string $value ) {
		$this->assert_set_fails( array( 'host=smtp.example.com', 'log_content=' . $value ), 'Invalid value for "log_content"' );
		$this->assertFalse( get_option( Log_Settings::OPTION ) );
	}

	public function data_invalid_content_modes(): array {
		return array(
			'unknown' => array( 'everything' ),
			'yes'     => array( 'yes' ),
			'empty'   => array( '' ),
			'case'    => array( 'FAILED' ),
			'all'     => array( 'all' ),
		);
	}

	public function test_set_rejects_a_log_content_mode_defined_by_a_constant() {
		define( 'SMTP_TESTS_CLI_CONTENT_LOCKED', 'off' );

		$before = get_option( Log_Settings::OPTION );

		try {
			( new Settings_Command( $this->settings, new Provider_Registry(), null, new Log_Settings( Log_Settings::RETENTION_CONSTANT, 'SMTP_TESTS_CLI_CONTENT_LOCKED' ) ) )->set( array( 'log_content=all' ) );
			$this->fail( 'Expected the command to fail.' );
		} catch ( RuntimeException $error ) {
			$this->assertStringContainsString( Log_Settings::CONTENT_CONSTANT, $error->getMessage() );
		}

		$this->assertSame( $before, get_option( Log_Settings::OPTION ) );
	}

	public function test_set_rejects_an_unknown_provider() {
		$this->assert_set_fails( array( 'provider=nope' ), 'Unknown provider "nope"' );
	}

	public function test_set_rejects_a_locked_setting() {
		$this->add_locked_provider();

		$this->assert_set_fails( array( 'provider=locked', 'token=other' ), 'SMTP_TESTS_CLI_LOCKED' );
	}

	/**
	 * @dataProvider data_invalid_values
	 */
	public function test_set_rejects_invalid_values( string $arg, string $key ) {
		$this->assert_set_fails( array( 'host=smtp.example.com', $arg ), 'Invalid value for "' . $key . '"' );
	}

	public function data_invalid_values(): array {
		return array(
			'select'         => array( 'encryption=starttls', 'encryption' ),
			'text as number' => array( 'port=abc', 'port' ),
			'negative'       => array( 'port=-1', 'port' ),
			'zero'           => array( 'port=0', 'port' ),
			'empty number'   => array( 'port=', 'port' ),
			'port too high'  => array( 'port=65536', 'port' ),
			'email'          => array( 'from_email=nope', 'from_email' ),
			'checkbox'       => array( 'auth=maybe', 'auth' ),
			'empty checkbox' => array( 'auth=', 'auth' ),
		);
	}

	public function test_set_uses_the_max_of_the_field_definition() {
		add_filter(
			'smtp_providers',
			static function ( $providers ) {
				$providers['smtp']['fields']['port']['max'] = 1000;

				return $providers;
			}
		);

		$this->assert_set_fails( array( 'host=smtp.example.com', 'port=1001' ), 'Invalid value for "port"' );
	}

	public function test_set_accepts_the_highest_port() {
		$this->run_set( array( 'host=smtp.example.com', 'port=65535' ) );

		$this->assertSame( 65535, $this->settings->get( 'port' ) );
	}

	public function test_set_can_clear_a_sending_limit() {
		$this->run_set( array( 'rate_limit_per_hour=100' ) );
		$this->assertSame( 100, $this->settings->get( 'rate_limit_per_hour' ) );

		$this->run_set( array( 'rate_limit_per_hour=' ) );
		$this->assertSame( 0, $this->settings->get( 'rate_limit_per_hour' ) );
	}

	public function test_set_can_clear_the_from_email() {
		$this->run_set( array( 'from_email=me@example.com' ) );
		$this->run_set( array( 'from_email=' ) );

		$this->assertSame( '', $this->settings->get( 'from_email' ) );
	}

	public function test_set_changes_the_provider_and_validates_against_its_fields() {
		$this->add_provider_with_two_secrets();

		$this->run_set( array( 'provider=two', 'key_a=-' ), 's3cret-value' );

		$this->assertSame( 'two', $this->settings->get_provider_slug() );
		$this->assertSame( 's3cret-value', $this->credentials->get( 'key_a' ) );
	}

	public function test_set_removes_a_saved_password() {
		$this->run_set( array( 'host=smtp.example.com', 'port=2525', 'auth=no' ) );
		$this->credentials->set( 'password', 's3cret-value' );

		$this->run_set( array(), '', array( 'remove-secret' => 'password' ) );

		$this->assertSame( '', $this->credentials->get( 'password' ) );
		$this->assertSame( 'smtp.example.com', $this->settings->get( 'host' ) );
		$this->assertSame( 2525, $this->settings->get( 'port' ) );
		$this->assertCount( 2, WP_CLI::$successes );
	}

	public function test_set_removes_a_password_and_changes_settings_at_once() {
		$this->credentials->set( 'password', 's3cret-value' );

		$this->run_set( array( 'host=smtp.example.com', 'auth=no' ), '', array( 'remove-secret' => 'password' ) );

		$this->assertSame( '', $this->credentials->get( 'password' ) );
		$this->assertSame( 'smtp.example.com', $this->settings->get( 'host' ) );
	}

	public function test_set_removes_several_secrets() {
		$this->add_provider_with_two_secrets();
		$this->credentials->set( 'key_a', 'first' );
		$this->credentials->set( 'key_b', 'second' );

		$this->run_set( array( 'provider=two' ), '', array( 'remove-secret' => 'key_a,key_b' ) );

		$this->assertSame( '', $this->credentials->get( 'key_a' ) );
		$this->assertSame( '', $this->credentials->get( 'key_b' ) );
	}

	public function test_set_can_remove_one_secret_and_read_another() {
		$this->add_provider_with_two_secrets();
		$this->credentials->set( 'key_a', 'first' );

		$this->run_set( array( 'provider=two', 'key_b=-' ), 'second', array( 'remove-secret' => 'key_a' ) );

		$this->assertSame( '', $this->credentials->get( 'key_a' ) );
		$this->assertSame( 'second', $this->credentials->get( 'key_b' ) );
	}

	public function test_set_warns_when_the_removed_password_is_required() {
		$this->run_set( array( 'host=smtp.example.com', 'username=me', 'password=-' ), 's3cret-value' );

		$this->run_set( array(), '', array( 'remove-secret' => 'password' ) );

		$this->assertCount( 1, WP_CLI::$warnings );
	}

	public function test_set_never_prints_the_removed_password() {
		$this->credentials->set( 'password', 's3cret-value' );

		$this->run_set( array(), '', array( 'remove-secret' => 'password' ) );

		$output = wp_json_encode( array( WP_CLI::$logs, WP_CLI::$warnings, WP_CLI::$successes ) );

		$this->assertStringNotContainsString( 's3cret-value', $output );
	}

	public function test_set_rejects_setting_and_removing_the_same_password() {
		$this->credentials->set( 'password', 'current' );

		$this->assert_set_fails( array( 'password=-' ), 'cannot be set and removed', 'new', array( 'remove-secret' => 'password' ) );
	}

	/**
	 * @dataProvider data_invalid_removals
	 *
	 * @param mixed $value Value of the flag.
	 */
	public function test_set_rejects_an_invalid_removal_without_printing_it( $value ) {
		$this->credentials->set( 'password', 'current' );

		try {
			$this->run_set( array( 'host=smtp.example.com' ), '', array( 'remove-secret' => $value ) );
			$this->fail( 'Expected the command to fail.' );
		} catch ( RuntimeException $error ) {
			$this->assertStringContainsString( '--remove-secret', $error->getMessage() );
			$this->assertStringNotContainsString( 's3cret-value', $error->getMessage() );
		}

		$this->assertFalse( get_option( Settings::OPTION ), 'Nothing should be saved.' );
		$this->assertSame( 'current', $this->credentials->get( 'password' ) );
	}

	public function data_invalid_removals(): array {
		return array(
			'no value'          => array( true ),
			'negated flag'      => array( false ),
			'empty'             => array( '' ),
			'empty item'        => array( 'password,' ),
			'unknown setting'   => array( 's3cret-value' ),
			'not a password'    => array( 'host' ),
			'one of them wrong' => array( 'password,host' ),
		);
	}

	public function test_set_rejects_removing_a_locked_secret() {
		if ( ! defined( 'SMTP_TESTS_CLI_LOCKED_SECRET' ) ) {
			define( 'SMTP_TESTS_CLI_LOCKED_SECRET', 'from-constant' );
		}

		add_filter(
			'smtp_providers',
			static function ( $providers ) {
				$providers['smtp']['fields']['password']['constant'] = 'SMTP_TESTS_CLI_LOCKED_SECRET';

				return $providers;
			}
		);
		$this->credentials->set( 'password', 'saved' );

		$this->assert_set_fails( array(), 'SMTP_TESTS_CLI_LOCKED_SECRET', '', array( 'remove-secret' => 'password' ) );
	}

	public function test_set_requires_a_setting_or_a_removal() {
		$this->assert_set_fails( array(), 'Nothing to change' );
	}
}
