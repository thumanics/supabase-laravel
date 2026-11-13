<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use SupabaseLaravel\Rls\Facades\Rls;

/**
 * Image of a channel: the path of an object of the chat bucket, in the
 * folder of the channel (`{channel id}/…`), which only its members read and
 * write (policies of add_chat_reactions_and_attachments). Null = the
 * default icon. The staff of the channel writes it (same update policy as
 * the name and the topic): the column joins the ones `authenticated` may
 * update, as in config rls.grants.exposed. Additive and reversible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_channels', function (Blueprint $table): void {
            $table->string('avatar_path', 255)->nullable()->after('topic');
        });

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            Rls::expose('chat_channels', [(string) config('rls.roles.authenticated', 'authenticated')], ['update' => ['avatar_path']]);
        }
    }

    public function down(): void
    {
        Schema::table('chat_channels', function (Blueprint $table): void {
            $table->dropColumn('avatar_path');
        });
    }
};
