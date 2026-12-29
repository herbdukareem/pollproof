<?php

namespace App\Http\Controllers\Api;

use App\Enums\Feature;
use App\Http\Controllers\Controller;
use App\Models\CrashReport;
use App\Models\Incident;
use App\Models\SignInCode;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SignInMonitor;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * What agent app 2.0 adds for field staff: incidents sent to them to check, crash reports from
 * the phone, and signing in with a six-digit code (or its QR slip) and then their own password,
 * which the phone can check by itself later when there is no signal.
 */
class FieldAppController extends Controller
{
    public function __construct(private readonly AuditLogger $audit, private readonly SignInMonitor $monitor) {}

    // --- Assigned to me ----------------------------------------------------------------------

    /** Incidents sent to this person to check, open ones first. */
    public function tasks(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->campaign->has(Feature::AssignedTasks)) {
            return response()->json(['data' => []]);
        }
        $tasks = Incident::where('assigned_user_id', $user->id)->with('pollingUnit:id,code,name')
            ->orderByRaw('responded_at IS NOT NULL')->latest('id')->limit(50)->get();

        return response()->json(['data' => $tasks->map(fn (Incident $i) => [
            'id' => $i->id, 'type' => $i->type, 'severity' => $i->severity, 'description' => $i->description,
            'instruction' => $i->instruction, 'unit' => $i->pollingUnit?->only(['code', 'name']),
            'occurred_at' => $i->occurred_at, 'response' => $i->response, 'responded_at' => $i->responded_at,
        ])]);
    }

    /** The agent says what they found. Somebody is waiting on it to decide whether to send anyone. */
    public function respond(Request $request, Incident $incident): JsonResponse
    {
        $user = $request->user();
        abort_unless($incident->assigned_user_id === $user->id, 404);
        $data = $request->validate(['response' => ['required', 'string', 'max:2000']]);
        $updates = $incident->updates ?? [];
        $updates[] = ['at' => now()->toIso8601String(), 'by' => $user->name, 'text' => 'Checked: '.$data['response']];
        $incident->update(['response' => $data['response'], 'responded_at' => now(), 'updates' => $updates]);
        $this->audit->log($user, 'incident.task_answered', $incident, [], $request->ip());

        return response()->json(['id' => $incident->id, 'responded_at' => $incident->responded_at]);
    }

    // --- Crash reports -----------------------------------------------------------------------

    /**
     * A phone reports a crash the next time it has signal. Reports group by fault and build, so
     * three hundred phones hitting the same thing read as one line saying 300.
     */
    public function crash(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'error' => ['required', 'string', 'max:2000'],
            'stack' => ['nullable', 'string', 'max:8000'],
            'screen' => ['nullable', 'string', 'max:80'],
            'build' => ['nullable', 'string', 'max:40'],
            'offline' => ['nullable', 'boolean'],
            'occurred_at' => ['nullable', 'date'],
        ]);
        if (! $user->campaign?->has(Feature::CrashReports)) {
            return response()->json(['kept' => false]);
        }
        $topFrames = implode("\n", array_slice(preg_split('/\R/', (string) ($data['stack'] ?? '')), 0, 4));
        $fingerprint = hash('sha256', strtok($data['error'], ':')."\n".preg_replace('/:\d+:\d+/', '', $topFrames));
        $at = isset($data['occurred_at']) ? now()->parse($data['occurred_at']) : now();

        $report = CrashReport::firstOrNew(['campaign_id' => $user->campaign_id, 'fingerprint' => $fingerprint, 'build' => $data['build'] ?? null]);
        $reporters = $report->reporters ?? [];
        if (! in_array($user->id, $reporters, true) && count($reporters) < 2000) {
            $reporters[] = $user->id;
        }
        $report->fill([
            'error' => mb_substr($data['error'], 0, 500),
            'stack' => $data['stack'] ?? $report->stack,
            'screen' => $data['screen'] ?? $report->screen,
            'offline' => (bool) ($data['offline'] ?? false) || $report->offline,
            'count' => $report->exists ? $report->count + 1 : 1,
            'reporters' => $reporters,
            'phones' => count($reporters),
            'first_seen' => $report->first_seen ?? $at,
            'last_seen' => $at,
        ])->save();

        return response()->json(['kept' => true, 'id' => $report->id], 201);
    }

    /** System status: crashes reported by phones, most widespread first. */
    public function crashes(Request $request): JsonResponse
    {
        $rows = CrashReport::where('campaign_id', $request->user()->campaign_id)->orderByDesc('phones')->orderByDesc('last_seen')->limit(100)->get();

        return response()->json(['data' => $rows->map(fn (CrashReport $c) => $c->only(['id', 'error', 'screen', 'build', 'offline', 'count', 'phones', 'first_seen', 'last_seen']) + ['stack' => mb_substr((string) $c->stack, 0, 1500)])]);
    }

    // --- Sign-in by code ---------------------------------------------------------------------

    /**
     * A six-digit code for a field account, shown once and stored only as a hash. It lasts 14
     * days and kills the previous code and password the moment it is made.
     */
    public function issueCode(Request $request, User $agent): JsonResponse
    {
        $by = $request->user();
        abort_unless($agent->campaign_id === $by->campaign_id && $agent->role->isField(), 404);
        abort_unless($by->campaign->has(Feature::CodeSignIn), 403, 'Sign-in codes are not turned on for this campaign.');
        abort_unless($agent->phone, 422, 'This person has no phone number on file, which is their username.');

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        SignInCode::where('user_id', $agent->id)->whereNull('used_at')->update(['used_at' => now()]);
        SignInCode::create(['user_id' => $agent->id, 'code_hash' => Hash::make($code), 'issued_by' => $by->id, 'expires_at' => now()->addDays(14)]);
        $agent->forceFill(['password' => null])->save();
        $this->audit->log($by, 'auth.code_issued', $agent, [], $request->ip());

        return response()->json([
            'username' => $agent->phone,
            'code' => $code,
            'qr' => "pollproof:signin?u={$agent->phone}&c={$code}",
            'expires_at' => now()->addDays(14),
        ], 201);
    }

    /** First sign-in with the code from the slip. The app then asks for the person's own password. */
    public function codeLogin(Request $request): JsonResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:20'], 'code' => ['required', 'digits:6'], 'device_name' => ['nullable', 'string', 'max:60']]);
        $user = User::where('phone', Phone::normalize($data['phone']) ?? $data['phone'])->first();
        $code = $user ? SignInCode::where('user_id', $user->id)->whereNull('used_at')->where('expires_at', '>', now())->latest('id')->first() : null;
        if (! $user || ! $user->isActive() || ! $user->role->isField() || ! $code || $code->tries >= 5 || ! Hash::check($data['code'], $code->code_hash)) {
            $code?->increment('tries');
            $this->monitor->failed($user, 'auth.failed_code', ['phone' => $data['phone']], $request->ip());
            throw ValidationException::withMessages(['code' => 'That username or code is not right. Use the newest code you were given.']);
        }
        $code->update(['used_at' => now()]);
        $this->audit->log($user, 'auth.code_login', null, [], $request->ip());

        return $this->signIn($user, $data['device_name'] ?? 'agent-app', needsPassword: true);
    }

    /** Field staff choose their own password after a code: 8 or more, a capital, a small letter and a number. */
    public function setPassword(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->role->isField(), 403);
        $data = $request->validate(['password' => ['required', 'string', Password::min(8)->mixedCase()->numbers()]]);
        $user->forceFill(['password' => Hash::make($data['password'])])->save();
        $this->audit->log($user, 'auth.password_set', null, [], $request->ip());

        return response()->json(['message' => 'Password saved.']);
    }

    /** Signing in with a phone number and the person's own password. */
    public function passwordLogin(Request $request): JsonResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:20'], 'password' => ['required', 'string'], 'device_name' => ['nullable', 'string', 'max:60']]);
        $user = User::where('phone', Phone::normalize($data['phone']) ?? $data['phone'])->first();
        if (! $user || ! $user->isActive() || ! $user->role->isField() || ! $user->password || ! Hash::check($data['password'], $user->password)) {
            $this->monitor->failed($user, 'auth.failed_login', ['phone' => $data['phone'], 'via' => 'agent_app'], $request->ip());
            throw ValidationException::withMessages(['password' => 'That username or password is not right.']);
        }
        $this->audit->log($user, 'auth.password_login', null, [], $request->ip());

        return $this->signIn($user, $data['device_name'] ?? 'agent-app');
    }

    /** One person, one phone: signing in here signs any other phone out. */
    private function signIn(User $user, string $device, bool $needsPassword = false): JsonResponse
    {
        $user->tokens()->delete();

        return response()->json([
            'token' => $user->createToken($device, [$user->role->value])->plainTextToken,
            'needs_password' => $needsPassword,
            'user' => ['id' => $user->id, 'name' => $user->name, 'role' => $user->role, 'campaign_id' => $user->campaign_id],
        ]);
    }
}
