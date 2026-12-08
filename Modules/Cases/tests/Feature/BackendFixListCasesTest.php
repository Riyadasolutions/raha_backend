<?php

namespace Modules\Cases\Tests\Feature;

use Modules\Cases\Models\CaseComment;
use Modules\Cases\Models\RahaCase;
use Modules\Cases\Services\CaseProjector;

/** Backend fix list v3: items 2, 9, 10, 14. (Item 5, the verification code, is covered in WorkflowJourneyTest.) */
class BackendFixListCasesTest extends CasesTestCase
{
    public function test_workflow_notifications_carry_the_category_the_users_switches_control(): void
    {
        $id = $this->submitAsBeneficiary();
        $staff = \App\Models\Notification::query()->where('case_id', $id)->whereNull('beneficiary_id')->get();
        $this->assertTrue($staff->isNotEmpty() && $staff->every(fn ($n) => $n->category === 'new_task'), 'a request waiting for a team is a "new task"');
        $this->claim('auditor', $id)->assertOk();
        $this->act('auditor', $id, 'audit_return', ['reason' => 'بيانات ناقصة أو غير مطابقة', 'publicNote' => 'صحح وصف الحالة', 'showToBeneficiary' => true, 'correctionFields' => ['وصف الحالة']])->assertOk();
        $this->assertTrue(\App\Models\Notification::query()->where('case_id', $id)->where('category', 'returned')->exists(), 'a returned request is a "returns" notification');
    }

    public function test_me_without_a_valid_token_is_a_401_json_never_a_500(): void
    {
        $this->getJson('/api/v1/auth/me')->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->withHeader('Authorization', 'Bearer not-a-real-token')->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->withHeader('Authorization', 'Bearer ')->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    public function test_new_request_never_saves_an_empty_national_id_or_city(): void
    {
        $id = $this->submitAsBeneficiary([
            'patient' => ['fullName' => 'أحمد محمد السبيعي', 'idType' => 'هوية وطنية', 'idNumber' => '', 'mobile' => '0551234567'],
            'social' => ['district' => 'الياسمين', 'housingType' => 'ملك', 'employmentStatus' => 'عاطل', 'familyMembers' => '4', 'otherIncome' => 'لا', 'hasDisability' => 'لا', 'socialSecurity' => 'لا'],
        ]);
        $c = RahaCase::query()->findOrFail($id);
        $this->assertNotSame('', (string) $c->national_id, 'national id copied from the beneficiary profile');
        $this->assertNotSame('', (string) $c->city, 'city copied from the beneficiary profile');
        $this->assertSame($c->national_id, $c->recipient['identificationNumber']);
        $this->assertSame($c->city, $c->recipient['city']);
    }

    public function test_family_member_request_keeps_its_own_id_and_never_borrows_the_owners(): void
    {
        $id = $this->submitAsBeneficiary([
            'requestFor' => 'family', 'relationship' => 'ابن',
            'patient' => ['fullName' => 'سالم أحمد', 'idType' => 'هوية وطنية', 'idNumber' => '1122334455', 'mobile' => '0551234567', 'birthDate' => '2010-01-01', 'gender' => 'ذكر', 'nationality' => 'سعودي'],
        ]);
        $c = RahaCase::query()->findOrFail($id);
        $this->assertSame('1122334455', $c->recipient['identificationNumber']);
        $this->assertNotSame('', (string) $c->city);
    }

    public function test_provider_note_on_schedule_and_finish_is_ignored_not_refused(): void
    {
        $id = 'REQ-000114';
        RahaCase::whereKey($id)->update(['provider_id' => 'PRV-0005', 'provider' => 'مركز عناية للرعاية المنزلية', 'provider_accepted' => true]);
        $this->act('provider', $id, 'schedule', ['date' => '2026-12-01', 'time' => '09:00', 'notes' => 'ملاحظة من المزود'])->assertOk()->assertJsonPath('data.status', 'scheduled');
        $code = RahaCase::find($id)->verification_code;
        $this->act('provider', $id, 'start_service', ['verificationCode' => $code, 'notes' => 'بدأنا'])->assertOk();
        $this->act('provider', $id, 'complete_service', ['notes' => 'انتهينا', 'confirmed' => true])->assertOk()->assertJsonPath('data.status', 'completed');
        $this->assertSame(0, CaseComment::query()->where('case_id', $id)->where('text', 'ملاحظة من المزود')->count(), 'the provider note was dropped, not stored as an internal note');
    }

    public function test_delivery_note_is_cleared_once_the_request_is_delivered_archived_or_not_accepted(): void
    {
        $c = RahaCase::query()->findOrFail('REQ-000112');
        $c->forceFill(['finance' => ['stage' => 'authorization_issued'], 'status' => 'assigned']);
        $this->assertNotNull(CaseProjector::financeNote($c), 'while the service is being arranged the note is shown');
        foreach (['completed', 'finance_review', 'archived', 'rejected'] as $status) {
            $c->status = $status;
            $this->assertNull(CaseProjector::financeNote($c), "no stale note when status is $status");
        }
    }

    public function test_a_request_without_any_city_is_refused_and_nothing_is_saved(): void
    {
        \Modules\Beneficiaries\Models\Beneficiary::query()->update(['city' => '']);
        $before = RahaCase::count();
        $this->asRole('beneficiary');
        $uploadId = $this->upload();
        $this->postJson('/api/v1/portal/requests', [
            'serviceId' => 'SRV-001', 'description' => 'x', 'previouslyReceived' => 'لا', 'medical' => ['diagnosis' => 'تشخيص'], 'requestFor' => 'self',
            'patient' => ['fullName' => 'أحمد محمد السبيعي', 'idType' => 'هوية وطنية', 'idNumber' => '1087654321', 'mobile' => '0551234567'],
            'social' => ['district' => 'الياسمين', 'housingType' => 'ملك', 'employmentStatus' => 'عاطل', 'familyMembers' => '4', 'otherIncome' => 'لا', 'hasDisability' => 'لا', 'socialSecurity' => 'لا'],
            'documents' => [['uploadId' => $uploadId, 'docType' => 'medical_report', 'reportDate' => now()->toDateString()]],
        ])->assertStatus(422)->assertJsonPath('message', 'أدخل المدينة قبل إرسال الطلب.');
        $this->assertSame($before, RahaCase::count());
    }
}
