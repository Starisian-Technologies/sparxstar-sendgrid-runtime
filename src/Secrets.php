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
 * Keys for the mail log and the retry queue.
 *
 * @package Starisian\Sparxstar\SendGrid
 */

declare(strict_types=1);

namespace Starisian\Sparxstar\SendGrid;

/**
 * Derives keys from the WordPress keys in wp-config.php.
 *
 * The core function wp_salt() is not used: when those keys are missing or placeholders it creates
 * replacements in the database, next to the data they would protect. Here a key
 * is either set properly in wp-config.php or there is none.
 */
final class Secrets {

	private const NAMES = [
		'AUTH_KEY',
		'SECURE_AUTH_KEY',
		'LOGGED_IN_KEY',
		'NONCE_KEY',
		'SECRET_KEY',
		'AUTH_SALT',
		'SECURE_AUTH_SALT',
		'LOGGED_IN_SALT',
		'NONCE_SALT',
		'SECRET_SALT',
	];

	/**
	 * Values from wp-config.php, read once.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $values = null;

	/**
	 * Key for recipient hashes in the mail log, or null when not configured.
	 */
	public static function log(): ?string {
		return self::derive( 'sparx-sendgrid-log', 'AUTH_KEY', 'AUTH_SALT' );
	}

	/**
	 * Key for messages in the retry queue, or null when not configured.
	 */
	public static function queue(): ?string {
		return self::derive( 'sparx-sendgrid-queue', 'SECURE_AUTH_KEY', 'SECURE_AUTH_SALT' );
	}

	/**
	 * Derive a 32-byte key for one purpose.
	 *
	 * @param string $purpose Label that keeps the keys apart.
	 * @param string $key     Name of the key constant.
	 * @param string $salt    Name of the salt constant.
	 */
	private static function derive( string $purpose, string $key, string $salt ): ?string {
		return self::usable( $key ) && self::usable( $salt )
			? hash_hmac( 'sha256', $purpose, self::values()[ $key ] . self::values()[ $salt ], true )
			: null;
	}

	/**
	 * Whether a constant holds a long, random-looking value that no other key repeats.
	 *
	 * @param string $name Constant.
	 */
	private static function usable( string $name ): bool {
		$value = self::values()[ $name ] ?? null;
		return is_string( $value )
			&& 32 <= strlen( $value )
			&& 12 <= count( array_unique( str_split( $value ) ) )
			&& 1 === count( array_keys( self::values(), $value, true ) );
	}

	/**
	 * Values of the constants that are defined.
	 *
	 * @return array<string, mixed>
	 */
	private static function values(): array {
		if ( null === self::$values ) {
			self::$values = [];
			foreach ( self::NAMES as $name ) {
				if ( defined( $name ) ) {
					self::$values[ $name ] = constant( $name );
				}
			}
		}
		return self::$values;
	}
}
