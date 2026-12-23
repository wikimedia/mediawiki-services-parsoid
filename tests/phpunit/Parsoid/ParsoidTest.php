<?php
declare( strict_types = 1 );

namespace Test\Parsoid;

use Wikimedia\Bcp47Code\Bcp47CodeValue;
use Wikimedia\JsonCodec\JsonCodec;
use Wikimedia\Parsoid\Core\HtmlPageBundle;
use Wikimedia\Parsoid\Mocks\MockDataAccess;
use Wikimedia\Parsoid\Mocks\MockMetrics;
use Wikimedia\Parsoid\Mocks\MockPageConfig;
use Wikimedia\Parsoid\Mocks\MockPageContent;
use Wikimedia\Parsoid\Mocks\MockSiteConfig;
use Wikimedia\Parsoid\Parsoid;
use Wikimedia\Parsoid\Utils\PHPUtils;

/**
 * Test the entrypoint to the library.
 *
 * @coversDefaultClass \Wikimedia\Parsoid\Parsoid
 */
class ParsoidTest extends \PHPUnit\Framework\TestCase {

	private static string $defaultContentVersion = Parsoid::AVAILABLE_VERSIONS[0];

	/**
	 * @covers ::wikitext2html
	 * @dataProvider provideWt2Html
	 */
	public function testWt2Html( string $wt, string $expected, array $parserOpts = [] ) {
		$opts = [];

		$siteConfig = new MockSiteConfig( $opts );
		$dataAccess = new MockDataAccess( $siteConfig, $opts );
		$parsoid = new Parsoid( $siteConfig, $dataAccess );

		$pageContent = new MockPageContent( [ 'main' => $wt ] );
		$pageConfig = new MockPageConfig( $siteConfig, $opts, $pageContent );
		$out = $parsoid->wikitext2html( $pageConfig, $parserOpts );
		if ( !empty( $parserOpts['pageBundle'] ) ) {
			$this->assertTrue( $out instanceof HtmlPageBundle );
			$this->assertEquals( $expected, $out->html );
			if ( isset( $parserOpts['expectedIds'] ) ) {
				$this->assertEquals(
					PHPUtils::jsonDecode( $parserOpts['expectedIds'] ),
					$out->parsoid['ids']
				);
			}
		} else {
			$this->assertEquals( $expected, $out );
		}
	}

	public static function provideWt2Html(): array {
		return [
			[
				"'''hi ho'''",
				"<p data-parsoid='{\"dsr\":[0,11,0,0]}'><b data-parsoid='{\"dsr\":[0,11,3,3]}'>hi ho</b></p>",
				[
					'body_only' => true,
					'wrapSections' => false,
				]
			],
			[
				"'''hi ho'''",
				"<p id=\"mwAQ\"><b id=\"mwAg\">hi ho</b></p>",
				[
					'body_only' => true,
					'wrapSections' => false,
					'pageBundle' => true,
				]
			],
			// T415477: The first node keeps the duplicate id. Each node
			// keeps its own data-parsoid.
			[
				"<div id='test'>abc</div><div id='test'>123</div>",
				'<div id="test">abc</div><div id="mwAQ" data-x-id="test">123</div>',
				[
					'body_only' => true,
					'wrapSections' => false,
					'pageBundle' => true,
					'expectedIds' => '{"test":{"stx":"html","dsr":[0,24,15,6]},' .
						'"mwAA":{"dsr":[0,48,0,0]},"mwAQ":{"stx":"html","dsr":[24,48,15,6]}}',
				]
			],
			[
				"<div id='test'>a</div>\n<span id='test'>b</span>",
				"<div id=\"test\">a</div>\n<p id=\"mwAQ\"><span id=\"mwAg\" data-x-id=\"test\">b</span></p>",
				[
					'body_only' => true,
					'wrapSections' => false,
					'pageBundle' => true,
					'expectedIds' => '{"test":{"stx":"html","dsr":[0,22,15,6]},' .
						'"mwAA":{"dsr":[0,47,0,0]},"mwAQ":{"dsr":[23,47,0,0]},' .
						'"mwAg":{"stx":"html","dsr":[23,47,16,7]}}',
				]
			],
			[
				"<div id='mwtest'>abc</div><div id='mwtest'>123</div>",
				'<div id="mwtest">abc</div><div id="mwAQ" data-x-id="mwtest">123</div>',
				[
					'body_only' => true,
					'wrapSections' => false,
					'pageBundle' => true,
				]
			],
		];
	}

	/**
	 * @covers ::wikitext2lint
	 * @dataProvider provideWt2Lint
	 */
	public function testWt2Lint( $wt, $expected, $parserOpts = [] ) {
		$opts = [
			'linting' => true,
		];

		$siteConfig = new MockSiteConfig( $opts );
		$dataAccess = new MockDataAccess( $siteConfig, $opts );
		$parsoid = new Parsoid( $siteConfig, $dataAccess );

		$pageContent = new MockPageContent( [ 'main' => $wt ] );
		$pageConfig = new MockPageConfig( $siteConfig, $opts, $pageContent );
		$lint = $parsoid->wikitext2lint( $pageConfig, $parserOpts );
		$this->assertEquals( $expected, $lint );
	}

	public static function provideWt2Lint() {
		return [
			[
				"[http://google.com This is [[Google]]'s search page]",
				[
					[
						'type' => 'wikilink-in-extlink',
						'dsr' => [ 0, 52, 19, 1 ],
						'params' => [],
						'templateInfo' => null,
					]
				]
			]
		];
	}

	/**
	 * @covers ::html2wikitext
	 * @dataProvider provideHtml2Wt
	 */
	public function testHtml2Wt( $input, $expected, $parserOpts = [] ) {
		$opts = [];

		$siteConfig = new MockSiteConfig( $opts );
		$dataAccess = new MockDataAccess( $siteConfig, $opts );
		$parsoid = new Parsoid( $siteConfig, $dataAccess );

		$pageContent = new MockPageContent( [ 'main' => '' ] );
		$pageConfig = new MockPageConfig( $siteConfig, $opts, $pageContent );
		$wt = $parsoid->html2wikitext( $pageConfig, $input, $parserOpts );
		$this->assertEquals( $expected, $wt );
	}

	public static function provideHtml2Wt() {
		return [
			[
				"<pre>hi</pre>\n<div>ho</div>",
				" hi\n<div>ho</div>"
			],
			[
				"<h2></h2>",
				''
			]
		];
	}

	/**
	 * @covers ::pb2pb
	 * @dataProvider providePb2Pb
	 */
	public function testPb2Pb( $update, $input, $expected, $testOpts = [] ) {
		$opts = [];

		$siteConfig = new MockSiteConfig( $opts );
		$dataAccess = new MockDataAccess( $siteConfig, $opts );
		$parsoid = new Parsoid( $siteConfig, $dataAccess );

		$pageContent = new MockPageContent( [ 'main' => $testOpts['pageContent'] ?? '' ] );
		$pageConfig = new MockPageConfig( $siteConfig, [
			'pageLanguage' => $testOpts['pageLanguage'] ?? new Bcp47CodeValue( 'en' ),
		], $pageContent );
		if ( isset( $input['parsoid'] ) ) {
			$input['parsoid'] = PHPUtils::jsonDecode( $input['parsoid'] );
		}
		if ( isset( $input['mw'] ) ) {
			$input['mw'] = PHPUtils::jsonDecode( $input['mw'] );
		}
		if ( isset( $input['counters'] ) ) {
			$input['counters'] = PHPUtils::jsonDecode( $input['counters'] );
		}
		$codec = new JsonCodec();
		$pb = $codec->newFromJsonArray( $input, HtmlPageBundle::class );
		$this->assertTrue( $pb instanceof HtmlPageBundle );
		$out = $parsoid->pb2pb( $pageConfig, $update, $pb, $testOpts );
		$this->assertTrue( $out instanceof HtmlPageBundle );
		$encoded = $out->toJsonArray( $out, HtmlPageBundle::class );
		$this->assertEquals( $expected['html'], $encoded['html'] );
		$this->assertEquals( PHPUtils::jsonDecode( $expected['parsoid'] ?? 'null' ), $encoded['parsoid'] ?? null );
		$this->assertEquals( PHPUtils::jsonDecode( $expected['mw'] ?? 'null' ), $encoded['mw'] ?? null );
		$this->assertEquals( PHPUtils::jsonDecode( $expected['counters'] ?? 'null' ), $encoded['counters'] ?? null );
		$this->assertEquals( $expected['contentVersion'] ?? null, $encoded['contentVersion'] );
		if ( isset( $expected['headers'] ) ) {
			$this->assertEquals( $expected['headers'] ?? null, $encoded['headers'] );
		}
	}

	public static function providePb2Pb() {
		// phpcs:disable Generic.Files.LineLength.TooLong
		return [
			"convertoffsets test 1" => [
				'convertoffsets',
				[
					'html' => '<p id="mwAA">La Luna è l\'unico satellite naturale della Terra</p><p id="mwAQ">La Luna è l\'unico satellite naturale della Terra</p>',
					'parsoid' => '{"ids":{"mwAA":{"dsr":[0,49,0,0]},"mwAQ":{"dsr":[51,100,0,0]}},"offsetType":"byte"}',
					'mw' => null,
					'counters' => '{"nodedata":2,"annotation":0,"transclusion":1}',
				],
				[
					'html' => '<p id="mwAA">La Luna è l\'unico satellite naturale della Terra</p><p id="mwAQ">La Luna è l\'unico satellite naturale della Terra</p>',
					'parsoid' => '{"ids":{"mwAA":{"dsr":[0,48,0,0]},"mwAQ":{"dsr":[50,98,0,0]}},"offsetType":"ucs2"}',
					'mw' => '{"ids":[]}',
					'counters' => '{"nodedata":2,"annotation":0,"transclusion":1}',
					'contentVersion' => self::$defaultContentVersion,
				],
				[
					'inputOffsetType' => 'byte',
					'outputOffsetType' => 'ucs2',
					// Note the accented e char that is a multi-byte char.
					// Without the pageContent property, offset conversion will not work.
					'pageContent' => "La Luna è l'unico satellite naturale della Terra\n\nLa Luna è l'unico satellite naturale della Terra",
					'body_only' => true
				]
			],
			"convertoffsets test 2" => [
				'convertoffsets',
				[
					'html' => '<p id="mwAA">La Luna è l\'unico satellite naturale della Terra</p><p id="mwAQ">La Luna è l\'unico satellite naturale della Terra</p>',
					'parsoid' => '{"ids":{"mwAA":{"dsr":[0,48,0,0]},"mwAQ":{"dsr":[50,98,0,0]}},"offsetType":"ucs2"}',
					'mw' => null,
					'counters' => '{"nodedata":2,"annotation":0,"transclusion":1}',
				],
				[
					'html' => '<p id="mwAA">La Luna è l\'unico satellite naturale della Terra</p><p id="mwAQ">La Luna è l\'unico satellite naturale della Terra</p>',
					'parsoid' => '{"ids":{"mwAA":{"dsr":[0,49,0,0]},"mwAQ":{"dsr":[51,100,0,0]}},"offsetType":"byte"}',
					'mw' => '{"ids":[]}',
					'counters' => '{"nodedata":2,"annotation":0,"transclusion":1}',
					'contentVersion' => self::$defaultContentVersion,
				],
				[
					'inputOffsetType' => 'ucs2',
					'outputOffsetType' => 'byte',
					'pageContent' => "La Luna è l'unico satellite naturale della Terra\n\nLa Luna è l'unico satellite naturale della Terra",
					'body_only' => true
				]
			],
			"redlinks test 1" => [
				'redlinks',
				[
					'html' => '<p><a rel="mw:WikiLink" href="./Special:Version" title="Special:Version">Special:Version</a> <a rel="mw:WikiLink" href="./Doesnotexist?action=edit&amp;redlink=1" typeof="mw:LocalizedAttrs" title="Doesnotexist" class="new" data-mw-i18n=\'{"title":{"lang":"x-page","key":"red-link-title","params":["Doesnotexist"]}}\'>Doesnotexist</a> <a rel="mw:WikiLink" href="./Redirected" title="Redirected">Redirected</a></p>',
					'parsoid' => null,
					'mw' => null,
					'counters' => '{"nodedata":-1,"annotation":0,"transclusion":1}',
				],
				[
					'html' => '<p><a rel="mw:WikiLink" href="./Special:Version" title="Special:Version">Special:Version</a> <a rel="mw:WikiLink" href="./Doesnotexist?action=edit&amp;redlink=1" typeof="mw:LocalizedAttrs" title="Doesnotexist" class="new" data-mw-i18n=\'{"title":{"lang":"x-page","key":"red-link-title","params":["Doesnotexist"]}}\'>Doesnotexist</a> <a rel="mw:WikiLink" href="./Redirected" title="Redirected" class="mw-redirect">Redirected</a></p>',
					'parsoid' => '{"ids":[],"offsetType":"byte"}',
					'mw' => '{"ids":[]}',
					'counters' => '{"nodedata":-1,"annotation":-1,"transclusion":-1}',
					'contentVersion' => self::$defaultContentVersion,
				],
				[
					'body_only' => true,
				]
			],
			"redlinks test 2" => [
				'redlinks',
				[
					'html' => '<body id="mwAA" lang="en" class="mw-content-ltr sitedir-ltr ltr mw-body-content parsoid-body mediawiki mw-parser-output" dir="ltr"><p id="mwAQ"><a rel="mw:WikiLink" href="./Not_an_article?action=edit&amp;redlink=1" id="mwAg" typeof="mw:LocalizedAttrs" class="new" title="Not an article" data-mw-i18n=\'{"title":{"lang":"x-page","key":"red-link-title","params":["Not an article"]}}\'>abcd</a></p>' . "\n" . '</body>',
					'parsoid' => '{"ids":{"mwAA":{"dsr":[0,24,0,0]},"mwAQ":{"dsr":[0,23,0,0]},"mwAg":{"stx":"piped","a":{"href":"./Not_an_article"},"sa":{"href":"Not an article"},"dsr":[0,23,17,2]}},"offsetType":"byte"}',
					'mw' => '{"ids":[]}',
					'counters' => '{"nodedata":2,"annotation":0,"transclusion":1}',
				],
				[
					'html' => '<p id="mwAQ"><a rel="mw:WikiLink" href="./Not_an_article?action=edit&amp;redlink=1" id="mwAg" typeof="mw:LocalizedAttrs" title="Not an article" class="new" data-mw-i18n=\'{"title":{"lang":"x-page","key":"red-link-title","params":["Not an article"]}}\'>abcd</a></p>' . "\n",
					'parsoid' => '{"ids":{"mwAA":{"dsr":[0,24,0,0]},"mwAQ":{"dsr":[0,23,0,0]},"mwAg":{"stx":"piped","a":{"href":"./Not_an_article"},"sa":{"href":"Not an article"},"dsr":[0,23,17,2]}},"offsetType":"byte"}',
					'mw' => '{"ids":[]}',
					'counters' => '{"nodedata":2,"annotation":0,"transclusion":1}',
					'contentVersion' => self::$defaultContentVersion,
				],
				[
					'body_only' => true,
				],
			],
			// Note that id attributes are preserved, even if no data-parsoid
			// is provided.
			"redlinks test 3" => [
				'redlinks',
				[
					'html' => '<body id="mwAA" lang="en" class="mw-content-ltr sitedir-ltr ltr mw-body-content parsoid-body mediawiki mw-parser-output" dir="ltr"><p id="mwAQ"><a id="mwAg" href="./Not_an_article?action=edit&amp;redlink=1" title="Not an article">abcd</a></p></body>',
					'parsoid' => null,
					'mw' => null,
					'counters' => '{"nodedata":-1,"annotation":0,"transclusion":1}',
				],
				[
					'html' => '<p id="mwAQ"><a id="mwAg" href="./Not_an_article?action=edit&amp;redlink=1" title="Not an article">abcd</a></p>',
					// Every id has a key, also when it has no data-parsoid.
					'parsoid' => '{"ids":{"mwAA":null,"mwAQ":null,"mwAg":null},"offsetType":"byte"}',
					'mw' => '{"ids":[]}',
					// The annotation and transclusion counters of the input
					// are kept.
					'counters' => '{"nodedata":-1,"annotation":0,"transclusion":1}',
					'contentVersion' => self::$defaultContentVersion,
				],
				[
					'body_only' => true,
				],
			],
		];
		// phpcs:enable Generic.Files.LineLength.TooLong
	}

	/**
	 * @covers ::recordParseMetrics
	 */
	public function testParseMetrics() {
		$opts = [];
		$wt = "testing '''123'''";

		$siteConfig = new MockSiteConfig( $opts );
		$dataAccess = new MockDataAccess( $siteConfig, $opts );
		$parsoid = new Parsoid( $siteConfig, $dataAccess );

		$pageContent = new MockPageContent( [ 'main' => $wt ] );
		$pageConfig = new MockPageConfig( $siteConfig, $opts, $pageContent );
		$start = hrtime( true );
		$parsoid->wikitext2html( $pageConfig );
		$elapsed = ( hrtime( true ) - $start ) / 1e9;

		$metrics = $siteConfig->getMockMetrics();
		$this->assertInstanceOf( MockMetrics::class, $metrics );
		$log = $metrics->log;
		$this->assertTimingInSeconds( 'wt2html_parse_seconds', 30, $elapsed, $log );
		$this->assertSame(
			[ 'histogram', 'wt2html_size_input_bytes', 17.0,
				[ 0.0, 5000.0, 10000.0 ],
				[ 'type' => 'pageWithOldid' ]
			],
			$log[2]
		);
	}

	/**
	 * @covers ::recordSerializationMetrics
	 */
	public function testSerializationMetrics() {
		$opts = [];
		$html = "<p>hiho</p>";

		$siteConfig = new MockSiteConfig( $opts );
		$dataAccess = new MockDataAccess( $siteConfig, $opts );
		$parsoid = new Parsoid( $siteConfig, $dataAccess );

		$pageContent = new MockPageContent( [ 'main' => '' ] );
		$pageConfig = new MockPageConfig( $siteConfig, $opts, $pageContent );

		$start = hrtime( true );
		$wt = $parsoid->html2wikitext( $pageConfig, $html );
		$elapsed = ( hrtime( true ) - $start ) / 1e9;
		$this->assertEquals( 'hiho', $wt );

		$metrics = $siteConfig->getMockMetrics();
		$this->assertInstanceOf( MockMetrics::class, $metrics );
		$log = $metrics->log;
		$this->assertCount( 0, array_filter( $log, static fn ( $elem ) => $elem[0] === 'timing' ) );
		$this->assertCount( 3, array_filter( $log, static fn ( $elem ) => $elem[0] === 'histogram' ) );
		$this->assertSame( [
				'html2wt_total_seconds',
				'html2wt_size_input_bytes',
				'html2wt_size_output_bytes'
			],
			array_column( $log, 1 )
		);
		$this->assertTimingInSeconds( 'html2wt_total_seconds', 1, $elapsed, $log );
	}

	private function assertTimingInSeconds(
		string $name, float $maxBucket, float $elapsedSeconds, array $log
	): void {
		$entries = array_values( array_filter( $log, static fn ( $elem ) => $elem[1] === $name ) );
		$this->assertCount( 1, $entries );
		[ , , $value, $buckets ] = $entries[0];
		$this->assertGreaterThan( 0, $value );
		$this->assertLessThan( $elapsedSeconds, $value );
		$this->assertEquals( $maxBucket, max( $buckets ) );
	}

	/**
	 * @covers ::wikitext2html
	 * @covers ::html2wikitext
	 * @covers ::dom2wikitext
	 * @dataProvider provideWt2Wt
	 */
	public function testWt2Wt( string $wt, string $expected, array $parserOpts = [] ) {
		$opts = [];

		$siteConfig = new MockSiteConfig( $opts );
		$dataAccess = new MockDataAccess( $siteConfig, $opts );
		$parsoid = new Parsoid( $siteConfig, $dataAccess );

		$pageContent = new MockPageContent( [ 'main' => $wt ] );
		$pageConfig = new MockPageConfig( $siteConfig, $opts, $pageContent );

		$out = $parsoid->wikitext2html( $pageConfig, $parserOpts );

		if ( !empty( $parserOpts['pageBundle'] ) ) {
			$wt = $parsoid->dom2wikitext( $pageConfig, $out, $parserOpts );
		} else {
			$wt = $parsoid->html2wikitext( $pageConfig, $out, $parserOpts );
		}

		$this->assertEquals( $expected, $wt );
	}

	public static function provideWt2Wt(): array {
		return [
			[
				"<div id='mwtest'>abc</div><div id='mwtest'>123</div>",
				'<div id="mwtest">abc</div><div id="mwtest">123</div>',
				[
					'body_only' => true,
					'wrapSections' => false,
					'pageBundle' => false,
				]
			],
			[
				"<div id='mwtest'>abc</div><div id='mwtest'>123</div>",
				'<div id="mwtest">abc</div><div id="mwtest">123</div>',
				[
					'body_only' => true,
					'wrapSections' => false,
					'pageBundle' => true,
				]
			],
		];
	}

}
