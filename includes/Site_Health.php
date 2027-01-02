<?php
/**
 * Class WordPress\SMTP\Site_Health
 *
 * @package smtp
 */

namespace WordPress\SMTP;

use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use WordPress\SMTP\Admin\Admin_Page;
use WordPress\SMTP\Admin\Connections_Tab;
use WordPress\SMTP\Alerts\Alert_Settings;

/**
 * Adds the email setup to Site Health: status tests and a section on the Info tab.
 *
 * Nothing is sent to an outside service. The only connections opened are to the SMTP servers
 * the administrator configured, and they are closed without sending anything.
 *
 * @since 1.4.0
 */
class Site_Health {

	/**
	 * REST API namespace.
	 *
	 * @since 1.4.0
	 */
	const REST_NAMESPACE = 'smtp/v1';

	/**
	 * REST API route that checks whether the server of a connection can be reached.
	 *
	 * @since 1.4.0
	 */
	const REST_ROUTE = '/site-health/connection';

	/**
	 * Seconds to wait for an SMTP server.
	 *
	 * @since 1.4.0
	 */
	const TIMEOUT = 5;

	/**
	 * SMTP servers of Microsoft 365.
	 *
	 * @since 1.4.0
	 */
	const MICROSOFT_365_HOSTS = array( 'smtp.office365.com', 'smtp-legacy.office365.com' );

	/**
	 * Connections.
	 *
	 * @since 1.4.0
	 * @var Connections
	 */
	private $connections;

	/**
	 * Provider registry.
	 *
	 * @since 1.4.0
	 * @var Provider_Registry
	 */
	private $registry;

	/**
	 * Log repository.
	 *
	 * @since 1.4.0
	 * @var Log_Repository
	 */
	private $repository;

	/**
	 * Delivery tracker.
	 *
	 * @since 1.4.0
	 * @var Delivery_Tracker
	 */
	private $tracker;

	/**
	 * Log settings.
	 *
	 * @since 1.4.0
	 * @var Log_Settings
	 */
	private $log_settings;

	/**
	 * Alert settings.
	 *
	 * @since 1.4.0
	 * @var Alert_Settings
	 */
	private $alert_settings;

	/**
	 * Constructor.
	 *
	 * @since 1.4.0
	 *
	 * @param Connections       $connections    Connections.
	 * @param Provider_Registry $registry       Provider registry.
	 * @param Log_Repository    $repository     Log repository.
	 * @param Delivery_Tracker  $tracker        Delivery tracker.
	 * @param Log_Settings      $log_settings   Log settings.
	 * @param Alert_Settings    $alert_settings Alert settings.
	 */
	public function __construct( Connections $connections, Provider_Registry $registry, Log_Repository $repository, Delivery_Tracker $tracker, Log_Settings $log_settings, Alert_Settings $alert_settings ) {
		$this->connections    = $connections;
		$this->registry       = $registry;
		$this->repository     = $repository;
		$this->tracker        = $tracker;
		$this->log_settings   = $log_settings;
		$this->alert_settings = $alert_settings;
	}

	/**
	 * Registers the hooks.
	 *
	 * @since 1.4.0
	 */
	public function add_hooks() {
		add_filter( 'site_status_tests', array( $this, 'add_tests' ) );
		add_filter( 'debug_information', array( $this, 'add_debug_information' ) );
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
	}

	/**
	 * Adds the status tests.
	 *
	 * @since 1.4.0
	 *
	 * @param array[] $tests Tests, grouped in `direct` and `async`.
	 * @return array[] Tests.
	 */
	public function add_tests( $tests ) {
		// Another plugin that replaces wp_mail() sends the email, so a missing setup is not a problem.
		if ( '' === $this->tracker->get_wp_mail_owner() || $this->connections->get_settings()->is_configured() ) {
			$tests['direct']['smtp_configured'] = array(
				'label' => __( 'SMTP configuration', 'smtp' ),
				'test'  => array( $this, 'test_configured' ),
			);
		}
		$tests['direct']['smtp_failed_emails'] = array(
			'label' => __( 'Failed emails', 'smtp' ),
			'test'  => array( $this, 'test_failed_emails' ),
		);
		$tests['direct']['smtp_other_mailer']  = array(
			'label' => __( 'Other mailer plugins', 'smtp' ),
			'test'  => array( $this, 'test_other_mailer' ),
		);
		$tests['direct']['smtp_microsoft_365'] = array(
			'label' => __( 'Microsoft 365 over SMTP', 'smtp' ),
			'test'  => array( $this, 'test_microsoft_365' ),
		);

		$tests['async'] = $tests['async'] ?? array();
		foreach ( $this->connections->get_ids() as $id ) {
			if ( ! $this->get_servers( $id ) ) {
				continue;
			}

			$tests['async'][ 'smtp_connection_' . $id ] = array(
				/* translators: %s: connection name */
				'label'             => sprintf( __( 'SMTP server of the connection "%s"', 'smtp' ), $this->connections->get_label( $id ) ),
				'test'              => add_query_arg( 'connection', rawurlencode( $id ), rest_url( self::REST_NAMESPACE . self::REST_ROUTE ) ),
				'has_rest'          => true,
				// The cron event of Site Health is not logged in, so it can not use the route.
				'async_direct_test' => function () use ( $id ) {
					return $this->test_connection( $id );
				},
			);
		}

		return $tests;
	}

	/**
	 * Registers the REST API route of the asynchronous test.
	 *
	 * @since 1.4.0
	 */
	public function register_route() {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'handle_request' ),
				'permission_callback' => static function () {
					return current_user_can( 'view_site_health_checks' );
				},
				'args'                => array(
					'connection' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Handles a request to the REST API route.
	 *
	 * It only takes the ID of a saved connection, never a host, so it can not be used to scan other servers.
	 *
	 * @since 1.4.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error Test result, or an error when there is no such SMTP connection.
	 */
	public function handle_request( $request ) {
		$id = (string) $request['connection'];

		if ( ! $this->get_servers( $id ) ) {
			return new \WP_Error( 'smtp_unknown_connection', __( 'There is no SMTP connection with this ID.', 'smtp' ), array( 'status' => 404 ) );
		}

		return $this->test_connection( $id );
	}

	/**
	 * Tests whether the default connection is configured.
	 *
	 * @since 1.4.0
	 *
	 * @return array Test result.
	 */
	public function test_configured(): array {
		if ( $this->connections->get_settings()->is_configured() ) {
			return $this->get_result(
				'smtp_configured',
				'good',
				__( 'SMTP is configured', 'smtp' ),
				__( 'The default connection has everything it needs to send email.', 'smtp' )
			);
		}

		return $this->get_result(
			'smtp_configured',
			'recommended',
			__( 'SMTP is not configured', 'smtp' ),
			__( 'The SMTP plugin is active, but its default connection is not complete. Without another connection or mailer plugin, email is sent with the default WordPress mailer, and many servers reject it or mark it as spam.', 'smtp' ),
			Admin_Page::get_url(),
			__( 'Configure SMTP', 'smtp' )
		);
	}

	/**
	 * Tests whether emails failed in the last 24 hours.
	 *
	 * @since 1.4.0
	 *
	 * @return array Test result.
	 */
	public function test_failed_emails(): array {
		$count = $this->repository->count_failed_since( gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) );

		if ( $count < 1 ) {
			return $this->get_result(
				'smtp_failed_emails',
				'good',
				__( 'No emails failed in the last 24 hours', 'smtp' ),
				__( 'The email log has no failed emails in the last 24 hours.', 'smtp' )
			);
		}

		return $this->get_result(
			'smtp_failed_emails',
			'recommended',
			/* translators: %d: number of emails */
			sprintf( _n( '%d email failed to send in the last 24 hours', '%d emails failed to send in the last 24 hours', $count, 'smtp' ), $count ),
			__( 'The email log shows the error of each failed email.', 'smtp' ),
			add_query_arg( 'status', 'failed', Admin_Page::get_url( 'log' ) ),
			__( 'View failed emails', 'smtp' )
		);
	}

	/**
	 * Tests whether another plugin controls outgoing email.
	 *
	 * @since 1.4.0
	 *
	 * @return array Test result.
	 */
	public function test_other_mailer(): array {
		$owner = $this->tracker->get_wp_mail_owner();

		if ( '' !== $owner ) {
			$description = sprintf(
				/* translators: %s: plugin name */
				__( '%s replaces the WordPress mailer, so outgoing email does not use the settings of this plugin. Keep only one of the two plugins active.', 'smtp' ),
				$owner
			);
		} elseif ( Delivery_Tracker::PROVIDER_OTHER === $this->repository->get_latest_provider() ) {
			$description = __( 'The last email was delivered by another plugin, not with the settings of this plugin. Check whether another mailer plugin is active.', 'smtp' );
		} else {
			return $this->get_result(
				'smtp_other_mailer',
				'good',
				__( 'No other plugin controls outgoing email', 'smtp' ),
				__( 'No other plugin replaces the WordPress mailer or delivered the last email.', 'smtp' )
			);
		}

		return $this->get_result(
			'smtp_other_mailer',
			'recommended',
			__( 'Another plugin controls outgoing email', 'smtp' ),
			$description,
			admin_url( 'plugins.php' ),
			__( 'Manage plugins', 'smtp' )
		);
	}

	/**
	 * Tests whether a connection uses Generic SMTP with a Microsoft 365 server.
	 *
	 * @since 1.4.0
	 *
	 * @return array Test result.
	 */
	public function test_microsoft_365(): array {
		$labels = array();

		foreach ( $this->connections->get_ids() as $id ) {
			// A provider of another plugin can use OAuth 2.0 with the same servers.
			if ( 'smtp' !== $this->connections->get_settings( $id )->get_provider_slug() ) {
				continue;
			}

			$hosts = array_map( 'strtolower', array_column( $this->get_servers( $id ), 'host' ) );
			if ( array_intersect( $hosts, self::MICROSOFT_365_HOSTS ) ) {
				$labels[ $id ] = $this->connections->get_label( $id );
			}
		}

		if ( ! $labels ) {
			return $this->get_result(
				'smtp_microsoft_365',
				'good',
				__( 'Microsoft 365 is not used with the Generic SMTP provider', 'smtp' ),
				__( 'Microsoft is turning off password sign-in for SMTP. No Generic SMTP connection depends on it.', 'smtp' )
			);
		}

		return $this->get_result(
			'smtp_microsoft_365',
			'recommended',
			__( 'Microsoft 365 is used with the Generic SMTP provider', 'smtp' ),
			sprintf(
				/* translators: %s: list of connection names */
				__( 'Microsoft is turning off password sign-in for SMTP, so these connections can stop working: %s. Switch them to the Microsoft 365 / Outlook provider, which uses OAuth 2.0.', 'smtp' ),
				implode( ', ', $labels )
			),
			$this->get_connection_url( (string) array_key_first( $labels ) ),
			__( 'Change the provider', 'smtp' )
		);
	}

	/**
	 * Tests whether the SMTP server of a connection can be reached.
	 *
	 * It only opens the port, without signing in or sending anything.
	 *
	 * @since 1.4.0
	 *
	 * @param string $id Connection ID.
	 * @return array Test result.
	 */
	public function test_connection( string $id ): array {
		$label  = $this->connections->get_label( $id );
		$errors = array();

		// PHPMailer accepts several hosts and uses the first one that answers.
		foreach ( $this->get_servers( $id ) as $server ) {
			$address = $server['host'] . ':' . $server['port'];
			$error   = '';

			if ( $this->can_connect( $server['host'], $server['port'], $error ) ) {
				return $this->get_result(
					'smtp_connection_' . $id,
					'good',
					/* translators: %s: connection name */
					sprintf( __( 'The SMTP server of the connection "%s" can be reached', 'smtp' ), $label ),
					/* translators: %s: host and port */
					sprintf( __( 'The site can open a connection to %s.', 'smtp' ), $address )
				);
			}

			$errors[] = '' !== $error ? $address . ' (' . $error . ')' : $address;
		}

		return $this->get_result(
			'smtp_connection_' . $id,
			'critical',
			/* translators: %s: connection name */
			sprintf( __( 'The SMTP server of the connection "%s" can not be reached', 'smtp' ), $label ),
			sprintf(
				/* translators: %s: list of hosts and ports, with the error of each one */
				__( 'The site could not open a connection to %s. Check the host and the port, and ask your host whether it blocks outgoing SMTP connections.', 'smtp' ),
				implode( ', ', $errors )
			),
			$this->get_connection_url( $id ),
			__( 'Check the settings', 'smtp' )
		);
	}

	/**
	 * Opens the port of a server and closes it again.
	 *
	 * Uses the same functions as PHPMailer, in the same order, since some hosts disable one of them.
	 *
	 * @since 1.4.0
	 *
	 * @param string $host  Host.
	 * @param int    $port  Port.
	 * @param string $error Set to the error message when the server can not be reached.
	 * @return bool Whether the server can be reached.
	 */
	private function can_connect( string $host, int $port, string &$error ): bool {
		$error_code    = 0;
		$error_message = '';
		$socket        = false;

		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- Not a file, and a refused connection raises a warning.
		if ( function_exists( 'stream_socket_client' ) ) {
			$socket = @stream_socket_client( $host . ':' . $port, $error_code, $error_message, self::TIMEOUT );
		} elseif ( function_exists( 'fsockopen' ) ) {
			$socket = @fsockopen( $host, $port, $error_code, $error_message, self::TIMEOUT );
		} else {
			$error_message = __( 'the PHP functions that open connections are disabled', 'smtp' );
		}

		if ( $socket ) {
			fclose( $socket );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged

		$error = (string) $error_message;

		return (bool) $socket;
	}

	/**
	 * Adds the SMTP section to the Info tab, without any credential.
	 *
	 * @since 1.4.0
	 *
	 * @param array[] $info Sections.
	 * @return array[] Sections.
	 */
	public function add_debug_information( $info ) {
		$fields = array();

		foreach ( $this->connections->get_ids() as $id ) {
			$fields[ 'connection_' . $id ] = array(
				/* translators: %s: connection name */
				'label' => sprintf( __( 'Connection: %s', 'smtp' ), $this->connections->get_label( $id ) ),
				'value' => $this->describe_connection( $id ),
			);
		}

		$days     = $this->log_settings->get_retention_days();
		$channels = array();
		foreach ( $this->alert_settings->get_active_channels() as $channel ) {
			$channels[] = $channel->get_label();
		}

		$fields['log']    = array(
			'label' => __( 'Email log', 'smtp' ),
			'value' => $days > 0
				/* translators: %d: number of days */
				? sprintf( _n( 'Entries are kept for %d day', 'Entries are kept for %d days', $days, 'smtp' ), $days )
				: __( 'Entries are kept forever', 'smtp' ),
		);
		$fields['alerts'] = array(
			'label' => __( 'Alerts', 'smtp' ),
			'value' => $channels ? implode( ', ', $channels ) : __( 'Off', 'smtp' ),
		);

		$info['smtp'] = array(
			'label'  => __( 'SMTP', 'smtp' ),
			'fields' => $fields,
		);

		return $info;
	}

	/**
	 * Describes a connection for the Info tab.
	 *
	 * The values are picked one by one, so a credential of a provider can never end up here.
	 *
	 * @since 1.4.0
	 *
	 * @param string $id Connection ID.
	 * @return array Values keyed by label.
	 */
	private function describe_connection( string $id ): array {
		$settings   = $this->connections->get_settings( $id );
		$slug       = $settings->get_provider_slug();
		$provider   = $this->registry->get( $slug );
		$from_email = (string) $settings->get( 'from_email' );
		$phpmailer  = $this->get_smtp_mailer( $id );

		$values = array(
			__( 'Provider', 'smtp' )   => $provider ? $provider['label'] : $slug,
			__( 'Configured', 'smtp' ) => $settings->is_configured() ? __( 'Yes', 'smtp' ) : __( 'No', 'smtp' ),
			__( 'From email', 'smtp' ) => '' !== $from_email ? $from_email : __( 'WordPress default', 'smtp' ),
		);

		if ( $phpmailer ) {
			// PHPMailer property names are not snake_case.
			// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$values[ __( 'Host', 'smtp' ) ]           = $phpmailer->Host;
			$values[ __( 'Port', 'smtp' ) ]           = (int) $phpmailer->Port;
			$values[ __( 'Encryption', 'smtp' ) ]     = '' !== $phpmailer->SMTPSecure ? strtoupper( $phpmailer->SMTPSecure ) : __( 'None', 'smtp' );
			$values[ __( 'Authentication', 'smtp' ) ] = $phpmailer->SMTPAuth ? __( 'On', 'smtp' ) : __( 'Off', 'smtp' );
			// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}

		return $values;
	}

	/**
	 * Returns the SMTP servers of a connection.
	 *
	 * @since 1.4.0
	 *
	 * @param string $id Connection ID.
	 * @return array[] Servers with `host` and `port`. Empty when the connection does not exist, is not
	 *                 complete or does not use SMTP.
	 */
	private function get_servers( string $id ): array {
		$phpmailer = $this->get_smtp_mailer( $id );
		$servers   = array();

		if ( ! $phpmailer ) {
			return $servers;
		}

		// PHPMailer property names are not snake_case.
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		foreach ( explode( ';', $phpmailer->Host ) as $entry ) {
			// The same format PHPMailer accepts: an optional prefix, the host and an optional port.
			if ( preg_match( '/^(?:(?:ssl|tls):\/\/)?(.+?)(?::(\d+))?$/', trim( $entry ), $matches ) ) {
				$port      = (int) ( $matches[2] ?? 0 );
				$servers[] = array(
					'host' => $matches[1],
					'port' => $port > 0 && $port < 65536 ? $port : (int) $phpmailer->Port,
				);
			}
		}
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		return $servers;
	}

	/**
	 * Returns the URL of the settings of a connection.
	 *
	 * @since 1.4.0
	 *
	 * @param string $id Connection ID.
	 * @return string Admin URL.
	 */
	private function get_connection_url( string $id ): string {
		return Connections_Tab::get_url( Connections::DEFAULT_ID === $id ? '' : $id );
	}

	/**
	 * Returns a PHPMailer instance configured by the provider of a connection.
	 *
	 * Some providers set the host in code instead of in a field, so the settings are not enough.
	 *
	 * @since 1.4.0
	 *
	 * @param string $id Connection ID.
	 * @return PHPMailer|null PHPMailer instance, or null when the connection does not exist, is not
	 *                        complete or does not use SMTP.
	 */
	private function get_smtp_mailer( string $id ): ?PHPMailer {
		$settings = $this->connections->get_settings( $id );
		if ( ! $settings || ! $settings->is_configured() ) {
			return null;
		}

		$provider = $this->registry->get( $settings->get_provider_slug() );
		if ( ! $provider || null !== $provider['send'] || null === $provider['configure'] ) {
			return null;
		}

		// wp_mail() loads the three classes together, so a provider can count on them.
		if ( ! class_exists( PHPMailer::class, false ) ) {
			require_once ABSPATH . 'wp-includes/PHPMailer/PHPMailer.php';
		}
		if ( ! class_exists( SMTP::class, false ) ) {
			require_once ABSPATH . 'wp-includes/PHPMailer/SMTP.php';
		}
		if ( ! class_exists( Exception::class, false ) ) {
			require_once ABSPATH . 'wp-includes/PHPMailer/Exception.php';
		}

		$phpmailer = new PHPMailer( true );

		try {
			call_user_func( $provider['configure'], $phpmailer, $settings->get_provider_values() );
		} catch ( \Throwable $error ) {
			// The provider of another plugin must not break the Site Health screen.
			return null;
		}

		return 'smtp' === $phpmailer->Mailer ? $phpmailer : null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}

	/**
	 * Builds a test result.
	 *
	 * @since 1.4.0
	 *
	 * @param string $test        Test ID.
	 * @param string $status      `good`, `recommended` or `critical`.
	 * @param string $label       Title, in plain text. Site Health escapes it.
	 * @param string $description Description, in plain text. Escaped here, since Site Health prints it as HTML.
	 * @param string $url         Optional. URL of the page to solve the problem.
	 * @param string $link_text   Optional. Text of the link to that page.
	 * @return array Test result.
	 */
	private function get_result( string $test, string $status, string $label, string $description, string $url = '', string $link_text = '' ): array {
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Email', 'smtp' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions'     => '' !== $url ? sprintf( '<p><a href="%s">%s</a></p>', esc_url( $url ), esc_html( $link_text ) ) : '',
			'test'        => $test,
		);
	}
}
