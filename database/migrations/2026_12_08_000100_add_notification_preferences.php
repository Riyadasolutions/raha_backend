<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Per-user notification choices (kept on the account, follow the user to any device) and a category on each notification so the server can honour them. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'notification_prefs')) {
            Schema::table('users', fn (Blueprint $t) => $t->json('notification_prefs')->nullable());
        }
        if (! Schema::hasColumn('notifications', 'category')) {
            Schema::table('notifications', fn (Blueprint $t) => $t->string('category', 16)->nullable()->index());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'notification_prefs')) {
            Schema::table('users', fn (Blueprint $t) => $t->dropColumn('notification_prefs'));
        }
        if (Schema::hasColumn('notifications', 'category')) {
            Schema::table('notifications', fn (Blueprint $t) => $t->dropColumn('category'));
        }
    }
};
