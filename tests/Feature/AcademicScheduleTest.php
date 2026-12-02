<?php

namespace Tests\Feature;

use App\Models\AcademicOffering;
use App\Models\AcademicSchedule;
use App\Models\Institution;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AcademicScheduleTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/academic-schedules';

    private function context(string $suffix = 'A'): array
    {
        $institution = Institution::create([
            'name' => 'Instituto Horarios '.$suffix,
            'code' => 'HOR-'.$suffix,
            'type' => 'institute',
            'is_active' => true,
        ]);

        $unitId = DB::table('academic_units')->insertGetId([
            'institution_id' => $institution->id,
            'name' => 'Base de Datos '.$suffix,
            'code' => 'UNIT-'.$suffix,
            'is_active' => true,
        ]);

        $periodId = DB::table('academic_periods')->insertGetId([
            'institution_id' => $institution->id,
            'name' => 'Periodo 2026 '.$suffix,
            'code' => 'PER-'.$suffix,
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
        ]);

        $campusId = DB::table('campuses')->insertGetId([
            'institution_id' => $institution->id,
            'name' => 'Sede '.$suffix,
            'code' => 'SED-'.$suffix,
        ]);

        $offering = AcademicOffering::create([
            'academic_unit_id' => $unitId,
            'academic_period_id' => $periodId,
            'campus_id' => $campusId,
            'section' => 'A',
            'capacity' => 30,
            'is_active' => true,
        ]);

        return [
            'institution' => $institution,
            'offering' => $offering,
        ];
    }

    private function login(
        array $context,
        string $role = 'institution_admin'
    ): void {
        $user = User::factory()->create();

        $user->institutions()->attach(
            $context['institution']->id,
            [
                'is_active' => true,
                'role' => $role,
            ]
        );

        $this->actingAs($user);
        $this->withHeader(
            'X-Institution-Id',
            (string) $context['institution']->id
        );
    }

    private function payload(
        array $context,
        array $changes = []
    ): array {
        return array_merge([
            'academic_offering_id' => $context['offering']->id,
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '10:00',
            'classroom' => 'Aula 101',
        ], $changes);
    }

    private function schedule(array $context): AcademicSchedule
    {
        return AcademicSchedule::create(
            $this->payload($context, [
                'start_time' => '08:00:00',
                'end_time' => '10:00:00',
            ])
        );
    }

    public function test_admin_can_create_schedule(): void
    {
        $a = $this->context();
        $this->login($a);

        $this->postJson(self::ENDPOINT, $this->payload($a))
            ->assertCreated()
            ->assertJsonPath('success', true);

        $this->assertDatabaseCount('academic_schedules', 1);
    }

    public function test_guest_cannot_access_schedules(): void
    {
        $this->getJson(self::ENDPOINT)
            ->assertUnauthorized();
    }

    public function test_invalid_day_is_rejected(): void
    {
        $a = $this->context();
        $this->login($a);

        $this->postJson(
            self::ENDPOINT,
            $this->payload($a, ['day_of_week' => 8])
        )->assertUnprocessable()
            ->assertJsonValidationErrors('day_of_week');
    }

    public function test_invalid_time_range_is_rejected(): void
    {
        $a = $this->context();
        $this->login($a);

        $this->postJson(
            self::ENDPOINT,
            $this->payload($a, ['end_time' => '07:00'])
        )->assertUnprocessable()
            ->assertJsonValidationErrors('end_time');
    }

    public function test_duplicate_schedule_is_rejected(): void
    {
        $a = $this->context();
        $this->login($a);
        $this->schedule($a);

        $this->postJson(self::ENDPOINT, $this->payload($a))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('start_time');

        $this->assertDatabaseCount('academic_schedules', 1);
    }

    public function test_overlapping_schedule_is_rejected(): void
    {
        $a = $this->context();
        $this->login($a);
        $this->schedule($a);

        $this->postJson(
            self::ENDPOINT,
            $this->payload($a, [
                'start_time' => '09:00',
                'end_time' => '11:00',
            ])
        )->assertUnprocessable()
            ->assertJsonValidationErrors('start_time');
    }

    public function test_adjacent_schedule_is_allowed(): void
    {
        $a = $this->context();
        $this->login($a);
        $this->schedule($a);

        $this->postJson(
            self::ENDPOINT,
            $this->payload($a, [
                'start_time' => '10:00',
                'end_time' => '12:00',
            ])
        )->assertCreated();
    }

    public function test_index_is_isolated_by_institution(): void
    {
        $a = $this->context('A');
        $b = $this->context('B');

        $own = $this->schedule($a);
        $this->schedule($b);
        $this->login($a);

        $this->getJson(self::ENDPOINT)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $own->id);
    }

    public function test_foreign_schedule_cannot_be_viewed(): void
    {
        $a = $this->context('A');
        $b = $this->context('B');

        $foreign = $this->schedule($b);
        $this->login($a);

        $this->getJson(self::ENDPOINT.'/'.$foreign->id)
            ->assertNotFound();
    }

    public function test_foreign_offering_is_rejected(): void
    {
        $a = $this->context('A');
        $b = $this->context('B');
        $this->login($a);

        $this->postJson(self::ENDPOINT, $this->payload($b))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('academic_offering_id');
    }

    public function test_inactive_offering_is_rejected(): void
    {
        $a = $this->context();
        $a['offering']->update(['is_active' => false]);
        $this->login($a);

        $this->postJson(self::ENDPOINT, $this->payload($a))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('academic_offering_id');
    }

    public function test_registrar_can_read_but_cannot_create(): void
    {
        $a = $this->context();
        $this->login($a, 'registrar');

        $this->getJson(self::ENDPOINT)->assertOk();

        $this->postJson(self::ENDPOINT, $this->payload($a))
            ->assertForbidden();
    }

    public function test_admin_can_edit_and_deactivate_schedule(): void
    {
        $a = $this->context();
        $this->login($a);
        $s = $this->schedule($a);
        $this->putJson(self::ENDPOINT.'/'.$s->id, $this->payload($a, ['start_time' => '10:00', 'end_time' => '12:00']))
            ->assertOk();
        $this->patchJson(self::ENDPOINT.'/'.$s->id.'/deactivate')->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertDatabaseCount('academic_schedules', 1);
    }

    private function secondOffering(array $a): AcademicOffering
    {
        $data = $a['offering']->only(['academic_unit_id', 'academic_period_id', 'campus_id', 'capacity', 'is_active']);
        return AcademicOffering::create([...$data, 'section' => 'B']);
    }

    public function test_room_overlap_is_rejected_across_offerings(): void
    {
        $a = $this->context();
        $this->login($a);
        $this->schedule($a);
        $b = $this->secondOffering($a);
        $this->postJson(self::ENDPOINT, $this->payload($a, [
            'academic_offering_id' => $b->id, 'classroom' => ' aula   101 ',
            'start_time' => '09:00', 'end_time' => '11:00',
        ]))->assertUnprocessable()->assertJsonValidationErrors('classroom');
        $this->postJson(self::ENDPOINT, $this->payload($a, [
            'academic_offering_id' => $b->id, 'classroom' => 'Aula 102',
        ]))->assertCreated();
    }

    public function test_foreign_schedule_cannot_be_edited_or_deactivated(): void
    {
        $a = $this->context('A'); $b = $this->context('B');
        $s = $this->schedule($b);
        $this->login($a);
        $this->putJson(self::ENDPOINT.'/'.$s->id, $this->payload($a))->assertNotFound();
        $this->patchJson(self::ENDPOINT.'/'.$s->id.'/deactivate')->assertNotFound();
    }

    public function test_registrar_cannot_edit_or_deactivate(): void
    {
        $a = $this->context(); $s = $this->schedule($a);
        $this->login($a, 'registrar');
        $this->putJson(self::ENDPOINT.'/'.$s->id, $this->payload($a))->assertForbidden();
        $this->patchJson(self::ENDPOINT.'/'.$s->id.'/deactivate')->assertForbidden();
    }

    private function generationPayload(AcademicSchedule $s, array $changes = []): array
    {
        return array_merge(['academic_schedule_id' => $s->id, 'start_date' => '2026-01-05', 'end_date' => '2026-01-19'], $changes);
    }

    public function test_sessions_are_generated_only_on_matching_weekdays_without_duplicates(): void
    {
        $a = $this->context(); $s = $this->schedule($a); $this->login($a);
        $payload = $this->generationPayload($s);
        $this->postJson('/api/class-sessions', $payload)->assertCreated()->assertJsonPath('created', 3);
        $this->postJson('/api/class-sessions', $payload)->assertOk()->assertJsonPath('created', 0)->assertJsonPath('existing', 3);
        $this->assertDatabaseCount('class_sessions', 3);
        $this->getJson('/api/class-sessions')->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.session_date', '2026-01-05');
    }

    public function test_generation_rejects_invalid_period_and_weekday(): void
    {
        $a = $this->context(); $s = $this->schedule($a); $this->login($a);
        $this->postJson('/api/class-sessions', $this->generationPayload($s, ['start_date' => '2025-12-29']))
            ->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $this->postJson('/api/class-sessions', $this->generationPayload($s, ['start_date' => '2026-01-06', 'end_date' => '2026-01-06']))
            ->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $this->assertDatabaseCount('class_sessions', 0);
    }

    public function test_sessions_are_isolated_and_foreign_generation_is_rejected(): void
    {
        $a = $this->context('A'); $b = $this->context('B');
        $own = $this->schedule($a); $foreign = $this->schedule($b);
        $this->login($b);
        $id = $this->postJson('/api/class-sessions', $this->generationPayload($foreign))->assertCreated()->json('data.0.id');
        $this->login($a);
        $this->postJson('/api/class-sessions', $this->generationPayload($own))->assertCreated();
        $this->getJson('/api/class-sessions')->assertOk()->assertJsonCount(3, 'data');
        $this->getJson('/api/class-sessions/'.$id)->assertNotFound();
        $this->putJson('/api/class-sessions/'.$id, ['status' => 'completed'])->assertNotFound();
        $this->postJson('/api/class-sessions', $this->generationPayload($foreign))->assertUnprocessable();
    }

    public function test_session_history_is_preserved_and_terminal_status_cannot_be_reopened(): void
    {
        $a = $this->context(); $s = $this->schedule($a); $this->login($a);
        $id = $this->postJson('/api/class-sessions', $this->generationPayload($s))->assertCreated()->json('data.0.id');
        $this->putJson('/api/class-sessions/'.$id, ['status' => 'completed', 'topic' => 'Introducción'])->assertOk();
        $this->putJson('/api/class-sessions/'.$id, ['status' => 'scheduled'])->assertStatus(409);
        $this->putJson(self::ENDPOINT.'/'.$s->id, $this->payload($a, ['start_time' => '10:00', 'end_time' => '12:00']))->assertStatus(409);
        $this->patchJson(self::ENDPOINT.'/'.$s->id.'/deactivate')->assertOk();
        $this->postJson('/api/class-sessions', $this->generationPayload($s))->assertUnprocessable();
        $this->assertDatabaseCount('class_sessions', 3);
    }

    public function test_registrar_can_read_sessions_but_not_generate_or_update(): void
    {
        $a = $this->context(); $s = $this->schedule($a); $this->login($a);
        $id = $this->postJson('/api/class-sessions', $this->generationPayload($s))->assertCreated()->json('data.0.id');
        $this->login($a, 'registrar');
        $this->getJson('/api/class-sessions')->assertOk();
        $this->getJson('/api/class-sessions/'.$id)->assertOk();
        $this->postJson('/api/class-sessions', $this->generationPayload($s))->assertForbidden();
        $this->putJson('/api/class-sessions/'.$id, ['status' => 'completed'])->assertForbidden();
    }

}
