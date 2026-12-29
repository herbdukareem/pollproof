<?php

namespace Tests\Feature;

use App\Enums\Feature;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Support\AppVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\Concerns\BuildsElection;
use Tests\TestCase;

class FeatureSwitchesTest extends TestCase
{
    use BuildsElection, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildElection();
    }

    public function test_every_new_feature_is_off_until_the_dg_turns_it_on(): void
    {
        foreach (Feature::cases() as $feature) {
            $this->assertFalse($this->campaign->has($feature), "{$feature->value} should start off");
        }

        $this->actingAsUser($this->staff(Role::Dg));
        $this->getJson('/api/v1/campaign')->assertOk()->assertJsonPath('features.0.enabled', false);
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('features', []);

        $this->patchJson('/api/v1/campaign/features/held_filings', ['enabled' => true])->assertOk();
        $this->assertTrue($this->campaign->fresh()->has(Feature::HeldFilings));
        $this->assertFalse($this->campaign->fresh()->has(Feature::UnitSteps));
        $this->getJson('/api/v1/me')->assertJsonPath('features', ['held_filings']);
        $this->assertSame(1, AuditLog::where('action', 'feature.enabled')->count());

        $this->patchJson('/api/v1/campaign/features/held_filings', ['enabled' => false])->assertOk();
        $this->assertFalse($this->campaign->fresh()->has(Feature::HeldFilings));
        $this->patchJson('/api/v1/campaign/features/no_such_thing', ['enabled' => true])->assertNotFound();
    }

    public function test_only_the_dg_can_switch_features(): void
    {
        $this->actingAsUser($this->staff(Role::SituationRoom));
        $this->patchJson('/api/v1/campaign/features/held_filings', ['enabled' => true])->assertForbidden();
        $this->assertFalse($this->campaign->fresh()->has(Feature::HeldFilings));
    }

    public function test_apps_without_a_version_header_count_as_older_than_2(): void
    {
        $old = Request::create('/api/v1/results');
        $this->assertNull(AppVersion::of($old));
        $this->assertFalse(AppVersion::atLeast($old, '2.0.0'));

        $new = Request::create('/api/v1/results', server: ['HTTP_X_APP_VERSION' => '2.0.1+7']);
        $this->assertSame('2.0.1', AppVersion::of($new));
        $this->assertTrue(AppVersion::atLeast($new, '2.0.0'));
    }
}
