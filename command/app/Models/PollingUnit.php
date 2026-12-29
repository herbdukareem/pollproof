<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class PollingUnit extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['latitude' => 'float', 'longitude' => 'float'];
    }

    public function resultFlags(): HasMany
    {
        return $this->hasMany(ResultFlag::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function ward(): BelongsTo
    {
        return $this->belongsTo(Ward::class);
    }

    public function results(): HasMany
    {
        return $this->hasMany(ResultSubmission::class);
    }

    public function checkIns(): HasMany
    {
        return $this->hasMany(CheckIn::class);
    }

    public function irevEntries(): HasMany
    {
        return $this->hasMany(IrevEntry::class);
    }

    /** The current result for each race the unit is in. */
    public function currentResults(): HasMany
    {
        return $this->hasMany(ResultSubmission::class)->where('is_current', true);
    }

    public function currentResultFor(int $electionId): ?ResultSubmission
    {
        return $this->relationLoaded('currentResults')
            ? $this->currentResults->firstWhere('election_id', $electionId)
            : $this->currentResults()->where('election_id', $electionId)->first();
    }

    public function agent(): HasOne
    {
        return $this->hasOne(User::class)->where('role', 'agent');
    }
}
