<?php
/**
 * Tests for the Alert_Dispatcher class.
 *
 * @package smtp
 */

use WordPress\SMTP\Alerts\Alert;
use WordPress\SMTP\Alerts\Alert_Channel_Registry;
use WordPress\SMTP\Alerts\Alert_Dispatcher;
use WordPress\SMTP\Alerts\Alert_Settings;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Test_Utils\Alerts\Fake_Channel;

class Alert_Dispatcher_Tests extends WP_UnitTestCase {

	/**
	 * @var Alert_Dispatcher
	 */
	private $dispatcher;

	/**
	 * @var Fake_Channel
	 */
	private $fake;

	public function set_up() {
		parent::set_up();

		$this->fake = new Fake_Channel();
		add_filter(
			'smtp_alert_channels',
			function () {
				return array( $this->fake );
			}
		);

		$this->dispatcher = new Alert_Dispatcher( new Alert_Settings( new Alert_Channel_Registry(), new Credentials() ) );

		// The dispatcher of the active plugin would also react to the failures triggered here.
		remove_all_actions( 'wp_mail_failed', 20 );
		remove_all_actions( Alert_Dispatcher::CRON_HOOK );
	}

	private function enable( bool $selected = true, bool $configured = true ) {
		update_option(
			Alert_Settings::OPTION,
			array(
				'channels' => array(
					'fake' => array(
						'enabled' => $selected ? '1' : '0',
						'room'    => '#alerts',
					),
				),
			)
		);

		if ( $configured ) {
			( new Credentials() )->set( 'alert_fake_token', 'secret-token' );
		}
	}

	private function mail_error( string $message = 'SMTP connect() failed.' ): WP_Error {
		return new WP_Error(
			'wp_mail_failed',
			$message,
			array(
				'to'      => array( 'a@example.org' ),
				'subject' => 'Hello',
			)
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

	private function run_scheduled_alerts() {
		$events = $this->scheduled_alerts();
		wp_unschedule_hook( Alert_Dispatcher::CRON_HOOK );

		foreach ( $events as $args ) {
			$this->dispatcher->deliver( ...$args );
		}
	}

	public function test_add_hooks_listens_to_failures_after_the_logger() {
		$this->dispatcher->add_hooks();

		$this->assertSame( 20, has_action( 'wp_mail_failed', array( $this->dispatcher, 'handle_failure' ) ) );
	}

	public function test_add_hooks_delivers_the_scheduled_alerts() {
		$this->dispatcher->add_hooks();

		$this->assertSame( 10, has_action( Alert_Dispatcher::CRON_HOOK, array( $this->dispatcher, 'deliver' ) ) );
	}

	public function test_a_failure_is_scheduled_instead_of_sent_during_the_request() {
		$this->enable();

		$this->dispatcher->handle_failure( $this->mail_error() );

		$this->assertSame( array(), $this->fake->sent );
		$this->assertCount( 1, $this->scheduled_alerts() );
		$this->assertLessThanOrEqual( time(), wp_next_scheduled( Alert_Dispatcher::CRON_HOOK, $this->scheduled_alerts()[0] ) );
		$this->assertGreaterThan( 0, $this->dispatcher->get_state( 'fake' )['last_sent'] );
	}

	public function test_the_scheduled_event_does_not_store_channel_secrets() {
		$this->enable();

		$this->dispatcher->handle_failure( $this->mail_error() );

		$this->assertStringNotContainsString( 'secret-token', wp_json_encode( _get_cron_array() ) );
	}

	public function test_a_scheduled_alert_is_delivered_by_the_cron_hook() {
		$this->enable();
		$this->dispatcher->add_hooks();
		$this->dispatcher->handle_failure( $this->mail_error() );

		do_action_ref_array( Alert_Dispatcher::CRON_HOOK, $this->scheduled_alerts()[0] );

		$this->assertCount( 1, $this->fake->sent );
	}

	public function test_a_failure_is_sent_to_the_active_channel() {
		$this->enable();

		$this->dispatcher->handle_failure( $this->mail_error() );
		$this->run_scheduled_alerts();

		$this->assertCount( 1, $this->fake->sent );

		$alert = $this->fake->sent[0]['alert'];
		$this->assertSame( Alert::TYPE_FAILURE, $alert->get_type() );
		$this->assertSame( 'SMTP connect() failed.', $alert->get_error() );
		$this->assertSame( array( 'a@example.org' ), $alert->get_recipients() );
		$this->assertSame( 'Hello', $alert->get_subject() );
		$this->assertSame( 1, $alert->get_failures() );
		$this->assertSame(
			array(
				'room'  => '#alerts',
				'token' => 'secret-token',
			),
			$this->fake->sent[0]['values']
		);
	}

	public function test_a_real_wp_mail_failure_triggers_an_alert() {
		$this->enable();
		$this->dispatcher->add_hooks();

		wp_mail( 'not-an-email', 'Hello', 'Body' );
		$this->run_scheduled_alerts();

		$this->assertCount( 1, $this->fake->sent );
	}

	public function test_nothing_is_sent_when_alerts_are_disabled() {
		$this->enable( false );

		$this->dispatcher->handle_failure( $this->mail_error() );

		$this->assertSame( array(), $this->fake->sent );
		$this->assertSame( array(), $this->scheduled_alerts() );
	}

	public function test_nothing_is_sent_to_an_unconfigured_channel() {
		$this->enable( true, false );

		$this->dispatcher->handle_failure( $this->mail_error() );

		$this->assertSame( array(), $this->fake->sent );
		$this->assertSame( array(), $this->scheduled_alerts() );
	}

	public function test_the_alert_can_be_skipped_with_a_filter() {
		$this->enable();
		add_filter( 'smtp_alert_enabled', '__return_false' );

		$this->dispatcher->handle_failure( $this->mail_error() );

		$this->assertSame( array(), $this->fake->sent );
		$this->assertSame( array(), $this->scheduled_alerts() );
	}

	public function test_non_errors_are_ignored() {
		$this->enable();

		$this->dispatcher->handle_failure( 'not an error' );

		$this->assertSame( array(), $this->fake->sent );
		$this->assertSame( array(), $this->scheduled_alerts() );
	}

	public function test_failures_within_the_throttle_window_are_counted_in_the_next_alert() {
		$this->enable();

		$this->dispatcher->handle_failure( $this->mail_error( 'First' ) );
		$this->dispatcher->handle_failure( $this->mail_error( 'Second' ) );
		$this->dispatcher->handle_failure( $this->mail_error( 'Third' ) );
		$this->run_scheduled_alerts();

		$this->assertCount( 1, $this->fake->sent );
		$this->assertSame( 2, $this->dispatcher->get_state( 'fake' )['suppressed'] );

		// Move the last alert out of the throttle window.
		update_option(
			Alert_Dispatcher::STATE_OPTION,
			array( 'fake' => array_merge( $this->dispatcher->get_state( 'fake' ), array( 'last_sent' => time() - Alert_Dispatcher::DEFAULT_THROTTLE - 1 ) ) )
		);

		$this->dispatcher->handle_failure( $this->mail_error( 'Fourth' ) );
		$this->run_scheduled_alerts();

		$this->assertCount( 2, $this->fake->sent );
		$this->assertSame( 'Fourth', $this->fake->sent[1]['alert']->get_error() );
		$this->assertSame( 3, $this->fake->sent[1]['alert']->get_failures() );
		$this->assertSame( 0, $this->dispatcher->get_state( 'fake' )['suppressed'] );
	}

	public function test_the_alert_is_marked_as_sent_before_the_channel_delivers_it() {
		global $wpdb;

		$this->enable();

		$saved_before = null;
		// Another request reads the state while the channel waits for Slack, and counts its own failure.
		$this->fake->on_send = static function () use ( $wpdb, &$saved_before ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$stored       = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Alert_Dispatcher::STATE_OPTION ) ) );
			$saved_before = $stored['fake']['last_sent'] ?? 0;

			$stored['fake']['suppressed'] = 1;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $stored ) ), array( 'option_name' => Alert_Dispatcher::STATE_OPTION ) );
		};

		$this->dispatcher->handle_failure( $this->mail_error() );
		$this->run_scheduled_alerts();

		$this->assertGreaterThan( 0, $saved_before );
		$this->assertSame( 1, $this->dispatcher->get_state( 'fake' )['suppressed'] );
	}

	public function test_the_throttle_can_be_disabled_with_a_filter() {
		$this->enable();
		add_filter( 'smtp_alert_throttle', '__return_zero' );

		$this->dispatcher->handle_failure( $this->mail_error() );
		$this->dispatcher->handle_failure( $this->mail_error() );
		$this->run_scheduled_alerts();

		$this->assertCount( 2, $this->fake->sent );
	}

	public function test_a_failed_channel_still_throttles_the_next_failure() {
		$this->enable();

		$this->fake->result = new WP_Error( 'down', 'Twilio did not accept one message.' );
		$this->dispatcher->handle_failure( $this->mail_error() );
		$this->dispatcher->handle_failure( $this->mail_error() );
		$this->run_scheduled_alerts();

		$this->assertCount( 1, $this->fake->sent );
		$this->assertSame( 1, $this->dispatcher->get_state( 'fake' )['suppressed'] );
	}

	public function test_a_delivery_error_is_recorded_and_cleared_by_the_next_success() {
		$this->enable();
		add_filter( 'smtp_alert_throttle', '__return_zero' );

		$this->fake->result = new WP_Error( 'down', 'Slack is down' );
		$this->dispatcher->handle_failure( $this->mail_error() );
		$this->run_scheduled_alerts();

		$state = $this->dispatcher->get_state( 'fake' );
		$this->assertSame( 'Slack is down', $state['last_error'] );
		$this->assertGreaterThan( 0, $state['last_error_time'] );

		$this->fake->result = true;
		$this->dispatcher->handle_failure( $this->mail_error() );
		$this->run_scheduled_alerts();

		$this->assertSame( '', $this->dispatcher->get_state( 'fake' )['last_error'] );
	}

	public function test_a_failure_while_dispatching_does_not_trigger_another_alert() {
		$this->enable();
		add_filter( 'smtp_alert_throttle', '__return_zero' );
		$this->dispatcher->add_hooks();

		// A channel that ends up calling wp_mail() would otherwise loop.
		$this->fake->on_send = static function () {
			wp_mail( 'not-an-email', 'Nested', 'Body' );
		};

		$this->dispatcher->handle_failure( $this->mail_error() );
		$this->run_scheduled_alerts();

		$this->assertCount( 1, $this->fake->sent );
		$this->assertSame( array(), $this->scheduled_alerts() );
	}

	public function test_a_scheduled_alert_is_dropped_when_the_channel_is_turned_off() {
		$this->enable();
		$this->dispatcher->handle_failure( $this->mail_error() );

		$this->enable( false );
		$this->run_scheduled_alerts();

		$this->assertSame( array(), $this->fake->sent );
	}

	public function test_an_event_with_missing_data_is_still_delivered() {
		$this->enable();

		$this->dispatcher->deliver( 'fake', array() );

		$this->assertCount( 1, $this->fake->sent );
	}

	public function test_failures_counted_while_an_alert_is_delivered_are_kept() {
		$this->enable();

		// Another request fails while the channel waits for its service.
		$this->fake->on_send = function () {
			$this->dispatcher->handle_failure( $this->mail_error() );

			$state                       = get_option( Alert_Dispatcher::STATE_OPTION );
			$state['fake']['suppressed'] = 2;
			update_option( Alert_Dispatcher::STATE_OPTION, $state );
		};

		$this->dispatcher->handle_failure( $this->mail_error() );
		$this->run_scheduled_alerts();

		$this->assertSame( 2, $this->dispatcher->get_state( 'fake' )['suppressed'] );
	}

	public function test_the_alert_is_sent_right_away_when_background_sending_is_turned_off() {
		$this->enable();
		add_filter( 'smtp_alert_background', '__return_false' );

		$this->dispatcher->handle_failure( $this->mail_error() );

		$this->assertCount( 1, $this->fake->sent );
		$this->assertSame( array(), $this->scheduled_alerts() );
	}

	public function test_the_alert_is_sent_right_away_when_it_cannot_be_scheduled() {
		$this->enable();
		add_filter( 'pre_schedule_event', '__return_false' );

		$this->dispatcher->handle_failure( $this->mail_error() );

		$this->assertCount( 1, $this->fake->sent );
	}

	public function test_get_state_defaults() {
		$this->assertSame(
			array(
				'last_sent'       => 0,
				'suppressed'      => 0,
				'last_error'      => '',
				'last_error_time' => 0,
			),
			$this->dispatcher->get_state( 'fake' )
		);
	}

	public function test_send_test_sends_a_test_alert_even_when_disabled() {
		$this->enable( false );

		$this->assertTrue( $this->dispatcher->send_test( $this->fake ) );
		$this->assertCount( 1, $this->fake->sent );
		$this->assertSame( Alert::TYPE_TEST, $this->fake->sent[0]['alert']->get_type() );
	}

	public function test_send_test_requires_a_configured_channel() {
		$this->enable( true, false );

		$this->assertWPError( $this->dispatcher->send_test( $this->fake ) );
		$this->assertSame( array(), $this->fake->sent );
	}

	private function enable_two_channels(): Fake_Channel {
		$other = new Fake_Channel( 'other' );
		add_filter(
			'smtp_alert_channels',
			function ( $channels ) use ( $other ) {
				$channels[] = $other;
				return $channels;
			}
		);

		update_option(
			Alert_Settings::OPTION,
			array(
				'channels' => array(
					'fake'  => array( 'enabled' => '1' ),
					'other' => array( 'enabled' => '1' ),
				),
			)
		);
		( new Credentials() )->set( 'alert_fake_token', 'secret-token' );
		( new Credentials() )->set( 'alert_other_token', 'other-token' );

		return $other;
	}

	public function test_a_failure_is_sent_to_every_active_channel() {
		$other = $this->enable_two_channels();

		$this->dispatcher->handle_failure( $this->mail_error() );
		$this->assertCount( 2, $this->scheduled_alerts() );
		$this->run_scheduled_alerts();

		$this->assertCount( 1, $this->fake->sent );
		$this->assertCount( 1, $other->sent );
		$this->assertSame( 'other-token', $other->sent[0]['values']['token'] );
	}

	public function test_a_channel_that_fails_does_not_block_the_others() {
		$other = $this->enable_two_channels();

		$this->fake->result = new WP_Error( 'down', 'Slack is down' );
		$this->dispatcher->handle_failure( $this->mail_error() );
		$this->run_scheduled_alerts();

		$this->assertCount( 1, $other->sent );
		$this->assertSame( 'Slack is down', $this->dispatcher->get_state( 'fake' )['last_error'] );
		$this->assertSame( '', $this->dispatcher->get_state( 'other' )['last_error'] );
	}

	public function test_channels_are_throttled_separately() {
		$other = $this->enable_two_channels();
		update_option(
			Alert_Dispatcher::STATE_OPTION,
			array( 'fake' => array_merge( $this->dispatcher->get_state( 'fake' ), array( 'last_sent' => time() ) ) )
		);

		$this->dispatcher->handle_failure( $this->mail_error() );
		$this->run_scheduled_alerts();

		$this->assertCount( 0, $this->fake->sent );
		$this->assertCount( 1, $other->sent );
	}

	public function test_a_channel_switched_off_gets_no_alert_while_another_is_on() {
		$other = $this->enable_two_channels();
		update_option(
			Alert_Settings::OPTION,
			array(
				'channels' => array(
					'fake'  => array( 'enabled' => '0' ),
					'other' => array( 'enabled' => '1' ),
				),
			)
		);

		$this->dispatcher->handle_failure( $this->mail_error() );
		$this->run_scheduled_alerts();

		$this->assertCount( 0, $this->fake->sent );
		$this->assertCount( 1, $other->sent );
	}

	public function test_a_bounce_is_scheduled_like_a_failure() {
		$this->enable();

		$this->dispatcher->handle_bounce( 'Bounced after delivery: mailbox full', array( 'a@example.org' ), 'Hello' );
		$this->run_scheduled_alerts();

		$this->assertCount( 1, $this->fake->sent );
		$alert = $this->fake->sent[0]['alert'];
		$this->assertSame( Alert::TYPE_FAILURE, $alert->get_type() );
		$this->assertSame( 'Bounced after delivery: mailbox full', $alert->get_error() );
		$this->assertSame( array( 'a@example.org' ), $alert->get_recipients() );
		$this->assertSame( 'Hello', $alert->get_subject() );
	}

	public function test_a_bounce_is_throttled_with_the_failures() {
		$this->enable();

		$this->dispatcher->handle_failure( $this->mail_error() );
		$this->dispatcher->handle_bounce( 'Bounced after delivery.', array( 'a@example.org' ), 'Hello' );

		$this->assertCount( 1, $this->scheduled_alerts() );
		$this->assertSame( 1, $this->dispatcher->get_state( 'fake' )['suppressed'] );
	}

	public function test_a_bounce_can_be_skipped_with_the_enabled_filter() {
		$this->enable();
		add_filter( 'smtp_alert_enabled', '__return_false' );

		$this->dispatcher->handle_bounce( 'Bounced after delivery.', array( 'a@example.org' ), 'Hello' );

		$this->assertSame( array(), $this->scheduled_alerts() );
	}

	public function test_a_bounce_sends_nothing_without_an_active_channel() {
		$this->enable( false );

		$this->dispatcher->handle_bounce( 'Bounced after delivery.', array( 'a@example.org' ), 'Hello' );

		$this->assertSame( array(), $this->scheduled_alerts() );
	}
}
