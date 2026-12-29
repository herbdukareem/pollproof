<?php

namespace Tests\Feature;

use App\Enums\Feature;
use App\Enums\Role;
use App\Models\Incident;
use App\Models\Notice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsElection;
use Tests\TestCase;

class IncidentEscalationTest extends TestCase
{
    use BuildsElection, RefreshDatabase;

    private Incident $incident;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildElection();
        $this->incident = Incident::create(['campaign_id' => $this->campaign->id, 'user_id' => $this->agentFor('PU1')->id, 'polling_unit_id' => $this->units['PU1']->id,
            'type' => 'violence', 'severity' => 'high', 'description' => 'Thugs at the unit', 'occurred_at' => now()]);
    }

    public function test_escalating_asks_why_and_what_was_tried_and_tells_the_lgas_manager_in_the_app(): void
    {
        $manager = $this->staff(Role::SituationRoom, ['name' => 'Musa Manager']);
        $this->actingAsUser($this->staff(Role::Dg));
        $this->putJson("/api/v1/incident-managers/{$this->lgas['L1']->id}", ['user_id' => $manager->id])->assertOk()
            ->assertJsonFragment(['manager' => ['id' => $manager->id, 'name' => 'Musa Manager']]);

        $desk = $this->staff(Role::CallCentre, ['name' => 'Amina Desk']);
        $this->actingAsUser($desk);
        $body = ['reason' => 'Voting stopped and the agent is in danger', 'tried' => 'Rang the agent twice and the ward supervisor'];
        $this->postJson("/api/v1/incidents/{$this->incident->id}/escalate", $body)->assertForbidden();

        $this->campaign->setFeature(Feature::IncidentEscalation, true);
        $this->actingAsUser($desk->fresh());
        $this->postJson("/api/v1/incidents/{$this->incident->id}/escalate", ['reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('tried');
        $this->postJson("/api/v1/incidents/{$this->incident->id}/escalate", $body)->assertOk()
            ->assertJsonPath('status', 'handling')->assertJsonPath('manager.name', 'Musa Manager')->assertJsonPath('manager_notice.read_at', null);

        $notice = Notice::where('user_id', $manager->id)->sole();
        $this->assertTrue($notice->escalation);
        $this->assertStringContainsString('Rang the agent twice', $notice->body);

        // The queue shows whether the manager has opened it.
        $this->actingAsUser($this->staff(Role::SituationRoom));
        $this->getJson('/api/v1/incidents?escalated=1')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('counts.escalated_open', 1)
            ->assertJsonPath('data.0.escalation_reason', $body['reason'])->assertJsonPath('data.0.escalator.name', 'Amina Desk');
        $notice->update(['read_at' => now()]);
        $this->assertNotNull($this->getJson("/api/v1/incidents?id={$this->incident->id}")->json('data.0.manager_notice.read_at'));

        // The manager answers; closing it sends them a stand-down.
        $this->actingAsUser($manager);
        $this->postJson("/api/v1/incidents/{$this->incident->id}/manager-response", ['response' => 'Police are on the way'])->assertOk()->assertJsonPath('manager_response', 'Police are on the way');
        $this->actingAsUser($desk->fresh());
        $this->patchJson("/api/v1/incidents/{$this->incident->id}", ['status' => 'resolved', 'note' => 'Police arrived, voting resumed'])->assertOk();
        $this->assertSame(['Escalated: Violence at PU1', 'Stand down: PU1'], Notice::where('user_id', $manager->id)->orderBy('id')->pluck('title')->all());
        $this->assertNotNull($this->incident->fresh()->stood_down_at);
    }

    public function test_an_lga_with_no_manager_is_still_escalated_and_says_so(): void
    {
        $this->campaign->setFeature(Feature::IncidentEscalation, true);
        $this->actingAsUser($this->staff(Role::SituationRoom));
        $this->postJson("/api/v1/incidents/{$this->incident->id}/escalate", ['reason' => 'Unit cannot open', 'tried' => 'Called INEC'])->assertOk()->assertJsonPath('manager', null);
        $this->assertStringContainsString('No incident manager is set', collect($this->incident->fresh()->updates)->last()['text']);
        $this->assertSame(0, Notice::count());

        $this->actingAsUser($this->agentFor('PU2'));
        $this->postJson("/api/v1/incidents/{$this->incident->id}/manager-response", ['response' => 'x'])->assertForbidden();
    }
}
