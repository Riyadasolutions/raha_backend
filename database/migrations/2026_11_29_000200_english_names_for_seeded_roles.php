<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Seeded roles had their code as the English name. Fill a readable name only where the name is still the bare code (never overwrites an edit). */
return new class extends Migration
{
    private const EN = [
        'admin' => 'System Administrator',
        'auditor' => 'Auditor',
        'medical' => 'Medical Specialist',
        'social' => 'Social Researcher',
        'manager' => 'Healthcare Manager',
        'finance' => 'Accountant',
        'executive' => 'Executive Director',
        'team' => 'Internal Medical Team',
        'relations' => 'Patient Relations',
        'provider' => 'External Service Provider',
    ];

    public function up(): void
    {
        foreach (self::EN as $id => $name) {
            DB::table('roles')->where('id', $id)->whereColumn('name_en', 'code')->update(['name_en' => $name]);
        }
    }

    public function down(): void {}
};
