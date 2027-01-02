<?php
/**
 * Class WordPress\SMTP\Alerts\Alert_Message
 *
 * @package smtp
 */

namespace WordPress\SMTP\Alerts;

use WordPress\SMTP\Admin\Admin_Page;

/**
 * Format-neutral description of an alert.
 *
 * All values are plain text. Each channel adds its own markup and escaping.
 *
 * @since 1.3.0
 */
class Alert_Message {

	/**
	 * Alert to describe.
	 *
	 * @since 1.3.0
	 * @var Alert
	 */
	private $alert;

	/**
	 * Constructor.
	 *
	 * @since 1.3.0
	 *
	 * @param Alert $alert Alert to describe.
	 */
	public function __construct( Alert $alert ) {
		$this->alert = $alert;
	}

	/**
	 * Returns the title, with a `%s` placeholder for the site.
	 *
	 * The channel replaces it, so it can use a link or the plain site name.
	 *
	 * @since 1.3.0
	 *
	 * @return string Title format.
	 */
	public function get_title(): string {
		if ( $this->is_test() ) {
			/* translators: %s: site name or link to the site */
			return __( 'Test alert from %s.', 'smtp' );
		}

		/* translators: %s: site name or link to the site */
		return __( 'An email failed to send on %s', 'smtp' );
	}

	/**
	 * Returns the sentence that follows the title.
	 *
	 * @since 1.3.0
	 *
	 * @return string Summary, empty for a failure.
	 */
	public function get_summary(): string {
		return $this->is_test() ? __( 'Alerts about failed emails will be posted here.', 'smtp' ) : '';
	}

	/**
	 * Returns the details of the failed email.
	 *
	 * @since 1.3.0
	 *
	 * @return array[] List of fields, each with a `label` and a `value`. Empty values are left out.
	 */
	public function get_fields(): array {
		if ( $this->is_test() ) {
			return array();
		}

		$fields = array(
			array(
				'label' => __( 'Error', 'smtp' ),
				'value' => $this->alert->get_error(),
			),
			array(
				'label' => __( 'To', 'smtp' ),
				'value' => implode( ', ', $this->alert->get_recipients() ),
			),
			array(
				'label' => __( 'Subject', 'smtp' ),
				'value' => $this->alert->get_subject(),
			),
		);

		return array_values(
			array_filter(
				$fields,
				static function ( array $field ): bool {
					return '' !== $field['value'];
				}
			)
		);
	}

	/**
	 * Returns the sentence that counts the failures since the previous alert.
	 *
	 * @since 1.3.0
	 *
	 * @return string Sentence, empty when the alert reports a single failure.
	 */
	public function get_failures_text(): string {
		$failures = $this->alert->get_failures();

		if ( $this->is_test() || $failures < 2 ) {
			return '';
		}

		return sprintf(
			/* translators: %d: number of failed emails */
			_n( '%d email failed since the previous alert.', '%d emails failed since the previous alert.', $failures, 'smtp' ),
			$failures
		);
	}

	/**
	 * Returns the URL of the failed emails in the log.
	 *
	 * @since 1.3.0
	 *
	 * @return string URL, empty for a test alert.
	 */
	public function get_log_url(): string {
		return $this->is_test() ? '' : add_query_arg( 'status', 'failed', Admin_Page::get_url( 'log' ) );
	}

	/**
	 * Returns the link text for the log URL.
	 *
	 * @since 1.3.0
	 *
	 * @return string Link text.
	 */
	public function get_log_label(): string {
		return __( 'View failed emails', 'smtp' );
	}

	/**
	 * Returns the site name.
	 *
	 * @since 1.3.0
	 *
	 * @return string Site name, without HTML entities.
	 */
	public function get_site_name(): string {
		return wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/**
	 * Returns the site URL.
	 *
	 * @since 1.3.0
	 *
	 * @return string Home URL.
	 */
	public function get_site_url(): string {
		return home_url( '/' );
	}

	/**
	 * Shortens a text to the length limit of a channel.
	 *
	 * @since 1.3.0
	 *
	 * @param string $text  Text.
	 * @param int    $limit Highest number of characters, including the ellipsis.
	 * @return string Text that fits the limit.
	 */
	public static function truncate( string $text, int $limit ): string {
		if ( $limit < 1 ) {
			return '';
		}

		return mb_strlen( $text, 'UTF-8' ) > $limit ? mb_substr( $text, 0, $limit - 1, 'UTF-8' ) . '…' : $text;
	}

	/**
	 * Whether the alert is a test alert.
	 *
	 * @since 1.3.0
	 *
	 * @return bool True for a test alert.
	 */
	private function is_test(): bool {
		return Alert::TYPE_TEST === $this->alert->get_type();
	}
}
