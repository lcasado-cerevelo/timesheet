<?php

namespace App\Services;

use App\Models\ApprovalToken;
use App\Models\Approver;
use App\Models\TimeEntry;
use App\Models\Timesheet;
use App\Models\TimesheetEvent;
use App\Models\User;
use App\Support\Parts;
use App\Support\Week;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ciclo de la hoja semanal:
 *   draft -> submitted -> approved (bloqueada) | returned -> (se corrige) -> submitted
 * Un cambio mientras está "submitted" sube la versión, anula los enlaces anteriores y
 * programa un aviso de "esta hoja cambió". Una hoja aprobada no se cambia nunca.
 */
class SheetService
{
    public function __construct(private ApprovalService $approvals, private InternalApprovalService $internal, private ExternalApprovalService $external)
    {
    }

    /** El mayor número de parte usado en la semana, contando las hojas anuladas: conservan su número y la base no deja repetirlo. */
    private function lastPart(User $user, string $weekEnding): int
    {
        return (int) Timesheet::where('user_id', $user->id)->where('week_ending', $weekEnding)->max('part');
    }

    /** Las hojas (partes) de la semana que termina ese domingo, en orden. */
    public function weekSheets(User $user, string $weekEnding): Collection
    {
        return Timesheet::where('user_id', $user->id)->where('week_ending', $weekEnding)->where('status', '!=', Timesheet::VOID)->orderBy('part')->get();
    }

    /**
     * La hoja donde cae ese día: la que ya lo cubre (enviada, devuelta o aprobada) o, si el día sigue abierto, el borrador de la semana
     * (que se crea si falta). Una semana sin envíos por partes tiene una sola hoja, como siempre.
     */
    public function forWeek(User $user, string $date, ?int $projectId = null): Timesheet
    {
        $day = CarbonImmutable::parse($date)->toDateString();
        $end = Week::ending($day, $user->company->rules()->weekStart());
        $sheets = $this->weekSheets($user, $end);
        // Una línea de un proyecto devuelto por separado va a la hoja de ese proyecto; lo demás, a la hoja que cubre el día.
        if ($projectId && ($own = $sheets->first(fn (Timesheet $s) => (int) $s->project_id === $projectId && $s->covers($day)))) {
            return $own;
        }
        if ($cover = $sheets->first(fn (Timesheet $s) => $s->project_id === null && $s->covers($day))) {
            return $cover;
        }
        if ($draft = $sheets->firstWhere('status', Timesheet::DRAFT)) {
            return $draft;
        }
        return Timesheet::firstOrCreate(
            ['user_id' => $user->id, 'week_ending' => $end, 'status' => Timesheet::DRAFT],
            ['company_id' => $user->company_id, 'version' => 1]
        );
    }

    /**
     * Envía los días abiertos de la semana hasta $through, en orden y sin saltar ninguno. Cada bloque seguido de días abiertos
     * (borrador) pasa a una hoja nueva (una parte); las partes devueltas dentro del rango se reenvían tal cual, cada una en su hoja.
     * Los días ya enviados o aprobados no se tocan. Devuelve las hojas enviadas.
     */
    public function submitDays(User $user, string $through, ?string $note = null, string $channel = 'app', bool $enforceFlag = true): Collection
    {
        $company = $user->company;
        if ($enforceFlag && ! $company->rules()->get('partial_submission')) {
            throw ValidationException::withMessages(['status' => __('El envío por partes no está activado.')]);
        }
        $through = CarbonImmutable::parse($through)->toDateString();
        $today = CarbonImmutable::now($company->timezone)->toDateString();
        if ($through > $today) {
            throw ValidationException::withMessages(['through' => __('No se pueden enviar días futuros.')]);
        }
        $end = Week::ending($through, $company->rules()->weekStart());
        $start = Week::starting($end);

        return DB::transaction(function () use ($user, $through, $note, $channel, $end, $start) {
            $sheets = $this->weekSheets($user, $end);
            $draft = $sheets->firstWhere('status', Timesheet::DRAFT);
            $blocks = [];
            $cur = null;
            $resubmit = collect();
            for ($d = CarbonImmutable::parse($start); $d->toDateString() <= $through; $d = $d->addDay()) {
                $day = $d->toDateString();
                $covers = $sheets->filter(fn (Timesheet $s) => $s->covers($day));
                if ($covers->isEmpty()) {
                    $cur = $cur === null ? [$day, $day] : [$cur[0], $day];
                    continue;
                }
                if ($cur !== null) {
                    $blocks[] = $cur;
                    $cur = null;
                }
                // Todas las hojas devueltas que cubren el día se reenvían: la de la semana y las de un proyecto devuelto por separado.
                foreach ($covers->where('status', Timesheet::RETURNED) as $cover) {
                    $resubmit->put($cover->id, $cover);
                }
            }
            if ($cur !== null) {
                $blocks[] = $cur;
            }

            $draftEntries = $draft ? TimeEntry::where('timesheet_id', $draft->id)->get() : collect();
            $plan = [];
            foreach ($blocks as [$a, $b]) {
                $ents = $draftEntries->filter(fn ($e) => $e->work_date->toDateString() >= $a && $e->work_date->toDateString() <= $b);
                if ($ents->isNotEmpty()) {
                    $plan[] = [$a, $b, $ents];
                }
            }
            if ($plan === [] && $resubmit->isEmpty()) {
                throw ValidationException::withMessages(['status' => __('No hay horas para enviar hasta esa fecha.')]);
            }
            // Una hoja devuelta que cubría la semana completa y se reenvía "hasta" un día anterior al fin de la semana se parte: queda como
            // una parte hasta ese día y lo que sigue pasa a un borrador, que sigue abierto. (Antes se reenviaba entera y bloqueaba días que aún no llegan.)
            foreach ($resubmit as $r) {
                if ($r->period_start === null && $r->project_id === null && $through < $end) {
                    $r->forceFill(['period_start' => $start, 'period_end' => $through, 'part' => $r->part ?: $this->lastPart($user, $end) + 1])->save();
                    $later = TimeEntry::where('timesheet_id', $r->id)->where('work_date', '>', $through)->pluck('id');
                    if ($later->isNotEmpty()) {
                        $draft ??= Timesheet::create(['company_id' => $user->company_id, 'user_id' => $user->id, 'week_ending' => $end, 'status' => Timesheet::DRAFT, 'version' => 1]);
                        TimeEntry::whereIn('id', $later)->update(['timesheet_id' => $draft->id]);
                        $draft->refresh()->recalcTotal();
                        $draftEntries = TimeEntry::where('timesheet_id', $draft->id)->get();
                    }
                    $r->refresh()->recalcTotal();
                }
            }
            // Todo se revisa antes de crear o enviar nada: un error en la segunda hoja no debe dejar la primera enviada.
            foreach ($plan as [, , $ents]) {
                $this->assertSendable($ents, $note);
            }
            foreach ($resubmit as $r) {
                $this->assertSendable(TimeEntry::where('timesheet_id', $r->id)->get(), $note);
            }

            $sent = collect();
            $part = $this->lastPart($user, $end);
            foreach ($resubmit as $r) {
                $sent->push($this->submit($r, $user, $channel, $note));
            }
            foreach ($plan as [$a, $b, $ents]) {
                $new = Timesheet::create(['company_id' => $user->company_id, 'user_id' => $user->id, 'week_ending' => $end, 'part' => ++$part,
                    'period_start' => $a, 'period_end' => $b, 'status' => Timesheet::DRAFT, 'version' => 1]);
                TimeEntry::whereIn('id', $ents->pluck('id'))->update(['timesheet_id' => $new->id]);
                $sent->push($this->submit($new, $user, $channel, $note));
            }
            if ($draft && ! TimeEntry::where('timesheet_id', $draft->id)->exists()) {
                $draft->delete();
            } elseif ($draft) {
                $draft->refresh()->recalcTotal();   // las líneas que se fueron a otras hojas ya no cuentan aquí
            }
            return $sent->map->refresh();
        });
    }

    /** Revisa unas líneas antes de enviarlas: con horas, sin reloj corriendo y con la nota que exigen sus servicios. */
    private function assertSendable(Collection $entries, ?string $note): void
    {
        if ($entries->where('running', true)->isNotEmpty()) {
            throw ValidationException::withMessages(['status' => __('Hay un reloj corriendo; páralo antes de enviar.')]);
        }
        if ((float) $entries->sum('hours') <= 0) {
            throw ValidationException::withMessages(['status' => __('La hoja no tiene horas.')]);
        }
        $this->assertNotes($entries->load('service:id,name,require_note', 'project:id,code'), $note);
    }

    /** Los servicios que exigen nota necesitan una en cada línea con horas: la propia o la del envío. */
    private function assertNotes(Collection $entries, ?string $note): void
    {
        if (trim((string) $note) !== '') {
            return;
        }
        $missing = $entries->filter(fn ($e) => (float) $e->hours > 0 && $e->service?->require_note
            && (trim((string) $e->note) === '' || $e->note_from_submission))
            ->sortBy(fn ($e) => $e->work_date->toDateString());
        if ($missing->isNotEmpty()) {
            $list = $missing->take(6)->map(fn ($e) => $e->work_date->format('m-d').' '.($e->project?->code ?? '').' '.($e->service?->name ?? ''))->implode(', ');
            throw ValidationException::withMessages(['note' => __('Falta la nota en: :list. Escribe una nota en cada línea o una nota del envío.', ['list' => trim($list)])]);
        }
    }

    /** Copia la nota del envío a las líneas sin nota (las marca para poder quitarlas si la hoja se devuelve y se reenvía). */
    private function applySubmissionNote(Timesheet $sheet, ?string $note): ?string
    {
        $note = mb_substr(trim((string) $note), 0, 1000);
        TimeEntry::where('timesheet_id', $sheet->id)->where('note_from_submission', true)->update(['note' => null, 'note_from_submission' => false]);
        if ($note === '') {
            return null;
        }
        TimeEntry::where('timesheet_id', $sheet->id)->where(fn ($q) => $q->whereNull('note')->orWhere('note', ''))
            ->update(['note' => $note, 'note_from_submission' => true]);
        return $note;
    }

    public function log(Timesheet $sheet, string $type, ?string $actor, ?string $channel, array $data = []): void
    {
        $req = request();
        TimesheetEvent::create([
            'timesheet_id' => $sheet->id,
            'type' => $type,
            'actor' => $actor,
            'channel' => $channel,
            'data' => $data ?: null,
            'ip' => $req?->ip(),
            'user_agent' => $req ? mb_substr((string) $req->userAgent(), 0, 300) : null,
            'created_at' => now(),
        ]);
    }

    /** Llamado por EntryService después de crear, cambiar o borrar una entrada. */
    public function entriesChanged(Timesheet $sheet, string $changeLine, User $actor, string $channel, array $serviceIds = []): void
    {
        $sheet->recalcTotal();
        $this->log($sheet, 'edited', $actor->name, $channel, ['change' => $changeLine]);

        if ($sheet->status === Timesheet::SUBMITTED) {
            $minutes = (int) $sheet->company->rules()->get('change_notice_minutes');
            $lines = array_filter([$sheet->change_summary, Parts::tag($changeLine, $serviceIds)]);
            $sheet->version = $sheet->version + 1;
            $sheet->change_summary = implode("\n", array_slice($lines, -30));
            $sheet->change_notice_due_at = now()->addMinutes($minutes);
            $sheet->save();
            // Los enlaces emitidos para la versión anterior dejan de servir.
            ApprovalToken::where('timesheet_id', $sheet->id)->whereNull('used_at')
                ->update(['used_at' => now()]);

            // R5: en la etapa interna, el cambio invalida las aprobaciones internas ya dadas (el aviso sale con la espera de siempre).
            if ($sheet->stage === Timesheet::STAGE_INTERNAL) {
                $r = $this->internal->restart($sheet, InternalApprovalService::INVALIDATE_ON_CHANGE);
                if ($r['cleared']) {
                    $this->log($sheet, 'internal_invalidated', null, null, ['stage' => 'internal', 'version' => $sheet->version]);
                }
                if ($r['pending'] === 0) {
                    $this->finishInternal($sheet);
                }
            } elseif ($sheet->stage === Timesheet::STAGE_EXTERNAL || $sheet->stage === null) {
                // R5 también en la etapa externa: el cambio borra las aprobaciones externas ya dadas; el aviso sale con la espera de siempre.
                $r = $this->external->restart($sheet);
                if ($r['cleared']) {
                    $this->log($sheet, 'external_invalidated', null, null, ['stage' => 'external', 'version' => $sheet->version]);
                }
                if ($r['total'] === 0) {
                    // Ya ninguna línea pide aprobación externa: no hay a quién esperar.
                    $this->approveWithoutExternal($sheet);
                } elseif ($r['pending'] === 0 && $this->external->allSelfApproved($sheet)) {
                    $this->approve($sheet->refresh(), null, $sheet->user, 'self');
                }
            }
        }
    }

    /**
     * La etapa interna terminó: si algún servicio de la hoja pide aprobación externa, pasa al aprobador externo;
     * si no, la hoja queda aprobada con la aprobación interna como final.
     */
    public function finishInternal(Timesheet $sheet, ?User $by = null): Timesheet
    {
        $sheet->refresh();
        if ($this->internal->requiresExternal($sheet)) {
            return $this->advanceToExternal($sheet);
        }
        return $this->approveWithoutExternal($sheet, $by);
    }

    /**
     * Aprobación que no pasa por el aprobador externo. Con $by (o con quien aprobó la última parte interna) queda como
     * aprobación interna final; sin nadie (servicios sin aprobación, o partes omitidas) queda como 'auto_approved'.
     */
    private function approveWithoutExternal(Timesheet $sheet, ?User $by = null): Timesheet
    {
        $sheet->refresh();
        $by ??= $sheet->internalApprovals()->where('skipped', false)->whereNotNull('approved_by_user_id')
            ->latest('id')->first()?->approvedBy;
        $this->freezeRates($sheet);
        $sheet->fill([
            'status' => Timesheet::APPROVED, 'stage' => null, 'decided_at' => now(),
            'decided_by_approver_id' => null, 'decided_by_user_id' => $by?->id,
            'decided_via' => $by ? 'internal' : 'auto', 'change_notice_due_at' => null,
        ])->save();
        ApprovalToken::where('timesheet_id', $sheet->id)->whereNull('used_at')->update(['used_at' => now()]);
        $this->log($sheet, $by ? 'approved' : 'auto_approved', $by?->name, $by ? 'internal' : 'auto',
            ['version' => $sheet->version, 'stage' => $by ? 'internal' : null]);
        $this->approvals->notifyWorkerDecision($sheet, 'approved', $by?->name);
        return $sheet->refresh();
    }

    /** Las tarifas quedan guardadas en cada entrada antes de cerrar la hoja (las entradas nuevas ya las traen al crearse). */
    private function freezeRates(Timesheet $sheet): void
    {
        foreach ($sheet->entries()->with('project', 'service', 'user.terms')->get() as $e) {
            if ($e->bill_rate === null || $e->pay_rate === null) {
                $e->forceFill(['bill_rate' => $e->bill_rate ?? $e->saleRate(), 'pay_rate' => $e->pay_rate ?? ($e->user?->terms?->rate !== null ? (float) $e->user->terms->rate : null)])->saveQuietly();
            }
        }
    }

    /** La etapa interna terminó y falta el externo: la hoja pasa a los aprobadores externos con lo mismo que se les enviaba al enviar. */
    public function advanceToExternal(Timesheet $sheet): Timesheet
    {
        $sheet->refresh();
        $sheet->fill(['stage' => Timesheet::STAGE_EXTERNAL, 'change_notice_due_at' => null, 'last_notified_version' => $sheet->version,
            'approver_id' => $this->external->hintApproverId($sheet)])->save();
        $this->log($sheet, 'stage_external', null, null, ['stage' => 'external', 'version' => $sheet->version]);
        $last = $sheet->events()->whereIn('type', ['submitted', 'resubmitted'])->latest('id')->value('type');
        return $this->startExternal($sheet, $last === 'resubmitted' ? 'resubmitted' : 'new');
    }

    /**
     * Arranca las partes externas (una por servicio) y avisa a cada aprobador con sus horas. Si todas las partes son de un dueño
     * sin otro aprobador, autoaprobación, como al enviar.
     */
    private function startExternal(Timesheet $sheet, string $kind): Timesheet
    {
        $r = $this->external->restart($sheet);
        if ($r['total'] === 0) {
            return $this->approveWithoutExternal($sheet);
        }
        if ($r['pending'] === 0) {
            return $this->approve($sheet, null, $sheet->user, 'self');
        }
        $this->external->notify($sheet, $kind);
        return $sheet->refresh();
    }

    public function submit(Timesheet $sheet, User $actor, string $channel = 'app', ?string $note = null): Timesheet
    {
        if ($sheet->user_id !== $actor->id) {
            throw new \DomainException(__('Solo la persona dueña de la hoja puede enviarla.'));
        }
        if (! in_array($sheet->status, [Timesheet::DRAFT, Timesheet::RETURNED], true)) {
            throw ValidationException::withMessages(['status' => __('Esta hoja ya fue enviada o aprobada.')]);
        }
        if ($sheet->part === null) {
            $sheet->part = (int) Timesheet::where('user_id', $sheet->user_id)->where('week_ending', $sheet->week_ending)->max('part') + 1;
        }
        $sheet->recalcTotal();
        if ((float) $sheet->total_hours <= 0) {
            throw ValidationException::withMessages(['status' => __('La hoja no tiene horas.')]);
        }
        if ($sheet->entries()->where('running', true)->exists()) {
            throw ValidationException::withMessages(['status' => __('Hay un reloj corriendo; páralo antes de enviar.')]);
        }

        // La nota del envío se copia a las líneas sin nota y los servicios que exigen nota se revisan.
        $submissionNote = $this->applySubmissionNote($sheet, $note);
        $this->assertNotes($sheet->entries()->with('service:id,name,require_note', 'project:id,code')->get(), $submissionNote);

        // Cada servicio decide qué aprobación pide (none | internal | external | both).
        $needsExternal = $this->internal->requiresExternal($sheet);
        if ($needsExternal) {
            $this->external->assertResolvable($sheet);
        }
        $company = $sheet->company;
        $deadline = $company->rules()->deadlineFor($sheet->week_ending->toDateString(), $company->timezone);
        $kind = $sheet->status === Timesheet::RETURNED ? 'resubmitted' : 'new';

        $sheet->fill([
            'status' => Timesheet::SUBMITTED,
            'stage' => null,
            'version' => $kind === 'resubmitted' ? $sheet->version + 1 : $sheet->version,
            'approver_id' => $needsExternal ? $this->external->hintApproverId($sheet) : null,
            'submitted_at' => now(),
            'late' => (bool) $company->rules()->get('flag_late') && CarbonImmutable::now($company->timezone)->gt($deadline),
            'submission_note' => $submissionNote,
            'return_comment' => null,
            'return_stage' => null,
            'change_notice_due_at' => null,
            'change_summary' => null,
            'internal_reminded_at' => null,
            'decided_at' => null,
            'decided_by_approver_id' => null,
            'decided_by_user_id' => null,
            'decided_via' => null,
        ])->save();

        // Aprobación interna (R3: al reenviar empieza de nuevo; R4: partes omitidas).
        $r = $this->internal->restart($sheet);
        $sheet->externalApprovals()->delete();
        $stage = $r['pending'] > 0 ? Timesheet::STAGE_INTERNAL : ($needsExternal ? Timesheet::STAGE_EXTERNAL : null);
        $sheet->forceFill(['stage' => $stage])->save();
        $this->log($sheet, $kind === 'resubmitted' ? 'resubmitted' : 'submitted', $actor->name, $channel, ['stage' => $stage]);
        foreach ($r['skipped'] as $part) {
            $this->log($sheet, 'internal_skipped', $actor->name, $channel, ['stage' => 'internal', 'project' => $part['project']->code, 'service' => $part['service']->name]);
        }

        if ($stage === null) {
            // Nada que esperar: todo servicio es 'none' (o la interna no tenía a quién esperar y no hay externa).
            return $this->approveWithoutExternal($sheet);
        }

        if ($stage === Timesheet::STAGE_INTERNAL) {
            $sheet->last_notified_version = $sheet->version;
            $sheet->save();
            $this->internal->notify($sheet, $kind);
            return $sheet->refresh();
        }

        $sheet->last_notified_version = $sheet->version;
        $sheet->save();
        return $this->startExternal($sheet, $kind);
    }

    /**
     * @param int|null $expectedVersion versión que el aprobador vio; si cambió, no se aprueba.
     */
    public function approve(Timesheet $sheet, ?Approver $approver, ?User $user, string $via, ?int $expectedVersion = null): Timesheet
    {
        $sheet->refresh();
        if ($sheet->status !== Timesheet::SUBMITTED) {
            throw ValidationException::withMessages(['status' => __('Esta hoja ya no está pendiente de aprobación.')]);
        }
        if ($expectedVersion !== null && $expectedVersion !== (int) $sheet->version) {
            throw ValidationException::withMessages(['version' => __('La hoja cambió después de enviarse; revisa la versión nueva.')]);
        }
        if ($user && $user->id === $sheet->user_id && $via !== 'self') {
            throw ValidationException::withMessages(['status' => __('No puedes aprobar tu propia hoja.')]);
        }
        // Nadie aprueba por otro ni se salta una etapa: el dueño aprueba la etapa interna solo si es uno de los internos de la hoja (cuenta como
        // su aprobación interna y la hoja sigue al cliente), y la etapa del cliente nunca la sustituye.
        if ($approver === null && $user !== null && $via !== 'self') {
            if ($sheet->stage === Timesheet::STAGE_INTERNAL) {
                if ($this->internal->pendingPartsOf($sheet, $user)->isNotEmpty()) {
                    return $this->internalApprove($sheet, $user, $expectedVersion);
                }
                throw ValidationException::withMessages(['status' => __('Esta hoja espera la aprobación interna.')]);
            }
            if ($this->external->pendingParts($sheet)->isNotEmpty()) {
                throw ValidationException::withMessages(['status' => __('Esta hoja espera la aprobación del cliente: nadie la aprueba por él.')]);
            }
        }
        $override = $this->guardStage($sheet, $approver, $user, $via);
        if ($approver !== null) {
            return $this->externalApprove($sheet, $approver, $via);
        }

        return $this->finalApprove($sheet, null, $user, $via, $override);
    }

    /**
     * Un aprobador externo aprueba SOLO las partes (servicios) que le tocan. La hoja queda aprobada cuando todas las partes
     * externas lo están; mientras tanto sigue enviada, esperando a los demás.
     */
    private function externalApprove(Timesheet $sheet, Approver $approver, string $via): Timesheet
    {
        $mine = $this->external->recordApproval($sheet, $approver);
        if ($mine->isEmpty()) {
            throw ValidationException::withMessages(['status' => __('No tienes partes pendientes de aprobar en esta hoja.')]);
        }
        $this->log($sheet, 'external_approved', $approver->name, $via, ['stage' => 'external', 'version' => $sheet->version,
            'services' => $mine->map(fn ($p) => $p['service']?->name)->filter()->values()->all()]);
        // Sus enlaces ya cumplieron: no hay nada más que decidir por su parte.
        ApprovalToken::where('timesheet_id', $sheet->id)->where('approver_id', $approver->id)->whereNull('used_at')->update(['used_at' => now()]);
        // Basta uno por parte: los demás aprobadores a quienes ya no les queda nada pendiente pierden su enlace.
        ApprovalToken::where('timesheet_id', $sheet->id)->where('scope', 'sheet')->whereNull('used_at')->with('approver')->get()
            ->each(function (ApprovalToken $t) use ($sheet) {
                if ($t->approver && $this->external->pendingPartsOf($sheet, $t->approver)->isEmpty()) {
                    $t->forceFill(['used_at' => now()])->save();
                }
            });
        if ($this->external->pendingParts($sheet)->isEmpty()) {
            return $this->finalApprove($sheet, $approver, null, $via, false);
        }
        return $sheet->refresh();
    }

    /** Cierra la hoja como aprobada (todas las etapas listas, o anulación del dueño) y avisa a la persona. */
    private function finalApprove(Timesheet $sheet, ?Approver $approver, ?User $user, string $via, bool $override): Timesheet
    {
        $this->freezeRates($sheet);

        $sheet->fill([
            'status' => Timesheet::APPROVED,
            'stage' => null,
            'decided_at' => now(),
            'decided_by_approver_id' => $approver?->id,
            'decided_by_user_id' => $user?->id,
            'decided_via' => $via,
            'change_notice_due_at' => null,
        ])->save();
        ApprovalToken::where('timesheet_id', $sheet->id)->whereNull('used_at')->update(['used_at' => now()]);
        $this->log($sheet, $via === 'self' ? 'self_approved' : 'approved', $approver?->name ?? $user?->name, $via,
            ['version' => $sheet->version, 'stage' => $override ? 'internal' : 'external']);
        if ($override) {
            $this->log($sheet, 'override', $user->name, $via, ['action' => 'approved', 'stage' => 'internal']);
        }

        if ($via !== 'self') {
            $this->approvals->notifyWorkerDecision($sheet, 'approved');
        }
        return $sheet;
    }

    public function return(Timesheet $sheet, ?Approver $approver, ?User $user, string $via, string $comment, ?int $expectedVersion = null): Timesheet
    {
        $comment = trim($comment);
        if (mb_strlen($comment) < 3) {
            throw ValidationException::withMessages(['comment' => __('Para devolver una hoja hay que escribir un comentario.')]);
        }
        $sheet->refresh();
        if ($sheet->status !== Timesheet::SUBMITTED) {
            throw ValidationException::withMessages(['status' => __('Esta hoja ya no está pendiente de aprobación.')]);
        }
        if ($expectedVersion !== null && $expectedVersion !== (int) $sheet->version) {
            throw ValidationException::withMessages(['version' => __('La hoja cambió después de enviarse; revisa la versión nueva.')]);
        }
        $override = $this->guardStage($sheet, $approver, $user, $via);
        if ($approver !== null && $this->external->partsOf($sheet, $approver)->isEmpty()) {
            throw ValidationException::withMessages(['status' => __('Esta hoja no tiene partes para ti.')]);
        }
        $stage = $sheet->stage ?: Timesheet::STAGE_EXTERNAL;

        $sheet->fill([
            'status' => Timesheet::RETURNED,
            'stage' => null,
            'decided_at' => now(),
            'decided_by_approver_id' => $approver?->id,
            'decided_by_user_id' => $user?->id,
            'decided_via' => $via,
            'return_comment' => mb_substr($comment, 0, 1000),
            'return_stage' => $stage,
            'change_notice_due_at' => null,
        ])->save();
        ApprovalToken::where('timesheet_id', $sheet->id)->whereNull('used_at')->update(['used_at' => now()]);
        $this->log($sheet, 'returned', $approver?->name ?? $user?->name, $via, ['comment' => $comment, 'stage' => $stage]);
        if ($override) {
            $this->log($sheet, 'override', $user->name, $via, ['action' => 'returned', 'stage' => 'internal']);
        }
        $this->approvals->notifyWorkerDecision($sheet, 'returned');
        return $sheet;
    }

    /**
     * Devuelve UN proyecto de la hoja: sus líneas pasan a una hoja propia, devuelta a la persona con el comentario, y el resto de la hoja
     * sigue su curso con las aprobaciones que ya tenía (si con eso ya no le falta nada, avanza o queda aprobada). Al reenviarse, ese
     * proyecto pasa otra vez por la aprobación interna y la del cliente. Si la hoja solo tiene ese proyecto, es la devolución de siempre.
     * $via 'internal': un aprobador interno; otro valor: el aprobador externo ($approver) o el dueño ($user), con las reglas de return().
     * @return Timesheet la hoja devuelta (la nueva, o la misma si era el único proyecto)
     */
    public function returnProject(Timesheet $sheet, int $projectId, ?Approver $approver, ?User $user, string $via, string $comment, ?int $expectedVersion = null): Timesheet
    {
        $sheet->refresh();
        $mine = $sheet->entries()->where('project_id', $projectId)->get(['id', 'service_id']);
        if ($mine->isEmpty()) {
            throw ValidationException::withMessages(['project_id' => __('Esta hoja no tiene horas de ese proyecto.')]);
        }
        $whole = fn () => $via === 'internal' ? $this->internalReturn($sheet, $user, $comment, $expectedVersion) : $this->return($sheet, $approver, $user, $via, $comment, $expectedVersion);
        if (! $sheet->entries()->where('project_id', '!=', $projectId)->exists()) {
            return $whole();
        }
        $comment = trim($comment);
        if (mb_strlen($comment) < 3) {
            throw ValidationException::withMessages(['comment' => __('Para devolver una hoja hay que escribir un comentario.')]);
        }
        if ($via === 'internal') {
            $this->guardInternal($sheet, $expectedVersion);
        } else {
            if ($sheet->status !== Timesheet::SUBMITTED) {
                throw ValidationException::withMessages(['status' => __('Esta hoja ya no está pendiente de aprobación.')]);
            }
            if ($expectedVersion !== null && $expectedVersion !== (int) $sheet->version) {
                throw ValidationException::withMessages(['version' => __('La hoja cambió después de enviarse; revisa la versión nueva.')]);
            }
            $this->guardStage($sheet, $approver, $user, $via);
            if ($approver !== null && ! $this->external->partsOf($sheet, $approver)->contains(fn ($p) => (int) $p['project']->id === $projectId)) {
                throw ValidationException::withMessages(['project_id' => __('Ese proyecto no te toca aprobarlo.')]);
            }
        }
        $stage = $sheet->stage ?: Timesheet::STAGE_EXTERNAL;
        $by = $approver?->name ?? $user?->name;
        $project = \App\Models\Project::findOrFail($projectId);

        $new = DB::transaction(function () use ($sheet, $projectId, $project, $mine, $approver, $user, $via, $comment, $stage, $by) {
            $new = Timesheet::create([
                'company_id' => $sheet->company_id, 'user_id' => $sheet->user_id, 'week_ending' => $sheet->week_ending->toDateString(),
                'part' => (int) Timesheet::where('user_id', $sheet->user_id)->where('week_ending', $sheet->week_ending->toDateString())->max('part') + 1,
                'period_start' => $sheet->period_start?->toDateString(), 'period_end' => $sheet->period_end?->toDateString(), 'project_id' => $projectId,
                'status' => Timesheet::RETURNED, 'stage' => null, 'version' => $sheet->version, 'submitted_at' => $sheet->submitted_at, 'late' => $sheet->late,
                'submission_note' => $sheet->submission_note, 'decided_at' => now(), 'decided_by_approver_id' => $approver?->id, 'decided_by_user_id' => $user?->id,
                'decided_via' => $via, 'return_comment' => mb_substr($comment, 0, 1000), 'return_stage' => $stage,
            ]);
            // Las líneas del proyecto cambian de hoja (sin pasar por el modelo: la hoja de origen está enviada y bloqueada).
            TimeEntry::whereIn('id', $mine->pluck('id'))->update(['timesheet_id' => $new->id]);
            $sheet->internalApprovals()->where('project_id', $projectId)->delete();
            $sheet->externalApprovals()->whereIn('service_id', $mine->pluck('service_id')->filter()->unique()->all() ?: [0])->delete();
            $new->recalcTotal();
            $sheet->refresh()->recalcTotal();
            $this->log($new, 'returned', $by, $via, ['comment' => $comment, 'stage' => $stage, 'project' => $project->code, 'from_sheet' => $sheet->id]);
            $this->log($sheet, 'project_returned', $by, $via, ['comment' => $comment, 'stage' => $stage, 'project' => $project->code, 'to_sheet' => $new->id]);
            return $new;
        });

        // Lo que queda de la hoja: si ya no le falta ninguna aprobación en su etapa, avanza (o queda aprobada).
        $sheet->refresh();
        if ($sheet->stage === Timesheet::STAGE_INTERNAL && $this->internal->pendingParts($sheet)->isEmpty()) {
            $this->finishInternal($sheet, $user);
        } elseif ($sheet->stage === Timesheet::STAGE_EXTERNAL && $this->external->pendingParts($sheet)->isEmpty()) {
            $this->finalApprove($sheet, null, null, $via === 'internal' ? 'app' : $via, false);
        }
        $this->approvals->notifyWorkerDecision($new, 'returned', $by);
        return $new->refresh();
    }

    /**
     * El dueño reabre una hoja aprobada (se aprobó por error o hay que corregirla): vuelve a la persona como devuelta, con el motivo, y
     * tiene que reenviarse y aprobarse de nuevo. No se reabre lo que ya se facturó, ni lo que cuenta en una comisión calculada.
     */
    public function reopen(Timesheet $sheet, User $owner, string $comment): Timesheet
    {
        $comment = trim($comment);
        if (mb_strlen($comment) < 3) {
            throw ValidationException::withMessages(['comment' => __('Escribe el motivo para reabrir la hoja.')]);
        }
        $sheet->refresh();
        if ($sheet->status !== Timesheet::APPROVED) {
            throw ValidationException::withMessages(['status' => __('Solo se puede reabrir una hoja aprobada.')]);
        }
        $entries = $sheet->entries()->get();
        if ($sheet->contractor_invoice_id || $entries->whereNotNull('sales_sync_id')->isNotEmpty()) {
            throw ValidationException::withMessages(['status' => __('Esta hoja ya se facturó: no se puede reabrir.')]);
        }
        if (\App\Models\CommissionResult::whereIn('task_id', $entries->pluck('task_id')->filter()->unique())->exists()) {
            throw ValidationException::withMessages(['status' => __('Esta hoja tiene horas de una tarea con comisión calculada: reabre primero esa tarea.')]);
        }
        $sheet->fill([
            'status' => Timesheet::RETURNED, 'stage' => null, 'decided_at' => now(), 'decided_by_approver_id' => null, 'decided_by_user_id' => $owner->id,
            'decided_via' => 'reopen', 'return_comment' => mb_substr($comment, 0, 1000), 'return_stage' => 'internal', 'change_notice_due_at' => null,
        ])->save();
        $this->log($sheet, 'reopened', $owner->name, 'app', ['comment' => $comment, 'stage' => 'internal']);
        $this->approvals->notifyWorkerDecision($sheet, 'returned', $owner->name);
        return $sheet->refresh();
    }

    /**
     * El cliente no aprueba y no va a aprobar, pero las horas son reales y la compañía las aprobó: el dueño cierra la hoja. Queda aprobada
     * por la compañía (cuenta para facturar al consultor y para la comisión) y NO se factura al cliente. Con motivo; firma el controlador.
     */
    public function closeByCompany(Timesheet $sheet, User $owner, string $reason): Timesheet
    {
        $reason = $this->reason($reason, __('Escribe el motivo para cerrar la hoja.'));
        $sheet->refresh();
        if ($sheet->status !== Timesheet::SUBMITTED || $sheet->stage !== Timesheet::STAGE_EXTERNAL) {
            throw ValidationException::withMessages(['status' => __('Solo se cierra una hoja que espera la aprobación del cliente.')]);
        }
        $this->freezeRates($sheet);
        $sheet->fill([
            'status' => Timesheet::APPROVED, 'stage' => null, 'decided_at' => now(), 'decided_by_approver_id' => null, 'decided_by_user_id' => $owner->id,
            'decided_via' => 'company_close', 'closed_by_company' => true, 'hold_until' => null, 'hold_reason' => null, 'change_notice_due_at' => null,
        ])->save();
        ApprovalToken::where('timesheet_id', $sheet->id)->whereNull('used_at')->update(['used_at' => now()]);
        $this->log($sheet, 'closed_by_company', $owner->name, 'app', ['comment' => $reason, 'version' => $sheet->version]);
        $this->approvals->notifyWorkerDecision($sheet, 'approved', $owner->name);
        return $sheet->refresh();
    }

    /**
     * Anula una hoja cuyas horas no valen (duplicadas, mal entradas, de otra persona): sus entradas se borran y la hoja queda como anulada,
     * con lo que tenía en el historial. No se anula lo que ya se facturó ni lo que cuenta en una comisión calculada.
     */
    public function voidSheet(Timesheet $sheet, User $owner, string $reason): Timesheet
    {
        $reason = $this->reason($reason, __('Escribe el motivo para anular la hoja.'));
        $sheet->refresh();
        if ($sheet->status === Timesheet::VOID) {
            throw ValidationException::withMessages(['status' => __('Esta hoja ya está anulada.')]);
        }
        if ($sheet->status === Timesheet::DRAFT) {
            throw ValidationException::withMessages(['status' => __('Un borrador no se anula: sus horas se borran desde la semana.')]);
        }
        $entries = $sheet->entries()->with('project:id,code')->get();
        if ($sheet->contractor_invoice_id || $entries->whereNotNull('sales_sync_id')->isNotEmpty()) {
            throw ValidationException::withMessages(['status' => __('Esta hoja ya se facturó: no se puede anular.')]);
        }
        if (\App\Models\CommissionResult::whereIn('task_id', $entries->pluck('task_id')->filter()->unique())->exists()) {
            throw ValidationException::withMessages(['status' => __('Esta hoja tiene horas de una tarea con comisión calculada: reabre primero esa tarea.')]);
        }
        $was = $entries->map(fn ($e) => ['date' => $e->work_date->toDateString(), 'project' => $e->project?->code, 'hours' => (float) $e->hours])->values()->all();
        DB::transaction(function () use ($sheet, $owner, $reason, $entries, $was) {
            TimeEntry::whereIn('id', $entries->pluck('id'))->delete();
            $sheet->fill([
                'status' => Timesheet::VOID, 'stage' => null, 'total_hours' => 0, 'voided_at' => now(), 'void_reason' => $reason, 'decided_at' => now(),
                'decided_by_approver_id' => null, 'decided_by_user_id' => $owner->id, 'decided_via' => 'void', 'hold_until' => null, 'hold_reason' => null,
                'change_notice_due_at' => null,
            ])->save();
            ApprovalToken::where('timesheet_id', $sheet->id)->whereNull('used_at')->update(['used_at' => now()]);
            $this->log($sheet, 'voided', $owner->name, 'app', ['comment' => $reason, 'hours' => round(array_sum(array_column($was, 'hours')), 2), 'entries' => $was]);
        });
        return $sheet->refresh();
    }

    /** Pone la hoja en pausa hasta una fecha (o la quita con $until null): solo detiene los recordatorios; las fechas de las horas no se tocan. */
    public function hold(Timesheet $sheet, User $owner, ?string $until, string $reason = ''): Timesheet
    {
        $sheet->refresh();
        if ($sheet->status !== Timesheet::SUBMITTED) {
            throw ValidationException::withMessages(['status' => __('Solo se pone en pausa una hoja enviada que espera una aprobación.')]);
        }
        if ($until === null) {
            $sheet->fill(['hold_until' => null, 'hold_reason' => null])->save();
            $this->log($sheet, 'unheld', $owner->name, 'app', []);
            return $sheet->refresh();
        }
        if ($until < CarbonImmutable::now($sheet->company->timezone)->toDateString()) {
            throw ValidationException::withMessages(['until' => __('La fecha de la pausa no puede ser pasada.')]);
        }
        $reason = $this->reason($reason, __('Escribe el motivo de la pausa.'));
        $sheet->fill(['hold_until' => $until, 'hold_reason' => mb_substr($reason, 0, 500)])->save();
        $this->log($sheet, 'held', $owner->name, 'app', ['comment' => $reason, 'until' => $until]);
        return $sheet->refresh();
    }

    private function reason(string $text, string $message): string
    {
        $text = trim($text);
        if (mb_strlen($text) < 3) {
            throw ValidationException::withMessages(['comment' => $message]);
        }
        return mb_substr($text, 0, 1000);
    }

    /**
     * El aprobador externo no decide mientras la hoja está en la etapa interna. El dueño sí (R6, "override").
     * @return bool true si es una anulación del dueño sobre la etapa interna
     */
    private function guardStage(Timesheet $sheet, ?Approver $approver, ?User $user, string $via): bool
    {
        if ($sheet->stage !== Timesheet::STAGE_INTERNAL || $via === 'self') {
            return false;
        }
        if ($approver !== null || $user === null || ! $user->isOwner() || ! InternalApprovalService::OWNER_CAN_OVERRIDE) {
            throw ValidationException::withMessages(['status' => __('Esta hoja espera la aprobación interna.')]);
        }
        return true;
    }

    /** Un supervisor interno aprueba todas sus partes pendientes de la hoja. Si con eso quedan todas, pasa al externo. */
    public function internalApprove(Timesheet $sheet, User $user, ?int $expectedVersion): Timesheet
    {
        $sheet->refresh();
        $this->guardInternal($sheet, $expectedVersion);
        $parts = $this->internal->recordApproval($sheet, $user);
        if ($parts->isEmpty()) {
            throw ValidationException::withMessages(['status' => __('No tienes partes pendientes de aprobar en esta hoja.')]);
        }
        $this->log($sheet, 'internal_approved', $user->name, 'app', ['stage' => 'internal', 'version' => $sheet->version,
            'projects' => $parts->pluck('project.code')->unique()->values()->all(), 'services' => $parts->pluck('service.name')->values()->all()]);
        if ($this->internal->pendingParts($sheet)->isEmpty()) {
            $this->finishInternal($sheet, $user);
        }
        return $sheet->refresh();
    }

    /** R3: la devolución interna vuelve la hoja completa a la persona. */
    public function internalReturn(Timesheet $sheet, User $user, string $comment, ?int $expectedVersion): Timesheet
    {
        $comment = trim($comment);
        if (mb_strlen($comment) < 3) {
            throw ValidationException::withMessages(['comment' => __('Para devolver una hoja hay que escribir un comentario.')]);
        }
        $sheet->refresh();
        $this->guardInternal($sheet, $expectedVersion);
        $sheet->fill([
            'status' => Timesheet::RETURNED, 'stage' => null, 'decided_at' => now(), 'decided_by_approver_id' => null,
            'decided_by_user_id' => $user->id, 'decided_via' => 'internal', 'return_comment' => mb_substr($comment, 0, 1000), 'return_stage' => 'internal',
            'change_notice_due_at' => null,
        ])->save();
        $this->log($sheet, 'returned', $user->name, 'internal', ['comment' => $comment, 'stage' => 'internal']);
        $this->approvals->notifyWorkerDecision($sheet, 'returned', $user->name);
        return $sheet;
    }

    private function guardInternal(Timesheet $sheet, ?int $expectedVersion): void
    {
        if ($sheet->status !== Timesheet::SUBMITTED || $sheet->stage !== Timesheet::STAGE_INTERNAL) {
            throw ValidationException::withMessages(['status' => __('Esta hoja ya no está pendiente de aprobación interna.')]);
        }
        if ($expectedVersion !== null && $expectedVersion !== (int) $sheet->version) {
            throw ValidationException::withMessages(['version' => __('La hoja cambió después de enviarse; revisa la versión nueva.')]);
        }
    }

    /** Envía los avisos de "la hoja cambió" cuya espera ya venció. Corre cada minuto por cron. */
    public function sendDueChangeNotices(): int
    {
        $n = 0;
        Timesheet::where('status', Timesheet::SUBMITTED)
            ->whereNotNull('change_notice_due_at')->where('change_notice_due_at', '<=', now())
            ->each(function (Timesheet $sheet) use (&$n) {
                if ($sheet->stage === Timesheet::STAGE_INTERNAL) {
                    $this->internal->notify($sheet, 'changed');
                } else {
                    $this->external->notify($sheet, 'changed');
                }
                $sheet->forceFill(['change_notice_due_at' => null, 'last_notified_version' => $sheet->version])->save();
                $n++;
            });
        return $n;
    }
}
