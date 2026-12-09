<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security;

/** Loads Magento XML config without network access or entity expansion. */
final class Xml
{
    public static function load(?string $content): ?\DOMDocument
    {
        if ($content === null || trim($content) === '') {
            return null;
        }
        $previous = libxml_use_internal_errors(true);
        $doc = new \DOMDocument();
        $ok = $doc->loadXML($content, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $ok ? $doc : null;
    }

    /**
     * Child elements with a given tag name (direct children only).
     *
     * @return list<\DOMElement>
     */
    public static function children(\DOMNode $parent, string $name): array
    {
        $out = [];
        foreach ($parent->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->localName === $name) {
                $out[] = $child;
            }
        }

        return $out;
    }

    /**
     * Every element with a tag name anywhere under a node.
     *
     * @return list<\DOMElement>
     */
    public static function all(\DOMDocument|\DOMElement $node, string $name): array
    {
        $out = [];
        foreach ($node->getElementsByTagName($name) as $element) {
            $out[] = $element;
        }

        return $out;
    }

    public static function attr(\DOMElement $element, string $name): ?string
    {
        if (!$element->hasAttribute($name)) {
            return null;
        }
        $value = trim($element->getAttribute($name));

        return $value === '' ? null : $value;
    }

    /** Normalises a class name from config: no leading backslash, single backslashes. */
    public static function className(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }
        $name = ltrim(str_replace('\\\\', '\\', trim($name)), '\\');

        return $name === '' ? null : $name;
    }
}
