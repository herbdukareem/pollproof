<?php

namespace App\Http\Controllers\Api;

use App\Enums\Feature;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Incident;
use App\Models\User;
use App\Services\AlertService;
use App\Services\AuditLogger;
use App\Services\IncidentEscalation;
use App\Services\IncidentReporter;
use App\Support\DeskScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class IncidentController extends Controller
{
    public const TYPES = ['disruption', 'vote_buying', 'bvas_problem', 'agent_turned_away', 'materials_late', 'other'];

    public function __construct(private readonly AuditLogger $audit, private readonly AlertService $alerts, private readonly IncidentReporter $reporter) {}

    public function store(Request $request): JsonResponse
    {
        $request->user()->campaign->abortIfDeclared();
        $user = $request->user();
        $data = $request->validate([
            'type' => ['required', 'in:'.implode(',', self::TYPES)],
            'severity' => ['required', 'in:low,medium,high'],
            'description' => ['required', 'string', 'max:2000'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'occurred_at' => ['required', 'date'],
            'media' => ['nullable', 'array', 'max:5'],
            'media.*' => ['file', 'mimetypes:image/jpeg,image/png,image/webp,video/mp4,audio/mpeg,audio/mp4,audio/aac,audio/ogg', 'max:20480'],
            'client_ref' => ['nullable', 'uuid'],
        ]);
        if (($data['client_ref'] ?? null) && ($seen = Incident::where('user_id', $user->id)->where('client_ref', $data['client_ref'])->first())) {
            return response()->json(['id' => $seen->id, 'status' => $seen->status]);
        }
        $paths = collect($request->file('media', []))
            ->map(fn ($f) => $f->store("campaigns/{$user->campaign_id}/incidents", config('pollproof.evidence_disk')))
            ->all();

        $incident = $this->reporter->report($user, $data['type'], $data['severity'], $data['description'], $data['occurred_at'],
            $data['latitude'] ?? null, $data['longitude'] ?? null, $paths, $data['client_ref'] ?? null);
        $this->audit->log($user, 'incident.reported', $incident, ['type' => $incident->type, 'severity' => $incident->severity], $request->ip());

        return response()->json(['id' => $incident->id, 'status' => $incident->status], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', 'in:open,handling,resolved'],
            'type' => ['nullable', 'in:'.implode(',', self::TYPES)],
            'severity' => ['nullable', 'in:high,medium,low'],
            'search' => ['nullable', 'string', 'max:60'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
            'sort' => ['nullable', 'in:latest,severity'],
            'escalated' => ['nullable', 'boolean'],
            'id' => ['nullable', 'integer'],
        ]);
        $desk = DeskScope::lgaIds($request->user());
        $scope = fn (array $skip = []) => Incident::where('campaign_id', $request->user()->campaign_id)
            ->when($desk !== null, fn ($q) => $q->whereHas('pollingUnit.ward', fn ($w) => $w->whereIn('lga_id', $desk)))
            ->when(! in_array('status', $skip) ? $data['status'] ?? null : null, fn ($q, $s) => $q->where('status', $s))
            ->when(! in_array('type', $skip) ? $data['type'] ?? null : null, fn ($q, $t) => $q->where('type', $t))
            ->when($data['severity'] ?? null, fn ($q, $s) => $q->where('severity', $s))
            // The escalation queue: what the call centre could not settle.
            ->when($data['escalated'] ?? false, fn ($q) => $q->whereNotNull('escalated_at'))
            ->when($data['id'] ?? null, fn ($q, $id) => $q->whereKey($id))
            ->when($data['search'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->whereLike('description', "%{$s}%")
                ->orWhereHas('pollingUnit', fn ($u) => $u->whereLike('code', "%{$s}%")->orWhereLike('name', "%{$s}%"))));
        $incidents = $scope()
            ->with(['pollingUnit:id,code,name', 'user:id,name,code', 'videos:id,incident_id,duration_s,captured_at,completed_at',
                'manager:id,name', 'managerNotice:id,read_at', 'escalator:id,name,phone'])
            ->when(($data['sort'] ?? 'latest') === 'severity', fn ($q) => $q->orderByRaw("CASE severity WHEN 'high' THEN 0 WHEN 'medium' THEN 1 ELSE 2 END"))
            ->latest('id') // latest reported first
            ->paginate((int) ($data['per_page'] ?? 25));

        // Counts for the filter chips: each counted with the other filters applied.
        $incidents = $incidents->toArray() + ['counts' => [
            'types' => $scope(['type'])->selectRaw('type, COUNT(*) c')->groupBy('type')->pluck('c', 'type'),
            'status' => $scope(['status'])->selectRaw('status, COUNT(*) c')->groupBy('status')->pluck('c', 'status'),
            'escalated_open' => $scope(['status'])->whereNotNull('escalated_at')->where('status', '!=', 'resolved')->count(),
        ]];

        return response()->json($incidents);
    }

    public function update(Request $request, Incident $incident): JsonResponse
    {
        $user = $request->user();
        abort_unless($incident->campaign_id === $user->campaign_id, 404);
        abort_unless(DeskScope::coversLga($user, $incident->pollingUnit?->ward?->lga_id), 403, 'This incident is not in the LGAs on your desk.');
        $data = $request->validate([
            'status' => ['nullable', 'in:open,handling,resolved'],
            'assigned_to' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:1000'],
            // Send it to someone in the field to check (assigned tasks feature): the unit's agent or the ward supervisor.
            'send_to' => ['nullable', 'in:unit_agent,ward_supervisor'],
            'instruction' => ['required_with:send_to', 'nullable', 'string', 'max:500'],
        ]);
        $updates = $incident->updates ?? [];
        if ($data['send_to'] ?? null) {
            abort_unless($user->campaign->has(Feature::AssignedTasks), 403, 'Sending incidents to the field is not turned on for this campaign.');
            $to = $data['send_to'] === 'unit_agent'
                ? $incident->pollingUnit?->agent
                : User::where('role', Role::WardSupervisor)->where('ward_id', $incident->pollingUnit?->ward_id)->whereNull('deactivated_at')->first();
            abort_unless($to, 422, $data['send_to'] === 'unit_agent' ? 'This unit has no agent to send it to.' : 'This ward has no supervisor to send it to.');
            $incident->forceFill(['assigned_user_id' => $to->id, 'instruction' => $data['instruction'], 'response' => null, 'responded_at' => null]);
            $updates[] = ['at' => now()->toIso8601String(), 'by' => $user->name, 'text' => "Sent to {$to->name} to check: {$data['instruction']}"];
        }
        if ($data['note'] ?? null) {
            $updates[] = ['at' => now()->toIso8601String(), 'by' => $user->name, 'text' => $data['note']];
        }
        $incident->update(array_filter([
            'status' => $data['status'] ?? null,
            'assigned_to' => $data['assigned_to'] ?? null,
        ]) + ['updates' => $updates]);
        if ($incident->status === 'resolved') {
            $this->alerts->clear($incident->campaign_id, "incident:{$incident->id}");
            app(IncidentEscalation::class)->standDown($incident->fresh(), $user);
        }
        $this->audit->log($user, 'incident.updated', $incident, $data, $request->ip());

        return response()->json($incident->fresh());
    }

    /**
     * Up to the situation room and the LGA's incident manager: when somebody is in danger, the
     * unit cannot open, two people dispute a result, or everything has been tried. Both why and
     * what was already tried are required, so nobody has to make the same calls again.
     */
    public function escalate(Request $request, Incident $incident, IncidentEscalation $escalation): JsonResponse
    {
        $user = $request->user();
        abort_unless($incident->campaign_id === $user->campaign_id, 404);
        abort_unless($user->campaign->has(Feature::IncidentEscalation), 403, 'Escalating incidents is not turned on for this campaign.');
        abort_unless(DeskScope::coversLga($user, $incident->pollingUnit?->ward?->lga_id), 403, 'This incident is not in the LGAs on your desk.');
        $data = $request->validate(['reason' => ['required', 'string', 'max:500'], 'tried' => ['required', 'string', 'max:500']]);
        $incident = $escalation->escalate($incident, $user, $data['reason'], $data['tried']);
        $this->audit->log($user, 'incident.escalated', $incident, $data + ['manager_id' => $incident->manager_id], $request->ip());

        return response()->json($incident->load(['manager:id,name', 'managerNotice:id,read_at', 'escalator:id,name,phone']));
    }

    /** What the incident manager said: written by them, or by whoever took their call. */
    public function managerResponse(Request $request, Incident $incident, IncidentEscalation $escalation): JsonResponse
    {
        $user = $request->user();
        abort_unless($incident->campaign_id === $user->campaign_id && $incident->escalated_at, 404);
        abort_unless($incident->manager_id === $user->id || in_array($user->role, [Role::SituationRoom, Role::Dg, Role::Legal, Role::CallCentre, Role::CallCentreSupervisor], true), 403);
        $data = $request->validate(['response' => ['required', 'string', 'max:2000']]);
        $incident = $escalation->recordResponse($incident, $user, $data['response']);
        $this->audit->log($user, 'incident.manager_response', $incident, [], $request->ip());

        return response()->json($incident->load(['manager:id,name', 'managerNotice:id,read_at', 'escalator:id,name,phone']));
    }
}
