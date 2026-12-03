<?php

namespace Tests\Feature;

use App\Models\Approver;
use App\Models\Customer;
use App\Models\Project;
use App\Models\Timesheet;
use App\Services\ClientTimesheetService;
use App\Services\ExternalApprovalService;
use App\Services\HoursReportService;
use App\Services\SheetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsWorld;
use Tests\TestCase;

/**
 * Estado de aprobación POR LÍNEA: una semana con dos clientes, donde el cliente A ya aprobó su parte y el B no, tiene horas aprobadas
 * (las del A) y horas pendientes (las del B). Lo ven así el informe para el cliente, el informe de horas y la lista de Aprobaciones.
 * Hoy en la prueba: miércoles 2026-10-21; la semana va del lunes 2026-10-19 al domingo 2026-10-25.
 */
class EntryApprovalStateTest extends TestCase
{
    use RefreshDatabase, BuildsWorld;

    private Project $projectB;
    private Customer $customerA;
    private Customer $customerB;
    private Approver $approverB;
    private Timesheet $sheet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->world();
        $this->customerA = $this->clientWithApprover($this->project, null, 'Cliente A');
        $this->approverB = Approver::create(['company_id' => $this->company->id, 'name' => 'Elena Cruz', 'email' => 'elena@cliente.test']);
        $this->projectB = Project::create(['company_id' => $this->company->id, 'code' => 'P-2', 'name' => 'Planta B', 'bill_rate' => 60]);
        $this->customerB = $this->clientWithApprover($this->projectB, $this->approverB, 'Cliente B');
        $this->worker->projects()->attach($this->projectB->id);

        Sanctum::actingAs($this->worker);
        $this->postJson('/api/entries', $this->entry(['work_date' => '2026-10-19']))->assertCreated();                                  // 8 h al cliente A
        $this->postJson('/api/entries', $this->entry(['work_date' => '2026-10-20', 'project_id' => $this->projectB->id]))->assertCreated();   // 8 h al cliente B
        $sheet = app(SheetService::class)->forWeek($this->worker, '2026-10-19');
        $this->sheet = app(SheetService::class)->submit($sheet, $this->worker);
        $this->assertSame(Timesheet::SUBMITTED, $this->sheet->status);
    }

    private function approveClientA(): void
    {
        app(ExternalApprovalService::class)->recordApproval($this->sheet->fresh(), $this->approver);   // solo las partes que le tocan a Jorge (el cliente A)
        $this->assertSame(Timesheet::SUBMITTED, $this->sheet->fresh()->status, 'la hoja sigue enviada: falta el cliente B');
    }

    private function clientSheet(Customer $c, array $opts = []): array
    {
        return app(ClientTimesheetService::class)->build($this->company, $c, '2026-10-01', '2026-10-31', $opts);
    }

    public function test_the_client_timesheet_has_the_approved_hours_of_that_client_even_if_the_week_is_still_open(): void
    {
        // Antes de que nadie apruebe, no hay horas aprobadas para ninguno.
        $this->assertSame(0.0, (float) $this->clientSheet($this->customerA)['total_hours']);

        $this->approveClientA();
        $a = $this->clientSheet($this->customerA);
        $this->assertSame(8.0, (float) $a['total_hours'], 'las horas del cliente A, aprobadas por él, salen aunque la hoja siga enviada');
        $this->assertFalse($a['has_pending']);
        $this->assertSame(0.0, (float) $this->clientSheet($this->customerB)['total_hours'], 'las del cliente B siguen sin aprobar');

        // Con «incluir lo no aprobado», las del B salen marcadas como sin aprobar.
        $b = $this->clientSheet($this->customerB, ['include_pending' => true]);
        $this->assertSame(8.0, (float) $b['total_hours']);
        $this->assertTrue($b['has_pending']);
        $this->assertFalse($b['projects'][0]['lines'][0]['approved']);
    }

    public function test_the_hours_report_splits_approved_and_pending_hours_by_line(): void
    {
        $this->approveClientA();
        $r = app(HoursReportService::class)->summary($this->owner, ['from' => '2026-10-01', 'to' => '2026-10-31', 'group' => 'person']);
        $this->assertSame(16.0, (float) $r['total']['hours']);
        $this->assertSame(8.0, (float) $r['total']['approved_hours']);
        $this->assertSame(8.0, (float) $r['total']['submitted_hours']);
    }

    public function test_the_review_list_shows_a_half_approved_week_as_pending_and_as_approved_each_with_its_own_lines(): void
    {
        $this->approveClientA();
        Sanctum::actingAs($this->owner);

        $pending = $this->getJson('/api/review/sheets?status=pending')->assertOk()->json();
        $this->assertSame(['pending' => 1, 'approved' => 1, 'returned' => 0, 'all' => 2], $pending['counts']);
        $this->assertCount(1, $pending['sheets']);
        $this->assertSame('pending', $pending['sheets'][0]['bucket']);
        $this->assertSame(['P-2 · Planta B'], $pending['sheets'][0]['projects'], 'en Pendientes solo lo que de verdad falta');
        $this->assertSame(8.0, (float) $pending['sheets'][0]['total_hours']);

        $approved = $this->getJson('/api/review/sheets?status=approved')->assertOk()->json();
        $this->assertCount(1, $approved['sheets']);
        $this->assertSame($this->sheet->id, $approved['sheets'][0]['id'], 'es la misma hoja');
        $this->assertSame(['P-1 · Planta A'], $approved['sheets'][0]['projects'], 'en Aprobadas, solo lo ya aprobado');
        $this->assertSame(8.0, (float) $approved['sheets'][0]['total_hours']);

        $all = $this->getJson('/api/review/sheets?status=all')->assertOk()->json();
        $this->assertSame(['pending', 'approved'], array_column($all['sheets'], 'bucket'));
    }

    public function test_a_fully_approved_week_shows_all_its_lines_as_approved_only(): void
    {
        $this->approveClientA();
        $done = app(SheetService::class)->approve($this->sheet->fresh(), $this->approverB, null, 'app');
        $this->assertSame(Timesheet::APPROVED, $done->status, 'con las dos partes aprobadas, la hoja queda aprobada');
        Sanctum::actingAs($this->owner);

        $counts = $this->getJson('/api/review/sheets?status=all')->assertOk()->json();
        $this->assertSame(['pending' => 0, 'approved' => 1, 'returned' => 0, 'all' => 1], $counts['counts']);
        $this->assertSame(16.0, (float) $counts['sheets'][0]['total_hours']);
    }

    public function test_a_sheet_nobody_has_approved_stays_a_single_pending_row_with_all_its_hours(): void
    {
        Sanctum::actingAs($this->owner);
        $r = $this->getJson('/api/review/sheets?status=all')->assertOk()->json();
        $this->assertSame(['pending' => 1, 'approved' => 0, 'returned' => 0, 'all' => 1], $r['counts']);
        $this->assertSame(16.0, (float) $r['sheets'][0]['total_hours']);
        $this->assertEqualsCanonicalizing(['P-1 · Planta A', 'P-2 · Planta B'], $r['sheets'][0]['projects']);
    }
}
