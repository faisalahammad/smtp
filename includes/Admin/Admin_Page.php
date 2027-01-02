<?php
/**
 * Class WordPress\SMTP\Admin\Admin_Page
 *
 * @package smtp
 */

namespace WordPress\SMTP\Admin;

use WordPress\SMTP\Connection_Test;
use WordPress\SMTP\Connections;
use WordPress\SMTP\Delivery_Tracker;
use WordPress\SMTP\Error_Hints;
use WordPress\SMTP\Log_Repository;
use WordPress\SMTP\Log_Settings;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\REST\Log_Controller;
use WordPress\SMTP\Settings;

/**
 * Registers and renders the Tools > SMTP screen.
 *
 * @since 1.2.0
 */
class Admin_Page {

	/**
	 * Menu and settings page slug.
	 *
	 * @since 1.2.0
	 */
	const PAGE_SLUG = 'smtp';

	/**
	 * ID of the element the email log app mounts on.
	 *
	 * @since 1.4.0
	 */
	const LOG_APP_ID = 'smtp-log-app';

	/**
	 * Settings.
	 *
	 * @since 1.2.0
	 * @var Settings
	 */
	private $settings;

	/**
	 * Provider registry.
	 *
	 * @since 1.2.0
	 * @var Provider_Registry
	 */
	private $registry;

	/**
	 * Log repository.
	 *
	 * @since 1.2.0
	 * @var Log_Repository
	 */
	private $repository;

	/**
	 * Path to the main plugin file.
	 *
	 * @since 1.2.0
	 * @var string
	 */
	private $main_file;

	/**
	 * Delivery tracker.
	 *
	 * @since 1.2.0
	 * @var Delivery_Tracker
	 */
	private $tracker;

	/**
	 * Alerts tab, or null when alerts are not available.
	 *
	 * @since 1.2.0
	 * @var Alerts_Tab|null
	 */
	private $alerts_tab;

	/**
	 * Connections, or null when they are not available.
	 *
	 * @since 1.3.0
	 * @var Connections_Tab|null
	 */
	private $connections_tab;

	/**
	 * Log settings.
	 *
	 * @since 1.3.0
	 * @var Log_Settings
	 */
	private $log_settings;

	/**
	 * Constructor.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 Added the `$log_settings` parameter.
	 *
	 * @param Settings             $settings        Settings of the default connection.
	 * @param Provider_Registry    $registry        Provider registry.
	 * @param Log_Repository       $repository      Log repository.
	 * @param string               $main_file       Absolute path to the main plugin file.
	 * @param Delivery_Tracker     $tracker         Delivery tracker.
	 * @param Alerts_Tab|null      $alerts_tab      Optional. Alerts tab. Default null, which hides the tab.
	 * @param Connections_Tab|null $connections_tab Optional. Connections of the Settings tab. Default null, which hides them.
	 * @param Log_Settings|null    $log_settings    Optional. Log settings. Default the stored settings.
	 */
	public function __construct( Settings $settings, Provider_Registry $registry, Log_Repository $repository, string $main_file, Delivery_Tracker $tracker, ?Alerts_Tab $alerts_tab = null, ?Connections_Tab $connections_tab = null, ?Log_Settings $log_settings = null ) {
		$this->settings        = $settings;
		$this->registry        = $registry;
		$this->repository      = $repository;
		$this->main_file       = $main_file;
		$this->tracker         = $tracker;
		$this->alerts_tab      = $alerts_tab;
		$this->connections_tab = $connections_tab;
		$this->log_settings    = $log_settings ?? new Log_Settings();
	}

	/**
	 * Registers the hooks.
	 *
	 * @since 1.2.0
	 */
	public function add_hooks() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_script' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( $this->main_file ), array( $this, 'add_action_link' ) );
	}

	/**
	 * Adds the Tools > SMTP menu item.
	 *
	 * @since 1.2.0
	 */
	public function add_menu() {
		add_management_page(
			__( 'SMTP', 'smtp' ),
			__( 'SMTP', 'smtp' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Returns the URL of the screen.
	 *
	 * @since 1.2.0
	 *
	 * @param string $tab Optional tab slug.
	 * @return string Admin URL.
	 */
	public static function get_url( string $tab = '' ): string {
		$url = admin_url( 'tools.php?page=' . self::PAGE_SLUG );

		return '' === $tab ? $url : add_query_arg( 'tab', $tab, $url );
	}

	/**
	 * Adds a Settings link to the plugin row.
	 *
	 * @since 1.2.0
	 *
	 * @param string[] $links Plugin action links.
	 * @return string[] Plugin action links.
	 */
	public function add_action_link( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::get_url( 'settings' ) ) . '">' . esc_html__( 'Settings', 'smtp' ) . '</a>' );

		return $links;
	}

	/**
	 * Registers the settings and their fields.
	 *
	 * @since 1.2.0
	 * @since 1.4.0 Added the Email log section.
	 */
	public function register_settings() {
		register_setting(
			self::PAGE_SLUG,
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this->settings, 'sanitize' ),
				'default'           => array(),
			)
		);

		register_setting(
			self::PAGE_SLUG,
			Log_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this->log_settings, 'sanitize' ),
				'default'           => array(),
			)
		);

		$sections = Field_Renderer::get_sections();

		foreach ( $sections as $section => $title ) {
			add_settings_section(
				'smtp_' . $section,
				$title,
				'limits' === $section ? array( $this, 'render_limits_section' ) : '__return_empty_string',
				self::PAGE_SLUG
			);
		}

		add_settings_field(
			'provider',
			__( 'Provider', 'smtp' ),
			array( $this, 'render_provider_field' ),
			self::PAGE_SLUG,
			'smtp_connection',
			array( 'label_for' => 'smtp-provider' )
		);

		// The fields of every provider, so changing the provider shows its fields without saving.
		$rows = Field_Renderer::get_provider_field_rows( $this->settings, $this->registry );
		foreach ( Field_Renderer::get_general_fields( $this->settings ) as $key => $field ) {
			$rows[] = array(
				'key'   => $key,
				'field' => $field,
				'id'    => 'smtp-' . $key,
			);
		}

		foreach ( $rows as $row ) {
			$field = $row['field'];
			if ( ! Field_Renderer::has_row( $field ) ) {
				continue;
			}

			$args = array(
				'key'   => $row['key'],
				'field' => $field,
			);

			if ( isset( $row['provider'] ) ) {
				$args['id']       = $row['id'];
				$args['provider'] = $row['provider'];
				$args['inactive'] = $row['inactive'];
				// Shown by assets/js/provider-fields.js when its provider is selected.
				$args['class'] = $row['inactive'] ? 'hidden' : '';
			}

			if ( Field_Renderer::uses_row_label( $field ) ) {
				$args['label_for'] = $row['id'];
			}

			// A field of an unknown section would not be rendered at all.
			$section = isset( $sections[ $field['section'] ] ) ? $field['section'] : 'connection';

			add_settings_field(
				// The key, unless another provider already uses it.
				'smtp-' . $row['key'] === $row['id'] ? $row['key'] : $row['id'],
				$field['label'],
				array( $this, 'render_field' ),
				self::PAGE_SLUG,
				'smtp_' . $section,
				$args
			);
		}

		// Not one of Field_Renderer::get_sections(), which every connection has: the log is shared by the whole site.
		add_settings_section( 'smtp_log', __( 'Email log', 'smtp' ), '__return_empty_string', self::PAGE_SLUG );

		add_settings_field(
			'log_retention_days',
			__( 'Log retention', 'smtp' ),
			array( $this, 'render_retention_field' ),
			self::PAGE_SLUG,
			'smtp_log',
			array( 'label_for' => 'smtp-log-retention-days' )
		);

		add_settings_field(
			'log_content',
			__( 'Store email content', 'smtp' ),
			array( $this, 'render_content_field' ),
			self::PAGE_SLUG,
			'smtp_log',
			array( 'label_for' => 'smtp-log-content' )
		);

		add_settings_field(
			'log_content_retention_days',
			__( 'Content retention', 'smtp' ),
			array( $this, 'render_content_retention_field' ),
			self::PAGE_SLUG,
			'smtp_log',
			array( 'label_for' => 'smtp-log-content-retention-days' )
		);
	}

	/**
	 * Adds the scripts that show the sending limits when they are customized, and disable the
	 * fields that can not take effect.
	 *
	 * @since 1.3.0
	 * @since 1.4.0 Enqueues the email log app when its tab is open.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue_script( $hook_suffix ) {
		if ( 'tools_page_' . self::PAGE_SLUG !== $hook_suffix ) {
			return;
		}

		wp_enqueue_script( 'smtp-limits', plugins_url( 'assets/js/limits.js', $this->main_file ), array(), WP_SMTP_VERSION, true );
		wp_enqueue_script( 'smtp-provider-fields', plugins_url( 'assets/js/provider-fields.js', $this->main_file ), array(), WP_SMTP_VERSION, true );
		// After provider-fields.js, which enables the fields of the selected provider on load.
		wp_enqueue_script( 'smtp-fields', plugins_url( 'assets/js/fields.js', $this->main_file ), array( 'smtp-provider-fields' ), WP_SMTP_VERSION, true );
		wp_enqueue_script( 'smtp-saved-secrets', plugins_url( 'assets/js/saved-secrets.js', $this->main_file ), array(), WP_SMTP_VERSION, true );

		if ( 'log' === $this->get_current_tab() ) {
			$this->enqueue_log_assets();
		}
	}

	/**
	 * Enqueues the built email log app.
	 *
	 * The app is built with @wordpress/scripts. Its asset file lists the WordPress packages it needs,
	 * so the dependencies stay in sync with the bundle.
	 *
	 * @since 1.4.0
	 */
	private function enqueue_log_assets() {
		$build_dir  = plugin_dir_path( $this->main_file ) . 'assets/build/';
		$asset_file = $build_dir . 'index.asset.php';

		if ( ! file_exists( $asset_file ) ) {
			return;
		}

		$asset = require $asset_file;

		wp_enqueue_script(
			'smtp-log',
			plugins_url( 'assets/build/index.js', $this->main_file ),
			$asset['dependencies'],
			$asset['version'],
			true
		);
		wp_set_script_translations( 'smtp-log', 'smtp' );

		if ( file_exists( $build_dir . 'dataviews.css' ) ) {
			wp_enqueue_style(
				'smtp-log-dataviews',
				plugins_url( 'assets/build/dataviews.css', $this->main_file ),
				array( 'wp-components' ),
				$asset['version']
			);
			wp_style_add_data( 'smtp-log-dataviews', 'rtl', 'replace' );
		}

		if ( file_exists( $build_dir . 'style-index.css' ) ) {
			wp_enqueue_style(
				'smtp-log',
				plugins_url( 'assets/build/style-index.css', $this->main_file ),
				array( 'smtp-log-dataviews' ),
				$asset['version']
			);
			wp_style_add_data( 'smtp-log', 'rtl', 'replace' );
		}

		wp_add_inline_script(
			'smtp-log',
			'window.smtpLog = ' . wp_json_encode( $this->get_log_config() ) . ';',
			'before'
		);
	}

	/**
	 * Returns the configuration of the email log app.
	 *
	 * @since 1.4.0
	 *
	 * @return array Configuration.
	 */
	private function get_log_config(): array {
		return array(
			'restPath'       => '/' . Log_Controller::REST_NAMESPACE . Log_Controller::ROUTE,
			'logUrl'         => self::get_url( 'log' ),
			'deleteNonce'    => wp_create_nonce( 'bulk-emails' ),
			'perPage'        => Log_Controller::PER_PAGE,
			'showConnection' => $this->connections_tab ? $this->connections_tab->get_connections()->has_extra() : false,
		);
	}

	/**
	 * Renders the checkbox that reveals the fields of the sending limits section.
	 *
	 * @since 1.3.0
	 */
	public function render_limits_section() {
		Field_Renderer::render_limits_toggle( $this->settings );
	}

	/**
	 * Renders the screen.
	 *
	 * @since 1.2.0
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$tabs = $this->get_tabs();

		$current = $this->get_current_tab();
		?>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Secondary menu', 'smtp' ); ?>">
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<a
						href="<?php echo esc_url( self::get_url( $slug ) ); ?>"
						class="nav-tab<?php echo $slug === $current ? ' nav-tab-active' : ''; ?>"
						<?php echo $slug === $current ? 'aria-current="page"' : ''; ?>
					>
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<?php
			settings_errors();

			if ( 'log' === $current ) {
				$this->render_log_tab();
			} elseif ( 'test' === $current ) {
				$this->render_test_tab();
			} elseif ( 'alerts' === $current && $this->alerts_tab ) {
				$this->alerts_tab->render();
			} else {
				$this->render_settings_tab();
			}
			?>
		</div>
		<?php
	}

	/**
	 * Returns the tabs, the first one being the default.
	 *
	 * Once the plugin is configured the email log is what people come back for, so it goes first.
	 *
	 * @since 1.2.0
	 *
	 * @return string[] Tab labels keyed by tab slug.
	 */
	private function get_tabs(): array {
		$tabs = array(
			'settings' => __( 'Settings', 'smtp' ),
			'log'      => __( 'Email log', 'smtp' ),
			'test'     => __( 'Test', 'smtp' ),
		);

		if ( $this->alerts_tab ) {
			$tabs['alerts'] = __( 'Alerts', 'smtp' );
		}

		if ( $this->settings->is_configured() ) {
			$tabs = array( 'log' => $tabs['log'] ) + $tabs;
		}

		return $tabs;
	}

	/**
	 * Returns the tab of the current request.
	 *
	 * An unknown tab opens the first one, which is the log once the plugin is configured.
	 *
	 * @since 1.4.0
	 *
	 * @return string Tab slug.
	 */
	private function get_current_tab(): string {
		$tabs = $this->get_tabs();

		// Read-only navigation parameter, no state is changed.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$current = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';

		if ( ! isset( $tabs[ $current ] ) ) {
			$current = (string) key( $tabs );
		}

		return $current;
	}

	/**
	 * Renders the provider select.
	 *
	 * @since 1.2.0
	 */
	public function render_provider_field() {
		Field_Renderer::render_provider_select( $this->settings->get_provider_slug(), $this->registry );
	}

	/**
	 * Renders a settings field.
	 *
	 * @since 1.2.0
	 *
	 * @param array $args Field arguments: `key` and `field`, plus `id`, `provider` and `inactive` for the
	 *                    fields of a provider.
	 */
	public function render_field( array $args ) {
		Field_Renderer::render(
			$args['key'],
			$args['field'],
			$this->settings,
			Settings::OPTION . '[' . $args['key'] . ']',
			array_intersect_key( $args, array_flip( array( 'id', 'provider', 'inactive' ) ) )
		);
	}

	/**
	 * Renders the field that sets how long log entries are kept.
	 *
	 * @since 1.4.0
	 */
	public function render_retention_field() {
		$locked     = $this->log_settings->is_locked();
		$configured = $this->log_settings->get_configured_days();
		$effective  = $this->log_settings->get_retention_days();
		?>
		<input
			type="number"
			id="smtp-log-retention-days"
			name="<?php echo esc_attr( Log_Settings::OPTION ); ?>[retention_days]"
			value="<?php echo esc_attr( (string) $configured ); ?>"
			min="0"
			max="99999"
			class="small-text"
			aria-describedby="smtp-log-retention-days-description"
			<?php disabled( $locked ); ?>
		/>
		<?php esc_html_e( 'days', 'smtp' ); ?>
		<p class="description" style="max-width: 600px;" id="smtp-log-retention-days-description">
			<?php
			if ( $locked ) {
				echo wp_kses(
					sprintf(
						/* translators: %s: PHP constant name */
						__( 'Defined by the %s constant.', 'smtp' ),
						'<code>' . esc_html( Log_Settings::RETENTION_CONSTANT ) . '</code>'
					),
					array( 'code' => array() )
				);
				echo ' ';
			}

			esc_html_e( 'Older entries are deleted automatically once a day. Use 0 to keep them forever.', 'smtp' );

			if ( $effective !== $configured ) {
				echo ' ';
				echo esc_html(
					$effective > 0
						/* translators: %d: number of days */
						? sprintf( _n( 'Another plugin keeps entries for %d day instead.', 'Another plugin keeps entries for %d days instead.', $effective, 'smtp' ), $effective )
						: __( 'Another plugin keeps entries forever instead.', 'smtp' )
				);
			}
			?>
		</p>
		<?php
	}

	/**
	 * Renders the Settings tab.
	 *
	 * @since 1.2.0
	 */
	private function render_settings_tab() {
		$requested = $this->connections_tab ? $this->connections_tab->get_requested() : Connections::DEFAULT_ID;

		if ( $this->connections_tab ) {
			$this->connections_tab->render_navigation( $requested );
		}

		// The default connection is the one of the Settings API form below. The others have their own form.
		if ( $this->connections_tab && Connections::DEFAULT_ID !== $requested ) {
			$is_new = Connections_Tab::NEW_CONNECTION === $requested;

			// Same check as Connections::resolve(), which falls back to the default connection.
			if ( ! $is_new && ! $this->connections_tab->get_connections()->get_settings( $requested )->is_configured() && '' === $this->tracker->get_wp_mail_owner() ) {
				?>
				<div class="notice notice-warning inline">
					<p><?php esc_html_e( 'This connection is not fully configured, so its emails go through the default connection. Fill in the required fields to use it.', 'smtp' ); ?></p>
				</div>
				<?php
			}

			$this->connections_tab->render_form( $is_new ? Connections_Tab::NEW_SETTINGS_ID : $requested );

			return;
		}

		$this->render_other_mailer_notice();

		// Saved but incomplete settings, for example after removing a required password.
		if ( false !== get_option( Settings::OPTION, false ) && ! $this->settings->is_configured() && '' === $this->tracker->get_wp_mail_owner() ) {
			?>
			<div class="notice notice-warning inline">
				<p><?php esc_html_e( 'SMTP is not fully configured, so emails are sent with the default WordPress mailer. Fill in the required fields to use SMTP.', 'smtp' ); ?></p>
			</div>
			<?php
		}

		Connections_Tab::render_microsoft_notice( $this->settings );
		?>
		<form action="options.php" method="post">
			<?php
			settings_fields( self::PAGE_SLUG );
			?>
			<?php // Saving redirects back here, so the Settings tab must stay open even when the log is the default tab. ?>
			<input type="hidden" name="_wp_http_referer" value="<?php echo esc_url( self::get_url( 'settings' ) ); ?>" />
			<?php
			do_settings_sections( self::PAGE_SLUG );
			submit_button();
			?>
		</form>
		<?php
	}

	/**
	 * Renders the Email log tab.
	 *
	 * The log itself is a DataViews app that reads this endpoint through the REST API. The
	 * built assets ship with the plugin; a checkout that was not built gets a hint instead.
	 *
	 * @since 1.2.0
	 * @since 1.4.0 Renders the DataViews app, and moved the retention to the Settings tab.
	 */
	private function render_log_tab() {
		$this->render_other_mailer_notice();

		$notice = Log_Actions::get_notice();
		if ( $notice ) {
			printf( '<div class="notice notice-%1$s inline is-dismissible"><p>%2$s</p></div>', esc_attr( $notice['type'] ), esc_html( $notice['message'] ) );
		}
		?>
		<p>
			<?php echo esc_html( $this->get_log_storage_text() ); ?>
			<?php $this->render_retention_summary(); ?>
		</p>
		<div id="<?php echo esc_attr( self::LOG_APP_ID ); ?>" class="smtp-log">
			<noscript>
				<p><?php esc_html_e( 'The email log needs JavaScript. Enable it in your browser to read the log.', 'smtp' ); ?></p>
			</noscript>
		</div>
		<?php if ( ! file_exists( plugin_dir_path( $this->main_file ) . 'assets/build/index.asset.php' ) ) : ?>
			<div class="notice notice-error inline">
				<p><?php esc_html_e( 'The email log assets are missing. Run npm run build in the plugin directory.', 'smtp' ); ?></p>
			</div>
			<?php
		endif;
	}

	/**
	 * Renders how long log entries are kept, with a link to the setting.
	 *
	 * @since 1.4.0
	 */
	private function render_retention_summary() {
		$days = $this->log_settings->get_retention_days();

		echo esc_html(
			$days > 0
				/* translators: %d: number of days */
				? sprintf( _n( 'Entries are kept for %d day.', 'Entries are kept for %d days.', $days, 'smtp' ), $days )
				: __( 'Entries are kept forever.', 'smtp' )
		);
		?>
		<a href="<?php echo esc_url( self::get_url( 'settings' ) . '#smtp-log-retention-days' ); ?>"><?php esc_html_e( 'Change log retention', 'smtp' ); ?></a>
		<?php
	}

	/**
	 * Returns what the log stores, by the Store email content setting.
	 *
	 * @since 1.4.0
	 *
	 * @return string Sentence shown on the Email log tab.
	 */
	private function get_log_storage_text(): string {
		switch ( $this->log_settings->get_content_mode() ) {
			case Log_Settings::CONTENT_FAILED:
				$days = $this->log_settings->get_content_retention_days();

				/* translators: %d: number of days */
				return sprintf( _n( 'The metadata of every email and the message body of failed emails are logged. A message body is deleted after %d day. Attachments are never stored.', 'The metadata of every email and the message body of failed emails are logged. A message body is deleted after %d days. Attachments are never stored.', $days, 'smtp' ), $days );
			default:
				return __( 'Only metadata is logged: the message body and attachments are not stored.', 'smtp' );
		}
	}

	/**
	 * Renders the Store email content field of the Settings tab.
	 *
	 * @since 1.4.0
	 */
	public function render_content_field() {
		$locked  = $this->log_settings->is_content_locked();
		$mode    = $this->log_settings->get_content_mode();
		$choices = array(
			Log_Settings::CONTENT_OFF    => __( 'Off', 'smtp' ),
			Log_Settings::CONTENT_FAILED => __( 'Failed emails only', 'smtp' ),
		);
		?>
		<select
			id="smtp-log-content"
			name="<?php echo esc_attr( Log_Settings::OPTION ); ?>[content]"
			aria-describedby="smtp-log-content-description"
			<?php disabled( $locked ); ?>
		>
			<?php foreach ( $choices as $value => $label ) : ?>
				<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $mode, $value ); ?>><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select>
		<p class="description" style="max-width: 600px;" id="smtp-log-content-description">
			<?php
			if ( $locked ) {
				echo wp_kses(
					sprintf(
						/* translators: %s: PHP constant name */
						__( 'Defined by the %s constant.', 'smtp' ),
						'<code>' . esc_html( Log_Settings::CONTENT_CONSTANT ) . '</code>'
					),
					array( 'code' => array() )
				);
				echo ' ';
			}

			esc_html_e( 'The message of an email can hold personal data, and large emails make the log table grow. Emails with a login link or a link to the login page, like a password reset, are never stored, and neither are multisite welcome emails with a new password.', 'smtp' );
			?>
		</p>
		<?php
	}

	/**
	 * Renders the Content retention field of the Settings tab.
	 *
	 * @since 1.4.0
	 */
	public function render_content_retention_field() {
		$locked = $this->log_settings->is_content_retention_locked();
		?>
		<input
			type="number"
			class="small-text"
			id="smtp-log-content-retention-days"
			name="<?php echo esc_attr( Log_Settings::OPTION ); ?>[content_retention_days]"
			min="1"
			max="<?php echo esc_attr( (string) Log_Settings::MAX_CONTENT_RETENTION_DAYS ); ?>"
			value="<?php echo esc_attr( (string) $this->log_settings->get_content_retention_days() ); ?>"
			aria-describedby="smtp-log-content-retention-description"
			<?php disabled( $locked ); ?>
		/>
		<?php esc_html_e( 'days', 'smtp' ); ?>
		<p class="description" style="max-width: 600px;" id="smtp-log-content-retention-description">
			<?php
			if ( $locked ) {
				echo wp_kses(
					sprintf(
						/* translators: %s: PHP constant name */
						__( 'Defined by the %s constant.', 'smtp' ),
						'<code>' . esc_html( Log_Settings::CONTENT_RETENTION_CONSTANT ) . '</code>'
					),
					array( 'code' => array() )
				);
				echo ' ';
			}

			esc_html_e( 'A stored message is deleted after this many days, 30 at most. Its log entry stays.', 'smtp' );
			?>
		</p>
		<?php
	}

	/**
	 * Warns when another plugin controls outgoing email.
	 *
	 * @since 1.2.0
	 */
	private function render_other_mailer_notice() {
		$owner = $this->tracker->get_wp_mail_owner();

		if ( '' !== $owner ) {
			$message = sprintf(
				/* translators: %s: plugin name */
				__( '%s replaces the WordPress mailer, so outgoing email does not use the settings of this plugin. Keep only one of the two plugins active.', 'smtp' ),
				$owner
			);
		} elseif ( Delivery_Tracker::PROVIDER_OTHER === $this->repository->get_latest_provider() ) {
			$message = __( 'The last email was delivered by another plugin, not with the settings of this plugin. Check whether another mailer plugin is active.', 'smtp' );
		} else {
			return;
		}
		?>
		<div class="notice notice-warning inline">
			<p><?php echo esc_html( $message ); ?></p>
		</div>
		<?php
	}

	/**
	 * Renders the Test tab.
	 *
	 * @since 1.2.0
	 */
	private function render_test_tab() {
		$user   = wp_get_current_user();
		$result = Test_Email::pull_result( $user->ID );

		$this->render_other_mailer_notice();

		if ( ! $this->settings->is_configured() && '' === $this->tracker->get_wp_mail_owner() ) {
			?>
			<div class="notice notice-warning inline">
				<p><?php esc_html_e( 'SMTP is not configured yet, so the test email will be sent with the default WordPress mailer.', 'smtp' ); ?></p>
			</div>
			<?php
		}

		if ( isset( $result['status'] ) ) {
			$this->render_connection_result( $result );
		} elseif ( $result ) {
			?>
			<div class="notice <?php echo $result['success'] ? 'notice-success' : 'notice-error'; ?> inline">
				<p>
					<?php
					if ( $result['success'] ) {
						/* translators: %s: email address */
						echo esc_html( sprintf( __( 'Test email sent to %s.', 'smtp' ), $result['to'] ) );
					} else {
						/* translators: %s: error message */
						echo esc_html( sprintf( __( 'The test email could not be sent: %s', 'smtp' ), $result['error'] ) );
					}
					?>
				</p>
				<?php $hint = $result['success'] ? '' : Error_Hints::get( $result['debug'] ); ?>
				<?php if ( '' !== $hint ) : ?>
					<p><?php echo esc_html( $hint ); ?></p>
				<?php endif; ?>
			</div>
			<?php if ( isset( $result['provider'] ) && Delivery_Tracker::PROVIDER_OTHER === $result['provider'] ) : ?>
				<div class="notice notice-warning inline">
					<p><?php esc_html_e( 'The test email was delivered by another plugin, so it does not test the settings of this plugin.', 'smtp' ); ?></p>
				</div>
			<?php endif; ?>
			<?php if ( ! empty( $result['from'] ) ) : ?>
				<h2 id="smtp-test-sender"><?php esc_html_e( 'Sender', 'smtp' ); ?></h2>
				<?php // A data table: each row header names the value next to it. ?>
				<table class="widefat striped" aria-labelledby="smtp-test-sender" style="max-width: 40em;">
					<tbody>
						<tr>
							<th scope="row"><?php esc_html_e( 'From', 'smtp' ); ?></th>
							<td><?php echo esc_html( $result['from'] ); ?></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Reply-To', 'smtp' ); ?></th>
							<td><?php echo '' !== $result['reply_to'] ? esc_html( $result['reply_to'] ) : esc_html__( 'None', 'smtp' ); ?></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Return-Path', 'smtp' ); ?></th>
							<td><?php echo '' !== $result['return_path'] ? esc_html( $result['return_path'] ) : esc_html__( 'Same as From', 'smtp' ); ?></td>
						</tr>
					</tbody>
				</table>
			<?php endif; ?>
			<?php if ( '' !== $result['debug'] ) : ?>
				<h2><?php esc_html_e( 'Connection log', 'smtp' ); ?></h2>
				<pre style="max-width: 100%; overflow: auto; padding: 1em; background: #fff; border: 1px solid #c3c4c7;"><?php echo esc_html( $result['debug'] ); ?></pre>
			<?php endif; ?>
			<?php
		}
		?>
		<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
			<input type="hidden" name="action" value="<?php echo esc_attr( Test_Email::ACTION ); ?>" />
			<?php wp_nonce_field( Test_Email::ACTION ); ?>
			<table class="form-table" role="presentation">
				<?php if ( $this->connections_tab && $this->connections_tab->get_connections()->has_extra() ) : ?>
					<?php $connections = $this->connections_tab->get_connections(); ?>
					<tr>
						<th scope="row"><label for="smtp-test-connection"><?php esc_html_e( 'Connection', 'smtp' ); ?></label></th>
						<td>
							<select id="smtp-test-connection" name="connection">
								<?php foreach ( $connections->get_ids() as $connection_id ) : ?>
									<option value="<?php echo esc_attr( $connection_id ); ?>" <?php selected( $result['connection_id'] ?? Connections::DEFAULT_ID, $connection_id ); ?>>
										<?php echo esc_html( $connections->get_label( $connection_id ) ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
				<?php endif; ?>
				<tr>
					<th scope="row"><label for="smtp-test-to"><?php esc_html_e( 'Send to', 'smtp' ); ?></label></th>
					<td>
						<input
							type="email"
							class="regular-text"
							id="smtp-test-to"
							name="to"
							value="<?php echo esc_attr( $result ? $result['to'] : $user->user_email ); ?>"
							required
							aria-describedby="smtp-test-to-description"
						/>
						<p class="description" id="smtp-test-to-description"><?php esc_html_e( 'The address that will receive the test email.', 'smtp' ); ?></p>
					</td>
				</tr>
			</table>
			<p class="submit">
				<?php submit_button( __( 'Send test email', 'smtp' ), 'secondary', 'submit', false ); ?>
				<?php
				// The address is not used, so it does not have to be valid.
				submit_button(
					__( 'Test connection', 'smtp' ),
					'secondary',
					'test_connection',
					false,
					array(
						'formnovalidate'   => 'formnovalidate',
						'aria-describedby' => 'smtp-test-connection-description',
					)
				);
				?>
			</p>
			<p class="description" id="smtp-test-connection-description"><?php esc_html_e( 'Test connection only connects and logs in. It does not send an email. It uses only the settings of this plugin, so changes that other code makes on phpmailer_init are not tested.', 'smtp' ); ?></p>
		</form>
		<?php
	}

	/**
	 * Renders the result of a connection test.
	 *
	 * @since 1.4.0
	 *
	 * @param array $result Result of Connection_Test::run().
	 */
	private function render_connection_result( array $result ) {
		$passed  = Connection_Test::PASSED === $result['status'];
		$hint    = $passed ? '' : Error_Hints::get( $result['debug'] );
		$labels  = Connection_Test::get_step_labels();
		$classes = array(
			Connection_Test::PASSED      => 'notice-success',
			Connection_Test::FAILED      => 'notice-error',
			Connection_Test::UNSUPPORTED => 'notice-warning',
		);
		?>
		<div class="notice <?php echo esc_attr( $classes[ $result['status'] ] ); ?> inline">
			<p>
				<?php
				if ( $passed ) {
					echo esc_html( Connection_Test::get_passed_message( $result ) );
				} elseif ( Connection_Test::FAILED === $result['status'] ) {
					/* translators: %s: error message */
					echo esc_html( sprintf( __( 'The connection test failed: %s', 'smtp' ), $result['error'] ) );
				} else {
					echo esc_html( $result['error'] );
				}
				?>
			</p>
			<?php if ( '' !== $hint ) : ?>
				<p><?php echo esc_html( $hint ); ?></p>
			<?php endif; ?>
		</div>
		<?php if ( $result['steps'] ) : ?>
			<h2><?php esc_html_e( 'Connection steps', 'smtp' ); ?></h2>
			<table class="widefat striped" style="max-width: 60em;">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Step', 'smtp' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Result', 'smtp' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Server reply', 'smtp' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $result['steps'] as $step => $data ) : ?>
						<tr>
							<th scope="row"><?php echo esc_html( $labels[ $step ] ); ?></th>
							<td><?php echo $data['passed'] ? esc_html__( 'Passed', 'smtp' ) : esc_html__( 'Failed', 'smtp' ); ?></td>
							<td style="white-space: pre-line; overflow-wrap: anywhere;"><?php echo esc_html( $data['reply'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php if ( '' !== $result['debug'] ) : ?>
			<h2><?php esc_html_e( 'Connection log', 'smtp' ); ?></h2>
			<pre style="max-width: 100%; overflow: auto; padding: 1em; background: #fff; border: 1px solid #c3c4c7;"><?php echo esc_html( $result['debug'] ); ?></pre>
		<?php endif; ?>
		<?php
	}
}
