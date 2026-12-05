<?php

namespace App\Http\Controllers\Api\Admin\Marketing;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\MarketingAutomationRun;
use App\Models\MarketingAutoReply;
use App\Models\MarketingContact;
use App\Models\MarketingLink;
use App\Models\MarketingSequence;
use App\Services\Marketing\AutomatedMessages;
use App\Services\Marketing\MarketingSettings;
use App\Services\Marketing\SequenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Follow-up sequences, tracked Instagram links, auto-reply rules and settings. */
class AutomationController extends Controller
{
    // ── Sequences ───────────────────────────────────────────────────────

    public function sequences(): JsonResponse
    {
        $counts = DB::table('marketing_enrollments')->select('sequence_id', 'status', DB::raw('COUNT(*) as total'))
            ->groupBy('sequence_id', 'status')->get()->groupBy('sequence_id');

        return response()->json(['success' => true, 'data' => MarketingSequence::orderBy('name')->get()->map(fn ($s) => [
            'id' => $s->id,
            'name' => $s->name,
            'trigger_source' => $s->trigger_source,
            'active' => $s->active,
            'steps' => $s->steps,
            'enrollments' => collect($counts[$s->id] ?? [])->pluck('total', 'status'),
        ]), 'triggers' => SequenceService::TRIGGERS]);
    }

    public function saveSequence(Request $request, ?MarketingSequence $sequence = null): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'trigger_source' => ['required', Rule::in(SequenceService::TRIGGERS)],
            'active' => 'boolean',
            'steps' => 'required|array|min:1|max:10',
            'steps.*.delay_hours' => 'required|numeric|min:0|max:720',
            'steps.*.template_name' => 'required|string|max:512',
            'steps.*.template_language' => 'nullable|string|max:10',
            'steps.*.body_params' => 'nullable|array|max:10',
            'steps.*.header_media_url' => 'nullable|url|max:500',
            'steps.*.link_url' => 'nullable|url|max:500',
        ]);

        $data['steps'] = array_map(fn ($s) => [
            'delay_hours' => (float) $s['delay_hours'],
            'template_name' => $s['template_name'],
            'template_language' => $s['template_language'] ?? 'en',
            'body_params' => array_values($s['body_params'] ?? []),
            'header_media_url' => $s['header_media_url'] ?? null,
            'link_url' => $s['link_url'] ?? null,
        ], $data['steps']);

        $sequence = $sequence?->exists ? tap($sequence)->update($data) : MarketingSequence::create($data + ['active' => true]);

        return response()->json(['success' => true, 'data' => $sequence]);
    }

    public function deleteSequence(MarketingSequence $sequence): JsonResponse
    {
        $sequence->delete();

        return response()->json(['success' => true]);
    }

    // ── Tracked links ───────────────────────────────────────────────────

    public function links(): JsonResponse
    {
        $leads = MarketingContact::where('source', 'link')->select('source_ref', DB::raw('COUNT(*) as total'))
            ->groupBy('source_ref')->pluck('total', 'source_ref');
        $customers = MarketingContact::where('source', 'link')->where('stage', 'customer')->select('source_ref', DB::raw('COUNT(*) as total'))
            ->groupBy('source_ref')->pluck('total', 'source_ref');

        return response()->json(['success' => true, 'data' => MarketingLink::orderByDesc('id')->get()->map(fn (MarketingLink $l) => $this->linkRow($l) + [
            'leads' => (int) ($leads[$l->code] ?? 0),
            'customers' => (int) ($customers[$l->code] ?? 0),
        ]), 'channels' => MarketingLink::CHANNELS]);
    }

    public function saveLink(Request $request, ?MarketingLink $link = null): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'channel' => ['required', Rule::in(MarketingLink::CHANNELS)],
            'code' => ['nullable', 'regex:/^[A-Za-z0-9]{3,16}$/', Rule::unique('marketing_links', 'code')->ignore($link?->id)],
            'prefill_text' => 'nullable|string|max:400',
            'welcome_text' => 'nullable|string|max:1000',
            'active' => 'boolean',
        ]);

        $code = strtoupper($data['code'] ?? '') ?: ($link?->code ?? $this->newCode($data['name']));
        $prefill = trim($data['prefill_text'] ?? '') ?: 'Hi OURTH! I saw your Instagram and want to know more 🌿';
        // The code at the end tells us which link they came from
        $prefill = preg_replace('/\s*\(ref [A-Za-z0-9]+\)\s*$/', '', $prefill) . " (ref {$code})";

        $values = [
            'name' => $data['name'], 'channel' => $data['channel'], 'code' => $code, 'prefill_text' => $prefill,
            'welcome_text' => trim($data['welcome_text'] ?? '') ?: null, 'active' => $data['active'] ?? true,
        ];
        $link = $link?->exists ? tap($link)->update($values) : MarketingLink::create($values);

        return response()->json(['success' => true, 'data' => $this->linkRow($link)]);
    }

    public function deleteLink(MarketingLink $link): JsonResponse
    {
        $link->delete();

        return response()->json(['success' => true]);
    }

    // ── Auto-replies ────────────────────────────────────────────────────

    public function autoReplies(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => MarketingAutoReply::orderBy('channel')->orderBy('priority')->get(),
            'channels' => MarketingAutoReply::CHANNELS, 'actions' => MarketingAutoReply::ACTIONS]);
    }

    public function saveAutoReply(Request $request, ?MarketingAutoReply $rule = null): JsonResponse
    {
        $data = $request->validate([
            'channel' => ['required', Rule::in(MarketingAutoReply::CHANNELS)],
            'keywords' => 'required|array|min:1|max:20',
            'keywords.*' => 'required|string|max:60',
            'reply_text' => 'required|string|max:1000',
            'action' => ['required', Rule::in(MarketingAutoReply::ACTIONS)],
            'public_reply' => 'nullable|string|max:300',
            'add_tag' => 'nullable|string|max:40',
            'priority' => 'nullable|integer|min:1|max:1000',
            'active' => 'boolean',
        ]);

        $data['keywords'] = array_values(array_unique(array_map(fn ($k) => Str::lower(trim($k)), $data['keywords'])));
        $rule = $rule?->exists ? tap($rule)->update($data) : MarketingAutoReply::create($data + ['priority' => 100, 'active' => true]);

        return response()->json(['success' => true, 'data' => $rule]);
    }

    public function deleteAutoReply(MarketingAutoReply $rule): JsonResponse
    {
        $rule->delete();

        return response()->json(['success' => true]);
    }

    // ── Automatic messages (order updates, abandoned cart, reorder) ────

    public function automations(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => collect(AutomatedMessages::EVENTS)->map(fn ($meta, $event) => [
            'event' => $event,
            'category' => $meta[0],
            'label' => $meta[1],
            'placeholders' => $meta[2],
            'sent_total' => MarketingAutomationRun::where('event', $event)->count(),
            'sent_7d' => MarketingAutomationRun::where('event', $event)->where('created_at', '>=', now()->subDays(7))->count(),
        ] + AutomatedMessages::config($event))->values()]);
    }

    public function saveAutomation(Request $request, string $event): JsonResponse
    {
        abort_unless(isset(AutomatedMessages::EVENTS[$event]), 404);

        $data = $request->validate([
            'enabled' => 'required|boolean',
            'template_name' => 'required_if:enabled,true|nullable|string|max:512',
            'template_language' => 'nullable|string|max:10',
            'body_params' => 'nullable|array|max:10',
            'body_params.*' => 'nullable|string|max:500',
        ]);

        AutomatedMessages::saveConfig($event, $data);

        return response()->json(['success' => true, 'data' => AutomatedMessages::config($event)]);
    }

    // ── Settings ────────────────────────────────────────────────────────

    public function settings(): JsonResponse
    {
        $api = rtrim((string) config('app.url'), '/') . '/api/v1';

        return response()->json(['success' => true, 'data' => MarketingSettings::forDashboard() + [
            'webhooks' => [
                'whatsapp' => "{$api}/webhooks/whatsapp",
                'instagram' => "{$api}/webhooks/instagram",
                'lead_ads' => "{$api}/webhooks/meta-lead-form",
            ],
            'meta_webhook_ready' => filled(config('services.meta.app_secret')) && filled(config('services.meta.verify_token')),
        ]]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $rules = array_fill_keys(array_keys(MarketingSettings::DEFAULTS), 'nullable|string|max:2000');
        $rules['whatsapp_access_token'] = 'nullable|string|max:1000';
        $rules['instagram_access_token'] = 'nullable|string|max:1000';
        $rules['marketing_ai_business_info'] = 'nullable|string|max:8000';
        $data = $request->validate($rules);

        foreach ($data as $key => $value) {
            // Empty secrets keep the saved value: the dashboard never receives them
            if (in_array($key, AppSetting::SECRET_KEYS, true) && blank($value)) {
                continue;
            }

            AppSetting::updateOrCreate(['key' => $key], ['value' => $value ?? '']);
        }

        MarketingSettings::flush();

        return $this->settings();
    }

    private function linkRow(MarketingLink $l): array
    {
        return [
            'id' => $l->id,
            'code' => $l->code,
            'name' => $l->name,
            'channel' => $l->channel,
            'prefill_text' => $l->prefill_text,
            'welcome_text' => $l->welcome_text,
            'active' => $l->active,
            'clicks' => $l->clicks,
            'share_url' => rtrim(MarketingSettings::get('marketing_shop_url'), '/') . '/wa/' . strtolower($l->code),
            'whatsapp_url' => MarketingSettings::waLink($l->prefill_text),
            'created_at' => $l->created_at,
        ];
    }

    private function newCode(string $name): string
    {
        $base = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', Str::ascii($name)), 0, 6)) ?: 'LINK';

        for ($i = 0; $i < 50; $i++) {
            $code = $i === 0 ? $base : $base . random_int(10, 999);
            if (strlen($code) >= 3 && ! MarketingLink::where('code', $code)->exists()) {
                return $code;
            }
        }

        return strtoupper(Str::random(8));
    }
}
