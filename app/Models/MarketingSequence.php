<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MarketingSequence extends Model
{
    protected $fillable = ['name', 'trigger_source', 'steps', 'active'];

    protected function casts(): array
    {
        return ['steps' => 'array', 'active' => 'boolean'];
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(MarketingEnrollment::class, 'sequence_id');
    }
}
