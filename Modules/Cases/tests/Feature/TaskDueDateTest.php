<?php

namespace Modules\Cases\Tests\Feature;

use Modules\Cases\Models\CaseTask;
use Modules\Cases\Services\TaskService;
use Tests\TestCase;

/** RAHA-183: a task carries its due date (when a stage duration is configured) and the server says whether it is overdue. */
class TaskDueDateTest extends TestCase
{
    private function task(array $over = []): CaseTask
    {
        return new CaseTask(array_merge(['id' => 't1', 'case_id' => 'REQ-1', 'stage' => 'new', 'role' => 'auditor', 'status' => 'new', 'priority' => 'normal', 'history' => [], 'created_at' => now()->subDays(3)], $over));
    }

    public function test_an_open_task_past_its_due_date_is_overdue_and_sends_dueAt(): void
    {
        $row = TaskService::taskFront($this->task(['due_at' => now()->subHour()]));
        $this->assertTrue($row['overdue']);
        $this->assertSame('overdue', $row['viewStatus']);
        $this->assertArrayHasKey('dueAt', $row);
    }

    public function test_a_task_with_no_configured_duration_is_never_overdue(): void
    {
        $row = TaskService::taskFront($this->task());
        $this->assertFalse($row['overdue']);
        $this->assertArrayNotHasKey('dueAt', $row);
    }

    public function test_a_completed_task_is_not_overdue(): void
    {
        $this->assertFalse(TaskService::taskFront($this->task(['due_at' => now()->subHour(), 'status' => 'completed']))['overdue']);
    }
}
