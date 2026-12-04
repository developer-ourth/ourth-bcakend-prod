<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class MarketingAutoReply extends Model
{
    public const CHANNELS = ['whatsapp', 'instagram_dm', 'instagram_comment'];

    public const ACTIONS = ['text', 'menu', 'catalog', 'wa_link', 'handoff'];

    protected $fillable = ['channel', 'keywords', 'reply_text', 'action', 'public_reply', 'add_tag', 'priority', 'active', 'hits'];

    protected function casts(): array
    {
        return ['keywords' => 'array', 'active' => 'boolean'];
    }

    /** First active rule on this channel whose keyword appears as a whole word in the text. */
    public static function match(string $channel, ?string $text): ?self
    {
        $text = Str::lower(trim((string) $text));

        if ($text === '') {
            return null;
        }

        return static::where('channel', $channel)->where('active', true)->orderBy('priority')->orderBy('id')->get()
            ->first(function (self $rule) use ($text) {
                foreach ($rule->keywords ?? [] as $keyword) {
                    $keyword = Str::lower(trim((string) $keyword));
                    if ($keyword !== '' && preg_match('/(^|\W)' . preg_quote($keyword, '/') . '($|\W)/u', $text)) {
                        return true;
                    }
                }

                return false;
            });
    }
}
