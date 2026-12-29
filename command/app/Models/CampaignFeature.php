<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Whether one new feature is on for a campaign. See App\Enums\Feature. */
class CampaignFeature extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }
}
