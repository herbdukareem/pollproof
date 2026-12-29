<?php

namespace App\Http\Controllers\Api;

use App\Enums\Feature;
use App\Http\Controllers\Controller;
use App\Models\PollingUnit;
use App\Models\ResultSheet;
use App\Services\AuditLogger;
use App\Services\Races;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Photographs of each ballot's result sheet, sent apart from the typed figures. A sheet is the
 * evidence behind a result and is never counted as one. Photographing a sheet again keeps the
 * first picture, so "it was blurred" can always be told from "it said something different".
 */
class ResultSheetController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->campaign->has(Feature::SheetPhotos), 403, 'Sheet photos are not turned on for this campaign.');
        $data = $request->validate([
            'election' => ['nullable', 'string', 'max:12'],
            'polling_unit_id' => ['nullable', 'integer'],
            'form' => ['nullable', 'in:EC8A,EC8B,EC8C,EC8D'],
            'photo' => ['required', 'image', 'max:10240'],
            'photo_sha256' => ['required', 'string', 'size:64'],
            'captured_at' => ['required', 'date'],
            'retake_reason' => ['nullable', 'string', 'max:255'],
        ]);
        $unit = $this->unitFor($user, $data['polling_unit_id'] ?? null);
        $race = Races::forAgent($user, $unit, $data['election'] ?? null);
        $race->abortIfDeclared();

        $actual = hash_file('sha256', $request->file('photo')->getRealPath());
        abort_unless(strtolower($data['photo_sha256']) === $actual, 422, 'The photo does not match its fingerprint. Take it again.');

        $existing = ResultSheet::where('polling_unit_id', $unit->id)->where('election_id', $race->id)->where('photo_sha256', $actual)->first();
        if ($existing) {
            return response()->json($this->present($existing)); // the phone retried a send that had gone through
        }
        $first = ResultSheet::where('polling_unit_id', $unit->id)->where('election_id', $race->id)->whereNull('retake_of_id')->oldest('id')->first();

        $sheet = ResultSheet::create([
            'campaign_id' => $user->campaign_id,
            'election_id' => $race->id,
            'polling_unit_id' => $unit->id,
            'user_id' => $user->id,
            'form' => $data['form'] ?? 'EC8A',
            'photo_path' => $request->file('photo')->store("campaigns/{$user->campaign_id}/sheets", config('pollproof.evidence_disk')),
            'photo_sha256' => $actual,
            'retake_of_id' => $first?->id,
            'retake_reason' => $first ? ($data['retake_reason'] ?? null) : null,
            'captured_at' => $data['captured_at'],
        ]);
        $this->audit->log($user, $first ? 'sheet.retaken' : 'sheet.photographed', $sheet, ['unit' => $unit->code, 'race' => $race->code, 'sha256' => $actual], $request->ip());

        return response()->json($this->present($sheet), 201);
    }

    /** Every sheet photographed at a unit, by race, the first of each kept at the top. */
    public function forUnit(Request $request, PollingUnit $unit): JsonResponse
    {
        abort_unless($unit->campaign_id === $request->user()->campaign_id, 404);
        $sheets = ResultSheet::where('polling_unit_id', $unit->id)->with(['election:id,name,code', 'user:id,name,code'])
            ->orderBy('election_id')->orderBy('id')->get();

        return response()->json(['data' => $sheets->map(fn ($s) => $this->present($s))->values()]);
    }

    public function photo(Request $request, ResultSheet $sheet): StreamedResponse
    {
        abort_unless($sheet->campaign_id === $request->user()->campaign_id, 404);
        $this->audit->log($request->user(), 'sheet.viewed', $sheet, [], $request->ip());

        return Storage::disk(config('pollproof.evidence_disk'))->response($sheet->photo_path);
    }

    /** An agent's own unit; a ward supervisor may name any unit in their ward. */
    private function unitFor($user, ?int $unitId): PollingUnit
    {
        if ($unitId === null || $unitId === $user->polling_unit_id) {
            abort_unless($user->pollingUnit, 422, 'You are not assigned to a polling unit.');

            return $user->pollingUnit;
        }
        $unit = PollingUnit::where('campaign_id', $user->campaign_id)->find($unitId);
        abort_unless($unit && $user->ward_id && $unit->ward_id === $user->ward_id, 403, 'That unit is not in your ward.');

        return $unit;
    }

    private function present(ResultSheet $s): array
    {
        $s->loadMissing(['election:id,name,code', 'user:id,name,code']);

        return [
            'id' => $s->id,
            'election' => $s->election?->only(['id', 'name', 'code']),
            'form' => $s->form,
            'by' => $s->user?->only(['id', 'name', 'code']),
            'sha256' => $s->photo_sha256,
            'retake_of_id' => $s->retake_of_id,
            'retake_reason' => $s->retake_reason,
            'captured_at' => $s->captured_at,
            'received_at' => $s->created_at,
            'url' => "/api/v1/sheets/{$s->id}/photo",
        ];
    }
}
