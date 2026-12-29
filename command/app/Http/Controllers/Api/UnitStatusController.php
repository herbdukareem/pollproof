<?php

namespace App\Http\Controllers\Api;

use App\Enums\Feature;
use App\Http\Controllers\Controller;
use App\Models\PollingUnit;
use App\Models\UnitProblem;
use App\Models\UnitStatusEvent;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\DeskScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Polling day at each unit, step by step, as the agent taps it: arrived, officials present,
 * materials complete, BVAS working, accreditation and voting started, voting ended, counting
 * started, result announced, EC8A pasted. The command room sees a unit open before any result
 * exists. A No is the report: it lists the unit under Problems on the ground until a desk rings
 * the agent and marks it handled. A later No at the same unit opens it again.
 */
class UnitStatusController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->campaign->has(Feature::UnitSteps), 403, 'Polling-unit status is not turned on for this campaign.');
        $unit = $user->pollingUnit;
        abort_unless($unit, 422, 'You are not assigned to a polling unit.');
        $data = $request->validate([
            'step' => ['required', Rule::in(array_keys(UnitStatusEvent::STEPS))],
            'answer' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:500'],
            'captured_at' => ['required', 'date'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'client_id' => ['nullable', 'uuid'],
        ]);
        if ($data['client_id'] ?? null) {
            $again = UnitStatusEvent::where('client_id', $data['client_id'])->first();
            if ($again) {
                return response()->json($this->presentEvent($again)); // a retried send
            }
        }

        $event = DB::transaction(function () use ($user, $unit, $data) {
            $event = UnitStatusEvent::create([
                'campaign_id' => $user->campaign_id, 'polling_unit_id' => $unit->id, 'user_id' => $user->id,
                'step' => $data['step'], 'answer' => (bool) $data['answer'], 'note' => $data['note'] ?? null,
                'latitude' => $data['latitude'] ?? null, 'longitude' => $data['longitude'] ?? null,
                'captured_at' => $data['captured_at'], 'client_id' => $data['client_id'] ?? null,
            ]);
            $problem = UnitProblem::where('polling_unit_id', $unit->id)->where('step', $data['step'])->first();
            if (! $event->answer) {
                UnitProblem::updateOrCreate(
                    ['polling_unit_id' => $unit->id, 'step' => $data['step']],
                    ['campaign_id' => $user->campaign_id, 'event_id' => $event->id, 'note' => $event->note, 'opened_at' => now(),
                        'handled_by' => null, 'handled_at' => null, 'handled_note' => null],
                );
            } elseif ($problem && ! $problem->handled_at) {
                // The agent says it's now fine: close it, in their name.
                $problem->update(['handled_by' => $user->id, 'handled_at' => now(), 'handled_note' => 'The agent reported it fixed.']);
            }

            return $event;
        });
        $this->audit->log($user, 'unit_status.reported', $event, ['step' => $event->step, 'answer' => $event->answer], $request->ip());

        return response()->json($this->presentEvent($event), 201);
    }

    /** Units where an agent answered No, newest first, in the desk's LGAs; the handled ones under their own tab. */
    public function problems(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate(['status' => ['nullable', 'in:open,handled'], 'step' => ['nullable', Rule::in(array_keys(UnitStatusEvent::STEPS))]]);
        $desk = DeskScope::lgaIds($user);
        $base = fn () => UnitProblem::where('unit_problems.campaign_id', $user->campaign_id)
            ->when($desk !== null, fn ($q) => $q->whereHas('pollingUnit.ward', fn ($w) => $w->whereIn('lga_id', $desk)));
        $open = ($data['status'] ?? 'open') === 'open';
        $rows = $base()
            ->when($open, fn ($q) => $q->whereNull('handled_at'), fn ($q) => $q->whereNotNull('handled_at'))
            ->when($data['step'] ?? null, fn ($q, $s) => $q->where('step', $s))
            ->with(['pollingUnit.ward.lga', 'pollingUnit.agent:id,name,code,phone,polling_unit_id', 'handler:id,name'])
            ->orderByDesc($open ? 'opened_at' : 'handled_at')->limit(300)->get();
        $phones = $user->role->canSeePhones();

        return response()->json([
            'data' => $rows->map(fn (UnitProblem $p) => [
                'id' => $p->id,
                'step' => $p->step,
                'problem' => UnitStatusEvent::PROBLEMS[$p->step] ?? $p->step,
                'note' => $p->note,
                'opened_at' => $p->opened_at,
                'unit' => ['id' => $p->pollingUnit->id, 'code' => $p->pollingUnit->code, 'name' => $p->pollingUnit->name, 'ward' => $p->pollingUnit->ward->name, 'lga' => $p->pollingUnit->ward->lga->name],
                'agent' => $p->pollingUnit->agent ? ['name' => $p->pollingUnit->agent->name, 'code' => $p->pollingUnit->agent->code, 'phone' => $phones ? $p->pollingUnit->agent->phone : null] : null,
                'handled_at' => $p->handled_at,
                'handled_by' => $p->handler?->name,
                'handled_note' => $p->handled_note,
            ]),
            'counts' => [
                'open' => $base()->whereNull('handled_at')->count(),
                'handled' => $base()->whereNotNull('handled_at')->count(),
                'by_step' => $base()->whereNull('handled_at')->selectRaw('step, COUNT(*) c')->groupBy('step')->pluck('c', 'step'),
            ],
            'labels' => UnitStatusEvent::PROBLEMS,
        ]);
    }

    /** "Rang the agent, sorted": a desk marks a problem handled and says how. */
    public function handle(Request $request, UnitProblem $problem): JsonResponse
    {
        $user = $request->user();
        abort_unless($problem->campaign_id === $user->campaign_id, 404);
        abort_unless(DeskScope::coversLga($user, $problem->pollingUnit?->ward?->lga_id), 403, 'This unit is not in the LGAs on your desk.');
        $data = $request->validate(['note' => ['required', 'string', 'max:500']]);
        $problem->update(['handled_by' => $user->id, 'handled_at' => now(), 'handled_note' => $data['note']]);
        $this->audit->log($user, 'unit_problem.handled', $problem, ['note' => $data['note']], $request->ip());

        return response()->json(['id' => $problem->id, 'handled_at' => $problem->handled_at, 'handled_by' => $user->name]);
    }

    /** How far polling day has got: for each step, the units whose latest answer is yes, and no. */
    public function summary(Request $request): JsonResponse
    {
        $campaignId = $request->user()->campaign_id;
        $latest = UnitStatusEvent::where('campaign_id', $campaignId)
            ->whereIn('id', UnitStatusEvent::where('campaign_id', $campaignId)->selectRaw('MAX(id)')->groupBy('polling_unit_id', 'step'))
            ->selectRaw('step, SUM(answer = 1) yes, SUM(answer = 0) no')->groupBy('step')->get()->keyBy('step');

        return response()->json([
            'units' => PollingUnit::where('campaign_id', $campaignId)->count(),
            'reporting' => UnitStatusEvent::where('campaign_id', $campaignId)->distinct()->count('polling_unit_id'),
            'steps' => collect(UnitStatusEvent::STEPS)->map(fn ($label, $step) => [
                'step' => $step, 'label' => $label, 'yes' => (int) ($latest[$step]->yes ?? 0), 'no' => (int) ($latest[$step]->no ?? 0),
            ])->values(),
            'open_problems' => UnitProblem::where('campaign_id', $campaignId)->whereNull('handled_at')->count(),
        ]);
    }

    /** @return array<string, array{answer: bool, at: string}> the agent's latest answer to each step */
    public static function stepsFor(User $agent): array
    {
        if (! $agent->polling_unit_id) {
            return [];
        }

        return UnitStatusEvent::where('polling_unit_id', $agent->polling_unit_id)->orderBy('id')->get()
            ->mapWithKeys(fn (UnitStatusEvent $e) => [$e->step => ['answer' => $e->answer, 'at' => $e->captured_at->toIso8601String()]])->all();
    }

    private function presentEvent(UnitStatusEvent $e): array
    {
        return ['id' => $e->id, 'step' => $e->step, 'answer' => $e->answer, 'captured_at' => $e->captured_at];
    }
}
