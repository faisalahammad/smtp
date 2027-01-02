<?php
/**
 * Class WordPress\SMTP\Error_Hints
 *
 * @package smtp
 */

namespace WordPress\SMTP;

/**
 * Explains what to check when an email could not be sent.
 *
 * The get() method reads the connection log: WordPress translates the PHPMailer error messages, while
 * the server replies and the SMTP class log lines stay the same on every site. The get_for_error()
 * method serves the email log, which keeps only the error message.
 *
 * @since 1.2.0
 */
class Error_Hints {

	/**
	 * Returns a hint for a failed connection log.
	 *
	 * @since 1.2.0
	 *
	 * @param string $log Connection log.
	 * @return string Translated hint, or an empty string when the problem is not recognized.
	 */
	public static function get( string $log ): string {
		foreach ( self::get_rules() as $rule ) {
			// Rules can come from other plugins, so skip the ones that are not complete.
			if ( isset( $rule['regex'], $rule['hint'] ) && is_string( $rule['regex'] ) && preg_match( $rule['regex'], $log ) ) {
				return (string) $rule['hint'];
			}
		}

		return '';
	}

	/**
	 * Returns a hint for the error message of a logged email.
	 *
	 * The message is rewritten into the connection log lines that get() knows.
	 *
	 * @since 1.4.0
	 *
	 * @param string $error Error message.
	 * @return string Translated hint, or an empty string when the problem is not recognized.
	 */
	public static function get_for_error( string $error ): string {
		// A rejected sender reads "command failed,reply,code,".
		$log = (string) preg_replace( '/command failed,(.*?),(\d{3}),/', 'command failed: $2 $1 ', $error );

		// Failures that PHPMailer only describes with a message that core translates, see WP_PHPMailer.
		// phpcs:disable WordPress.WP.I18n.MissingArgDomain
		$messages = array(
			'command failed: 535'                => array( 'SMTP Error: Could not authenticate.', __( 'SMTP Error: Could not authenticate.' ) ),
			'RCPT TO command failed'             => array( 'SMTP Error: The following recipients failed: ', __( 'SMTP Error: The following recipients failed: ' ) ),
			'DATA command failed'                => array( 'SMTP Error: Data not accepted.', __( 'SMTP Error: Data not accepted.' ) ),
			'Failed to connect to server'        => array( 'SMTP Error: Could not connect to SMTP host.', __( 'SMTP Error: Could not connect to SMTP host.' ) ),
			"Sending with mail()\nResult: false" => array( 'Could not instantiate mail function.', __( 'Could not instantiate mail function.' ) ),
		);
		// phpcs:enable WordPress.WP.I18n.MissingArgDomain

		foreach ( $messages as $line => $variants ) {
			foreach ( $variants as $message ) {
				// Case differs between core and the PHPMailer of WordPress 6.7 and older.
				if ( false !== stripos( $error, trim( $message ) ) ) {
					$log .= "\n" . $line;
					break;
				}
			}
		}

		return self::get( $log );
	}

	/**
	 * Returns the hint rules, in the order they are checked.
	 *
	 * The first rule that matches wins, so a specific rule has to come before a general one.
	 *
	 * @since 1.4.0
	 *
	 * @return array Rules, each with an `id`, a `regex` and a `hint`.
	 */
	private static function get_rules(): array {
		// The greeting of a Microsoft 365 server.
		$microsoft = '(?i:SERVER -> CLIENT: 220[- ]\S+\.(?:outlook|office365)\.com\s)';

		$rules = array(
			// Servers answer AUTH with 530 or 538 when encryption is off, so check this before the login replies.
			array(
				'id'    => 'encryption-required',
				'regex' => '/command failed: (?:538\b|[^\n]*(?:STARTTLS|Encryption required))/i',
				'hint'  => __( 'The server only accepts a login over an encrypted connection. Set Encryption to TLS for port 587, or to SSL for port 465.', 'smtp' ),
			),
			// Microsoft blocks passwords here whatever the SMTP AUTH setting of the mailbox is.
			array(
				'id'    => 'microsoft-basic-auth-blocked',
				'regex' => '/command failed: 550[- ]5\.7\.30\b/',
				'hint'  => __( 'Microsoft 365 no longer accepts a username and password over SMTP for this account. Switch the connection to the Microsoft 365 / Outlook provider, which signs in with OAuth.', 'smtp' ),
			),
			// Any Exchange server can answer 535 5.7.3 and 530 5.7.57, so those also need a greeting from Microsoft 365.
			// The server answers 530 5.7.57 to an email sent without a login, so Authentication comes first.
			array(
				'id'    => 'microsoft-login-required',
				'regex' => '/^(?=[\s\S]*?' . $microsoft . ')[\s\S]*?command failed: 530[- ]5\.7\.57\b/',
				'hint'  => __( 'Microsoft 365 did not accept the email without a login. Turn on Authentication and enter your username and password, or switch the connection to the Microsoft 365 / Outlook provider, which signs in with OAuth.', 'smtp' ),
			),
			array(
				'id'    => 'microsoft-login-rejected',
				'regex' => '/command failed: 535[- ]5\.7\.139\b|^(?=[\s\S]*?' . $microsoft . ')[\s\S]*?command failed: 535[- ]5\.7\.3\b/',
				'hint'  => __( 'Microsoft 365 did not accept the login. Switch the connection to the Microsoft 365 / Outlook provider, which signs in with OAuth, or turn on Authenticated SMTP for the mailbox in the Microsoft 365 admin center. If it is already on, check that the username and password are correct.', 'smtp' ),
			),
			array(
				'id'    => 'login-required',
				'regex' => '/command failed: 530\b/',
				'hint'  => __( 'The server requires a login. Turn on Authentication and enter your username and password.', 'smtp' ),
			),
			// Written by the SMTP class when the server does not list AUTH. Comes before the login replies.
			array(
				'id'    => 'auth-not-offered',
				'regex' => '/Authentication is not allowed at this stage/',
				'hint'  => __( 'The server does not offer a login on this connection. Set Encryption to TLS for port 587, or to SSL for port 465. If your server needs no login, turn off Authentication.', 'smtp' ),
			),
			array(
				'id'    => 'google-sign-in',
				'regex' => '/command failed: 534[- ]5\.7\.(?:9|14)\b/',
				'hint'  => __( 'Google blocked the login. Turn on 2-Step Verification for the account and use an app password as the password, or use the Google provider.', 'smtp' ),
			),
			array(
				'id'    => 'login-rejected',
				'regex' => '/command failed: 53[458]\b/',
				'hint'  => __( 'The server rejected the login. Check the username and password. Many providers need a separate SMTP login and SMTP key or app password, and an API key or your account password will not work.', 'smtp' ),
			),
			array(
				'id'    => 'unknown-host',
				'regex' => '/Failed to connect to server: [^\n]*(getaddrinfo|getaddresses|not known|nodename)/i',
				'hint'  => __( 'The host name could not be found. Check the Host setting for typos.', 'smtp' ),
			),
			array(
				'id'    => 'tls-certificate',
				'regex' => '/certificate verify failed|did not match expected CN|self[- ]signed certificate/i',
				'hint'  => __( 'The encrypted connection could not be set up, because the certificate of the server could not be verified. Check that the Host setting is the name in the certificate. If it is, the certificate may be expired or self-signed, so ask your provider.', 'smtp' ),
			),
			array(
				'id'    => 'encryption-failed',
				'regex' => '/(?i:SSL operation failed|Failed to enable crypto)|STARTTLS command failed|CLIENT -> SERVER: STARTTLS\s+SERVER -> CLIENT: 220(?![\s\S]*CLIENT -> SERVER: EHLO)/',
				'hint'  => __( 'The encrypted connection could not be set up. Check that the Encryption setting matches the port, and that the host name matches the certificate of the server.', 'smtp' ),
			),
			// A 421 also means the server is shutting down, so it needs a sign of a limit. It can be the greeting, the first line of the log.
			array(
				'id'    => 'rate-limited',
				'regex' => '/(?:(?<!QUIT )command failed: |^SERVER -> CLIENT: )421\b[^\n]*(?:too many|rate limit|rate exceeded|throttl)/i',
				'hint'  => __( 'The server is limiting how fast or how many connections you can use. Wait a few minutes, send fewer emails at once, and check the sending limits of your provider.', 'smtp' ),
			),
			array(
				'id'    => 'temporary-failure',
				'regex' => '/(?<!QUIT )command failed: (?:421|45[01])\b/',
				'hint'  => __( 'The server reported a temporary error, for example greylisting. Send the email again in a few minutes. If it keeps failing, contact your provider.', 'smtp' ),
			),
			array(
				'id'    => 'connection-failed',
				'regex' => '/Failed to connect to server/',
				'hint'  => __( 'The server could not be reached. Check the host and port. Port 465 needs SSL and port 587 needs TLS. If they are correct, your hosting company may be blocking the port, so try 587 or ask them.', 'smtp' ),
			),
			array(
				'id'    => 'relay-denied',
				'regex' => '/command failed: 55[034]\b[^\n]*relay/i',
				'hint'  => __( 'The server will not relay this email. Turn on Authentication with a valid username and password, and check that the From email is on a domain your provider allows.', 'smtp' ),
			),
			array(
				'id'    => 'sender-not-owned',
				'regex' => '/MAIL FROM command failed: 553\b|command failed: 553\b[^\n]*(?:sender|not owned)/i',
				'hint'  => __( 'The login is not allowed to send from this address. Set the From email to the address of the account, or to one your provider has verified.', 'smtp' ),
			),
			// A 552 is also used for a full mailbox or a blocked attachment, so it needs a sign of a size limit.
			array(
				'id'    => 'message-too-large',
				'regex' => '/(?:MAIL FROM|DATA(?: END)?) command failed: 552\b[^\n]*(?:5\.3\.4|5\.2\.3|size|too large)/i',
				'hint'  => __( 'The message is too large for the server. Make the attachments smaller, or ask your provider for the size limit.', 'smtp' ),
			),
			array(
				'id'    => 'spam-or-policy',
				'regex' => '/command failed: 554\b[^\n]*(?:spam|policy|blocked|blacklist|blocklist)/i',
				'hint'  => __( 'The server rejected the email as spam or against a policy. Check the logs of your provider, and check that SPF, DKIM and DMARC are set up for your domain.', 'smtp' ),
			),
			array(
				'id'    => 'sender-rejected',
				'regex' => '/MAIL FROM command failed/',
				'hint'  => __( 'The server rejected the sender. Set the From email to an address your provider has verified, and check "Also replace addresses set by other plugins" under From email if another plugin changes it.', 'smtp' ),
			),
			array(
				'id'    => 'recipient-rejected',
				'regex' => '/RCPT TO command failed/',
				'hint'  => __( 'The server rejected the recipient. Check the address. Your provider may also only allow certain recipients, for example on a trial account.', 'smtp' ),
			),
			array(
				'id'    => 'message-rejected',
				'regex' => '/DATA(?: END)? command failed/',
				'hint'  => __( 'The server rejected the message. Check the logs and sending limits of your provider.', 'smtp' ),
			),
			array(
				'id'    => 'mail-function',
				'regex' => '/Sending with mail\(\)[\s\S]*Result: false/',
				'hint'  => __( 'This server cannot send email with the default WordPress mailer. Configure an SMTP server in the Settings tab.', 'smtp' ),
			),
		);

		/**
		 * Filters the rules that explain a failed email.
		 *
		 * The first rule whose regular expression matches the connection log gives the hint. In the email
		 * log, get_for_error() passes the logged error message instead. Put a rule at the start of the list to have it checked before the built-in ones.
		 *
		 * @since 1.4.0
		 *
		 * @param array $rules Rules, each an array with an `id`, a `regex` and a translated `hint`.
		 */
		return (array) apply_filters( 'smtp_error_hints', $rules );
	}
}
