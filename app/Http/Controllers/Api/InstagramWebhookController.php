<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\VerifiesMetaWebhook;
use App\Http\Controllers\Controller;
use App\Services\Marketing\InstagramInbound;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Instagram DMs and comments (Meta webhook object "instagram"), signed with the
 * app secret by the meta.signature middleware.
 */
class InstagramWebhookController extends Controller
{
    use VerifiesMetaWebhook;

    public function handleWebhook(Request $request, InstagramInbound $inbound)
    {
        try {
            if ($request->input('object') === 'instagram') {
                $inbound->process($request->all());
            }
        } catch (\Throwable $e) {
            // Always 200: Meta disables webhooks that keep failing
            Log::error('Instagram webhook error: ' . $e->getMessage(), ['exception' => $e]);
        }

        return response()->json(['status' => 'success']);
    }
}
