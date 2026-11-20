<?php

declare(strict_types=1);

namespace App\Services\Mail;

/**
 * Server-built markup shared by the templates: the button and the code block.
 * The inputs are escaped here; the URL is validated by the caller.
 */
final class MailMarkup
{
    public static function button(string $url, string $label, string $accent): string
    {
        $accent = self::colour($accent);
        $ink = self::contrast($accent);

        return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:24px 0"><tr>'
            .'<td align="center" bgcolor="'.$accent.'" class="mail-button" style="border-radius:8px;background-color:'.$accent.'">'
            .'<a href="'.e($url).'" rel="noopener noreferrer" style="display:inline-block;padding:12px 24px;font-size:16px;font-weight:600;line-height:1.2;color:'.$ink.';text-decoration:none;border-radius:8px">'
            .e($label).'</a></td></tr></table>';
    }

    public static function code(string $value): string
    {
        return '<div class="mail-code" style="margin:24px 0;padding:20px;text-align:center;border-radius:12px;border:1px solid #d4d4d8;background-color:#f4f4f5;color:#1f2937;'
            .'font-family:\'Courier New\',monospace;font-size:32px;font-weight:700;letter-spacing:4px;word-break:break-all">'.e($value).'</div>';
    }

    public static function colour(string $value): string
    {
        return preg_match('/^#[0-9a-f]{6}$/i', $value) === 1 ? strtolower($value) : '#4f46e5';
    }

    public static function contrast(string $hex): string
    {
        $r = hexdec(substr($hex, 1, 2));
        $g = hexdec(substr($hex, 3, 2));
        $b = hexdec(substr($hex, 5, 2));

        return (0.299 * $r + 0.587 * $g + 0.114 * $b) > 160 ? '#111111' : '#ffffff';
    }
}
