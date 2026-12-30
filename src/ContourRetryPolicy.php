<?php

namespace Art\LibTools;

/**
 * Единая политика ретраев/таймаутов контура (ADR-0016 §13, п. 2).
 *
 * Значения по умолчанию вынесены из плагинов (у каждого были «свои» константы
 * с одинаковой семантикой). Плагин может переопределить значение настройкой,
 * но семантика одна:
 *
 * - транзиентные причины (лок занят, maintenance, БД недоступна, HTTP 5xx/таймаут)
 *   → `deferred`/`waiting_*` с backoff+jitter, attempts элемента НЕ растут;
 * - ошибка обработки конкретного элемента → attempts+1 до `max_attempts`,
 *   затем терминальный `failed`/dead-letter;
 * - серия таймаутов/фаталов операции → `blocked`/`repeated_timeout` (ADR-0016 §12);
 * - destructive-операции — только ручной перезапуск.
 */
final class ContourRetryPolicy {

	/** Возраст stale `processing`/`running`-строки для reclaim без штрафа attempts. */
	public const STALE_SECONDS = 600;

	/** Базовый backoff между повторами (сек), комбинируется с джиттером. */
	public const BACKOFF = 300;

	/** Лимит попыток элемента до терминального `failed`/dead-letter. */
	public const MAX_ATTEMPTS = 5;

	/** Внутренний бюджет воркера (< claim Action Scheduler 300 с). */
	public const WORKER_BUDGET = 240;

	/** Таймаут исходящего HTTP-запроса к донору (сек). */
	public const HTTP_TIMEOUT = 30;

	/** Интервал периодического watchdog-тика (сек). */
	public const WATCHDOG_INTERVAL = 300;

	private const KEYS = [
		'stale_seconds',
		'backoff',
		'max_attempts',
		'worker_budget',
		'http_timeout',
		'watchdog_interval',
	];

	private const DEFAULTS = [
		'stale_seconds'     => self::STALE_SECONDS,
		'backoff'           => self::BACKOFF,
		'max_attempts'      => self::MAX_ATTEMPTS,
		'worker_budget'     => self::WORKER_BUDGET,
		'http_timeout'      => self::HTTP_TIMEOUT,
		'watchdog_interval' => self::WATCHDOG_INTERVAL,
	];


	/**
	 * Все значения политики с учётом фильтра-override.
	 *
	 * @return array{stale_seconds: int, backoff: int, max_attempts: int, worker_budget: int, http_timeout: int, watchdog_interval: int}
	 */
	public static function all(): array {

		/**
		 * Override дефолтов политики контура (настройки сайта/плагина).
		 * Ожидается массив с теми же ключами; неизвестные ключи отбрасываются,
		 * значения клампятся к >= 1.
		 *
		 * @param array<string, int> $defaults
		 */
		$filtered = apply_filters( 'skl_contour_retry_policy', self::DEFAULTS );

		if ( ! is_array( $filtered ) ) {
			return self::DEFAULTS;
		}

		$result = [];

		foreach ( self::KEYS as $key ) {
			$value = isset( $filtered[ $key ] ) ? (int) $filtered[ $key ] : self::DEFAULTS[ $key ];

			$result[ $key ] = max( 1, $value );
		}

		return $result;
	}


	/**
	 * Значение одного параметра политики.
	 */
	public static function get( string $key ): int {

		$all = self::all();

		return $all[ $key ] ?? self::DEFAULTS[ $key ] ?? 1;
	}
}
