<?php

declare(strict_types=1);

namespace App\Services\Mail;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * The plain-text alternative of an e-mail, made from the sanitized HTML of the
 * body: paragraphs, "- " bullets, links as "label (url)".
 */
final class HtmlToText
{
    public function convert(string $html): string
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><html><body><div id="mail-root">'.$html.'</div></body></html>', LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $dom->getElementById('mail-root');
        if (! $root instanceof DOMElement) {
            return '';
        }

        $text = $this->node($root, 0);
        $text = (string) preg_replace('/[ \t]+\n/', "\n", $text);
        $text = (string) preg_replace("/\n{3,}/", "\n\n", $text);

        return trim($text);
    }

    private function node(DOMNode $node, int $depth): string
    {
        $out = '';
        $ordered = 0;

        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE) {
                $out .= (string) preg_replace('/\s+/u', ' ', $child->textContent);

                continue;
            }
            if (! $child instanceof DOMElement) {
                continue;
            }

            $inner = $this->node($child, $depth + 1);

            $out .= match (strtolower($child->tagName)) {
                'br' => "\n",
                'hr' => "\n\n---\n\n",
                'p', 'h1', 'h2', 'h3', 'h4', 'blockquote', 'pre' => "\n\n".trim($inner)."\n\n",
                'ul', 'ol' => "\n".$inner."\n",
                'li' => $this->item($child, $inner, ++$ordered),
                'a' => $this->link($child, $inner),
                default => $inner,
            };
        }

        return $out;
    }

    private function item(DOMElement $li, string $inner, int $position): string
    {
        $ordered = $li->parentNode instanceof DOMElement && strtolower($li->parentNode->tagName) === 'ol';

        return "\n".($ordered ? $position.'. ' : '- ').trim($inner);
    }

    private function link(DOMElement $a, string $inner): string
    {
        $href = $a->getAttribute('href');
        $label = trim($inner);

        if ($href === '' || $label === $href || $href === 'mailto:'.$label) {
            return $inner;
        }

        return $label.' ('.$href.')';
    }
}
