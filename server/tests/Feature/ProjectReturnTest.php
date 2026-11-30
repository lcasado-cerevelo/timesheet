<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\Timesheet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsWorld;
use Tests\TestCase;

/**
 * Devolver un proyecto de la hoja (y no la hoja entera): sus líneas vuelven a la persona en una hoja propia, el resto sigue su curso, y al
 * reenviarse ese proyecto pasa otra vez por la aprobación interna y la del cliente.
 */
class ProjectReturnTest extends TestCase
{
    use RefreshDatabase, BuildsWorld;

    private User $sara;
    private User $tomas;
    private User $jorge;
    private Project $second;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->world();
        $mk = fn (string $n, string $e) => User::create(['company_id' => $this->company->id, 'name' => $n, 'email' => $e, 'password' => 'secret-password',
            'role' => 'member', 'worker_type' => 'employee', 'capture_mode' => 'from_to', 'approver_id' => $this->approver->id]);
        $this->sara = $mk('Sara Díaz', 'sara@cerevelo.test');
        $this->tomas = $mk('Tomás Ruiz', 'tomas@cerevelo.test');
        $this->second = Project::create(['company_id' => $this->company->id, 'code' => 'P-2', 'name' => 'Planta B', 'bill_rate' => 60]);
        $this->worker->projects()->attach($this->second->id);
        $this->internalOf($this->project, 'P-1', 'Planta A', [$this->sara->id]);
        $this->internalOf($this->second, 'P-2', 'Planta B', [$this->tomas->id]);
        $this->approver->update(['can_login' => true, 'require_code' => false]);
        $this->jorge = User::create(['company_id' => $this->company->id, 'name' => 'Jorge Ramos', 'email' => 'jorge@cliente.test', 'password' => 'secret-password',
            'role' => 'approver', 'approver_profile_id' => $this->approver->id]);
    }

    private function internalOf(Project $project, string $code, string $name, array $ids): void
    {
        Sanctum::actingAs($this->owner);
        $this->putJson('/api/projects/'.$project->id, ['code' => $code, 'name' => $name, 'billable' => false])->assertOk();
        $this->clientWithApprover($project);
        foreach ($project->services()->get() as $svc) {
            $this->putJson('/api/services/'.$svc->id, ['approval_mode' => 'both', 'internal_approver_ids' => $ids])->assertOk();
        }
    }

    /** 8 h en P-1 y 2 h en P-2 el mismo día, enviadas en una hoja. */
    private function sent(): Timesheet
    {
        Sanctum::actingAs($this->worker);
        $e = $this->postJson('/api/entries', $this->entry())->assertCreated()->json();
        $this->postJson('/api/entries', $this->entry(['project_id' => $this->second->id, 'start_time' => '16:00', 'end_time' => '18:00']))->assertCreated();
        $this->postJson('/api/sheets/'.$e['timesheet_id'].'/submit')->assertOk();
        return Timesheet::find($e['timesheet_id']);
    }

    private function scoped(): Timesheet
    {
        return Timesheet::where('project_id', $this->second->id)->firstOrFail();
    }

    public function test_an_internal_approver_returns_one_project_and_the_rest_keeps_going(): void
    {
        $a = $this->sent();
        Sanctum::actingAs($this->sara);
        $this->postJson('/api/internal/sheets/'.$a->id.'/approve', ['version' => (int) $a->version])->assertOk();   // P-1 ya tiene su aprobación interna
        Sanctum::actingAs($this->tomas);
        $r = $this->postJson('/api/internal/sheets/'.$a->id.'/return', ['version' => (int) $a->version, 'comment' => 'Revisa las horas de la tarde.', 'project_id' => $this->second->id])->assertOk();
        $r->assertJsonPath('status', 'returned')->assertJsonPath('project_scope.code', 'P-2');

        $b = $this->scoped();
        $this->assertSame(['returned', 'internal', 2.0], [$b->status, $b->return_stage, (float) $b->total_hours]);
        $this->assertSame('Revisa las horas de la tarde.', $b->return_comment);
        $a->refresh();
        $this->assertSame(8.0, (float) $a->total_hours);
        // A lo que queda (P-1) ya no le falta nada por dentro: pasa al cliente con la aprobación que tenía.
        $this->assertSame([Timesheet::SUBMITTED, Timesheet::STAGE_EXTERNAL], [$a->status, $a->stage]);
        $this->assertSame(1, \App\Models\Signature::where('subject_type', 'timesheet')->where('subject_id', $b->id)->where('action', 'sheet.return')->count());
    }

    public function test_the_person_corrects_only_that_project_and_resubmitting_goes_through_the_internal_approval_again(): void
    {
        $a = $this->sent();
        Sanctum::actingAs($this->tomas);
        $this->postJson('/api/internal/sheets/'.$a->id.'/return', ['version' => (int) $a->version, 'comment' => 'Revisa las horas.', 'project_id' => $this->second->id])->assertOk();
        $b = $this->scoped();

        Sanctum::actingAs($this->worker);
        $week = $this->getJson('/api/sheets/week?date=2026-10-20')->assertOk();
        $week->assertJsonPath('id', $b->id)->assertJsonPath('status', 'returned');   // la hoja de trabajo es la del proyecto devuelto
        $day = collect($week->json('days'))->firstWhere('date', '2026-10-20');
        $this->assertTrue($day['locked']);
        $this->assertSame([$this->second->id], $day['unlocked_projects']);

        $mine = TimeEntry::where('timesheet_id', $b->id)->firstOrFail();
        $other = TimeEntry::where('timesheet_id', $a->id)->firstOrFail();
        // El proyecto devuelto se corrige; lo demás sigue bloqueado.
        $this->putJson('/api/entries/'.$mine->id, $this->entry(['project_id' => $this->second->id, 'start_time' => '16:00', 'end_time' => '17:00']))->assertOk();
        $this->putJson('/api/entries/'.$other->id, $this->entry(['end_time' => '15:00']))->assertStatus(423);
        $this->assertSame($b->id, $mine->fresh()->timesheet_id);

        $this->postJson('/api/sheets/'.$b->id.'/submit')->assertOk();
        $b->refresh();
        $this->assertSame([Timesheet::SUBMITTED, Timesheet::STAGE_INTERNAL, 1.0], [$b->status, $b->stage, (float) $b->total_hours]);
        $this->assertSame($this->second->id, (int) $b->project_id);
    }

    public function test_the_external_approver_returns_one_project_and_it_goes_back_through_the_internal_approver(): void
    {
        $a = $this->sent();
        Sanctum::actingAs($this->sara);
        $this->postJson('/api/internal/sheets/'.$a->id.'/approve', ['version' => (int) $a->version])->assertOk();
        Sanctum::actingAs($this->tomas);
        $this->postJson('/api/internal/sheets/'.$a->id.'/approve', ['version' => (int) $a->version])->assertOk();
        $this->assertSame(Timesheet::STAGE_EXTERNAL, $a->fresh()->stage);

        Sanctum::actingAs($this->jorge);
        $this->postJson('/api/approver/sheets/'.$a->id.'/return', ['version' => (int) $a->version, 'comment' => 'No reconozco estas horas.', 'project_id' => $this->second->id])
            ->assertOk()->assertJsonPath('project_scope.code', 'P-2');
        $b = $this->scoped();
        $this->assertSame(['returned', 'external'], [$b->status, $b->return_stage]);
        // P-1 sigue esperando al cliente con su aprobación interna intacta; el cliente la aprueba.
        $this->assertSame([Timesheet::SUBMITTED, Timesheet::STAGE_EXTERNAL], [$a->fresh()->status, $a->fresh()->stage]);
        $this->postJson('/api/approver/sheets/'.$a->id.'/approve', ['version' => (int) $a->version])->assertOk();
        $this->assertSame(Timesheet::APPROVED, $a->fresh()->status);

        // Al reenviarse, el proyecto devuelto por el cliente pasa otra vez por la aprobación interna.
        Sanctum::actingAs($this->worker);
        $this->postJson('/api/sheets/'.$b->id.'/submit')->assertOk();
        $this->assertSame([Timesheet::SUBMITTED, Timesheet::STAGE_INTERNAL], [$b->fresh()->status, $b->fresh()->stage]);
        Sanctum::actingAs($this->tomas);
        $this->postJson('/api/internal/sheets/'.$b->id.'/approve', ['version' => (int) $b->fresh()->version])->assertOk();
        Sanctum::actingAs($this->jorge);
        $this->postJson('/api/approver/sheets/'.$b->id.'/approve', ['version' => (int) $b->fresh()->version])->assertOk();
        $this->assertSame(Timesheet::APPROVED, $b->fresh()->status);
    }

    public function test_returning_the_only_project_or_the_whole_sheet_works_as_before(): void
    {
        $a = $this->sent();
        Sanctum::actingAs($this->tomas);
        // La hoja completa, sin project_id: como siempre.
        $this->postJson('/api/internal/sheets/'.$a->id.'/return', ['version' => (int) $a->version, 'comment' => 'Todo mal.'])->assertOk()->assertJsonPath('project_scope', null);
        $this->assertSame(Timesheet::RETURNED, $a->fresh()->status);
        $this->assertSame(1, Timesheet::count());

        // Una hoja con un solo proyecto: pedir ese proyecto es devolver la hoja.
        Sanctum::actingAs($this->worker);
        TimeEntry::where('timesheet_id', $a->id)->where('project_id', $this->project->id)->get()->each(fn ($e) => $this->deleteJson('/api/entries/'.$e->id)->assertOk());
        $this->postJson('/api/sheets/'.$a->id.'/submit')->assertOk();
        Sanctum::actingAs($this->tomas);
        $this->postJson('/api/internal/sheets/'.$a->id.'/return', ['version' => (int) $a->fresh()->version, 'comment' => 'Otra vez.', 'project_id' => $this->second->id])->assertOk();
        $this->assertSame(Timesheet::RETURNED, $a->fresh()->status);
        $this->assertSame(1, Timesheet::count());
    }

    public function test_nobody_returns_a_project_that_is_not_theirs(): void
    {
        $a = $this->sent();
        Sanctum::actingAs($this->sara);   // Sara supervisa P-1, no P-2
        $this->postJson('/api/internal/sheets/'.$a->id.'/return', ['version' => (int) $a->version, 'comment' => 'No es mío.', 'project_id' => $this->second->id])->assertNotFound();
        $this->postJson('/api/internal/sheets/'.$a->id.'/return', ['version' => (int) $a->version, 'comment' => 'No existe.', 'project_id' => 99999])->assertNotFound();
        Sanctum::actingAs($this->jorge);  // con el cliente todavía no: la hoja está en la etapa interna
        $this->postJson('/api/approver/sheets/'.$a->id.'/return', ['version' => (int) $a->version, 'comment' => 'Aún no.', 'project_id' => $this->second->id])->assertNotFound();
        $this->assertSame(1, Timesheet::count());
        $this->assertSame(Timesheet::SUBMITTED, $a->fresh()->status);
    }
}
