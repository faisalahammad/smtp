<?php
/**
 * Tests for the Twilio_Channel class.
 *
 * @package smtp
 */

use WordPress\SMTP\Alerts\Alert;
use WordPress\SMTP\Alerts\Alert_Settings;
use WordPress\SMTP\Alerts\Twilio_Channel;

class Twilio_Channel_Tests extends WP_UnitTestCase {

	// Dummy IDs, built in two parts so secret scanners do not take them for real ones.
	const HEX = '0123456789abcdef0123456789abcdef';

	const ACCOUNT = 'AC' . self::HEX;

	const API_KEY = 'SK' . self::HEX;

	const SERVICE = 'MG' . self::HEX;

	const SECRET = 'fedcba9876543210fedcba9876543210';

	/**
	 * @var Twilio_Channel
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

		$this->channel   = new Twilio_Channel();
		$this->requests  = array();
		$this->responses = array( $this->response( 201 ) );

		add_filter( 'pre_http_request', array( $this, 'intercept_request' ), 10, 3 );
	}

	public function intercept_request( $preempt, $args, $url ) {
		$this->requests[] = array(
			'url'  => $url,
			'args' => $args,
		);

		return count( $this->responses ) > 1 ? array_shift( $this->responses ) : $this->responses[0];
	}

	private function response( int $code, string $body = '{}' ): array {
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
				'account_sid' => self::ACCOUNT,
				'api_key_sid' => '',
				'secret'      => self::SECRET,
				'from'        => '+15550000000',
				'to'          => '+15551111111',
			),
			$changes
		);
	}

	private function failure_alert(): Alert {
		return new Alert( Alert::TYPE_FAILURE, "SMTP connect() failed.\r\nTry again.", array( 'one@example.org', 'two@example.org' ), 'Order received', 3 );
	}

	public function test_the_secret_is_the_only_secret_field() {
		$fields = $this->channel->get_fields();

		$this->assertSame( 'twilio', $this->channel->get_id() );
		$this->assertSame( array( 'account_sid', 'api_key_sid', 'secret', 'from', 'to' ), array_keys( $fields ) );
		$this->assertSame( array( 'secret' ), array_keys( wp_list_filter( $fields, array( 'type' => 'password' ) ) ) );
		$this->assertSame( 'SMTP_TWILIO_SECRET', $fields['secret']['constant'] );
	}

	public function test_sanitize_settings_keeps_valid_values_and_formats_numbers() {
		$clean = $this->channel->sanitize_settings(
			$this->values(
				array(
					'account_sid' => '  ' . self::ACCOUNT . ' ',
					'api_key_sid' => self::API_KEY,
					'from'        => '+1 (555) 000-0000',
					'to'          => '+1 555.111.1111; +44 20 7946 0000, +15551111111',
				)
			)
		);

		$this->assertSame(
			$this->values(
				array(
					'api_key_sid' => self::API_KEY,
					'to'          => '+15551111111, +442079460000',
				)
			),
			$clean
		);
		$this->assertSame( array(), get_settings_errors( Alert_Settings::OPTION ) );
	}

	public function test_sanitize_settings_accepts_a_messaging_service_as_sender() {
		$clean = $this->channel->sanitize_settings( $this->values( array( 'from' => self::SERVICE ) ) );

		$this->assertSame( self::SERVICE, $clean['from'] );
		$this->assertSame( array(), get_settings_errors( Alert_Settings::OPTION ) );
	}

	/**
	 * @dataProvider data_mistyped_api_key_sids
	 */
	public function test_a_mistyped_api_key_sid_turns_the_channel_off_instead_of_using_the_auth_token( $value ) {
		$clean = $this->channel->sanitize_settings( $this->values( array( 'api_key_sid' => $value ) ) );

		$this->assertSame( 'invalid', $clean['api_key_sid'] );
		$this->assertCount( 1, get_settings_errors( Alert_Settings::OPTION ) );
		$this->assertFalse( $this->channel->is_configured( $clean ) );
	}

	public function data_mistyped_api_key_sids() {
		return array(
			'too short'        => array( 'SK123' ),
			'only a tag'       => array( '<' . self::API_KEY . '>' ),
			'wrapped in a tag' => array( '<b>' . self::API_KEY . '</b>' ),
		);
	}

	/**
	 * @dataProvider data_invalid_values
	 */
	public function test_sanitize_settings_rejects_an_invalid_value( $key, $value ) {
		$clean = $this->channel->sanitize_settings( $this->values( array( $key => $value ) ) );

		$this->assertSame( '', $clean[ $key ] );
		$this->assertCount( 1, get_settings_errors( Alert_Settings::OPTION ) );
	}

	public function data_invalid_values() {
		return array(
			'short account SID'   => array( 'account_sid', 'AC123' ),
			'account SID in path' => array( 'account_sid', self::ACCOUNT . '/Calls' ),
			'API key as account'  => array( 'account_sid', self::API_KEY ),
			'secret with a space' => array( 'secret', 'two words' ),
			'sender without plus' => array( 'from', '15550000000' ),
			'sender name'         => array( 'from', 'My Site' ),
			'recipient'           => array( 'to', '0555 111 1111' ),
			'local zero'          => array( 'to', '+44 (0) 20 7946 0000' ),
			'spaced local zero'   => array( 'to', '+44 ( 0 ) 20 7946 0000' ),
		);
	}

	public function test_sanitize_settings_keeps_only_the_first_three_recipients() {
		$numbers = array( '+15550000001', '+15550000002', '+15550000003', '+15550000004' );

		$clean = $this->channel->sanitize_settings( $this->values( array( 'to' => implode( "\n", $numbers ) ) ) );

		$this->assertSame( implode( ', ', array_slice( $numbers, 0, 3 ) ), $clean['to'] );
		$this->assertCount( 1, get_settings_errors( Alert_Settings::OPTION ) );
	}

	public function test_empty_settings_are_not_an_error() {
		$this->assertSame(
			array_fill_keys( array( 'account_sid', 'api_key_sid', 'secret', 'from', 'to' ), '' ),
			$this->channel->sanitize_settings( array() )
		);
		$this->assertSame( array(), get_settings_errors( Alert_Settings::OPTION ) );
	}

	public function test_is_configured_with_a_number_or_a_messaging_service() {
		$this->assertTrue( $this->channel->is_configured( $this->values() ) );
		$this->assertTrue( $this->channel->is_configured( $this->values( array( 'from' => self::SERVICE ) ) ) );
		$this->assertTrue( $this->channel->is_configured( $this->values( array( 'api_key_sid' => self::API_KEY ) ) ) );
	}

	/**
	 * @dataProvider data_incomplete_values
	 */
	public function test_is_not_configured_with_a_missing_or_invalid_value( $key, $value ) {
		$this->assertFalse( $this->channel->is_configured( $this->values( array( $key => $value ) ) ) );
	}

	public function data_incomplete_values() {
		return array(
			'no account'    => array( 'account_sid', '' ),
			'no secret'     => array( 'secret', '' ),
			'no sender'     => array( 'from', '' ),
			'no recipient'  => array( 'to', '' ),
			'bad API key'   => array( 'api_key_sid', 'SK1' ),
			'bad recipient' => array( 'to', '+15551111111, nobody' ),
			'too many'      => array( 'to', '+15550000001,+15550000002,+15550000003,+15550000004,+15550000005,+15550000006' ),
		);
	}

	public function test_send_posts_a_form_to_twilio() {
		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertTrue( $result );
		$this->assertCount( 1, $this->requests );

		$request = $this->requests[0];
		$this->assertSame( 'https://api.twilio.com/2010-04-01/Accounts/' . self::ACCOUNT . '/Messages.json', $request['url'] );
		$this->assertSame( 'POST', $request['args']['method'] );
		$this->assertSame( 0, $request['args']['redirection'] );
		$this->assertTrue( $request['args']['reject_unsafe_urls'] );
		$this->assertSame( 'Basic ' . base64_encode( self::ACCOUNT . ':' . self::SECRET ), $request['args']['headers']['Authorization'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$this->assertSame( array( 'To', 'From', 'Body' ), array_keys( $request['args']['body'] ) );
		$this->assertSame( '+15551111111', $request['args']['body']['To'] );
		$this->assertSame( '+15550000000', $request['args']['body']['From'] );
		$this->assertStringContainsString( 'Test alert from', $request['args']['body']['Body'] );
	}

	public function test_send_signs_in_with_the_api_key_when_set() {
		$this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values( array( 'api_key_sid' => self::API_KEY ) ) );

		$this->assertSame( 'Basic ' . base64_encode( self::API_KEY . ':' . self::SECRET ), $this->requests[0]['args']['headers']['Authorization'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$this->assertStringContainsString( '/Accounts/' . self::ACCOUNT . '/', $this->requests[0]['url'] );
	}

	public function test_send_uses_the_messaging_service() {
		$this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values( array( 'from' => self::SERVICE ) ) );

		$body = $this->requests[0]['args']['body'];
		$this->assertSame( self::SERVICE, $body['MessagingServiceSid'] );
		$this->assertArrayNotHasKey( 'From', $body );
	}

	public function test_send_reports_the_failed_numbers_and_still_sends_the_others() {
		$this->responses = array(
			$this->response( 201 ),
			$this->response( 400, '{"code":21211,"message":"Invalid To number"}' ),
		);

		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values( array( 'to' => '+15551111111, +15552222222' ) ) );

		$this->assertCount( 2, $this->requests );
		$this->assertSame( 'smtp_twilio_send_failed', $result->get_error_code() );
		$this->assertStringContainsString( '1 of 2', $result->get_error_message() );
		$this->assertTrue( $result->get_error_data()['partial'] );
		$this->assertStringContainsString( '+15552222222: Twilio SMS returned HTTP 400: Invalid To number', $result->get_error_message() );
		$this->assertStringNotContainsString( '+15551111111', $result->get_error_message() );
	}

	public function test_send_never_shows_the_secret_in_an_error() {
		$this->responses = array( $this->response( 401, '{"message":"Bad secret ' . self::SECRET . '"}' ) );

		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertStringContainsString( 'Bad secret [redacted]', $result->get_error_message() );
		$this->assertFalse( $result->get_error_data()['partial'] );
		$this->assertStringNotContainsString( self::SECRET, $result->get_error_message() );
	}

	public function test_send_removes_the_secret_before_a_long_error_is_cut() {
		$this->responses = array( $this->response( 401, '{"message":"' . str_repeat( 'x', 180 ) . ' ' . self::SECRET . '"}' ) );

		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertStringNotContainsString( substr( self::SECRET, 0, 10 ), $result->get_error_message() );
	}

	public function test_send_does_nothing_when_not_configured() {
		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values( array( 'secret' => '' ) ) );

		$this->assertSame( 'smtp_twilio_not_configured', $result->get_error_code() );
		$this->assertSame( array(), $this->requests );
	}

	public function test_the_message_describes_the_failure_in_plain_text() {
		update_option( 'blogname', 'Tom &amp; Co' );

		$this->channel->send( $this->failure_alert(), $this->values() );

		$this->assertSame(
			implode(
				"\n",
				array(
					'An email failed to send on Tom & Co',
					'Error: SMTP connect() failed. Try again.',
					'To: one@example.org, two@example.org',
					'Subject: Order received',
					'3 emails failed since the previous alert.',
				)
			),
			$this->requests[0]['args']['body']['Body']
		);
	}

	public function test_a_long_message_is_cut_without_losing_the_subject() {
		update_option( 'blogname', str_repeat( 'n', 100 ) );
		$alert = new Alert( Alert::TYPE_FAILURE, str_repeat( 'e', 600 ), array( str_repeat( 'r', 200 ) . '@example.org' ), str_repeat( 's', 200 ), 99 );

		$this->channel->send( $alert, $this->values() );
		$body = $this->requests[0]['args']['body']['Body'];

		$this->assertLessThanOrEqual( Twilio_Channel::MAX_LENGTH, mb_strlen( $body ) );
		$this->assertStringContainsString( 'Subject: sss', $body );
		$this->assertStringContainsString( '99 emails failed', $body );
		// The one-character ellipsis is not in the SMS alphabet and would double the number of segments.
		$this->assertStringContainsString( 'eee...', $body );
		$this->assertStringNotContainsString( '…', $body );
	}

	public function test_the_whole_message_is_cut_at_the_limit() {
		add_filter(
			'ngettext',
			static function ( $translation, $single, $plural, $number, $domain ) {
				return 'smtp' === $domain ? str_repeat( 'long ', 100 ) : $translation;
			},
			10,
			5
		);

		$this->channel->send( $this->failure_alert(), $this->values() );
		$body = $this->requests[0]['args']['body']['Body'];

		$this->assertSame( Twilio_Channel::MAX_LENGTH, mb_strlen( $body ) );
		$this->assertStringEndsWith( '...', $body );
	}
}
