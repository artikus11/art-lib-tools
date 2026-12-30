<?php

namespace Art\LibTools\Tests;

use Art\LibTools\ContourRetryPolicy;
use WP_Mock;

class ContourRetryPolicyTest extends TestCase {

	private const DEFAULTS = [
		'stale_seconds'     => 600,
		'backoff'           => 300,
		'max_attempts'      => 5,
		'worker_budget'     => 240,
		'http_timeout'      => 30,
		'watchdog_interval' => 300,
	];

	private const FILTER_TAG = 'skl_contour_retry_policy';


	public function test_defaults_match_adr_0016_contract(): void {

		WP_Mock::onFilter( self::FILTER_TAG )->with( self::DEFAULTS )->reply( self::DEFAULTS );

		$policy = ContourRetryPolicy::all();

		$this->assertSame( 600, $policy['stale_seconds'] );
		$this->assertSame( 300, $policy['backoff'] );
		$this->assertSame( 5, $policy['max_attempts'] );
		$this->assertSame( 240, $policy['worker_budget'] );
		$this->assertSame( 30, $policy['http_timeout'] );
		$this->assertSame( 300, $policy['watchdog_interval'] );

		// Worker-бюджет всегда меньше claim AS (300 с).
		$this->assertLessThan( 300, $policy['worker_budget'] );
	}


	public function test_filter_overrides_values(): void {

		WP_Mock::onFilter( self::FILTER_TAG )->with( self::DEFAULTS )->reply(
			array_merge( self::DEFAULTS, [ 'max_attempts' => 10, 'backoff' => 120 ] )
		);

		$policy = ContourRetryPolicy::all();

		$this->assertSame( 10, $policy['max_attempts'] );
		$this->assertSame( 120, $policy['backoff'] );
		$this->assertSame( 600, $policy['stale_seconds'] );
	}


	public function test_filter_unknown_keys_and_invalid_values_are_dropped_or_clamped(): void {

		WP_Mock::onFilter( self::FILTER_TAG )->with( self::DEFAULTS )->reply(
			array_merge(
				self::DEFAULTS,
				[
					'unknown_key'  => 42,
					'max_attempts' => 0,
					'http_timeout' => -5,
				]
			)
		);

		$policy = ContourRetryPolicy::all();

		$this->assertArrayNotHasKey( 'unknown_key', $policy );
		$this->assertSame( 1, $policy['max_attempts'] );
		$this->assertSame( 1, $policy['http_timeout'] );
	}


	public function test_filter_non_array_returns_defaults(): void {

		WP_Mock::onFilter( self::FILTER_TAG )->with( self::DEFAULTS )->reply( 'garbage' );

		$policy = ContourRetryPolicy::all();

		$this->assertSame( 600, $policy['stale_seconds'] );
		$this->assertSame( 300, $policy['backoff'] );
	}


	public function test_get_returns_single_value(): void {

		WP_Mock::onFilter( self::FILTER_TAG )->with( self::DEFAULTS )->reply( self::DEFAULTS );

		$this->assertSame( 600, ContourRetryPolicy::get( 'stale_seconds' ) );
		$this->assertSame( 5, ContourRetryPolicy::get( 'max_attempts' ) );
	}
}
