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

use Starisian\Sparxstar\SendGrid\AdminPage;
use Starisian\Sparxstar\SendGrid\EventWebhook;
use Starisian\Sparxstar\SendGrid\Mailer;
use Starisian\Sparxstar\SendGrid\MailLog;
use Starisian\Sparxstar\SendGrid\MailType;
use Starisian\Sparxstar\SendGrid\MessageBuilder;
use Starisian\Sparxstar\SendGrid\RetryQueue;
use Starisian\Sparxstar\SendGrid\Schema;
use Starisian\Sparxstar\SendGrid\Secrets;
use Starisian\Sparxstar\SendGrid\SendResult;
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

	/** @param array<string, mixed> $args */
	private function site( array $args ): int {
		$site = self::factory()->blog->create( $args );
		update_blog_option( $site, 'admin_email', 'owner@' . $args['domain'] );
		return $site;
	}

	private function assertNoLeak( string ...$secrets ): void {
		global $wpdb;
		$all = json_encode( $wpdb->get_results( 'SELECT l.* FROM ' . Schema::log_table() . ' l' ) ) . $this->records . implode( '', $this->fired );
		foreach ( $secrets as $secret ) {
			$this->assertStringNotContainsString( $secret, $all );
		}
	}

	/** @param array<string, mixed>|null $values */
	private function set_keys( ?array $values ): void {
		( new \ReflectionProperty( Secrets::class, 'values' ) )->setValue( null, $values );
	}

	public function tear_down(): void {
		if ( class_exists( Secrets::class ) ) {
			$this->set_keys( null );
		}
		parent::tear_down();
	}

	/** Rewrite the first query that matches, as if something happened at that moment. */
	private function on_query( string $pattern, callable $do ): void {
		$done = false;
		add_filter(
			'query',
			static function ( string $sql ) use ( $pattern, $do, &$done ): string {
				if ( $done || ! preg_match( $pattern, $sql ) ) {
					return $sql;
				}
				$done = true;
				return $do( $sql ) ?? $sql;
			}
		);
	}

	/** Load a copy of the loader next to the given runtime file, or none. */
	private function load( ?string $runtime, string $from = '', string $to = '' ): void {
		$dir = SPARX_MOCK_DIR . '-loader-' . uniqid();
		mkdir( $dir . '/sparxstar-sendgrid-runtime', 0777, true );
		$loader = file_get_contents( dirname( __DIR__ ) . '/sparxstar-sendgrid-runtime-loader.php' );
		file_put_contents( $dir . '/loader.php', str_replace( $from, $to, $loader ) );
		if ( null !== $runtime ) {
			file_put_contents( $dir . '/sparxstar-sendgrid-runtime/SparxstarSendGridRuntime.php', $runtime );
		}
		require $dir . '/loader.php';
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
		$this->assertStringNotContainsString( (string) get_option( 'admin_email' ), $dump );
		$this->assertSame( MailLog::mask( (string) get_option( 'admin_email' ) ), $row->sender_masked );
		$this->assertStringNotContainsString( 'Secret', $dump );
		$this->assertSame( [ 'succeeded' ], $this->fired );
	}

	public function test_rejection_is_logged_with_the_reason_and_not_retried(): void {
		$this->expectErrorLog();
		$this->respond( [ 'status' => 403, 'error' => 'The from address admin@example.org does not match. SUBJECT-SENTINEL tok_8f3kd9' ] );
		$this->assertFalse( wp_mail( 'a@example.com', 'S', 'B' ) );
		$row = $this->row( 'a@example.com' );
		$this->assertSame( [ 'failed', '403', 'sender_or_permission_rejected' ], [ $row->status, $row->http_code, $row->error_code ] );
		$this->assertStringContainsString( 'refused the sender address', $row->detail );
		$this->assertNoLeak( 'admin@example.org', 'SUBJECT-SENTINEL', 'tok_8f3kd9' );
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

		$this->assertSame( 204, $this->webhook( [ $event( 'd1@example.com', 'delivered' ), $event( 'd2@example.com', 'bounce', [ 'reason' => '550 no d2@example.com BODY-SENTINEL tok_77', 'bounce_classification' => 'Invalid Address' ] ), [ 'event' => 'delivered', 'email' => 'other@example.com' ] ] ) );
		$this->assertSame( 'delivered', $this->row( 'd1@example.com' )->status );
		$this->assertSame( [ 'bounced', 'The address does not exist.' ], [ $this->row( 'd2@example.com' )->status, $this->row( 'd2@example.com' )->detail ] );

		$this->assertNoLeak( 'd2@example.com', 'BODY-SENTINEL', 'tok_77' );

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
		$this->assertTrue( $this->log->recently_tracked() );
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

	public function test_a_stale_reader_cannot_claim_a_rescheduled_message(): void {
		global $wpdb;
		$this->respond( [ 'status' => 503 ] );
		wp_mail( 'race@example.com', 'S', 'B' );
		$this->make_due();
		// Another worker claims, fails and reschedules between this worker's read and lock.
		$this->on_query(
			'/^\s*UPDATE.*SET locked_at/s',
			static function () use ( $wpdb ): void {
				$wpdb->query( 'UPDATE ' . Schema::queue_table() . " SET attempts = 2, next_attempt_at = '2099-01-01 00:00:00'" );
			}
		);
		$this->assertSame( 0, $this->mailer->process_queue() );
		$this->assertCount( 1, $this->requests() );
		$row = $wpdb->get_row( 'SELECT attempts, locked_at FROM ' . Schema::queue_table() );
		$this->assertSame( [ '2', null ], [ $row->attempts, $row->locked_at ] );
	}

	public function test_a_stale_sweep_cannot_close_a_rescheduled_message(): void {
		global $wpdb;
		$this->respond( [ 'status' => 503 ] );
		wp_mail( 'sweep@example.com', 'S', 'B' );
		$wpdb->query( 'UPDATE ' . Schema::queue_table() . " SET locked_at = '2020-01-01 00:00:00'" );
		$this->on_query(
			'/^\s*(UPDATE|DELETE)/',
			static function () use ( $wpdb ): void {
				$wpdb->query( 'UPDATE ' . Schema::queue_table() . " SET attempts = 2, next_attempt_at = '2099-01-01 00:00:00', locked_at = NULL" );
			}
		);
		$this->mailer->process_queue();
		$this->assertSame( 1, $this->queued() );
		$this->assertSame( 'retrying', $this->row( 'sweep@example.com' )->status );
	}

	public function test_a_retry_runs_as_the_site_that_sent_it(): void {
		$site = $this->site( [ 'domain' => 'retry.test' ] );
		$main = get_current_blog_id();
		add_filter( 'sparxstar_sendgrid/api_key', static fn(): string => 'key-' . get_current_blog_id() );
		$seen = [];
		add_action(
            'wp_mail_succeeded',
            static function () use ( &$seen ): void {
			$seen[] = get_current_blog_id();
			throw new \RuntimeException( 'broken plugin' );
            } 
        );
		$this->respond( [ 'status' => 503 ], [ 'status' => 503 ] );
		foreach ( [ 'one@example.com', 'two@example.com' ] as $email ) {
			switch_to_blog( $site );
			wp_mail( $email, 'S', 'B' );
			restore_current_blog();
		}
		$this->make_due();
		$this->assertSame( 2, $this->mailer->process_queue(), 'A broken callback does not stop the queue.' );
		$this->assertSame( array_fill( 0, 4, 'Bearer key-' . $site ), array_column( $this->requests(), 'auth' ) );
		$this->assertSame( [ $site, $site ], $seen );
		$this->assertSame( $main, get_current_blog_id() );
		$this->assertFalse( ms_is_switched() );
		$this->assertSame( 'accepted', $this->row( 'two@example.com' )->status );
		$this->assertSame( 0, $this->queued() );
		$this->assertStringContainsString( 'hook_failed', $this->records );
	}

	public function test_a_retry_for_a_deleted_site_is_closed(): void {
		$site = $this->site( [ 'domain' => 'gone.test' ] );
		$this->respond( [ 'status' => 503 ] );
		switch_to_blog( $site );
		wp_mail( 'gone@example.com', 'S', 'B' );
		restore_current_blog();
		wp_delete_site( $site );
		$this->make_due();
		$this->assertSame( 0, $this->mailer->process_queue() );
		$this->assertSame( [ 'failed', 'site_unavailable' ], [ $this->row( 'gone@example.com' )->status, $this->row( 'gone@example.com' )->error_code ] );
		$this->assertSame( 0, $this->queued() );
		$this->assertCount( 1, $this->requests() );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'broken_installs' )]
	public function test_a_broken_install_blocks_mail_instead_of_using_php_mail( string $code, ?string $runtime, string $from = '', string $to = '' ): void {
		$this->expectErrorLog();
		remove_all_filters( 'pre_wp_mail' );
		$reached = false;
		add_action(
            'phpmailer_init',
            static function () use ( &$reached ): void {
			$reached = true;
            } 
        );
		$file = SPARX_MOCK_DIR . '/error.log';
		$old  = ini_set( 'error_log', $file );
		$this->load( $runtime, $from, $to );
		$sent = wp_mail( 'blocked@example.com', 'SUBJECT-SENTINEL', 'B' );
		ini_set( 'error_log', (string) $old );
		error_log( 'checked' );
		$this->assertFalse( $sent );
		$this->assertFalse( $reached );
		$log = (string) file_get_contents( $file );
		$this->assertStringContainsString( '"event":"mail_blocked","outcome":"failure","code":"' . $code . '"', $log );
		$this->assertStringNotContainsString( 'blocked@example.com', $log );
		$this->assertStringNotContainsString( 'SENTINEL', $log );
	}

	/** @return array<string, array<int, string|null>> */
	public static function broken_installs(): array {
		return [
			'missing files'   => [ 'runtime_files_missing', null ],
			'old PHP'         => [ 'php_version_unsupported', '<?php', 'PHP_VERSION_ID < 80300', 'PHP_VERSION_ID < 990000' ],
			'startup failure' => [ 'bootstrap_exception', '<?php throw new RuntimeException( "x" );' ],
		];
	}

	public function test_networks_are_kept_apart(): void {
		global $wpdb, $current_site;
		$first  = get_current_network_id();
		$second = self::factory()->network->create( [ 'domain' => 'second.test', 'path' => '/' ] );
		$site   = $this->site( [ 'domain' => 'second.test', 'path' => '/', 'site_id' => $second ] );
		$this->respond( [ 'status' => 503 ], [ 'status' => 401 ] );
		switch_to_blog( $site );
		wp_mail( 'queued@second.test', 'S', 'B' );
		wp_mail( 'failed@second.test', 'S', 'B' );
		restore_current_blog();
		$this->make_due();

		$this->assertSame( [], $this->log->find( [] ) );
		$this->assertSame( [], $this->log->find( [ 'blog_id' => $site ] ) );
		$this->assertSame( 0, $this->log->recent_failures() );
		$this->assertSame( 0, ( new RetryQueue( $this->log ) )->overdue() );
		$this->assertSame( 0, $this->mailer->process_queue() );

		wp_set_current_user( self::factory()->user->create() );
		grant_super_admin( get_current_user_id() );
		$_POST    = [ 'sparx_action' => 'test', 'sparx_test_email' => 'x@example.com', 'sparx_test_blog' => (string) $site ];
		$_REQUEST = [ '_wpnonce' => wp_create_nonce( 'sparx_sendgrid' ) ];
		ob_start();
		( new AdminPage( $this->log, new RetryQueue( $this->log ) ) )->render();
		$page  = (string) ob_get_clean();
		$_POST = $_REQUEST = [];
		$this->assertStringContainsString( 'choose a site', $page );
		$this->assertStringNotContainsString( 'second.test', $page );
		$this->assertCount( 2, $this->requests(), 'No test email was sent for the other network.' );

		$old          = $current_site;
		$current_site = get_network( $second );
		try {
			$this->assertCount( 2, $this->log->find( [] ) );
			$this->assertSame( 1, $this->log->recent_failures() );
			$this->assertSame( 1, ( new RetryQueue( $this->log ) )->overdue() );
			$this->assertSame( 1, $this->mailer->process_queue() );
			$id = $this->row( 'queued@second.test' )->message_id;
		} finally {
			$current_site = $old;
		}

		// A report received by the first network is recorded on the network that sent the message.
		$this->webhook( [ [ 'email' => 'queued@second.test', 'event' => 'delivered', 'timestamp' => 1000, 'sparx_message_id' => $id ] ] );
		$this->assertSame( 1000, (int) get_network_option( $second, EventWebhook::LAST_EVENT ) );
		$this->assertSame( 0, (int) get_network_option( $first, EventWebhook::LAST_EVENT ) );
		$this->assertSame( 'delivered', $wpdb->get_var( 'SELECT status FROM ' . Schema::log_table() . " WHERE message_id = '$id'" ) );

		$wpdb->query( 'UPDATE ' . Schema::log_table() . " SET created_at = '2020-01-01'" );
		$this->log->prune();
		$count = 'SELECT COUNT(id) FROM ' . Schema::log_table();
		$this->assertSame( '2', $wpdb->get_var( $count ), 'Each network prunes its own entries.' );
		$wpdb->delete( $wpdb->site, [ 'id' => $second ] );
		$this->log->prune();
		$this->assertSame( '0', $wpdb->get_var( $count ), 'Entries of a deleted network are pruned.' );
	}

	public function test_replayed_reports_change_nothing(): void {
		global $wpdb;
		foreach ( [ 'delay', 'done', 'bounce', 'drop' ] as $name ) {
			wp_mail( $name . '@example.com', 'S', 'B', 'X-Sparxstar-Mail-Type: account' );
		}
		$event = fn( string $name, string $type, int $time, array $more = [] ): array => [ 'email' => $name . '@example.com', 'event' => $type, 'timestamp' => $time, 'sparx_message_id' => $this->row( $name . '@example.com' )->message_id ] + $more;
		$batch = [
			$event( 'delay', 'deferred', 100 ),
			$event( 'done', 'delivered', 101 ),
			$event( 'bounce', 'delivered', 101 ),
			$event( 'bounce', 'bounce', 102, [ 'bounce_classification' => 'Technical' ] ),
			$event( 'drop', 'dropped', 103, [ 'reason' => 'Bounced Address' ] ),
			$event( 'done', 'open', 104 ),
			$event( 'done', 'click', 105 ),
		];
		$this->assertSame( 204, $this->webhook( $batch ) );
		$this->assertSame( 1, substr_count( $this->records, 'account_mail_tracked' ) );
		$this->assertSame( [ 'delayed', 'delivered', 'bounced', 'dropped' ], array_map( fn( $n ) => $this->row( $n . '@example.com' )->status, [ 'delay', 'done', 'bounce', 'drop' ] ) );

		$wpdb->query( 'UPDATE ' . Schema::log_table() . " SET updated_at = '2020-01-01 00:00:00'" );
		$tracked = $wpdb->get_var( 'SELECT MAX(tracked_at) FROM ' . Schema::log_table() );
		$wpdb->query( 'UPDATE ' . Schema::log_table() . " SET tracked_at = '2020-01-01 00:00:00' WHERE tracked_at IS NOT NULL" );
		$this->assertNotNull( $tracked );
		$this->assertSame( 204, $this->webhook( $batch ) );
		$this->assertSame( 204, $this->webhook( [ $event( 'done', 'deferred', 99 ), $event( 'drop', 'delivered', 99 ) ] ) );
		$this->assertSame( [ '2020-01-01 00:00:00' ], $wpdb->get_col( 'SELECT DISTINCT updated_at FROM ' . Schema::log_table() ) );
		$this->assertSame( 1, substr_count( $this->records, 'account_mail_tracked' ) );
		$this->assertFalse( $this->log->recently_tracked(), 'A replay does not renew the warning.' );
		$this->assertSame( 105, (int) get_site_option( EventWebhook::LAST_EVENT ) );

		// A real late report still counts.
		$this->webhook( [ $event( 'delay', 'delivered', 200 ) ] );
		$this->assertSame( 'delivered', $this->row( 'delay@example.com' )->status );
	}

	public function test_a_failed_queue_deletion_is_reported_and_retried_without_sending(): void {
		global $wpdb;
		$this->respond( [ 'status' => 503 ] );
		wp_mail( 'del@example.com', 'S', 'B' );
		$this->make_due();
		$this->on_query( '/^\s*DELETE FROM `?' . Schema::queue_table() . '/', static fn(): string => 'DELETE FROM no_such_table' );
		$this->assertSame( 1, $this->mailer->process_queue() );
		$this->assertStringContainsString( 'queue_delete_failed', $this->records );
		$this->assertSame( 1, $this->queued() );
		$this->assertSame( 0, $this->mailer->process_queue(), 'The finished message is not sent again.' );

		$wpdb->query( 'UPDATE ' . Schema::queue_table() . " SET locked_at = '2020-01-01 00:00:00'" );
		$this->mailer->process_queue();
		$this->assertSame( 0, $this->queued() );
		$this->assertCount( 2, $this->requests() );
		$this->assertSame( 'accepted', $this->row( 'del@example.com' )->status );
		$this->assertStringNotContainsString( 'outcome_unknown', $this->records );
	}

	/** @return array<string, array<int, mixed>> */
	public static function late_results(): array {
		return [
			'accepted'  => [ [ 'status' => 202 ] ],
			'retryable' => [ [ 'status' => 503 ] ],
			'rejected'  => [ [ 'status' => 400 ] ],
		];
	}

	/** @param array<string, int> $late */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'late_results' )]
	public function test_a_worker_that_lost_its_claim_changes_nothing( array $late ): void {
		global $wpdb;
		$this->respond( [ 'status' => 503 ], $late );
		wp_mail( 'late@example.com', 'S', 'B' );
		$this->make_due();
		$table = Schema::queue_table();
		// While the old worker waits for SendGrid, the sweeper takes the claim over.
		add_filter(
            'sparxstar_sendgrid/client_options',
            static function ( array $o ) use ( $wpdb, $table ): array {
			$wpdb->query( "UPDATE $table SET locked_at = '2030-01-01 00:00:00', claim_token = 'sweeper'" );
			return $o;
            } 
        );
		$before = $this->row( 'late@example.com' );
		$this->mailer->process_queue();
		$row = $wpdb->get_row( "SELECT attempts, locked_at, claim_token FROM $table" );
		$this->assertSame( [ '1', '2030-01-01 00:00:00', 'sweeper' ], [ $row->attempts, $row->locked_at, $row->claim_token ] );
		$this->assertEquals( $before, $this->row( 'late@example.com' ), 'Only the claim holder records the result.' );
		$this->assertStringContainsString( 'claim_lost', $this->records );
		$this->assertCount( 2, $this->requests() );

		// The sweeper then closes it, and nothing is sent again.
		$wpdb->query( "UPDATE $table SET locked_at = '2020-01-01 00:00:00'" );
		$this->mailer->process_queue();
		$this->assertSame( 'outcome_unknown', $this->row( 'late@example.com' )->error_code );
		$this->assertSame( 0, $this->queued() );
		$this->assertCount( 2, $this->requests() );
	}

	public function test_queue_writes_need_the_current_claim(): void {
		global $wpdb;
		$this->respond( [ 'status' => 503 ] );
		wp_mail( 'fence@example.com', 'S', 'B' );
		$this->make_due();
		$queue = new RetryQueue( $this->log );
		$old   = $queue->claim();
		$wpdb->query( 'UPDATE ' . Schema::queue_table() . " SET claim_token = 'sweeper'" );
		$this->assertFalse( $queue->reschedule( $old['message_id'], $old['claim_token'], 2, 0 ) );
		$queue->remove( $old['message_id'], $old['claim_token'] );
		$this->log->finish( $old['message_id'], MailLog::FAILED, 2, new SendResult( false ), claim: $old['claim_token'] );
		$this->assertSame( 'sweeper', $wpdb->get_var( 'SELECT claim_token FROM ' . Schema::queue_table() . ' WHERE locked_at IS NOT NULL' ) );
		$this->assertSame( 'retrying', $this->row( 'fence@example.com' )->status );
	}

	/** @return array<string, array<int, mixed>> */
	public static function bad_keys(): array {
		$good = static fn( string $n ): string => base64_encode( hash( 'sha384', $n, true ) );
		$all  = [ 'AUTH_KEY' => $good( 'a' ), 'AUTH_SALT' => $good( 'b' ), 'SECURE_AUTH_KEY' => $good( 'c' ), 'SECURE_AUTH_SALT' => $good( 'd' ) ];
		return [
			'absent'      => [ [] ],
			'empty'       => [ array_fill_keys( array_keys( $all ), '' ) ],
			'placeholder' => [ array_fill_keys( array_keys( $all ), 'put your unique phrase here' ) ],
			'repeated'    => [ array_fill_keys( array_keys( $all ), $good( 'same' ) ) ],
			'too simple'  => [ [ 'AUTH_KEY' => str_repeat( 'ab', 32 ), 'SECURE_AUTH_KEY' => str_repeat( 'cd', 32 ) ] + $all ],
			'one missing' => [ array_diff_key( $all, [ 'AUTH_SALT' => 1, 'SECURE_AUTH_SALT' => 1 ] ) ],
		];
	}

	/** @param array<string, string> $keys */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'bad_keys' )]
	public function test_without_proper_keys_mail_is_sent_but_never_queued( array $keys ): void {
		$this->set_keys( $keys );
		$this->respond( [ 'status' => 202 ], [ 'status' => 503 ] );
		$this->assertTrue( wp_mail( 'ok@example.com', 'S', 'B' ) );
		$this->assertFalse( wp_mail( 'later@example.com', 'S', 'B' ) );
		$this->assertSame( 0, $this->queued() );
		$this->assertSame( [ 'failed', 'accepted' ], array_column( $this->log->find( [] ), 'status' ) );
		$this->assertSame( [], $this->log->find( [ 'email' => 'ok@example.com' ] ) );
		$this->assertStringContainsString( 'keys_unusable', $this->records );
		$this->assertSame( 500, $this->webhook( [ [ 'email' => 'ok@example.com', 'event' => 'delivered', 'sparx_message_id' => $this->log->find( [] )[1]->message_id ] ] ) );
	}

	public function test_keys_do_not_come_from_the_database(): void {
		$keys = [ Secrets::log(), Secrets::queue() ];
		$this->assertNotNull( $keys[0] );
		$this->assertNotSame( $keys[0], $keys[1] );
		add_filter( 'salt', static fn(): string => 'from-a-filter' );
		foreach ( [ 'auth', 'secure_auth' ] as $name ) {
			update_site_option( $name . '_key', 'from-the-database' );
			update_site_option( $name . '_salt', 'from-the-database' );
		}
		$this->set_keys( null );
		$this->assertSame( $keys, [ Secrets::log(), Secrets::queue() ] );
		$this->set_keys( [] );
		$this->assertSame( [ null, null ], [ Secrets::log(), Secrets::queue() ], 'With the database alone there is no key.' );
	}

	public function test_a_retry_for_a_site_moved_to_another_network_is_closed(): void {
		$site   = $this->site( [ 'domain' => 'moved.test' ] );
		$second = self::factory()->network->create( [ 'domain' => 'target.test', 'path' => '/' ] );
		$this->respond( [ 'status' => 503 ] );
		switch_to_blog( $site );
		wp_mail( 'moved@example.com', 'S', 'B' );
		restore_current_blog();
		wp_update_site( $site, [ 'network_id' => $second ] );
		$this->make_due();
		$this->assertSame( 0, $this->mailer->process_queue() );
		$this->assertCount( 1, $this->requests() );
		$this->assertSame( [ 'failed', 'site_unavailable' ], [ $this->row( 'moved@example.com' )->status, $this->row( 'moved@example.com' )->error_code ] );
		$this->assertSame( 0, $this->queued() );
		$this->assertNoLeak( 'moved@example.com' );
	}

	public function test_text_in_an_invalid_address_is_not_kept(): void {
		$bad = 'person@example.com CONFIDENTIAL-SENTINEL';
		$this->assertFalse( wp_mail( $bad, 'S', 'B' ) );
		$this->assertFalse( wp_mail( [ 'x@CONFIDENTIAL-SENTINEL' ], 'S', 'B' ) );
		$row = $this->row( $bad );
		$this->assertSame( [ '***', 'recipient_invalid' ], [ $row->recipient_masked, $row->error_code ] );
		$this->assertSame( '***', $this->row( 'x@CONFIDENTIAL-SENTINEL' )->recipient_masked );
		global $wpdb;
		$this->assertStringNotContainsStringIgnoringCase( 'sentinel', json_encode( $wpdb->get_results( 'SELECT l.* FROM ' . Schema::log_table() . ' l' ) ) . $this->records );
	}

	public function test_a_tracking_report_that_was_not_stored_is_sent_again(): void {
		wp_mail( 'track@example.com', 'S', 'B', 'X-Sparxstar-Mail-Type: account' );
		$batch = [ [ 'email' => 'track@example.com', 'event' => 'open', 'timestamp' => 5, 'sparx_message_id' => $this->row( 'track@example.com' )->message_id ] ];
		$this->on_query( '/SET tracked_at/', static fn(): string => 'UPDATE no_such_table SET a = 1' );
		$this->assertSame( 500, $this->webhook( $batch ) );
		$this->assertFalse( $this->log->recently_tracked() );
		$this->assertStringNotContainsString( 'account_mail_tracked', $this->records );
		$this->assertSame( 204, $this->webhook( $batch ) );
		$this->assertTrue( $this->log->recently_tracked() );
		$this->assertSame( 204, $this->webhook( $batch ) );
		$this->assertSame( 1, substr_count( $this->records, 'account_mail_tracked' ) );
	}

	/** @return array<string, array<int, string>> */
	public static function configuration_hooks(): array {
		return [
			'API key'        => [ 'sparxstar_sendgrid/api_key' ],
			'client options' => [ 'sparxstar_sendgrid/client_options' ],
			'sender'         => [ 'sparxstar_sendgrid/from_email' ],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'configuration_hooks' )]
	public function test_a_broken_configuration_filter_is_a_logged_failure( string $hook ): void {
		add_filter( $hook, static fn() => throw new \RuntimeException( 'SECRET-SENTINEL' ), 99 );
		$this->assertFalse( wp_mail( 'cfg@example.com', 'S', 'B' ) );
		$row = $this->row( 'cfg@example.com' );
		$this->assertSame( [ 'failed', 'configuration_error' ], [ $row->status, $row->error_code ] );
		$this->assertSame( 0, $this->queued() );
		$this->assertSame( [], $this->requests() );
		$this->assertNoLeak( 'SECRET-SENTINEL' );
	}

	public function test_a_broken_configuration_filter_during_a_retry_closes_the_message(): void {
		$this->respond( [ 'status' => 503 ] );
		wp_mail( 'cfg2@example.com', 'S', 'B' );
		$this->make_due();
		add_filter( 'sparxstar_sendgrid/api_key', static fn() => throw new \RuntimeException( 'x' ) );
		$this->mailer->process_queue();
		$this->assertSame( 'configuration_error', $this->row( 'cfg2@example.com' )->error_code );
		$this->assertSame( 0, $this->queued() );
	}

	public function test_broken_notification_callbacks_do_not_change_the_result(): void {
		foreach ( [ 'sparxstar_sendgrid/before_send', 'sparxstar_sendgrid/after_send', 'sparxstar_sendgrid/mail_type', 'wp_mail_succeeded', 'wp_mail_failed' ] as $hook ) {
			add_filter( $hook, static fn() => throw new \RuntimeException( 'SECRET-SENTINEL' ), 99 );
		}
		$this->respond( [ 'status' => 202 ], [ 'status' => 503 ], [ 'status' => 400 ] );
		$this->assertTrue( wp_mail( 'n1@example.com', 'S', 'B' ) );
		$this->assertTrue( wp_mail( 'n2@example.com', 'S', 'B' ) );
		$this->assertFalse( wp_mail( 'n3@example.com', 'S', 'B' ) );
		$this->assertSame( [ 'accepted', 'retrying', 'failed' ], array_map( fn( $n ) => $this->row( "n$n@example.com" )->status, [ 1, 2, 3 ] ) );
		$this->assertSame( 1, $this->queued() );
		$this->assertCount( 3, $this->requests() );
		$this->assertStringContainsString( 'hook_failed', $this->records );
		$this->assertNoLeak( 'SECRET-SENTINEL' );
	}

	/** @return array<int, string> Recipients whose message skips unsubscribes. */
	private function bypassing(): array {
		$found = [];
		foreach ( $this->requests() as $request ) {
			if ( $request['body']['mail_settings']['bypass_unsubscribe_management']['enable'] ?? false ) {
				$found[] = $request['body']['personalizations'][0]['to'][0]['email'];
			}
		}
		return $found;
	}

	/** @return array<string, array<int, string>> */
	public static function signup_subjects(): array {
		return [
			'user' => [ 'wpmu_signup_user_notification_subject' ],
			'site' => [ 'wpmu_signup_blog_notification_subject' ],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'signup_subjects' )]
	public function test_mail_sent_while_a_signup_message_is_built_is_not_account_mail( string $hook ): void {
		add_filter(
            $hook,
            static function ( string $subject ): string {
			wp_mail( 'nested@example.com', 'New signup', 'Someone signed up.' );
			wp_mail( 'new@example.com', 'Newsletter', 'To the same person.' );
			return $subject;
            } 
        );
		if ( str_contains( $hook, 'blog' ) ) {
			wpmu_signup_blog_notification( 'new.example.org', '/', 'New', 'newbie', 'new@example.com', 'abc123' );
		} else {
			wpmu_signup_user_notification( 'newbie', 'new@example.com', 'abc123' );
		}
		wp_mail( 'new@example.com', 'S', 'Ordinary' );
		$this->assertSame( [ 'new@example.com' ], $this->bypassing() );
		$requests = $this->requests();
		$this->assertCount( 4, $requests );
		$this->assertTrue( $requests[2]['body']['mail_settings']['bypass_unsubscribe_management']['enable'], 'The activation message.' );
		$this->assertStringContainsString( 'key=abc123', $requests[2]['body']['content'][0]['value'] );
	}

	public function test_an_account_text_that_is_never_sent_marks_nothing(): void {
		apply_filters( 'wpmu_signup_user_notification_email', 'Text %s', 'newbie', 'new@example.com', 'abc123', [] );
		wp_mail( 'new@example.com', 'S', 'Ordinary' );
		wp_mail( 'other@example.com', 'S', 'key=abc123' );
		$this->assertSame( [], $this->bypassing() );
	}

	public function test_all_core_account_messages_are_recognised_even_inside_a_template(): void {
		add_filter( 'wp_mail', static fn( array $atts ): array => [ 'message' => '<b>' . md5( $atts['message'] ) . '</b>' ] + $atts );
		foreach ( [ 'update_welcome_subject', 'update_welcome_user_subject' ] as $hook ) {
			add_filter(
                $hook,
                function ( string $subject ): string {
				$before = $this->bypassing();
				wp_mail( 'member@example.com', 'Billing', 'Hello from billing' );
				$this->assertSame( $before, $this->bypassing() );
				return $subject;
                } 
            );
		}
		update_site_option( 'welcome_user_email', "Hello USERNAME\nPASSWORD\nLOGINLINK\nSITE_NAME" );
		$user = self::factory()->user->create( [ 'user_email' => 'member@example.com' ] );
		wpmu_welcome_user_notification( $user, 'pw' );
		wpmu_welcome_notification( get_current_blog_id(), $user, 'pw', 'Title' );
		update_network_option_new_admin_email( '', 'network@example.com' );
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		update_option_new_admin_email( '', 'site@example.com' );
		wp_set_current_user( $user );
		$_POST['email'] = 'changed@example.com';
		send_confirmation_on_profile_email( $user );
		unset( $_POST['email'] );
		$this->assertSame(
			[ 'member@example.com', 'member@example.com', 'network@example.com', 'site@example.com', 'changed@example.com' ],
			$this->bypassing()
		);
		$this->assertCount( 7, $this->requests() );
	}

	public function test_the_whole_rate_limit_wait_is_respected(): void {
		global $wpdb;
		$this->respond( [ 'status' => 429, 'reset' => time() + 7200 ], [ 'status' => 429, 'reset' => time() + 7200 ] );
		$this->assertTrue( wp_mail( 'wait@example.com', 'S', 'B' ) );
		$wait = fn(): int => strtotime( $wpdb->get_var( 'SELECT next_attempt_at FROM ' . Schema::queue_table() ) . ' UTC' ) - time();
		$this->assertEqualsWithDelta( 7200, $wait(), 5 );
		$this->make_due();
		$this->mailer->process_queue();
		$this->assertEqualsWithDelta( 7200, $wait(), 5 );
	}

	public function test_a_rate_limit_wait_beyond_the_queue_lifetime_fails_at_once(): void {
		global $wpdb;
		$reset = [ 'status' => 429, 'reset' => time() + 2 * DAY_IN_SECONDS ];
		$this->respond( $reset, [ 'status' => 503 ], [ 'status' => 429, 'reset' => time() + 7200 ] );
		$this->assertFalse( wp_mail( 'never@example.com', 'S', 'B' ) );
		$this->assertSame( [ 'failed', 'rate_limited' ], [ $this->row( 'never@example.com' )->status, $this->row( 'never@example.com' )->error_code ] );
		$this->assertSame( 0, $this->queued() );

		wp_mail( 'late@example.com', 'S', 'B' );
		$this->make_due();
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::queue_table() . ' SET created_at = %s', gmdate( 'Y-m-d H:i:s', time() - 23 * HOUR_IN_SECONDS ) ) );
		$this->mailer->process_queue();
		$this->assertSame( [ 'failed', 'rate_limited' ], [ $this->row( 'late@example.com' )->status, $this->row( 'late@example.com' )->error_code ] );
		$this->assertSame( 0, $this->queued() );
		$this->assertCount( 3, $this->requests() );
	}

	public function test_a_message_exactly_24_hours_old_is_not_sent(): void {
		global $wpdb;
		$this->respond( [ 'status' => 503 ] );
		wp_mail( 'edge@example.com', 'S', 'B' );
		$this->make_due();
		$this->on_query(
            '/SELECT id, message_id, blog_id, payload/',
            static function ( string $sql ) use ( $wpdb ): string {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::queue_table() . ' SET created_at = %s', gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
			return $sql;
            } 
        );
		$this->mailer->process_queue();
		$this->assertSame( 'retry_expired', $this->row( 'edge@example.com' )->error_code );
		$this->assertCount( 1, $this->requests() );
	}

	public function test_headers_with_text_keys(): void {
		$url  = '<https://example.org/unsubscribe?a=1>';
		$pair = [ [ 'List-Unsubscribe', $url ] ];
		$this->assertSame( $pair, MessageBuilder::header_lines( [ 'List-Unsubscribe' => $url ] ) );
		$this->assertSame( $pair, MessageBuilder::header_lines( [ 'List-Unsubscribe: ' . $url ] ) );
		$this->assertSame( $pair, MessageBuilder::header_lines( [ 'List-Unsubscribe' => 'List-Unsubscribe: ' . $url ] ) );
		$this->assertSame( [ [ 'X-Link', 'https://example.org' ] ], MessageBuilder::header_lines( [ 'X-Link' => 'https://example.org' ] ) );
		$this->assertSame( [ [ 'X-Note', 'Cc: a@example.com' ] ], MessageBuilder::header_lines( [ 'X-Note' => 'Cc: a@example.com' ] ) );
		$this->assertSame( [ [ 'Cc', 'a@example.com' ] ], MessageBuilder::header_lines( [ 'copy' => 'Cc: a@example.com' ] ) );
		$this->assertSame( [ [ 'From', 'a@example.com' ] ], MessageBuilder::header_lines( [ 'from' => 'From: a@example.com' ] ) );

		wp_mail( 'h@example.com', 'S', 'B', [ 'From' => 'Support: Ops <ops@example.com>', 'List-Unsubscribe' => $url ] );
		$body = $this->requests()[0]['body'];
		$this->assertSame( 'ops@example.com', $body['reply_to']['email'] ?? $body['reply_to_list'][0]['email'] ?? null );
		$this->assertStringContainsString( 'unsubscribe?a=1', stripslashes( json_encode( $body ) ) );
	}

	/** @return array<string, array<int, string>> */
	public static function welcome_templates(): array {
		return [
			'only a link'     => [ 'LOGINLINK' ],
			'only a greeting' => [ 'Hello USERNAME' ],
			'everything'      => [ "USERNAME PASSWORD\nLOGINLINK SITE_NAME" ],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'welcome_templates' )]
	public function test_a_short_welcome_template_marks_only_the_welcome_message( string $template ): void {
		update_site_option( 'welcome_user_email', $template );
		$user = self::factory()->user->create( [ 'user_login' => 'member', 'user_email' => 'member@example.com' ] );
		add_filter(
            'update_welcome_user_subject',
            function ( string $subject ): string {
			wp_mail( 'member@example.com', 'Billing', 'Hello member, your invoice: ' . wp_login_url() );
			$this->assertSame( [], $this->bypassing() );
			$pending = ( new \ReflectionProperty( MailType::class, 'pending' ) );
			foreach ( $GLOBALS['wp_filter']['wp_mail']->callbacks[ PHP_INT_MIN ] as $callback ) {
					$this->assertStringNotContainsString( 'pass-SENTINEL', json_encode( $pending->getValue( $callback['function'][0] ) ) );
			}
			return $subject;
            } 
        );
		wpmu_welcome_user_notification( $user, 'pass-SENTINEL' );
		wp_mail( 'member@example.com', 'S', 'Ordinary' );
		if ( 'Hello USERNAME' === $template ) {
			wp_mail( 'member@example.com', 'Weekly offers', 'Hello member', [ 'X-Sparxstar-Mail-Type: marketing' ] );
			wp_mail( 'member@example.com', 'Weekly offers', 'Hello member' );
			wp_mail( 'member@example.com', $this->requests()[1]['body']['subject'], 'Hello member' );
		}
		$this->assertSame( [ 'member@example.com' ], $this->bypassing() );
		$this->assertTrue( $this->requests()[1]['body']['mail_settings']['bypass_unsubscribe_management']['enable'] );
	}

	public function test_a_declared_type_is_never_replaced(): void {
		add_filter(
            'wpmu_signup_user_notification_subject',
            static function ( string $subject ): string {
			wp_mail( 'new@example.com', 'Offer', 'key=abc123', 'X-Sparxstar-Mail-Type: marketing' );
			return $subject;
            } 
        );
		wpmu_signup_user_notification( 'newbie', 'new@example.com', 'abc123' );
		$this->assertSame( [ 'new@example.com' ], $this->bypassing() );
		$this->assertTrue( $this->requests()[1]['body']['mail_settings']['bypass_unsubscribe_management']['enable'] );
	}

	public function test_a_welcome_message_is_recognised_inside_another_one(): void {
		$outer = self::factory()->user->create( [ 'user_email' => 'outer@example.com' ] );
		$inner = self::factory()->user->create( [ 'user_email' => 'inner@example.com' ] );
		$done  = false;
		add_filter(
            'update_welcome_subject',
            static function ( string $subject ) use ( &$done, $inner ): string {
			if ( ! $done ) {
					$done = true;
					wpmu_welcome_notification( get_current_blog_id(), $inner, 'pw', 'Inner &amp; more' );
			}
			return $subject;
            } 
        );
		wpmu_welcome_notification( get_current_blog_id(), $outer, 'pw', 'Outer &amp; more' );
		$this->assertSame( [ 'inner@example.com', 'outer@example.com' ], $this->bypassing() );
	}
}
