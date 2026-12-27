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
 * Scheduled work.
 *
 * @package Starisian\Sparxstar\SendGrid
 */

declare(strict_types=1);

namespace Starisian\Sparxstar\SendGrid;

/**
 * Runs retries every minute and log pruning daily, on the main site of each network.
 */
final class Schedule {

	private const RETRY_HOOK = 'sparx_sendgrid_process_queue';
	private const PRUNE_HOOK = 'sparx_sendgrid_prune_log';

	/**
	 * Register the jobs.
	 *
	 * @param Mailer     $mailer Mailer.
	 * @param MailLog    $log    Mail log.
	 * @param RetryQueue $queue  Retry queue.
	 */
	public static function register( Mailer $mailer, MailLog $log, RetryQueue $queue ): void {
		add_filter(
			'cron_schedules', // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- Each run is one indexed query when idle.
			static function ( array $schedules ): array {
				$schedules['sparx_sendgrid_minute'] = [
					'interval' => MINUTE_IN_SECONDS,
					'display'  => 'Every minute (SparxStar SendGrid)',
				];
				return $schedules;
			}
		);
		add_action(
			self::RETRY_HOOK,
			static function () use ( $mailer ): void {
				$mailer->process_queue();
			} 
		);
		add_action( self::PRUNE_HOOK, [ $log, 'prune' ] );
		add_action( self::PRUNE_HOOK, [ $queue, 'prune' ] );
		add_action(
			'init',
			static function (): void {
				if ( ! is_main_site() ) {
					return;
				}
				if ( false === wp_next_scheduled( self::RETRY_HOOK ) ) {
					wp_schedule_event( time(), 'sparx_sendgrid_minute', self::RETRY_HOOK );
				}
				if ( false === wp_next_scheduled( self::PRUNE_HOOK ) ) {
					wp_schedule_event( time(), 'daily', self::PRUNE_HOOK );
				}
			}
		);
	}
}
