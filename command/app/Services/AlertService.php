<?php

namespace App\Services;

use App\Jobs\NotifyAlert;
use App\Models\Alert;
use App\Models\CollationEntry;
use App\Models\Election;
use App\Models\PollingUnit;
use App\Models\User;
use App\Models\Ward;
use App\Services\Voice\Announcer;
use Illuminate\Database\Eloquent\Model;

final class AlertService
{
    public function __construct(private readonly Announcer $voice) {}

    /**
     * Raise or refresh an alert. The dedupe key keeps one live alert per problem,
     * so re-entering the same sheet updates the alert instead of creating noise.
     *
     * An alert about one race names it when the campaign has more than one:
     * "01-01-001, Governorship: votes cast exceed accreditation".
     */
    public function raise(int $campaignId, string $type, string $severity, string $dedupeKey, string $title, string $detail, ?Model $subject = null, array $data = [], ?Election $election = null): Alert
    {
        if ($election && ! str_contains($title, $election->name) && Election::where('campaign_id', $campaignId)->count() > 1) {
            $title = preg_match('/^([^:]+): (.+)$/s', $title, $m) ? "{$m[1]}, {$election->name}: {$m[2]}" : "{$election->name}: {$title}";
        }
        $alert = Alert::firstOrNew(['campaign_id' => $campaignId, 'dedupe_key' => $dedupeKey]);
        $wasOpen = $alert->exists && $alert->status !== 'resolved';
        // Someone already dealt with exactly this problem: don't reopen it on a routine re-check.
        if ($alert->exists && $alert->status === 'resolved' && self::normalise($alert->data ?? []) === self::normalise($data)) {
            return $alert;
        }
        $alert->fill([
            'type' => $type,
            'severity' => $severity,
            'title' => $title,
            'detail' => $detail,
            'data' => $data,
            'election_id' => $election?->id,
            'status' => 'open',
            'resolved_by' => null,
            'resolved_at' => null,
        ]);
        if ($subject) {
            $alert->subject()->associate($subject);
            $alert->lga_id = self::lgaOf($subject) ?? $alert->lga_id;
        }
        if (! $wasOpen) {
            $alert->opened_at = now();
            $alert->escalated_at = null;
        }
        $alert->save();

        // Only a new or reopened problem tells people; a refresh of an open one doesn't repeat the message.
        if (! $wasOpen) {
            NotifyAlert::dispatch($alert->id)->afterCommit();
            $this->voice->alert($alert);
        }

        return $alert;
    }

    /** The LGA a problem is in, from what the alert is about, so desks see their own LGAs' alerts. */
    public static function lgaOf(Model $subject): ?int
    {
        $unitLga = fn (?int $unitId) => $unitId ? Ward::whereKey(PollingUnit::whereKey($unitId)->value('ward_id'))->value('lga_id') : null;

        return match (true) {
            $subject instanceof PollingUnit => Ward::whereKey($subject->ward_id)->value('lga_id'),
            $subject instanceof CollationEntry => match ($subject->level) {
                CollationEntry::WARD => Ward::whereKey($subject->scope_id)->value('lga_id'),
                CollationEntry::LGA => $subject->scope_id,
                default => null,
            },
            $subject instanceof User => $subject->lga_id ?? ($subject->ward_id ? Ward::whereKey($subject->ward_id)->value('lga_id') : $unitLga($subject->polling_unit_id)),
            isset($subject->polling_unit_id) => $unitLga($subject->polling_unit_id),
            default => null,
        };
    }

    private static function normalise(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn ($v) => is_array($v) ? self::normalise($v) : $v, $value);
    }

    /** Close an alert automatically when the underlying problem is gone. */
    public function clear(int $campaignId, string $dedupeKey): void
    {
        Alert::where('campaign_id', $campaignId)
            ->where('dedupe_key', $dedupeKey)
            ->where('status', '!=', 'resolved')
            ->update(['status' => 'resolved', 'resolved_at' => now()]);
    }
}
