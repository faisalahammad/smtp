<?php
/**
 * Tests for the Bounce_Handler class.
 *
 * @package smtp
 */

use WordPress\SMTP\Alerts\Alert_Dispatcher;
use WordPress\SMTP\Alerts\Alert_Settings;
use WordPress\SMTP\Bounce_Handler;
use WordPress\SMTP\Connections;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Log_Repository;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Settings;
use WordPress\SMTP\Test_Utils\Alerts\Fake_Channel;
use WordPress\SMTP\Test_Utils\Traits\With_Log_Table;

class Bounce_Handler_Tests extends WP_UnitTestCase {
	use With_Log_Table;

	/**
	 * @var Log_Repository
	 */
	private $repository;

	/**
	 * @var Credentials
	 */
	private $credentials;

	/**
	 * Arguments of the `smtp_email_bounced` action, one entry per call.
	 *
	 * @var array[]
	 */
	private $bounced = array();

	public function set_up() {
		global $wp_rest_server;

		parent::set_up();

		$this->create_log_table();

		$this->repository  = new Log_Repository();
		$this->credentials = new Credentials();
		$this->bounced     = array();

		update_option(
			Settings::OPTION,
			array( 'provider' => 'brevo' )
		);
		$this->credentials->set( 'brevo_api_key', 'xkeysib-secret' );
		$this->credentials->set( 'brevo_webhook_secret', 's3cret' );

		add_action( 'smtp_email_bounced', array( $this, 'record_bounce' ), 10, 2 );

		// The routes of the active plugin are registered on this server.
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
	}

	public function tear_down() {
		global $wp_rest_server;

		$wp_rest_server = null;

		parent::tear_down();
	}

	public function record_bounce( $event, $entry ) {
		$this->bounced[] = array( $event, $entry );
	}

	private function log_email( string $recipient = 'to@example.org', string $provider = 'brevo', string $connection_id = '', string $status = 'sent' ) {
		$this->repository->insert(
			array(
				'recipient'     => $recipient,
				'subject'       => 'Hello',
				'status'        => $status,
				'error'         => '',
				'provider'      => $provider,
				'connection_id' => $connection_id,
			)
		);
	}

	private function post( $body, ?string $authorization = 'Bearer s3cret', string $provider = 'brevo' ) {
		global $wp_rest_server;

		$request = new WP_REST_Request( 'POST', '/smtp/v1/events/' . $provider );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );

		if ( null !== $authorization ) {
			$request->set_header( 'authorization', $authorization );
		}

		return $wp_rest_server->dispatch( $request );
	}

	private function bounce_event( string $email = 'to@example.org', string $event = 'hard_bounce', string $reason = 'mailbox full' ): array {
		return array(
			'event'      => $event,
			'email'      => $email,
			'reason'     => $reason,
			'message-id' => '<1@example.org>',
		);
	}

	private function scheduled_alerts(): array {
		$events = array();

		foreach ( _get_cron_array() as $hooks ) {
			foreach ( $hooks[ Alert_Dispatcher::CRON_HOOK ] ?? array() as $event ) {
				$events[] = $event['args'];
			}
		}

		return $events;
	}

	public function test_a_request_without_the_secret_is_refused_and_changes_nothing() {
		$this->log_email();

		$response = $this->post( $this->bounce_event(), null );

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'sent', $this->get_logged_entries()[0]['status'] );
		$this->assertSame( array(), $this->bounced );
	}

	public function test_a_request_with_the_wrong_secret_is_refused() {
		$this->log_email();

		$this->assertSame( 401, $this->post( $this->bounce_event(), 'Bearer wrong' )->get_status() );
		$this->assertSame( 401, $this->post( $this->bounce_event(), 's3cret' )->get_status() );
		$this->assertSame( 'sent', $this->get_logged_entries()[0]['status'] );
	}

	public function test_a_request_is_refused_while_no_secret_is_saved() {
		$this->credentials->set( 'brevo_webhook_secret', '' );
		$this->log_email();

		$this->assertSame( 401, $this->post( $this->bounce_event(), 'Bearer ' )->get_status() );
		$this->assertSame( 'sent', $this->get_logged_entries()[0]['status'] );
	}

	public function test_a_provider_without_a_webhook_is_not_found() {
		$this->assertSame( 404, $this->post( $this->bounce_event(), 'Bearer s3cret', 'smtp' )->get_status() );
		$this->assertSame( 404, $this->post( $this->bounce_event(), 'Bearer s3cret', 'unknown' )->get_status() );
	}

	public function test_a_hard_bounce_marks_the_email_as_bounced() {
		$this->log_email();

		$response = $this->post( $this->bounce_event() );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'received' => 1,
				'matched'  => 1,
			),
			$response->get_data()
		);

		$entry = $this->get_logged_entries()[0];
		$this->assertSame( 'bounced', $entry['status'] );
		$this->assertSame( 'Bounced after delivery: mailbox full', $entry['error'] );
	}

	public function test_the_bounced_action_receives_the_event_and_the_entry() {
		$this->log_email();

		$this->post( $this->bounce_event() );

		$this->assertCount( 1, $this->bounced );
		$this->assertSame( 'bounce', $this->bounced[0][0]['type'] );
		$this->assertSame( 'to@example.org', $this->bounced[0][0]['recipient'] );
		$this->assertSame( 'mailbox full', $this->bounced[0][0]['reason'] );
		$this->assertSame( 'Hello', $this->bounced[0][1]['subject'] );
		$this->assertSame( 'sent', $this->bounced[0][1]['status'] );
	}

	public function test_a_bounce_alerts_the_channels() {
		$fake = new Fake_Channel();
		add_filter(
			'smtp_alert_channels',
			static function () use ( $fake ) {
				return array( $fake );
			}
		);
		update_option(
			Alert_Settings::OPTION,
			array(
				'channels' => array(
					'fake' => array(
						'enabled' => '1',
						'room'    => '#alerts',
					),
				),
			)
		);
		$this->credentials->set( 'alert_fake_token', 'secret-token' );
		$this->log_email();

		$this->post( $this->bounce_event() );

		$alerts = $this->scheduled_alerts();
		$this->assertCount( 1, $alerts );
		$this->assertSame( 'fake', $alerts[0][0] );
		$this->assertSame( 'Bounced after delivery: mailbox full', $alerts[0][1]['error'] );
		$this->assertSame( array( 'to@example.org' ), $alerts[0][1]['recipients'] );
		$this->assertSame( 'Hello', $alerts[0][1]['subject'] );
	}

	public function test_basic_authentication_with_the_secret_as_the_password_is_accepted() {
		$this->log_email();

		// A URL like https://user:s3cret@example.org/... is sent as Basic authentication.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Builds the header of the request.
		$response = $this->post( $this->bounce_event(), 'Basic ' . base64_encode( 'smtp:s3cret' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'bounced', $this->get_logged_entries()[0]['status'] );
	}

	public function test_a_spam_report_is_a_complaint() {
		$this->log_email();

		$this->post( $this->bounce_event( 'to@example.org', 'spam', '' ) );

		$this->assertSame( 'bounced', $this->get_logged_entries()[0]['status'] );
		$this->assertSame( 'The recipient marked the email as spam.', $this->get_logged_entries()[0]['error'] );
		$this->assertSame( 'complaint', $this->bounced[0][0]['type'] );
	}

	public function test_blocked_and_invalid_addresses_are_bounces() {
		$this->log_email( 'one@example.org' );
		$this->log_email( 'two@example.org' );

		$response = $this->post(
			array(
				$this->bounce_event( 'one@example.org', 'blocked', '' ),
				$this->bounce_event( 'two@example.org', 'invalid_email', '' ),
			)
		);

		$this->assertSame( 2, $response->get_data()['matched'] );
		$this->assertSame( 'Bounced after delivery.', $this->get_logged_entries()[0]['error'] );
		$this->assertSame( 'bounced', $this->get_logged_entries()[1]['status'] );
	}

	public function test_a_soft_bounce_and_other_events_are_ignored() {
		$this->log_email();

		$response = $this->post(
			array(
				$this->bounce_event( 'to@example.org', 'soft_bounce' ),
				$this->bounce_event( 'to@example.org', 'delivered' ),
				$this->bounce_event( 'to@example.org', 'opened' ),
			)
		);

		$this->assertSame(
			array(
				'received' => 0,
				'matched'  => 0,
			),
			$response->get_data()
		);
		$this->assertSame( 'sent', $this->get_logged_entries()[0]['status'] );
	}

	public function test_an_event_for_an_unknown_address_changes_nothing() {
		$this->log_email();

		$response = $this->post( $this->bounce_event( 'other@example.org' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'received' => 1,
				'matched'  => 0,
			),
			$response->get_data()
		);
		$this->assertSame( 'sent', $this->get_logged_entries()[0]['status'] );
		$this->assertSame( array(), $this->bounced );
		$this->assertSame( array(), $this->scheduled_alerts() );
	}

	public function test_only_the_newest_sent_email_of_the_address_is_marked() {
		$this->log_email();
		$this->log_email();

		$this->post( $this->bounce_event() );

		$entries = $this->get_logged_entries();
		$this->assertSame( 'sent', $entries[0]['status'] );
		$this->assertSame( 'bounced', $entries[1]['status'] );
	}

	public function test_a_second_event_for_the_same_email_matches_the_next_one() {
		$this->log_email();

		$this->post( $this->bounce_event() );
		$response = $this->post( $this->bounce_event() );

		$this->assertSame( 0, $response->get_data()['matched'] );
		$this->assertCount( 1, $this->bounced );
	}

	public function test_an_address_that_only_ends_the_same_is_not_matched() {
		$this->log_email( 'jbob@example.org' );

		$this->assertSame( 0, $this->post( $this->bounce_event( 'bob@example.org' ) )->get_data()['matched'] );
		$this->assertSame( 'sent', $this->get_logged_entries()[0]['status'] );
	}

	public function test_an_address_among_several_recipients_is_matched() {
		$this->log_email( 'first@example.org, Jane <to@example.org>, last@example.org' );

		$this->assertSame( 1, $this->post( $this->bounce_event() )->get_data()['matched'] );
		$this->assertSame( 'bounced', $this->get_logged_entries()[0]['status'] );
	}

	public function test_emails_of_another_provider_or_status_are_not_matched() {
		$this->log_email( 'to@example.org', 'sendlayer' );
		$this->log_email( 'to@example.org', 'brevo', '', 'failed' );

		$this->assertSame( 0, $this->post( $this->bounce_event() )->get_data()['matched'] );
		$this->assertSame( 'sent', $this->get_logged_entries()[0]['status'] );
		$this->assertSame( 'failed', $this->get_logged_entries()[1]['status'] );
	}

	public function test_an_email_older_than_the_window_is_not_matched() {
		$this->log_email();
		add_filter(
			'smtp_bounce_window',
			static function () {
				return -HOUR_IN_SECONDS;
			}
		);

		$this->assertSame( 0, $this->post( $this->bounce_event() )->get_data()['matched'] );
		$this->assertSame( 'sent', $this->get_logged_entries()[0]['status'] );
	}

	public function test_a_single_event_object_and_a_list_are_both_handled() {
		$this->log_email( 'one@example.org' );
		$this->log_email( 'two@example.org' );

		$this->assertSame( 1, $this->post( $this->bounce_event( 'one@example.org' ) )->get_data()['matched'] );
		$this->assertSame( 1, $this->post( array( $this->bounce_event( 'two@example.org' ) ) )->get_data()['matched'] );
	}

	public function test_a_body_that_is_not_json_is_accepted_with_nothing_to_do() {
		global $wp_rest_server;

		$request = new WP_REST_Request( 'POST', '/smtp/v1/events/brevo' );
		$request->set_header( 'authorization', 'Bearer s3cret' );
		$request->set_body( 'not json' );

		$response = $wp_rest_server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 0, $response->get_data()['received'] );
	}

	public function test_at_most_one_hundred_events_are_handled() {
		$events = array();
		for ( $i = 0; $i < Bounce_Handler::MAX_EVENTS + 20; $i++ ) {
			$events[] = $this->bounce_event( "user{$i}@example.org" );
		}

		$this->assertSame( Bounce_Handler::MAX_EVENTS, $this->post( $events )->get_data()['received'] );
	}

	public function test_an_extra_connection_is_matched_by_its_own_secret() {
		$registry    = new Provider_Registry();
		$connections = new Connections( $registry, $this->credentials, new Settings( $registry, $this->credentials ) );
		$connections->save(
			'sponsors',
			'Sponsors',
			array(
				'provider'             => 'brevo',
				'brevo_api_key'        => 'xkeysib-sponsors',
				'brevo_webhook_secret' => 'sponsors-secret',
			)
		);
		$this->log_email( 'to@example.org', 'brevo', '' );
		$this->log_email( 'to@example.org', 'brevo', 'sponsors' );

		// The default connection delivered the first email, the sponsors connection the second one.
		$this->assertSame( 1, $this->post( $this->bounce_event(), 'Bearer sponsors-secret' )->get_data()['matched'] );

		$entries = $this->get_logged_entries();
		$this->assertSame( 'sent', $entries[0]['status'] );
		$this->assertSame( 'bounced', $entries[1]['status'] );

		$this->assertSame( 1, $this->post( $this->bounce_event() )->get_data()['matched'] );
		$this->assertSame( 'bounced', $this->get_logged_entries()[0]['status'] );
	}

	public function test_the_url_points_to_the_route_of_the_provider() {
		$this->assertStringContainsString( '/smtp/v1/events/brevo', urldecode( Bounce_Handler::get_url( 'brevo' ) ) );
	}
}
