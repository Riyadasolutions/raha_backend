<?php

namespace Modules\Finance\Tests\Feature;

use Modules\Cases\Models\RahaCase;

/** RAHA-158: the accountant's finance pages must hold every request that has money in a wallet, also those with the provider. */
class AccountantSeesProviderStageRequestsTest extends FinanceTestCase
{
    private function moveToProviderStage(): void
    {
        $this->toReserved();
        RahaCase::query()->findOrFail(self::ID)->forceFill(['status' => 'in_progress'])->save();
    }

    public function test_finance_lists_hold_a_request_that_is_with_the_provider(): void
    {
        $this->moveToProviderStage();

        $ids = fn (string $role, string $path) => collect($this->asRole($role)->getJson($path)->assertOk()->json('data'))->pluck('caseId')->unique()->all();

        foreach (['finance/reservations', 'finance/events'] as $path) {
            $this->assertContains(self::ID, $ids('finance', "/api/v1/$path"), "accountant misses the request in $path");
            $this->assertContains(self::ID, $ids('executive', "/api/v1/$path"));
        }
        $this->assertCount(count($this->asRole('executive')->getJson('/api/v1/authorizations')->json('data')), $this->asRole('finance')->getJson('/api/v1/authorizations')->json('data'));
    }

    public function test_accountant_opens_the_finance_view_of_a_request_with_the_provider(): void
    {
        $this->moveToProviderStage();
        $this->asRole('finance')->getJson('/api/v1/finance/cases/'.self::ID)->assertOk();
    }

    public function test_dashboard_counts_match_between_accountant_and_executive(): void
    {
        $this->moveToProviderStage();
        $a = $this->asRole('finance')->getJson('/api/v1/finance/dashboard')->assertOk()->json('data');
        $e = $this->asRole('executive')->getJson('/api/v1/finance/dashboard')->assertOk()->json('data');
        $this->assertSame($e['issuedLetters'], $a['issuedLetters']);
        $this->assertSame($e['stageCounts'], $a['stageCounts']);
    }
}
