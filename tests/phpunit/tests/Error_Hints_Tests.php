<?php
/**
 * Tests for the Error_Hints class.
 *
 * @package smtp
 */

use WordPress\SMTP\Error_Hints;

class Error_Hints_Tests extends WP_UnitTestCase {

	/**
	 * @dataProvider data_logs
	 */
	public function test_get_recognizes_the_problem( string $log, string $expected ) {
		$this->assertStringContainsString( $expected, Error_Hints::get( $log ) );
	}

	public function data_logs(): array {
		return array(
			'login required'    => array( "CLIENT -> SERVER: MAIL FROM:<a@example.com>\nSERVER -> CLIENT: 530 5.7.0 Authentication required\nSMTP ERROR: MAIL FROM command failed: 530 5.7.0 Authentication required", 'requires a login' ),
			'wrong login'       => array( "CLIENT -> SERVER: AUTH CRAM-MD5\nSERVER -> CLIENT: 334 PDEuNj4=\nCLIENT -> SERVER: [credentials hidden]\nSERVER -> CLIENT: 535 5.7.8 Authentication failed\nSMTP ERROR: Username command failed: 535 5.7.8 Authentication failed\nSMTP Error: Could not authenticate.", 'rejected the login' ),
			'starttls required' => array( "CLIENT -> SERVER: AUTH LOGIN\nSERVER -> CLIENT: 530 5.7.0 Must issue a STARTTLS command first.\nSMTP ERROR: AUTH command failed: 530 5.7.0 Must issue a STARTTLS command first.", 'only accepts a login' ),
			'encryption needed' => array( "CLIENT -> SERVER: AUTH PLAIN\nSERVER -> CLIENT: 538 5.7.11 Encryption required for requested authentication mechanism\nSMTP ERROR: AUTH command failed: 538 5.7.11 Encryption required for requested authentication mechanism", 'only accepts a login' ),
			'app password'      => array( 'SMTP ERROR: Password command failed: 534-5.7.9 Application-specific password required', 'Google blocked the login' ),
			'unknown host'      => array( 'SMTP ERROR: Failed to connect to server: php_network_getaddresses: getaddrinfo failed: Name or service not known (0)', 'could not be found' ),
			'refused'           => array( 'SMTP ERROR: Failed to connect to server: Connection refused (111)', 'could not be reached' ),
			'timeout'           => array( 'SMTP ERROR: Failed to connect to server: Connection timed out (110)', 'could not be reached' ),
			'no starttls'       => array( "CLIENT -> SERVER: STARTTLS\nSERVER -> CLIENT: 502 5.5.1 Not implemented\nSMTP ERROR: STARTTLS command failed: 502 5.5.1 Not implemented", 'could not be set up' ),
			'handshake failed'  => array( "CLIENT -> SERVER: STARTTLS\nSERVER -> CLIENT: 220 2.0.0 Ready to start TLS\nSMTP Error: Could not connect to SMTP host.", 'could not be set up' ),
			'ssl cert failed'   => array( 'SMTP ERROR: Failed to connect to server: stream_socket_client(): SSL operation failed with code 1. OpenSSL Error messages: error:1416F086:SSL routines:tls_process_server_certificate:certificate verify failed (0)', 'could not be verified' ),
			'self-signed cert'  => array( 'SMTP ERROR: Failed to connect to server: stream_socket_client(): SSL operation failed with code 1. OpenSSL Error messages: error:1416F086:SSL routines:tls_process_server_certificate:certificate verify failed: self-signed certificate (0)', 'could not be verified' ),
			'hostname mismatch' => array( "SMTP ERROR: Failed to connect to server: stream_socket_client(): Peer certificate CN=`example.com' did not match expected CN=`smtp.example.com' (0)", 'could not be verified' ),
			'crypto failed'     => array( 'SMTP Error: Could not connect to SMTP host. stream_socket_enable_crypto(): Failed to enable crypto', 'could not be set up' ),
			'sender rejected'   => array( 'SMTP ERROR: MAIL FROM command failed: 550 5.7.1 Sender not verified', 'rejected the sender' ),
			'recipient refused' => array( 'SMTP ERROR: RCPT TO command failed: 550 5.1.1 User unknown', 'rejected the recipient' ),
			'message refused'   => array( 'SMTP ERROR: DATA END command failed: 554 5.7.1 Message rejected', 'rejected the message' ),
			'mail() failed'     => array( "Sending with mail()\nSendmail path: /usr/sbin/sendmail\nResult: false", 'default WordPress mailer' ),
		);
	}

	/**
	 * @dataProvider data_fixtures
	 */
	public function test_get_explains_a_captured_log( string $fixture, string $expected ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local fixture.
		$log = file_get_contents( dirname( __DIR__, 2 ) . "/fixtures/error-hints/$fixture.log" );

		$this->assertStringContainsString( $expected, Error_Hints::get( $log ) );
	}

	public function data_fixtures(): array {
		return array(
			'google sign-in'        => array( 'google-signin', 'Google blocked the login' ),
			'google blocked'        => array( 'google-blocked', 'Google blocked the login' ),
			'certificate'           => array( 'certificate', 'could not be verified' ),
			'auth not offered'      => array( 'auth-not-offered', 'does not offer a login' ),
			'rate limited'          => array( 'rate-limited', 'limiting how fast' ),
			'rate limited greeting' => array( 'rate-limited-greeting', 'limiting how fast' ),
			'greylisted'            => array( 'temporary-450', 'temporary error' ),
			'temporary problem'     => array( 'temporary-451', 'temporary error' ),
			'relay denied'          => array( 'relay-denied', 'will not relay' ),
			'sender not owned'      => array( 'sender-not-owned', 'not allowed to send from' ),
			'message too large'     => array( 'too-large', 'too large' ),
			'spam or policy'        => array( 'spam-policy', 'spam or against a policy' ),
		);
	}

	public function test_get_blames_the_recipient_when_its_mailbox_is_full() {
		$log = 'SMTP ERROR: RCPT TO command failed: 552 5.2.2 Mailbox full';

		$this->assertStringContainsString( 'rejected the recipient', Error_Hints::get( $log ) );
	}

	public function test_get_does_not_blame_the_size_when_the_mailbox_is_full() {
		$log = 'SMTP ERROR: DATA END command failed: 552 5.2.2 Mailbox full';

		$this->assertStringContainsString( 'rejected the message', Error_Hints::get( $log ) );
	}

	public function test_get_needs_a_sign_of_rate_limiting_in_a_421_reply() {
		$log = 'SMTP ERROR: MAIL FROM command failed: 421 4.3.2 Service shutting down';

		$this->assertStringContainsString( 'temporary error', Error_Hints::get( $log ) );
	}

	// The email log rebuilds a failed login from the error message, so both lines can be present.
	public function test_get_prefers_the_missing_login_offer_over_the_rejected_login() {
		$log = "SMTP Error: Could not authenticate. Authentication is not allowed at this stage\ncommand failed: 535";

		$this->assertStringContainsString( 'does not offer a login', Error_Hints::get( $log ) );
	}

	public function test_get_uses_a_rule_added_with_the_filter() {
		add_filter(
			'smtp_error_hints',
			static function ( array $rules ) {
				array_unshift(
					$rules,
					array(
						'id'    => 'quota',
						'regex' => '/quota exceeded/',
						'hint'  => 'Your quota is used up.',
					)
				);

				return $rules;
			}
		);

		$this->assertSame( 'Your quota is used up.', Error_Hints::get( 'SMTP ERROR: MAIL FROM command failed: 550 quota exceeded' ) );
	}

	public function test_get_skips_malformed_rules() {
		add_filter(
			'smtp_error_hints',
			static function ( array $rules ) {
				array_unshift(
					$rules,
					'not a rule',
					array( 'regex' => '/./' ),
					array( 'hint' => 'No regex.' ),
					array(
						'regex' => array(),
						'hint'  => 'Not a string.',
					)
				);

				return $rules;
			}
		);

		$this->assertStringContainsString( 'rejected the sender', Error_Hints::get( 'SMTP ERROR: MAIL FROM command failed: 550 No' ) );
	}

	public function test_get_returns_nothing_when_the_filter_returns_no_rules() {
		add_filter( 'smtp_error_hints', '__return_null' );

		$this->assertSame( '', Error_Hints::get( 'SMTP ERROR: MAIL FROM command failed: 550 No' ) );
	}

	/**
	 * @dataProvider data_microsoft_fixtures
	 */
	public function test_get_explains_a_microsoft_365_log( string $fixture, string $expected ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local fixture.
		$hint = Error_Hints::get( file_get_contents( dirname( __DIR__, 2 ) . "/fixtures/error-hints/$fixture.log" ) );

		$this->assertStringContainsString( $expected, $hint );
		$this->assertStringContainsString( 'Microsoft 365 / Outlook provider', $hint );
		$this->assertStringNotContainsString( 'The server rejected the login', $hint );
	}

	public function data_microsoft_fixtures(): array {
		return array(
			'SMTP AUTH disabled'       => array( 'microsoft-smtp-auth-disabled', 'turn on Authenticated SMTP' ),
			'basic auth not supported' => array( 'microsoft-basic-auth-blocked', 'no longer accepts' ),
			'authentication failed'    => array( 'microsoft-login-rejected', 'turn on Authenticated SMTP' ),
			'client not authenticated' => array( 'microsoft-not-authenticated', 'Turn on Authentication' ),
		);
	}

	public function test_get_does_not_ask_to_check_authentication_after_a_refused_login() {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local fixture.
		$hint = Error_Hints::get( file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/error-hints/microsoft-smtp-auth-disabled.log' ) );

		$this->assertStringNotContainsString( 'Authentication is on', $hint );
	}

	public function test_get_does_not_suggest_smtp_auth_when_microsoft_blocks_passwords() {
		$hint = Error_Hints::get( 'SMTP ERROR: Password command failed: 550 5.7.30 Basic authentication is not supported for Client Submission.' );

		$this->assertStringNotContainsString( 'turn on Authenticated SMTP', $hint );
	}

	/**
	 * @dataProvider data_self_hosted_exchange_logs
	 */
	public function test_get_does_not_blame_microsoft_365_for_a_self_hosted_exchange_server( string $log, string $expected ) {
		$hint = Error_Hints::get( $log );

		$this->assertStringContainsString( $expected, $hint );
		$this->assertStringNotContainsString( 'Microsoft 365', $hint );
	}

	public function data_self_hosted_exchange_logs(): array {
		return array(
			'wrong login'           => array( "SERVER -> CLIENT: 220 mail.example.com Microsoft ESMTP MAIL Service ready\nSMTP ERROR: Password command failed: 535 5.7.3 Authentication unsuccessful", 'rejected the login' ),
			'login required'        => array( 'SMTP ERROR: MAIL FROM command failed: 530 5.7.57 Client was not authenticated to send anonymous mail during MAIL FROM', 'requires a login' ),
			'similar host name'     => array( "SERVER -> CLIENT: 220 mail.outlook.com.example.org Microsoft ESMTP MAIL Service ready\nSMTP ERROR: Password command failed: 535 5.7.3 Authentication unsuccessful", 'rejected the login' ),
			'sender at outlook.com' => array( "CLIENT -> SERVER: MAIL FROM:<user@outlook.com>\nSMTP ERROR: MAIL FROM command failed: 530 5.7.57 Client not authenticated to send mail", 'requires a login' ),
		);
	}

	public function test_get_prefers_the_failing_step_over_earlier_successful_ones() {
		$log = "CLIENT -> SERVER: STARTTLS\nSERVER -> CLIENT: 220 2.0.0 Ready to start TLS\nCLIENT -> SERVER: EHLO mba.local\nSERVER -> CLIENT: 250 SIZE 20971520\nSMTP ERROR: MAIL FROM command failed: 550 5.7.1 Sender not verified";

		$this->assertStringContainsString( 'rejected the sender', Error_Hints::get( $log ) );
	}

	/**
	 * @dataProvider data_unrecognized_logs
	 */
	public function test_get_returns_nothing_when_the_problem_is_not_recognized( string $log ) {
		$this->assertSame( '', Error_Hints::get( $log ) );
	}

	public function data_unrecognized_logs(): array {
		return array(
			'empty log'  => array( '' ),
			'unknown'    => array( 'SMTP ERROR: QUIT command failed: 421 Bye' ),
			'mail() ok'  => array( "Sending with mail()\nResult: true" ),
			'successful' => array( "CLIENT -> SERVER: STARTTLS\nSERVER -> CLIENT: 220 2.0.0 Ready to start TLS\nCLIENT -> SERVER: EHLO mba.local\nSERVER -> CLIENT: 235 2.0.0 Authentication succeeded" ),
		);
	}

	/**
	 * @dataProvider data_errors
	 */
	public function test_get_for_error_recognizes_a_stored_message( string $error, string $expected ) {
		$this->assertStringContainsString( $expected, Error_Hints::get_for_error( $error ) );
	}

	public function data_errors(): array {
		// The messages of wp_mail() in the form the log stores them.
		$from   = 'The following From address failed: wordpress@example.org : MAIL FROM command failed,';
		$detail = ' SMTP server error: MAIL FROM command failed';
		$host   = 'SMTP Error: Could not connect to SMTP host.';

		return array(
			'rejected login'       => array( 'SMTP Error: Could not authenticate.', 'rejected the login' ),
			'login required'       => array( $from . 'Authentication required ,530,5.7.0' . $detail, 'requires a login' ),
			'starttls required'    => array( $from . 'Must issue a STARTTLS command first,530,5.7.0' . $detail, 'only accepts a login' ),
			'encryption required'  => array( $from . 'Encryption required,538,5.7.11' . $detail, 'only accepts a login' ),
			'sender rejected'      => array( $from . 'Sender address rejected ,550,5.7.1' . $detail, 'rejected the sender' ),
			'recipient refused'    => array( 'SMTP Error: The following recipients failed: to@example.org: User unknown', 'rejected the recipient' ),
			'message refused'      => array( 'SMTP Error: Data not accepted.', 'rejected the message' ),
			'message refused 6.6'  => array( 'SMTP Error: data not accepted.', 'rejected the message' ),
			'starttls refused'     => array( $host . ' STARTTLS command failed TLS not available', 'could not be set up' ),
			'certificate rejected' => array( $host . ' Connection failed. stream_socket_enable_crypto(): SSL operation failed with code 1. OpenSSL Error messages: error:0A000086:SSL routines::certificate verify failed', 'could not be set up' ),
			'unreachable'          => array( $host . ' Failed to connect to server', 'could not be reached' ),
			'connection refused'   => array( $host, 'could not be reached' ),
			'mail() failed'        => array( 'Could not instantiate mail function.', 'default WordPress mailer' ),
		);
	}

	public function test_get_for_error_recognizes_a_translated_core_message() {
		add_filter(
			'gettext_default',
			static function ( $translation, $text ) {
				return 'SMTP Error: Could not authenticate.' === $text ? 'SMTP-Fehler: Anmeldung fehlgeschlagen.' : $translation;
			},
			10,
			2
		);

		$this->assertStringContainsString( 'rejected the login', Error_Hints::get_for_error( 'SMTP-Fehler: Anmeldung fehlgeschlagen.' ) );
	}

	/**
	 * @dataProvider data_unrecognized_errors
	 */
	public function test_get_for_error_returns_nothing_when_the_problem_is_not_recognized( string $error ) {
		$this->assertSame( '', Error_Hints::get_for_error( $error ) );
	}

	public function data_unrecognized_errors(): array {
		return array(
			'no message'      => array( '' ),
			'invalid address' => array( 'Invalid address:  (to): nobody' ),
			'api provider'    => array( 'Brevo API error: Key not found (401)' ),
		);
	}
}
