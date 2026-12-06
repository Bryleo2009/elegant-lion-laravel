<?php

namespace App\Services;

class BarberPhotoLimits
{
    public const MAX_BYTES = 3 * 1024 * 1024;
    public const MAX_DIMENSION = 4096;
    public const MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function limits(): array
    {
        $upload = ini_parse_quantity((string) ini_get('upload_max_filesize'));
        $post = ini_parse_quantity((string) ini_get('post_max_size'));
        $enabled = filter_var(ini_get('file_uploads'), FILTER_VALIDATE_BOOLEAN);
        return [
            'enabled' => $enabled,
            'max_bytes' => $enabled ? self::effectiveMaxBytes($upload, $post) : 0,
            'max_dimension' => self::MAX_DIMENSION,
            'mime_types' => self::MIME_TYPES,
        ];
    }

    public static function effectiveMaxBytes(int $upload, int $post): int
    {
        // Reserve space for multipart boundaries and other form fields.
        return min(self::MAX_BYTES, max(0, $upload),
            $post > 0 ? max(0, $post - 64 * 1024) : self::MAX_BYTES);
    }
}
