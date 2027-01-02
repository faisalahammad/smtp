<?php
/**
 * Class WordPress\SMTP\Settings
 *
 * @package smtp
 */

namespace WordPress\SMTP;

/**
 * Reads, resolves and sanitizes the plugin settings.
 *
 * Values defined through constants always win over saved values.
 *
 * An instance reads either the settings of the default connection, or the ones of another connection
 * when it is built with its ID. Constants only apply to the default connection, and the secrets of the
 * other connections are stored under their own keys.
 *
 * @since 1.2.0
 */
class Settings {

	/**
	 * Name of the option that stores the settings.
	 *
	 * @since 1.2.0
	 */
	const OPTION = 'smtp_settings';

	/**
	 * Name of the option that stores the version of the settings, set once they are upgraded.
	 *
	 * @since 1.3.0
	 */
	const VERSION_OPTION = 'smtp_settings_version';

	/**
	 * Version of the settings.
	 *
	 * @since 1.3.0
	 */
	const VERSION = '2';

	/**
	 * Provider registry.
	 *
	 * @since 1.2.0
	 * @var Provider_Registry
	 */
	private $registry;

	/**
	 * Credentials storage.
	 *
	 * @since 1.2.0
	 * @var Credentials
	 */
	private $credentials;

	/**
	 * ID of the connection these settings belong to, or an empty string for the default connection.
	 *
	 * @since 1.3.0
	 * @var string
	 */
	private $connection;

	/**
	 * Constructor.
	 *
	 * @since 1.2.0
	 *
	 * @param Provider_Registry $registry    Provider registry.
	 * @param Credentials       $credentials Credentials storage.
	 * @param string            $connection  Optional. Connection ID. Default empty, the default connection.
	 */
	public function __construct( Provider_Registry $registry, Credentials $credentials, string $connection = '' ) {
		$this->registry    = $registry;
		$this->credentials = $credentials;
		$this->connection  = Connections::DEFAULT_ID === $connection ? '' : $connection;
	}

	/**
	 * Returns the ID of the connection these settings belong to.
	 *
	 * @since 1.3.0
	 *
	 * @return string Connection ID, `default` for the default connection.
	 */
	public function get_connection_id(): string {
		return '' === $this->connection ? Connections::DEFAULT_ID : $this->connection;
	}

	/**
	 * Returns the slug of the active provider.
	 *
	 * @since 1.2.0
	 *
	 * @return string Provider slug.
	 */
	public function get_provider_slug(): string {
		$options = $this->get_saved_options();
		$slug    = isset( $options['provider'] ) && is_string( $options['provider'] ) ? $options['provider'] : '';

		if ( '' !== $slug && null !== $this->registry->get( $slug ) ) {
			return $slug;
		}

		return $this->registry->get_default_slug();
	}

	/**
	 * Returns the normalized fields of a provider plus the general fields.
	 *
	 * @since 1.2.0
	 *
	 * @param string $slug Provider slug. Defaults to the active provider.
	 * @return array[] Fields keyed by field key.
	 */
	public function get_fields( string $slug = '' ): array {
		if ( '' === $slug ) {
			$slug = $this->get_provider_slug();
		}

		return array_merge( $this->get_provider_fields( $slug ), self::normalize_fields( $this->get_general_fields() ) );
	}

	/**
	 * Returns the normalized fields of a provider, without the general fields.
	 *
	 * @since 1.3.0
	 *
	 * @param string $slug Provider slug.
	 * @return array[] Fields keyed by field key, empty for an unknown provider.
	 */
	public function get_provider_fields( string $slug ): array {
		$provider = $this->registry->get( $slug );

		return self::normalize_fields( $provider ? $provider['fields'] : array() );
	}

	/**
	 * Returns the resolved value of a field of any provider, also one that is not the active one.
	 *
	 * Values of another provider are not saved, so only constants and stored secrets are found.
	 *
	 * @since 1.3.0
	 *
	 * @param string $key   Field key.
	 * @param array  $field Normalized field.
	 * @return string|int|bool Field value.
	 */
	public function get_field_value( string $key, array $field ) {
		return $this->resolve( $key, $field );
	}

	/**
	 * Fills the missing keys of field definitions.
	 *
	 * @since 1.3.0
	 *
	 * @param array $fields Fields keyed by field key.
	 * @return array[] Normalized fields.
	 */
	private static function normalize_fields( array $fields ): array {
		foreach ( $fields as $key => $field ) {
			$fields[ $key ] = wp_parse_args(
				is_array( $field ) ? $field : array(),
				array(
					'label'          => $key,
					'type'           => 'text',
					'default'        => '',
					'options'        => array(),
					'description'    => '',
					'constant'       => '',
					'max'            => 0,
					'section'        => 'connection',
					'parent'         => '',
					'enabled_by'     => '',
					'disabled_by'    => '',
					'checkbox_label' => '',
				)
			);
		}

		return $fields;
	}

	/**
	 * Returns the resolved value of a field.
	 *
	 * @since 1.2.0
	 *
	 * @param string $key Field key.
	 * @return string|int|bool Field value, or an empty string for unknown fields.
	 */
	public function get( string $key ) {
		$fields = $this->get_fields();

		if ( ! isset( $fields[ $key ] ) ) {
			return '';
		}

		return $this->resolve( $key, $fields[ $key ] );
	}

	/**
	 * Returns the resolved values of the active provider fields.
	 *
	 * @since 1.2.0
	 *
	 * @return array Values keyed by field key.
	 */
	public function get_provider_values(): array {
		$provider = $this->registry->get( $this->get_provider_slug() );
		$fields   = $this->get_fields();
		$values   = array();

		if ( ! $provider ) {
			return $values;
		}

		foreach ( array_keys( $provider['fields'] ) as $key ) {
			$values[ $key ] = $this->resolve( $key, $fields[ $key ] );
		}

		return $values;
	}

	/**
	 * Whether the active provider has everything it needs to send mail.
	 *
	 * @since 1.2.0
	 *
	 * @return bool True when mail should be sent through the provider.
	 */
	public function is_configured(): bool {
		$provider = $this->registry->get( $this->get_provider_slug() );

		if ( ! $provider ) {
			return false;
		}

		$values = $this->get_provider_values();
		foreach ( $provider['required'] as $key ) {
			if ( empty( $values[ $key ] ) ) {
				return false;
			}
		}

		foreach ( $provider['required_if'] as $key => $condition ) {
			if ( ! empty( $values[ $condition ] ) && '' === ( $values[ $key ] ?? '' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the value of a field is defined by a constant.
	 *
	 * @since 1.2.0
	 *
	 * @param array $field Normalized field.
	 * @return bool True when locked by a constant.
	 */
	public function is_locked( array $field ): bool {
		// Constants configure the default connection only, they would override every other one.
		return '' === $this->connection && '' !== $field['constant'] && defined( $field['constant'] );
	}

	/**
	 * Sanitizes the submitted settings.
	 *
	 * Secrets are never written to the settings option, they go to the credentials storage.
	 * A secret listed in `remove_secrets` is deleted when no new value is submitted.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 Accepts `remove_secrets`.
	 * @since 1.4.0 Keeps the saved email address when the submitted one is not valid.
	 *
	 * @param mixed $input Submitted settings.
	 * @return array Sanitized settings.
	 */
	public function sanitize( $input ): array {
		$input     = is_array( $input ) ? $input : array();
		$providers = $this->registry->get_all();
		$slug      = isset( $input['provider'] ) && is_string( $input['provider'] ) ? $input['provider'] : '';

		if ( ! isset( $providers[ $slug ] ) ) {
			$slug = $this->get_provider_slug();
		}

		$clean = array( 'provider' => $slug );

		foreach ( $this->get_fields( $slug ) as $key => $field ) {
			if ( $this->is_locked( $field ) ) {
				continue;
			}

			$raw = $input[ $key ] ?? null;

			switch ( $field['type'] ) {
				case 'checkbox':
					$clean[ $key ] = ! empty( $raw );
					break;

				case 'password':
					// An empty submission keeps the current secret, unless its removal was asked.
					if ( is_string( $raw ) && '' !== $raw ) {
						$this->credentials->set( $this->get_secret_key( $key ), $raw );
					} elseif ( ! empty( $input['remove_secrets'][ $key ] ) ) {
						$this->credentials->delete( $this->get_secret_key( $key ) );
					}
					break;

				case 'select':
					$clean[ $key ] = is_string( $raw ) && isset( $field['options'][ $raw ] ) ? $raw : $field['default'];
					break;

				case 'number':
					$number = absint( $raw );
					$max    = (int) $field['max'];
					$valid  = $number > 0 && ( $max <= 0 || $number <= $max );

					$clean[ $key ] = $valid ? $number : $field['default'];

					if ( ! $valid && null !== $raw && '' !== $raw ) {
						$this->report_reset( $key, $field );
					}
					break;

				case 'email':
					$email = $this->validate_email( is_string( $raw ) ? $raw : '' );

					// An invalid address keeps the current one, it is never saved as a different address.
					if ( null === $email ) {
						$email = (string) ( $this->get_saved_options()[ $key ] ?? '' );
						$this->report_invalid_email( $key, $field, (string) $raw );
					}

					$clean[ $key ] = $email;
					break;

				default:
					$clean[ $key ] = is_string( $raw ) ? sanitize_text_field( $raw ) : '';
			}
		}

		return $clean;
	}

	/**
	 * Saves some of the settings and keeps the others.
	 *
	 * Settings::sanitize() expects a complete form and resets whatever is missing, so the values are
	 * merged over the current ones first. Locked fields and secrets that are not passed are left alone.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 Accepts `remove_secrets`.
	 *
	 * @param array $values Values to change, keyed by field key. May include `provider` and
	 *                      `remove_secrets`, see Settings::sanitize().
	 */
	public function update( array $values ) {
		$slug = isset( $values['provider'] ) && is_string( $values['provider'] ) && null !== $this->registry->get( $values['provider'] )
			? $values['provider']
			: $this->get_provider_slug();

		$current = array( 'provider' => $slug );

		foreach ( $this->get_fields( $slug ) as $key => $field ) {
			if ( 'password' !== $field['type'] && ! $this->is_locked( $field ) ) {
				$current[ $key ] = $this->resolve( $key, $field );
			}
		}

		$this->store( $this->sanitize( array_merge( $current, $values ) ) );
	}

	/**
	 * Splits the `force_from` setting of version 1.2 into `force_from_email` and `force_from_name`.
	 *
	 * Runs once. Sites installed before version 1.3.0 keep the Return-Path chosen by their server, also
	 * when they are configured only with constants. Only new sites use the From email by default.
	 *
	 * Must run before `Log_Repository::maybe_upgrade()`, which creates the option that tells a new
	 * site from an existing one.
	 *
	 * @since 1.3.0
	 */
	public function maybe_upgrade() {
		if ( false !== get_option( self::VERSION_OPTION ) ) {
			return;
		}

		$saved   = get_option( self::OPTION );
		$options = is_array( $saved ) ? $saved : array();

		// Version 1.2 always saved `force_from`, so settings without it were saved by a later version.
		// Sites that use only constants saved no settings, but version 1.2 created their log table.
		$existing = array_key_exists( 'force_from', $options )
			|| ( false === $saved && false !== get_option( Log_Repository::DB_VERSION_OPTION ) );

		if ( $existing ) {
			$force = ! empty( $options['force_from'] );
			unset( $options['force_from'] );

			$options += array(
				'force_from_email' => $force,
				'force_from_name'  => $force,
				'return_path'      => false,
			);

			// The new value always differs from the saved one, so false means the write failed: try again later.
			if ( ! update_option( self::OPTION, $options ) ) {
				return;
			}
		}

		update_option( self::VERSION_OPTION, self::VERSION );
	}

	/**
	 * Returns where the value of a field comes from.
	 *
	 * @since 1.2.0
	 *
	 * @param string $key Field key.
	 * @return string One of `constant`, `database` or `default`. Empty for unknown fields.
	 */
	public function get_source( string $key ): string {
		$fields = $this->get_fields();

		if ( ! isset( $fields[ $key ] ) ) {
			return '';
		}

		if ( $this->is_locked( $fields[ $key ] ) ) {
			return 'constant';
		}

		if ( 'password' === $fields[ $key ]['type'] ) {
			return '' !== $this->credentials->get( $this->get_secret_key( $key ) ) ? 'database' : 'default';
		}

		return array_key_exists( $key, $this->get_saved_options() ) ? 'database' : 'default';
	}

	/**
	 * Returns the fields shared by every provider.
	 *
	 * @since 1.2.0
	 *
	 * @return array[] Fields keyed by field key.
	 */
	private function get_general_fields(): array {
		$fields = array(
			'from_email'       => array(
				'label'       => __( 'From email', 'smtp' ),
				'type'        => 'email',
				'constant'    => 'SMTP_FROM_EMAIL',
				'section'     => 'sender',
				'description' => sprintf(
					/* translators: %s: default From email address of WordPress, for example wordpress@example.com */
					__( 'Replaces the WordPress default address (%s). Leave empty to keep it.', 'smtp' ),
					Mailer::get_default_from_email()
				),
			),
			'force_from_email' => array(
				'label'       => __( 'Force From email', 'smtp' ),
				'type'        => 'checkbox',
				'default'     => false,
				'constant'    => 'SMTP_FORCE_FROM_EMAIL',
				'parent'      => 'from_email',
				'enabled_by'  => 'from_email',
				'description' => __( 'Also replace addresses set by other plugins', 'smtp' ),
			),
			'from_name'        => array(
				'label'       => __( 'From name', 'smtp' ),
				'type'        => 'text',
				'constant'    => 'SMTP_FROM_NAME',
				'section'     => 'sender',
				'description' => __( 'Replaces the default name "WordPress".', 'smtp' ),
			),
			'force_from_name'  => array(
				'label'       => __( 'Force From name', 'smtp' ),
				'type'        => 'checkbox',
				'default'     => false,
				'constant'    => 'SMTP_FORCE_FROM_NAME',
				'parent'      => 'from_name',
				'enabled_by'  => 'from_name',
				'description' => __( 'Also replace names set by other plugins', 'smtp' ),
			),
			'reply_to'         => array(
				'label'       => __( 'Reply-To', 'smtp' ),
				'type'        => 'email',
				'constant'    => 'SMTP_REPLY_TO',
				'section'     => 'replies',
				'description' => __( 'Used when an email has no Reply-To of its own. Leave empty to add none.', 'smtp' ),
			),
			'force_reply_to'   => array(
				'label'       => __( 'Force Reply-To', 'smtp' ),
				'type'        => 'checkbox',
				'default'     => false,
				'constant'    => 'SMTP_FORCE_REPLY_TO',
				'parent'      => 'reply_to',
				'enabled_by'  => 'reply_to',
				'description' => __( 'Also replace Reply-To addresses set by other plugins', 'smtp' ),
			),
			'reply_to_sender'  => array(
				'label'       => __( 'Keep the sender as Reply-To', 'smtp' ),
				'type'        => 'checkbox',
				'default'     => false,
				'constant'    => 'SMTP_REPLY_TO_SENDER',
				'parent'      => 'reply_to',
				// A forced Reply-To always wins, so the original sender would never be used.
				'enabled_by'  => 'force_from_email',
				'disabled_by' => 'force_reply_to',
				'description' => __( 'When the From email is replaced, reply to the original sender instead', 'smtp' ),
			),
			'return_path'      => array(
				'label'          => __( 'Return-Path', 'smtp' ),
				'type'           => 'checkbox',
				'default'        => true,
				'constant'       => 'SMTP_RETURN_PATH',
				'section'        => 'replies',
				'checkbox_label' => __( "Use each email's From address as Return-Path", 'smtp' ),
				'description'    => __( 'Bounces go to it and SPF checks match its domain.', 'smtp' ),
			),
		);

		return array_merge( $fields, Rate_Limits::get_override_fields() );
	}

	/**
	 * Resolves the value of a field: constant, then secret or saved option, then default.
	 *
	 * @since 1.2.0
	 *
	 * @param string $key   Field key.
	 * @param array  $field Normalized field.
	 * @return string|int|bool Field value.
	 */
	private function resolve( string $key, array $field ) {
		if ( $this->is_locked( $field ) ) {
			$value = $this->cast( constant( $field['constant'] ), $field );

			return 'select' === $field['type'] ? self::match_option( $value, $field ) : $value;
		}

		if ( 'password' === $field['type'] ) {
			return $this->credentials->get( $this->get_secret_key( $key ) );
		}

		$options = $this->get_saved_options();
		if ( array_key_exists( $key, $options ) ) {
			return $this->cast( $options[ $key ], $field );
		}

		return $this->cast( $field['default'], $field );
	}

	/**
	 * Returns the option of a select field that a constant stands for.
	 *
	 * Constants skip sanitize(), and PHPMailer compares the encryption with `ssl` and `tls` exactly: any
	 * other text, like `TLS`, only encrypts when the server offers it, and sends the password either way.
	 *
	 * @since 1.4.0
	 *
	 * @param string $value Value of the constant.
	 * @param array  $field Normalized field.
	 * @return string Matching option, ignoring case. An empty value is kept, any other one gives the default.
	 */
	private static function match_option( string $value, array $field ): string {
		if ( '' === $value || isset( $field['options'][ $value ] ) ) {
			return $value;
		}

		foreach ( array_keys( $field['options'] ) as $option ) {
			if ( 0 === strcasecmp( (string) $option, trim( $value ) ) ) {
				return (string) $option;
			}
		}

		return (string) $field['default'];
	}

	/**
	 * Casts a value to the type of its field.
	 *
	 * @since 1.2.0
	 *
	 * @param mixed $value Raw value.
	 * @param array $field Normalized field.
	 * @return string|int|bool Cast value.
	 */
	private function cast( $value, array $field ) {
		switch ( $field['type'] ) {
			case 'checkbox':
				// A constant can be the string "false", for example when it comes from an environment variable.
				return wp_validate_boolean( $value );
			case 'number':
				return (int) $value;
			default:
				return is_scalar( $value ) ? (string) $value : '';
		}
	}

	/**
	 * Tells the admin that an invalid number was replaced by its default.
	 *
	 * The settings screen shows it after saving. Settings::sanitize() can run twice when the option
	 * is first created, so the same message is only added once.
	 *
	 * @since 1.3.0
	 *
	 * @param string $key   Field key.
	 * @param array  $field Normalized field.
	 */
	private function report_reset( string $key, array $field ) {
		$message = (int) $field['max'] > 0
			/* translators: 1: field label, 2: highest allowed number, 3: default value */
			? sprintf( __( '%1$s must be a number between 1 and %2$d, so it was reset to %3$s.', 'smtp' ), $field['label'], (int) $field['max'], (string) $field['default'] )
			/* translators: 1: field label, 2: default value */
			: sprintf( __( '%1$s must be a positive number, so it was reset to %2$s.', 'smtp' ), $field['label'], (string) $field['default'] );

		$this->report_error( $key, $message );
	}

	/**
	 * Returns an email address the way it is saved, or null when it is not valid.
	 *
	 * This does not use sanitize_email(), which removes characters it does not know. The result
	 * can be a different, valid address.
	 *
	 * @since 1.4.0
	 *
	 * @param string $raw Submitted address.
	 * @return string|null Address with its domain in ASCII, an empty string when none was submitted, or null when it is not valid.
	 */
	private function validate_email( string $raw ): ?string {
		$email = trim( $raw );

		if ( '' === $email ) {
			return '';
		}

		$at     = (int) strrpos( $email, '@' );
		$domain = substr( $email, $at + 1 );

		// A domain with special characters is saved in the form that is used in the DNS, with an `xn--` label.
		if ( $at > 0 && preg_match( '/[^\x00-\x7F]/', $domain ) && function_exists( 'idn_to_ascii' ) ) {
			$email = substr( $email, 0, $at + 1 ) . idn_to_ascii( $domain, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46 );
		}

		// is_email() accepts a line break before the @.
		return ! preg_match( '/\s/', $email ) && is_email( $email ) ? $email : null;
	}

	/**
	 * Tells that an email address is not valid, so the saved one was kept.
	 *
	 * @since 1.4.0
	 *
	 * @param string $key   Field key.
	 * @param array  $field Normalized field.
	 * @param string $raw   Submitted address.
	 */
	private function report_invalid_email( string $key, array $field, string $raw ) {
		$this->report_error(
			$key,
			/* translators: 1: field label, 2: submitted email address */
			sprintf( __( '%1$s was not changed, because "%2$s" is not a valid email address.', 'smtp' ), $field['label'], esc_html( $raw ) )
		);
	}

	/**
	 * Adds a settings error for a field, once per request.
	 *
	 * @since 1.4.0
	 *
	 * @param string $key     Field key.
	 * @param string $message Error message, already escaped.
	 */
	private function report_error( string $key, string $message ) {
		// The function only exists in the admin.
		if ( ! function_exists( 'add_settings_error' ) ) {
			return;
		}

		$code = 'smtp_invalid_' . $key;
		foreach ( get_settings_errors( self::OPTION ) as $error ) {
			if ( $code === $error['code'] ) {
				return;
			}
		}

		add_settings_error( self::OPTION, $code, $message );
	}

	/**
	 * Returns the saved settings option.
	 *
	 * @since 1.2.0
	 *
	 * @return array Saved settings.
	 */
	private function get_saved_options(): array {
		if ( '' !== $this->connection ) {
			return Connections::get_stored_settings( $this->connection );
		}

		$options = get_option( self::OPTION, array() );

		return is_array( $options ) ? $options : array();
	}

	/**
	 * Saves sanitized settings.
	 *
	 * @since 1.3.0
	 *
	 * @param array $clean Sanitized settings.
	 */
	private function store( array $clean ) {
		if ( '' !== $this->connection ) {
			Connections::store_settings( $this->connection, $clean );
			return;
		}

		update_option( self::OPTION, $clean );
	}

	/**
	 * Returns the key a secret is stored under.
	 *
	 * @since 1.3.0
	 *
	 * @param string $key Field key.
	 * @return string Secret key.
	 */
	private function get_secret_key( string $key ): string {
		return '' === $this->connection ? $key : Connections::get_secret_prefix( $this->connection ) . $key;
	}
}
