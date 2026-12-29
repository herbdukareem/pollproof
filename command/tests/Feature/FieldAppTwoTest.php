<?php

namespace Tests\Feature;

use App\Enums\Feature;
use App\Enums\Role;
use App\Models\CrashReport;
use App\Models\Incident;
use App\Models\ResultSubmission;
use App\Models\UnitProblem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsElection;
use Tests\TestCase;

class FieldAppTwoTest extends TestCase
{
    use BuildsElection, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildElection();
    }

    private function tap(string $step, bool $answer, array $extra = [])
    {
        return $this->postJson('/api/v1/unit-status', ['step' => $step, 'answer' => $answer, 'captured_at' => '2027-02-06T07:40:00Z'] + $extra);
    }

    public function test_status_taps_record_polling_day_and_a_no_opens_a_problem_until_handled(): void
    {
        $agent = $this->actingAsUser($this->agentFor('PU1'));
        $this->tap('arrived', true)->assertForbidden();

        $this->campaign->setFeature(Feature::UnitSteps, true);
        $this->actingAsUser($agent->fresh());
        $id = (string) Str::uuid();
        $this->tap('arrived', true, ['client_id' => $id])->assertCreated();
        $this->tap('arrived', true, ['client_id' => $id])->assertOk(); // a retried send
        $this->tap('bvas', false, ['note' => 'Card reader will not start'])->assertCreated();
        $this->tap('nonsense', true)->assertUnprocessable();
        $this->getJson('/api/v1/me')->assertJsonPath('unit_steps.arrived.answer', true)->assertJsonPath('unit_steps.bvas.answer', false);

        $desk = $this->actingAsUser($this->staff(Role::SituationRoom));
        $problem = $this->getJson('/api/v1/unit-problems')->assertOk()
            ->assertJsonPath('counts.open', 1)->assertJsonPath('data.0.problem', 'BVAS not working')
            ->assertJsonPath('data.0.note', 'Card reader will not start')->assertJsonPath('data.0.unit.code', 'PU1')
            ->json('data.0.id');
        $this->getJson('/api/v1/unit-status/summary')->assertOk()->assertJsonPath('reporting', 1)->assertJsonPath('steps.0.yes', 1)->assertJsonPath('steps.3.no', 1);

        $this->postJson("/api/v1/unit-problems/{$problem}/handled", ['note' => 'Rang the agent; INEC sent a spare'])->assertOk();
        $this->getJson('/api/v1/unit-problems')->assertJsonPath('counts.open', 0)->assertJsonPath('counts.handled', 1);

        // A later No at the same unit opens it again.
        $this->actingAsUser($agent->fresh());
        $this->tap('bvas', false)->assertCreated();
        $this->assertNull(UnitProblem::sole()->handled_at);
        $this->tap('bvas', true)->assertCreated();
        $this->assertSame($agent->id, UnitProblem::sole()->handled_by);
        $this->assertNotSame($desk->id, UnitProblem::sole()->handled_by);
    }

    public function test_a_ward_supervisor_files_for_a_unit_in_the_ward_with_app_two(): void
    {
        $agent = $this->agentFor('PU1');
        $this->submitResult('PU1', ['A' => 100, 'B' => 50, 'C' => 0], 160);
        $sup = User::factory()->role(Role::WardSupervisor)->create(['campaign_id' => $this->campaign->id, 'ward_id' => $this->wards['L1']->id]);
        [$device, $sk] = $this->deviceFor($sup);
        $this->actingAsUser($sup);
        $body = fn ($unit) => $this->signedResult($device, $sk, $unit, ['A' => 90, 'B' => 60, 'C' => 0], 160) + ['polling_unit_id' => $this->units[$unit]->id];

        $this->postJson('/api/v1/results', $body('PU2'))->assertForbidden(); // switch off
        $this->campaign->setFeature(Feature::SupervisorFiling, true);
        $this->campaign->setFeature(Feature::HeldFilings, true);
        $this->actingAsUser($sup->fresh());
        $this->postJson('/api/v1/results', $body('PU2'))->assertStatus(426); // app too old
        $this->withHeader('X-App-Version', '2.0.0');
        $this->postJson('/api/v1/results', $body('PU3'))->assertForbidden(); // another ward
        $this->postJson('/api/v1/results', $body('PU2'))->assertCreated()->assertJsonPath('held', false);
        $this->postJson('/api/v1/results', $body('PU1'))->assertCreated()->assertJsonPath('held', true); // the agent filed first
        $this->assertSame(2, ResultSubmission::where('is_current', true)->count());
    }

    public function test_an_incident_is_sent_to_the_agent_to_check_and_they_answer(): void
    {
        $agent = $this->agentFor('PU1');
        $incident = Incident::create(['campaign_id' => $this->campaign->id, 'user_id' => $agent->id, 'polling_unit_id' => $this->units['PU1']->id,
            'type' => 'violence', 'severity' => 'high', 'description' => 'Reported by a caller', 'occurred_at' => now()]);
        $this->actingAsUser($this->staff(Role::SituationRoom));
        $send = ['send_to' => 'unit_agent', 'instruction' => 'Check whether voting has stopped'];
        $this->patchJson("/api/v1/incidents/{$incident->id}", $send)->assertForbidden();

        $this->campaign->setFeature(Feature::AssignedTasks, true);
        $this->actingAsUser($this->staff(Role::SituationRoom));
        $this->patchJson("/api/v1/incidents/{$incident->id}", $send)->assertOk();

        $this->actingAsUser($agent);
        $this->getJson('/api/v1/me')->assertJsonPath('tasks_open', 1);
        $this->getJson('/api/v1/me/tasks')->assertOk()->assertJsonPath('data.0.instruction', 'Check whether voting has stopped');
        $this->postJson("/api/v1/incidents/{$incident->id}/respond", ['response' => 'Voting resumed at 11:20'])->assertOk();
        $this->assertSame('Voting resumed at 11:20', $incident->fresh()->response);
        $this->getJson('/api/v1/me')->assertJsonPath('tasks_open', 0);

        $this->actingAsUser($this->agentFor('PU2'));
        $this->postJson("/api/v1/incidents/{$incident->id}/respond", ['response' => 'x'])->assertNotFound();
    }

    public function test_crash_reports_group_by_fault_and_count_phones(): void
    {
        $this->campaign->setFeature(Feature::CrashReports, true);
        $crash = ['error' => 'StateError: Bad state: No element', 'stack' => "#0 ListMixin.first (dart:collection/list.dart:16:7)\n#1 AgentHome.build (package:pollproof_agent/screens/agent_home.dart:120:5)", 'screen' => 'home', 'build' => '2.0.0+5', 'offline' => true];
        foreach (['PU1', 'PU2', 'PU2'] as $unit) {
            $this->actingAsUser(User::where('polling_unit_id', $this->units[$unit]->id)->first() ?? $this->agentFor($unit));
            $this->postJson('/api/v1/crash-reports', $crash)->assertCreated();
        }
        $c = CrashReport::sole();
        $this->assertSame([3, 2, true], [$c->count, $c->phones, $c->offline]);

        $this->actingAsUser($this->staff(Role::Dg));
        $this->getJson('/api/v1/crash-reports')->assertOk()->assertJsonPath('data.0.phones', 2);
    }

    public function test_a_six_digit_code_signs_an_agent_in_once_then_their_own_password_does(): void
    {
        $agent = $this->agentFor('PU1', ['phone' => '08031234567']);
        $this->actingAsUser($this->staff(Role::SituationRoom));
        $this->postJson("/api/v1/agents/{$agent->id}/sign-in-code")->assertForbidden();

        $this->campaign->setFeature(Feature::CodeSignIn, true);
        $this->actingAsUser($this->staff(Role::SituationRoom));
        $old = $this->postJson("/api/v1/agents/{$agent->id}/sign-in-code")->assertCreated()->json('code');
        $issued = $this->postJson("/api/v1/agents/{$agent->id}/sign-in-code")->assertCreated();
        $code = $issued->json('code');
        $this->assertSame("pollproof:signin?u=08031234567&c={$code}", $issued->json('qr'));
        $this->app['auth']->forgetGuards();

        if ($old !== $code) {
            $this->postJson('/api/v1/auth/code', ['phone' => '08031234567', 'code' => $old])->assertUnprocessable(); // a new code kills the old one
        }
        $token = $this->postJson('/api/v1/auth/code', ['phone' => '08031234567', 'code' => $code])->assertOk()->assertJsonPath('needs_password', true)->json('token');
        $this->postJson('/api/v1/auth/code', ['phone' => '08031234567', 'code' => $code])->assertUnprocessable(); // used

        $this->withToken($token)->postJson('/api/v1/me/field-password', ['password' => 'short'])->assertUnprocessable();
        $this->withToken($token)->postJson('/api/v1/me/field-password', ['password' => 'Minna2027x'])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/agent-login', ['phone' => '08031234567', 'password' => 'wrong'])->assertUnprocessable();
        $this->postJson('/api/v1/auth/agent-login', ['phone' => '08031234567', 'password' => 'Minna2027x'])->assertOk()->assertJsonPath('needs_password', false);
        $this->assertSame(1, $agent->tokens()->count()); // one person, one phone
    }

    public function test_the_profile_tells_app_two_what_is_switched_on(): void
    {
        $agent = $this->agentFor('PU1');
        $this->actingAsUser($agent);
        $this->getJson('/api/v1/me')->assertJsonPath('session_minutes', null)->assertJsonPath('unit_steps', null);
        $this->campaign->setFeature(Feature::IdleSignOut, true);
        $this->actingAsUser($agent->fresh());
        $this->getJson('/api/v1/me')->assertJsonPath('session_minutes', 120);
        $this->actingAsUser($this->staff(Role::SituationRoom));
        $this->getJson('/api/v1/me')->assertJsonPath('session_minutes', 30);
    }
}
