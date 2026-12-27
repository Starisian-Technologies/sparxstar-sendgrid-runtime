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
 * Runtime settings.
 *
 * @package Starisian\Sparxstar\SendGrid
 */

declare(strict_types=1);

namespace Starisian\Sparxstar\SendGrid;

/**
 * Reads configuration. Credentials come from wp-config.php and are never stored.
 */
final class Settings {

	/**
	 * Days a log entry is kept.
	 */
	public const RETENTION_DAYS = 30;

	/**
	 * SendGrid API key, or an empty string when not configured.
	 */
	public static function api_key(): string {
		$key = defined( 'SPARXSTAR_SENDGRID_API_KEY' ) ? constant( 'SPARXSTAR_SENDGRID_API_KEY' ) : '';
		/**
		 * Filters the SendGrid API key, for example to read it from a vault.
		 *
		 * @param string $key API key.
		 */
		$key = apply_filters( 'sparxstar_sendgrid/api_key', $key );
		return is_string( $key ) ? trim( $key ) : '';
	}

	/**
	 * SendGrid Event Webhook verification key (public), or an empty string.
	 */
	public static function webhook_public_key(): string {
		$key = defined( 'SPARXSTAR_SENDGRID_WEBHOOK_PUBLIC_KEY' ) ? constant( 'SPARXSTAR_SENDGRID_WEBHOOK_PUBLIC_KEY' ) : '';
		return is_string( $key ) ? trim( $key ) : '';
	}
}
