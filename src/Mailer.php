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
 * Mail sending.
 *
 * @package Starisian\Sparxstar\SendGrid
 */

declare(strict_types=1);

namespace Starisian\Sparxstar\SendGrid;

/**
 * Sends a message, records the result and schedules a retry when it can help.
 */
final class Mailer {

	/**
	 * Create the mailer.
	 *
	 * @param MailLog    $log   Mail log.
	 * @param RetryQueue $queue Retry queue.
	 */
	public function __construct( private readonly MailLog $log, private readonly RetryQueue $queue ) {}

	/**
	 * Handle a wp_mail() call.
	 *
	 * Never returns null: falling back to PHP mail would lose the message
	 * silently, because DigitalOcean blocks SMTP by default.
	 *
	 * @param array<string, mixed> $atts Arguments of wp_mail().
	 * @param string               $type Mail type.
	 * @return bool True when SendGrid accepted the message or a retry is scheduled.
	 * @throws MailException Handled inside this method; it never reaches the caller.
	 */
	public function send( array $atts, string $type ): bool {
		$message_id = wp_generate_uuid4();
		$sender     = Sender::current();
		$emails     = [];
		$logged     = false;

		try {
			$message = MessageBuilder::parse( $atts );
			$emails  = array_column( $message->recipients, 'email' );
			if ( [] !== $message->invalid ) {
				$this->log->start(
					$message_id,
					$type,
					$sender['email'],
					$message->invalid,
					MailLog::FAILED,
					'recipient_invalid',
					'This is not a valid email address.'
				);
				$logged = true;
			}
			$this->log->start( $message_id, $type, $sender['email'], $emails );
			if ( ! class_exists( \SendGrid\Mail\Mail::class ) ) {
				throw new MailException( 'sdk_missing', 'The SendGrid SDK is not installed.' );
			}
			$json = MessageBuilder::build( $message, $sender, $type, $message_id );
		} catch ( \Throwable $e ) {
			$known = $e instanceof MailException;
			if ( [] === $emails && ! $logged ) {
				$to = $atts['to'] ?? '';
				$this->log->start( $message_id, $type, $sender['email'], [ is_string( $to ) ? $to : '' ] );
			}
			$result = new SendResult(
				false,
				error_code: $known ? $e->error_code : 'message_invalid',
				detail: $known ? $e->getMessage() : 'The message could not be prepared for SendGrid.'
			);
			return $this->failed( $message_id, 0, $result, $atts );
		}

		/**
		 * Fires before a message is sent.
		 *
		 * @param array<int, string> $emails  Recipient addresses.
		 * @param string             $subject Subject.
		 */
		do_action( 'sparxstar_sendgrid/before_send', $emails, $message->subject );

		$note = 0 === $message->skipped ? '' : 'Sent without ' . $message->skipped . ' attachment(s) that could not be read.';
		return $this->attempt( $message_id, get_current_blog_id(), $json, 1, $atts, $note );
	}

	/**
	 * Send queued messages of the current network that are due.
	 *
	 * Each is sent in the context of the site it came from. Filters added by a
	 * plugin that is active on that site only are not loaded here.
	 *
	 * @return int Messages attempted.
	 */
	public function process_queue(): int {
		$this->queue->release_stale();
		$stop  = time() + 45;
		$count = 0;
		while ( time() < $stop ) {
			$item = $this->queue->claim();
			if ( null === $item ) {
				break;
			}
			$site = get_site( $item['blog_id'] );
			if ( null === $site || '1' === $site->deleted || '1' === $site->archived || '1' === $site->spam ) {
				$this->queue->give_up( (object) $item, 'site_unavailable', 'The site was deleted or turned off before the retry.' );
				continue;
			}
			$body = json_decode( $item['json'], true );
			$atts = [
				'to'          => array_column( $body['personalizations'][0]['to'] ?? [], 'email' ),
				'subject'     => $body['subject'] ?? '',
				'message'     => $body['content'][ array_key_last( $body['content'] ?? [ [] ] ) ]['value'] ?? '',
				'headers'     => [],
				'attachments' => [],
				'embeds'      => [],
			];
			++$count;
			switch_to_blog( $item['blog_id'] );
			try {
				$this->attempt( $item['message_id'], $item['blog_id'], $item['json'], $item['attempts'] + 1, $atts );
			} catch ( \Throwable ) {
				// The result is recorded before any hook runs, so only the callback failed.
				Diagnostics::record( 'error', 'hook_failed', 'callback_exception', $item['message_id'], [ 'blog_id' => $item['blog_id'] ] );
			} finally {
				restore_current_blog();
			}
		}
		return $count;
	}

	/**
	 * Make one attempt and record what happened.
	 *
	 * @param string               $message_id Message ID.
	 * @param int                  $blog_id    Subsite that sent it.
	 * @param string               $json       Request body.
	 * @param int                  $attempt    Number of this attempt.
	 * @param array<string, mixed> $atts       Arguments of wp_mail().
	 * @param string               $note       Note for the log on success.
	 */
	private function attempt( string $message_id, int $blog_id, string $json, int $attempt, array $atts, string $note = '' ): bool {
		$result = Transport::send( $json );

		if ( $result->accepted ) {
			$this->log->finish( $message_id, MailLog::ACCEPTED, $attempt, $result, $note );
			if ( 1 < $attempt ) {
				$this->queue->remove( $message_id );
			}
			self::announce( $result );
			// Core action: this runtime replaces the wp_mail() code that fires it.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			do_action( 'wp_mail_succeeded', self::mail_data( $atts ) );
			return true;
		}

		$queued = $result->retryable && ( 1 === $attempt
			? $this->queue->push( $message_id, $blog_id, $json, $result->retry_after )
			: $this->queue->reschedule( $message_id, $attempt, $result->retry_after ) );
		if ( $queued ) {
			$this->log->finish( $message_id, MailLog::RETRYING, $attempt, $result );
			Diagnostics::record(
				'warning',
				'mail_retry_scheduled',
				$result->error_code,
				$message_id,
				[
					'blog_id'   => $blog_id,
					'http_code' => $result->http_code,
					'attempts'  => $attempt,
				]
			);
			self::announce( $result );
			return true;
		}

		if ( 1 < $attempt ) {
			$this->queue->remove( $message_id );
		}
		return $this->failed( $message_id, $attempt, $result, $atts, $blog_id );
	}

	/**
	 * Announce the result of an attempt.
	 *
	 * @param SendResult $result Result.
	 */
	private static function announce( SendResult $result ): void {
		/**
		 * Fires after each attempt.
		 *
		 * @param int $http_code HTTP status, 0 when there was no response.
		 */
		do_action( 'sparxstar_sendgrid/after_send', $result->http_code );
	}

	/**
	 * Record a final failure and tell WordPress.
	 *
	 * @param string               $message_id Message ID.
	 * @param int                  $attempts   Attempts made.
	 * @param SendResult           $result     Last result.
	 * @param array<string, mixed> $atts       Arguments of wp_mail().
	 * @param int                  $blog_id    Subsite that sent it.
	 */
	private function failed( string $message_id, int $attempts, SendResult $result, array $atts, int $blog_id = 0 ): bool {
		$this->log->finish( $message_id, MailLog::FAILED, $attempts, $result );
		Diagnostics::record(
			'error',
			'mail_failed',
			$result->error_code,
			$message_id,
			[
				'blog_id'   => 0 !== $blog_id ? $blog_id : get_current_blog_id(),
				'http_code' => $result->http_code,
				'attempts'  => $attempts,
			]
		);
		if ( 0 < $attempts ) {
			self::announce( $result );
		}
		// Core action: this runtime replaces the wp_mail() code that fires it.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'wp_mail_failed', new \WP_Error( 'wp_mail_failed', $result->error_code . ': ' . $result->detail, self::mail_data( $atts ) ) );
		return false;
	}

	/**
	 * Data core passes to wp_mail_succeeded and wp_mail_failed.
	 *
	 * @param array<string, mixed> $atts Arguments of wp_mail().
	 * @return array<string, mixed>
	 */
	private static function mail_data( array $atts ): array {
		$to = $atts['to'] ?? [];
		return [
			'to'          => is_array( $to ) ? $to : explode( ',', (string) $to ),
			'subject'     => $atts['subject'] ?? '',
			'message'     => $atts['message'] ?? '',
			'headers'     => $atts['headers'] ?? [],
			'attachments' => $atts['attachments'] ?? [],
			'embeds'      => $atts['embeds'] ?? [],
		];
	}
}
