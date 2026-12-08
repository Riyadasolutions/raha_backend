<?php

namespace Modules\Finance\Tests\Feature;

use App\Models\Setting;
use Modules\Cases\Models\RahaCase;
use Modules\Cases\Services\CaseProjector;
use Modules\Finance\Models\FinanceConfig;
use Modules\Finance\Models\FinancialApproval;

/** Backend fix list v3: items 3, 4, 7, 8. */
class BackendFixListFinanceTest extends FinanceTestCase
{
    private function reasonSeenByBeneficiary(): ?string
    {
        return app(CaseProjector::class)->forBeneficiary(RahaCase::query()->findOrFail(self::ID))['rejectReason'] ?? null;
    }

    public function test_finance_rejection_reason_reaches_the_beneficiary_view(): void
    {
        $this->prelim();
        $this->fin('start')->assertOk();
        $this->fin('reject', ['reason' => 'لا يستوفي شروط التمويل'])->assertOk();
        $this->assertSame('rejected', $this->case()->status);
        $this->assertSame('لا يستوفي شروط التمويل', $this->case()->reject_reason);
        $this->assertSame('لا يستوفي شروط التمويل', $this->reasonSeenByBeneficiary());
    }

    public function test_executive_rejection_reason_reaches_the_beneficiary_view(): void
    {
        $this->toReserved();
        $this->fin('executive/reject', ['reason' => 'خارج الأولويات المعتمدة'], 'executive')->assertOk();
        $this->assertSame('rejected', $this->case()->status);
        $this->assertSame('خارج الأولويات المعتمدة', $this->reasonSeenByBeneficiary());
    }

    public function test_an_ineligible_provider_cannot_be_saved_on_a_cost_split_without_a_quotation(): void
    {
        $this->prelim(self::ID, ['quotation_required' => false, 'preferred_quotation' => null]);
        $this->fin('start')->assertOk();
        $body = fn (string $p, string $n) => ['totalCostHalalas' => self::COST, 'costingBasis' => 'تسعير معتمد', 'providerId' => $p, 'providerName' => $n, 'allocations' => $this->split()];
        // PRV-0002 offers physiotherapy in Jeddah only; the request is home nursing in Riyadh.
        $this->fin('allocations', $body('PRV-0002', 'مركز حركة للتأهيل'))->assertStatus(422)->assertJsonPath('message', 'مركز حركة للتأهيل: لا يقدم هذه الخدمة');
        $this->fin('allocations', $body('PRV-0004', 'مركز بلسم للرعاية'))->assertStatus(422); // inactive
        $this->fin('allocations', $body('PRV-9999', 'x'))->assertStatus(422);
        $this->assertNull(FinancialApproval::query()->where('case_id', self::ID)->value('provider_id'), 'nothing was saved');
        $this->fin('allocations', $body('PRV-0005', 'مركز عناية للرعاية المنزلية'))->assertOk();
        $this->fin('approve-split')->assertOk();
    }

    public function test_an_ineligible_provider_already_on_the_split_blocks_approval(): void
    {
        $this->prelim(self::ID, ['quotation_required' => false, 'preferred_quotation' => null]);
        $this->fin('start')->assertOk();
        $this->fin('allocations', ['totalCostHalalas' => self::COST, 'costingBasis' => 'x', 'providerId' => 'PRV-0005', 'providerName' => 'x', 'allocations' => $this->split()])->assertOk();
        FinancialApproval::query()->where('case_id', self::ID)->update(['provider_id' => 'PRV-0002']);
        $this->fin('approve-split')->assertStatus(422)->assertJsonPath('message', 'مركز حركة للتأهيل: لا يقدم هذه الخدمة');
    }

    public function test_letter_quantity_defaults_to_the_approved_visits_and_a_different_value_is_refused(): void
    {
        $this->toExecutiveApproved();
        $c = $this->case();
        $c->visit_plan = ['deliveryType' => 'multiple_visits', 'serviceId' => 'SRV-001', 'serviceName' => 'تمريض منزلي', 'snapshotAt' => now_iso(), 'changes' => [], 'approvedVisitCount' => 6];
        $c->save();
        $this->fin('authorization', self::LETTER, 'manager')->assertStatus(422)->assertJsonPath('message', 'كمية خطاب التعميد يجب أن تساوي عدد الزيارات المعتمد (6).');
        $letter = array_diff_key(self::LETTER, ['quantity' => 1]);
        $this->fin('authorization', $letter, 'manager')->assertCreated()->assertJsonPath('data.quantity', 6);
    }

    public function test_letter_document_shows_signatory_validity_and_contact_from_settings(): void
    {
        $l = $this->toIssued();
        FinanceConfig::current()->forceFill(['signatory_name' => 'م. عبدالله الراشد', 'signatory_title' => 'المدير التنفيذي', 'letter_validity_days' => 30])->save();
        Setting::write('organization', array_merge((array) Setting::read('organization', []), ['phone' => '0112345678', 'email' => 'info@raha.example', 'address' => 'الرياض — حي الياسمين']));
        $m = $this->asRole('manager')->getJson("/api/v1/authorizations/{$l['id']}/document")->assertOk()->json('data.model');
        $this->assertSame('م. عبدالله الراشد', $m['signatory']['name']);
        $this->assertSame('المدير التنفيذي', $m['signatory']['title']);
        $this->assertSame(now()->utc()->addDays(30)->format('Y-m-d'), $m['validUntil']);
        $this->assertSame(['0112345678', 'info@raha.example', 'الرياض — حي الياسمين'], [$m['org']['phone'], $m['org']['email'], $m['org']['address']]);
    }

    public function test_letter_form_starts_at_the_approved_visits_with_the_visit_unit(): void
    {
        $this->toExecutiveApproved();
        $c = $this->case();
        $c->visit_plan = ['deliveryType' => 'multiple_visits', 'serviceId' => 'SRV-001', 'serviceName' => 'تمريض منزلي', 'snapshotAt' => now_iso(), 'changes' => [], 'approvedVisitCount' => 8];
        $c->save();
        $this->asRole('manager')->getJson('/api/v1/finance/cases/'.self::ID.'/authorization/defaults')->assertOk()
            ->assertJsonPath('data', ['quantity' => 8, 'unit' => 'زيارة', 'source' => 'approved_visits']);
        $letter = array_diff_key(self::LETTER, ['quantity' => 1, 'unit' => 1]);
        $this->fin('authorization', $letter, 'manager')->assertCreated()->assertJsonPath('data.quantity', 8)->assertJsonPath('data.unit', 'زيارة');
    }

    public function test_without_approved_visits_the_letter_starts_at_the_chosen_quotes_quantity_and_unit(): void
    {
        $this->toExecutiveApproved();
        $c = $this->case();
        $roundId = $c->preferred_quotation['roundId'] ?? null;
        if (! $roundId) {
            $this->markTestSkipped('this fixture has no recommended quotation round');
        }
        \Modules\Quotations\Models\QuotationRound::query()->forceCreate([
            'id' => $roundId, 'case_id' => self::ID, 'request_number' => self::ID, 'service' => 'تمريض منزلي', 'specifications' => 'x', 'description' => 'x', 'quantity' => 8, 'unit' => 'جلسة',
            'city' => 'الرياض', 'expected_start' => '2026-12-01', 'deadline' => now()->addDays(3), 'shared_attachments' => [], 'history' => [], 'status' => 'selected', 'created_by' => 'x', 'created_by_id' => 'u5',
        ]);
        $c->visit_plan = null;
        $c->save();
        $this->asRole('manager')->getJson('/api/v1/finance/cases/'.self::ID.'/authorization/defaults')->assertOk()
            ->assertJsonPath('data', ['quantity' => 8, 'unit' => 'جلسة', 'source' => 'quotation']);
    }

    public function test_defaults_are_empty_when_nothing_decides_the_quantity(): void
    {
        $this->toExecutiveApproved();
        $c = $this->case();
        $c->visit_plan = null;
        $c->preferred_quotation = null;
        $c->save();
        $this->asRole('manager')->getJson('/api/v1/finance/cases/'.self::ID.'/authorization/defaults')->assertOk()
            ->assertJsonPath('data', ['quantity' => null, 'unit' => null, 'source' => null]);
    }
}
