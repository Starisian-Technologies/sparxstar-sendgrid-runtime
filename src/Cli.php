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
 * WP-CLI commands.
 *
 * @package Starisian\Sparxstar\SendGrid
 */

declare(strict_types=1);

namespace Starisian\Sparxstar\SendGrid;

/**
 * Test sending, search the mail log and run retries.
 */
final class Cli {

	/**
	 * Create the command.
	 *
	 * @param MailLog $log    Mail log.
	 * @param Mailer  $mailer Mailer.
	 */
	public function __construct( private readonly MailLog $log, private readonly Mailer $mailer ) {}

	/**
	 * Send a test email from the site given by --url.
	 *
	 * ## OPTIONS
	 *
	 * <email>
	 * : Address to send to.
	 *
	 * @param array<int, string> $args Arguments.
	 */
	public function test( array $args ): void {
		if ( ! is_email( $args[0] ?? '' ) ) {
			\WP_CLI::error( 'Enter a valid email address.' );
		}
		$sent = AdminPage::send_test( $args[0] );
		if ( null === Secrets::log() ) {
			$line = 'The log cannot be searched by address until the keys and salts in wp-config.php are replaced.';
			$sent ? \WP_CLI::success( 'The email was accepted. ' . $line ) : \WP_CLI::error( 'The email was not sent. ' . $line );
			return;
		}
		$rows = $this->log->find( [ 'email' => $args[0] ], 1 );
		if ( [] === $rows ) {
			\WP_CLI::error( 'The result was not logged. Check the PHP error log.' );
		}
		$line = trim( AdminPage::label( $rows[0]->status ) . '. ' . $rows[0]->detail );
		in_array( $rows[0]->status, [ MailLog::FAILED, MailLog::RETRYING ], true ) ? \WP_CLI::error( $line ) : \WP_CLI::success( $line );
	}

	/**
	 * Show logged emails, newest first. Times are UTC.
	 *
	 * ## OPTIONS
	 *
	 * [--email=<email>]
	 * : Exact recipient address.
	 *
	 * [--status=<status>]
	 * : sending, accepted, retrying, failed, delayed, delivered, bounced or dropped.
	 *
	 * [--limit=<limit>]
	 * : Rows to show.
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--format=<format>]
	 * : table, csv or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int, string>    $args  Arguments.
	 * @param array<string, string> $assoc Options.
	 */
	public function log( array $args, array $assoc ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( '' !== ( $assoc['email'] ?? '' ) && null === Secrets::log() ) {
			\WP_CLI::error( 'The log cannot be searched by address until the keys and salts in wp-config.php are replaced.' );
		}
		$rows = $this->log->find(
			[
				'email'  => $assoc['email'] ?? '',
				'status' => $assoc['status'] ?? '',
			],
			(int) ( $assoc['limit'] ?? 20 )
		);
		\WP_CLI\Utils\format_items(
			$assoc['format'] ?? 'table',
			$rows,
			[ 'created_at', 'blog_id', 'recipient_masked', 'status', 'attempts', 'http_code', 'error_code', 'detail' ]
		);
	}

	/**
	 * Send queued messages that are due for a retry.
	 *
	 * @subcommand process-queue
	 */
	public function process_queue(): void {
		\WP_CLI::success( $this->mailer->process_queue() . ' message(s) attempted.' );
	}
}
