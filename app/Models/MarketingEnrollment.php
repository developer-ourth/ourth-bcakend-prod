<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MarketingEnrollment extends Model
{
    protected $fillable = ['sequence_id', 'contact_id', 'step_index', 'next_run_at', 'status', 'stop_reason'];

    protected function casts(): array
    {
        return ['next_run_at' => 'datetime'];
    }

    public function sequence(): BelongsTo
    {
        return $this->belongsTo(MarketingSequence::class, 'sequence_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(MarketingContact::class, 'contact_id');
    }
}
