<?php
declare( strict_types = 1 );

namespace Wikimedia\Parsoid\Utils;

use Composer\Semver\Semver;
use InvalidArgumentException;
use LogicException;
use stdClass;
use WeakMap;
use Wikimedia\Assert\Assert;
use Wikimedia\JsonCodec\Abbrev;
use Wikimedia\JsonCodec\Hint;
use Wikimedia\Parsoid\Config\SiteConfig;
use Wikimedia\Parsoid\Core\BasePageBundle;
use Wikimedia\Parsoid\Core\DOMCompat;
use Wikimedia\Parsoid\Core\DomPageBundle;
use Wikimedia\Parsoid\Core\DomSourceRange;
use Wikimedia\Parsoid\DOM\Document;
use Wikimedia\Parsoid\DOM\DocumentFragment;
use Wikimedia\Parsoid\DOM\Element;
use Wikimedia\Parsoid\DOM\Node;
use Wikimedia\Parsoid\NodeData\DataBag;
use Wikimedia\Parsoid\NodeData\DataMw;
use Wikimedia\Parsoid\NodeData\DataMwAttrib;
use Wikimedia\Parsoid\NodeData\DataMwI18n;
use Wikimedia\Parsoid\NodeData\DataMwVariant;
use Wikimedia\Parsoid\NodeData\DataParsoid;
use Wikimedia\Parsoid\NodeData\DataParsoidDiff;
use Wikimedia\Parsoid\NodeData\I18nInfo;
use Wikimedia\Parsoid\NodeData\NodeData;
use Wikimedia\Parsoid\NodeData\TempData;

/**
 * These helpers pertain to HTML and data attributes of a node.
 */
class DOMDataUtils {
	public const DATA_OBJECT_ATTR_NAME = 'data-object-id';

	/** The internal property prefix used for rich attribute data. */
	private const RICH_ATTR_DATA_PREFIX = 'rich-data-';

	/** The internal property prefix used for rich attribute type hints. */
	private const RICH_ATTR_HINT_PREFIX = 'rich-hint-';

	/** Backing storage for "extension data" on a Document. */
	private static array $docMap = [];

	/**
	 * Associate additional data with a Document, without resorting to
	 * a dynamic property.
	 *
	 * Note that our data is hung off the top-level Document because it is
	 * the only object guaranteed to be kept live during the duration of a
	 * parse.  Individual Nodes and Elements will be garbage collected as
	 * soon as local variable references are dropped (the fact that backing
	 * data is referenced from the Document does not prevent this) which
	 * would erase the entry from the WeakMap used here.
	 *
	 * @param Document $doc
	 * @param string $key
	 * @param mixed $value
	 */
	private static function setExtensionData( Document $doc, string $key, $value ): void {
		if ( !isset( self::$docMap[$key] ) ) {
			self::$docMap[$key] = new WeakMap();
		}
		self::$docMap[$key]->offsetSet( $doc, $value );
	}

	/**
	 * Retrieve additional data associated with a Document.
	 *
	 * See discussion in ::setExtensionData() above.
	 *
	 * @param Document $doc
	 * @param string $key
	 * @return mixed
	 * @throws \Error if $key is not found.
	 */
	private static function getExtensionData( Document $doc, string $key ) {
		if ( !isset( self::$docMap[$key] ) ) {
			throw new \Error( "$key not found" );
		}
		return self::$docMap[$key]->offsetGet( $doc );
	}

	/**
	 * Determine if there is extension data for $key associated with the
	 * given document.
	 */
	private static function hasExtensionData( Document $doc, string $key ): bool {
		if ( !isset( self::$docMap[$key] ) ) {
			return false;
		}
		return self::$docMap[$key]->offsetExists( $doc );
	}

	/**
	 * Remove the association of extra data with a document.
	 * @param Document $doc
	 * @param string $key
	 * @see ::setExtensionData
	 */
	private static function removeExtensionData( Document $doc, string $key ): void {
		if ( !isset( self::$docMap[$key] ) ) {
			throw new \Error( "$key not found" );
		}
		self::$docMap[$key]->offsetUnset( $doc );
	}

	/**
	 * Return the dynamic "bag" property of a Document.
	 * @param Document $doc
	 * @return DataBag
	 */
	public static function getBag( Document $doc ): DataBag {
		return self::getExtensionData( $doc, "bag" );
	}

	/**
	 * Return the JsonCodec used for rich attributes in a Document.
	 * @param Node $node
	 * @return DOMDataCodec
	 */
	public static function getCodec( Node $node ): DOMDataCodec {
		// Owner document is set for all nodes except Document itself.
		$doc = $node->ownerDocument ?? $node;
		return self::getExtensionData( $doc, "codec" );
	}

	private static function isPrepared( Document $doc ): bool {
		return self::hasExtensionData( $doc, "bag" );
	}

	public static function isPreparedAndLoaded( Document $doc ): bool {
		return self::isPrepared( $doc ) && self::getBag( $doc )->loaded;
	}

	public static function prepareAndLoadDoc(
		Document $doc, SiteConfig $siteConfig, array $options = []
	): void {
		$bag = new DataBag();
		$codec = new DOMDataCodec( $doc, $siteConfig, [] );
		self::setExtensionData( $doc, "bag", $bag );
		self::setExtensionData( $doc, "codec", $codec );

		$pb = $options['loadFromPageBundle'] ?? null;
		'@phan-var ?BasePageBundle $pb'; // @var ?BasePageBundle $pb
		$bag->inputPageBundle = $pb;
		$bag->serializeNewEmptyDp = $options['serializeNewEmptyDp'] ?? false;

		if ( $bag->inputPageBundle?->hasValidCounters() ) {
			$bag->updateCountersFromPageBundle( $bag->inputPageBundle );
		} else {
			self::visitAndLoadDataAttribs( DOMCompat::getBody( $doc ) );
			foreach ( $options['fragments'] ?? [] as $f ) {
				self::visitAndLoadDataAttribs( $f );
			}
		}

		// Mark the document as loaded so we can try to catch errors which
		// might try to reload this again later.
		$bag->loaded = true;

		// Cache the head and body.
		DOMCompat::getHead( $doc );
		DOMCompat::getBody( $doc );
	}

	/** @internal */
	public static function storeAndUnprepareDoc( Document $doc, array $options ): void {
		self::visitAndStoreDataAttribs( DOMCompat::getBody( $doc ), $options );
		foreach ( $options['fragments'] ?? [] as $f ) {
			self::visitAndStoreDataAttribs( $f, $options );
		}
		self::setExtensionData( $doc, "bag", null );
		self::setExtensionData( $doc, "codec", null );
	}

	/**
	 * Stash $obj in $doc and return an id for later retrieval
	 * @param Document $doc
	 * @param NodeData $obj
	 * @return int
	 */
	public static function stashObjectInDoc( Document $doc, NodeData $obj ): int {
		return self::getBag( $doc )->stashObject( $obj );
	}

	/**
	 * Load all rich attributes for the given Element.
	 * @param Element $elt
	 * @param bool $onlyInline skip loading any attribute which is not present
	 *   as an inline attribute on the element (performance optimisation)
	 * @param bool $fullDecode don't just load the JSON value into NodeData,
	 *   fully construct the object
	 * @param bool $onlyEmbeddedHtml only load attributes which contain
	 *   embedded HTML (whether fully decoded or not, inline or not)
	 * @internal
	 */
	public static function eagerlyLoadRichAttributes(
		Element $elt,
		bool $onlyInline = false,
		bool $fullDecode = false,
		bool $onlyEmbeddedHtml = false,
	): void {
		// Use the SiteConfig to enumerate all of the rich attributes
		$codec = self::getCodec( $elt );
		foreach ( $codec->siteConfig->getRichAttributes( onlyEmbeddedHtml:$onlyEmbeddedHtml ) as $name => $hint ) {
			if ( $onlyInline && !$elt->hasAttribute( $name ) ) {
				continue;
			}
			if ( $fullDecode ) {
				self::getAttributeObject( $elt, $name, $hint );
			} else {
				// We don't need to decode this object, just load it
				// (performance optimization)
				self::getAttributeObjectInternal( $elt, $name, $hint );
			}
		}
	}

	public static function hasInlineRichAttributes(
		Element $elt, bool $onlyEmbeddedHtml = false,
	): bool {
		$codec = self::getCodec( $elt );
		foreach ( $codec->siteConfig->getRichAttributes( onlyEmbeddedHtml:$onlyEmbeddedHtml ) as $name => $hint ) {
			if ( $elt->hasAttribute( $name ) ) {
				return true;
			}
		}
		return false;
	}

	public static function dedupeNodeData( Node $clonedRoot ): void {
		$bag = self::getBag( $clonedRoot->ownerDocument );
		$aboutMap = [];
		self::dedupeNodeDataVisitor( $bag, $aboutMap, $clonedRoot );
	}

	private static function dedupeNodeDataVisitor(
		DataBag $bag, array &$aboutMap, Node $node
	): void {
		if ( $node instanceof Element ) {
			$nd = self::getNodeData( $node, init: false );
			if ( $nd ) {
				// All we are doing here is cloning the node-data object
				// and reassigning it to the same node. So, any unloaded
				// data continues to be available. But, we fully load
				// all rich attributes to ensure that embedded HTML fragments
				// get their (about,annotation,node) ids deduplicated correctly.
				self::eagerlyLoadRichAttributes( $node, onlyEmbeddedHtml: true, fullDecode: true );

				$node->removeAttribute( self::DATA_OBJECT_ATTR_NAME );
				$nd = $nd->cloneNodeData();
				self::setNodeData( $node, $nd );

				// Deduplicate annotation range ids
				// These can occur multiple times in a given subtree, so we
				// need to record the mapping for future use.
				// (There's no DataMw unless there was a DATA_OBJECT_ATTR_NAME)
				if ( isset( $nd->mw->rangeId ) ) {
					$oldAbout = $nd->mw->rangeId;
					$isStart = false;
					$type = WTUtils::extractAnnotationType( $node, $isStart );
					if ( $type !== null && $isStart ) {
						$aboutMap[$oldAbout] = $bag->newAnnotationId();
					}
					$nd->mw->rangeId = $aboutMap[$oldAbout] ?? $oldAbout;
				}

				if ( $node->hasAttribute( 'about' ) ) {
					// Deduplicate transclusion ids
					// As with annotation ranges, these can occur multiple times
					// in a given subtree, so we need to record the mapping used.
					$oldAbout = DOMCompat::getAttribute( $node, 'about' );
					if ( WTUtils::isFirstEncapsulationWrapperNode( $node ) ) {
						$aboutMap[$oldAbout] = $bag->newAboutId();
					}
					$node->setAttribute( 'about', $aboutMap[$oldAbout] ?? $oldAbout );
				}
			}
		}
		foreach ( DOMUtils::childNodes( $node ) as $child ) {
			self::dedupeNodeDataVisitor( $bag, $aboutMap, $child );
		}
	}

	/**
	 * Does this node have any attributes?
	 * @param Element $node
	 * @return bool
	 */
	public static function noAttrs( Element $node ): bool {
		// The 'xmlns' attribute is "invisible" T235295
		if ( $node->hasAttribute( 'xmlns' ) ) {
			return false;
		}
		$numAttrs = count( $node->attributes );
		return $numAttrs === 0 ||
			( $numAttrs === 1 && $node->hasAttribute( self::DATA_OBJECT_ATTR_NAME ) );
	}

	public static function loadFromPageBundle( Element $node ): ?NodeData {
		$bag = self::getBag( $node->ownerDocument );
		$pb = $bag->inputPageBundle;
		if ( $pb === null ) {
			return null;
		}

		$id = DOMCompat::getAttribute( $node, 'id' );
		if ( $id === null ) {
			return null;
		}

		$nodeData = new NodeData;
		// See if there is data-parsoid or data-mw in the page bundle
		// The pagebundle will have a null value for data-parsoid for where
		// there was no data-parsoid associated with it.
		if ( isset( $pb->parsoid['ids'][$id] ) ) {
			$nodeData->parsoid = [ $pb->parsoid['ids'][$id] ]; // Undecoded JSON blob
		}
		if ( isset( $pb->mw['ids'][$id] ) ) {
			$nodeData->mw = [ $pb->mw['ids'][$id] ]; // Undecoded JSON blob
		}
		self::setNodeData( $node, $nodeData );
		return $nodeData;
	}

	/**
	 * Fetch node data from the data-bag OR pagebundle.
	 * Initialize if not found (unless disabled via the $init param)
	 */
	public static function getNodeData( Element $node, bool $init = true ): ?NodeData {
		$nodeId = DOMCompat::getAttribute( $node, self::DATA_OBJECT_ATTR_NAME );
		$bag = self::getBag( $node->ownerDocument );
		if ( $nodeId === null ) {
			$nodeData = self::loadFromPageBundle( $node );
			if ( $nodeData === null && $init ) {
				// Initialized on first request
				$nodeData = new NodeData;
				self::setNodeData( $node, $nodeData );
			}
			return $nodeData;
		}

		$nodeData = $bag->getObject( (int)$nodeId );
		Assert::invariant( $nodeData !== null, 'Bogus nodeId given!' );
		if ( isset( $nodeData->storedId ) ) {
			throw new LogicException(
				'Trying to fetch node data without loading! ' .
				// If this node's data-object id is different from storedId,
				// it will indicate that the data-parsoid object was shared
				// between nodes without getting cloned. Useful for debugging.
				'Node id: ' . $nodeId . ' ' .
				'Stored data: ' . PHPUtils::jsonEncode( $nodeData )
			);
		}
		return $nodeData;
	}

	/**
	 * Set node data.
	 *
	 * @param Element $node node
	 * @param NodeData $data data
	 */
	public static function setNodeData( Element $node, NodeData $data ): void {
		$nodeId = self::stashObjectInDoc( $node->ownerDocument, $data );
		$node->setAttribute( self::DATA_OBJECT_ATTR_NAME, (string)$nodeId );
	}

	/**
	 * Get data parsoid info from a node.
	 *
	 * @param Element $node node
	 * @return DataParsoid
	 */
	public static function getDataParsoid( Element $node ): DataParsoid {
		return self::getNodeData( $node )->getDataParsoid( $node );
	}

	/**
	 * Get data parsoid info, but don't create it if it doesn't exist.
	 */
	public static function getDataParsoidIfExists( Element $node ): ?DataParsoid {
		return self::getAttributeObject( $node, 'data-parsoid', DataParsoid::hint() );
	}

	/**
	 * Set data parsoid info on a node.
	 *
	 * @param Element $node node
	 * @param DataParsoid $dp data-parsoid
	 */
	public static function setDataParsoid( Element $node, DataParsoid $dp ): void {
		self::getNodeData( $node )->setDataParsoid( $node, $dp );
	}

	/**
	 * Returns the language variant information of a node.
	 * @param Element $node
	 * @return ?DataMwVariant
	 */
	public static function getDataMwVariant( Element $node ): ?DataMwVariant {
		// No default value; returns null if not present.
		return self::getAttributeObject( $node, 'data-mw-variant', DataMwVariant::hint() );
	}

	/**
	 * Returns the i18n information of a node. This is in private access because it shouldn't
	 * typically be used directly; instead getDataNodeI18n and getDataAttrI18n should be used.
	 * @param Element $node
	 * @return DataMwI18n|null
	 */
	private static function getDataMwI18n( Element $node ): ?DataMwI18n {
		// No default value; returns null if not present.
		return self::getAttributeObject( $node, 'data-mw-i18n', DataMwI18n::hint() );
	}

	/**
	 * Returns the i18n information of a node, setting it to a default
	 * value if it is missing.  This should not typically be used
	 * directly; instead setDataNodeI18n and setDataAttrI18n should be
	 * used.
	 *
	 * @param Element $node
	 * @return DataMwI18n $i18n
	 */
	private static function getDataMwI18nDefault( Element $node ): DataMwI18n {
		return self::getAttributeObjectDefault( $node, 'data-mw-i18n', DataMwI18n::hint() );
	}

	/**
	 * Retrieves internationalization (i18n) information of a node (typically for localization)
	 * @param Element $node
	 * @return ?I18nInfo
	 */
	public static function getDataNodeI18n( Element $node ): ?I18nInfo {
		$i18n = self::getDataMwI18n( $node );
		if ( $i18n === null ) {
			return null;
		}
		return $i18n->getSpanInfo();
	}

	/**
	 * Sets internationalization (i18n) information of a node, used for later localization
	 * @param Element $node
	 * @param I18nInfo $info
	 * @return void
	 */
	public static function setDataNodeI18n( Element $node, I18nInfo $info ) {
		$i18n = self::getDataMwI18nDefault( $node );
		$i18n->setSpanInfo( $info );
	}

	/**
	 * Retrieves internationalization (i18n) information of an attribute value (typically for
	 * localization)
	 * @param Element $node
	 * @param string $name
	 * @return ?I18nInfo
	 */
	public static function getDataAttrI18n( Element $node, string $name ): ?I18nInfo {
		$i18n = self::getDataMwI18n( $node );
		if ( $i18n === null ) {
			return null;
		}
		return $i18n->getAttributeInfo( $name );
	}

	/**
	 * Sets internationalization (i18n) information of a attribute value, used for later
	 * localization
	 * @param Element $node
	 * @param string $name
	 * @param I18nInfo $info
	 * @return void
	 */
	public static function setDataAttrI18n( Element $node, string $name, I18nInfo $info ) {
		$i18n = self::getDataMwI18nDefault( $node );
		$i18n->setAttributeInfo( $name, $info );
	}

	/**
	 * @param Element $node
	 * @return array
	 */
	public static function getDataAttrI18nNames( Element $node ): array {
		$i18n = self::getDataMwI18n( $node );
		if ( $i18n === null ) {
			// We won't set a default value for this property
			return [];
		}
		return $i18n->getAttributeNames();
	}

	/**
	 * Get data diff info from a node.
	 *
	 * @param Element $node node
	 * @return ?DataParsoidDiff
	 */
	public static function getDataParsoidDiff( Element $node ): ?DataParsoidDiff {
		// No default value; returns null if not present.
		return self::getAttributeObject( $node, 'data-parsoid-diff', DataParsoidDiff::hint() );
	}

	/**
	 * Get data diff info from a node, setting a default value if not present.
	 *
	 * @param Element $node node
	 * @return DataParsoidDiff
	 */
	public static function getDataParsoidDiffDefault( Element $node ): DataParsoidDiff {
		return self::getAttributeObjectDefault( $node, 'data-parsoid-diff', DataParsoidDiff::hint() );
	}

	/**
	 * Set data diff info on a node.
	 *
	 * @param Element $node node
	 * @param ?DataParsoidDiff $diffObj data-parsoid-diff object
	 */
	public static function setDataParsoidDiff( Element $node, ?DataParsoidDiff $diffObj ): void {
		if ( $diffObj !== null ) {
			self::setAttributeObject( $node, 'data-parsoid-diff', $diffObj, DataParsoidDiff::hint() );
		} else {
			self::removeAttributeObject( $node, 'data-parsoid-diff' );
		}
	}

	/**
	 * Get data meta wiki info from a node.
	 *
	 * @param Element $node node
	 * @return DataMw
	 */
	public static function getDataMw( Element $node ): DataMw {
		return self::getNodeData( $node )->getDataMw( $node );
	}

	/**
	 * Get data meta wiki info, but don't create it if it doesn't exist.
	 */
	public static function getDataMwIfExists( Element $node ): ?DataMw {
		return self::getAttributeObject( $node, 'data-mw', DataMw::hint() );
	}

	/**
	 * Set data meta wiki info from a node.
	 *
	 * @param Element $node node
	 * @param ?DataMw $dmw data-mw
	 */
	public static function setDataMw( Element $node, ?DataMw $dmw ): void {
		self::getNodeData( $node )->setDataMw( $node, $dmw );
	}

	/**
	 * Fetch DSR for a node with the given id from an HtmlPageBundle.
	 *
	 * This is an optimized version which attempts to avoid parsing
	 * the HTML or doing a full decode of the DataParsoid.  It is
	 * intended to be used on an HtmlPageBundle with separated data-parsoid.
	 *
	 * It will return `null` for a document with inline data-parsoid, so
	 * if `null` is returned, the document should be prepared+loaded and
	 * the query redone.
	 *
	 * @param BasePageBundle $pb
	 * @param string $id an ID string or an Element
	 */
	public static function getDsrFromPageBundle(
		BasePageBundle $pb, string $id
	): ?DomSourceRange {
		$dp = $pb->parsoid['ids'][$id] ?? null;
		$dsr = ( (array)$dp )['dsr'] ?? null;
		// Again, we're not invoking this from a "proper" JsonCodec because
		// this is an optimized fast path.
		return $dsr ? DomSourceRange::newFromJsonArray( $dsr ) : null;
	}

	/**
	 * Get an object from a JSON-encoded XML attribute on a node.
	 *
	 * @param Element $node node
	 * @param string $name name
	 * @param mixed $defaultVal
	 * @return mixed
	 * @deprecated since 0.23; use getAttributeObject()
	 */
	public static function getJSONAttribute( Element $node, string $name, $defaultVal ) {
		PHPUtils::deprecated( __METHOD__, '0.23' );
		$attVal = DOMCompat::getAttribute( $node, $name );
		if ( $attVal === null ) {
			return $defaultVal;
		}
		$decoded = PHPUtils::jsonDecode( $attVal, false );
		if ( $decoded !== null ) {
			return $decoded;
		} else {
			error_log( 'ERROR: Could not decode attribute-val ' . $attVal .
				' for ' . $name . ' on node ' . DOMUtils::nodeName( $node ) );
			return $defaultVal;
		}
	}

	/**
	 * Set a attribute on a node with a JSON-encoded object.
	 *
	 * @param Element $node node
	 * @param string $name Name of the attribute.
	 * @param mixed $obj value of the attribute to
	 * @deprecated since 0.23; use setAttributeObject()
	 */
	public static function setJSONAttribute( Element $node, string $name, $obj ): void {
		PHPUtils::deprecated( __METHOD__, '0.23' );
		$val = $obj === [] ? '{}' : PHPUtils::jsonEncode( $obj );
		$node->setAttribute( $name, $val );
	}

	// Shadow attributes should probably be unified with rich attributes
	// at some point. [CSA 2024-10-15]

	/**
	 * Set shadow info on a node; similar to the method on tokens.
	 * Records a key = value pair in data-parsoid['a'] property.
	 *
	 * This is effectively a call of 'setShadowInfoIfModified' except
	 * there is no original value, so by definition, $val is modified.
	 *
	 * @param Element $node node
	 * @param string $name Name of the attribute.
	 * @param mixed $val val
	 */
	public static function setShadowInfo( Element $node, string $name, $val ): void {
		$dp = self::getDataParsoid( $node );
		$dp->a ??= [];
		$dp->sa ??= [];
		$dp->a[$name] = $val;
	}

	/**
	 * Set shadow info on a node; similar to the method on tokens.
	 *
	 * If the new value ($val) for the key ($name) is different from the
	 * original value ($origVal):
	 * - the new value is recorded in data-parsoid->a and
	 * - the original value is recorded in data-parsoid->sa
	 *
	 * @param Element $node node
	 * @param string $name Name of the attribute.
	 * @param mixed $val val
	 * @param mixed $origVal original value (null is a valid value)
	 * @param bool $skipOrig
	 */
	public static function setShadowInfoIfModified(
		Element $node, string $name, $val, $origVal, bool $skipOrig = false
	): void {
		if ( !$skipOrig && ( $val === $origVal || $origVal === null ) ) {
			return;
		}
		$dp = self::getDataParsoid( $node );
		$dp->a ??= [];
		$dp->sa ??= [];
		// FIXME: This is a hack to not overwrite already shadowed info.
		// We should either fix the call site that depends on this
		// behaviour to do an explicit check, or double down on this
		// by porting it to the token method as well.
		if ( !$skipOrig && !array_key_exists( $name, $dp->a ) ) {
			$dp->sa[$name] = $origVal;
		}
		$dp->a[$name] = $val;
	}

	/**
	 * Set an attribute and shadow info to a node.
	 * Similar to the method on tokens
	 *
	 * @param Element $node node
	 * @param string $name Name of the attribute.
	 * @param mixed $val value
	 * @param mixed $origVal original value
	 * @param bool $skipOrig
	 */
	public static function addNormalizedAttribute(
		Element $node, string $name, $val, $origVal, bool $skipOrig = false
	): void {
		if ( $name === 'id' ) {
			DOMCompat::setIdAttribute( $node, $val );
		} else {
			$node->setAttribute( $name, $val );
		}
		self::setShadowInfoIfModified( $node, $name, $val, $origVal, $skipOrig );
	}

	public static function getAttrFromDataMw(
		DataMw $dataMw, string $key, bool $keep
	): ?DataMwAttrib {
		$arr = $dataMw->attribs ?? [];
		$i = false;
		foreach ( $arr as $k => $a ) {
			$txt = $a->getKeyString();
			if ( $txt === $key ) {
				$i = $k;
				break;
			}
		}
		if ( $i === false ) {
			return null;
		}
		$ret = $arr[$i];
		if ( !$keep && !isset( $ret->value['html'] ) ) {
			array_splice( $arr, $i, 1 );
			$dataMw->attribs = $arr;
		}
		return $ret;
	}

	/**
	 * Removes the `data-*` attribute from a node, and migrates the data to the
	 * given DomPageBundle. Generates a unique id but attempts to keep user defined ids.
	 *
	 * TODO: Note that $data is effective a partial PageBundle containing
	 * only the 'parsoid' and 'mw' properties.
	 *
	 * @param DomPageBundle $pb
	 * @param Element $node node
	 * @param stdClass $data data
	 * @param array $idIndex Index of used id attributes in the DOM
	 */
	private static function storeInPageBundle(
		DomPageBundle $pb, Element $node, stdClass $data, array $idIndex
	): void {
		$bag = self::getBag( $node->ownerDocument );
		$bag->updateCountersInPageBundle( $pb );

		$uid = DOMCompat::getAttribute( $node, 'id' );
		$codec = self::getCodec( $node );
		$pbCounters = &$pb->counters;
		if ( $uid !== null && array_key_exists( $uid, $pb->parsoid['ids'] ) ) {
			// Forcibly reset the ID if there's a conflict
			// T415477: Preserve the original id as in TokenizerUtils::protectAttrs()
			// so that it's still present in the HTML
			$node->setAttribute( 'data-x-id', $uid );
			$uid = null;
		}
		if ( $uid === '' ) {
			// Forcibly reset the ID if it is invalid
			// Don't bother with a data-x-id here, the sanitizer will have
			// already stripped and shadowed an empty id coming from source
			$uid = null;
		}
		if ( $uid === null ) {
			do {
				$pbCounters['nodedata'] += 1;
				// The idIndex maps all *existing* ids from the original
				// document, so that we can ensure than any *newly assigned*
				// UIDs don't happen to step on them.  We don't need to update
				// the idIndex here because (a) we only add a new UID if it
				// doesn't conflict with an existing ID, and (b) by
				// construction, none of our new UIDs will conflict with each
				// other.
				$uid = CounterType::NODE_DATA_ID->counterToId( $pbCounters['nodedata'] );
			} while ( array_key_exists( $uid, $idIndex ) );
			DOMCompat::setIdAttribute( $node, $uid );
		}
		// If $data-parsoid is not set, set the pagebundle value for it to null.
		// This ensures that for all nodes with an id attribute set, there is an
		// entry for it in the pagebundle data-parsoid blob. This then lets us
		// use array_keys($PAGE_BUNDLE->parsoid['ids']) to get all ids used in the
		// DOM without needing to walk the DOM
		$pb->parsoid['ids'][$uid] = $data->parsoid ?? null;
		if ( isset( $data->mw ) ) {
			$pb->mw['ids'][$uid] = $data->mw;
		}
	}

	/**
	 * Walk DOM from $node downward calling loadDataAttribs.
	 * This forces full eager loading of this subtree.
	 */
	public static function visitAndLoadDataAttribs( Node $node ): void {
		$doc = $node->ownerDocument;
		Assert::invariant( self::isPrepared( $doc ), "document should be prepared" );

		DOMUtils::visitDOM( $node, function ( Node $node ) {
			if ( $node instanceof Element ) {
				self::loadDataAttribs( $node );
			}
		} );
	}

	/**
	 * These are intended be used on a document after post-processing, so that
	 * the underlying .dataobject is transparently applied (in the store case)
	 * and reloaded (in the load case), rather than worrying about keeping
	 * the attributes up-to-date throughout that phase.  For the most part,
	 * using this.ppTo* should be sufficient and using these directly should be
	 * avoided.
	 */
	private static function loadDataAttribs( Element $node ): void {
		$bag = self::getBag( $node->ownerDocument ?? $node );
		$about = DOMCompat::getAttribute( $node, 'about' );
		if ( $about !== null ) {
			$bag->seenAboutId( $about );
		}
		$nodeData = self::getNodeData( $node );

		// Force load of data-mw to lookup annotation range id.
		$nodeData->getDataMwIfExists( $node );
		if ( isset( $nodeData->mw->rangeId ) ) {
			$bag->seenAnnotationId( $nodeData->mw->rangeId );
		}

		// We don't load rich attributes or data-parsoid: that will be done
		// lazily on demand when getDataParsoid or getAttributeObject()/etc
		// methods are called. For OutputTransformPipeline stages, this is a
		// performance optimization. For non-data-parsoid, in addition, we also
		// don't know the true types of the rich values yet.
	}

	/**
	 * Builds an index of id attributes seen in the DOM.
	 *
	 * If the document was loaded from a page bundle with used ids
	 * (see BasePageBundle::hasUsedIds()), return the ids of that page
	 * bundle instead, which avoids a walk of the DOM.
	 *
	 * @param SiteConfig $siteConfig A SiteConfig is required to properly
	 *   traverse document fragments embedded in extension DOM.
	 * @param Document $doc Should be "prepared and loaded"
	 * @param array<string,DocumentFragment> $fragments
	 * @return array<string,mixed> Only the keys are meaningful
	 */
	public static function usedIdIndex( SiteConfig $siteConfig, Document $doc, array $fragments = [] ): array {
		// DOMTraverser needs a prepared and loaded document in order to
		// decode the rich attributes holding embedded HTML (data-mw, for
		// example) and traverse the ids inside them.
		Assert::invariant( self::isPreparedAndLoaded( $doc ),
			"usedIdIndex requires a prepared and loaded document" );
		$inputPb = self::getBag( $doc )->inputPageBundle;
		if ( $inputPb?->hasUsedIds() ) {
			return $inputPb->parsoid['ids'] ?? [];
		}
		$index = [];
		$t = new DOMTraverser( false, true );
		$t->addHandler( null, static function ( $n, $state ) use ( &$index ) {
			if ( $n instanceof Element ) {
				$id = DOMCompat::getAttribute( $n, 'id' );
				if ( $id !== null ) {
					$index[$id] = true;
				}
			}
			return true;
		} );
		// XXX: This loads all rich attributes containing HTML
		$t->traverse( $siteConfig, DOMCompat::getBody( $doc ) );
		foreach ( $fragments as $name => $f ) {
			$t->traverse( $siteConfig, $f );
		}
		return $index;
	}

	/**
	 * Walk DOM from node downward calling storeDataAttribs
	 *
	 * @param Node $node node
	 * @param array $options options
	 */
	public static function visitAndStoreDataAttribs( Node $node, array $options = [] ): void {
		$bag = self::getBag( $node->ownerDocument ?? $node );
		Assert::invariant( $bag->loaded, "store without load" );
		// PORT-FIXME: storeDataAttribs calls storeInPageBundle which calls getElementById.
		// PHP's `getElementById` implementation is broken, and we work around that by
		// using Zest which uses XPath. So, getElementById call can be O(n) and calling it
		// on on every element of the DOM via vistDOM here makes it O(n^2) instead of O(n).
		// So, we work around that by building an index and avoiding getElementById entirely
		// in storeInPageBundle.
		if ( !empty( $options['storeInPageBundle'] ) ) {
			Assert::invariant( isset( $options['idIndex'] ),
							  "Page bundle requires idIndex to avoid conflicts" );
			// We store an entry for each id attribute we visit
			$options['storeInPageBundle']->pbVersion = BasePageBundle::VERSION_WITH_USEDID;
		}

		Assert::invariant( empty( $options['discardDataParsoid'] ) || empty( $options['keepTmp'] ),
			'Conflicting options: discardDataParsoid and keepTmp are both enabled.' );

		$options['serializeNewEmptyDp'] = $bag->serializeNewEmptyDp;

		// Special handling for data-mw.
		// (a) now that DataMw is a class type, we should never actually
		//     have "invalid" data mw objects in practice;
		// (b) eventually we can remove support for output content version
		//    older than 999.x.
		$options['storeDmwInPb'] = !empty( $options['storeInPageBundle'] ) &&
			// The pagebundle didn't have data-mw before 999.x
			Semver::satisfies( $options['outputContentVersion'] ?? '0.0.0', '^999.0.0' );

		// Set the "storage options"
		$codec = self::getCodec( $node );
		$codec->setOptions( $options );
		DOMUtils::visitDOM( $node, function ( Node $node, array $options ) {
			self::storeDataAttribs( $node, $options );
		}, $options );
	}

	/**
	 * Copy data attributes from the bag to either JSON-encoded attributes on
	 * each node, or the page bundle, erasing the data-object-id attributes.
	 *
	 * @param Node $node node
	 * @param array $options options
	 *   - discardDataParsoid: Discard DataParsoid objects instead of storing them
	 *   - keepTmp: Preserve DataParsoid::$tmp
	 *   - storeInPageBundle: If set to a DomPageBundle, data will be stored
	 *     in the given page bundle instead of data-parsoid and data-mw.
	 *   - outputContentVersion: Version of output we're storing.  The page bundle
	 *     didn't have data-mw before 999.x
	 *   - idIndex: Array of used ID attributes
	 */
	private static function storeDataAttribs( Node $node, array $options ): void {
		if ( !( $node instanceof Element ) ) {
			return;
		}

		$pbData = self::storeRichAttributes( $node, $options );

		// Indicate that this node's data has been stored so that if we try
		// to access it after the fact we're aware and remove the attribute
		// since it's no longer needed.
		$nd = self::getNodeData( $node );
		$id = DOMCompat::getAttribute( $node, self::DATA_OBJECT_ATTR_NAME );
		$nd->storedId = $id !== null ? intval( $id ) : null;

		// Store pagebundle
		if ( DOMCompat::getAttribute( $node, 'id' ) !== null ) {
			// If the node has an id, store an entry in the pagebundle,
			// even if the node has no nodedata, so that a later node
			// with the same id gets a new id.
			$pbData ??= new stdClass;
		}
		if ( ( $options['storeInPageBundle'] ?? false ) && $pbData !== null ) {
			self::storeInPageBundle( $options['storeInPageBundle'], $node, $pbData, $options['idIndex'] );
		}

		$node->removeAttribute( self::DATA_OBJECT_ATTR_NAME );
	}

	/**
	 * Clones a node and its data bag.
	 */
	public static function cloneNode( Node $elt, bool $deep ): Node {
		if ( self::hasExtensionData( $elt->ownerDocument, "cloneTarget" ) ) {
			// Special case for "clone into a brand new document", which
			// is the exception rather than the rule since Parsoid tries
			// to maintain a single ownerDocument context.
			$cloneTarget = self::getExtensionData( $elt->ownerDocument, "cloneTarget" );
			return $cloneTarget->importNode( $elt, $deep );
		}
		$clone = $elt->cloneNode( $deep );
		'@phan-var Element $clone'; // @var Element $clone
		// We do not need to worry about $deep because a shallow clone does not have child nodes,
		// so it's always cloning data on the cloned tree (which may be empty).
		self::dedupeNodeData( $clone );
		return $clone;
	}

	// Two specific helper methods to work around the lack of constrainted
	// templated types in phan.

	/**
	 * Clones an element and its data bag(s)
	 */
	public static function cloneElement( Element $elt, bool $deep ): Element {
		$clone = self::cloneNode( $elt, $deep );
		'@phan-var Element $clone'; // @var Element $clone
		return $clone;
	}

	/**
	 * Deep clone a DocumentFragment and its associated data bags
	 */
	public static function cloneDocumentFragment( DocumentFragment $df ): DocumentFragment {
		$clone = self::cloneNode( $df, true );
		'@phan-var DocumentFragment $clone'; // @var DocumentFragment $clone
		return $clone;
	}

	/**
	 * Deep clone a Document and its associated data bags
	 */
	public static function cloneDocument( Document $doc ): Document {
		// Standard PHP clone works fine for the Document
		$clone = clone $doc;
		if ( !DOMCompat::isStandardsMode( $doc ) ) {
			// Uncache head & body since they point to the old doc.
			$clone->head = null;
			$clone->body = null;
		}
		// But now we need to duplicate the extension data.
		if ( self::isPrepared( $doc ) ) {
			$codec = new DOMDataCodec(
				$clone,
				self::getCodec( $doc )->siteConfig,
				[
					// No loading options needed; any info needed for
					// lazy-loading will come from the (cloned) DataBag
				]
			);
			self::setExtensionData( $clone, "codec", $codec );

			// Overwrite the empty Bag with a clone, after setting up
			// to importNode rich data
			self::setExtensionData( $doc, "cloneTarget", $clone );
			self::setExtensionData( $clone, "bag", clone self::getBag( $doc ) );
			self::removeExtensionData( $doc, "cloneTarget" );
		}
		return $clone;
	}

	// This is a generic (and somewhat optimistic) interface for
	// complex-valued attributes in a DOM tree.  The object and DOM
	// values are "live"; that is, they are passed by-reference and
	// mutations to the object and DOM persist in the document.
	// These values are only "frozen" into a standards-compliant
	// HTML5 attribute representation when the document is serialized.
	// (A corresponding 'parse' stage needs to occur on a new document
	// to "thaw out" the HTML5 attribute representations.)

	// Note that although we are expanding the possible attribute *values*
	// we are still deliberately keeping attribute *names* restricted.
	// This is a deliberate design choice.  Dynamically-generated
	// attribute names are best handled by the "key value pair"
	// fragment datatype, which is one of the fragment types from which
	// the output document can be composed -- but that composition
	// mechanism and the way the fragment composition is reflected in
	// the DOM is out-of-scope for this API.  This just provides a
	// richer way to embed complex information of that sort into a
	// DOM document.

	// An important design decision here was not to embed type information
	// for attributes into the representation, which is done to avoid
	// HTML bloat.  This leads directly to a "lazy load" implementation,
	// as we can't actually load an attribute value until we know what
	// its class type is, and that's only provided when the call to
	// ::getAttributeObject() is made.  In order to implement an "eager
	// load" implementation, we would need a schema for the document
	// which maps every named attribute to an appropriate type.  This
	// is possible if eager loading is desired in the future, or because
	// you like the added structural documentation provided by a schema.

	// Certain attributes have semantics given by HTML.  For example,
	// the `class` and `alt` attributes shouldn't be serialized as a
	// JSON blob, even if you want to store a rich value.  For these
	// "HTML attributes with special semantics" (everything not
	// starting with data-* at the moment) we tolerate a bit of bloat
	// and store a flattened string representation of the rich value
	// in the direct HTML attribute, and store the serialized rich
	// value elsewhere. This value is used to provide the appropriate
	// HTML semantics (ie, the browser will apply CSS styling to the
	// flattened `class`, use the flattened `href` to navigate) but
	// should not be used by clients /of the MediaWiki DOM spec/
	// (including Parsoid), which should ignore the flattened value
	// and consistently use the rich value in order to avoid
	// losing/overwriting data.

	// The JSON representation of a rich valued attribute can be
	// customized using the mechanisms provided by the wikimedia/json-codec
	// library; in particular you will want to use the "implicit typing"
	// mechanism provided by the library to avoid bloating the output
	// with explicit references to the PHP implementation classes.

	// See
	// https://www.mediawiki.org/wiki/Parsoid/MediaWiki_DOM_spec/Rich_Attributes
	// for a more detailed discussion of this design.  The present
	// implementation corresponds to "proposal 1a", the first step in
	// the full proposal.

	/**
	 * Determine whether the given attribute name has "special" HTML
	 * semantics.  For these attributes, a "stringified" flattened
	 * version of the attribute is stored in the attribute, for
	 * semantic compatibility with browsers etc, and the "rich" form
	 * of the attribute is stored in a separate attribute.
	 *
	 * Although in theory we could minimize this by looking at the
	 * names of attributes explicitly reserved for each tag name in
	 * the HTML spec, at this time we're going to be conservative and
	 * assume every attribute has "special" semantics that we should
	 * preserve except for those attributes whose names begin with
	 * `data-*`.
	 *
	 * In the future we might tweak the set of attributes with special
	 * semantics in order to reduce unnecessary bloat (ie storing
	 * flattened versions of attributes where the flattened value will
	 * never be used) and/or to include flattened values for certain
	 * data-* attributes (for example, if a gadget were to rely on a
	 * flattened value in `data-time`).
	 *
	 * @param string $tagName The tag name of the Element containing the
	 *   attribute
	 * @param string $attrName The name of the attribute
	 * @return bool True if the named attribute has special HTML semantics
	 */
	private static function isHtmlAttributeWithSpecialSemantics( string $tagName, string $attrName ): bool {
		return !(bool)preg_match( '/^data-/i', $attrName );
	}

	private static function nodeDataPropName( string $name ): string {
		return ( $name === 'data-mw' || $name === 'data-parsoid' ) ?
			preg_replace( '/data-/', '', $name ) : self::RICH_ATTR_DATA_PREFIX . $name;
	}

	/**
	 * @param DOMDataCodec $codec
	 * @param object|array $value
	 * @param string|Hint|Abbrev $classHint
	 * @return object
	 */
	private static function decodeAttribute( DOMDataCodec $codec, $value, $classHint ) {
		// This value should be decoded
		$value = $codec->newFromJsonArray( $value, $classHint );
		if ( is_array( $value ) ) {
			// JsonCodec allows class hints to indicate that the value
			// is an array of some object type, but for our purposes
			// the result must always be an object so that it is live.
			$value = (object)$value;
		}
		// To signal that it's been decoded already we need $value
		// not to be an array
		Assert::invariant(
			!is_array( $value ), "rich attribute can't be array"
		);

		return $value;
	}

	/**
	 * Return the value of a rich attribute as a live (by-reference) object.
	 * This also serves as an assertion that there are not conflicting types.
	 *
	 * @template T
	 * @param Element $node The node on which the attribute is to be found.
	 * @param string $name The name of the attribute.
	 * @param class-string<T>|Hint<T>|null $classHint
	 *   If the hint is null, will use the registered abbreviation.
	 * @return T|null The attribute value, or null if not present.
	 */
	public static function getAttributeObject(
		Element $node, string $name, $classHint = null
	): ?object {
		// ::getAttributeObjectInternal() loads but doesn't decode
		$value = self::getAttributeObjectInternal( $node, $name, $classHint );
		// We lazily decode rich values, because we need to know the $classHint
		// before we decode.  Undecoded values are wrapped with an array so
		// we can tell whether the value has been decoded already or not.
		if ( is_array( $value ) ) {
			$codec = self::getCodec( $node );
			$classHint ??= $codec->siteConfig->getRichAttributeHint( $name );
			Assert::invariant( $classHint !== null, "Hint is required to decode rich attribute value" );
			$value = self::decodeAttribute( $codec, $value[0], $classHint );
			$nodeData = self::getNodeData( $node );
			$propName = self::nodeDataPropName( $name );
			$nodeData->$propName = $value;
			$hintName = self::RICH_ATTR_HINT_PREFIX . $name;
			$nodeData->$hintName = $classHint;
		}
		// Special case handling for DocumentFragments with plain-text
		// values.
		if (
			$value === null &&
			$classHint === DocumentFragment::class &&
			$node->hasAttribute( $name )
		) {
			$value = $node->ownerDocument->createDocumentFragment();
			DOMCompat::append( $value, DOMCompat::getAttribute( $node, $name ) );
			self::setAttributeDom( $node, $name, $value );
		}
		return $value;
	}

	/**
	 * Return the possibly-undecoded value of a rich attribute.
	 * This is an internal performance optimization to avoid decoding
	 * objects unnecessarily when doing HTML->HTML conversions.
	 *
	 * @template T
	 * @param Element $node The node on which the attribute is to be found.
	 * @param string $name The name of the attribute.
	 * @param class-string<T>|Hint<T>|null $classHint
	 *   If the hint is null, will use the registered abbreviation.
	 * @return T|array|null The attribute value (an object), an
	 *   array (an undecoded JSON value), or null if not present.
	 */
	private static function getAttributeObjectInternal(
		Element $node, string $name, $classHint = null
	): object|array|null {
		self::loadRichAttributes( $node, $name ); // lazy load
		if ( !$node->hasAttribute( self::DATA_OBJECT_ATTR_NAME ) ) {
			// Don't create an empty node data object if we don't need to.
			$value = null;
		} else {
			$nodeData = self::getNodeData( $node );
			$propName = self::nodeDataPropName( $name );
			$value = $nodeData->$propName ?? null;
		}
		return $value;
	}

	/**
	 * Return the value of a rich attribute as a live (by-reference)
	 * object.  This also serves as an assertion that there are not
	 * conflicting types.  If the value is not present, a default value
	 * will be created using `$codec->defaultValue()` falling back to
	 * `$className::defaultValue()` and stored as the value of the
	 * attribute.
	 *
	 * @note The $className should have be JsonCodecable (either directly
	 *  or via a custom JsonClassCodec).
	 *
	 * @template T
	 * @param Element $node The node on which the attribute is to be found.
	 * @param string $name The name of the attribute.
	 * @param class-string<T>|Hint<T>|null $classHint
	 *   If the hint is null, will use the registered abbreviation.
	 * @return T The attribute value, or a default value if not present.
	 */
	public static function getAttributeObjectDefault(
		Element $node, string $name, $classHint = null
	): object {
		$value = self::getAttributeObject( $node, $name, $classHint );
		if ( $value === null ) {
			$codec = self::getCodec( $node );
			$classHint ??= $codec->siteConfig->getRichAttributeHint( $name );
			Assert::invariant( $classHint !== null, "Hint is required to decode rich attribute value" );
			$className = $classHint;
			while ( $className instanceof Hint ) {
				Assert::invariant(
					$className->modifier !== Hint::LIST &&
					$className->modifier !== Hint::STDCLASS,
					"Can't create default value for list or object"
				);
				$className = $className->parent;
			}
			'@phan-var class-string $className';
			$value = $codec->defaultValue( $className );
			$value ??= new $className;
			self::setAttributeObject( $node, $name, $value, $classHint );
		}
		return $value;
	}

	/**
	 * Set the value of a rich attribute, overwriting any previous
	 * value.  Generally mutating the result returned by the
	 * `::getAttribute*Default()` methods should be done instead of
	 * using this method, since the objects returned are live.
	 *
	 * @note For attribute names where
	 *  `::isHtmlAttributeWithSpecialSemantics()` returns `true` you
	 *  can customize the "flattened" representation used for HTML
	 *  semantics via `$codec->flatten()` which falls back to
	 * `$className::flatten()`.
	 *
	 * @param Element $node The node on which the attribute is to be found.
	 * @param string $name The name of the attribute.
	 * @param object $value The new (object) value for the attribute
	 * @param class-string|Hint|null $classHint Optional serialization hint
	 */
	public static function setAttributeObject(
		Element $node, string $name, object $value, $classHint = null
	): void {
		// Remove attribute from DOM; will be rewritten from node data during
		// serialization.
		self::removeAttributeObject( $node, $name );
		$nodeData = self::getNodeData( $node );
		$codec = self::getCodec( $node );
		self::setAttributeObjectNodeData(
			self::getNodeData( $node ),
			self::getCodec( $node ),
			$name, $value, $classHint
		);
	}

	/**
	 * @internal For use by TreeBuilderStage only
	 * @param NodeData $nodeData
	 * @param DOMDataCodec $codec
	 * @param string $name The name of the attribute.
	 * @param object $value The new (object) value for the attribute
	 * @param class-string|Hint|null $classHint Optional serialization hint
	 */
	public static function setAttributeObjectNodeData(
		NodeData $nodeData, DOMDataCodec $codec, string $name, object $value, $classHint = null
	): void {
		$propName = self::nodeDataPropName( $name );
		$nodeData->$propName = $value;
		$classHint ??= $codec->siteConfig->getRichAttributeHint( $name );
		if ( $classHint === null && is_a( $value, RichCodecable::class ) ) {
			$className = get_class( $value );
			$classHint = $className::hint();
		}
		$hintName = self::RICH_ATTR_HINT_PREFIX . $name;
		$nodeData->$hintName = $classHint;
	}

	/**
	 * Remove a rich attribute.
	 *
	 * @param Element $node The node on which the attribute is to be found.
	 * @param string $name The name of the attribute.
	 */
	public static function removeAttributeObject(
		Element $node, string $name
	): void {
		$node->removeAttribute( $name );
		self::removeFromExpandedAttrs( $node, $name );
		if ( $node->hasAttribute( self::DATA_OBJECT_ATTR_NAME ) ) {
			$nodeData = self::getNodeData( $node );
			$propName = self::nodeDataPropName( $name );
			if ( in_array( $propName, NodeData::PERSISTENT_ATTR_NAMES, true ) ) {
				$nodeData->$propName = null;
			} else {
				unset( $nodeData->$propName );
			}
			$hintName = self::RICH_ATTR_HINT_PREFIX . $name;
			unset( $nodeData->$hintName );
		}
	}

	/**
	 * Helper function to remove any entries from data-mw.attribs which match
	 * this attribute name.  They will be rewritten during rich attribute
	 * serialization if necessary.
	 * @param Element $node
	 * @param string $name
	 */
	private static function removeFromExpandedAttrs(
		Element $node, string $name
	): void {
		if ( !self::isHtmlAttributeWithSpecialSemantics( $node->tagName, $name ) ) {
			return;
		}
		// Don't create a new data-mw yet if we don't need one.
		$dataMw = self::getDataMwIfExists( $node );
		if ( $dataMw === null ) {
			return;
		}
		// If there was a data-mw.attribs for this attribute, remove it
		// (it will be rewritten during serialization later)
		$dataMw->attribs = array_values( array_filter(
			$dataMw->attribs ?? [],
			static function ( $a ) use ( $name ) {
				if ( !( $a instanceof DataMwAttrib ) ) {
					return true;
				}
				if ( $a->getKeyString() === $name ) {
					return false; // Remove this entry
				}
				return true;
			}
		) );
		if ( count( $dataMw->attribs ) === 0 ) {
			unset( $dataMw->attribs );
			DOMUtils::removeTypeOf( $node, 'mw:ExpandedAttrs' );
		}
	}

	/**
	 * Return the value of a rich attribute as a live `DocumentFragment`.
	 * This also serves as an assertion that there are not conflicting types.
	 *
	 * @note A string-valued attribute will be returned as a DocumentFragment
	 *   with a single Text node.  This supports the efficient serialization
	 *   of 'simple' DocumentFragments as simple strings.
	 *
	 * @param Element $node The node on which the attribute is to be found.
	 * @param string $name The name of the attribute.
	 * @return ?DocumentFragment The attribute value, or null if not present.
	 */
	public static function getAttributeDom(
		Element $node, string $name
	): ?DocumentFragment {
		// As it turns out, the implementation for a DocumentFragment is
		// the same; all the implementation differences are in the codec
		return self::getAttributeObject(
			$node, $name, DocumentFragment::class
		);
	}

	/**
	 * Return the value of a rich attribute as a `DocumentFragment`,
	 * creating a new document fragment and setting the attribute if the
	 * attribute was not previously present.
	 *
	 * @param Element $node The node on which the attribute is to be found.
	 * @param string $name The name of the attribute.
	 * @return DocumentFragment The attribute value.
	 */
	public static function getAttributeDomDefault(
		Element $node, string $name
	): DocumentFragment {
		$value = self::getAttributeDom( $node, $name );
		if ( $value === null ) {
			$value = $node->ownerDocument->createDocumentFragment();
			self::setAttributeDom( $node, $name, $value );
		}
		return $value;
	}

	/**
	 * Set the value of a rich attribute, overwriting any previous
	 * value.  Generally mutating the result returned by the
	 * `::getAttribute*Default()` methods should be done instead of
	 * using this method, since the objects returned are live.
	 *
	 * @param Element $node The node on which the attribute is to be found.
	 * @param string $name The name of the attribute.
	 * @param DocumentFragment $value
	 */
	public static function setAttributeDom(
		Element $node, string $name, DocumentFragment $value
	): void {
		// Remove attribute from DOM; will be rewritten from node data during
		// serialization.
		self::removeAttributeDom( $node, $name );
		$nodeData = self::getNodeData( $node );
		$propName = self::nodeDataPropName( $name );
		$nodeData->$propName = $value;
		$hintName = self::RICH_ATTR_HINT_PREFIX . $name;
		$nodeData->$hintName = DocumentFragment::class;
	}

	/**
	 * Remove a rich attribute.
	 *
	 * @param Element $node The node on which the attribute is to be found.
	 * @param string $name The name of the attribute.
	 */
	public static function removeAttributeDom(
		Element $node, string $name
	): void {
		// Remove attribute from DOM; will be rewritten from node data during
		// serialization.
		$node->removeAttribute( $name );
		self::removeFromExpandedAttrs( $node, $name );
		if ( $node->hasAttribute( self::DATA_OBJECT_ATTR_NAME ) ) {
			$nodeData = self::getNodeData( $node );
			$propName = self::nodeDataPropName( $name );
			unset( $nodeData->$propName );
			$hintName = self::RICH_ATTR_HINT_PREFIX . $name;
			unset( $nodeData->$hintName );
		}
	}

	// Serialization/deserialization support for rich attributes.

	// There are many possible serializations which could be used.
	// For the moment we've chosen the simplest possible one, which
	// embeds big JSON blobs in attribute values.  For "attributes
	// with special HTML semantics" the JSON blobs are stored in
	// data-mw.attribs and the straight HTML attribute value is a
	// flattened form of the true value.

	/**
	 * Internal function to lazy-load rich attribute data from the HTML
	 * DOM representation.
	 * @param Element $node The node possibly containing the rich attribute
	 * @param string $name The attribute name we are going to load values for
	 */
	private static function loadRichAttributes(
		Element $node, string $name
	): void {
		// Because we don't have a complete schema for the document which
		// identifies which attributes are 'rich' and which are not, we
		// lazily-load attributes one-by-one once we know their names and types
		// instead of trying to preload them in bulk.

		// *However* in order to avoid O(N^2) manipulation of the
		// data-mw.attribs list, we do move all the values from data-mw.attribs
		// into NodeData, even those not matching our given name.  We can't
		// decode those yet: they will be decoded once getAttributeObject()
		// is called on them to provide the proper type hint (or else they
		// will eventually be reserialized in their undecoded form).

		$flatValue = DOMCompat::getAttribute( $node, $name );
		if ( $flatValue === null ) {
			// Use the presence of the attribute in the DOM to indicate
			// whether this attribute has been loaded; this avoids (for
			// example) traversing AttributeExpander entries in
			// data-mw.attribs multiple times looking for the name of a
			// rich attribute.  If the attribute is not in the DOM either
			// there is no attribute of this name or it has already been
			// loaded.

			// Since we are lazy-loading node data, if we are missing a flat-value
			// look in the pagebundle and load from there, if necessary.
			if ( ( $name === 'data-parsoid' || $name === 'data-mw' ) &&
				!$node->hasAttribute( self::DATA_OBJECT_ATTR_NAME )
			) {
				self::loadFromPageBundle( $node );
			}

			return;
		}

		if ( self::isHtmlAttributeWithSpecialSemantics( $node->tagName, $name ) ) {
			// Look aside at data-mw for attributes with special semantics
			$dataMw = self::getDataMwIfExists( $node );
			if ( $dataMw === null ) {
				// No data-mw, so no rich value for this attribute
				return;
			}
			// Load all attribute values from $dataMw->attribs to avoid O(N^2)
			// loading of list
			if ( $dataMw->attribs ?? false ) {
				$unused = [];
				$nodeData = self::getNodeData( $node );
				foreach ( $dataMw->attribs as $a ) {
					if ( !( $a instanceof DataMwAttrib ) ) {
						// This shouldn't happen!
						$unused[] = $a;
						continue;
					}
					$key = $a->key;
					$value = $a->value;
					if ( is_array( $key ) ) {
						if ( count( $key ) === 1 && isset( $key['txt'] ) ) {
							$key = $key['txt'];
						} else {
							// Attribute expander may use array values for
							// key, since it supports rich key values.
							// Ignore any entries created this way, since
							// we can't preserve their values: they will be
							// added to $unused and replaced.
							$unused[] = $a;
							continue;
						}
					}
					$propName = self::RICH_ATTR_DATA_PREFIX . $key;
					$hintName = self::RICH_ATTR_HINT_PREFIX . $key;
					if ( isset( $value['html'] ) ) {
						// DocumentFragment has already been decoded.
						$nodeData->$propName = $value['html'];
						$nodeData->$hintName = DocumentFragment::class;
					} elseif ( isset( $value['rich'] ) ) {
						// wrap $value with an array to indicate that
						// is it not yet decoded. Preserve the flattened
						// value as well in case we round-trip without
						// modifying this value.
						$nodeData->$propName = [ $value['rich'], $flatValue ];
						// Don't know the decode hint yet.
					} else {
						$unused[] = $a;
						continue;
					}
					// Signal that the value has been moved to NodeData
					// (this will also short cut this iteration over
					// data-mw.attribs in future calls)
					$node->removeAttribute( $key );
				}
				if ( count( $unused ) === 0 ) {
					unset( $dataMw->attribs );
				} else {
					$dataMw->attribs = $unused;
				}
			}
			return;
		}
		// The attribute does not have "special HTML semantics"
		$decoded = json_decode( $flatValue, true );
		// $decoded is the 'non-string' form of the value; we can't finish
		// deserializing it into an object until we know the appropriate type hint.
		self::removeAttributeObject( $node, $name );
		$nodeData = self::getNodeData( $node );
		$propName = self::nodeDataPropName( $name );
		// Mark this as undecoded by wrapping it as an array,
		// since decoded values will always be objects.
		// (Attribute values without "special HTML semantics" do not
		// have flattened versions, so 2nd element to this array isn't needed.)
		$nodeData->$propName = [ $decoded ];
	}

	/**
	 * @param DOMDataCodec $codec
	 * @param Element $node
	 * @param bool $hasSpecialSemantics
	 * @param NodeData $nodeData
	 * @param string $attrName
	 * @param mixed $v
	 */
	private static function storeAttribute(
		DOMDataCodec $codec, Element $node, bool $hasSpecialSemantics, NodeData $nodeData, string $attrName, $v
	): void {
		$df = null;
		if ( is_array( $v ) ) {
			// If $v is an array, it was never decoded.
			$json = $v[0];
			$flat = $v[1] ?? null;
		} else {
			$hintName = self::RICH_ATTR_HINT_PREFIX . $attrName;
			$classHint = $nodeData->$hintName ?? null;
			if ( is_a( $v, RichCodecable::class ) ) {
				$classHint ??= $v::hint();
			}
			$classHint ??= get_class( $v );
			try {
				// NOTE: call 'flatten()' before 'toJsonArray()' since
				// the latter may have side effects on $v.
				$flat = $codec->flatten( $v );
				if ( $hasSpecialSemantics && $classHint === DocumentFragment::class ) {
					// Special case for attributes stored in
					// DataMwAttribs::$html
					$json = null;
					$df = $v;
				} else {
					$json = $codec->toJsonArray( $v, $classHint );
				}
			} catch ( InvalidArgumentException $e ) {
				// For better debuggability, include the attribute name
				throw new InvalidArgumentException( "$attrName: " . $e->getMessage() );
			}
		}
		if ( !$hasSpecialSemantics ) {
			$encoded = PHPUtils::jsonEncode( $json );
			$node->setAttribute( $attrName, $encoded );
		} else {
			// For compatibility, store the rich value in data-mw.attribs
			// and store a flattened version in the $attrName.
			$complex = true;
			'@phan-var DocumentFragment $df';
			if ( $flat !== null ) {
				$node->setAttribute( $attrName, $flat );
				// Identify special case where the html is trivial to
				// avoid bloating the HTML.
				if (
					$df && $df->firstChild &&
					$df->firstChild->nextSibling === null &&
					$df->firstChild->nodeType === XML_TEXT_NODE &&
					$df->firstChild->nodeValue === $flat
				) {
					$complex = false;
				}
			} else {
				$node->removeAttribute( $attrName );
			}
			// Only store rich content if it is different from the
			// flattened attribute value
			if ( $complex ) {
				$dataMw = self::getDataMw( $node );
				$value = $df ? [ 'html' => $df ] : [ 'rich' => $json ];
				$dataMw->attribs[] = new DataMwAttrib( $attrName, $value );
				DOMUtils::addTypeOf( $node, 'mw:ExpandedAttrs' );
			}
		}
	}

	/**
	 * Internal function to encode rich attribute data into an HTML
	 * DOM representation.
	 * @param Element $node The node possibly containing the rich attribute
	 * @param array $options The options provided to ::storeDataAttribs()
	 */
	private static function storeRichAttributes( Element $node, array $options ): ?stdClass {
		$bag = self::getBag( $node->ownerDocument ); // FIXME: Pass this in as arg?
		$loadFromPageBundle = ( $bag->inputPageBundle !== null );
		$storeInPageBundle = !empty( $options['storeInPageBundle'] );
		$nodeId = DOMCompat::getAttribute( $node, self::DATA_OBJECT_ATTR_NAME );
		if ( $nodeId === null ) {
			// The node data hasn't been loaded.
			// Handle four possible (PB, Inline) --> (PB, Inline) scenarios
			$pb = $bag->inputPageBundle;
			if ( $pb === null ) {
				if ( !$storeInPageBundle ) {
					// Inline --> Inline. Nothing else to do.
					return null;
				}
			} else {
				$id = DOMCompat::getAttribute( $node, 'id' );
				if ( $id === null && !$storeInPageBundle ) {
					// PB --> Inline.
					// No id => no source pb-data => leave any
					// existing inline attribute as is and return.
					return null;
				}

				// if ( $storeInPageBundle && !self::hasInlineRichAttributes( $node ) ) {
				// 	// PB -> PB but no local data, leave page bundle as-is and return.
				//
				// 	// FIXME: we *should* only need to copy entries from the source
				// 	// page bundle to the destination page bundle, but we don't know
				// 	// which ones they are.  If we initialized the destination page
				// 	// bundle from the source page bundle this wouldn't be an issue
				// 	// and we could `return null` here.
				// 	//
				// 	// return null;
				// }
			}

			// Inline -> PB or PB -> PB/Inline
			// In all cases, load data-parsoid via loadRichAttributes
			// which has precedence logic there between inline & pagebundle
			// attributes. But, eager load data-mw and everything else
			// to ensure all embedded attributes are properly handled.
		}
		// Let inline attributes override values from the page bundle
		self::eagerlyLoadRichAttributes( $node, onlyInline: true );

		// If the input and output formats are the same (pb->pb or
		// inline->inline) or the attribute doesn't contain embedded
		// HTML we can save time by skipping the decode: we can just
		// reserialize the JSON array (or copy the array value to the
		// page bundle).
		// If the formats are different, we do need to do a full decode
		// of attributes containing embedded HTML because it needs to be
		// reserialized in a different way (we can't just copy it through
		// blindly).
		$fullDecode = ( $loadFromPageBundle !== $storeInPageBundle );
		// In addition, since we don't currently initialize the
		// destination page bundle from the source page bundle, if the
		// output format is a page bundle we also need to do a full
		// decode of attributes containing embedded HTML, since
		// otherwise we won't copy page bundle information from nested
		// HTML into the output page bundle.
		if ( $storeInPageBundle ) {
			$fullDecode = true;
		}
		if ( $fullDecode ) {
			self::eagerlyLoadRichAttributes( $node, onlyEmbeddedHtml: true, fullDecode: true );
		}
		$nodeData = self::getNodeData( $node );

		$codec = self::getCodec( $node );

		// At present, rich attributes may be serialized into the data-mw attributes
		// which are serialized in the pagebundle; thus we need to serialize all
		// the "attributes with special html semantics" (which will get added to data-mw)
		// *before* we handle the other attributes and the page bundle.

		// Special attributes first
		foreach ( get_object_vars( $nodeData ) as $k => $v ) {
			// Look for dynamic properties with names w/ the proper prefix
			if ( str_starts_with( $k, self::RICH_ATTR_DATA_PREFIX ) ) {
				$attrName = substr( $k, strlen( self::RICH_ATTR_DATA_PREFIX ) );
				if ( self::isHtmlAttributeWithSpecialSemantics( $node->tagName, $attrName ) ) {
					self::storeAttribute( $codec, $node, true, $nodeData, $attrName, $v );
					unset( $nodeData->$k );
				}
			}
		}

		// Deal with data-parsoid (and data-mw).
		//
		// Because of lazy loading, data-parsoid can be in one of three states:
		// * Fully loaded as DataParsoid in $nodeData->parsoid.
		// * Partially loaded as a decoded JSON blob in $nodeData->parsoid.
		// * Not loaded at all and available via the HTML data-parsoid attribute (string).
		$dp = $nodeData->parsoid;
		$discardDataParsoid = !empty( $options['discardDataParsoid'] ) ||
			( $dp instanceof DataParsoid && $dp->getTempFlag( TempData::DISCARDABLE_DP ) ) ||
			( $dp instanceof DataParsoid && !$options['serializeNewEmptyDp'] &&
				$dp->getTempFlag( TempData::IS_NEW ) && $dp->isEmpty() );

		$pbData = null;
		if ( !$discardDataParsoid ) {
			// Force a load of data-parsoid if:
			// * we have to migrate it from an inline-attribute to the pagebundle.
			// * we have to assign empty data-parsoid objects to nodes that don't have them
			//
			// In all other cases, if an inline attribute is not loaded,
			// we avoid the overhead of loading it from the inline attribute
			// just to store it back into the inline attribute unchanged.
			if ( $dp === null && ( $storeInPageBundle || $options['serializeNewEmptyDp'] ) ) {
				self::loadRichAttributes( $node, "data-parsoid" );
				$dp = $nodeData->parsoid[0] ?? null; // undecoded json blob
				if ( $dp === [] ) {
					// This $dp was lazily instantiated above and so is not new.
					// But since it is empty, create a new object to prevent
					// serialization to [].
					$dp = new DataParsoid;
				} elseif ( $dp === null && $options['serializeNewEmptyDp'] ) {
					// NOTE: We always create an empty data-parsoid for all nodes in the DOM
					// to distinguish "original HTML" from "newly added nodes in edited HTML"
					// to aid selser. But, if we were marking new nodes, we would have
					// discarded dp (as above) in an eagerly-load-data-parsoid set up.
					// Hence also, the check if we were tracking new nodes.
					$dp = new DataParsoid;
				}
			} elseif ( is_array( $dp ) ) {
				// Unwrap the array wrapper added by getNodeData
				$dp = $dp[0];
				if ( $dp === [] ) {
					// Given that this is a json blob, this was previously loaded and
					// as such is not new - it is only being instantiated lazily here.
					// But since it is empty, create a new object to prevent
					// serialization to [].
					$dp = new DataParsoid;
				}
			}

			if ( $dp !== null ) {
				if ( $dp instanceof DataParsoid ) {
					if ( empty( $options['keepTmp'] ) ) {
						// FIXME: $dp->toJsonArray drops tmp so it's discarded regardless
						// of this flag
						// @phan-suppress-next-line PhanTypeObjectUnsetDeclaredProperty
						unset( $dp->tmp );
					}
					$dp = $codec->toJsonArray( $dp, DataParsoid::hint() );
				}

				if ( $storeInPageBundle ) {
					$pbData ??= new stdClass;
					$pbData->parsoid = $dp;
				} else {
					$node->setAttribute( 'data-parsoid', PHPUtils::jsonEncode( $dp ) );
				}
			}
		}

		$dmw = $nodeData->mw;
		if ( $dmw !== null ) {
			if ( $dmw instanceof DataMw ) {
				// Strip empty data-mw attributes
				$dmw = $dmw->isEmpty() ? null : $codec->toJsonArray( $dmw, DataMw::hint() );
			} elseif ( is_array( $dmw ) ) {
				// Unwrap the array wrapper added by getNodeData
				$dmw = $dmw[0];
			}
		} elseif ( $options['storeDmwInPb'] ) {
			// Force a load of data-mw to migrate it from
			// an inline-attribute to the pagebundle.
			self::loadRichAttributes( $node, "data-mw" );
			$dmw = $nodeData->mw[0] ?? null; // undecoded json blob OR null
		}

		if ( $dmw !== null ) {
			if ( $options['storeDmwInPb'] ) {
				$pbData ??= new stdClass;
				$pbData->mw = $dmw;
			} else {
				$node->setAttribute( 'data-mw', PHPUtils::jsonEncode( $dmw ) );
			}
		}

		// Non-special attributes next
		// (data-parsoid and data-mw could be done in this loop with the
		// rest of the "non-special" attributes, but at present they have
		// a lot of special handling. In principle they are just the same
		// as the rest of the lazy-loaded rich attributes, though.)
		foreach ( get_object_vars( $nodeData ) as $k => $v ) {
			// Look for dynamic properties with names w/ the proper prefix
			if ( str_starts_with( $k, self::RICH_ATTR_DATA_PREFIX ) ) {
				$attrName = substr( $k, strlen( self::RICH_ATTR_DATA_PREFIX ) );
				self::storeAttribute( $codec, $node, false, $nodeData, $attrName, $v );
				unset( $nodeData->$k );
			}
		}

		return $pbData;
	}

	/**
	 * Modify the attribute array, replacing data-object-id with JSON
	 * encoded data.  This is just a debugging hack, not to be confused with
	 * DOMDataUtils::storeDataAttribs(), and does not store flattened
	 * versions of attributes.
	 *
	 * @param Element $node
	 * @param bool $keepTmp
	 * @param bool $storeDiffMark
	 * @return array<string,string> Attributes
	 */
	public static function dumpRichAttribs( Element $node, bool $keepTmp, bool $storeDiffMark ): array {
		// We're effectively serializing as inline HTML, so fully decode
		// embedded HTML if we are loading from a page bundle; if we're
		// going from inline->inline we can just use the existing attributes
		$bag = self::getBag( $node->ownerDocument );
		if ( $bag->inputPageBundle !== null ) {
			// resolve any conflicts between inline attributes and page bundle
			self::eagerlyLoadRichAttributes( $node, onlyInline: true );
			// fully load attributes with embedded HTML
			self::eagerlyLoadRichAttributes( $node, onlyEmbeddedHtml: true, fullDecode: true );
		}
		$attrs = DOMCompat::attributes( $node );
		$nodeData = self::getNodeData( $node, init: false );
		if ( $nodeData === null ) {
			return $attrs; // No rich attributes here
		}

		$codec = self::getCodec( $node );
		// Reset to a default set of codec options
		// (in particular, make sure 'useFragmentBank' is not set)
		$oldOptions = $codec->setOptions( [ 'noSideEffects' => true, ] );
		foreach ( get_object_vars( $nodeData ) as $k => $v ) {
			// Look for dynamic properties with names w/ the proper prefix
			$isRichAttr = false;
			if ( str_starts_with( $k, self::RICH_ATTR_DATA_PREFIX ) ) {
				$isRichAttr = true;
				$attrName = substr( $k, strlen( self::RICH_ATTR_DATA_PREFIX ) );
			} elseif ( $k === 'parsoid' || $k === 'mw' ) {
				$isRichAttr = true;
				$attrName = "data-$k";
			}
			if ( $isRichAttr ) {
				'@phan-var string $attrName';
				if ( $v === null ) {
					$v = DOMCompat::getAttribute( $node, $attrName );
					if ( $v ) {
						$attrs[$attrName] = $v;
					}
				} elseif ( is_array( $v ) ) {
					// If $v is an array, it was never decoded.
					$json = $v[0];
					$attrs[$attrName] = PHPUtils::jsonEncode( $json );
				} else {
					if ( $k === 'parsoid' ) {
						if ( !$keepTmp ) {
							$v = clone $v;
							unset( $v->tmp );
						}
					}
					$hintName = self::RICH_ATTR_HINT_PREFIX . $attrName;
					$classHint = $nodeData->$hintName ?? null;
					if ( is_a( $v, RichCodecable::class ) ) {
						$classHint ??= $v::hint();
					}
					$classHint ??= get_class( $v );
					$json = $codec->toJsonArray( $v, $classHint );
					$attrs[$attrName] = PHPUtils::jsonEncode( $json );
				}
			}
		}

		// XXX T428526: dumpRichAttribs doesn't implement the full "rich
		// attribute" semantics from ::storeAttribute().  In particular,
		// we don't implement (1) the "special semantics" of attributes that
		// don't start with data- (storing a flattened version
		// in the HTML attribute and the rich version in data-mw.attrs),
		// (2) the special discardDataParsoid/serializeNewEmptyDp options
		// having to do with data-parsoid, and (3) page bundle storage
		// of data-parsoid and/or data-mw.

		if ( !$storeDiffMark ) {
			unset( $attrs['data-parsoid-diff'] );
		}
		unset( $attrs[self::DATA_OBJECT_ATTR_NAME] );
		// Restore codec options
		$codec->setOptions( $oldOptions );
		return $attrs;
	}
}
