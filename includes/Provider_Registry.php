<?php
/**
 * Class WordPress\SMTP\Provider_Registry
 *
 * @package smtp
 */

namespace WordPress\SMTP;

/**
 * Holds the available mail providers.
 *
 * A provider is an array with the following keys:
 *
 * - `label` (string): Human readable name, shown in the provider select. Keep it to the name of the
 *   service, without technical details such as "API".
 * - `description` (string): Optional. One sentence shown below the provider select when the provider is
 *   selected, for example how it sends and what the user needs. Since 1.3.0.
 * - `fields` (array): Settings fields, keyed by field key. Each field accepts `label`, `type`
 *   (`text`, `number`, `email`, `password`, `select`, `checkbox`), `default`, `options` (for
 *   `select`), `description`, `constant` (name of a constant that overrides the value), `max`
 *   (highest accepted value of a `number` field) and `enabled_by` (key of a field that must be
 *   checked or filled in for this one to be editable on the settings screen).
 * - `required` (string[]): Field keys that must have a value for the provider to be usable.
 * - `required_if` (array): Field keys that must have a value when another field is enabled, as
 *   `field => condition field` pairs. For example `array( 'password' => 'auth' )`.
 * - `configure` (callable): Receives the `PHPMailer` instance and the resolved field values.
 * - `send` (callable): Optional, for providers that do not use SMTP. Receives the `PHPMailer` instance,
 *   ready to send, and the resolved field values, and delivers the email itself, usually with
 *   `wp_remote_request()` and `$phpmailer->Timeout` as timeout. Returns true, or a `WP_Error` on failure.
 *   It must never call `wp_mail()`. Declare API keys as `password` fields: their values are redacted
 *   from error messages.
 * - `check` (callable): Optional, for providers with `send`. Checks the credentials without sending an email,
 *   for the connection test. Receives the resolved field values and the timeout in seconds. Returns true, or
 *   a `WP_Error` on failure. Without it, the provider can only be tested with a test email.
 * - `rate_limits` (array): Optional default sending limits, see {@see Rate_Limits}. For example
 *   `array( 'per_second' => 2, 'per_minute' => 60 )`.
 *
 * A provider needs `configure`, `send` or both.
 *
 * @since 1.2.0
 */
class Provider_Registry {

	/**
	 * Slugs of the providers that ship with the plugin.
	 *
	 * @since 1.3.0
	 */
	const BUILT_IN = array( 'smtp', 'google', 'brevo', 'werkmail', 'sendlayer', 'microsoft' );

	/**
	 * Returns all valid providers.
	 *
	 * @since 1.2.0
	 *
	 * @return array[] Providers keyed by slug.
	 */
	public function get_all(): array {
		/**
		 * Filters the available mail providers.
		 *
		 * @since 1.2.0
		 *
		 * @param array[] $providers Providers keyed by slug.
		 */
		$providers = apply_filters(
			'smtp_providers',
			array(
				'smtp'      => $this->get_generic_provider(),
				'google'    => ( new Providers\Google() )->get_provider(),
				'brevo'     => ( new Providers\Brevo() )->get_provider(),
				'werkmail'  => ( new Providers\Werkmail() )->get_provider(),
				'sendlayer' => ( new Providers\SendLayer() )->get_provider(),
				'microsoft' => ( new Providers\Microsoft() )->get_provider(),
			)
		);

		if ( ! is_array( $providers ) ) {
			return array();
		}

		$valid = array();
		foreach ( $providers as $slug => $provider ) {
			if ( ! is_string( $slug ) || '' === $slug || ! is_array( $provider ) ) {
				continue;
			}
			if ( empty( $provider['label'] ) || ! is_string( $provider['label'] ) ) {
				continue;
			}
			$provider['configure'] = $provider['configure'] ?? null;
			$provider['send']      = $provider['send'] ?? null;
			$provider['check']     = isset( $provider['check'] ) && is_callable( $provider['check'] ) ? $provider['check'] : null;
			if ( ( null !== $provider['configure'] && ! is_callable( $provider['configure'] ) )
				|| ( null !== $provider['send'] && ! is_callable( $provider['send'] ) )
				|| ( null === $provider['configure'] && null === $provider['send'] ) ) {
				continue;
			}

			$provider['fields']      = isset( $provider['fields'] ) && is_array( $provider['fields'] ) ? $provider['fields'] : array();
			$provider['required']    = isset( $provider['required'] ) && is_array( $provider['required'] ) ? $provider['required'] : array();
			$provider['required_if'] = isset( $provider['required_if'] ) && is_array( $provider['required_if'] ) ? $provider['required_if'] : array();
			$provider['rate_limits'] = Rate_Limits::normalize( $provider['rate_limits'] ?? array() );
			$provider['description'] = isset( $provider['description'] ) && is_string( $provider['description'] ) ? $provider['description'] : '';

			$valid[ $slug ] = $provider;
		}

		return $valid;
	}

	/**
	 * Returns a single provider.
	 *
	 * @since 1.2.0
	 *
	 * @param string $slug Provider slug.
	 * @return array|null Provider definition, or null when unknown.
	 */
	public function get( string $slug ): ?array {
		$providers = $this->get_all();

		return $providers[ $slug ] ?? null;
	}

	/**
	 * Returns the slug of the provider used when none is saved.
	 *
	 * @since 1.2.0
	 *
	 * @return string Provider slug, or an empty string when there are no providers.
	 */
	public function get_default_slug(): string {
		$providers = $this->get_all();

		if ( isset( $providers['smtp'] ) ) {
			return 'smtp';
		}

		$slugs = array_keys( $providers );

		return (string) reset( $slugs );
	}

	/**
	 * Returns the built-in Generic SMTP provider.
	 *
	 * @since 1.2.0
	 *
	 * @return array Provider definition.
	 */
	private function get_generic_provider(): array {
		return array(
			'label'       => __( 'Generic SMTP', 'smtp' ),
			'description' => __( 'Send through the SMTP server of your host or email service, with its host, port and credentials.', 'smtp' ),
			'required'    => array( 'host' ),
			'required_if' => array(
				'username' => 'auth',
				'password' => 'auth',
			),
			'fields'      => array(
				'host'       => array(
					'label'    => __( 'Host', 'smtp' ),
					'type'     => 'text',
					'constant' => 'SMTP_HOST',
				),
				'port'       => array(
					'label'    => __( 'Port', 'smtp' ),
					'type'     => 'number',
					'default'  => 587,
					'max'      => 65535,
					'constant' => 'SMTP_PORT',
				),
				'encryption' => array(
					'label'    => __( 'Encryption', 'smtp' ),
					'type'     => 'select',
					'default'  => 'tls',
					'constant' => 'SMTP_ENCRYPTION',
					'options'  => array(
						'none' => __( 'None', 'smtp' ),
						'ssl'  => __( 'SSL', 'smtp' ),
						'tls'  => __( 'TLS (STARTTLS)', 'smtp' ),
					),
				),
				'auth'       => array(
					'label'       => __( 'Authentication', 'smtp' ),
					'type'        => 'checkbox',
					'default'     => true,
					'constant'    => 'SMTP_AUTH',
					'description' => __( 'Use a username and password to authenticate.', 'smtp' ),
				),
				'username'   => array(
					'label'      => __( 'Username', 'smtp' ),
					'type'       => 'text',
					'constant'   => 'SMTP_USER',
					'enabled_by' => 'auth',
				),
				'password'   => array(
					'label'      => __( 'Password', 'smtp' ),
					'type'       => 'password',
					'constant'   => 'SMTP_PASSWORD',
					'enabled_by' => 'auth',
				),
			),
			'configure'   => array( $this, 'configure_generic' ),
		);
	}

	/**
	 * Configures PHPMailer for the Generic SMTP provider.
	 *
	 * @since 1.2.0
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer PHPMailer instance.
	 * @param array                          $values    Resolved field values.
	 */
	public function configure_generic( $phpmailer, array $values ) {
		// PHPMailer property names are not snake_case.
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$phpmailer->isSMTP();
		$phpmailer->Host = $values['host'];
		$phpmailer->Port = (int) $values['port'];

		if ( 'none' === $values['encryption'] ) {
			$phpmailer->SMTPSecure  = '';
			$phpmailer->SMTPAutoTLS = false;
		} else {
			$phpmailer->SMTPSecure = $values['encryption'];
		}

		$phpmailer->SMTPAuth = (bool) $values['auth'];
		if ( $phpmailer->SMTPAuth ) {
			$phpmailer->Username = $values['username'];
			$phpmailer->Password = $values['password'];
		}
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}
}
