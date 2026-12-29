<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One tap by the agent: a step of polling day at their unit, answered yes or no. */
class UnitStatusEvent extends Model
{
    /** The steps of polling day, in order, with how the command room names each. */
    public const STEPS = [
        'arrived' => 'Agent arrived',
        'officials' => 'INEC officials present',
        'materials' => 'Materials complete',
        'bvas' => 'BVAS working',
        'accreditation_started' => 'Accreditation started',
        'voting_started' => 'Voting started',
        'voting_ended' => 'Voting ended',
        'counting_started' => 'Counting started',
        'announced' => 'Result announced',
        'ec8a_pasted' => 'EC8A pasted',
    ];

    /** What a No means, for the Problems on the ground list. */
    public const PROBLEMS = [
        'arrived' => 'Agent not at the unit',
        'officials' => 'No INEC officials',
        'materials' => 'Materials missing',
        'bvas' => 'BVAS not working',
        'accreditation_started' => 'Accreditation not started',
        'voting_started' => 'Voting not started',
        'voting_ended' => 'Voting not ended',
        'counting_started' => 'Counting not started',
        'announced' => 'Result not announced',
        'ec8a_pasted' => 'EC8A not pasted',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['answer' => 'boolean', 'captured_at' => 'datetime', 'latitude' => 'float', 'longitude' => 'float'];
    }

    public function pollingUnit(): BelongsTo
    {
        return $this->belongsTo(PollingUnit::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
