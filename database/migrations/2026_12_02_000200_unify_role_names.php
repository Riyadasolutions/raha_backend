<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One name per role everywhere: the role catalogue name (roles.name_ar) is the only spelling. Older seeds stored
 * a second spelling on users.role_label and in the audit log ("مدقق الطلبات" vs "المدقق"); rewrite those exact legacy values.
 */
return new class extends Migration
{
    private const LEGACY = [
        'مدقق الطلبات' => 'المدقق', 'أخصائي طبي' => 'الأخصائي الطبي', 'باحث اجتماعي' => 'الباحث الاجتماعي',
        'فريق طبي داخلي' => 'الطاقم الطبي الداخلي', 'مقدم خدمة خارجي' => 'مزود الخدمة الخارجي',
    ];

    public function up(): void
    {
        foreach (self::LEGACY as $old => $new) {
            DB::table('users')->where('account_type', '!=', 'BENEFICIARY')->where('role_label', $old)->update(['role_label' => $new]);
            DB::table('audit_logs')->where('role', $old)->update(['role' => $new]);
        }
    }

    public function down(): void
    {
        // Intentionally irreversible: the old spellings were the inconsistency.
    }
};
