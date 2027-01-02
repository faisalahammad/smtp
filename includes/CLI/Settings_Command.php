<?php
/**
 * Class WordPress\SMTP\CLI\Settings_Command
 *
 * @package smtp
 */

namespace WordPress\SMTP\CLI;

use WordPress\SMTP\Log_Settings;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Settings;

/**
 * Changes the SMTP settings.
 *
 * @since 1.2.0
 */
class Settings_Command {

	/**
	 * Value of a password field that asks for it to be read from STDIN.
	 *
	 * @since 1.2.0
	 */
	const READ_FROM_STDIN = '-';

	/**
	 * Setting key of the number of days email log entries are kept.
	 *
	 * @since 1.3.0
	 */
	const LOG_RETENTION_KEY = 'log_retention_days';

	/**
	 * Setting key of the Store email content mode: `off` or `failed`.
	 *
	 * @since 1.4.0
	 */
	const LOG_CONTENT_KEY = 'log_content';

	/**
	 * Setting key of the number of days a stored message is kept.
	 *
	 * @since 1.4.0
	 */
	const LOG_CONTENT_RETENTION_KEY = 'log_content_retention_days';

	/**
	 * Settings.
	 *
	 * @since 1.2.0
	 * @var Settings
	 */
	private $settings;

	/**
	 * Provider registry.
	 *
	 * @since 1.2.0
	 * @var Provider_Registry
	 */
	private $registry;

	/**
	 * Stream that secrets are read from.
	 *
	 * @since 1.2.0
	 * @var resource
	 */
	private $input;

	/**
	 * Log settings.
	 *
	 * @since 1.3.0
	 * @var Log_Settings
	 */
	private $log_settings;

	/**
	 * Constructor.
	 *
	 * @since 1.2.0
	 *
	 * @param Settings          $settings Settings.
	 * @param Provider_Registry $registry Provider registry.
	 * @param resource|null     $input    Stream that secrets are read from. Defaults to STDIN.
	 * @param Log_Settings|null $log_settings Optional. Log settings. Default the stored settings.
	 */
	public function __construct( Settings $settings, Provider_Registry $registry, $input = null, ?Log_Settings $log_settings = null ) {
		$this->settings     = $settings;
		$this->registry     = $registry;
		$this->input        = $input ?? STDIN;
		$this->log_settings = $log_settings ?? new Log_Settings();
	}

	/**
	 * Changes one or more settings and keeps the others.
	 *
	 * Nothing is saved when any of the values is not valid.
	 *
	 * Passwords cannot be passed as arguments, since those end up in the shell history.
	 * Use `-` as the value to read the password from STDIN, or to get a hidden prompt in a terminal.
	 * An empty value is not accepted, use `--remove-secret` to delete a saved password.
	 *
	 * ## OPTIONS
	 *
	 * [<setting>...]
	 * : One or more settings, as `key=value`. See `wp smtp status` for the keys. `log_retention_days` is the number of days to keep email log entries, `0` keeps them forever. `log_content` is `off` or `failed`, whether the message of a failed email is stored in the log. `log_content_retention_days` is the number of days that message is kept, 1 to 30.
	 *
	 * [--remove-secret=<keys>]
	 * : Comma-separated keys of the saved passwords to delete.
	 *
	 * ## EXAMPLES
	 *
	 *     wp smtp settings set host=smtp.example.com port=587 encryption=tls username=me@example.com
	 *     printf '%s' "$SMTP_PASSWORD" | wp smtp settings set password=-
	 *     wp smtp settings set auth=no --remove-secret=password
	 *     wp smtp settings set rate_limit_per_hour=
	 *     wp smtp settings set from_email=me@example.com from_name="My site" force_from_email=yes force_from_name=yes
	 *     wp smtp settings set log_retention_days=90
	 *     wp smtp settings set log_content=failed
	 *
	 * @since 1.2.0
	 * @since 1.3.0 Added `--remove-secret` and `log_retention_days`.
	 * @since 1.4.0 Added `log_content` and `log_content_retention_days`.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function set( $args, $assoc_args = array() ) {
		$remove = $this->parse_removals( $assoc_args );
		$input  = $this->parse( $args );
		$slug   = $this->settings->get_provider_slug();
		$days   = null;
		$mode   = null;
		$kept   = null;

		if ( ! $input && ! $remove ) {
			\WP_CLI::error( __( 'Nothing to change. Pass at least one key=value setting or --remove-secret=<key>.', 'smtp' ) );
		}

		if ( isset( $input[ self::LOG_RETENTION_KEY ] ) ) {
			$days = $this->validate_retention( $input[ self::LOG_RETENTION_KEY ] );
			unset( $input[ self::LOG_RETENTION_KEY ] );
		}

		if ( isset( $input[ self::LOG_CONTENT_KEY ] ) ) {
			$mode = $this->validate_content_mode( $input[ self::LOG_CONTENT_KEY ] );
			unset( $input[ self::LOG_CONTENT_KEY ] );
		}

		if ( isset( $input[ self::LOG_CONTENT_RETENTION_KEY ] ) ) {
			$kept = $this->validate_content_retention( $input[ self::LOG_CONTENT_RETENTION_KEY ] );
			unset( $input[ self::LOG_CONTENT_RETENTION_KEY ] );
		}

		if ( isset( $input['provider'] ) ) {
			if ( null === $this->registry->get( $input['provider'] ) ) {
				/* translators: %s: provider slug */
				\WP_CLI::error( sprintf( __( 'Unknown provider "%s".', 'smtp' ), $input['provider'] ) );
			}
			$slug = $input['provider'];
		}

		$fields = $this->settings->get_fields( $slug );
		$values = array();
		$secret = '';

		foreach ( $input as $key => $value ) {
			if ( 'provider' === $key ) {
				$values[ $key ] = $value;
				continue;
			}

			if ( ! isset( $fields[ $key ] ) ) {
				/* translators: 1: setting key, 2: comma-separated list of setting keys */
				\WP_CLI::error( sprintf( __( 'Unknown setting "%1$s". Available settings: %2$s.', 'smtp' ), $key, implode( ', ', array_merge( array_keys( $fields ), array( self::LOG_RETENTION_KEY, self::LOG_CONTENT_KEY, self::LOG_CONTENT_RETENTION_KEY ) ) ) ) );
			}

			$this->assert_not_locked( $key, $fields[ $key ] );

			$values[ $key ] = $this->validate( $key, $value, $fields[ $key ] );

			if ( 'password' === $fields[ $key ]['type'] ) {
				if ( '' !== $secret ) {
					\WP_CLI::error( __( 'Only one password can be read from STDIN at a time.', 'smtp' ) );
				}
				$secret = $key;
			}
		}

		foreach ( $remove as $key ) {
			if ( ! isset( $fields[ $key ] ) || 'password' !== $fields[ $key ]['type'] ) {
				$passwords = array_keys( wp_list_filter( $fields, array( 'type' => 'password' ) ) );

				// The rejected key is not printed, since it could be a password passed by mistake.
				/* translators: %s: comma-separated list of setting keys */
				\WP_CLI::error( sprintf( __( '--remove-secret only accepts the keys of passwords. Available keys: %s.', 'smtp' ), implode( ', ', $passwords ) ) );
			}

			$this->assert_not_locked( $key, $fields[ $key ] );

			if ( isset( $values[ $key ] ) ) {
				/* translators: %s: setting key */
				\WP_CLI::error( sprintf( __( 'The setting "%s" cannot be set and removed at the same time.', 'smtp' ), $key ) );
			}

			$values['remove_secrets'][ $key ] = true;
		}

		// Read last, so nothing is asked when another argument is not valid.
		if ( '' !== $secret ) {
			$values[ $secret ] = $this->read_secret( $fields[ $secret ]['label'] );
		}

		// Nothing is saved before every value was validated.
		if ( null !== $days ) {
			$this->log_settings->update( $days );
		}

		if ( null !== $mode ) {
			$this->log_settings->update_content_mode( $mode );
		}

		if ( null !== $kept ) {
			$this->log_settings->update_content_retention( $kept );
		}

		if ( array() !== $values ) {
			$this->settings->update( $values );

			if ( ! $this->settings->is_configured() ) {
				\WP_CLI::warning( __( 'The provider is still missing required settings, so emails are not sent through it yet.', 'smtp' ) );
			}
		}

		\WP_CLI::success( __( 'Settings saved.', 'smtp' ) );
	}

	/**
	 * Validates the number of days to keep log entries.
	 *
	 * @since 1.3.0
	 *
	 * @param string $value Value from the command line.
	 * @return int Number of days.
	 */
	private function validate_retention( string $value ): int {
		if ( $this->log_settings->is_locked() ) {
			/* translators: 1: setting key, 2: constant name */
			\WP_CLI::error( sprintf( __( 'The setting "%1$s" is defined by the constant %2$s.', 'smtp' ), self::LOG_RETENTION_KEY, Log_Settings::RETENTION_CONSTANT ) );
		}

		if ( ! ctype_digit( $value ) || strlen( $value ) > 5 ) {
			/* translators: %s: setting key */
			\WP_CLI::error( sprintf( __( 'Invalid value for "%s".', 'smtp' ), self::LOG_RETENTION_KEY ) );
		}

		return (int) $value;
	}

	/**
	 * Validates the Store email content mode.
	 *
	 * @since 1.4.0
	 *
	 * @param string $value Value from the command line.
	 * @return string Mode slug.
	 */
	private function validate_content_mode( string $value ): string {
		if ( $this->log_settings->is_content_locked() ) {
			/* translators: 1: setting key, 2: constant name */
			\WP_CLI::error( sprintf( __( 'The setting "%1$s" is defined by the constant %2$s.', 'smtp' ), self::LOG_CONTENT_KEY, Log_Settings::CONTENT_CONSTANT ) );
		}

		if ( ! in_array( $value, Log_Settings::get_content_modes(), true ) ) {
			/* translators: 1: setting key, 2: comma-separated list of values */
			\WP_CLI::error( sprintf( __( 'Invalid value for "%1$s". Use one of: %2$s.', 'smtp' ), self::LOG_CONTENT_KEY, implode( ', ', Log_Settings::get_content_modes() ) ) );
		}

		return $value;
	}

	/**
	 * Validates the number of days to keep a stored message.
	 *
	 * @since 1.4.0
	 *
	 * @param string $value Value from the command line.
	 * @return int Number of days.
	 */
	private function validate_content_retention( string $value ): int {
		if ( $this->log_settings->is_content_retention_locked() ) {
			/* translators: 1: setting key, 2: constant name */
			\WP_CLI::error( sprintf( __( 'The setting "%1$s" is defined by the constant %2$s.', 'smtp' ), self::LOG_CONTENT_RETENTION_KEY, Log_Settings::CONTENT_RETENTION_CONSTANT ) );
		}

		if ( ! ctype_digit( $value ) || (int) $value < 1 || (int) $value > Log_Settings::MAX_CONTENT_RETENTION_DAYS ) {
			/* translators: %s: setting key */
			\WP_CLI::error( sprintf( __( 'Invalid value for "%s".', 'smtp' ), self::LOG_CONTENT_RETENTION_KEY ) );
		}

		return (int) $value;
	}

	/**
	 * Splits `key=value` arguments.
	 *
	 * @since 1.2.0
	 *
	 * @param string[] $args Positional arguments.
	 * @return array Values keyed by setting key.
	 */
	private function parse( array $args ): array {
		$input = array();

		foreach ( $args as $arg ) {
			$parts = explode( '=', $arg, 2 );

			if ( 2 !== count( $parts ) || '' === $parts[0] ) {
				/* translators: %s: command line argument */
				\WP_CLI::error( sprintf( __( 'Invalid argument "%s". Use key=value.', 'smtp' ), $parts[0] ) );
			}

			$input[ $parts[0] ] = $parts[1];
		}

		return $input;
	}

	/**
	 * Returns the keys given to `--remove-secret`.
	 *
	 * @since 1.3.0
	 *
	 * @param array $assoc_args Associative arguments.
	 * @return string[] Setting keys, empty when the flag is not used.
	 */
	private function parse_removals( array $assoc_args ): array {
		if ( ! array_key_exists( 'remove-secret', $assoc_args ) ) {
			return array();
		}

		// WP-CLI passes a boolean when the flag has no value.
		if ( ! is_string( $assoc_args['remove-secret'] ) ) {
			\WP_CLI::error( __( 'Use --remove-secret=<key>.', 'smtp' ) );
		}

		return explode( ',', $assoc_args['remove-secret'] );
	}

	/**
	 * Fails when a setting is defined by a constant.
	 *
	 * @since 1.3.0
	 *
	 * @param string $key   Setting key.
	 * @param array  $field Normalized field.
	 */
	private function assert_not_locked( string $key, array $field ) {
		if ( $this->settings->is_locked( $field ) ) {
			/* translators: 1: setting key, 2: constant name */
			\WP_CLI::error( sprintf( __( 'The setting "%1$s" is defined by the constant %2$s.', 'smtp' ), $key, $field['constant'] ) );
		}
	}

	/**
	 * Validates a value, since Settings::sanitize() would silently replace an invalid one.
	 *
	 * @since 1.2.0
	 *
	 * @param string $key   Setting key.
	 * @param string $value Value from the command line.
	 * @param array  $field Normalized field.
	 * @return string|bool Value to save.
	 */
	private function validate( string $key, string $value, array $field ) {
		$valid = true;

		switch ( $field['type'] ) {
			case 'password':
				if ( self::READ_FROM_STDIN !== $value ) {
					/* translators: %s: setting key */
					\WP_CLI::error( sprintf( __( 'Passwords cannot be passed as arguments. Use exactly %s=- to enter it at a hidden prompt, or pipe it through STDIN.', 'smtp' ), $key ) );
				}
				break;

			case 'checkbox':
				$value = '' === $value ? null : filter_var( $value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
				$valid = null !== $value;
				break;

			case 'select':
				$valid = isset( $field['options'][ $value ] );
				break;

			case 'number':
				// Like on the settings screen, a number without a default, such as a sending limit, can be empty.
				if ( '' === $value && '' === $field['default'] ) {
					break;
				}

				$valid = ctype_digit( $value ) && (int) $value > 0 && ( (int) $field['max'] <= 0 || (int) $value <= (int) $field['max'] );
				break;

			case 'email':
				$valid = '' === $value || is_email( $value );
				break;
		}

		if ( ! $valid ) {
			/* translators: %s: setting key */
			\WP_CLI::error( sprintf( __( 'Invalid value for "%s".', 'smtp' ), $key ) );
		}

		return $value;
	}

	/**
	 * Reads a secret, with a hidden prompt in a terminal.
	 *
	 * @since 1.2.0
	 *
	 * @param string $label Field label.
	 * @return string Secret.
	 */
	private function read_secret( string $label ): string {
		if ( stream_isatty( $this->input ) ) {
			return \cli\prompt( $label, false, ': ', true );
		}

		$line   = fgets( $this->input );
		$secret = false === $line ? '' : rtrim( $line, "\r\n" );

		if ( '' === $secret ) {
			\WP_CLI::error( __( 'No password received on STDIN.', 'smtp' ) );
		}

		return $secret;
	}
}
