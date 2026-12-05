<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MarketingCampaign extends Model
{
    protected $fillable = [
        'name', 'template_name', 'template_language', 'body_params', 'header_media_url', 'link_url', 'audience', 'status',
        'scheduled_at', 'started_at', 'finished_at', 'recipients_count', 'created_by', 'error',
    ];

    protected function casts(): array
    {
        return [
            'body_params' => 'array',
            'audience' => 'array',
            'scheduled_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(MarketingMessage::class, 'campaign_id');
    }
}
