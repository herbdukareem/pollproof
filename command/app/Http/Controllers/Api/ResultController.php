<?php

namespace App\Http\Controllers\Api;

use App\Enums\Feature;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\PollingUnit;
use App\Models\ResultFlag;
use App\Models\ResultSubmission;
use App\Services\AuditLogger;
use App\Services\Races;
use App\Services\ResultDecisions;
use App\Services\ResultRecorder;
use App\Support\AppVersion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ResultController extends Controller
{
    public function __construct(private readonly ResultRecorder $recorder, private readonly AuditLogger $audit) {}

    /**
     * An agent submits the signed EC8A result for one race at their unit. The app names the
     * race by its code and signs it; apps from before races existed send none, and their result
     * goes to the unit's first race.
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $unit = $this->filingUnit($request);
        $race = Races::forAgent($user, $unit, $request->input('election'));
        $race->abortIfDeclared();

        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'signature' => ['required', 'string', 'max:200'],
            'captured_at' => ['required', 'string', 'max:40'],
            'accredited' => ['required', 'integer', 'min:0'],
            'rejected' => ['required', 'integer', 'min:0'],
            'votes' => ['required', 'array', 'min:1'],
            'votes.*' => ['integer', 'min:0'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'photo_sha256' => ['nullable', 'string', 'size:64'],
            'photo' => ['nullable', 'image', 'max:10240'],
            'supersedes_id' => ['nullable', 'integer'],
            'correction_reason' => ['required_with:supersedes_id', 'nullable', 'string', 'max:255'],
            'election' => ['nullable', 'string', 'max:12'],
            // Figures written on the EC8A beyond the votes (agent app 2.0). Older apps send none.
            'registered' => ['nullable', 'integer', 'min:0'],
            'written_total_valid' => ['nullable', 'integer', 'min:0'],
            'written_total_cast' => ['nullable', 'integer', 'min:0'],
            'as_written' => ['nullable', 'boolean'],
            'polling_unit_id' => ['nullable', 'integer'],
        ]);

        $device = Device::where('id', $data['device_id'])->where('user_id', $user->id)->first();
        abort_unless($device, 422, 'This device is not registered to you.');

        $photoPath = null;
        if ($request->hasFile('photo')) {
            $actual = hash_file('sha256', $request->file('photo')->getRealPath());
            abort_unless(($data['photo_sha256'] ?? null) === $actual, 422, 'The photo does not match the signed photo fingerprint.');
            $photoPath = $request->file('photo')->store("campaigns/{$user->campaign_id}/ec8a", config('pollproof.evidence_disk'));
        }

        $result = $this->recorder->record(
            agent: $user,
            unit: $unit,
            election: $race,
            votes: array_change_key_case($data['votes'], CASE_UPPER),
            accredited: (int) $data['accredited'],
            rejected: (int) $data['rejected'],
            capturedAt: $data['captured_at'],
            latitude: isset($data['latitude']) ? (float) $data['latitude'] : null,
            longitude: isset($data['longitude']) ? (float) $data['longitude'] : null,
            photoPath: $photoPath,
            photoSha256: $data['photo_sha256'] ?? null,
            device: $device,
            signature: $data['signature'],
            supersedesId: $data['supersedes_id'] ?? null,
            correctionReason: $data['correction_reason'] ?? null,
            raceSigned: filled($data['election'] ?? null),
            registered: isset($data['registered']) ? (int) $data['registered'] : null,
            writtenTotalValid: isset($data['written_total_valid']) ? (int) $data['written_total_valid'] : null,
            writtenTotalCast: isset($data['written_total_cast']) ? (int) $data['written_total_cast'] : null,
            asWritten: (bool) ($data['as_written'] ?? false),
        );
        if ($result->wasRecentlyCreated) {
            $this->audit->log($user, $result->held ? 'result.held' : ($result->supersedes_id ? 'result.corrected' : 'result.submitted'), $result, ['payload_hash' => $result->payload_hash], $request->ip());
        }

        return response()->json($this->present($result), $result->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * The unit a result is for: an agent's own; a ward supervisor's choice of any unit in their
     * ward, when the campaign allows it and the app is 2.0 or newer.
     */
    private function filingUnit(Request $request): PollingUnit
    {
        $user = $request->user();
        if ($user->role !== Role::WardSupervisor) {
            abort_unless($user->pollingUnit, 422, 'You are not assigned to a polling unit.');

            return $user->pollingUnit;
        }
        abort_unless($user->campaign->has(Feature::SupervisorFiling), 403, 'Supervisors filing results is not turned on for this campaign.');
        AppVersion::require($request);
        $unit = PollingUnit::where('campaign_id', $user->campaign_id)->find($request->integer('polling_unit_id'));
        abort_unless($unit && $user->ward_id && $unit->ward_id === $user->ward_id, 403, 'That unit is not in your ward.');

        return $unit;
    }

    /** Upload the EC8A photo later, e.g. after the figures went by SMS. The photo must match the signed fingerprint. */
    public function attachPhoto(Request $request, ResultSubmission $result): JsonResponse
    {
        $user = $request->user();
        abort_unless($result->user_id === $user->id, 404);
        $result->election->abortIfDeclared();
        $request->validate(['photo' => ['required', 'image', 'max:10240']]);
        $actual = hash_file('sha256', $request->file('photo')->getRealPath());
        if ($result->photo_sha256) {
            abort_unless($result->photo_sha256 === $actual, 422, 'The photo does not match the signed photo fingerprint.');
        }
        $result->update([
            'photo_path' => $request->file('photo')->store("campaigns/{$user->campaign_id}/ec8a", config('pollproof.evidence_disk')),
            'photo_sha256' => $result->photo_sha256 ?? $actual,
        ]);
        $this->audit->log($user, 'result.photo_attached', $result, ['sha256' => $actual], $request->ip());

        return response()->json($this->present($result));
    }

    /** The EC8A photo, streamed only to signed-in staff of the same campaign. */
    public function photo(Request $request, ResultSubmission $result): StreamedResponse
    {
        abort_unless($result->campaign_id === $request->user()->campaign_id && $result->photo_path, 404);
        $this->audit->log($request->user(), 'result.photo_viewed', $result, [], $request->ip());

        return Storage::disk(config('pollproof.evidence_disk'))->response($result->photo_path);
    }

    /** Results waiting for a second person to check them against the photo, oldest first; flagged ones first. */
    public function queue(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:60'],
            'lga_id' => ['nullable', 'integer'],
            'kind' => ['nullable', 'in:flagged,corrections,review_flagged,form'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);
        $race = Races::fromRequest($request, allowAll: true);
        $base = fn () => ResultSubmission::where('campaign_id', $request->user()->campaign_id)
            ->when($race, fn ($q) => $q->where('election_id', $race->id))
            ->where('is_current', true)
            ->where('status', ResultSubmission::PENDING_REVIEW)
            ->when($data['lga_id'] ?? null, fn ($q, $l) => $q->whereHas('pollingUnit.ward', fn ($w) => $w->where('lga_id', $l)))
            ->when($data['search'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->whereHas('pollingUnit', fn ($u) => $u->whereLike('code', "%{$s}%")->orWhereLike('name', "%{$s}%"))
                ->orWhereHas('user', fn ($u) => $u->whereLike('code', "%{$s}%"))));
        $page = $base()
            ->when(($data['kind'] ?? null) === 'flagged', fn ($q) => $q->whereJsonContains('flags', 'overvote'))
            ->when(($data['kind'] ?? null) === 'corrections', fn ($q) => $q->whereNotNull('supersedes_id'))
            ->when(($data['kind'] ?? null) === 'review_flagged', fn ($q) => $q->whereHas('reviewFlags', fn ($f) => $f->where('status', ResultFlag::OPEN)))
            ->when(($data['kind'] ?? null) === 'form', fn ($q) => $this->failedFormChecks($q))
            ->with(['pollingUnit.ward.lga', 'votes.party', 'user:id,name,code', 'election:id,name,code,type'])
            ->withCount(['reviewFlags as open_flags' => fn ($f) => $f->where('status', ResultFlag::OPEN)])
            ->orderByRaw("CASE WHEN JSON_CONTAINS(flags, '\"overvote\"') THEN 0 ELSE 1 END")
            ->orderBy('created_at')
            ->paginate((int) ($data['per_page'] ?? 20));
        $page->getCollection()->transform(fn ($r) => $this->present($r));

        return response()->json($page->toArray() + ['counts' => [
            'all' => $base()->count(),
            'flagged' => $base()->whereJsonContains('flags', 'overvote')->count(),
            'corrections' => $base()->whereNotNull('supersedes_id')->count(),
            'review_flagged' => $base()->whereHas('reviewFlags', fn ($f) => $f->where('status', ResultFlag::OPEN))->count(),
            'form' => $this->failedFormChecks($base())->count(),
            'disputed' => ResultSubmission::where('campaign_id', $request->user()->campaign_id)->when($race, fn ($q) => $q->where('election_id', $race->id))->where('held', true)->whereNull('decision')->count(),
        ]]);
    }

    /** Results whose figures failed a check against the form: over the register, bad arithmetic or impossible. */
    private function failedFormChecks($query)
    {
        return $query->where(fn ($q) => $q->whereJsonContains('flags', 'over_register')->orWhereJsonContains('flags', 'arithmetic')->orWhereJsonContains('flags', 'implausible'));
    }

    /** Units filed twice: each held filing beside the result standing for that unit, oldest first. */
    public function disputes(Request $request): JsonResponse
    {
        $race = Races::fromRequest($request, allowAll: true);
        $held = ResultSubmission::where('campaign_id', $request->user()->campaign_id)
            ->when($race, fn ($q) => $q->where('election_id', $race->id))
            ->where('held', true)->whereNull('decision')
            ->with(['pollingUnit.ward.lga', 'votes.party', 'user:id,name,code', 'election:id,name,code,type'])
            ->orderBy('created_at')->limit(200)->get();
        $standing = ResultSubmission::where('is_current', true)
            ->whereIn('polling_unit_id', $held->pluck('polling_unit_id'))
            ->with(['votes.party', 'user:id,name,code'])->get()
            ->keyBy(fn ($r) => "{$r->polling_unit_id}:{$r->election_id}");

        return response()->json(['data' => $held->map(fn ($h) => [
            'held' => $this->present($h),
            'standing' => ($s = $standing->get("{$h->polling_unit_id}:{$h->election_id}")) ? $this->present($s) : null,
        ])->values()]);
    }

    /** Settle a unit filed twice: keep the standing result, use the held one, or enter what the photographed form says. */
    public function decide(Request $request, ResultSubmission $result, ResultDecisions $decisions): JsonResponse
    {
        $user = $request->user();
        abort_unless($result->campaign_id === $user->campaign_id, 404);
        $result->election->abortIfDeclared();
        $data = $request->validate([
            'action' => ['required', 'in:keep,use_held,enter'],
            'reason' => ['required', 'string', 'max:500'],
            'votes' => ['required_if:action,enter', 'array'],
            'votes.*' => ['integer', 'min:0'],
            'accredited' => ['required_if:action,enter', 'integer', 'min:0'],
            'rejected' => ['required_if:action,enter', 'integer', 'min:0'],
            'registered' => ['nullable', 'integer', 'min:0'],
        ]);
        $outcome = match ($data['action']) {
            'keep' => $decisions->keep($result, $user, $data['reason']),
            'use_held' => $decisions->useHeld($result, $user, $data['reason']),
            'enter' => $decisions->enter($result, $user, $data['reason'], $data),
        };
        $this->audit->log($user, 'result.dispute_decided', $result, ['action' => $data['action'], 'reason' => $data['reason'], 'now_counting' => $outcome->id], $request->ip());

        return response()->json($this->present($outcome));
    }

    /** Take a result out of the totals because its figures cannot be right, or count it again. */
    public function setAside(Request $request, ResultSubmission $result, ResultDecisions $decisions): JsonResponse
    {
        $user = $request->user();
        abort_unless($result->campaign_id === $user->campaign_id, 404);
        $result->election->abortIfDeclared();
        $data = $request->validate(['reason' => ['required', 'string', 'max:500'], 'restore' => ['nullable', 'boolean']]);
        $restore = (bool) ($data['restore'] ?? false);
        $outcome = $restore ? $decisions->restore($result, $user, $data['reason']) : $decisions->setAside($result, $user, $data['reason']);
        $this->audit->log($user, $restore ? 'result.restored' : 'result.set_aside', $result, ['reason' => $data['reason']], $request->ip());

        return response()->json($this->present($outcome));
    }

    public function show(Request $request, ResultSubmission $result): JsonResponse
    {
        abort_unless($result->campaign_id === $request->user()->campaign_id, 404);

        return response()->json($this->present($result->load(['pollingUnit.ward.lga', 'votes.party', 'user:id,name,code'])));
    }

    public function approve(Request $request, ResultSubmission $result): JsonResponse
    {
        abort_unless($result->campaign_id === $request->user()->campaign_id, 404);
        $result->election->abortIfDeclared();

        return $this->review($request, $result, ResultSubmission::APPROVED);
    }

    public function sendBack(Request $request, ResultSubmission $result): JsonResponse
    {
        abort_unless($result->campaign_id === $request->user()->campaign_id, 404);
        $result->election->abortIfDeclared();

        return $this->review($request, $result, ResultSubmission::SENT_BACK);
    }

    private function review(Request $request, ResultSubmission $result, string $status): JsonResponse
    {
        $user = $request->user();
        abort_unless($result->campaign_id === $user->campaign_id, 404);
        abort_if($result->user_id === $user->id, 403, 'You cannot review your own result.');
        $data = $request->validate(['note' => [$status === ResultSubmission::SENT_BACK ? 'required' : 'nullable', 'nullable', 'string', 'max:255']]);
        $result->update(['status' => $status, 'reviewed_by' => $user->id, 'reviewed_at' => now(), 'review_note' => $data['note'] ?? null]);
        $this->audit->log($user, 'result.'.$status, $result, ['note' => $data['note'] ?? null], $request->ip());

        return response()->json($this->present($result));
    }

    private function present(ResultSubmission $r): array
    {
        $r->loadMissing(['votes.party', 'pollingUnit.ward.lga', 'election:id,name,code,type']);

        return [
            'id' => $r->id,
            'election' => ['id' => $r->election->id, 'name' => $r->election->name, 'code' => $r->election->code, 'type' => $r->election->type],
            'polling_unit' => ['id' => $r->pollingUnit->id, 'code' => $r->pollingUnit->code, 'name' => $r->pollingUnit->name, 'ward' => $r->pollingUnit->ward->name, 'lga' => $r->pollingUnit->ward->lga->name],
            'agent' => $r->relationLoaded('user') ? $r->user?->only(['id', 'name', 'code']) : null,
            'channel' => $r->channel,
            'accredited' => $r->accredited,
            'rejected' => $r->rejected,
            'total_valid' => $r->total_valid,
            'total_cast' => $r->total_cast,
            'votes' => $r->votesByParty(),
            'flags' => $r->flags ?? [],
            'status' => $r->status,
            'is_current' => $r->is_current,
            'supersedes_id' => $r->supersedes_id,
            'correction_reason' => $r->correction_reason,
            'signature_valid' => $r->signature_valid,
            'payload_hash' => $r->payload_hash,
            'fingerprint' => $r->fingerprint(),
            'has_photo' => $r->photo_path !== null,
            'captured_at' => $r->captured_at,
            'received_at' => $r->created_at,
            'review_note' => $r->review_note,
            'open_flags' => (int) ($r->open_flags ?? $r->reviewFlags()->where('status', ResultFlag::OPEN)->count()),
            'registered' => $r->registered,
            'written_total_valid' => $r->written_total_valid,
            'written_total_cast' => $r->written_total_cast,
            'as_written' => (bool) $r->as_written,
            'held' => (bool) $r->held,
            'filed_by' => $r->filed_by ? $r->filedBy?->only(['id', 'name']) : null,
            'decision' => $r->decision,
            'decided_by' => $r->decided_by ? $r->decidedBy?->only(['id', 'name']) : null,
            'decided_at' => $r->decided_at,
            'decision_reason' => $r->decision_reason,
        ];
    }
}
