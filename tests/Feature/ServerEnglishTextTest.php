<?php

namespace Tests\Feature;

use App\Support\Activity\Activity;
use App\Support\Translator;
use Tests\TestCase;

/** RAHA-144: notifications and audit entries carry the server's own English, so the English interface needs no per-wording update. */
class ServerEnglishTextTest extends TestCase
{
    public function test_known_server_texts_have_english_and_unknown_ones_none(): void
    {
        $this->assertSame('Quotation received', Translator::en('تم استلام عرض سعر'));
        $this->assertSame('Authorization letter AUTH-2026-0007 cancelled', Translator::en('تم إلغاء خطاب التعميد AUTH-2026-0007'));
        // dash kind, diacritics and the final full stop do not matter
        $this->assertSame(Translator::en('تم اختيار عرض سعر — بانتظار البحث الاجتماعي'), Translator::en('تم اختيار عرض سعر – بانتظار البحث الاجتماعي.'));
        $this->assertNull(Translator::en('جملة لا يعرفها أحد'));
        $this->assertNull(Translator::en('Already English'));
        $this->assertNull(Translator::en(null));
    }

    public function test_every_notification_title_the_server_can_write_has_an_english_form(): void
    {
        $titles = json_decode((string) file_get_contents(base_path('database/seed-data/workflow.json')), true)['stageLabels'] ?? [];
        $this->assertNotEmpty($titles);
        foreach ([
            'طلب جاهز لإصدار خطاب التعميد', 'طلب بانتظار الاعتماد النهائي', 'تم تعميدكم وإسناد خدمة إليكم', 'تم إصدار خطاب تعميد — جاهز للإسناد', 'اعتذار مقدم خدمة عن التسعير',
            'تم استلام عرض سعر جديد', 'دعوة جديدة لتقديم عرض سعر', 'تم اختيار عرض سعر — بانتظار البحث الاجتماعي',
        ] as $title) {
            $this->assertNotNull(Translator::en($title), $title);
        }
    }

    public function test_the_notification_list_and_the_audit_log_return_the_english_next_to_the_arabic(): void
    {
        Activity::notify(['title' => 'تم استلام عرض سعر جديد', 'roles' => ['auditor'], 'link' => ['to' => '/dashboard']]);
        Activity::audit('تم تحديد عدد الزيارات المعتمد', 'خدمة', 'SRV-001', null);
        Activity::audit('تم إلغاء خطاب التعميد AUTH-9', 'طلب تسعير', 'REQ-1', null);

        $n = collect($this->asRole('auditor')->getJson('/api/v1/notifications')->assertOk()->json('data'))->firstWhere('title', 'تم استلام عرض سعر جديد');
        $this->assertSame('New quotation received', $n['titleEn']);

        $rows = collect($this->asRole('admin')->getJson('/api/v1/audit-logs')->assertOk()->json('data'));
        $a = $rows->firstWhere('recordId', 'SRV-001');
        $this->assertSame('تم تحديد عدد الزيارات المعتمد', $a['action']);
        $this->assertSame('Approved visit count set', $a['actionEn']);
        $b = $rows->firstWhere('recordId', 'REQ-1');
        $this->assertSame('Authorization letter AUTH-9 cancelled', $b['actionEn']);
        $this->assertNotNull($b['recordTypeEn']);
    }

    /** A new Arabic wording written by the server must get its English entry, instead of showing Arabic in the English interface. */
    public function test_every_notification_title_and_audit_wording_in_the_code_has_an_english_entry(): void
    {
        $missing = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('Modules'), \FilesystemIterator::SKIP_DOTS));
        $files = array_filter(iterator_to_array($it), fn ($f) => str_ends_with((string) $f, '.php') && ! str_contains(str_replace('\\', '/', (string) $f), '/tests/'));
        foreach ($files as $f) {
            $src = (string) file_get_contents((string) $f);
            preg_match_all('/Activity::(?:emit|audit)\(\s*\'([^\']*)\'\s*,\s*\'([^\']*)\'/u', $src, $a, PREG_SET_ORDER);
            preg_match_all('/\'title\' => \'([^\']*)\'/u', $src, $t, PREG_SET_ORDER);
            // every complete literal refusal message, so a new one cannot ship without its English
            preg_match_all('/DomainRuleException(?:::(?:forbidden|notFound))?\(\s*\'([^\']*)\'\s*[,)]/u', $src, $d, PREG_SET_ORDER);
            foreach ([...array_map(fn ($m) => [$m[1], $m[2]], $a), ...array_map(fn ($m) => [$m[1]], $t), ...array_map(fn ($m) => [$m[1]], $d)] as $texts) {
                foreach ($texts as $text) {
                    if (preg_match('/\p{Arabic}/u', $text) && Translator::en($text) === null) {
                        $missing[$text] = basename((string) $f);
                    }
                }
            }
        }
        $this->assertSame([], $missing, 'add these to database/seed-data/i18n_en.json');
    }

    public function test_the_api_answers_in_english_when_the_request_says_so_and_in_arabic_otherwise(): void
    {
        // a domain refusal
        $this->asRole('auditor');
        $ar = $this->putJson('/api/v1/auth/password', ['current' => 'wrong-current', 'next' => 'Xk9#mQ2vLp7!']);
        $this->assertSame('كلمة المرور الحالية غير صحيحة.', $ar->json('message'));
        $en = $this->withHeader('X-Lang', 'en')->putJson('/api/v1/auth/password', ['current' => 'wrong-current', 'next' => 'Xk9#mQ2vLp7!']);
        $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', (string) $en->json('message'));
        $this->assertSame($ar->status(), $en->status(), 'only the wording changes');

        // a message that carries a value, with the value translated too
        $r = $this->withHeader('X-Lang', 'en')->putJson('/api/v1/auth/password', ['current' => 'demo1234', 'next' => 'Admin@123456']);
        $this->assertStringStartsWith('The password does not meet the security policy:', (string) $r->json('message'));
        $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', (string) $r->json('message'));
    }

    public function test_sign_in_refusals_and_the_rate_limit_come_in_english_too(): void
    {
        $r = $this->withHeader('X-Lang', 'en')->postJson('/api/v1/auth/login', ['identity' => 'nobody', 'password' => 'x']);
        $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', (string) $r->json('message'));
        $v = $this->withHeader('X-Lang', 'en')->postJson('/api/v1/auth/beneficiary/register', ['firstName' => '123', 'familyName' => 'x', 'idType' => 'هوية وطنية', 'idNumber' => '1', 'password' => 'x']);
        $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', (string) $v->json('message'));
    }
}
