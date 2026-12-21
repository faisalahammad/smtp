<?php
/**
 * Class WordPress\SMTP\Providers\Brevo
 *
 * @package smtp
 */

namespace WordPress\SMTP\Providers;

use WordPress\SMTP\Bounce_Handler;

/**
 * Sends email through the Brevo (formerly Sendinblue) transactional email API.
 *
 * The site stores a Brevo API key. Each email is posted as JSON to the `smtp/email` endpoint,
 * built from the recipients, content, headers and attachments PHPMailer holds, since the API does
 * not accept a raw MIME message.
 *
 * @since 1.3.0
 */
class Brevo {

	/**
	 * Brevo API endpoint that sends a transactional email.
	 *
	 * @since 1.3.0
	 */
	const SEND_URL = 'https://api.brevo.com/v3/smtp/email';

	/**
	 * Returns the provider definition.
	 *
	 * @since 1.3.0
	 *
	 * @return array Provider definition, see {@see \WordPress\SMTP\Provider_Registry}.
	 */
	public function get_provider(): array {
		return array(
			'label'       => __( 'Brevo', 'smtp' ),
			'description' => __( 'Send through your Brevo account. Uses the Brevo API, so you only need an API key.', 'smtp' ),
			'required'    => array( 'brevo_api_key' ),
			'fields'      => array(
				'brevo_api_key'        => array(
					'label'       => __( 'API key', 'smtp' ),
					'type'        => 'password',
					'constant'    => 'SMTP_BREVO_API_KEY',
					'description' => __( 'Create it in Brevo under SMTP & API > API keys. The From email must be a sender or domain verified in Brevo.', 'smtp' ),
				),
				'brevo_webhook_secret' => array(
					'label'       => __( 'Webhook secret', 'smtp' ),
					'type'        => 'password',
					'constant'    => 'SMTP_BREVO_WEBHOOK_SECRET',
					'description' => sprintf(
						/* translators: %s: webhook URL */
						__( 'Optional. Choose a secret to be told when Brevo accepts an email and it bounces later. In Brevo, add a transactional webhook for Hard bounce, Blocked, Invalid email and Spam that calls %s and sends the secret as a Bearer token.', 'smtp' ),
						Bounce_Handler::get_url( 'brevo' )
					),
				),
			),
			'send'        => array( $this, 'send' ),
			'webhook'     => array( $this, 'handle_webhook' ),
			// Brevo limits depend on the plan of the account, so none are set by default.
			'rate_limits' => array(),
		);
	}

	/**
	 * Delivers the email through the Brevo API.
	 *
	 * @since 1.3.0
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer PHPMailer instance, with the email ready to send.
	 * @param array                          $values    Resolved field values.
	 * @return true|\WP_Error True when Brevo accepted the email.
	 */
	public function send( $phpmailer, array $values ) {
		$body = $this->get_body( $phpmailer );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$response = wp_remote_post(
			self::SEND_URL,
			array(
				// PHPMailer property names are not snake_case.
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				'timeout' => (int) $phpmailer->Timeout,
				'headers' => array(
					'api-key'      => (string) $values['brevo_api_key'],
					'Accept'       => 'application/json',
					'Content-Type' => 'application/json',
				),
				'body'    => (string) wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			return true;
		}

		return new \WP_Error(
			'smtp_brevo_send',
			sprintf(
				/* translators: 1: HTTP status code, 2: error message returned by Brevo */
				__( 'Brevo refused the email (HTTP %1$d): %2$s', 'smtp' ),
				$code,
				self::get_error_message( $response, (string) $values['brevo_api_key'] )
			)
		);
	}

	/**
	 * Turns a Brevo transactional webhook call into events.
	 *
	 * The call must carry the webhook secret as a Bearer token, or as the password of HTTP Basic
	 * authentication, which is what a URL like `https://user:secret@example.com/...` sends. Brevo sends
	 * a hard bounce, a block or an invalid address as a bounce, and a spam report as a complaint. A soft
	 * bounce is temporary, so it is not reported.
	 *
	 * @since n.e.x.t
	 *
	 * @param \WP_REST_Request $request Request from Brevo.
	 * @param array            $values  Resolved field values of the connection.
	 * @return array|\WP_Error Events, or an error when the secret is missing or wrong.
	 */
	public function handle_webhook( $request, array $values ) {
		$secret = (string) ( $values['brevo_webhook_secret'] ?? '' );

		if ( '' === $secret || ! self::has_secret( (string) $request->get_header( 'authorization' ), $secret ) ) {
			return new \WP_Error( 'smtp_brevo_webhook_unauthorized', __( 'The webhook secret is missing or wrong.', 'smtp' ) );
		}

		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			return array();
		}

		// One event is an object, and some setups send a list of them.
		$items  = isset( $body['event'] ) ? array( $body ) : $body;
		$events = array();

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['event'], $item['email'] ) || ! is_string( $item['email'] ) ) {
				continue;
			}

			if ( in_array( $item['event'], array( 'hard_bounce', 'blocked', 'invalid_email' ), true ) ) {
				$type = 'bounce';
			} elseif ( 'spam' === $item['event'] ) {
				$type = 'complaint';
			} else {
				continue;
			}

			$events[] = array(
				'type'      => $type,
				'recipient' => $item['email'],
				'reason'    => isset( $item['reason'] ) && is_string( $item['reason'] ) ? $item['reason'] : '',
			);
		}

		return $events;
	}

	/**
	 * Whether an Authorization header carries the secret.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $header Value of the Authorization header.
	 * @param string $secret Webhook secret.
	 * @return bool True when the header has the secret as a Bearer token or a Basic password.
	 */
	private static function has_secret( string $header, string $secret ): bool {
		$candidate = '';

		if ( preg_match( '/^Bearer\s+(\S+)$/i', trim( $header ), $matches ) ) {
			$candidate = $matches[1];
		} elseif ( preg_match( '/^Basic\s+(\S+)$/i', trim( $header ), $matches ) ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes HTTP Basic authentication, not code.
			$decoded = base64_decode( $matches[1], true );

			if ( false !== $decoded && false !== strpos( $decoded, ':' ) ) {
				$candidate = substr( $decoded, (int) strpos( $decoded, ':' ) + 1 );
			}
		}

		return '' !== $candidate && hash_equals( $secret, $candidate );
	}

	/**
	 * Returns the request body of the Brevo API for the email.
	 *
	 * @since 1.3.0
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer PHPMailer instance, with the email ready to send.
	 * @return array|\WP_Error Request body, or an error when an attachment cannot be read.
	 */
	private function get_body( $phpmailer ) {
		// PHPMailer property names are not snake_case.
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$body = array(
			'sender'  => self::contact( $phpmailer->From, $phpmailer->FromName ),
			'to'      => self::contacts( $phpmailer->getToAddresses() ),
			'subject' => (string) $phpmailer->Subject,
		);

		// PHPMailer switches an HTML email with a text version to multipart/alternative before sending.
		if ( in_array( $phpmailer->ContentType, array( 'text/html', 'multipart/alternative' ), true ) ) {
			$body['htmlContent'] = (string) $phpmailer->Body;
			if ( '' !== (string) $phpmailer->AltBody ) {
				$body['textContent'] = (string) $phpmailer->AltBody;
			}
		} else {
			$body['textContent'] = (string) $phpmailer->Body;
		}
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		$cc = self::contacts( $phpmailer->getCcAddresses() );
		if ( $cc ) {
			$body['cc'] = $cc;
		}

		$bcc = self::contacts( $phpmailer->getBccAddresses() );
		if ( $bcc ) {
			$body['bcc'] = $bcc;
		}

		// Brevo accepts a single Reply-To address.
		$reply_to = self::contacts( $phpmailer->getReplyToAddresses() );
		if ( $reply_to ) {
			$body['replyTo'] = $reply_to[0];
		}

		$headers = array();
		foreach ( $phpmailer->getCustomHeaders() as $header ) {
			$headers[ (string) $header[0] ] = (string) $header[1];
		}
		if ( $headers ) {
			$body['headers'] = $headers;
		}

		// JSON needs UTF-8, so text in another charset is converted. Attachments are base64 and added after.
		$body = self::to_utf8( $body, (string) $phpmailer->CharSet ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		$attachments = $this->get_attachments( $phpmailer );
		if ( is_wp_error( $attachments ) ) {
			return $attachments;
		}
		if ( $attachments ) {
			$body['attachment'] = $attachments;
		}

		return $body;
	}

	/**
	 * Returns the attachments of the email in the format of the Brevo API.
	 *
	 * Brevo has no inline (`cid:`) attachments, so inline images are sent as regular attachments.
	 *
	 * @since 1.3.0
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer PHPMailer instance.
	 * @return array[]|\WP_Error Attachments, or an error when a file cannot be read.
	 */
	private function get_attachments( $phpmailer ) {
		$attachments = array();

		foreach ( $phpmailer->getAttachments() as $attachment ) {
			// Each attachment is: path or content, file name, name, encoding, type, is string, disposition, cid.
			$name = '' !== (string) $attachment[2] ? (string) $attachment[2] : (string) $attachment[1];

			if ( ! empty( $attachment[5] ) ) {
				$content = (string) $attachment[0];
			} else {
				$path    = (string) $attachment[0];
				$content = is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local attachment file.
				if ( false === $content ) {
					return new \WP_Error(
						'smtp_brevo_attachment',
						sprintf(
							/* translators: %s: attachment file name */
							__( 'Could not read the attachment %s.', 'smtp' ),
							$name
						)
					);
				}
			}

			$attachments[] = array(
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The Brevo API requires base64 attachment content.
				'content' => base64_encode( $content ),
				'name'    => $name,
			);
		}

		return $attachments;
	}

	/**
	 * Returns a list of PHPMailer addresses in the format of the Brevo API.
	 *
	 * @since 1.3.0
	 *
	 * @param array $addresses Addresses as `array( email, name )` pairs.
	 * @return array[] Contacts.
	 */
	private static function contacts( array $addresses ): array {
		$contacts = array();
		foreach ( $addresses as $address ) {
			$contacts[] = self::contact( (string) $address[0], (string) ( $address[1] ?? '' ) );
		}

		return $contacts;
	}

	/**
	 * Returns a contact in the format of the Brevo API.
	 *
	 * @since 1.3.0
	 *
	 * @param string $email Email address.
	 * @param string $name  Display name, omitted when empty.
	 * @return array Contact.
	 */
	private static function contact( string $email, string $name ): array {
		$contact = array( 'email' => $email );
		if ( '' !== $name ) {
			$contact['name'] = $name;
		}

		return $contact;
	}

	/**
	 * Converts the strings of the request body from the charset of the email to UTF-8.
	 *
	 * @since 1.3.0
	 *
	 * @param array  $data    Request body.
	 * @param string $charset Charset of the email.
	 * @return array Request body with UTF-8 strings.
	 */
	private static function to_utf8( array $data, string $charset ): array {
		if ( '' === $charset || 'UTF-8' === strtoupper( $charset ) || ! function_exists( 'mb_convert_encoding' ) ) {
			return $data;
		}

		if ( ! in_array( strtoupper( $charset ), array_map( 'strtoupper', mb_list_encodings() ), true ) ) {
			return $data;
		}

		array_walk_recursive(
			$data,
			static function ( &$value ) use ( $charset ) {
				if ( is_string( $value ) ) {
					$value = mb_convert_encoding( $value, 'UTF-8', $charset );
				}
			}
		);

		return $data;
	}

	/**
	 * Returns the error message of a Brevo API response.
	 *
	 * @since 1.3.0
	 *
	 * @param array  $response HTTP response.
	 * @param string $api_key  API key, redacted before the message is shortened so no part of it is left.
	 * @return string Error message, or the response body when it has no known error format.
	 */
	private static function get_error_message( $response, string $api_key = '' ): string {
		$raw  = (string) wp_remote_retrieve_body( $response );
		$body = json_decode( $raw, true );

		// Brevo errors have a code, such as `unauthorized`, and a message.
		if ( is_array( $body ) && isset( $body['message'] ) && is_string( $body['message'] ) ) {
			$code = isset( $body['code'] ) && is_string( $body['code'] ) ? $body['code'] : '';

			return '' === $code ? $body['message'] : $code . ': ' . $body['message'];
		}

		$raw = trim( wp_strip_all_tags( $raw ) );
		if ( '' !== $api_key ) {
			$raw = str_replace( $api_key, '[redacted]', $raw );
		}

		return '' === $raw ? __( 'No error message was returned.', 'smtp' ) : substr( $raw, 0, 200 );
	}
}
