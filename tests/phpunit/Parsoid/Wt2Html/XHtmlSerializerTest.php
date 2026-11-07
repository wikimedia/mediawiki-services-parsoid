<?php
declare( strict_types = 1 );

namespace Test\Parsoid\Wt2Html;

use Wikimedia\Parsoid\Core\DOMCompat;
use Wikimedia\Parsoid\Utils\DOMUtils;
use Wikimedia\Parsoid\Wt2Html\XHtmlSerializer;

/**
 * Test the entity encoding logic (which the JS version did not have as it called
 * on the entities npm package).
 * @coversDefaultClass \Wikimedia\Parsoid\Wt2Html\XHtmlSerializer
 */
class XHtmlSerializerTest extends \PHPUnit\Framework\TestCase {
	private static function parse( string $html, int $options = 0 ) {
		return DOMUtils::parseHTML( $html );
	}

	/**
	 * @covers ::serialize
	 */
	public function testSerialize() {
		$html = '<html><head><title>hi</title><body>'
			. '<div id="123">ok<div id="234">nope</div></div>'
			. "\n\n" . '<!--comment--><div id="345">end</div></body></html>';
		$expectedHtml = "<!DOCTYPE html>\n<html><head><title>hi</title></head><body>"
			. '<div id="123">ok<div id="234">nope</div></div>'
			. "\n\n" . '<!--comment--><div id="345">end</div></body></html>';
		$expectedInnerHtml = "<head><title>hi</title></head><body>"
			. '<div id="123">ok<div id="234">nope</div></div>'
			. "\n\n" . '<!--comment--><div id="345">end</div></body>';
		$doc = self::parse( $html );

		$ret = XHtmlSerializer::serialize( $doc );
		$this->assertIsArray( $ret );
		$this->assertArrayHasKey( 'html', $ret );
		$this->assertSame( $expectedHtml, $ret['html'] );

		$ret = XHtmlSerializer::serialize( $doc, [ 'captureOffsets' => true ] );
		$this->assertIsArray( $ret );
		$this->assertArrayHasKey( 'html', $ret );
		$this->assertSame( $expectedHtml, $ret['html'] );

		$ret = XHtmlSerializer::serialize( $doc, [ 'innerXML' => true ] );
		$this->assertIsArray( $ret );
		$this->assertArrayHasKey( 'html', $ret );
		$this->assertSame( $expectedInnerHtml, $ret['html'] );
	}

	/**
	 * @covers ::serialize
	 */
	public function testSerialize_captureOffsets() {
		$html = '<html><head><title>hi</title><body>'
			. '<div id="123">ok<div id="234">nope</div></div>'
			. "\n\n" . '<!--comment--><div id="345">end</div></body></html>';
		$doc = self::parse( $html );

		$ret = XHtmlSerializer::serialize( $doc, [ 'captureOffsets' => true ] );
		$this->assertIsArray( $ret );
		$this->assertArrayHasKey( 'offsets', $ret );
		$this->assertArrayHasKey( '123', $ret['offsets'] );
		$this->assertSame( [ 0, 62 ], $ret['offsets']['123']['html'] );
		$this->assertArrayNotHasKey( '234', $ret['offsets'] );
		$this->assertArrayHasKey( '345', $ret['offsets'] );
		$this->assertSame( [ 62, 85 ], $ret['offsets']['345']['html'] );

		$ret = XHtmlSerializer::serialize( $doc, [ 'captureOffsets' => true, 'innerXML' => true ] );
		$this->assertIsArray( $ret );
		$this->assertArrayHasKey( 'offsets', $ret );
		$this->assertArrayHasKey( '123', $ret['offsets'] );
		$this->assertSame( [ 0, 62 ], $ret['offsets']['123']['html'] );
		$this->assertArrayNotHasKey( '234', $ret['offsets'] );
		$this->assertArrayHasKey( '345', $ret['offsets'] );
		$this->assertSame( [ 62, 85 ], $ret['offsets']['345']['html'] );
	}

	/**
	 * @covers ::serialize
	 */
	public function testSerialize_captureOffsets_template() {
		$html = '<html><head><title>hi</title><body>'
			. '<p about="#mwt1" typeof="mw:Transclusion" id="mwAQ">a</p>'
			. '<p about="#mwt1" id="justhappenstobehere">b</p>'
			. '<p id="mwAg">c</p>'
			. '</body></html>';
		$doc = self::parse( $html );

		$ret = XHtmlSerializer::serialize( $doc, [ 'captureOffsets' => true ] );
		$this->assertIsArray( $ret );
		$this->assertArrayHasKey( 'offsets', $ret );
		$this->assertArrayHasKey( 'mwAQ', $ret['offsets'] );
		$this->assertArrayHasKey( 'mwAg', $ret['offsets'] );
		$this->assertArrayNotHasKey( 'justhappenstobehere', $ret['offsets'] );
		$this->assertSame( [ 0, 104 ], $ret['offsets']['mwAQ']['html'] );
		$this->assertSame( [ 104, 122 ], $ret['offsets']['mwAg']['html'] );
	}

	/**
	 * @covers ::serialize
	 */
	public function testSerialize_captureOffsets_expandedAttrs() {
		$html = '<html><head><title>hi</title><body>'
			// phpcs:ignore Generic.Files.LineLength.TooLong
			. '<div style="color:red" about="#mwt2" typeof="mw:ExpandedAttrs" id="mwAQ" data-mw=\'{"attribs":[[{"txt":"style"},{"html":"&lt;span about=\"#mwt1\" typeof=\"mw:Transclusion\" data-parsoid=\"{&amp;quot;pi&amp;quot;:[[{&amp;quot;k&amp;quot;:&amp;quot;1&amp;quot;}]],&amp;quot;dsr&amp;quot;:[12,30,null,null]}\" data-mw=\"{&amp;quot;parts&amp;quot;:[{&amp;quot;template&amp;quot;:{&amp;quot;target&amp;quot;:{&amp;quot;wt&amp;quot;:&amp;quot;1x&amp;quot;,&amp;quot;href&amp;quot;:&amp;quot;./Template:1x&amp;quot;},&amp;quot;params&amp;quot;:{&amp;quot;1&amp;quot;:{&amp;quot;wt&amp;quot;:&amp;quot;color:red&amp;quot;}},&amp;quot;i&amp;quot;:0}}]}\">color:red&lt;/span>"}]]}\'>boo</div>'
			. '<p id="mwAg">next!</p>'
			. '</body></html>';
		$doc = self::parse( $html );

		$ret = XHtmlSerializer::serialize( $doc, [ 'captureOffsets' => true ] );
		$this->assertIsArray( $ret );
		$this->assertArrayHasKey( 'offsets', $ret );
		$this->assertArrayHasKey( 'mwAQ', $ret['offsets'] );
		$this->assertArrayHasKey( 'mwAg', $ret['offsets'] );
		$this->assertSame( [ 0, 680 ], $ret['offsets']['mwAQ']['html'] );
		$this->assertSame( [ 680, 702 ], $ret['offsets']['mwAg']['html'] );
	}

	/**
	 * @covers ::serialize
	 */
	public function testSerialize_captureOffsets_extensionContentNestedInTemplates() {
		// Mostly scooped from, echo "{{Demografia/Apricale}}" | node tests/parse --prefix itwiki --dp
		$html = '<html><head><title>hi</title><body>'
			// phpcs:ignore Generic.Files.LineLength.TooLong
			. '<p about="#mwt1" typeof="mw:Transclusion" id="mwAQ" data-mw=\'{"parts":[{"template":{"target":{"wt":"Demografia/Apricale","href":"./Template:Demografia/Apricale"},"params":{},"i":0}}]}\'><i>Abitanti censiti</i></p>'
			// phpcs:ignore Generic.Files.LineLength.TooLong
			. '<map name="timeline" id="timeline" typeof="mw:Extension/timeline" data-mw=\'{"name":"timeline","attrs":{},"body":{"extsrc":"yadayadayada"}}\' about="#mwt1"></map>'
			. '</body></html>';
		$doc = self::parse( $html );

		$ret = XHtmlSerializer::serialize( $doc, [ 'captureOffsets' => true ] );
		$this->assertIsArray( $ret );
		$this->assertArrayHasKey( 'offsets', $ret );
		$this->assertArrayHasKey( 'mwAQ', $ret['offsets'] );
		$this->assertArrayNotHasKey( 'timeline', $ret['offsets'] );
		$this->assertSame( [ 0, 372 ], $ret['offsets']['mwAQ']['html'] );
	}

	/**
	 * @covers ::serialize
	 */
	public function testSerialize_uppercaseTagnames() {
		$html = '<HTML><HeAD><Title>hi</title><body>'
			. '<DIV ID="123">ok<div id="234">nope</DIV></div>'
			. "\n\n" . '<!--comment--><div id="345">end</div></Body></HTML>';
		$expectedHtml = "<!DOCTYPE html>\n<html><head><title>hi</title></head><body>"
			. '<div id="123">ok<div id="234">nope</div></div>'
			. "\n\n" . '<!--comment--><div id="345">end</div></body></html>';
		$doc = self::parse( $html );

		$ret = XHtmlSerializer::serialize( $doc );
		$this->assertIsArray( $ret );
		$this->assertArrayHasKey( 'html', $ret );
		$this->assertSame( $expectedHtml, $ret['html'] );
	}

	/**
	 * @covers ::serialize
	 */
	public function testSerialize_quotes() {
		$html = '<html><head></head><body>'
			. '<div attr="&quot;&apos;&quot;"></div>'
			. '<div attr=\'&quot;&apos;&quot;\'></div>'
			. '<div attr="&apos;&quot;&apos;"></div>'
			. '<div attr=\'&apos;&quot;&apos;\'></div>'
			. '</body></html>';
		$expectedNonSmart = "<!DOCTYPE html>\n<html><head></head><body>"
			. '<div attr="&quot;\'&quot;"></div>'
			. '<div attr="&quot;\'&quot;"></div>'
			. '<div attr="\'&quot;\'"></div>'
			. '<div attr="\'&quot;\'"></div>'
			. '</body></html>';
		$expectedSmart = "<!DOCTYPE html>\n<html><head></head><body>"
			. '<div attr=\'"&apos;"\'></div>'
			. '<div attr=\'"&apos;"\'></div>'
			. '<div attr="\'&quot;\'"></div>'
			. '<div attr="\'&quot;\'"></div>'
			. '</body></html>';
		$doc = self::parse( $html );

		$ret = XHtmlSerializer::serialize( $doc, [ 'smartQuote' => false ] );
		$this->assertIsArray( $ret );
		$this->assertArrayHasKey( 'html', $ret );
		$this->assertSame( $expectedNonSmart, $ret['html'] );

		$ret = XHtmlSerializer::serialize( $doc, [ 'smartQuote' => true ] );
		$this->assertIsArray( $ret );
		$this->assertArrayHasKey( 'html', $ret );
		$this->assertSame( $expectedSmart, $ret['html'] );
	}

	/**
	 * @covers ::serialize
	 */
	public function testSerialize_emptyElements() {
		// Must have a single root node, otherwise libxml messes up parsing in NOIMPLIED mode.
		$html = '<div><span /><hr/></div>';
		$expectedHtml = '<div><span><hr/></span></div>';
		$doc = self::parse( $html );

		$ret = XHtmlSerializer::serialize( DOMCompat::getBody( $doc )->firstChild, [ 'smartQuote' => false ] );
		$this->assertIsArray( $ret );
		$this->assertArrayHasKey( 'html', $ret );
		$this->assertSame( $expectedHtml, $ret['html'] );
	}

	/**
	 * @covers ::serialize
	 */
	public function testSerialize_templateNodes() {
		// This test is more relevant with standards-compliant DOM
		// implementations.
		$html = '<html>' .
			  '<head><template id="in-head">a<b>c</b>a</template></head>' .
			  '<body><template id="in-body">h<i>j</i>k</template></body>' .
			  '</html>';
		$doc = self::parse( $html );

		$ret = XHtmlSerializer::serialize( $doc, [ 'smartQuote' => false, 'addDoctype' => false ] );
		$this->assertIsArray( $ret );
		$this->assertArrayHasKey( 'html', $ret );
		$this->assertSame( $html, $ret['html'] );
	}

	/**
	 * @covers ::serialize
	 */
	public function testSerialize_rawContent() {
		$html = '<body><script>x</script></body>';
		$doc = self::parse( $html );

		$ret = XHtmlSerializer::serialize( DOMCompat::getBody( $doc ), [ 'smartQuote' => false ] );
		$this->assertIsArray( $ret );
		$this->assertArrayHasKey( 'html', $ret );
		$this->assertSame( $html, $ret['html'] );
	}

	/**
	 * All children of a raw text element are serialized, not just the
	 * first; text is written literally and other nodes as usual.
	 * @covers ::serialize
	 */
	public function testSerialize_rawContentChildren() {
		$doc = self::parse( '<body><style>a</style></body>' );
		$style = DOMCompat::getBody( $doc )->firstChild;
		$style->appendChild( $doc->createTextNode( '<b>&amp;' ) );
		$style->appendChild( $doc->createComment( 'c' ) );
		// Only direct children of the raw text element are raw
		$i = $doc->createElement( 'i' );
		$i->appendChild( $doc->createTextNode( '<&>' ) );
		$style->appendChild( $i );
		$style->appendChild( $doc->createTextNode( 'z' ) );

		$ret = XHtmlSerializer::serialize( $style );
		$this->assertSame( '<style>a<b>&amp;<!--c--><i>&lt;&amp;></i>z</style>', $ret['html'] );

		$ret = XHtmlSerializer::serialize( $style, [ 'innerXML' => true ] );
		$this->assertSame( 'a<b>&amp;<!--c--><i>&lt;&amp;></i>z', $ret['html'] );
	}

	/**
	 * @covers ::serialize
	 */
	public function testSerialize_newlineStrippingElements() {
		// This test looks confusing because we don't want to trust
		// that the parser necessarily parses the contents correctly.
		$html = "<div><pre>\n</pre><div>\n</div></div>";
		$expectedHtml = "<div><pre>\n\n</pre><div>\n</div></div>";
		$doc = self::parse( $html );
		$div = DOMCompat::getBody( $doc )->firstChild;
		$pre = $div->firstChild;
		DOMCompat::replaceChildren( $pre, $doc->createTextNode( "\n" ) );

		$ret = XHtmlSerializer::serialize( $div, [ 'smartQuote' => false ] );
		$this->assertIsArray( $ret );
		$this->assertArrayHasKey( 'html', $ret );
		$this->assertSame( $expectedHtml, $ret['html'] );
	}

}
