<?php
/**
 * Class WordPress\SMTP\Alerts\Discord_Channel
 *
 * @package smtp
 */

namespace WordPress\SMTP\Alerts;

/**
 * Sends alerts to a Discord channel through a channel webhook.
 *
 * @since 1.3.0
 */
class Discord_Channel extends Http_Channel {

	/**
	 * Highest length of a message, counted in UTF-16 units like the longest way Discord could count.
	 *
	 * @since 1.3.0
	 */
	const MESSAGE_LENGTH = 2000;

	/**
	 * Highest length of the error. Escaping can double a text, so the limits keep the whole message under the 2000 characters of Discord.
	 *
	 * @since 1.3.0
	 */
	const ERROR_TEXT_LENGTH = 400;

	/**
	 * Highest length of the site name and of every other value.
	 *
	 * @since 1.3.0
	 */
	const VALUE_LENGTH = 150;

	/**
	 * Accepted webhook URL. The token is part of the URL, so nothing else is allowed in it.
	 *
	 * @since 1.3.0
	 */
	const URL_PATTERN = '#^https://(?:(?:ptb|canary)\.)?(?:discord|discordapp)\.com/api/(?:v[0-9]+/)?webhooks/[0-9]+/[A-Za-z0-9._-]+$#D';

	/**
	 * Characters that Discord reads as formatting, mentions or links.
	 *
	 * @since 1.3.0
	 */
	const SPECIAL_CHARACTERS = '#([\\\\*_~`|<>\#\[\]()@])#';

	/**
	 * Returns the channel ID.
	 *
	 * @since 1.3.0
	 *
	 * @return string Channel ID.
	 */
	public function get_id(): string {
		return 'discord';
	}

	/**
	 * Returns the channel name.
	 *
	 * @since 1.3.0
	 *
	 * @return string Channel name.
	 */
	public function get_label(): string {
		return __( 'Discord', 'smtp' );
	}

	/**
	 * Returns the settings fields.
	 *
	 * The webhook URL can be defined with `SMTP_DISCORD_WEBHOOK_URL`.
	 *
	 * @since 1.3.0
	 *
	 * @return array[] Fields keyed by field key.
	 */
	public function get_fields(): array {
		return array(
			'webhook_url' => array(
				'label'       => __( 'Webhook URL', 'smtp' ),
				'type'        => 'password',
				'description' => __( 'The webhook URL of your Discord channel. It starts with https://discord.com/api/webhooks/ and is stored as a secret.', 'smtp' ),
				'constant'    => 'SMTP_DISCORD_WEBHOOK_URL',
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
		$url = isset( $input['webhook_url'] ) && is_string( $input['webhook_url'] ) ? trim( $input['webhook_url'] ) : '';

		if ( '' !== $url && ! self::is_webhook_url( $url ) ) {
			add_settings_error(
				Alert_Settings::OPTION,
				'smtp_discord_webhook_url',
				__( 'The Discord webhook URL must look like https://discord.com/api/webhooks/ followed by a number, a slash and the token. The previously saved URL was kept.', 'smtp' )
			);
			$url = '';
		}

		return array( 'webhook_url' => $url );
	}

	/**
	 * Whether a webhook URL is set.
	 *
	 * @since 1.3.0
	 *
	 * @param string[] $values Saved values keyed by field key.
	 * @return bool True when alerts can be sent.
	 */
	public function is_configured( array $values ): bool {
		return isset( $values['webhook_url'] ) && self::is_webhook_url( (string) $values['webhook_url'] );
	}

	/**
	 * Posts the alert to the Discord webhook.
	 *
	 * Mentions are turned off, so an error text can never ping a role or the whole server.
	 *
	 * @since 1.3.0
	 *
	 * @param Alert    $alert  Alert to deliver.
	 * @param string[] $values Saved values keyed by field key.
	 * @return true|\WP_Error True on success, an error otherwise.
	 */
	public function send( Alert $alert, array $values ) {
		if ( ! $this->is_configured( $values ) ) {
			return new \WP_Error( 'smtp_discord_not_configured', __( 'The Discord webhook URL is missing or invalid.', 'smtp' ) );
		}

		return $this->post_json(
			$values['webhook_url'],
			array(
				'content'          => $this->build_message( $alert ),
				'allowed_mentions' => array( 'parse' => array() ),
				// SUPPRESS_EMBEDS, so the links do not open a preview.
				'flags'            => 4,
			)
		);
	}

	/**
	 * Builds the message, in Discord markdown.
	 *
	 * Values are cut before they are escaped, so no escape is ever cut in half.
	 *
	 * @since 1.3.0
	 *
	 * @param Alert $alert Alert to describe.
	 * @return string Message text.
	 */
	public function build_message( Alert $alert ): string {
		$message = new Alert_Message( $alert );
		$link    = self::link( $message->get_site_url(), Alert_Message::truncate( $message->get_site_name(), self::VALUE_LENGTH ) );
		$title   = sprintf( self::escape( $message->get_title() ), $link );

		if ( Alert::TYPE_TEST === $alert->get_type() ) {
			return '✅ ' . $title . ' ' . self::escape( $message->get_summary() );
		}

		$lines = array( '⚠️ **' . $title . '**' );

		foreach ( $message->get_fields() as $index => $field ) {
			// The error comes first and gets the most room.
			$value   = Alert_Message::truncate( $field['value'], 0 === $index ? self::ERROR_TEXT_LENGTH : self::VALUE_LENGTH );
			$lines[] = '**' . self::escape( $field['label'] ) . ':** ' . self::escape( $value );
		}

		if ( '' !== $message->get_failures_text() ) {
			$lines[] = self::escape( $message->get_failures_text() );
		}

		$text = implode( "\n", $lines );
		$link = self::link( $message->get_log_url(), $message->get_log_label() );

		// The link is the only optional part: a very long site URL must not make Discord refuse the alert.
		return self::length( $text . "\n" . $link ) <= self::MESSAGE_LENGTH ? $text . "\n" . $link : $text;
	}

	/**
	 * Whether a text is a Discord webhook URL.
	 *
	 * @since 1.3.0
	 *
	 * @param string $url Text to check.
	 * @return bool True for a webhook URL.
	 */
	private static function is_webhook_url( string $url ): bool {
		return 1 === preg_match( self::URL_PATTERN, $url );
	}

	/**
	 * Counts the length of a text in UTF-16 units.
	 *
	 * @since 1.3.0
	 *
	 * @param string $text Text.
	 * @return int Length.
	 */
	private static function length( string $text ): int {
		if ( function_exists( 'mb_convert_encoding' ) ) {
			return (int) ( strlen( mb_convert_encoding( $text, 'UTF-16LE', 'UTF-8' ) ) / 2 );
		}

		return self::length_without_mbstring( $text );
	}

	/**
	 * Counts the length of a text in UTF-16 units without mbstring.
	 *
	 * A character outside the Basic Multilingual Plane takes two UTF-16 units. Invalid UTF-8 falls
	 * back to the byte count, which is never less than the UTF-16 length.
	 *
	 * @since 1.3.1
	 *
	 * @param string $text Text.
	 * @return int Length.
	 */
	private static function length_without_mbstring( string $text ): int {
		$characters    = preg_match_all( '/./us', $text );
		$supplementary = preg_match_all( '/[\x{10000}-\x{10FFFF}]/u', $text );

		if ( false === $characters || false === $supplementary ) {
			return strlen( $text );
		}

		return $characters + $supplementary;
	}

	/**
	 * Builds a link that opens no preview.
	 *
	 * @since 1.3.0
	 *
	 * @param string $url  URL.
	 * @param string $text Link text, not escaped.
	 * @return string Markdown link.
	 */
	private static function link( string $url, string $text ): string {
		return '[' . self::escape( $text ) . '](<' . esc_url_raw( $url ) . '>)';
	}

	/**
	 * Escapes a text so Discord shows it as it is.
	 *
	 * Escaping `<` and `@` also stops mentions and custom emoji in the text.
	 *
	 * @since 1.3.0
	 *
	 * @param string $text Plain text.
	 * @return string Escaped text.
	 */
	private static function escape( string $text ): string {
		return (string) preg_replace( self::SPECIAL_CHARACTERS, '\\\\$1', $text );
	}
}
