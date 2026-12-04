<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MarketingTemplate extends Model
{
    protected $fillable = ['name', 'language', 'category', 'status', 'components', 'synced_at'];

    protected function casts(): array
    {
        return ['components' => 'array', 'synced_at' => 'datetime'];
    }

    /** Number of {{n}} placeholders in the body, so the campaign form asks for exactly that many values. */
    public function bodyParamCount(): int
    {
        $body = collect($this->components ?? [])->firstWhere('type', 'BODY');

        return preg_match_all('/\{\{\s*\d+\s*\}\}/', (string) ($body['text'] ?? ''));
    }

    public function headerFormat(): ?string
    {
        return collect($this->components ?? [])->firstWhere('type', 'HEADER')['format'] ?? null;
    }
}
