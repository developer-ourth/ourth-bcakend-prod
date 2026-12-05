<?php

namespace App\Http\Controllers\Api\Admin\Marketing;

use App\Http\Controllers\Controller;
use App\Models\MarketingCampaign;
use App\Models\MarketingTemplate;
use App\Services\Marketing\AudienceQuery;
use App\Services\Marketing\CampaignService;
use App\Services\Marketing\ClickTracker;
use App\Services\Marketing\ContactService;
use App\Services\Marketing\MarketingSettings;
use App\Services\Marketing\WhatsAppCloud;
use App\Support\PhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class CampaignController extends Controller
{
    public function index(CampaignService $service): JsonResponse
    {
        $campaigns = MarketingCampaign::orderByDesc('id')->limit(100)->get()
            ->map(fn (MarketingCampaign $c) => $this->row($c) + ['stats' => $service->stats($c)]);

        return response()->json(['success' => true, 'data' => $campaigns]);
    }

    public function show(MarketingCampaign $campaign, CampaignService $service): JsonResponse
    {
        $recipients = $campaign->messages()->with('contact:id,name,wa_id')->orderByDesc('id')->limit(100)->get()
            ->map(fn ($m) => [
                'contact_id' => $m->contact_id,
                'name' => $m->contact?->displayName(),
                'status' => $m->status,
                'error' => $m->error,
                'sent_at' => $m->sent_at,
                'read_at' => $m->read_at,
            ]);

        return response()->json(['success' => true, 'data' => $this->row($campaign) + [
            'stats' => $service->stats($campaign),
            'recipients' => $recipients,
        ]]);
    }

    public function store(Request $request, CampaignService $service): JsonResponse
    {
        $data = $this->validated($request);

        $template = MarketingTemplate::where('name', $data['template_name'])->where('language', $data['template_language'])->first();
        if ($template && count($data['body_params'] ?? []) !== $template->bodyParamCount()) {
            return response()->json(['success' => false, 'message' => "This template needs exactly {$template->bodyParamCount()} values."], 422);
        }

        $scheduled = ! empty($data['send_at']) && now()->lt($data['send_at']);

        $campaign = MarketingCampaign::create([
            'name' => $data['name'],
            'template_name' => $data['template_name'],
            'template_language' => $data['template_language'],
            'body_params' => array_values($data['body_params'] ?? []),
            'header_media_url' => $data['header_media_url'] ?? null,
            'link_url' => $data['link_url'] ?? null,
            'audience' => $data['audience'] ?? [],
            'status' => $scheduled ? 'scheduled' : 'draft',
            'scheduled_at' => $scheduled ? $data['send_at'] : null,
            'created_by' => $request->user()->id,
        ]);

        if (! $scheduled) {
            $service->launch($campaign);
        }

        return response()->json(['success' => true, 'data' => $this->row($campaign->fresh())], 201);
    }

    public function cancel(MarketingCampaign $campaign, CampaignService $service): JsonResponse
    {
        if (! in_array($campaign->status, ['scheduled', 'sending', 'draft'], true)) {
            return response()->json(['success' => false, 'message' => 'Only scheduled or sending campaigns can be cancelled.'], 422);
        }

        $service->cancel($campaign);

        return response()->json(['success' => true, 'data' => $this->row($campaign->fresh())]);
    }

    public function preview(Request $request): JsonResponse
    {
        $audience = $request->validate(['audience' => 'nullable|array'])['audience'] ?? [];
        $query = AudienceQuery::build($audience);

        return response()->json(['success' => true, 'data' => [
            'count' => (clone $query)->count(),
            'sample' => $query->orderByDesc('score')->limit(5)->get()->map->displayName(),
        ]]);
    }

    /** Send the template once to a phone number (e.g. your own) before launching. */
    public function test(Request $request, WhatsAppCloud $whatsapp, ContactService $contacts): JsonResponse
    {
        $data = $request->validate([
            'phone' => 'required|string|max:20',
            'template_name' => 'required|string|max:512',
            'template_language' => 'required|string|max:10',
            'body_params' => 'nullable|array|max:10',
            'header_media_url' => 'nullable|url|max:500',
            'link_url' => 'nullable|url|max:500',
        ]);

        $waId = PhoneNumber::toE164Digits($data['phone']);
        if (! $waId) {
            return response()->json(['success' => false, 'message' => 'Invalid phone number.'], 422);
        }

        [$contact] = $contacts->forWhatsApp($waId, null, 'manual');
        $params = array_map(fn ($p) => MarketingSettings::personalize((string) $p, $contact), $data['body_params'] ?? []);
        // A tracked URL button (/r/{{1}}) must be filled in, or WhatsApp rejects the template
        [$button] = app(ClickTracker::class)->templateButton($data['template_name'], $data['template_language'],
            $data['link_url'] ?? MarketingSettings::get('marketing_shop_url'), $contact, 'test');

        $message = $whatsapp->template($contact, $data['template_name'], $data['template_language'], $params, $data['header_media_url'] ?? null, ['sent_by_user_id' => $request->user()->id], [$button]);

        return response()->json([
            'success' => $message->status !== 'failed',
            'message' => $message->status === 'failed' ? $message->error : 'Test message sent.',
        ], $message->status === 'failed' ? 422 : 200);
    }

    public function templates(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => MarketingTemplate::orderBy('name')->get()->map(fn (MarketingTemplate $t) => [
            'name' => $t->name,
            'language' => $t->language,
            'category' => $t->category,
            'status' => $t->status,
            'body' => collect($t->components ?? [])->firstWhere('type', 'BODY')['text'] ?? '',
            'param_count' => $t->bodyParamCount(),
            // True when a URL button ends in /r/{{1}}: its clicks can be tracked per recipient
            'has_tracked_button' => collect(collect($t->components ?? [])->firstWhere('type', 'BUTTONS')['buttons'] ?? [])
                ->contains(fn ($b) => ($b['type'] ?? null) === 'URL' && str_contains((string) ($b['url'] ?? ''), '/r/{{1}}')),
            'header_format' => $t->headerFormat(),
            'synced_at' => $t->synced_at,
        ])]);
    }

    /** Pull the approved/pending templates from WhatsApp Manager. */
    public function syncTemplates(WhatsAppCloud $whatsapp): JsonResponse
    {
        $wabaId = MarketingSettings::get('whatsapp_business_account_id');
        $token = MarketingSettings::get('whatsapp_access_token');

        if (! $wabaId || ! $token) {
            return response()->json(['success' => false, 'message' => 'Add the WhatsApp Business Account ID and access token in Marketing Settings first.'], 422);
        }

        $url = $whatsapp->url("{$wabaId}/message_templates");
        $query = ['fields' => 'name,status,category,language,components', 'limit' => 100];
        $count = 0;
        $seen = [];

        for ($page = 0; $url && $page < 20; $page++) {
            $response = Http::withToken($token)->timeout(30)->get($url, $query);

            if ($response->failed()) {
                return response()->json(['success' => false, 'message' => 'Meta: ' . ($response->json('error.message') ?? $response->body())], 422);
            }

            foreach ($response->json('data') ?? [] as $t) {
                MarketingTemplate::updateOrCreate(
                    ['name' => $t['name'], 'language' => $t['language']],
                    ['category' => $t['category'] ?? null, 'status' => $t['status'] ?? null, 'components' => $t['components'] ?? [], 'synced_at' => now()],
                );
                $seen[] = $t['name'] . '|' . $t['language'];
                $count++;
            }

            $url = $response->json('paging.next');
            $query = []; // the "next" URL already carries them
        }

        // Templates deleted in WhatsApp Manager disappear here too
        MarketingTemplate::all()->reject(fn ($t) => in_array($t->name . '|' . $t->language, $seen, true))->each->delete();

        return response()->json(['success' => true, 'message' => "Synced {$count} templates."]);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => 'required|string|max:255',
            'template_name' => 'required|string|max:512',
            'template_language' => 'required|string|max:10',
            'body_params' => 'nullable|array|max:10',
            'body_params.*' => 'nullable|string|max:1000',
            'header_media_url' => 'nullable|url|max:500',
            'link_url' => 'nullable|url|max:500',
            'audience' => 'nullable|array',
            'audience.stages' => 'nullable|array',
            'audience.sources' => 'nullable|array',
            'audience.tags' => 'nullable|array',
            'audience.exclude_tags' => 'nullable|array',
            'audience.min_score' => 'nullable|integer|min:0',
            'audience.active_within_days' => 'nullable|integer|min:1|max:3650',
            'send_at' => 'nullable|date',
        ]);
    }

    private function row(MarketingCampaign $c): array
    {
        return [
            'id' => $c->id,
            'name' => $c->name,
            'template_name' => $c->template_name,
            'template_language' => $c->template_language,
            'body_params' => $c->body_params ?? [],
            'header_media_url' => $c->header_media_url,
            'link_url' => $c->link_url,
            'audience' => $c->audience ?? [],
            'status' => $c->status,
            'scheduled_at' => $c->scheduled_at,
            'started_at' => $c->started_at,
            'finished_at' => $c->finished_at,
            'recipients_count' => $c->recipients_count,
            'error' => $c->error,
            'created_at' => $c->created_at,
        ];
    }
}
