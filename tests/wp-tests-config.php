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
 * WordPress test configuration. Values come from the environment.
 *
 * @package Starisian\Sparxstar\SendGrid
 */

declare(strict_types=1);

$sparx_env = static fn( string $name, string $fallback ): string => false !== getenv( $name ) ? (string) getenv( $name ) : $fallback;

define( 'ABSPATH', rtrim( $sparx_env( 'WP_CORE_DIR', dirname( __DIR__ ) . '/build/wordpress' ), '/' ) . '/' );
define( 'DB_NAME', $sparx_env( 'WP_DB_NAME', 'wptest' ) );
define( 'DB_USER', $sparx_env( 'WP_DB_USER', 'wp' ) );
define( 'DB_PASSWORD', $sparx_env( 'WP_DB_PASSWORD', 'wp' ) );
define( 'DB_HOST', $sparx_env( 'WP_DB_HOST', '127.0.0.1' ) );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Test Network' );
define( 'WP_PHP_BINARY', PHP_BINARY );
define( 'WP_DEBUG', true );
foreach ( [ 'AUTH', 'SECURE_AUTH', 'LOGGED_IN', 'NONCE' ] as $sparx_name ) {
	// Fixed values for tests only.
	// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions
	define( $sparx_name . '_KEY', base64_encode( hash( 'sha384', $sparx_name . 'key', true ) ) );
	define( $sparx_name . '_SALT', base64_encode( hash( 'sha384', $sparx_name . 'salt', true ) ) );
	// phpcs:enable WordPress.PHP.DiscouragedPHPFunctions
}
// phpcs:ignore WordPress.WP.GlobalVariablesOverride, VariableAnalysis.CodeAnalysis.VariableAnalysis
$table_prefix = 'wptests_';
