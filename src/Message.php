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
 * Prepared message.
 *
 * @package Starisian\Sparxstar\SendGrid
 */

declare(strict_types=1);

namespace Starisian\Sparxstar\SendGrid;

/**
 * Recipients and content taken from a wp_mail() call.
 */
final class Message {

	/**
	 * Create the message.
	 *
	 * @param array<int, array{email: string, name: string, kind: string}> $recipients Valid, unique recipients.
	 * @param array<int, string>                                           $invalid    Addresses that are not valid.
	 * @param array<int, array{email: string, name: string}>               $reply_to   Reply-To addresses.
	 * @param array<string, string>                                        $headers    Custom headers.
	 * @param string                                                       $subject    Subject.
	 * @param string                                                       $body       Body as given.
	 * @param string                                                       $mime       MIME type of the body.
	 * @param array<int, array<string, string>>                            $files      Encoded attachments.
	 * @param int                                                          $skipped    Attachments that could not be read.
	 */
	public function __construct(
		public readonly array $recipients,
		public readonly array $invalid,
		public readonly array $reply_to,
		public readonly array $headers,
		public readonly string $subject,
		public readonly string $body,
		public readonly string $mime,
		public readonly array $files,
		public readonly int $skipped,
	) {}
}
