<?php
/**
 * Class WordPress\SMTP\Admin\Network_Log_Page
 *
 * @package smtp
 */

namespace WordPress\SMTP\Admin;

use WordPress\SMTP\Log_Repository;
use WordPress\SMTP\Provider_Registry;

/**
 * Registers and renders the email log of the whole network, under Settings in the network admin.
 *
 * @since 1.4.0
 */
class Network_Log_Page {

	/**
	 * Menu page slug.
	 *
	 * @since 1.4.0
	 */
	const PAGE_SLUG = 'smtp-network-log';

	/**
	 * Log repository.
	 *
	 * @since 1.4.0
	 * @var Log_Repository
	 */
	private $repository;

	/**
	 * Provider registry.
	 *
	 * @since 1.4.0
	 * @var Provider_Registry
	 */
	private $registry;

	/**
	 * Constructor.
	 *
	 * @since 1.4.0
	 *
	 * @param Log_Repository    $repository Log repository.
	 * @param Provider_Registry $registry   Provider registry.
	 */
	public function __construct( Log_Repository $repository, Provider_Registry $registry ) {
		$this->repository = $repository;
		$this->registry   = $registry;
	}

	/**
	 * Registers the hooks.
	 *
	 * @since 1.4.0
	 */
	public function add_hooks() {
		add_action( 'network_admin_menu', array( $this, 'add_menu' ) );
	}

	/**
	 * Adds the Settings > SMTP Log menu item of the network admin.
	 *
	 * @since 1.4.0
	 */
	public function add_menu() {
		add_submenu_page(
			'settings.php',
			__( 'SMTP Log', 'smtp' ),
			__( 'SMTP Log', 'smtp' ),
			'manage_network_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Renders the screen.
	 *
	 * @since 1.4.0
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';

		$table = new Network_Log_List_Table( $this->repository, $this->registry );
		$table->prepare_items();
		?>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<p>
				<?php esc_html_e( 'Emails of every site of the network. Only metadata is shown here. A site can choose to store the message of failed emails. Attachments are never stored.', 'smtp' ); ?>
			</p>
			<?php $this->render_site_limit_notice( $table ); ?>
			<?php $this->render_site_filter( $table ); ?>
			<?php $table->views(); ?>
			<?php $table->display(); ?>
		</div>
		<?php
	}

	/**
	 * Renders the select that limits the log to one site.
	 *
	 * @since 1.4.0
	 *
	 * @param Network_Log_List_Table $table List table.
	 */
	private function render_site_filter( Network_Log_List_Table $table ) {
		$current = $table->get_current_site();
		$status  = $table->get_current_status();
		?>
		<form method="get">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>" />
			<?php if ( '' !== $status ) : ?>
				<input type="hidden" name="status" value="<?php echo esc_attr( $status ); ?>" />
			<?php endif; ?>
			<label for="smtp-network-site" class="screen-reader-text"><?php esc_html_e( 'Site', 'smtp' ); ?></label>
			<select name="site" id="smtp-network-site">
				<option value="0"><?php esc_html_e( 'All sites', 'smtp' ); ?></option>
				<?php foreach ( array_keys( $table->get_all_tables() ) as $site_id ) : ?>
					<option value="<?php echo esc_attr( (string) $site_id ); ?>" <?php selected( $current, $site_id ); ?>>
						<?php echo esc_html( $table->get_site_name( $site_id ) ); ?>
					</option>
				<?php endforeach; ?>
			</select>
			<?php submit_button( __( 'Filter', 'smtp' ), '', '', false ); ?>
		</form>
		<?php
	}

	/**
	 * Tells when more sites have a log than the screen reads.
	 *
	 * @since 1.4.0
	 *
	 * @param Network_Log_List_Table $table List table.
	 */
	private function render_site_limit_notice( Network_Log_List_Table $table ) {
		if ( ! $table->is_over_site_limit() ) {
			return;
		}

		printf(
			'<div class="notice notice-warning inline"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: Number of sites. */
					__( 'More sites have an email log than this screen reads. Only the first %s of them by site ID are listed.', 'smtp' ),
					number_format_i18n( Log_Repository::NETWORK_SITE_LIMIT )
				)
			)
		);
	}
}
