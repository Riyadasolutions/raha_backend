<?php

namespace Modules\Reports\Tests\Feature;

use Modules\Cases\Models\RahaCase;
use Tests\TestCase;

/** The executive dashboard counts without downloading requests, and the monitoring list pages server-side. */
class ExecutiveMonitoringPagingTest extends TestCase
{
    private const HEAVY = ['medical', 'social', 'applicant', 'recipient', 'documents', 'activities', 'comments', 'reviews', 'tasks', 'description'];

    public function test_counts_section_returns_every_count_and_no_request_data(): void
    {
        $counts = $this->asRole('executive')->getJson('/api/v1/monitoring/executive?section=counts')->assertOk();
        $this->assertSame([], $counts->json('data'));
        $all = $this->getJson('/api/v1/monitoring/executive?section=all')->assertOk();
        $this->assertSame($all->json('counts'), $counts->json('counts'), 'same numbers as the full list');
        $this->assertSame(RahaCase::count(), $counts->json('counts.all'));
    }

    public function test_paged_rows_are_slim_filtered_on_the_server_and_counted(): void
    {
        $r = $this->asRole('executive')->getJson('/api/v1/monitoring/executive?section=all&page=1&perPage=4')->assertOk();
        $this->assertCount(min(4, RahaCase::count()), $r->json('data'));
        $this->assertSame(RahaCase::count(), $r->json('meta.total'));
        foreach ($r->json('data') as $row) {
            $this->assertSame([], array_intersect(array_keys($row), self::HEAVY), "{$row['id']} carries heavy keys");
            $this->assertArrayHasKey('monitor', $row);
            $this->assertArrayHasKey('stage', $row['monitor']);
        }
        $one = RahaCase::query()->first();
        $hit = $this->getJson('/api/v1/monitoring/executive?section=all&page=1&q='.urlencode($one->id))->assertOk();
        $this->assertContains($one->id, array_column($hit->json('data'), 'id'));
        $inProvider = $this->getJson('/api/v1/monitoring/executive?section=provider&page=1&perPage=100')->assertOk();
        $this->assertSame($inProvider->json('counts.provider'), $inProvider->json('meta.total'));
    }

    public function test_paging_and_counts_need_the_same_permission_as_before(): void
    {
        $this->asRole('auditor')->getJson('/api/v1/monitoring/executive?section=counts')->assertForbidden();
        $this->getJson('/api/v1/monitoring/executive?section=all&page=1')->assertForbidden();
        $this->asRole('executive')->getJson('/api/v1/monitoring/executive?section=nope')->assertStatus(422);
    }

    /** RAHA-157: "all" without page parameters is the first page of at most 100 rows, never every request. */
    public function test_all_without_page_parameters_is_capped_to_one_page(): void
    {
        $r = $this->asRole('executive')->getJson('/api/v1/monitoring/executive?section=all')->assertOk();
        $this->assertSame(100, $r->json('meta.perPage'));
        $this->assertLessThanOrEqual(100, count($r->json('data')));
        $this->assertNull($this->getJson('/api/v1/monitoring/executive?section=counts')->json('meta'));
    }
}
