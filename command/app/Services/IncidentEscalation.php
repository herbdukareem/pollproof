<?php

namespace App\Services;

use App\Models\Incident;
use App\Models\IncidentManager;
use App\Models\Notice;
use App\Models\User;
use App\Models\Ward;

/**
 * Moving an incident from the call centre to the situation room and the LGA's incident manager.
 * Escalating asks why and what was already tried, so nobody makes the same calls twice. The
 * manager is told in the app; whether they opened it shows on the queue. Closing an escalated
 * incident tells them to stand down, so nobody drives to a unit settled an hour ago.
 */
final class IncidentEscalation
{
    public function managerFor(Incident $incident): ?User
    {
        $lgaId = $incident->pollingUnit ? Ward::whereKey($incident->pollingUnit->ward_id)->value('lga_id') : null;

        return $lgaId ? IncidentManager::where('campaign_id', $incident->campaign_id)->where('lga_id', $lgaId)->first()?->user : null;
    }

    public function escalate(Incident $incident, User $by, string $reason, string $tried): Incident
    {
        $manager = $this->managerFor($incident);
        $unit = $incident->pollingUnit;
        $notice = $manager ? Notice::create([
            'campaign_id' => $incident->campaign_id, 'user_id' => $manager->id, 'severity' => $incident->severity === 'critical' ? 'high' : $incident->severity,
            'title' => 'Escalated: '.ucfirst(str_replace('_', ' ', $incident->type)).($unit ? " at {$unit->code}" : ''),
            'body' => "Why: {$reason}. Already tried: {$tried}. Escalated by {$by->name}.",
            'url' => "/incidents?id={$incident->id}", 'escalation' => true,
        ]) : null;

        $updates = $incident->updates ?? [];
        $updates[] = ['at' => now()->toIso8601String(), 'by' => $by->name, 'text' => "Escalated. Why: {$reason}. Already tried: {$tried}.".($manager ? " {$manager->name} told in the app." : ' No incident manager is set for this LGA.')];
        $incident->update([
            'status' => $incident->status === 'resolved' ? 'handling' : ($incident->status === 'open' ? 'handling' : $incident->status),
            'escalated_at' => now(), 'escalated_by' => $by->id, 'escalation_reason' => $reason, 'escalation_tried' => $tried,
            'manager_id' => $manager?->id, 'manager_notice_id' => $notice?->id,
            'manager_response' => null, 'manager_responded_at' => null, 'stood_down_at' => null,
            'updates' => $updates,
        ]);

        return $incident->fresh();
    }

    /** What the manager said, recorded by them or by whoever took their call. */
    public function recordResponse(Incident $incident, User $by, string $text): Incident
    {
        $updates = $incident->updates ?? [];
        $updates[] = ['at' => now()->toIso8601String(), 'by' => $by->name, 'text' => 'Incident manager: '.$text];
        $incident->update(['manager_response' => $text, 'manager_responded_at' => now(), 'updates' => $updates]);

        return $incident->fresh();
    }

    /** Closing an escalated incident tells its manager to stand down. */
    public function standDown(Incident $incident, User $by): void
    {
        if (! $incident->escalated_at || ! $incident->manager_id || $incident->stood_down_at) {
            return;
        }
        $unit = $incident->pollingUnit;
        Notice::create([
            'campaign_id' => $incident->campaign_id, 'user_id' => $incident->manager_id, 'severity' => 'low',
            'title' => 'Stand down'.($unit ? ": {$unit->code}" : ''),
            'body' => "{$by->name} closed this incident. Nobody needs to go.",
            'url' => "/incidents?id={$incident->id}",
        ]);
        $incident->update(['stood_down_at' => now()]);
    }
}
