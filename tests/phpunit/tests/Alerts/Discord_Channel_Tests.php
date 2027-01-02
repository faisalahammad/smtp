<?php
/**
 * Tests for the Discord_Channel class.
 *
 * @package smtp
 */

use WordPress\SMTP\Alerts\Alert;
use WordPress\SMTP\Alerts\Alert_Settings;
use WordPress\SMTP\Alerts\Discord_Channel;

class Discord_Channel_Tests extends WP_UnitTestCase {

	// Dummy webhook, built in parts so secret scanners do not take it for a real one.
	const KEY = 'abcdefghij_KLMNOPQRST-uvwxyz012345';

	const ID = '123456789012345678';

	const URL = 'https://discord.com/api/webhooks/' . self::ID . '/' . self::KEY;

	/**
	 * @var Discord_Channel
	 */
	private $channel;

	/**
	 * @var array[]
	 */
	private $requests = array();

	/**
	 * Response of the next request.
	 *
	 * @var array|WP_Error
	 */
	private $response;

	public function set_up() {
		parent::set_up();

		$GLOBALS['wp_settings_errors'] = array();

		$this->channel  = new Discord_Channel();
		$this->requests = array();
		$this->response = $this->response( 204, '' );

		add_filter( 'pre_http_request', array( $this, 'intercept_request' ), 10, 3 );
	}

	public function intercept_request( $preempt, $args, $url ) {
		$this->requests[] = array(
			'url'  => $url,
			'args' => $args,
		);

		return $this->response;
	}

	private function response( int $code, string $body, array $headers = array() ): array {
		return array(
			'headers'  => $headers,
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	private function values( array $changes = array() ): array {
		return array_merge( array( 'webhook_url' => self::URL ), $changes );
	}

	private function sent_body(): array {
		return json_decode( $this->requests[0]['args']['body'], true );
	}

	private function utf16_length( string $text ): int {
		return strlen( mb_convert_encoding( $text, 'UTF-16LE', 'UTF-8' ) ) / 2;
	}

	public function test_the_webhook_url_is_the_only_field_and_a_secret() {
		$fields = $this->channel->get_fields();

		$this->assertSame( 'discord', $this->channel->get_id() );
		$this->assertSame( 'Discord', $this->channel->get_label() );
		$this->assertSame( array( 'webhook_url' ), array_keys( $fields ) );
		$this->assertSame( 'password', $fields['webhook_url']['type'] );
	}

	public function test_the_webhook_url_can_be_defined_by_a_constant() {
		$this->assertSame( 'SMTP_DISCORD_WEBHOOK_URL', $this->channel->get_fields()['webhook_url']['constant'] );
	}

	/**
	 * @dataProvider data_valid_urls
	 */
	public function test_sanitize_settings_keeps_a_valid_url( $url ) {
		$clean = $this->channel->sanitize_settings( array( 'webhook_url' => '  ' . $url . "\n" ) );

		$this->assertSame( array( 'webhook_url' => $url ), $clean );
		$this->assertSame( array(), get_settings_errors( Alert_Settings::OPTION ) );
		$this->assertTrue( $this->channel->is_configured( $clean ) );
	}

	public function data_valid_urls() {
		return array(
			'discord.com'    => array( self::URL ),
			'discordapp.com' => array( 'https://discordapp.com/api/webhooks/' . self::ID . '/' . self::KEY ),
			'with version'   => array( 'https://discord.com/api/v10/webhooks/' . self::ID . '/' . self::KEY ),
			'ptb client'     => array( 'https://ptb.discord.com/api/webhooks/' . self::ID . '/' . self::KEY ),
			'canary client'  => array( 'https://canary.discord.com/api/webhooks/' . self::ID . '/' . self::KEY ),
		);
	}

	/**
	 * @dataProvider data_invalid_urls
	 */
	public function test_sanitize_settings_rejects_an_invalid_url( $url ) {
		$clean = $this->channel->sanitize_settings( array( 'webhook_url' => $url ) );

		$this->assertSame( array( 'webhook_url' => '' ), $clean );
		$this->assertCount( 1, get_settings_errors( Alert_Settings::OPTION ) );
		$this->assertFalse( $this->channel->is_configured( array( 'webhook_url' => $url ) ) );
	}

	public function data_invalid_urls() {
		return array(
			'plain http'           => array( 'http://discord.com/api/webhooks/' . self::ID . '/' . self::KEY ),
			'other host'           => array( 'https://example.org/api/webhooks/' . self::ID . '/' . self::KEY ),
			'other subdomain'      => array( 'https://evil.discord.com/api/webhooks/' . self::ID . '/' . self::KEY ),
			'host as a prefix'     => array( 'https://discord.com.example.org/api/webhooks/' . self::ID . '/' . self::KEY ),
			'user info'            => array( 'https://discord.com@example.org/api/webhooks/' . self::ID . '/' . self::KEY ),
			'other path'           => array( 'https://discord.com/api/channels/' . self::ID . '/' . self::KEY ),
			'extra path'           => array( 'https://discord.com/api/webhooks/' . self::ID . '/' . self::KEY . '/slack' ),
			'query'                => array( self::URL . '?wait=true' ),
			'fragment'             => array( self::URL . '#x' ),
			'id that is no number' => array( 'https://discord.com/api/webhooks/abc/' . self::KEY ),
			'no token'             => array( 'https://discord.com/api/webhooks/' . self::ID ),
			'two URLs'             => array( self::URL . ' ' . self::URL ),
		);
	}

	public function test_empty_settings_are_not_an_error() {
		$this->assertSame( array( 'webhook_url' => '' ), $this->channel->sanitize_settings( array() ) );
		$this->assertSame( array(), get_settings_errors( Alert_Settings::OPTION ) );
		$this->assertFalse( $this->channel->is_configured( array() ) );
		$this->assertFalse( $this->channel->is_configured( $this->values( array( 'webhook_url' => '' ) ) ) );
	}

	public function test_send_posts_the_message_to_the_webhook() {
		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertTrue( $result );
		$this->assertCount( 1, $this->requests );

		$request = $this->requests[0];
		$this->assertSame( self::URL, $request['url'] );
		$this->assertSame( 'POST', $request['args']['method'] );
		$this->assertSame( 0, $request['args']['redirection'] );
		$this->assertTrue( $request['args']['reject_unsafe_urls'] );

		$this->assertSame( array( 'content', 'allowed_mentions', 'flags' ), array_keys( $this->sent_body() ) );
	}

	public function test_the_message_can_not_mention_anyone_or_show_link_previews() {
		$alert = new Alert( Alert::TYPE_FAILURE, '@everyone <@123456789> <@&987654321>', array( '@here@example.org' ), '@everyone', 1 );

		$this->channel->send( $alert, $this->values() );
		$body = $this->sent_body();

		$this->assertSame( array( 'parse' => array() ), $body['allowed_mentions'] );
		// SUPPRESS_EMBEDS.
		$this->assertSame( 4, $body['flags'] );
		// The text can not form a mention either.
		$this->assertStringContainsString( '**Error:** \@everyone \<\@123456789\> \<\@&987654321\>', $body['content'] );
	}

	public function test_send_does_nothing_when_not_configured() {
		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values( array( 'webhook_url' => '' ) ) );

		$this->assertSame( 'smtp_discord_not_configured', $result->get_error_code() );
		$this->assertSame( array(), $this->requests );
	}

	public function test_the_test_message_links_to_the_site() {
		update_option( 'blogname', 'My Site' );

		$this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertSame(
			'✅ Test alert from [My Site](<' . home_url( '/' ) . '>). Alerts about failed emails will be posted here.',
			$this->sent_body()['content']
		);
	}

	public function test_the_failure_message_escapes_every_value() {
		update_option( 'blogname', 'Tom *Co* [1]' );
		$alert = new Alert( Alert::TYPE_FAILURE, 'Rejected <one@example.org> @everyone', array( 'one@example.org', 'two@example.org' ), '<b>Sale</b> `x` ||y|| ~z~ _w_', 3 );

		$this->channel->send( $alert, $this->values() );

		$this->assertSame(
			implode(
				"\n",
				array(
					'⚠️ **An email failed to send on [Tom \*Co\* \[1\]](<' . home_url( '/' ) . '>)**',
					'**Error:** Rejected \<one\@example.org\> \@everyone',
					'**To:** one\@example.org, two\@example.org',
					'**Subject:** \<b\>Sale\</b\> \`x\` \|\|y\|\| \~z\~ \_w\_',
					'3 emails failed since the previous alert.',
					'[View failed emails](<' . esc_url_raw( admin_url( 'tools.php?page=smtp&tab=log&status=failed' ) ) . '>)',
				)
			),
			$this->sent_body()['content']
		);
	}

	public function test_a_long_message_fits_the_discord_limit() {
		update_option( 'blogname', str_repeat( 'n', 500 ) );
		// Each of these characters counts twice in UTF-16, the longest way to count them.
		$alert = new Alert( Alert::TYPE_FAILURE, str_repeat( '😀', 3000 ), array_fill( 0, 100, 'someone@example.org' ), str_repeat( '😀', 3000 ), 99 );

		$this->channel->send( $alert, $this->values() );
		$content = $this->sent_body()['content'];

		$this->assertLessThanOrEqual( 2000, $this->utf16_length( $content ) );
		$this->assertStringContainsString( '**Subject:** 😀', $content );
		$this->assertStringContainsString( '99 emails failed', $content );
		$this->assertStringContainsString( '[View failed emails]', $content );
	}

	public function test_a_long_message_fits_the_limit_when_every_character_is_escaped() {
		update_option( 'blogname', str_repeat( '*', 500 ) );
		// Escaping doubles each of these characters.
		$alert = new Alert( Alert::TYPE_FAILURE, str_repeat( '*', 3000 ), array_fill( 0, 100, '*@example.org' ), str_repeat( '*', 3000 ), 99 );

		$this->channel->send( $alert, $this->values() );
		$content = $this->sent_body()['content'];

		$this->assertLessThanOrEqual( 2000, $this->utf16_length( $content ) );
		$this->assertStringContainsString( '[View failed emails]', $content );
	}

	public function test_the_log_link_is_left_out_when_a_long_site_url_would_break_the_limit() {
		$long = static function () {
			return 'https://example.org/' . str_repeat( 'a', 700 );
		};
		// The URL constants of the test site can not be changed, so the filters do it.
		add_filter( 'home_url', $long );
		add_filter( 'admin_url', $long );
		update_option( 'blogname', str_repeat( 'n', 500 ) );
		$alert = new Alert( Alert::TYPE_FAILURE, str_repeat( 'e', 3000 ), array_fill( 0, 100, 'someone@example.org' ), str_repeat( 's', 3000 ), 99 );

		$this->channel->send( $alert, $this->values() );
		$content = $this->sent_body()['content'];

		$this->assertLessThanOrEqual( 2000, $this->utf16_length( $content ) );
		$this->assertStringContainsString( '99 emails failed', $content );
		$this->assertStringNotContainsString( 'View failed emails', $content );
	}

	public function test_the_utf16_length_fallback_matches_mbstring() {
		$method = new ReflectionMethod( Discord_Channel::class, 'length_without_mbstring' );
		$method->setAccessible( true );

		$texts = array(
			'',
			'hello',
			'José',
			'日本語',
			'😀',
			'a😀b',
			str_repeat( '😀', 100 ),
			"line\nbreak",
		);

		foreach ( $texts as $text ) {
			$this->assertSame( $this->utf16_length( $text ), $method->invoke( null, $text ) );
		}
	}

	public function test_the_utf16_length_fallback_counts_invalid_utf8_as_bytes() {
		$method = new ReflectionMethod( Discord_Channel::class, 'length_without_mbstring' );
		$method->setAccessible( true );

		$text = "bad \xC3\x28 bytes";

		$this->assertSame( strlen( $text ), $method->invoke( null, $text ) );
	}

	public function test_send_reports_the_error_of_discord() {
		$this->response = $this->response( 401, '{"message": "Invalid Webhook Token", "code": 50027}' );

		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertSame( 'smtp_discord_http_error', $result->get_error_code() );
		$this->assertSame( 'Discord returned HTTP 401: Invalid Webhook Token', $result->get_error_message() );
	}

	public function test_send_reports_the_rate_limit() {
		$this->response = $this->response( 429, '{"message": "You are being rate limited.", "retry_after": 1.5, "global": false}', array( 'retry-after' => '2' ) );

		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertSame( 'smtp_discord_rate_limited', $result->get_error_code() );
		$this->assertStringContainsString( '2 seconds', $result->get_error_message() );
	}

	/**
	 * @dataProvider data_errors_with_the_webhook
	 */
	public function test_send_never_shows_the_webhook_in_an_error( $text ) {
		$this->response = $this->response( 404, (string) wp_json_encode( array( 'message' => $text ) ) );

		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertStringContainsString( '[redacted]', $result->get_error_message() );
		$this->assertStringNotContainsString( self::KEY, $result->get_error_message() );
		$this->assertStringNotContainsString( self::ID, $result->get_error_message() );
	}

	/**
	 * @dataProvider data_errors_with_the_webhook
	 */
	public function test_send_never_shows_the_webhook_in_a_connection_error( $text ) {
		$this->response = new WP_Error( 'http_request_failed', $text );

		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertStringNotContainsString( self::KEY, $result->get_error_message() );
		$this->assertStringNotContainsString( self::ID, $result->get_error_message() );
	}

	public function data_errors_with_the_webhook() {
		return array(
			'token'       => array( 'Unknown token ' . self::KEY ),
			'URL'         => array( 'Could not reach ' . self::URL ),
			'encoded URL' => array( 'Not found: /api/webhooks/' . rawurlencode( self::ID . '/' . self::KEY ) ),
		);
	}
}
