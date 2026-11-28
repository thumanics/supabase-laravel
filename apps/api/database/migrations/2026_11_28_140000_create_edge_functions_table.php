<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The edge functions of the project (Studio > Edge Functions, CLI
 * `functions deploy`): what the API knows of each one. The code itself is
 * in the directory shared with the runtime (config functions.path), the
 * row keeps the list of its files and their checksum.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('edge_functions', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 63)->unique();
            $table->string('name', 120);
            $table->boolean('verify_jwt')->default(true);
            $table->string('entrypoint', 255)->default('index.ts');
            $table->unsignedInteger('version')->default(1);
            $table->string('status', 16)->default('ACTIVE');
            $table->char('checksum', 64);
            $table->json('files');
            $table->unsignedBigInteger('size')->default(0);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('edge_functions');
    }
};
