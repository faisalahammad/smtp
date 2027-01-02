<?php
/**
 * Class WordPress\SMTP\Protected_Emails
 *
 * @package smtp
 */

namespace WordPress\SMTP;

/**
 * Tells which emails must never have their message body stored in the log.
 *
 * Emails that carry a login link (password reset, new user, email change confirmation, privacy request
 * confirmation) would let anyone who can read the log take over the account. WordPress does not mark
 * them, so the body is checked for the links core puts in them. The multisite welcome emails can send a
 * password without such a link, so the password core passes to their filters is looked for too. When in
 * doubt the body is not stored.
 *
 * @since 1.4.0
 */
class Protected_Emails {

	/**
	 * Pattern for the links of the emails core sends: a secret key in the query string, a password
	 * reset, confirmation or recovery mode action, the login page (the multisite welcome emails send the
	 * password in plain text next to it), an account activation page, an invitation to a site and the download of a personal data export.
	 *
	 * `;` also matches the end of `&amp;` in an HTML email.
	 *
	 * @since 1.4.0
	 */
	const LINK_PATTERN = '~(?:[?&;](?:key|rp_key|login_key|confirm_key|request_id|newuseremail|adminhash|network_admin_hash|rm_token|rm_key)=|[?&;]action=(?:rp|resetpass|confirmaction|enter_recovery_mode)\b|wp-login\.php|wp-activate\.php|/newbloguser/|wp-personal-data-exports/)~i';

	/**
	 * Passwords of the welcome emails built in this request.
	 *
	 * @since 1.4.0
	 *
	 * @var string[]
	 */
	private $passwords = array();

	/**
	 * Registers the hooks.
	 *
	 * @since 1.4.0
	 */
	public function add_hooks() {
		add_filter( 'update_welcome_email', array( $this, 'remember_site_password' ), 10, 4 );
		add_filter( 'update_welcome_user_email', array( $this, 'remember_user_password' ), 10, 3 );
	}

	/**
	 * Remembers the password of the multisite new site email.
	 *
	 * @since 1.4.0
	 *
	 * @param mixed $welcome_email Email text, returned unchanged.
	 * @param mixed $blog_id       Site ID.
	 * @param mixed $user_id       User ID.
	 * @param mixed $password      Password of the user, or "N/A" when the account is not new.
	 * @return mixed The email text.
	 */
	public function remember_site_password( $welcome_email, $blog_id = 0, $user_id = 0, $password = '' ) {
		$this->remember( $password );

		return $welcome_email;
	}

	/**
	 * Remembers the password of the multisite new user email.
	 *
	 * @since 1.4.0
	 *
	 * @param mixed $welcome_email Email text, returned unchanged.
	 * @param mixed $user_id       User ID.
	 * @param mixed $password      Password of the user.
	 * @return mixed The email text.
	 */
	public function remember_user_password( $welcome_email, $user_id = 0, $password = '' ) {
		$this->remember( $password );

		return $welcome_email;
	}

	/**
	 * Returns whether an email has a login link or a new password, so its body must never be stored.
	 *
	 * @since 1.4.0
	 *
	 * @param array $mail_data Email data, as passed to `wp_mail_succeeded`.
	 * @return bool True when the body must not be stored.
	 */
	public function is_protected( array $mail_data ): bool {
		$message = isset( $mail_data['message'] ) && is_string( $mail_data['message'] ) ? $mail_data['message'] : '';

		foreach ( $this->passwords as $password ) {
			if ( false !== strpos( $message, $password ) ) {
				return true;
			}
		}

		// A redirect or click tracking URL carries the link percent encoded.
		return 1 === preg_match( self::LINK_PATTERN, $message ) || 1 === preg_match( self::LINK_PATTERN, rawurldecode( $message ) );
	}

	/**
	 * Adds a password to look for.
	 *
	 * @since 1.4.0
	 *
	 * @param mixed $password Password, as passed to a welcome email filter.
	 */
	private function remember( $password ) {
		// Core passes "N/A" for an account that already existed, which is not a secret.
		if ( is_string( $password ) && '' !== $password && 'N/A' !== $password ) {
			$this->passwords[] = $password;
		}
	}
}
