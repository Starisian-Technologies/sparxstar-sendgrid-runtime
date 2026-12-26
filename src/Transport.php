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
 * SendGrid transport.
 *
 * @package Starisian\Sparxstar\SendGrid
 */

declare(strict_types=1);

namespace Starisian\Sparxstar\SendGrid;

/**
 * Makes one API call and says whether a failure is worth retrying.
 */
final class Transport {

	/**
	 * Send a prepared request body once. Never throws.
	 *
	 * @param string $json Request body from MessageBuilder::build().
	 */
	public static function send( string $json ): SendResult {
		try {
			$key = Settings::api_key();
			if ( '' === $key ) {
				return new SendResult( false, error_code: 'api_key_missing', detail: 'SPARXSTAR_SENDGRID_API_KEY is not set.' );
			}
			if ( ! class_exists( \SendGrid::class ) ) {
				return new SendResult( false, error_code: 'sdk_missing', detail: 'The SendGrid SDK is not installed.' );
			}

			$options = [
				'curl' => [
					CURLOPT_CONNECTTIMEOUT => 5,
					CURLOPT_TIMEOUT        => 20,
				],
			];
			if ( class_exists( \Composer\CaBundle\CaBundle::class ) ) {
				$ca = \Composer\CaBundle\CaBundle::getSystemCaRootBundlePath();
				$options['curl'][ is_dir( $ca ) ? CURLOPT_CAPATH : CURLOPT_CAINFO ] = $ca;
			}
			/**
			 * Filters the SendGrid SDK client options, for example the regional "host".
			 *
			 * @param array<string, mixed> $options Options of the \SendGrid constructor.
			 */
			$options = (array) apply_filters( 'sparxstar_sendgrid/client_options', $options );
		} catch ( \Throwable ) {
			return new SendResult( false, error_code: 'configuration_error', detail: 'A filter or setting for SendGrid failed. Nothing was sent.' );
		}

		try {
			$body     = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
			$client   = new \SendGrid( $key, $options );
			$response = $client->client->mail()->send()->post( $body );
			return self::from_response(
				(int) $response->statusCode(),
				(array) $response->headers( true )
			);
		} catch ( \SendGrid\Exception\InvalidRequest $e ) {
			return self::from_curl_error( (int) $e->getCode(), $e->getMessage() );
		} catch ( \Throwable ) {
			return new SendResult( false, error_code: 'client_error', detail: 'The SendGrid client failed before sending.' );
		}
	}

	/**
	 * Interpret an HTTP response.
	 *
	 * @param int                  $status  HTTP status.
	 * @param array<string, mixed> $headers Response headers.
	 */
	public static function from_response( int $status, array $headers ): SendResult {
		$headers = array_change_key_case( $headers );
		if ( 202 === $status ) {
			return new SendResult( true, http_code: 202, sendgrid_id: substr( trim( (string) ( $headers['x-message-id'] ?? '' ) ), 0, 191 ) );
		}

		$code = match ( true ) {
			400 === $status => 'request_rejected',
			401 === $status => 'api_key_rejected',
			403 === $status => 'sender_or_permission_rejected',
			413 === $status => 'message_too_large',
			429 === $status => 'rate_limited',
			$status >= 500  => 'sendgrid_unavailable',
			default         => 'unexpected_response',
		};
		// The response text can quote the message, so it is not kept.
		$detail = match ( $code ) {
			'request_rejected'              => 'SendGrid refused the message as invalid.',
			'api_key_rejected'              => 'SendGrid did not accept the API key.',
			'sender_or_permission_rejected' => 'SendGrid refused the sender address or the API key permissions. Check both in SendGrid.',
			'message_too_large'             => 'The message is over the SendGrid size limit.',
			'rate_limited'                  => 'SendGrid asked this account to slow down.',
			'sendgrid_unavailable'          => 'SendGrid was temporarily unavailable.',
			default                         => 'SendGrid did not accept the message.',
		};
		$wait = 429 === $status ? max( 0, (int) ( $headers['x-ratelimit-reset'] ?? 0 ) - time() ) : 0;

		return new SendResult(
			false,
			in_array( $status, [ 408, 429, 500, 502, 503, 504 ], true ),
			$status,
			$code,
			$detail,
			retry_after: min( $wait, DAY_IN_SECONDS ) // The queue refuses a wait this long.
		);
	}

	/**
	 * Interpret a cURL failure.
	 *
	 * Only failures from before the message left this server are retried. After
	 * that SendGrid may already have it, and sending again could duplicate it.
	 *
	 * @param int    $errno   cURL error number.
	 * @param string $message cURL error text.
	 */
	public static function from_curl_error( int $errno, string $message ): SendResult {
		$before_send = in_array(
			$errno,
			[ CURLE_COULDNT_RESOLVE_PROXY, CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT, CURLE_SSL_CONNECT_ERROR ],
			true
		)
			|| (
				CURLE_OPERATION_TIMEDOUT === $errno && 1 === preg_match(
					'/connection timed? ?out|connect(ion)? timeout|resolving timed out/i',
					$message
				)
			);

		if ( $before_send ) {
			return new SendResult(
				false,
				true,
				error_code: 'connection_failed',
				detail: 'Could not connect to SendGrid (cURL error ' . $errno . ').'
			);
		}
		if ( in_array( $errno, [ CURLE_OPERATION_TIMEDOUT, CURLE_GOT_NOTHING, CURLE_SEND_ERROR, CURLE_RECV_ERROR ], true ) ) {
			return new SendResult(
				false,
				error_code: 'outcome_unknown',
				detail: 'The connection dropped before SendGrid replied. The email may have been sent (cURL error ' . $errno . ').'
			);
		}
		return new SendResult( false, error_code: 'connection_error', detail: 'Could not send to SendGrid (cURL error ' . $errno . ').' );
	}
}
