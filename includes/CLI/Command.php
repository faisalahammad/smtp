<?php
/**
 * Class WordPress\SMTP\CLI\Command
 *
 * @package smtp
 */

namespace WordPress\SMTP\CLI;

use WordPress\SMTP\Admin\Test_Email;
use WordPress\SMTP\Connection_Test;
use WordPress\SMTP\Connections;
use WordPress\SMTP\Error_Hints;
use WordPress\SMTP\Log_Settings;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Settings;

/**
 * Shows the SMTP configuration and sends test emails.
 *
 * @since 1.2.0
 */
class Command {

	/**
	 * Settings.
	 *
	 * @since 1.2.0
	 * @var Settings
	 */
	private $settings;

	/**
	 * Test email sender.
	 *
	 * @since 1.2.0
	 * @var Test_Email
	 */
	private $test_email;

	/**
	 * Log settings.
	 *
	 * @since 1.3.0
	 * @var Log_Settings
	 */
	private $log_settings;

	/**
	 * Test of a connection without an email.
	 *
	 * @since 1.4.0
	 * @var Connection_Test
	 */
	private $connection_test;

	/**
	 * Constructor.
	 *
	 * @since 1.2.0
	 * @since 1.4.0 Added the `$connection_test` parameter.
	 *
	 * @param Settings             $settings        Settings.
	 * @param Test_Email           $test_email      Test email sender.
	 * @param Log_Settings|null    $log_settings    Optional. Log settings. Default the stored settings.
	 * @param Connection_Test|null $connection_test Optional. Test of a connection without an email. Default one for the default connection.
	 */
	public function __construct( Settings $settings, Test_Email $test_email, ?Log_Settings $log_settings = null, ?Connection_Test $connection_test = null ) {
		$this->settings        = $settings;
		$this->test_email      = $test_email;
		$this->log_settings    = $log_settings ?? new Log_Settings();
		$this->connection_test = $connection_test ?? new Connection_Test( $settings, new Provider_Registry() );
	}

	/**
	 * Shows the active provider, its settings and where each value comes from.
	 *
	 * Passwords are never shown, only whether they are set.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp smtp status
	 *     wp smtp status --format=json
	 *
	 * @since 1.2.0
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function status( $args, $assoc_args ) {
		$rows = array(
			array(
				'field'  => 'provider',
				'value'  => $this->settings->get_provider_slug(),
				'source' => '',
			),
			array(
				'field'  => 'configured',
				'value'  => $this->settings->is_configured() ? 'yes' : 'no',
				'source' => '',
			),
		);

		foreach ( $this->settings->get_fields() as $key => $field ) {
			$rows[] = array(
				'field'  => $key,
				'value'  => $this->format_value( $this->settings->get( $key ), $field ),
				'source' => $this->settings->get_source( $key ),
			);
		}

		// The effective value: a `smtp_log_retention_days` callback overrides every other source.
		$days   = $this->log_settings->get_retention_days();
		$rows[] = array(
			'field'  => 'log_retention_days',
			'value'  => (string) $days,
			'source' => $days === $this->log_settings->get_configured_days() ? $this->log_settings->get_source() : 'filter',
		);

		$rows[] = array(
			'field'  => 'log_content',
			'value'  => $this->log_settings->get_content_mode(),
			'source' => $this->log_settings->get_content_source(),
		);

		$rows[] = array(
			'field'  => 'log_content_retention_days',
			'value'  => (string) $this->log_settings->get_content_retention_days(),
			'source' => $this->log_settings->get_content_retention_source(),
		);

		\WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, array( 'field', 'value', 'source' ) );
	}

	/**
	 * Sends a test email, or tests the connection without sending one.
	 *
	 * Exits with a non-zero code when the test fails, and adds a hint on what to check when the
	 * problem is recognized.
	 *
	 * ## OPTIONS
	 *
	 * [<to>]
	 * : Recipient address. Defaults to the admin email of the site.
	 *
	 * [--[no-]send]
	 * : Whether to send an email. With --no-send, only connects and logs in to the server, or checks
	 * the credentials of a provider with a `check` callback, like Google and Microsoft. Changes that other code makes on
	 * phpmailer_init are not tested.
	 *
	 * [--connection=<id>]
	 * : ID of the connection to test. Defaults to the default connection.
	 *
	 * [--connection-log]
	 * : Print the connection log, without the password.
	 *
	 * ## EXAMPLES
	 *
	 *     wp smtp test
	 *     wp smtp test someone@example.com --connection-log
	 *     wp smtp test --no-send --connection=newsletter
	 *
	 * @since 1.2.0
	 * @since 1.4.0 Added `--no-send` and `--connection`.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function test( $args, $assoc_args ) {
		$connection = (string) ( $assoc_args['connection'] ?? '' );
		$settings   = $this->connection_test->get_settings( $connection );

		if ( ! $settings ) {
			/* translators: %s: connection ID */
			\WP_CLI::error( sprintf( __( 'There is no connection with the ID "%s".', 'smtp' ), $connection ) );
		}

		if ( false === ( $assoc_args['send'] ?? true ) ) {
			$this->test_connection( $connection, ! empty( $assoc_args['connection-log'] ) );
			return;
		}

		// An incomplete connection would send through the default one and look like it works.
		if ( ! $settings->is_configured() && ! in_array( $connection, array( '', Connections::DEFAULT_ID ), true ) ) {
			/* translators: %s: connection ID */
			\WP_CLI::error( sprintf( __( 'The connection "%s" is not configured yet.', 'smtp' ), $connection ) );
		}

		if ( ! $settings->is_configured() ) {
			\WP_CLI::warning( __( 'SMTP is not configured, so this does not test an SMTP connection.', 'smtp' ) );
		}

		$result = $this->test_email->send( $args[0] ?? (string) get_option( 'admin_email' ), $connection );

		if ( ! empty( $assoc_args['connection-log'] ) && '' !== $result['debug'] ) {
			\WP_CLI::log( $result['debug'] );
		}

		if ( ! $result['success'] ) {
			$message = '' !== $result['error'] ? $result['error'] : __( 'The email could not be sent.', 'smtp' );
			$hint    = Error_Hints::get( (string) ( $result['debug'] ?? '' ) );

			\WP_CLI::error( '' !== $hint ? $message . "\n" . $hint : $message );
		}

		/* translators: %s: email address */
		\WP_CLI::success( sprintf( __( 'Test email sent to %s.', 'smtp' ), $result['to'] ) );
	}

	/**
	 * Tests a connection without sending an email.
	 *
	 * @since 1.4.0
	 *
	 * @param string $connection Connection ID. Empty for the default connection.
	 * @param bool   $show_log   Whether to print the connection log.
	 */
	private function test_connection( string $connection, bool $show_log ) {
		$result = $this->connection_test->run( $connection );
		$labels = Connection_Test::get_step_labels();

		foreach ( $result['steps'] as $step => $data ) {
			\WP_CLI::log(
				sprintf(
					/* translators: 1: step of the connection test, 2: reply of the server */
					$data['passed'] ? __( 'Passed: %1$s: %2$s', 'smtp' ) : __( 'Failed: %1$s: %2$s', 'smtp' ),
					$labels[ $step ],
					$data['reply']
				)
			);
		}

		if ( $show_log && '' !== $result['debug'] ) {
			\WP_CLI::log( $result['debug'] );
		}

		if ( Connection_Test::PASSED !== $result['status'] ) {
			$hint = Error_Hints::get( $result['debug'] );

			\WP_CLI::error( '' !== $hint ? $result['error'] . "\n" . $hint : $result['error'] );
		}

		\WP_CLI::success( Connection_Test::get_passed_message( $result ) );
	}

	/**
	 * Formats a field value for the status output.
	 *
	 * @since 1.2.0
	 *
	 * @param string|int|bool $value Resolved value.
	 * @param array           $field Normalized field.
	 * @return string Value to show.
	 */
	private function format_value( $value, array $field ): string {
		if ( 'password' === $field['type'] ) {
			return '' !== $value ? 'set' : 'not set';
		}

		if ( 'checkbox' === $field['type'] ) {
			return $value ? 'yes' : 'no';
		}

		return (string) $value;
	}
}
