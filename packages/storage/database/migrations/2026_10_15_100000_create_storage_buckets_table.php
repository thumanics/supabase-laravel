<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_buckets', function (Blueprint $table) {
            $table->string('id', 63)->primary();
            $table->string('name', 63)->unique();
            $table->text('owner_id')->nullable();
            $table->boolean('public')->default(false);
            $table->unsignedBigInteger('file_size_limit')->nullable();
            $table->jsonb('allowed_mime_types')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_buckets');
    }
};
