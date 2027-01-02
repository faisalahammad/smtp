<?php
/**
 * Tests for the Admin_Page class.
 *
 * @package smtp
 */

use WordPress\SMTP\Admin\Connections_Tab;
use WordPress\SMTP\Connections;
use WordPress\SMTP\Admin\Admin_Page;
use WordPress\SMTP\Admin\Alerts_Tab;
use WordPress\SMTP\Alerts\Alert_Channel_Registry;
use WordPress\SMTP\Alerts\Alert_Dispatcher;
use WordPress\SMTP\Alerts\Alert_Settings;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Delivery_Tracker;
use WordPress\SMTP\Log_Repository;
use WordPress\SMTP\Log_Settings;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Settings;
use WordPress\SMTP\Test_Utils\Traits\With_Described_Fields;
use WordPress\SMTP\Test_Utils\Traits\With_Log_Table;

class Admin_Page_Tests extends WP_UnitTestCase {
	use With_Described_Fields;
	use With_Log_Table;

	/**
	 * @var Admin_Page
	 */
	private $admin_page;

	public function set_up() {
		parent::set_up();

		require_once ABSPATH . 'wp-admin/includes/admin.php';

		$GLOBALS['title'] = 'SMTP';

		$registry         = new Provider_Registry();
		$settings         = new Settings( $registry, new Credentials() );
		$this->admin_page = new Admin_Page(
			$settings,
			$registry,
			new Log_Repository(),
			WP_SMTP_MAIN_FILE,
			new Delivery_Tracker( $settings )
		);

		$this->create_log_table();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		unset( $_GET['tab'], $_GET['status'], $_GET['s'], $_REQUEST['s'], $GLOBALS['title'] );

		parent::tear_down();
	}

	private function render( string $tab = '' ): string {
		if ( '' !== $tab ) {
			$_GET['tab'] = $tab;
		}

		ob_start();
		$this->admin_page->render_page();

		return ob_get_clean();
	}

	public function test_add_hooks_registers_the_admin_hooks() {
		$this->admin_page->add_hooks();

		$this->assertSame( 10, has_action( 'admin_menu', array( $this->admin_page, 'add_menu' ) ) );
		$this->assertSame( 10, has_action( 'admin_init', array( $this->admin_page, 'register_settings' ) ) );
		$this->assertSame(
			10,
			has_filter( 'plugin_action_links_' . plugin_basename( WP_SMTP_MAIN_FILE ), array( $this->admin_page, 'add_action_link' ) )
		);
	}

	public function test_add_menu_adds_the_page_under_tools() {
		$this->admin_page->add_menu();

		$slugs = wp_list_pluck( $GLOBALS['submenu']['tools.php'], 2 );

		$this->assertContains( Admin_Page::PAGE_SLUG, $slugs );
	}

	public function test_add_action_link_prepends_a_settings_link() {
		$links = $this->admin_page->add_action_link( array( '<a href="#">Deactivate</a>' ) );

		$this->assertCount( 2, $links );
		$this->assertStringContainsString( 'tools.php?page=smtp', $links[0] );
		$this->assertStringContainsString( 'Deactivate', $links[1] );
	}

	public function test_register_settings_registers_the_option_and_fields() {
		$this->admin_page->register_settings();

		$this->assertArrayHasKey( Settings::OPTION, get_registered_settings() );

		$fields = $GLOBALS['wp_settings_fields'][ Admin_Page::PAGE_SLUG ];

		$this->assertSame( array( 'provider', 'host', 'port', 'encryption', 'auth', 'username', 'password', 'google_client_id', 'google_client_secret', 'google_refresh_token', 'brevo_api_key', 'werkmail_port', 'werkmail_username', 'werkmail_password', 'sendlayer_api_key', 'microsoft_tenant', 'microsoft_client_id', 'microsoft_client_secret', 'microsoft_refresh_token' ), array_keys( $fields['smtp_connection'] ) );
		$this->assertSame( array( 'from_email', 'from_name' ), array_keys( $fields['smtp_sender'] ) );
		$this->assertSame( array( 'reply_to', 'return_path' ), array_keys( $fields['smtp_replies'] ) );
	}

	public function test_register_settings_adds_titled_sections_in_order() {
		$this->admin_page->register_settings();

		$sections = $GLOBALS['wp_settings_sections'][ Admin_Page::PAGE_SLUG ];

		$this->assertSame( array( 'smtp_connection', 'smtp_sender', 'smtp_replies', 'smtp_limits', 'smtp_log' ), array_keys( $sections ) );
		$this->assertSame( 'Connection', $sections['smtp_connection']['title'] );
		$this->assertSame( 'Sender', $sections['smtp_sender']['title'] );
		$this->assertSame( 'Replies and bounces', $sections['smtp_replies']['title'] );
	}

	public function test_a_field_of_an_unknown_section_goes_to_the_connection_section() {
		add_filter(
			'smtp_providers',
			static function ( $providers ) {
				$providers['smtp']['fields']['host']['section'] = 'unknown';

				return $providers;
			}
		);
		$this->admin_page->register_settings();

		$this->assertArrayHasKey( 'host', $GLOBALS['wp_settings_fields'][ Admin_Page::PAGE_SLUG ]['smtp_connection'] );
	}

	public function test_checkbox_rows_have_no_row_label() {
		$this->admin_page->register_settings();

		$fields = $GLOBALS['wp_settings_fields'][ Admin_Page::PAGE_SLUG ];

		$this->assertArrayNotHasKey( 'label_for', $fields['smtp_replies']['return_path']['args'] );
		$this->assertArrayNotHasKey( 'label_for', $fields['smtp_connection']['auth']['args'] );
		$this->assertSame( 'smtp-from_email', $fields['smtp_sender']['from_email']['args']['label_for'] );
	}

	public function test_force_checkboxes_are_rendered_once_inside_the_row_of_their_field() {
		$this->admin_page->register_settings();

		$html = $this->render( 'settings' );

		foreach ( array( 'force_from_email', 'force_from_name', 'force_reply_to', 'reply_to_sender' ) as $key ) {
			$this->assertSame( 1, substr_count( $html, 'id="smtp-' . $key . '"' ), $key );
		}
		$this->assertMatchesRegularExpression( '/name="smtp_settings\[from_email\]".*?<fieldset>\s*<legend class="screen-reader-text">\s*From email options\s*<\/legend>.*?id="smtp-force_from_email"/s', $html );
		$this->assertMatchesRegularExpression( '/name="smtp_settings\[reply_to\]".*?id="smtp-force_reply_to".*?id="smtp-reply_to_sender".*?name="smtp_settings\[return_path\]"/s', $html );
		$this->assertStringContainsString( 'Also replace addresses set by other plugins', $html );
	}

	public function test_a_checkbox_row_is_a_fieldset_with_a_hidden_legend() {
		$this->admin_page->register_settings();

		$html = $this->render( 'settings' );

		$this->assertMatchesRegularExpression( '/<fieldset>\s*<legend class="screen-reader-text">Return-Path<\/legend>\s*<label for="smtp-return_path">/', $html );
		$this->assertStringContainsString( 'Bounces go to it and SPF checks match its domain.', $html );
	}

	public function test_fields_declare_what_they_depend_on() {
		$this->admin_page->register_settings();

		$html = $this->render( 'settings' );

		$this->assertMatchesRegularExpression( '/id="smtp-force_from_email"[^>]*data-smtp-enabled-by="smtp-from_email"/', $html );
		$this->assertMatchesRegularExpression( '/id="smtp-reply_to_sender"[^>]*data-smtp-enabled-by="smtp-force_from_email"[^>]*data-smtp-disabled-by="smtp-force_reply_to"/', $html );
		$this->assertMatchesRegularExpression( '/name="smtp_settings\[username\]"[^>]*data-smtp-enabled-by="smtp-auth"/s', $html );
	}

	public function test_a_force_checkbox_locked_by_a_constant_is_disabled() {
		if ( ! defined( 'SMTP_TESTS_ADMIN_LOCKED_FORCE' ) ) {
			define( 'SMTP_TESTS_ADMIN_LOCKED_FORCE', true );
		}

		$registry = new Provider_Registry();
		$settings = $this->getMockBuilder( Settings::class )
			->setConstructorArgs( array( $registry, new Credentials() ) )
			->onlyMethods( array( 'get_fields' ) )
			->getMock();
		$fields   = ( new Settings( $registry, new Credentials() ) )->get_fields();

		$fields['force_from_email']['constant'] = 'SMTP_TESTS_ADMIN_LOCKED_FORCE';
		$settings->method( 'get_fields' )->willReturn( $fields );

		ob_start();
		\WordPress\SMTP\Admin\Field_Renderer::render( 'from_email', $fields['from_email'], $settings, 'smtp_settings[from_email]' );
		$html = ob_get_clean();

		$this->assertMatchesRegularExpression( '/id="smtp-force_from_email"[^>]*disabled[^>]*data-smtp-constant="1"/', $html );
		$this->assertStringContainsString( 'SMTP_TESTS_ADMIN_LOCKED_FORCE', $html );
	}

	public function test_the_sending_limits_start_hidden_behind_a_checkbox() {
		$html = $this->render( 'settings' );

		$this->assertStringContainsString( 'id="smtp-customize-limits"', $html );
		$this->assertStringContainsString( 'Customize sending limits', $html );
		$this->assertDoesNotMatchRegularExpression( '/id="smtp-customize-limits"[^>]*checked/', $html );
	}

	public function test_the_sending_limits_checkbox_is_checked_when_a_limit_is_saved() {
		update_option( Settings::OPTION, array( 'rate_limit_per_minute' => 30 ) );

		$this->assertMatchesRegularExpression( '/id="smtp-customize-limits"[^>]*checked/', $this->render( 'settings' ) );
	}

	public function test_enqueue_script_only_loads_on_the_smtp_screen() {
		$this->admin_page->enqueue_script( 'index.php' );
		$this->assertFalse( wp_script_is( 'smtp-limits', 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'smtp-fields', 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'smtp-provider-fields', 'enqueued' ) );

		$this->admin_page->enqueue_script( 'tools_page_smtp' );
		$this->assertTrue( wp_script_is( 'smtp-limits', 'enqueued' ) );
		$this->assertTrue( wp_script_is( 'smtp-fields', 'enqueued' ) );
		$this->assertTrue( wp_script_is( 'smtp-provider-fields', 'enqueued' ) );
	}

	public function test_the_fields_of_the_other_providers_are_rendered_hidden_and_disabled() {
		$this->admin_page->register_settings();

		$html = $this->render( 'settings' );

		$this->assertStringNotContainsString( 'save the settings to see its fields', $html );
		$this->assertMatchesRegularExpression( '/<tr class="hidden"><th scope="row"><label for="smtp-google_client_id">/', $html );
		$this->assertMatchesRegularExpression( '/id="smtp-google_client_id"[^>]*disabled=\'disabled\'[^>]*data-smtp-provider="google"/s', $html );
		$this->assertMatchesRegularExpression( '/id="smtp-host"[^>]*data-smtp-provider="smtp"/s', $html );
		$this->assertDoesNotMatchRegularExpression( '/id="smtp-host"[^>]*disabled/s', $html );
	}

	public function test_the_fields_of_the_selected_provider_are_enabled() {
		update_option( Settings::OPTION, array( 'provider' => 'google' ) );
		$this->admin_page->register_settings();

		$html = $this->render( 'settings' );

		$this->assertDoesNotMatchRegularExpression( '/id="smtp-google_client_id"[^>]*disabled/s', $html );
		$this->assertMatchesRegularExpression( '/<tr class="hidden"><th scope="row"><label for="smtp-host">/', $html );
		$this->assertMatchesRegularExpression( '/id="smtp-host"[^>]*disabled=\'disabled\'/s', $html );
	}

	public function test_a_secret_of_another_provider_is_never_printed() {
		( new Credentials() )->set( 'google_refresh_token', 'google-refresh-secret' );
		$this->admin_page->register_settings();

		$html = $this->render( 'settings' );

		$this->assertStringNotContainsString( 'google-refresh-secret', $html );
		$this->assertMatchesRegularExpression( '/id="smtp-google_refresh_token-description">[^<]*A password is saved\./', $html );
	}

	public function test_a_key_shared_by_two_providers_gets_unique_ids() {
		add_filter(
			'smtp_providers',
			static function ( $providers ) {
				$providers['other'] = array(
					'label'     => 'Other',
					'fields'    => array( 'host' => array( 'label' => 'Other host' ) ),
					'configure' => '__return_null',
				);

				return $providers;
			}
		);
		$this->admin_page->register_settings();

		$html = $this->render( 'settings' );

		$this->assertSame( 1, substr_count( $html, 'id="smtp-host"' ) );
		$this->assertStringContainsString( 'id="smtp-other-host"', $html );
		$this->assertStringContainsString( 'for="smtp-other-host"', $html );
	}

	public function test_register_settings_puts_the_rate_limits_in_their_own_section() {
		$this->admin_page->register_settings();

		$fields = array_keys( $GLOBALS['wp_settings_fields'][ Admin_Page::PAGE_SLUG ]['smtp_limits'] );

		$this->assertSame(
			array( 'rate_limit_per_second', 'rate_limit_per_minute', 'rate_limit_per_hour', 'rate_limit_per_day', 'rate_limit_concurrency' ),
			$fields
		);
		$this->assertSame( 'Sending limits', $GLOBALS['wp_settings_sections'][ Admin_Page::PAGE_SLUG ]['smtp_limits']['title'] );
	}

	public function test_the_setting_is_sanitized_through_the_settings_class() {
		$this->admin_page->register_settings();

		$clean = apply_filters(
			'sanitize_option_' . Settings::OPTION,
			array(
				'provider' => 'smtp',
				'port'     => '25',
			),
			Settings::OPTION,
			array()
		);

		$this->assertSame( 25, $clean['port'] );
	}

	public function test_render_page_shows_the_settings_tab_by_default() {
		$this->admin_page->register_settings();

		$html = $this->render();

		$this->assertStringContainsString( 'nav-tab-active', $html );
		$this->assertStringContainsString( 'name="smtp_settings[host]"', $html );
		$this->assertStringContainsString( 'name="smtp_settings[provider]"', $html );
	}

	public function test_number_fields_render_their_range() {
		$this->admin_page->register_settings();

		$this->assertMatchesRegularExpression( '/name="smtp_settings\[port\]"[^>]*min="1"[^>]*max="65535"/s', $this->render() );
	}

	private function get_tab_slugs( string $html ): array {
		preg_match_all( '/tab=([a-z]+)"\s+class="nav-tab/', $html, $matches );

		return $matches[1];
	}

	public function test_settings_is_the_first_tab_until_the_plugin_is_configured() {
		$html = $this->render();

		$this->assertSame( array( 'settings', 'log', 'test' ), $this->get_tab_slugs( $html ) );
	}

	public function test_the_log_is_the_first_tab_once_the_plugin_is_configured() {
		update_option(
			Settings::OPTION,
			array(
				'host' => 'smtp.example.com',
				'auth' => false,
			)
		);
		$this->admin_page->register_settings();

		$html = $this->render();

		$this->assertSame( array( 'log', 'settings', 'test' ), $this->get_tab_slugs( $html ) );
		$this->assertStringContainsString( 'id="smtp-log-app"', $html );
		$this->assertStringNotContainsString( 'name="smtp_settings[host]"', $html );
	}

	public function test_an_unknown_tab_opens_the_first_tab_of_a_configured_plugin() {
		update_option(
			Settings::OPTION,
			array(
				'host' => 'smtp.example.com',
				'auth' => false,
			)
		);

		$this->assertStringContainsString( 'id="smtp-log-app"', $this->render( 'unknown' ) );
	}

	public function test_the_settings_tab_stays_reachable_once_configured() {
		update_option(
			Settings::OPTION,
			array(
				'host' => 'smtp.example.com',
				'auth' => false,
			)
		);
		$this->admin_page->register_settings();

		$this->assertStringContainsString( 'name="smtp_settings[host]"', $this->render( 'settings' ) );
	}

	public function test_saving_the_settings_returns_to_the_settings_tab() {
		$this->admin_page->register_settings();

		$html = $this->render( 'settings' );

		preg_match_all( '/name="_wp_http_referer" value="([^"]*)"/', $html, $matches );

		$this->assertStringContainsString( 'tab=settings', html_entity_decode( end( $matches[1] ) ) );
	}

	public function test_the_plugin_row_link_opens_the_settings_tab() {
		$links = $this->admin_page->add_action_link( array() );

		$this->assertStringContainsString( 'tab=settings', $links[0] );
	}

	public function test_render_page_falls_back_to_settings_for_an_unknown_tab() {
		$this->admin_page->register_settings();

		$this->assertStringContainsString( 'name="smtp_settings[host]"', $this->render( 'unknown' ) );
	}

	public function test_render_page_renders_nothing_without_the_capability() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame( '', $this->render() );
	}

	public function test_the_saved_password_is_never_printed() {
		( new Credentials() )->set( 'password', 'top-secret-password' );
		$this->admin_page->register_settings();

		$html = $this->render();

		$this->assertStringNotContainsString( 'top-secret-password', $html );
		$this->assertStringContainsString( 'A password is saved. Leave empty to keep it, or check the box above to remove it.', $html );
	}

	public function test_a_saved_password_can_be_removed() {
		( new Credentials() )->set( 'password', 'top-secret-password' );
		$this->admin_page->register_settings();

		$html = $this->render( 'settings' );

		$this->assertMatchesRegularExpression( '#name="smtp_settings\[remove_secrets\]\[password\]" value="1" />\s*Remove\s*</label>#', $html );
	}

	public function test_the_remove_checkbox_is_hidden_without_a_saved_password() {
		$this->admin_page->register_settings();

		$html = $this->render( 'settings' );

		$this->assertStringNotContainsString( 'remove_secrets', $html );
	}

	public function test_the_remove_checkbox_is_hidden_for_a_password_locked_by_a_constant() {
		if ( ! defined( 'SMTP_TESTS_ADMIN_LOCKED_PASSWORD' ) ) {
			define( 'SMTP_TESTS_ADMIN_LOCKED_PASSWORD', 'from-constant' );
		}

		add_filter(
			'smtp_providers',
			static function ( $providers ) {
				$providers['smtp']['fields']['password']['constant'] = 'SMTP_TESTS_ADMIN_LOCKED_PASSWORD';

				return $providers;
			}
		);
		$this->admin_page->register_settings();

		$html = $this->render( 'settings' );

		$this->assertStringNotContainsString( 'remove_secrets', $html );
	}

	public function test_saved_values_are_escaped() {
		update_option( Settings::OPTION, array( 'host' => '"><script>alert(1)</script>' ) );
		$this->admin_page->register_settings();

		$html = $this->render( 'settings' );

		$this->assertStringNotContainsString( '<script>alert(1)</script>', $html );
	}

	public function test_fields_locked_by_a_constant_are_disabled() {
		if ( ! defined( 'SMTP_TESTS_ADMIN_LOCKED' ) ) {
			define( 'SMTP_TESTS_ADMIN_LOCKED', 'value' );
		}

		add_filter(
			'smtp_providers',
			static function ( $providers ) {
				$providers['smtp']['fields']['host']['constant'] = 'SMTP_TESTS_ADMIN_LOCKED';

				return $providers;
			}
		);
		$this->admin_page->register_settings();

		$html = $this->render( 'settings' );

		$this->assertStringContainsString( 'SMTP_TESTS_ADMIN_LOCKED', $html );
		$this->assertMatchesRegularExpression( '/id="smtp-host"[^>]*disabled[^>]*data-smtp-constant="1"/s', $html );
		$this->assertMatchesRegularExpression( '/id="smtp-host"[^>]*aria-describedby="smtp-host-description"/s', $html );
		$this->assertMatchesRegularExpression( '/id="smtp-host-description"[^>]*>\s*Defined by the/s', $html );
	}

	public function test_only_fields_locked_by_a_constant_are_marked_as_constant() {
		$this->admin_page->register_settings();

		$html = $this->render( 'settings' );

		// The fields of the provider that is not selected are disabled too, but they are not locked.
		$this->assertMatchesRegularExpression( '/id="smtp-google_client_id"[^>]*disabled/s', $html );
		$this->assertStringNotContainsString( 'data-smtp-constant', $html );
	}

	public function test_the_fields_script_loads_after_the_provider_fields_script() {
		$this->admin_page->enqueue_script( 'tools_page_smtp' );

		$this->assertContains( 'smtp-provider-fields', wp_scripts()->registered['smtp-fields']->deps );
	}

	public function test_the_saved_password_note_is_linked_to_the_field() {
		( new Credentials() )->set( 'password', 'top-secret-password' );
		$this->admin_page->register_settings();

		$html = $this->render( 'settings' );

		$this->assertMatchesRegularExpression( '/id="smtp-password"[^>]*aria-describedby="smtp-password-description"/s', $html );
		$this->assertMatchesRegularExpression( '/id="smtp-password-description"[^>]*>A password is saved\./', $html );
		$this->assertDoesNotMatchRegularExpression( '/id="smtp-password"[^>]*placeholder=/s', $html );
	}

	public function test_every_description_link_of_the_settings_tab_resolves() {
		$this->admin_page->register_settings();

		$this->assert_descriptions_resolve( $this->render( 'settings' ) );
	}

	public function test_a_field_without_a_description_is_not_described() {
		$this->admin_page->register_settings();

		$html = $this->render( 'settings' );

		$this->assertDoesNotMatchRegularExpression( '/id="smtp-password"[^>]*aria-describedby/s', $html );
		$this->assertStringNotContainsString( 'id="smtp-password-description"', $html );
	}

	public function test_only_the_current_tab_is_marked_as_the_current_page() {
		$html = $this->render( 'test' );

		$this->assertSame( 1, substr_count( $html, 'aria-current="page"' ) );
		$this->assertMatchesRegularExpression( '/tab=test"\s+class="nav-tab nav-tab-active"\s+aria-current="page"/', $html );
	}

	public function test_render_page_shows_the_log_tab() {
		$html = $this->render( 'log' );

		$this->assertStringContainsString( 'id="smtp-log-app"', $html );
		$this->assertStringContainsString( 'are not stored', $html );
	}

	public function test_render_page_shows_the_log_delete_result() {
		$_GET['smtp_log_deleted'] = '2';

		$html = $this->render( 'log' );

		unset( $_GET['smtp_log_deleted'] );

		$this->assertStringContainsString( 'notice-success', $html );
		$this->assertStringContainsString( '2 log entries deleted.', $html );
	}

	public function test_the_settings_tab_has_the_retention_field() {
		$this->admin_page->register_settings();

		$html = $this->render( 'settings' );

		$this->assertStringContainsString( 'name="smtp_log_settings[retention_days]"', $html );
		$this->assertStringContainsString( '<label for="smtp-log-retention-days">Log retention</label>', $html );
		$this->assertMatchesRegularExpression( '/id="smtp-log-retention-days"[^>]*value="30"/s', $html );
		$this->assertStringNotContainsString( 'Defined by the <code>SMTP_LOG_RETENTION_DAYS', $html );
	}

	public function test_the_settings_tab_shows_the_saved_retention() {
		$this->admin_page->register_settings();
		update_option( Log_Settings::OPTION, array( 'retention_days' => 0 ) );

		$this->assertMatchesRegularExpression( '/id="smtp-log-retention-days"[^>]*value="0"/s', $this->render( 'settings' ) );
	}

	public function test_the_settings_tab_locks_the_retention_defined_by_a_constant() {
		define( 'SMTP_TESTS_ADMIN_RETENTION_LOCKED', 7 );
		$this->admin_page = $this->create_admin_page_with_log_settings( new Log_Settings( 'SMTP_TESTS_ADMIN_RETENTION_LOCKED' ) );
		$this->admin_page->register_settings();

		$html = $this->render( 'settings' );

		$this->assertMatchesRegularExpression( '/id="smtp-log-retention-days"[^>]*value="7"[^>]*disabled/s', $html );
		$this->assertStringContainsString( '<code>SMTP_LOG_RETENTION_DAYS</code>', $html );
	}

	public function test_the_settings_tab_mentions_a_filter_that_overrides_the_retention() {
		$this->admin_page->register_settings();
		add_filter(
			'smtp_log_retention_days',
			static function () {
				return 5;
			}
		);

		$this->assertStringContainsString( 'Another plugin keeps entries for 5 days instead.', $this->render( 'settings' ) );
	}

	public function test_the_log_tab_shows_the_retention_and_links_to_the_setting() {
		$html = $this->render( 'log' );

		$this->assertStringContainsString( 'Entries are kept for 30 days.', $html );
		$this->assertStringContainsString( 'tab=settings#smtp-log-retention-days', $html );
		$this->assertStringNotContainsString( 'smtp_log_settings[retention_days]', $html );
	}

	public function test_the_log_tab_shows_the_effective_retention() {
		add_filter( 'smtp_log_retention_days', '__return_zero' );

		$this->assertStringContainsString( 'Entries are kept forever.', $this->render( 'log' ) );
	}

	public function test_the_log_settings_are_saved_with_the_main_settings_form() {
		$this->admin_page->register_settings();

		$this->assertContains( Log_Settings::OPTION, $GLOBALS['new_allowed_options'][ Admin_Page::PAGE_SLUG ] );
	}

	public function test_the_settings_tab_has_a_store_email_content_field_that_defaults_to_off() {
		$this->admin_page->register_settings();

		$html = $this->render( 'settings' );

		$this->assertStringContainsString( 'name="smtp_log_settings[content]"', $html );
		$this->assertStringContainsString( 'Store email content', $html );
		$this->assertMatchesRegularExpression( '/<option value="off"\s+selected=\'selected\'>Off<\/option>/', $html );
		$this->assertStringContainsString( '<option value="failed" >Failed emails only</option>', $html );
		$this->assertStringNotContainsString( 'value="all"', $html );
		$this->assertMatchesRegularExpression( '/id="smtp-log-content-retention-days"[^>]*min="1"[^>]*max="30"[^>]*value="7"/s', $html );
	}

	public function test_the_log_tab_says_what_is_stored() {
		$this->assertStringContainsString( 'the message body and attachments are not stored', $this->render( 'log' ) );

		update_option( Log_Settings::OPTION, array( 'content' => 'failed' ) );
		$this->assertStringContainsString( 'the message body of failed emails are logged', $this->render( 'log' ) );

		$this->assertStringContainsString( 'deleted after 7 days', $this->render( 'log' ) );
	}

	public function test_the_settings_tab_shows_the_saved_content_mode() {
		update_option( Log_Settings::OPTION, array( 'content' => 'failed' ) );

		$this->admin_page->register_settings();

		$this->assertMatchesRegularExpression( '/<option value="failed"\s+selected=\'selected\'>Failed emails only<\/option>/', $this->render( 'settings' ) );
	}

	public function test_the_settings_tab_locks_the_content_mode_defined_by_a_constant() {
		define( 'SMTP_TESTS_ADMIN_CONTENT_LOCKED', 'failed' );
		$settings         = new Settings( new Provider_Registry(), new Credentials() );
		$this->admin_page = new Admin_Page( $settings, new Provider_Registry(), new Log_Repository(), WP_SMTP_MAIN_FILE, new Delivery_Tracker( $settings ), null, null, new Log_Settings( Log_Settings::RETENTION_CONSTANT, 'SMTP_TESTS_ADMIN_CONTENT_LOCKED' ) );

		$this->admin_page->register_settings();

		$html = $this->render( 'settings' );

		$this->assertMatchesRegularExpression( '/id="smtp-log-content"[^>]*disabled/s', $html );
		$this->assertStringContainsString( '<code>SMTP_LOG_CONTENT</code>', $html );
		$this->assertMatchesRegularExpression( '/<option value="failed"\s+selected=\'selected\'>/', $html );
	}

	public function test_the_settings_tab_locks_the_content_retention_defined_by_a_constant() {
		define( 'SMTP_TESTS_ADMIN_CONTENT_DAYS', 5 );
		$settings         = new Settings( new Provider_Registry(), new Credentials() );
		$log_settings     = new Log_Settings( Log_Settings::RETENTION_CONSTANT, Log_Settings::CONTENT_CONSTANT, 'SMTP_TESTS_ADMIN_CONTENT_DAYS' );
		$this->admin_page = new Admin_Page( $settings, new Provider_Registry(), new Log_Repository(), WP_SMTP_MAIN_FILE, new Delivery_Tracker( $settings ), null, null, $log_settings );

		$this->admin_page->register_settings();

		$html = $this->render( 'settings' );

		$this->assertMatchesRegularExpression( '/id="smtp-log-content-retention-days"[^>]*value="5"[^>]*disabled/s', $html );
		$this->assertStringContainsString( '<code>SMTP_LOG_CONTENT_RETENTION_DAYS</code>', $html );
	}

	public function test_the_content_mode_is_saved_when_only_the_retention_is_locked() {
		define( 'SMTP_TESTS_ADMIN_RETENTION_ONLY', 7 );
		$log_settings = new Log_Settings( 'SMTP_TESTS_ADMIN_RETENTION_ONLY' );

		$this->assertSame( array( 'content' => 'failed' ), $log_settings->sanitize( array( 'content' => 'failed' ) ) );
	}

	public function test_registers_the_log_settings_option() {
		$this->admin_page->register_settings();

		$this->assertArrayHasKey( Log_Settings::OPTION, get_registered_settings() );
	}

	private function create_admin_page_with_log_settings( Log_Settings $log_settings ): Admin_Page {
		$settings = new Settings( new Provider_Registry(), new Credentials() );

		return new Admin_Page( $settings, new Provider_Registry(), new Log_Repository(), WP_SMTP_MAIN_FILE, new Delivery_Tracker( $settings ), null, null, $log_settings );
	}

	public function test_the_settings_tab_warns_when_saved_settings_are_incomplete() {
		$this->admin_page->register_settings();
		$this->assertStringNotContainsString( 'is not fully configured', $this->render( 'settings' ) );

		update_option(
			Settings::OPTION,
			array(
				'host'     => 'smtp.example.com',
				'auth'     => true,
				'username' => 'user@example.com',
			)
		);

		$this->assertStringContainsString( 'is not fully configured', $this->render( 'settings' ) );

		( new Credentials() )->set( 'password', 'secret' );

		$this->assertStringNotContainsString( 'is not fully configured', $this->render( 'settings' ) );
	}

	public function test_the_settings_tab_warns_about_microsoft_365_over_smtp() {
		$this->admin_page->register_settings();
		$this->assertStringNotContainsString( 'ending password logins', $this->render( 'settings' ) );

		update_option( Settings::OPTION, array( 'host' => 'smtp.office365.com' ) );
		$html = $this->render( 'settings' );

		$this->assertStringContainsString( 'ending password logins', $html );
		$this->assertStringContainsString( 'href="#smtp-provider"', $html );
		$this->assertStringContainsString( 'id="smtp-provider"', $html );
	}

	public function test_render_page_shows_the_test_tab() {
		$html = $this->render( 'test' );

		$this->assertStringContainsString( 'value="smtp_send_test"', $html );
		$this->assertStringContainsString( 'is not configured yet', $html );
	}

	public function test_the_test_tab_names_the_plugin_that_replaces_wp_mail() {
		$registry = new Provider_Registry();
		$settings = new Settings( $registry, new Credentials() );
		$tracker  = new class( $settings ) extends Delivery_Tracker {
			public function get_wp_mail_owner(): string {
				return 'FluentSMTP';
			}
		};

		$this->admin_page = new Admin_Page( $settings, $registry, new Log_Repository(), WP_SMTP_MAIN_FILE, $tracker );

		$html = $this->render( 'test' );

		$this->assertStringContainsString( 'FluentSMTP replaces the WordPress mailer', $html );
		$this->assertStringNotContainsString( 'is not configured yet', $html );
	}

	public function test_the_test_tab_asks_for_the_recipient_with_the_current_user_as_default() {
		$user = wp_get_current_user();

		$html = $this->render( 'test' );

		$this->assertMatchesRegularExpression( '/<input[^>]*type="email"[^>]*name="to"/s', $html );
		$this->assertStringContainsString( 'value="' . $user->user_email . '"', $html );
		$this->assertStringContainsString( 'for="smtp-test-to"', $html );
	}

	public function test_the_test_tab_remembers_the_last_recipient() {
		set_transient(
			'smtp_send_test_' . get_current_user_id(),
			array(
				'success' => true,
				'to'      => 'last.used@example.com',
				'error'   => '',
				'debug'   => '',
			),
			60
		);

		$html = $this->render( 'test' );

		$this->assertStringContainsString( 'value="last.used@example.com"', $html );
		$this->assertStringContainsString( 'Test email sent to last.used@example.com.', $html );
	}

	public function test_the_test_tab_shows_the_error_of_an_invalid_address_and_escapes_it() {
		set_transient(
			'smtp_send_test_' . get_current_user_id(),
			array(
				'success' => false,
				'to'      => '"><script>alert(1)</script>',
				'error'   => 'Please enter a valid email address.',
				'debug'   => '',
			),
			60
		);

		$html = $this->render( 'test' );

		$this->assertStringContainsString( 'Please enter a valid email address.', $html );
		$this->assertStringNotContainsString( '<script>alert(1)</script>', $html );
	}

	public function test_the_test_tab_shows_a_hint_for_a_recognized_failure() {
		set_transient(
			'smtp_send_test_' . get_current_user_id(),
			array(
				'success' => false,
				'to'      => 'someone@example.com',
				'error'   => 'SMTP Error: Could not authenticate.',
				'debug'   => 'SMTP ERROR: Username command failed: 535 5.7.8 Authentication failed',
			),
			60
		);

		$this->assertStringContainsString( 'The server rejected the login.', $this->render( 'test' ) );
	}

	public function test_the_test_tab_shows_no_hint_after_a_successful_send() {
		set_transient(
			'smtp_send_test_' . get_current_user_id(),
			array(
				'success' => true,
				'to'      => 'someone@example.com',
				'error'   => '',
				'debug'   => 'SMTP ERROR: Username command failed: 535 5.7.8 Authentication failed',
			),
			60
		);

		$this->assertStringNotContainsString( 'The server rejected the login.', $this->render( 'test' ) );
	}

	public function test_the_test_tab_hides_the_unconfigured_warning_once_configured() {
		update_option(
			Settings::OPTION,
			array(
				'host' => 'smtp.example.com',
				'auth' => false,
			)
		);

		$this->assertStringNotContainsString( 'is not configured yet', $this->render( 'test' ) );
	}

	private function log_entry_from( string $provider ) {
		( new Log_Repository() )->insert(
			array(
				'recipient' => 'to@example.org',
				'subject'   => 'Hello',
				'status'    => 'sent',
				'error'     => '',
				'provider'  => $provider,
			)
		);
	}

	public function test_settings_test_and_log_tabs_warn_when_the_last_email_was_sent_by_another_plugin() {
		$this->log_entry_from( Delivery_Tracker::PROVIDER_OTHER );

		$this->assertStringContainsString( 'The last email was delivered by another plugin', $this->render( 'settings' ) );
		$this->assertStringContainsString( 'The last email was delivered by another plugin', $this->render( 'test' ) );
		$this->assertStringContainsString( 'The last email was delivered by another plugin', $this->render( 'log' ) );
	}

	public function test_no_other_mailer_warning_when_the_plugin_sent_the_last_email() {
		$this->log_entry_from( Delivery_Tracker::PROVIDER_OTHER );
		$this->log_entry_from( 'smtp' );

		$this->assertStringNotContainsString( 'delivered by another plugin', $this->render( 'settings' ) );
	}

	public function test_the_test_tab_warns_when_another_plugin_delivered_the_test_email() {
		$user_id = get_current_user_id();
		set_transient(
			'smtp_send_test_' . $user_id,
			array(
				'success'  => true,
				'to'       => 'to@example.org',
				'error'    => '',
				'debug'    => '',
				'provider' => Delivery_Tracker::PROVIDER_OTHER,
			),
			60
		);

		$this->assertStringContainsString( 'The test email was delivered by another plugin', $this->render( 'test' ) );
	}

	public function test_the_test_tab_shows_the_resulting_sender_escaped() {
		set_transient(
			'smtp_send_test_' . get_current_user_id(),
			array(
				'success'     => true,
				'to'          => 'to@example.org',
				'error'       => '',
				'debug'       => '',
				'provider'    => 'smtp',
				'from'        => 'team@example.com<script>',
				'reply_to'    => '',
				'return_path' => '',
			),
			60
		);

		$html = $this->render( 'test' );

		$this->assertStringContainsString( 'team@example.com&lt;script&gt;', $html );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( 'Same as From', $html );
	}

	public function test_the_sender_of_the_test_tab_is_a_data_table() {
		set_transient(
			'smtp_send_test_' . get_current_user_id(),
			array(
				'success'     => true,
				'to'          => 'to@example.org',
				'error'       => '',
				'debug'       => '',
				'provider'    => 'smtp',
				'from'        => 'team@example.com',
				'reply_to'    => '',
				'return_path' => '',
			),
			60
		);

		$html = $this->render( 'test' );

		$this->assertMatchesRegularExpression( '/<h2 id="smtp-test-sender">Sender<\/h2>\s*<table class="widefat striped" aria-labelledby="smtp-test-sender"/', $html );
		$this->assertStringContainsString( '<th scope="row">From</th>', $html );
	}

	public function test_the_test_tab_handles_a_result_without_the_sender() {
		set_transient(
			'smtp_send_test_' . get_current_user_id(),
			array(
				'success'  => true,
				'to'       => 'to@example.org',
				'error'    => '',
				'debug'    => '',
				'provider' => 'smtp',
			),
			60
		);

		$this->assertStringNotContainsString( 'Return-Path', $this->render( 'test' ) );
	}

	private function create_page_with_alerts(): Admin_Page {
		$registry       = new Provider_Registry();
		$credentials    = new Credentials();
		$alert_settings = new Alert_Settings( new Alert_Channel_Registry(), $credentials );
		$settings       = new Settings( $registry, $credentials );

		return new Admin_Page(
			$settings,
			$registry,
			new Log_Repository(),
			WP_SMTP_MAIN_FILE,
			new Delivery_Tracker( $settings ),
			new Alerts_Tab( $alert_settings, new Alert_Dispatcher( $alert_settings ) )
		);
	}

	public function test_the_alerts_tab_is_hidden_without_an_alerts_tab() {
		$this->assertStringNotContainsString( 'tab=alerts', $this->render() );
	}

	public function test_render_page_shows_the_alerts_tab() {
		$this->admin_page = $this->create_page_with_alerts();

		$html = $this->render( 'alerts' );

		$this->assertMatchesRegularExpression( '/tab=alerts"\s+class="nav-tab nav-tab-active"/', $html );
		$this->assertStringContainsString( 'name="smtp_alert_settings[channels][slack][enabled]"', $html );
	}

	public function test_the_alerts_tab_is_the_last_tab() {
		$this->admin_page = $this->create_page_with_alerts();

		preg_match_all( '/tab=([a-z]+)"\s+class="nav-tab/', $this->render(), $matches );

		$this->assertSame( array( 'settings', 'log', 'test', 'alerts' ), $matches[1] );
	}

	private function use_connections_tab() {
		$registry    = new Provider_Registry();
		$credentials = new Credentials();
		$settings    = new Settings( $registry, $credentials );
		$connections = new Connections( $registry, $credentials, $settings );

		$this->admin_page = new Admin_Page(
			$settings,
			$registry,
			new Log_Repository(),
			WP_SMTP_MAIN_FILE,
			new Delivery_Tracker( $settings ),
			null,
			new Connections_Tab( $connections, $registry, $credentials )
		);

		return $connections;
	}

	public function test_there_is_no_connections_tab() {
		$this->use_connections_tab();

		$this->assertSame( array( 'settings', 'log', 'test' ), $this->get_tab_slugs( $this->render() ) );
	}

	public function test_the_settings_tab_links_to_the_connections() {
		$connections = $this->use_connections_tab();
		$connections->save( 'sponsors', 'Sponsors team', array( 'host' => 'smtp.example.com' ) );

		$html = $this->render( 'settings' );

		$this->assertStringContainsString( 'Add connection', $html );
		$this->assertStringContainsString( 'connection=sponsors', $html );
		$this->assertStringContainsString( 'name="smtp_settings[host]"', $html );
	}

	public function test_the_settings_tab_shows_the_form_of_the_requested_connection() {
		$connections = $this->use_connections_tab();
		$connections->save( 'sponsors', 'Sponsors team', array( 'host' => 'smtp.example.com' ) );
		$_GET['connection'] = 'sponsors';

		$html = $this->render( 'settings' );
		unset( $_GET['connection'] );

		$this->assertStringContainsString( 'name="connection_label"', $html );
		$this->assertStringContainsString( 'value="smtp_save_connection"', $html );
	}

	public function test_the_settings_tab_warns_when_the_requested_connection_is_incomplete() {
		$connections = $this->use_connections_tab();
		$input       = array(
			'host'     => 'smtp.example.com',
			'auth'     => '1',
			'username' => 'user@example.com',
			'password' => 'secret',
		);
		$warning     = 'its emails go through the default connection';

		$connections->save( 'sponsors', 'Sponsors team', $input );
		$_GET['connection'] = 'sponsors';
		$complete           = $this->render( 'settings' );

		unset( $input['password'] );
		$connections->save( 'sponsors', 'Sponsors team', $input + array( 'remove_secrets' => array( 'password' => '1' ) ) );
		$incomplete = $this->render( 'settings' );

		$_GET['connection'] = 'new';
		$new                = $this->render( 'settings' );
		unset( $_GET['connection'] );
		$default = $this->render( 'settings' );

		$this->assertStringNotContainsString( $warning, $complete );
		$this->assertStringContainsString( $warning, $incomplete );
		$this->assertStringNotContainsString( $warning, $new );
		$this->assertStringNotContainsString( $warning, $default );
	}

	public function test_no_incomplete_connection_warning_when_another_plugin_replaces_wp_mail() {
		$registry    = new Provider_Registry();
		$credentials = new Credentials();
		$settings    = new Settings( $registry, $credentials );
		$connections = new Connections( $registry, $credentials, $settings );
		$tracker     = new class( $settings ) extends Delivery_Tracker {
			public function get_wp_mail_owner(): string {
				return 'FluentSMTP';
			}
		};

		$this->admin_page = new Admin_Page( $settings, $registry, new Log_Repository(), WP_SMTP_MAIN_FILE, $tracker, null, new Connections_Tab( $connections, $registry, $credentials ) );
		$connections->save( 'sponsors', 'Sponsors team', array() );
		$_GET['connection'] = 'sponsors';

		$html = $this->render( 'settings' );
		unset( $_GET['connection'] );

		$this->assertStringNotContainsString( 'its emails go through the default connection', $html );
	}

	public function test_the_connections_tab_is_unknown() {
		$this->use_connections_tab();

		$this->assertStringContainsString( 'name="smtp_settings[host]"', $this->render( 'connections' ) );
	}

	public function test_the_test_tab_asks_for_the_connection_when_there_are_several() {
		$connections = $this->use_connections_tab();

		$this->assertStringNotContainsString( 'name="connection"', $this->render( 'test' ) );

		$connections->save( 'sponsors', 'Sponsors team', array( 'host' => 'smtp.example.com' ) );

		$html = $this->render( 'test' );
		$this->assertStringContainsString( 'name="connection"', $html );
		$this->assertStringContainsString( 'value="sponsors"', $html );
		$this->assertStringContainsString( 'Sponsors team', $html );
	}

	public function test_the_log_app_configuration_shows_the_connection_when_there_are_several_connections() {
		$connections = $this->use_connections_tab();
		$connections->save( 'sponsors', 'Sponsors team', array( 'host' => 'smtp.example.com' ) );

		$_GET['tab'] = 'log';
		$this->admin_page->enqueue_script( 'tools_page_smtp' );

		$this->assertStringContainsString( '"showConnection":true', $this->get_log_configuration() );
	}

	public function test_the_log_app_configuration_hides_the_connection_for_a_single_connection() {
		$_GET['tab'] = 'log';
		$this->admin_page->enqueue_script( 'tools_page_smtp' );

		$config = $this->get_log_configuration();

		$this->assertStringContainsString( '"showConnection":false', $config );
		$this->assertStringContainsString( '"perPage":20', $config );
		$this->assertStringContainsString( '"logUrl":"', $config );
		$this->assertStringContainsString( '"deleteNonce":"', $config );
	}

	public function test_the_log_app_is_only_enqueued_on_the_log_tab() {
		$_GET['tab'] = 'settings';
		$before      = $this->count_log_configs();

		$this->admin_page->enqueue_script( 'tools_page_smtp' );

		$this->assertSame( $before, $this->count_log_configs() );

		$_GET['tab'] = 'log';
		$this->admin_page->enqueue_script( 'tools_page_smtp' );

		$this->assertSame( $before + 1, $this->count_log_configs() );
		$this->assertTrue( wp_style_is( 'smtp-log-dataviews', 'enqueued' ) );
		$this->assertSame( 'replace', wp_styles()->get_data( 'smtp-log-dataviews', 'rtl' ) );
	}

	public function test_the_log_app_loads_the_smtp_script_translations() {
		$_GET['tab'] = 'log';
		$this->admin_page->enqueue_script( 'tools_page_smtp' );

		$script = wp_scripts()->registered['smtp-log'];

		$this->assertSame( 'smtp', $script->textdomain );
		$this->assertContains( 'wp-i18n', $script->deps );
	}

	// Counts the inline configurations added for the log app.
	private function count_log_configs(): int {
		$data = (array) wp_scripts()->get_data( 'smtp-log', 'before' );

		return count(
			array_filter(
				$data,
				static function ( $line ): bool {
					return false !== strpos( (string) $line, 'window.smtpLog' );
				}
			)
		);
	}

	private function get_log_configuration(): string {
		$this->assertTrue( wp_script_is( 'smtp-log', 'enqueued' ) );

		return implode( "\n", (array) wp_scripts()->get_data( 'smtp-log', 'before' ) );
	}

	private function save_connection_result( array $result ) {
		set_transient(
			'smtp_send_test_' . get_current_user_id(),
			$result + array(
				'status'        => 'failed',
				'connection_id' => 'default',
				'error'         => '',
				'steps'         => array(),
				'debug'         => '',
				'to'            => 'last@example.com',
			),
			60
		);
	}

	public function test_the_test_tab_has_a_button_to_test_the_connection() {
		$html = $this->render( 'test' );

		$this->assertMatchesRegularExpression( '/<input[^>]*name="test_connection"[^>]*formnovalidate/', $html );
	}

	public function test_the_test_tab_shows_the_steps_of_a_connection_test_escaped() {
		$this->save_connection_result(
			array(
				'error' => 'SMTP Error: <b>no</b>',
				'debug' => 'SMTP ERROR: AUTH command failed: 535 5.7.8 Bad <i>login</i>',
				'steps' => array(
					'connect' => array(
						'passed' => true,
						'reply'  => '220 ready',
					),
					'auth'    => array(
						'passed' => false,
						'reply'  => '535 <script>alert(1)</script>',
					),
				),
			)
		);

		$html = $this->render( 'test' );

		$this->assertStringContainsString( 'The connection test failed: SMTP Error: &lt;b&gt;no&lt;/b&gt;', $html );
		$this->assertStringContainsString( 'The server rejected the login.', $html );
		$this->assertStringContainsString( 'Log in (AUTH)', $html );
		$this->assertStringContainsString( '535 &lt;script&gt;', $html );
		$this->assertStringNotContainsString( '<script>alert', $html );
		$this->assertStringNotContainsString( '<i>login', $html );
		$this->assertStringContainsString( 'value="last@example.com"', $html );
	}

	public function test_the_test_tab_shows_a_connection_that_works() {
		$this->save_connection_result( array( 'status' => 'passed' ) );

		$html = $this->render( 'test' );

		$this->assertStringContainsString( 'The provider accepted the credentials. No email was sent.', $html );
		$this->assertStringNotContainsString( 'Connection steps', $html );
	}

	public function test_the_test_tab_says_when_no_login_was_tested() {
		$this->save_connection_result(
			array(
				'status' => 'passed',
				'error'  => '',
				'steps'  => array(
					'connect' => array(
						'passed' => true,
						'reply'  => '220 ready',
					),
				),
			)
		);

		$this->assertStringContainsString( 'no login was tested', $this->render( 'test' ) );
	}

	public function test_the_test_tab_says_that_the_connection_test_uses_only_the_plugin_settings() {
		$this->assertStringContainsString( 'uses only the settings of this plugin', $this->render( 'test' ) );
	}

	public function test_the_test_tab_warns_about_a_provider_that_can_not_be_tested() {
		$this->save_connection_result(
			array(
				'status' => 'unsupported',
				'error'  => 'Needs a test email.',
			)
		);

		$html = $this->render( 'test' );

		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'Needs a test email.', $html );
		$this->assertStringNotContainsString( 'The connection test failed', $html );
	}
}
