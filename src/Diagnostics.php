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
 * Diagnostics.
 *
 * @package Starisian\Sparxstar\SendGrid
 */

declare(strict_types=1);

namespace Starisian\Sparxstar\SendGrid;

/**
 * Writes structured, sanitised records to the PHP error log.
 *
 * Works in production whatever WP_DEBUG is set to. Callers pass static codes
 * only: never addresses, subjects, bodies, keys or exception text.
 */
final class Diagnostics {

	private const CONTEXT_KEYS = [ 'blog_id', 'http_code', 'attempts', 'count' ];

	/**
	 * Record one event. Never throws.
	 *
	 * @param string             $severity    One of info, warning, error, critical.
	 * @param string             $event       Stable event name.
	 * @param string             $code        Stable reason code.
	 * @param string             $correlation Message ID in the mail log, if any.
	 * @param array<string, int> $context     Allowed numeric context.
	 */
	public static function record( string $severity, string $event, string $code, string $correlation = '', array $context = [] ): void {
		try {
			$record = [
				'schema'      => 'sparxstar-sendgrid-runtime/diagnostic@1',
				'event_id'    => wp_generate_uuid4(),
				'occurred_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'service'     => 'sparxstar-sendgrid-runtime',
				'component'   => 'mail',
				'release'     => SparxstarSendGridRuntime::VERSION,
				'environment' => wp_get_environment_type(),
				'severity'    => $severity,
				'event'       => $event,
				'category'    => 'mail_delivery',
				'outcome'     => 'info' === $severity ? 'success' : 'failure',
				'code'        => $code,
				'correlation' => $correlation,
				'context'     => (object) array_map( 'intval', array_intersect_key( $context, array_flip( self::CONTEXT_KEYS ) ) ),
			];
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Approved adapter: the native log is the sink.
			error_log( (string) wp_json_encode( $record ) );
			/**
			 * Fires for every diagnostic record so another sink can collect it.
			 *
			 * @param array<string, mixed> $record Sanitised record.
			 */
			do_action( 'sparxstar_sendgrid/diagnostic', $record );
		} catch ( \Throwable ) {
			return; // Reporting must never break sending.
		}
	}
}
