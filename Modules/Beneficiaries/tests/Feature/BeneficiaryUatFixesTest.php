<?php

namespace Modules\Beneficiaries\Tests\Feature;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Modules\Beneficiaries\Models\Beneficiary;
use Modules\Cases\Models\CaseReview;
use Modules\Cases\Models\RahaCase;
use Tests\TestCase;

/** UAT fixes RAHA-185/186/188/190/191 on the server side. */
class BeneficiaryUatFixesTest extends TestCase
{
    private function newBeneficiary(array $over = []): array
    {
        return array_merge([
            'firstName' => 'سلمى', 'fatherName' => 'محمد', 'grandName' => 'علي', 'familyName' => 'العمر', 'nationalId' => '1122334455', 'birthDate' => '1980-01-01',
            'gender' => 'أنثى', 'mobile' => '0551112223', 'email' => 'salma@example.com', 'city' => 'الرياض', 'district' => 'النرجس', 'address' => 'شارع 1',
        ], $over);
    }

    private function migration(string $file): object
    {
        return require base_path("database/migrations/{$file}.php");
    }

    private function openCaseOf(string $beneficiaryId): string
    {
        return (string) RahaCase::query()->where('beneficiary_id', $beneficiaryId)->where('status', '!=', 'archived')->orderByDesc('created_at')->value('id');
    }

    private function fileId(): string
    {
        return $this->post('/api/v1/uploads', ['file' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    }

    // ---- RAHA-185: each request line shows its own medical reviewer and recommendation ----

    public function test_each_request_carries_its_own_latest_medical_review(): void
    {
        $mk = fn (string $case, string $by, string $rec, string $at, string $stage = 'medical') => CaseReview::query()->create([
            'id' => 'r-'.md5($case.$by.$at), 'case_id' => $case, 'stage' => $stage, 'decision' => 'مناسب طبيًا', 'by' => $by, 'by_id' => 'x', 'at' => $at,
            'fields' => ['recommendation' => $rec, 'opinion' => 'رأي سري'],
        ]);
        $mk('REQ-000113', 'د. نورة القحطاني', 'تقديم الخدمة', '2026-01-01 10:00:00');
        $mk('REQ-000113', 'د. خالد المطيري', 'تقديم الخدمة بعد التقييم', '2026-01-02 10:00:00'); // later review wins
        $mk('REQ-000114', 'د. هالة السبيعي', 'يحتاج متابعة', '2026-01-01 10:00:00');
        $mk('REQ-000114', 'الباحثة', 'غير طبية', '2026-02-01 10:00:00', 'social'); // other stages never count

        $rows = collect($this->asRole('medical')->getJson('/api/v1/beneficiaries/BEN-0001/requests')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(['by' => 'د. خالد المطيري', 'decision' => 'مناسب طبيًا', 'recommendation' => 'تقديم الخدمة بعد التقييم'], collect($rows['REQ-000113']['medicalReview'])->except('at')->all());
        $this->assertSame('د. هالة السبيعي', $rows['REQ-000114']['medicalReview']['by']);
        $this->assertSame('يحتاج متابعة', $rows['REQ-000114']['medicalReview']['recommendation']);
        $this->assertArrayNotHasKey('opinion', $rows['REQ-000114']['medicalReview']);
    }

    public function test_medical_review_is_only_sent_with_the_medical_permission(): void
    {
        CaseReview::query()->create(['id' => 'r-x', 'case_id' => 'REQ-000113', 'stage' => 'medical', 'decision' => 'مناسب طبيًا', 'by' => 'د. س', 'by_id' => 'x', 'at' => now(), 'fields' => ['recommendation' => 'ت']]);
        $row = collect($this->asRole('auditor')->getJson('/api/v1/beneficiaries/BEN-0001/requests')->assertOk()->json('data'))->firstWhere('id', 'REQ-000113');
        $this->assertArrayNotHasKey('medicalReview', $row);
        $this->assertArrayNotHasKey('medical', $row);
    }

    // ---- RAHA-186: nationality follows the ID ----

    public function test_staff_creation_derives_nationality_from_the_id_and_ignores_the_sent_value(): void
    {
        $this->asRole('admin');
        $this->postJson('/api/v1/beneficiaries', $this->newBeneficiary(['nationalId' => '2000000006', 'nationality' => 'سعودي']))->assertCreated()
            ->assertJsonPath('data.nationality', 'غير سعودي');
        $this->postJson('/api/v1/beneficiaries', $this->newBeneficiary(['nationalId' => '1000000008', 'nationality' => 'غير سعودي']))->assertCreated()
            ->assertJsonPath('data.nationality', 'سعودي');
        $this->postJson('/api/v1/beneficiaries', $this->newBeneficiary(['nationalId' => '1122334459']))->assertCreated()->assertJsonPath('data.nationality', 'سعودي');
    }

    public function test_update_rederives_nationality_when_the_id_changes_and_ignores_a_sent_nationality(): void
    {
        $this->asRole('admin');
        $this->putJson('/api/v1/beneficiaries/BEN-0001', ['nationalId' => '2000000006', 'nationality' => 'سعودي'])->assertOk()->assertJsonPath('data.nationality', 'غير سعودي');
        $this->putJson('/api/v1/beneficiaries/BEN-0001', ['city' => 'جدة', 'nationality' => 'سعودي'])->assertOk()->assertJsonPath('data.nationality', 'غير سعودي');
        $this->putJson('/api/v1/beneficiaries/BEN-0001', ['nationalId' => '1000000008'])->assertOk()->assertJsonPath('data.nationality', 'سعودي');
    }

    public function test_self_registration_of_an_iqama_holder_is_non_saudi_and_a_national_is_saudi(): void
    {
        $reg = fn (string $type, string $id) => $this->postJson('/api/v1/auth/beneficiary/register', ['email' => 'family@example.com', 'firstName' => 'تجربة', 'familyName' => 'هوية', 'idType' => $type, 'idNumber' => $id, 'password' => 'Xk9#mQ2vLp7!'])->assertCreated();
        $reg('إقامة', '2000000006');
        $reg('هوية وطنية', '1000000008');
        $this->assertSame('غير سعودي', Beneficiary::query()->where('national_id', '2000000006')->value('nationality'));
        $this->assertSame('سعودي', Beneficiary::query()->where('national_id', '1000000008')->value('nationality'));
    }

    public function test_self_profile_cannot_override_the_derived_nationality(): void
    {
        DB::table('beneficiaries')->where('id', 'BEN-0001')->update(['national_id' => '2000000006']);
        $this->asRole('beneficiary')->putJson('/api/v1/me/profile', ['firstName' => 'أحمد', 'familyName' => 'محمد', 'nationality' => 'سعودي'])->assertOk();
        $this->assertSame('غير سعودي', Beneficiary::find('BEN-0001')->nationality);
    }

    public function test_nationality_derivation_helper(): void
    {
        $this->assertSame('سعودي', Beneficiary::nationalityFor('1000000008'));
        $this->assertSame('غير سعودي', Beneficiary::nationalityFor(' 2000000006'));
        $this->assertNull(Beneficiary::nationalityFor('3000000000'));
        $this->assertNull(Beneficiary::nationalityFor(null));
    }

    public function test_data_migration_fills_only_empty_nationalities_and_is_idempotent(): void
    {
        $row = fn (string $id, string $nid, ?string $nat) => DB::table('beneficiaries')->insert(['id' => $id, 'first_name' => 'ت', 'family_name' => 'ت', 'national_id' => $nid, 'nationality' => $nat, 'city' => 'x', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $row('BEN-M1', '2111111111', '');
        $row('BEN-M2', '1111111111', '');
        $row('BEN-M3', '2222222222', 'سعودي'); // set by the old bug: never overwritten by this migration
        $row('BEN-M4', '3333333333', '');       // neither 1 nor 2: nothing to derive
        $m = $this->migration('2026_12_15_000200_fill_empty_beneficiary_nationality_from_id');
        $m->up();
        $m->up();
        $nat = fn (string $id) => DB::table('beneficiaries')->where('id', $id)->value('nationality');
        $this->assertSame('غير سعودي', $nat('BEN-M1'));
        $this->assertSame('سعودي', $nat('BEN-M2'));
        $this->assertSame('سعودي', $nat('BEN-M3'));
        $this->assertSame('', $nat('BEN-M4'));
    }

    // ---- RAHA-188: server paging ----

    public function test_unpaged_list_keeps_its_old_shape(): void
    {
        $res = $this->asRole('auditor')->getJson('/api/v1/beneficiaries')->assertOk();
        $this->assertArrayNotHasKey('meta', $res->json());
        $this->assertGreaterThan(3, count($res->json('data')));
    }

    public function test_pages_add_up_to_the_unpaged_list_in_the_same_order(): void
    {
        $this->asRole('auditor');
        $all = array_column($this->getJson('/api/v1/beneficiaries')->json('data'), 'id');
        $ids = [];
        $first = $this->getJson('/api/v1/beneficiaries?page=1&perPage=3')->assertOk();
        $meta = $first->json('meta');
        $this->assertSame(['total' => count($all), 'page' => 1, 'perPage' => 3, 'lastPage' => (int) ceil(count($all) / 3)], $meta);
        for ($p = 1; $p <= $meta['lastPage']; $p++) {
            $page = $this->getJson("/api/v1/beneficiaries?page=$p&perPage=3")->assertOk();
            $this->assertLessThanOrEqual(3, count($page->json('data')));
            $ids = array_merge($ids, array_column($page->json('data'), 'id'));
        }
        $this->assertSame($all, $ids);
        $row = collect($first->json('data'))->first();
        $this->assertArrayHasKey('requests', $row);
        $this->assertArrayHasKey('lastRequest', $row);
        // A page beyond the end is clamped to the last one.
        $this->getJson('/api/v1/beneficiaries?page=999&perPage=3')->assertOk()->assertJsonPath('meta.page', $meta['lastPage']);
    }

    public function test_page_size_is_capped_at_100(): void
    {
        $this->asRole('auditor')->getJson('/api/v1/beneficiaries?page=1&perPage=101')->assertStatus(422);
        $this->getJson('/api/v1/beneficiaries?page=1&perPage=100')->assertOk()->assertJsonPath('meta.perPage', 100);
        $this->getJson('/api/v1/beneficiaries?page=0')->assertStatus(422);
        $this->getJson('/api/v1/beneficiaries?page=1&sort=evil')->assertStatus(422);
    }

    public function test_search_city_status_and_sort_run_on_the_server(): void
    {
        $this->asRole('auditor');
        $all = collect($this->getJson('/api/v1/beneficiaries')->json('data'));
        $one = $all->firstWhere('id', 'BEN-0001');
        $find = fn (array $q) => collect($this->getJson('/api/v1/beneficiaries?page=1&perPage=100&'.http_build_query($q))->assertOk()->json('data'));

        $this->assertContains('BEN-0001', $find(['q' => 'BEN-0001'])->pluck('id')->all());
        $this->assertSame(['BEN-0001'], $find(['q' => $one['nationalId']])->pluck('id')->all());
        $this->assertContains('BEN-0001', $find(['q' => $one['mobile']])->pluck('id')->all());
        $word = explode(' ', $one['name'])[0];
        $byName = $find(['q' => $word]);
        $this->assertContains('BEN-0001', $byName->pluck('id')->all());
        $this->assertSame($all->filter(fn ($b) => str_contains($b['name'], $word) || str_contains($b['id'].$b['nationalId'].$b['mobile'], $word))->count(), $byName->count());
        $this->assertSame(0, $find(['q' => 'لا-يوجد-أحد-بهذا'])->count());
        $this->assertSame(1, $this->getJson('/api/v1/beneficiaries?page=1&q=BEN-0001')->json('meta.total'));

        $city = $one['city'];
        $this->assertSame($all->where('city', $city)->count(), $find(['city' => $city])->count());
        $this->assertSame($all->where('status', 'active')->count(), $find(['status' => 'active'])->count());
        $this->assertSame($all->where('city', $city)->where('status', 'active')->count(), $find(['city' => $city, 'status' => 'active'])->count());

        $byRequests = $find(['sort' => 'requests'])->pluck('requests')->all();
        $sorted = $byRequests;
        rsort($sorted);
        $this->assertSame($sorted, $byRequests);
        $this->assertSame('BEN-0001', $find(['sort' => 'requests'])->first()['id']);
        $names = $find(['sort' => 'name'])->pluck('name')->all();
        $this->assertSame(count($all), count($names));
        $this->assertContains($city, $this->getJson('/api/v1/beneficiaries?page=1&perPage=2')->json('cities'));
    }

    public function test_search_never_reveals_hidden_identifiers_to_a_masked_viewer(): void
    {
        $this->asRole('medical');
        $this->getJson('/api/v1/beneficiaries?page=1&q=1087654321')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/beneficiaries?page=1&q=0501234567')->assertOk()->assertJsonPath('meta.total', 0);
        $res = $this->getJson('/api/v1/beneficiaries?page=1&q=BEN-0001')->assertOk()->assertJsonPath('meta.total', 1);
        $this->assertTrue($res->json('data.0.masked'));
        $this->assertStringContainsString('•', $res->json('data.0.nationalId'));
    }

    public function test_assigned_scope_pages_only_its_own_beneficiaries_and_cities(): void
    {
        $res = $this->asRole('team')->getJson('/api/v1/beneficiaries?page=1&perPage=1')->assertOk();
        $this->assertSame(2, $res->json('meta.total'));
        $this->assertSame(2, $res->json('meta.lastPage'));
        $all = array_merge($res->json('data'), $this->getJson('/api/v1/beneficiaries?page=2&perPage=1')->json('data'));
        $this->assertEqualsCanonicalizing(['BEN-0001', 'BEN-00434'], array_column($all, 'id'));
        $this->assertSame(2, collect($all)->firstWhere('id', 'BEN-0001')['requests']);
        $this->getJson('/api/v1/beneficiaries?page=1&q=BEN-00438')->assertOk()->assertJsonPath('meta.total', 0);
        $this->asRole('provider')->getJson('/api/v1/beneficiaries?page=1')->assertForbidden();
        $this->asRole('beneficiary')->getJson('/api/v1/beneficiaries?page=1')->assertForbidden();
    }

    // ---- RAHA-190: the upload must name a known type and a request of that beneficiary ----

    public function test_staff_upload_validates_document_type_and_request_ownership(): void
    {
        $this->asRole('admin');
        $case = $this->openCaseOf('BEN-0001');
        $url = "/api/v1/cases/$case/documents";
        $this->postJson($url, ['uploadId' => $this->fileId(), 'category' => 'x', 'docType' => 'not_a_type'])->assertStatus(422);
        $this->postJson($url, ['uploadId' => $this->fileId(), 'category' => 'x', 'beneficiaryId' => 'BEN-00434'])->assertStatus(422)->assertJsonPath('message', 'هذا الطلب لا يخص هذا المستفيد.');
        $this->postJson($url, ['uploadId' => $this->fileId(), 'category' => 'التقرير الطبي', 'docType' => 'medical_report', 'beneficiaryId' => 'BEN-0001'])
            ->assertCreated()->assertJsonPath('data.docType', 'medical_report');
        $this->postJson('/api/v1/cases/REQ-NOPE/documents', ['uploadId' => $this->fileId(), 'category' => 'x'])->assertForbidden();
    }

    // ---- RAHA-191: the auditor only reads beneficiaries ----

    public function test_the_auditor_role_no_longer_holds_the_three_write_permissions(): void
    {
        $perms = DB::table('roles')->where('id', 'auditor')->value('permissions');
        $perms = json_decode($perms, true);
        foreach (['beneficiaries.edit', 'beneficiaries.createRequest', 'beneficiaries.documents.upload'] as $code) {
            $this->assertArrayNotHasKey($code, $perms, $code);
        }
        foreach (['beneficiaries.view', 'beneficiaries.viewSensitive', 'beneficiaries.notes.create', 'beneficiaries.documents.view'] as $code) {
            $this->assertArrayHasKey($code, $perms, $code);
        }
        $seed = collect(json_decode(file_get_contents(base_path('database/seed-data/users.json')), true)['legacyPermissions']['auditor']);
        $this->assertEmpty($seed->intersect(['beneficiaries.edit', 'beneficiaries.createRequest', 'beneficiaries.documents.upload']));
        $roles = $this->asRole('auditor')->getJson('/api/v1/auth/me')->assertOk()->json('user.permissions') ?? [];
        $this->assertArrayNotHasKey('beneficiaries.edit', $roles);
    }

    public function test_the_auditor_is_refused_on_every_write_call(): void
    {
        $case = $this->openCaseOf('BEN-0001');
        $upload = $this->asRole('auditor')->fileId(); // POST uploads only stores a file; it grants nothing
        $this->asRole('auditor')->putJson('/api/v1/beneficiaries/BEN-0001', ['city' => 'جدة'])->assertForbidden();
        $this->assertNotSame('جدة', Beneficiary::find('BEN-0001')->city);
        $before = RahaCase::query()->count();
        $this->postJson('/api/v1/beneficiaries/BEN-0001/requests', ['serviceId' => 'SRV-012', 'description' => 'نقل'])->assertForbidden();
        $this->assertSame($before, RahaCase::query()->count());
        $this->postJson("/api/v1/cases/$case/documents", ['uploadId' => $upload, 'category' => 'أخرى'])->assertForbidden();
        $this->assertDatabaseMissing('case_documents', ['case_id' => $case, 'name' => 'a.pdf']);
        $this->assertNull(DB::table('uploads')->where('id', $upload)->value('attached_at'));
        // Reading stays open.
        $this->getJson('/api/v1/beneficiaries/BEN-0001')->assertOk();
        $this->getJson('/api/v1/beneficiaries/BEN-0001/documents')->assertOk();
    }

    public function test_the_other_roles_keep_their_write_permissions(): void
    {
        $this->asRole('manager')->putJson('/api/v1/beneficiaries/BEN-0001', ['city' => 'جدة'])->assertOk();
        $this->asRole('manager')->postJson('/api/v1/beneficiaries/BEN-0001/requests', ['serviceId' => 'SRV-012', 'description' => 'نقل'])->assertCreated();
        $this->asRole('admin');
        $this->postJson('/api/v1/cases/'.$this->openCaseOf('BEN-0001').'/documents', ['uploadId' => $this->fileId(), 'category' => 'أخرى'])->assertCreated();
    }

    public function test_the_data_fix_removes_the_grants_from_an_existing_auditor_role_only_and_is_idempotent(): void
    {
        $role = fn (string $id) => json_decode((string) DB::table('roles')->where('id', $id)->value('permissions'), true);
        // Simulate a database seeded before the decision.
        $old = $role('auditor') + ['beneficiaries.edit' => 'ALL', 'beneficiaries.createRequest' => 'ALL', 'beneficiaries.documents.upload' => 'ALL'];
        DB::table('roles')->where('id', 'auditor')->update(['permissions' => json_encode($old)]);
        $managerBefore = $role('manager');
        $m = $this->migration('2026_12_15_000100_make_auditor_read_only_on_beneficiaries');
        $m->up();
        $once = $role('auditor');
        $m->up();
        $this->assertSame($once, $role('auditor'));
        foreach (['beneficiaries.edit', 'beneficiaries.createRequest', 'beneficiaries.documents.upload'] as $code) {
            $this->assertArrayNotHasKey($code, $once);
        }
        $this->assertSame(array_diff_key($old, array_flip(['beneficiaries.edit', 'beneficiaries.createRequest', 'beneficiaries.documents.upload'])), $once);
        $this->assertSame($managerBefore, $role('manager'));
        $this->assertSame(1, DB::table('roles')->where('id', 'auditor')->count());
        $this->assertInstanceOf(User::class, User::find('u2'));
    }
}
