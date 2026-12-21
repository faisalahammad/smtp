<?php
/**
 * Class WordPress\SMTP\Alerts\Alert_Dispatcher
 *
 * @package smtp
 */

namespace WordPress\SMTP\Alerts;

/**
 * Sends an alert to every active channel when an email fails, with throttling.
 *
 * The decision is made in the request where the email failed, the delivery happens in WP-Cron.
 *
 * @since 1.2.0
 */
class Alert_Dispatcher {

	/**
	 * Name of the option that stores the delivery state of each channel.
	 *
	 * @since 1.2.0
	 */
	const STATE_OPTION = 'smtp_alert_state';

	/**
	 * Default minimum number of seconds between two alerts on the same channel.
	 *
	 * @since 1.2.0
	 */
	const DEFAULT_THROTTLE = 15 * MINUTE_IN_SECONDS;

	/**
	 * Name of the cron event that delivers an alert to one channel.
	 *
	 * @since 1.3.0
	 */
	const CRON_HOOK = 'smtp_send_alert';

	/**
	 * Alert settings.
	 *
	 * @since 1.2.0
	 * @var Alert_Settings
	 */
	private $settings;

	/**
	 * Whether alerts are being dispatched, to avoid loops if a channel triggers another failure.
	 *
	 * Shared by every instance, so no dispatcher reacts to a failure caused by another one.
	 *
	 * @since 1.2.0
	 * @var bool
	 */
	private static $dispatching = false;

	/**
	 * Constructor.
	 *
	 * @since 1.2.0
	 *
	 * @param Alert_Settings $settings Alert settings.
	 */
	public function __construct( Alert_Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Registers the hooks.
	 *
	 * @since 1.2.0
	 */
	public function add_hooks() {
		// After the logger, so the failed email is already in the log the alert links to.
		add_action( 'wp_mail_failed', array( $this, 'handle_failure' ), 20 );
		add_action( self::CRON_HOOK, array( $this, 'deliver' ), 10, 2 );
	}

	/**
	 * Sends an alert for a failed email.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 The alert is delivered in the background.
	 *
	 * @param \WP_Error $error Error, as passed to `wp_mail_failed`.
	 */
	public function handle_failure( $error ) {
		if ( ! $error instanceof \WP_Error ) {
			return;
		}

		$this->send_alert( Alert::from_mail_error( $error ) );
	}

	/**
	 * Sends an alert for an email that the provider accepted and then bounced.
	 *
	 * It goes through the same filter, throttling and channels as a failed email.
	 *
	 * @since n.e.x.t
	 *
	 * @param string   $error      Why the email bounced.
	 * @param string[] $recipients Address that bounced.
	 * @param string   $subject    Subject of the email.
	 */
	public function handle_bounce( string $error, array $recipients, string $subject ) {
		$this->send_alert( new Alert( Alert::TYPE_FAILURE, $error, $recipients, $subject ) );
	}

	/**
	 * Schedules an alert on every active channel.
	 *
	 * @since n.e.x.t
	 *
	 * @param Alert $alert Alert.
	 */
	private function send_alert( Alert $alert ) {
		if ( self::$dispatching || ! $this->settings->is_enabled() ) {
			return;
		}

		/**
		 * Filters whether an alert is sent for a failed email.
		 *
		 * @since 1.2.0
		 *
		 * @param bool  $enabled Whether to send the alert. Default true.
		 * @param Alert $alert   Alert about to be sent.
		 */
		if ( ! apply_filters( 'smtp_alert_enabled', true, $alert ) ) {
			return;
		}

		self::$dispatching = true;

		try {
			foreach ( $this->settings->get_active_channels() as $channel ) {
				$this->dispatch( $channel, $alert );
			}
		} finally {
			self::$dispatching = false;
		}
	}

	/**
	 * Delivers an alert to a channel and records the result.
	 *
	 * Nothing is sent when the channel was turned off since the alert was scheduled.
	 *
	 * @since 1.3.0
	 *
	 * @param string $channel_id Channel ID.
	 * @param array  $data       Alert data with `error`, `recipients`, `subject`, `failures` and `time`.
	 */
	public function deliver( $channel_id, $data ) {
		$channels = $this->settings->get_active_channels();

		if ( ! isset( $channels[ $channel_id ] ) ) {
			return;
		}

		// An event scheduled with an older or broken payload may still be pending.
		$data = wp_parse_args(
			$data,
			array(
				'error'      => '',
				'recipients' => array(),
				'subject'    => '',
				'failures'   => 1,
				'time'       => time(),
			)
		);

		$channel = $channels[ $channel_id ];
		$alert   = new Alert(
			Alert::TYPE_FAILURE,
			(string) $data['error'],
			(array) $data['recipients'],
			(string) $data['subject'],
			(int) $data['failures'],
			(int) $data['time']
		);

		// Already true when the alert is sent right away, from handle_failure().
		$was_dispatching   = self::$dispatching;
		self::$dispatching = true;

		try {
			$result = $channel->send( $alert, $this->settings->get_channel_values( $channel ) );
		} finally {
			self::$dispatching = $was_dispatching;
		}

		// Read again, without the copy cached in this request, to keep failures counted by other requests meanwhile.
		wp_cache_delete( self::STATE_OPTION, 'options' );
		$state = $this->get_state( $channel_id );

		if ( is_wp_error( $result ) ) {
			$state['last_error']      = sanitize_text_field( $result->get_error_message() );
			$state['last_error_time'] = time();
		} else {
			$state['last_error']      = '';
			$state['last_error_time'] = 0;
		}

		$this->save_state( $channel_id, $state );
	}

	/**
	 * Sends a test alert to a channel, ignoring the switches and the throttling.
	 *
	 * @since 1.2.0
	 *
	 * @param Alert_Channel $channel Channel.
	 * @return true|\WP_Error True on success, an error otherwise.
	 */
	public function send_test( Alert_Channel $channel ) {
		$values = $this->settings->get_channel_values( $channel );

		if ( ! $channel->is_configured( $values ) ) {
			return new \WP_Error(
				'smtp_alert_channel_not_configured',
				/* translators: %s: channel name */
				sprintf( __( '%s is not configured yet. Save its settings first.', 'smtp' ), $channel->get_label() )
			);
		}

		return $channel->send( new Alert( Alert::TYPE_TEST ), $values );
	}

	/**
	 * Returns the delivery state of a channel.
	 *
	 * @since 1.2.0
	 *
	 * @param string $id Channel ID.
	 * @return array State with `last_sent`, `suppressed`, `last_error` and `last_error_time`.
	 */
	public function get_state( string $id ): array {
		$states = get_option( self::STATE_OPTION, array() );
		$state  = is_array( $states ) && isset( $states[ $id ] ) && is_array( $states[ $id ] ) ? $states[ $id ] : array();

		return array(
			'last_sent'       => isset( $state['last_sent'] ) ? (int) $state['last_sent'] : 0,
			'suppressed'      => isset( $state['suppressed'] ) ? (int) $state['suppressed'] : 0,
			'last_error'      => isset( $state['last_error'] ) ? (string) $state['last_error'] : '',
			'last_error_time' => isset( $state['last_error_time'] ) ? (int) $state['last_error_time'] : 0,
		);
	}

	/**
	 * Schedules an alert for a channel unless it is throttled.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 Schedules the delivery instead of sending right away.
	 *
	 * @param Alert_Channel $channel Channel.
	 * @param Alert         $alert   Alert.
	 */
	private function dispatch( Alert_Channel $channel, Alert $alert ) {
		$id    = $channel->get_id();
		$state = $this->get_state( $id );
		$now   = $alert->get_time();

		/**
		 * Filters the minimum number of seconds between two alerts on the same channel.
		 *
		 * Failures in between are counted and reported with the next alert.
		 *
		 * @since 1.2.0
		 *
		 * @param int    $seconds    Seconds. Default 900 (15 minutes). `0` sends an alert for every failure.
		 * @param string $channel_id Channel ID.
		 */
		$throttle = (int) apply_filters( 'smtp_alert_throttle', self::DEFAULT_THROTTLE, $id );

		if ( $throttle > 0 && $state['last_sent'] > 0 && $now - $state['last_sent'] < $throttle ) {
			++$state['suppressed'];
			$this->save_state( $id, $state );

			return;
		}

		// Channel secrets stay out of the data, which is stored in the `cron` option until the event runs.
		$data = array(
			// WordPress drops an event identical to a pending one.
			'id'         => wp_generate_uuid4(),
			'error'      => $alert->get_error(),
			'recipients' => $alert->get_recipients(),
			'subject'    => $alert->get_subject(),
			'failures'   => $state['suppressed'] + 1,
			'time'       => $now,
		);

		// Saved before scheduling: the request can take seconds, and failures in the meantime must be
		// throttled, also when a channel accepts the alert for one recipient and rejects it for
		// another. This is best effort, without a lock two failures at the same moment can both send.
		$state['last_sent']  = $now;
		$state['suppressed'] = 0;
		$this->save_state( $id, $state );

		/**
		 * Filters whether an alert is delivered in the background, through WP-Cron.
		 *
		 * Return `false` on a site where WP-Cron does not run.
		 *
		 * @since 1.3.0
		 *
		 * @param bool   $background Whether to schedule the delivery. Default true.
		 * @param string $channel_id Channel ID.
		 */
		if ( apply_filters( 'smtp_alert_background', true, $id ) && true === wp_schedule_single_event( time(), self::CRON_HOOK, array( $id, $data ) ) ) {
			return;
		}

		$this->deliver( $id, $data );
	}

	/**
	 * Stores the delivery state of a channel.
	 *
	 * @since 1.2.0
	 *
	 * @param string $id    Channel ID.
	 * @param array  $state State.
	 */
	private function save_state( string $id, array $state ) {
		$states = get_option( self::STATE_OPTION, array() );
		if ( ! is_array( $states ) ) {
			$states = array();
		}

		$states[ $id ] = $state;

		update_option( self::STATE_OPTION, $states, false );
	}
}
