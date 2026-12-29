<?php

namespace App\Http\Controllers\Api;

use App\Enums\Feature;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\CheckIn;
use App\Models\Election;
use App\Models\Incident;
use App\Models\ResultSubmission;
use App\Models\User;
use App\Services\AgentAppBuild;
use App\Services\AuditLogger;
use App\Services\OtpService;
use App\Services\Races;
use App\Services\SignInMonitor;
use App\Services\TwoFactor;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    public function __construct(
        private readonly OtpService $otp,
        private readonly AuditLogger $audit,
        private readonly SignInMonitor $monitor,
        private readonly TwoFactor $twoFactor,
    ) {}

    /** Field staff ask for a one-time code by SMS. Always answers the same way, so it can't be used to probe numbers. */
    public function requestOtp(Request $request): JsonResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:20']]);
        $phone = Phone::normalize($data['phone']) ?? $data['phone'];
        $user = User::where('phone', $phone)->first();
        if ($user && $user->isActive() && $user->role->isField()) {
            $this->otp->send($phone);
        }

        return response()->json(['message' => 'If this number is registered, a code has been sent.']);
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:20'],
            'code' => ['required', 'digits:6'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);
        $phone = Phone::normalize($data['phone']) ?? $data['phone'];
        $user = User::where('phone', $phone)->first();
        if (! $user || ! $user->isActive() || ! $user->role->isField() || ! $this->otp->verify($phone, $data['code'])) {
            throw ValidationException::withMessages(['code' => 'The code is wrong or has expired.']);
        }
        $this->audit->log($user, 'auth.otp_login', null, [], $request->ip());

        return $this->tokenResponse($user, $data['device_name'] ?? 'agent-app');
    }

    /** Command-room staff sign in with email and password. */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string'], 'code' => ['nullable', 'string', 'max:20']]);
        $user = User::where('email', $data['email'])->first();
        if (! $user || ! $user->isActive() || ! $user->password || ! Hash::check($data['password'], $user->password) || $user->role->isField()) {
            $this->monitor->failed($user, 'auth.failed_login', ['email' => $data['email']], $request->ip());
            throw ValidationException::withMessages(['email' => 'These details do not match our records.']);
        }
        if ($user->hasTwoFactor()) {
            if (empty($data['code'])) {
                return response()->json(['message' => 'Enter the code from your authenticator app.', 'two_factor_required' => true, 'errors' => ['code' => ['Enter the code from your authenticator app.']]], 422);
            }
            if (! $this->twoFactor->check($user, $data['code'])) {
                $this->monitor->failed($user, 'auth.failed_two_factor', [], $request->ip());
                throw ValidationException::withMessages(['code' => 'That code is not right.']);
            }
        }
        $this->audit->log($user, 'auth.login', null, [], $request->ip());

        return $this->tokenResponse($user, 'command-room');
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->json(['message' => 'Signed out.']);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user()->load(['campaign:id,name,state_name,election_date,freeze_at,declared_at,require_two_factor', 'pollingUnit.ward.lga', 'ward.lga', 'lga']);

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'code' => $user->code,
            'role' => $user->role,
            'role_label' => $user->role->label(),
            'is_reserve' => $user->is_reserve,
            'must_change_password' => $user->must_change_password,
            'two_factor_enabled' => $user->hasTwoFactor(),
            'two_factor_required' => $user->needsTwoFactorSetup(),
            'campaign' => $user->campaign,
            'polling_unit' => $user->pollingUnit ? [
                'id' => $user->pollingUnit->id,
                'code' => $user->pollingUnit->code,
                'name' => $user->pollingUnit->name,
                'latitude' => $user->pollingUnit->latitude,
                'longitude' => $user->pollingUnit->longitude,
                'ward' => $user->pollingUnit->ward->name,
                'lga' => $user->pollingUnit->ward->lga->name,
            ] : null,
            'ward' => $user->ward?->only(['id', 'code', 'name']),
            'lga' => ($user->lga ?? $user->ward?->lga)?->only(['id', 'code', 'name']),
            // The ballot of the first race, for apps from before races existed.
            'parties' => ($primary = $this->racesFor($user)->first() ?? $user->campaign?->primaryElection())
                ? $primary->parties()->get(['code', 'name', 'is_ours'])->map->only(['code', 'name', 'is_ours'])
                : [],
            'races' => $user->role->isField() ? $this->racesFor($user)->map(fn (Election $e) => [
                'id' => $e->id, 'code' => $e->code, 'name' => $e->name, 'type' => $e->type, 'type_label' => $e->label(),
                'election_date' => $e->election_date->toDateString(), 'declared' => $e->isDeclared(), 'final_level' => $e->finalLevel(),
                'parties' => $e->parties->map(fn ($p) => ['code' => $p->code, 'name' => $p->name, 'is_ours' => $p->is_ours, 'candidate' => $p->pivot->candidate])->values(),
            ])->values() : null,
            'rules' => ($c = Campaign::find($user->campaign_id)) ? [
                'geofence_radius_m' => $c->geofence_radius_m,
                'max_gps_accuracy_m' => $c->max_gps_accuracy_m,
                'require_selfie' => $c->require_selfie,
                'sms_number' => config('pollproof.sms_number'),
                'ussd_code' => config('pollproof.ussd.code'),
                'declared' => $c->isDeclared(),
                'races' => $c->elections()->count(),
                'state_map' => config('pollproof.state_map') ?: null,
                'voice' => (bool) config('pollproof.voice.enabled'),
            ] : null,
            'supervisor' => $this->supervisorFor($user),
            'today' => $user->role === Role::Agent ? $this->agentToday($user) : null,
            // The integration plan's features this campaign has turned on; apps before 2.0 ignore it.
            'features' => $user->campaign?->featuresOn() ?? [],
            'unit_steps' => $user->role === Role::Agent && $user->campaign?->has(Feature::UnitSteps) ? (object) UnitStatusController::stepsFor($user) : null,
            // How long the phone (field staff) or dashboard may sit untouched before signing itself out.
            'session_minutes' => $user->campaign?->has(Feature::IdleSignOut) ? ($user->role->isField() ? 120 : 30) : null,
            'latest_build' => $user->role->isField() ? (fn ($b) => $b ? ['version' => $b['version'] ?? null, 'build' => is_numeric($b['build'] ?? null) ? (int) $b['build'] : null, 'url' => config('pollproof.app_download_url')] : null)(app(AgentAppBuild::class)->local()) : null,
            'tasks_open' => $user->role->isField() && $user->campaign?->has(Feature::AssignedTasks)
                ? Incident::where('assigned_user_id', $user->id)->whereNull('responded_at')->count() : null,
        ]);
    }

    /**
     * The races a field user works on today: an agent's are those covering their unit; a
     * collation agent's or supervisor's those touching their ward or LGA.
     *
     * @return Collection<int, Election>
     */
    private function racesFor(User $user): Collection
    {
        if ($user->pollingUnit) {
            return Races::atUnit($user->pollingUnit);
        }
        $campaign = $user->campaign;
        if (! $campaign || (! $user->ward_id && ! $user->lga_id)) {
            return collect();
        }
        $lgaId = $user->lga_id ?? $user->ward?->lga_id;

        return $campaign->electionsOn($campaign->currentElectionDate())->load('areas', 'parties')
            ->filter(fn (Election $e) => $e->isStatewide() || in_array($lgaId, $e->lgaIds(), true))
            ->values();
    }

    /** Who this field user calls first: the ward supervisor, or for a ward supervisor their LGA supervisor. */
    private function supervisorFor(User $user): ?array
    {
        if (! $user->role->isField() || $user->role === Role::LgaSupervisor) {
            return null;
        }
        $wardId = $user->pollingUnit?->ward_id ?? $user->ward_id;
        $lgaId = $user->pollingUnit?->ward?->lga_id ?? $user->lga_id ?? $user->ward?->lga_id;
        $sup = $user->role !== Role::WardSupervisor && $wardId
            ? User::where('campaign_id', $user->campaign_id)->where('role', Role::WardSupervisor)->where('ward_id', $wardId)->whereNull('deactivated_at')->first()
            : null;
        $sup ??= $lgaId ? User::where('campaign_id', $user->campaign_id)->where('role', Role::LgaSupervisor)->where('lga_id', $lgaId)->where('is_backup', false)->whereNull('deactivated_at')->first() : null;

        return $sup ? ['name' => $sup->name, 'code' => $sup->code, 'phone' => $sup->phone, 'role' => $sup->role->label()] : null;
    }

    /** What the agent has done today, so a reinstalled app picks up where it left off. */
    private function agentToday(User $user): array
    {
        // Today's check-in only: agents check in afresh each working day.
        $checkIn = $user->checkIns()->where('status', '!=', CheckIn::REPLACED)->today()->latest('id')->first();
        $results = ResultSubmission::where('user_id', $user->id)->where('polling_unit_id', $user->polling_unit_id)->where('is_current', true)
            ->with('election:id,code')->orderBy('id')->get();
        $present = fn (ResultSubmission $result) => [
            'id' => $result->id, 'status' => $result->status, 'fingerprint' => $result->fingerprint(), 'total_cast' => $result->total_cast,
            'has_photo' => $result->photo_path !== null, 'review_note' => $result->review_note, 'captured_at' => $result->captured_at, 'channel' => $result->channel,
            'election' => $result->election?->code,
        ];
        $first = $this->racesFor($user)->first();
        $result = $results->firstWhere('election_id', $first?->id) ?? $results->first();

        return [
            'check_in' => $checkIn ? ['id' => $checkIn->id, 'status' => $checkIn->status, 'counts' => $checkIn->counts(), 'distance_m' => $checkIn->distance_m, 'at' => $checkIn->captured_at] : null,
            // The first race's result, for apps from before races existed; every race's in results.
            'result' => $result ? $present($result) : null,
            'results' => $results->map($present)->values(),
            'incidents' => $user->hasMany(Incident::class)->count(),
        ];
    }

    private function tokenResponse(User $user, string $name): JsonResponse
    {
        return response()->json([
            'token' => $user->createToken($name, [$user->role->value])->plainTextToken,
            'user' => ['id' => $user->id, 'name' => $user->name, 'role' => $user->role, 'campaign_id' => $user->campaign_id],
        ]);
    }
}
