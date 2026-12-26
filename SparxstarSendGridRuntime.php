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
 * SendGrid mail runtime for WordPress multisite.
 *
 * @package Starisian\Sparxstar\SendGrid
 */

declare(strict_types=1);

namespace Starisian\Sparxstar\SendGrid;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wires the runtime into WordPress.
 */
final class SparxstarSendGridRuntime {

	/**
	 * Runtime version. Updated by release-please only.
	 */
	public const VERSION = '0.8.0'; // x-release-please-version.

	/**
	 * Single instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Get the single instance, creating it on first use.
	 */
	public static function sparx_sendgrid_get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Load dependencies and register hooks.
	 */
	private function __construct() {
		spl_autoload_register( [ self::class, 'autoload' ] );
		self::load_sdk();

		$log     = new MailLog();
		$queue   = new RetryQueue( $log );
		$mailer  = new Mailer( $log, $queue );
		$types   = new MailType();
		$webhook = new EventWebhook( $log );
		$admin   = new AdminPage( $log, $queue );

		add_action( 'init', [ Schema::class, 'maybe_install' ], 0 );
		$types->register();
		add_filter(
			'pre_wp_mail',
			static fn( mixed $result, array $atts ): mixed => null === $result
				? $mailer->send( $atts, $types->resolve( $atts ) )
				: $result,
			10,
			2
		);

		Schedule::register( $mailer, $log, $queue );
		add_action( 'rest_api_init', [ $webhook, 'register_route' ] );
		$admin->register();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			add_action(
				'cli_init',
				static function () use ( $log, $mailer ): void {
					\WP_CLI::add_command( 'sparxstar sendgrid', new Cli( $log, $mailer ) );
				}
			);
		}
	}

	/**
	 * Load this package's own classes. Works whether or not Composer is present.
	 *
	 * @param string $class_name Fully qualified class name.
	 */
	public static function autoload( string $class_name ): void {
		$prefix = __NAMESPACE__ . '\\';
		if ( str_starts_with( $class_name, $prefix ) ) {
			$file = __DIR__ . '/src/' . substr( $class_name, strlen( $prefix ) ) . '.php';
			if ( is_readable( $file ) ) {
				require_once $file;
			}
		}
	}

	/**
	 * Load the SendGrid SDK from the bundled or a shared Composer install.
	 */
	private static function load_sdk(): void {
		foreach ( [ __DIR__, rtrim( ABSPATH, '/' ), WP_CONTENT_DIR ] as $base ) {
			if ( class_exists( \SendGrid\Mail\Mail::class ) ) {
				return;
			}
			if ( is_readable( $base . '/vendor/autoload.php' ) ) {
				require_once $base . '/vendor/autoload.php';
			}
		}
	}
}
