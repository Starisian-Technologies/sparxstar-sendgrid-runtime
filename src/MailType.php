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
 * Mail classification.
 *
 * @package Starisian\Sparxstar\SendGrid
 */

declare(strict_types=1);

namespace Starisian\Sparxstar\SendGrid;

/**
 * Sorts mail into account, transactional and marketing.
 *
 * Account mail (password resets, activation, address changes) must arrive and
 * carries secret links, so it is never tracked and skips global unsubscribes.
 * Transactional is the default: never tracked, unsubscribes respected.
 * Marketing must be declared by the sending code and keeps the tracking
 * configured in the SendGrid account.
 */
final class MailType {

	public const HEADER        = 'X-Sparxstar-Mail-Type';
	public const ACCOUNT       = 'account';
	public const TRANSACTIONAL = 'transactional';
	public const MARKETING     = 'marketing';

	/**
	 * Core filters whose value is the whole message, including headers.
	 */
	private const MESSAGE_FILTERS = [
		'retrieve_password_notification_email',
		'password_change_email',
		'email_change_email',
		'wp_new_user_notification_email',
		'site_admin_email_change_email',
		'network_admin_email_change_email',
		'recovery_mode_email',
	];

	/**
	 * Core filters whose value is only the text of the message sent next.
	 */
	private const TEXT_FILTERS = [
		'new_user_email_content',
		'new_admin_email_content',
		'new_network_admin_email_content',
		'wpmu_signup_user_notification_email',
		'wpmu_signup_blog_notification_email',
		'update_welcome_email',
		'update_welcome_user_email',
	];

	/**
	 * Whether the next wp_mail() call is a core account message.
	 *
	 * @var bool
	 */
	private bool $next_is_account = false;

	/**
	 * Listen for the core filters that identify account mail.
	 */
	public function register(): void {
		foreach ( self::MESSAGE_FILTERS as $hook ) {
			add_filter( $hook, [ $this, 'mark_message' ], PHP_INT_MAX );
		}
		foreach ( self::TEXT_FILTERS as $hook ) {
			add_filter( $hook, [ $this, 'mark_next' ], PHP_INT_MAX );
		}
	}

	/**
	 * Add the account header to a core message.
	 *
	 * @param mixed $message Message array from core.
	 */
	public function mark_message( mixed $message ): mixed {
		if ( is_array( $message ) ) {
			$header  = self::HEADER . ': ' . self::ACCOUNT;
			$headers = $message['headers'] ?? '';
			if ( is_array( $headers ) ) {
				$headers[] = $header;
			} else {
				$headers = ltrim( rtrim( (string) $headers ) . "\n" . $header );
			}
			$message['headers'] = $headers;
		}
		return $message;
	}

	/**
	 * Remember that the next message is an account message.
	 *
	 * @param mixed $text Message text, returned unchanged.
	 */
	public function mark_next( mixed $text ): mixed {
		$this->next_is_account = true;
		return $text;
	}

	/**
	 * Decide the type of a wp_mail() call.
	 *
	 * @param array<string, mixed> $atts Arguments of wp_mail().
	 */
	public function resolve( array $atts ): string {
		$type                  = $this->next_is_account ? self::ACCOUNT : self::TRANSACTIONAL;
		$this->next_is_account = false;

		foreach ( MessageBuilder::header_lines( $atts['headers'] ?? '' ) as [ $name, $value ] ) {
			if ( 0 === strcasecmp( $name, self::HEADER ) ) {
				$type = strtolower( $value );
			}
		}

		try {
			/**
			 * Filters the mail type: account, transactional or marketing.
			 *
			 * @param string               $type Detected type.
			 * @param array<string, mixed> $atts Arguments of wp_mail().
			 */
			$type = apply_filters( 'sparxstar_sendgrid/mail_type', $type, $atts );
		} catch ( \Throwable ) {
			Diagnostics::record( 'error', 'hook_failed', 'mail_type_exception' ); // The detected type still applies.
		}

		return in_array( $type, [ self::ACCOUNT, self::MARKETING ], true ) ? $type : self::TRANSACTIONAL;
	}
}
