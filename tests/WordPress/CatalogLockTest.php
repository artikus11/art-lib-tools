<?php

namespace Art\LibTools\Tests\WordPress;

use Art\LibTools\Tests\TestCase;
use Art\LibTools\WordPress\CatalogLock;
use Mockery;
use ReflectionProperty;
use wpdb;
use WP_Mock;

class CatalogLockTest extends TestCase {

	private wpdb $db;

	private CatalogLock $lock;

	private int $schema_option = 2;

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

		$this->schema_option   = 2;
		$this->logs            = [];
		$this->updated_options = [];

		$this->db   = new wpdb();
		$this->lock = new CatalogLock( $this->db, 'skl_catalog_lock' );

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
					if ( 'art_lib_tools_catalog_lock_schema' === $key ) {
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
					if ( 'art_lib_tools_catalog_lock_schema' === $key ) {
						$option = (int) $value;
					}

					$saved[ $key ] = $value;

					return true;
				},
			]
		);

		$this->reset_legacy_checked();
	}


	public function tearDown(): void {

		$this->reset_legacy_checked();

		parent::tearDown();
	}


	private function reset_legacy_checked(): void {

		$prop = new ReflectionProperty( CatalogLock::class, 'legacy_checked' );
		$prop->setAccessible( true );
		$prop->setValue( null, false );
	}


	private function prime_schema_with_token(): void {

		$this->db->query_queue[]     = 0; // CREATE TABLE IF NOT EXISTS
		$this->db->get_var_queue[]   = 'token';
	}


	private function prime_free_acquire(): void {

		$this->prime_schema_with_token();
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

		$result = $this->lock->try_acquire( 'skl-title-uniq', 'scan_42', 600, 'tok-1' );

		$this->assertTrue( $result['acquired'] );
		$this->assertSame( 'acquired', $result['status'] );
		$this->assertSame( 'tok-1', $result['token'] );
		$this->assertSame( 'tok-1', $this->lock->last_token() );
		$this->assertSame( '', $result['error'] );
		$this->assertNull( $result['busy'] );

		$insert = $this->find_prepare( 'INSERT IGNORE' );
		$update = $this->prepare_calls_containing( 'UPDATE' );

		$this->assertNotNull( $insert );
		$this->assertStringContainsString( 'token', $insert['query'] );

		$capture = $update[0];

		$this->assertStringContainsString( 'holder=%s', $capture['query'] );
		$this->assertStringContainsString( 'token=%s', $capture['query'] );
		$this->assertStringContainsString( 'locked_until < %d', $capture['query'] );
		$this->assertStringContainsString( '(holder=%s AND token=%s)', $capture['query'] );
		$this->assertStringNotContainsString( "OR token=''", $capture['query'] );
		$this->assertStringNotContainsString( 'OR holder=%s OR', $capture['query'] );
		$this->assertContains( 'skl-title-uniq', $capture['args'] );
		$this->assertContains( 'scan_42', $capture['args'] );
		$this->assertContains( 'tok-1', $capture['args'] );
	}


	public function test_try_acquire_generates_token_when_null(): void {

		$this->prime_free_acquire();

		$result = $this->lock->try_acquire( 'skl-title-uniq' );

		$this->assertTrue( $result['acquired'] );
		$this->assertSame( 32, strlen( $result['token'] ) );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $result['token'] );
	}


	public function test_ttl_is_clamped_to_minimum(): void {

		$this->prime_free_acquire();

		$before = time();
		$this->lock->try_acquire( 'skl-title-uniq', 'scan_1', 5, 'tok-min' );

		$updates = $this->prepare_calls_containing( 'UPDATE' );
		$args    = $updates[0]['args'];

		// args: holder, note, token, started_at, locked_until, now, holder, token
		$this->assertGreaterThanOrEqual( $before + CatalogLock::MIN_TTL, (int) $args[4] );
		$this->assertLessThanOrEqual( time() + CatalogLock::MIN_TTL, (int) $args[4] );
	}


	public function test_same_holder_with_different_token_is_busy(): void {

		$this->prime_schema_with_token();
		$this->db->query_queue[]     = 0; // INSERT IGNORE
		$this->db->query_queue[]     = 0; // UPDATE affected=0
		$this->db->get_row_queue[]   = [
			'holder'       => 'skl-title-uniq',
			'note'         => 'scan_1',
			'started_at'   => time() - 10,
			'locked_until' => time() + 590,
			'token'        => 'other-token',
		];

		$result = $this->lock->try_acquire( 'skl-title-uniq', 'scan_2', 600, 'new-token' );

		$this->assertSame( 'busy', $result['status'] );
		$this->assertFalse( $result['acquired'] );
		$this->assertSame( '', $result['token'] );
		$this->assertIsArray( $result['busy'] );
		$this->assertSame( 'skl-title-uniq', $result['busy']['holder'] );
		$this->assertSame( 'other-token', $result['busy']['token'] );
	}


	public function test_same_holder_and_token_is_idempotent_success(): void {

		$this->prime_schema_with_token();
		$this->db->query_queue[] = 0; // INSERT IGNORE
		$this->db->query_queue[] = 1; // UPDATE affected=1

		$result = $this->lock->try_acquire( 'skl-title-uniq', 'scan_1', 600, 'tok-same' );

		$this->assertTrue( $result['acquired'] );
		$this->assertSame( 'tok-same', $result['token'] );
	}


	public function test_same_holder_and_token_with_zero_affected_rechecks_row(): void {

		$this->prime_schema_with_token();
		$this->db->query_queue[]   = 0; // INSERT IGNORE
		$this->db->query_queue[]   = 0; // UPDATE affected=0 (same values in same second)
		$this->db->get_row_queue[] = [
			'holder'       => 'skl-title-uniq',
			'note'         => 'scan_1',
			'started_at'   => time(),
			'locked_until' => time() + 600,
			'token'        => 'tok-same',
		];

		$result = $this->lock->try_acquire( 'skl-title-uniq', 'scan_1', 600, 'tok-same' );

		$this->assertTrue( $result['acquired'] );
		$this->assertSame( 'tok-same', $result['token'] );
	}


	public function test_legacy_lock_with_empty_token_and_active_ttl_is_busy(): void {

		$this->prime_schema_with_token();
		$this->db->query_queue[]   = 0; // INSERT IGNORE
		$this->db->query_queue[]   = 0; // UPDATE affected=0
		$this->db->get_row_queue[] = [
			'holder'       => 'skl-dedup-scan',
			'note'         => 'legacy_scan',
			'started_at'   => time() - 30,
			'locked_until' => time() + 300,
			'token'        => '',
		];

		$result = $this->lock->try_acquire( 'skl-title-uniq', 'scan_42', 600, 'new-token' );

		$this->assertSame( 'busy', $result['status'] );
		$this->assertFalse( $result['acquired'] );
		$this->assertTrue( $result['busy']['legacy'] );

		$legacy_logs = array_filter(
			$this->logs,
			static fn ( $log ) => false !== strpos( (string) $log['message'], 'catalog_lock_legacy_busy' )
		);

		$this->assertNotEmpty( $legacy_logs );
		$this->assertSame( 'warning', array_values( $legacy_logs )[0]['level'] );
	}


	public function test_expired_legacy_lock_can_be_acquired(): void {

		$this->prime_schema_with_token();
		$this->db->query_queue[] = 0; // INSERT IGNORE
		$this->db->query_queue[] = 1; // UPDATE affected=1 (locked_until < now)

		$result = $this->lock->try_acquire( 'skl-title-uniq', 'scan_42', 600, 'new-token' );

		$this->assertTrue( $result['acquired'] );
		$this->assertSame( 'new-token', $result['token'] );
	}


	public function test_acquire_insert_error_returns_error_not_null(): void {

		$this->prime_schema_with_token();
		$this->db->query_queue[] = false; // INSERT IGNORE fails

		$result = $this->lock->try_acquire( 'skl-title-uniq', 'scan_42' );

		$this->assertSame( 'error', $result['status'] );
		$this->assertFalse( $result['acquired'] );
		$this->assertNotSame( '', $result['error'] );
	}


	public function test_acquire_bc_error_after_first_failure(): void {

		$this->prime_schema_with_token();
		$this->db->query_queue[] = false;

		$bc = $this->lock->acquire( 'skl-title-uniq', 'scan_42' );

		$this->assertIsArray( $bc );
		$this->assertArrayHasKey( 'error', $bc );
		$this->assertNotSame( '', $bc['error'] );
	}


	public function test_acquire_update_error_returns_error(): void {

		$this->prime_schema_with_token();
		$this->db->query_queue[] = 0;     // INSERT IGNORE ok
		$this->db->query_queue[] = false; // UPDATE fails

		$result = $this->lock->try_acquire( 'skl-title-uniq', 'scan_42' );

		$this->assertSame( 'error', $result['status'] );
		$this->assertFalse( $result['acquired'] );
		$this->assertNotSame( '', $result['error'] );
	}


	public function test_acquire_select_error_after_zero_affected_returns_error_not_busy(): void {

		$db = new class extends wpdb {

			public function get_row( $query = null, $output = null ) {

				$this->last_error = 'select failed';

				return null;
			}
		};

		$db->query_queue[]   = 0; // CREATE
		$db->get_var_queue[] = 'token';
		$db->query_queue[]   = 0; // INSERT IGNORE
		$db->query_queue[]   = 0; // UPDATE affected=0

		$lock = new CatalogLock( $db, 'skl_catalog_lock' );

		$result = $lock->try_acquire( 'skl-title-uniq', 'scan_42' );

		$this->assertSame( 'error', $result['status'] );
		$this->assertFalse( $result['acquired'] );
		$this->assertStringContainsString( 'select failed', $result['error'] );
	}


	public function test_ensure_schema_create_failure_returns_error(): void {

		$this->db->query_queue[] = false; // CREATE fails

		$result = $this->lock->try_acquire( 'skl-title-uniq', 'scan_42' );

		$this->assertSame( 'error', $result['status'] );
		$this->assertFalse( $result['acquired'] );
		$this->assertNotSame( '', $result['error'] );
		$this->assertSame( 0, $this->query_calls_containing( 'INSERT IGNORE' ) );
	}


	public function test_ensure_schema_alter_failure_returns_error(): void {

		$this->schema_option = 0;

		$this->db->query_queue[] = 0;     // CREATE ok
		$this->db->get_var_queue[] = null; // column token отсутствует
		$this->db->query_queue[] = false; // ALTER fails

		$result = $this->lock->try_acquire( 'skl-title-uniq', 'scan_42' );

		$this->assertSame( 'error', $result['status'] );
		$this->assertFalse( $result['acquired'] );
		$this->assertStringContainsString( 'alter', strtolower( $result['error'] ) );
		$this->assertSame( 0, $this->query_calls_containing( 'INSERT IGNORE' ) );
	}


	public function test_schema_migration_adds_token_column_once(): void {

		$this->schema_option = 0;

		$this->db->query_queue[]   = 0;     // CREATE #1
		$this->db->get_var_queue[] = null;  // токена нет
		$this->db->query_queue[]   = 0;     // ALTER ok

		$first = new CatalogLock( $this->db, 'skl_catalog_lock' );

		$this->assertTrue( $first->ensure_schema() );
		$this->assertSame( 2, $this->schema_option );
		$this->assertArrayHasKey( 'art_lib_tools_catalog_lock_schema', $this->updated_options );
		$this->assertSame( 2, $this->updated_options['art_lib_tools_catalog_lock_schema'] );

		// Второй инстанс: опция уже 2, колонка есть — ALTER не выполняется.
		$this->db->query_queue[]   = 0;       // CREATE #2
		$this->db->get_var_queue[] = 'token'; // колонка есть

		$second = new CatalogLock( $this->db, 'skl_catalog_lock' );

		$this->assertTrue( $second->ensure_schema() );
		$this->assertSame( 1, $this->query_calls_containing( 'ALTER TABLE' ) );
		$this->assertSame( 2, $this->query_calls_containing( 'CREATE TABLE IF NOT EXISTS' ) );

		// Повторный вызов на том же инстансе — DDL не повторяется.
		$this->assertTrue( $first->ensure_schema() );
		$this->assertSame( 1, $this->query_calls_containing( 'ALTER TABLE' ) );
	}


	public function test_ensure_schema_runs_once_per_instance(): void {

		$this->prime_free_acquire();

		$this->lock->try_acquire( 'skl-title-uniq', 'scan_1', 600, 'tok-1' );

		$this->db->query_queue[] = 0; // INSERT IGNORE
		$this->db->query_queue[] = 1; // UPDATE

		$this->lock->try_acquire( 'skl-title-uniq', 'scan_2', 600, 'tok-2' );

		$this->assertSame( 1, $this->query_calls_containing( 'CREATE TABLE IF NOT EXISTS' ) );
	}


	public function test_legacy_table_rename_preserved(): void {

		$this->db->get_var_queue[] = 'wp_skl_catalog_lock'; // legacy exists
		$this->db->get_var_queue[] = null;                  // canonical missing
		$this->db->query_queue[]   = 0;                     // RENAME ok
		$this->db->query_queue[]   = 0;                     // CREATE
		$this->db->get_var_queue[] = 'token';               // column exists

		$lock = new CatalogLock( $this->db );

		$this->assertTrue( $lock->ensure_schema() );

		$rename_index = null;
		$create_index = null;

		foreach ( $this->db->query_calls as $index => $call ) {
			if ( is_string( $call ) && false !== strpos( $call, 'RENAME TABLE' ) && null === $rename_index ) {
				$rename_index = $index;
			}

			if ( is_string( $call ) && false !== strpos( $call, 'CREATE TABLE IF NOT EXISTS' ) && null === $create_index ) {
				$create_index = $index;
			}
		}

		$this->assertNotNull( $rename_index );
		$this->assertNotNull( $create_index );
		$this->assertLessThan( $create_index, $rename_index );
		$this->assertStringContainsString( 'wp_skl_catalog_lock', $this->db->query_calls[ $rename_index ] );
		$this->assertStringContainsString( 'wp_skl__lock_catalog', $this->db->query_calls[ $rename_index ] );
	}


	public function test_status_returns_token_expires_and_legacy_flag(): void {

		$this->db->get_row_queue[] = [
			'holder'       => 'skl-title-uniq',
			'note'         => 'scan_42',
			'started_at'   => 1000,
			'locked_until' => time() + 100,
			'token'        => 'tok-status',
		];

		$status = $this->lock->status();

		$this->assertIsArray( $status );
		$this->assertSame( 'skl-title-uniq', $status['holder'] );
		$this->assertSame( 'tok-status', $status['token'] );
		$this->assertFalse( $status['legacy'] );
		$this->assertArrayHasKey( 'expires_in', $status );
		$this->assertGreaterThan( 0, $status['expires_in'] );
	}


	public function test_status_marks_active_legacy_lock(): void {

		$this->db->get_row_queue[] = [
			'holder'       => 'skl-dedup-scan',
			'note'         => 'legacy',
			'started_at'   => time() - 5,
			'locked_until' => time() + 100,
			'token'        => '',
		];

		$status = $this->lock->status();

		$this->assertIsArray( $status );
		$this->assertTrue( $status['legacy'] );
		$this->assertSame( '', $status['token'] );
	}


	public function test_status_empty_returns_null(): void {

		$this->db->get_row_queue[] = null;

		$this->assertNull( $this->lock->status() );
	}


	public function test_status_db_error_returns_null_and_exposes_error(): void {

		$db = new class extends wpdb {

			public function get_row( $query = null, $output = null ) {

				$this->last_error = 'db down';

				return null;
			}
		};

		$lock = new CatalogLock( $db, 'skl_catalog_lock' );

		$this->assertNull( $lock->status() );
		$this->assertSame( 'db down', $lock->last_error() );
	}


	public function test_acquire_busy_returns_status_array(): void {

		$this->prime_schema_with_token();
		$this->db->query_queue[]   = 0;
		$this->db->query_queue[]   = 0;
		$this->db->get_row_queue[] = [
			'holder'       => 'skl-dedup-scan',
			'note'         => 'scan_7',
			'started_at'   => 1000,
			'locked_until' => PHP_INT_MAX,
			'token'        => 'other',
		];

		$result = $this->lock->acquire( 'skl-title-uniq', 'scan_42' );

		$this->assertIsArray( $result );
		$this->assertSame( 'skl-dedup-scan', $result['holder'] );
		$this->assertSame( 'scan_7', $result['note'] );
	}


	public function test_renew_own_lock_extends(): void {

		$this->db->query_queue[] = 1;

		$this->assertTrue( $this->lock->renew( 'skl-title-uniq', 'tok-1' ) );

		$update = $this->find_prepare( 'SET locked_until' );

		$this->assertNotNull( $update );
		$this->assertStringContainsString( 'holder=%s AND token=%s', $update['query'] );
		$this->assertStringContainsString( 'locked_until >= %d', $update['query'] );
		$this->assertContains( 'skl-title-uniq', $update['args'] );
		$this->assertContains( 'tok-1', $update['args'] );
	}


	public function test_renew_same_second_zero_affected_rechecks_row(): void {

		$this->db->query_queue[]   = 0;
		$this->db->get_row_queue[] = [
			'holder'       => 'skl-title-uniq',
			'note'         => 'scan_1',
			'started_at'   => time(),
			'locked_until' => time() + 600,
			'token'        => 'tok-1',
		];

		$this->assertTrue( $this->lock->renew( 'skl-title-uniq', 'tok-1' ) );
	}


	public function test_renew_foreign_or_expired_returns_false(): void {

		$this->db->query_queue[]   = 0;
		$this->db->get_row_queue[] = [
			'holder'       => 'skl-title-uniq',
			'note'         => 'scan_1',
			'started_at'   => time() - 700,
			'locked_until' => time() - 10,
			'token'        => 'tok-1',
		];

		$this->assertFalse( $this->lock->renew( 'skl-title-uniq', 'tok-1' ) );
	}


	public function test_renew_db_error_returns_false_and_logs_error(): void {

		$this->db->query_queue[] = false;

		$this->assertFalse( $this->lock->renew( 'skl-title-uniq', 'tok-1' ) );

		$error_logs = array_filter( $this->logs, static fn ( $log ) => 'error' === $log['level'] );

		$this->assertNotEmpty( $error_logs );
		$this->assertStringContainsString( 'renew_error', (string) array_values( $error_logs )[0]['message'] );
	}


	public function test_renew_empty_token_returns_false_without_query(): void {

		$this->assertFalse( $this->lock->renew( 'skl-title-uniq', '' ) );
		$this->assertSame( [], $this->db->query_calls );
	}


	public function test_assert_valid_token_returns_true(): void {

		$this->db->get_row_queue[] = [
			'holder'       => 'skl-title-uniq',
			'note'         => 'scan_1',
			'started_at'   => time(),
			'locked_until' => time() + 600,
			'token'        => 'tok-1',
		];

		$this->assertTrue( $this->lock->assert( 'tok-1' ) );
	}


	public function test_assert_expired_or_wrong_token_returns_false(): void {

		$this->db->get_row_queue[] = [
			'holder'       => 'skl-title-uniq',
			'note'         => 'scan_1',
			'started_at'   => time() - 700,
			'locked_until' => time() - 1,
			'token'        => 'tok-1',
		];

		$this->assertFalse( $this->lock->assert( 'tok-1' ) );

		$this->db->get_row_queue[] = [
			'holder'       => 'skl-title-uniq',
			'note'         => 'scan_1',
			'started_at'   => time(),
			'locked_until' => time() + 600,
			'token'        => 'tok-1',
		];

		$this->assertFalse( $this->lock->assert( 'tok-other' ) );
	}


	public function test_assert_empty_token_returns_false_without_query(): void {

		$this->assertFalse( $this->lock->assert( '' ) );
		$this->assertSame( [], $this->db->get_row_queue );
	}


	public function test_assert_db_error_returns_false_and_logs_error(): void {

		$db = new class extends wpdb {

			public function get_row( $query = null, $output = null ) {

				$this->last_error = 'select boom';

				return null;
			}
		};

		$lock = new CatalogLock( $db, 'skl_catalog_lock' );

		$this->assertFalse( $lock->assert( 'tok-1' ) );

		$error_logs = array_filter( $this->logs, static fn ( $log ) => 'error' === $log['level'] );

		$this->assertNotEmpty( $error_logs );
		$this->assertStringContainsString( 'assert_error', (string) array_values( $error_logs )[0]['message'] );
	}


	public function test_release_requires_holder_and_token(): void {

		$this->db->query_queue[] = 1;

		$this->lock->release( 'skl-title-uniq', 'tok-1' );

		$update = $this->find_prepare( "SET holder=''" );

		$this->assertNotNull( $update );
		$this->assertStringContainsString( 'holder=%s AND token=%s', $update['query'] );
		$this->assertContains( 'skl-title-uniq', $update['args'] );
		$this->assertContains( 'tok-1', $update['args'] );
	}


	public function test_release_empty_token_is_noop_with_warning(): void {

		$this->lock->release( 'skl-title-uniq', '' );

		$this->assertSame( [], $this->db->query_calls );

		$warnings = array_filter(
			$this->logs,
			static fn ( $log ) => 'warning' === $log['level'] && false !== strpos( (string) $log['message'], 'release_empty_token' )
		);

		$this->assertNotEmpty( $warnings );
	}


	public function test_release_wrong_token_update_matches_nothing(): void {

		$this->db->query_queue[] = 0;

		$this->lock->release( 'skl-title-uniq', 'wrong-token' );

		$update = $this->find_prepare( "SET holder=''" );

		$this->assertNotNull( $update );
		$this->assertStringContainsString( 'WHERE id=1 AND holder=%s AND token=%s', $update['query'] );
	}


	public function test_release_db_error_logs_error(): void {

		$this->db->query_queue[] = false;

		$this->lock->release( 'skl-title-uniq', 'tok-1' );

		$error_logs = array_filter( $this->logs, static fn ( $log ) => 'error' === $log['level'] );

		$this->assertNotEmpty( $error_logs );
		$this->assertStringContainsString( 'release_error', (string) array_values( $error_logs )[0]['message'] );
	}


	public function test_release_if_token_removes_only_matching(): void {

		$this->db->query_queue[] = 1;

		$this->assertTrue( $this->lock->release_if_token( 'tok-1' ) );

		$update = $this->find_prepare( "SET holder=''" );

		$this->assertNotNull( $update );
		$this->assertStringContainsString( "WHERE id=1 AND token=%s AND holder <> ''", $update['query'] );
		$this->assertSame( [ 'tok-1' ], $update['args'] );


		$this->db->query_queue[] = 0;

		$this->assertFalse( $this->lock->release_if_token( 'tok-other' ) );
		$this->assertFalse( $this->lock->release_if_token( '' ) );
	}


	public function test_release_if_token_db_error_returns_false_and_logs(): void {

		$this->db->query_queue[] = false;

		$this->assertFalse( $this->lock->release_if_token( 'tok-1' ) );

		$error_logs = array_filter( $this->logs, static fn ( $log ) => 'error' === $log['level'] );

		$this->assertNotEmpty( $error_logs );
	}


	public function test_force_release_clears_and_logs_masked_token(): void {

		$this->db->get_row_queue[] = [
			'holder'       => 'skl-dedup-scan',
			'note'         => 'purge_1',
			'started_at'   => time() - 10,
			'locked_until' => time() + 100,
			'token'        => 'abcdef1234567890abcdef1234567890',
		];
		$this->db->query_queue[] = 1;

		$this->assertTrue( $this->lock->force_release( 'manual admin' ) );

		$updates = array_values(
			array_filter(
				$this->db->query_calls,
				static fn ( $call ) => is_string( $call ) && false !== strpos( $call, 'UPDATE' )
			)
		);

		$this->assertNotEmpty( $updates );
		$this->assertStringContainsString( "SET holder=''", $updates[0] );
		$this->assertStringNotContainsString( 'WHERE id=1 AND holder', $updates[0] );

		$force_logs = array_filter(
			$this->logs,
			static fn ( $log ) => false !== strpos( (string) $log['message'], 'force_release' )
		);

		$this->assertNotEmpty( $force_logs );
		$log = array_values( $force_logs )[0];
		$this->assertStringContainsString( 'skl-dedup-scan', (string) $log['message'] );
		$this->assertStringContainsString( 'abcdef', (string) $log['message'] );
		$this->assertStringNotContainsString( 'abcdef1234567890abcdef1234567890', (string) $log['message'] );
	}


	public function test_force_release_db_error_returns_false(): void {

		$db = new class extends wpdb {

			public function query( $query ) {

				$this->query_calls[] = $query;
				$this->last_error    = 'update failed';

				return false;
			}
		};

		$lock = new CatalogLock( $db, 'skl_catalog_lock' );

		$this->assertFalse( $lock->force_release() );
	}


	public function test_old_touch_and_single_arg_release_are_removed(): void {

		$this->assertFalse( method_exists( $this->lock, 'touch' ) );

		$method = new \ReflectionMethod( CatalogLock::class, 'release' );

		$this->assertSame( 2, $method->getNumberOfRequiredParameters() );
		$this->assertSame( 600, CatalogLock::DEFAULT_TTL );
		$this->assertSame( 30, CatalogLock::MIN_TTL );
	}
}
