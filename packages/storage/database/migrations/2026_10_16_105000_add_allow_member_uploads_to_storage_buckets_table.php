<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who may write into a bucket: its owner and the storage administrators,
 * plus every signed-in account when `allow_member_uploads` is set (such a
 * bucket is then visible to them, they need its limits). Closed by default:
 * a bucket created by an administrator does not take uploads from members
 * until it is opened explicitly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('storage_buckets', function (Blueprint $table): void {
            $table->boolean('allow_member_uploads')->default(false)->after('public');
        });
    }

    public function down(): void
    {
        Schema::table('storage_buckets', function (Blueprint $table): void {
            $table->dropColumn('allow_member_uploads');
        });
    }
};
