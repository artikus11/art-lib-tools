<?php

namespace Art\LibTools;

use Art\LibTools\Helpers\LogHelper;

/**
 * Maintenance-режим донора (ADR-0016 §10).
 *
 * Явный флаг на время DDL/бэкфилла/массового merge: тяжёлые/записывающие
 * эндпоинты донора отвечают `503`/`429` с `Retry-After`, сателлиты уважают
 * его и не штормят. Флаг хранится в опции с TTL и heartbeat: зависший
 * maintenance истекает по TTL, активность подтверждается heartbeat-тиком.
 *
 * Константа `SKL_CONTOUR_MAINTENANCE` (wp-config) принудительно включает
 * режим без TTL — аварийный рубильник оператора.
 */
final class ContourMaintenance {

	private const SOURCE = 'art-lib-tools';

	private const OPTION_NAME = 'skl_contour_maintenance';

	public const int DEFAULT_TTL = 3600;

	public const int MIN_TTL = 60;


	/**
	 * Включает maintenance-режим (с подтверждением и аудитом на вызывающей стороне).
	 */
	public static function enable( string $reason = '', int $ttl = self::DEFAULT_TTL ): bool {

		$ttl  = max( self::MIN_TTL, $ttl );
		$now  = time();
		$prev = self::read_state();

		$state = [
			'enabled'      => true,
			'reason'       => $reason,
			'enabled_at'   => $now,
			'heartbeat_at' => $now,
			'until'        => $now + $ttl,
		];

		// Повторное включение не сбрасывает enabled_at/причину первого включения:
		// аудит должен видеть, когда и почему maintenance начался.
		if ( is_array( $prev ) && ! empty( $prev['enabled'] ) ) {
			$state['enabled_at'] = (int) ( $prev['enabled_at'] ?? $now );
			$state['reason']     = (string) ( $prev['reason'] ?? '' );
		}

		$saved = update_option( self::OPTION_NAME, $state, false );

		if ( $saved ) {
			LogHelper::log(
				[
					'message'  => 'ContourMaintenance.enabled',
					'reason'   => $state['reason'],
					'until'    => $state['until'],
					'previous' => is_array( $prev ) ? (bool) ( $prev['enabled'] ?? false ) : false,
				],
				'warning',
				self::SOURCE
			);
		}

		return (bool) $saved;
	}


	/**
	 * Выключает maintenance-режим. Идемпотентен.
	 */
	public static function disable(): bool {

		$prev = self::read_state();

		$deleted = delete_option( self::OPTION_NAME );

		if ( is_array( $prev ) && ! empty( $prev['enabled'] ) ) {
			LogHelper::log(
				[
					'message'     => 'ContourMaintenance.disabled',
					'reason'      => (string) ( $prev['reason'] ?? '' ),
					'enabled_for' => max( 0, time() - (int) ( $prev['enabled_at'] ?? 0 ) ),
				],
				'warning',
				self::SOURCE
			);
		}

		return $deleted;
	}


	/**
	 * Heartbeat активного maintenance: продлевает TTL (живой оператор/процесс).
	 * Для неактивного режима — no-op false.
	 */
	public static function heartbeat( int $ttl = self::DEFAULT_TTL ): bool {

		$state = self::read_state();

		if ( ! self::state_is_active( $state ) ) {
			return false;
		}

		$ttl = max( self::MIN_TTL, $ttl );

		$state['until']        = time() + $ttl;
		$state['heartbeat_at'] = time();

		return (bool) update_option( self::OPTION_NAME, $state, false );
	}


	/**
	 * Активен ли maintenance: константа-рубильник или включённая опция с неистёкшим TTL.
	 */
	public static function is_active(): bool {

		if ( defined( 'SKL_CONTOUR_MAINTENANCE' ) && SKL_CONTOUR_MAINTENANCE ) {
			return true;
		}

		return self::state_is_active( self::read_state() );
	}


	/**
	 * До какого момента активен режим (unix-время). 0 — не активен/без TTL.
	 */
	public static function until(): int {

		if ( defined( 'SKL_CONTOUR_MAINTENANCE' ) && SKL_CONTOUR_MAINTENANCE ) {
			return 0;
		}

		$state = self::read_state();

		return self::state_is_active( $state ) ? (int) ( $state['until'] ?? 0 ) : 0;
	}


	/**
	 * Причина включения (для UI/health/audit).
	 */
	public static function reason(): string {

		if ( defined( 'SKL_CONTOUR_MAINTENANCE' ) && SKL_CONTOUR_MAINTENANCE ) {
			return 'constant';
		}

		$state = self::read_state();

		return self::state_is_active( $state ) ? (string) ( $state['reason'] ?? '' ) : '';
	}


	/**
	 * Полная сводка для провайдеров статуса (ADR-0016 §11).
	 *
	 * @return array{active: bool, source: string, reason: string, enabled_at: int, heartbeat_at: int, until: int, expires_in: int}|null
	 */
	public static function details(): ?array {

		$constant = defined( 'SKL_CONTOUR_MAINTENANCE' ) && SKL_CONTOUR_MAINTENANCE;
		$state    = self::read_state();
		$active   = $constant || self::state_is_active( $state );

		if ( ! $active ) {
			return null;
		}

		$until = $constant ? 0 : (int) ( $state['until'] ?? 0 );

		return [
			'active'       => true,
			'source'       => $constant ? 'constant' : 'option',
			'reason'       => $constant ? 'constant' : (string) ( $state['reason'] ?? '' ),
			'enabled_at'   => (int) ( $state['enabled_at'] ?? 0 ),
			'heartbeat_at' => (int) ( $state['heartbeat_at'] ?? 0 ),
			'until'        => $until,
			'expires_in'   => $until > 0 ? max( 0, $until - time() ) : 0,
		];
	}


	/**
	 * Опция активна и TTL не истёк (истёкший режим самопочиняется чтением).
	 *
	 * @param array<string, mixed>|null $state
	 */
	private static function state_is_active( ?array $state ): bool {

		if ( ! is_array( $state ) || empty( $state['enabled'] ) ) {
			return false;
		}

		return (int) ( $state['until'] ?? 0 ) > time();
	}


	/**
	 * @return array{enabled: bool, reason: string, enabled_at: int, heartbeat_at: int, until: int}|null
	 */
	private static function read_state(): ?array {

		$state = get_option( self::OPTION_NAME, null );

		return is_array( $state ) ? $state : null;
	}
}
