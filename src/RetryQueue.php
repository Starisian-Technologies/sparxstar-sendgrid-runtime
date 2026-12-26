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
 * Retry queue.
 *
 * @package Starisian\Sparxstar\SendGrid
 */

declare(strict_types=1);

namespace Starisian\Sparxstar\SendGrid;

/**
 * Holds messages waiting for another attempt.
 *
 * A retry needs the full message, so it is encrypted with a key derived from
 * wp-config.php and deleted as soon as the message is accepted or given up on.
 */
final class RetryQueue {

	/**
	 * Seconds to wait after each failed attempt. Five attempts in total.
	 */
	private const DELAYS      = [ 60, 300, 900, 3600 ];
	private const LOCK        = 10 * MINUTE_IN_SECONDS;
	private const MAX_AGE     = DAY_IN_SECONDS;
	private const MAX_PAYLOAD = 10 * 1024 * 1024;

	/**
	 * Create the queue.
	 *
	 * @param MailLog $log Mail log.
	 */
	public function __construct( private readonly MailLog $log ) {}

	/**
	 * Schedule another attempt.
	 *
	 * @param string $message_id Message ID.
	 * @param int    $blog_id    Subsite that sent it.
	 * @param string $json       Request body.
	 * @param int    $attempts   Attempts already made.
	 * @param int    $min_delay  Minimum wait in seconds.
	 * @return bool False when no attempts are left or it could not be stored.
	 */
	public function push( string $message_id, int $blog_id, string $json, int $attempts, int $min_delay ): bool {
		global $wpdb;
		$delay = self::DELAYS[ $attempts - 1 ] ?? null;
		if ( null === $delay || strlen( $json ) > self::MAX_PAYLOAD ) {
			return false;
		}
		try {
			$nonce   = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$payload = $nonce . sodium_crypto_secretbox( $json, $nonce, self::key() );
		} catch ( \Throwable ) {
			Diagnostics::record( 'error', 'queue_write_failed', 'encryption_failed', $message_id );
			return false;
		}
		$previous = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$done = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (message_id, blog_id, payload, attempts, next_attempt_at, created_at)
					VALUES (%s, %d, UNHEX(%s), %d, %s, %s)
					ON DUPLICATE KEY UPDATE attempts = VALUES(attempts), next_attempt_at = VALUES(next_attempt_at), locked_at = NULL',
				Schema::queue_table(),
				$message_id,
				$blog_id,
				bin2hex( $payload ),
				$attempts,
				gmdate( 'Y-m-d H:i:s', time() + max( $delay, $min_delay ) ),
				MailLog::now()
			)
		);
		$wpdb->suppress_errors( $previous );
		if ( false === $done ) {
			Diagnostics::record( 'error', 'queue_write_failed', 'database_error', $message_id );
			return false;
		}
		return true;
	}

	/**
	 * Take the next due message, or null when there is none.
	 *
	 * @return array{message_id: string, blog_id: int, json: string, attempts: int}|null
	 */
	public function claim(): ?array {
		global $wpdb;
		$table = Schema::queue_table();
		for ( $i = 0; $i < 50; $i++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT id, message_id, blog_id, payload, attempts, created_at
						FROM %i
						WHERE next_attempt_at <= %s AND locked_at IS NULL
						ORDER BY next_attempt_at, id LIMIT 1',
					$table,
					MailLog::now()
				)
			);
			if ( ! $row ) {
				return null;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( 1 !== $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i
				SET locked_at = %s
				WHERE id = %d AND locked_at IS NULL',
					$table,
					MailLog::now(),
					$row->id 
				) 
			) ) {
				continue; // Another process took it.
			}
			if ( strtotime( $row->created_at . ' UTC' ) < time() - self::MAX_AGE ) {
				$this->give_up( $row, 'retry_expired', 'The retry was more than 24 hours late and was not sent.' );
				continue;
			}
			$json = $this->decrypt( (string) $row->payload );
			if ( null === $json ) {
				$this->give_up( $row, 'retry_unreadable', 'The stored message could not be read. The WordPress keys may have changed.' );
				continue;
			}
			return [
				'message_id' => (string) $row->message_id,
				'blog_id'    => (int) $row->blog_id,
				'json'       => $json,
				'attempts'   => (int) $row->attempts,
			];
		}
		return null;
	}

	/**
	 * Remove a message that is finished.
	 *
	 * @param string $message_id Message ID.
	 */
	public function remove( string $message_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( Schema::queue_table(), [ 'message_id' => $message_id ] );
	}

	/**
	 * Close messages whose attempt was interrupted. They may have been sent, so
	 * they are not sent again.
	 */
	public function release_stale(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT message_id, blog_id, attempts FROM %i WHERE locked_at < %s LIMIT 100',
				Schema::queue_table(),
				gmdate( 'Y-m-d H:i:s', time() - self::LOCK )
			)
		);
		foreach ( (array) $rows as $row ) {
			$this->give_up( $row, 'outcome_unknown', 'The retry was interrupted. The email may have been sent.' );
		}
	}

	/**
	 * Messages that should have been retried over 15 minutes ago.
	 */
	public function overdue(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(id) FROM %i WHERE next_attempt_at < %s',
				Schema::queue_table(),
				gmdate( 'Y-m-d H:i:s', time() - 15 * MINUTE_IN_SECONDS )
			)
		);
	}

	/**
	 * Mark a queued message as failed and delete it.
	 *
	 * @param \stdClass $row    Queue row.
	 * @param string    $code   Error code.
	 * @param string    $detail Safe explanation.
	 */
	private function give_up( \stdClass $row, string $code, string $detail ): void {
		$this->log->finish(
			(string) $row->message_id,
			MailLog::FAILED,
			(int) $row->attempts,
			new SendResult( false, error_code: $code, detail: $detail )
		);
		$this->remove( (string) $row->message_id );
		Diagnostics::record( 'error', 'mail_failed', $code, (string) $row->message_id, [ 'blog_id' => (int) $row->blog_id ] );
	}

	/**
	 * Decrypt a stored message.
	 *
	 * @param string $payload Nonce and ciphertext.
	 */
	private function decrypt( string $payload ): ?string {
		if ( strlen( $payload ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}
		$json = sodium_crypto_secretbox_open(
			substr( $payload, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			substr( $payload, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			self::key()
		);
		return false === $json ? null : $json;
	}

	/**
	 * Encryption key derived from the WordPress keys in wp-config.php.
	 */
	private static function key(): string {
		return hash_hmac( 'sha256', 'sparx-sendgrid-queue', wp_salt( 'secure_auth' ), true );
	}
}
