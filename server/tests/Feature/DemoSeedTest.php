<?php

namespace Tests\Feature;

use App\Models\Approver;
use App\Models\Commission;
use App\Models\CommissionResult;
use App\Models\Company;
use App\Models\ContractorInvoice;
use App\Models\Signature;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\Timesheet;
use App\Models\User;
use App\Support\Demo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** La siembra del sitio de demostración (tiempo:demo): corre completa, cubre todos los estados y se puede repetir. */
class DemoSeedTest extends TestCase
{
    use RefreshDatabase;

    private function counts(): array
    {
        $seeder = app(\App\Services\DemoSeeder::class);
        $r = new \ReflectionProperty($seeder, 'company');
        $r->setValue($seeder, Company::where('slug', Demo::COMPANY_SLUG)->firstOrFail());
        return $seeder->counts();
    }

    public function test_the_seed_has_the_people_of_the_video_and_every_state(): void
    {
        config(['app.demo' => true]);
        $this->assertSame(0, Artisan::call('tiempo:demo', ['--fresh' => true]), Artisan::output());
        $this->assertStringNotContainsString('·', Artisan::output(), 'la siembra no debe dejar avisos de cosas que no se pudieron sembrar');
        $co = Company::where('slug', Demo::COMPANY_SLUG)->firstOrFail();
        $this->assertSame('es', $co->locale);
        $this->assertSame(0, $co->rules()->weekStart());
        $this->assertSame(2, $co->rules()->get('claim_weeks'), 'la demo solo reclama las últimas 2 semanas sin hoja');
        $c = $this->counts();

        // Las mismas personas que muestra el video: dueña, oficina, empleados, aprobadores internos, cuatro consultores y los aprobadores del cliente.
        $this->assertSame(14, $c['users']);
        $this->assertSame(4, $c['approvers']);
        $this->assertSame(1, User::where('company_id', $co->id)->where('role', 'owner')->count());
        $this->assertSame(1, User::where('company_id', $co->id)->where('role', 'office')->count());
        $this->assertSame(3, User::where('company_id', $co->id)->where('role', 'approver')->count());
        $this->assertSame(4, User::where('company_id', $co->id)->where('worker_type', 'consultant')->where('role', 'member')->count());
        $this->assertSame(1, Approver::where('company_id', $co->id)->where('project_manager', true)->count());
        $this->assertSame('Marisol Vega', User::where('company_id', $co->id)->where('role', 'owner')->value('name'));
        $this->assertSame(array_column(Demo::LOGIN_ACCOUNTS, 1), array_values(array_intersect(array_column(Demo::LOGIN_ACCOUNTS, 1), User::where('company_id', $co->id)->pluck('email')->all())), 'todas las cuentas de ejemplo existen');

        // Tres clientes, seis proyectos con doce servicios, tareas y comisiones.
        $this->assertSame(3, $c['customers']);
        $this->assertSame(6, $c['projects']);
        $this->assertSame(12, $c['services']);
        $this->assertSame(11, $c['tasks']);
        $this->assertSame(5, $c['commissions']);

        // Hojas en todos los estados para mostrar cada pantalla: aprobadas (con las dos aprobaciones), enviadas al cliente, devueltas, borrador y alguna tardía.
        $sheets = Timesheet::where('company_id', $co->id);
        foreach (['approved', 'submitted', 'returned', 'draft'] as $status) {
            $this->assertGreaterThan(0, (clone $sheets)->where('status', $status)->count(), "hay hojas en estado $status");
        }
        $this->assertGreaterThan(0, (clone $sheets)->where('status', 'submitted')->where('stage', 'external')->count(), 'enviada, pendiente del cliente');
        $this->assertGreaterThan(0, (clone $sheets)->where('late', true)->count(), 'tardía');
        $approved = (clone $sheets)->where('status', 'approved')->first();
        $this->assertGreaterThanOrEqual(2, Signature::where('subject_type', 'timesheet')->where('subject_id', $approved->id)->where('action', 'sheet.approve')->count(), 'doble aprobación');
        $this->assertTrue(TimeEntry::where('company_id', $co->id)->whereNotNull('task_id')->exists());
        $this->assertTrue(ContractorInvoice::where('company_id', $co->id)->where('status', 'paid')->exists(), 'factura pagada');
        $this->assertTrue(ContractorInvoice::where('company_id', $co->id)->where('status', '!=', 'paid')->exists(), 'factura generada');

        // Todas las cuentas entran con la misma contraseña, sin códigos, y la entrada no trae botones de acceso rápido.
        foreach (Demo::LOGIN_ACCOUNTS as [, $email]) {
            \Illuminate\Support\Facades\Cache::flush();   // 14 entradas seguidas desde la misma IP chocarían con el límite de intentos
            $this->postJson('/api/login/web', ['email' => $email, 'password' => Demo::password()])->assertOk()->assertJsonStructure(['token']);
        }
        $this->assertSame([], $this->getJson('/api/public-config')->json('demo_accounts'));
    }

    public function test_the_project_manager_sees_progress_and_the_exports_have_content(): void
    {
        config(['app.demo' => true]);
        Artisan::call('tiempo:demo', ['--fresh' => true]);
        $manager = User::where('email', 'elena.robles@demo.cerevelo.com')->firstOrFail();
        Sanctum::actingAs($manager);
        $list = $this->getJson('/api/approver/progress')->assertOk()->json();
        $this->assertNotEmpty($list);
        $d = $this->getJson('/api/approver/progress/'.$list[0]['id'])->assertOk()->json();
        $this->assertGreaterThan(0, $d['hours']);
        $this->get('/api/approver/progress/'.$list[0]['id'].'/export?format=pdf')->assertOk();

        Sanctum::actingAs(User::where('email', 'dueno@demo.cerevelo.com')->firstOrFail());
        $range = 'from='.now()->subWeeks(9)->toDateString().'&to='.now()->toDateString();
        foreach (['csv', 'xlsx', 'pdf'] as $f) {
            $r = $this->get('/api/tables/sheets/export?format='.$f.'&'.$range)->assertOk();
            $this->assertGreaterThan(500, strlen($r->getContent()), "el export $f trae contenido");
        }
        $this->getJson('/api/reports/summary?'.$range)->assertOk();
    }

    public function test_fresh_is_repeatable_and_without_fresh_it_does_not_duplicate(): void
    {
        config(['app.demo' => true]);
        Artisan::call('tiempo:demo', ['--fresh' => true]);
        $first = $this->counts();
        $this->assertSame(0, Artisan::call('tiempo:demo'));                       // sin --fresh: no duplica nada
        $this->assertSame($first, $this->counts());
        $this->assertSame(0, Artisan::call('tiempo:demo', ['--fresh' => true]));   // con --fresh: los mismos conteos
        $this->assertSame($first, $this->counts());
        $this->assertSame(1, Company::where('slug', Demo::COMPANY_SLUG)->count());
        $this->assertSame($first['users'], User::count());
    }

    public function test_fresh_only_removes_the_demo_company(): void
    {
        $other = Company::create(['name' => 'Otra', 'slug' => 'otra']);
        $keep = User::create(['company_id' => $other->id, 'name' => 'Persona', 'email' => 'persona@otra.test', 'password' => 'secret-password', 'role' => 'owner']);
        config(['app.demo' => true]);
        Artisan::call('tiempo:demo', ['--fresh' => true]);
        Artisan::call('tiempo:demo', ['--fresh' => true, '--brand' => 'amsi']);
        $this->assertNotNull(User::find($keep->id));
        $this->assertSame('AMSI', Company::where('slug', Demo::COMPANY_SLUG)->value('brand_name'));
        $this->assertNull(Company::where('slug', Demo::COMPANY_SLUG)->value('logo_path'));
    }
}
