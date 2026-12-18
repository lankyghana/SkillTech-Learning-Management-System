<?php

namespace App\Support;

use DOMDocument;
use DOMNode;

/**
 * Course descriptions are written in a rich-text editor and stored as a small subset of HTML:
 * headings, paragraphs, line breaks, bold, italics and lists. This is the one place that decides
 * what is allowed, and it is applied whenever a description is saved (see Course::setDescriptionAttribute).
 *
 * It rebuilds the markup from an allow-list instead of removing bad parts from what was sent.
 * Every tag written out is one of ours and carries no attributes, so an event handler, a style,
 * a javascript: link or an image cannot get through whatever the input looks like.
 *
 * Text with no tags in it is plain text from before the editor existed. It is left exactly as
 * written; the pages escape it when they show it.
 */
class RichText
{
    /** Tags that are kept as they are. */
    private const KEEP = ['h2', 'h3', 'p', 'ul', 'ol', 'li', 'strong', 'em'];

    /** Tags that become one we keep. */
    private const RENAME = ['h1' => 'h2', 'h4' => 'h3', 'h5' => 'h3', 'h6' => 'h3', 'b' => 'strong', 'i' => 'em', 'div' => 'p'];

    /** Tags removed together with everything inside them. Any other unknown tag keeps its text. */
    private const DROP_WITH_CONTENT = ['script', 'style', 'iframe', 'object', 'embed', 'noscript', 'template', 'textarea', 'title', 'head', 'svg', 'math', 'form', 'select', 'button', 'frameset', 'applet'];

    /** Nesting deeper than this is flattened to its text. */
    private const MAX_DEPTH = 12;

    public static function sanitize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        // Tag-like text starts with "<" and a letter, "/", "!" or "?". Anything else is plain text.
        if (! preg_match('/<[a-z\/!?]/i', $value)) {
            return $value;
        }

        if (! class_exists(DOMDocument::class)) {
            // Without the DOM extension nothing can be kept safely, so keep only the text.
            return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument('1.0', 'UTF-8');
            // The XML line makes libxml read the input as UTF-8. NONET keeps it from fetching anything.
            $document->loadHTML('<?xml encoding="utf-8"?><body>' . $value . '</body>', LIBXML_NONET | LIBXML_COMPACT);
            $body = $document->getElementsByTagName('body')->item(0);

            return $body === null ? '' : self::children($body, 0);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** Visible text of a description, markup removed. Used to tell an empty editor from a real description. */
    public static function plainText(?string $value): string
    {
        $clean = (string) self::sanitize($value);
        $withBreaks = preg_replace('#</(p|h2|h3|li)>|<br\s*/?>#i', ' ', $clean) ?? $clean;
        $text = html_entity_decode(strip_tags($withBreaks), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    public static function isBlank(?string $value): bool
    {
        return self::plainText($value) === '';
    }

    private static function children(DOMNode $parent, int $depth): string
    {
        $out = '';
        foreach ($parent->childNodes as $node) {
            $out .= self::node($node, $depth);
        }

        return $out;
    }

    private static function node(DOMNode $node, int $depth): string
    {
        if ($node->nodeType === XML_TEXT_NODE || $node->nodeType === XML_CDATA_SECTION_NODE) {
            return htmlspecialchars($node->nodeValue ?? '', ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        // Comments, processing instructions and anything else that is not text or a tag.
        if ($node->nodeType !== XML_ELEMENT_NODE) {
            return '';
        }

        $name = strtolower($node->nodeName);

        if (in_array($name, self::DROP_WITH_CONTENT, true)) {
            return '';
        }

        if ($name === 'br') {
            return '<br>';
        }

        $name = self::RENAME[$name] ?? $name;
        $inner = self::children($node, $depth + 1);

        if (! in_array($name, self::KEEP, true) || $depth >= self::MAX_DEPTH) {
            // Unknown or too deep: the tag goes, its text stays. Past the depth limit the text is flattened too.
            return $depth >= self::MAX_DEPTH ? htmlspecialchars($node->textContent ?? '', ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8') : $inner;
        }

        return "<{$name}>{$inner}</{$name}>";
    }
}
