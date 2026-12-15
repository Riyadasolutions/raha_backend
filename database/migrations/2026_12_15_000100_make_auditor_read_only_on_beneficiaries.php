<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Owner decision (RAHA-191): the auditor only reads beneficiary files. Removes the three write grants from the stored
 * system auditor role of an already-seeded database (database/seed-data/rbac.json no longer carries them).
 * Additive-safe and idempotent: only these keys of this one role are touched, nothing else is rewritten, and a second run changes nothing.
 */
return new class extends Migration
{
    private const REVOKED = ['beneficiaries.edit', 'beneficiaries.createRequest', 'beneficiaries.documents.upload'];

    public function up(): void
    {
        $role = DB::table('roles')->where('id', 'auditor')->where('type', 'SYSTEM')->first();
        if (! $role) {
            return;
        }
        $permissions = json_decode((string) $role->permissions, true);
        if (! is_array($permissions) || ! array_intersect_key($permissions, array_flip(self::REVOKED))) {
            return;
        }
        $permissions = array_diff_key($permissions, array_flip(self::REVOKED));
        DB::table('roles')->where('id', 'auditor')->update(['permissions' => json_encode((object) $permissions), 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Intentionally irreversible: re-granting write access is an owner decision made in the role editor.
    }
};
