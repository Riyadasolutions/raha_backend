<?php

namespace Modules\Finance\Tests\Feature;

/** RAHA-159: the finance lists page on the server, and the wallet ledgers come in one call. */
class FinanceListsPagingTest extends FinanceTestCase
{
    public function test_lists_return_a_page_with_meta_and_the_full_list_when_no_page_is_asked(): void
    {
        $this->toReserved();
        foreach (['finance/events', 'finance/reservations', 'authorizations'] as $path) {
            $all = $this->asRole('finance')->getJson("/api/v1/$path")->assertOk()->json();
            $this->assertArrayNotHasKey('meta', $all, $path);
            $one = $this->getJson("/api/v1/$path?page=1&perPage=1")->assertOk()->json();
            $this->assertCount(min(1, count($all['data'])), $one['data']);
            $this->assertSame(count($all['data']), $one['meta']['total']);
            $this->assertSame(1, $one['meta']['perPage']);
        }
        $this->getJson('/api/v1/finance/events?page=1&perPage=500')->assertStatus(422);
    }

    public function test_wallet_ledgers_of_all_wallets_come_in_one_call(): void
    {
        $r = $this->asRole('finance')->getJson('/api/v1/finance/ledger?page=1&perPage=100')->assertOk()->json();
        $this->assertGreaterThan(1, count(array_unique(array_column($r['data'], 'walletId'))));
        $this->assertSame($r['meta']['total'], count($this->getJson('/api/v1/finance/ledger')->json('data')));
    }

    public function test_date_range_filters_a_page(): void
    {
        $this->toReserved();
        $this->asRole('finance')->getJson('/api/v1/finance/events?page=1&from=2000-01-01&to=2000-01-02')->assertOk()->assertJsonPath('meta.total', 0);
    }
}
