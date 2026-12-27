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
 * Mail log.
 *
 * @package Starisian\Sparxstar\SendGrid
 */

declare(strict_types=1);

namespace Starisian\Sparxstar\SendGrid;

/**
 * One row per recipient per message.
 *
 * Holds masked addresses and a keyed hash of the recipient, so an administrator
 * can look up an exact address without the log listing any. Subjects, bodies and
 * text written by SendGrid or a mail server are never stored here. Reads and
 * pruning cover the current network only. Problems with the log never stop a message.
 */
final class MailLog {

	public const SENDING   = 'sending';
	public const ACCEPTED  = 'accepted';
	public const RETRYING  = 'retrying';
	public const FAILED    = 'failed';
	public const DELAYED   = 'delayed';
	public const DELIVERED = 'delivered';
	public const BOUNCED   = 'bounced';
	public const DROPPED   = 'dropped';
	public const STATUSES  = [
		self::SENDING,
		self::ACCEPTED,
		self::RETRYING,
		self::FAILED,
		self::DELAYED,
		self::DELIVERED,
		self::BOUNCED,
		self::DROPPED,
	];

	/**
	 * Address in the form used for comparison.
	 *
	 * @param string $email Address.
	 */
	public static function normalise( string $email ): string {
		return strtolower( trim( $email ) );
	}

	/**
	 * Keyed hash of an address, or null when wp-config.php has no usable keys.
	 *
	 * @param string $email Address.
	 */
	public static function hash( string $email ): ?string {
		$key = Secrets::log();
		return null === $key ? null : hash_hmac( 'sha256', self::normalise( $email ), $key );
	}

	/**
	 * Masked address, for example j***@example.com. Text that is not a valid
	 * address could be anything, so none of it is kept.
	 *
	 * @param string $email Address.
	 */
	public static function mask( string $email ): string {
		if ( ! is_email( $email ) ) {
			return '***';
		}
		return substr( substr( $email, 0, 1 ) . '***' . strrchr( $email, '@' ), 0, 190 );
	}

	/**
	 * Record a message before it is sent, so an interrupted send leaves a trace.
	 *
	 * @param string             $message_id Message ID.
	 * @param string             $type       Mail type.
	 * @param string             $sender     From address.
	 * @param array<int, string> $emails     Recipient addresses.
	 * @param string             $status     Initial status.
	 * @param string             $code       Error code.
	 * @param string             $detail     Safe explanation.
	 */
	public function start(
		string $message_id,
		string $type,
		string $sender,
		array $emails,
		string $status = self::SENDING,
		string $code = '',
		string $detail = ''
	): void {
		global $wpdb;
		$now     = self::now();
		$blog_id = get_current_blog_id();
		$network = Schema::network_of( $blog_id );
		if ( null === Secrets::log() ) {
			// Keep the entry, but nobody can search for it by address.
			Diagnostics::record( 'error', 'keys_unusable', 'log_not_searchable', $message_id );
		}
		foreach ( array_chunk( $emails, 100 ) as $chunk ) {
			$values = [];
			foreach ( $chunk as $email ) {
				array_push(
					$values,
					$message_id,
					$network,
					$blog_id,
					self::hash( $email ) ?? bin2hex( random_bytes( 32 ) ),
					self::mask( $email ),
					$type,
					self::mask( $sender ),
					$status,
					$code,
					$detail,
					$now,
					$now
				);
			}
			$rows = implode( ',', array_fill( 0, count( $chunk ), '(%s,%d,%d,%s,%s,%s,%s,%s,%s,%s,%s,%s)' ) );
			$this->write(
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- $rows holds placeholders only.
				$wpdb->prepare(
					'INSERT IGNORE INTO %i (message_id,network_id,blog_id,recipient_hash,recipient_masked,mail_type,
						sender_masked,status,error_code,detail,created_at,updated_at) VALUES ' . $rows,
					Schema::log_table(),
					...$values
				)
				// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders
			);
		}
	}

	/**
	 * Record the result of an attempt.
	 *
	 * Webhook events can arrive before this runs, so a row that already has a
	 * delivery status keeps it. Rows that never left (invalid addresses) are kept too.
	 *
	 * @param string     $message_id Message ID.
	 * @param string     $status     New status.
	 * @param int        $attempts   Attempts made so far.
	 * @param SendResult $result     Result of the attempt.
	 * @param string     $note       Extra explanation for an accepted message.
	 * @param string     $claim      Claim token. When given, nothing is written unless the queue still holds it.
	 */
	public function finish(
		string $message_id,
		string $status,
		int $attempts,
		SendResult $result,
		string $note = '',
		string $claim = ''
	): void {
		global $wpdb;
		$this->write(
			$wpdb->prepare(
				'UPDATE %i
					SET status = %s, attempts = %d, http_code = %d, error_code = %s, detail = %s, sendgrid_id = %s, updated_at = %s
					WHERE message_id = %s
					AND status IN (%s, %s)
					AND (%s = \'\' OR EXISTS (SELECT 1 FROM %i q WHERE q.message_id = %s AND q.claim_token = %s))',
				Schema::log_table(),
				$status,
				$attempts,
				$result->http_code,
				$result->error_code,
				'' !== $result->detail ? $result->detail : $note,
				$result->sendgrid_id,
				self::now(),
				$message_id,
				self::SENDING,
				self::RETRYING,
				$claim,
				Schema::queue_table(),
				$message_id,
				$claim
			)
		);
	}

	/**
	 * Apply a verified delivery event from SendGrid.
	 *
	 * A status only moves forward: delayed, then delivered, then bounced or
	 * dropped (a bounce can follow a delivery). So a repeated, replayed or late
	 * event changes nothing, not even the time of the last update.
	 *
	 * @param string $message_id Message ID.
	 * @param string $email      Recipient address in the event.
	 * @param string $status     New status.
	 * @param string $detail     Safe explanation.
	 * @return bool False when the database failed and SendGrid should retry.
	 */
	public function apply_event( string $message_id, string $email, string $status, string $detail ): bool {
		global $wpdb;
		$hash = self::hash( $email );
		if ( null === $hash ) {
			Diagnostics::record( 'error', 'keys_unusable', 'report_not_matched', $message_id );
			return false;
		}
		$final = [ self::BOUNCED, self::DROPPED ];
		$keep  = match ( $status ) {
			self::DELAYED   => [ ...$final, self::DELIVERED, self::DELAYED ],
			self::DELIVERED => [ ...$final, self::DELIVERED, '' ],
			default         => [ ...$final, '', '' ],
		};
		return $this->write(
			$wpdb->prepare(
				'UPDATE %i
					SET status = %s, error_code = %s, detail = %s, updated_at = %s
					WHERE message_id = %s AND recipient_hash = %s
					AND status NOT IN (%s, %s, %s, %s)',
				Schema::log_table(),
				$status,
				self::DELIVERED === $status ? '' : 'recipient_' . $status,
				$detail,
				self::now(),
				$message_id,
				$hash,
				...$keep
			)
		);
	}

	/**
	 * Note that SendGrid tracked an account message.
	 *
	 * @param string $message_id Message ID.
	 * @return bool|null True the first time and only for account mail, null when the database failed.
	 */
	public function mark_tracked( string $message_id ): ?bool {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$done = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET tracked_at = %s WHERE message_id = %s AND mail_type = %s AND tracked_at IS NULL',
				Schema::log_table(),
				self::now(),
				$message_id,
				MailType::ACCOUNT
			)
		);
		$wpdb->suppress_errors( $previous );
		if ( false === $done ) {
			Diagnostics::record( 'error', 'log_write_failed', 'database_error', $message_id );
			return null;
		}
		return 0 < $done;
	}

	/**
	 * Whether SendGrid tracked account mail of this network in the last 7 days.
	 */
	public function recently_tracked(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return null !== $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE network_id = %d AND tracked_at >= %s LIMIT 1',
				Schema::log_table(),
				get_current_network_id(),
				gmdate( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS )
			)
		);
	}

	/**
	 * Network that a logged message belongs to, or 0 when it is not in the log.
	 *
	 * @param string $message_id Message ID.
	 * @return int|null Null when the database failed.
	 */
	public function network_of( string $message_id ): ?int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$network = $wpdb->get_var(
			$wpdb->prepare( 'SELECT network_id FROM %i WHERE message_id = %s LIMIT 1', Schema::log_table(), $message_id )
		);
		return '' === $wpdb->last_error ? (int) $network : null;
	}

	/**
	 * Whether the log already holds a result for every recipient of a message.
	 *
	 * @param string $message_id Message ID.
	 */
	public function is_finished( string $message_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$open = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT SUM(status IN (%s, %s)) FROM %i WHERE message_id = %s',
				self::SENDING,
				self::RETRYING,
				Schema::log_table(),
				$message_id
			)
		);
		return null !== $open && 0 === (int) $open;
	}

	/**
	 * Find log entries, newest first.
	 *
	 * @param array{email?: string, status?: string, blog_id?: int, from?: string, to?: string} $filters Filters. Dates are Y-m-d in UTC.
	 * @param int                                                                               $limit   Rows to return.
	 * @param int                                                                               $offset  Rows to skip.
	 * @return array<int, \stdClass>
	 */
	public function find( array $filters, int $limit = 50, int $offset = 0 ): array {
		global $wpdb;
		$where  = [ 'network_id = %d' ];
		$values = [ Schema::log_table(), get_current_network_id() ];
		if ( '' !== ( $filters['email'] ?? '' ) ) {
			$hash = self::hash( $filters['email'] );
			if ( null === $hash ) {
				return [];
			}
			$where[]  = 'recipient_hash = %s';
			$values[] = $hash;
		}
		if ( '' !== ( $filters['status'] ?? '' ) ) {
			$where[]  = 'status = %s';
			$values[] = $filters['status'];
		}
		if ( 0 < ( $filters['blog_id'] ?? 0 ) ) {
			$where[]  = 'blog_id = %d';
			$values[] = $filters['blog_id'];
		}
		if ( '' !== ( $filters['from'] ?? '' ) ) {
			$where[]  = 'created_at >= %s';
			$values[] = $filters['from'] . ' 00:00:00';
		}
		if ( '' !== ( $filters['to'] ?? '' ) ) {
			$where[]  = 'created_at <= %s';
			$values[] = $filters['to'] . ' 23:59:59';
		}
		array_push( $values, max( 1, min( 500, $limit ) ), max( 0, $offset ) );
		$sql = 'SELECT id, message_id, blog_id, recipient_masked, mail_type, sender_masked,
			status, attempts, http_code, error_code, detail, sendgrid_id,
			created_at, updated_at
			FROM %i
			WHERE ' . implode( ' AND ', $where ) . '
			ORDER BY id DESC LIMIT %d OFFSET %d';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Only fixed clauses are joined.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$values ) );
		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Messages that failed in the last 24 hours.
	 */
	public function recent_failures(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(DISTINCT message_id) FROM %i WHERE network_id = %d AND status = %s AND created_at >= %s',
				Schema::log_table(),
				get_current_network_id(),
				self::FAILED,
				gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS )
			)
		);
	}

	/**
	 * Delete entries past the retention period, in batches. Also covers networks
	 * that no longer exist, because nothing else would delete their entries.
	 */
	public function prune(): void {
		global $wpdb;
		$before = gmdate( 'Y-m-d H:i:s', time() - Settings::RETENTION_DAYS * DAY_IN_SECONDS );
		for ( $i = 0; $i < 100; $i++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$deleted = $wpdb->query(
				$wpdb->prepare(
					'DELETE
				FROM %i
				WHERE created_at < %s
				AND (network_id = %d OR network_id NOT IN (SELECT id FROM %i)) LIMIT 1000',
					Schema::log_table(),
					$before,
					get_current_network_id(),
					$wpdb->site
				) 
			);
			if ( false === $deleted ) {
				Diagnostics::record( 'error', 'log_prune_failed', 'database_error' );
			}
			if ( 1000 !== $deleted ) {
				return;
			}
		}
	}

	/**
	 * Current time as stored, in UTC.
	 */
	public static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Run a write without letting a database problem reach the caller.
	 *
	 * @param string|null $sql Prepared statement.
	 */
	private function write( ?string $sql ): bool {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		$done     = null !== $sql && false !== $wpdb->query( $sql ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( $previous );
		if ( ! $done ) {
			Diagnostics::record( 'error', 'log_write_failed', 'database_error' );
		}
		return $done;
	}
}
