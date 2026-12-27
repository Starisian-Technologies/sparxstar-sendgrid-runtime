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
	 * Core filters whose value is only the text of a message sent later.
	 *
	 * Each gives the position of the arguments that identify that message: the
	 * recipient (an address, a user ID, or an array with 'newemail') and the
	 * secret in its link (a key, or an array with 'hash'). The welcome messages
	 * have no such link: see WELCOME_SUBJECTS.
	 */
	private const TEXT_FILTERS = [
		'new_user_email_content'              => [ 1, 1 ],
		'new_admin_email_content'             => [ 1, 1 ],
		'new_network_admin_email_content'     => [ 1, 1 ],
		'wpmu_signup_user_notification_email' => [ 2, 3 ],
		'wpmu_signup_blog_notification_email' => [ 5, 6 ],
		'update_welcome_email'                => [ 2, null ],
		'update_welcome_user_email'           => [ 1, null ],
	];

	/**
	 * Core filters for the subject of the welcome messages. Core sends the message
	 * straight after them, so only the next message can be the welcome message.
	 */
	private const WELCOME_SUBJECTS = [ 'update_welcome_subject', 'update_welcome_user_subject' ];

	private const MAX_PENDING = 10;

	/**
	 * Account messages whose text was filtered, newest last. A message must have
	 * this recipient, and contain the secret or be the welcome message with exactly
	 * the hashed text.
	 *
	 * @var array<int, array{to: string, secret: string, hash: string}>
	 */
	private array $pending = [];

	/**
	 * Subject of the welcome message that core sends next.
	 *
	 * @var string|null
	 */
	private ?string $welcome_subject = null;

	/**
	 * Listen for the core filters that identify account mail.
	 */
	public function register(): void {
		foreach ( self::MESSAGE_FILTERS as $hook ) {
			add_filter( $hook, [ $this, 'mark_message' ], PHP_INT_MAX );
		}
		foreach ( self::TEXT_FILTERS as $hook => $positions ) {
			add_filter( $hook, fn( mixed ...$args ): mixed => $this->expect( $positions, $args ), PHP_INT_MAX, 8 );
		}
		foreach ( self::WELCOME_SUBJECTS as $hook ) {
			add_filter( $hook, [ $this, 'expect_welcome' ], PHP_INT_MAX );
		}
		// First, before a template changes the text.
		add_filter( 'wp_mail', [ $this, 'mark_expected' ], PHP_INT_MIN );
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
	 * Remember how to recognise the account message that this text is for.
	 *
	 * Other mail can be sent before it, for example from a subject filter.
	 *
	 * @param array{0: int, 1: int|null} $positions Entry of TEXT_FILTERS.
	 * @param array<int, mixed>          $args      Arguments of the filter.
	 * @return mixed The text, unchanged.
	 */
	private function expect( array $positions, array $args ): mixed {
		$to     = $args[ $positions[0] ] ?? null;
		$to     = is_array( $to ) ? ( $to['newemail'] ?? null ) : $to;
		$user   = is_numeric( $to ) ? get_userdata( (int) $to ) : false;
		$to     = $user ? $user->user_email : $to;
		$secret = null === $positions[1] ? null : ( $args[ $positions[1] ] ?? null );
		$secret = is_array( $secret ) ? ( $secret['hash'] ?? null ) : $secret;

		$expected = [
			'to'     => is_string( $to ) ? MailLog::normalise( $to ) : '',
			'secret' => is_string( $secret ) ? $secret : '',
			// Hashed, because this text can include a password.
			'hash'   => null === $positions[1] && is_string( $args[0] ) ? self::hash( self::complete( $args, $user ) ) : '',
		];
		if ( '' !== $expected['to'] && $expected['secret'] !== $expected['hash'] ) {
			$this->pending[] = $expected;
			$this->pending   = array_slice( $this->pending, -self::MAX_PENDING );
		}
		return $args[0];
	}

	/**
	 * Remember that core sends a welcome message next.
	 *
	 * @param mixed $subject Subject, returned unchanged.
	 */
	public function expect_welcome( mixed $subject ): mixed {
		$this->welcome_subject = is_string( $subject ) ? wp_specialchars_decode( $subject ) : null;
		return $subject;
	}

	/**
	 * Text of a welcome message as core will send it.
	 *
	 * The site welcome is complete when it is filtered. In the user welcome, core
	 * replaces the placeholders afterwards, in this order.
	 *
	 * @param array<int, mixed> $args Arguments of the filter: text, user ID, password, meta for a user welcome.
	 * @param \WP_User|false    $user Recipient.
	 */
	private static function complete( array $args, \WP_User|false $user ): string {
		if ( ! $user || 'update_welcome_user_email' !== current_filter() ) {
			return (string) $args[0];
		}
		return str_replace(
			'LOGINLINK',
			wp_login_url(),
			str_replace(
				'PASSWORD',
				(string) ( $args[2] ?? '' ),
				str_replace( 'USERNAME', $user->user_login, str_replace( 'SITE_NAME', get_network()->site_name ?? '', (string) $args[0] ) )
			)
		);
	}

	/**
	 * Hash of a message text.
	 *
	 * @param string $text Text.
	 */
	private static function hash( string $text ): string {
		return hash( 'sha256', $text );
	}

	/**
	 * Add the account header to a message that expect() is waiting for.
	 *
	 * @param mixed $atts Arguments of wp_mail().
	 */
	public function mark_expected( mixed $atts ): mixed {
		$subject               = $this->welcome_subject;
		$this->welcome_subject = null;

		$to   = is_array( $atts ) ? ( $atts['to'] ?? null ) : null;
		$text = is_array( $atts ) ? ( $atts['message'] ?? null ) : null;
		if ( ! is_string( $to ) || ! is_string( $text ) || null !== self::declared( $atts ) ) {
			return $atts;
		}
		$is_welcome = null !== $subject && ( $atts['subject'] ?? null ) === $subject;
		foreach ( $this->pending as $i => $expected ) {
			if ( MailLog::normalise( $to ) !== $expected['to'] ) {
				continue;
			}
			if ( '' !== $expected['secret'] && str_contains( $text, $expected['secret'] ) ) {
				return $this->mark_message( $atts );
			}
			if ( $is_welcome && self::hash( $text ) === $expected['hash'] ) {
				unset( $this->pending[ $i ] );
				return $this->mark_message( $atts );
			}
		}
		return $atts;
	}

	/**
	 * Type that a message declares in its headers.
	 *
	 * @param array<string, mixed> $atts Arguments of wp_mail().
	 */
	private static function declared( array $atts ): ?string {
		$type = null;
		foreach ( MessageBuilder::header_lines( $atts['headers'] ?? '' ) as [ $name, $value ] ) {
			if ( 0 === strcasecmp( $name, self::HEADER ) ) {
				$type = strtolower( $value );
			}
		}
		return $type;
	}

	/**
	 * Decide the type of a wp_mail() call.
	 *
	 * @param array<string, mixed> $atts Arguments of wp_mail().
	 */
	public function resolve( array $atts ): string {
		$type = self::declared( $atts ) ?? self::TRANSACTIONAL;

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
