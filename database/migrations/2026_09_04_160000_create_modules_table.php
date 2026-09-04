<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Definition of a runtime, database-driven CRUD module.
     *
     * No DDL happens at runtime: the field definitions live in `fields` (json)
     * and the rows of a `managed` module live in `module_records.data`.
     */
    public function up(): void
    {
        Schema::create('modules', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('label');
            $table->string('label_singular');
            $table->text('description')->nullable();
            $table->string('icon')->default('widgets');
            $table->string('color')->default('#4f46e5');
            $table->string('data_source')->default('managed');
            $table->string('resource')->nullable();
            $table->json('fields');
            $table->json('actions');
            $table->json('roles');
            $table->foreignId('category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->integer('menu_order')->default(0);
            $table->integer('page_size')->default(10);
            $table->boolean('is_enabled')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index('is_enabled');
            $table->index('menu_order');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('modules');
    }
};
