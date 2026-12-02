<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Why an account is locked: 'admin' (manual lock) or 'attempts' (too many wrong passwords), so sign-in can say which. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'lock_reason')) {
            Schema::table('users', fn (Blueprint $t) => $t->string('lock_reason', 16)->nullable()->after('locked_until'));
        }
        // Existing locks without an end time were set by an administrator; automatic lockouts always carry locked_until.
        DB::table('users')->whereNotNull('locked_at')->whereNull('locked_until')->whereNull('lock_reason')->update(['lock_reason' => 'admin']);
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'lock_reason')) {
            Schema::table('users', fn (Blueprint $t) => $t->dropColumn('lock_reason'));
        }
    }
};
