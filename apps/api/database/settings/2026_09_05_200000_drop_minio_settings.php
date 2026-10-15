<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * Removes the MinIO object-storage settings group.
 *
 * The application no longer talks to MinIO: the disks are configured from
 * `config/filesystems.php` and the environment, like any other Laravel app.
 * Keeping a settings group whose whole purpose was to hold an access key and
 * a secret meant those credentials lived in a database row that every backup,
 * every dump and every developer copy carried along — which is exactly how the
 * pair revoked on 2026-09-04 travelled as far as it did.
 *
 * `deleteIfExists` rather than `delete`: on a fresh install the group was never
 * created (its creating migration is gone), and this must still run cleanly.
 */
return new class extends SettingsMigration
{
    /**
     * @var list<string>
     */
    private const PROPERTIES = [
        'prod_access_key_id',
        'prod_secret_access_key',
        'prod_endpoint',
        'prod_bucket',
        'prod_url',
        'local_access_key_id',
        'local_secret_access_key',
        'local_endpoint',
        'local_bucket',
        'local_url',
        'default_region',
        'use_path_style_endpoint',
        'filesystem_disk',
    ];

    public function up(): void
    {
        foreach (self::PROPERTIES as $property) {
            $this->migrator->deleteIfExists("minio.{$property}");
        }
    }

    /**
     * Deliberately irreversible.
     *
     * Rolling this back would recreate the group, and the only values worth
     * recreating are credentials this project must never store again. There is
     * nothing to restore: the storage configuration lives in the environment.
     */
    public function down(): void
    {
        // Nothing to undo.
    }
};
