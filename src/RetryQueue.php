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
 * Each network processes its own messages.
 *
 * Whoever locks a row gets a claim token. Only the holder can reschedule or
 * remove the row, or record the result of the retry. A locked row is never sent
 * again. If it stays locked, release_stale() takes the claim over and closes it.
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
	 * Store a message after its first attempt failed.
	 *
	 * @param string $message_id Message ID.
	 * @param int    $blog_id    Subsite that sent it.
	 * @param string $json       Request body.
	 * @param int    $min_delay  Minimum wait in seconds.
	 * @return bool False when it could not be stored or would expire first.
	 */
	public function push( string $message_id, int $blog_id, string $json, int $min_delay ): bool {
		global $wpdb;
		if ( strlen( $json ) > self::MAX_PAYLOAD ) {
			return false;
		}
		if ( $min_delay >= self::MAX_AGE ) {
			return false; // It would expire before it may be sent.
		}
		$key = Secrets::queue();
		if ( null === $key ) {
			Diagnostics::record( 'error', 'queue_write_failed', 'keys_unusable', $message_id );
			return false;
		}
		try {
			$nonce   = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$payload = $nonce . sodium_crypto_secretbox( $json, $nonce, $key );
		} catch ( \Throwable ) {
			Diagnostics::record( 'error', 'queue_write_failed', 'encryption_failed', $message_id );
			return false;
		}
		$previous = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$done = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (message_id, network_id, blog_id, payload, attempts, next_attempt_at, created_at)
					VALUES (%s, %d, %d, UNHEX(%s), 1, %s, %s)',
				Schema::queue_table(),
				$message_id,
				Schema::network_of( $blog_id ),
				$blog_id,
				bin2hex( $payload ),
				gmdate( 'Y-m-d H:i:s', time() + max( self::DELAYS[0], $min_delay ) ),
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
	 * Schedule the next attempt of a claimed message and give up the claim.
	 *
	 * @param string $message_id Message ID.
	 * @param string $claim      Claim token.
	 * @param int    $attempts   Attempts made, including the one that just failed.
	 * @param int    $min_delay  Minimum wait in seconds.
	 * @return bool False when no attempts are left, the message would expire first, or the claim was lost.
	 */
	public function reschedule( string $message_id, string $claim, int $attempts, int $min_delay ): bool {
		global $wpdb;
		$delay = self::DELAYS[ $attempts - 1 ] ?? null;
		if ( null === $delay ) {
			return false;
		}
		$next = time() + max( $delay, $min_delay );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$done = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET attempts = %d, next_attempt_at = %s, locked_at = NULL, claim_token = NULL
					WHERE message_id = %s AND claim_token = %s AND created_at > %s',
				Schema::queue_table(),
				$attempts,
				gmdate( 'Y-m-d H:i:s', $next ),
				$message_id,
				$claim,
				gmdate( 'Y-m-d H:i:s', $next - self::MAX_AGE )
			)
		);
		if ( false === $done ) {
			Diagnostics::record( 'error', 'queue_write_failed', 'database_error', $message_id );
		}
		return 1 === $done;
	}

	/**
	 * Whether a claim is still held.
	 *
	 * @param string $message_id Message ID.
	 * @param string $claim      Claim token.
	 */
	public function holds( string $message_id, string $claim ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return null !== $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM %i WHERE message_id = %s AND claim_token = %s', Schema::queue_table(), $message_id, $claim )
		);
	}

	/**
	 * Take the next due message, or null when there is none.
	 *
	 * @return array{message_id: string, claim_token: string, blog_id: int, json: string, attempts: int}|null
	 */
	public function claim(): ?array {
		global $wpdb;
		$table = Schema::queue_table();
		for ( $i = 0; $i < 50; $i++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT id, message_id, blog_id, payload, attempts, next_attempt_at, locked_at, claim_token, created_at
						FROM %i
						WHERE network_id = %d AND next_attempt_at <= %s AND locked_at IS NULL
						ORDER BY next_attempt_at, id LIMIT 1',
					$table,
					get_current_network_id(),
					MailLog::now()
				)
			);
			if ( ! $row ) {
				return null;
			}
			if ( ! $this->lock( $row ) ) {
				continue; // Another process took it.
			}
			if ( strtotime( $row->created_at . ' UTC' ) <= time() - self::MAX_AGE ) {
				$this->give_up( $row, 'retry_expired', 'The retry was 24 hours late or more and was not sent.' );
				continue;
			}
			$json = $this->decrypt( (string) $row->payload );
			if ( null === $json ) {
				$this->give_up( $row, 'retry_unreadable', 'The stored message could not be read. The WordPress keys may have changed.' );
				continue;
			}
			return [
				'message_id'  => (string) $row->message_id,
				'claim_token' => (string) $row->claim_token,
				'blog_id'     => (int) $row->blog_id,
				'json'        => $json,
				'attempts'    => (int) $row->attempts,
			];
		}
		return null;
	}

	/**
	 * Remove a claimed message that is finished.
	 *
	 * If this fails the row stays locked, so it is not sent again, and
	 * release_stale() tries the removal again.
	 *
	 * @param string $message_id Message ID.
	 * @param string $claim      Claim token. Another holder's row is left alone.
	 */
	public function remove( string $message_id, string $claim ): void {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$done = $wpdb->delete(
			Schema::queue_table(),
			[
				'message_id'  => $message_id,
				'claim_token' => $claim,
			]
		);
		$wpdb->suppress_errors( $previous );
		if ( false === $done ) {
			Diagnostics::record( 'error', 'queue_delete_failed', 'database_error', $message_id );
		}
	}

	/**
	 * Close messages that stayed locked. Either the attempt was interrupted, so
	 * the message may have been sent, or it finished and could not be removed.
	 * They are not sent again.
	 */
	public function release_stale(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, message_id, blog_id, attempts, next_attempt_at, locked_at, claim_token
					FROM %i WHERE network_id = %d AND locked_at < %s LIMIT 100',
				Schema::queue_table(),
				get_current_network_id(),
				gmdate( 'Y-m-d H:i:s', time() - self::LOCK )
			)
		);
		foreach ( (array) $rows as $row ) {
			if ( ! $this->lock( $row ) ) {
				continue; // Changed since it was read.
			}
			if ( $this->log->is_finished( (string) $row->message_id ) ) {
				$this->remove( (string) $row->message_id, (string) $row->claim_token );
			} else {
				$this->give_up( $row, 'outcome_unknown', 'The retry was interrupted. The email may have been sent.' );
			}
		}
	}

	/**
	 * Delete messages of networks that no longer exist. No cron runs for them.
	 */
	public function prune(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$done = $wpdb->query(
			$wpdb->prepare( 'DELETE FROM %i WHERE network_id NOT IN (SELECT id FROM %i)', Schema::queue_table(), $wpdb->site )
		);
		if ( false === $done ) {
			Diagnostics::record( 'error', 'queue_delete_failed', 'database_error' );
		}
	}

	/**
	 * Lock a row, but only if it is exactly as it was read, and set its new claim token.
	 *
	 * @param \stdClass $row Queue row.
	 */
	private function lock( \stdClass $row ): bool {
		global $wpdb;
		$claim = wp_generate_uuid4();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$done = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET locked_at = %s, claim_token = %s
					WHERE id = %d AND attempts = %d AND next_attempt_at = %s
					AND COALESCE(locked_at, '') = %s AND COALESCE(claim_token, '') = %s",
				Schema::queue_table(),
				MailLog::now(),
				$claim,
				$row->id,
				$row->attempts,
				$row->next_attempt_at,
				(string) $row->locked_at,
				(string) $row->claim_token
			)
		);
		if ( 1 !== $done ) {
			return false;
		}
		$row->claim_token = $claim;
		return true;
	}

	/**
	 * Messages that should have been retried over 15 minutes ago.
	 */
	public function overdue(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(id) FROM %i WHERE network_id = %d AND next_attempt_at < %s',
				Schema::queue_table(),
				get_current_network_id(),
				gmdate( 'Y-m-d H:i:s', time() - 15 * MINUTE_IN_SECONDS )
			)
		);
	}

	/**
	 * Mark a claimed message as failed and delete it.
	 *
	 * @param \stdClass $row    Queue row, with its claim token.
	 * @param string    $code   Error code.
	 * @param string    $detail Safe explanation.
	 */
	public function give_up( \stdClass $row, string $code, string $detail ): void {
		$this->log->finish(
			(string) $row->message_id,
			MailLog::FAILED,
			(int) $row->attempts,
			new SendResult( false, error_code: $code, detail: $detail ),
			claim: (string) $row->claim_token
		);
		$this->remove( (string) $row->message_id, (string) $row->claim_token );
		Diagnostics::record( 'error', 'mail_failed', $code, (string) $row->message_id, [ 'blog_id' => (int) $row->blog_id ] );
	}

	/**
	 * Decrypt a stored message.
	 *
	 * @param string $payload Nonce and ciphertext.
	 */
	private function decrypt( string $payload ): ?string {
		$key = Secrets::queue();
		if ( null === $key || strlen( $payload ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}
		$json = sodium_crypto_secretbox_open(
			substr( $payload, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			substr( $payload, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			$key
		);
		return false === $json ? null : $json;
	}
}
