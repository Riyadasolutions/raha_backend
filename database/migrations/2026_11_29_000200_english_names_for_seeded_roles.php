<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Seeded roles had their code as the English name. Fill a readable name only where the name is still the bare code (never overwrites an edit). */
return new class extends Migration
{
    private const EN = [
        'admin' => 'System administrator',
        'auditor' => 'Auditor',
        'medical' => 'Medical specialist',
        'social' => 'Social researcher',
        'manager' => 'Healthcare manager',
        'finance' => 'Accountant',
        'executive' => 'Executive director',
        'team' => 'Internal medical team',
        'relations' => 'Patient relations',
        'provider' => 'External service provider',
    ];

    public function up(): void
    {
        foreach (self::EN as $id => $name) {
            DB::table('roles')->where('id', $id)->whereColumn('name_en', 'code')->update(['name_en' => $name]);
        }
    }

    public function down(): void {}
};
