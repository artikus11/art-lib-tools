<?php

namespace Art\LibTools\Tests;

use Art\LibTools\ContourRole;
use WP_Mock;

class ContourRoleTest extends TestCase {

	/**
	 * @var array<string, mixed>
	 */
	private array $options = [];

	private string $environment = 'local';


	public function setUp(): void {

		parent::setUp();

		$this->options = [];

		$options     = &$this->options;
		$environment = &$this->environment;

		WP_Mock::userFunction(
			'get_option',
			[
				'return' => static function ( $key, $default = false ) use ( &$options ) {
					return $options[ $key ] ?? $default;
				},
			]
		);

		WP_Mock::userFunction(
			'wp_get_environment_type',
			[
				'return' => static function () use ( &$environment ) {
					return $environment;
				},
			]
		);
	}


	public function test_option_fallback_is_honoured_in_local_environment(): void {

		$this->options['skl_contour_role'] = 'donor';

		$this->assertTrue( ContourRole::is_donor() );
		$this->assertFalse( ContourRole::is_satellite() );
		$this->assertSame( 'option', ContourRole::role_source() );

		$this->options['skl_contour_role'] = 'satellite';

		$this->assertTrue( ContourRole::is_satellite() );
	}


	public function test_option_fallback_is_ignored_outside_local(): void {

		$this->environment                   = 'production';
		$this->options['skl_contour_role'] = 'donor';

		$this->assertFalse( ContourRole::is_donor() );
		$this->assertSame( 'default', ContourRole::role_source() );
	}


	public function test_without_option_defaults_to_satellite(): void {

		$this->assertTrue( ContourRole::is_satellite() );
		$this->assertFalse( ContourRole::is_donor() );
		$this->assertSame( 'default', ContourRole::role_source() );
	}


	public function test_unknown_option_value_falls_back_to_satellite(): void {

		$this->options['skl_contour_role'] = 'hub';

		$this->assertTrue( ContourRole::is_satellite() );
		$this->assertSame( 'default', ContourRole::role_source() );
	}


	public function test_role_normalizes_case_and_whitespace(): void {

		$this->options['skl_contour_role'] = ' Donor ';

		$this->assertTrue( ContourRole::is_donor() );
	}


	public function test_role_constant_is_used_when_defined(): void {

		if ( defined( 'SKL_CONTOUR_ROLE' ) ) {
			$this->markTestSkipped( 'SKL_CONTOUR_ROLE уже определён в этом процессе.' );
		}

		define( 'SKL_CONTOUR_ROLE', 'donor' );

		$this->options['skl_contour_role'] = 'satellite';

		$this->assertTrue( ContourRole::is_donor() );
		$this->assertSame( 'constant', ContourRole::role_source() );
	}
}
