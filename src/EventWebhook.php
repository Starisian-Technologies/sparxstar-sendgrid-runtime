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
 */
final class EventWebhook {

	public const REST_NAMESPACE = 'sparxstar-sendgrid/v1';
	public const ROUTE          = '/events';
	public const LAST_EVENT     = 'sparx_sendgrid_last_event';
	public const TRACKED        = 'sparx_sendgrid_account_mail_tracked';
	private const MAX_BYTES     = 5 * 1024 * 1024;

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
		$ok = true;
		foreach ( $events as $event ) {
			$id    = is_array( $event ) ? ( $event[ MessageBuilder::MESSAGE_ID_ARG ] ?? null ) : null;
			$email = is_array( $event ) ? ( $event['email'] ?? null ) : null;
			if ( ! is_string( $id ) || ! wp_is_uuid( $id ) || ! is_string( $email ) ) {
				continue; // Not sent by this runtime.
			}
			$name   = $event['event'] ?? '';
			$status = match ( $name ) {
				'delivered' => MailLog::DELIVERED,
				'deferred'  => MailLog::DELAYED,
				'bounce'    => MailLog::BOUNCED,
				'dropped'   => MailLog::DROPPED,
				default     => null,
			};
			if ( null !== $status ) {
				$reason = $event['reason'] ?? $event['response'] ?? '';
				$detail = MailLog::DELIVERED !== $status && is_string( $reason ) ? MailLog::safe_detail( $reason ) : '';
				$ok     = $this->log->apply_event( $id, $email, $status, $detail ) && $ok;
			} elseif ( in_array( $name, [ 'click', 'open' ], true ) && $this->log->is_account_mail( $id ) ) {
				// SendGrid tracked a message that asked not to be tracked.
				update_site_option( self::TRACKED, time() );
				Diagnostics::record( 'error', 'account_mail_tracked', 'tracking_not_disabled', $id );
			}
		}
		if ( (int) get_site_option( self::LAST_EVENT ) < time() - 5 * MINUTE_IN_SECONDS ) {
			update_site_option( self::LAST_EVENT, time() );
		}
		return new \WP_REST_Response( null, $ok ? 204 : 500 ); // SendGrid retries on 500.
	}
}
