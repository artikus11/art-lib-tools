<?php

namespace Art\LibTools\WordPress;

use Art\LibTools\Helpers\LogHelper;
use wpdb;

/**
 * Per-product lease-лок: строка на каждый product_id в общей таблице
 * wp_skl__lock_product (ADR-0016 §7).
 *
 * Сериализует точечные мутации товара между плагинами контура: применение
 * merge на сателлите, PurgeWorker/RestoreWorker, sweep mark/cleanup, feed
 * create/apply, OutboxWorker apply-update, TitleApplyService, приём апдейтов
 * на доноре (skl-rest-api). Занятый лок → операция `deferred` с backoff
 * (не ошибка товара, attempts не растут).
 *
 * Владение определяется парой (holder, token) — fencing-токеном. Лок держится
 * активной работой (renew/assert), освобождается только своим токеном,
 * истёкший lease забирается следующим try_acquire (краш-безопасность).
 * Fail-closed при ошибке БД: лок не считается захваченным.
 *
 * `CatalogLock` остаётся единственным писателем полных проходов каталога;
 * `ProductOpLock` — слой точечной сериализации между плагинами. Порядок
 * захвата: CatalogLock (если операция уже в полном проходе) → ProductOpLock →
 * запись; пока удерживается ProductOpLock, на CatalogLock не блокироваться.
 *
 * phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
 * phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
 * phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
 */
class ProductOpLock {

	private const SOURCE = 'art-lib-tools';

	private const TABLE_SUFFIX = 'skl__lock_product';

	private const SCHEMA_VERSION = 1;

	private const OPTION_SCHEMA = 'art_lib_tools_product_lock_schema';

	public const int DEFAULT_TTL = 120;

	public const int MIN_TTL = 30;

	/** Строки, истёкшие дольше этого порога, вычищаются из таблицы при ensure_schema. */
	public const int PRUNE_AGE = 3600;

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
	 * Текст последней ошибки БД (fail-closed диагностика для HTTP-статусов).
	 */
	public function last_error(): string {

		return $this->last_error;
	}


	/**
	 * Атомарный захват lease-лока на товар.
	 *
	 * INSERT IGNORE строки product_id, затем условный UPDATE: свободен /
	 * истёк / тот же (holder, token).
	 *
	 * @param  int         $product_id ID товара (wp_posts.ID).
	 * @param  string      $holder     Слаг плагина/операции.
	 * @param  string      $note       Человекочитаемый текст (операция/job).
	 * @param  int         $ttl        Срок жизни lease, сек. (клампится до MIN_TTL).
	 * @param  string|null $token      Готовый токен; null — сгенерировать новый.
	 *
	 * @return array{status: string, acquired: bool, token: string, busy: array|null, error: string}
	 */
	public function try_acquire( int $product_id, string $holder, string $note = '', int $ttl = self::DEFAULT_TTL, ?string $token = null ): array {

		$this->last_error = '';

		if ( $product_id <= 0 || '' === $holder ) {
			return $this->error_result( 'invalid product_id or holder' );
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
				"INSERT IGNORE INTO {$this->table} (product_id, holder, note, token, started_at, locked_until) VALUES (%d, '', '', '', 0, 0)",
				$product_id
			)
		);

		if ( $this->query_failed( $insert ) ) {
			return $this->error_result( 'insert failed: ' . $this->wpdb->last_error );
		}

		$affected = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$this->table}
				 SET holder=%s, note=%s, token=%s, started_at=%d, locked_until=%d
				 WHERE product_id=%d AND (holder='' OR locked_until < %d OR (holder=%s AND token=%s))",
				$holder,
				$note,
				$token,
				$now,
				$until,
				$product_id,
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

		$state = $this->fetch_state( $product_id );

		if ( ! $state['ok'] ) {
			return $this->error_result( 'select failed: ' . $state['error'] );
		}

		$row = $state['row'];

		if ( is_array( $row )
			&& (string) ( $row['holder'] ?? '' ) === $holder
			&& (string) ( $row['token'] ?? '' ) === $token
			&& (int) ( $row['locked_until'] ?? 0 ) >= $now
		) {
			// Идемпотентный повтор того же (holder, token): UPDATE мог вернуть 0
			// affected в ту же секунду, но владение подтверждено SELECT-ом.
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
	 * Продлевает lease товара, только если совпадают holder+token и лок ещё не истёк.
	 *
	 * При affected=0 перепроверяет строку, чтобы не давать ложный false
	 * в ту же секунду (значение locked_until могло не измениться).
	 */
	public function renew( int $product_id, string $holder, string $token, int $ttl = self::DEFAULT_TTL ): bool {

		if ( $product_id <= 0 || '' === $token ) {
			return false;
		}

		$ttl = $this->clamp_ttl( $ttl );
		$now = time();

		$affected = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$this->table} SET locked_until=%d WHERE product_id=%d AND holder=%s AND token=%s AND locked_until >= %d",
				$now + $ttl,
				$product_id,
				$holder,
				$token,
				$now
			)
		);

		if ( $this->query_failed( $affected ) ) {
			$this->log_error( 'ProductOpLock.renew_error', [ 'error' => $this->wpdb->last_error ] );

			return false;
		}

		if ( 1 === (int) $affected ) {
			return true;
		}

		$state = $this->fetch_state( $product_id );

		if ( ! $state['ok'] ) {
			$this->log_error( 'ProductOpLock.renew_error', [ 'error' => $state['error'] ] );

			return false;
		}

		$row = $state['row'];

		return is_array( $row )
			&& (string) ( $row['holder'] ?? '' ) === $holder
			&& (string) ( $row['token'] ?? '' ) === $token
			&& (int) ( $row['locked_until'] ?? 0 ) >= $now;
	}


	/**
	 * Проверяет владение локом товара по fencing-токену.
	 *
	 * True — строка не пустая, токен совпадает и lease ещё не истёк.
	 * Пустой токен и ошибка БД — fail-closed false.
	 */
	public function assert( int $product_id, string $token ): bool {

		if ( $product_id <= 0 || '' === $token ) {
			return false;
		}

		$state = $this->fetch_state( $product_id );

		if ( ! $state['ok'] ) {
			$this->log_error( 'ProductOpLock.assert_error', [ 'error' => $state['error'] ] );

			return false;
		}

		$row = $state['row'];

		return is_array( $row )
			&& '' !== (string) ( $row['holder'] ?? '' )
			&& (string) ( $row['token'] ?? '' ) === $token
			&& (int) ( $row['locked_until'] ?? 0 ) >= time();
	}


	/**
	 * Снимает лок товара только при совпадении holder+token. Идемпотентен.
	 * Пустой токен — WARN-лог и no-op.
	 */
	public function release( int $product_id, string $holder, string $token ): void {

		if ( '' === $token ) {
			LogHelper::log(
				[
					'message'    => 'ProductOpLock.release_empty_token',
					'product_id' => $product_id,
					'holder'     => $holder,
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
				 WHERE product_id=%d AND holder=%s AND token=%s",
				$product_id,
				$holder,
				$token
			)
		);

		if ( $this->query_failed( $affected ) ) {
			$this->log_error( 'ProductOpLock.release_error', [ 'error' => $this->wpdb->last_error ] );
		}
	}


	/**
	 * Снимает все локи с данным токеном (watchdog/stop/recovery; один holder
	 * может держать victim+survivor). true — снята хотя бы одна строка.
	 */
	public function release_if_token( string $token ): bool {
		if ( '' === $token ) {
			return false;
		}

		$affected = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$this->table}
				 SET holder='', note='', token='', started_at=0, locked_until=0
				 WHERE token=%s AND holder <> ''",
				$token
			)
		);

		if ( $this->query_failed( $affected ) ) {
			$this->log_error( 'ProductOpLock.release_error', [ 'error' => $this->wpdb->last_error ] );

			return false;
		}

		return (int) $affected >= 1;
	}


	/**
	 * Текущее состояние лока товара (null — товар не заблокирован).
	 *
	 * @return array{holder: string, note: string, started_at: int, locked_until: int, expires_in: int, token: string}|null
	 */
	public function status( int $product_id ): ?array {

		$this->last_error = '';

		$state = $this->fetch_state( $product_id );

		if ( ! $state['ok'] ) {
			$this->last_error = $state['error'];
			$this->log_error( 'ProductOpLock.status_error', [ 'error' => $state['error'] ] );

			return null;
		}

		$row = $state['row'];

		if ( ! is_array( $row ) || '' === (string) ( $row['holder'] ?? '' ) ) {
			return null;
		}

		return $this->format_status( $row );
	}


	/**
	 * Агрегированная сводка активных локов (ADR-0016 §11: «N товаров ждут,
	 * держатели, старейшее ожидание») — без построчного перебора.
	 *
	 * @return array{locked: int, holders: array<string, int>, oldest_started_at: int}|null
	 */
	public function summary(): ?array {

		$this->last_error = '';

		if ( ! $this->ensure_schema() ) {
			$this->last_error = 'ensure_schema failed: ' . ( '' !== $this->last_error ? $this->last_error : 'unknown schema error' );

			return null;
		}

		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT holder, COUNT(*) AS locked, MIN(started_at) AS oldest
				 FROM {$this->table}
				 WHERE holder <> '' AND locked_until >= %d
				 GROUP BY holder
				 ORDER BY locked DESC",
				time()
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			$this->last_error = (string) $this->wpdb->last_error;
			$this->log_error( 'ProductOpLock.summary_error', [ 'error' => $this->last_error ] );

			return null;
		}

		$holders = [];
		$total   = 0;
		$oldest  = 0;

		foreach ( $rows as $row ) {
			$count = (int) ( $row['locked'] ?? 0 );

			$holders[ (string) ( $row['holder'] ?? '' ) ] = $count;
			$total                                       += $count;

			$started = (int) ( $row['oldest'] ?? 0 );

			if ( $started > 0 && ( 0 === $oldest || $started < $oldest ) ) {
				$oldest = $started;
			}
		}

		return [
			'locked'            => $total,
			'holders'           => $holders,
			'oldest_started_at' => $oldest,
		];
	}


	/**
	 * CREATE TABLE IF NOT EXISTS + идемпотентная версионная миграция.
	 *
	 * Ошибка DDL/прав возвращает false (fail-closed: лок не считается
	 * захваченным). Заодно вычищает строки, истёкшие дольше PRUNE_AGE.
	 */
	public function ensure_schema(): bool {

		if ( $this->schema_ensured ) {
			return true;
		}

		$charset = $this->wpdb->get_charset_collate();

		$create = $this->wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$this->table} (
				product_id BIGINT UNSIGNED NOT NULL,
				holder VARCHAR(32) NOT NULL DEFAULT '',
				note VARCHAR(64) NOT NULL DEFAULT '',
				token VARCHAR(64) NOT NULL DEFAULT '',
				started_at INT UNSIGNED NOT NULL DEFAULT 0,
				locked_until INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY (product_id),
				KEY holder (holder),
				KEY locked_until (locked_until)
			) {$charset}"
		);

		if ( $this->query_failed( $create ) ) {
			$this->last_error = 'create table failed: ' . $this->wpdb->last_error;
			$this->log_error( 'ProductOpLock.ensure_schema_error', [ 'error' => $this->last_error ] );

			return false;
		}

		$version = (int) get_option( self::OPTION_SCHEMA, 0 );

		if ( $version < self::SCHEMA_VERSION ) {
			update_option( self::OPTION_SCHEMA, self::SCHEMA_VERSION );
		}

		// Гигиена: lease-строки, истёкшие дольше PRUNE_AGE, больше не нужны — их
		// перезахват работает и по отсутствующей строке (INSERT IGNORE).
		$this->wpdb->query(
			$this->wpdb->prepare(
				"DELETE FROM {$this->table} WHERE holder <> '' AND locked_until > 0 AND locked_until < %d",
				time() - self::PRUNE_AGE
			)
		);

		$this->schema_ensured = true;

		return true;
	}


	/**
	 * @return array{ok: bool, row: array<string, mixed>|null, error: string}
	 */
	private function fetch_state( int $product_id ): array {

		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT product_id, holder, note, started_at, locked_until, token FROM {$this->table} WHERE product_id=%d",
				$product_id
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
		$this->log_error( 'ProductOpLock.acquire_error', [ 'error' => $error ] );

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
