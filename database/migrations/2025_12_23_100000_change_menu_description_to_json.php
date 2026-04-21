<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Convert description column from text to json for multilingual support
     */
    public function up(): void
    {
        // First, migrate existing description data to JSON format
        $menus = DB::table('menus')->whereNotNull('description')->get();

        foreach ($menus as $menu) {
            // Convert existing description to JSON with 'fr' as default
            $descriptions = json_encode([
                'fr' => $menu->description,
                'en' => '',
                'pt' => ''
            ]);

            DB::table('menus')
                ->where('id', $menu->id)
                ->update(['description' => $descriptions]);
        }

        // Change the column type to JSON
        Schema::table('menus', function (Blueprint $table) {
            $table->json('description')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Convert back to text (take French description as default)
        $menus = DB::table('menus')->whereNotNull('description')->get();

        foreach ($menus as $menu) {
            $descriptions = json_decode($menu->description, true);
            $textDescription = $descriptions['fr'] ?? '';

            DB::table('menus')
                ->where('id', $menu->id)
                ->update(['description' => $textDescription]);
        }

        Schema::table('menus', function (Blueprint $table) {
            $table->text('description')->nullable()->change();
        });
    }
};
