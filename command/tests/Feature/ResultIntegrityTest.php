<?php

namespace Tests\Feature;

use App\Enums\Feature;
use App\Enums\Role;
use App\Models\Alert;
use App\Models\Device;
use App\Models\ResultSheet;
use App\Models\ResultSubmission;
use App\Models\User;
use App\Services\ResultSigner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsElection;
use Tests\TestCase;

class ResultIntegrityTest extends TestCase
{
    use BuildsElection, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildElection();
        Storage::fake('local');
    }

    /** A 2.0 app's signed result with the figures written on the form. */
    private function signedWithForm(Device $device, string $sk, string $unit, array $votes, int $accredited, int $rejected, array $form, bool $asWritten = false): array
    {
        $capturedAt = '2027-02-06T15:41:00Z';
        $canonical = ResultSigner::canonical($unit, $accredited, $rejected, $votes, null, 9.6, 6.5, $capturedAt, null, null, $form);

        return [
            'device_id' => $device->id, 'signature' => base64_encode(sodium_crypto_sign_detached($canonical, $sk)),
            'captured_at' => $capturedAt, 'accredited' => $accredited, 'rejected' => $rejected, 'votes' => $votes,
            'latitude' => 9.6, 'longitude' => 6.5, 'registered' => $form['registered'],
            'written_total_valid' => $form['total_valid'], 'written_total_cast' => $form['total_cast'], 'as_written' => $asWritten,
        ];
    }

    private function tallyVotes(): array
    {
        $this->actingAsUser(User::where('role', 'situation_room')->first() ?? $this->staff(Role::SituationRoom));

        return collect($this->getJson('/api/v1/tally')->assertOk()->json('candidates'))->pluck('votes', 'party')->all();
    }

    public function test_form_figures_are_kept_but_not_checked_until_the_campaign_turns_checks_on(): void
    {
        $agent = $this->agentFor('PU1');
        [$device, $sk] = $this->deviceFor($agent);
        $this->actingAsUser($agent);

        // Accredited above registered, and written totals that don't match: no flags while off.
        $body = $this->signedWithForm($device, $sk, 'PU1', ['A' => 100, 'B' => 50, 'C' => 0], 200, 2, ['registered' => 180, 'total_valid' => 160, 'total_cast' => 162]);
        $id = $this->postJson('/api/v1/results', $body)->assertCreated()->assertJsonPath('flags', [])->json('id');

        $r = ResultSubmission::find($id);
        $this->assertSame([180, 160, 162], [$r->registered, $r->written_total_valid, $r->written_total_cast]);
        $this->assertSame(0, Alert::where('type', 'form_check')->count());
    }

    public function test_form_checks_flag_over_registration_bad_arithmetic_and_impossible_figures(): void
    {
        $this->campaign->setFeature(Feature::FormChecks, true);
        $this->units['PU2']->update(['registered_voters' => 500]);

        $agent = $this->agentFor('PU1');
        [$device, $sk] = $this->deviceFor($agent);
        $this->actingAsUser($agent);
        $body = $this->signedWithForm($device, $sk, 'PU1', ['A' => 100, 'B' => 50, 'C' => 0], 200, 2, ['registered' => 180, 'total_valid' => 160, 'total_cast' => 162], asWritten: true);
        $res = $this->postJson('/api/v1/results', $body)->assertCreated();
        $this->assertEqualsCanonicalizing(['over_register', 'arithmetic'], $res->json('flags'));
        $this->assertTrue($res->json('as_written'));
        $alert = Alert::where('type', 'form_check')->sole();
        $this->assertSame('medium', $alert->severity);
        $this->assertStringContainsString('The agent confirmed the form says this.', $alert->detail);

        // 100,000 votes at a unit of 500 voters.
        $this->submitResult('PU2', ['A' => 100000, 'B' => 10, 'C' => 0], 100010);
        $this->assertContains('implausible', ResultSubmission::where('polling_unit_id', $this->units['PU2']->id)->sole()->flags);
        $this->assertSame('high', Alert::where('type', 'form_check')->where('subject_id', ResultSubmission::where('polling_unit_id', $this->units['PU2']->id)->value('id'))->value('severity'));
    }

    public function test_a_signature_covers_the_form_figures_and_older_signatures_still_verify(): void
    {
        $agent = $this->agentFor('PU1');
        [$device, $sk] = $this->deviceFor($agent);
        $this->actingAsUser($agent);
        $body = $this->signedWithForm($device, $sk, 'PU1', ['A' => 10, 'B' => 5, 'C' => 0], 20, 0, ['registered' => 300, 'total_valid' => 15, 'total_cast' => 15]);
        $body['registered'] = 999; // changed after signing
        $this->postJson('/api/v1/results', $body)->assertUnprocessable()->assertJsonValidationErrors('signature');

        $this->postJson('/api/v1/results', $this->signedResult($device, $sk, 'PU1', ['A' => 10, 'B' => 5, 'C' => 0], 20))->assertCreated();
    }

    public function test_without_held_filings_a_second_filing_by_someone_else_is_refused_as_before(): void
    {
        $this->campaign->setFeature(Feature::DeskResults, true);
        $this->submitResult('PU1', ['A' => 100, 'B' => 50, 'C' => 0], 160);
        $this->actingAsUser($this->staff(Role::DataOfficer));
        $this->postJson('/api/v1/desk-results', ['polling_unit_id' => $this->units['PU1']->id, 'votes' => ['A' => 90, 'B' => 70], 'accredited' => 160, 'rejected' => 0])
            ->assertUnprocessable();
        $this->assertSame(1, ResultSubmission::count());
    }

    public function test_a_second_filing_is_held_out_of_the_totals_until_a_verifier_decides(): void
    {
        $this->campaign->setFeature(Feature::DeskResults, true);
        $this->campaign->setFeature(Feature::HeldFilings, true);
        $standingId = $this->submitResult('PU1', ['A' => 100, 'B' => 50, 'C' => 0], 160);
        $before = $this->tallyVotes();

        $desk = $this->staff(Role::DataOfficer, ['name' => 'Desk One']);
        $this->actingAsUser($desk);
        $held = $this->postJson('/api/v1/desk-results', ['polling_unit_id' => $this->units['PU1']->id, 'votes' => ['A' => 90, 'B' => 70], 'accredited' => 160, 'rejected' => 0])
            ->assertCreated()->assertJsonPath('held', true)->json('id');

        $this->assertSame($before, $this->tallyVotes());
        $this->assertSame(1, Alert::where('type', 'disputed')->where('status', 'open')->count());

        $verifier = $this->actingAsUser($this->staff(Role::Verifier));
        $this->getJson('/api/v1/results-disputes')->assertOk()
            ->assertJsonPath('data.0.held.id', $held)->assertJsonPath('data.0.standing.id', $standingId)
            ->assertJsonPath('data.0.held.filed_by.name', 'Desk One');

        $this->postJson("/api/v1/results/{$held}/decide", ['action' => 'use_held'])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/results/{$held}/decide", ['action' => 'use_held', 'reason' => 'The photo shows A 90, B 70'])->assertOk()
            ->assertJsonPath('id', $held)->assertJsonPath('decision', 'used');

        $this->assertSame(['A' => 90, 'B' => 70, 'C' => 0], $this->tallyVotes());
        $this->assertSame('replaced', ResultSubmission::find($standingId)->decision);
        $this->assertSame($verifier->id, ResultSubmission::find($standingId)->decided_by);
        $this->assertSame(0, Alert::where('type', 'disputed')->where('status', 'open')->count());
        $this->getJson('/api/v1/results-disputes')->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/results/{$held}/decide", ['action' => 'keep', 'reason' => 'again'])->assertUnprocessable();
    }

    public function test_a_verifier_can_keep_the_standing_result_or_enter_what_the_form_says(): void
    {
        $this->campaign->setFeature(Feature::DeskResults, true);
        $this->campaign->setFeature(Feature::HeldFilings, true);
        $this->submitResult('PU1', ['A' => 100, 'B' => 50, 'C' => 0], 160);
        $this->submitResult('PU2', ['A' => 10, 'B' => 20, 'C' => 0], 40);
        $this->actingAsUser($this->staff(Role::DataOfficer));
        $heldOne = $this->postJson('/api/v1/desk-results', ['polling_unit_id' => $this->units['PU1']->id, 'votes' => ['A' => 1], 'accredited' => 1, 'rejected' => 0])->json('id');
        $heldTwo = $this->postJson('/api/v1/desk-results', ['polling_unit_id' => $this->units['PU2']->id, 'votes' => ['A' => 2], 'accredited' => 2, 'rejected' => 0])->json('id');

        $verifier = $this->actingAsUser($this->staff(Role::Verifier));
        $this->postJson("/api/v1/results/{$heldOne}/decide", ['action' => 'keep', 'reason' => 'The photo matches the agent'])->assertOk();
        $this->postJson("/api/v1/results/{$heldTwo}/decide", ['action' => 'enter', 'reason' => 'Both misread the form', 'votes' => ['A' => 12, 'B' => 21, 'C' => 1], 'accredited' => 40, 'rejected' => 1])
            ->assertOk()->assertJsonPath('decision', 'entered')->assertJsonPath('channel', 'decision');

        $this->assertSame(['A' => 112, 'B' => 71, 'C' => 1], $this->tallyVotes());
        $this->assertSame('not_used', ResultSubmission::find($heldOne)->decision);
        $entered = ResultSubmission::where('channel', 'decision')->sole();
        $this->assertSame($verifier->id, $entered->filed_by);
    }

    public function test_a_result_with_impossible_figures_can_be_set_aside_and_counted_again(): void
    {
        $id = $this->submitResult('PU1', ['A' => 100, 'B' => 50, 'C' => 0], 160);
        $this->actingAsUser($this->staff(Role::Verifier));
        $this->postJson("/api/v1/results/{$id}/set-aside", ['reason' => 'SDP 100000 at a unit of 1,000'])->assertOk()->assertJsonPath('is_current', false)->assertJsonPath('decision', 'set_aside');
        $this->assertSame(['A' => 0, 'B' => 0, 'C' => 0], $this->tallyVotes());

        $this->actingAsUser($this->staff(Role::Verifier));
        $this->postJson("/api/v1/results/{$id}/set-aside", ['reason' => 'Checked the photo again', 'restore' => true])->assertOk()->assertJsonPath('is_current', true);
        $this->assertSame(['A' => 100, 'B' => 50, 'C' => 0], $this->tallyVotes());
    }

    public function test_a_result_read_out_over_the_phone_is_filed_on_the_agents_behalf(): void
    {
        $agent = $this->agentFor('PU3');
        $this->actingAsUser($this->staff(Role::DataOfficer));
        $body = ['polling_unit_id' => $this->units['PU3']->id, 'votes' => ['A' => 40, 'B' => 30, 'C' => 5], 'accredited' => 70, 'rejected' => 1, 'note' => 'Read out by the agent, no network'];
        $this->postJson('/api/v1/desk-results', $body)->assertForbidden();

        $this->campaign->setFeature(Feature::DeskResults, true);
        $desk = $this->actingAsUser($this->staff(Role::DataOfficer));
        $this->postJson('/api/v1/desk-results', $body)->assertCreated()->assertJsonPath('held', false)->assertJsonPath('flags', ['overvote']);

        $r = ResultSubmission::sole();
        $this->assertSame([$agent->id, $desk->id, 'desk'], [$r->user_id, $r->filed_by, $r->channel]);
        $this->assertTrue($r->is_current);
        $this->getJson('/api/v1/desk-results/units')->assertOk()->assertJsonCount(6, 'data');
    }

    public function test_sheets_are_photographed_per_ballot_and_a_retake_keeps_the_first(): void
    {
        $agent = $this->agentFor('PU1');
        $this->actingAsUser($agent);
        $photo = UploadedFile::fake()->image('sheet.jpg', 800, 1100);
        $sha = hash_file('sha256', $photo->getRealPath());
        $send = fn ($file, $hash, $extra = []) => $this->postJson('/api/v1/sheets', ['photo' => $file, 'photo_sha256' => $hash, 'captured_at' => '2027-02-06T16:00:00Z'] + $extra);

        $send($photo, $sha)->assertForbidden();
        $this->campaign->setFeature(Feature::SheetPhotos, true);
        $this->actingAsUser($agent->fresh());

        $first = $send($photo, $sha)->assertCreated()->assertJsonPath('retake_of_id', null)->json('id');
        $send($photo, $sha)->assertOk()->assertJsonPath('id', $first); // a retried send
        $send($photo, str_repeat('0', 64))->assertUnprocessable();

        $again = UploadedFile::fake()->image('sheet2.jpg', 900, 1200);
        $send($again, hash_file('sha256', $again->getRealPath()), ['retake_reason' => 'Blurred'])->assertCreated()->assertJsonPath('retake_of_id', $first);
        $this->assertSame(2, ResultSheet::count());
        $this->assertSame(0, ResultSubmission::count()); // a sheet is never a result

        $this->actingAsUser($this->staff(Role::Legal));
        $this->getJson("/api/v1/units/{$this->units['PU1']->id}/sheets")->assertOk()->assertJsonCount(2, 'data');
        $this->get("/api/v1/sheets/{$first}/photo")->assertOk();
    }
}
