<?php

namespace Art\LibTools\WordPress;

use Art\LibTools\Helpers\LogHelper;
use wpdb;

/**
 * Каталожный lease-лок: одна строка (id=1) в общей таблице wp_skl__lock_catalog.
 *
 * Защищает фоновые полные проходы записи каталога (wp_posts/wp_postmeta) от
 * параллельной работы: skl-title-uniq (apply), skl-dedup-scan (scan + purge),
 * skl-title-registry и skl-product-feed (backfill).
 *
 * Владение определяется парой (holder, token) — fencing-токеном AS-действия.
 * Лок держится активной работой (renew/assert) и освобождается только своим
 * токеном. Истёкший чужой lease может быть забран следующим try_acquire
 * (краш-безопасность). Строка с token='' и активным locked_until считается
 * занятой legacy-локом 1.x (совместимость при пошаговой раскатке, ADR-0015 §2).
 *
 * phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
 * phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
 * phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
 */
class CatalogLock {

	private const SOURCE = 'art-lib-tools';

	private const TABLE_SUFFIX = 'skl__lock_catalog';

	private const LEGACY_TABLE_SUFFIX = 'skl_catalog_lock';

	private const SCHEMA_VERSION = 2;

	private const OPTION_SCHEMA = 'art_lib_tools_catalog_lock_schema';

	public const int DEFAULT_TTL = 600;

	public const int MIN_TTL = 30;

	private wpdb $wpdb;

	private string $table;

	private bool $schema_ensured = false;

	private static bool $legacy_checked = false;

	private string $last_token = '';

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
	 * Токен последнего успешного захвата (для BC-вызовов через acquire()).
	 */
	public function last_token(): string {

		return $this->last_token;
	}


	/**
	 * Текст последней ошибки БД (fail-closed диагностика для HTTP-статусов).
	 */
	public function last_error(): string {

		return $this->last_error;
	}


	/**
	 * Атомарный захват lease-лока.
	 *
	 * INSERT IGNORE строки id=1, затем условный UPDATE: свободен / истёк /
	 * тот же (holder, token). Строка с token='' и активным locked_until —
	 * legacy-владелец 1.x, она остаётся busy до истечения TTL.
	 *
	 * @param  string      $holder Слаг плагина/операции.
	 * @param  string      $note   scan_id / job_id / человекочитаемый текст.
	 * @param  int         $ttl    Срок жизни lease, сек. (клампится до MIN_TTL).
	 * @param  string|null $token  Готовый токен; null — сгенерировать новый.
	 *
	 * @return array{status: string, acquired: bool, token: string, busy: array|null, error: string}
	 */
	public function try_acquire( string $holder, string $note = '', int $ttl = self::DEFAULT_TTL, ?string $token = null ): array {

		$this->last_error = '';

		$token = ( null === $token || '' === $token ) ? $this->generate_token() : $token;
		$ttl   = $this->clamp_ttl( $ttl );

		if ( ! $this->ensure_schema() ) {
			return $this->error_result( 'ensure_schema failed: ' . ( '' !== $this->last_error ? $this->last_error : 'unknown schema error' ) );
		}

		$now   = time();
		$until = $now + $ttl;

		$insert = $this->wpdb->query(
			$this->wpdb->prepare(
				"INSERT IGNORE INTO {$this->table} (id, holder, note, token, started_at, locked_until) VALUES (1, '', '', '', 0, 0)"
			)
		);

		if ( $this->query_failed( $insert ) ) {
			return $this->error_result( 'insert failed: ' . $this->wpdb->last_error );
		}

		$affected = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$this->table}
				 SET holder=%s, note=%s, token=%s, started_at=%d, locked_until=%d
				 WHERE id=1 AND (holder='' OR locked_until < %d OR (holder=%s AND token=%s))",
				$holder,
				$note,
				$token,
				$now,
				$until,
				$now,
				$holder,
				$token
			)
		);

		if ( $this->query_failed( $affected ) ) {
			return $this->error_result( 'update failed: ' . $this->wpdb->last_error );
		}

		if ( 1 === (int) $affected ) {
			$this->last_token = $token;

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
			// Идемпотентный повтор того же (holder, token): UPDATE мог вернуть 0
			// affected в ту же секунду, но владение подтверждено SELECT-ом.
			$this->last_token = $token;

			return $this->acquired_result( $token );
		}

		$busy = $this->format_status( $row );

		if ( null !== $busy && ! empty( $busy['legacy'] ) ) {
			LogHelper::log(
				[
					'message' => 'CatalogLock.catalog_lock_legacy_busy',
					'holder'  => $busy['holder'],
					'note'    => $busy['note'],
				],
				'warning',
				self::SOURCE
			);
		}

		return [
			'status'   => 'busy',
			'acquired' => false,
			'token'    => '',
			'busy'     => $busy,
			'error'    => '',
		];
	}


	/**
	 * Совместимая обёртка над try_acquire().
	 *
	 * @return array|null null только при успешном захвате; busy — status();
	 *                    error — массив с ключом error (никогда не null).
	 */
	public function acquire( string $holder, string $note = '', int $ttl = self::DEFAULT_TTL, ?string $token = null ): ?array {

		$result = $this->try_acquire( $holder, $note, $ttl, $token );

		if ( 'acquired' === $result['status'] ) {
			return null;
		}

		if ( 'busy' === $result['status'] ) {
			if ( is_array( $result['busy'] ) ) {
				return $result['busy'];
			}

			return [
				'holder'       => '',
				'note'         => '',
				'started_at'   => 0,
				'locked_until' => 0,
				'expires_in'   => 0,
				'token'        => '',
				'legacy'       => false,
				'error'        => '',
			];
		}

		return [
			'status' => 'error',
			'error'  => $result['error'],
		];
	}


	/**
	 * Продлевает lease, только если совпадают holder+token и лок ещё не истёк.
	 *
	 * При affected=0 перепроверяет строку, чтобы не давать ложный false
	 * в ту же секунду (значение locked_until могло не измениться).
	 */
	public function renew( string $holder, string $token, int $ttl = self::DEFAULT_TTL ): bool {

		if ( '' === $token ) {
			return false;
		}

		$ttl = $this->clamp_ttl( $ttl );
		$now = time();

		$affected = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$this->table} SET locked_until=%d WHERE id=1 AND holder=%s AND token=%s AND locked_until >= %d",
				$now + $ttl,
				$holder,
				$token,
				$now
			)
		);

		if ( $this->query_failed( $affected ) ) {
			$this->log_error( 'CatalogLock.renew_error', [ 'error' => $this->wpdb->last_error ] );

			return false;
		}

		if ( 1 === (int) $affected ) {
			return true;
		}

		$state = $this->fetch_state();

		if ( ! $state['ok'] ) {
			$this->log_error( 'CatalogLock.renew_error', [ 'error' => $state['error'] ] );

			return false;
		}

		$row = $state['row'];

		return is_array( $row )
			&& (string) ( $row['holder'] ?? '' ) === $holder
			&& (string) ( $row['token'] ?? '' ) === $token
			&& (int) ( $row['locked_until'] ?? 0 ) >= $now;
	}


	/**
	 * Проверяет владение локом по fencing-токену.
	 *
	 * true — строка не пустая, токен совпадает и lease ещё не истёк.
	 * Пустой токен и ошибка БД — fail-closed false.
	 */
	public function assert( string $token ): bool {

		if ( '' === $token ) {
			return false;
		}

		$state = $this->fetch_state();

		if ( ! $state['ok'] ) {
			$this->log_error( 'CatalogLock.assert_error', [ 'error' => $state['error'] ] );

			return false;
		}

		$row = $state['row'];

		return is_array( $row )
			&& '' !== (string) ( $row['holder'] ?? '' )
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
					'message' => 'CatalogLock.release_empty_token',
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
				 WHERE id=1 AND holder=%s AND token=%s",
				$holder,
				$token
			)
		);

		if ( $this->query_failed( $affected ) ) {
			$this->log_error( 'CatalogLock.release_error', [ 'error' => $this->wpdb->last_error ] );
		}
	}


	/**
	 * Снимает лок по одному токену (watchdog/stop/recovery).
	 * true — строка была снята.
	 */
	public function release_if_token( string $token ): bool {

		if ( '' === $token ) {
			return false;
		}

		$affected = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE {$this->table}
				 SET holder='', note='', token='', started_at=0, locked_until=0
				 WHERE id=1 AND token=%s AND holder <> ''",
				$token
			)
		);

		if ( $this->query_failed( $affected ) ) {
			$this->log_error( 'CatalogLock.release_error', [ 'error' => $this->wpdb->last_error ] );

			return false;
		}

		return 1 === (int) $affected;
	}


	/**
	 * Безусловное административное снятие лока (capability+nonce+лог на стороне UI/CLI).
	 */
	public function force_release( string $note = '' ): bool {

		$previous = $this->status();

		$affected = $this->wpdb->query(
			"UPDATE {$this->table}
			 SET holder='', note='', token='', started_at=0, locked_until=0
			 WHERE id=1"
		);

		if ( $this->query_failed( $affected ) ) {
			$this->log_error( 'CatalogLock.force_release_error', [ 'error' => $this->wpdb->last_error ] );

			return false;
		}

		LogHelper::log(
			[
				'message'         => 'CatalogLock.force_release',
				'note'            => $note,
				'previous_holder' => $previous['holder'] ?? '',
				'previous_note'   => $previous['note'] ?? '',
				'previous_token'  => $this->mask_token( (string) ( $previous['token'] ?? '' ) ),
			],
			'warning',
			self::SOURCE
		);

		return true;
	}


	/**
	 * Текущее состояние лока.
	 *
	 * @return array{holder: string, note: string, started_at: int, locked_until: int, expires_in: int, token: string, legacy: bool}|null
	 */
	public function status(): ?array {

		$this->last_error = '';

		$state = $this->fetch_state();

		if ( ! $state['ok'] ) {
			$this->last_error = $state['error'];
			$this->log_error( 'CatalogLock.status_error', [ 'error' => $state['error'] ] );

			return null;
		}

		return $this->format_status( $state['row'] );
	}


	/**
	 * CREATE TABLE IF NOT EXISTS + идемпотентная версионная миграция колонки token.
	 *
	 * Легаси-таблица skl_catalog_lock переименовывается в skl__lock_catalog до
	 * CREATE. Ошибка DDL/прав возвращает false (fail-closed: лок не считается
	 * захваченным).
	 */
	public function ensure_schema(): bool {

		if ( $this->schema_ensured ) {
			return true;
		}

		if ( ! $this->rename_legacy_table() ) {
			return false;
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
			$this->log_error( 'CatalogLock.ensure_schema_error', [ 'error' => $this->last_error ] );

			return false;
		}

		$version   = (int) get_option( self::OPTION_SCHEMA, 0 );
		$has_token = $this->column_exists( 'token' );

		if ( ! $has_token && '' !== (string) $this->wpdb->last_error ) {
			$this->last_error = 'column check failed: ' . $this->wpdb->last_error;
			$this->log_error( 'CatalogLock.ensure_schema_error', [ 'error' => $this->last_error ] );

			return false;
		}

		if ( ! $has_token ) {
			$alter = $this->wpdb->query(
				"ALTER TABLE {$this->table} ADD COLUMN token VARCHAR(64) NOT NULL DEFAULT ''"
			);

			if ( $this->query_failed( $alter ) ) {
				$this->last_error = 'alter table failed: ' . $this->wpdb->last_error;
				$this->log_error( 'CatalogLock.ensure_schema_error', [ 'error' => $this->last_error ] );

				return false;
			}
		}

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
				"SELECT holder, note, started_at, locked_until, token FROM {$this->table} WHERE id=1"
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
	 * @return array{holder: string, note: string, started_at: int, locked_until: int, expires_in: int, token: string, legacy: bool}|null
	 */
	private function format_status( ?array $row ): ?array {

		if ( ! is_array( $row ) || '' === (string) ( $row['holder'] ?? '' ) ) {
			return null;
		}

		$locked_until = (int) ( $row['locked_until'] ?? 0 );
		$token        = (string) ( $row['token'] ?? '' );

		return [
			'holder'       => (string) ( $row['holder'] ?? '' ),
			'note'         => (string) ( $row['note'] ?? '' ),
			'started_at'   => (int) ( $row['started_at'] ?? 0 ),
			'locked_until' => $locked_until,
			'expires_in'   => $locked_until > 0 ? max( 0, $locked_until - time() ) : 0,
			'token'        => $token,
			'legacy'       => '' === $token && $locked_until >= time(),
		];
	}


	private function rename_legacy_table(): bool {

		$canonical = $this->wpdb->prefix . self::TABLE_SUFFIX;

		if ( $this->table !== $canonical || self::$legacy_checked ) {
			return true;
		}

		$legacy        = $this->wpdb->prefix . self::LEGACY_TABLE_SUFFIX;
		$has_legacy    = $this->table_exists( $legacy );

		if ( '' !== (string) $this->wpdb->last_error ) {
			$this->log_error( 'CatalogLock.ensure_schema_error', [ 'error' => 'legacy table check failed: ' . $this->wpdb->last_error ] );

			return false;
		}

		$has_canonical = $this->table_exists( $canonical );

		if ( '' !== (string) $this->wpdb->last_error ) {
			$this->log_error( 'CatalogLock.ensure_schema_error', [ 'error' => 'canonical table check failed: ' . $this->wpdb->last_error ] );

			return false;
		}

		if ( $has_legacy && ! $has_canonical ) {
			$result = $this->wpdb->query( "RENAME TABLE {$legacy} TO {$canonical}" );

			if ( $this->query_failed( $result ) ) {
				$this->log_error(
					'CatalogLock.ensure_schema_error',
					[
						'error'     => 'legacy table rename failed: ' . $this->wpdb->last_error,
						'old_table' => $legacy,
						'new_table' => $canonical,
					]
				);

				return false;
			}
		}

		self::$legacy_checked = true;

		return true;
	}


	private function table_exists( string $table ): bool {

		return $this->wpdb->get_var( $this->wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}


	private function column_exists( string $column ): bool {

		return $this->wpdb->get_var( $this->wpdb->prepare( "SHOW COLUMNS FROM {$this->table} LIKE %s", $column ) ) === $column;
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
		$this->log_error( 'CatalogLock.acquire_error', [ 'error' => $error ] );

		return [
			'status'   => 'error',
			'acquired' => false,
			'token'    => '',
			'busy'     => null,
			'error'    => $error,
		];
	}


	/**
	 * @param array<string, mixed> $context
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


	private function mask_token( string $token ): string {

		if ( '' === $token ) {
			return '';
		}

		if ( strlen( $token ) <= 6 ) {
			return '***';
		}

		return substr( $token, 0, 6 ) . '…';
	}
}
