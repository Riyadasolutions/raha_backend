<?php

namespace Modules\Finance\Tests\Feature;

/** After the manager cancels a letter the finance view of the request must still load for them (the page refreshes from it). */
class CancelLetterRefreshTest extends FinanceTestCase
{
    public function test_the_manager_can_reload_the_finance_view_right_after_cancelling_and_it_shows_the_cancelled_letter(): void
    {
        $l = $this->toIssued();
        $this->asRole('manager')->postJson("/api/v1/authorizations/{$l['id']}/cancel", ['reason' => 'خطأ في الكمية'])->assertOk();
        $r = $this->asRole('manager')->getJson('/api/v1/finance/cases/'.self::ID);
        $r->assertOk();
        $this->assertSame('CANCELLED', collect($r->json('data.letters'))->firstWhere('id', $l['id'])['status']);
        $this->assertFalse($r->json('data.authorizationActions.canAssign'));
        $this->assertFalse($r->json('data.authorizationActions.canCancel'));
        $this->assertFalse($r->json('data.authorizationActions.canReplace'));
    }
}
