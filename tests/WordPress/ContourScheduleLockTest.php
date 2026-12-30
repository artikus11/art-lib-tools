<?php

namespace Art\LibTools\Tests\WordPress;

use Art\LibTools\Tests\TestCase;
use Art\LibTools\WordPress\ContourScheduleLock;
use Mockery;
use wpdb;
use WP_Mock;

class ContourScheduleLockTest extends TestCase {

	private wpdb $db;

	private ContourScheduleLock $lock;

	private int $schema_option = 1;

	/**
	 * @var array<int, array{level: string, message: mixed, context: array<string, mixed>}>
	 */
	private array $logs = [];


	public function setUp(): void {

		parent::setUp();

		$this->schema_option = 1;
		$this->logs          = [];

		$this->db   = new wpdb();
		$this->lock = new ContourScheduleLock( $this->db, 'skl__lock_schedule' );

		$logs = &$this->logs;

		$logger = Mockery::mock();
		$logger->shouldReceive( 'log' )->zeroOrMoreTimes()->andReturnUsing(
			static function ( $level, $message, $context = [] ) use ( &$logs ): void {
				$logs[] = [
					'level'   => (string) $level,
					'message' => $message,
					'context' => $context,
				];
			}
		);

		WP_Mock::userFunction( 'wc_get_logger', [ 'return' => $logger ] );

		$option = &$this->schema_option;
		$logger_ref = $logger;

		WP_Mock::userFunction(
			'get_option',
			[
				'return' => static function ( $key, $default = false ) use ( &$option ) {
					if ( 'art_lib_tools_schedule_lock_schema' === $key ) {
						return $option;
					}

					return $default;
				},
			]
		);

		WP_Mock::userFunction(
			'update_option',
			[
				'return' => static function ( $key, $value ) use ( &$option ) {
					if ( 'art_lib_tools_schedule_lock_schema' === $key ) {
						$option = (int) $value;
					}

					return true;
				},
			]
		);

		unset( $logger_ref );
	}


	private function prime_schema(): void {

		// 0 — CREATE TABLE IF NOT EXISTS.
		$this->db->query_queue[] = 0;
	}


	private function prime_free_acquire(): void {

		$this->prime_schema();
		$this->db->query_queue[] = 0; // INSERT IGNORE
		$this->db->query_queue[] = 1; // UPDATE affected=1
	}


	private function find_prepare( string $needle ): ?array {

		foreach ( $this->db->prepare_calls as $call ) {
			if ( false !== strpos( $call['query'], $needle ) ) {
				return $call;
			}
		}

		return null;
	}


	private function query_calls_containing( string $needle ): int {

		$count = 0;

		foreach ( $this->db->query_calls as $call ) {
			if ( is_string( $call ) && false !== strpos( $call, $needle ) ) {
				$count++;
			}
		}

		return $count;
	}


	public function test_try_acquire_free_lock_returns_acquired_and_token(): void {

		$this->prime_free_acquire();

		$result = $this->lock->try_acquire( 'sklpc_scheduler', 'reconcile tick', 120, 'tok-1' );

		$this->assertTrue( $result['acquired'] );
		$this->assertSame( 'acquired', $result['status'] );
		$this->assertSame( 'tok-1', $result['token'] );
		$this->assertSame( '', $result['error'] );
		$this->assertNull( $result['busy'] );

		$insert = $this->find_prepare( 'INSERT IGNORE' );
		$update = $this->find_prepare( 'SET holder=%s' );

		$this->assertNotNull( $insert );
		$this->assertNotNull( $update );
		$this->assertStringContainsString( 'id=%d', $update['query'] );
		$this->assertStringContainsString( 'holder=%s', $update['query'] );
		$this->assertStringContainsString( 'token=%s', $update['query'] );
		$this->assertStringContainsString( 'locked_until < %d', $update['query'] );
		$this->assertContains( 1, $update['args'] );
		$this->assertContains( 'sklpc_scheduler', $update['args'] );
		$this->assertContains( 'tok-1', $update['args'] );
	}


	public function test_try_acquire_generates_token_when_null(): void {

		$this->prime_free_acquire();

		$result = $this->lock->try_acquire( 'sklpc_scheduler' );

		$this->assertTrue( $result['acquired'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $result['token'] );
	}


	public function test_empty_holder_is_error_without_queries(): void {

		$this->assertSame( 'error', $this->lock->try_acquire( '' )['status'] );
		$this->assertSame( [], $this->db->query_calls );
	}


	public function test_ttl_is_clamped_to_minimum(): void {

		$this->prime_free_acquire();

		$before = time();
		$this->lock->try_acquire( 'sklpc_scheduler', 'op', 5, 'tok-min' );

		$updates = array_values(
			array_filter( $this->db->prepare_calls, static fn ( $call ) => false !== strpos( $call['query'], 'SET holder=%s' ) )
		);
		$args = $updates[0]['args'];

		// args: holder, note, token, started_at, locked_until, id, now, holder, token
		$this->assertGreaterThanOrEqual( $before + ContourScheduleLock::MIN_TTL, (int) $args[4] );
		$this->assertLessThanOrEqual( time() + ContourScheduleLock::MIN_TTL, (int) $args[4] );
	}


	public function test_default_ttl_is_120_seconds(): void {

		$this->prime_free_acquire();

		$before = time();
		$this->lock->try_acquire( 'sklpc_scheduler', 'op', ContourScheduleLock::DEFAULT_TTL, 'tok-ttl' );

		$updates = array_values(
			array_filter( $this->db->prepare_calls, static fn ( $call ) => false !== strpos( $call['query'], 'SET holder=%s' ) )
		);
		$args = $updates[0]['args'];

		$this->assertGreaterThanOrEqual( $before + 120, (int) $args[4] );
		$this->assertLessThanOrEqual( time() + 120, (int) $args[4] );
	}


	public function test_foreign_holder_is_busy(): void {

		$this->prime_schema();
		$this->db->query_queue[]   = 0; // INSERT IGNORE
		$this->db->query_queue[]   = 0; // UPDATE affected=0
		$this->db->get_row_queue[] = [
			'id'           => 1,
			'holder'       => 'skl-product-feed',
			'note'         => 'reconcile',
			'started_at'   => time() - 10,
			'locked_until' => time() + 100,
			'token'        => 'other-token',
		];

		$result = $this->lock->try_acquire( 'sklpc_scheduler', 'tick', 120, 'new-token' );

		$this->assertSame( 'busy', $result['status'] );
		$this->assertFalse( $result['acquired'] );
		$this->assertSame( '', $result['token'] );
		$this->assertIsArray( $result['busy'] );
		$this->assertSame( 'skl-product-feed', $result['busy']['holder'] );
		$this->assertSame( 'other-token', $result['busy']['token'] );
		$this->assertGreaterThan( 0, $result['busy']['expires_in'] );
	}


	public function test_expired_lock_can_be_acquired(): void {

		$this->prime_schema();
		$this->db->query_queue[] = 0; // INSERT IGNORE
		$this->db->query_queue[] = 1; // UPDATE affected=1 (locked_until < now)

		$result = $this->lock->try_acquire( 'sklpc_scheduler', 'tick', 120, 'new-token' );

		$this->assertTrue( $result['acquired'] );
		$this->assertSame( 'new-token', $result['token'] );
	}


	public function test_same_holder_and_token_with_zero_affected_rechecks_row(): void {

		$this->prime_schema();
		$this->db->query_queue[]   = 0; // INSERT IGNORE
		$this->db->query_queue[]   = 0; // UPDATE affected=0 (та же секунда)
		$this->db->get_row_queue[] = [
			'id'           => 1,
			'holder'       => 'sklpc_scheduler',
			'note'         => 'tick',
			'started_at'   => time(),
			'locked_until' => time() + 120,
			'token'        => 'tok-same',
		];

		$result = $this->lock->try_acquire( 'sklpc_scheduler', 'tick', 120, 'tok-same' );

		$this->assertTrue( $result['acquired'] );
		$this->assertSame( 'tok-same', $result['token'] );
	}


	public function test_insert_error_is_fail_closed(): void {

		$this->prime_schema();
		$this->db->query_queue[] = false; // INSERT IGNORE fails

		$result = $this->lock->try_acquire( 'sklpc_scheduler', 'tick' );

		$this->assertSame( 'error', $result['status'] );
		$this->assertFalse( $result['acquired'] );
		$this->assertNotSame( '', $result['error'] );
	}


	public function test_create_schema_failure_is_fail_closed(): void {

		$this->db->query_queue[] = false; // CREATE fails

		$result = $this->lock->try_acquire( 'sklpc_scheduler', 'tick' );

		$this->assertSame( 'error', $result['status'] );
		$this->assertFalse( $result['acquired'] );
		$this->assertSame( 0, $this->query_calls_containing( 'INSERT IGNORE' ) );
	}


	public function test_schema_runs_once_per_instance(): void {

		$this->prime_free_acquire();

		$this->lock->try_acquire( 'sklpc_scheduler', 't1', 120, 'tok-1' );

		$this->db->query_queue[] = 0; // INSERT IGNORE
		$this->db->query_queue[] = 1; // UPDATE

		$this->lock->try_acquire( 'sklpc_scheduler', 't2', 120, 'tok-2' );

		$this->assertSame( 1, $this->query_calls_containing( 'CREATE TABLE IF NOT EXISTS' ) );
	}


	public function test_renew_own_lock_extends(): void {

		$this->db->query_queue[] = 1;

		$this->assertTrue( $this->lock->renew( 'sklpc_scheduler', 'tok-1' ) );

		$update = $this->find_prepare( 'SET locked_until' );

		$this->assertNotNull( $update );
		$this->assertStringContainsString( 'id=%d AND holder=%s AND token=%s', $update['query'] );
		$this->assertStringContainsString( 'locked_until >= %d', $update['query'] );
		$this->assertContains( 'sklpc_scheduler', $update['args'] );
		$this->assertContains( 'tok-1', $update['args'] );
	}


	public function test_renew_expired_returns_false(): void {

		$this->db->query_queue[]   = 0;
		$this->db->get_row_queue[] = [
			'id'           => 1,
			'holder'       => 'sklpc_scheduler',
			'note'         => 'tick',
			'started_at'   => time() - 700,
			'locked_until' => time() - 10,
			'token'        => 'tok-1',
		];

		$this->assertFalse( $this->lock->renew( 'sklpc_scheduler', 'tok-1' ) );
	}


	public function test_renew_empty_token_returns_false_without_query(): void {

		$this->assertFalse( $this->lock->renew( 'sklpc_scheduler', '' ) );
		$this->assertSame( [], $this->db->query_calls );
	}


	public function test_renew_db_error_returns_false_and_logs_error(): void {

		$this->db->query_queue[] = false;

		$this->assertFalse( $this->lock->renew( 'sklpc_scheduler', 'tok-1' ) );

		$error_logs = array_filter( $this->logs, static fn ( $log ) => 'error' === $log['level'] );

		$this->assertNotEmpty( $error_logs );
		$this->assertStringContainsString( 'renew_error', (string) array_values( $error_logs )[0]['message'] );
	}


	public function test_assert_valid_token_returns_true(): void {

		$this->db->get_row_queue[] = [
			'id'           => 1,
			'holder'       => 'sklpc_scheduler',
			'note'         => 'tick',
			'started_at'   => time(),
			'locked_until' => time() + 120,
			'token'        => 'tok-1',
		];

		$this->assertTrue( $this->lock->assert( 'sklpc_scheduler', 'tok-1' ) );
	}


	public function test_assert_wrong_or_expired_returns_false(): void {

		$this->db->get_row_queue[] = [
			'id'           => 1,
			'holder'       => 'sklpc_scheduler',
			'note'         => 'tick',
			'started_at'   => time() - 700,
			'locked_until' => time() - 1,
			'token'        => 'tok-1',
		];

		$this->assertFalse( $this->lock->assert( 'sklpc_scheduler', 'tok-1' ) );

		$this->db->get_row_queue[] = [
			'id'           => 1,
			'holder'       => 'sklpc_scheduler',
			'note'         => 'tick',
			'started_at'   => time(),
			'locked_until' => time() + 120,
			'token'        => 'tok-1',
		];

		$this->assertFalse( $this->lock->assert( 'skl-product-feed', 'tok-1' ) );
	}


	public function test_release_requires_holder_and_token(): void {

		$this->db->query_queue[] = 1;

		$this->lock->release( 'sklpc_scheduler', 'tok-1' );

		$update = $this->find_prepare( "SET holder=''" );

		$this->assertNotNull( $update );
		$this->assertStringContainsString( 'id=%d AND holder=%s AND token=%s', $update['query'] );
		$this->assertContains( 'sklpc_scheduler', $update['args'] );
		$this->assertContains( 'tok-1', $update['args'] );
	}


	public function test_release_empty_token_is_noop_with_warning(): void {

		$this->lock->release( 'sklpc_scheduler', '' );

		$this->assertSame( [], $this->db->query_calls );

		$warnings = array_filter(
			$this->logs,
			static fn ( $log ) => 'warning' === $log['level'] && false !== strpos( (string) $log['message'], 'release_empty_token' )
		);

		$this->assertNotEmpty( $warnings );
	}


	public function test_release_if_token_releases_locked_row(): void {

		$this->db->query_queue[] = 1;

		$this->assertTrue( $this->lock->release_if_token( 'tok-1' ) );

		$update = $this->find_prepare( "SET holder=''" );

		$this->assertNotNull( $update );
		$this->assertStringContainsString( 'WHERE id=%d AND token=%s AND holder', $update['query'] );

		$this->db->query_queue[] = 0;

		$this->assertFalse( $this->lock->release_if_token( 'tok-other' ) );
		$this->assertFalse( $this->lock->release_if_token( '' ) );
	}


	public function test_status_returns_holder_and_expires(): void {

		$this->db->get_row_queue[] = [
			'id'           => 1,
			'holder'       => 'sklpc_scheduler',
			'note'         => 'reconcile',
			'started_at'   => 1000,
			'locked_until' => time() + 100,
			'token'        => 'tok-status',
		];

		$status = $this->lock->status();

		$this->assertIsArray( $status );
		$this->assertSame( 'sklpc_scheduler', $status['holder'] );
		$this->assertSame( 'tok-status', $status['token'] );
		$this->assertGreaterThan( 0, $status['expires_in'] );
	}


	public function test_status_free_lock_returns_null(): void {

		$this->db->get_row_queue[] = null;

		$this->assertNull( $this->lock->status() );
	}


	public function test_status_db_error_returns_null_and_exposes_error(): void {

		$db = new class extends wpdb {

			public function get_row( $query = null, $output = null ) {

				$this->last_error = 'db down';

				return false;
			}
		};

		$lock = new ContourScheduleLock( $db, 'skl__lock_schedule' );

		$this->assertNull( $lock->status() );
		$this->assertSame( 'db down', $lock->last_error() );
	}
}
