<?php

namespace App\Http\Controllers\Api;

use App\Enums\Feature;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Alert;
use App\Models\CheckIn;
use App\Models\Incident;
use App\Models\PollingUnit;
use App\Models\ResultSubmission;
use App\Models\UnitProblem;
use App\Models\User;
use App\Models\VideoCheck;
use App\Models\Ward;
use App\Support\DeskScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The small numbers beside the command-room menu: what is waiting for someone right now.
 * Only counts the signed-in role can act on are returned.
 */
class NavCountsController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        $campaign = $user->campaign_id;
        $desk = DeskScope::lgaIds($user);
        $counts = [
            'alerts' => Alert::where('campaign_id', $campaign)->where('status', '!=', 'resolved')->when($desk !== null, fn ($q) => $q->whereIn('lga_id', $desk))->count(),
            'collation' => Alert::where('campaign_id', $campaign)->where('status', '!=', 'resolved')->where('type', 'collation_mismatch')->count(),
            'problems' => $user->campaign->has(Feature::UnitSteps) ? UnitProblem::where('campaign_id', $campaign)->whereNull('handled_at')->when($desk !== null, fn ($q) => $q->whereHas('pollingUnit.ward', fn ($w) => $w->whereIn('lga_id', $desk)))->count() : 0,
            'incidents' => Incident::where('campaign_id', $campaign)->where('status', 'open')->when($desk !== null, fn ($q) => $q->whereHas('pollingUnit.ward', fn ($w) => $w->whereIn('lga_id', $desk)))->count(),
        ];

        if ($user->hasRole(Role::Verifier, Role::SituationRoom, Role::Dg)) {
            $counts['verify'] = ResultSubmission::where('campaign_id', $campaign)->where('is_current', true)->where('status', ResultSubmission::PENDING_REVIEW)->count();
        }

        // Announcement videos the AI heard differently from the signed result, waiting for a person.
        if ($user->hasRole(Role::Verifier, Role::SituationRoom, Role::Dg, Role::Legal, Role::DataOfficer)) {
            $counts['ai'] = VideoCheck::where('campaign_id', $campaign)->where('status', 'done')->where('outcome', 'differs')->where('review', 'open')->count();
        }

        // Check-ins waiting for a supervisor, in the supervisor's own ward or LGA, and the newest one
        // so the command room can pop up "AG-00072 checked in at 02-01-006" when it arrives.
        if ($user->hasRole(Role::WardSupervisor, Role::LgaSupervisor, Role::SituationRoom, Role::Dg)) {
            $waiting = CheckIn::where('check_ins.campaign_id', $campaign)->where('status', CheckIn::PENDING_REVIEW)
                ->when($user->hasRole(Role::WardSupervisor), fn ($q) => $q->whereHas('pollingUnit', fn ($u) => $u->where('ward_id', $user->ward_id)))
                ->when($user->hasRole(Role::LgaSupervisor), fn ($q) => $q->whereHas('pollingUnit.ward', fn ($w) => $w->where('lga_id', $user->lga_id)));
            $counts['checkins'] = (clone $waiting)->count();
            $newest = $waiting->with(['user:id,code,name', 'pollingUnit:id,code'])->latest('id')->first();
            $counts['checkins_newest'] = $newest ? [
                'id' => $newest->id, 'agent' => $newest->user->code, 'name' => $newest->user->name,
                'unit' => $newest->pollingUnit->code, 'channel' => $newest->channel, 'distance_m' => $newest->distance_m,
            ] : null;
        }

        if ($user->hasRole(Role::SituationRoom, Role::Dg)) {
            $counts['structure'] = PollingUnit::where('campaign_id', $campaign)->whereNull('latitude')->count();
            $covered = User::where('campaign_id', $campaign)->where('role', Role::WardSupervisor)->whereNull('deactivated_at')->whereNotNull('ward_id')->distinct()->pluck('ward_id');
            $counts['supervisors'] = Ward::where('campaign_id', $campaign)->whereNotIn('id', $covered)->count();
        }

        return response()->json($counts);
    }
}
