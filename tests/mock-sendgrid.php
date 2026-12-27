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
 * Stand-in for the SendGrid API, served by PHP's built-in web server.
 *
 * Saves each request and answers with the next queued status (202 by default).
 *
 * @package Starisian\Sparxstar\SendGrid
 */

declare(strict_types=1);

// phpcs:disable WordPress, WordPressVIPMinimum
$dir = (string) getenv( 'MOCK_DIR' );
if ( '/ping' === $_SERVER['REQUEST_URI'] ) {
	echo 'ok';
	return;
}
file_put_contents(
	$dir . '/requests.jsonl',
	json_encode(
		[
			'uri'  => $_SERVER['REQUEST_URI'],
			'auth' => $_SERVER['HTTP_AUTHORIZATION'] ?? '',
			'body' => json_decode( (string) file_get_contents( 'php://input' ), true ),
		]
	) . "\n",
	FILE_APPEND
);
$queue = is_file( $dir . '/responses.json' ) ? (array) json_decode( (string) file_get_contents( $dir . '/responses.json' ), true ) : [];
$next  = array_shift( $queue ) ?? [ 'status' => 202 ];
file_put_contents( $dir . '/responses.json', json_encode( $queue ) );
if ( isset( $next['sleep'] ) ) {
	sleep( $next['sleep'] );
}
http_response_code( $next['status'] );
header( 'X-Message-Id: mock-message-id' );
if ( isset( $next['reset'] ) ) {
	header( 'X-RateLimit-Reset: ' . $next['reset'] );
}
echo isset( $next['error'] ) ? json_encode( [ 'errors' => [ [ 'message' => $next['error'] ] ] ] ) : '';
