<?php

namespace Modules\Visits\Tests\Feature;

/** Backend fix list v3, item 6: a visit cannot be completed before its scheduled date/time. */
class VisitBeforeScheduleTest extends VisitsTestCase
{
    public function test_completion_before_the_scheduled_time_is_refused_until_that_time_comes(): void
    {
        $this->visitCase();
        $v = $this->scheduled('provider', self::ID, 2 * self::DAY);
        foreach ([$this->iso(0), $this->iso(-3600)] as $at) {
            $this->asRole('provider')->postJson("/api/v1/visits/$v/complete", ['completedAt' => $at])->assertStatus(422)
                ->assertJsonPath('message', 'لا يمكن إكمال الزيارة قبل موعدها المجدول.');
        }
        $this->assertDatabaseHas('visit_records', ['id' => $v, 'status' => 'scheduled']);
        $this->travel(3)->days();
        $this->asRole('provider')->postJson("/api/v1/visits/$v/complete", ['completedAt' => $this->iso(-60)])->assertOk();
        $this->assertDatabaseHas('visit_records', ['id' => $v, 'status' => 'completed']);
    }

    public function test_completion_dated_before_the_scheduled_time_is_refused_even_when_that_time_has_passed(): void
    {
        $this->visitCase();
        $v = $this->scheduled('provider', self::ID, 3600);
        $this->travel(2)->hours();
        $this->asRole('provider')->postJson("/api/v1/visits/$v/complete", ['completedAt' => $this->iso(-2 * 3600 - 1800)])->assertStatus(422);
        $this->asRole('provider')->postJson("/api/v1/visits/$v/complete", ['completedAt' => $this->iso(-60)])->assertOk();
    }
}
