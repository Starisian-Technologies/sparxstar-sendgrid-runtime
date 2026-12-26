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
 * SendGrid Event Webhook.
 *
 * @package Starisian\Sparxstar\SendGrid
 */

declare(strict_types=1);

namespace Starisian\Sparxstar\SendGrid;

/**
 * Receives signed delivery events and updates the mail log.
 *
 * Signature scheme: ECDSA with SHA-256 over the timestamp and the raw body.
 * https://www.twilio.com/docs/sendgrid/for-developers/tracking-events/getting-started-event-webhook-security-features
 *
 * Replays: a signed request stays valid for ever, because SendGrid retries late
 * and signs once. Applying it again changes nothing. Statuses only move forward,
 * tracking is reported once per message, and the last report time comes from the event.
 *
 * Reports go to the network that sent the message, so one webhook can serve
 * every network of the installation.
 */
final class EventWebhook {

	public const REST_NAMESPACE = 'sparxstar-sendgrid/v1';
	public const ROUTE          = '/events';
	public const LAST_EVENT     = 'sparx_sendgrid_last_event';
	public const TRACKED        = 'sparx_sendgrid_account_mail_tracked';
	private const MAX_BYTES     = 5 * 1024 * 1024;

	/**
	 * Fixed explanations. The reason and response fields hold text written by the
	 * recipient's mail server, which can quote the message, so it is not kept.
	 * https://www.twilio.com/docs/sendgrid/for-developers/tracking-events/event
	 */
	private const BOUNCES = [
		'Invalid Address'     => 'The address does not exist.',
		'Mailbox Unavailable' => 'The mailbox is full, inactive or unavailable.',
		'Technical'           => 'The recipient server had a technical problem.',
		'Content'             => 'The recipient server refused the content.',
		'Reputation'          => 'The recipient server refused it because of the sender reputation.',
		'Frequency/Volume'    => 'The recipient server received too much mail from this sender.',
	];
	private const DROPS   = [
		'Bounced Address'        => 'This address bounced before, so SendGrid did not try.',
		'Unsubscribed Address'   => 'The recipient unsubscribed.',
		'Group Unsubscribe'      => 'The recipient unsubscribed from this group.',
		'Spam Reporting Address' => 'The recipient reported earlier mail as spam.',
		'Invalid'                => 'SendGrid does not send to this address or domain.',
		'Domain is not allowed'  => 'The SendGrid account does not allow this domain.',
		'Expired'                => 'SendGrid could not deliver it in time.',
	];

	/**
	 * Create the endpoint.
	 *
	 * @param MailLog $log Mail log.
	 */
	public function __construct( private readonly MailLog $log ) {}

	/**
	 * Address to enter in SendGrid.
	 */
	public static function url(): string {
		return get_rest_url( get_main_site_id(), self::REST_NAMESPACE . self::ROUTE );
	}

	/**
	 * Register the route on the main site.
	 */
	public function register_route(): void {
		if ( is_main_site() ) {
			register_rest_route(
				self::REST_NAMESPACE,
				self::ROUTE,
				[
					'methods'             => 'POST',
					'callback'            => [ $this, 'handle' ],
					'permission_callback' => [ $this, 'authorise' ],
				]
			);
		}
	}

	/**
	 * Accept only requests signed by SendGrid.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function authorise( \WP_REST_Request $request ): bool|\WP_Error {
		$key = Settings::webhook_public_key();
		if ( '' === $key ) {
			return new \WP_Error( 'sparxstar_sendgrid_webhook_off', 'Delivery reports are not configured.', [ 'status' => 503 ] );
		}
		$valid = strlen( $request->get_body() ) <= self::MAX_BYTES && self::verify(
			$key,
			(string) $request->get_header( 'X-Twilio-Email-Event-Webhook-Signature' ),
			(string) $request->get_header( 'X-Twilio-Email-Event-Webhook-Timestamp' ),
			$request->get_body()
		);
		return $valid ? true : new \WP_Error( 'sparxstar_sendgrid_bad_signature', 'The signature is not valid.', [ 'status' => 403 ] );
	}

	/**
	 * Verify a signature.
	 *
	 * @param string $key       Verification key from SendGrid (base64 or PEM).
	 * @param string $signature Base64 signature header.
	 * @param string $timestamp Timestamp header.
	 * @param string $body      Raw request body.
	 */
	public static function verify( string $key, string $signature, string $timestamp, string $body ): bool {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$raw = base64_decode( $signature, true );
		if ( false === $raw || '' === $raw || '' === $timestamp ) {
			return false;
		}
		if ( ! str_contains( $key, 'BEGIN PUBLIC KEY' ) ) {
			$key = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(
				(string) preg_replace( '/\s+/', '', $key ),
				64,
				"\n"
			) . "-----END PUBLIC KEY-----\n";
		}
		$public = openssl_pkey_get_public( $key );
		return false !== $public && 1 === openssl_verify( $timestamp . $body, $raw, $public, OPENSSL_ALGO_SHA256 );
	}

	/**
	 * Apply the events. Repeated events have no further effect.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function handle( \WP_REST_Request $request ): \WP_REST_Response {
		$events = json_decode( $request->get_body(), true );
		if ( ! is_array( $events ) ) {
			return new \WP_REST_Response( null, 400 );
		}
		$ok   = true;
		$last = [];
		foreach ( $events as $event ) {
			$id    = is_array( $event ) ? ( $event[ MessageBuilder::MESSAGE_ID_ARG ] ?? null ) : null;
			$email = is_array( $event ) ? ( $event['email'] ?? null ) : null;
			if ( ! is_string( $id ) || ! wp_is_uuid( $id ) || ! is_string( $email ) ) {
				$network          = get_current_network_id(); // Not sent by this runtime, for example a SendGrid test.
				$last[ $network ] = max( $last[ $network ] ?? 0, self::event_time( $event ) );
				continue;
			}
			$network = $this->log->network_of( $id );
			if ( null === $network ) {
				$ok = false;
				continue;
			}
			if ( 0 === $network ) {
				continue; // No longer in the log.
			}
			$last[ $network ] = max( $last[ $network ] ?? 0, self::event_time( $event ) );
			$name             = $event['event'] ?? '';
			$status           = match ( $name ) {
				'delivered' => MailLog::DELIVERED,
				'deferred'  => MailLog::DELAYED,
				'bounce'    => MailLog::BOUNCED,
				'dropped'   => MailLog::DROPPED,
				default     => null,
			};
			if ( null !== $status ) {
				$ok = $this->log->apply_event( $id, $email, $status, self::explain( $status, $event ) ) && $ok;
			} elseif ( in_array( $name, [ 'click', 'open' ], true ) && $this->log->mark_tracked( $id ) ) {
				// SendGrid tracked a message that asked not to be tracked.
				update_network_option( $network, self::TRACKED, time() );
				Diagnostics::record( 'error', 'account_mail_tracked', 'tracking_not_disabled', $id );
			}
		}
		foreach ( $last as $network => $time ) {
			if ( (int) get_network_option( $network, self::LAST_EVENT ) < $time ) {
				update_network_option( $network, self::LAST_EVENT, $time );
			}
		}
		return new \WP_REST_Response( null, $ok ? 204 : 500 ); // SendGrid retries on 500.
	}

	/**
	 * When an event happened, never in the future.
	 *
	 * @param mixed $event Event.
	 */
	private static function event_time( mixed $event ): int {
		$time = is_array( $event ) ? ( $event['timestamp'] ?? 0 ) : 0;
		return is_numeric( $time ) ? min( time(), (int) $time ) : 0;
	}

	/**
	 * Fixed explanation of an event.
	 *
	 * @param string               $status New status.
	 * @param array<string, mixed> $event  Event.
	 */
	private static function explain( string $status, array $event ): string {
		$class  = is_string( $event['bounce_classification'] ?? null ) ? $event['bounce_classification'] : '';
		$reason = is_string( $event['reason'] ?? null ) ? $event['reason'] : '';
		return match ( $status ) {
			MailLog::DELAYED => 'The recipient server asked SendGrid to try later.',
			MailLog::BOUNCED => self::BOUNCES[ $class ] ?? 'The recipient server refused it.',
			MailLog::DROPPED => self::DROPS[ $reason ] ?? 'SendGrid did not send it.',
			default          => '',
		};
	}
}
