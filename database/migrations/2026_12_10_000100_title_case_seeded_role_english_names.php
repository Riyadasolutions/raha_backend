<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** RAHA-127: the roles list said "Medical specialist" while the users table said "Medical Specialist". One style (Title Case), only where the name is still the seeded one (never overwrites an edit). */
return new class extends Migration
{
    private const NAMES = [
        'admin' => ['System administrator', 'System Administrator'],
        'medical' => ['Medical specialist', 'Medical Specialist'],
        'social' => ['Social researcher', 'Social Researcher'],
        'manager' => ['Healthcare manager', 'Healthcare Manager'],
        'executive' => ['Executive director', 'Executive Director'],
        'team' => ['Internal medical team', 'Internal Medical Team'],
        'relations' => ['Patient relations', 'Patient Relations'],
        'provider' => ['External service provider', 'External Service Provider'],
    ];

    public function up(): void
    {
        foreach (self::NAMES as $id => [$old, $new]) {
            DB::table('roles')->where('id', $id)->where('name_en', $old)->update(['name_en' => $new]);
        }
    }

    public function down(): void {}
};
