<?php

namespace Modules\Cases\Tests\Feature;

use Modules\Cases\Models\RahaCase;
use Modules\Cases\Services\WorkflowConfig;
use Tests\TestCase;

/** Lists must come back a page at a time, with ready counts and no personal case data beyond what a row needs. */
class CasesPagingTest extends TestCase
{
    private const HEAVY = ['medical', 'social', 'applicant', 'recipient', 'documents', 'activities', 'comments', 'reviews', 'tasks', 'description'];

    public function test_cases_are_returned_a_page_at_a_time_with_counts_and_meta(): void
    {
        $total = RahaCase::count();
        $r = $this->asRole('admin')->getJson('/api/v1/cases?includeArchived=1&page=1&perPage=5')->assertOk();
        $this->assertCount(min(5, $total), $r->json('data'));
        $this->assertSame($total, $r->json('meta.total'));
        $this->assertSame(5, $r->json('meta.perPage'));
        $this->assertSame((int) ceil($total / 5), $r->json('meta.lastPage'));
        $this->assertSame($total, $r->json('counts.all'));
        foreach (WorkflowConfig::statusGroups() as $key => $g) {
            $this->assertSame(RahaCase::query()->whereIn('status', $g['statuses'])->count(), $r->json("counts.$key"), "count of group $key");
        }
        $p2 = $this->getJson('/api/v1/cases?includeArchived=1&page=2&perPage=5')->assertOk()->json('data');
        $this->assertEmpty(array_intersect(array_column($r->json('data'), 'id'), array_column($p2, 'id')), 'pages do not overlap');
    }

    public function test_page_rows_are_slim_and_never_carry_heavy_or_sensitive_case_data(): void
    {
        $rows = $this->asRole('admin')->getJson('/api/v1/cases?includeArchived=1&page=1&perPage=20')->assertOk()->json('data');
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $this->assertSame([], array_intersect(array_keys($row), self::HEAVY), "{$row['id']} carries heavy keys");
        }
    }

    public function test_page_filters_run_on_the_server_and_an_out_of_range_page_is_clamped(): void
    {
        $first = RahaCase::query()->orderByDesc('created_at')->first();
        $r = $this->asRole('admin')->getJson('/api/v1/cases?includeArchived=1&page=1&q='.urlencode($first->id))->assertOk();
        $this->assertContains($first->id, array_column($r->json('data'), 'id'));
        $this->assertLessThanOrEqual(RahaCase::count(), $r->json('meta.total'));
        $this->getJson('/api/v1/cases?includeArchived=1&page=9999&perPage=10')->assertOk()->assertJsonPath('meta.page', $this->getJson('/api/v1/cases?includeArchived=1&perPage=10')->json('meta.lastPage'));
        $this->getJson('/api/v1/cases?page=1&perPage=1000')->assertStatus(422);
        $this->getJson('/api/v1/cases?page=0')->assertStatus(422);
    }

    public function test_staff_only_get_counts_for_requests_they_may_see_and_providers_get_a_page_of_their_own(): void
    {
        $auditor = $this->asRole('auditor')->getJson('/api/v1/cases?includeArchived=1&page=1&perPage=100')->assertOk();
        $this->assertSame(count($auditor->json('data')), $auditor->json('meta.total'));
        $this->assertSame($auditor->json('meta.total'), $auditor->json('counts.all'));
        $provider = $this->asRole('provider')->getJson('/api/v1/cases?includeArchived=1&page=1&perPage=10')->assertOk();
        $this->assertSame('PRV-0005', null === ($id = $provider->json('data.0.id')) ? 'PRV-0005' : RahaCase::query()->find($id)->provider_id);
    }

    /** RAHA-157: staff never get the whole request set in one answer, even when they ask without page parameters. */
    public function test_without_page_parameters_staff_get_the_first_page_of_at_most_100_rows(): void
    {
        $r = $this->asRole('admin')->getJson('/api/v1/cases?includeArchived=1')->assertOk();
        $this->assertSame(1, $r->json('meta.page'));
        $this->assertSame(100, $r->json('meta.perPage'));
        $this->assertCount(min(100, RahaCase::count()), $r->json('data'));
        $this->assertSame(RahaCase::count(), $r->json('meta.total'));
        foreach ($r->json('data') as $row) {
            $this->assertSame([], array_intersect(array_keys($row), self::HEAVY));
        }
    }

    /** RAHA-137: counting or listing never downloads diagnosis, salary or applicant contact for every request. */
    public function test_the_whole_list_carries_no_health_social_or_applicant_details(): void
    {
        foreach ($this->asRole('admin')->getJson('/api/v1/cases?includeArchived=1')->assertOk()->json('data') as $row) {
            foreach (['medical', 'social', 'applicant', 'mobile'] as $k) {
                $this->assertArrayNotHasKey($k, $row, $row['id'].' '.$k);
            }
        }
    }

    /** RAHA-157: the providers and services lists get their open-request counts without downloading the requests. */
    public function test_open_request_counts_per_provider_and_service(): void
    {
        $r = $this->asRole('admin')->getJson('/api/v1/cases/active-counts')->assertOk();
        $open = RahaCase::query()->whereNotIn('status', ['archived', 'rejected']);
        $this->assertSame($open->clone()->whereNotNull('provider_id')->count(), array_sum($r->json('data.providers')));
        $this->assertSame($open->clone()->whereNotNull('service')->count(), array_sum($r->json('data.services')));
        $one = RahaCase::query()->whereNotIn('status', ['archived', 'rejected'])->whereNotNull('provider_id')->first();
        if ($one) {
            $this->assertSame($open->clone()->where('provider_id', $one->provider_id)->count(), $r->json('data.providers.'.$one->provider_id));
        }
        $this->assertCount(2, $r->json('data'));
    }

    /** RAHA-157: a provider's own requests come a page at a time, with the assignment date, appointment and invoice its tabs show. */
    public function test_a_provider_filter_pages_that_providers_requests_with_the_fields_its_tabs_need(): void
    {
        $pid = \Illuminate\Support\Facades\DB::table('providers')->value('id');
        $this->assertNotNull($pid);
        RahaCase::query()->orderBy('id')->first()->forceFill(['provider_id' => $pid])->save();
        $r = $this->asRole('admin')->getJson('/api/v1/cases?includeArchived=1&page=1&perPage=10&providerId='.$pid)->assertOk();
        $this->assertSame(RahaCase::query()->where('provider_id', $pid)->count(), $r->json('meta.total'));
        foreach ($r->json('data') as $row) {
            $this->assertSame($pid, $row['providerId']);
            $this->assertSame([], array_intersect(array_keys($row), self::HEAVY));
        }
        // Without the filter a row stays slim: no appointment location or invoice travels in the general list.
        foreach ($this->getJson('/api/v1/cases?includeArchived=1&page=1&perPage=50')->json('data') as $row) {
            $this->assertArrayNotHasKey('appointment', $row);
            $this->assertArrayNotHasKey('invoice', $row);
        }
    }

    public function test_assignable_requests_are_listed_by_the_server_with_id_beneficiary_and_service_only(): void
    {
        $names = RahaCase::query()->where('status', 'preliminary_approved')->pluck('service')->unique()->values()->all() ?: ['x'];
        $r = $this->asRole('manager')->getJson('/api/v1/cases/assignable?'.http_build_query(['services' => $names]))->assertOk();
        foreach ($r->json('data') as $row) {
            $this->assertSame(['id', 'beneficiary', 'service'], array_keys($row));
            $c = RahaCase::query()->find($row['id']);
            $this->assertSame('preliminary_approved', $c->status);
            $this->assertEmpty($c->finance);
            $this->assertFalse((bool) $c->quotation_required);
        }
        $this->getJson('/api/v1/cases/assignable')->assertStatus(422);
    }
}
