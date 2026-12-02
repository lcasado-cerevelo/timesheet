<?php

namespace Tests\Feature;

use App\Models\TimeEntry;
use App\Models\WeekDeclaration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsWorld;
use Tests\TestCase;

/**
 * «No trabajé esta semana»: solo consultores, solo semanas pasadas sin horas. Hoy en la prueba: miércoles 2026-10-21.
 * La semana va de lunes a domingo: la actual termina el 2026-10-25, la pasada el 2026-10-18 y la anterior el 2026-10-11.
 */
class WeekDeclarationTest extends TestCase
{
    use RefreshDatabase, BuildsWorld;

    public function test_a_consultant_marks_a_past_empty_week_and_can_undo_it(): void
    {
        $this->world();
        Sanctum::actingAs($this->worker);
        $this->getJson('/api/week-declarations')->assertOk()->assertExactJson([]);

        $this->postJson('/api/week-declarations', ['week_ending' => '2026-10-18'])->assertOk()->assertExactJson(['2026-10-18']);
        $this->postJson('/api/week-declarations', ['week_ending' => '2026-10-18'])->assertOk()->assertExactJson(['2026-10-18']);   // repetirlo no duplica
        $this->assertSame(1, WeekDeclaration::count());
        $this->getJson('/api/week-declarations')->assertExactJson(['2026-10-18']);

        $this->deleteJson('/api/week-declarations/2026-10-18')->assertOk()->assertExactJson([]);
        $this->assertSame(0, WeekDeclaration::count());
    }

    public function test_an_employee_cannot_mark_a_week_without_work(): void
    {
        $this->world(['worker_type' => 'employee']);
        Sanctum::actingAs($this->worker);
        $this->postJson('/api/week-declarations', ['week_ending' => '2026-10-18'])->assertStatus(422)->assertJsonValidationErrors('week_ending');
        $this->assertSame(0, WeekDeclaration::count());
    }

    public function test_only_finished_weeks_inside_the_allowed_range_without_hours_can_be_marked(): void
    {
        $this->world();
        Sanctum::actingAs($this->worker);
        // La semana en curso y las futuras no.
        $this->postJson('/api/week-declarations', ['week_ending' => '2026-10-25'])->assertStatus(422);
        $this->postJson('/api/week-declarations', ['week_ending' => '2026-11-01'])->assertStatus(422);
        // Una fecha que no es fin de semana (un martes) no.
        $this->postJson('/api/week-declarations', ['week_ending' => '2026-10-13'])->assertStatus(422);
        // Más atrás de lo que se permite llenar (8 semanas): no.
        $this->postJson('/api/week-declarations', ['week_ending' => '2026-08-23'])->assertStatus(422);
        // Una semana con horas no se puede marcar sin trabajo.
        $this->postJson('/api/entries', $this->entry(['work_date' => '2026-10-13']))->assertCreated();
        $this->postJson('/api/week-declarations', ['week_ending' => '2026-10-18'])->assertStatus(422)->assertJsonValidationErrors('week_ending');
        $this->assertSame(0, WeekDeclaration::count());
        // Otra semana pasada sin horas, sí.
        $this->postJson('/api/week-declarations', ['week_ending' => '2026-10-11'])->assertOk();
    }

    public function test_hours_in_a_marked_week_remove_the_mark(): void
    {
        $this->world();
        Sanctum::actingAs($this->worker);
        $this->postJson('/api/week-declarations', ['week_ending' => '2026-10-18'])->assertOk();
        $this->postJson('/api/week-declarations', ['week_ending' => '2026-10-11'])->assertOk();
        $this->postJson('/api/entries', $this->entry(['work_date' => '2026-10-13']))->assertCreated();   // cae en la semana que termina el 18
        $this->getJson('/api/week-declarations')->assertExactJson(['2026-10-11']);
    }

    public function test_the_marks_are_private_to_each_person(): void
    {
        $this->world();
        Sanctum::actingAs($this->worker);
        $this->postJson('/api/week-declarations', ['week_ending' => '2026-10-18'])->assertOk();
        Sanctum::actingAs($this->owner);
        $this->getJson('/api/week-declarations')->assertExactJson([]);
        $this->deleteJson('/api/week-declarations/2026-10-18')->assertOk();
        $this->assertSame(1, WeekDeclaration::count(), 'otra persona no puede quitarla');
    }
}
