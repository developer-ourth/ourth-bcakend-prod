<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MarketingLink extends Model
{
    public const CHANNELS = ['instagram_bio', 'instagram_story', 'instagram_post', 'instagram_ad', 'influencer', 'packaging', 'website_popup', 'other'];

    protected $fillable = ['code', 'name', 'channel', 'prefill_text', 'welcome_text', 'clicks', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}
