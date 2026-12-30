<?php

namespace Art\LibTools;

/**
 * Единые коды состояний и причин блокировок/деградаций контура (ADR-0016 §11–§13).
 *
 * Машинные коды используются в durable-состояниях операций, логах, health-сводке
 * и `contour doctor` вместо «сырых» строк. Человекочитаемая причина выводится
 * рядом с кодом на стороне потребителя.
 */
final class ContourStatus {

	/**
	 * Модель состояния операции (ADR-0016 §11).
	 */
	public const STATE_RUNNING            = 'running';
	public const STATE_WAITING_LOCK       = 'waiting_lock';
	public const STATE_WAITING_DEPENDENCY = 'waiting_dependency';
	public const STATE_BLOCKED            = 'blocked';
	public const STATE_FAILED             = 'failed';

	/**
	 * Причины ожидания лока.
	 */
	public const CATALOG_BUSY      = 'catalog_busy';
	public const PRODUCT_LOCK_BUSY = 'product_lock_busy';
	public const STAGE_LOCK_BUSY   = 'stage_lock_busy';

	/**
	 * Причины ожидания зависимости.
	 */
	public const MERGE_LAG     = 'merge_lag';
	public const REGISTRY_GATE = 'registry_gate';
	public const ACTIVE_JOB    = 'active_job';

	/**
	 * Причины блокировки оператором.
	 */
	public const MAINTENANCE      = 'maintenance';
	public const DISK_LOW         = 'disk_low';
	public const NEED_PREVIEW     = 'need_preview';
	public const SCAN_RUNNING     = 'scan_running';
	public const CRON_STALLED     = 'cron_stalled';
	public const GUARD_ERROR      = 'guard_error';
	public const REPEATED_TIMEOUT = 'repeated_timeout';
	public const WORKER_FAILING   = 'worker_failing';
	public const DEDUP_FAILED_MANUAL = 'dedup_failed_manual';

	/**
	 * Причины деградации инфраструктуры/контура (ADR-0015 §10).
	 */
	public const DB_UNAVAILABLE      = 'db_unavailable';
	public const CONTOUR_DEGRADED    = 'contour_degraded';
	public const AS_IN_PROGRESS_STALE = 'as_in_progress_stale';
	public const DONOR_CIRCUIT_OPEN  = 'donor_circuit_open';
	public const SCHEMA_MISMATCH     = 'schema_mismatch';
	public const HASH_MISMATCH       = 'hash_mismatch';
	public const NOT_CONFIGURED      = 'not_configured';

	/**
	 * Доменные причины up/down-канала (ADR-0013/0014).
	 */
	public const CONFLICT          = 'conflict';
	public const INVALID_DOWNLOAD  = 'invalid_download';
	public const QUOTA_EXCEEDED    = 'quota_exceeded';
	public const RATE_LIMITED      = 'rate_limited';
	public const ANOMALY_SUSPECTED = 'anomaly_suspected';
	public const KILL_SWITCH       = 'kill_switch';

	/**
	 * Коды состояний в машиночитаемом списке (для провайдеров статуса и doctor).
	 *
	 * @return string[]
	 */
	public static function all(): array {

		return [
			self::CATALOG_BUSY,
			self::PRODUCT_LOCK_BUSY,
			self::STAGE_LOCK_BUSY,
			self::MERGE_LAG,
			self::REGISTRY_GATE,
			self::ACTIVE_JOB,
			self::MAINTENANCE,
			self::DISK_LOW,
			self::NEED_PREVIEW,
			self::SCAN_RUNNING,
			self::CRON_STALLED,
			self::GUARD_ERROR,
			self::REPEATED_TIMEOUT,
			self::WORKER_FAILING,
			self::DEDUP_FAILED_MANUAL,
			self::DB_UNAVAILABLE,
			self::CONTOUR_DEGRADED,
			self::AS_IN_PROGRESS_STALE,
			self::DONOR_CIRCUIT_OPEN,
			self::SCHEMA_MISMATCH,
			self::HASH_MISMATCH,
			self::NOT_CONFIGURED,
			self::CONFLICT,
			self::INVALID_DOWNLOAD,
			self::QUOTA_EXCEEDED,
			self::RATE_LIMITED,
			self::ANOMALY_SUSPECTED,
			self::KILL_SWITCH,
		];
	}
}
