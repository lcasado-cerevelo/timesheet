<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TimeEntry;
use App\Models\Timesheet;
use App\Models\WeekDeclaration;
use App\Support\Week;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** «No trabajé esta semana»: el consultor lo marca en una semana pasada sin horas. Los empleados no: ellos registran vacaciones, enfermedad o feriado. */
class WeekDeclarationController extends Controller
{
    /** Las semanas (domingos o el día en que termina la semana) que esta persona marcó sin trabajo. */
    public function index(Request $request)
    {
        return response()->json(WeekDeclaration::where('user_id', $request->user()->id)->orderByDesc('week_ending')->limit(120)->get()
            ->map(fn ($d) => $d->week_ending->toDateString())->values());
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $data = $request->validate(['week_ending' => 'required|date_format:Y-m-d']);
        $end = $data['week_ending'];
        $company = $user->company;
        $rules = $company->rules();

        if ($user->worker_type !== 'consultant') {
            throw ValidationException::withMessages(['week_ending' => __('Solo los consultores pueden marcar una semana sin trabajo. Los empleados registran vacaciones, enfermedad o feriado.')]);
        }
        if (Week::ending($end, $rules->weekStart()) !== $end) {
            throw ValidationException::withMessages(['week_ending' => __('Esa fecha no es el final de una semana.')]);
        }
        $currentEnd = Week::ending(CarbonImmutable::now($company->timezone), $rules->weekStart());
        if ($end >= $currentEnd) {
            throw ValidationException::withMessages(['week_ending' => __('Solo se puede marcar una semana que ya terminó.')]);
        }
        $oldest = CarbonImmutable::parse($currentEnd)->subWeeks((int) $rules->get('weeks_back'))->toDateString();
        if ($end < $oldest) {
            throw ValidationException::withMessages(['week_ending' => __('Esa semana queda más atrás de lo que se permite llenar.')]);
        }
        $start = Week::starting($end);
        $hasHours = TimeEntry::where('user_id', $user->id)->whereBetween('work_date', [$start, $end])->exists()
            || Timesheet::where('user_id', $user->id)->where('week_ending', $end)->where('status', '!=', Timesheet::VOID)->where('total_hours', '>', 0)->exists();
        if ($hasHours) {
            throw ValidationException::withMessages(['week_ending' => __('Esa semana ya tiene horas: no se puede marcar sin trabajo.')]);
        }

        WeekDeclaration::firstOrCreate(['user_id' => $user->id, 'week_ending' => $end], ['company_id' => $user->company_id, 'kind' => 'no_work']);
        return $this->index($request);
    }

    /** Quita la marca (la semana vuelve a reclamarse). */
    public function destroy(Request $request, string $weekEnding)
    {
        WeekDeclaration::where('user_id', $request->user()->id)->where('week_ending', $weekEnding)->delete();
        return $this->index($request);
    }
}
