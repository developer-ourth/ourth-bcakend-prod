<?php

namespace App\Services\Marketing;

use App\Models\MarketingContact;
use Illuminate\Database\Eloquent\Builder;

/**
 * Campaign audience: always subscribed WhatsApp contacts only, narrowed by
 * optional filters:
 *   stages[], sources[], tags[] (any of), exclude_tags[], min_score, active_within_days
 */
class AudienceQuery
{
    public static function build(array $audience): Builder
    {
        $query = MarketingContact::query()->subscribed();

        if ($stages = array_filter((array) ($audience['stages'] ?? []))) {
            $query->whereIn('stage', $stages);
        }

        if ($sources = array_filter((array) ($audience['sources'] ?? []))) {
            $query->whereIn('source', $sources);
        }

        if ($tags = array_filter((array) ($audience['tags'] ?? []))) {
            $query->where(function (Builder $q) use ($tags) {
                foreach ($tags as $tag) {
                    $q->orWhereJsonContains('tags', strtolower($tag));
                }
            });
        }

        foreach (array_filter((array) ($audience['exclude_tags'] ?? [])) as $tag) {
            $query->where(fn (Builder $q) => $q->whereNull('tags')->orWhereJsonDoesntContain('tags', strtolower($tag)));
        }

        if (isset($audience['min_score']) && $audience['min_score'] !== '' && $audience['min_score'] !== null) {
            $query->where('score', '>=', (int) $audience['min_score']);
        }

        if (! empty($audience['active_within_days'])) {
            $query->where('last_message_at', '>=', now()->subDays((int) $audience['active_within_days']));
        }

        return $query;
    }
}
