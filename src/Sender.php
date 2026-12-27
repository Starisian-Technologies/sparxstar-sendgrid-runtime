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
 * Sender identity.
 *
 * @package Starisian\Sparxstar\SendGrid
 */

declare(strict_types=1);

namespace Starisian\Sparxstar\SendGrid;

/**
 * Resolves the From identity of the current subsite.
 *
 * The address is the subsite's Administration Email Address and the name is
 * its Site Title. Code that calls wp_mail() cannot choose a different From.
 */
final class Sender {

	/**
	 * Sender for the current subsite.
	 *
	 * @return array{email: string, name: string} Email is empty when not valid.
	 */
	public static function current(): array {
		/**
		 * Filters the From address of the current subsite.
		 *
		 * @param string $email The subsite's Administration Email Address.
		 */
		$email = apply_filters( 'sparxstar_sendgrid/from_email', (string) get_option( 'admin_email' ) );
		/**
		 * Filters the From name of the current subsite.
		 *
		 * @param string $name The subsite's Site Title.
		 */
		$name = apply_filters( 'sparxstar_sendgrid/from_name', (string) get_option( 'blogname' ) );

		return [
			'email' => is_string( $email ) && is_email( $email ) ? $email : '',
			'name'  => is_string( $name ) ? wp_specialchars_decode( $name, ENT_QUOTES ) : '',
		];
	}

	/**
	 * Whether an address is on the current subsite's domain or a parent of it.
	 *
	 * @param string $email Address to check.
	 */
	public static function matches_site_domain( string $email ): bool {
		$domain = strtolower( substr( (string) strrchr( $email, '@' ), 1 ) );
		$host   = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		return str_contains( $domain, '.' ) && ( $host === $domain || str_ends_with( $host, '.' . $domain ) );
	}
}
