<?php
/**
 * Tests for the WhatsApp_Channel class.
 *
 * @package smtp
 */

use WordPress\SMTP\Alerts\Alert;
use WordPress\SMTP\Alerts\Alert_Settings;
use WordPress\SMTP\Alerts\WhatsApp_Channel;

class WhatsApp_Channel_Tests extends WP_UnitTestCase {

	const TOKEN = 'EAAtestToken123';

	/**
	 * @var WhatsApp_Channel
	 */
	private $channel;

	/**
	 * @var array[]
	 */
	private $requests = array();

	/**
	 * Responses returned in order. The last one is repeated.
	 *
	 * @var array
	 */
	private $responses = array();

	public function set_up() {
		parent::set_up();

		$GLOBALS['wp_settings_errors'] = array();

		$this->channel   = new WhatsApp_Channel();
		$this->requests  = array();
		$this->responses = array( $this->response( 200, '{"messages":[{"id":"wamid.1"}]}' ) );

		add_filter( 'pre_http_request', array( $this, 'intercept_request' ), 10, 3 );
	}

	public function intercept_request( $preempt, $args, $url ) {
		$this->requests[] = array(
			'url'  => $url,
			'args' => $args,
		);

		return count( $this->responses ) > 1 ? array_shift( $this->responses ) : $this->responses[0];
	}

	private function response( int $code, string $body ): array {
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	private function values( array $changes = array() ): array {
		return array_merge(
			array(
				'access_token'      => self::TOKEN,
				'phone_number_id'   => '106540352242922',
				'recipients'        => '+15550100100',
				'template_name'     => 'email_failure',
				'template_language' => 'de',
			),
			$changes
		);
	}

	private function sent_parameters( int $request = 0 ): array {
		$body = json_decode( $this->requests[ $request ]['args']['body'], true );

		return wp_list_pluck( $body['template']['components'][0]['parameters'], 'text' );
	}

	public function test_the_access_token_is_the_only_secret_field() {
		$fields = $this->channel->get_fields();

		$this->assertSame( 'whatsapp', $this->channel->get_id() );
		$this->assertSame(
			array( 'access_token', 'phone_number_id', 'recipients', 'template_name', 'template_language' ),
			array_keys( $fields )
		);
		$this->assertSame(
			array( 'password', 'text', 'text', 'text', 'text' ),
			array_values( wp_list_pluck( $fields, 'type' ) )
		);
		$this->assertSame( 'SMTP_WHATSAPP_ACCESS_TOKEN', $fields['access_token']['constant'] );
	}

	public function test_sanitize_settings_keeps_valid_values_and_normalizes_the_numbers() {
		$clean = $this->channel->sanitize_settings(
			$this->values(
				array(
					'access_token' => '  ' . self::TOKEN . ' ',
					'recipients'   => '+1 (555) 010-0100; +44 20 7946 0958, +15550100100',
				)
			)
		);

		$this->assertSame(
			$this->values( array( 'recipients' => '+15550100100, +442079460958' ) ),
			$clean
		);
		$this->assertSame( $clean, $this->channel->sanitize_settings( $clean ) );
		$this->assertSame( array(), get_settings_errors( Alert_Settings::OPTION ) );
	}

	public function test_empty_values_are_not_errors() {
		$this->assertSame(
			array(
				'access_token'      => '',
				'phone_number_id'   => '',
				'recipients'        => '',
				'template_name'     => '',
				'template_language' => '',
			),
			$this->channel->sanitize_settings( array() )
		);
		$this->assertSame( array(), get_settings_errors( Alert_Settings::OPTION ) );
	}

	/**
	 * @dataProvider data_invalid_values
	 */
	public function test_sanitize_settings_rejects_invalid_values( $field, $value ) {
		$clean = $this->channel->sanitize_settings( $this->values( array( $field => $value ) ) );

		$this->assertSame( '', $clean[ $field ] );
		$this->assertCount( 1, get_settings_errors( Alert_Settings::OPTION ) );
	}

	/**
	 * @dataProvider data_invalid_values
	 */
	public function test_is_configured_rejects_invalid_values( $field, $value ) {
		$this->assertFalse( $this->channel->is_configured( $this->values( array( $field => $value ) ) ) );
	}

	public function data_invalid_values() {
		return array(
			'token with a line break'   => array( 'access_token', "EAAabc\r\nX-Injected: 1" ),
			'token with a space'        => array( 'access_token', 'EAA abc' ),
			'phone number ID with path' => array( 'phone_number_id', '123/../456' ),
			'phone number ID text'      => array( 'phone_number_id', 'abc' ),
			'number without plus'       => array( 'recipients', '15550100100' ),
			'number too short'          => array( 'recipients', '+123' ),
			'number with letters'       => array( 'recipients', '+1555CALLME' ),
			'number with a trunk zero'  => array( 'recipients', '+44 (0) 20 7946 0958' ),
			'template with capitals'    => array( 'template_name', 'Email Failure' ),
			'language'                  => array( 'template_language', 'english' ),
		);
	}

	public function test_sanitize_settings_drops_only_the_invalid_numbers() {
		$clean = $this->channel->sanitize_settings( $this->values( array( 'recipients' => '+15550100100, 12345' ) ) );

		$this->assertSame( '+15550100100', $clean['recipients'] );
		$this->assertCount( 1, get_settings_errors( Alert_Settings::OPTION ) );
	}

	public function test_sanitize_settings_limits_the_number_of_recipients() {
		$numbers = array();
		for ( $i = 1; $i <= WhatsApp_Channel::MAX_RECIPIENTS + 1; $i++ ) {
			$numbers[] = '+1555010010' . $i;
		}

		$clean = $this->channel->sanitize_settings( $this->values( array( 'recipients' => implode( ',', $numbers ) ) ) );

		$this->assertSame( implode( ', ', array_slice( $numbers, 0, WhatsApp_Channel::MAX_RECIPIENTS ) ), $clean['recipients'] );
		$this->assertCount( 1, get_settings_errors( Alert_Settings::OPTION ) );
	}

	public function test_is_configured_requires_everything_but_the_language() {
		$this->assertTrue( $this->channel->is_configured( $this->values() ) );
		$this->assertTrue( $this->channel->is_configured( $this->values( array( 'template_language' => '' ) ) ) );
		$this->assertFalse( $this->channel->is_configured( array() ) );

		foreach ( array( 'access_token', 'phone_number_id', 'recipients', 'template_name' ) as $field ) {
			$this->assertFalse( $this->channel->is_configured( $this->values( array( $field => '' ) ) ), $field );
		}
	}

	public function test_send_posts_the_template_to_every_number() {
		$result = $this->channel->send(
			new Alert( Alert::TYPE_TEST ),
			$this->values( array( 'recipients' => '+15550100100, +442079460958' ) )
		);

		$this->assertTrue( $result );
		$this->assertCount( 2, $this->requests );

		$args = $this->requests[0]['args'];
		$this->assertSame( 'https://graph.facebook.com/' . WhatsApp_Channel::API_VERSION . '/106540352242922/messages', $this->requests[0]['url'] );
		$this->assertSame( 'POST', $args['method'] );
		$this->assertSame( WhatsApp_Channel::TIMEOUT, $args['timeout'] );
		$this->assertSame( 0, $args['redirection'] );
		$this->assertTrue( $args['reject_unsafe_urls'] );
		$this->assertSame( 'Bearer ' . self::TOKEN, $args['headers']['Authorization'] );
		$this->assertSame( 'application/json; charset=utf-8', $args['headers']['Content-Type'] );
		$this->assertSame( 'WordPress-SMTP/' . WP_SMTP_VERSION, $args['user-agent'] );

		$body = json_decode( $args['body'], true );
		$this->assertSame( 'whatsapp', $body['messaging_product'] );
		$this->assertSame( '+15550100100', $body['to'] );
		$this->assertSame( 'template', $body['type'] );
		$this->assertSame( 'email_failure', $body['template']['name'] );
		$this->assertSame( 'de', $body['template']['language']['code'] );
		$this->assertSame( 'body', $body['template']['components'][0]['type'] );
		$this->assertSame( '+442079460958', json_decode( $this->requests[1]['args']['body'], true )['to'] );
	}

	public function test_send_uses_the_default_language() {
		$this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values( array( 'template_language' => '' ) ) );

		$body = json_decode( $this->requests[0]['args']['body'], true );
		$this->assertSame( 'en_US', $body['template']['language']['code'] );
	}

	public function test_the_variables_describe_the_failed_email() {
		update_option( 'blogname', 'Tom &amp; Jerry' );

		$this->channel->send(
			new Alert( Alert::TYPE_FAILURE, 'SMTP connect() failed.', array( 'a@example.org', 'b@example.org' ), 'Password reset', 3 ),
			$this->values()
		);

		$parameters = $this->sent_parameters();

		$this->assertSame(
			array( 'Tom & Jerry', 'SMTP connect() failed.', 'a@example.org, b@example.org', 'Password reset', '3' ),
			array_slice( $parameters, 0, 5 )
		);
		$this->assertStringContainsString( 'tab=log&status=failed', $parameters[5] );
		$this->assertCount( 6, $parameters );
	}

	public function test_the_variables_never_contain_line_breaks_tabs_or_runs_of_spaces() {
		$this->channel->send(
			new Alert( Alert::TYPE_FAILURE, "Line one\r\nLine two\tend", array(), "Spaced      out\n" ),
			$this->values()
		);

		$parameters = $this->sent_parameters();

		$this->assertSame( 'Line one Line two end', $parameters[1] );
		$this->assertSame( '-', $parameters[2] );
		$this->assertSame( 'Spaced out', $parameters[3] );
	}

	public function test_long_variables_are_shortened() {
		$this->channel->send(
			new Alert( Alert::TYPE_FAILURE, str_repeat( 'é', 2000 ), array_fill( 0, 100, 'a@example.org' ), str_repeat( 's', 2000 ) ),
			$this->values()
		);

		$parameters = $this->sent_parameters();

		$this->assertSame( str_repeat( 'é', 249 ) . '…', $parameters[1] );
		$this->assertSame( 150, mb_strlen( $parameters[2] ) );
		$this->assertSame( 150, mb_strlen( $parameters[3] ) );
	}

	public function test_a_test_alert_fills_every_variable() {
		$this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$parameters = $this->sent_parameters();

		$this->assertCount( 6, $parameters );
		$this->assertStringContainsString( 'Test alert from', $parameters[1] );
		$this->assertSame( '-', $parameters[5] );
		$this->assertNotContains( '', $parameters );
	}

	public function test_send_does_nothing_when_not_configured() {
		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values( array( 'access_token' => '' ) ) );

		$this->assertWPError( $result );
		$this->assertSame( array(), $this->requests );
	}

	public function test_send_explains_an_api_error_without_the_token() {
		$this->responses = array(
			$this->response(
				401,
				wp_json_encode(
					array(
						'error' => array(
							'message' => 'Invalid OAuth access token ' . self::TOKEN,
							'code'    => 190,
						),
					)
				)
			),
		);

		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertWPError( $result );
		$this->assertStringContainsString( 'HTTP 401', $result->get_error_message() );
		$this->assertStringContainsString( 'Invalid OAuth access token [redacted]', $result->get_error_message() );
		$this->assertStringNotContainsString( self::TOKEN, $result->get_error_message() );
	}

	public function test_send_removes_the_phone_number_id_from_an_error() {
		$this->responses = array( $this->response( 400, '{"error":{"message":"Unsupported post request on 106540352242922"}}' ) );

		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertWPError( $result );
		$this->assertStringContainsString( 'Unsupported post request on [redacted]', $result->get_error_message() );
		$this->assertStringNotContainsString( '106540352242922', $result->get_error_message() );
	}

	public function test_send_explains_a_rate_limit() {
		$this->responses = array(
			array_merge( $this->response( 429, '{}' ), array( 'headers' => array( 'retry-after' => '30' ) ) ),
		);

		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertWPError( $result );
		$this->assertStringContainsString( 'rate limiting', $result->get_error_message() );
		$this->assertStringContainsString( '30 seconds', $result->get_error_message() );
	}

	public function test_send_handles_a_response_that_is_not_json() {
		$this->responses = array( $this->response( 502, '<html>Bad Gateway</html>' ) );

		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertWPError( $result );
		$this->assertStringContainsString( 'HTTP 502', $result->get_error_message() );
		$this->assertStringNotContainsString( '<html>', $result->get_error_message() );
	}

	public function test_send_tries_every_number_and_reports_the_ones_that_failed() {
		$this->responses = array(
			$this->response( 400, '{"error":{"message":"(#131030) Recipient not in allowed list"}}' ),
			$this->response( 200, '{}' ),
		);

		$result = $this->channel->send(
			new Alert( Alert::TYPE_TEST ),
			$this->values( array( 'recipients' => '+15550100100, +442079460958' ) )
		);

		$this->assertCount( 2, $this->requests );
		$this->assertWPError( $result );
		$this->assertStringContainsString( '1 of 2', $result->get_error_message() );
		$this->assertTrue( $result->get_error_data()['partial'] );
		$this->assertStringContainsString( '+15550100100', $result->get_error_message() );
		$this->assertStringContainsString( '131030', $result->get_error_message() );
		$this->assertStringNotContainsString( '+442079460958', $result->get_error_message() );
	}

	public function test_send_reports_a_transport_error() {
		$this->responses = array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) );

		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertWPError( $result );
		$this->assertStringContainsString( 'cURL error 28', $result->get_error_message() );
		$this->assertFalse( $result->get_error_data()['partial'] );
	}
}
