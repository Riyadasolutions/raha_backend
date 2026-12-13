<?php

namespace Modules\Cases\Services;

use App\Exceptions\DomainRuleException;
use App\Models\User;
use App\Support\Activity\Activity;
use App\Support\Permissions\PermissionResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Cases\Models\CaseActivity;
use Modules\Cases\Models\RahaCase;

/** Staff/provider case reads and small writes (front caseService list/get/getCaseTimeline/addComment/uploadInvoice). */
class CaseService
{
    public function __construct(private PermissionResolver $perms, private CaseAccess $access, private CaseRecorder $recorder) {}

    /** @param array{group?: string, q?: string, from?: string, to?: string, includeArchived?: bool, service?: string} $f */
    public function list(User $user, array $f = []): Collection
    {
        return $this->filtered($this->access->visibleCases($user, true), $user, $f);
    }

    /** Group filter, archived rule, search (national id only for staff who may see it), service and date range. */
    private function filtered(Collection $cases, User $user, array $f): Collection
    {
        $groups = WorkflowConfig::statusGroups();
        if (! empty($f['group']) && isset($groups[$f['group']])) {
            $cases = $cases->whereIn('status', $groups[$f['group']]['statuses']);
        } elseif (empty($f['includeArchived'])) {
            $cases = $cases->where('status', '!=', 'archived');
        }
        if (($q = trim((string) ($f['q'] ?? ''))) !== '') {
            // The national id is only searchable by staff who may see it (otherwise search would reveal it by probing).
            $sensitive = $user->isStaff() && $this->perms->has($user, 'beneficiaries.viewSensitive');
            $cases = $cases->filter(fn (RahaCase $c) => str_contains("{$c->id} {$c->beneficiary} {$c->service}".($sensitive ? " {$c->national_id}" : ''), $q));
        }
        if (! empty($f['excludeStatuses'])) {
            $skip = array_filter(array_map('trim', explode(',', (string) $f['excludeStatuses'])));
            $cases = $cases->reject(fn (RahaCase $c) => in_array($c->status, $skip, true));
        }
        if (! empty($f['service'])) {
            $cases = $cases->filter(fn (RahaCase $c) => $c->service === $f['service']);
        }
        if (! empty($f['providerId'])) {
            $cases = $cases->filter(fn (RahaCase $c) => $c->provider_id === $f['providerId']);
        }
        if (! empty($f['from'])) {
            $cases = $cases->filter(fn (RahaCase $c) => $c->created_at->toDateString() >= $f['from']);
        }
        if (! empty($f['to'])) {
            $cases = $cases->filter(fn (RahaCase $c) => $c->created_at->toDateString() <= $f['to']);
        }

        return $cases->values();
    }

    public const MAX_PER_PAGE = 100;

    /**
     * One page of slim rows plus ready-made counts per status group, in a few queries and a few KB.
     * Counts cover everything the user may see (not only the current filter), so tabs and cards need no list download.
     *
     * @return array{rows: array<int, array>, meta: array{total: int, page: int, perPage: int, lastPage: int}, counts: array<string, int>}
     */
    public function page(User $user, array $f, CaseProjector $projector): array
    {
        $visible = $this->access->visibleCasesWith($user, ['tasks']);
        $counts = ['all' => $visible->count()];
        foreach (WorkflowConfig::statusGroups() as $key => $g) {
            $counts[$key] = $visible->whereIn('status', $g['statuses'])->count();
        }
        $rows = $this->filtered($visible, $user, $f);
        $perPage = max(1, min(self::MAX_PER_PAGE, (int) ($f['perPage'] ?? 25)));
        $lastPage = max(1, (int) ceil($rows->count() / $perPage));
        $page = max(1, min($lastPage, (int) ($f['page'] ?? 1)));
        $slice = $rows->slice(($page - 1) * $perPage, $perPage)->values();

        return [
            'rows' => $slice->map(fn (RahaCase $c) => $user->isStaff() ? $projector->row($c, $user, ! empty($f['providerId'])) : $projector->forUser($c, $user, true))->all(),
            'meta' => ['total' => $rows->count(), 'page' => $page, 'perPage' => $perPage, 'lastPage' => $lastPage],
            'counts' => $counts,
        ];
    }

    /**
     * Open requests per provider and per service name (the counts shown on the providers and services lists), computed here so those
     * pages never download the requests. "Open" means not archived and not rejected.
     *
     * @return array{providers: array<string, int>, services: array<string, int>}
     */
    public function activeCounts(User $user): array
    {
        $open = $this->access->visibleCasesWith($user, ['tasks'])->reject(fn (RahaCase $c) => in_array($c->status, ['archived', 'rejected'], true));

        return [
            'providers' => $open->filter(fn (RahaCase $c) => $c->provider_id)->countBy('provider_id')->all(),
            'services' => $open->filter(fn (RahaCase $c) => $c->service)->countBy('service')->all(),
        ];
    }

    /**
     * Requests the care manager can assign directly to a provider (approved in principle, no finance or quotation flow) for the given
     * service names: id, beneficiary and service only.
     *
     * @param  array<int, string>  $serviceNames
     * @return array<int, array{id: string, beneficiary: string, service: string}>
     */
    public function assignable(User $user, array $serviceNames): array
    {
        return $this->access->visibleCasesWith($user, ['tasks'])
            ->filter(fn (RahaCase $c) => $c->status === 'preliminary_approved' && ! $c->finance && ! $c->quotation_required && in_array($c->service, $serviceNames, true))
            ->take(self::MAX_PER_PAGE)
            ->map(fn (RahaCase $c) => ['id' => $c->id, 'beneficiary' => (string) $c->beneficiary, 'service' => (string) $c->service])->values()->all();
    }

    public function timeline(string $id, User $user): Collection
    {
        $c = $this->access->findAccessible($id, $user);
        $staff = $user->isStaff();

        return $c->activities->filter(fn (CaseActivity $a) => $staff ? $this->perms->has($user, 'workflow.history.view') : $a->visibility !== 'internal')->values();
    }

    public function addComment(string $id, User $user, string $text, string $visibility): RahaCase
    {
        return DB::transaction(function () use ($id, $user, $text, $visibility) {
            $c = RahaCase::query()->lockForUpdate()->with('tasks')->find($id);
            if (! $c || ! $user->isStaff() || ! $this->access->canAccessCase($c, $user)
                || ! $this->perms->has($user, $visibility === 'internal' ? 'comments.internal.create' : 'comments.beneficiary.create')) {
                throw DomainRuleException::forbidden('لا تملك صلاحية إضافة هذه الملاحظة.');
            }
            CaseAccess::assertMutable($c);
            if (trim($text) === '') {
                throw new DomainRuleException('اكتب الملاحظة أولًا.');
            }
            $this->recorder->addComment($c, trim($text), $user->name, $visibility, $user->id);
            $this->recorder->addActivity($c, $visibility === 'internal' ? 'أضيفت ملاحظة داخلية.' : 'أضيفت ملاحظة للمستفيد.', $user->name, $visibility, ['actorId' => $user->id]);
            Activity::emit('أضيفت ملاحظة', 'طلب', $id, $user);

            return $c->fresh();
        });
    }

    /** Gap fix: the mock only checked ownership/status; now also service.deliver, archived and a single invoice. */
    public function uploadInvoice(string $id, User $user, float $amount): RahaCase
    {
        return DB::transaction(function () use ($id, $user, $amount) {
            $c = RahaCase::query()->lockForUpdate()->find($id);
            if (! $c || ! $user->isProvider() || ! $user->provider_id || $c->provider_id !== $user->provider_id || ! in_array($c->status, ['completed', 'finance_review'], true)
                || ! $this->perms->has($user, 'service.deliver')) {
                throw new DomainRuleException('لا يمكن رفع فاتورة لهذا الطلب.');
            }
            if ($c->invoice) {
                throw new DomainRuleException('تم رفع فاتورة لهذا الطلب مسبقًا.');
            }
            if (! ($amount > 0)) {
                throw new DomainRuleException('أدخل مبلغًا صحيحًا.');
            }
            $c->forceFill(['invoice' => ['number' => 'INV-'.substr($id, 4), 'amount' => $amount, 'at' => now_iso(), 'status' => 'pending']])->save();
            $shown = rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.');
            $this->recorder->addActivity($c, "رفع مقدم الخدمة الفاتورة بمبلغ {$shown} ر.س", $user->name, 'internal', ['actorId' => $user->id]);
            Activity::emit('تم رفع فاتورة', 'طلب', $id, $user, ['title' => 'فاتورة جديدة من مقدم خدمة', 'body' => "{$id} — {$shown} ر.س", 'roles' => ['finance'], 'caseId' => $id, 'link' => CaseRecorder::link($id)]);

            return $c->fresh();
        });
    }
}
