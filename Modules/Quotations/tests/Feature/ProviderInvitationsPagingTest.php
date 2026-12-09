<?php

namespace Modules\Quotations\Tests\Feature;

use Modules\Quotations\Models\QuotationInvitation;
use Modules\Quotations\Models\QuotationRound;

/** RAHA-148: the provider's invitation list answers one page (with the total), filtered and sorted on the server. */
class ProviderInvitationsPagingTest extends QuotationsTestCase
{
    private const URL = '/api/v1/provider/invitations';

    /** The provider ends up with 1 real invitation + $extra clones (distinct ids, request numbers and sent days). */
    private function many(int $extra): string
    {
        $id = $this->open3();
        $round = QuotationRound::query()->with('invitations')->findOrFail($id);
        $inv = QuotationInvitation::query()->findOrFail($this->inv($id, self::A));
        for ($n = 1; $n <= $extra; $n++) {
            $r = $round->replicate();
            $r->id = sprintf('QR-T%03d', $n);
            $r->request_number = sprintf('REQ-T%03d', $n);
            $r->deadline = now()->addDays(2 + $n);
            $r->save();
            $i = $inv->replicate();
            $i->id = sprintf('INV-T%03d', $n);
            $i->quotation_round_id = $r->id;
            $i->sent_at = now()->subDays($n);
            $i->save();
        }

        return $id;
    }

    /** All of the provider's invitations right now (seeded ones + the real round + clones). */
    private function total(int $extra): int
    {
        return count($this->asRole('provider')->getJson(self::URL)->json('data'));
    }

    public function test_without_page_parameters_the_whole_list_is_still_returned(): void
    {
        $this->many(4);
        $this->asRole('provider')->getJson(self::URL)->assertOk()->assertJsonCount($this->total(4), 'data')->assertJsonMissingPath('meta');
    }

    public function test_a_page_holds_only_its_rows_with_the_total_and_follows_the_sort(): void
    {
        $this->many(24);
        $t = $this->total(24);
        $p1 = $this->asRole('provider')->getJson(self::URL.'?page=1&perPage=10&sort=deadline')->assertOk();
        $p1->assertJsonCount(10, 'data')->assertJsonPath('meta', ['total' => $t, 'page' => 1, 'perPage' => 10, 'lastPage' => (int) ceil($t / 10)]);
        $deadlines = array_map(fn ($r) => strtotime($r['round']['deadline']), $p1->json('data'));
        $sorted = $deadlines;
        sort($sorted);
        $this->assertSame($sorted, $deadlines, 'nearest deadline first');
        $this->asRole('provider')->getJson(self::URL.'?page=3&perPage=10')->assertJsonCount($t - 20, 'data');
        $this->asRole('provider')->getJson(self::URL.'?page=99&perPage=10')->assertJsonPath('meta.page', (int) ceil($t / 10)); // clamped, never an empty page past the end
        $sent = $this->asRole('provider')->getJson(self::URL.'?page=1&perPage=3&sort=sent')->json('data');
        $this->assertSame(self::CASE_ID, $sent[0]['round']['requestNumber'] ?? null, 'newest invitation first');
        $this->asRole('provider')->getJson(self::URL.'?perPage=5000')->assertJsonPath('meta.perPage', 100);
    }

    public function test_search_view_and_date_filters_run_on_the_server(): void
    {
        $this->many(24);
        $t = $this->total(24);
        $this->asRole('provider')->getJson(self::URL.'?page=1&perPage=10&q=REQ-T007')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.round.id', 'QR-T007');
        $this->asRole('provider')->getJson(self::URL.'?page=1&perPage=10&q=zzz-nothing')->assertJsonPath('meta.total', 0)->assertJsonCount(0, 'data');
        $this->asRole('provider')->getJson(self::URL.'?page=1&perPage=10&view=invited')->assertJsonPath('meta.total', $t);
        $this->asRole('provider')->getJson(self::URL.'?page=1&perPage=10&view=submitted')->assertJsonPath('meta.total', 0);
        $this->asRole('provider')->getJson(self::URL.'?page=1&perPage=10&submittedOnly=1')->assertJsonPath('meta.total', 0);
        $from = now()->subDays(5)->format('Y-m-d');
        $this->asRole('provider')->getJson(self::URL."?page=1&perPage=50&from=$from")->assertJsonPath('meta.total', QuotationInvitation::query()->where('provider_id', self::A)->whereDate('sent_at', '>=', $from)->count());
        $this->asRole('provider')->getJson(self::URL.'?page=1&from=not-a-date')->assertStatus(422);
    }

    public function test_a_submitted_quotation_moves_between_the_views(): void
    {
        $id = $this->open3();
        $this->submitAs(self::A, $id)->assertOk();
        $r = $this->asRole('provider')->getJson(self::URL.'?page=1&perPage=10&view=submitted')->assertJsonPath('meta.total', 1);
        $this->assertNotNull($r->json('data.0.quotation'));
        $this->asRole('provider')->getJson(self::URL.'?page=1&perPage=10&submittedOnly=1')->assertJsonPath('meta.total', 1);
        $this->asRole('provider')->getJson(self::URL.'?page=1&perPage=100&view=invited')->assertJsonMissing(['id' => $id]);
    }

    public function test_each_provider_pages_only_its_own_invitations_and_other_accounts_are_refused(): void
    {
        $this->many(3);
        $whole = count($this->asRole('provider2')->getJson(self::URL)->json('data'));
        $this->asRole('provider2')->getJson(self::URL.'?page=1&perPage=100')->assertJsonPath('meta.total', $whole)->assertJsonMissing(['id' => 'QR-T001']);
        $this->asRole('provider')->getJson(self::URL.'?page=1')->assertOk();
        $this->asRole('medical')->getJson(self::URL.'?page=1')->assertForbidden();
    }
}
