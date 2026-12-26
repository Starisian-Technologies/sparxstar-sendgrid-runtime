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
 * Database tables.
 *
 * @package Starisian\Sparxstar\SendGrid
 */

declare(strict_types=1);

namespace Starisian\Sparxstar\SendGrid;

/**
 * Creates the two tables, shared by every network of the installation. Each row
 * belongs to one network. MU-plugins have no activation hook.
 */
final class Schema {

	private const VERSION = 1;
	private const OPTION  = 'sparx_sendgrid_db_version';

	/**
	 * Mail log table name.
	 */
	public static function log_table(): string {
		global $wpdb;
		return $wpdb->base_prefix . 'sparx_sendgrid_log';
	}

	/**
	 * Retry queue table name.
	 */
	public static function queue_table(): string {
		global $wpdb;
		return $wpdb->base_prefix . 'sparx_sendgrid_queue';
	}

	/**
	 * Network that a site belongs to. switch_to_blog() does not change the current network.
	 *
	 * @param int $blog_id Site.
	 */
	public static function network_of( int $blog_id ): int {
		$site = get_site( $blog_id );
		return null !== $site ? (int) $site->network_id : get_current_network_id();
	}

	/**
	 * Create or upgrade the tables when this code expects a newer version.
	 */
	public static function maybe_install(): void {
		if ( self::VERSION === (int) get_site_option( self::OPTION ) || wp_installing() ) {
			return;
		}
		global $wpdb;
		$collate = $wpdb->get_charset_collate();
		$log     = self::log_table();
		$queue   = self::queue_table();

		$create_log   = "CREATE TABLE IF NOT EXISTS {$log} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			message_id char(36) NOT NULL,
			network_id bigint(20) unsigned NOT NULL,
			blog_id bigint(20) unsigned NOT NULL,
			recipient_hash char(64) NOT NULL,
			recipient_masked varchar(190) NOT NULL,
			mail_type varchar(20) NOT NULL,
			sender_masked varchar(190) NOT NULL,
			status varchar(20) NOT NULL,
			attempts smallint(5) unsigned NOT NULL DEFAULT 0,
			http_code smallint(5) unsigned NOT NULL DEFAULT 0,
			error_code varchar(64) NOT NULL DEFAULT '',
			detail varchar(255) NOT NULL DEFAULT '',
			sendgrid_id varchar(191) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			tracked_at datetime DEFAULT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY message_recipient (message_id,recipient_hash),
			KEY recipient_hash (recipient_hash,created_at),
			KEY blog_created (blog_id,created_at),
			KEY network_created (network_id,created_at),
			KEY network_tracked (network_id,tracked_at),
			KEY status_created (network_id,status,created_at),
			KEY created_at (created_at)
			) {$collate}";
		$create_queue = "CREATE TABLE IF NOT EXISTS {$queue} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			message_id char(36) NOT NULL,
			network_id bigint(20) unsigned NOT NULL,
			blog_id bigint(20) unsigned NOT NULL,
			payload longblob NOT NULL,
			attempts smallint(5) unsigned NOT NULL,
			next_attempt_at datetime NOT NULL,
			locked_at datetime DEFAULT NULL,
			claim_token char(36) DEFAULT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY message_id (message_id),
			KEY next_attempt_at (network_id,next_attempt_at)
			) {$collate}";

		foreach ( [
			$log   => $create_log,
			$queue => $create_queue,
		] as $table => $sql ) {
			$wpdb->query( $sql ); // phpcs:ignore WordPress.DB -- Table names and collation come from $wpdb.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
				Diagnostics::record( 'critical', 'schema_install_failed', 'table_missing' );
				return;
			}
		}
		update_site_option( self::OPTION, self::VERSION );
	}
}
