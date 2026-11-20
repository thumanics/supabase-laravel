<?php

declare(strict_types=1);

namespace App\Services\Mail;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Allowlist sanitizer of the e-mail body (the output of the Markdown
 * conversion): only the tags below survive, an element that is not listed is
 * replaced by its text (a script, a style, an iframe... are dropped with their
 * content), no attribute but `href` / `title` of a link and `start` of an
 * ordered list, no `on*`, and a link must be http, https or mailto.
 */
final class HtmlSanitizer
{
    private const ALLOWED = ['p', 'br', 'strong', 'em', 'b', 'i', 'a', 'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'blockquote', 'hr', 'code', 'pre'];

    private const DROPPED = ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'form', 'textarea', 'select', 'template', 'noscript', 'head', 'title', 'meta', 'link', 'base', 'button', 'input', 'applet', 'frame', 'frameset'];

    public function clean(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><html><body><div id="mail-root">'.$html.'</div></body></html>', LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $dom->getElementById('mail-root');
        if (! $root instanceof DOMElement) {
            return '';
        }

        $this->walk($root);

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $dom->saveHTML($child);
        }

        return trim($out);
    }

    public static function safeHref(string $href): ?string
    {
        $href = trim($href);
        $probe = (string) preg_replace('/[\x00-\x20\x7f]+/', '', html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        if (preg_match('#^(https?://[^\s]+|mailto:[^\s]+)$#i', $probe) !== 1) {
            return null;
        }

        return $probe;
    }

    private function walk(DOMNode $node): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if (! $child instanceof DOMElement) {
                if ($child->nodeType !== XML_TEXT_NODE) {
                    $node->removeChild($child);
                }

                continue;
            }

            $tag = strtolower($child->tagName);

            if (in_array($tag, self::DROPPED, true)) {
                $node->removeChild($child);

                continue;
            }

            $this->walk($child);

            if (! in_array($tag, self::ALLOWED, true)) {
                while ($child->firstChild !== null) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);

                continue;
            }

            $this->attributes($child, $tag);

            if ($tag === 'a' && ! $child->hasAttribute('href')) {
                while ($child->firstChild !== null) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);
            }
        }
    }

    private function attributes(DOMElement $element, string $tag): void
    {
        $keep = match ($tag) {
            'a' => ['href', 'title'],
            'ol' => ['start'],
            default => [],
        };

        foreach (iterator_to_array($element->attributes) as $attribute) {
            if (! in_array(strtolower($attribute->name), $keep, true)) {
                $element->removeAttribute($attribute->name);
            }
        }

        if ($tag === 'a' && $element->hasAttribute('href')) {
            $href = self::safeHref($element->getAttribute('href'));
            if ($href === null) {
                $element->removeAttribute('href');
            } else {
                $element->setAttribute('href', $href);
                $element->setAttribute('rel', 'noopener noreferrer');
            }
        }

        if ($tag === 'ol' && $element->hasAttribute('start') && preg_match('/^\d{1,4}$/', $element->getAttribute('start')) !== 1) {
            $element->removeAttribute('start');
        }
    }
}
