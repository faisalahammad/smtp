<?php
/**
 * Tests for the Credentials class.
 *
 * @package smtp
 */

use WordPress\SMTP\Credentials;

class Credentials_Tests extends WP_UnitTestCase {

	/**
	 * @var Credentials
	 */
	private $credentials;

	public function set_up() {
		parent::set_up();

		$this->credentials = new Credentials();
	}

	public function test_get_returns_an_empty_string_when_nothing_is_stored() {
		$this->assertSame( '', $this->credentials->get( 'password' ) );
	}

	public function test_set_and_get_a_secret() {
		$this->credentials->set( 'password', 'secret' );

		$this->assertSame( 'secret', $this->credentials->get( 'password' ) );
	}

	public function test_secrets_are_stored_independently() {
		$this->credentials->set( 'password', 'one' );
		$this->credentials->set( 'api_key', 'two' );

		$this->assertSame( 'one', $this->credentials->get( 'password' ) );
		$this->assertSame( 'two', $this->credentials->get( 'api_key' ) );
	}

	public function test_set_overwrites_an_existing_secret() {
		$this->credentials->set( 'password', 'old' );
		$this->credentials->set( 'password', 'new' );

		$this->assertSame( 'new', $this->credentials->get( 'password' ) );
	}

	public function test_get_ignores_a_corrupted_option() {
		update_option( Credentials::OPTION, 'not-an-array' );

		$this->assertSame( '', $this->credentials->get( 'password' ) );
	}

	public function test_set_recovers_from_a_corrupted_option() {
		update_option( Credentials::OPTION, 'not-an-array' );

		$this->credentials->set( 'password', 'secret' );

		$this->assertSame( 'secret', $this->credentials->get( 'password' ) );
	}

	public function test_delete_removes_only_the_given_secret() {
		$this->credentials->set( 'password', 'one' );
		$this->credentials->set( 'api_key', 'two' );

		$this->credentials->delete( 'password' );

		$this->assertSame( '', $this->credentials->get( 'password' ) );
		$this->assertSame( 'two', $this->credentials->get( 'api_key' ) );
		$this->assertArrayNotHasKey( 'password', get_option( Credentials::OPTION ) );
	}

	public function test_delete_ignores_a_missing_secret_and_a_corrupted_option() {
		$this->credentials->delete( 'password' );
		$this->assertFalse( get_option( Credentials::OPTION ) );

		update_option( Credentials::OPTION, 'not-an-array' );
		$this->credentials->delete( 'password' );
		$this->assertSame( 'not-an-array', get_option( Credentials::OPTION ) );
	}

	public function test_deleting_the_last_secret_removes_the_option() {
		$this->credentials->set( 'password', 'one' );

		$this->credentials->delete( 'password' );

		$this->assertFalse( get_option( Credentials::OPTION ) );
	}

	public function test_secrets_are_not_autoloaded_after_a_delete() {
		$this->credentials->set( 'password', 'one' );
		$this->credentials->set( 'api_key', 'two' );

		$this->credentials->delete( 'password' );

		$this->assertArrayNotHasKey( Credentials::OPTION, wp_load_alloptions( true ) );
	}

	public function test_secrets_are_not_autoloaded() {
		$this->credentials->set( 'password', 'secret' );

		$this->assertArrayNotHasKey( Credentials::OPTION, wp_load_alloptions( true ) );
	}

	public function test_delete_prefixed_removes_only_the_matching_secrets() {
		$credentials = new Credentials();
		$credentials->set( 'connection:a:password', 'one' );
		$credentials->set( 'connection:a:token', 'two' );
		$credentials->set( 'connection:ab:password', 'three' );
		$credentials->set( 'password', 'four' );

		$credentials->delete_prefixed( 'connection:a:' );

		$this->assertSame( '', $credentials->get( 'connection:a:password' ) );
		$this->assertSame( '', $credentials->get( 'connection:a:token' ) );
		$this->assertSame( 'three', $credentials->get( 'connection:ab:password' ) );
		$this->assertSame( 'four', $credentials->get( 'password' ) );
	}

	public function test_delete_prefixed_deletes_the_option_once_it_is_empty() {
		$credentials = new Credentials();
		$credentials->set( 'connection:a:password', 'one' );

		$credentials->delete_prefixed( 'connection:a:' );

		$this->assertFalse( get_option( Credentials::OPTION ) );
	}

	public function test_delete_prefixed_with_an_empty_prefix_deletes_nothing() {
		$credentials = new Credentials();
		$credentials->set( 'password', 'secret' );

		$credentials->delete_prefixed( '' );

		$this->assertSame( 'secret', $credentials->get( 'password' ) );
	}

	public function test_delete_prefixed_survives_a_corrupted_option() {
		update_option( Credentials::OPTION, 'nope' );

		( new Credentials() )->delete_prefixed( 'connection:a:' );

		$this->assertSame( 'nope', get_option( Credentials::OPTION ) );
	}

	public function test_set_keeps_a_secret_saved_after_the_option_was_cached() {
		global $wpdb;

		$this->credentials->set( 'first', 'one' );
		$this->assertSame( 'one', $this->credentials->get( 'first' ) );

		// Another request saves a secret, while this one holds the option in its cache.
		$wpdb->update(
			$wpdb->options,
			array(
				'option_value' => maybe_serialize(
					array(
						'first'  => 'one',
						'second' => 'two',
					)
				),
			),
			array( 'option_name' => Credentials::OPTION )
		);

		$this->credentials->set( 'third', 'three' );

		$this->assertSame(
			array(
				'first'  => 'one',
				'second' => 'two',
				'third'  => 'three',
			),
			get_option( Credentials::OPTION )
		);
	}

	public function test_delete_keeps_a_secret_saved_after_the_option_was_cached() {
		global $wpdb;

		$this->credentials->set( 'first', 'one' );
		$this->credentials->get( 'first' );
		$wpdb->update(
			$wpdb->options,
			array(
				'option_value' => maybe_serialize(
					array(
						'first'  => 'one',
						'second' => 'two',
					)
				),
			),
			array( 'option_name' => Credentials::OPTION )
		);

		$this->credentials->delete( 'first' );

		$this->assertSame( array( 'second' => 'two' ), get_option( Credentials::OPTION ) );
	}

	public function test_get_keys_returns_the_keys_with_a_prefix() {
		$this->credentials->set( 'token_a', 'a' );
		$this->credentials->set( 'token_b', 'b' );
		$this->credentials->set( 'password', 'c' );

		$this->assertSame( array( 'token_a', 'token_b' ), $this->credentials->get_keys( 'token_' ) );
		$this->assertSame( array(), $this->credentials->get_keys( 'missing_' ) );
	}

	public function test_rename_moves_a_secret_and_keeps_a_newer_one() {
		$credentials = new Credentials();
		$credentials->set( 'old', 'first' );

		$credentials->rename( 'old', 'new' );
		$credentials->rename( 'missing', 'new' );

		$this->assertSame( array( 'new' => 'first' ), get_option( Credentials::OPTION ) );

		$credentials->set( 'old', 'stale' );
		$credentials->rename( 'old', 'new' );

		$this->assertSame( array( 'new' => 'first' ), get_option( Credentials::OPTION ) );
	}
}
