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
 * End-to-end tests on WordPress multisite against a mock SendGrid API.
 *
 * @package Starisian\Sparxstar\SendGrid
 */

declare(strict_types=1);

namespace Starisian\Sparxstar\SendGrid\Tests;

use Starisian\Sparxstar\SendGrid\EventWebhook;
use Starisian\Sparxstar\SendGrid\Mailer;
use Starisian\Sparxstar\SendGrid\MailLog;
use Starisian\Sparxstar\SendGrid\RetryQueue;
use Starisian\Sparxstar\SendGrid\Schema;
use Starisian\Sparxstar\SendGrid\Settings;
use Starisian\Sparxstar\SendGrid\Transport;

// phpcs:disable Squiz, Generic, WordPress, WordPressVIPMinimum

final class RuntimeTest extends \WP_UnitTestCase {

	private MailLog $log;
	private Mailer $mailer;
	/** @var array<int, string> */
	private array $fired = [];
	private string $records = '';

	public function set_up(): void {
		parent::set_up();
		foreach ( glob( SPARX_MOCK_DIR . '/*' ) as $file ) {
			unlink( $file );
		}
		$this->log    = new MailLog();
		$this->mailer = new Mailer( $this->log, new RetryQueue( $this->log ) );
		$this->fired  = [];
		$this->records = '';
		add_action( 'sparxstar_sendgrid/diagnostic', fn( array $r ) => $this->records .= json_encode( $r ) );
		add_filter( 'sparxstar_sendgrid/client_options', static fn( array $o ): array => [ 'host' => SPARX_MOCK_URL ] + $o );
		add_action( 'wp_mail_succeeded', fn() => $this->fired[] = 'succeeded' );
		add_action( 'wp_mail_failed', fn( $e ) => $this->fired[] = 'failed:' . $e->get_error_message() );
	}

	/** @param array<int, array<string, mixed>> $responses */
	private function respond( array ...$responses ): void {
		file_put_contents( SPARX_MOCK_DIR . '/responses.json', json_encode( $responses ) );
	}

	/** @return array<int, array<string, mixed>> */
	private function requests(): array {
		$file = SPARX_MOCK_DIR . '/requests.jsonl';
		return is_file( $file ) ? array_map( static fn( $l ) => json_decode( $l, true ), file( $file ) ) : [];
	}

	private function row( string $email ): ?\stdClass {
		return $this->log->find( [ 'email' => $email ], 1 )[0] ?? null;
	}

	private function make_due(): void {
		global $wpdb;
		$wpdb->query( 'UPDATE ' . Schema::queue_table() . " SET next_attempt_at = '2020-01-01 00:00:00'" );
	}

	private function queued(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(id) FROM ' . Schema::queue_table() );
	}

	/** @param array<int, array<string, mixed>> $events */
	private function webhook( array $events, bool $tamper = false, ?string $signature = null ): int {
		$body = (string) json_encode( $events );
		$time = (string) time();
		openssl_sign( $time . $body, $signed, SPARX_TEST_PRIVATE_KEY, OPENSSL_ALGO_SHA256 );
		$request = new \WP_REST_Request( 'POST', '/' . EventWebhook::REST_NAMESPACE . EventWebhook::ROUTE );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_header( 'X-Twilio-Email-Event-Webhook-Signature', $signature ?? base64_encode( $signed ) );
		$request->set_header( 'X-Twilio-Email-Event-Webhook-Timestamp', $time );
		$request->set_body( $tamper ? str_replace( 'delivered', 'bounce', $body ) : $body );
		return rest_do_request( $request )->get_status();
	}

	public function test_each_subsite_sends_from_its_own_admin_email(): void {
		$a = self::factory()->blog->create( [ 'domain' => 'one.test', 'title' => 'Ŋaama &amp; Co' ] );
		$b = self::factory()->blog->create( [ 'domain' => 'two.test', 'title' => 'Two' ] );
		foreach ( [ $a => 'owner@one.test', $b => 'owner@two.test' ] as $blog => $email ) {
			switch_to_blog( $blog );
			update_option( 'admin_email', $email );
			$this->assertTrue( wp_mail( "to{$blog}@example.com", 'Hi', 'Body', 'From: Evil <ceo@other.test>' ) );
			restore_current_blog();
		}
		[ $one, $two ] = array_column( $this->requests(), 'body' );
		$this->assertSame( [ 'name' => 'Ŋaama & Co', 'email' => 'owner@one.test' ], array_intersect_key( $one['from'], [ 'name' => 1, 'email' => 1 ] ) );
		$this->assertSame( 'owner@two.test', $two['from']['email'] );
		$this->assertSame( 'ceo@other.test', $two['reply_to']['email'] );
		$this->assertEquals( $b, $this->row( "to{$b}@example.com" )->blog_id );
		$this->assertSame( 'Bearer test-key', $this->requests()[0]['auth'] );
		$this->assertSame( '/v3/mail/send', $this->requests()[0]['uri'] );
	}

	public function test_success_is_logged_and_searchable_by_exact_address_only(): void {
		global $wpdb;
		$this->assertTrue( wp_mail( 'Jane.Doe@Example.com', 'Secret subject', 'Secret body' ) );
		$row = $this->row( ' jane.doe@example.com' );
		$this->assertSame( 'accepted', $row->status );
		$this->assertSame( '202', $row->http_code );
		$this->assertSame( 'mock-message-id', $row->sendgrid_id );
		$this->assertSame( 'J***@Example.com', $row->recipient_masked );
		$this->assertNull( $this->row( 'jane@example.com' ) );
		$dump = (string) json_encode( $wpdb->get_results( 'SELECT l.* FROM ' . Schema::log_table() . ' l' ) );
		$this->assertStringNotContainsStringIgnoringCase( 'jane.doe', $dump );
		$this->assertStringNotContainsString( 'Secret', $dump );
		$this->assertSame( [ 'succeeded' ], $this->fired );
	}

	public function test_rejection_is_logged_with_the_reason_and_not_retried(): void {
		$this->expectErrorLog();
		$this->respond( [ 'status' => 403, 'error' => 'The from address admin@example.org does not match a verified Sender Identity.' ] );
		$this->assertFalse( wp_mail( 'a@example.com', 'S', 'B' ) );
		$row = $this->row( 'a@example.com' );
		$this->assertSame( [ 'failed', '403', 'sender_or_permission_rejected' ], [ $row->status, $row->http_code, $row->error_code ] );
		$this->assertStringContainsString( '[address] does not match a verified Sender Identity', $row->detail );
		$this->assertSame( 0, $this->queued() );
		$this->assertStringStartsWith( 'failed:sender_or_permission_rejected', $this->fired[0] );
		$this->assertStringContainsString( '"code":"sender_or_permission_rejected"', $this->records );
		$this->assertStringNotContainsString( 'a@example.com', $this->records );
		$this->assertSame( 1, $this->log->recent_failures() );
	}

	public function test_temporary_failure_is_queued_encrypted_and_retried(): void {
		global $wpdb;
		$this->respond( [ 'status' => 503 ], [ 'status' => 429, 'reset' => time() + 600 ] );
		$this->assertTrue( wp_mail( 'r@example.com', 'Queued subject', 'Queued body' ) );
		$this->assertSame( 'retrying', $this->row( 'r@example.com' )->status );
		$this->assertSame( [], $this->fired );
		$payload = $wpdb->get_var( 'SELECT payload FROM ' . Schema::queue_table() );
		$this->assertStringNotContainsString( 'Queued', $payload );
		$this->assertStringNotContainsString( 'r@example.com', $payload );
		$this->assertSame( 0, $this->mailer->process_queue(), 'Not due yet.' );

		$this->make_due();
		$this->assertSame( 1, $this->mailer->process_queue() );
		$wait = strtotime( $wpdb->get_var( 'SELECT next_attempt_at FROM ' . Schema::queue_table() ) . ' UTC' ) - time();
		$this->assertGreaterThan( 500, $wait, 'Honours X-RateLimit-Reset.' );

		$this->make_due();
		$this->mailer->process_queue();
		$row = $this->row( 'r@example.com' );
		$this->assertSame( [ 'accepted', '3', '' ], [ $row->status, $row->attempts, $row->error_code ] );
		$this->assertSame( 0, $this->queued() );
		$this->assertSame( [ 'succeeded' ], $this->fired );
		$bodies = array_column( $this->requests(), 'body' );
		$this->assertEquals( $bodies[0], $bodies[2], 'The retry sends the same message.' );
	}

	public function test_retries_stop_after_five_attempts(): void {
		$this->respond( ...array_fill( 0, 9, [ 'status' => 500 ] ) );
		wp_mail( 'x@example.com', 'S', 'B' );
		for ( $i = 0; $i < 8; $i++ ) {
			$this->make_due();
			$this->mailer->process_queue();
		}
		$this->assertCount( 5, $this->requests() );
		$row = $this->row( 'x@example.com' );
		$this->assertSame( [ 'failed', '5', 'sendgrid_unavailable' ], [ $row->status, $row->attempts, $row->error_code ] );
		$this->assertSame( 0, $this->queued() );
		$this->assertCount( 1, $this->fired );
	}

	public function test_interrupted_retry_is_closed_and_never_sent_twice(): void {
		global $wpdb;
		$this->respond( [ 'status' => 503 ] );
		wp_mail( 'i@example.com', 'S', 'B' );
		$wpdb->query( 'UPDATE ' . Schema::queue_table() . " SET next_attempt_at = '2020-01-01', locked_at = '2020-01-01'" );
		$this->assertSame( 0, $this->mailer->process_queue() );
		$this->assertSame( 'outcome_unknown', $this->row( 'i@example.com' )->error_code );
		$this->assertCount( 1, $this->requests() );
	}

	public function test_connection_errors_retry_only_when_nothing_was_sent(): void {
		add_filter( 'sparxstar_sendgrid/client_options', static fn( array $o ): array => [ 'host' => 'http://127.0.0.1:1' ] + $o, 20 );
		$this->assertTrue( wp_mail( 'c@example.com', 'S', 'B' ) );
		$this->assertSame( [ 'retrying', 'connection_failed' ], [ $this->row( 'c@example.com' )->status, $this->row( 'c@example.com' )->error_code ] );

		remove_all_filters( 'sparxstar_sendgrid/client_options' );
		add_filter( 'sparxstar_sendgrid/client_options', static fn(): array => [ 'host' => SPARX_MOCK_URL, 'curl' => [ CURLOPT_TIMEOUT => 1 ] ] );
		$this->respond( [ 'status' => 202, 'sleep' => 2 ] );
		$this->assertFalse( wp_mail( 't@example.com', 'S', 'B' ) );
		$this->assertSame( [ 'failed', 'outcome_unknown' ], [ $this->row( 't@example.com' )->status, $this->row( 't@example.com' )->error_code ] );
		$this->assertTrue( Transport::from_curl_error( 28, 'Connection timed out after 5001 milliseconds' )->retryable );
		$this->assertFalse( Transport::from_curl_error( 28, 'Operation timed out after 20001 milliseconds with 0 bytes received' )->retryable );
	}

	public function test_password_reset_is_not_tracked_and_skips_unsubscribes(): void {
		$user = self::factory()->user->create_and_get( [ 'user_login' => 'resetme', 'user_email' => 'reset@example.com' ] );
		$this->assertTrue( retrieve_password( 'resetme' ) );
		$body = $this->requests()[0]['body'];
		$this->assertSame( 'reset@example.com', $body['personalizations'][0]['to'][0]['email'] );
		$this->assertFalse( $body['tracking_settings']['click_tracking']['enable'] );
		$this->assertFalse( $body['tracking_settings']['click_tracking']['enable_text'] );
		$this->assertFalse( $body['tracking_settings']['open_tracking']['enable'] );
		$this->assertFalse( $body['tracking_settings']['subscription_tracking']['enable'] );
		$this->assertFalse( $body['tracking_settings']['ganalytics']['enable'] );
		$this->assertTrue( $body['mail_settings']['bypass_unsubscribe_management']['enable'] );
		$this->assertSame( 'text/plain', $body['content'][0]['type'] );
		$this->assertStringContainsString( 'action=rp', $body['content'][0]['value'] );
		$this->assertArrayNotHasKey( 'headers', $body['personalizations'][0], 'The internal marker is not sent.' );
		$this->assertSame( 'account', $this->row( 'reset@example.com' )->mail_type );
		$this->assertNotNull( $user );
	}

	public function test_html_account_mail_marks_links_and_activation_mail_is_account_mail(): void {
		wp_mail( 'h@example.com', 'S', '<p><a href="https://example.org/?key=1">Reset</a></p>', [ 'Content-Type: text/html; charset=UTF-8', 'X-Sparxstar-Mail-Type: account' ] );
		wpmu_signup_user_notification( 'newbie', 'n@example.com', 'abc123' );
		wp_mail( 'after@example.com', 'S', 'B' );
		$content = $this->requests()[0]['body']['content'];
		$this->assertSame( 'Reset (https://example.org/?key=1)', $content[0]['value'] );
		$this->assertStringContainsString( '<a clicktracking="off" href="https://example.org/?key=1">', $content[1]['value'] );
		$this->assertSame( 'account', $this->row( 'n@example.com' )->mail_type );
		$this->assertSame( 'transactional', $this->row( 'after@example.com' )->mail_type );
	}

	public function test_ordinary_and_marketing_mail_settings(): void {
		wp_mail( 'o@example.com', 'S', 'B' );
		wp_mail( 'm@example.com', 'S', 'B', 'X-Sparxstar-Mail-Type: marketing' );
		[ $ordinary, $marketing ] = array_column( $this->requests(), 'body' );
		$this->assertFalse( $ordinary['tracking_settings']['click_tracking']['enable'] );
		$this->assertArrayNotHasKey( 'mail_settings', $ordinary );
		$this->assertArrayNotHasKey( 'tracking_settings', $marketing );
		$this->assertArrayNotHasKey( 'mail_settings', $marketing );
	}

	public function test_wp_mail_address_formats_headers_and_attachments(): void {
		$file = SPARX_MOCK_DIR . '/note.txt';
		file_put_contents( $file, 'hello' );
		$this->assertTrue(
			wp_mail(
				'Ann <a@example.com>, b@example.com, A@example.com, broken',
				'Kàŋ',
				'Body',
				"Cc: c@example.com, a@example.com\r\nBcc: Dee <d@example.com>\r\nReply-To: Help <help@example.com>\r\nX-Custom: yes\r\nSubject: nope",
				[ 'renamed.txt' => $file, '/no/such/file' ]
			)
		);
		$body = $this->requests()[0]['body'];
		$p    = $body['personalizations'][0];
		$this->assertSame( [ 'a@example.com', 'b@example.com' ], array_column( $p['to'], 'email' ) );
		$this->assertSame( 'Ann', $p['to'][0]['name'] );
		$this->assertSame( [ 'c@example.com' ], array_column( $p['cc'], 'email' ) );
		$this->assertSame( [ 'd@example.com' ], array_column( $p['bcc'], 'email' ) );
		$this->assertSame( 'help@example.com', $body['reply_to']['email'] );
		$this->assertSame( [ 'X-Custom' => 'yes' ], $p['headers'] );
		$this->assertSame( 'Kàŋ', $body['subject'] );
		$this->assertSame( 'renamed.txt', $body['attachments'][0]['filename'] );
		$this->assertSame( 'hello', base64_decode( $body['attachments'][0]['content'] ) );
		$this->assertStringContainsString( '1 attachment', $this->row( 'a@example.com' )->detail );
		$this->assertSame( 'failed', $this->row( 'broken' )->status );
	}

	public function test_unsendable_messages_fail_visibly_and_never_fall_back(): void {
		$this->assertFalse( wp_mail( 'e@example.com', 'S', '' ) );
		$this->assertFalse( wp_mail( 'not-an-address', 'S', 'B' ) );
		add_filter( 'sparxstar_sendgrid/api_key', '__return_empty_string' );
		$this->assertFalse( wp_mail( 'k@example.com', 'S', 'B' ) );
		$this->assertSame( 'message_empty', $this->row( 'e@example.com' )->error_code );
		$this->assertSame( 'recipient_invalid', $this->row( 'not-an-address' )->error_code );
		$this->assertSame( 'api_key_missing', $this->row( 'k@example.com' )->error_code );
		$this->assertSame( [], $this->requests() );
	}

	public function test_webhook_records_delivery_and_rejects_forgeries(): void {
		wp_mail( [ 'd1@example.com', 'd2@example.com' ], 'S', 'B' );
		$id    = $this->row( 'd1@example.com' )->message_id;
		$event = static fn( string $email, string $name, array $more = [] ): array => [ 'email' => $email, 'event' => $name, 'sparx_message_id' => $id ] + $more;

		$this->assertSame( 403, $this->webhook( [ $event( 'd1@example.com', 'delivered' ) ], true ) );
		$this->assertSame( 403, $this->webhook( [ $event( 'd1@example.com', 'delivered' ) ], false, 'bm9wZQ==' ) );
		$this->assertSame( 403, $this->webhook( [ $event( 'd1@example.com', 'delivered' ) ], false, '' ) );
		$this->assertSame( 'accepted', $this->row( 'd1@example.com' )->status );

		$this->assertSame( 204, $this->webhook( [ $event( 'd1@example.com', 'delivered' ), $event( 'd2@example.com', 'bounce', [ 'reason' => '550 unknown user d2@example.com' ] ), [ 'event' => 'delivered', 'email' => 'other@example.com' ] ] ) );
		$this->assertSame( 'delivered', $this->row( 'd1@example.com' )->status );
		$this->assertSame( [ 'bounced', '550 unknown user [address]' ], [ $this->row( 'd2@example.com' )->status, $this->row( 'd2@example.com' )->detail ] );

		$this->webhook( [ $event( 'd1@example.com', 'deferred' ), $event( 'd2@example.com', 'delivered' ) ] );
		$this->assertSame( 'delivered', $this->row( 'd1@example.com' )->status, 'Late events do not undo a final result.' );
		$this->assertSame( 'bounced', $this->row( 'd2@example.com' )->status );
	}

	public function test_signature_check_agrees_with_the_sendgrid_sdk(): void {
		if ( ! extension_loaded( 'gmp' ) ) {
			$this->markTestSkipped( 'The SDK verifier needs ext-gmp.' );
		}
		openssl_sign( '1600000000[{"event":"delivered"}]', $raw, SPARX_TEST_PRIVATE_KEY, OPENSSL_ALGO_SHA256 );
		$sdk = new \SendGrid\EventWebhook\EventWebhook();
		$key = $sdk->convertPublicKeyToECDSA( SPARXSTAR_SENDGRID_WEBHOOK_PUBLIC_KEY );
		foreach ( [ '[{"event":"delivered"}]' => true, '[{"event":"bounce"}]' => false ] as $body => $expected ) {
			$this->assertSame( $expected, $sdk->verifySignature( $key, $body, base64_encode( $raw ), '1600000000' ) );
			$this->assertSame( $expected, EventWebhook::verify( SPARXSTAR_SENDGRID_WEBHOOK_PUBLIC_KEY, base64_encode( $raw ), '1600000000', $body ) );
		}
	}

	public function test_tracked_account_mail_is_reported(): void {
		wp_mail( 'z@example.com', 'S', 'B', 'X-Sparxstar-Mail-Type: account' );
		$this->webhook( [ [ 'email' => 'z@example.com', 'event' => 'click', 'url' => 'https://example.org/?key=SECRET', 'sparx_message_id' => $this->row( 'z@example.com' )->message_id ] ] );
		$this->assertGreaterThan( 0, (int) get_site_option( EventWebhook::TRACKED ) );
		$this->assertStringContainsString( 'account_mail_tracked', $this->records );
		$this->assertStringNotContainsString( 'SECRET', $this->records );
	}

	public function test_log_is_pruned_after_thirty_days(): void {
		global $wpdb;
		wp_mail( 'old@example.com', 'S', 'B' );
		wp_mail( 'new@example.com', 'S', 'B' );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::log_table() . ' SET created_at = %s WHERE recipient_hash = %s', gmdate( 'Y-m-d H:i:s', time() - ( Settings::RETENTION_DAYS + 1 ) * DAY_IN_SECONDS ), MailLog::hash( 'old@example.com' ) ) );
		$this->log->prune();
		$this->assertNull( $this->row( 'old@example.com' ) );
		$this->assertNotNull( $this->row( 'new@example.com' ) );
	}

	public function test_mail_is_still_sent_when_the_log_table_is_missing(): void {
		global $wpdb;
		$real              = $wpdb->base_prefix;
		$wpdb->base_prefix = 'missing_';
		$sent              = wp_mail( 'n@example.com', 'S', 'B' );
		$wpdb->base_prefix = $real;
		$this->assertTrue( $sent );
		$this->assertCount( 1, $this->requests() );
		$this->assertStringContainsString( 'log_write_failed', $this->records );
	}
}
