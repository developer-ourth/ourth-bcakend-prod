<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MarketingClick extends Model
{
    protected $fillable = ['token', 'contact_id', 'message_id', 'campaign_id', 'source', 'url', 'clicks', 'first_clicked_at', 'last_clicked_at'];

    protected function casts(): array
    {
        return ['first_clicked_at' => 'datetime', 'last_clicked_at' => 'datetime'];
    }
}
