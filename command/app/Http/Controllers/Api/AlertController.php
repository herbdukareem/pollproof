<?php

namespace App\Http\Controllers\Api;

use App\Enums\Feature;
use App\Http\Controllers\Controller;
use App\Models\Alert;
use App\Models\NotificationRule;
use App\Services\AlertNotifier;
use App\Services\AuditLogger;
use App\Support\DeskScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AlertController extends Controller
{
    /**
     * Alerts for the command room, newest first by default.
     * Besides the page it returns counts for each filter (status, severity, type), each counted
     * with the other filters applied, so the filter chips show what choosing them would give.
     */
    public function index(Request $request, AlertNotifier $notifier): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', 'in:open,acknowledged,resolved,all'],
            'severity' => ['nullable', 'in:high,medium,low'],
            'type' => ['nullable', 'string', 'max:40'],
            'search' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', 'in:latest,severity'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'election' => ['nullable', 'integer'],
        ]);
        $status = $data['status'] ?? 'open';
        $campaign = $request->user()->campaign_id;
        $desk = DeskScope::lgaIds($request->user());

        $filter = function (array $skip = []) use ($data, $status, $campaign, $desk): Builder {
            return Alert::query()->where('campaign_id', $campaign)
                // A call-centre desk sees the alerts in its own LGAs.
                ->when($desk !== null, fn ($q) => $q->whereIn('lga_id', $desk))
                ->when(! in_array('status', $skip) && $status !== 'all', fn ($q) => $status === 'open' ? $q->where('status', '!=', 'resolved') : $q->where('status', $status))
                ->when(! in_array('severity', $skip) ? $data['severity'] ?? null : null, fn ($q, $v) => $q->where('severity', $v))
                ->when(! in_array('type', $skip) ? $data['type'] ?? null : null, fn ($q, $v) => $q->where('type', $v))
                ->when($data['search'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->where('title', 'like', "%{$v}%")->orWhere('detail', 'like', "%{$v}%")))
                // One race: its own alerts, and those about no race in particular (an absent agent, an incident).
                ->when($data['election'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->where('election_id', $v)->orWhereNull('election_id')));
        };

        $page = $filter()
            ->with(['subject', 'resolver:id,name', 'claimer:id,name'])
            ->when(($data['sort'] ?? 'latest') === 'severity', fn ($q) => $q->orderByRaw("CASE severity WHEN 'high' THEN 0 WHEN 'medium' THEN 1 ELSE 2 END"))
            ->latest('id')
            ->paginate((int) ($data['per_page'] ?? 25));

        $page->getCollection()->transform(fn (Alert $a) => [
            'id' => $a->id,
            'type' => $a->type,
            'label' => NotificationRule::DEFAULTS[$a->type][0] ?? ucfirst(str_replace('_', ' ', $a->type)),
            'severity' => $a->severity,
            'title' => $a->title,
            'detail' => $a->detail,
            'status' => $a->status,
            'link' => $notifier->link($a),
            'created_at' => $a->created_at,
            'updated_at' => $a->updated_at,
            'resolved_at' => $a->resolved_at,
            'resolved_by' => $a->resolver?->name,
            'election_id' => $a->election_id,
            'claimed_by' => $a->claimer?->name,
            'claimed_at' => $a->claimed_at,
            'escalated_at' => $a->escalated_at,
        ]);

        $statusCounts = $filter(['status'])->selectRaw("SUM(status != 'resolved') open_count, SUM(status = 'resolved') resolved_count, COUNT(*) all_count")->first();
        $severity = $filter(['severity'])->selectRaw('severity, COUNT(*) c')->groupBy('severity')->pluck('c', 'severity');
        $types = $filter(['type'])->selectRaw('type, COUNT(*) c')->groupBy('type')->orderByDesc('c')->pluck('c', 'type');

        return response()->json($page->toArray() + ['counts' => [
            'status' => ['open' => (int) $statusCounts->open_count, 'resolved' => (int) $statusCounts->resolved_count, 'all' => (int) $statusCounts->all_count],
            'severity' => ['high' => (int) ($severity['high'] ?? 0), 'medium' => (int) ($severity['medium'] ?? 0), 'low' => (int) ($severity['low'] ?? 0)],
            'types' => $types->map(fn ($c, $t) => ['type' => $t, 'label' => NotificationRule::DEFAULTS[$t][0] ?? ucfirst(str_replace('_', ' ', $t)), 'count' => (int) $c])->values(),
        ]]);
    }

    /**
     * "I have this": one press settles the alert for everyone covering it and records the name,
     * so nobody else rings the same agent and an urgent alert stops sounding.
     */
    public function claim(Request $request, Alert $alert, AuditLogger $audit): JsonResponse
    {
        $user = $request->user();
        abort_unless($alert->campaign_id === $user->campaign_id, 404);
        abort_unless($user->campaign->has(Feature::AlertClaims), 403, 'Claiming alerts is not turned on for this campaign.');
        abort_unless(DeskScope::coversLga($user, $alert->lga_id), 403, 'This alert is not in the LGAs on your desk.');
        abort_if($alert->status === 'resolved', 422, 'This alert is already resolved.');
        if ($alert->claimed_by && $alert->claimed_by !== $user->id) {
            abort(409, ($alert->claimer?->name ?? 'Someone').' already has this.');
        }
        $alert->update(['status' => 'acknowledged', 'claimed_by' => $user->id, 'claimed_at' => $alert->claimed_at ?? now()]);
        $audit->log($user, 'alert.claimed', $alert, [], $request->ip());

        return response()->json(['id' => $alert->id, 'status' => $alert->status, 'claimed_by' => $user->name, 'claimed_at' => $alert->claimed_at]);
    }

    public function update(Request $request, Alert $alert, AuditLogger $audit): JsonResponse
    {
        $user = $request->user();
        abort_unless($alert->campaign_id === $user->campaign_id, 404);
        abort_unless(DeskScope::coversLga($user, $alert->lga_id), 403, 'This alert is not in the LGAs on your desk.');
        $data = $request->validate(['status' => ['required', 'in:acknowledged,resolved']]);
        $alert->update([
            'status' => $data['status'],
            'resolved_by' => $data['status'] === 'resolved' ? $user->id : null,
            'resolved_at' => $data['status'] === 'resolved' ? now() : null,
        ]);
        $audit->log($user, 'alert.'.$data['status'], $alert, [], $request->ip());

        return response()->json($alert);
    }
}
