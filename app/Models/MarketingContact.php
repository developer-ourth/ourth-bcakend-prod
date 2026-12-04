<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A person reachable on WhatsApp and/or Instagram. Consent: only contacts with
 * opted_in_at set and no opted_out_at receive campaigns and sequences.
 */
class MarketingContact extends Model
{
    public const STAGES = ['new', 'engaged', 'qualified', 'customer', 'lost'];

    /** Same as the column defaults, so a freshly created contact has them in memory too. */
    protected $attributes = [
        'stage' => 'new',
        'score' => 0,
        'unread_count' => 0,
        'needs_human' => false,
    ];

    protected $fillable = [
        'user_id', 'wa_id', 'ig_user_id', 'ig_username', 'name', 'source', 'source_ref', 'stage', 'score',
        'tags', 'opted_in_at', 'opt_in_source', 'opted_out_at', 'needs_human', 'assigned_user_id',
        'last_inbound_at', 'last_ig_inbound_at', 'last_message_at', 'last_message_preview', 'unread_count', 'ref_code',
    ];

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'needs_human' => 'boolean',
            'opted_in_at' => 'datetime',
            'opted_out_at' => 'datetime',
            'last_inbound_at' => 'datetime',
            'last_ig_inbound_at' => 'datetime',
            'last_message_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(MarketingMessage::class, 'contact_id');
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(MarketingEnrollment::class, 'contact_id');
    }

    public function isSubscribed(): bool
    {
        return $this->wa_id && $this->opted_in_at && ! $this->opted_out_at;
    }

    /** Free-form WhatsApp messages are only allowed within 24h of the contact's last message. */
    public function whatsappWindowOpen(): bool
    {
        return $this->last_inbound_at && $this->last_inbound_at->gt(now()->subHours(24));
    }

    public function instagramWindowOpen(): bool
    {
        return $this->last_ig_inbound_at && $this->last_ig_inbound_at->gt(now()->subHours(24));
    }

    public function scopeSubscribed($query)
    {
        return $query->whereNotNull('wa_id')->whereNotNull('opted_in_at')->whereNull('opted_out_at');
    }

    public function displayName(): string
    {
        return $this->name ?: ($this->ig_username ? '@' . $this->ig_username : ($this->wa_id ? '+' . $this->wa_id : 'Unknown'));
    }

    public function firstName(): string
    {
        return trim(explode(' ', (string) $this->name)[0]) ?: 'there';
    }
}
