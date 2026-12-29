<?php

namespace App\Http\Controllers\Api;

use App\Enums\Feature;
use App\Http\Controllers\Controller;
use App\Models\PollingUnit;
use App\Models\ResultSubmission;
use App\Services\AuditLogger;
use App\Services\Races;
use App\Services\ResultRecorder;
use App\Support\DeskScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A result typed on the dashboard from figures an agent reads out over the phone, because their
 * unit could not send it. It is recorded under the unit's agent, marked as filed on their behalf
 * with the name of whoever typed it. Figures that do not add up are warned about and still saved:
 * a form that refuses them forces the person on the phone to alter a figure or give up.
 */
class DeskResultController extends Controller
{
    public function __construct(private readonly ResultRecorder $recorder, private readonly AuditLogger $audit) {}

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->campaign->has(Feature::DeskResults), 403, 'Results taken down by phone are not turned on for this campaign.');
        $data = $request->validate([
            'polling_unit_id' => ['required', 'integer'],
            'election' => ['nullable', 'string', 'max:12'],
            'votes' => ['required', 'array', 'min:1'],
            'votes.*' => ['integer', 'min:0'],
            'accredited' => ['required', 'integer', 'min:0'],
            'rejected' => ['required', 'integer', 'min:0'],
            'registered' => ['nullable', 'integer', 'min:0'],
            'written_total_valid' => ['nullable', 'integer', 'min:0'],
            'written_total_cast' => ['nullable', 'integer', 'min:0'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $unit = PollingUnit::where('campaign_id', $user->campaign_id)->with('ward')->findOrFail($data['polling_unit_id']);
        // Checked here, against the unit's own LGA, whatever the browser's picker offered.
        abort_unless(DeskScope::coversLga($user, $unit->ward->lga_id), 403, "{$unit->code} is not in the LGAs on your desk.");
        $race = Races::forAgent($user, $unit, $data['election'] ?? null);
        $race->abortIfDeclared();
        $agent = $unit->agent ?? $user;

        $result = $this->recorder->record(
            agent: $agent,
            unit: $unit,
            election: $race,
            votes: array_change_key_case($data['votes'], CASE_UPPER),
            accredited: (int) $data['accredited'],
            rejected: (int) $data['rejected'],
            capturedAt: now()->toIso8601String(),
            correctionReason: $data['note'] ?? null,
            channel: 'desk',
            registered: isset($data['registered']) ? (int) $data['registered'] : null,
            writtenTotalValid: isset($data['written_total_valid']) ? (int) $data['written_total_valid'] : null,
            writtenTotalCast: isset($data['written_total_cast']) ? (int) $data['written_total_cast'] : null,
            asWritten: true,
            filedBy: $user,
        );
        $this->audit->log($user, $result->held ? 'result.held' : 'result.filed_on_behalf', $result, ['unit' => $unit->code, 'race' => $race->code, 'agent_id' => $agent->id], $request->ip());

        return response()->json([
            'id' => $result->id,
            'held' => (bool) $result->held,
            'flags' => $result->flags ?? [],
            'total_valid' => $result->total_valid,
            'total_cast' => $result->total_cast,
            'message' => $result->held
                ? "{$unit->code} already had a result, so this one is held until a verifier compares both."
                : "Saved for {$unit->code}, filed on the agent's behalf.",
        ], 201);
    }

    /** The units a desk may file for, by ward, for the + button's picker. */
    public function units(Request $request): JsonResponse
    {
        $user = $request->user();
        $lgaIds = DeskScope::lgaIds($user);
        $units = PollingUnit::where('polling_units.campaign_id', $user->campaign_id)
            ->join('wards', 'wards.id', '=', 'polling_units.ward_id')
            ->join('lgas', 'lgas.id', '=', 'wards.lga_id')
            ->when($lgaIds !== null, fn ($q) => $q->whereIn('lgas.id', $lgaIds))
            ->orderBy('lgas.name')->orderBy('wards.name')->orderBy('polling_units.code')
            ->get(['polling_units.id', 'polling_units.code', 'polling_units.name', 'wards.id as ward_id', 'wards.name as ward', 'lgas.id as lga_id', 'lgas.name as lga']);

        return response()->json(['data' => $units, 'has_result' => ResultSubmission::whereIn('polling_unit_id', $units->pluck('id'))->where('is_current', true)->distinct()->pluck('polling_unit_id')]);
    }
}
