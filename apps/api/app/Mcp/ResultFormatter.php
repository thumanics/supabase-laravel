<?php

declare(strict_types=1);

namespace App\Mcp;

/**
 * Encodes a tool result as JSON text no longer than the limit: the longest
 * list of the result is cut to what fits and the result says so.
 */
final class ResultFormatter
{
    private const FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;

    /**
     * @param  array<string, mixed>  $data
     */
    public static function encode(array $data, int $max): string
    {
        $json = (string) json_encode($data === [] ? new \stdClass : $data, self::FLAGS);
        if (strlen($json) <= $max) {
            return $json;
        }

        $key = null;
        $size = 0;
        foreach ($data as $name => $value) {
            if (is_array($value) && array_is_list($value) && count($value) > $size) {
                $key = $name;
                $size = count($value);
            }
        }

        if ($key !== null) {
            $low = 0;
            $high = $size;
            while ($low < $high) {
                $middle = intdiv($low + $high + 1, 2);
                if (strlen(self::cut($data, $key, $middle, $size)) <= $max) {
                    $low = $middle;
                } else {
                    $high = $middle - 1;
                }
            }

            $fitted = self::cut($data, $key, $low, $size);
            if (strlen($fitted) <= $max) {
                return $fitted;
            }
        }

        return (string) json_encode([
            'truncated' => true,
            'preview' => mb_strcut($json, 0, max(0, intdiv($max, 2)), 'UTF-8'),
        ], self::FLAGS);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function cut(array $data, string $key, int $keep, int $total): string
    {
        $data[$key] = array_slice($data[$key], 0, $keep);
        $data['truncated'] = true;
        $data['returned'] = $keep;
        $data['available'] = $total;

        return (string) json_encode($data, self::FLAGS);
    }
}
