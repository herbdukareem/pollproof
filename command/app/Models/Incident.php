<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Incident extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['media_paths' => 'array', 'updates' => 'array', 'occurred_at' => 'datetime', 'responded_at' => 'datetime',
            'escalated_at' => 'datetime', 'manager_responded_at' => 'datetime', 'stood_down_at' => 'datetime'];
    }

    public function pollingUnit(): BelongsTo
    {
        return $this->belongsTo(PollingUnit::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Videos the reporter recorded of it, once they have arrived in full. */
    public function videos(): HasMany
    {
        return $this->hasMany(VideoClip::class)->whereNotNull('completed_at')->orderBy('captured_at');
    }

    /** The LGA's incident manager told when it was escalated. */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    /** The in-app notice they were sent: read_at says whether it reached them. */
    public function managerNotice(): BelongsTo
    {
        return $this->belongsTo(Notice::class, 'manager_notice_id');
    }

    public function escalator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'escalated_by');
    }
}
