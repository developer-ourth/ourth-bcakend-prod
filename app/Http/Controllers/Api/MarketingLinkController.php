<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MarketingLink;
use App\Services\Marketing\MarketingSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

/**
 * Public tracked WhatsApp links for Instagram bios, stories and influencers.
 * The website's /wa/{code} page calls click(); /l/{code} redirects directly.
 */
class MarketingLinkController extends Controller
{
    public function click(string $code): JsonResponse
    {
        $url = $this->resolve($code);

        return $url
            ? response()->json(['success' => true, 'url' => $url])
            : response()->json(['success' => false, 'message' => 'Link not found'], 404);
    }

    public function redirect(string $code): RedirectResponse
    {
        return redirect()->away($this->resolve($code) ?? rtrim(MarketingSettings::get('marketing_shop_url'), '/'));
    }

    private function resolve(string $code): ?string
    {
        $link = MarketingLink::where('code', strtoupper($code))->where('active', true)->first();

        if (! $link) {
            return null;
        }

        $link->increment('clicks');

        return MarketingSettings::waLink($link->prefill_text);
    }
}
