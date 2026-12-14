<?php

namespace Modules\Finance\Tests\Feature;

/** RAHA-163 / RAHA-166: a stopped service cannot be newly linked to a wallet or provider; toggle can name the wanted status. */
class StoppedServiceNotOfferedTest extends FinanceTestCase
{
    private function stop(string $id): void
    {
        $this->asRole('manager')->patchJson("/api/v1/services/$id/toggle", ['status' => 'inactive'])->assertOk()->assertJsonPath('data.status', 'inactive');
    }

    public function test_a_stopped_service_is_refused_for_a_new_wallet(): void
    {
        $this->stop('SRV-003');
        $this->asRole('finance')->postJson('/api/v1/wallets', ['nameAr' => 'محفظة اختبار', 'eligibleServiceIds' => ['SRV-003']])->assertStatus(422);
        $this->postJson('/api/v1/wallets', ['nameAr' => 'محفظة اختبار', 'eligibleServiceIds' => ['SRV-001']])->assertCreated();
    }

    public function test_a_stopped_service_is_refused_for_a_provider(): void
    {
        $have = \Illuminate\Support\Facades\DB::table('provider_service')->where('provider_id', 'PRV-0005')->pluck('service_id')->all();
        $free = \Modules\Catalog\Models\Service::query()->whereNotIn('id', $have)->value('id');
        $this->stop($free);
        $this->asRole('manager')->postJson('/api/v1/providers/PRV-0005/services', ['serviceId' => $free])->assertStatus(422);
    }

    public function test_toggle_with_a_named_status_is_idempotent(): void
    {
        $this->stop('SRV-003');
        $this->stop('SRV-003');
        $this->asRole('manager')->patchJson('/api/v1/services/SRV-003/toggle', ['status' => 'bad'])->assertStatus(422);
    }
}
