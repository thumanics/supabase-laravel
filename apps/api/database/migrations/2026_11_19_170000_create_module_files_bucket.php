<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The bucket the `file` fields of the runtime modules upload to (packages/storage). The front sends the object
 * through the storage client (at once, or later, in a resumable upload, when the form was filled without a network)
 * under `modules/<uuid>-<name>`, and the record keeps `module-files/<object name>` as text.
 *
 * Private, open to member uploads (every signed-in account may add an object, and reads its own), 10 MB per file:
 * the bucket rules (size, mime types) and the storage policies stay the judge of every upload, queued or not.
 */
return new class extends Migration
{
    private const BUCKET = 'module-files';

    public function up(): void
    {
        if (! Schema::hasTable('storage_buckets')) {
            return;
        }

        DB::table('storage_buckets')->insertOrIgnore([
            'id' => self::BUCKET,
            'name' => self::BUCKET,
            'owner_id' => null,
            'public' => false,
            'allow_member_uploads' => true,
            'file_size_limit' => 10 * 1024 * 1024,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        if (Schema::hasTable('storage_objects')
            && DB::table('storage_objects')->where('bucket_id', self::BUCKET)->doesntExist()) {
            DB::table('storage_buckets')->where('id', self::BUCKET)->delete();
        }
    }
};
