<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Overrides of the built-in e-mail templates (Studio > Modèles d'e-mails).
 *
 * One row replaces the default of a template key in one locale; the defaults
 * stay in resources/mail-templates. The row `_layout` / `*` holds the options of
 * the shared layout (accent colour, logo, footer texts) as JSON text.
 *
 * Free text columns are `text` (no varchar(n): on a SQL_ASCII database n counts
 * bytes and accented French would overflow).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('email_templates')) {
            return;
        }

        Schema::create('email_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 64);
            $table->string('locale', 8);
            $table->text('subject');
            $table->text('preheader')->nullable();
            $table->text('body');
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique(['key', 'locale']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_templates');
    }
};
