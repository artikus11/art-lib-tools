<?php

namespace Art\LibTools\Text;

/**
 * Детерминированный ключ источника товара (ADR-0014 §1).
 *
 * Контракт:
 * - URL зеркала/складчика (allowlist-хост + XenForo `/threads/(slug.)?<id>/`)
 *   даёт `xf:<thread_id>` — зеркала одного треда схлопываются в один ключ;
 * - любой другой URL — `url:<sha1(canonical_url)>`: зеркала/query/www/
 *   трекинг-параметры/trailing slash не влияют на ключ;
 * - не-XenForo сайт с путём `/threads/123/` не матчится как `xf:` (хост не в
 *   allowlist) — получается `url:`-ключ.
 *
 * Ключ хранится в `skl__dedup_source_key`/мете `_sklds_*` и используется
 * intake guard, донорским сканом и merge-картой; нормализатор — чистая
 * функция, БД не знает.
 */
class SourceKeyNormalizer {

	/** Трекинг-параметры, не влияющие на канонический URL. */
	private const TRACKING_PARAMS = [
		'utm_source',
		'utm_medium',
		'utm_campaign',
		'utm_term',
		'utm_content',
		'utm_id',
		'fbclid',
		'gclid',
		'yclid',
		'msclkid',
		'dclid',
		'twclid',
		'_ga',
		'mc_cid',
		'mc_eid',
		'igshid',
		'ref',
		'ref_src',
		'ref_url',
	];

	/**
	 * Ключ источника: `xf:<thread_id>` или `url:<sha1(canonical_url)>`.
	 *
	 * @param string    $url           Исходный URL (как в `_scrape_original_url`).
	 * @param string[]  $allowed_hosts Allowlist доменов-складчиков/зеркал
	 *                                 (без схемы; поддомены учитываются).
	 *
	 * @return array{source_key: string, key_type: string} key_type: `xf`|`url`.
	 */
	public function normalize( string $url, array $allowed_hosts ): array {

		$canonical = $this->canonical_url( $url );

		// lib-tools — WP-агностичная библиотека: чистый parse_url вместо wp_parse_url.
		$host = (string) ( parse_url( $canonical, PHP_URL_HOST ) ?: '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url

		if ( '' !== $host && $this->host_allowed( $host, $allowed_hosts ) ) {
			$thread_id = $this->thread_id_from_path( (string) ( parse_url( $canonical, PHP_URL_PATH ) ?: '' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url

			if ( null !== $thread_id ) {
				return [
					'source_key' => 'xf:' . $thread_id,
					'key_type'   => 'xf',
				];
			}
		}

		return [
			'source_key' => 'url:' . sha1( $canonical ),
			'key_type'   => 'url',
		];
	}


	/**
	 * Канонический URL: нижний регистр схемы/хоста, снятие `www.`, фрагмента
	 * и трекинг-параметров, сортировка оставшихся query-параметров, снятие
	 * хвостового слэша (кроме корня).
	 */
	public function canonical_url( string $url ): string {

		$url = trim( $url );

		if ( '' === $url || ! preg_match( '#^[a-z][a-z0-9+.\-]*://#i', $url ) ) {
			return $url;
		}

		// parse_url регистрозависим к схеме: опускаем регистр до разбора.
		$scheme_pos = strpos( $url, '://' );

		// Схема не меняет ключ (план Task 1): http/https эквивалентны,
		// канонический URL всегда https.
		$url = 'https://' . substr( $url, $scheme_pos + 3 );

		$scheme = 'https';
		$host   = strtolower( (string) ( parse_url( $url, PHP_URL_HOST ) ?: '' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- WP-агностичная библиотека.

		// Снятие www. (любой вложенности не требуется: ровно первый уровень).
		if ( str_starts_with( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}

		$port = (string) ( parse_url( $url, PHP_URL_PORT ) ?: '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- WP-агностичная библиотека.
		$path = (string) ( parse_url( $url, PHP_URL_PATH ) ?: '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- WP-агностичная библиотека.
		$query = (string) ( parse_url( $url, PHP_URL_QUERY ) ?: '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- WP-агностичная библиотека.

		// Снятие хвостового слэша пути (кроме корня «/»).
		if ( '' !== $path && '/' !== $path && str_ends_with( $path, '/' ) ) {
			$path = substr( $path, 0, -1 );
		}

		$query = $this->canonical_query( $query );

		$canonical = $scheme . '://' . $host . ( '' !== $port ? ':' . $port : '' ) . $path;

		if ( '' !== $query ) {
			$canonical .= '?' . $query;
		}

		return $canonical;
	}


	/**
	 * Отпечаток контента: HTML → нормализованный текст → sha1. Блоки
	 * script/style/noscript, комментарии и теги вырезаются, entities
	 * декодируются, whitespace сжимается. Для донора — опционально.
	 */
	public function content_fingerprint( string $html ): string {

		$html = (string) preg_replace( '/<!--.*?-->/s', ' ', $html );
		$html = (string) preg_replace( '#<(script|style|noscript)\b[^>]*>.*?</\1\s*>#is', ' ', $html );
		$html = (string) preg_replace( '/<[^>]+>/s', ' ', $html );
		$html = html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$html = (string) preg_replace( '/\s+/u', ' ', $html );

		return sha1( trim( $html ) );
	}


	/**
	 * Хост в allowlist: точное совпадение или поддомен (host = *.entry).
	 *
	 * @param string   $host          Хост канонического URL.
	 * @param string[] $allowed_hosts Allowlist доменов.
	 */
	private function host_allowed( string $host, array $allowed_hosts ): bool {

		foreach ( $allowed_hosts as $entry ) {
			$entry = strtolower( trim( (string) $entry ) );

			$entry = preg_replace( '#^https?://#', '', $entry ) ?? $entry;
			$entry = rtrim( $entry, '/' );
			$entry = str_starts_with( $entry, 'www.' ) ? substr( $entry, 4 ) : $entry;

			if ( '' === $entry ) {
				continue;
			}

			if ( $host === $entry || str_ends_with( $host, '.' . $entry ) ) {
				return true;
			}
		}

		return false;
	}


	/**
	 * Thread id из пути XenForo: `/threads/<id>/` или `/threads/<slug>.<id>/`.
	 * Не-XenForo-структуры (без `/threads/`) — null.
	 */
	private function thread_id_from_path( string $path ): ?int {

		if ( '' === $path || ! preg_match( '#/threads/(?:[^/]+\.)?(\d+)/?$#i', $path, $m ) ) {
			return null;
		}

		$id = (int) $m[1];

		return $id > 0 ? $id : null;
	}


	/**
	 * Канонический query: вырезание трекинг-параметров, сортировка по имени.
	 */
	private function canonical_query( string $query ): string {

		if ( '' === $query ) {
			return '';
		}

		parse_str( $query, $params );

		foreach ( self::TRACKING_PARAMS as $tracking ) {
			unset( $params[ $tracking ] );
		}

		if ( [] === $params ) {
			return '';
		}

		ksort( $params );

		return http_build_query( $params );
	}
}
