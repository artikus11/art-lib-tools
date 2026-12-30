<?php

namespace Art\LibTools\WordPress;

use Art\LibTools\Helpers\LogHelper;
use wpdb;

/**
 * Lease-лок reconcile-тика расписаний контура (ADR-0016 §15, G14).
 *
 * Один лок на весь контур: reconcile расписаний (сбор манифестов провайдеров,
 * создание/замена/отмена AS-действий, `as_unschedule_all_actions`) выполняется
 * только под ним — гонки параллельных ensure-путей и двойных тиков исключены.
 * Плагин-фича самодельные option-локи расписаний не использует (§15, п. 4).
 *
 * Хранение — таблица `wp_skl__lock_schedule` (одна строка id=1), owner-token
 * lease по образцу `CatalogLock`/`ProductOpLock`: владение = пара
 * (holder, token), освобождение только своим токеном, истёкший TTL —
 * безопасный перехват (reconcile идемпотентен). Fail-closed при ошибке БД:
 * лок не считается захваченным.
 *
 * phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
 * phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
 */
class ContourScheduleLock {

	private const SOURCE = 'art-lib-tools';

	private const TABLE_SUFFIX = 'skl__lock_schedule';

	private const SCHEMA_VERSION = 1;

	private const OPTION_SCHEMA = 'art_lib_tools_schedule_lock_schema';

	private const LOCK_ID = 1;

	/** TTL больше бюджета reconcile-тика (ADR-0016 §15, п. 4). */
	public const int DEFAULT_TTL = 120;

	public const int MIN_TTL = 30;

	private wpdb $wpdb;

	private string $table;

	private bool $schema_ensured = false;

	private string $last_error = '';


	/**
	 * @param  wpdb|null $db           Инстанс $wpdb (по умолчанию глобальный).
	 * @param  string    $table_suffix Суффикс таблицы; переопределяется в тестах.
	 */
	public function __construct( ?wpdb $db = null, string $table_suffix = self::TABLE_SUFFIX ) {

		global $wpdb;

		$this->wpdb  = $db ?: $wpdb;
		$this->table = $this->wpdb->prefix . $table_suffix;
	}


	/**
	 * Новый случайный fencing-токен (32 hex-символа).
	 */
	public function generate_token(): string {

		return bin2hex( random_bytes( 16 ) );
	}


	/**
	 * Текст последней ошибки БД (fail-closed диагностика для doctor/health).
	 */
	public function last_error(): string {

		return $this->last_error;
	}


	/**
	 * Атомарный захват lease-лока reconcile-тика.
	 *
	 * @param  string      $holder Слаг плагина/операции (например, `sklpc_scheduler`).
	 * @param  string      $note   Человекочитаемый текст (тик/причина).
	 * @param  int         $ttl    Срок жизни lease, сек. (клампится до MIN_TTL).
	 * @param  string|null $token  Готовый токен; null — сгенерировать новый.
	 *
	 * @return array{status: string, acquired: bool, token: string, busy: array|null, error: string}
	 */
	public function try_acquire( string $holder, string $note = '', int $ttl = self::DEFAULT_TTL, ?string $token = null ): array {

		$this->last_error = '';

		if ( '' === $holder ) {
			return $this->error_result( 'empty holder' );
		}

		$token = ( null === $token || '' === $token ) ? $this->generate_token() : $token;
		$ttl   = $this->clamp_ttl( $ttl );

		if ( ! $this->ensure_schema() ) {
			return $this->error_result( 'ensure_schema failed: ' . ( '' !== $this->last_error ? $this->last_error : 'unknown schema error' ) );
		}

		$now   = time();
		$until = $now + $ttl;

		$insert = $this->wpdb->query(
			$this->wpdb->prepare(
				"INSERT IGNORE INTO {$this->table} (id, holder, note, token, started_at, locked_until) VALUES (%d, '', '', '', 0, 0)",
				self::LOCK_ID
			)
		);

		if ( $this->query_failed( $insert ) ) {
			return $this->error_result( 'insert failed: ' . $this->wpdb->last_error );
		}

		$affected = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$this->table}
				 SET holder=%s, note=%s, token=%s, started_at=%d, locked_until=%d
				 WHERE id=%d AND (holder='' OR locked_until < %d OR (holder=%s AND token=%s))",
				$holder,
				$note,
				$token,
				$now,
				$until,
				self::LOCK_ID,
				$now,
				$holder,
				$token
			)
		);

		if ( $this->query_failed( $affected ) ) {
			return $this->error_result( 'update failed: ' . $this->wpdb->last_error );
		}

		if ( 1 === (int) $affected ) {
			return $this->acquired_result( $token );
		}

		$state = $this->fetch_state();

		if ( ! $state['ok'] ) {
			return $this->error_result( 'select failed: ' . $state['error'] );
		}

		$row = $state['row'];

		if ( is_array( $row )
			&& (string) ( $row['holder'] ?? '' ) === $holder
			&& (string) ( $row['token'] ?? '' ) === $token
			&& (int) ( $row['locked_until'] ?? 0 ) >= $now
		) {
			// Идемпотентный повтор того же (holder, token): UPDATE мог вернуть
			// 0 affected в ту же секунду, но владение подтверждено SELECT-ом.
			return $this->acquired_result( $token );
		}

		return [
			'status'   => 'busy',
			'acquired' => false,
			'token'    => '',
			'busy'     => $this->format_status( $row ),
			'error'    => '',
		];
	}


	/**
	 * Продлевает lease, только если совпадают holder+token и лок ещё не истёк.
	 */
	public function renew( string $holder, string $token, int $ttl = self::DEFAULT_TTL ): bool {

		if ( '' === $token ) {
			return false;
		}

		$ttl = $this->clamp_ttl( $ttl );
		$now = time();

		$affected = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$this->table} SET locked_until=%d WHERE id=%d AND holder=%s AND token=%s AND locked_until >= %d",
				$now + $ttl,
				self::LOCK_ID,
				$holder,
				$token,
				$now
			)
		);

		if ( $this->query_failed( $affected ) ) {
			$this->log_error( 'ContourScheduleLock.renew_error', [ 'error' => $this->wpdb->last_error ] );

			return false;
		}

		if ( 1 === (int) $affected ) {
			return true;
		}

		$state = $this->fetch_state();

		if ( ! $state['ok'] ) {
			$this->log_error( 'ContourScheduleLock.renew_error', [ 'error' => $state['error'] ] );

			return false;
		}

		$row = $state['row'];

		return is_array( $row )
			&& (string) ( $row['holder'] ?? '' ) === $holder
			&& (string) ( $row['token'] ?? '' ) === $token
			&& (int) ( $row['locked_until'] ?? 0 ) >= $now;
	}


	/**
	 * Проверяет владение локом по fencing-токену (fail-closed при пустом
	 * токене и ошибке БД).
	 */
	public function assert( string $holder, string $token ): bool {

		if ( '' === $holder || '' === $token ) {
			return false;
		}

		$state = $this->fetch_state();

		if ( ! $state['ok'] ) {
			$this->log_error( 'ContourScheduleLock.assert_error', [ 'error' => $state['error'] ] );

			return false;
		}

		$row = $state['row'];

		return is_array( $row )
			&& (string) ( $row['holder'] ?? '' ) === $holder
			&& (string) ( $row['token'] ?? '' ) === $token
			&& (int) ( $row['locked_until'] ?? 0 ) >= time();
	}


	/**
	 * Снимает лок только при совпадении holder+token. Идемпотентен.
	 * Пустой токен — WARN-лог и no-op.
	 */
	public function release( string $holder, string $token ): void {

		if ( '' === $token ) {
			LogHelper::log(
				[
					'message' => 'ContourScheduleLock.release_empty_token',
					'holder'  => $holder,
				],
				'warning',
				self::SOURCE
			);

			return;
		}

		$affected = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$this->table}
				 SET holder='', note='', token='', started_at=0, locked_until=0
				 WHERE id=%d AND holder=%s AND token=%s",
				self::LOCK_ID,
				$holder,
				$token
			)
		);

		if ( $this->query_failed( $affected ) ) {
			$this->log_error( 'ContourScheduleLock.release_error', [ 'error' => $this->wpdb->last_error ] );
		}
	}


	/**
	 * Снимает лок по одному токену без указания holder (watchdog/recovery).
	 * true — лок был снят.
	 */
	public function release_if_token( string $token ): bool {

		if ( '' === $token ) {
			return false;
		}

		$affected = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$this->table}
				 SET holder='', note='', token='', started_at=0, locked_until=0
				 WHERE id=%d AND token=%s AND holder <> ''",
				self::LOCK_ID,
				$token
			)
		);

		if ( $this->query_failed( $affected ) ) {
			$this->log_error( 'ContourScheduleLock.release_error', [ 'error' => $this->wpdb->last_error ] );

			return false;
		}

		return (int) $affected >= 1;
	}


	/**
	 * Текущее состояние лока (null — свободен).
	 *
	 * @return array{holder: string, note: string, started_at: int, locked_until: int, expires_in: int, token: string}|null
	 */
	public function status(): ?array {

		$this->last_error = '';

		$state = $this->fetch_state();

		if ( ! $state['ok'] ) {
			$this->last_error = $state['error'];
			$this->log_error( 'ContourScheduleLock.status_error', [ 'error' => $state['error'] ] );

			return null;
		}

		return $this->format_status( $state['row'] );
	}


	/**
	 * CREATE TABLE IF NOT EXISTS + идемпотентная версионная миграция.
	 * Ошибка DDL возвращает false (fail-closed: лок не считается захваченным).
	 */
	public function ensure_schema(): bool {

		if ( $this->schema_ensured ) {
			return true;
		}

		$charset = $this->wpdb->get_charset_collate();

		$create = $this->wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$this->table} (
				id TINYINT UNSIGNED NOT NULL,
				holder VARCHAR(32) NOT NULL DEFAULT '',
				note VARCHAR(64) NOT NULL DEFAULT '',
				token VARCHAR(64) NOT NULL DEFAULT '',
				started_at INT UNSIGNED NOT NULL DEFAULT 0,
				locked_until INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY (id)
			) {$charset}"
		);

		if ( $this->query_failed( $create ) ) {
			$this->last_error = 'create table failed: ' . $this->wpdb->last_error;
			$this->log_error( 'ContourScheduleLock.ensure_schema_error', [ 'error' => $this->last_error ] );

			return false;
		}

		$version = (int) get_option( self::OPTION_SCHEMA, 0 );

		if ( $version < self::SCHEMA_VERSION ) {
			update_option( self::OPTION_SCHEMA, self::SCHEMA_VERSION );
		}

		$this->schema_ensured = true;

		return true;
	}


	/**
	 * @return array{ok: bool, row: array<string, mixed>|null, error: string}
	 */
	private function fetch_state(): array {

		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				'SELECT id, holder, note, started_at, locked_until, token FROM ' . $this->table . ' WHERE id=%d',
				self::LOCK_ID
			),
			ARRAY_A
		);

		if ( false === $row ) {
			return [
				'ok'    => false,
				'row'   => null,
				'error' => '' !== (string) $this->wpdb->last_error ? (string) $this->wpdb->last_error : 'select returned false',
			];
		}

		if ( '' !== (string) $this->wpdb->last_error ) {
			return [
				'ok'    => false,
				'row'   => null,
				'error' => (string) $this->wpdb->last_error,
			];
		}

		return [
			'ok'    => true,
			'row'   => is_array( $row ) ? $row : null,
			'error' => '',
		];
	}


	/**
	 * @param  array<string, mixed>|null $row Строка лока.
	 *
	 * @return array{holder: string, note: string, started_at: int, locked_until: int, expires_in: int, token: string}|null
	 */
	private function format_status( ?array $row ): ?array {

		if ( ! is_array( $row ) || '' === (string) ( $row['holder'] ?? '' ) ) {
			return null;
		}

		$locked_until = (int) ( $row['locked_until'] ?? 0 );

		return [
			'holder'       => (string) ( $row['holder'] ?? '' ),
			'note'         => (string) ( $row['note'] ?? '' ),
			'started_at'   => (int) ( $row['started_at'] ?? 0 ),
			'locked_until' => $locked_until,
			'expires_in'   => $locked_until > 0 ? max( 0, $locked_until - time() ) : 0,
			'token'        => (string) ( $row['token'] ?? '' ),
		];
	}


	private function query_failed( $result ): bool {

		return false === $result || '' !== (string) $this->wpdb->last_error;
	}


	private function clamp_ttl( int $ttl ): int {

		return max( self::MIN_TTL, $ttl );
	}


	/**
	 * @return array{status: string, acquired: bool, token: string, busy: array|null, error: string}
	 */
	private function acquired_result( string $token ): array {

		return [
			'status'   => 'acquired',
			'acquired' => true,
			'token'    => $token,
			'busy'     => null,
			'error'    => '',
		];
	}


	/**
	 * @return array{status: string, acquired: bool, token: string, busy: array|null, error: string}
	 */
	private function error_result( string $error ): array {

		$this->last_error = $error;
		$this->log_error( 'ContourScheduleLock.acquire_error', [ 'error' => $error ] );

		return [
			'status'   => 'error',
			'acquired' => false,
			'token'    => '',
			'busy'     => null,
			'error'    => $error,
		];
	}


	/**
	 * Записывает ошибку БД в лог.
	 *
	 * @param  string              $message Сообщение.
	 * @param  array<string, mixed> $context Контекст.
	 */
	private function log_error( string $message, array $context = [] ): void {

		LogHelper::log(
			array_merge(
				[
					'message' => $message,
					'table'   => $this->table,
				],
				$context
			),
			'error',
			self::SOURCE
		);
	}
}
