<?php
/**
 * Class WordPress\SMTP\Alerts\Twilio_Channel
 *
 * @package smtp
 */

namespace WordPress\SMTP\Alerts;

/**
 * Sends alerts as text messages through the Twilio Messaging API.
 *
 * @since 1.3.0
 */
class Twilio_Channel extends Http_Channel {

	/**
	 * Highest length of a message: two segments when it only uses the basic SMS alphabet.
	 *
	 * @since 1.3.0
	 */
	const MAX_LENGTH = 306;

	/**
	 * Highest number of recipients, as one message is sent to each of them inside the request that failed.
	 *
	 * @since 1.3.0
	 */
	const MAX_RECIPIENTS = 3;

	/**
	 * Accepted format of each single value field. Recipients are checked one by one.
	 *
	 * @since 1.3.0
	 */
	const PATTERNS = array(
		'account_sid' => '/^AC[0-9a-fA-F]{32}$/D',
		'api_key_sid' => '/^SK[0-9a-fA-F]{32}$/D',
		'secret'      => '/^[\x21-\x7E]+$/D',
		// A phone number or a Messaging Service SID.
		'from'        => '/^(\+[1-9][0-9]{6,14}|MG[0-9a-fA-F]{32})$/D',
	);

	/**
	 * Returns the channel ID.
	 *
	 * @since 1.3.0
	 *
	 * @return string Channel ID.
	 */
	public function get_id(): string {
		return 'twilio';
	}

	/**
	 * Returns the channel name.
	 *
	 * @since 1.3.0
	 *
	 * @return string Channel name.
	 */
	public function get_label(): string {
		return __( 'Twilio SMS', 'smtp' );
	}

	/**
	 * Returns the settings fields.
	 *
	 * @since 1.3.0
	 *
	 * @return array[] Fields keyed by field key.
	 */
	public function get_fields(): array {
		return array(
			'account_sid' => array(
				'label'       => __( 'Account SID', 'smtp' ),
				'type'        => 'text',
				'description' => __( 'The Account SID from the Twilio Console. It starts with AC.', 'smtp' ),
			),
			'api_key_sid' => array(
				'label'       => __( 'API key SID', 'smtp' ),
				'type'        => 'text',
				'description' => __( 'Recommended. The SID of a Twilio API key, starting with SK. Leave empty to sign in with the Auth Token of the account.', 'smtp' ),
			),
			'secret'      => array(
				'label'       => __( 'API key secret or Auth Token', 'smtp' ),
				'type'        => 'password',
				'description' => __( 'The secret of the API key, or the Auth Token when the API key SID is empty. It is stored as a secret.', 'smtp' ),
				'constant'    => 'SMTP_TWILIO_SECRET',
			),
			'from'        => array(
				'label'       => __( 'Sender', 'smtp' ),
				'type'        => 'text',
				'description' => __( 'A Twilio phone number starting with + and the country code, or a Messaging Service SID starting with MG.', 'smtp' ),
			),
			'to'          => array(
				'label'       => __( 'Recipient numbers', 'smtp' ),
				'type'        => 'text',
				'description' => sprintf(
					/* translators: %d: highest number of recipients */
					__( 'Up to %d numbers separated by commas, each starting with + and the country code. Twilio charges for every message.', 'smtp' ),
					self::MAX_RECIPIENTS
				),
			),
		);
	}

	/**
	 * Sanitizes the submitted values.
	 *
	 * @since 1.3.0
	 *
	 * @param string[] $input Submitted values keyed by field key.
	 * @return string[] Sanitized values keyed by field key.
	 */
	public function sanitize_settings( array $input ): array {
		$errors = array(
			'account_sid' => __( 'The Twilio Account SID must start with AC, followed by 32 characters. The field was left empty.', 'smtp' ),
			'api_key_sid' => __( 'The Twilio API key SID must start with SK, followed by 32 characters. No alerts are sent until it is fixed or removed.', 'smtp' ),
			'secret'      => __( 'The Twilio secret can not contain spaces. The previously saved secret was kept.', 'smtp' ),
			'from'        => __( 'The Twilio sender must be a phone number starting with + and the country code, or a Messaging Service SID. The field was left empty.', 'smtp' ),
		);
		$clean  = array();

		foreach ( array_keys( $this->get_fields() ) as $key ) {
			$value = isset( $input[ $key ] ) && is_string( $input[ $key ] ) ? trim( $input[ $key ] ) : '';

			if ( 'to' === $key ) {
				$clean[ $key ] = $this->sanitize_recipients( $value );
				continue;
			}

			// A phone number may be typed with spaces or dashes.
			if ( 'from' === $key && 0 === strpos( $value, '+' ) ) {
				$value = self::parse_number( $value ) ?? $value;
			}

			if ( '' !== $value && ! preg_match( self::PATTERNS[ $key ], $value ) ) {
				add_settings_error( Alert_Settings::OPTION, 'smtp_twilio_' . $key, $errors[ $key ] );
				// An empty API key SID means the Auth Token login, so a mistyped one must not be saved as empty.
				$value = 'api_key_sid' === $key ? 'invalid' : '';
			}

			$clean[ $key ] = $value;
		}

		return $clean;
	}

	/**
	 * Whether everything needed to send a message is set.
	 *
	 * @since 1.3.0
	 *
	 * @param string[] $values Saved values keyed by field key.
	 * @return bool True when alerts can be sent.
	 */
	public function is_configured( array $values ): bool {
		foreach ( self::PATTERNS as $key => $pattern ) {
			$value = (string) ( $values[ $key ] ?? '' );

			// The API key is the only optional field.
			if ( '' === $value && 'api_key_sid' === $key ) {
				continue;
			}

			if ( ! preg_match( $pattern, $value ) ) {
				return false;
			}
		}

		list( $numbers, $invalid ) = self::parse_recipients( (string) ( $values['to'] ?? '' ) );

		return array() !== $numbers && array() === $invalid && count( $numbers ) <= self::MAX_RECIPIENTS;
	}

	/**
	 * Sends the alert to every recipient.
	 *
	 * Success means Twilio accepted the messages, not that they were delivered.
	 *
	 * @since 1.3.0
	 *
	 * @param Alert    $alert  Alert to deliver.
	 * @param string[] $values Saved values keyed by field key.
	 * @return true|\WP_Error True on success, an error otherwise.
	 */
	public function send( Alert $alert, array $values ) {
		if ( ! $this->is_configured( $values ) ) {
			return new \WP_Error( 'smtp_twilio_not_configured', __( 'The Twilio settings are missing or invalid.', 'smtp' ) );
		}

		list( $numbers ) = self::parse_recipients( $values['to'] );

		$url        = 'https://api.twilio.com/2010-04-01/Accounts/' . $values['account_sid'] . '/Messages.json';
		$user       = ! empty( $values['api_key_sid'] ) ? $values['api_key_sid'] : $values['account_sid'];
		$headers    = array( 'Authorization' => 'Basic ' . base64_encode( $user . ':' . $values['secret'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication.
		$sender_key = 0 === strpos( $values['from'], 'MG' ) ? 'MessagingServiceSid' : 'From';
		$body       = $this->build_message( $alert );
		$failed     = array();

		foreach ( $numbers as $number ) {
			$result = $this->post_form(
				$url,
				array(
					'To'        => $number,
					$sender_key => $values['from'],
					'Body'      => $body,
				),
				$headers,
				array( $values['secret'] )
			);

			if ( is_wp_error( $result ) ) {
				$failed[] = $number . ': ' . $result->get_error_message();
			}
		}

		if ( array() === $failed ) {
			return true;
		}

		return new \WP_Error(
			'smtp_twilio_send_failed',
			sprintf(
				/* translators: 1: number of failed messages, 2: number of messages, 3: error of each failed message */
				__( 'Twilio did not accept %1$d of %2$d messages. %3$s', 'smtp' ),
				count( $failed ),
				count( $numbers ),
				implode( ' | ', $failed )
			),
			array( 'partial' => count( $failed ) < count( $numbers ) )
		);
	}

	/**
	 * Builds the text of the message.
	 *
	 * Each value is cut so a long error does not push the subject out. The link to the log is
	 * left out, as it takes much of a message and carriers often filter links.
	 *
	 * @since 1.3.0
	 *
	 * @param Alert $alert Alert to describe.
	 * @return string Plain text of at most `MAX_LENGTH` characters.
	 */
	public function build_message( Alert $alert ): string {
		$message = new Alert_Message( $alert );
		$title   = sprintf( $message->get_title(), self::shorten( $message->get_site_name(), 30 ) );

		if ( Alert::TYPE_TEST === $alert->get_type() ) {
			$lines = array( $title . ' ' . $message->get_summary() );
		} else {
			$lines = array( $title );

			foreach ( $message->get_fields() as $index => $field ) {
				// The error comes first and gets the most room.
				$lines[] = $field['label'] . ': ' . self::shorten( $field['value'], 0 === $index ? 100 : 40 );
			}

			$lines[] = $message->get_failures_text();
		}

		return self::cut( implode( "\n", array_filter( $lines ) ), self::MAX_LENGTH );
	}

	/**
	 * Puts a value on one line and cuts it.
	 *
	 * @since 1.3.0
	 *
	 * @param string $text  Text.
	 * @param int    $limit Highest number of characters.
	 * @return string Single line text.
	 */
	private static function shorten( string $text, int $limit ): string {
		return self::cut( trim( (string) preg_replace( '/[\x00-\x20\x7F]+/', ' ', $text ) ), $limit );
	}

	/**
	 * Cuts a text to a length.
	 *
	 * `Alert_Message::truncate()` is not used: its ellipsis is not in the SMS alphabet, and one
	 * such character more than doubles the number of segments.
	 *
	 * @since 1.3.0
	 *
	 * @param string $text  Text.
	 * @param int    $limit Highest number of characters, including the dots.
	 * @return string Text that fits the limit.
	 */
	private static function cut( string $text, int $limit ): string {
		return mb_strlen( $text, 'UTF-8' ) > $limit ? mb_substr( $text, 0, $limit - 3, 'UTF-8' ) . '...' : $text;
	}

	/**
	 * Sanitizes the recipient numbers and reports the ones left out.
	 *
	 * @since 1.3.0
	 *
	 * @param string $value Submitted value.
	 * @return string Valid numbers, comma separated.
	 */
	private function sanitize_recipients( string $value ): string {
		list( $numbers, $invalid ) = self::parse_recipients( $value );

		if ( array() !== $invalid ) {
			add_settings_error(
				Alert_Settings::OPTION,
				'smtp_twilio_recipients',
				sprintf(
					/* translators: %s: comma-separated list of rejected numbers */
					__( 'These SMS numbers were removed. A number must start with + and the country code, without (0): %s', 'smtp' ),
					sanitize_text_field( implode( ', ', $invalid ) )
				)
			);
		}

		if ( count( $numbers ) > self::MAX_RECIPIENTS ) {
			add_settings_error(
				Alert_Settings::OPTION,
				'smtp_twilio_recipient_limit',
				sprintf(
					/* translators: %d: highest number of recipients */
					__( 'Only the first %d SMS numbers were saved.', 'smtp' ),
					self::MAX_RECIPIENTS
				)
			);
		}

		return implode( ', ', array_slice( $numbers, 0, self::MAX_RECIPIENTS ) );
	}

	/**
	 * Splits a list of phone numbers into valid and invalid ones.
	 *
	 * @since 1.3.0
	 *
	 * @param string $value Numbers separated by commas, semicolons or new lines.
	 * @return array[] Valid numbers without formatting, then the invalid entries as entered.
	 */
	private static function parse_recipients( string $value ): array {
		$numbers = array();
		$invalid = array();

		foreach ( (array) preg_split( '/[,;\r\n]+/', $value ) as $entry ) {
			$entry = trim( (string) $entry );
			if ( '' === $entry ) {
				continue;
			}

			$number = self::parse_number( $entry );
			if ( null === $number ) {
				$invalid[] = $entry;
			} else {
				$numbers[] = $number;
			}
		}

		return array( array_values( array_unique( $numbers ) ), $invalid );
	}

	/**
	 * Removes the formatting of a phone number.
	 *
	 * @since 1.3.0
	 *
	 * @param string $entry Number as entered.
	 * @return string|null Number in the E.164 format, or null when it is not valid.
	 */
	private static function parse_number( string $entry ): ?string {
		// "(0)" is a local dialing prefix. Keeping its zero would point to another number.
		if ( preg_match( '/\(\s*0\s*\)/', $entry ) ) {
			return null;
		}

		$number = (string) preg_replace( '/[\s().-]+/', '', $entry );

		return preg_match( '/^\+[1-9][0-9]{6,14}$/D', $number ) ? $number : null;
	}
}
