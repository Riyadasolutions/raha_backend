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

    public function test_without_page_parameters_the_list_keeps_its_previous_shape(): void
    {
        $legacy = $this->asRole('admin')->getJson('/api/v1/cases?includeArchived=1')->assertOk();
        $this->assertNull($legacy->json('meta'));
        $this->assertCount(RahaCase::count(), $legacy->json('data'));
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
}
