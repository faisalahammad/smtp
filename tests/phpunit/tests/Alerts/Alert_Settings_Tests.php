<?php
/**
 * Tests for the Alert_Settings class.
 *
 * @package smtp
 */

use WordPress\SMTP\Alerts\Alert_Channel_Registry;
use WordPress\SMTP\Alerts\Alert_Settings;
use WordPress\SMTP\Alerts\Slack_Channel;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Test_Utils\Alerts\Fake_Channel;

class Alert_Settings_Tests extends WP_UnitTestCase {

	/**
	 * @var Alert_Settings
	 */
	private $settings;

	/**
	 * @var Credentials
	 */
	private $credentials;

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

		$this->credentials = new Credentials();
		$this->settings    = new Alert_Settings( new Alert_Channel_Registry(), $this->credentials );
	}

	private function locked_channel( array $constants ): Fake_Channel {
		foreach ( $constants as $constant => $value ) {
			defined( $constant ) || define( $constant, $value );
		}

		$names      = array_keys( $constants );
		$this->fake = new Fake_Channel(
			'fake',
			array(
				'room'  => $names[0],
				'token' => $names[1],
			)
		);

		return $this->fake;
	}

	private function constant_channel(): Fake_Channel {
		return $this->locked_channel(
			array(
				'SMTP_TESTS_ALERT_ROOM'  => '#from-constant',
				'SMTP_TESTS_ALERT_TOKEN' => 'constant-token',
			)
		);
	}

	private function save_values() {
		update_option( Alert_Settings::OPTION, array( 'channels' => array( 'fake' => array( 'room' => '#saved' ) ) ) );
		$this->credentials->set( Alert_Settings::get_secret_key( 'fake', 'token' ), 'saved-token' );
	}

	public function test_a_defined_constant_overrides_the_saved_values() {
		$channel = $this->constant_channel();
		$this->save_values();

		$this->assertSame(
			array(
				'room'  => '#from-constant',
				'token' => 'constant-token',
			),
			$this->settings->get_channel_values( $channel )
		);
	}

	public function test_the_saved_values_are_used_while_the_constant_is_not_defined() {
		$channel = new Fake_Channel(
			'fake',
			array(
				'room'  => 'SMTP_TESTS_ALERT_UNDEFINED_ROOM',
				'token' => 'SMTP_TESTS_ALERT_UNDEFINED_TOKEN',
			)
		);
		$this->save_values();

		$this->assertSame(
			array(
				'room'  => '#saved',
				'token' => 'saved-token',
			),
			$this->settings->get_channel_values( $channel )
		);
	}

	public function test_a_malformed_field_definition_is_not_locked() {
		$channel = new class() extends Fake_Channel {
			public function get_fields(): array {
				return array(
					'room'  => 'Room',
					'token' => array( 'constant' => array( 'not', 'a', 'name' ) ),
				);
			}
		};

		$this->assertSame(
			array(
				'room'  => '',
				'token' => '',
			),
			$this->settings->get_channel_values( $channel )
		);
	}

	public function test_a_field_that_is_an_object_is_not_locked() {
		$this->assertFalse( $this->settings->is_locked( new stdClass() ) );
	}

	public function test_constant_values_are_read_as_strings() {
		$channel = $this->locked_channel(
			array(
				'SMTP_TESTS_ALERT_NUMBER' => -100123,
				'SMTP_TESTS_ALERT_ARRAY'  => array( 'not', 'a', 'string' ),
			)
		);
		$this->save_values();

		$this->assertSame(
			array(
				'room'  => '-100123',
				'token' => '',
			),
			$this->settings->get_channel_values( $channel )
		);
	}

	public function test_a_constant_configures_the_active_channel() {
		$channel = $this->constant_channel();
		update_option( Alert_Settings::OPTION, array( 'channel' => 'fake' ) );

		$this->assertSame( array( 'fake' => $channel ), $this->settings->get_active_channels() );
	}

	public function test_sanitize_does_not_save_fields_locked_by_a_constant() {
		$this->constant_channel();
		$this->save_values();

		$clean = $this->settings->sanitize(
			array(
				'channels' => array(
					'fake' => array(
						'room'  => '#submitted',
						'token' => 'submitted-token',
					),
				),
			)
		);

		$this->assertSame( array( 'enabled' => '0' ), $clean['channels']['fake'] );
		$this->assertSame( 'saved-token', $this->credentials->get( Alert_Settings::get_secret_key( 'fake', 'token' ) ) );
	}

	public function test_sanitize_does_not_remove_a_secret_locked_by_a_constant() {
		$this->constant_channel();
		$this->save_values();

		$this->settings->sanitize( array( 'channels' => array( 'fake' => array( 'remove_secrets' => array( 'token' => '1' ) ) ) ) );

		$this->assertSame( 'saved-token', $this->credentials->get( Alert_Settings::get_secret_key( 'fake', 'token' ) ) );
	}

	public function test_alerts_are_disabled_by_default() {
		$this->assertFalse( $this->settings->is_enabled() );
		$this->assertFalse( $this->settings->is_channel_enabled( 'fake' ) );
		$this->assertSame( array(), $this->settings->get_active_channels() );
	}

	public function test_switching_a_channel_on_enables_alerts() {
		update_option( Alert_Settings::OPTION, array( 'channels' => array( 'fake' => array( 'enabled' => '1' ) ) ) );

		$this->assertTrue( $this->settings->is_enabled() );
		$this->assertTrue( $this->settings->is_channel_enabled( 'fake' ) );
	}

	public function test_a_channel_that_no_longer_exists_disables_alerts() {
		update_option( Alert_Settings::OPTION, array( 'channels' => array( 'removed' => array( 'enabled' => '1' ) ) ) );

		$this->assertFalse( $this->settings->is_enabled() );
		$this->assertFalse( $this->settings->is_channel_enabled( 'removed' ) );
	}

	public function test_the_legacy_single_channel_counts_as_switched_on() {
		update_option( Alert_Settings::OPTION, array( 'channel' => 'fake' ) );

		$this->assertTrue( $this->settings->is_enabled() );
		$this->assertTrue( $this->settings->is_channel_enabled( 'fake' ) );
	}

	public function test_a_saved_switch_wins_over_the_legacy_channel() {
		update_option(
			Alert_Settings::OPTION,
			array(
				'channel'  => 'fake',
				'channels' => array( 'fake' => array( 'enabled' => '0' ) ),
			)
		);

		$this->assertFalse( $this->settings->is_channel_enabled( 'fake' ) );
	}

	public function test_sanitize_stores_secrets_in_the_credentials() {
		$clean = $this->settings->sanitize(
			array(
				'channels' => array(
					'fake' => array(
						'enabled' => '1',
						'room'    => ' #alerts ',
						'token'   => 'secret-token',
					),
				),
			)
		);

		$this->assertSame(
			array(
				'channels' => array(
					'fake' => array(
						'enabled' => '1',
						'room'    => '#alerts',
					),
				),
			),
			$clean
		);
		$this->assertSame( 'secret-token', $this->credentials->get( Alert_Settings::get_secret_key( 'fake', 'token' ) ) );
	}

	public function test_an_empty_secret_keeps_the_saved_one() {
		$this->credentials->set( Alert_Settings::get_secret_key( 'fake', 'token' ), 'saved-token' );

		$this->settings->sanitize( array( 'channels' => array( 'fake' => array( 'token' => '' ) ) ) );

		$this->assertSame( 'saved-token', $this->credentials->get( Alert_Settings::get_secret_key( 'fake', 'token' ) ) );
	}

	public function test_a_secret_is_removed_when_asked() {
		$this->credentials->set( Alert_Settings::get_secret_key( 'fake', 'token' ), 'saved-token' );

		$clean = $this->settings->sanitize(
			array(
				'channels' => array(
					'fake' => array(
						'token'          => '',
						'remove_secrets' => array( 'token' => '1' ),
					),
				),
			)
		);

		$this->assertSame( '', $this->credentials->get( Alert_Settings::get_secret_key( 'fake', 'token' ) ) );
		$this->assertArrayNotHasKey( 'remove_secrets', $clean['channels']['fake'] );
	}

	public function test_a_new_secret_wins_over_its_removal() {
		$this->credentials->set( Alert_Settings::get_secret_key( 'fake', 'token' ), 'saved-token' );

		$this->settings->sanitize(
			array(
				'channels' => array(
					'fake' => array(
						'token'          => 'new-token',
						'remove_secrets' => array( 'token' => '1' ),
					),
				),
			)
		);

		$this->assertSame( 'new-token', $this->credentials->get( Alert_Settings::get_secret_key( 'fake', 'token' ) ) );
	}

	public function test_sanitize_ignores_unknown_channels_and_malformed_input() {
		$this->assertSame(
			array(
				'channels' => array(
					'fake' => array(
						'enabled' => '0',
						'room'    => '',
					),
				),
			),
			$this->settings->sanitize(
				array(
					'channels' => array(
						'unknown' => array( 'enabled' => '1' ),
						'fake'    => array( 'room' => array( 'not', 'a', 'string' ) ),
					),
				)
			)
		);

		$this->assertSame( array( 'channels' ), array_keys( $this->settings->sanitize( 'not an array' ) ) );
	}

	public function test_get_channel_values_resolves_secrets() {
		update_option( Alert_Settings::OPTION, array( 'channels' => array( 'fake' => array( 'room' => '#alerts' ) ) ) );
		$this->credentials->set( Alert_Settings::get_secret_key( 'fake', 'token' ), 'secret-token' );

		$this->assertSame(
			array(
				'room'  => '#alerts',
				'token' => 'secret-token',
			),
			$this->settings->get_channel_values( $this->fake )
		);
	}

	public function test_secrets_are_never_written_to_the_settings_option() {
		update_option(
			Alert_Settings::OPTION,
			$this->settings->sanitize( array( 'channels' => array( 'fake' => array( 'token' => 'secret-token' ) ) ) )
		);

		$this->assertStringNotContainsString( 'secret-token', maybe_serialize( get_option( Alert_Settings::OPTION ) ) );
	}

	public function test_an_active_channel_must_be_switched_on_and_configured() {
		update_option( Alert_Settings::OPTION, array( 'channels' => array( 'fake' => array( 'enabled' => '1' ) ) ) );
		$this->assertSame( array(), $this->settings->get_active_channels() );

		$this->credentials->set( Alert_Settings::get_secret_key( 'fake', 'token' ), 'secret-token' );
		$this->assertSame( array( 'fake' => $this->fake ), $this->settings->get_active_channels() );

		update_option( Alert_Settings::OPTION, array( 'channels' => array( 'fake' => array( 'enabled' => '0' ) ) ) );
		$this->assertSame( array(), $this->settings->get_active_channels() );
	}

	public function test_several_channels_can_be_active_at_once() {
		$other = new Fake_Channel( 'other' );
		add_filter(
			'smtp_alert_channels',
			function ( $channels ) use ( $other ) {
				$channels[] = $other;
				return $channels;
			}
		);
		$this->credentials->set( Alert_Settings::get_secret_key( 'fake', 'token' ), 'secret-token' );
		$this->credentials->set( Alert_Settings::get_secret_key( 'other', 'token' ), 'other-token' );

		$clean = $this->settings->sanitize(
			array(
				'channels' => array(
					'fake'  => array( 'enabled' => '1' ),
					'other' => array( 'enabled' => '1' ),
				),
			)
		);
		update_option( Alert_Settings::OPTION, $clean );

		$this->assertSame( array( 'fake', 'other' ), array_keys( $this->settings->get_active_channels() ) );
	}

	public function test_sanitize_drops_the_legacy_channel_and_saves_a_switch_for_every_channel() {
		$clean = $this->settings->sanitize( array( 'channel' => 'fake' ) );

		$this->assertArrayNotHasKey( 'channel', $clean );
		$this->assertSame( '0', $clean['channels']['fake']['enabled'] );
	}

	public function test_switching_a_channel_off_keeps_its_fields() {
		$clean = $this->settings->sanitize(
			array(
				'channels' => array( 'fake' => array( 'room' => '#alerts' ) ),
			)
		);

		$this->assertSame( '#alerts', $clean['channels']['fake']['room'] );
		$this->assertSame( '0', $clean['channels']['fake']['enabled'] );
	}

	private function colliding_channel(): Fake_Channel {
		$channel = new class( 'slack_webhook' ) extends Fake_Channel {
			public function get_fields(): array {
				return array( 'url' => array( 'type' => 'password' ) );
			}
		};

		add_filter(
			'smtp_alert_channels',
			function () use ( $channel ) {
				return array( new Slack_Channel(), $channel );
			},
			20
		);

		return $channel;
	}

	public function test_channels_with_an_underscore_in_the_id_do_not_share_secrets() {
		$other = $this->colliding_channel();

		$this->settings->sanitize( array( 'channels' => array( 'slack_webhook' => array( 'url' => 'other-secret' ) ) ) );

		$this->assertSame( '', $this->settings->get_channel_values( new Slack_Channel() )['webhook_url'] );
		$this->assertSame( 'other-secret', $this->settings->get_channel_values( $other )['url'] );
	}

	public function test_a_secret_saved_under_the_old_key_is_moved() {
		$this->credentials->set( 'alert_fake_token', 'old-token' );

		$this->assertSame( 'old-token', $this->settings->get_channel_values( $this->fake )['token'] );
		$this->assertSame( array( 'alert:fake:token' ), $this->credentials->get_keys( 'alert' ) );
	}

	public function test_an_old_key_shared_by_two_channels_goes_to_the_first_one() {
		$other = $this->colliding_channel();
		$this->credentials->set( 'alert_slack_webhook_url', 'slack-secret' );

		$this->assertSame( '', $this->settings->get_channel_values( $other )['url'] );
		$this->assertSame( 'slack-secret', $this->settings->get_channel_values( new Slack_Channel() )['webhook_url'] );
		$this->assertSame( '', $this->settings->get_channel_values( $other )['url'] );
	}

	public function test_the_old_key_does_not_overwrite_a_newer_secret() {
		$this->credentials->set( 'alert:fake:token', 'new-token' );
		$this->credentials->set( 'alert_fake_token', 'old-token' );

		$this->assertSame( 'new-token', $this->settings->get_channel_values( $this->fake )['token'] );
		$this->assertSame( '', $this->credentials->get( 'alert_fake_token' ) );
	}

	public function test_removing_a_secret_saved_under_the_old_key_removes_it_for_good() {
		$this->credentials->set( 'alert_fake_token', 'old-token' );

		$this->settings->sanitize( array( 'channels' => array( 'fake' => array( 'remove_secrets' => array( 'token' => '1' ) ) ) ) );

		$this->assertSame( '', $this->settings->get_channel_values( $this->fake )['token'] );
	}
}
