<?php
/**
 * Class WordPress\SMTP\Alerts\Alert_Settings
 *
 * @package smtp
 */

namespace WordPress\SMTP\Alerts;

use WordPress\SMTP\Credentials;

/**
 * Reads and sanitizes the alert settings.
 *
 * Values of `password` fields are stored through `Credentials`, never in the settings option.
 *
 * @since 1.2.0
 */
class Alert_Settings {

	/**
	 * Name of the option that stores the alert settings.
	 *
	 * @since 1.2.0
	 */
	const OPTION = 'smtp_alert_settings';

	/**
	 * Channel registry.
	 *
	 * @since 1.2.0
	 * @var Alert_Channel_Registry
	 */
	private $registry;

	/**
	 * Credentials storage.
	 *
	 * @since 1.2.0
	 * @var Credentials
	 */
	private $credentials;

	/**
	 * Constructor.
	 *
	 * @since 1.2.0
	 *
	 * @param Alert_Channel_Registry $registry    Channel registry.
	 * @param Credentials            $credentials Credentials storage.
	 */
	public function __construct( Alert_Channel_Registry $registry, Credentials $credentials ) {
		$this->registry    = $registry;
		$this->credentials = $credentials;
	}

	/**
	 * Returns the channel registry.
	 *
	 * @since 1.2.0
	 *
	 * @return Alert_Channel_Registry Channel registry.
	 */
	public function get_registry(): Alert_Channel_Registry {
		return $this->registry;
	}

	/**
	 * Whether a channel is switched on.
	 *
	 * Sites that saved settings before every channel had its own switch have a single `channel` option:
	 * it counts as the switch of that channel until the settings are saved again.
	 *
	 * @since 1.3.0
	 *
	 * @param string $id Channel ID.
	 * @return bool True when the channel exists and is switched on.
	 */
	public function is_channel_enabled( string $id ): bool {
		if ( null === $this->registry->get( $id ) ) {
			return false;
		}

		$options = $this->get_saved_options();

		if ( isset( $options['channels'][ $id ] ) && is_array( $options['channels'][ $id ] ) && isset( $options['channels'][ $id ]['enabled'] ) ) {
			return '1' === (string) $options['channels'][ $id ]['enabled'];
		}

		return isset( $options['channel'] ) && $id === $options['channel'];
	}

	/**
	 * Whether alerts are turned on, meaning at least one channel is switched on.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 Several channels can be switched on.
	 *
	 * @return bool True when a channel is switched on.
	 */
	public function is_enabled(): bool {
		foreach ( array_keys( $this->registry->get_all() ) as $id ) {
			if ( $this->is_channel_enabled( $id ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the value of a channel field is defined by a constant.
	 *
	 * @since 1.3.0
	 *
	 * @param mixed $field Channel field, as the channel declares it.
	 * @return bool True when locked by a constant.
	 */
	public function is_locked( $field ): bool {
		// Channels come from a filter, and a fatal error here would break the request that sends email.
		return is_array( $field ) && ! empty( $field['constant'] ) && is_string( $field['constant'] ) && defined( $field['constant'] );
	}

	/**
	 * Returns the values of a channel, secrets included.
	 *
	 * A defined constant wins over the saved value.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 Fields can be defined by a constant.
	 *
	 * @param Alert_Channel $channel Channel.
	 * @return string[] Values keyed by field key.
	 */
	public function get_channel_values( Alert_Channel $channel ): array {
		$options = $this->get_saved_options();
		$saved   = isset( $options['channels'][ $channel->get_id() ] ) && is_array( $options['channels'][ $channel->get_id() ] ) ? $options['channels'][ $channel->get_id() ] : array();
		$values  = array();

		foreach ( $channel->get_fields() as $key => $field ) {
			if ( $this->is_locked( $field ) ) {
				$constant       = constant( $field['constant'] );
				$values[ $key ] = is_scalar( $constant ) ? (string) $constant : '';
			} elseif ( 'password' === ( $field['type'] ?? '' ) ) {
				$this->move_legacy_secret( $channel->get_id(), $key );
				$values[ $key ] = $this->credentials->get( self::get_secret_key( $channel->get_id(), $key ) );
			} else {
				$values[ $key ] = isset( $saved[ $key ] ) && is_scalar( $saved[ $key ] ) ? (string) $saved[ $key ] : '';
			}
		}

		return $values;
	}

	/**
	 * Returns the channels that will receive alerts: the ones that are switched on and configured.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 Returns every channel that is switched on.
	 *
	 * @return Alert_Channel[] Channels keyed by channel ID.
	 */
	public function get_active_channels(): array {
		$active = array();

		foreach ( $this->registry->get_all() as $id => $channel ) {
			if ( $this->is_channel_enabled( $id ) && $channel->is_configured( $this->get_channel_values( $channel ) ) ) {
				$active[ $id ] = $channel;
			}
		}

		return $active;
	}

	/**
	 * Sanitizes the submitted alert settings.
	 *
	 * The fields of every channel are kept, so switching a channel off does not lose them.
	 * An empty secret keeps the saved one, unless it is listed in the `remove_secrets` of its channel.
	 * Fields defined by a constant are not saved, and their saved secrets are left alone.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 Accepts `remove_secrets` and a switch per channel, instead of a single `channel`, and skips fields defined by a constant.
	 *
	 * @param mixed $input Submitted settings.
	 * @return array Sanitized settings.
	 */
	public function sanitize( $input ): array {
		$input    = is_array( $input ) ? $input : array();
		$channels = $this->registry->get_all();
		$clean    = array( 'channels' => array() );

		foreach ( $channels as $id => $channel ) {
			$raw = isset( $input['channels'][ $id ] ) && is_array( $input['channels'][ $id ] ) ? $input['channels'][ $id ] : array();

			$submitted = array();
			foreach ( array_keys( $channel->get_fields() ) as $key ) {
				$submitted[ $key ] = isset( $raw[ $key ] ) && is_string( $raw[ $key ] ) ? $raw[ $key ] : '';
			}

			$values = $channel->sanitize_settings( $submitted );

			$clean['channels'][ $id ] = array( 'enabled' => empty( $raw['enabled'] ) ? '0' : '1' );

			foreach ( $channel->get_fields() as $key => $field ) {
				if ( $this->is_locked( $field ) ) {
					continue;
				}

				$value = isset( $values[ $key ] ) && is_string( $values[ $key ] ) ? $values[ $key ] : '';

				if ( 'password' === ( $field['type'] ?? '' ) ) {
					// Before the write, so a removed secret does not come back from the old key.
					$this->move_legacy_secret( $id, $key );

					if ( '' !== $value ) {
						$this->credentials->set( self::get_secret_key( $id, $key ), $value );
					} elseif ( ! empty( $raw['remove_secrets'][ $key ] ) ) {
						$this->credentials->delete( self::get_secret_key( $id, $key ) );
					}
					continue;
				}

				$clean['channels'][ $id ][ $key ] = $value;
			}
		}

		return $clean;
	}

	/**
	 * Returns the credentials key of a channel secret.
	 *
	 * @since 1.2.0
	 * @since n.e.x.t Uses `:` as separator, which a channel ID can not contain.
	 *
	 * @param string $channel_id Channel ID.
	 * @param string $field_key  Field key.
	 * @return string Credentials key.
	 */
	public static function get_secret_key( string $channel_id, string $field_key ): string {
		return 'alert:' . $channel_id . ':' . $field_key;
	}

	/**
	 * Moves a secret saved by 1.2.0 or 1.3.0 under `alert_{channel}_{field}` to its current key.
	 *
	 * Two channels can share an old key, like `slack` + `webhook_url` and `slack_webhook` + `url`.
	 * Only the channel registered first can claim it, so built-in channels keep their secrets.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $channel_id Channel ID.
	 * @param string $field_key  Field key.
	 */
	private function move_legacy_secret( string $channel_id, string $field_key ) {
		$legacy_key = 'alert_' . $channel_id . '_' . $field_key;

		if ( '' === $this->credentials->get( $legacy_key ) ) {
			return;
		}

		foreach ( $this->registry->get_all() as $id => $channel ) {
			foreach ( $channel->get_fields() as $key => $field ) {
				if ( ! is_array( $field ) || 'password' !== ( $field['type'] ?? '' ) || 'alert_' . $id . '_' . $key !== $legacy_key ) {
					continue;
				}

				if ( (string) $id !== $channel_id || (string) $key !== $field_key ) {
					return;
				}

				$this->credentials->rename( $legacy_key, self::get_secret_key( $channel_id, $field_key ) );

				return;
			}
		}
	}

	/**
	 * Returns the saved alert settings.
	 *
	 * @since 1.2.0
	 *
	 * @return array Saved settings.
	 */
	private function get_saved_options(): array {
		$options = get_option( self::OPTION, array() );

		return is_array( $options ) ? $options : array();
	}
}
