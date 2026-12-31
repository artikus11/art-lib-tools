# Art Lib Tools

Набор переиспользуемых PHP-хелперов и утилит для разработки под WordPress и WooCommerce.

Пакет: `art/lib-tools` **2.2.0** (MIT). Неймспейс: `Art\LibTools\`.

Требования: PHP 8.3+, WordPress 5.5+. Это библиотека, не плагин: хуки регистрируются только после явного вызова
`boot()`.

---

## Установка

Подключается через Composer с указанием VCS-репозитория:

```json
{
  "repositories": [
    {
      "type": "vcs",
      "url": "https://github.com/artikus11/art-lib-tools.git"
    }
  ],
  "require": {
    "art/lib-tools": "dev-master"
  }
}
```

---

## Структура библиотеки

```text
art-lib-tools/
├── src/
│   ├── ActionScheduler/
│   │   └── StorePruner.php     # Очистка таблиц Action Scheduler
│   ├── Helpers/
│   │   ├── LogHelper.php       # Универсальное логирование (WooCommerce Logger + error_log)
│   │   ├── TextHelper.php      # Обрезка текста, очистка от шорткодов/медиа, склонение слов
│   │   ├── UrlAccessible.php   # Быстрая проверка доступности URL (HEAD/GET с fallback)
│   │   └── UrlNormalizer.php   # Нормализация URL с внутренним кэшированием
│   ├── Text/
│   │   └── TitleNormalizer.php # Нормализация заголовков: единый источник контракта title_hash
│   ├── ContourRole.php          # Роль сайта в контуре: SKL_CONTOUR_ROLE / опция (ADR-0016 §1)
│   ├── ContourStatus.php        # Единые коды состояний/причин контура (ADR-0016 §11)
│   ├── ContourRetryPolicy.php   # Единая политика ретраев/таймаутов контура (ADR-0016 §13)
│   ├── ContourMaintenance.php   # Maintenance-режим донора: флаг/TTL/heartbeat (ADR-0016 §10)
│   └── WordPress/
│       ├── CatalogLock.php          # Каталожный lease-лок с fencing-токеном (try_acquire/renew/assert/release/status)
│       ├── ProductOpLock.php        # Per-product lease-лок с fencing-токеном (ADR-0016 §7)
│       ├── ContourScheduleLock.php  # Lease-лок reconcile-тика расписаний (ADR-0016 §15)
│       ├── LocalPlugins/
│       │   └── PluginUpdateDisabler.php  # Отключение проверок обновлений для локальных/самописных плагинов
│       └── WooCommerce/
│           └── HPOSCompatible.php        # Декларация совместимости с HPOS (High-Performance Order Storage)
├── tests/                      # PHPUnit + WP_Mock
├── phpunit.xml.dist
└── phpcs.xml
```

---

## Использование

### Helpers

#### `LogHelper`

Пишет сообщения в WooCommerce Logger (если WooCommerce активен) или использует системный `error_log`. Позволяет
привязать отладку к переключателю в опциях плагина.

```php
use Art\LibTools\Helpers\LogHelper;

// Обычная запись
LogHelper::log( 'Данные обработаны успешно', 'info', 'my-plugin-slug' );

// Логирование массивов/объектов
LogHelper::log( $data_array, 'debug', 'my-plugin-slug' );

// Запись с проверкой флага в get_option('my_plugin_settings')['debug_logging']
// Сообщения уровня 'error' пишутся всегда, независимо от настройки
LogHelper::log( $debug_info, 'debug', 'my-plugin-slug', 'my_plugin_settings' );
```

---

#### `TextHelper`

Содержит методы для безопасной очистки и форматирования текста.

```php
use Art\LibTools\Helpers\TextHelper;

// Обрезка текста (удаляет теги, медиа, Gutenberg-блоки и шорткоды)
$short_text = TextHelper::get_truncate( $post_content, 50, 'letters', '...' );
$short_words = TextHelper::get_truncate( $post_content, 20, 'words' );

// Склонение слов после чисел
echo 1 . ' ' . TextHelper::plural_form( 1, 'книга,книги,книг' );  // 1 книга
echo 3 . ' ' . TextHelper::plural_form( 3, [ 'товар', 'товара', 'товаров' ] ); // 3 товара
```

---

#### `UrlAccessible`

Проверяет доступность URL с помощью `HEAD`-запроса. В случае ответа `405 Method Not Allowed` выполняет повторный
диапазонный `GET`-запрос.

```php
use Art\LibTools\Helpers\UrlAccessible;

$is_online = UrlAccessible::is_url_accessible( 'https://example.com/file.jpg', [
    'timeout' => 3,
] );

if ( $is_online ) {
    // URL доступен
}
```

---

#### `UrlNormalizer`

Заменяет CDN/субдоменные варианты ссылок на канонические и кэширует результаты в памяти во избежание повторной обработки
на больших массивах данных.

```php
use Art\LibTools\Helpers\UrlNormalizer;

// Нормализация отдельного URL
$clean_url = UrlNormalizer::normalize_url( 'https://s1.example.com/image.jpg' );

// Рекурсивная нормализация массива
$clean_array = UrlNormalizer::process_array( $data_array );

// Очистка внутреннего кэша
UrlNormalizer::clear_cache();
```

---

### Text

#### `TitleNormalizer`

Нормализация заголовков: единый источник цепочки
`html_entity_decode -> mb_strtolower -> тире -> '-' -> сжатие -> trim` и контракта
`title_hash = md5( normalize_title )` для skl-плагинов (feed / dedup / title-uniq).

```php
use Art\LibTools\Text\TitleNormalizer;

$n = new TitleNormalizer();

// Каноническая нормализация title
$normalized = $n->normalize_title( 'SEO — Оптимизация' ); // 'seo-оптимизация'

// Срез одного хвостового WP-суффикса уникализации slug (-2, -3, ...)
$slug = $n->slug_strip_suffix( 'vykroyka-123-2' ); // 'vykroyka-123'
```

---

### Action Scheduler

#### `StorePruner`

Удаляет строки `actionscheduler_actions` (и связанные claims/logs) без `TRUNCATE`. 
* `prune_*` — один `SELECT … LIMIT`.
* `sweep_*` крутит это в PHP, пока есть что удалять, и не ставит задач в Action Scheduler.
* `forget_actions` снимает конкретные id после успешного выполнения. Site-wide `pending` / `in-progress` библиотека 
  не запрещает: это ограничение хоста.

```php
use Art\LibTools\ActionScheduler\StorePruner;

global $wpdb;

$pruner = new StorePruner( $wpdb );

// Гигиена: все группы, complete/failed/canceled старше суток по last_attempt_gmt.
$deleted = $pruner->sweep_actions(
	[ 'complete', 'failed', 'canceled' ],
	StorePruner::DEFAULT_CHUNK,
	null,
	DAY_IN_SECONDS
);

// Сброс очереди плагина (включая pending своей группы).
$deleted = $pruner->sweep_actions(
	[ 'complete', 'failed', 'canceled', 'pending', 'in-progress' ],
	StorePruner::DEFAULT_CHUNK,
	'sklpf_group',
	null
);

// Самоудаление после успеха.
$pruner->forget_actions( [ $action_id ] );

// Orphan-логи и логи старше порога.
$logs_deleted = $pruner->sweep_logs( StorePruner::DEFAULT_CHUNK, DAY_IN_SECONDS );
```

Если таблиц AS нет или группа не найдена, методы возвращают `0`. Логи пишутся в source `art-lib-tools`.

---

### WordPress & WooCommerce

#### `CatalogLock`

Каталожный lease-лок: одна строка (`id=1`) в общей таблице `wp_skl__lock_catalog`. Защищает фоновые полные
проходы записи каталога (`wp_posts`/`wp_postmeta`) от параллельной работы (skl-title-uniq apply,
skl-dedup-scan scan+purge, skl-title-registry и skl-product-feed backfill). Лок advisory — защищает только тех,
кто вызывает `CatalogLock`; MySQL `GET_LOCK()` не используется (привязан к соединению, не имеет TTL и
наблюдаемого состояния).

Владение определяется парой `(holder, token)` — fencing-токеном Action Scheduler-действия. Реентрантности по
`holder` нет: тот же `holder` с другим токеном получает `busy`; идемпотентный повтор того же `(holder, token)`
допустим. TTL lease по умолчанию — 600 с, минимум — 30 с. Порядок порогов контура:
`action_budget 240 < AS timeout ~300 < watchdog stale 450 < lease TTL 600`.

```php
use Art\LibTools\WordPress\CatalogLock;

$lock = new CatalogLock();

// Захват lease: статус acquired / busy / error (ошибка БД/DDL — fail-closed).
$holder = 'skl-title-uniq';
$token  = $lock->generate_token();
$result = $lock->try_acquire( $holder, 'scan_42', CatalogLock::DEFAULT_TTL, $token );

if ( 'error' === $result['status'] ) {
    // Ошибка БД/миграции: не писать, отложить с backoff (ERROR-лог CatalogLock.acquire_error).
} elseif ( 'busy' === $result['status'] ) {
    // Каталог занят: $result['busy']['holder'], ['expires_in'], ['legacy'].
} else {
    // Продлить lease в начале AS-действия и на длинных циклах.
    $lock->renew( $holder, $token, 600 );

    // Проверить владение перед записью каталога.
    if ( $lock->assert( $token ) ) {
        // ... запись ...
    }

    // Освободить только своим токеном (идемпотентно).
    $lock->release( $holder, $token );
}

// Watchdog/stop/recovery: снять лок только по сохранённому токену упавшей операции.
$lock->release_if_token( $saved_token );

// Явное административное снятие (только из UI/CLI под capability+nonce).
$lock->force_release( 'manual admin' );

// Текущее состояние: holder, note, started_at, locked_until, expires_in, token, legacy
// (legacy=true — активный лок старого vendor 1.x с token='') или null.
$status = $lock->status();
```

Совместимая обёртка `acquire( $holder, $note, $ttl, $token )` возвращает `null` только при успехе, при `busy` —
массив `status()`, при ошибке БД/DDL — массив с ключом `error` (никогда не `null`); токен последнего успешного
`acquire()` доступен через `last_token()`.

Таблица создаётся автоматически из `try_acquire`/`acquire` (через `ensure_schema`, `CREATE TABLE IF NOT EXISTS`).
Схема версионируется опцией `art_lib_tools_catalog_lock_schema = 2`: существующая таблица без колонки
`token VARCHAR(64) NOT NULL DEFAULT ''` получает идемпотентный `ALTER TABLE` (однократно, с проверкой
`SHOW COLUMNS`). Ошибка CREATE/ALTER возвращает `status='error'` и не считается захватом.

Совместимость при пошаговой раскатке (ADR-0015 §2): строка с `token=''` и неистёкшим `locked_until` — активный
legacy-лок 1.x, новый `try_acquire` возвращает `busy` до истечения TTL (или до явного `force_release()`);
`status()` помечает такую строку `legacy: true`. `renew`/`assert`/`release` требуют непустой токен.

Ленивая миграция ADR-0004: при первом `ensure_schema` легаси-таблица `skl_catalog_lock` переименовывается в
`skl__lock_catalog` (только если старое имя существует, а нового нет; проверка — раз на процесс). Суффикс
таблицы переопределяется в тестах вторым аргументом конструктора — для него ренейминг не выполняется.

---

#### `ProductOpLock`

Per-product lease-лок с fencing-токеном (ADR-0016 §7): сериализует точечные мутации товара между
плагинами контура (merge/restore/sweep/feed create/apply-update/приём апдейтов на доноре). Таблица
`wp_skl__lock_product` (`product_id` PK); TTL по умолчанию 120 с; занятый лок → `deferred` с backoff
(не ошибка товара, attempts не растут). Порядок захвата: `CatalogLock` (полные проходы) →
`ProductOpLock` (точечные операции) → запись; при двух товарах (victim+survivor) — захват по
возрастанию `product_id`.

```php
use Art\LibTools\WordPress\ProductOpLock;

$lock = new ProductOpLock();

$result = $lock->try_acquire( $product_id, 'skl-product-update', 'apply-update' );

if ( ! $result['acquired'] ) {
    // busy → deferred с backoff: $result['busy']['holder'/'note'/'expires_in']
    return;
}

$token = $result['token'];

try {
    // мутация товара; для долгих чанков — $lock->renew( $product_id, 'skl-product-update', $token );
} finally {
    $lock->release( $product_id, 'skl-product-update', $token );
}

// Watchdog/stop: снять все локи токена (victim+survivor)
$lock->release_if_token( $token );

// Сводка для health-сводки: ['locked' => N, 'holders' => [...], 'oldest_started_at' => ts]
$lock->summary();
```

---

#### `ContourRole`, `ContourStatus`, `ContourRetryPolicy`, `ContourMaintenance`

Общий слой контура (ADR-0016 §1/§10/§11/§13): роль сайта, машинные коды состояний, единые дефолты
ретраев/таймаутов, maintenance-режим донора.

```php
use Art\LibTools\{ContourRole, ContourStatus, ContourRetryPolicy, ContourMaintenance};

if ( ContourRole::is_donor() ) { /* донорские подсистемы */ }

// Роль: константа SKL_CONTOUR_ROLE > опция (только local/development) > default 'satellite'
$source = ContourRole::role_source(); // 'constant' | 'option' | 'default'

// Дефолты политики ретраев (override фильтром skl_contour_retry_policy)
$budget = ContourRetryPolicy::get( 'worker_budget' );      // 240
$stale  = ContourRetryPolicy::get( 'stale_seconds' );      // 600

// Коды состояний в durable-состояниях/логах/health
$status = ContourStatus::PRODUCT_LOCK_BUSY;

// Maintenance донора (TTL + heartbeat; константа SKL_CONTOUR_MAINTENANCE — аварийный рубильник)
ContourMaintenance::enable( 'DDL backfill', 1800 );
ContourMaintenance::heartbeat();
ContourMaintenance::is_active();
ContourMaintenance::details();
ContourMaintenance::disable();
```

---

#### `ContourScheduleLock`

Lease-лок reconcile-тика расписаний (ADR-0016 §15): один лок на весь контур. Все изменения
расписаний (`as_unschedule_all_actions`, создание/замена recurring-действий) — только под ним;
TTL 120 с > бюджета reconcile; таблица `wp_skl__lock_schedule` (одна строка).

```php
use Art\LibTools\WordPress\ContourScheduleLock;

$lock = new ContourScheduleLock();

$result = $lock->try_acquire( 'sklpc_scheduler', 'reconcile tick' );

if ( $result['acquired'] ) {
    try {
        // reconcile: собрать манифесты, сравнить с live, создать/отменить дубли
    } finally {
        $lock->release( 'sklpc_scheduler', $result['token'] );
    }
} elseif ( 'busy' === $result['status'] ) {
    // кто-то уже делает reconcile: $result['busy']['holder'/'expires_in']
}
```

---

#### `DbTable`

Runtime-резолвер имён таблиц для переходного периода ADR-0004 (поплагинный роллаут). Читающий плагин передаёт
список кандидатов — каноническое имя (`skl__*`) первым, легаси-литерал вторым — и получает первое существующее
имя в БД. Позитивные совпадения кешируются на время запроса; когда ни одно имя не найдено, возвращается первый
кандидат без кеша (следующий вызов перепроверит БД).

```php
use Art\LibTools\WordPress\DbTable;

$table = DbTable::resolve(
    [ 'skl__uniq_journal', 'skltu_journal' ], // каноническое имя первым
    $wpdb
);

$row = $wpdb->get_row( "SELECT * FROM {$table} WHERE ..." );

// Сброс кеша резолва (тесты, долгоживущие процессы после ручных миграций)
DbTable::flush();
```

---

#### `PluginUpdateDisabler`

Удаляет выбранные плагины из структуры `site_transient_update_plugins`, предотвращая лишние запросы на сервер обновлений
и перехватывая окна информации о плагине.

```php
use Art\LibTools\WordPress\LocalPlugins\PluginUpdateDisabler;

$disabler = new PluginUpdateDisabler();

$disabler->register(
    'my-custom-plugin',                   // Slug плагина
    'my-custom-plugin/my-custom-plugin.php', // Относительный путь к главному файлу
    [
        'name'    => 'My Custom Plugin',
        'version' => '1.0.0',
    ]
);

$disabler->boot();
```

---

#### `HPOSCompatible`

Безопасно декларирует совместимость с High-Performance Order Storage (HPOS) в WooCommerce на событии
`before_woocommerce_init`.

```php
use Art\LibTools\WordPress\WooCommerce\HPOSCompatible;

// В основном файле плагина:
$hpos = new HPOSCompatible( __FILE__, true );
$hpos->boot();
```

---

## Changelog

### 2.3.0 — 2026-12-31

- `Text\SourceKeyNormalizer` (ADR-0014 §1, Task 1): детерминированный ключ источника товара —
  `xf:<thread_id>` для allowlist-хостов с XenForo-путём `/threads/(slug.)?<id>/` (зеркала одного
  треда дают один ключ), иначе `url:<sha1(canonical_url)>`. `canonical_url()`: нижний регистр
  хоста, http/https эквивалентны (схема не меняет ключ), снятие `www.`/фрагмента/трекинг-query,
  сортировка оставшихся параметров, снятие хвостового слэша. `content_fingerprint()`: HTML →
  нормализованный текст → sha1. Класс WP-агностичный (чистый parse_url).

### 2.2.0 — 2026-12-30

- `WordPress\ContourScheduleLock` (ADR-0016 §15, G14): lease-лок reconcile-тика расписаний контура,
  одна строка в таблице `wp_skl__lock_schedule` (`id` PK = 1; опция схемы
  `art_lib_tools_schedule_lock_schema = 1`). API: `try_acquire(holder, note, ttl, token)`
  (`acquired`/`busy`/`error`, fail-closed при ошибке БД/DDL), `renew()`, `assert(holder, token)`,
  `release(holder, token)`, `release_if_token(token)`, `status()`, `last_error()`. TTL по умолчанию
  120 с (> бюджета reconcile), минимум 30 с. Владение = пара (holder, token); истёкший TTL —
  безопасный перехват (reconcile идемпотентен). Заменяет самодельные option-локи расписаний.
- Тесты: `tests/WordPress/ContourScheduleLockTest.php`.

### 2.1.0 — 2026-12-30

- `WordPress\ProductOpLock` (ADR-0016 §7): per-product lease-лок с fencing-токеном в общей таблице
  `wp_skl__lock_product` (`product_id` PK, `holder`, `note`, `token`, `started_at`, `locked_until`;
  TTL по умолчанию 120 с, минимум 30 с; опция схемы `art_lib_tools_product_lock_schema = 1`).
  API: `try_acquire(product_id, …)` (`acquired`/`busy`/`error`, fail-closed при ошибке БД/DDL),
  `renew()`, `assert()`, `release(product_id, holder, token)`, `release_if_token(token)`
  (снимает все локи токена — victim+survivor), `status(product_id)`, `summary()` (агрегат для
  health-сводки: число заблокированных товаров, держатели, старейшее ожидание). Гигиена:
  строки, истёкшие дольше `PRUNE_AGE = 3600` с, вычищаются при `ensure_schema()`.
- `ContourRole` (ADR-0016 §1): роль сайта `donor`/`satellite` из константы `SKL_CONTOUR_ROLE`;
  фолбэк на опцию `skl_contour_role` — только в `local`/`development`; `role_source()` для doctor;
  `is_donor()`/`is_satellite()`.
- `ContourRetryPolicy` (ADR-0016 §13): единые дефолты контура — `stale_seconds=600`, `backoff=300`,
  `max_attempts=5`, `worker_budget=240` (< claim AS 300), `http_timeout=30`, `watchdog_interval=300`;
  override фильтром `skl_contour_retry_policy` (неизвестные ключи отбрасываются, значения >= 1).
- `ContourStatus` (ADR-0016 §11): машинные коды состояний операций (`running/waiting_lock/
  waiting_dependency/blocked/failed`) и причин (`catalog_busy`, `product_lock_busy`, `merge_lag`,
  `maintenance`, `disk_low`, `repeated_timeout`, `db_unavailable`, `donor_circuit_open`, `conflict`,
  `quota_exceeded`, …).
- `ContourMaintenance` (ADR-0016 §10): maintenance-режим донора с TTL/heartbeat (опция
  `skl_contour_maintenance`) и аварийной константой `SKL_CONTOUR_MAINTENANCE`; `enable/disable/
  heartbeat/is_active/until/reason/details`; повторное включение не сбрасывает первую причину/`enabled_at`.
- Тесты: `tests/WordPress/ProductOpLockTest.php`, `tests/ContourMaintenanceTest.php`,
  `tests/ContourRetryPolicyTest.php`, `tests/ContourRoleTest.php`; `wpdb`-стаб дополнен `get_results`.

### 2.0.0 — 2026-12-28

- **Breaking:** `WordPress\CatalogLock` — lease с fencing-токеном (ADR-0010):
  - схема `wp_skl__lock_catalog` дополнена `token VARCHAR(64) NOT NULL DEFAULT ''`, версионная идемпотентная
    миграция `ALTER TABLE` (опция `art_lib_tools_catalog_lock_schema = 2`);
  - новый API: `generate_token()`, `try_acquire()` (`acquired`/`busy`/`error`, fail-closed при ошибке БД/DDL),
    `acquire()` (BC-обёртка), `last_token()`, `renew()`, `assert()`, `release(holder, token)`,
    `release_if_token()`, `force_release()`, `status()` с `token`/`expires_in`/`legacy`; `touch()` и
    `release(holder)` удалены; TTL по умолчанию 600 с (минимум 30 с);
  - реентрантность по `holder` удалена (тот же `holder` с другим токеном — `busy`);
  - legacy-совместимость (ADR-0015 §2): строка с `token=''` и активным `locked_until` — занятый лок 1.x
    (`busy` до истечения TTL, `status()['legacy'] = true`, WARN `catalog_lock_legacy_busy`).
- `tests/WordPress/CatalogLockTest.php` переписан под новый API (миграция, fencing, ошибки БД/DDL, legacy).

### 1.8.0 — 2026-12-11

- `Helpers\LogHelper` — нормализация debug-флага гейта: чекбокс «Включить дебаг» принимается в любых
  форматах хранилищ сети — bool (art/settings `Checkbox::sanitize()`), `'yes'/'no'` (WC-чекбокс),
  `'1'`/`1` (легаси), `'true'` (регистр/пробелы не важны). Раньше гейт сравнивал строго с `'1'` —
  bool и 'yes' молча закрывали info/debug даже при включённой настройке (латентный баг потребителей,
  зовущих либу с `option_key`). Регрессия: `tests/Helpers/LogHelperTest.php` (20 тестов).

### 1.7.0 — 2026-10-18

- `WordPress\DbTable` — runtime-резолвер имён таблиц переходного периода ADR-0004: `resolve()` возвращает первое
  существующее имя из кандидатов (каноническое `skl__*` первым, легаси вторым), позитивные совпадения кешируются
  на время запроса.
- `WordPress\DbTable::flush()` — сброс кеша резолва для тестов и долгоживущих процессов.
- `WordPress\CatalogLock` — дефолтная таблица лока переведена на `wp_skl__lock_catalog`; ленивая миграция легаси
  `skl_catalog_lock` (ADR-0004); из методов удалены не-error лог-вызовы (info/warn/debug), `error` сохранён.
- `chore`: очистка лишнего логирования в библиотеке (только уровень `error`).

### 1.6.0 — 2026-10-02

- `WordPress\CatalogLock` — каталожный мьютекс фоновых полных проходов записи каталога: `acquire` / `touch` / `release` / `status` + тесты.
- `Text\TitleNormalizer` — единый нормализатор заголовков (контракт `title_hash`, `slug_strip_suffix`).
- `docs`: описание `CatalogLock` в README (структура + пример использования).
- `chore`: синхронизация `composer.lock` (content-hash) после бампа версии.

### 1.5.1 — 2026-09-28

- `ActionScheduler\StorePruner`: проверка по времени завершения — `sweep_actions` по `last_attempt_gmt`.
- Очистка от лишних логов.

### 1.5.0 — 2026-09-10

- `ActionScheduler\StorePruner` — безопасная очистка таблиц Action Scheduler (`prune_*` / `sweep_*` / `forget_actions` / `sweep_logs`).

### 1.3.0 — 2026-08-14

- `Helpers\UrlAccessible` — дополнительный хелпер для проверки на битую ссылку (HEAD с fallback на диапазонный GET).
- PHPUnit-тесты для хелперов и WP-утилит.
- Актуализация версии и README.

### 1.2.0 — 2026-07-19

- Дополнительные хелперы для текста и URL: `TextHelper` (`get_truncate`, `plural_form`) и `UrlNormalizer` (нормализация URL с кэшированием).

### 1.1.0 — 2026-04-22

- `WordPress\LocalPlugins\PluginUpdateDisabler` — отключение проверок обновлений для локальных/самописных плагинов.
- `WordPress\WooCommerce\HPOSCompatible` — декларация совместимости с High-Performance Order Storage.

### 1.0.0 — 2026-03-25

- Первый релиз библиотеки: инициализация репозитория, неймспейс `Art\LibTools\`, форматирование кода.

---

## Разработка

```bash
composer install
composer test    # PHPUnit 9 + WP_Mock
composer phpcs   # WordPress Coding Standards
composer phpcbf  # автоисправление стиля
```

Юнит-тесты покрывают хелперы (`LogHelper`, `TextHelper`, `UrlAccessible`, `UrlNormalizer`), `TitleNormalizer`,
`StorePruner` и WP-классы (
`CatalogLock`, `PluginUpdateDisabler`, `HPOSCompatible`). WordPress-функции мокаются через WP_Mock, WooCommerce `FeaturesUtil` — через
stub в `tests/stubs/`.
