<?php

namespace App\Services;

use App\Enums\Feature;
use App\Models\Device;
use App\Models\Election;
use App\Models\PollingUnit;
use App\Models\ResultSubmission;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records a polling-unit result for one race. A record is never edited: a correction is a new
 * submission that supersedes the previous one, and only the newest is "current". A unit has
 * one current result per race.
 */
final class ResultRecorder
{
    public function __construct(
        private readonly AlertService $alerts,
        private readonly Reconciler $reconciler,
        private readonly VideoChecker $videos,
    ) {}

    /**
     * @param  array<string,int>  $votes  votes keyed by party code
     * @param  bool  $raceSigned  whether the phone's signature covers the race code (apps from before races didn't)
     */
    public function record(
        User $agent,
        PollingUnit $unit,
        Election $election,
        array $votes,
        int $accredited,
        int $rejected,
        string $capturedAt,
        ?float $latitude = null,
        ?float $longitude = null,
        ?string $photoPath = null,
        ?string $photoSha256 = null,
        ?Device $device = null,
        ?string $signature = null,
        ?int $supersedesId = null,
        ?string $correctionReason = null,
        string $channel = 'app',
        bool $raceSigned = false,
        ?int $registered = null,
        ?int $writtenTotalValid = null,
        ?int $writtenTotalCast = null,
        bool $asWritten = false,
        ?User $filedBy = null,
    ): ResultSubmission {
        $campaign = $unit->campaign;
        if (! $election->coversUnit($unit)) {
            throw ValidationException::withMessages(['election' => "{$unit->code} is not in the {$election->name} race."]);
        }
        $parties = $election->parties()->get()->keyBy('code');
        $unknown = array_diff(array_keys($votes), $parties->keys()->all());
        if ($unknown) {
            throw ValidationException::withMessages(['votes' => 'Not on the '.$election->name.' ballot: '.implode(', ', $unknown)]);
        }
        // The signature covers exactly what the phone sent; parties it left out are stored as zero afterwards.
        $signedVotes = array_map('intval', $votes);
        foreach ($parties->keys() as $code) {
            $votes[$code] = (int) ($votes[$code] ?? 0);
        }

        $previous = null;
        if ($supersedesId !== null) {
            $previous = ResultSubmission::where('id', $supersedesId)->where('polling_unit_id', $unit->id)->where('election_id', $election->id)->first();
            if (! $previous) {
                throw ValidationException::withMessages(['supersedes_id' => "The record being corrected is not this unit's result for {$election->name}."]);
            }
        }

        // The phone retries when it can't tell whether a send went through. The same signed payload
        // from the same agent is the same record, so return it instead of refusing or duplicating it.
        $form = $registered === null && $writtenTotalValid === null && $writtenTotalCast === null
            ? null : ['registered' => $registered, 'total_cast' => $writtenTotalCast, 'total_valid' => $writtenTotalValid];
        $canonical = ResultSigner::canonical($unit->code, $accredited, $rejected, $signedVotes, $photoSha256, $latitude, $longitude, $capturedAt, $supersedesId, $raceSigned ? $election->code : null, $form);
        $duplicate = ResultSubmission::where('polling_unit_id', $unit->id)->where('election_id', $election->id)->where('user_id', $agent->id)
            ->where('payload_hash', ResultSigner::hash($canonical))->first();
        if ($duplicate) {
            return $duplicate;
        }

        // A unit has one current result. Anything after it must be an explicit correction, except the
        // signed app copy of figures the agent first sent by SMS or USSD, which is linked automatically.
        $existing = ResultSubmission::where('polling_unit_id', $unit->id)->where('election_id', $election->id)->where('is_current', true)->first();
        $held = false;
        if ($existing && ! $previous) {
            if ($channel === 'app' && in_array($existing->channel, ['sms', 'ussd'], true) && $existing->user_id === $agent->id) {
                $previous = $existing;
                $correctionReason ??= 'Signed app copy of the '.strtoupper($existing->channel).' result';
            } elseif ($campaign->has(Feature::HeldFilings) && ($existing->filed_by ?? $existing->user_id) !== ($filedBy?->id ?? $agent->id)) {
                // Somebody else filed this unit: the first stands and this one waits for a verifier.
                $held = true;
            } else {
                throw ValidationException::withMessages(['supersedes_id' => "This unit already has a result for {$election->name} (#{$existing->id}). Send a correction that references it."]);
            }
        }

        $signatureValid = $device && $signature && ! $device->revoked_at
            && ResultSigner::verify($canonical, $signature, $device->public_key);

        if ($channel === 'app' && ! $signatureValid) {
            throw ValidationException::withMessages(['signature' => 'The result signature does not match this device and payload.']);
        }

        $totalValid = array_sum($votes);
        $totalCast = $totalValid + $rejected;
        $flags = [];
        if ($totalCast > $accredited) {
            $flags[] = 'overvote';
        }
        if ($campaign->has(Feature::FormChecks)) {
            $flags = [...$flags, ...$this->formFlags($unit, $accredited, $totalValid, $totalCast, $registered, $writtenTotalValid, $writtenTotalCast)];
        }

        $result = DB::transaction(function () use ($agent, $unit, $election, $votes, $parties, $accredited, $rejected, $capturedAt, $latitude, $longitude, $photoPath, $photoSha256, $device, $signature, $signatureValid, $previous, $correctionReason, $channel, $canonical, $totalValid, $totalCast, $flags, $held, $registered, $writtenTotalValid, $writtenTotalCast, $asWritten, $filedBy) {
            if (! $held) {
                ResultSubmission::where('polling_unit_id', $unit->id)->where('election_id', $election->id)->where('is_current', true)->update(['is_current' => false]);
            }

            $result = ResultSubmission::create([
                'campaign_id' => $unit->campaign_id,
                'election_id' => $election->id,
                'polling_unit_id' => $unit->id,
                'user_id' => $agent->id,
                'device_id' => $device?->id,
                'supersedes_id' => $previous?->id,
                'correction_reason' => $correctionReason,
                'channel' => $channel,
                'accredited' => $accredited,
                'rejected' => $rejected,
                'total_valid' => $totalValid,
                'total_cast' => $totalCast,
                'photo_path' => $photoPath,
                'photo_sha256' => $photoSha256,
                'latitude' => $latitude,
                'longitude' => $longitude,
                'captured_at' => $capturedAt,
                'payload_hash' => ResultSigner::hash($canonical),
                'signature' => $signature,
                'signature_valid' => $signatureValid,
                'is_current' => ! $held,
                'held' => $held,
                'status' => ResultSubmission::PENDING_REVIEW,
                'flags' => $flags,
                'registered' => $registered,
                'written_total_valid' => $writtenTotalValid,
                'written_total_cast' => $writtenTotalCast,
                'as_written' => $asWritten,
                'filed_by' => $filedBy?->id,
            ]);

            foreach ($votes as $code => $count) {
                $result->votes()->create(['party_id' => $parties[$code]->id, 'votes' => $count]);
            }

            return $result;
        });

        if ($held) {
            $this->alerts->raise($unit->campaign_id, 'disputed', 'high', "disputed:unit:{$unit->id}:race:{$election->id}",
                "{$unit->code}: filed twice for {$election->name}",
                'A second filing is held out of every total until a verifier compares both with the photographed form.',
                $result, ['held_id' => $result->id, 'standing_id' => $existing->id], $election);

            return $result;
        }

        $this->refreshAlerts($result);
        $this->reconciler->afterUnitResult($result);
        // Announcement videos already checked against the old figures (or none) are compared again.
        $this->videos->resultChanged($unit, $election);

        return $result;
    }

    /** Raise or clear the alerts that follow a unit's current result for a race. */
    public function refreshAlerts(ResultSubmission $result): void
    {
        $unit = $result->pollingUnit;
        $election = $result->election;
        $flags = $result->flags ?? [];
        $totalCast = $result->total_cast;
        $accredited = $result->accredited;

        $formKey = "form_check:unit:{$unit->id}:race:{$election->id}";
        $failed = array_values(array_intersect($flags, ['over_register', 'arithmetic', 'implausible']));
        if ($failed) {
            $this->alerts->raise($unit->campaign_id, 'form_check', in_array('implausible', $failed, true) ? 'high' : 'medium', $formKey,
                "{$unit->code}: the form's figures need checking",
                $this->describeFlags($failed, $result).($result->as_written ? ' The agent confirmed the form says this.' : ''),
                $result, ['flags' => $failed], $election);
        } else {
            $this->alerts->clear($unit->campaign_id, $formKey);
        }

        $key = "overvote:unit:{$unit->id}:race:{$election->id}";
        if (in_array('overvote', $flags, true)) {
            $this->alerts->raise($unit->campaign_id, 'overvote', 'high', $key,
                "{$unit->code}: votes cast exceed accreditation",
                "Our agent's sheet shows {$totalCast} votes cast against {$accredited} accredited.",
                $result, ['total_cast' => $totalCast, 'accredited' => $accredited, 'source' => 'agent_result'], $election);
        } else {
            $this->alerts->clear($unit->campaign_id, $key);
        }
    }

    /**
     * Checks on the figures as written on the EC8A, when the campaign has them on.
     *
     * @return list<string>
     */
    private function formFlags(PollingUnit $unit, int $accredited, int $totalValid, int $totalCast, ?int $registered, ?int $writtenValid, ?int $writtenCast): array
    {
        $flags = [];
        $register = $registered ?? $unit->registered_voters;
        if ($register !== null && $accredited > $register) {
            $flags[] = 'over_register';
        }
        if (($writtenValid !== null && $writtenValid !== $totalValid) || ($writtenCast !== null && $writtenCast !== $totalCast)) {
            $flags[] = 'arithmetic';
        }
        // Far beyond anything the unit could hold: a typing slip or a fabricated figure.
        $limit = $unit->registered_voters ? max(3 * $unit->registered_voters, $unit->registered_voters + 1000) : 20000;
        if (max($registered ?? 0, $accredited, $totalCast) > $limit) {
            $flags[] = 'implausible';
        }

        return $flags;
    }

    /** @param  list<string>  $flags */
    private function describeFlags(array $flags, ResultSubmission $result): string
    {
        $register = $result->registered ?? $result->pollingUnit->registered_voters;

        return implode(' ', array_map(fn ($flag) => match ($flag) {
            'over_register' => "Accredited ({$result->accredited}) is more than registered ({$register}).",
            'arithmetic' => "The totals written on the form don't match the party figures ({$result->total_valid} valid, {$result->total_cast} cast).",
            'implausible' => 'A figure is far larger than this unit could hold.',
            default => '',
        }, $flags));
    }
}
