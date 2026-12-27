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
 * SparxStar SendGrid Runtime loader.
 *
 * Copy this file to wp-content/mu-plugins/. It loads the runtime from
 * wp-content/mu-plugins/sparxstar-sendgrid-runtime/.
 *
 * @package Starisian\Sparxstar\SendGrid
 *
 * @wordpress-muplugin
 * Plugin Name:       SparxStar SendGrid Runtime
 * Description:       Sends all WordPress multisite email through the SendGrid API and records every result.
 * x-release-please-start-version
 * Version:           0.9.0
 * x-release-please-end
 * Requires PHP:      8.3
 * Requires at least: 6.8
 * Author:            Starisian Technologies (Max Barrett) <support@starisian.com>
 * Author URI:        https://starisian.com
 * License:           Proprietary
 * Text Domain:       sparxstar-sendgrid-runtime
 * Update URI:        false
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

( static function (): void {
	$sparx_sendgrid_main = __DIR__ . '/sparxstar-sendgrid-runtime/SparxstarSendGridRuntime.php';
	$sparx_sendgrid_code = '';

	if ( PHP_VERSION_ID < 80300 ) {
		$sparx_sendgrid_code = 'php_version_unsupported';
	} elseif ( ! is_readable( $sparx_sendgrid_main ) ) {
		$sparx_sendgrid_code = 'runtime_files_missing';
	}

	if ( '' === $sparx_sendgrid_code ) {
		try {
			require_once $sparx_sendgrid_main;
			\Starisian\Sparxstar\SendGrid\SparxstarSendGridRuntime::sparx_sendgrid_get_instance();
			return;
		} catch ( \Throwable $sparx_sendgrid_error ) {
			$sparx_sendgrid_code = 'bootstrap_exception';
		}
	}

	// Emergency sink: the runtime and its diagnostics class are not available here.
	$sparx_sendgrid_report = static function ( string $event ) use ( $sparx_sendgrid_code ): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log(
			'{"service":"sparxstar-sendgrid-runtime","component":"loader","severity":"critical",' .
			'"event":"' . $event . '","outcome":"failure","code":"' . $sparx_sendgrid_code . '"}'
		);
	};
	$sparx_sendgrid_report( 'bootstrap_failed' );

	// Fail visibly: wp_mail() returns false instead of falling back to PHP mail.
	add_filter(
		'pre_wp_mail',
		static function () use ( $sparx_sendgrid_report ): bool {
			$sparx_sendgrid_report( 'mail_blocked' );
			return false;
		},
		PHP_INT_MAX
	);

	add_action(
		'network_admin_notices',
		static function () use ( $sparx_sendgrid_code ): void {
			if ( ! current_user_can( 'manage_network_options' ) ) {
				return;
			}
			$message = 'php_version_unsupported' === $sparx_sendgrid_code
				? __(
					'No email can be sent: SparxStar SendGrid Runtime needs PHP 8.3 or later.',
					'sparxstar-sendgrid-runtime'
				)
				: __(
					'No email can be sent: SparxStar SendGrid Runtime is incomplete or could not start. Reinstall it from its release ZIP.',
					'sparxstar-sendgrid-runtime'
				);
			echo '<div class="notice notice-error"><p>' . esc_html( $message ) . '</p></div>';
		}
	);
} )();
