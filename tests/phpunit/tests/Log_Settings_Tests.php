<?php
/**
 * Tests for the Log_Settings class.
 *
 * @package smtp
 */

use WordPress\SMTP\Log_Settings;

class Log_Settings_Tests extends WP_UnitTestCase {

	public function test_defaults_to_thirty_days() {
		$settings = new Log_Settings();

		$this->assertSame( 30, $settings->get_configured_days() );
		$this->assertSame( 30, $settings->get_retention_days() );
		$this->assertSame( 'default', $settings->get_source() );
	}

	public function test_uses_the_saved_value() {
		update_option( Log_Settings::OPTION, array( 'retention_days' => 90 ) );

		$settings = new Log_Settings();

		$this->assertSame( 90, $settings->get_retention_days() );
		$this->assertSame( 'database', $settings->get_source() );
	}

	public function test_zero_is_a_valid_saved_value() {
		update_option( Log_Settings::OPTION, array( 'retention_days' => 0 ) );

		$this->assertSame( 0, ( new Log_Settings() )->get_retention_days() );
	}

	public function test_a_constant_wins_over_the_saved_value_and_locks_the_field() {
		define( 'SMTP_TESTS_LOG_RETENTION_LOCKED', 7 );
		update_option( Log_Settings::OPTION, array( 'retention_days' => 90 ) );

		$settings = new Log_Settings( 'SMTP_TESTS_LOG_RETENTION_LOCKED' );

		$this->assertTrue( $settings->is_locked() );
		$this->assertSame( 7, $settings->get_retention_days() );
		$this->assertSame( 'constant', $settings->get_source() );
	}

	/**
	 * @dataProvider data_invalid_constants
	 */
	public function test_an_invalid_constant_falls_back_to_the_default( string $name, $value ) {
		define( $name, $value );

		$settings = new Log_Settings( $name );

		$this->assertTrue( $settings->is_locked() );
		$this->assertSame( 30, $settings->get_configured_days() );
	}

	public function data_invalid_constants(): array {
		return array(
			'negative' => array( 'SMTP_TESTS_LOG_RETENTION_NEGATIVE', -1 ),
			'text'     => array( 'SMTP_TESTS_LOG_RETENTION_TEXT', 'abc' ),
			'decimal'  => array( 'SMTP_TESTS_LOG_RETENTION_DECIMAL', 1.5 ),
			'empty'    => array( 'SMTP_TESTS_LOG_RETENTION_EMPTY', '' ),
			'boolean'  => array( 'SMTP_TESTS_LOG_RETENTION_BOOLEAN', true ),
		);
	}

	public function test_a_numeric_string_constant_is_accepted() {
		define( 'SMTP_TESTS_LOG_RETENTION_STRING', '14' );

		$this->assertSame( 14, ( new Log_Settings( 'SMTP_TESTS_LOG_RETENTION_STRING' ) )->get_configured_days() );
	}

	public function test_a_zero_constant_keeps_entries_forever() {
		define( 'SMTP_TESTS_LOG_RETENTION_ZERO', 0 );

		$this->assertSame( 0, ( new Log_Settings( 'SMTP_TESTS_LOG_RETENTION_ZERO' ) )->get_configured_days() );
	}

	public function test_update_autoloads_the_option_like_the_settings_form() {
		( new Log_Settings() )->update( 60 );

		$this->assertArrayHasKey( Log_Settings::OPTION, wp_load_alloptions() );
	}

	public function test_the_filter_runs_last() {
		define( 'SMTP_TESTS_LOG_RETENTION_FILTERED', 7 );
		add_filter(
			'smtp_log_retention_days',
			static function ( $days ) {
				return $days + 1;
			}
		);

		$settings = new Log_Settings( 'SMTP_TESTS_LOG_RETENTION_FILTERED' );

		$this->assertSame( 7, $settings->get_configured_days() );
		$this->assertSame( 8, $settings->get_retention_days() );
	}

	public function test_sanitize_keeps_a_valid_number() {
		$this->assertSame( array( 'retention_days' => 45 ), ( new Log_Settings() )->sanitize( array( 'retention_days' => '45' ) ) );
		$this->assertSame( array( 'retention_days' => 0 ), ( new Log_Settings() )->sanitize( array( 'retention_days' => '0' ) ) );
	}

	/**
	 * @dataProvider invalid_values
	 */
	public function test_sanitize_resets_an_invalid_value_to_the_default( $value ) {
		require_once ABSPATH . 'wp-admin/includes/template.php';

		$result = ( new Log_Settings() )->sanitize( array( 'retention_days' => $value ) );

		$this->assertSame( array( 'retention_days' => 30 ), $result );
		$this->assertNotEmpty( get_settings_errors( Log_Settings::OPTION ) );
	}

	public function invalid_values() {
		return array(
			'negative'  => array( '-5' ),
			'text'      => array( 'abc' ),
			'decimal'   => array( '1.5' ),
			'empty'     => array( '' ),
			'too large' => array( '123456' ),
			'array'     => array( array( '1' ) ),
		);
	}

	public function test_sanitize_never_saves_a_value_defined_by_a_constant() {
		define( 'SMTP_TESTS_LOG_RETENTION_NOSAVE', 7 );
		update_option( Log_Settings::OPTION, array( 'retention_days' => 90 ) );

		$result = ( new Log_Settings( 'SMTP_TESTS_LOG_RETENTION_NOSAVE' ) )->sanitize( array( 'retention_days' => '5' ) );

		$this->assertSame( array( 'retention_days' => 90 ), $result );
	}

	public function test_sanitize_keeps_the_saved_value_when_the_field_was_not_submitted() {
		require_once ABSPATH . 'wp-admin/includes/template.php';
		// The errors of the other tests stay in this global.
		$GLOBALS['wp_settings_errors'] = array();
		update_option( Log_Settings::OPTION, array( 'retention_days' => 90 ) );

		$this->assertSame( array( 'retention_days' => 90 ), ( new Log_Settings() )->sanitize( null ) );
		$this->assertSame( array(), get_settings_errors( Log_Settings::OPTION ) );
	}

	public function test_update_saves_the_number_of_days() {
		( new Log_Settings() )->update( 14 );

		$this->assertSame( array( 'retention_days' => 14 ), get_option( Log_Settings::OPTION ) );
	}

	public function test_content_defaults_to_off() {
		$settings = new Log_Settings();

		$this->assertSame( 'off', $settings->get_content_mode() );
		$this->assertSame( 'default', $settings->get_content_source() );
		$this->assertFalse( $settings->is_content_locked() );
	}

	public function test_content_uses_the_saved_mode() {
		update_option( Log_Settings::OPTION, array( 'content' => 'failed' ) );

		$settings = new Log_Settings();

		$this->assertSame( 'failed', $settings->get_content_mode() );
		$this->assertSame( 'database', $settings->get_content_source() );
	}

	public function test_content_constant_wins_over_the_saved_mode_and_locks_the_field() {
		define( 'SMTP_TESTS_CONTENT_LOCKED', 'failed' );
		update_option( Log_Settings::OPTION, array( 'content' => 'off' ) );

		$settings = new Log_Settings( Log_Settings::RETENTION_CONSTANT, 'SMTP_TESTS_CONTENT_LOCKED' );

		$this->assertTrue( $settings->is_content_locked() );
		$this->assertSame( 'failed', $settings->get_content_mode() );
		$this->assertSame( 'constant', $settings->get_content_source() );
	}

	/**
	 * @dataProvider data_invalid_content_values
	 */
	public function test_an_invalid_content_value_means_off( $value ) {
		update_option( Log_Settings::OPTION, array( 'content' => $value ) );

		$this->assertSame( 'off', ( new Log_Settings() )->get_content_mode() );
	}

	public function test_an_invalid_content_constant_means_off() {
		define( 'SMTP_TESTS_CONTENT_TYPO', 'everything' );

		$this->assertSame( 'off', ( new Log_Settings( Log_Settings::RETENTION_CONSTANT, 'SMTP_TESTS_CONTENT_TYPO' ) )->get_content_mode() );
	}

	public function data_invalid_content_values(): array {
		return array(
			'unknown' => array( 'everything' ),
			'all'     => array( 'all' ),
			'true'    => array( true ),
			'array'   => array( array( 'all' ) ),
			'empty'   => array( '' ),
		);
	}

	public function test_sanitize_saves_a_valid_content_mode_with_the_retention() {
		$result = ( new Log_Settings() )->sanitize(
			array(
				'retention_days' => '14',
				'content'        => 'failed',
			)
		);

		$this->assertSame(
			array(
				'retention_days' => 14,
				'content'        => 'failed',
			),
			$result
		);
	}

	public function test_sanitize_turns_an_invalid_content_mode_into_off() {
		$result = ( new Log_Settings() )->sanitize(
			array(
				'retention_days' => '14',
				'content'        => 'everything',
			)
		);

		$this->assertSame( 'off', $result['content'] );
	}

	public function test_sanitize_keeps_the_saved_content_mode_when_the_form_has_no_field() {
		update_option( Log_Settings::OPTION, array( 'content' => 'failed' ) );

		$result = ( new Log_Settings() )->sanitize( array( 'retention_days' => '14' ) );

		$this->assertSame( 'failed', $result['content'] );
		$this->assertSame( 14, $result['retention_days'] );
	}

	public function test_sanitize_never_saves_a_content_mode_defined_by_a_constant() {
		define( 'SMTP_TESTS_CONTENT_NOSAVE', 'failed' );
		update_option( Log_Settings::OPTION, array( 'content' => 'failed' ) );

		$result = ( new Log_Settings( Log_Settings::RETENTION_CONSTANT, 'SMTP_TESTS_CONTENT_NOSAVE' ) )->sanitize(
			array(
				'retention_days' => '5',
				'content'        => 'off',
			)
		);

		$this->assertSame( 'failed', $result['content'] );
		$this->assertSame( 5, $result['retention_days'] );
	}

	public function test_a_locked_retention_keeps_the_saved_content_mode_editable() {
		define( 'SMTP_TESTS_RETENTION_LOCKED_ONLY', 7 );
		update_option( Log_Settings::OPTION, array( 'retention_days' => 90 ) );

		$result = ( new Log_Settings( 'SMTP_TESTS_RETENTION_LOCKED_ONLY' ) )->sanitize( array( 'content' => 'failed' ) );

		$this->assertSame(
			array(
				'retention_days' => 90,
				'content'        => 'failed',
			),
			$result
		);
	}

	public function test_update_keeps_the_content_mode_and_update_content_mode_keeps_the_days() {
		$settings = new Log_Settings();

		$settings->update_content_mode( 'failed' );
		$settings->update( 14 );

		$this->assertSame(
			array(
				'content'        => 'failed',
				'retention_days' => 14,
			),
			get_option( Log_Settings::OPTION )
		);

		$settings->update_content_mode( 'nope' );

		$this->assertSame( 'off', get_option( Log_Settings::OPTION )['content'] );
		$this->assertSame( 14, get_option( Log_Settings::OPTION )['retention_days'] );
	}

	public function test_content_retention_defaults_to_seven_days() {
		$settings = new Log_Settings();

		$this->assertSame( 7, $settings->get_content_retention_days() );
		$this->assertSame( 'default', $settings->get_content_retention_source() );
	}

	/**
	 * @dataProvider data_content_retention_values
	 */
	public function test_content_retention_is_between_one_and_thirty_days( $saved, int $expected ) {
		update_option( Log_Settings::OPTION, array( 'content_retention_days' => $saved ) );

		$this->assertSame( $expected, ( new Log_Settings() )->get_content_retention_days() );
	}

	public function data_content_retention_values(): array {
		return array(
			'one'      => array( 1, 1 ),
			'string'   => array( '14', 14 ),
			'maximum'  => array( 30, 30 ),
			'above'    => array( 365, 30 ),
			'zero'     => array( 0, 7 ),
			'negative' => array( -5, 7 ),
			'text'     => array( 'week', 7 ),
			'array'    => array( array( 5 ), 7 ),
		);
	}

	public function test_content_retention_constant_wins_and_is_capped() {
		define( 'SMTP_TESTS_CONTENT_DAYS', 90 );
		update_option( Log_Settings::OPTION, array( 'content_retention_days' => 3 ) );

		$settings = new Log_Settings( Log_Settings::RETENTION_CONSTANT, Log_Settings::CONTENT_CONSTANT, 'SMTP_TESTS_CONTENT_DAYS' );

		$this->assertTrue( $settings->is_content_retention_locked() );
		$this->assertSame( 30, $settings->get_content_retention_days() );
		$this->assertSame( 'constant', $settings->get_content_retention_source() );
		$this->assertSame( 3, $settings->sanitize( array( 'content_retention_days' => '20' ) )['content_retention_days'] );
	}

	public function test_sanitize_saves_and_keeps_the_content_retention() {
		$settings = new Log_Settings();

		$saved = $settings->sanitize(
			array(
				'retention_days'         => '14',
				'content_retention_days' => '20',
			)
		);
		$this->assertSame( 20, $saved['content_retention_days'] );

		update_option( Log_Settings::OPTION, $saved );
		$this->assertSame( 20, $settings->sanitize( array( 'retention_days' => '14' ) )['content_retention_days'] );
	}

	public function test_update_content_retention_keeps_the_other_settings() {
		$settings = new Log_Settings();
		$settings->update_content_mode( 'failed' );

		$settings->update_content_retention( 12 );

		$this->assertSame(
			array(
				'content'                => 'failed',
				'content_retention_days' => 12,
			),
			get_option( Log_Settings::OPTION )
		);
	}
}
