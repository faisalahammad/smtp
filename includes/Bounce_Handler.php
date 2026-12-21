<?php
/**
 * Class WordPress\SMTP\Bounce_Handler
 *
 * @package smtp
 */

namespace WordPress\SMTP;

use WordPress\SMTP\Alerts\Alert_Dispatcher;

/**
 * Receives bounce and spam complaint events from the provider that delivered an email.
 *
 * A provider that accepts an email can still fail to deliver it later. Providers with an HTTP API report
 * that to a URL, and this class is that URL: `POST /wp-json/smtp/v1/events/{provider}`. The provider
 * definition names a `webhook` callback that checks the request and turns it into events. The log entry
 * of the email is marked as bounced and the alert channels are told.
 *
 * Events that do not match a logged email are ignored, so mail sent by something else through the same
 * account never raises an alert.
 *
 * @since n.e.x.t
 */
class Bounce_Handler {

	/**
	 * REST API namespace.
	 *
	 * @since n.e.x.t
	 */
	const REST_NAMESPACE = 'smtp/v1';

	/**
	 * Highest number of events handled in one request.
	 *
	 * @since n.e.x.t
	 */
	const MAX_EVENTS = 100;

	/**
	 * Event types a provider callback can report.
	 *
	 * @since n.e.x.t
	 */
	const TYPES = array( 'bounce', 'complaint' );

	/**
	 * Provider registry.
	 *
	 * @since n.e.x.t
	 * @var Provider_Registry
	 */
	private $registry;

	/**
	 * Connections.
	 *
	 * @since n.e.x.t
	 * @var Connections
	 */
	private $connections;

	/**
	 * Log repository.
	 *
	 * @since n.e.x.t
	 * @var Log_Repository
	 */
	private $repository;

	/**
	 * Alert dispatcher.
	 *
	 * @since n.e.x.t
	 * @var Alert_Dispatcher
	 */
	private $dispatcher;

	/**
	 * Events of the request that passed authentication.
	 *
	 * @since n.e.x.t
	 * @var array
	 */
	private $events = array();

	/**
	 * ID of the connection whose credentials the request used.
	 *
	 * @since n.e.x.t
	 * @var string
	 */
	private $connection_id = '';

	/**
	 * Constructor.
	 *
	 * @since n.e.x.t
	 *
	 * @param Provider_Registry $registry    Provider registry.
	 * @param Connections       $connections Connections.
	 * @param Log_Repository    $repository  Log repository.
	 * @param Alert_Dispatcher  $dispatcher  Alert dispatcher.
	 */
	public function __construct( Provider_Registry $registry, Connections $connections, Log_Repository $repository, Alert_Dispatcher $dispatcher ) {
		$this->registry    = $registry;
		$this->connections = $connections;
		$this->repository  = $repository;
		$this->dispatcher  = $dispatcher;
	}

	/**
	 * Registers the hooks.
	 *
	 * @since n.e.x.t
	 */
	public function add_hooks() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the REST route.
	 *
	 * @since n.e.x.t
	 */
	public function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/events/(?P<provider>[a-z0-9_-]+)',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle' ),
				// The provider is not a WordPress user, so it proves who it is with a secret that only
				// the site and the provider know, checked by the `webhook` callback of the provider.
				'permission_callback' => array( $this, 'authenticate' ),
			)
		);
	}

	/**
	 * Returns the URL a provider sends its events to.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $provider Provider slug.
	 * @return string URL.
	 */
	public static function get_url( string $provider ): string {
		$path = '/' . self::REST_NAMESPACE . '/events/' . $provider;

		// The REST URL needs the rewrite rules, which are not loaded before init.
		return did_action( 'init' ) ? rest_url( $path ) : home_url( '/wp-json' . $path );
	}

	/**
	 * Checks the request with the `webhook` callback of the provider.
	 *
	 * Every connection that uses the provider is tried, since each has its own secret. The request
	 * is refused unless one of them accepts it.
	 *
	 * @since n.e.x.t
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error True when the provider is who it says, an error otherwise.
	 */
	public function authenticate( $request ) {
		$slug     = (string) $request['provider'];
		$provider = $this->registry->get( $slug );

		if ( null === $provider || null === $provider['webhook'] ) {
			return new \WP_Error( 'smtp_webhook_unknown_provider', __( 'This provider does not send events.', 'smtp' ), array( 'status' => 404 ) );
		}

		foreach ( $this->connections->get_ids() as $id ) {
			$settings = $this->connections->get_settings( $id );

			if ( null === $settings || $slug !== $settings->get_provider_slug() || ! $settings->is_configured() ) {
				continue;
			}

			$events = call_user_func( $provider['webhook'], $request, $settings->get_provider_values() );

			if ( is_array( $events ) ) {
				$this->events        = $events;
				$this->connection_id = Connections::DEFAULT_ID === $id ? '' : (string) $id;

				return true;
			}
		}

		return new \WP_Error( 'smtp_webhook_unauthorized', __( 'The credentials are missing or wrong.', 'smtp' ), array( 'status' => 401 ) );
	}

	/**
	 * Marks the bounced emails in the log and alerts the channels.
	 *
	 * @since n.e.x.t
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response Number of events received and matched to a logged email.
	 */
	public function handle( $request ) {
		$slug = (string) $request['provider'];

		/**
		 * Filters how many seconds after sending an email a bounce can still be matched to it.
		 *
		 * @since n.e.x.t
		 *
		 * @param int    $seconds Seconds. Default 7 days.
		 * @param string $slug    Provider slug.
		 */
		$max_age = (int) apply_filters( 'smtp_bounce_window', 7 * DAY_IN_SECONDS, $slug );

		$received = 0;
		$matched  = 0;

		foreach ( array_slice( $this->events, 0, self::MAX_EVENTS ) as $raw ) {
			$event = self::normalize( $raw );

			if ( null === $event ) {
				continue;
			}

			++$received;

			$entry = $this->repository->mark_bounced( $event['recipient'], $slug, $this->connection_id, $event['error'], $max_age );

			if ( null === $entry ) {
				continue;
			}

			++$matched;

			/**
			 * Fires when a provider reports that an email it accepted bounced or was reported as spam.
			 *
			 * @since n.e.x.t
			 *
			 * @param array $event Event with `type` (`bounce` or `complaint`), `recipient`, `reason` and `error`.
			 * @param array $entry Log entry of the email, as it was before it was marked as bounced.
			 */
			do_action( 'smtp_email_bounced', $event, $entry );

			$this->dispatcher->handle_bounce( $event['error'], array( $event['recipient'] ), (string) $entry['subject'] );
		}

		// Always a success once the provider is known, so it does not send the same events again.
		return new \WP_REST_Response(
			array(
				'received' => $received,
				'matched'  => $matched,
			)
		);
	}

	/**
	 * Checks and completes an event returned by a provider callback.
	 *
	 * @since n.e.x.t
	 *
	 * @param mixed $event Event with `type`, `recipient` and optionally `reason`.
	 * @return array|null Event with `type`, `recipient`, `reason` and `error`, or null when it is not usable.
	 */
	private static function normalize( $event ): ?array {
		if ( ! is_array( $event ) || ! isset( $event['type'], $event['recipient'] ) || ! in_array( $event['type'], self::TYPES, true ) || ! is_string( $event['recipient'] ) ) {
			return null;
		}

		$recipient = sanitize_email( $event['recipient'] );
		if ( '' === $recipient ) {
			return null;
		}

		$reason = isset( $event['reason'] ) && is_string( $event['reason'] ) ? mb_substr( sanitize_text_field( $event['reason'] ), 0, 200 ) : '';

		if ( 'complaint' === $event['type'] ) {
			$error = __( 'The recipient marked the email as spam.', 'smtp' );
		} elseif ( '' !== $reason ) {
			/* translators: %s: reason given by the email provider */
			$error = sprintf( __( 'Bounced after delivery: %s', 'smtp' ), $reason );
		} else {
			$error = __( 'Bounced after delivery.', 'smtp' );
		}

		return array(
			'type'      => $event['type'],
			'recipient' => $recipient,
			'reason'    => $reason,
			'error'     => $error,
		);
	}
}
