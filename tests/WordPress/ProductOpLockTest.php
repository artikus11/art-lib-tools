<?php

namespace Art\LibTools\Tests\WordPress;

use Art\LibTools\Tests\TestCase;
use Art\LibTools\WordPress\ProductOpLock;
use Mockery;
use wpdb;
use WP_Mock;

class ProductOpLockTest extends TestCase {

	private wpdb $db;

	private ProductOpLock $lock;

	private int $schema_option = 1;

	/**
	 * @var array<int, array{level: string, message: mixed, context: array<string, mixed>}>
	 */
	private array $logs = [];

	/**
	 * @var array<string, mixed>
	 */
	private array $updated_options = [];


	public function setUp(): void {

		parent::setUp();

		$this->schema_option   = 1;
		$this->logs            = [];
		$this->updated_options = [];

		$this->db   = new wpdb();
		$this->lock = new ProductOpLock( $this->db, 'skl__lock_product' );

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
		$saved  = &$this->updated_options;

		WP_Mock::userFunction(
			'get_option',
			[
				'return' => static function ( $key, $default = false ) use ( &$option ) {
					if ( 'art_lib_tools_product_lock_schema' === $key ) {
						return $option;
					}

					return $default;
				},
			]
		);

		WP_Mock::userFunction(
			'update_option',
			[
				'return' => static function ( $key, $value ) use ( &$option, &$saved ) {
					if ( 'art_lib_tools_product_lock_schema' === $key ) {
						$option = (int) $value;
					}

					$saved[ $key ] = $value;

					return true;
				},
			]
		);
	}


	private function prime_schema(): void {

		// 0 — CREATE TABLE IF NOT EXISTS, 0 — prune DELETE (готовит ensure_schema).
		$this->db->query_queue[] = 0;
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


	private function prepare_calls_containing( string $needle ): array {

		$out = [];

		foreach ( $this->db->prepare_calls as $call ) {
			if ( false !== strpos( $call['query'], $needle ) ) {
				$out[] = $call;
			}
		}

		return $out;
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

		$result = $this->lock->try_acquire( 42, 'skl-rest-api', 'apply_update', 120, 'tok-1' );

		$this->assertTrue( $result['acquired'] );
		$this->assertSame( 'acquired', $result['status'] );
		$this->assertSame( 'tok-1', $result['token'] );
		$this->assertSame( '', $result['error'] );
		$this->assertNull( $result['busy'] );

		$insert = $this->find_prepare( 'INSERT IGNORE' );
		$update = $this->find_prepare( 'SET holder=%s' );

		$this->assertNotNull( $insert );
		$this->assertNotNull( $update );
		$this->assertStringContainsString( 'product_id=%d', $update['query'] );
		$this->assertStringContainsString( 'holder=%s', $update['query'] );
		$this->assertStringContainsString( 'token=%s', $update['query'] );
		$this->assertStringContainsString( 'locked_until < %d', $update['query'] );
		$this->assertContains( 42, $update['args'] );
		$this->assertContains( 'skl-rest-api', $update['args'] );
		$this->assertContains( 'tok-1', $update['args'] );
	}


	public function test_try_acquire_generates_token_when_null(): void {

		$this->prime_free_acquire();

		$result = $this->lock->try_acquire( 42, 'skl-dedup-scan' );

		$this->assertTrue( $result['acquired'] );
		$this->assertSame( 32, strlen( $result['token'] ) );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $result['token'] );
	}


	public function test_invalid_product_id_or_holder_is_error(): void {

		$this->assertSame( 'error', $this->lock->try_acquire( 0, 'skl-dedup-scan' )['status'] );
		$this->assertSame( 'error', $this->lock->try_acquire( 42, '' )['status'] );
		$this->assertSame( [], $this->db->query_calls );
	}


	public function test_ttl_is_clamped_to_minimum(): void {

		$this->prime_free_acquire();

		$before = time();
		$this->lock->try_acquire( 42, 'skl-rest-api', 'op', 5, 'tok-min' );

		$updates = $this->prepare_calls_containing( 'SET holder=%s' );
		$args    = $updates[0]['args'];

		// args: holder, note, token, started_at, locked_until, product_id, now, holder, token
		$this->assertGreaterThanOrEqual( $before + ProductOpLock::MIN_TTL, (int) $args[4] );
		$this->assertLessThanOrEqual( time() + ProductOpLock::MIN_TTL, (int) $args[4] );
	}


	public function test_default_ttl_is_120_seconds(): void {

		$this->prime_free_acquire();

		$before = time();
		$this->lock->try_acquire( 42, 'skl-rest-api', 'op', ProductOpLock::DEFAULT_TTL, 'tok-ttl' );

		$updates = $this->prepare_calls_containing( 'SET holder=%s' );
		$args    = $updates[0]['args'];

		$this->assertGreaterThanOrEqual( $before + 120, (int) $args[4] );
		$this->assertLessThanOrEqual( time() + 120, (int) $args[4] );
	}


	public function test_same_holder_with_different_token_is_busy(): void {

		$this->prime_schema();
		$this->db->query_queue[]     = 0; // INSERT IGNORE
		$this->db->query_queue[]     = 0; // UPDATE affected=0
		$this->db->get_row_queue[]   = [
			'product_id'   => 42,
			'holder'       => 'skl-dedup-scan',
			'note'         => 'merge_1',
			'started_at'   => time() - 10,
			'locked_until' => time() + 100,
			'token'        => 'other-token',
		];

		$result = $this->lock->try_acquire( 42, 'skl-rest-api', 'apply', 120, 'new-token' );

		$this->assertSame( 'busy', $result['status'] );
		$this->assertFalse( $result['acquired'] );
		$this->assertSame( '', $result['token'] );
		$this->assertIsArray( $result['busy'] );
		$this->assertSame( 'skl-dedup-scan', $result['busy']['holder'] );
		$this->assertSame( 'other-token', $result['busy']['token'] );
		$this->assertGreaterThan( 0, $result['busy']['expires_in'] );
	}


	public function test_expired_lock_can_be_acquired(): void {

		$this->prime_schema();
		$this->db->query_queue[]   = 0; // INSERT IGNORE
		$this->db->query_queue[]   = 1; // UPDATE affected=1 (locked_until < now)
		$this->db->get_row_queue[] = [
			'product_id'   => 42,
			'holder'       => 'skl-dedup-scan',
			'note'         => 'merge_1',
			'started_at'   => time() - 200,
			'locked_until' => time() - 5,
			'token'        => 'stale-token',
		];

		$result = $this->lock->try_acquire( 42, 'skl-rest-api', 'apply', 120, 'new-token' );

		$this->assertTrue( $result['acquired'] );
		$this->assertSame( 'new-token', $result['token'] );
	}


	public function test_same_holder_and_token_is_idempotent_success(): void {

		$this->prime_schema();
		$this->db->query_queue[] = 0; // INSERT IGNORE
		$this->db->query_queue[] = 1; // UPDATE affected=1

		$result = $this->lock->try_acquire( 42, 'skl-rest-api', 'apply', 120, 'tok-same' );

		$this->assertTrue( $result['acquired'] );
		$this->assertSame( 'tok-same', $result['token'] );
	}


	public function test_same_holder_and_token_with_zero_affected_rechecks_row(): void {

		$this->prime_schema();
		$this->db->query_queue[]   = 0; // INSERT IGNORE
		$this->db->query_queue[]   = 0; // UPDATE affected=0 (та же секунда)
		$this->db->get_row_queue[] = [
			'product_id'   => 42,
			'holder'       => 'skl-rest-api',
			'note'         => 'apply',
			'started_at'   => time(),
			'locked_until' => time() + 120,
			'token'        => 'tok-same',
		];

		$result = $this->lock->try_acquire( 42, 'skl-rest-api', 'apply', 120, 'tok-same' );

		$this->assertTrue( $result['acquired'] );
		$this->assertSame( 'tok-same', $result['token'] );
	}


	public function test_insert_error_is_fail_closed(): void {

		$this->prime_schema();
		$this->db->query_queue[] = false; // INSERT IGNORE fails

		$result = $this->lock->try_acquire( 42, 'skl-rest-api', 'apply' );

		$this->assertSame( 'error', $result['status'] );
		$this->assertFalse( $result['acquired'] );
		$this->assertNotSame( '', $result['error'] );
	}


	public function test_update_error_is_fail_closed(): void {

		$this->prime_schema();
		$this->db->query_queue[] = 0;     // INSERT IGNORE ok
		$this->db->query_queue[] = false; // UPDATE fails

		$result = $this->lock->try_acquire( 42, 'skl-rest-api', 'apply' );

		$this->assertSame( 'error', $result['status'] );
		$this->assertFalse( $result['acquired'] );
	}


	public function test_create_schema_failure_is_fail_closed(): void {

		$this->db->query_queue[] = false; // CREATE fails

		$result = $this->lock->try_acquire( 42, 'skl-rest-api', 'apply' );

		$this->assertSame( 'error', $result['status'] );
		$this->assertFalse( $result['acquired'] );
		$this->assertSame( 0, $this->query_calls_containing( 'INSERT IGNORE' ) );
	}


	public function test_schema_runs_once_per_instance(): void {

		$this->prime_free_acquire();

		$this->lock->try_acquire( 42, 'skl-rest-api', 'op1', 120, 'tok-1' );

		$this->db->query_queue[] = 0; // INSERT IGNORE
		$this->db->query_queue[] = 1; // UPDATE

		$this->lock->try_acquire( 43, 'skl-rest-api', 'op2', 120, 'tok-2' );

		$this->assertSame( 1, $this->query_calls_containing( 'CREATE TABLE IF NOT EXISTS' ) );
	}


	public function test_renew_own_lock_extends(): void {

		$this->db->query_queue[] = 1;

		$this->assertTrue( $this->lock->renew( 42, 'skl-rest-api', 'tok-1' ) );

		$update = $this->find_prepare( 'SET locked_until' );

		$this->assertNotNull( $update );
		$this->assertStringContainsString( 'product_id=%d AND holder=%s AND token=%s', $update['query'] );
		$this->assertStringContainsString( 'locked_until >= %d', $update['query'] );
		$this->assertContains( 42, $update['args'] );
		$this->assertContains( 'skl-rest-api', $update['args'] );
		$this->assertContains( 'tok-1', $update['args'] );
	}


	public function test_renew_foreign_or_expired_returns_false(): void {

		$this->db->query_queue[]   = 0;
		$this->db->get_row_queue[] = [
			'product_id'   => 42,
			'holder'       => 'skl-rest-api',
			'note'         => 'apply',
			'started_at'   => time() - 700,
			'locked_until' => time() - 10,
			'token'        => 'tok-1',
		];

		$this->assertFalse( $this->lock->renew( 42, 'skl-rest-api', 'tok-1' ) );
	}


	public function test_renew_empty_token_returns_false_without_query(): void {

		$this->assertFalse( $this->lock->renew( 42, 'skl-rest-api', '' ) );
		$this->assertSame( [], $this->db->query_calls );
	}


	public function test_renew_db_error_returns_false_and_logs_error(): void {

		$this->db->query_queue[] = false;

		$this->assertFalse( $this->lock->renew( 42, 'skl-rest-api', 'tok-1' ) );

		$error_logs = array_filter( $this->logs, static fn ( $log ) => 'error' === $log['level'] );

		$this->assertNotEmpty( $error_logs );
		$this->assertStringContainsString( 'renew_error', (string) array_values( $error_logs )[0]['message'] );
	}


	public function test_assert_valid_token_returns_true(): void {

		$this->db->get_row_queue[] = [
			'product_id'   => 42,
			'holder'       => 'skl-rest-api',
			'note'         => 'apply',
			'started_at'   => time(),
			'locked_until' => time() + 120,
			'token'        => 'tok-1',
		];

		$this->assertTrue( $this->lock->assert( 42, 'tok-1' ) );
	}


	public function test_assert_expired_or_wrong_token_returns_false(): void {

		$this->db->get_row_queue[] = [
			'product_id'   => 42,
			'holder'       => 'skl-rest-api',
			'note'         => 'apply',
			'started_at'   => time() - 700,
			'locked_until' => time() - 1,
			'token'        => 'tok-1',
		];

		$this->assertFalse( $this->lock->assert( 42, 'tok-1' ) );

		$this->db->get_row_queue[] = [
			'product_id'   => 42,
			'holder'       => 'skl-rest-api',
			'note'         => 'apply',
			'started_at'   => time(),
			'locked_until' => time() + 120,
			'token'        => 'tok-1',
		];

		$this->assertFalse( $this->lock->assert( 42, 'tok-other' ) );
	}


	public function test_assert_empty_token_returns_false_without_query(): void {

		$this->assertFalse( $this->lock->assert( 42, '' ) );
		$this->assertSame( [], $this->db->get_row_queue );
	}


	public function test_release_requires_holder_and_token(): void {

		$this->db->query_queue[] = 1;

		$this->lock->release( 42, 'skl-rest-api', 'tok-1' );

		$update = $this->find_prepare( "SET holder=''" );

		$this->assertNotNull( $update );
		$this->assertStringContainsString( 'product_id=%d AND holder=%s AND token=%s', $update['query'] );
		$this->assertContains( 42, $update['args'] );
		$this->assertContains( 'skl-rest-api', $update['args'] );
		$this->assertContains( 'tok-1', $update['args'] );
	}


	public function test_release_empty_token_is_noop_with_warning(): void {

		$this->lock->release( 42, 'skl-rest-api', '' );

		$this->assertSame( [], $this->db->query_calls );

		$warnings = array_filter(
			$this->logs,
			static fn ( $log ) => 'warning' === $log['level'] && false !== strpos( (string) $log['message'], 'release_empty_token' )
		);

		$this->assertNotEmpty( $warnings );
	}


	public function test_release_if_token_releases_all_holder_rows(): void {

		$this->db->query_queue[] = 2; // victim + survivor

		$this->assertTrue( $this->lock->release_if_token( 'tok-1' ) );

		$update = $this->find_prepare( "SET holder=''" );

		$this->assertNotNull( $update );
		$this->assertStringContainsString( 'WHERE token=%s AND holder', $update['query'] );
		$this->assertSame( [ 'tok-1' ], $update['args'] );

		$this->db->query_queue[] = 0;

		$this->assertFalse( $this->lock->release_if_token( 'tok-other' ) );
		$this->assertFalse( $this->lock->release_if_token( '' ) );
	}


	public function test_status_returns_holder_and_expires(): void {

		$this->db->get_row_queue[] = [
			'product_id'   => 42,
			'holder'       => 'skl-rest-api',
			'note'         => 'apply',
			'started_at'   => 1000,
			'locked_until' => time() + 100,
			'token'        => 'tok-status',
		];

		$status = $this->lock->status( 42 );

		$this->assertIsArray( $status );
		$this->assertSame( 'skl-rest-api', $status['holder'] );
		$this->assertSame( 'tok-status', $status['token'] );
		$this->assertGreaterThan( 0, $status['expires_in'] );
	}


	public function test_status_free_product_returns_null(): void {

		$this->db->get_row_queue[] = [
			'product_id'   => 42,
			'holder'       => '',
			'note'         => '',
			'started_at'   => 0,
			'locked_until' => 0,
			'token'        => '',
		];

		$this->assertNull( $this->lock->status( 42 ) );
	}


	public function test_status_db_error_returns_null_and_exposes_error(): void {

		$db = new class extends wpdb {

			public function get_row( $query = null, $output = null ) {

				$this->last_error = 'db down';

				return null;
			}
		};

		$lock = new ProductOpLock( $db, 'skl__lock_product' );

		$this->assertNull( $lock->status( 42 ) );
		$this->assertSame( 'db down', $lock->last_error() );
	}


	public function test_summary_aggregates_holders_and_oldest(): void {

		$this->prime_schema();
		$this->db->get_results_queue[] = [
			[ 'holder' => 'skl-dedup-scan', 'locked' => 12, 'oldest' => time() - 240 ],
			[ 'holder' => 'skl-title-uniq', 'locked' => 3, 'oldest' => time() - 60 ],
		];

		$summary = $this->lock->summary();

		$this->assertIsArray( $summary );
		$this->assertSame( 15, $summary['locked'] );
		$this->assertSame( [ 'skl-dedup-scan' => 12, 'skl-title-uniq' => 3 ], $summary['holders'] );
		$this->assertSame( time() - 240, $summary['oldest_started_at'] );

		$sql = $this->db->prepare_calls[1]['query'] ?? '';

		$this->assertStringContainsString( "holder <> ''", $sql );
		$this->assertStringContainsString( 'locked_until >= %d', $sql );
	}


	public function test_summary_empty_returns_zeroes(): void {

		$this->prime_schema();
		$this->db->get_results_queue[] = [];

		$summary = $this->lock->summary();

		$this->assertSame( 0, $summary['locked'] );
		$this->assertSame( [], $summary['holders'] );
		$this->assertSame( 0, $summary['oldest_started_at'] );
	}


	public function test_summary_db_error_returns_null(): void {

		$this->prime_schema();

		$db = new class extends wpdb {

			public $prefix = 'wp_';

			public $last_error = '';

			public function prepare( $query, ...$args ) {

				return $query;
			}

			public function get_charset_collate() {

				return '';
			}

			public function query( $query ) {

				return 0;
			}

			public function get_results( $query = null, $output = null ) {

				$this->last_error = 'summary boom';

				return null;
			}

			public function get_var( $query = null ) {

				return null;
			}
		};

		$lock = new ProductOpLock( $db, 'skl__lock_product' );

		$this->assertNull( $lock->summary() );
		$this->assertSame( 'summary boom', $lock->last_error() );
	}


	public function test_expired_rows_pruned_on_schema_ensure(): void {

		$this->prime_schema();

		$this->lock->ensure_schema();

		$deletes = array_values(
			array_filter(
				$this->db->prepare_calls,
				static fn ( $call ) => false !== strpos( (string) ( $call['query'] ?? '' ), 'DELETE FROM' )
			)
		);

		$this->assertNotEmpty( $deletes );
		$this->assertStringContainsString( "holder <> ''", $deletes[0]['query'] );
		$this->assertStringContainsString( 'locked_until < %d', $deletes[0]['query'] );
	}
}
