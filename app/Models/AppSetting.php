<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AppSetting extends Model
{
    use HasFactory;
    
    protected $fillable = ['key', 'value'];

    /**
     * Credentials saved from the admin settings pages. Never returned by the
     * public settings endpoints; an empty value on save keeps the stored one.
     */
    public const SECRET_KEYS = [
        'whatsapp_access_token',
        'meta_capi_token',
        'google_places_api_key',
        'instagram_access_token',
    ];
}
