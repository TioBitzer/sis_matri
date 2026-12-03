<?php

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PlatformOverviewTest extends TestCase
{
    use RefreshDatabase;

    private function platform(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['is_platform_admin' => true])->save();
        return $user;
    }

    private function institution(string $code, bool $active = true, string $type = 'institute'): Institution
    {
        return Institution::create(['name' => 'Centro '.$code, 'code' => $code, 'type' => $type, 'is_active' => $active]);
    }

    public function test_guest_cannot_access_platform_endpoints(): void
    {
        foreach (['/api/me/platform-access', '/api/platform/summary', '/api/platform/institutions'] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
    }

    public function test_capability_reports_only_current_user_flag(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/api/me/platform-access')
            ->assertOk()->assertExactJson(['data' => ['is_platform_admin' => false]]);
        $this->actingAs($this->platform())->getJson('/api/me/platform-access')
            ->assertOk()->assertExactJson(['data' => ['is_platform_admin' => true]]);
    }

    public function test_all_institution_roles_are_denied_global_data(): void
    {
        $institution = $this->institution('ROLE');
        foreach (['institution_admin', 'registrar', 'teacher', 'student', 'member'] as $role) {
            $user = User::factory()->create();
            $user->institutions()->attach($institution->id, ['role' => $role, 'is_active' => true]);
            $this->actingAs($user);
            foreach (['/api/platform/summary', '/api/platform/institutions'] as $url) {
                $this->getJson($url, ['X-Institution-Id' => (string) $institution->id])->assertForbidden();
            }
        }
    }

    public function test_platform_admin_lists_active_and_inactive_without_membership(): void
    {
        $a = $this->institution('A');
        $b = $this->institution('B', false);
        $this->actingAs($this->platform())->getJson('/api/platform/institutions')
            ->assertOk()->assertJsonPath('total', 2)->assertJsonPath('data.0.id', $a->id)
            ->assertJsonPath('data.1.id', $b->id)->assertJsonPath('data.1.is_active', false);
    }

    public function test_list_filters_paginates_and_validates(): void
    {
        $this->institution('A');
        $b = $this->institution('B', false, 'university');
        $this->actingAs($this->platform());
        $this->getJson('/api/platform/institutions?search=B&status=inactive&type=university&per_page=1')
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $b->id);
        $this->getJson('/api/platform/institutions?per_page=1&page=2')->assertOk()->assertJsonPath('data.0.id', $b->id);
        $this->getJson('/api/platform/institutions?per_page=101&status=unknown')->assertUnprocessable();
    }

    public function test_summary_counts_real_records_including_inactive_institutions(): void
    {
        $a = $this->institution('A');
        $b = $this->institution('B', false);
        DB::table('campuses')->insert(['institution_id' => $a->id, 'name' => 'Sede A']);
        $studentPerson = DB::table('people')->insertGetId(['institution_id' => $b->id, 'first_name' => 'Student', 'last_name' => 'Demo', 'document_type' => 'DNI', 'document_number' => '11111111']);
        $teacherPerson = DB::table('people')->insertGetId(['institution_id' => $a->id, 'first_name' => 'Teacher', 'last_name' => 'Demo', 'document_type' => 'DNI', 'document_number' => '22222222']);
        DB::table('students')->insert(['person_id' => $studentPerson, 'student_code' => 'P4-S']);
        DB::table('teachers')->insert(['person_id' => $teacherPerson, 'institution_id' => $a->id]);
        $this->actingAs($this->platform())->getJson('/api/platform/summary')->assertOk()
            ->assertJsonPath('data.institutions_total', 2)->assertJsonPath('data.institutions_active', 1)
            ->assertJsonPath('data.institutions_inactive', 1)->assertJsonPath('data.campuses_total', 1)
            ->assertJsonPath('data.students_total', 1)->assertJsonPath('data.teachers_total', 1)
            ->assertJsonPath('data.top_institutions.0.id', $b->id)
            ->assertJsonPath('data.top_institutions.0.students_count', 1)
            ->assertJsonPath('data.top_institutions.1.teachers_count', 1);
    }

    public function test_empty_summary_has_no_fabricated_ratio(): void
    {
        $this->actingAs($this->platform())->getJson('/api/platform/summary')->assertOk()
            ->assertJsonPath('data.institutions_total', 0)->assertJsonPath('data.students_per_teacher', null)
            ->assertJsonCount(0, 'data.top_institutions');
    }

    public function test_platform_access_does_not_bypass_tenant_membership(): void
    {
        $a = $this->institution('A');
        $this->actingAs($this->platform());
        $headers = ['X-Institution-Id' => (string) $a->id];
        $this->getJson('/api/platform/institutions', $headers)->assertOk();
        $this->getJson('/api/institutions', $headers)->assertForbidden();
        $this->getJson('/api/academic-offerings', $headers)->assertForbidden();
        $this->getJson('/api/me/institutions')->assertExactJson(['data' => []]);
    }
}
