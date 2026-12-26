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
 * Test bootstrap: WordPress multisite, the runtime, and a mock SendGrid API.
 *
 * @package Starisian\Sparxstar\SendGrid
 */

declare(strict_types=1);

// phpcs:disable Generic, WordPress, WordPressVIPMinimum
$sparx_root = dirname( __DIR__ );
require $sparx_root . '/vendor/autoload.php';

$sparx_mock_dir = sys_get_temp_dir() . '/sparx-sendgrid-mock-' . getmypid();
mkdir( $sparx_mock_dir );
$sparx_socket = stream_socket_server( 'tcp://127.0.0.1:0' );
$sparx_port   = (int) substr( (string) strrchr( (string) stream_socket_get_name( $sparx_socket, false ), ':' ), 1 );
fclose( $sparx_socket );
$sparx_server = proc_open(
	[ PHP_BINARY, '-S', '127.0.0.1:' . $sparx_port, __DIR__ . '/mock-sendgrid.php' ],
	[ 1 => [ 'file', '/dev/null', 'w' ], 2 => [ 'file', '/dev/null', 'w' ] ],
	$sparx_pipes,
	null,
	[ 'MOCK_DIR' => $sparx_mock_dir ]
);
register_shutdown_function( static fn() => proc_terminate( $sparx_server ) );
for ( $i = 0; $i < 50 && ! @file_get_contents( "http://127.0.0.1:{$sparx_port}/ping" ); $i++ ) {
	usleep( 100000 );
}

define( 'SPARX_MOCK_DIR', $sparx_mock_dir );
define( 'SPARX_MOCK_URL', 'http://127.0.0.1:' . $sparx_port );
define( 'SPARXSTAR_SENDGRID_API_KEY', 'test-key' );

// A throwaway key pair stands in for SendGrid's signing key.
$sparx_key = openssl_pkey_new( [ 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1' ] );
openssl_pkey_export( $sparx_key, $sparx_private );
define( 'SPARX_TEST_PRIVATE_KEY', $sparx_private );
define(
	'SPARXSTAR_SENDGRID_WEBHOOK_PUBLIC_KEY',
	str_replace( [ '-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----', "\n" ], '', openssl_pkey_get_details( $sparx_key )['key'] )
);

define( 'WP_TESTS_CONFIG_FILE_PATH', __DIR__ . '/wp-tests-config.php' );
$sparx_wp = $sparx_root . '/vendor/wp-phpunit/wp-phpunit';
require $sparx_wp . '/includes/functions.php';
tests_add_filter(
	'muplugins_loaded',
	static function () use ( $sparx_root ): void {
		require $sparx_root . '/SparxstarSendGridRuntime.php';
		\Starisian\Sparxstar\SendGrid\SparxstarSendGridRuntime::sparx_sendgrid_get_instance();
	},
	0
);
require $sparx_wp . '/includes/bootstrap.php';
