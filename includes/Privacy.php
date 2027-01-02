<?php
/**
 * Class WordPress\SMTP\Privacy
 *
 * @package smtp
 */

namespace WordPress\SMTP;

use WordPress\SMTP\Alerts\Alert_Settings;

/**
 * Integrates the email log with the WordPress privacy tools.
 *
 * Log entries sent to an address are included in personal data exports and removed on
 * erasure, and the privacy policy guide explains what is logged.
 *
 * @since 1.2.0
 */
class Privacy {

	/**
	 * Exporter and eraser key.
	 *
	 * @since 1.2.0
	 */
	const KEY = 'smtp';

	/**
	 * Number of log entries handled per exporter or eraser page.
	 *
	 * @since 1.2.0
	 */
	const PER_PAGE = 100;

	/**
	 * Log repository.
	 *
	 * @since 1.2.0
	 * @var Log_Repository
	 */
	private $repository;

	/**
	 * Alert settings.
	 *
	 * @since 1.3.0
	 * @var Alert_Settings
	 */
	private $alert_settings;

	/**
	 * Log settings.
	 *
	 * @since 1.3.0
	 * @var Log_Settings
	 */
	private $settings;

	/**
	 * Connections, to know the addresses the site sends with.
	 *
	 * @since 1.4.0
	 * @var Connections|null
	 */
	private $connections;

	/**
	 * Constructor.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 Added the `$alert_settings` and `$settings` parameters.
	 *
	 * @since 1.4.0 Added the `$connections` parameter.
	 *
	 * @param Log_Repository    $repository     Log repository.
	 * @param Alert_Settings    $alert_settings Alert settings.
	 * @param Log_Settings|null $settings       Optional. Log settings. Default the stored settings.
	 * @param Connections|null  $connections    Optional. Connections. Default none.
	 */
	public function __construct( Log_Repository $repository, Alert_Settings $alert_settings, ?Log_Settings $settings = null, ?Connections $connections = null ) {
		$this->repository     = $repository;
		$this->alert_settings = $alert_settings;
		$this->settings       = $settings ?? new Log_Settings();
		$this->connections    = $connections;
	}

	/**
	 * Registers the hooks.
	 *
	 * @since 1.2.0
	 */
	public function add_hooks() {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
		add_action( 'admin_init', array( $this, 'add_policy_content' ) );
	}

	/**
	 * Registers the email log exporter.
	 *
	 * @since 1.2.0
	 *
	 * @param array $exporters Registered exporters.
	 * @return array Registered exporters.
	 */
	public function register_exporter( $exporters ) {
		$exporters[ self::KEY ] = array(
			'exporter_friendly_name' => __( 'SMTP email log', 'smtp' ),
			'callback'               => array( $this, 'export' ),
		);

		return $exporters;
	}

	/**
	 * Registers the email log eraser.
	 *
	 * @since 1.2.0
	 *
	 * @param array $erasers Registered erasers.
	 * @return array Registered erasers.
	 */
	public function register_eraser( $erasers ) {
		$erasers[ self::KEY ] = array(
			'eraser_friendly_name' => __( 'SMTP email log', 'smtp' ),
			'callback'             => array( $this, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * Exports the log entries that name an email address.
	 *
	 * @since 1.2.0
	 * @since 1.4.0 Also finds the address in the Cc, Bcc, Reply-To and From of an email.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page, starting at 1.
	 * @return array Exported data and whether the export is done.
	 */
	public function export( $email, $page = 1 ): array {
		$page    = max( 1, (int) $page );
		$entries = $this->get_entries( (string) $email, ( $page - 1 ) * self::PER_PAGE );
		$data    = array();

		foreach ( $entries as $entry ) {
			$rows = array(
				array(
					'name'  => __( 'Date', 'smtp' ),
					'value' => get_date_from_gmt( $entry['created_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ),
				),
			);

			// An email can name the person in any of these fields. Only their own address is shown, never
			// the other people on the email.
			$address_fields = array(
				'recipient'    => __( 'To', 'smtp' ),
				'cc'           => __( 'Cc', 'smtp' ),
				'bcc'          => __( 'Bcc', 'smtp' ),
				'reply_to'     => __( 'Reply-To', 'smtp' ),
				'from_address' => __( 'From', 'smtp' ),
			);

			$received = false;

			foreach ( $address_fields as $column => $label ) {
				$own = self::get_own_recipient( (string) ( $entry[ $column ] ?? '' ), (string) $email );

				if ( '' !== $own ) {
					$received = $received || in_array( $column, array( 'recipient', 'cc', 'bcc' ), true );

					$rows[] = array(
						'name'  => $label,
						'value' => $own,
					);
				}
			}

			$rows[] = array(
				'name'  => __( 'Subject', 'smtp' ),
				'value' => $entry['subject'],
			);
			$rows[] = array(
				'name'  => __( 'Status', 'smtp' ),
				'value' => 'sent' === $entry['status'] ? __( 'Sent', 'smtp' ) : __( 'Failed', 'smtp' ),
			);
			$rows[] = array(
				'name'  => __( 'Error', 'smtp' ),
				'value' => $entry['error'],
			);

			// The message is only there when the Store email content setting kept it, and only for the people
			// it was sent to. A From or Reply-To address, such as the one of the site, must not get it.
			if ( $received && Log_Repository::CONTENT_STORED === ( $entry['content_status'] ?? '' ) && '' !== (string) ( $entry['message'] ?? '' ) ) {
				$rows[] = array(
					'name'  => __( 'Message', 'smtp' ),
					'value' => $entry['message'],
				);
			}

			$data[] = array(
				'group_id'    => 'smtp-email-log',
				'group_label' => __( 'Email log', 'smtp' ),
				'item_id'     => 'smtp-email-log-' . $entry['id'],
				'data'        => $rows,
			);
		}

		return array(
			'data' => $data,
			'done' => count( $entries ) < self::PER_PAGE,
		);
	}

	/**
	 * Deletes the log entries that name an email address.
	 *
	 * Every page starts from the first remaining entry, as the previous ones are gone.
	 *
	 * @since 1.2.0
	 * @since 1.4.0 Also finds the address in the Cc, Bcc, Reply-To and From of an email.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page, starting at 1. Unused.
	 * @return array Eraser response.
	 */
	public function erase( $email, $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Required by the eraser callback signature.
		$entries = $this->get_entries( (string) $email, 0 );
		$removed = $this->repository->delete( wp_list_pluck( $entries, 'id' ) );

		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => count( $entries ) < self::PER_PAGE,
		);
	}

	/**
	 * Adds the suggested text to the privacy policy guide.
	 *
	 * @since 1.2.0
	 */
	public function add_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		wp_add_privacy_policy_content( __( 'SMTP', 'smtp' ), wp_kses_post( wpautop( $this->get_policy_text() ) ) );
	}

	/**
	 * Returns the suggested privacy policy text.
	 *
	 * @since 1.2.0
	 *
	 * @return string Policy text.
	 */
	public function get_policy_text(): string {
		$days = $this->settings->get_retention_days();

		$text = __( 'When this site sends an email, it keeps a log entry with the date, the recipient addresses (and names, when given), the Cc, Bcc, Reply-To and From addresses, the subject, the content type, the Message-ID, how long sending took, whether the email was sent, and the error message when it was not.', 'smtp' );

		if ( Log_Settings::CONTENT_FAILED === $this->settings->get_content_mode() ) {
			$content_days = $this->settings->get_content_retention_days();
			$content      = sprintf(
				/* translators: %d: number of days */
				_n( 'The message content of emails that fail to send is stored too, except emails with a login link, such as a password reset. Attachments are not stored. A daily cleanup deletes a stored message after %d day.', 'The message content of emails that fail to send is stored too, except emails with a login link, such as a password reset. Attachments are not stored. A daily cleanup deletes a stored message after %d days.', $content_days, 'smtp' ),
				$content_days
			);
		} else {
			$content = __( 'The message content and attachments are not stored. If message content was stored earlier, a daily cleanup deletes it after 30 days at most.', 'smtp' );
		}

		$text .= ' ' . $content;

		if ( $days > 0 ) {
			$text .= "\n\n" . sprintf(
				/* translators: %d: number of days */
				_n( 'Log entries are deleted automatically after %d day.', 'Log entries are deleted automatically after %d days.', $days, 'smtp' ),
				$days
			);
		} else {
			$text .= "\n\n" . __( 'Log entries are not deleted automatically.', 'smtp' );
		}

		$text .= "\n\n" . __( 'The log is only visible to administrators. Log entries that name an email address, as a recipient or in the Cc, Bcc, Reply-To or From, are included when that person requests an export of their personal data, and deleted when they request its erasure. For the administration email address of this site, and an address it is set up to send from or reply to, only the recipient, Cc and Bcc are searched.', 'smtp' );

		$services = array();
		foreach ( $this->alert_settings->get_active_channels() as $channel ) {
			$services[] = $channel->get_label();
		}

		if ( array() !== $services ) {
			$text .= "\n\n" . sprintf(
				/* translators: %s: list of services, for example Slack */
				_n( 'When an email fails to send, an alert with the error message, the recipient addresses and the subject is sent to this external service: %s.', 'When an email fails to send, an alert with the error message, the recipient addresses and the subject is sent to these external services: %s.', count( $services ), 'smtp' ),
				implode( wp_get_list_item_separator(), $services )
			);
			$text .= "\n\n" . __( 'The alert can also include the site name, the site URL and a link to the email log.', 'smtp' );
		}

		return $text;
	}

	/**
	 * Returns the addresses of a log entry column that are the given address, without the others.
	 *
	 * Matches like Log_Repository::get_items_by_recipient(): the whole address, or the address in angle brackets.
	 *
	 * @since 1.3.0
	 *
	 * @param string $recipient Value of an address column of the entry, comma separated.
	 * @param string $email     Email address.
	 * @return string Matching recipients, comma separated.
	 */
	private static function get_own_recipient( string $recipient, string $email ): string {
		$email = strtolower( trim( $email ) );
		$own   = array();

		foreach ( explode( ',', $recipient ) as $part ) {
			$part  = trim( $part );
			$lower = strtolower( $part );
			if ( $lower === $email || substr( $lower, -strlen( $email ) - 2 ) === '<' . $email . '>' ) {
				$own[] = $part;
			}
		}

		return implode( ', ', $own );
	}

	/**
	 * Returns a page of the log entries that name an email address.
	 *
	 * @since 1.2.0
	 *
	 * @param string $email  Email address.
	 * @param int    $offset Offset.
	 * @return array[] Entries.
	 */
	private function get_entries( string $email, int $offset ): array {
		$email = trim( $email );

		if ( '' === $email || ! is_email( $email ) ) {
			return array();
		}

		return $this->repository->get_items_by_recipient( $email, self::PER_PAGE, $offset, $this->get_searched_columns( $email ) );
	}

	/**
	 * Returns the address columns to search for an address.
	 *
	 * The From and Reply-To that the site is set up to send with are on most entries. Matching them
	 * would export or erase the whole log, so for such an address only the recipients are searched.
	 * The administration email counts too: without a forced From, other plugins send with it.
	 *
	 * @since 1.4.0
	 *
	 * @param string $email Email address.
	 * @return string[] Column names.
	 */
	private function get_searched_columns( string $email ): array {
		$email = strtolower( $email );
		$ids   = $this->connections ? $this->connections->get_ids() : array();

		if ( strtolower( (string) get_option( 'admin_email' ) ) === $email ) {
			return array( 'recipient', 'cc', 'bcc' );
		}

		foreach ( $ids as $id ) {
			$settings = $this->connections->get_settings( $id );

			if ( null === $settings ) {
				continue;
			}

			$own = array( (string) $settings->get( 'from_email' ), (string) $settings->get( 'reply_to' ) );

			if ( in_array( $email, array_map( 'strtolower', $own ), true ) ) {
				return array( 'recipient', 'cc', 'bcc' );
			}
		}

		return Log_Repository::ADDRESS_COLUMNS;
	}
}
