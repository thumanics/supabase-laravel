<?php

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

/**
 * Object-storage connection settings.
 *
 * No credential is ever written here: production values come from the
 * environment (MINIO_* variables) and the local values from the settings
 * store. Until 2026-09-04 this class shipped a live production access key
 * pair as PHP literals (security audit, VULN-004); those keys were revoked.
 */
class MinioSettings extends Settings
{
    // Configuration locale (stockée dans la table settings, vide par défaut)
    public string $local_access_key_id = '';

    public string $local_secret_access_key = '';

    public string $local_endpoint = '';

    public string $local_bucket = '';

    public string $local_url = '';

    // Configuration commune
    public string $default_region = 'us-east-1';

    public bool $use_path_style_endpoint = true;

    public string $filesystem_disk = 'local';

    public static function group(): string
    {
        return 'minio';
    }

    /**
     * Configuration active : environnement en production, table settings sinon.
     *
     * @return array{key: string, secret: string, endpoint: string, bucket: string, url: string, scheme: string}
     */
    public function getActiveConfig(): array
    {
        if (config('app.env') === 'production') {
            return [
                'key' => (string) env('MINIO_ACCESS_KEY_ID', ''),
                'secret' => (string) env('MINIO_SECRET_ACCESS_KEY', ''),
                'endpoint' => (string) env('MINIO_ENDPOINT', ''),
                'bucket' => (string) env('MINIO_BUCKET', ''),
                'url' => (string) env('MINIO_URL', ''),
                'scheme' => 'https',
            ];
        }

        return [
            'key' => $this->local_access_key_id ?: (string) env('MINIO_ACCESS_KEY_ID', ''),
            'secret' => $this->local_secret_access_key ?: (string) env('MINIO_SECRET_ACCESS_KEY', ''),
            'endpoint' => $this->local_endpoint ?: (string) env('MINIO_ENDPOINT', ''),
            'bucket' => $this->local_bucket ?: (string) env('MINIO_BUCKET', ''),
            'url' => $this->local_url ?: (string) env('MINIO_URL', ''),
            'scheme' => 'http',
        ];
    }
}
