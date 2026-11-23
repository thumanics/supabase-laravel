<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\S3;

use Illuminate\Http\Response;
use SimpleXMLElement;

/**
 * The XML of the S3 protocol: documents written with every value escaped,
 * request bodies parsed without DOCTYPE, entity or network access.
 */
final class Xml
{
    public const NAMESPACE = 'http://s3.amazonaws.com/doc/2006-03-01/';

    /**
     * @param  array<int|string, mixed>  $content  name => scalar | nested array; a list repeats its parent name
     */
    public static function document(string $root, array $content, bool $namespaced = true): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<'.$root.($namespaced ? ' xmlns="'.self::NAMESPACE.'"' : '').'>'.self::nodes($content).'</'.$root.'>';
    }

    /**
     * @param  array<int|string, mixed>  $content
     * @param  array<string, string>  $headers
     */
    public static function response(string $root, array $content, int $status = 200, array $headers = []): Response
    {
        return new Response(self::document($root, $content), $status, ['Content-Type' => 'application/xml'] + $headers);
    }

    public static function error(S3Exception $exception, string $resource, string $requestId): Response
    {
        $body = self::document('Error', [
            'Code' => $exception->s3Code,
            'Message' => $exception->getMessage(),
            'Resource' => $resource,
            'RequestId' => $requestId,
        ], false);

        return new Response($body, $exception->status, ['Content-Type' => 'application/xml', 'x-amz-request-id' => $requestId]);
    }

    /**
     * @throws S3Exception MalformedXML
     */
    public static function parse(string $body): SimpleXMLElement
    {
        if ($body === '' || stripos($body, '<!DOCTYPE') !== false || stripos($body, '<!ENTITY') !== false) {
            throw S3Exception::malformedXml();
        }

        $previous = libxml_use_internal_errors(true);

        try {
            $xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if (! $xml instanceof SimpleXMLElement) {
            throw S3Exception::malformedXml();
        }

        // The filter above only sees a DTD written in an ASCII compatible
        // encoding (not UTF-16). Asked to the parser, before any text of the
        // tree is read: a document that carries a DTD, hence entities to
        // expand, is refused whatever its encoding.
        if (dom_import_simplexml($xml)->ownerDocument?->doctype !== null) {
            throw S3Exception::malformedXml();
        }

        return $xml;
    }

    /**
     * Children of a parsed element by local name, whatever the namespace.
     *
     * @return list<SimpleXMLElement>
     */
    public static function children(SimpleXMLElement $element, string $name): array
    {
        $found = [];
        $children = in_array(self::NAMESPACE, $element->getNamespaces(), true) ? $element->children(self::NAMESPACE) : $element->children();

        foreach ($children ?? [] as $child) {
            if ($child->getName() === $name) {
                $found[] = $child;
            }
        }

        return $found;
    }

    public static function text(SimpleXMLElement $element, string $name): ?string
    {
        $children = self::children($element, $name);

        return $children === [] ? null : (string) $children[0];
    }

    /**
     * @param  array<int|string, mixed>  $content
     */
    private static function nodes(array $content): string
    {
        $xml = '';

        foreach ($content as $name => $value) {
            if ($value === null) {
                continue;
            }

            if (is_array($value) && array_is_list($value)) {
                foreach ($value as $item) {
                    $xml .= self::node((string) $name, $item);
                }

                continue;
            }

            $xml .= self::node((string) $name, $value);
        }

        return $xml;
    }

    private static function node(string $name, mixed $value): string
    {
        if (is_array($value)) {
            return "<{$name}>".self::nodes($value)."</{$name}>";
        }

        if (is_bool($value)) {
            $value = $value ? 'true' : 'false';
        }

        return "<{$name}>".htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8')."</{$name}>";
    }
}
