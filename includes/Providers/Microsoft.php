<?php
/**
 * Class WordPress\SMTP\Providers\Microsoft
 *
 * @package smtp
 */

namespace WordPress\SMTP\Providers;

use WordPress\SMTP\Connections;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Settings;

/**
 * Sends email through the Microsoft Graph API with OAuth 2.0, for Microsoft 365 and Outlook.com.
 *
 * The site stores the OAuth application (client) ID, the client secret, the directory (tenant) and a
 * refresh token with the `Mail.Send` and `offline_access` scopes. Before each email, the refresh
 * token is exchanged for an access token, cached until it expires, and the MIME message PHPMailer
 * built is posted to `/me/sendMail` as a base64 encoded MIME message.
 *
 * Microsoft answers every exchange with a new refresh token, and the old one expires after about
 * 90 days. The newest one is stored through Credentials and used from then on, and a daily cron
 * event exchanges it, so a site that sends no email for months keeps a valid token. The configured
 * token is only the starting point: when it changes, the stored one is no longer used.
 *
 * @since 1.3.0
 */
class Microsoft {

	/**
	 * Microsoft identity platform token endpoint. `%s` is the tenant.
	 *
	 * @since 1.3.0
	 */
	const TOKEN_URL = 'https://login.microsoftonline.com/%s/oauth2/v2.0/token';

	/**
	 * Microsoft Graph endpoint that sends a MIME message as the signed-in user.
	 *
	 * @since 1.3.0
	 */
	const SEND_URL = 'https://graph.microsoft.com/v1.0/me/sendMail';

	/**
	 * Scopes requested when the refresh token is exchanged.
	 *
	 * @since 1.3.0
	 */
	const SCOPE = 'https://graph.microsoft.com/Mail.Send offline_access';

	/**
	 * Tenant used when the field is empty. It accepts work, school and personal accounts.
	 *
	 * @since 1.3.0
	 */
	const DEFAULT_TENANT = 'common';

	/**
	 * Prefix of the transients that cache access tokens.
	 *
	 * @since 1.3.0
	 */
	const TOKEN_TRANSIENT_PREFIX = 'smtp_microsoft_token_';

	/**
	 * Prefix of the secrets that hold the newest refresh token Microsoft issued.
	 *
	 * @since 1.3.0
	 */
	const REFRESH_TOKEN_PREFIX = 'microsoft_rotated_refresh_token_';

	/**
	 * Name of the daily cron event that renews the refresh tokens.
	 *
	 * @since 1.3.0
	 */
	const REFRESH_HOOK = 'smtp_microsoft_refresh_tokens';

	/**
	 * Timeout of the token requests made by the cron event, in seconds.
	 *
	 * @since 1.3.0
	 */
	const CRON_TIMEOUT = 30;

	/**
	 * Action fired when the cron event can not renew a refresh token.
	 *
	 * @since 1.3.0
	 */
	const REFRESH_FAILED_HOOK = 'smtp_microsoft_token_refresh_failed';


	/**
	 * Stores the refresh tokens issued by Microsoft.
	 *
	 * @since 1.3.0
	 * @var Credentials
	 */
	private $credentials;

	/**
	 * Connections, to renew their refresh tokens from the cron event.
	 *
	 * @since 1.3.0
	 * @var Connections|null
	 */
	private $connections;

	/**
	 * Constructor.
	 *
	 * @since 1.3.0
	 *
	 * @param Credentials|null $credentials Optional. Secrets store. Default a new instance.
	 * @param Connections|null $connections Optional. Connections renewed by the cron event. Default none.
	 */
	public function __construct( ?Credentials $credentials = null, ?Connections $connections = null ) {
		$this->credentials = $credentials ?? new Credentials();
		$this->connections = $connections;
	}

	/**
	 * Registers the cron event and the pruning of refresh tokens no connection uses any more.
	 *
	 * Tokens are pruned when a connection is deleted, switched to another provider or given another
	 * client ID, and every day by the cron event.
	 *
	 * @since 1.3.0
	 */
	public function add_hooks() {
		add_action( self::REFRESH_HOOK, array( $this, 'refresh_tokens' ) );

		// Not on changes of the secrets: those happen in the middle of a save, and every token exchange
		// writes one. A replaced refresh token is pruned by the next cron event instead.
		foreach ( array( Settings::OPTION, Connections::OPTION ) as $option ) {
			add_action( 'update_option_' . $option, array( $this, 'prune_tokens' ) );
		}
	}

	/**
	 * Returns the provider definition.
	 *
	 * @since 1.3.0
	 *
	 * @return array Provider definition, see {@see \WordPress\SMTP\Provider_Registry}.
	 */
	public function get_provider(): array {
		return array(
			'label'       => __( 'Microsoft 365 / Outlook', 'smtp' ),
			'description' => __( 'Send through a Microsoft 365 or Outlook account. Uses the Microsoft Graph API, so you need an app registered in Microsoft Entra ID.', 'smtp' ),
			'required'    => array( 'microsoft_client_id', 'microsoft_client_secret', 'microsoft_refresh_token' ),
			'fields'      => array(
				'microsoft_tenant'        => array(
					'label'       => __( 'Directory (tenant) ID', 'smtp' ),
					'type'        => 'text',
					'default'     => self::DEFAULT_TENANT,
					'constant'    => 'SMTP_MICROSOFT_TENANT',
					'description' => __( 'Directory (tenant) ID or domain of the Microsoft Entra ID app. Use "common" for an app that accepts any work, school or personal account.', 'smtp' ),
				),
				'microsoft_client_id'     => array(
					'label'       => __( 'Application (client) ID', 'smtp' ),
					'type'        => 'text',
					'constant'    => 'SMTP_MICROSOFT_CLIENT_ID',
					'description' => __( 'Application (client) ID of an app registered in Microsoft Entra ID with the delegated Mail.Send permission.', 'smtp' ),
				),
				'microsoft_client_secret' => array(
					'label'    => __( 'Client secret', 'smtp' ),
					'type'     => 'password',
					'constant' => 'SMTP_MICROSOFT_CLIENT_SECRET',
				),
				'microsoft_refresh_token' => array(
					'label'       => __( 'Refresh token', 'smtp' ),
					'type'        => 'password',
					'constant'    => 'SMTP_MICROSOFT_REFRESH_TOKEN',
					'description' => __( 'Refresh token of the Microsoft account that sends the email, with the Mail.Send and offline_access scopes. Microsoft sends from that account, or from an alias it is allowed to send as. Microsoft replaces it on every use, and the site keeps the newest one: this one is only needed again when it is changed.', 'smtp' ),
				),
			),
			'send'        => array( $this, 'send' ),
			'check'       => array( $this, 'check' ),
			// Microsoft throttles per mailbox (30 messages per minute, 10,000 per day), not per application.
			'rate_limits' => array(),
		);
	}

	/**
	 * Delivers the email through the Microsoft Graph API.
	 *
	 * @since 1.3.0
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer PHPMailer instance, with the MIME message built.
	 * @param array                          $values    Resolved field values.
	 * @return true|\WP_Error True when Microsoft accepted the email.
	 */
	public function send( $phpmailer, array $values ) {
		// PHPMailer property names are not snake_case.
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$timeout = (int) $phpmailer->Timeout;

		$token = $this->get_access_token( $values, $timeout );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = wp_remote_post(
			self::SEND_URL,
			array(
				'timeout' => $timeout,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'text/plain',
				),
				'body'    => self::base64( $this->get_raw_message( $phpmailer ) ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		// Graph answers 202 Accepted with an empty body.
		if ( $code >= 200 && $code < 300 ) {
			return true;
		}

		if ( 401 === $code ) {
			// The token was revoked or expired early: the next email asks for a new one.
			delete_transient( $this->get_token_transient( $values ) );
		}

		return new \WP_Error(
			'smtp_microsoft_send',
			sprintf(
				/* translators: 1: HTTP status code, 2: error message returned by Microsoft */
				__( 'Microsoft refused the email (HTTP %1$d): %2$s', 'smtp' ),
				$code,
				$this->redact( self::get_error_message( $response ), $values )
			)
		);
	}

	/**
	 * Returns the token endpoint of a tenant.
	 *
	 * @since 1.3.0
	 *
	 * @param array $values Resolved field values.
	 * @return string Token endpoint URL.
	 */
	public static function get_token_url( array $values ): string {
		return sprintf( self::TOKEN_URL, rawurlencode( self::get_tenant( $values ) ) );
	}

	/**
	 * Returns the tenant of a set of credentials.
	 *
	 * @since 1.3.0
	 *
	 * @param array $values Resolved field values.
	 * @return string Tenant ID or domain.
	 */
	private static function get_tenant( array $values ): string {
		$tenant = trim( (string) ( $values['microsoft_tenant'] ?? '' ) );

		return '' === $tenant ? self::DEFAULT_TENANT : $tenant;
	}

	/**
	 * Checks that Microsoft still issues an access token.
	 *
	 * Skips the cached token, which keeps working for a while after the access was removed.
	 *
	 * @since 1.4.0
	 *
	 * @param array $values  Resolved field values.
	 * @param int   $timeout Request timeout in seconds.
	 * @return true|\WP_Error True when it does.
	 */
	public function check( array $values, int $timeout ) {
		$token = $this->get_access_token( $values, $timeout, true );

		return is_wp_error( $token ) ? $token : true;
	}

	/**
	 * Returns a valid access token, from the cache or from the token endpoint.
	 *
	 * @since 1.3.0
	 *
	 * Microsoft also issues a new refresh token, which is stored and used for the next exchange.
	 *
	 * @param array $values  Resolved field values.
	 * @param int   $timeout Request timeout in seconds.
	 * @param bool  $force   Optional. Whether to skip the cached token. Default false.
	 * @return string|\WP_Error Access token, or an error when Microsoft did not issue one.
	 */
	private function get_access_token( array $values, int $timeout, bool $force = false ) {
		$transient = $this->get_token_transient( $values );

		$cached = $force ? false : get_transient( $transient );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}

		$refresh_token = $this->get_refresh_token( $values );

		$response = wp_remote_post(
			self::get_token_url( $values ),
			array(
				'timeout' => $timeout,
				'body'    => array(
					'grant_type'    => 'refresh_token',
					'client_id'     => (string) $values['microsoft_client_id'],
					'client_secret' => (string) $values['microsoft_client_secret'],
					'refresh_token' => $refresh_token,
					'scope'         => self::SCOPE,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code || ! is_array( $body ) || empty( $body['access_token'] ) || ! is_string( $body['access_token'] ) ) {
			return new \WP_Error(
				'smtp_microsoft_token',
				sprintf(
					/* translators: 1: HTTP status code, 2: error message returned by Microsoft */
					__( 'Microsoft did not issue an access token (HTTP %1$d): %2$s', 'smtp' ),
					$code,
					$this->redact( self::get_error_message( $response ), $values )
				)
			);
		}

		if ( isset( $body['refresh_token'] ) && is_string( $body['refresh_token'] ) && '' !== $body['refresh_token'] && $refresh_token !== $body['refresh_token'] ) {
			$this->credentials->set( $this->get_refresh_token_key( $values ), $body['refresh_token'] );
		}

		$expires_in = isset( $body['expires_in'] ) ? (int) $body['expires_in'] : 3600;
		// Renews the token a minute early, so it does not expire while an email is sent.
		$ttl = $expires_in - MINUTE_IN_SECONDS;
		if ( $ttl > 0 ) {
			set_transient( $transient, $body['access_token'], $ttl );
		}

		return $body['access_token'];
	}

	/**
	 * Renews the refresh token of every connection that sends through Microsoft.
	 *
	 * Runs daily from the cron event, so the token never stays unused long enough to expire.
	 * Connections that share the same credentials are renewed once. When Microsoft refuses a token,
	 * the `smtp_microsoft_token_refresh_failed` action reports it, which sends a failure alert.
	 * Refresh tokens no connection uses any more are pruned afterwards.
	 *
	 * @since 1.3.0
	 */
	public function refresh_tokens() {
		if ( null === $this->connections ) {
			return;
		}

		$renewed = array();

		foreach ( $this->connections->get_ids() as $id ) {
			$settings = $this->connections->get_settings( $id );
			if ( null === $settings || 'microsoft' !== $settings->get_provider_slug() || ! $settings->is_configured() ) {
				continue;
			}

			$values = $settings->get_provider_values();
			$key    = $this->get_refresh_token_key( $values );
			if ( isset( $renewed[ $key ] ) ) {
				continue;
			}

			$renewed[ $key ] = true;
			$result          = $this->get_access_token( $values, self::CRON_TIMEOUT, true );
			if ( is_wp_error( $result ) ) {
				$error = new \WP_Error(
					'smtp_microsoft_token_refresh',
					sprintf(
						/* translators: 1: connection name, 2: error message */
						__( 'The daily renewal of the Microsoft refresh token of the "%1$s" connection failed, so its emails will fail too. %2$s', 'smtp' ),
						$this->connections->get_label( $id ),
						$result->get_error_message()
					)
				);

				/**
				 * Fires when the daily renewal of a Microsoft refresh token fails.
				 *
				 * The plugin sends a failure alert through the active alert channels.
				 *
				 * @since 1.3.0
				 *
				 * @param \WP_Error $error         Error.
				 * @param string    $connection_id Connection ID.
				 */
				do_action( 'smtp_microsoft_token_refresh_failed', $error, $id );
			}
		}

		$this->prune_tokens();
	}

	/**
	 * Deletes the stored refresh tokens that no Microsoft connection uses any more.
	 *
	 * A stored token can send email as its account for up to about 90 days, so it does not stay
	 * after its connection is deleted, switched to another provider, or given new credentials.
	 *
	 * @since 1.3.0
	 */
	public function prune_tokens() {
		if ( null === $this->connections ) {
			return;
		}

		$used = array();

		foreach ( $this->connections->get_ids() as $id ) {
			$settings = $this->connections->get_settings( $id );
			if ( null !== $settings && 'microsoft' === $settings->get_provider_slug() ) {
				$used[] = $this->get_refresh_token_key( $settings->get_provider_values() );
			}
		}

		foreach ( array_diff( $this->credentials->get_keys( self::REFRESH_TOKEN_PREFIX ), $used ) as $key ) {
			$this->credentials->delete( $key );
		}
	}

	/**
	 * Returns the refresh token to exchange: the newest one Microsoft issued, or the configured one.
	 *
	 * @since 1.3.0
	 *
	 * @param array $values Resolved field values.
	 * @return string Refresh token.
	 */
	private function get_refresh_token( array $values ): string {
		$stored = $this->credentials->get( $this->get_refresh_token_key( $values ) );

		return '' === $stored ? (string) $values['microsoft_refresh_token'] : $stored;
	}

	/**
	 * Returns the key of the secret that holds the newest refresh token of a set of credentials.
	 *
	 * The key depends on the client ID and the configured refresh token, so a new token in the
	 * settings or in `SMTP_MICROSOFT_REFRESH_TOKEN` starts over from it. It does not depend on the
	 * tenant: changing it, for example from `common` to the tenant ID, keeps the newest token.
	 *
	 * @since 1.3.0
	 *
	 * @param array $values Resolved field values.
	 * @return string Secret key.
	 */
	private function get_refresh_token_key( array $values ): string {
		return self::REFRESH_TOKEN_PREFIX . md5( (string) ( $values['microsoft_client_id'] ?? '' ) . '|' . (string) ( $values['microsoft_refresh_token'] ?? '' ) );
	}

	/**
	 * Returns a text that identifies a set of credentials.
	 *
	 * @since 1.3.0
	 *
	 * @param array $values Resolved field values.
	 * @return string Tenant, client ID and configured refresh token.
	 */
	private static function get_credentials_id( array $values ): string {
		return self::get_tenant( $values ) . '|' . (string) ( $values['microsoft_client_id'] ?? '' ) . '|' . (string) ( $values['microsoft_refresh_token'] ?? '' );
	}

	/**
	 * Returns the name of the transient that caches the access token of a set of credentials.
	 *
	 * Each connection may use another Microsoft account, so the name depends on the credentials.
	 *
	 * @since 1.3.0
	 *
	 * @param array $values Resolved field values.
	 * @return string Transient name.
	 */
	private function get_token_transient( array $values ): string {
		return self::TOKEN_TRANSIENT_PREFIX . md5( self::get_credentials_id( $values ) );
	}

	/**
	 * Removes the refresh tokens from a message, in case Microsoft repeats one in an error.
	 *
	 * The mailer only redacts the configured token, not the newest one stored by the plugin.
	 *
	 * @since 1.3.0
	 *
	 * @param string $message Message.
	 * @param array  $values  Resolved field values.
	 * @return string Message without the tokens.
	 */
	private function redact( string $message, array $values ): string {
		$tokens = array();

		foreach ( array_unique( array( $this->get_refresh_token( $values ), (string) ( $values['microsoft_refresh_token'] ?? '' ) ) ) as $token ) {
			if ( '' !== $token ) {
				$tokens[] = $token;
				$tokens[] = rawurlencode( $token );
				$tokens[] = urlencode( $token ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.urlencode_urlencode -- Form bodies encode the token with urlencode().
			}
		}

		return str_replace( array_unique( $tokens ), '[redacted]', $message );
	}

	/**
	 * Returns the MIME message for Microsoft Graph, with the Bcc recipients.
	 *
	 * PHPMailer only writes the Bcc header when it hands the message to `mail()` or sendmail,
	 * and another `phpmailer_init` callback may have switched it to SMTP. Graph reads the
	 * recipients from the headers of a MIME message and removes the Bcc header before delivery.
	 *
	 * @since 1.3.0
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer PHPMailer instance, with the MIME message built.
	 * @return string MIME message.
	 */
	private function get_raw_message( $phpmailer ): string {
		$message = $phpmailer->getSentMIMEMessage();
		$bcc     = $phpmailer->getBccAddresses();
		$headers = preg_split( '/\r?\n\r?\n/', $message, 2 );

		if ( ! empty( $bcc ) && ! preg_match( '/^Bcc:/mi', (string) $headers[0] ) ) {
			$message = $phpmailer->addrAppend( 'Bcc', $bcc ) . $message;
		}

		return $message;
	}

	/**
	 * Returns the error message of a Microsoft API response.
	 *
	 * @since 1.3.0
	 *
	 * @param array $response HTTP response.
	 * @return string Error message, or the response body when it has no known error format.
	 */
	private static function get_error_message( $response ): string {
		$raw  = (string) wp_remote_retrieve_body( $response );
		$body = json_decode( $raw, true );

		if ( is_array( $body ) ) {
			// Graph errors nest the message in an error object.
			if ( isset( $body['error']['message'] ) && is_string( $body['error']['message'] ) ) {
				return $body['error']['message'];
			}
			// OAuth token endpoint errors use an error code and an optional description.
			if ( isset( $body['error'] ) && is_string( $body['error'] ) ) {
				$description = isset( $body['error_description'] ) && is_string( $body['error_description'] ) ? $body['error_description'] : '';

				return '' === $description ? $body['error'] : $body['error'] . ': ' . $description;
			}
		}

		$raw = trim( wp_strip_all_tags( $raw ) );

		return '' === $raw ? __( 'No error message was returned.', 'smtp' ) : mb_substr( $raw, 0, 200, 'UTF-8' );
	}

	/**
	 * Encodes a string with base64, as Graph requires for a MIME message.
	 *
	 * @since 1.3.0
	 *
	 * @param string $data Data to encode.
	 * @return string Encoded data.
	 */
	private static function base64( string $data ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The Graph API requires a base64 encoded MIME message.
		return base64_encode( $data );
	}
}
