<?php

namespace Tests\Feature;

use App\Enums\Feature;
use App\Enums\Role;
use App\Models\Alert;
use App\Models\Incident;
use App\Models\User;
use App\Services\AlertService;
use App\Services\ElectionWatch;
use App\Services\StructureImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsElection;
use Tests\TestCase;

class DesksAndClaimsTest extends TestCase
{
    use BuildsElection, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildElection();
    }

    private function alertAt(string $unit, string $key = 'x', string $severity = 'high'): Alert
    {
        return app(AlertService::class)->raise($this->campaign->id, 'incident', $severity, "test:{$unit}:{$key}", "{$unit}: trouble", 'Detail', $this->units[$unit]);
    }

    private function incidentAt(string $unit): Incident
    {
        return Incident::create(['campaign_id' => $this->campaign->id, 'user_id' => $this->agentFor($unit)->id, 'polling_unit_id' => $this->units[$unit]->id,
            'type' => 'violence', 'severity' => 'high', 'description' => 'Thugs', 'occurred_at' => now()]);
    }

    private function desk(array $lgas = []): User
    {
        $desk = $this->staff(Role::CallCentre);
        $desk->deskLgas()->sync(array_map(fn ($l) => $this->lgas[$l]->id, $lgas));

        return $desk;
    }

    public function test_alerts_know_their_lga_from_what_they_are_about(): void
    {
        $this->assertSame($this->lgas['L2']->id, $this->alertAt('PU3')->lga_id);
    }

    public function test_a_call_centre_desk_sees_only_its_lgas_once_desks_are_on(): void
    {
        $this->alertAt('PU1');
        $this->alertAt('PU3');
        $this->incidentAt('PU1');
        $this->incidentAt('PU5');
        $desk = $this->desk(['L1']);

        // Off: the desk sees the state, like every other role.
        $this->actingAsUser($desk);
        $this->getJson('/api/v1/alerts')->assertOk()->assertJsonPath('total', 2);

        $this->campaign->setFeature(Feature::LgaDesks, true);
        $this->actingAsUser($desk->fresh());
        $this->getJson('/api/v1/alerts')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.title', 'PU1: trouble');
        $this->getJson('/api/v1/incidents')->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/v1/units')->assertOk()->assertJsonPath('counts.all', 2);
        $this->getJson('/api/v1/nav-counts')->assertOk()->assertJsonPath('alerts', 1);

        // A desk with no LGA sees nothing; the situation room still sees the state.
        $this->actingAsUser($this->desk([]));
        $this->getJson('/api/v1/alerts')->assertJsonPath('total', 0);
        $this->actingAsUser($this->staff(Role::SituationRoom));
        $this->getJson('/api/v1/alerts')->assertJsonPath('total', 2);
    }

    public function test_a_desk_files_phone_results_only_for_units_in_its_lgas(): void
    {
        $this->campaign->setFeature(Feature::LgaDesks, true);
        $this->campaign->setFeature(Feature::DeskResults, true);
        $this->actingAsUser($this->desk(['L1']));
        $body = fn ($unit) => ['polling_unit_id' => $this->units[$unit]->id, 'votes' => ['A' => 10, 'B' => 5], 'accredited' => 20, 'rejected' => 0];

        $this->postJson('/api/v1/desk-results', $body('PU5'))->assertForbidden();
        $this->postJson('/api/v1/desk-results', $body('PU1'))->assertCreated();
        $this->getJson('/api/v1/desk-results/units')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_i_have_this_claims_an_alert_for_everyone_and_records_the_name(): void
    {
        $alert = $this->alertAt('PU1');
        $desk = $this->actingAsUser($this->desk(['L1']));
        $this->postJson("/api/v1/alerts/{$alert->id}/claim")->assertForbidden();

        $this->campaign->setFeature(Feature::AlertClaims, true);
        $this->campaign->setFeature(Feature::LgaDesks, true);
        $this->actingAsUser($desk->fresh());
        $this->postJson("/api/v1/alerts/{$alert->id}/claim")->assertOk()->assertJsonPath('claimed_by', $desk->name);
        $this->assertSame(['acknowledged', $desk->id], [$alert->fresh()->status, $alert->fresh()->claimed_by]);
        $this->getJson('/api/v1/alerts')->assertJsonPath('data.0.claimed_by', $desk->name);

        $this->actingAsUser($this->staff(Role::SituationRoom));
        $this->postJson("/api/v1/alerts/{$alert->id}/claim")->assertStatus(409);

        $other = $this->alertAt('PU5');
        $this->actingAsUser($desk->fresh());
        $this->postJson("/api/v1/alerts/{$other->id}/claim")->assertForbidden();
    }

    public function test_an_urgent_alert_nobody_claims_is_escalated_after_five_minutes(): void
    {
        $watch = app(ElectionWatch::class);
        $alert = $this->alertAt('PU1', 'claims');
        $later = now()->addMinutes(6);

        $watch->escalate($this->campaign->fresh(), $later);
        $this->assertNull($alert->fresh()->escalated_at, 'the incident rule waits 10 minutes when claims are off');

        $this->campaign->setFeature(Feature::AlertClaims, true);
        $claimed = $this->alertAt('PU2', 'claimed');
        $claimed->update(['status' => 'acknowledged', 'claimed_by' => $this->staff(Role::SituationRoom)->id]);
        $watch->escalate($this->campaign->fresh(), $later);
        $this->assertNotNull($alert->fresh()->escalated_at);
        $this->assertNull($claimed->fresh()->escalated_at);
    }

    public function test_the_dg_gives_a_desk_its_lgas_and_hands_them_over_at_a_shift_change(): void
    {
        $this->actingAsUser($this->staff(Role::Dg));
        $morning = $this->desk();
        $evening = $this->desk();

        $this->putJson("/api/v1/users/{$morning->id}/lgas", ['lga_ids' => [$this->lgas['L1']->id, $this->lgas['L2']->id]])->assertOk()->assertJsonCount(2, 'desk_lga_ids');
        $this->getJson('/api/v1/users')->assertOk()->assertJsonFragment(['role' => 'call_centre']);
        $this->postJson("/api/v1/users/{$morning->id}/handover", ['to_user_id' => $evening->id])->assertOk();

        $this->assertSame(0, $morning->deskLgas()->count());
        $this->assertSame(2, $evening->deskLgas()->count());
        $this->postJson('/api/v1/users', ['name' => 'Wall TV', 'email' => 'tv@test.ng', 'role' => 'display'])->assertCreated();
    }

    public function test_readiness_names_agents_at_units_with_no_network_who_never_signed_in(): void
    {
        $this->units['PU1']->update(['network' => 'none']);
        $this->agentFor('PU1');
        $this->agentFor('PU2');
        $this->actingAsUser($this->staff(Role::Dg));
        $this->getJson('/api/v1/readiness')->assertOk()->assertJsonPath('gaps.no_network_never_signed_in', null);

        $this->campaign->setFeature(Feature::NetworkCoverage, true);
        $this->actingAsUser($this->staff(Role::Dg));
        $this->getJson('/api/v1/readiness')->assertOk()->assertJsonPath('gaps.no_network_never_signed_in', 1);

        $this->assertSame(['none', 'weak', 'good', null], array_map(StructureImporter::network(...), ['No network', 'weak', 'Good', '']));
    }
}
