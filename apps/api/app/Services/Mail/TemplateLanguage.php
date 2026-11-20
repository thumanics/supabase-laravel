<?php

declare(strict_types=1);

namespace App\Services\Mail;

use League\CommonMark\CommonMarkConverter;

/**
 * The small template language of the e-mail templates. Nothing is ever
 * evaluated as Blade or PHP.
 *
 *   {{ user.name }}            a declared variable, HTML-escaped
 *   {{{ action_url }}}         a declared variable of type `url`, kept as is
 *                              (validated http(s)); only for links
 *   {% if code %}...{% else %}...{% endif %}   a variable that is not empty
 *   {% button action_url "Label {{ site.name }}" %}   the shared button
 *   {% code code %}            the shared highlighted block (a code, a password)
 *
 * The body is limited Markdown (CommonMark: paragraphs, headings, bold,
 * italic, links, lists, quotes). Variables are substituted AFTER the Markdown
 * conversion, so a value can never add formatting or a link; the result then
 * goes through HtmlSanitizer. The subject and the preheader are plain text
 * (only `{{ }}` and `{% if %}`).
 *
 * @phpstan-type Variables array<string, array{type: string, sample: string}>
 * @phpstan-type Node array{t: string, v?: string, label?: string, then?: list<array<string, mixed>>, else?: list<array<string, mixed>>}
 */
final class TemplateLanguage
{
    private const NAME = '[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)*';

    private const TOKEN = '/\{\{\{\s*(?<raw>'.self::NAME.')\s*\}\}\}|\{\{\s*(?<var>'.self::NAME.')\s*\}\}|\{%\s*(?<tag>.*?)\s*%\}/s';

    /**
     * @param  Variables  $variables
     * @return list<string> the problems (empty when the source is valid)
     */
    public function check(string $source, array $variables, bool $plain = false): array
    {
        $errors = [];
        $this->parse($source, $variables, $plain, $errors);

        return array_values(array_unique($errors));
    }

    /**
     * Plain text (subject, preheader): the values are inserted as they are,
     * on one line.
     *
     * @param  Variables  $variables
     * @param  array<string, string>  $data
     */
    public function renderPlain(string $source, array $variables, array $data): string
    {
        $errors = [];
        $nodes = $this->parse($source, $variables, true, $errors);
        $this->fail($errors);

        return trim((string) preg_replace('/\s+/u', ' ', $this->plainNodes($nodes, $data)));
    }

    /**
     * The body as safe HTML, buttons and code blocks drawn with `$accent`.
     *
     * @param  Variables  $variables
     * @param  array<string, string>  $data
     * @return array{html: string, text_html: string}
     */
    public function renderBody(string $source, array $variables, array $data, string $accent): array
    {
        $errors = [];
        $nodes = $this->parse($source, $variables, false, $errors);
        $this->fail($errors);

        $nonce = 'zq'.bin2hex(random_bytes(4));
        $slots = [];
        $markdown = $this->markdownNodes($nodes, $data, $variables, $nonce, $slots);

        $html = (new CommonMarkConverter([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 20,
        ]))->convert($markdown)->getContent();

        $substitutions = [];
        $blocks = [];
        foreach ($slots as $token => $slot) {
            if ($slot['kind'] === 'text' || $slot['kind'] === 'url') {
                $substitutions[$token] = htmlspecialchars($slot['value'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            } else {
                $blocks[$token] = $slot;
            }
        }

        $html = strtr($html, $substitutions);
        $safe = (new HtmlSanitizer)->clean($html);

        return [
            'html' => $this->blocks($safe, $blocks, $accent, false),
            'text_html' => $this->blocks($safe, $blocks, $accent, true),
        ];
    }

    /**
     * @param  Variables  $variables
     * @param  list<string>  $errors
     * @return list<array<string, mixed>>
     */
    private function parse(string $source, array $variables, bool $plain, array &$errors): array
    {
        $tokens = [];
        $cursor = 0;
        $found = preg_match_all(self::TOKEN, $source, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        foreach ($found ? $matches : [] as $match) {
            [$whole, $offset] = $match[0];
            $this->text(substr($source, $cursor, $offset - $cursor), $tokens, $errors);
            $cursor = $offset + strlen($whole);

            if (($match['raw'][0] ?? '') !== '') {
                $tokens[] = ['k' => 'raw', 'v' => $match['raw'][0]];
            } elseif (($match['var'][0] ?? '') !== '') {
                $tokens[] = ['k' => 'var', 'v' => $match['var'][0]];
            } else {
                $tokens[] = ['k' => 'tag', 'v' => $match['tag'][0]];
            }
        }
        $this->text(substr($source, $cursor), $tokens, $errors);

        $index = 0;
        $nodes = $this->build($tokens, $index, $variables, $plain, $errors, false);

        return $nodes;
    }

    /**
     * @param  list<array{k: string, v: string}>  $tokens
     * @param  list<string>  $errors
     */
    private function text(string $text, array &$tokens, array &$errors): void
    {
        if (str_contains($text, '{{') || str_contains($text, '{%') || str_contains($text, '}}') || str_contains($text, '%}')) {
            $errors[] = 'Invalid or unclosed tag near "'.mb_substr(trim($text), 0, 40).'".';
        }
        if ($text !== '') {
            $tokens[] = ['k' => 'text', 'v' => $text];
        }
    }

    /**
     * @param  list<array{k: string, v: string}>  $tokens
     * @param  Variables  $variables
     * @param  list<string>  $errors
     * @return list<array<string, mixed>>
     */
    private function build(array $tokens, int &$i, array $variables, bool $plain, array &$errors, bool $inside, ?string &$end = null): array
    {
        $nodes = [];
        $end = null;

        while ($i < count($tokens)) {
            $token = $tokens[$i];
            $i++;

            if ($token['k'] === 'text') {
                $nodes[] = ['t' => 'text', 'v' => $token['v']];
            } elseif ($token['k'] === 'raw') {
                $name = $token['v'];
                if ($plain) {
                    $errors[] = 'The raw tag {{{ '.$name.' }}} is not allowed in a subject or a preheader.';
                } elseif (! isset($variables[$name])) {
                    $errors[] = 'Unknown variable "'.$name.'".';
                } elseif ($variables[$name]['type'] !== 'url') {
                    $errors[] = 'The variable "'.$name.'" is not a URL: use {{ '.$name.' }}.';
                }
                $nodes[] = ['t' => 'raw', 'v' => $name];
            } elseif ($token['k'] === 'var') {
                if (! isset($variables[$token['v']])) {
                    $errors[] = 'Unknown variable "'.$token['v'].'".';
                }
                $nodes[] = ['t' => 'var', 'v' => $token['v']];
            } else {
                $tag = $token['v'];

                if (preg_match('/^if\s+('.self::NAME.')$/', $tag, $m)) {
                    if (! isset($variables[$m[1]])) {
                        $errors[] = 'Unknown variable "'.$m[1].'".';
                    }
                    $then = $this->build($tokens, $i, $variables, $plain, $errors, true, $stop);
                    $else = [];
                    if ($stop === 'else') {
                        $else = $this->build($tokens, $i, $variables, $plain, $errors, true, $stop);
                    }
                    if ($stop !== 'endif') {
                        $errors[] = '{% if %} without {% endif %}.';
                    }
                    $nodes[] = ['t' => 'if', 'v' => $m[1], 'then' => $then, 'else' => $else];
                } elseif ($tag === 'else' || $tag === 'endif') {
                    if (! $inside) {
                        $errors[] = '{% '.$tag.' %} without {% if %}.';

                        continue;
                    }

                    $end = $tag;

                    return $nodes;
                } elseif (preg_match('/^button\s+('.self::NAME.')\s+"([^"]*)"$/', $tag, $m)) {
                    if ($plain) {
                        $errors[] = 'The button is not allowed in a subject or a preheader.';
                    } elseif (! isset($variables[$m[1]]) || $variables[$m[1]]['type'] !== 'url') {
                        $errors[] = 'The button needs a URL variable, "'.$m[1].'" is not one.';
                    }
                    foreach ($this->check($m[2], $variables, true) as $error) {
                        $errors[] = $error;
                    }
                    $nodes[] = ['t' => 'button', 'v' => $m[1], 'label' => $m[2]];
                } elseif (preg_match('/^code\s+('.self::NAME.')$/', $tag, $m)) {
                    if ($plain) {
                        $errors[] = 'The code block is not allowed in a subject or a preheader.';
                    } elseif (! isset($variables[$m[1]])) {
                        $errors[] = 'Unknown variable "'.$m[1].'".';
                    }
                    $nodes[] = ['t' => 'code', 'v' => $m[1]];
                } else {
                    $errors[] = 'Unknown tag "{% '.$tag.' %}".';
                }
            }
        }

        return $nodes;
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @param  array<string, string>  $data
     */
    private function plainNodes(array $nodes, array $data): string
    {
        $out = '';
        foreach ($nodes as $node) {
            $out .= match ($node['t']) {
                'text' => $node['v'],
                'var', 'raw' => (string) ($data[$node['v']] ?? ''),
                'if' => $this->plainNodes($this->truthy($data[$node['v']] ?? '') ? $node['then'] : $node['else'], $data),
                default => '',
            };
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @param  array<string, string>  $data
     * @param  Variables  $variables
     * @param  array<string, array{kind: string, value: string, label?: string}>  $slots
     */
    private function markdownNodes(array $nodes, array $data, array $variables, string $nonce, array &$slots): string
    {
        $out = '';
        foreach ($nodes as $node) {
            switch ($node['t']) {
                case 'text':
                    $out .= $node['v'];
                    break;
                case 'var':
                case 'raw':
                    $value = (string) ($data[$node['v']] ?? '');
                    $isUrl = $node['t'] === 'raw';
                    if ($isUrl && $value !== '' && ! self::isHttpUrl($value)) {
                        throw new TemplateException(['The value of "'.$node['v'].'" is not an http(s) URL.']);
                    }
                    $token = $nonce.'s'.count($slots).'x';
                    $slots[$token] = ['kind' => $isUrl ? 'url' : 'text', 'value' => $value];
                    $out .= $token;
                    break;
                case 'if':
                    $out .= $this->markdownNodes($this->truthy($data[$node['v']] ?? '') ? $node['then'] : $node['else'], $data, $variables, $nonce, $slots);
                    break;
                case 'button':
                    $url = (string) ($data[$node['v']] ?? '');
                    if ($url === '') {
                        break;
                    }
                    if (! self::isHttpUrl($url)) {
                        throw new TemplateException(['The value of "'.$node['v'].'" is not an http(s) URL.']);
                    }
                    $token = $nonce.'s'.count($slots).'x';
                    $slots[$token] = ['kind' => 'button', 'value' => $url, 'label' => $this->renderPlain($node['label'], $variables, $data)];
                    $out .= "\n\n".$token."\n\n";
                    break;
                case 'code':
                    $value = (string) ($data[$node['v']] ?? '');
                    if ($value === '') {
                        break;
                    }
                    $token = $nonce.'s'.count($slots).'x';
                    $slots[$token] = ['kind' => 'code', 'value' => $value];
                    $out .= "\n\n".$token."\n\n";
                    break;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, array{kind: string, value: string, label?: string}>  $blocks
     */
    private function blocks(string $html, array $blocks, string $accent, bool $text): string
    {
        foreach ($blocks as $token => $slot) {
            $markup = match (true) {
                $slot['kind'] === 'button' && $text => '<p>'.e($slot['label'] ?? '').' : <a href="'.e($slot['value']).'">'.e($slot['value']).'</a></p>',
                $slot['kind'] === 'button' => MailMarkup::button($slot['value'], (string) ($slot['label'] ?? ''), $accent),
                $text => '<p>'.e($slot['value']).'</p>',
                default => MailMarkup::code($slot['value']),
            };
            $html = str_replace(['<p>'.$token.'</p>', $token], $markup, $html);
        }

        return $html;
    }

    public static function isHttpUrl(string $url): bool
    {
        return preg_match('#^https?://[^\s<>"\']+$#i', $url) === 1 && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    private function truthy(mixed $value): bool
    {
        return trim((string) $value) !== '';
    }

    /**
     * @param  list<string>  $errors
     */
    private function fail(array $errors): void
    {
        if ($errors !== []) {
            throw new TemplateException(array_values(array_unique($errors)));
        }
    }
}
