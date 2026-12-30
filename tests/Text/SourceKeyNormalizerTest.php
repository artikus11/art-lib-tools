<?php

namespace Art\LibTools\Tests\Text;

use Art\LibTools\Tests\TestCase;
use Art\LibTools\Text\SourceKeyNormalizer;

class SourceKeyNormalizerTest extends TestCase {

	/**
	 * Allowlist доменов-складчиков/зеркал (docs/parsing-source-spec.md §0).
	 *
	 * @return string[]
	 */
	private function hosts(): array {

		return [
			'skladchiki.com',
			'skladchiki.cc',
			'skladchiki.pro',
			'sklatchiki.ru',
			'sklatchiki.red',
			'sklatchiki.su',
			'sklatchiki.one',
			'copy-text1.com',
		];
	}

	public function test_mirrors_of_same_thread_share_xf_key(): void {

		$n = new SourceKeyNormalizer();

		$urls = [
			'https://skladchiki.com/threads/12345/',
			'https://s10.skladchiki.cc/threads/moj-kurs.12345/',
			'https://s2.skladchiki.pro/threads/moj-kurs.12345/',
			'https://s1.sklatchiki.ru/threads/moj-kurs.12345/',
			'https://s1.sklatchiki.red/threads/moj-kurs.12345',
			'https://www.sklatchiki.su/threads/12345/',
			'https://sklatchiki.one/threads/moj-kurs.12345/?page=2',
		];

		$keys = [];

		foreach ( $urls as $url ) {
			$keys[] = $n->normalize( $url, $this->hosts() );
		}

		foreach ( $keys as $key ) {
			$this->assertSame( [ 'source_key' => 'xf:12345', 'key_type' => 'xf' ], $key );
		}
	}

	public function test_not_xenforo_host_with_threads_path_gets_url_key(): void {

		$n = new SourceKeyNormalizer();

		$key = $n->normalize( 'https://example.com/threads/123/', $this->hosts() );

		$this->assertSame( 'url', $key['key_type'] );
		$this->assertStringStartsWith( 'url:', $key['source_key'] );
	}

	public function test_query_trailing_slash_www_and_scheme_do_not_change_url_key(): void {

		$n = new SourceKeyNormalizer();

		$base    = $n->normalize( 'https://example.com/catalog/kurs-osnovy-seo', $this->hosts() );
		$variants = [
			'http://EXAMPLE.com/catalog/kurs-osnovy-seo/',
			'https://www.example.com/catalog/kurs-osnovy-seo/',
			'https://example.com/catalog/kurs-osnovy-seo/?utm_source=telegram&fbclid=abc',
		];

		foreach ( $variants as $variant ) {
			$this->assertSame( $base['source_key'], $n->normalize( $variant, $this->hosts() )['source_key'], $variant );
		}

		// Некстровые query-параметры остаются в каноническом URL — меняют ключ.
		$this->assertNotSame(
			$base['source_key'],
			$n->normalize( 'https://example.com/catalog/kurs-osnovy-seo/?page=2', $this->hosts() )['source_key']
		);
	}

	public function test_different_urls_get_different_url_keys(): void {

		$n = new SourceKeyNormalizer();

		$first  = $n->normalize( 'https://example.com/a/1', $this->hosts() );
		$second = $n->normalize( 'https://example.com/a/2', $this->hosts() );

		$this->assertNotSame( $first['source_key'], $second['source_key'] );
	}

	public function test_cyrillic_and_spaces_in_slug_do_not_break_thread_id(): void {

		$n = new SourceKeyNormalizer();

		$key = $n->normalize(
			'https://skladchiki.com/threads/' . rawurlencode( 'курс seo для всех' ) . '.999/',
			$this->hosts()
		);

		$this->assertSame( [ 'source_key' => 'xf:999', 'key_type' => 'xf' ], $key );
	}

	public function test_thread_url_without_id_is_url_key(): void {

		$n = new SourceKeyNormalizer();

		$key = $n->normalize( 'https://skladchiki.com/threads/', $this->hosts() );

		$this->assertSame( 'url', $key['key_type'] );
	}

	public function test_non_thread_path_on_allowed_host_is_url_key(): void {

		$n = new SourceKeyNormalizer();

		$key = $n->normalize( 'https://skladchiki.com/threads', $this->hosts() );

		$this->assertSame( 'url', $key['key_type'] );
	}

	public function test_empty_allowlist_never_matches_xf(): void {

		$n = new SourceKeyNormalizer();

		$key = $n->normalize( 'https://skladchiki.com/threads/123/', [] );

		$this->assertSame( 'url', $key['key_type'] );
	}

	public function test_canonical_url_sorts_query_and_strips_fragment(): void {

		$n = new SourceKeyNormalizer();

		$this->assertSame(
			'https://example.com/page?a=1&b=2',
			$n->canonical_url( 'HTTPS://WWW.Example.com/page/?b=2&a=1#section' )
		);
	}

	public function test_canonical_url_keeps_non_http_input_asis(): void {

		$n = new SourceKeyNormalizer();

		$this->assertSame( '', $n->canonical_url( '' ) );
		$this->assertSame( 'not-a-url', $n->canonical_url( 'not-a-url' ) );
	}

	public function test_content_fingerprint_stable_across_whitespace_and_tags(): void {

		$n = new SourceKeyNormalizer();

		$html = "<div><p>Курс  SEO <strong>основы</strong></p><script>var x=1;</script><!-- note --></div>";

		$this->assertSame( $n->content_fingerprint( $html ), $n->content_fingerprint( "<div>  <p>Курс SEO <strong>основы</strong> </p>  </div>" ) );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{40}$/', $n->content_fingerprint( $html ) );
		$this->assertNotSame( $n->content_fingerprint( $html ), $n->content_fingerprint( '<p>другой текст</p>' ) );
	}
}
