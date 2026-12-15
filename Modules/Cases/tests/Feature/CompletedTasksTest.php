<?php

namespace Modules\Cases\Tests\Feature;

/** RAHA-194: a request the user just decided shows in «مكتملة» even though the next stage is not theirs to see. */
class CompletedTasksTest extends CasesTestCase
{
    public function test_a_decided_request_is_in_the_completed_list_of_the_decider_only(): void
    {
        $id = $this->submitAsBeneficiary();
        $this->claim('auditor', $id)->assertOk();
        $this->act('auditor', $id, 'audit_approve', ['confirmed' => true])->assertOk();

        $ids = fn (string $role) => collect($this->asRole($role)->getJson('/api/v1/tasks?view=completed')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertContains($id, $ids('auditor'));
        $this->assertNotContains($id, $ids('medical'));
        $this->assertNotContains($id, $ids('manager'));
        $row = collect($this->asRole('auditor')->getJson('/api/v1/tasks?view=completed')->json('data'))->firstWhere('id', $id);
        $this->assertArrayNotHasKey('medical', $row);
        $this->assertArrayNotHasKey('social', $row);
    }
}
