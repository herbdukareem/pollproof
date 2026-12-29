<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Alert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsElection;
use Tests\TestCase;

/**
 * Pins the figures the command room shows for a fixed set of results, as they were before the
 * integration plan. With every new feature switched off, these must never change.
 */
class TotalsBaselineTest extends TestCase
{
    use BuildsElection, RefreshDatabase;

    public function test_totals_units_and_alerts_match_the_baseline_with_new_features_off(): void
    {
        $this->buildElection();
        $this->submitResult('PU1', ['A' => 120, 'B' => 80, 'C' => 10], 220, 4);
        $this->submitResult('PU2', ['A' => 60, 'B' => 90, 'C' => 5], 160, 2);
        $this->submitResult('PU3', ['A' => 200, 'B' => 30, 'C' => 0], 220, 1); // over-vote: 231 cast against 220 accredited
        $this->submitResult('PU5', ['A' => 0, 'B' => 0, 'C' => 0], 0, 0);

        $this->actingAsUser($this->staff(Role::SituationRoom));
        $tally = $this->getJson('/api/v1/tally')->assertOk();

        $tally->assertJsonPath('units', 6)
            ->assertJsonPath('units_reported', 4);
        $votes = collect($tally->json('candidates'))->pluck('votes', 'party')->all();
        $this->assertSame(['A' => 380, 'B' => 200, 'C' => 15], $votes);
        $this->assertSame(['L1' => 2, 'L2' => 1, 'L3' => 1], collect($tally->json('lgas'))->pluck('units_reported', 'code')->all());
        $this->assertSame(['A' => 180, 'B' => 170, 'C' => 15], $tally->json('lgas.0.votes'));
        $this->assertSame([380, 371, 6], [$tally->json('lgas.0.accredited'), $tally->json('lgas.0.cast'), $tally->json('lgas.0.rejected')]);

        $this->assertSame(['overvote' => 1], Alert::where('status', 'open')->get()->countBy('type')->all());
        $this->getJson('/api/v1/results-queue')->assertOk()->assertJsonPath('total', 4);
    }
}
