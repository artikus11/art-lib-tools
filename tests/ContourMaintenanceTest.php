<?php

namespace Art\LibTools\Tests;

use Art\LibTools\ContourMaintenance;
use Mockery;
use WP_Mock;

class ContourMaintenanceTest extends TestCase {

	/**
	 * @var array<string, mixed>
	 */
	private array $options = [];

	/**
	 * @var array<int, array{level: string, message: mixed, context: array<string, mixed>}>
	 */
	private array $logs = [];


	public function setUp(): void {

		parent::setUp();

		$this->options = [];
		$this->logs    = [];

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

		$options = &$this->options;

		WP_Mock::userFunction(
			'get_option',
			[
				'return' => static function ( $key, $default = false ) use ( &$options ) {
					return $options[ $key ] ?? $default;
				},
			]
		);

		WP_Mock::userFunction(
			'update_option',
			[
				'return' => static function ( $key, $value, $autoload = null ) use ( &$options ) {
					$options[ $key ] = $value;

					return true;
				},
			]
		);

		WP_Mock::userFunction(
			'delete_option',
			[
				'return' => static function ( $key ) use ( &$options ) {
					$deleted = array_key_exists( $key, $options );

					unset( $options[ $key ] );

					return $deleted;
				},
			]
		);
	}


	public function test_enable_sets_active_state_with_ttl(): void {

		$before = time();

		$this->assertTrue( ContourMaintenance::enable( 'bulk merge', 1800 ) );

		$state = $this->options['skl_contour_maintenance'];

		$this->assertTrue( $state['enabled'] );
		$this->assertSame( 'bulk merge', $state['reason'] );
		$this->assertGreaterThanOrEqual( $before + 1800, $state['until'] );

		$this->assertTrue( ContourMaintenance::is_active() );
		$this->assertSame( 'bulk merge', ContourMaintenance::reason() );
		$this->assertGreaterThan( 0, ContourMaintenance::until() );
	}


	public function test_ttl_is_clamped_to_minimum(): void {

		ContourMaintenance::enable( 'short', 5 );

		$state = $this->options['skl_contour_maintenance'];

		$this->assertGreaterThanOrEqual( time() + ContourMaintenance::MIN_TTL, $state['until'] );
	}


	public function test_repeated_enable_preserves_original_reason_and_enabled_at(): void {

		ContourMaintenance::enable( 'первая причина', 600 );

		$state = $this->options['skl_contour_maintenance'];
		$enabled_at = $state['enabled_at'];

		ContourMaintenance::enable( 'вторая причина', 600 );

		$state = $this->options['skl_contour_maintenance'];

		$this->assertSame( $enabled_at, $state['enabled_at'] );
		$this->assertSame( 'первая причина', $state['reason'] );
	}


	public function test_disable_clears_state_and_is_idempotent(): void {

		ContourMaintenance::enable( 'test' );

		$this->assertTrue( ContourMaintenance::disable() );
		$this->assertFalse( ContourMaintenance::is_active() );

		// Повторный disable — no-op, но без ошибок.
		$this->assertFalse( ContourMaintenance::disable() );
	}


	public function test_expired_ttl_is_not_active(): void {

		$this->options['skl_contour_maintenance'] = [
			'enabled'      => true,
			'reason'       => 'stale',
			'enabled_at'   => time() - 7200,
			'heartbeat_at' => time() - 7200,
			'until'        => time() - 60,
		];

		$this->assertFalse( ContourMaintenance::is_active() );
		$this->assertSame( 0, ContourMaintenance::until() );
		$this->assertSame( '', ContourMaintenance::reason() );
		$this->assertNull( ContourMaintenance::details() );
	}


	public function test_heartbeat_extends_ttl_of_active_mode(): void {

		ContourMaintenance::enable( 'heartbeat test', 600 );

		$state = $this->options['skl_contour_maintenance'];

		// Симулируем прошедшее время: until остался, but heartbeat двигает.
		$state['until'] = time() + 60;
		$this->options['skl_contour_maintenance'] = $state;

		$this->assertTrue( ContourMaintenance::heartbeat( 600 ) );

		$state = $this->options['skl_contour_maintenance'];

		$this->assertGreaterThanOrEqual( time() + 600, $state['until'] );
		$this->assertGreaterThanOrEqual( time() - 5, $state['heartbeat_at'] );
	}


	public function test_heartbeat_of_inactive_mode_is_noop(): void {

		$this->assertFalse( ContourMaintenance::heartbeat() );
		$this->assertArrayNotHasKey( 'skl_contour_maintenance', $this->options );
	}


	public function test_details_returns_active_summary(): void {

		ContourMaintenance::enable( 'DDL', 1200 );

		$details = ContourMaintenance::details();

		$this->assertIsArray( $details );
		$this->assertTrue( $details['active'] );
		$this->assertSame( 'option', $details['source'] );
		$this->assertSame( 'DDL', $details['reason'] );
		$this->assertGreaterThan( 0, $details['expires_in'] );
		$this->assertGreaterThan( 0, $details['until'] );
	}


	public function test_details_null_when_inactive(): void {

		$this->assertNull( ContourMaintenance::details() );
	}
}
