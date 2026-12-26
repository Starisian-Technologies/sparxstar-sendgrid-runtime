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
 * Message building.
 *
 * @package Starisian\Sparxstar\SendGrid
 */

declare(strict_types=1);

namespace Starisian\Sparxstar\SendGrid;

use SendGrid\Mail\Attachment;
use SendGrid\Mail\Mail;

/**
 * Turns wp_mail() arguments into a SendGrid v3 Mail Send request.
 *
 * Parsing follows wp_mail() in wp-includes/pluggable.php. Limits follow
 * https://www.twilio.com/docs/sendgrid/api-reference/mail-send/limitations .
 */
final class MessageBuilder {

	public const MESSAGE_ID_ARG  = 'sparx_message_id';
	private const MAX_RECIPIENTS = 1000;
	private const MAX_BYTES      = 30 * 1024 * 1024;

	/**
	 * Headers SendGrid does not let callers set, plus ones handled elsewhere.
	 */
	private const RESERVED_HEADERS = [
		'x-sg-id',
		'x-sg-eid',
		'received',
		'dkim-signature',
		'content-type',
		'content-transfer-encoding',
		'to',
		'from',
		'subject',
		'reply-to',
		'cc',
		'bcc',
		'mime-version',
		'x-mailer',
		'x-sparxstar-mail-type',
	];

	/**
	 * Split headers into name and value pairs, as wp_mail() does.
	 *
	 * @param mixed $headers String or list of header lines.
	 * @return array<int, array{0: string, 1: string}>
	 */
	public static function header_lines( mixed $headers ): array {
		$lines = is_array( $headers ) ? $headers : explode( "\n", str_replace( "\r\n", "\n", is_string( $headers ) ? $headers : '' ) );
		$pairs = [];
		foreach ( $lines as $key => $line ) {
			if ( ! is_string( $line ) ) {
				continue;
			}
			if ( is_string( $key ) && ! self::is_complete( $key, $line ) ) {
				$line = $key . ': ' . $line;
			}
			if ( str_contains( $line, ':' ) ) {
				[ $name, $value ] = explode( ':', trim( $line ), 2 );
				$pairs[]          = [ trim( $name ), trim( str_replace( [ "\r", "\n" ], ' ', $value ) ) ];
			}
		}
		return $pairs;
	}

	/**
	 * Whether a line stored under a text key already includes its header name.
	 *
	 * Core ignores the keys, so plugins also use [ 'From' => 'From: a@example.com' ]
	 * and [ 'any label' => 'Cc: a@example.com' ].
	 *
	 * @param string $key  Array key.
	 * @param string $line Header line, or only the value.
	 */
	private static function is_complete( string $key, string $line ): bool {
		// A name, but not the start of a URL.
		if ( 1 !== preg_match( '~^\s*([A-Za-z0-9-]+)\s*:(?!//)~', $line, $match ) ) {
			return false;
		}
		return 0 === strcasecmp( $match[1], trim( $key ) )
			|| 1 !== preg_match( '/^(from|to|cc|bcc|reply-to|subject|content-type|mime-version|(x|list)-[a-z0-9-]+)$/i', trim( $key ) );
	}

	/**
	 * Parse wp_mail() arguments.
	 *
	 * @param array<string, mixed> $atts Arguments of wp_mail().
	 */
	public static function parse( array $atts ): Message {
		$lists   = [
			'to'  => self::address_list( $atts['to'] ?? [] ),
			'cc'  => [],
			'bcc' => [],
		];
		$reply   = [];
		$from    = [];
		$custom  = [];
		$type    = null;
		$charset = null;

		foreach ( self::header_lines( $atts['headers'] ?? '' ) as [ $name, $value ] ) {
			$key = strtolower( $name );
			switch ( $key ) {
				case 'cc':
				case 'bcc':
					$lists[ $key ] = array_merge( $lists[ $key ], self::address_list( $value ) );
					break;
				case 'reply-to':
					$reply = array_merge( $reply, self::address_list( $value ) );
					break;
				case 'from':
					$from = self::address_list( [ $value ] );
					break;
				case 'content-type':
					$parts = array_map( 'trim', explode( ';', $value ) );
					$type  = '' !== $parts[0] ? $parts[0] : $type;
					foreach ( $parts as $part ) {
						if ( 0 === stripos( $part, 'charset=' ) ) {
							$charset = trim( substr( $part, 8 ), " \"'" );
						}
					}
					break;
				default:
					if ( ! in_array( $key, self::RESERVED_HEADERS, true ) && 1 === preg_match( '/^[A-Za-z0-9-]+$/', $name ) ) {
						$custom[ $name ] = $value;
					}
			}
		}

		// These two filters are part of wp_mail(), which this runtime replaces.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$mime = strtolower( (string) apply_filters( 'wp_mail_content_type', $type ?? 'text/plain' ) );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$charset = (string) apply_filters( 'wp_mail_charset', $charset ?? get_bloginfo( 'charset' ) );

		$recipients = [];
		$invalid    = [];
		foreach ( $lists as $kind => $addresses ) {
			foreach ( $addresses as $address ) {
				$key = MailLog::normalise( $address['email'] );
				if ( ! is_email( $address['email'] ) ) {
					$invalid[] = $address['email'];
				} elseif ( ! array_key_exists( $key, $recipients ) ) {
					$recipients[ $key ] = $address + [ 'kind' => $kind ];
				}
			}
		}

		// The From header cannot be honoured, so replies still go to that address.
		if ( [] === $reply && [] !== $from && ! str_starts_with( strtolower( $from[0]['email'] ), 'wordpress@' ) ) {
			$reply = $from;
		}

		[ $files, $skipped ] = self::files( $atts['attachments'] ?? [], $atts['embeds'] ?? [] );

		return new Message(
			array_values( $recipients ),
			$invalid,
			array_values( array_filter( $reply, static fn( array $a ): bool => (bool) is_email( $a['email'] ) ) ),
			array_map( static fn( string $v ): string => self::utf8( $v, $charset ), $custom ),
			trim( self::utf8( self::text( $atts['subject'] ?? '' ), $charset ) ),
			self::utf8( self::text( $atts['message'] ?? '' ), $charset ),
			$mime,
			$files,
			$skipped
		);
	}

	/**
	 * Build the request body with the SendGrid SDK.
	 *
	 * @param Message                            $message    Parsed message.
	 * @param array{email: string, name: string} $sender     From identity.
	 * @param string                             $type       Mail type.
	 * @param string                             $message_id Log reference sent as a custom argument.
	 * @return string JSON request body.
	 * @throws MailException When the message breaks a SendGrid requirement.
	 */
	public static function build( Message $message, array $sender, string $type, string $message_id ): string {
		if ( '' === $sender['email'] ) {
			throw new MailException( 'sender_invalid', 'The subsite Administration Email Address is not a valid address.' );
		}
		if ( ! in_array( 'to', array_column( $message->recipients, 'kind' ), true ) ) {
			throw new MailException( 'recipient_invalid', 'There is no valid To address.' );
		}
		if ( count( $message->recipients ) > self::MAX_RECIPIENTS ) {
			throw new MailException( 'too_many_recipients', 'SendGrid allows at most 1,000 recipients per message.' );
		}
		if ( '' === trim( $message->body ) ) {
			throw new MailException( 'message_empty', 'The message has no content.' );
		}
		if ( ! in_array( $message->mime, [ 'text/plain', 'text/html' ], true ) ) {
			throw new MailException( 'content_type_unsupported', 'Only text/plain and text/html messages can be sent.' );
		}

		$mail = new Mail();
		$mail->setFrom( $sender['email'], self::name( $sender['name'] ) );
		$mail->setSubject( '' !== $message->subject ? $message->subject : __( '(no subject)', 'sparxstar-sendgrid-runtime' ) );
		foreach ( $message->recipients as $recipient ) {
			$name = self::name( $recipient['name'] );
			match ( $recipient['kind'] ) {
				'cc'    => $mail->addCc( $recipient['email'], $name ),
				'bcc'   => $mail->addBcc( $recipient['email'], $name ),
				default => $mail->addTo( $recipient['email'], $name ),
			};
		}
		if ( [] !== $message->reply_to ) {
			$mail->setReplyTo( $message->reply_to[0]['email'], self::name( $message->reply_to[0]['name'] ) );
		}
		foreach ( $message->headers as $name => $value ) {
			$mail->addHeader( (string) $name, $value );
		}
		$mail->addCustomArg( self::MESSAGE_ID_ARG, $message_id );

		if ( 'text/html' === $message->mime ) {
			$html = $message->body;
			if ( MailType::ACCOUNT === $type ) {
				// Second safeguard for secret links, alongside the tracking settings below.
				$html = (string) preg_replace( '/<a(?=\s)(?![^>]*\bclicktracking\s*=)/i', '<a clicktracking="off"', $html );
			}
			$plain = self::plain_text( $message->body );
			if ( '' !== $plain ) {
				$mail->addContent( 'text/plain', $plain );
			}
			$mail->addContent( 'text/html', $html );
		} else {
			$mail->addContent( 'text/plain', $message->body );
		}

		foreach ( $message->files as $file ) {
			$mail->addAttachment( new Attachment( $file['content'], $file['type'], $file['name'], $file['disposition'], $file['cid'] ?? null ) );
		}

		if ( MailType::MARKETING !== $type ) {
			$mail->setClickTracking( false, false );
			$mail->setOpenTracking( false );
			$mail->setSubscriptionTracking( false );
			$mail->setGanalytics( false );
		}
		if ( MailType::ACCOUNT === $type ) {
			$mail->enableBypassUnsubscribeManagement();
		}

		$json = wp_json_encode( $mail );
		if ( false === $json ) {
			throw new MailException( 'encoding_failed', 'The message could not be encoded.' );
		}
		if ( strlen( $json ) >= self::MAX_BYTES ) {
			throw new MailException( 'message_too_large', 'The message with attachments is over the SendGrid 30 MB limit.' );
		}
		return $json;
	}

	/**
	 * Parse addresses given as a list or a comma-separated string.
	 *
	 * @param mixed $value Addresses, each "a@b.c" or "Name <a@b.c>".
	 * @return array<int, array{email: string, name: string}>
	 */
	private static function address_list( mixed $value ): array {
		$list = [];
		foreach ( is_array( $value ) ? $value : explode( ',', is_string( $value ) ? $value : '' ) as $item ) {
			$item = is_string( $item ) ? trim( $item ) : '';
			if ( '' === $item ) {
				continue;
			}
			$name = '';
			if ( 1 === preg_match( '/(.*)<(.+)>/', $item, $matches ) ) {
				$name = trim( $matches[1], " \t\"" );
				$item = trim( $matches[2] );
			}
			$list[] = [
				'email' => $item,
				'name'  => $name,
			];
		}
		return $list;
	}

	/**
	 * Read and encode attachments and embedded images.
	 *
	 * @param mixed $attachments Attachment paths, optionally keyed by file name.
	 * @param mixed $embeds      Image paths keyed by Content-ID.
	 * @return array{0: array<int, array<string, string>>, 1: int} Files and the number skipped.
	 * @throws MailException When the files alone exceed the SendGrid limit.
	 */
	private static function files( mixed $attachments, mixed $embeds ): array {
		$files   = [];
		$skipped = 0;
		$bytes   = 0;
		foreach ( [
			'attachment' => $attachments,
			'inline'     => $embeds,
		] as $disposition => $paths ) {
			$paths = is_array( $paths ) ? $paths : explode( "\n", str_replace( "\r\n", "\n", (string) $paths ) );
			foreach ( $paths as $key => $path ) {
				if ( ! is_string( $path ) || '' === trim( $path ) ) {
					continue;
				}
				// Local files only: a stream wrapper here would fetch remote content.
				if ( wp_is_stream( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
					++$skipped;
					continue;
				}
				$bytes += (int) filesize( $path );
				if ( $bytes >= self::MAX_BYTES ) {
					throw new MailException( 'message_too_large', 'The message with attachments is over the SendGrid 30 MB limit.' );
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				$content = file_get_contents( $path );
				if ( false === $content || '' === $content ) {
					++$skipped;
					continue;
				}
				$mime = function_exists( 'mime_content_type' ) ? mime_content_type( $path ) : false;
				$file = [
					'content'     => base64_encode( $content ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
					'type'        => false !== $mime ? $mime : 'application/octet-stream',
					'name'        => 'attachment' === $disposition && is_string( $key ) && '' !== $key ? $key : basename( $path ),
					'disposition' => $disposition,
				];
				if ( 'inline' === $disposition ) {
					$file['cid'] = (string) $key;
				}
				$files[] = $file;
			}
		}
		return [ $files, $skipped ];
	}

	/**
	 * Plain-text version of an HTML body that keeps link addresses.
	 *
	 * @param string $html HTML body.
	 */
	private static function plain_text( string $html ): string {
		$text = (string) preg_replace_callback(
			'/<a\s[^>]*href\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)<\/a>/is',
			static function ( array $m ): string {
				$label = trim( wp_strip_all_tags( $m[3] ) );
				return '' === $label || $label === $m[2] ? $m[2] : $label . ' (' . $m[2] . ')';
			},
			$html
		);
		$text = (string) preg_replace( '/<(br|\/p|\/div|\/tr|\/h[1-6]|\/li)\b[^>]*>/i', "$0\n", $text );
		return trim( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Name for an address, or null when there is none.
	 *
	 * @param string $name Raw name.
	 */
	private static function name( string $name ): ?string {
		$name = trim( (string) preg_replace( '/[\r\n]+/', ' ', $name ) );
		return '' !== $name ? $name : null;
	}

	/**
	 * Cast scalar input to a string.
	 *
	 * @param mixed $value Input.
	 */
	private static function text( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Convert text to valid UTF-8 without changing any character's form.
	 *
	 * @param string $value   Text.
	 * @param string $charset Declared charset.
	 */
	private static function utf8( string $value, string $charset ): string {
		if ( '' !== $charset && 0 !== strcasecmp( $charset, 'UTF-8' ) && ! mb_check_encoding( $value, 'UTF-8' ) ) {
			try {
				$value = (string) mb_convert_encoding( $value, 'UTF-8', $charset );
			} catch ( \ValueError ) {
				return mb_scrub( $value, 'UTF-8' );
			}
		}
		return mb_scrub( $value, 'UTF-8' );
	}
}
