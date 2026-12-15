<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * RAHA-186: nationality follows the ID number (1 = Saudi, 2 = non-Saudi; see Beneficiary::nationalityFor). Fills the rows whose
 * nationality is still empty (iqama holders who registered themselves, older staff-created rows). Values that are already set are never
 * overwritten, `updated_at` is untouched, and a second run finds nothing to do.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['1' => 'سعودي', '2' => 'غير سعودي'] as $prefix => $nationality) {
            DB::table('beneficiaries')
                ->where(fn ($q) => $q->whereNull('nationality')->orWhere('nationality', ''))
                ->where('national_id', 'like', $prefix.'%')
                ->update(['nationality' => $nationality]);
        }
    }

    public function down(): void
    {
        // Intentionally irreversible: the filled values are indistinguishable from entered ones.
    }
};
