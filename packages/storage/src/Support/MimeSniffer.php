<?php

namespace SupabaseLaravel\Storage\Support;

/**
 * Real content type of a local file, read with finfo (never trusted from the
 * client). Same approach as apps/api FileUploadController::sniffMime().
 */
final class MimeSniffer
{
    public function sniff(string $path): ?string
    {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);

        if ($finfo === false) {
            return null;
        }

        try {
            $mime = finfo_file($finfo, $path);
        } finally {
            finfo_close($finfo);
        }

        if (! is_string($mime) || $mime === '') {
            return null;
        }

        return strtolower(trim(explode(';', $mime)[0]));
    }

    public function isDenied(string $mimeType): bool
    {
        $denied = array_map('strtolower', (array) config('supabase-storage.denied_mime_types', []));

        return in_array(strtolower($mimeType), $denied, true);
    }
}
