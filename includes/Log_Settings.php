<?php
/**
 * Class WordPress\SMTP\Log_Settings
 *
 * @package smtp
 */

namespace WordPress\SMTP;

/**
 * Reads and sanitizes the settings of the email log.
 *
 * The number of days to keep entries for, and whether the message body is stored. They apply to the
 * whole site, not to one connection, so they are not part of `Settings`.
 *
 * @since 1.3.0
 */
class Log_Settings {

	/**
	 * Name of the option that stores the log settings.
	 *
	 * @since 1.3.0
	 */
	const OPTION = 'smtp_log_settings';

	/**
	 * Name of the constant that defines the retention in `wp-config.php`.
	 *
	 * @since 1.3.0
	 */
	const RETENTION_CONSTANT = 'SMTP_LOG_RETENTION_DAYS';

	/**
	 * Name of the constant that defines whether the message body is stored, in `wp-config.php`.
	 *
	 * @since 1.4.0
	 */
	const CONTENT_CONSTANT = 'SMTP_LOG_CONTENT';

	/**
	 * Store no message body. The default.
	 *
	 * @since 1.4.0
	 */
	const CONTENT_OFF = 'off';

	/**
	 * Store the message body of failed emails only.
	 *
	 * @since 1.4.0
	 */
	const CONTENT_FAILED = 'failed';

	/**
	 * Name of the constant that defines how long a message body is kept, in `wp-config.php`.
	 *
	 * @since 1.4.0
	 */
	const CONTENT_RETENTION_CONSTANT = 'SMTP_LOG_CONTENT_RETENTION_DAYS';

	/**
	 * Default number of days a message body is kept.
	 *
	 * @since 1.4.0
	 */
	const DEFAULT_CONTENT_RETENTION_DAYS = 7;

	/**
	 * Longest number of days a message body is kept.
	 *
	 * @since 1.4.0
	 */
	const MAX_CONTENT_RETENTION_DAYS = 30;

	/**
	 * Name of the constant that is checked.
	 *
	 * @since 1.3.0
	 * @var string
	 */
	private $constant;

	/**
	 * Name of the constant that defines the content mode.
	 *
	 * @since 1.4.0
	 * @var string
	 */
	private $content_constant;

	/**
	 * Name of the constant that defines how long a message body is kept.
	 *
	 * @since 1.4.0
	 * @var string
	 */
	private $content_retention_constant;

	/**
	 * Constructor.
	 *
	 * @since 1.3.0
	 * @since 1.4.0 Added the `$content_constant` and `$content_retention_constant` parameters.
	 *
	 * @param string $constant         Optional. Constant that defines the retention. Default `SMTP_LOG_RETENTION_DAYS`, other names are for tests.
	 * @param string $content_constant Optional. Constant that defines the content mode. Default `SMTP_LOG_CONTENT`, other names are for tests.
	 * @param string $content_retention_constant Optional. Constant that defines how long a body is kept. Default `SMTP_LOG_CONTENT_RETENTION_DAYS`, other names are for tests.
	 */
	public function __construct( string $constant = self::RETENTION_CONSTANT, string $content_constant = self::CONTENT_CONSTANT, string $content_retention_constant = self::CONTENT_RETENTION_CONSTANT ) {
		$this->constant                   = $constant;
		$this->content_constant           = $content_constant;
		$this->content_retention_constant = $content_retention_constant;
	}

	/**
	 * Returns the content modes.
	 *
	 * @since 1.4.0
	 *
	 * @return string[] Mode slugs.
	 */
	public static function get_content_modes(): array {
		return array( self::CONTENT_OFF, self::CONTENT_FAILED );
	}

	/**
	 * Whether the content mode is defined by a constant.
	 *
	 * @since 1.4.0
	 *
	 * @return bool True when locked by a constant.
	 */
	public function is_content_locked(): bool {
		return defined( $this->content_constant );
	}

	/**
	 * Returns whether the message body is stored: `off` or `failed`.
	 *
	 * Order: constant, saved value, `off`. A value that is not a mode, in the constant too, means `off`,
	 * so a typo never starts storing email.
	 *
	 * @since 1.4.0
	 *
	 * @return string Mode slug.
	 */
	public function get_content_mode(): string {
		if ( $this->is_content_locked() ) {
			$mode = constant( $this->content_constant );
		} else {
			$saved = get_option( self::OPTION, array() );
			$mode  = is_array( $saved ) && isset( $saved['content'] ) ? $saved['content'] : self::CONTENT_OFF;
		}

		return is_string( $mode ) && in_array( $mode, self::get_content_modes(), true ) ? $mode : self::CONTENT_OFF;
	}

	/**
	 * Returns where the content mode comes from.
	 *
	 * @since 1.4.0
	 *
	 * @return string One of `constant`, `database` or `default`.
	 */
	public function get_content_source(): string {
		if ( $this->is_content_locked() ) {
			return 'constant';
		}

		$saved = get_option( self::OPTION, array() );

		return is_array( $saved ) && isset( $saved['content'] ) ? 'database' : 'default';
	}

	/**
	 * Whether the content retention is defined by a constant.
	 *
	 * @since 1.4.0
	 *
	 * @return bool True when locked by a constant.
	 */
	public function is_content_retention_locked(): bool {
		return defined( $this->content_retention_constant );
	}

	/**
	 * Returns the number of days a stored message body is kept. The log entry stays after that.
	 *
	 * Order: constant, saved value, 7. Always between 1 and 30.
	 *
	 * @since 1.4.0
	 *
	 * @return int Number of days.
	 */
	public function get_content_retention_days(): int {
		if ( $this->is_content_retention_locked() ) {
			return $this->limit_content_days( constant( $this->content_retention_constant ) );
		}

		$saved = get_option( self::OPTION, array() );

		return $this->limit_content_days( is_array( $saved ) ? ( $saved['content_retention_days'] ?? null ) : null );
	}

	/**
	 * Returns where the content retention comes from.
	 *
	 * @since 1.4.0
	 *
	 * @return string One of `constant`, `database` or `default`.
	 */
	public function get_content_retention_source(): string {
		if ( $this->is_content_retention_locked() ) {
			return 'constant';
		}

		$saved = get_option( self::OPTION, array() );

		return is_array( $saved ) && isset( $saved['content_retention_days'] ) ? 'database' : 'default';
	}

	/**
	 * Keeps a number of days for message bodies in its limits.
	 *
	 * @since 1.4.0
	 *
	 * @param mixed $days Number of days from a constant, the option or a form.
	 * @return int The days, 30 at most. The default for anything but a whole number above 0.
	 */
	private function limit_content_days( $days ): int {
		if ( ! is_scalar( $days ) || ! preg_match( '/^\d+$/', trim( (string) $days ) ) || (int) $days < 1 ) {
			return self::DEFAULT_CONTENT_RETENTION_DAYS;
		}

		return min( (int) $days, self::MAX_CONTENT_RETENTION_DAYS );
	}

	/**
	 * Whether the retention is defined by a constant.
	 *
	 * @since 1.3.0
	 *
	 * @return bool True when locked by a constant.
	 */
	public function is_locked(): bool {
		return defined( $this->constant );
	}

	/**
	 * Returns the configured number of days, before the `smtp_log_retention_days` filter.
	 *
	 * Order: constant, saved value, default. `0` keeps entries forever. A constant that is not
	 * a whole number of days, 0 or more, falls back to the default, so a typo never stops the purge.
	 *
	 * @since 1.3.0
	 *
	 * @return int Number of days.
	 */
	public function get_configured_days(): int {
		if ( $this->is_locked() ) {
			$days = constant( $this->constant );

			if ( is_int( $days ) && $days >= 0 ) {
				return $days;
			}

			return is_string( $days ) && ctype_digit( $days ) ? (int) $days : Logger::DEFAULT_RETENTION_DAYS;
		}

		$saved = get_option( self::OPTION, array() );

		if ( is_array( $saved ) && isset( $saved['retention_days'] ) ) {
			return max( 0, (int) $saved['retention_days'] );
		}

		return Logger::DEFAULT_RETENTION_DAYS;
	}

	/**
	 * Returns the number of days entries are kept, which is what the purge uses.
	 *
	 * The filter runs last, so code can still override the constant and the saved value.
	 *
	 * @since 1.3.0
	 *
	 * @return int Number of days. `0` or less means entries are not deleted.
	 */
	public function get_retention_days(): int {
		/**
		 * Filters the number of days email log entries are kept.
		 *
		 * @since 1.2.0
		 * @since 1.3.0 Receives the days set by the `SMTP_LOG_RETENTION_DAYS` constant or the settings screen.
		 *
		 * @param int $days Number of days. Default 30. `0` or less keeps entries forever.
		 */
		return (int) apply_filters( 'smtp_log_retention_days', $this->get_configured_days() );
	}

	/**
	 * Returns where the configured number of days comes from.
	 *
	 * @since 1.3.0
	 *
	 * @return string One of `constant`, `database` or `default`.
	 */
	public function get_source(): string {
		if ( $this->is_locked() ) {
			return 'constant';
		}

		$saved = get_option( self::OPTION, array() );

		return is_array( $saved ) && isset( $saved['retention_days'] ) ? 'database' : 'default';
	}

	/**
	 * Sanitizes the submitted settings.
	 *
	 * A value defined by the constant is never saved, so removing the constant brings back what was saved before.
	 *
	 * @since 1.3.0
	 * @since 1.4.0 Keeps the saved value when the field was not submitted.
	 *
	 * @param mixed $input Submitted value.
	 * @return array Value to save.
	 */
	public function sanitize( $input ): array {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();

		// The option is part of the main settings form, and options.php passes null when the field is missing from it.
		if ( null === $input ) {
			return $saved;
		}

		$input = is_array( $input ) ? $input : array();

		// A value defined by a constant keeps what was saved.
		$content = $saved['content'] ?? null;
		if ( ! $this->is_content_locked() && isset( $input['content'] ) ) {
			$submitted = is_string( $input['content'] ) ? $input['content'] : '';
			$content   = in_array( $submitted, self::get_content_modes(), true ) ? $submitted : self::CONTENT_OFF;
		}

		$content_days = $saved['content_retention_days'] ?? null;
		if ( ! $this->is_content_retention_locked() && isset( $input['content_retention_days'] ) ) {
			$content_days = $this->limit_content_days( $input['content_retention_days'] );
		}

		$content_values = array_filter(
			array(
				'content'                => $content,
				'content_retention_days' => $content_days,
			),
			static function ( $value ) {
				return null !== $value;
			}
		);

		if ( $this->is_locked() ) {
			return array_merge( $saved, $content_values );
		}

		$days = isset( $input['retention_days'] ) ? $input['retention_days'] : '';

		// Anything but a whole number of days, including a negative one, goes back to the default.
		if ( ! is_scalar( $days ) || ! preg_match( '/^\d{1,5}$/', trim( (string) $days ) ) ) {
			add_settings_error(
				self::OPTION,
				'smtp_invalid_retention',
				sprintf(
					/* translators: %d: default number of days */
					__( 'The number of days to keep log entries must be a whole number, 0 or more. It was reset to %d.', 'smtp' ),
					Logger::DEFAULT_RETENTION_DAYS
				)
			);
			$days = Logger::DEFAULT_RETENTION_DAYS;
		}

		return array( 'retention_days' => (int) $days ) + $content_values;
	}

	/**
	 * Saves the number of days, for WP-CLI.
	 *
	 * @since 1.3.0
	 *
	 * @param int $days Number of days. `0` keeps entries forever.
	 */
	public function update( int $days ) {
		$saved                   = get_option( self::OPTION, array() );
		$saved                   = is_array( $saved ) ? $saved : array();
		$saved['retention_days'] = max( 0, $days );

		update_option( self::OPTION, $saved );
	}

	/**
	 * Saves the number of days a message body is kept, for WP-CLI.
	 *
	 * @since 1.4.0
	 *
	 * @param int $days Number of days, 1 to 30.
	 */
	public function update_content_retention( int $days ) {
		$saved                           = get_option( self::OPTION, array() );
		$saved                           = is_array( $saved ) ? $saved : array();
		$saved['content_retention_days'] = $this->limit_content_days( $days );

		update_option( self::OPTION, $saved );
	}

	/**
	 * Saves the content mode, for WP-CLI.
	 *
	 * @since 1.4.0
	 *
	 * @param string $mode One of the content modes. Anything else is saved as `off`.
	 */
	public function update_content_mode( string $mode ) {
		$saved            = get_option( self::OPTION, array() );
		$saved            = is_array( $saved ) ? $saved : array();
		$saved['content'] = in_array( $mode, self::get_content_modes(), true ) ? $mode : self::CONTENT_OFF;

		update_option( self::OPTION, $saved );
	}
}
