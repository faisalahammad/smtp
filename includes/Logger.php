<?php
/**
 * Class WordPress\SMTP\Logger
 *
 * @package smtp
 */

namespace WordPress\SMTP;

/**
 * Records the outcome of every email sent through `wp_mail()`.
 *
 * Only metadata is stored, plus the message body of failed emails when the Store email content setting asks for it. Emails with
 * a login link never have their body stored. Attachments are never logged.
 *
 * @since 1.2.0
 */
class Logger {

	/**
	 * Default number of days log entries are kept.
	 *
	 * @since 1.2.0
	 */
	const DEFAULT_RETENTION_DAYS = 30;

	/**
	 * Log repository.
	 *
	 * @since 1.2.0
	 * @var Log_Repository
	 */
	private $repository;

	/**
	 * Delivery tracker.
	 *
	 * @since 1.2.0
	 * @var Delivery_Tracker
	 */
	private $tracker;

	/**
	 * Log settings.
	 *
	 * @since 1.3.0
	 * @var Log_Settings
	 */
	private $settings;

	/**
	 * Detects emails whose body is never stored.
	 *
	 * @since 1.4.0
	 * @var Protected_Emails
	 */
	private $protected_emails;

	/**
	 * Constructor.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 Added the `$settings` parameter.
	 * @since 1.4.0 Added the `$protected_emails` parameter.
	 *
	 * @param Log_Repository        $repository       Log repository.
	 * @param Delivery_Tracker      $tracker          Delivery tracker.
	 * @param Log_Settings|null     $settings         Optional. Log settings. Default the stored settings.
	 * @param Protected_Emails|null $protected_emails Optional. Detector of protected emails. Default a new one.
	 */
	public function __construct( Log_Repository $repository, Delivery_Tracker $tracker, ?Log_Settings $settings = null, ?Protected_Emails $protected_emails = null ) {
		$this->repository       = $repository;
		$this->tracker          = $tracker;
		$this->settings         = $settings ?? new Log_Settings();
		$this->protected_emails = $protected_emails ?? new Protected_Emails();
	}

	/**
	 * Registers the hooks.
	 *
	 * @since 1.2.0
	 */
	public function add_hooks() {
		add_action( 'wp_mail_succeeded', array( $this, 'log_success' ) );
		add_action( 'wp_mail_failed', array( $this, 'log_failure' ) );
		add_action( Plugin_Main::PURGE_HOOK, array( $this, 'purge' ) );
		$this->protected_emails->add_hooks();
	}

	/**
	 * Logs a sent email.
	 *
	 * @since 1.2.0
	 *
	 * @param array $mail_data Email data, as passed to `wp_mail_succeeded`.
	 */
	public function log_success( $mail_data ) {
		$mail_data = is_array( $mail_data ) ? $mail_data : array();

		$this->log( 'sent', $mail_data, '' );
	}

	/**
	 * Logs a failed email.
	 *
	 * @since 1.2.0
	 *
	 * @param \WP_Error $error Error, as passed to `wp_mail_failed`.
	 */
	public function log_failure( $error ) {
		if ( ! $error instanceof \WP_Error ) {
			return;
		}

		$mail_data = $error->get_error_data();
		$mail_data = is_array( $mail_data ) ? $mail_data : array();

		$this->log( 'failed', $mail_data, $error->get_error_message() );
	}

	/**
	 * Deletes entries older than the retention period, and message bodies older than their own.
	 *
	 * @since 1.2.0
	 * @since 1.4.0 Also deletes old message bodies.
	 */
	public function purge() {
		// Runs also when storing is off or entries are kept forever, so bodies stored earlier still expire.
		if ( false === $this->repository->purge_content( $this->settings->get_content_retention_days() ) ) {
			_doing_it_wrong( __METHOD__, esc_html__( 'Old messages could not be removed from the email log because the database query failed.', 'smtp' ), '1.4.0' );
		}

		$days = $this->settings->get_retention_days();

		if ( $days > 0 && false === $this->repository->purge( $days ) ) {
			_doing_it_wrong( __METHOD__, esc_html__( 'The email log could not be purged because the database query failed.', 'smtp' ), '1.3.0' );
		}
	}

	/**
	 * Writes a log entry.
	 *
	 * @since 1.2.0
	 *
	 * @param string $status    Either `sent` or `failed`.
	 * @param array  $mail_data Email data.
	 * @param string $error     Error message, if any.
	 */
	private function log( string $status, array $mail_data, string $error ) {
		/**
		 * Filters whether an email should be logged.
		 *
		 * @since 1.2.0
		 *
		 * @param bool   $enabled   Whether to log the email. Default true.
		 * @param array  $mail_data Email data.
		 * @param string $status    Either `sent` or `failed`.
		 */
		if ( ! apply_filters( 'smtp_log_enabled', true, $mail_data, $status ) ) {
			return;
		}

		$recipients = isset( $mail_data['to'] ) ? (array) $mail_data['to'] : array();
		$recipients = array_filter( array_map( 'strval', array_filter( $recipients, 'is_scalar' ) ) );
		$subject    = isset( $mail_data['subject'] ) && is_string( $mail_data['subject'] ) ? $mail_data['subject'] : '';

		$provider = $this->tracker->get_provider();

		// Only a connection that delivered the email is credited. The default connection stays empty, like
		// the entries logged before there were connections.
		$connection_id = $this->tracker->get_connection_id();
		if ( Connections::DEFAULT_ID === $connection_id || in_array( $provider, array( Delivery_Tracker::PROVIDER_DEFAULT, Delivery_Tracker::PROVIDER_OTHER ), true ) ) {
			$connection_id = '';
		}

		// The Cc, Bcc, Reply-To and From addresses are not in the email data, they come from PHPMailer.
		$details = array();
		foreach ( $this->tracker->get_mail_details() as $key => $value ) {
			$details[ $key ] = is_string( $value ) ? $this->clean_text( $value ) : $value;
		}

		$this->repository->insert(
			array(
				'recipient'     => $this->clean_text( implode( ', ', $recipients ) ),
				'subject'       => $this->clean_text( $subject ),
				'status'        => $status,
				'error'         => $this->clean_text( $error ),
				'provider'      => $provider,
				'connection_id' => $connection_id,
			) + $this->get_content( $status, $mail_data ) + $details
		);
	}

	/**
	 * Returns the message body to store and its status, by the Store email content setting.
	 *
	 * Only a failed email is stored, and only when the setting is on. Otherwise nothing is stored and the
	 * status stays empty. When the setting would store it, an email with a login link, or one the
	 * `smtp_log_store_content` filter refuses, is logged without its body and marked protected.
	 *
	 * @since 1.4.0
	 *
	 * @param string $status    Either `sent` or `failed`.
	 * @param array  $mail_data Email data.
	 * @return array Entry columns `message` and `content_status`, or an empty array.
	 */
	private function get_content( string $status, array $mail_data ): array {
		$mode = $this->settings->get_content_mode();

		if ( Log_Settings::CONTENT_FAILED !== $mode || 'failed' !== $status ) {
			return array();
		}

		$message = isset( $mail_data['message'] ) && is_string( $mail_data['message'] ) ? $mail_data['message'] : '';

		/**
		 * Filters whether the message body of an email is stored in the log.
		 *
		 * Only runs when the Store email content setting would store this email. Return false for emails
		 * that hold a secret, such as the one-time sign-in link of a plugin. The email is still logged,
		 * without its body, and marked "content not stored". WordPress emails with a login link (password
		 * reset, new user, email change) are never stored, and this filter cannot change that.
		 *
		 * @since 1.4.0
		 *
		 * @param bool   $store     Whether to store the body. Default true.
		 * @param array  $mail_data Email data with `to`, `subject`, `message`, `headers` and `attachments`.
		 * @param string $status    Always `failed`, since only failed emails are stored.
		 */
		if ( $this->protected_emails->is_protected( $mail_data ) || ! apply_filters( 'smtp_log_store_content', true, $mail_data, $status ) ) {
			return array( 'content_status' => Log_Repository::CONTENT_PROTECTED );
		}

		return array(
			'message'        => $this->scrub_utf8( $message ),
			'content_status' => Log_Repository::CONTENT_STORED,
		);
	}

	/**
	 * Prepares a text value for storage.
	 *
	 * Values are stored as sent and escaped on output. Stripping tags here would remove
	 * addresses written as `Name <email>` and the addresses PHPMailer quotes in its errors.
	 *
	 * @since 1.2.0
	 *
	 * @param string $text Raw text.
	 * @return string Text with invalid UTF-8, control characters and line breaks removed.
	 */
	private function clean_text( string $text ): string {
		$text = $this->scrub_utf8( $text );

		return trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $text ) );
	}

	/**
	 * Replaces invalid UTF-8 sequences in a string.
	 *
	 * The strip mode of wp_check_invalid_utf8() relies on iconv() before WordPress 6.9,
	 * which raises a notice on invalid input with some iconv implementations.
	 *
	 * @since 1.2.0
	 *
	 * @param string $text Raw text.
	 * @return string Valid UTF-8 text.
	 */
	private function scrub_utf8( string $text ): string {
		if ( '' !== wp_check_invalid_utf8( $text ) ) {
			return $text;
		}

		if ( function_exists( 'wp_scrub_utf8' ) ) {
			return wp_scrub_utf8( $text );
		}

		if ( function_exists( 'mb_convert_encoding' ) ) {
			return (string) mb_convert_encoding( $text, 'UTF-8', 'UTF-8' );
		}

		return '';
	}
}
