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
 * Result of one send attempt.
 *
 * @package Starisian\Sparxstar\SendGrid
 */

declare(strict_types=1);

namespace Starisian\Sparxstar\SendGrid;

/**
 * What happened when a message was handed to SendGrid.
 */
final class SendResult {

	/**
	 * Create the result.
	 *
	 * @param bool   $accepted    SendGrid accepted the message (HTTP 202).
	 * @param bool   $retryable   Sending again is safe and may succeed.
	 * @param int    $http_code   HTTP status, 0 when there was no response.
	 * @param string $error_code  Stable error code, empty on success.
	 * @param string $detail      Safe explanation without addresses.
	 * @param string $sendgrid_id SendGrid's X-Message-Id.
	 * @param int    $retry_after Seconds SendGrid asked to wait.
	 */
	public function __construct(
		public readonly bool $accepted,
		public readonly bool $retryable = false,
		public readonly int $http_code = 0,
		public readonly string $error_code = '',
		public readonly string $detail = '',
		public readonly string $sendgrid_id = '',
		public readonly int $retry_after = 0,
	) {}
}
