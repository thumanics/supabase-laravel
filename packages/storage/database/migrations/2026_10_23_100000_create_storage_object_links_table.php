<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Polymorphic links between application entities and storage objects
 * (Concerns\HasStorageObjects). One row per object attached to a field of an
 * entity; a replaced or removed object keeps its row with `detached_at` set,
 * which is what the orphan pruning command reads.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_object_links', function (Blueprint $table) {
            $table->id();
            $table->uuid('object_id');
            $table->string('linkable_type');
            $table->string('linkable_id', 64);
            $table->string('field', 64);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('detached_at')->nullable();

            $table->foreign('object_id')->references('id')->on('storage_objects')->cascadeOnDelete();
            $table->index(['linkable_type', 'linkable_id', 'field'], 'storage_object_links_linkable_index');
            $table->index(['object_id', 'detached_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_object_links');
    }
};
