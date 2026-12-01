<?php
declare( strict_types = 1 );

namespace Wikimedia\Parsoid\Wt2Html\DOM\Handlers;

use Wikimedia\Assert\Assert;
use Wikimedia\Assert\UnreachableException;
use Wikimedia\Parsoid\Config\Env;
use Wikimedia\Parsoid\Core\DOMCompat;
use Wikimedia\Parsoid\Core\Sanitizer;
use Wikimedia\Parsoid\Core\Source;
use Wikimedia\Parsoid\Core\SourceRange;
use Wikimedia\Parsoid\DOM\Comment;
use Wikimedia\Parsoid\DOM\Element;
use Wikimedia\Parsoid\DOM\Node;
use Wikimedia\Parsoid\DOM\Text;
use Wikimedia\Parsoid\NodeData\DataMw;
use Wikimedia\Parsoid\NodeData\DataParsoid;
use Wikimedia\Parsoid\NodeData\TempData;
use Wikimedia\Parsoid\NodeData\TemplateInfo;
use Wikimedia\Parsoid\Utils\DiffDOMUtils;
use Wikimedia\Parsoid\Utils\DOMDataUtils;
use Wikimedia\Parsoid\Utils\DOMUtils;
use Wikimedia\Parsoid\Utils\DTState;
use Wikimedia\Parsoid\Utils\PHPUtils;
use Wikimedia\Parsoid\Utils\PipelineUtils;
use Wikimedia\Parsoid\Utils\Utils;
use Wikimedia\Parsoid\Utils\WTUtils;
use Wikimedia\Parsoid\Wt2Html\PegTokenizer;

/**
 * Provides DOMTraverser visitors that fix template-induced interrupted table cell parsing
 * by recombining table cells and/or reparsing table cell content as attributes.
 * - handleTableCellTemplates
 */
class TableFixups {

	private static function isSimpleTemplatedSpan( Node $node ): bool {
		return DOMUtils::nodeName( $node ) === 'span' &&
			// This check only works because it is called from a context
			// where we are tracking templates.
			$node instanceof Element && /* make phan happy */
			DOMCompat::getAttribute( $node, 'about' ) !== null &&
			DOMUtils::allChildrenAreTextOrComments( $node );
	}

	/**
	 * @param list<string|TemplateInfo> &$parts
	 * @param Source $source
	 * @param int $offset1
	 * @param int $offset2
	 */
	private static function fillDSRGap( array &$parts, Source $source, int $offset1, int $offset2 ): void {
		if ( $offset1 < $offset2 ) {
			$parts[] = PHPUtils::safeSubstr( $source->getSrcText(), $offset1, $offset2 - $offset1 );
		}
	}

	/**
	 * Hoist transclusion information from cell content / attributes
	 * onto the cell itself.
	 */
	private static function hoistTransclusionInfo(
		DTState $dtState, array $transclusions, Element $td
	): void {
		// Initialize dsr for $td
		// In `handleTableCellTemplates`, we're creating a cell w/o dsr info.
		$tdDp = DOMDataUtils::getDataParsoid( $td );
		if ( !Utils::isValidDSR( $tdDp->dsr ?? null ) ) {
			$tplDp = DOMDataUtils::getDataParsoid( $transclusions[0] );
			Assert::invariant( Utils::isValidDSR( $tplDp->dsr ?? null ), 'Expected valid DSR' );
			$tdDp->dsr = clone $tplDp->dsr;
		}

		// Build up $parts, $pi to set up the combined transclusion info on $td.
		// Note that content for all but the last template has been swallowed into
		// the attributes of $td.
		$parts = [];
		$pi = [];
		$lastTpl = null;
		$prevDp = null;
		$frame = $dtState->options['frame'];
		$aboutIdArray = [];

		$index = 0;
		foreach ( $transclusions as $tpl ) {
			$aboutIdArray[] = DOMCompat::getAttribute( $tpl, 'about' );

			$tplDp = DOMDataUtils::getDataParsoid( $tpl );
			Assert::invariant( Utils::isValidDSR( $tplDp->dsr ?? null ), 'Expected valid DSR' );

			// Plug DSR gaps between transclusions
			if ( !$prevDp ) {
				self::fillDSRGap(
					$parts, $tdDp->dsr->source ?? $frame->getSource(),
					$tdDp->dsr->start, $tplDp->dsr->start );
			} else {
				self::fillDSRGap(
					$parts, $prevDp->dsr->source ?? $frame->getSource(),
					$prevDp->dsr->end, $tplDp->dsr->start );
			}

			// Assimilate $tpl's data-mw and data-parsoid pi info
			$dmw = DOMDataUtils::getDataMw( $tpl );
			foreach ( $dmw->parts ?? [] as $part ) {
				// Template index is relative to other transclusions.
				// This index is used to extract whitespace information from
				// data-parsoid and that array only includes info for templates.
				// So skip over strings here.
				if ( !is_string( $part ) ) {
					// Cloning is strictly not needed here, but mimicking
					// code in WrapSectionsState.php
					$part = clone $part;
					$part->i = $index++;
				}
				$parts[] = $part;
			}
			PHPUtils::pushArray( $pi, $tplDp->pi ?? [ [] ] );
			DOMDataUtils::setDataMw( $tpl, null );

			$lastTpl = $tpl;
			$prevDp = $tplDp;
		}

		$aboutId = DOMCompat::getAttribute( $lastTpl, 'about' );

		// Hoist transclusion information to $td.
		$td->setAttribute( 'typeof', 'mw:Transclusion' );
		$td->setAttribute( 'about', $aboutId );

		// Add wikitext for the table cell content following $lastTpl
		self::fillDSRGap( $parts, $prevDp->dsr->source ?? $frame->getSource(), $prevDp->dsr->end, $tdDp->dsr->end );

		// Save the new data-mw on the td
		$dmw = new DataMw( [] );
		$dmw->parts = $parts;
		DOMDataUtils::setDataMw( $td, $dmw );
		$tdDp->pi = $pi;

		// td wraps everything now.
		// Remove template encapsulation from here on.
		// This simplifies the problem of analyzing the <td>
		// for additional fixups (|| Boo || Baz) by potentially
		// invoking 'reparseTemplatedAttributes' on split cells
		// with some modifications.
		$cell = $td;
		while ( $cell instanceof Element && DOMCompat::getAttribute( $cell, 'about' ) === $aboutId ) {
			$child = $cell->firstChild;
			while ( $child ) {
				$next = $child->nextSibling;
				if ( $child instanceof Element &&
					in_array( DOMCompat::getAttribute( $child, 'about' ), $aboutIdArray, true )
				) {
					// Remove the encapsulation attributes.
					$child->removeAttribute( 'about' );
					DOMUtils::removeTypeOf( $child, 'mw:Transclusion' );
					// If there are no more attributes left, useless spans wrapper can be removed.
					if ( DOMDataUtils::getDataParsoid( $child )->getTempFlag( TempData::WRAPPER ) ) {
						$next = $child->firstChild ?: $child->nextSibling;
						DOMUtils::migrateChildren( $child, $cell, $child );
						$child->parentNode->removeChild( $child );
					}
				}
				$child = $next;
			}
			$cell = $cell->nextSibling;
		}

		// $dtState->tplInfo can be null when information is hoisted
		// from children to $td because DOMTraverser hasn't seen the
		// children yet!
		if ( !$dtState->tplInfo ) {
			$dtState->tplInfo = (object)[
				'first' => $td,
				'last' => $td,
				'clear' => false
			];
		}
	}

	/**
	 * Collect potential attribute content.
	 *
	 * We expect this to be text nodes without a pipe character followed by one or
	 * more nowiki spans, followed by a template encapsulation with pure-text and
	 * nowiki content. Collection stops when encountering a pipe character.
	 *
	 * @param Env $env
	 * @param Element $cell known to be <td> / <th>
	 * @param ?Element $templateWrapper
	 * @return ?array{txt: string, frags: list<?string>, transclusions: list<Element>}
	 */
	public static function collectAttributishContent(
		Env $env, Element $cell, ?Element $templateWrapper
	): ?array {
		$buf = [];
		$frags = [];
		$transclusions = $templateWrapper ? [ $templateWrapper ] : [];

		// Some of this logic could be replaced by DSR-based recovery of
		// wikitext that is outside templates. But since we have to walk over
		// templated content in this fashion anyway, we might as well use the
		// same logic uniformly.

		$traverse = static function ( ?Node $child ) use (
			&$traverse, &$buf, &$frags, &$transclusions
		): bool {
			while ( $child ) {
				if ( $child instanceof Comment ) {
					// Legacy parser strips comments during parsing => drop them.
				} elseif ( $child instanceof Text ) {
					$text = $child->nodeValue;
					$buf[] = $text;

					// Are we done accumulating?
					if ( preg_match( '/(?:^|[^|])\|(?:[^|]|$)/D', $text ) ) {
						return true;
					}
				} else {
					'@phan-var Element $child';  /** @var Element $child */
					if ( DOMUtils::hasTypeOf( $child, 'mw:Transclusion' ) ) {
						$transclusions[] = $child;
					}

					if ( DOMUtils::hasTypeOf( $child, 'mw:Entity' ) ) {
						// Get entity's wikitext source, not rendered content.
						// "&#10;" is "\n" which breaks attribute parsing!
						$buf[] = DOMDataUtils::getDataParsoid( $child )->src ?? $child->textContent;
					} elseif ( DOMUtils::hasTypeOf( $child, 'mw:DOMFragment' ) ) {
						$fragDOM = WTUtils::getDOMFragmentContents( $child );
						// FIXME: This is correct only for nowikis.
						// For everything else, we need to figure out what needs to happen
						// here wrt the extension opening & closing tags.
						$frags[] = $fragDOM->firstChild->textContent;
						$buf[] = '<frag-marker>';
					} elseif ( self::shouldAbortAttr( $child ) ) {
						return true;
					} else {
						if ( $traverse( $child->firstChild ) ) {
							return true;
						}
					}
				}

				$child = $child->nextSibling;
			}

			return false;
		};

		if ( $traverse( $cell->firstChild ) ) {
			return [
				'txt' => implode( '', $buf ),
				'frags' => $frags,
				'transclusions' => $transclusions,
			];
		} else {
			return null;
		}
	}

	/**
	 * T46498, second part of T52603
	 *
	 * Handle wikitext like
	 * ```
	 * {|
	 * |{{nom|Bar}}
	 * |}
	 * ```
	 * where nom expands to `style="foo" class="bar"|Bar`. The attributes are
	 * tokenized and stripped from the table contents.
	 *
	 * This method works well for the templates documented in
	 * https://en.wikipedia.org/wiki/Template:Table_cell_templates/doc
	 *
	 * Nevertheless, there are some limitations:
	 * - We assume that attributes don't contain wiki markup (apart from <nowiki>)
	 *   and end up in text or nowiki nodes.
	 * - Only a single table cell is produced / opened by the template that
	 *   contains the attributes. This limitation could be lifted with more
	 *   aggressive re-parsing if really needed in practice.
	 * - There is only a single transclusion in the table cell content. This
	 *   limitation can be lifted with more advanced data-mw construction.
	 *
	 * $cell known to be <td> / <th>
	 */
	public static function reparseTemplatedAttributes(
		DTState $dtState, Element $cell, ?Element $templateWrapper
	): void {
		$env = $dtState->env;
		// Collect attribute content and examine it
		$attributishContent = self::collectAttributishContent( $env, $cell, $templateWrapper );
		if ( !$attributishContent ) {
			return;
		}

		/**
		 * FIXME: These checks are insufficient.
		 * Previous rounds of table fixups might have created this cell without
		 * any templated content (the while loop in handleTableCellTemplates).
		 * Till we figure out a reliable test for this, we'll reparse attributes always.
		 *
		 * // This DOM pass is trying to bridge broken parses across
		 * // template boundaries. So, if templates aren't involved,
		 * // no reason to reparse.
		 * if ( count( $attributishContent['transclusions'] ) === 0 &&
		 * 	!WTUtils::fromTemplatedContent( $cell )
		 * ) {
		 * 	return;
		 * }
		 */

		$attrText = $attributishContent['txt'];
		if ( !preg_match( '/(^[^|]+\|)([^|]|$)/D', $attrText, $matches ) ) {
			return;
		}
		$attributishPrefix = $matches[1];

		// Splice in fragment content. We added in <frag-marker> markers to prevent
		// the above regexps from matching protected chars.
		if ( str_contains( $attributishPrefix, '<frag-marker>' ) ) {
			$attributishPrefix = preg_replace_callback(
				'/<frag-marker>/',
				static function ( $unused ) use ( &$attributishContent ) {
					// This is a little tricky. We want to use the content from the
					// fragments to reparse the string to key/val pairs but the rule,
					// single_cell_table_args, will invariably get tripped up on
					// newlines which, to this point, were shuttled through the fragment.
					// Core sanitizer will do this replacement in attr vals
					// so it's a safe normalization to do here.
					return preg_replace( '/\s+/', ' ', array_shift( $attributishContent['frags'] ) );
				},
				$attributishPrefix
			);
		}

		// re-parse the attributish prefix
		if ( !$dtState->tokenizer ) {
			$dtState->tokenizer = new PegTokenizer( $env );
		}
		$attributeTokens = $dtState->tokenizer->tokenizeTableCellAttributes( $attributishPrefix, false );

		// No attributes => nothing more to do!
		if ( !$attributeTokens ) {
			return;
		}

		// Note that `row_syntax_table_args` (the rule used for tokenizing above)
		// returns an array consisting of [table_attributes, spaces, pipe]
		$attrs = $attributeTokens[0];

		// Sanitize attrs and transfer them to the td node
		Sanitizer::applySanitizedArgs( $env->getSiteConfig(), $cell, $attrs );
		$cellDp = DOMDataUtils::getDataParsoid( $cell );
		// Reparsed cells start off as non-mergeable-table cells
		// and preserve that property after reparsing
		$cellDp->setTempFlag( TempData::MERGED_TABLE_CELL );
		$cellDp->setTempFlag( TempData::TABLE_CELL_WITH_NO_ATTRIBUTE_SYNTAX, false );

		// If the transclusion node was embedded within the td node,
		// lift up the about group to the td node.
		$transclusions = $attributishContent['transclusions'];
		if ( $transclusions && ( $cell !== $transclusions[0] || count( $transclusions ) > 1 ) ) {
			self::hoistTransclusionInfo( $dtState, $transclusions, $cell );
		}

		// Drop content that has been consumed by the reparsed attribute content.
		self::stripAttributishContent( $cell->firstChild );
	}

	/**
	 * Remove content up to and including the first "|" in a text node.
	 *
	 * Heavily inspired by collectAttributishContent
	 *
	 * @return bool true if the "|" was found and stripping is complete
	 */
	private static function stripAttributishContent( ?Node $child ): bool {
		while ( $child ) {
			$next = $child->nextSibling;
			if ( $child instanceof Text ) {
				$text = $child->nodeValue;
				$pos = strpos( $text, '|' );
				if ( $pos !== false ) {
					$rest = substr( $text, $pos + 1 );
					if ( $rest === '' ) {
						$child->parentNode->removeChild( $child );
					} else {
						$child->nodeValue = $rest;
					}
					return true;
				}
				$child->parentNode->removeChild( $child );
			} elseif ( $child instanceof Element &&
				!DOMUtils::hasTypeOf( $child, 'mw:Entity' ) &&
				!DOMUtils::hasTypeOf( $child, 'mw:DOMFragment' )
			) {
				if ( self::stripAttributishContent( $child->firstChild ) ) {
					// The opening tag was consumed as part of the attributes,
					// so unwrap the element.
					DOMUtils::migrateChildren( $child, $child->parentNode, $child );
					$child->parentNode->removeChild( $child );
					return true;
				}
				$child->parentNode->removeChild( $child );
			} else {
				// Comments, entities, DOM fragments are consumed whole
				$child->parentNode->removeChild( $child );
			}
			$child = $next;
		}
		return false;
	}

	/**
	 * $cell's last character is known to be a '|' (for <td>) or '!' (for <th>)
	 */
	private static function stripTrailingPipe( Element $cell ): ?string {
		$lc = $cell->lastChild;
		while ( $lc && !( $lc instanceof Text ) ) {
			$lc = $lc->lastChild;
		}

		if ( !$lc ) {
			// FIXME: Is this code reachable?
			return null;
		}

		$lastChar = substr( $lc->textContent, -1 );
		$lc->textContent = substr( $lc->textContent, 0, -1 );
		return $lastChar;
	}

	private const PARSOID_ATTRIBUTES = [
		'data-object-id', 'typeof', 'about', 'data-parsoid', 'data-mw'
	];

	/**
	 * Ths is called in two cases:
	 * (a) when two cells are merged, source is transferred from source
	 *     to target cell.
	 *
	 *     This is called from mergeCells( .. )
	 *
	 * (b) when a pipe (| for td, ! for th) is being transferred from one cell
	 *     to another making the recepient cell a 'row' syntax cell. In this
	 *     case, the pipe char could come from content (when the cell has content)
	 *     OR from the attribute-terminator (when the cell has no content).
	 *     In the attribute-terminator case, the pipe transfer requires that
	 *     the openWidth dsr property be decremented by 1 for the source cell.
	 *
	 *     This is called from reparseWithPreviousCell( .. )
	 */
	private static function transferSourceBetweenCells(
		string $src, Element $from, Element $to, bool $emptyFromContent
	): void {
		if ( DOMUtils::hasTypeOf( $to, 'mw:Transclusion' ) ) {
			$dataMW = DOMDataUtils::getDataMw( $to );
			array_unshift( $dataMW->parts, $src );
		}

		$rowSyntaxChar = DOMUtils::nodeName( $to ) === 'td' ? '|' : '!';
		$fromDp = DOMDataUtils::getDataParsoid( $from );
		if ( $rowSyntaxChar === '|' ) {
			unset( $fromDp->startTagSrc );
			unset( $fromDp->attrSepSrc );
		}

		$hasRowSyntax = false;
		$toDp = DOMDataUtils::getDataParsoid( $to );
		if ( str_ends_with( $src, $rowSyntaxChar ) ) {
			$hasRowSyntax = true;
			$toDp->stx = 'row';
		}

		$srcLen = strlen( $src );
		$toDSR = $toDp->dsr ?? null;
		if ( $toDSR ) {
			if ( $toDSR->start ) {
				$toDSR->start -= $srcLen;
			}
			if ( $hasRowSyntax && $toDSR->openWidth ) {
				$toDSR->openWidth += 1;
			}
		}

		$fromDSR = $fromDp->dsr ?? null;
		if ( $fromDSR ) {
			if ( $fromDSR->end ) {
				$fromDSR->end -= $srcLen;
			}
			if ( $hasRowSyntax && $fromDSR->openWidth && $emptyFromContent ) {
				$fromDSR->openWidth -= 1;
			}
		}
	}

	private static function mergeCells( string $fromSrc, Element $from, Element $to ): void {
		// Update data-mw, DSR if $to is an encapsulation wrapper
		self::transferSourceBetweenCells( $fromSrc, $from, $to, false );

		$identicalCellTypes = DOMUtils::nodeName( $from ) === DOMUtils::nodeName( $to );
		[ $src, $tgt ] = $identicalCellTypes ? [ $from, $to ] : [ $to, $from ];
		// For non-identical cell types, $from is the authoritative cell but
		// $to has transclusion attributes. So, we need to migrate data-mw,
		// data-parsoid, etc. as well to the $tgt ($from in this case).
		$ignoreParsoidAttributes = $identicalCellTypes;

		foreach ( $src->attributes as $attr ) {
			if ( !$ignoreParsoidAttributes || !in_array( $attr->name, self::PARSOID_ATTRIBUTES, true ) ) {
				$tgt->setAttribute( $attr->name, $attr->value );
			}
		}

		DOMUtils::migrateChildren( $src, $tgt, $identicalCellTypes ? $tgt->firstChild : null );
		$src->parentNode->removeChild( $src );

		// Combined cells don't merge further
		$tgtDp = DOMDataUtils::getDataParsoid( $tgt );
		$tgtDp->setTempFlag( TempData::MERGED_TABLE_CELL );
		$tgtDp->setTempFlag( TempData::TABLE_CELL_WITH_NO_ATTRIBUTE_SYNTAX, false );
	}

	/**
	 * Reprocess attribute source as a WT -> HTML transform
	 * - If $cell's attributes were templated (mw:ExpandedAttrs typeof),
	 *   we would have already processed these in AttributeExpander and
	 *   stuffed it in data-mw. Just pull it out of there.
	 * - If not, extract attribute source from the $cell and process it
	 *   in a wikitext-to-fragment pipeline.
	 */
	private static function convertAttribsToContent(
		DTState $dtState, Element $cell, bool $leadingPipe, bool $trailingPipe
	): void {
		$env = $dtState->env;
		$frame = $dtState->options['frame'];

		$doc = $cell->ownerDocument;
		$cellDp = DOMDataUtils::getDataParsoid( $cell );
		$cellAttrSrc = $cellDp->getTemp()->attrSrc ?? null;

		if ( DOMUtils::matchTypeOf( $cell, "/\bmw:ExpandedAttrs\b/" ) ) {
			DOMUtils::removeTypeOf( $cell, 'mw:ExpandedAttrs' );
			$dataMw = DOMDataUtils::getDataMw( $cell );
			unset( $dataMw->attribs );
		}

		// Process attribute wikitext as HTML
		$leadingPipeChar = DOMUtils::nodeName( $cell ) === 'td' ? '|' : '!';
		$fromTpl = WTUtils::fromTemplatedContent( $cell ) ||
			$dtState->options['inTemplate'];
		if ( !preg_match( "#['[{<]#", $cellAttrSrc ) ) {
			// Optimization:
			// - SOL constructs like =-*# won't be found here
			// - If no non-sol wikitext constructs, this will just a plain string
			$str = ( $leadingPipe ? $leadingPipeChar : '' ) .
				$cellAttrSrc .
				( $cellAttrSrc && $trailingPipe ? '|' : '' );
			$children = [ $doc->createTextNode( $str ) ];
		} else {
			if ( isset( $cellDp->startTagSrc ) ) {
				$attrSrcOffset = strlen( $cellDp->startTagSrc );
			} elseif ( ( $cellDp->stx ?? '' ) === 'row' ) {
				$attrSrcOffset = 2;
			} else {
				$attrSrcOffset = 1;
			}
			$frag = PipelineUtils::processContentInPipeline(
				$env, $frame, $cellAttrSrc, [
					'sol' => false,
					'toplevel' => !$fromTpl,
					'srcOffsets' => $fromTpl ? null : new SourceRange(
						$cellDp->tsr->start + $attrSrcOffset, $cellDp->tsr->end - 1
					),
					'pipelineType' => 'wikitext-to-fragment',
					'pipelineOpts' => [ 'inTemplate' => $fromTpl, 'inlineContext' => true ]
				]
			);

			if ( $leadingPipe ) {
				$fc = $frag->firstChild;
				if ( $fc instanceof Text ) {
					$fc->textContent = $leadingPipeChar . $fc->textContent;
				} else {
					$frag->insertBefore( $doc->createTextNode( $leadingPipeChar ), $fc );
				}
			}
			if ( $trailingPipe ) {
				$lc = $frag->lastChild;
				if ( $lc instanceof Text ) {
					$lc->textContent .= '|';
				} else {
					$frag->appendChild( $doc->createTextNode( '|' ) );
				}
			}
			$children = DOMUtils::childNodes( $frag );
		}

		// Append new children
		$sentinel = $cell->firstChild;
		foreach ( $children as $c ) {
			$cell->insertBefore( $c, $sentinel );
		}

		// Remove $cell's attributes
		foreach ( iterator_to_array( $cell->attributes ) as $attr ) {
			if ( !in_array( $attr->name, self::PARSOID_ATTRIBUTES, true ) ) {
				$cell->removeAttribute( $attr->name );
			}
		}

		// Remove shadow attributes to suppress them from wt2wt output!
		unset( $cellDp->a );
		unset( $cellDp->sa );

		// Update DSR
		// T426655: DSR might not be valid on the cell, for example, if the
		// pipeline is inTemplate but we're processing extension tag content
		// which still does template expansion, but not wrapping.
		if ( Utils::isValidDSR( $cellDp->dsr ?? null, true ) ) {
			$excessDP = strlen( $cellAttrSrc ) + (int)$leadingPipe + (int)$trailingPipe;
			$cellDp->dsr->openWidth -= $excessDP;
		}

		// This has no attributes now
		$cellDp->setTempFlag( TempData::TABLE_CELL_WITH_NO_ATTRIBUTE_SYNTAX );
	}

	/**
	 * Given: $cell is not a NON_MERGEABLE_TABLE_CELL
	 * => $cell syntax is of the form: "|..." or "|..|.." (if <td>)
	 *                             or: "!..." or "!..|.." (if <th>)
	 *
	 * Examine combined $prev and $cell syntax to see how it should
	 * have actually parsed and fix up $prev & $cell appropriately.
	 *
	 * Reparse always succeeds except in one case.
	 *
	 * When cells are merged, this returns the merged cell's next sibling.
	 * This effectively skips further TableFixups processing on the merged cell
	 * and its children. This is acceptable because the only way for this cell
	 * to have td/th cells in it is via nested tables. In that case, we wouldn't
	 * have table-fixup situations because Parsoid doesn't support nested templates.
	 *
	 * @param DTState $dtState
	 * @param Element $cell
	 * @return ?Node|bool
	 */
	private static function reparseWithPreviousCell( DTState $dtState, Element $cell ) {
		// NOTE: The comments in this method always assume
		// <td> && '|', but sometimes <th> & '!' are involved.

		$env = $dtState->env;
		$frame = $dtState->options['frame'];

		$prev = $cell->previousSibling;
		'@phan-var Element $prev'; // @var Element $prev

		$prevIsTd = DOMUtils::nodeName( $prev ) === 'td';
		$prevDp = DOMDataUtils::getDataParsoid( $prev );
		$prevHasAttrs = !$prevDp->getTempFlag( TempData::TABLE_CELL_WITH_NO_ATTRIBUTE_SYNTAX );

		$cellIsTd = DOMUtils::nodeName( $cell ) === 'td';
		$cellDp = DOMDataUtils::getDataParsoid( $cell );
		$cellHasAttrs = !$cellDp->getTempFlag( TempData::TABLE_CELL_WITH_NO_ATTRIBUTE_SYNTAX );

		// Even though we have valid dsr for $prev as a condition of entering
		// here, use tsr start because dsr computation may have expanded the range
		// to include fostered content
		$prevDsr = clone $prevDp->dsr;
		$prevDsr->start = $prevDp->tsr->start;

		$prevCellSrc = $prevDsr->substr( $frame->getSource() );

		// $prevCellContent = substr( $prevCellSrc, $prevDp->dsr->openWidth );
		// The following is equivalent because td/th has zero end-tag width
		$prevCellContent = $prevDsr->innerSubstr( $frame->getSource() );

		// Parsoid currently doesn't support parsing "|<--cmt-->|" as
		// a "||" which legacy parser does. We won't support this.
		//
		// FIXME: $prev content could have a {{..}} that ended in a "|"
		// and that check is missing here. For now, we won't support this
		// use case unless necessary.
		$prevHasTrailingPipe =
			( $cellIsTd && str_ends_with( $prevCellContent, "|" ) ) ||
			( !$cellIsTd && !$prevIsTd && str_ends_with( $prevCellContent, "!" ) );

		$next = $cell->nextSibling;
		if ( $prevHasTrailingPipe ) {
			// $prev is of form "..|"
			// => no cell merging
			//    strip "|" from $prev
			//    migrate "|" to $cell
			$strippedChar = self::stripTrailingPipe( $prev );
			if ( !$strippedChar ) {
				// We saw these in T384737, it's worth keeping around these conservative
				// checks for the time being
				$env->log( "error/wt2html", "TableFixups: stripTrailingPipe failed." );
				return false;
			} else {
				self::transferSourceBetweenCells(
					// $prevHasTrailingPipe => $prevCellContent !== '' => last arg is false
					$strippedChar, $prev, $cell, false /* emptyFromContent */
				);
				return true;
			}
		} elseif ( $prevIsTd &&
			$prevDp->getTempFlag( TempData::NON_MERGEABLE_TABLE_CELL )
			&& ( $prevDp->stx ?? '' ) !== 'row'
		) {
			if ( $prevCellContent !== '' ) {
				// $prev is of form "||.." in SOL position, no attributes, some content
				// Combined wikitext is "||..|.."
				// => <td>..|..</td>
				self::convertAttribsToContent( $dtState, $cell, true, true );
				self::mergeCells( $prevCellSrc, $prev, $cell );
				return $next;
			} else {
				// $prev is of form "||" in SOL position, no attributes, no content
				// Combined wikitext is "|||.."
				// => <td></td><td..>..</td>
				//    migrate "|" to $cell
				self::transferSourceBetweenCells( '|', $prev, $cell, true /* emptyFromContent */ ); // '!'
				return true;
			}
		} elseif ( !$prevHasAttrs ) {
			// $prev has no attributes and is of form "|.." in SOL posn OR "||.." in non-SOL posn
			// => merge $prev into $cell
			//    if $cell had attributes, those become $cell's leading content with a trailing pipe
			if ( $cellIsTd && $cellHasAttrs ) {
				self::convertAttribsToContent( $dtState, $cell, false, true );
			}

			// If $cell is a <th>, we need a pipe for us to reprocess $prev's content
			// as $cell's attributes. So, <th> without attributes need special handling.
			if ( !$cellIsTd && !$cellHasAttrs ) {
				// $cell's "!" char should become content now when $prev
				// and $cell are merged below. This code is equivalent to
				// calling convertAttribsToContent( $dtState, $cell, true, false )
				$pipe = $cell->ownerDocument->createTextNode( '!' );
				$cell->insertBefore( $pipe, $cell->firstChild );
			} elseif ( $prevCellContent !== '' ) {
				// If $prev cell had content, those become $cell's attributes
				$reparseSrc = $prevCellContent . '|';

				// Reparse the attributish prefix
				if ( !$dtState->tokenizer ) {
					$dtState->tokenizer = new PegTokenizer( $env );
				}
				$attributeTokens = $dtState->tokenizer->tokenizeTableCellAttributes( $reparseSrc, false );
				if ( is_array( $attributeTokens ) ) {
					// Note that `row_syntax_table_args` (the rule used for tokenizing above)
					// returns an array consisting of [table_attributes, spaces, pipe]
					$attrs = $attributeTokens[0];
					Sanitizer::applySanitizedArgs( $env->getSiteConfig(), $cell, $attrs );

					// Remove all $prev's children
					DOMCompat::replaceChildren( $prev );
				} else {
					// FIXME: Why would this happen?
					//        For now, should we just log errors to better understand this?
					//
					// Failed to successfully reparse $reparseSrc as table cell attributes
					// We'll let the cells merge, but we have to convert cell's attributes to content as well
					if ( $cellIsTd ) {
						// The leading pipe should become content since we skipped it
						// in the call to convertAttribsToContent above.
						$pipe = $cell->ownerDocument->createTextNode( '|' );
						$cell->insertBefore( $pipe, $cell->firstChild );
					} elseif ( $cellHasAttrs ) {
						// We skipped <th> above
						self::convertAttribsToContent( $dtState, $cell, true, true );
					}
				}
			}

			// Merge cells
			self::mergeCells( $prevCellSrc, $prev, $cell );
			return $next;
		} elseif ( $prevCellContent === '' ) {
			// $prev has attributes and is of form "|..|" in SOL or "||..|" in non-SOL
			// => no cell merging,
			//    $prev's attributes are actually its contents
			//    migrate "|" to $cell
			self::convertAttribsToContent( $dtState, $prev, false, false );
			self::transferSourceBetweenCells( '|', $prev, $cell, true /* emptyFromContent */ );
			return true;
		} else {
			// $prev has attributes and is of form "|..|.." in SOL or "||..|.." in non-SOL
			// => $cell merges into $prev (its attrs & pipes become content)
			self::convertAttribsToContent( $dtState, $cell, true, true );
			self::mergeCells( $prevCellSrc, $prev, $cell );
			return $next;
		}

		// Should not get here. The throw ensures that code refactors that forget
		// to handle the missing scenario will log errors vs. silently failing.
		// @phan-suppress-next-line PhanPluginUnreachableCode
		throw new UnreachableException( 'TableFixups:reparseWithPreviousCell: Unexpected scenario!' );
	}

	/**
	 * The legacy parser naively aborts attributes on '/\[\[|-\{/'
	 * Wikilinks and language converter constructs should follow suit
	 */
	private static function shouldAbortAttr( Element $child ): bool {
		return DOMUtils::matchRel( $child, WTUtils::WIKILINK_SYNTAX_CONSTRUCTS_REGEXP ) ||
			WTUtils::isGeneratedFigure( $child );
	}

	private static function pipeStatusInContent(
		Element $node, string $testRE, bool $inTplContent, bool $noAttrReparsing = false
	): ReparseScenario {
		$about = null;
		$child = $node->firstChild;
		while ( $child ) {
			if ( $inTplContent &&
				$child instanceof Text &&
				preg_match( $testRE, $child->textContent )
			) {
				return $noAttrReparsing ? ReparseScenario::MAYBE_SPLIT_CELL : ReparseScenario::MAYBE_REPARSE_ATTRS;
			}

			if ( $child instanceof Element ) {
				if ( $about && DOMCompat::getAttribute( $child, 'about' ) !== $about ) {
					$inTplContent = false;
					$about = null;
				}

				if ( !$inTplContent && DOMUtils::hasTypeOf( $child, 'mw:Transclusion' ) ) {
					$inTplContent = true;
					$about = DOMCompat::getAttribute( $child, 'about' );
				}

				// FIXME: Extlinks can hide pipes in dom fragments, but we are not handling that
				// right now -- it is likely an edge case and it is icky to deal with it.
				// There can be other sources of dom fragments (parser functions returning HTML,)
				// that could hide pipes but it is unclear we need to support that form of
				// string gluing here. For now, we treat that as unsupported behavior unless
				// we find real uses that need to be dealt with.
				if ( !DOMUtils::hasTypeOf( $child, 'mw:DOMFragment' ) ) {
					// "|" chars in extension/language variant content don't trigger
					// table-cell parsing since they have higher precedence in tokenization
					if ( self::shouldAbortAttr( $child ) ) {
						$noAttrReparsing = true;
					}

					// A "|" char in the HTML will trigger table cell tokenization.
					// Ex: "| foobar <div> x | y </div>" will split the <div>
					// in table-cell tokenization context.
					$status = self::pipeStatusInContent(
						$child, $testRE, $inTplContent, $noAttrReparsing );
					if ( $status !== ReparseScenario::NOT_NEEDED ) {
						return $status;
					}

					// Continue with next sibling to keep looking for reparse opportunities
				}
			}

			$child = $child->nextSibling;
		}

		return ReparseScenario::NOT_NEEDED;
	}

	/**
	 * Does this table cell put next sibling in a SOL state?
	 * If the cell's content effectively ends in a newline, it creates
	 * SOL context in the source markup for the following table cell
	 */
	private static function putsNextSiblingInSOLState( Element $cell ): bool {
		return (bool)preg_match(
			"/\n(?:" . Utils::COMMENT_REGEXP_FRAGMENT . ")*\s*$/",
			DOMCompat::getInnerHTML( $cell )
		);
	}

	/**
	 * $cell is known to be <td>/<th>, and known to be a wikitext tag, not HTML tag.
	 * $prev is $cell's previous sibling.
	 *
	 * Here are the requirements:
	 * 1. $prev should not be a HTML cell
	 * 2. $prev should have valid DSR
	 * 3. $cell should come from a template
	 *    Template wrapping, which happens prior to this pass, may have combined
	 *    various regions. The important indicator of whether we want to try
	 *    to combine is if the $cell was the first node of a template.
	 * 4. $cell should not be an already merged cell (we can revisit this if necessary)
	 *    OR we should not have attempted and failed a merge.
	 * 5. $cell should not be marked unmergeable (td-td, th-th, th-td scenarios)
	 *    OR we are in a td-th scenario (even if $prev, a $td, is marked unmergable)
	 * 6. $prev & $cell shouldn't be on different syntactic lines
	 */
	private static function getReparseType( Element $cell, DTState $dtState ): ReparseScenario {
		$cellIsTd = DOMUtils::nodeName( $cell ) === 'td';
		$dp = DOMDataUtils::getDataParsoid( $cell );
		$prev = $cell->previousSibling;
		$prevDp = $prev instanceof Element ? DOMDataUtils::getDataParsoid( $prev ) : null;
		if (
			$prevDp !== null &&
			// Condition 3
			$dp->getTempFlag( TempData::AT_SRC_START ) &&
			// Condition 4
			!$dp->getTempFlag( TempData::MERGED_TABLE_CELL ) &&
			!$dp->getTempFlag( TempData::FAILED_REPARSE ) &&
			// Conditions 1 & 2 (moved below the above cheaper checks)
			!WTUtils::hasLiteralHTMLMarker( $prevDp ) &&
			Utils::isValidDSR( $prevDp->dsr ?? null, true ) &&
			// Condition 5
			(
				!$dp->getTempFlag( TempData::NON_MERGEABLE_TABLE_CELL ) ||
				( DOMUtils::nodeName( $prev ) === 'td' && !$cellIsTd /* th */ )
			) &&
			// Condition 6
			!self::putsNextSiblingInSOLState( $prev )
		) {
			return ReparseScenario::MAYBE_COMBINE_WITH_PREV_CELL;
		}

		// FIXME: We're traversing with the outermost encapsulation, but encapsulations
		// can be nested (ie. template in extension content) so the check is insufficient.
		$inTplContent = $dtState->tplInfo !== null &&
			DOMUtils::hasTypeOf( $dtState->tplInfo->first, 'mw:Transclusion' );

		$testRE = $cellIsTd ? '/[|]/' : '/[!|]/';
		$noAttrReparsing = !$dp->getTempFlag( TempData::TABLE_CELL_WITH_NO_ATTRIBUTE_SYNTAX ) ||
			// In TokenizerUtils::buildTableTokens(), we have a special case to add the
			// no attribute syntax flag to || found in SOL position, since, coming from a
			// template, we don't have the context of whether the cell is truly at SOL
			// or if this should be interpreted as row syntax
			( $dp->getTempFlag( TempData::NON_MERGEABLE_TABLE_CELL ) &&
				// Alternatively, we can check for SOL
				// ( $cell->previousSibling instanceof Text &&
				// 	preg_match( '/\n/', $cell->previousSibling->nodeValue ?? '' ) ) );
				( $dp->stx ?? '' ) !== 'row' );
		return self::pipeStatusInContent( $cell, $testRE, $inTplContent, $noAttrReparsing );
	}

	/**
	 * In a wikitext-syntax-table-parsing context, the meaning of
	 * "|", "||", "!", "!!" is context-sensitive.  Additionally, the
	 * complete syntactical construct for a table cell (including leading
	 * pipes, attributes, and content-separating pipe char) might straddle
	 * a template boundary - with some content coming from the top-level and
	 * some from a template.
	 *
	 * This impacts parsing of tables when some cells are templated since
	 * Parsoid parses template content independent of top-level content
	 * (without any preceding context). This means that Parsoid's table-cell
	 * parsing in templated contexts might be incorrect.
	 *
	 * To deal with this, Parsoid implements this table-fixups pass that
	 * has to deal with cell-merging and cell-reparsing scenarios.
	 *
	 * HTML-syntax cells and non-templated cells without any templated content
	 * are not subject to this transformation and can be skipped right away.
	 *
	 * FIXME: This pass can benefit from a customized procsssor rather than
	 * piggyback on top of DOMTraverser since the DOM can be significantly
	 * mutated in these handlers.
	 *
	 * @param Element $tableOrCell If a cell, $cell is known to be <td>/<th>
	 * @param DTState $dtState
	 * @return mixed
	 */
	public static function handleTableCellTemplates( Element $tableOrCell, DTState $dtState ) {
		$env = $dtState->env;

		$cellName = $nodeName = DOMUtils::nodeName( $tableOrCell );
		$isTemplatedCell = $isTemplatedNode = DOMUtils::hasTypeOf( $tableOrCell, 'mw:Transclusion' );
		if ( $nodeName === 'table' ) {
			// FIXME: Env::HAS_ENCAPSULATED_TEMPLATES is added late
			// // If the page has no templates, skip the entire table
			// if ( !$env->getPagePerfFlag( Env::HAS_ENCAPSULATED_TEMPLATES ) ) {
			// 	$env->trace( "tablefixups", "Skipping table on a page with no templates." );
			// 	return $tableOrCell->nextSibling;
			// }

			// If the table is templated and is from a well-balanced template, individual cells
			// had been expanded in the preprocessor and there is no need to examine individual
			// cells for reparsing. Skip the entire table.
			if ( $isTemplatedNode && DOMDataUtils::getDataMw( $tableOrCell )->fromWellBalancedTemplate() ) {
				$env->trace( "tablefixups", "Skipping table produced by a well-balanced template" );
				return $tableOrCell->nextSibling;
			}
			return true;
		}

		$cell = $tableOrCell;
		if ( WTUtils::isLiteralHTMLNode( $cell ) ) {
			return true;
		}

		$cellDp = DOMDataUtils::getDataParsoid( $cell );
		if ( isset( $cellDp->getTemp()->cellAttrTerminatorSeen ) ) {
			self::convertAttribsToContent( $dtState, $cell, false, true );
			unset( $cellDp->getTemp()->cellAttrTerminatorSeen );
			// Reprocess $cell in case this round makes it suitable
			// for additional processing.
			return $cell;
		}

		$reparseType = self::getReparseType( $cell, $dtState );
		$env->trace( "tablefixups", static fn () => "RPT: " . $reparseType->value . "; for ", $cell );

		// Deal with <th> special case where "!! foo" is parsed as <th>! foo</th>
		// but should have been parsed as <th>foo</th>.
		if ( $cellName === 'th' && $isTemplatedCell &&
			// Nothing to do here if it is going to be merged with previous cell
			$reparseType !== ReparseScenario::MAYBE_COMBINE_WITH_PREV_CELL &&
			// The ! wouldn't be the first content char if attrs were present
			$cellDp->getTempFlag( TempData::TABLE_CELL_WITH_NO_ATTRIBUTE_SYNTAX ) &&
			// Previous cell shouldn't put $cell in SOL context
			(
				$cell->previousSibling instanceof Element &&
				!self::putsNextSiblingInSOLState( $cell->previousSibling )
			)
		) {
			$fc = DiffDOMUtils::firstNonSepChild( $cell );
			if ( $fc instanceof Text ) {
				$leadingText = $fc->nodeValue;
				if ( str_starts_with( $leadingText, "!" ) ) {
					$fc->nodeValue = substr( $leadingText, 1 );
					$cellDp->stx = 'row';
					$cellDp->setTempFlag( TempData::NON_MERGEABLE_TABLE_CELL );
				}
			}
		}

		if ( $reparseType === ReparseScenario::NOT_NEEDED ) {
			return true;
		}

		if ( $reparseType === ReparseScenario::MAYBE_COMBINE_WITH_PREV_CELL ) {
			$res = self::reparseWithPreviousCell( $dtState, $cell );
			if ( $res !== false ) { // common case
				return $res;
			} else {
				// Clear property and retry $cell for other reparses
				// The DOMTraverser will resume the handler on the
				// returned $cell.
				$cellDp->setTempFlag( TempData::FAILED_REPARSE );
				return $cell;
			}
		}

		// If the cell didn't have attrs, extract and reparse templated attrs
		if (
			$reparseType === ReparseScenario::MAYBE_REPARSE_ATTRS &&
			$cellDp->getTempFlag( TempData::TABLE_CELL_WITH_NO_ATTRIBUTE_SYNTAX )
		) {
			$templateWrapper = $isTemplatedCell ? $cell : null;
			self::reparseTemplatedAttributes( $dtState, $cell, $templateWrapper );
		}

		// Now, examine the <td> to see if it hides additional <td>s
		// and split it up if required.
		//
		// DOMTraverser will process the new cell and invoke
		// handleTableCellTemplates on it which ensures that
		// if any additional attribute fixup or splits are required,
		// they will get done.
		$origCell = $cell;
		$newCell = null;
		$newCellInsertPosn = $cell->nextSibling;
		$ownerDoc = $cell->ownerDocument;
		$tplStart = null;
		$tplAbout = null;
		$transclusions = [];
		$needsTplInfoHoisted = false;
		$isTd = $cellName === 'td';
		$child = $cell->firstChild;
		while ( $child ) {
			$next = $child->nextSibling;

			if ( $newCell ) {
				$newCell->appendChild( $child );
				$cell = $newCell;
			}

			if ( DOMUtils::hasTypeOf( $child, 'mw:Transclusion' ) ) {
				'@phan-var Element $child'; // @var Element $child
				$tplStart = $child;
				$transclusions[] = $child;
				$tplAbout = DOMCompat::getAttribute( $child, 'about' );
			} elseif ( !$child instanceof Element || DOMCompat::getAttribute( $child, 'about' ) !== $tplAbout ) {
				$tplStart = null;
				$tplAbout = null;
			}

			if ( $child instanceof Text || ( $tplStart !== null && self::isSimpleTemplatedSpan( $child ) ) ) {
				// FIXME: This skips over scenarios like <div>foo||bar</div>.
				$hasSpanWrapper = !( $child instanceof Text );
				$match1 = $match2 = null;

				// Find the first match of ||
				preg_match( '/^((?:[^|]*(?:\|[^|])?)*)\|\|(.*)$/sD', $child->textContent, $match1 );
				if ( $isTd ) {
					$match = $match1;
				} else {
					// Find the first match !!
					preg_match( '/^((?:[^!]*(?:\![^!])?)*)\!\!(.*)$/sD', $child->textContent, $match2 );

					// Pick the shortest match
					if ( $match1 && $match2 ) {
						$match = strlen( $match1[1] ?? '' ) < strlen( $match2[1] ?? '' )
							? $match1
							: $match2;
					} else {
						$match = $match1 ?: $match2;
					}
				}

				if ( $match ) {
					// Adjust $child's content & create $newCell
					$child->textContent = $match[1] ?? '';

					$newCell = $ownerDoc->createElement( DOMUtils::nodeName( $cell ) );
					$newCell->appendChild( $ownerDoc->createTextNode( $match[2] ?? '' ) );

					$newCellDp = new DataParsoid;
					// This new cell has 'row' stx (would be set if the tokenizer had parsed it)
					$newCellDp->stx = 'row';
					$newCellDp->setTempFlag( TempData::TABLE_CELL_WITH_NO_ATTRIBUTE_SYNTAX );
					// It is important to set this so that when $newCell is processed by this pass,
					// it won't accidentally recombine again with the previous cell!
					$newCellDp->setTempFlag( TempData::NON_MERGEABLE_TABLE_CELL );
					DOMDataUtils::setDataParsoid( $newCell, $newCellDp );

					$origCell->parentNode->insertBefore( $newCell, $newCellInsertPosn );

					if ( $hasSpanWrapper ) {
						// $hasSpanWrapper above ensures $child is a span.
						'@phan-var Element $child'; // @var Element $child
						$about = DOMCompat::getAttribute( $child, 'about' );
						$needsTplInfoHoisted = true;
					} else {
						// Refetch the about attribute since 'reparseTemplatedAttributes'
						// might have added one to it.
						$about = DOMCompat::getAttribute( $origCell, 'about' );
					}

					// about may not be present if the cell was inside
					// wrapped template content rather than being part
					// of the outermost wrapper.
					if ( $about !== null ) {
						$newCell->setAttribute( 'about', $about );
						// This update is necessary to prevent DOMTraverser
						// from clearing dtState->tplInfo prematurely.
						if ( $dtState->tplInfo?->last === $cell ) {
							$dtState->tplInfo->last = $newCell;
						}
					}
				}
			}

			$child = $next;
		}

		// Fix up transclusion wrapping (but only if we created new cells)
		if ( $needsTplInfoHoisted ) {
			self::hoistTransclusionInfo( $dtState, $transclusions, $origCell );
			$dtState->tplInfo->last = $newCell;
		}

		return true;
	}
}
