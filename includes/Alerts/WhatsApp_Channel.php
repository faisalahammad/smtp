<?php
/**
 * Class WordPress\SMTP\Alerts\WhatsApp_Channel
 *
 * @package smtp
 */

namespace WordPress\SMTP\Alerts;

/**
 * Sends alerts to WhatsApp numbers through the Meta WhatsApp Cloud API.
 *
 * A business can only start a conversation with an approved message template, so the alert
 * fills the six body variables of a template the site owner created in WhatsApp Manager.
 *
 * @since 1.3.0
 */
class WhatsApp_Channel extends Http_Channel {

	/**
	 * Graph API version.
	 *
	 * @since 1.3.0
	 */
	const API_VERSION = 'v27.0';

	/**
	 * Highest number of recipients, as one message is sent to each of them inside the request that failed.
	 *
	 * @since 1.3.0
	 */
	const MAX_RECIPIENTS = 3;

	/**
	 * Template language used when none is set.
	 *
	 * @since 1.3.0
	 */
	const DEFAULT_LANGUAGE = 'en_US';

	/**
	 * Accepted format of each field. Recipients are checked one by one.
	 *
	 * @since 1.3.0
	 */
	const PATTERNS = array(
		'access_token'      => '/^[\x21-\x7E]+$/D',
		'phone_number_id'   => '/^[0-9]+$/D',
		'template_name'     => '/^[a-z0-9_]{1,512}$/D',
		'template_language' => '/^[a-z]{2,3}(_[A-Za-z]{2,4})?$/D',
	);

	/**
	 * Returns the channel ID.
	 *
	 * @since 1.3.0
	 *
	 * @return string Channel ID.
	 */
	public function get_id(): string {
		return 'whatsapp';
	}

	/**
	 * Returns the channel name.
	 *
	 * @since 1.3.0
	 *
	 * @return string Channel name.
	 */
	public function get_label(): string {
		return __( 'WhatsApp', 'smtp' );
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
			'access_token'      => array(
				'label'       => __( 'Access token', 'smtp' ),
				'type'        => 'password',
				'description' => __( 'A WhatsApp Cloud API access token, preferably of a system user so it does not expire after a day. It is stored as a secret.', 'smtp' ),
				'constant'    => 'SMTP_WHATSAPP_ACCESS_TOKEN',
			),
			'phone_number_id'   => array(
				'label'       => __( 'Phone number ID', 'smtp' ),
				'type'        => 'text',
				'description' => __( 'The ID of the business phone number that sends the alerts, not the phone number itself.', 'smtp' ),
			),
			'recipients'        => array(
				'label'       => __( 'Recipient numbers', 'smtp' ),
				'type'        => 'text',
				'description' => sprintf(
					/* translators: %d: highest number of recipients */
					__( 'Up to %d numbers separated by commas, each starting with + and the country code. They must have agreed to receive these messages.', 'smtp' ),
					self::MAX_RECIPIENTS
				),
			),
			'template_name'     => array(
				'label'       => __( 'Template name', 'smtp' ),
				'type'        => 'text',
				'description' => __( 'An approved template with six numbered body variables: {{1}} site name, {{2}} error, {{3}} recipients, {{4}} subject, {{5}} number of failures and {{6}} link to the email log.', 'smtp' ),
			),
			'template_language' => array(
				'label'       => __( 'Template language', 'smtp' ),
				'type'        => 'text',
				'description' => __( 'The language code of the template, for example en_US or de. Default: en_US.', 'smtp' ),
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
			'access_token'      => __( 'The WhatsApp access token can not contain spaces. The previously saved token was kept.', 'smtp' ),
			'phone_number_id'   => __( 'The WhatsApp phone number ID can only contain digits. The field was left empty.', 'smtp' ),
			'template_name'     => __( 'The WhatsApp template name can only contain lowercase letters, numbers and underscores. The field was left empty.', 'smtp' ),
			'template_language' => __( 'The WhatsApp template language must be a code like en_US or de. The default, en_US, is used.', 'smtp' ),
		);
		$clean  = array();

		foreach ( array_keys( $this->get_fields() ) as $key ) {
			$value = isset( $input[ $key ] ) && is_string( $input[ $key ] ) ? trim( $input[ $key ] ) : '';

			if ( 'recipients' === $key ) {
				$clean[ $key ] = $this->sanitize_recipients( $value );
				continue;
			}

			if ( '' !== $value && ! preg_match( self::PATTERNS[ $key ], $value ) ) {
				add_settings_error( Alert_Settings::OPTION, 'smtp_whatsapp_' . $key, $errors[ $key ] );
				$value = '';
			}

			$clean[ $key ] = $value;
		}

		return $clean;
	}

	/**
	 * Whether everything needed to send a template message is set.
	 *
	 * @since 1.3.0
	 *
	 * @param string[] $values Saved values keyed by field key.
	 * @return bool True when alerts can be sent.
	 */
	public function is_configured( array $values ): bool {
		foreach ( self::PATTERNS as $key => $pattern ) {
			$value = (string) ( $values[ $key ] ?? '' );

			// The language is the only optional field.
			if ( '' === $value && 'template_language' === $key ) {
				continue;
			}

			if ( ! preg_match( $pattern, $value ) ) {
				return false;
			}
		}

		list( $numbers, $invalid ) = self::parse_recipients( (string) ( $values['recipients'] ?? '' ) );

		return array() !== $numbers && array() === $invalid && count( $numbers ) <= self::MAX_RECIPIENTS;
	}

	/**
	 * Sends the alert template to every recipient.
	 *
	 * Success means WhatsApp accepted the messages, not that they were delivered.
	 *
	 * @since 1.3.0
	 *
	 * @param Alert    $alert  Alert to deliver.
	 * @param string[] $values Saved values keyed by field key.
	 * @return true|\WP_Error True on success, an error otherwise.
	 */
	public function send( Alert $alert, array $values ) {
		if ( ! $this->is_configured( $values ) ) {
			return new \WP_Error( 'smtp_whatsapp_not_configured', __( 'The WhatsApp settings are missing or invalid.', 'smtp' ) );
		}

		list( $numbers ) = self::parse_recipients( $values['recipients'] );

		$parameters = array();
		foreach ( $this->build_parameters( $alert ) as $text ) {
			$parameters[] = array(
				'type' => 'text',
				'text' => $text,
			);
		}

		$template = array(
			'name'       => $values['template_name'],
			'language'   => array( 'code' => ! empty( $values['template_language'] ) ? $values['template_language'] : self::DEFAULT_LANGUAGE ),
			'components' => array(
				array(
					'type'       => 'body',
					'parameters' => $parameters,
				),
			),
		);

		$failed = array();
		foreach ( $numbers as $number ) {
			$result = $this->post_message(
				$values,
				array(
					'messaging_product' => 'whatsapp',
					'to'                => $number,
					'type'              => 'template',
					'template'          => $template,
				)
			);

			if ( is_wp_error( $result ) ) {
				$failed[] = $number . ': ' . $result->get_error_message();
			}
		}

		if ( array() === $failed ) {
			return true;
		}

		return new \WP_Error(
			'smtp_whatsapp_send_failed',
			sprintf(
				/* translators: 1: number of failed messages, 2: number of messages, 3: error of each failed message */
				__( 'WhatsApp did not accept %1$d of %2$d messages. %3$s', 'smtp' ),
				count( $failed ),
				count( $numbers ),
				implode( ' | ', $failed )
			),
			array( 'partial' => count( $failed ) < count( $numbers ) )
		);
	}

	/**
	 * Builds the values of the template variables, in their order.
	 *
	 * @since 1.3.0
	 *
	 * @param Alert $alert Alert to describe.
	 * @return string[] Site name, error, recipients, subject, number of failures and log link.
	 */
	private function build_parameters( Alert $alert ): array {
		$message = new Alert_Message( $alert );

		if ( Alert::TYPE_TEST === $alert->get_type() ) {
			$error = trim( sprintf( $message->get_title(), $message->get_site_name() ) . ' ' . $message->get_summary() );
		} else {
			$error = $alert->get_error();
		}

		return array(
			self::clean_parameter( $message->get_site_name(), 60 ),
			self::clean_parameter( $error, 250 ),
			self::clean_parameter( implode( ', ', $alert->get_recipients() ), 150 ),
			self::clean_parameter( $alert->get_subject(), 150 ),
			(string) $alert->get_failures(),
			// A test alert has no log link, and a template variable can not be empty.
			'' !== $message->get_log_url() ? $message->get_log_url() : '-',
		);
	}

	/**
	 * Posts one message to the Cloud API.
	 *
	 * @since 1.3.0
	 *
	 * @param string[] $values  Saved values keyed by field key.
	 * @param array    $message Message payload.
	 * @return true|\WP_Error True when accepted, an error without the access token otherwise.
	 */
	private function post_message( array $values, array $message ) {
		return $this->post_json(
			'https://graph.facebook.com/' . self::API_VERSION . '/' . $values['phone_number_id'] . '/messages',
			$message,
			array( 'Authorization' => 'Bearer ' . $values['access_token'] )
		);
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
				'smtp_whatsapp_recipients',
				sprintf(
					/* translators: %s: comma-separated list of rejected numbers */
					__( 'These WhatsApp numbers were removed. A number must start with + and the country code, without (0): %s', 'smtp' ),
					sanitize_text_field( implode( ', ', $invalid ) )
				)
			);
		}

		if ( count( $numbers ) > self::MAX_RECIPIENTS ) {
			add_settings_error(
				Alert_Settings::OPTION,
				'smtp_whatsapp_recipient_limit',
				sprintf(
					/* translators: %d: highest number of recipients */
					__( 'Only the first %d WhatsApp numbers were saved.', 'smtp' ),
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

			$number = (string) preg_replace( '/[\s().-]+/', '', $entry );
			// "(0)" is a local dialing prefix. Keeping its zero would point to another number.
			if ( false === strpos( $entry, '(0)' ) && preg_match( '/^\+[1-9][0-9]{6,14}$/D', $number ) ) {
				$numbers[] = $number;
			} else {
				$invalid[] = $entry;
			}
		}

		return array( array_values( array_unique( $numbers ) ), $invalid );
	}

	/**
	 * Makes a text valid for a template variable.
	 *
	 * WhatsApp rejects empty values, line breaks, tabs, runs of spaces and a body that is too long.
	 *
	 * @since 1.3.0
	 *
	 * @param string $text   Text.
	 * @param int    $length Highest number of characters.
	 * @return string Single line text, or a dash when there is nothing to show.
	 */
	private static function clean_parameter( string $text, int $length ): string {
		$text = trim( (string) preg_replace( '/[\x00-\x20\x7F]+/', ' ', $text ) );

		$text = Alert_Message::truncate( $text, $length );

		return '' === $text ? '-' : $text;
	}
}
