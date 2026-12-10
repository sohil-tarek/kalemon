<?php

namespace App\Support;

use DOMAttr;
use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Strict SVG cleaning for school badge images (served publicly and shown to children).
 *
 * Removed: scripts, event handlers (on*), <style>, links that leave the file (href, url(...) that
 * are not "#id"), comments and processing instructions. Refused (null): DOCTYPE / entities, an
 * element outside the whitelist (foreignObject, iframe, image, …), or anything that does not parse.
 */
class SvgSanitizer
{
    private const ELEMENTS = [
        'svg', 'g', 'defs', 'title', 'desc', 'symbol', 'use', 'path', 'rect', 'circle', 'ellipse', 'line',
        'polyline', 'polygon', 'text', 'tspan', 'textpath', 'lineargradient', 'radialgradient', 'stop',
        'clippath', 'mask', 'pattern', 'filter', 'fegaussianblur', 'feoffset', 'feblend', 'fecolormatrix',
        'feflood', 'fecomposite', 'femerge', 'femergenode', 'fedropshadow',
    ];

    private const DROP = ['script', 'style', 'metadata'];

    private const ATTRIBUTES = [
        'id', 'class', 'x', 'y', 'x1', 'x2', 'y1', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'd', 'points', 'width', 'height',
        'viewbox', 'preserveaspectratio', 'transform', 'fill', 'fill-opacity', 'fill-rule', 'clip-rule', 'stroke',
        'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit', 'stroke-dasharray', 'stroke-dashoffset',
        'stroke-opacity', 'opacity', 'offset', 'stop-color', 'stop-opacity', 'gradientunits', 'gradienttransform',
        'spreadmethod', 'fx', 'fy', 'clip-path', 'mask', 'filter', 'font-family', 'font-size', 'font-weight', 'font-style',
        'text-anchor', 'dominant-baseline', 'letter-spacing', 'direction', 'dx', 'dy', 'style', 'href', 'xlink:href',
        'xmlns', 'xmlns:xlink', 'version', 'patternunits', 'patterncontentunits', 'maskunits', 'clippathunits',
        'stddeviation', 'in', 'in2', 'result', 'mode', 'values', 'type', 'flood-color', 'flood-opacity', 'operator',
        'visibility', 'display', 'overflow', 'vector-effect', 'paint-order', 'xml:space',
    ];

    public static function clean(string $svg): ?string
    {
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $svg) === 1) {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        $dom = new DOMDocument;
        $loaded = $dom->loadXML($svg, LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $dom->documentElement;
        if (! $loaded || $root === null || strtolower($root->localName) !== 'svg') {
            return null;
        }

        return self::walk($root) ? $dom->saveXML($root) : null;
    }

    private static function walk(DOMElement $element): bool
    {
        $name = strtolower($element->localName);
        if (! in_array($name, self::ELEMENTS, true)) {
            return false;
        }

        /** @var list<DOMAttr> $attributes */
        $attributes = iterator_to_array($element->attributes ?? []);
        foreach ($attributes as $attribute) {
            $attr = strtolower($attribute->nodeName);
            $value = trim($attribute->value);
            $unsafe = ! in_array($attr, self::ATTRIBUTES, true)
                || (in_array($attr, ['href', 'xlink:href'], true) && ! str_starts_with($value, '#'))
                || preg_match('/javascript:|expression\s*\(|url\s*\(\s*["\']?(?!#)|@import/i', $value) === 1;
            if ($unsafe) {
                $element->removeAttributeNode($attribute);
            }
        }

        /** @var list<DOMNode> $children */
        $children = iterator_to_array($element->childNodes);
        foreach ($children as $child) {
            if ($child instanceof DOMElement) {
                if (in_array(strtolower($child->localName), self::DROP, true)) {
                    $element->removeChild($child);

                    continue;
                }
                if (! self::walk($child)) {
                    return false;
                }
            } elseif (in_array($child->nodeType, [XML_COMMENT_NODE, XML_PI_NODE, XML_CDATA_SECTION_NODE], true)) {
                $element->removeChild($child);
            }
        }

        return true;
    }
}
