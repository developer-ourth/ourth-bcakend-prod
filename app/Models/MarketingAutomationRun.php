<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MarketingAutomationRun extends Model
{
    protected $fillable = ['event', 'subject_key', 'contact_id', 'message_id'];
}
