<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\User;
use App\Support\Activity\Activity;
use Tests\TestCase;

/** RAHA-121: notification choices live on the account, follow the user to any device, and the server honours them. */
class NotificationPreferencesTest extends TestCase
{
    private function note(string $title, ?string $category): Notification
    {
        return Activity::notify(['title' => $title, 'roles' => ['auditor'], 'link' => ['to' => '/dashboard'], 'category' => $category]);
    }

    public function test_defaults_then_saved_choices_are_stored_on_the_account(): void
    {
        $this->asRole('auditor')->getJson('/api/v1/auth/notification-preferences')->assertOk()
            ->assertJsonPath('data', ['newTasks' => true, 'returns' => true, 'assignments' => true, 'sound' => false]);
        $this->putJson('/api/v1/auth/notification-preferences', ['newTasks' => false, 'sound' => true])->assertOk()
            ->assertJsonPath('data', ['newTasks' => false, 'returns' => true, 'assignments' => true, 'sound' => true]);
        $this->assertSame(false, User::find('u2')->notification_prefs['newTasks']);
        $this->putJson('/api/v1/auth/notification-preferences', ['returns' => 'maybe'])->assertStatus(422);
    }

    public function test_the_choices_follow_the_user_to_another_device(): void
    {
        $this->asRole('auditor')->putJson('/api/v1/auth/notification-preferences', ['newTasks' => false, 'sound' => true])->assertOk();
        $token = $this->postJson('/api/v1/auth/login', ['identity' => 'auditor', 'password' => 'demo1234', 'type' => 'staff'])->assertOk()->json('token');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/notification-preferences')->assertOk()
            ->assertJsonPath('data.newTasks', false)->assertJsonPath('data.sound', true);
    }

    public function test_the_server_does_not_send_a_category_the_user_switched_off(): void
    {
        $this->note('مهمة جديدة', 'new_task');
        $this->note('طلب أعيد', 'returned');
        $this->note('إسناد', 'assignment');
        $this->note('إشعار عام', null);
        $titles = fn () => collect($this->getJson('/api/v1/notifications')->assertOk()->json('data'))->pluck('title');

        $this->asRole('auditor');
        $this->assertTrue($titles()->contains('مهمة جديدة'));
        $this->putJson('/api/v1/auth/notification-preferences', ['newTasks' => false, 'returns' => false])->assertOk();
        $t = $titles();
        $this->assertFalse($t->contains('مهمة جديدة'));
        $this->assertFalse($t->contains('طلب أعيد'));
        $this->assertTrue($t->contains('إسناد'));
        $this->assertTrue($t->contains('إشعار عام'), 'uncategorised notifications are never hidden');
    }

    public function test_every_kind_of_account_that_opens_settings_gets_its_preferences_not_a_404(): void
    {
        foreach (['admin', 'provider', 'manager', 'finance'] as $role) {
            $this->asRole($role)->getJson('/api/v1/auth/notification-preferences')->assertOk()
                ->assertJsonPath('data.newTasks', true)->assertJsonPath('data.sound', false);
        }
        $this->getJson('/api/v1/auth/notification-preferences')->assertOk(); // still the last user
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', '')->getJson('/api/v1/auth/notification-preferences')->assertStatus(401);
    }
}
