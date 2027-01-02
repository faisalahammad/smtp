<?php
/**
 * Tests for the Privacy class.
 *
 * @package smtp
 */

use WordPress\SMTP\Alerts\Alert_Channel_Registry;
use WordPress\SMTP\Alerts\Alert_Settings;
use WordPress\SMTP\Connections;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Log_Repository;
use WordPress\SMTP\Log_Settings;
use WordPress\SMTP\Privacy;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Settings;
use WordPress\SMTP\Test_Utils\Alerts\Fake_Channel;
use WordPress\SMTP\Test_Utils\Traits\With_Log_Table;

class Privacy_Tests extends WP_UnitTestCase {
	use With_Log_Table;

	/**
	 * @var Log_Repository
	 */
	private $repository;

	/**
	 * @var Privacy
	 */
	private $privacy;

	public function set_up() {
		parent::set_up();

		$this->create_log_table();

		$this->repository = new Log_Repository();
		$this->privacy    = new Privacy( $this->repository, new Alert_Settings( new Alert_Channel_Registry(), new Credentials() ) );
	}

	private function log_to( string $recipient, string $subject = 'Subject' ) {
		$this->repository->insert(
			array(
				'recipient' => $recipient,
				'subject'   => $subject,
				'status'    => 'sent',
				'error'     => '',
				'provider'  => 'smtp',
			)
		);
	}

	public function test_add_hooks_registers_the_privacy_hooks() {
		$this->privacy->add_hooks();

		$this->assertSame( 10, has_filter( 'wp_privacy_personal_data_exporters', array( $this->privacy, 'register_exporter' ) ) );
		$this->assertSame( 10, has_filter( 'wp_privacy_personal_data_erasers', array( $this->privacy, 'register_eraser' ) ) );
		$this->assertSame( 10, has_action( 'admin_init', array( $this->privacy, 'add_policy_content' ) ) );
	}

	public function test_the_plugin_registers_the_exporter_and_eraser() {
		$this->assertArrayHasKey( 'smtp', apply_filters( 'wp_privacy_personal_data_exporters', array() ) );
		$this->assertArrayHasKey( 'smtp', apply_filters( 'wp_privacy_personal_data_erasers', array() ) );
	}

	public function test_export_returns_the_entries_sent_to_the_address() {
		$this->log_to( 'jane@example.com', 'First' );
		$this->log_to( 'John Doe <john@example.com>, Jane <jane@example.com>', 'Second' );
		$this->log_to( 'john@example.com', 'Not hers' );

		$export = $this->privacy->export( 'jane@example.com', 1 );

		$this->assertTrue( $export['done'] );
		$this->assertCount( 2, $export['data'] );
		$this->assertSame( 'smtp-email-log', $export['data'][0]['group_id'] );

		$subjects = array();
		foreach ( $export['data'] as $item ) {
			$values     = wp_list_pluck( $item['data'], 'value', 'name' );
			$subjects[] = $values['Subject'];
		}
		$this->assertSame( array( 'First', 'Second' ), $subjects );
	}

	public function test_export_does_not_show_the_other_recipients() {
		$this->log_to( 'John Doe <john@example.com>, Jane <JANE@example.com>,bob@example.org' );

		$values = wp_list_pluck( $this->privacy->export( 'jane@example.com', 1 )['data'][0]['data'], 'value', 'name' );

		$this->assertSame( 'Jane <JANE@example.com>', $values['To'] );
	}

	private function log_with( array $fields, string $subject = 'Subject' ) {
		$this->repository->insert(
			$fields + array(
				'recipient' => 'someone@example.org',
				'subject'   => $subject,
				'status'    => 'sent',
				'error'     => '',
				'provider'  => 'smtp',
			)
		);
	}

	public function test_export_finds_the_entries_that_list_the_address_in_cc_bcc_reply_to_or_from() {
		$this->log_with( array( 'cc' => 'Jane <jane@example.com>' ), 'In Cc' );
		$this->log_with( array( 'bcc' => 'jane@example.com' ), 'In Bcc' );
		$this->log_with( array( 'reply_to' => 'Jane <jane@example.com>' ), 'In Reply-To' );
		$this->log_with( array( 'from_address' => 'Jane <jane@example.com>' ), 'In From' );
		$this->log_with( array( 'cc' => 'john@example.com' ), 'Not hers' );

		$export   = $this->privacy->export( 'jane@example.com', 1 );
		$subjects = array();
		foreach ( $export['data'] as $item ) {
			$subjects[] = wp_list_pluck( $item['data'], 'value', 'name' )['Subject'];
		}

		$this->assertSame( array( 'In Cc', 'In Bcc', 'In Reply-To', 'In From' ), $subjects );
	}

	public function test_export_shows_only_the_address_of_the_person_in_every_address_field() {
		$this->log_with(
			array(
				'recipient'    => 'Bob <bob@example.com>, Jane <jane@example.com>',
				'cc'           => 'Bob <bob@example.com>, Jane <jane@example.com>',
				'bcc'          => 'carol@example.com, jane@example.com',
				'reply_to'     => 'Jane <jane@example.com>',
				'from_address' => 'Site <wordpress@example.org>',
			)
		);

		$export = $this->privacy->export( 'jane@example.com', 1 );
		$values = wp_list_pluck( $export['data'][0]['data'], 'value', 'name' );

		$this->assertSame( 'Jane <jane@example.com>', $values['To'] );
		$this->assertSame( 'Jane <jane@example.com>', $values['Cc'] );
		$this->assertSame( 'jane@example.com', $values['Bcc'] );
		$this->assertSame( 'Jane <jane@example.com>', $values['Reply-To'] );
		$this->assertArrayNotHasKey( 'From', $values );
		$this->assertStringNotContainsString( 'bob@example.com', wp_json_encode( $export ) );
		$this->assertStringNotContainsString( 'carol@example.com', wp_json_encode( $export ) );
		$this->assertStringNotContainsString( 'wordpress@example.org', wp_json_encode( $export ) );
	}

	public function test_export_shows_the_from_address_of_the_person() {
		$this->log_with( array( 'from_address' => 'Jane <jane@example.com>' ) );

		$values = wp_list_pluck( $this->privacy->export( 'jane@example.com', 1 )['data'][0]['data'], 'value', 'name' );

		$this->assertSame( 'Jane <jane@example.com>', $values['From'] );
		$this->assertArrayNotHasKey( 'To', $values );
	}

	public function test_erase_removes_the_entries_that_list_the_address_in_cc_bcc_reply_to_or_from() {
		$this->log_with( array( 'cc' => 'jane@example.com' ) );
		$this->log_with( array( 'bcc' => 'a@example.org, jane@example.com' ) );
		$this->log_with( array( 'reply_to' => 'Jane <jane@example.com>' ) );
		$this->log_with( array( 'from_address' => 'jane@example.com' ) );
		$this->log_with( array( 'cc' => 'john@example.com' ), 'Kept' );

		$result = $this->privacy->erase( 'jane@example.com', 1 );

		$this->assertTrue( $result['items_removed'] );
		$this->assertSame( array( 'Kept' ), wp_list_pluck( $this->get_logged_entries(), 'subject' ) );
	}

	/**
	 * @dataProvider data_site_addresses
	 */
	public function test_an_address_of_the_site_is_only_searched_in_the_recipients( $field, $column ) {
		update_option( 'smtp_settings', array( $field => 'Owner@example.com' ) );
		$this->log_with( array( $column => 'Site <owner@example.com>' ), 'Sent by the site' );
		$this->log_with( array( 'cc' => 'owner@example.com' ), 'Sent to the owner' );

		$privacy = $this->privacy_with_connections();
		$export  = $privacy->export( 'owner@example.com', 1 );
		$privacy->erase( 'owner@example.com', 1 );

		$this->assertCount( 1, $export['data'] );
		$this->assertSame( array( 'Sent by the site' ), wp_list_pluck( $this->get_logged_entries(), 'subject' ) );
	}

	public function data_site_addresses() {
		return array(
			'From'     => array( 'from_email', 'from_address' ),
			'Reply-To' => array( 'reply_to', 'reply_to' ),
		);
	}

	public function test_the_from_of_an_extra_connection_is_only_searched_in_the_recipients() {
		update_option(
			Connections::OPTION,
			array(
				'news' => array(
					'label'    => 'News',
					'settings' => array( 'from_email' => 'news@example.com' ),
				),
			)
		);
		$this->log_with( array( 'from_address' => 'news@example.com' ) );

		$this->assertSame( array(), $this->privacy_with_connections()->export( 'news@example.com', 1 )['data'] );
	}

	/**
	 * @dataProvider data_site_addresses
	 */
	public function test_the_administration_email_is_only_searched_in_the_recipients( $field, $column ) {
		// Not update_option(), which sends an email that would be logged too.
		add_filter(
			'pre_option_admin_email',
			static function () {
				return 'Owner@example.com';
			}
		);
		$this->log_with( array( $column => 'Shop <owner@example.com>' ), 'Sent by another plugin' );
		$this->log_with( array( 'recipient' => 'owner@example.com' ), 'Sent to the owner' );

		$export = $this->privacy->export( 'owner@example.com', 1 );
		$this->privacy->erase( 'owner@example.com', 1 );

		$this->assertCount( 1, $export['data'] );
		$this->assertSame( array( 'Sent by another plugin' ), wp_list_pluck( $this->get_logged_entries(), 'subject' ) );
	}

	private function privacy_with_connections(): Privacy {
		$registry    = new Provider_Registry();
		$credentials = new Credentials();

		return new Privacy(
			$this->repository,
			new Alert_Settings( new Alert_Channel_Registry(), $credentials ),
			null,
			new Connections( $registry, $credentials, new Settings( $registry, $credentials ) )
		);
	}

	public function test_addresses_must_match_a_whole_recipient() {
		$this->log_to( 'jbob@example.com' );
		$this->log_to( 'bob@example.com.evil' );
		$this->log_to( 'a@example.org,bob@example.com' );
		$this->log_to( 'bob@example.com, a@example.org' );
		$this->log_to( 'a@example.org, bob@example.com, c@example.org' );
		$this->log_to( 'BOB@example.com' );

		$this->assertCount( 4, $this->privacy->export( 'bob@example.com', 1 )['data'] );
	}

	public function test_like_wildcards_in_the_address_are_literal() {
		$this->log_to( 'bob@example.com' );

		$this->assertCount( 0, $this->privacy->export( 'b_b@example.com', 1 )['data'] );
	}

	public function test_export_is_paginated() {
		for ( $i = 0; $i < Privacy::PER_PAGE + 1; $i++ ) {
			$this->log_to( 'jane@example.com' );
		}

		$first  = $this->privacy->export( 'jane@example.com', 1 );
		$second = $this->privacy->export( 'jane@example.com', 2 );

		$this->assertCount( Privacy::PER_PAGE, $first['data'] );
		$this->assertFalse( $first['done'] );
		$this->assertCount( 1, $second['data'] );
		$this->assertTrue( $second['done'] );
	}

	public function test_an_invalid_address_exports_nothing() {
		$this->log_to( 'not-an-email' );

		$export = $this->privacy->export( 'not-an-email', 1 );

		$this->assertSame( array(), $export['data'] );
		$this->assertTrue( $export['done'] );
	}

	public function test_erase_removes_only_the_entries_of_the_address() {
		$this->log_to( 'jane@example.com' );
		$this->log_to( 'Jane <jane@example.com>, john@example.com' );
		$this->log_to( 'john@example.com', 'Kept' );

		$result = $this->privacy->erase( 'jane@example.com', 1 );

		$this->assertTrue( $result['items_removed'] );
		$this->assertFalse( $result['items_retained'] );
		$this->assertTrue( $result['done'] );
		$this->assertSame( array( 'Kept' ), wp_list_pluck( $this->get_logged_entries(), 'subject' ) );
	}

	public function test_erase_works_through_several_pages() {
		for ( $i = 0; $i < Privacy::PER_PAGE + 5; $i++ ) {
			$this->log_to( 'jane@example.com' );
		}

		$page = 1;
		do {
			$result = $this->privacy->erase( 'jane@example.com', $page++ );
		} while ( ! $result['done'] && $page < 10 );

		$this->assertTrue( $result['done'] );
		$this->assertCount( 0, $this->get_logged_entries() );
	}

	public function test_erase_reports_nothing_removed_without_entries() {
		$result = $this->privacy->erase( 'nobody@example.com', 1 );

		$this->assertFalse( $result['items_removed'] );
		$this->assertTrue( $result['done'] );
	}

	public function test_policy_text_mentions_the_retention_period() {
		$this->assertStringContainsString( '30 days', $this->privacy->get_policy_text() );

		add_filter(
			'smtp_log_retention_days',
			static function () {
				return 7;
			}
		);

		$this->assertStringContainsString( '7 days', $this->privacy->get_policy_text() );
	}

	public function test_policy_text_names_the_extra_details_of_an_email() {
		$text = $this->privacy->get_policy_text();

		foreach ( array( 'Cc', 'Bcc', 'Reply-To', 'From', 'content type', 'Message-ID' ) as $detail ) {
			$this->assertStringContainsString( $detail, $text );
		}
		$this->assertStringContainsString( 'The message content and attachments are not stored.', $text );
	}

	public function test_policy_text_says_when_the_content_is_stored() {
		update_option( Log_Settings::OPTION, array( 'content' => 'failed' ) );

		$text = $this->privacy->get_policy_text();

		$this->assertStringContainsString( 'The message content of emails that fail to send is stored too', $text );
		$this->assertStringContainsString( 'deletes a stored message after 7 days', $text );
		$this->assertStringContainsString( 'login link', $text );
		$this->assertStringNotContainsString( 'The message content and attachments are not stored.', $text );
	}

	public function test_export_includes_a_stored_message() {
		$this->repository->insert(
			array(
				'recipient'      => 'jane@example.org',
				'subject'        => 'Hello',
				'status'         => 'sent',
				'error'          => '',
				'provider'       => 'smtp',
				'message'        => 'Hi Jane, your order shipped.',
				'content_status' => 'stored',
			)
		);

		$values = wp_list_pluck( $this->privacy->export( 'jane@example.org' )['data'][0]['data'], 'value', 'name' );

		$this->assertSame( 'Hi Jane, your order shipped.', $values['Message'] );
	}

	public function test_export_gives_the_message_only_to_recipients() {
		$this->log_with(
			array(
				'recipient'      => 'jane@example.org',
				'cc'             => 'john@example.org',
				'bcc'            => 'ann@example.org',
				'from_address'   => 'owner@example.org',
				'reply_to'       => 'help@example.org',
				'message'        => 'For the recipients',
				'content_status' => 'stored',
			)
		);

		foreach ( array( 'jane', 'john', 'ann', 'owner', 'help' ) as $name ) {
			$data = $this->privacy->export( $name . '@example.org' )['data'];

			$this->assertCount( 1, $data, $name );
			$this->assertSame(
				! in_array( $name, array( 'owner', 'help' ), true ),
				in_array( 'Message', wp_list_pluck( $data[0]['data'], 'name' ), true ),
				$name
			);
		}
	}

	public function test_export_ignores_an_address_inside_a_display_name() {
		$this->log_with(
			array(
				'recipient'      => '"Notice <alice@example.org>" <bob@example.org>',
				'message'        => 'For Bob',
				'content_status' => 'stored',
			)
		);

		$data = $this->privacy->export( 'alice@example.org' )['data'];

		$this->assertNotContains( 'Message', wp_list_pluck( $data[0]['data'], 'name' ) );
	}

	public function test_policy_text_names_the_failed_only_mode() {
		update_option( Log_Settings::OPTION, array( 'content' => 'failed' ) );

		$this->assertStringContainsString( 'emails that fail to send is stored too', $this->privacy->get_policy_text() );
	}

	public function test_the_purge_deletes_the_stored_message_with_the_entry() {
		global $wpdb;

		$this->log_with(
			array(
				'recipient'      => 'jane@example.org',
				'message'        => 'Body to purge',
				'content_status' => 'stored',
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( $this->repository->get_table_name(), array( 'created_at' => '2000-01-01 00:00:00' ), array( 'recipient' => 'jane@example.org' ) );

		$this->repository->purge( 30 );

		$this->assertCount( 0, $this->get_logged_entries() );
	}

	public function test_export_has_no_message_row_when_nothing_is_stored() {
		$this->log_to( 'jane@example.org' );
		$this->repository->insert(
			array(
				'recipient'      => 'jane@example.org',
				'subject'        => 'Reset',
				'status'         => 'sent',
				'error'          => '',
				'provider'       => 'smtp',
				'content_status' => 'protected',
			)
		);

		foreach ( $this->privacy->export( 'jane@example.org' )['data'] as $item ) {
			$this->assertNotContains( 'Message', wp_list_pluck( $item['data'], 'name' ) );
		}
	}

	public function test_erase_deletes_the_stored_message_with_the_entry() {
		$this->repository->insert(
			array(
				'recipient'      => 'jane@example.org',
				'subject'        => 'Hello',
				'status'         => 'sent',
				'error'          => '',
				'provider'       => 'smtp',
				'message'        => 'Body to erase',
				'content_status' => 'stored',
			)
		);

		$this->privacy->erase( 'jane@example.org' );

		$this->assertStringNotContainsString( 'Body to erase', wp_json_encode( $this->get_logged_entries() ) );
		$this->assertCount( 0, $this->get_logged_entries() );
	}

	public function test_policy_text_follows_the_saved_retention() {
		update_option( Log_Settings::OPTION, array( 'retention_days' => 90 ) );

		$this->assertStringContainsString( '90 days', $this->privacy->get_policy_text() );

		update_option( Log_Settings::OPTION, array( 'retention_days' => 0 ) );

		$this->assertStringContainsString( 'not deleted automatically', $this->privacy->get_policy_text() );
	}

	public function test_policy_text_without_retention() {
		add_filter( 'smtp_log_retention_days', '__return_zero' );

		$this->assertStringContainsString( 'not deleted automatically', $this->privacy->get_policy_text() );
	}

	private function select_alert_channel( string $id, bool $configured = true ) {
		add_filter(
			'smtp_alert_channels',
			static function () {
				return array( new Fake_Channel() );
			}
		);
		update_option( Alert_Settings::OPTION, array( 'channel' => $id ) );

		if ( $configured ) {
			( new Credentials() )->set( Alert_Settings::get_secret_key( 'fake', 'token' ), 'secret-token' );
		}
	}

	public function test_policy_text_names_the_enabled_alert_channel() {
		$this->select_alert_channel( 'fake' );

		$text = $this->privacy->get_policy_text();

		$this->assertStringContainsString( 'the error message, the recipient addresses and the subject is sent to this external service: Fake.', $text );
		$this->assertStringContainsString( 'The alert can also include the site name, the site URL and a link to the email log.', $text );
		$this->assertStringNotContainsString( 'secret-token', $text );
	}

	/**
	 * @dataProvider data_disabled_alerts
	 */
	public function test_policy_text_without_an_enabled_alert_channel( $id, $configured ) {
		$this->select_alert_channel( $id, $configured );

		$this->assertStringNotContainsString( 'external service', $this->privacy->get_policy_text() );
	}

	public function data_disabled_alerts() {
		return array(
			'no channel selected' => array( '', true ),
			'not configured'      => array( 'fake', false ),
		);
	}

	public function test_add_policy_content_adds_the_text_to_the_guide() {
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';

		// wp_add_privacy_policy_content() only works in wp-admin, while admin_init runs.
		set_current_screen( 'dashboard' );
		$GLOBALS['wp_current_filter'][] = 'admin_init';
		$this->privacy->add_policy_content();
		array_pop( $GLOBALS['wp_current_filter'] );
		set_current_screen( 'front' );

		$names = wp_list_pluck( WP_Privacy_Policy_Content::get_suggested_policy_text(), 'plugin_name' );
		$this->assertContains( 'SMTP', $names );
	}
}
