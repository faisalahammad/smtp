<?php
/**
 * Tests for the Microsoft provider.
 *
 * @package smtp
 */

use WordPress\SMTP\Connections;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Delivery_Tracker;
use WordPress\SMTP\Mailer;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Providers\Microsoft;
use WordPress\SMTP\Settings;
use WordPress\SMTP\Transport_PHPMailer;
use WordPress\SMTP\Test_Utils\Traits\With_Log_Table;
use WordPress\SMTP\Test_Utils\Traits\With_PHPMailer;

class Microsoft_Tests extends WP_UnitTestCase {
	use With_Log_Table;
	use With_PHPMailer;

	/**
	 * Requests sent to the Microsoft endpoints.
	 *
	 * @var array[]
	 */
	private $requests = array();

	/**
	 * Responses returned by the token endpoint and the send endpoint, in order.
	 *
	 * @var array
	 */
	private $responses = array();

	/**
	 * @var Microsoft
	 */
	private $microsoft;

	/**
	 * Token endpoint of the tenant used by the default test values.
	 *
	 * @var string
	 */
	private $token_url = '';

	public function set_up() {
		parent::set_up();

		add_filter( 'wp_mail_from', array( $this, 'get_valid_from_email' ) );
		add_filter( 'pre_http_request', array( $this, 'mock_http' ), 10, 3 );

		$this->create_log_table();

		// Loads the PHPMailer classes before Transport_PHPMailer is autoloaded.
		$this->get_phpmailer();

		$this->microsoft = new Microsoft();
		$this->token_url = Microsoft::get_token_url( self::values() );
		$this->requests  = array();
		$this->responses = array(
			$this->token_url    => array(
				self::response(
					200,
					array(
						'access_token' => 'access-1',
						'expires_in'   => 3599,
					)
				),
			),
			Microsoft::SEND_URL => array( self::response( 200, array( 'id' => 'msg-1' ) ) ),
		);
	}

	public function get_valid_from_email() {
		return 'wordpress@example.org';
	}

	public function mock_http( $preempt, $args, $url ) {
		$this->requests[] = array(
			'url'  => $url,
			'args' => $args,
		);

		if ( empty( $this->responses[ $url ] ) ) {
			return new WP_Error( 'unexpected_request', $url );
		}

		// The last response repeats for later requests.
		return count( $this->responses[ $url ] ) > 1 ? array_shift( $this->responses[ $url ] ) : $this->responses[ $url ][0];
	}

	private static function response( int $code, $body ): array {
		return array(
			'headers'  => array(),
			'body'     => is_string( $body ) ? $body : wp_json_encode( $body ),
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	private static function values(): array {
		return array(
			'microsoft_tenant'        => 'tenant-id',
			'microsoft_client_id'     => 'client-id',
			'microsoft_client_secret' => 'client-secret',
			'microsoft_refresh_token' => 'refresh-token',
		);
	}

	private function get_requests( string $url ): array {
		return array_values(
			array_filter(
				$this->requests,
				static function ( $request ) use ( $url ) {
					return $request['url'] === $url;
				}
			)
		);
	}

	private function send( array $values = array(), ?callable $prepare = null ) {
		$mailer = new Transport_PHPMailer( false );
		$mailer->setFrom( 'wordpress@example.org' );
		$mailer->addAddress( 'to@example.org' );
		$mailer->Subject = 'Hello';
		$mailer->Body    = 'Body';
		$mailer->Timeout = 15;

		if ( $prepare ) {
			$prepare( $mailer );
		}

		$values = $values ? $values : self::values();
		$mailer->set_transport( array( $this->microsoft, 'send' ), $values, array( $values['microsoft_client_secret'], $values['microsoft_refresh_token'] ) );

		return array( $mailer->send(), $mailer );
	}

	private static function decode_raw( array $request ): string {
		return base64_decode( $request['args']['body'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	}

	public function test_send_exchanges_the_refresh_token_and_posts_the_mime_message() {
		list( $sent ) = $this->send();

		$this->assertTrue( $sent );

		$token = $this->get_requests( $this->token_url );
		$this->assertCount( 1, $token );
		$this->assertSame( 'refresh_token', $token[0]['args']['body']['grant_type'] );
		$this->assertSame( 'client-id', $token[0]['args']['body']['client_id'] );
		$this->assertSame( 'client-secret', $token[0]['args']['body']['client_secret'] );
		$this->assertSame( 'refresh-token', $token[0]['args']['body']['refresh_token'] );
		$this->assertSame( 'https://graph.microsoft.com/Mail.Send offline_access', $token[0]['args']['body']['scope'] );
		$this->assertSame( 15, $token[0]['args']['timeout'] );

		$send = $this->get_requests( Microsoft::SEND_URL );
		$this->assertCount( 1, $send );
		$this->assertSame( 'Bearer access-1', $send[0]['args']['headers']['Authorization'] );
		$this->assertSame( 15, $send[0]['args']['timeout'] );

		$this->assertSame( 'text/plain', $send[0]['args']['headers']['Content-Type'] );
		$this->assertSame( $send[0]['args']['body'], base64_encode( base64_decode( $send[0]['args']['body'], true ) ), 'The body must be a base64 encoded MIME message.' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		$raw = self::decode_raw( $send[0] );
		$this->assertStringContainsString( 'To: to@example.org', $raw );
		$this->assertStringContainsString( 'Subject: Hello', $raw );
		$this->assertStringContainsString( 'Body', $raw );
	}

	public function test_the_access_token_is_cached() {
		$this->send();
		$this->send();

		$this->assertCount( 1, $this->get_requests( $this->token_url ) );
		$this->assertCount( 2, $this->get_requests( Microsoft::SEND_URL ) );
	}

	public function test_each_account_gets_its_own_access_token() {
		$this->send();

		$other                            = self::values();
		$other['microsoft_refresh_token'] = 'other-refresh-token';
		$this->send( $other );

		$this->assertCount( 2, $this->get_requests( $this->token_url ) );
	}

	public function test_bcc_recipients_are_kept_in_the_raw_message() {
		$this->send(
			array(),
			static function ( $mailer ) {
				$mailer->addBCC( 'hidden@example.org' );
				// Another phpmailer_init callback may switch the mailer to SMTP, which drops the Bcc header.
				$mailer->isSMTP();
			}
		);

		$raw = self::decode_raw( $this->get_requests( Microsoft::SEND_URL )[0] );
		$this->assertMatchesRegularExpression( '/^Bcc: hidden@example\.org/m', $raw );
	}

	public function test_bcc_header_is_not_duplicated() {
		$this->send(
			array(),
			static function ( $mailer ) {
				$mailer->addBCC( 'hidden@example.org' );
			}
		);

		$raw = self::decode_raw( $this->get_requests( Microsoft::SEND_URL )[0] );
		$this->assertSame( 1, preg_match_all( '/^Bcc:/mi', $raw ) );
	}

	public function test_the_token_endpoint_depends_on_the_tenant() {
		$this->assertSame( 'https://login.microsoftonline.com/tenant-id/oauth2/v2.0/token', Microsoft::get_token_url( self::values() ) );
		$this->assertSame( 'https://login.microsoftonline.com/common/oauth2/v2.0/token', Microsoft::get_token_url( array() ) );
		$this->assertSame( 'https://login.microsoftonline.com/common/oauth2/v2.0/token', Microsoft::get_token_url( array( 'microsoft_tenant' => '  ' ) ) );
		$this->assertSame( 'https://login.microsoftonline.com/a%2Fb/oauth2/v2.0/token', Microsoft::get_token_url( array( 'microsoft_tenant' => 'a/b' ) ), 'The tenant must not change the path.' );
	}

	public function test_each_tenant_gets_its_own_access_token() {
		$this->send();

		$other                     = self::values();
		$other['microsoft_tenant'] = 'other-tenant';
		$this->responses[ Microsoft::get_token_url( $other ) ] = $this->responses[ $this->token_url ];
		$this->send( $other );

		$this->assertCount( 1, $this->get_requests( Microsoft::get_token_url( $other ) ) );
	}

	public function test_a_refused_refresh_token_fails_with_the_microsoft_error() {
		$this->responses[ $this->token_url ] = array(
			self::response(
				400,
				array(
					'error'             => 'invalid_grant',
					'error_description' => 'The refresh token has expired.',
				)
			),
		);

		list( $sent, $mailer ) = $this->send();

		$this->assertFalse( $sent );
		$this->assertStringContainsString( 'Microsoft did not issue an access token (HTTP 400): invalid_grant: The refresh token has expired.', $mailer->ErrorInfo );
		$this->assertCount( 0, $this->get_requests( Microsoft::SEND_URL ) );
	}

	public function test_a_refused_email_fails_with_the_graph_error() {
		$this->responses[ Microsoft::SEND_URL ] = array(
			self::response( 403, array( 'error' => array( 'message' => 'Access is denied.' ) ) ),
		);

		list( $sent, $mailer ) = $this->send();

		$this->assertFalse( $sent );
		$this->assertStringContainsString( 'Microsoft refused the email (HTTP 403): Access is denied.', $mailer->ErrorInfo );
	}

	public function test_a_long_error_page_is_not_cut_inside_a_character() {
		// 200 bytes would end in the middle of an "é".
		$this->responses[ Microsoft::SEND_URL ] = array(
			array(
				'response' => array( 'code' => 502 ),
				'body'     => '<p>a' . str_repeat( 'é', 300 ) . '</p>',
			),
		);

		list( $sent, $mailer ) = $this->send();

		$this->assertFalse( $sent );
		$this->assertStringContainsString( 'Microsoft refused the email (HTTP 502): a' . str_repeat( 'é', 199 ), $mailer->ErrorInfo );
		$this->assertSame( 1, preg_match( '//u', $mailer->ErrorInfo ), 'The error is not valid UTF-8.' );
	}

	public function test_the_cut_does_not_depend_on_the_encoding_of_the_site() {
		$encoding = mb_internal_encoding();
		mb_internal_encoding( 'ISO-8859-1' );

		try {
			$this->responses[ Microsoft::SEND_URL ] = array(
				array(
					'response' => array( 'code' => 502 ),
					'body'     => '<p>a' . str_repeat( 'é', 300 ) . '</p>',
				),
			);

			list( $sent, $mailer ) = $this->send();
		} finally {
			mb_internal_encoding( $encoding );
		}

		$this->assertFalse( $sent );
		$this->assertStringContainsString( 'Microsoft refused the email (HTTP 502): a' . str_repeat( 'é', 199 ), $mailer->ErrorInfo );
		$this->assertSame( 1, preg_match( '//u', $mailer->ErrorInfo ), 'The error is not valid UTF-8.' );
	}

	public function test_an_unauthorized_answer_drops_the_cached_token() {
		$this->responses[ Microsoft::SEND_URL ] = array(
			self::response( 401, array( 'error' => array( 'message' => 'Invalid Credentials' ) ) ),
			self::response( 200, array( 'id' => 'msg-2' ) ),
		);

		list( $first )  = $this->send();
		list( $second ) = $this->send();

		$this->assertFalse( $first );
		$this->assertTrue( $second );
		$this->assertCount( 2, $this->get_requests( $this->token_url ), 'A new access token must be requested after a 401.' );
	}

	public function test_secrets_echoed_by_microsoft_are_redacted() {
		$this->responses[ $this->token_url ] = array(
			self::response(
				400,
				array(
					'error'             => 'invalid_client',
					'error_description' => 'Unknown secret client-secret',
				)
			),
		);

		list( , $mailer ) = $this->send();

		$this->assertStringNotContainsString( 'client-secret', $mailer->ErrorInfo );
		$this->assertStringContainsString( '[redacted]', $mailer->ErrorInfo );
	}

	public function test_an_http_error_is_returned() {
		$this->responses[ $this->token_url ] = array();

		list( $sent, $mailer ) = $this->send();

		$this->assertFalse( $sent );
		$this->assertStringContainsString( $this->token_url, $mailer->ErrorInfo );
	}

	private function token_response( string $access_token, string $refresh_token = '' ): array {
		$body = array(
			'access_token' => $access_token,
			'expires_in'   => 3599,
		);
		if ( '' !== $refresh_token ) {
			$body['refresh_token'] = $refresh_token;
		}

		return self::response( 200, $body );
	}

	private function get_sent_refresh_tokens(): array {
		return array_map(
			static function ( $request ) {
				return $request['args']['body']['refresh_token'];
			},
			$this->get_requests( $this->token_url )
		);
	}

	public function test_the_rotated_refresh_token_is_stored_and_used_for_the_next_exchange() {
		$this->responses[ $this->token_url ] = array(
			$this->token_response( 'access-1', 'refresh-token-2' ),
			$this->token_response( 'access-2', 'refresh-token-3' ),
		);

		$this->send();
		delete_transient( Microsoft::TOKEN_TRANSIENT_PREFIX . md5( 'tenant-id|client-id|refresh-token' ) );
		$this->send();

		$this->assertSame( array( 'refresh-token', 'refresh-token-2' ), $this->get_sent_refresh_tokens() );

		$secrets = get_option( Credentials::OPTION );
		$this->assertContains( 'refresh-token-3', $secrets, 'The newest refresh token must be stored through Credentials.' );
	}

	public function test_the_configured_refresh_token_is_kept_when_microsoft_does_not_rotate_it() {
		$this->send();
		delete_transient( Microsoft::TOKEN_TRANSIENT_PREFIX . md5( 'tenant-id|client-id|refresh-token' ) );
		$this->send();

		$this->assertSame( array( 'refresh-token', 'refresh-token' ), $this->get_sent_refresh_tokens() );
		$this->assertFalse( get_option( Credentials::OPTION ) );
	}

	public function test_a_new_configured_refresh_token_starts_over() {
		$this->responses[ $this->token_url ] = array( $this->token_response( 'access-1', 'refresh-token-2' ) );
		$this->send();

		$changed                            = self::values();
		$changed['microsoft_refresh_token'] = 'new-refresh-token';
		$this->send( $changed );

		$this->assertSame( array( 'refresh-token', 'new-refresh-token' ), $this->get_sent_refresh_tokens() );
	}

	public function test_each_account_keeps_its_own_rotated_refresh_token() {
		$this->responses[ $this->token_url ] = array(
			$this->token_response( 'access-1', 'rotated-a' ),
			$this->token_response( 'access-2', 'rotated-b' ),
			$this->token_response( 'access-3' ),
		);
		$other                               = self::values();
		$other['microsoft_refresh_token']    = 'other-refresh-token';

		$this->send();
		$this->send( $other );
		delete_transient( Microsoft::TOKEN_TRANSIENT_PREFIX . md5( 'tenant-id|client-id|other-refresh-token' ) );
		$this->send( $other );

		$this->assertSame( array( 'refresh-token', 'other-refresh-token', 'rotated-b' ), $this->get_sent_refresh_tokens() );
	}

	public function test_refresh_tokens_renews_every_microsoft_connection_once() {
		update_option(
			Settings::OPTION,
			array(
				'provider'            => 'microsoft',
				'microsoft_tenant'    => 'tenant-id',
				'microsoft_client_id' => 'client-id',
			)
		);
		$credentials = new Credentials();
		$credentials->set( 'microsoft_client_secret', 'client-secret' );
		$credentials->set( 'microsoft_refresh_token', 'refresh-token' );

		Connections::store_settings(
			'copy',
			array(
				'label'               => 'Copy',
				'provider'            => 'microsoft',
				'microsoft_tenant'    => 'tenant-id',
				'microsoft_client_id' => 'client-id',
			)
		);
		$credentials->set( Connections::get_secret_prefix( 'copy' ) . 'microsoft_client_secret', 'client-secret' );
		$credentials->set( Connections::get_secret_prefix( 'copy' ) . 'microsoft_refresh_token', 'refresh-token' );

		Connections::store_settings(
			'smtp',
			array(
				'label'    => 'SMTP',
				'provider' => 'smtp',
				'host'     => 'smtp.example.org',
			)
		);

		$this->responses[ $this->token_url ] = array(
			$this->token_response( 'access-1', 'refresh-token-2' ),
			$this->token_response( 'access-2', 'refresh-token-3' ),
		);

		$registry    = new Provider_Registry();
		$connections = new Connections( $registry, $credentials, new Settings( $registry, $credentials ) );
		$microsoft   = new Microsoft( $credentials, $connections );

		$microsoft->refresh_tokens();
		$microsoft->refresh_tokens();

		// One exchange per run, since both connections use the same account, and none from the cache.
		$this->assertSame( array( 'refresh-token', 'refresh-token-2' ), $this->get_sent_refresh_tokens() );
		$this->assertCount( 0, $this->get_requests( Microsoft::SEND_URL ) );
	}

	public function test_refresh_tokens_reports_a_refused_token() {
		update_option(
			Settings::OPTION,
			array(
				'provider'            => 'microsoft',
				'microsoft_tenant'    => 'tenant-id',
				'microsoft_client_id' => 'client-id',
			)
		);
		$credentials = new Credentials();
		$credentials->set( 'microsoft_client_secret', 'client-secret' );
		$credentials->set( 'microsoft_refresh_token', 'refresh-token' );

		$this->responses[ $this->token_url ] = array( self::response( 400, array( 'error' => 'invalid_grant' ) ) );

		$registry    = new Provider_Registry();
		$connections = new Connections( $registry, $credentials, new Settings( $registry, $credentials ) );

		( new Microsoft( $credentials, $connections ) )->refresh_tokens();

		$this->assertCount( 1, $this->get_requests( $this->token_url ) );
		$this->assertSame( array( 'microsoft_client_secret', 'microsoft_refresh_token' ), array_keys( get_option( Credentials::OPTION ) ) );
	}

	private function configure_default_connection( string $refresh_token = 'refresh-token', string $tenant = 'tenant-id' ): Credentials {
		update_option(
			Settings::OPTION,
			array(
				'provider'            => 'microsoft',
				'microsoft_tenant'    => $tenant,
				'microsoft_client_id' => 'client-id',
			)
		);
		$credentials = new Credentials();
		$credentials->set( 'microsoft_client_secret', 'client-secret' );
		$credentials->set( 'microsoft_refresh_token', $refresh_token );

		return $credentials;
	}

	private function make_microsoft( Credentials $credentials ): Microsoft {
		$registry = new Provider_Registry();

		return new Microsoft( $credentials, new Connections( $registry, $credentials, new Settings( $registry, $credentials ) ) );
	}

	private function get_rotated_keys(): array {
		return ( new Credentials() )->get_keys( Microsoft::REFRESH_TOKEN_PREFIX );
	}

	public function test_a_new_tenant_keeps_the_rotated_refresh_token() {
		$this->responses[ $this->token_url ] = array( $this->token_response( 'access-1', 'refresh-token-2' ) );
		$this->send();

		$other_tenant                     = self::values();
		$other_tenant['microsoft_tenant'] = 'contoso.onmicrosoft.com';
		$other_url                        = Microsoft::get_token_url( $other_tenant );
		$this->responses[ $other_url ]    = array( $this->token_response( 'access-2' ) );
		$this->send( $other_tenant );

		$requests = $this->get_requests( $other_url );
		$this->assertCount( 1, $requests );
		$this->assertSame( 'refresh-token-2', $requests[0]['args']['body']['refresh_token'] );
	}

	public function test_refresh_tokens_reports_a_failed_renewal() {
		$credentials                         = $this->configure_default_connection();
		$this->responses[ $this->token_url ] = array( self::response( 400, array( 'error' => 'invalid_client' ) ) );

		$reported = array();
		add_action(
			'smtp_microsoft_token_refresh_failed',
			static function ( $error, $id ) use ( &$reported ) {
				$reported[] = array( $error, $id );
			},
			10,
			2
		);

		$this->make_microsoft( $credentials )->refresh_tokens();

		$this->assertCount( 1, $reported );
		$this->assertInstanceOf( WP_Error::class, $reported[0][0] );
		$this->assertSame( 'smtp_microsoft_token_refresh', $reported[0][0]->get_error_code() );
		$this->assertStringContainsString( 'invalid_client', $reported[0][0]->get_error_message() );
		$this->assertStringContainsString( 'Default', $reported[0][0]->get_error_message() );
	}

	public function test_refresh_tokens_reports_nothing_when_the_renewal_works() {
		$credentials = $this->configure_default_connection();
		$reported    = 0;
		add_action(
			'smtp_microsoft_token_refresh_failed',
			static function () use ( &$reported ) {
				++$reported;
			}
		);

		$this->make_microsoft( $credentials )->refresh_tokens();

		$this->assertSame( 0, $reported );
	}

	public function test_the_daily_renewal_prunes_a_replaced_refresh_token() {
		$credentials                         = $this->configure_default_connection();
		$this->responses[ $this->token_url ] = array(
			$this->token_response( 'access-1', 'refresh-token-2' ),
			$this->token_response( 'access-2', 'new-rotated' ),
		);
		$microsoft                           = $this->make_microsoft( $credentials );

		$microsoft->refresh_tokens();
		$this->assertCount( 1, $this->get_rotated_keys() );

		$credentials->set( 'microsoft_refresh_token', 'new-refresh-token' );
		$microsoft->refresh_tokens();

		$keys = $this->get_rotated_keys();
		$this->assertCount( 1, $keys );
		$this->assertSame( 'new-rotated', $credentials->get( $keys[0] ) );
	}

	public function test_switching_to_another_provider_prunes_the_rotated_refresh_token() {
		$credentials                         = $this->configure_default_connection();
		$this->responses[ $this->token_url ] = array( $this->token_response( 'access-1', 'refresh-token-2' ) );
		$microsoft                           = $this->make_microsoft( $credentials );
		$microsoft->refresh_tokens();
		$this->assertCount( 1, $this->get_rotated_keys() );

		$microsoft->add_hooks();
		update_option( Settings::OPTION, array( 'provider' => 'smtp' ) );

		$this->assertSame( array(), $this->get_rotated_keys() );
	}

	public function test_deleting_a_connection_prunes_its_rotated_refresh_token() {
		$credentials = new Credentials();
		Connections::store_settings(
			'outlook',
			array(
				'provider'            => 'microsoft',
				'microsoft_tenant'    => 'tenant-id',
				'microsoft_client_id' => 'client-id',
			)
		);
		$credentials->set( Connections::get_secret_prefix( 'outlook' ) . 'microsoft_client_secret', 'client-secret' );
		$credentials->set( Connections::get_secret_prefix( 'outlook' ) . 'microsoft_refresh_token', 'refresh-token' );

		$this->responses[ $this->token_url ] = array( $this->token_response( 'access-1', 'refresh-token-2' ) );
		$registry                            = new Provider_Registry();
		$connections                         = new Connections( $registry, $credentials, new Settings( $registry, $credentials ) );
		$microsoft                           = new Microsoft( $credentials, $connections );
		$microsoft->refresh_tokens();
		$this->assertCount( 1, $this->get_rotated_keys() );

		$microsoft->add_hooks();
		$connections->delete( 'outlook' );

		$this->assertSame( array(), $this->get_rotated_keys() );
	}

	public function test_a_rotated_refresh_token_echoed_by_microsoft_is_redacted() {
		$this->responses[ $this->token_url ] = array(
			$this->token_response( 'access-1', 'rotated-secret-token' ),
			self::response(
				400,
				array(
					'error'             => 'invalid_grant',
					'error_description' => 'Token rotated-secret-token was revoked.',
				)
			),
		);
		$this->send();
		delete_transient( Microsoft::TOKEN_TRANSIENT_PREFIX . md5( 'tenant-id|client-id|refresh-token' ) );

		list( $sent, $mailer ) = $this->send();

		$this->assertFalse( $sent );
		$this->assertStringNotContainsString( 'rotated-secret-token', $mailer->ErrorInfo );
		$this->assertStringContainsString( '[redacted]', $mailer->ErrorInfo );
	}

	public function test_refresh_tokens_does_nothing_without_connections() {
		$this->microsoft->refresh_tokens();

		$this->assertCount( 0, $this->requests );
	}

	public function test_the_mailer_sends_through_graph_when_microsoft_is_the_provider() {
		update_option(
			Settings::OPTION,
			array(
				'provider'            => 'microsoft',
				'microsoft_tenant'    => 'tenant-id',
				'microsoft_client_id' => 'client-id',
			)
		);
		$credentials = new Credentials();
		$credentials->set( 'microsoft_client_secret', 'client-secret' );
		$credentials->set( 'microsoft_refresh_token', 'refresh-token' );

		$registry = new Provider_Registry();
		$settings = new Settings( $registry, $credentials );
		$this->assertTrue( $settings->is_configured() );

		$phpmailer = new Transport_PHPMailer( true );
		$phpmailer->setFrom( 'wordpress@example.org' );
		$phpmailer->addAddress( 'to@example.org' );
		$phpmailer->Body = 'Body';

		( new Mailer( $settings, $registry, new Delivery_Tracker( $settings ) ) )->configure( $phpmailer );

		$this->assertTrue( $phpmailer->send() );
		$this->assertSame( 'mail', $phpmailer->Mailer, 'The Microsoft provider must not switch PHPMailer to SMTP.' );
		$this->assertCount( 1, $this->get_requests( Microsoft::SEND_URL ) );
	}

	public function test_check_asks_for_a_new_token_even_when_one_is_cached() {
		$this->assertTrue( $this->microsoft->check( self::values(), 15 ) );
		$this->assertTrue( $this->microsoft->check( self::values(), 15 ) );

		$this->assertCount( 2, $this->get_requests( $this->token_url ) );
		$this->assertCount( 0, $this->get_requests( Microsoft::SEND_URL ) );
	}

	public function test_check_fails_when_the_token_is_refused() {
		$this->responses[ $this->token_url ] = array( self::response( 400, array( 'error' => 'invalid_grant' ) ) );

		$this->assertWPError( $this->microsoft->check( self::values(), 15 ) );
	}
}
