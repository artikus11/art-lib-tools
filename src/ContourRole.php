<?php

namespace Art\LibTools;

/**
 * Роль сайта в товарном контуре (ADR-0016 §1).
 *
 * Единый источник роли — константа сайта `SKL_CONTOUR_ROLE` (`donor` | `satellite`),
 * задаётся в `wp-config.php`. Для локальной разработки допустим фолбэк на опцию
 * с явной пометкой `role_source=option`; в проде опция игнорируется — роль
 * задаётся только константой.
 */
final class ContourRole {

	public const ROLE_DONOR     = 'donor';
	public const ROLE_SATELLITE = 'satellite';

	public const SOURCE_CONSTANT = 'constant';
	public const SOURCE_OPTION   = 'option';
	public const SOURCE_DEFAULT  = 'default';

	public const OPTION_NAME = 'skl_contour_role';


	/**
	 * Роль сайта: 'donor' | 'satellite'. Неизвестное значение константы
	 * трактуется как 'satellite' (fail-safe: донорские подсистемы выключены).
	 */
	public static function role(): string {

		$role = defined( 'SKL_CONTOUR_ROLE' ) ? strtolower( trim( (string) constant( 'SKL_CONTOUR_ROLE' ) ) ) : '';

		if ( in_array( $role, [ self::ROLE_DONOR, self::ROLE_SATELLITE ], true ) ) {
			return $role;
		}

		// Фолбэк на опцию — только для локальной разработки.
		if ( self::is_local_environment() ) {
			$option = strtolower( trim( (string) get_option( self::OPTION_NAME, '' ) ) );

			if ( in_array( $option, [ self::ROLE_DONOR, self::ROLE_SATELLITE ], true ) ) {
				return $option;
			}
		}

		return self::ROLE_SATELLITE;
	}


	/**
	 * Источник роли: `constant` | `option` | `default`.
	 */
	public static function role_source(): string {

		$role = defined( 'SKL_CONTOUR_ROLE' ) ? strtolower( trim( (string) constant( 'SKL_CONTOUR_ROLE' ) ) ) : '';

		if ( in_array( $role, [ self::ROLE_DONOR, self::ROLE_SATELLITE ], true ) ) {
			return self::SOURCE_CONSTANT;
		}

		if ( self::is_local_environment() ) {
			$option = strtolower( trim( (string) get_option( self::OPTION_NAME, '' ) ) );

			if ( in_array( $option, [ self::ROLE_DONOR, self::ROLE_SATELLITE ], true ) ) {
				return self::SOURCE_OPTION;
			}
		}

		return self::SOURCE_DEFAULT;
	}


	/**
	 * Сайт — донор-хаб каталога.
	 */
	public static function is_donor(): bool {

		return self::ROLE_DONOR === self::role();
	}


	/**
	 * Сайт — сателлит-витрина.
	 */
	public static function is_satellite(): bool {

		return self::ROLE_SATELLITE === self::role();
	}


	private static function is_local_environment(): bool {

		return function_exists( 'wp_get_environment_type' )
			&& in_array( wp_get_environment_type(), [ 'local', 'development' ], true );
	}
}
