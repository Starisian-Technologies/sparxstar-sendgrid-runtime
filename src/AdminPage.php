<?php
/************************************************************************
 * STARISIAN TECHNOLOGIES PROPRIETARY AND CONFIDENTIAL
 * __________________
 *
 * Copyright © 2026 Starisian Technologies (Max Barrett)
 * All Rights Reserved.
 *
 * NOTICE: All information, technical concepts, and intellectual property
 * contained herein are, and remain the property of Starisian Technologies.
 * This material is protected by trade secret, copyright, and patent law.
 *
 * Access to this software is granted strictly under the terms of a
 * Starisian Technologies Service Agreement, Commercial License, or
 * Employment Agreement. Dissemination, reproduction, or reverse
 * engineering of this material is strictly forbidden unless prior
 * written permission is obtained from Starisian Technologies.
 ************************************************************************/
/**
 * Network Admin page.
 *
 * @package Starisian\Sparxstar\SendGrid
 */

declare(strict_types=1);

// phpcs:disable Generic.Files.LineLength.MaxExceeded -- Page markup and translatable strings must stay on one line.

namespace Starisian\Sparxstar\SendGrid;

/**
 * Network Admin → Sparxstar Mail: search, log, test email, senders and setup.
 */
final class AdminPage {

	private const SLUG     = 'sparxstar-sendgrid-health';
	private const CAP      = 'manage_network_options';
	private const PER_PAGE = 50;

	/**
	 * Create the page.
	 *
	 * @param MailLog    $log   Mail log.
	 * @param RetryQueue $queue Retry queue.
	 */
	public function __construct( private readonly MailLog $log, private readonly RetryQueue $queue ) {}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action(
			'network_admin_menu',
			function (): void {
				add_menu_page(
					__( 'Sparxstar Mail', 'sparxstar-sendgrid-runtime' ),
					__( 'Sparxstar Mail', 'sparxstar-sendgrid-runtime' ),
					self::CAP,
					self::SLUG,
					[ $this, 'render' ],
					'dashicons-email-alt',
					100
				);
			}
		);
		add_action( 'network_admin_notices', [ $this, 'notices' ] );
	}

	/**
	 * Plain name of a status.
	 *
	 * @param string $status Status.
	 */
	public static function label( string $status ): string {
		return match ( $status ) {
			MailLog::SENDING   => __( 'Sending', 'sparxstar-sendgrid-runtime' ),
			MailLog::ACCEPTED  => __( 'Accepted by SendGrid', 'sparxstar-sendgrid-runtime' ),
			MailLog::RETRYING  => __( 'Will retry', 'sparxstar-sendgrid-runtime' ),
			MailLog::FAILED    => __( 'Failed', 'sparxstar-sendgrid-runtime' ),
			MailLog::DELAYED   => __( 'Delayed by recipient server', 'sparxstar-sendgrid-runtime' ),
			MailLog::DELIVERED => __( 'Delivered', 'sparxstar-sendgrid-runtime' ),
			MailLog::BOUNCED   => __( 'Bounced', 'sparxstar-sendgrid-runtime' ),
			MailLog::DROPPED   => __( 'Dropped by SendGrid', 'sparxstar-sendgrid-runtime' ),
			default            => $status,
		};
	}

	/**
	 * Send a test email from the current subsite.
	 *
	 * @param string $email Recipient.
	 */
	public static function send_test( string $email ): bool {
		return wp_mail(
			$email,
			sprintf(
				/* translators: %s: site title. */
				__( 'Test email from %s', 'sparxstar-sendgrid-runtime' ),
				wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES )
			),
			__( 'This is a test email. If you can read it, this site can send email.', 'sparxstar-sendgrid-runtime' )
		);
	}

	/**
	 * Show warnings across Network Admin.
	 */
	public function notices(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$messages = [];
		if ( '' === Settings::api_key() ) {
			$messages[] = __( 'No email can be sent: SPARXSTAR_SENDGRID_API_KEY is not set in wp-config.php.', 'sparxstar-sendgrid-runtime' );
		}
		if ( ! class_exists( \SendGrid::class ) ) {
			$messages[] = __(
				'No email can be sent: the SendGrid SDK is missing. Reinstall the runtime from its release ZIP.',
				'sparxstar-sendgrid-runtime'
			);
		}
		if ( null === Secrets::log() || null === Secrets::queue() ) {
			$messages[] = __(
				'The WordPress keys and salts in wp-config.php are missing, too simple or repeated. Until they are replaced, failed emails may not be retried and the log may not be searchable by address.',
				'sparxstar-sendgrid-runtime'
			);
		}
		$failures = $this->log->recent_failures();
		if ( 0 < $failures ) {
			$messages[] = sprintf(
				/* translators: %d: number of emails. */
				_n( '%d email failed in the last 24 hours.', '%d emails failed in the last 24 hours.', $failures, 'sparxstar-sendgrid-runtime' ),
				$failures
			);
		}
		if ( 0 < $this->queue->overdue() ) {
			$messages[] = __(
				'Email retries are running late. Check that WordPress cron is running on the main site.',
				'sparxstar-sendgrid-runtime'
			);
		}
		if ( $this->log->recently_tracked() ) {
			$messages[] = __(
				'SendGrid tracked opens or clicks on an account email in the last 7 days. Turn off Click Tracking and Open Tracking in SendGrid under Settings > Tracking.',
				'sparxstar-sendgrid-runtime'
			);
		}
		foreach ( $messages as $message ) {
			printf(
				'<div class="notice notice-error"><p><strong>%s</strong> %s <a href="%s">%s</a></p></div>',
				esc_html__( 'Sparxstar Mail:', 'sparxstar-sendgrid-runtime' ),
				esc_html( $message ),
				esc_url( network_admin_url( 'admin.php?page=' . self::SLUG ) ),
				esc_html__( 'Open the mail log', 'sparxstar-sendgrid-runtime' )
			);
		}
	}

	/**
	 * Render the page.
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		// The forms use POST so that addresses stay out of URLs and server logs.
		$action = $this->posted( 'sparx_action' );
		if ( '' !== $action ) {
			check_admin_referer( 'sparx_sendgrid' );
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Sparxstar Mail', 'sparxstar-sendgrid-runtime' ) . '</h1>';
		if ( 'test' === $action ) {
			$this->handle_test();
		}
		$this->render_log();
		$this->render_test_form();
		$this->render_setup();
		echo '</div>';
	}

	/**
	 * Send the requested test email and show the logged result.
	 */
	private function handle_test(): void {
		$email = $this->posted( 'sparx_test_email' );
		$blog  = (int) $this->posted( 'sparx_test_blog' );
		$site  = get_site( $blog );
		if ( ! is_email( $email ) || null === $site || get_current_network_id() !== (int) $site->network_id ) {
			wp_admin_notice( __( 'Enter a valid email address and choose a site.', 'sparxstar-sendgrid-runtime' ), [ 'type' => 'error' ] );
			return;
		}
		switch_to_blog( $blog );
		$sent = self::send_test( $email );
		restore_current_blog();
		$row    = $this->log->find( [ 'email' => $email ], 1 )[0] ?? null;
		$status = null !== $row ? self::label( $row->status ) . '. ' . $row->detail : (
			$sent
				? __( 'Accepted, but the result could not be found in the log.', 'sparxstar-sendgrid-runtime' )
				: __( 'Not sent, and the result could not be found in the log. Check the PHP error log.', 'sparxstar-sendgrid-runtime' )
		);
		wp_admin_notice(
			esc_html( __( 'Test email:', 'sparxstar-sendgrid-runtime' ) . ' ' . $status ),
			[ 'type' => $sent ? 'success' : 'error' ]
		);
	}

	/**
	 * Render the search form and the results.
	 */
	private function render_log(): void {
		$email   = $this->posted( 'sparx_email' );
		$status  = $this->posted( 'sparx_status' );
		$page    = max( 1, (int) $this->posted( 'sparx_page' ) );
		$filters = [
			'email'   => $email,
			'status'  => in_array( $status, MailLog::STATUSES, true ) ? $status : '',
			'blog_id' => (int) $this->posted( 'sparx_blog' ),
			'from'    => $this->posted_date( 'sparx_from' ),
			'to'      => $this->posted_date( 'sparx_to' ),
		];
		$rows    = $this->log->find( $filters, self::PER_PAGE + 1, ( $page - 1 ) * self::PER_PAGE );
		$more    = count( $rows ) > self::PER_PAGE;
		$rows    = array_slice( $rows, 0, self::PER_PAGE );
		?>
		<h2><?php esc_html_e( 'Was an email sent?', 'sparxstar-sendgrid-runtime' ); ?></h2>
		<form method="post">
			<?php wp_nonce_field( 'sparx_sendgrid' ); ?>
			<p>
				<label><?php esc_html_e( 'Recipient address', 'sparxstar-sendgrid-runtime' ); ?>
					<input type="email" name="sparx_email" class="regular-text" value="<?php echo esc_attr( $email ); ?>"></label>
				<label><?php esc_html_e( 'Status', 'sparxstar-sendgrid-runtime' ); ?>
					<select name="sparx_status">
						<option value=""><?php esc_html_e( 'All', 'sparxstar-sendgrid-runtime' ); ?></option>
						<?php foreach ( MailLog::STATUSES as $option ) : ?>
							<option value="<?php echo esc_attr( $option ); ?>" <?php selected( $status, $option ); ?>><?php echo esc_html( self::label( $option ) ); ?></option>
						<?php endforeach; ?>
					</select></label>
				<label><?php esc_html_e( 'Site', 'sparxstar-sendgrid-runtime' ); ?>
					<?php $this->site_select( 'sparx_blog', $filters['blog_id'], true ); ?></label>
				<label><?php esc_html_e( 'From', 'sparxstar-sendgrid-runtime' ); ?>
					<input type="date" name="sparx_from" value="<?php echo esc_attr( $filters['from'] ); ?>"></label>
				<label><?php esc_html_e( 'To', 'sparxstar-sendgrid-runtime' ); ?>
					<input type="date" name="sparx_to" value="<?php echo esc_attr( $filters['to'] ); ?>"></label>
				<button class="button button-primary" name="sparx_action" value="search"><?php esc_html_e( 'Search', 'sparxstar-sendgrid-runtime' ); ?></button>
			</p>
			<table class="widefat striped">
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'Sent (UTC)', 'sparxstar-sendgrid-runtime' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Site', 'sparxstar-sendgrid-runtime' ); ?></th>
					<th scope="col"><?php esc_html_e( 'To', 'sparxstar-sendgrid-runtime' ); ?></th>
					<th scope="col"><?php esc_html_e( 'From', 'sparxstar-sendgrid-runtime' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'sparxstar-sendgrid-runtime' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Reason', 'sparxstar-sendgrid-runtime' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Attempts', 'sparxstar-sendgrid-runtime' ); ?></th>
				</tr></thead>
				<tbody>
				<?php if ( [] === $rows ) : ?>
					<tr><td colspan="7"><?php echo esc_html( '' !== $email ? __( 'No email to this address was logged in the last 30 days with these filters.', 'sparxstar-sendgrid-runtime' ) : __( 'No emails match.', 'sparxstar-sendgrid-runtime' ) ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $rows as $row ) : ?>
					<?php $site = get_site( (int) $row->blog_id ); ?>
					<tr>
						<td><?php echo esc_html( $row->created_at ); ?></td>
						<td><?php echo esc_html( null !== $site ? $site->domain . untrailingslashit( $site->path ) : '#' . $row->blog_id ); ?></td>
						<td><?php echo esc_html( $row->recipient_masked ); ?></td>
						<td><?php echo esc_html( $row->sender_masked ); ?></td>
						<td><strong><?php echo esc_html( self::label( $row->status ) ); ?></strong></td>
						<td><?php echo esc_html( trim( $row->detail . ( '' !== $row->error_code ? ' [' . $row->error_code . ( $row->http_code > 202 ? ' ' . $row->http_code : '' ) . ']' : '' ) ) ); ?></td>
						<td><?php echo esc_html( $row->attempts ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( 1 < $page || $more ) : ?>
				<p>
					<input type="hidden" name="sparx_action" value="search">
					<?php if ( 1 < $page ) : ?>
						<button class="button" name="sparx_page" value="<?php echo esc_attr( (string) ( $page - 1 ) ); ?>"><?php esc_html_e( 'Newer', 'sparxstar-sendgrid-runtime' ); ?></button>
					<?php endif; ?>
					<?php if ( $more ) : ?>
						<button class="button" name="sparx_page" value="<?php echo esc_attr( (string) ( $page + 1 ) ); ?>"><?php esc_html_e( 'Older', 'sparxstar-sendgrid-runtime' ); ?></button>
					<?php endif; ?>
				</p>
			<?php endif; ?>
		</form>
		<?php
	}

	/**
	 * Render the test email form.
	 */
	private function render_test_form(): void {
		?>
		<h2><?php esc_html_e( 'Send a test email', 'sparxstar-sendgrid-runtime' ); ?></h2>
		<form method="post">
			<?php wp_nonce_field( 'sparx_sendgrid', '_wpnonce', true, true ); ?>
			<p>
				<label><?php esc_html_e( 'From site', 'sparxstar-sendgrid-runtime' ); ?>
					<?php $this->site_select( 'sparx_test_blog', get_main_site_id(), false ); ?></label>
				<label><?php esc_html_e( 'To', 'sparxstar-sendgrid-runtime' ); ?>
					<input type="email" name="sparx_test_email" class="regular-text" required></label>
				<button class="button" name="sparx_action" value="test"><?php esc_html_e( 'Send test email', 'sparxstar-sendgrid-runtime' ); ?></button>
			</p>
		</form>
		<?php
	}

	/**
	 * Render setup status and the sender of each site.
	 */
	private function render_setup(): void {
		$last = (int) get_site_option( EventWebhook::LAST_EVENT );
		if ( '' === Settings::webhook_public_key() ) {
			$reports = __(
				'Off. Set SPARXSTAR_SENDGRID_WEBHOOK_PUBLIC_KEY in wp-config.php. Until then the log stops at "Accepted by SendGrid".',
				'sparxstar-sendgrid-runtime'
			);
		} elseif ( 0 === $last ) {
			$reports = __( 'Key set, but no report received yet.', 'sparxstar-sendgrid-runtime' );
		} else {
			/* translators: %s: date and time. */
			$reports = sprintf( __( 'On. Last report: %s UTC.', 'sparxstar-sendgrid-runtime' ), gmdate( 'Y-m-d H:i', $last ) );
		}
		?>
		<h2><?php esc_html_e( 'Setup', 'sparxstar-sendgrid-runtime' ); ?></h2>
		<table class="widefat striped"><tbody>
			<tr><th scope="row"><?php esc_html_e( 'Runtime version', 'sparxstar-sendgrid-runtime' ); ?></th><td><?php echo esc_html( SparxstarSendGridRuntime::VERSION ); ?></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'API key', 'sparxstar-sendgrid-runtime' ); ?></th><td><?php echo esc_html( '' !== Settings::api_key() ? __( 'Set', 'sparxstar-sendgrid-runtime' ) : __( 'Missing', 'sparxstar-sendgrid-runtime' ) ); ?></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Delivery reports', 'sparxstar-sendgrid-runtime' ); ?></th><td><?php echo esc_html( $reports ); ?></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Event Webhook address', 'sparxstar-sendgrid-runtime' ); ?></th><td><code><?php echo esc_html( EventWebhook::url() ); ?></code></td></tr>
		</tbody></table>
		<h2><?php esc_html_e( 'Sender of each site', 'sparxstar-sendgrid-runtime' ); ?></h2>
		<p><?php esc_html_e( 'Each site sends from its Administration Email Address (Settings > General). SendGrid must have that address or its domain verified. Shows the first 100 sites.', 'sparxstar-sendgrid-runtime' ); ?></p>
		<table class="widefat striped">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Site', 'sparxstar-sendgrid-runtime' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Sends from', 'sparxstar-sendgrid-runtime' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Check', 'sparxstar-sendgrid-runtime' ); ?></th>
			</tr></thead>
			<tbody>
			<?php
			foreach ( $this->sites() as $site ) {
				switch_to_blog( (int) $site->blog_id );
				$sender = Sender::current();
				$match  = Sender::matches_site_domain( $sender['email'] );
				restore_current_blog();
				printf(
					'<tr><td>%s</td><td>%s</td><td>%s</td></tr>',
					esc_html( $site->domain . untrailingslashit( $site->path ) ),
					esc_html( $sender['name'] . ' <' . $sender['email'] . '>' ),
					esc_html(
						$match ? __( 'Same domain as the site', 'sparxstar-sendgrid-runtime' ) : __(
							'Different domain from the site. Confirm it is verified in SendGrid, or email may fail or go to spam.',
							'sparxstar-sendgrid-runtime'
						)
					)
				);
			}
			?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Print a site drop-down.
	 *
	 * @param string $name     Field name.
	 * @param int    $selected Selected site.
	 * @param bool   $all      Whether to offer all sites.
	 */
	private function site_select( string $name, int $selected, bool $all ): void {
		echo '<select name="' . esc_attr( $name ) . '">';
		if ( $all ) {
			echo '<option value="0">' . esc_html__( 'All', 'sparxstar-sendgrid-runtime' ) . '</option>';
		}
		foreach ( $this->sites() as $site ) {
			printf(
				'<option value="%d" %s>%s</option>',
				(int) $site->blog_id,
				selected( $selected, (int) $site->blog_id, false ),
				esc_html( $site->domain . untrailingslashit( $site->path ) )
			);
		}
		echo '</select>';
	}

	/**
	 * First 100 sites of the network.
	 *
	 * @return array<int, \WP_Site>
	 */
	private function sites(): array {
		return get_sites(
			[
				'number'     => 100,
				'network_id' => get_current_network_id(),
			]
		);
	}

	/**
	 * Read a posted text field. render() checks the nonce before any action.
	 *
	 * @param string $name Field name.
	 */
	private function posted( string $name ): string {
		// phpcs:ignore WordPress.Security
		$value = $_POST[ $name ] ?? '';
		return is_string( $value ) ? sanitize_text_field( wp_unslash( $value ) ) : '';
	}

	/**
	 * Read a posted date.
	 *
	 * @param string $name Field name.
	 */
	private function posted_date( string $name ): string {
		$value = $this->posted( $name );
		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ? $value : '';
	}
}
