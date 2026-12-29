<?php

namespace App\Services;

use App\Models\ResultSubmission;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A verifier's decisions on results: settling a unit filed twice (keep the standing result, use
 * the held one, or type what the photographed form says) and setting aside a result whose
 * figures cannot be right. Every filing stays on record with the decision, the person and the
 * reason; nothing is deleted.
 */
final class ResultDecisions
{
    public function __construct(
        private readonly ResultRecorder $recorder,
        private readonly AlertService $alerts,
        private readonly Reconciler $reconciler,
        private readonly VideoChecker $videos,
    ) {}

    /** The standing result stays; the held filing is closed. */
    public function keep(ResultSubmission $held, User $by, string $reason): ResultSubmission
    {
        $this->assertOpen($held);
        $this->decide($held, 'not_used', $by, $reason);
        $this->clearDisputeIfSettled($held);

        return $this->standing($held) ?? $held;
    }

    /** The held filing becomes the unit's result; the standing one is kept on record as replaced. */
    public function useHeld(ResultSubmission $held, User $by, string $reason): ResultSubmission
    {
        $this->assertOpen($held);
        DB::transaction(function () use ($held, $by, $reason) {
            $standing = $this->standing($held);
            if ($standing) {
                $standing->update(['is_current' => false]);
                $this->decide($standing, 'replaced', $by, $reason);
            }
            $held->update(['is_current' => true]);
            $this->decide($held, 'used', $by, $reason);
        });
        $this->afterChange($held->fresh());
        $this->clearDisputeIfSettled($held);

        return $held->fresh();
    }

    /**
     * Neither filing: the verifier types what the photographed EC8A says. It becomes the unit's
     * result under the verifier's name, correcting the standing one.
     *
     * @param  array{votes: array<string,int>, accredited: int, rejected: int, registered?: int|null}  $figures
     */
    public function enter(ResultSubmission $held, User $by, string $reason, array $figures): ResultSubmission
    {
        $this->assertOpen($held);
        $standing = $this->standing($held);
        $entered = $this->recorder->record(
            agent: $by,
            unit: $held->pollingUnit,
            election: $held->election,
            votes: array_change_key_case($figures['votes'], CASE_UPPER),
            accredited: (int) $figures['accredited'],
            rejected: (int) $figures['rejected'],
            capturedAt: now()->toIso8601String(),
            supersedesId: $standing?->id,
            correctionReason: 'Entered from the photographed form: '.$reason,
            channel: 'decision',
            registered: isset($figures['registered']) ? (int) $figures['registered'] : null,
            filedBy: $by,
        );
        $this->decide($entered, 'entered', $by, $reason);
        if ($standing) {
            $this->decide($standing, 'replaced', $by, $reason);
        }
        $this->decide($held, 'not_used', $by, $reason);
        $this->clearDisputeIfSettled($held);

        return $entered->fresh();
    }

    /** Take a result out of the totals because its figures cannot be right. */
    public function setAside(ResultSubmission $result, User $by, string $reason): ResultSubmission
    {
        if (! $result->is_current) {
            throw ValidationException::withMessages(['result' => 'Only the result now counting can be set aside.']);
        }
        $result->update(['is_current' => false]);
        $this->decide($result, 'set_aside', $by, $reason);
        $this->alerts->clear($result->campaign_id, "overvote:unit:{$result->polling_unit_id}:race:{$result->election_id}");
        $this->alerts->clear($result->campaign_id, "form_check:unit:{$result->polling_unit_id}:race:{$result->election_id}");
        $this->reconciler->afterUnitResult($result);
        $this->videos->resultChanged($result->pollingUnit, $result->election);

        return $result->fresh();
    }

    /** Count a set-aside result again, if nothing else is counting for that unit. */
    public function restore(ResultSubmission $result, User $by, string $reason): ResultSubmission
    {
        if ($result->decision !== 'set_aside') {
            throw ValidationException::withMessages(['result' => 'This result was not set aside.']);
        }
        $current = ResultSubmission::where('polling_unit_id', $result->polling_unit_id)->where('election_id', $result->election_id)->where('is_current', true)->exists();
        if ($current) {
            throw ValidationException::withMessages(['result' => 'Another result is now counting for this unit.']);
        }
        $result->update(['is_current' => true]);
        $this->decide($result, 'restored', $by, $reason);
        $this->afterChange($result->fresh());

        return $result->fresh();
    }

    private function assertOpen(ResultSubmission $held): void
    {
        if (! $held->held || $held->decision !== null) {
            throw ValidationException::withMessages(['result' => 'This filing is not waiting for a decision.']);
        }
    }

    private function standing(ResultSubmission $held): ?ResultSubmission
    {
        return ResultSubmission::where('polling_unit_id', $held->polling_unit_id)->where('election_id', $held->election_id)
            ->where('is_current', true)->where('id', '!=', $held->id)->first();
    }

    private function decide(ResultSubmission $result, string $decision, User $by, string $reason): void
    {
        $result->update(['decision' => $decision, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_reason' => $reason]);
    }

    private function afterChange(ResultSubmission $current): void
    {
        $this->recorder->refreshAlerts($current);
        $this->reconciler->afterUnitResult($current);
        $this->videos->resultChanged($current->pollingUnit, $current->election);
    }

    private function clearDisputeIfSettled(ResultSubmission $held): void
    {
        $open = ResultSubmission::where('polling_unit_id', $held->polling_unit_id)->where('election_id', $held->election_id)
            ->where('held', true)->whereNull('decision')->exists();
        if (! $open) {
            $this->alerts->clear($held->campaign_id, "disputed:unit:{$held->polling_unit_id}:race:{$held->election_id}");
        }
    }
}
