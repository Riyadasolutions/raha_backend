<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** English description for services, plus a fill-only-if-empty backfill of the seeded English names/descriptions (never overwrites an edit). */
return new class extends Migration
{
    private const EN = [
        'SRV-001' => ['Home nursing', 'Home nursing visits and follow-up of the patient\'s condition.'],
        'SRV-002' => ['Home physiotherapy', 'Physiotherapy and rehabilitation sessions at home.'],
        'SRV-003' => ['Wound care', 'Dressing changes and wound follow-up.'],
        'SRV-004' => ['Doctor visit', 'A home doctor visit for assessment.'],
        'SRV-005' => ['Medical devices', 'Provision of home medical devices.'],
        'SRV-006' => ['Home dialysis', 'Kidney dialysis sessions at home.'],
        'SRV-007' => ['Surgery', 'Support for surgical procedures.'],
        'SRV-008' => ['Oncology', 'Support for cancer treatment.'],
        'SRV-009' => ['Cardiology', 'Support for heart disease treatment.'],
        'SRV-010' => ['Medicines', 'Provision of prescribed medicines.'],
        'SRV-011' => ['Medical supplies', 'Provision of medical supplies.'],
        'SRV-012' => ['Medical transport', 'Medical transport to appointments and treatment.'],
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('services', 'description_en')) {
            Schema::table('services', function (Blueprint $table) {
                $table->text('description_en')->nullable()->after('description');
            });
        }
        foreach (self::EN as $id => [$name, $desc]) {
            DB::table('services')->where('id', $id)->where(fn ($q) => $q->whereNull('name_en')->orWhere('name_en', ''))->update(['name_en' => $name]);
            DB::table('services')->where('id', $id)->where(fn ($q) => $q->whereNull('description_en')->orWhere('description_en', ''))->update(['description_en' => $desc]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('services', 'description_en')) {
            Schema::table('services', fn (Blueprint $table) => $table->dropColumn('description_en'));
        }
    }
};
