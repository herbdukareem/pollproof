<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\IncidentManager;
use App\Models\Lga;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Who is told, in the app, when an incident in each LGA is escalated. */
class IncidentManagerController extends Controller
{
    /** Command-room accounts and LGA supervisors can manage an LGA's incidents. */
    private const ROLES = [Role::Dg, Role::SituationRoom, Role::Legal, Role::CallCentreSupervisor, Role::LgaSupervisor];

    public function index(Request $request): JsonResponse
    {
        $campaignId = $request->user()->campaign_id;
        $managers = IncidentManager::where('campaign_id', $campaignId)->with('user:id,name,role')->get()->keyBy('lga_id');

        return response()->json([
            'lgas' => Lga::where('campaign_id', $campaignId)->orderBy('name')->get(['id', 'name'])->map(fn (Lga $l) => [
                'id' => $l->id, 'name' => $l->name, 'manager' => $managers->get($l->id)?->user?->only(['id', 'name']),
            ]),
            'people' => User::where('campaign_id', $campaignId)->whereIn('role', self::ROLES)->whereNull('deactivated_at')
                ->orderBy('name')->get(['id', 'name', 'role'])->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'role' => $u->role->label()]),
        ]);
    }

    public function update(Request $request, Lga $lga, AuditLogger $audit): JsonResponse
    {
        $campaignId = $request->user()->campaign_id;
        abort_unless($lga->campaign_id === $campaignId, 404);
        $data = $request->validate(['user_id' => ['nullable', 'integer']]);
        if ($data['user_id'] ?? null) {
            $user = User::where('campaign_id', $campaignId)->whereIn('role', self::ROLES)->whereNull('deactivated_at')->findOrFail($data['user_id']);
            IncidentManager::updateOrCreate(['campaign_id' => $campaignId, 'lga_id' => $lga->id], ['user_id' => $user->id]);
        } else {
            IncidentManager::where('campaign_id', $campaignId)->where('lga_id', $lga->id)->delete();
        }
        $audit->log($request->user(), 'incident_manager.set', $lga, ['user_id' => $data['user_id'] ?? null], $request->ip());

        return $this->index($request);
    }
}
