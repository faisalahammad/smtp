<?php
/**
 * Tests for the Alert_Message class.
 *
 * @package smtp
 */

use WordPress\SMTP\Alerts\Alert;
use WordPress\SMTP\Alerts\Alert_Message;

class Alert_Message_Tests extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();

		update_option( 'blogname', 'Tom & Jerry' );
	}

	public function test_a_failure_describes_the_email_without_markup() {
		$message = new Alert_Message(
			new Alert( Alert::TYPE_FAILURE, 'Bad <host>.', array( 'a@example.org', 'b@example.org' ), 'Hi & bye', 3 )
		);

		$this->assertSame( 'An email failed to send on %s', $message->get_title() );
		$this->assertSame( '', $message->get_summary() );
		$this->assertSame(
			array(
				array(
					'label' => 'Error',
					'value' => 'Bad <host>.',
				),
				array(
					'label' => 'To',
					'value' => 'a@example.org, b@example.org',
				),
				array(
					'label' => 'Subject',
					'value' => 'Hi & bye',
				),
			),
			$message->get_fields()
		);
		$this->assertSame( '3 emails failed since the previous alert.', $message->get_failures_text() );
		$this->assertSame( admin_url( 'tools.php?page=smtp&tab=log&status=failed' ), $message->get_log_url() );
		$this->assertSame( 'View failed emails', $message->get_log_label() );
		$this->assertSame( 'Tom & Jerry', $message->get_site_name() );
		$this->assertSame( home_url( '/' ), $message->get_site_url() );
	}

	public function test_a_single_failure_without_details() {
		$message = new Alert_Message( new Alert( Alert::TYPE_FAILURE ) );

		$this->assertSame( array(), $message->get_fields() );
		$this->assertSame( '', $message->get_failures_text() );
	}

	public function test_a_test_alert_has_a_summary_and_no_details() {
		$message = new Alert_Message( new Alert( Alert::TYPE_TEST, 'Error', array( 'a@example.org' ), 'Subject', 5 ) );

		$this->assertSame( 'Test alert from %s.', $message->get_title() );
		$this->assertSame( 'Alerts about failed emails will be posted here.', $message->get_summary() );
		$this->assertSame( array(), $message->get_fields() );
		$this->assertSame( '', $message->get_failures_text() );
		$this->assertSame( '', $message->get_log_url() );
	}

	/**
	 * @dataProvider data_truncate
	 */
	public function test_truncate( $text, $limit, $expected ) {
		$this->assertSame( $expected, Alert_Message::truncate( $text, $limit ) );
	}

	public function test_truncate_does_not_depend_on_the_encoding_of_the_site() {
		$encoding = mb_internal_encoding();
		mb_internal_encoding( 'ISO-8859-1' );

		try {
			$truncated = Alert_Message::truncate( 'a' . str_repeat( 'é', 10 ), 5 );
		} finally {
			mb_internal_encoding( $encoding );
		}

		$this->assertSame( 'a' . str_repeat( 'é', 3 ) . '…', $truncated );
	}

	public function data_truncate() {
		return array(
			'shorter'   => array( 'abc', 5, 'abc' ),
			'exact'     => array( 'abcde', 5, 'abcde' ),
			'longer'    => array( 'abcdef', 5, 'abcd…' ),
			'multibyte' => array( 'ééééé', 3, 'éé…' ),
			'one'       => array( 'abc', 1, '…' ),
			'zero'      => array( 'abc', 0, '' ),
			'negative'  => array( 'abc', -1, '' ),
		);
	}
}
