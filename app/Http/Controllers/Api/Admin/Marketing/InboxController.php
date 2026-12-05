<?php

namespace App\Http\Controllers\Api\Admin\Marketing;

use App\Http\Controllers\Controller;
use App\Models\MarketingClick;
use App\Models\MarketingContact;
use App\Models\MarketingMessage;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Marketing\ClickTracker;
use App\Services\Marketing\ContactService;
use App\Services\Marketing\InstagramGraph;
use App\Services\Marketing\MarketingSettings;
use App\Services\Marketing\WhatsAppBot;
use App\Services\Marketing\WhatsAppCloud;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Team inbox + leads: conversations across WhatsApp and Instagram, replies,
 * and lead management (stage, tags, owner, consent).
 */
class InboxController extends Controller
{
    public function summary(WhatsAppCloud $whatsapp, InstagramGraph $instagram): JsonResponse
    {
        $hot = MarketingSettings::hotScore();

        return response()->json(['success' => true, 'data' => [
            'contacts' => MarketingContact::count(),
            'subscribed' => MarketingContact::subscribed()->count(),
            'hot' => MarketingContact::where('stage', 'qualified')->count(),
            'needs_human' => MarketingContact::where('needs_human', true)->count(),
            'unread' => (int) MarketingContact::sum('unread_count'),
            'new_today' => MarketingContact::where('created_at', '>=', now()->startOfDay())->count(),
            'messages_today_in' => MarketingMessage::where('direction', 'in')->where('created_at', '>=', now()->startOfDay())->count(),
            'messages_today_out' => MarketingMessage::where('direction', 'out')->where('created_at', '>=', now()->startOfDay())->count(),
            'by_stage' => MarketingContact::select('stage', DB::raw('COUNT(*) as total'))->groupBy('stage')->pluck('total', 'stage'),
            'by_source' => MarketingContact::select('source', DB::raw('COUNT(*) as total'))->groupBy('source')->pluck('total', 'source'),
            'hot_score' => $hot,
            'configured' => ['whatsapp' => $whatsapp->configured(), 'instagram' => $instagram->configured()],
            'clicks_30d' => MarketingClick::where('first_clicked_at', '>=', now()->subDays(30))->count(),
            'whatsapp_revenue_30d' => $this->whatsappRevenue(30),
        ]]);
    }

    public function conversations(Request $request): JsonResponse
    {
        $query = $this->filtered(MarketingContact::query()->whereNotNull('last_message_at'), $request)
            ->orderByDesc('last_message_at');

        $page = $query->with('assignee:id,name')->paginate(30);
        $page->getCollection()->transform(fn (MarketingContact $c) => $this->contactRow($c));

        return response()->json(['success' => true, 'data' => $page]);
    }

    /** Leads list: every contact, ordered by score or recency. */
    public function contacts(Request $request): JsonResponse
    {
        $query = $this->filtered(MarketingContact::query(), $request);
        $request->query('sort') === 'recent' ? $query->orderByDesc('created_at') : $query->orderByDesc('score')->orderByDesc('last_message_at');

        $page = $query->with('assignee:id,name')->paginate(50);
        $page->getCollection()->transform(fn (MarketingContact $c) => $this->contactRow($c));

        return response()->json(['success' => true, 'data' => $page]);
    }

    public function show(Request $request, MarketingContact $contact): JsonResponse
    {
        $messages = $contact->messages()
            ->with('sender:id,name', 'campaign:id,name')
            ->when($request->query('before_id'), fn ($q, $id) => $q->where('id', '<', (int) $id))
            ->orderByDesc('id')->limit(100)->get()->reverse()->values();

        if (! $request->query('before_id')) {
            $contact->forceFill(['unread_count' => 0])->save();
        }

        $orders = $contact->user_id
            ? Order::where('user_id', $contact->user_id)->where('payment_status', 'paid')->selectRaw('COUNT(*) as count, COALESCE(SUM(total_amount), 0) as total')->first()
            : null;

        return response()->json(['success' => true, 'data' => [
            'contact' => $this->contactRow($contact->load('assignee:id,name')) + [
                'ref_code' => $contact->ref_code,
                'opted_in_at' => $contact->opted_in_at,
                'opt_in_source' => $contact->opt_in_source,
                'opted_out_at' => $contact->opted_out_at,
                'user_id' => $contact->user_id,
                'orders_count' => (int) ($orders->count ?? 0),
                'orders_total' => round((float) ($orders->total ?? 0), 2),
                'sequences' => $contact->enrollments()->with('sequence:id,name')->get()->map(fn ($e) => [
                    'name' => $e->sequence?->name, 'status' => $e->status, 'step' => $e->step_index, 'stop_reason' => $e->stop_reason,
                ]),
            ],
            'messages' => $messages->map(fn (MarketingMessage $m) => [
                'id' => $m->id,
                'channel' => $m->channel,
                'direction' => $m->direction,
                'type' => $m->type,
                'body' => $m->body,
                'status' => $m->status,
                'error' => $m->error,
                'sent_by' => $m->sender?->name,
                'campaign' => $m->campaign?->name,
                'ai' => (bool) ($m->payload['ai'] ?? false),
                'automation' => $m->payload['automation'] ?? null,
                'automated' => $m->direction === 'out' && ! $m->sent_by_user_id,
                'created_at' => $m->created_at,
                'read_at' => $m->read_at,
            ]),
            'has_more' => $messages->count() === 100,
        ]]);
    }

    public function send(Request $request, MarketingContact $contact, WhatsAppCloud $whatsapp, InstagramGraph $instagram, WhatsAppBot $bot): JsonResponse
    {
        $data = $request->validate([
            'channel' => ['required', Rule::in(['whatsapp', 'instagram'])],
            'kind' => ['required', Rule::in(['text', 'template', 'product', 'catalog', 'menu'])],
            'text' => 'required_if:kind,text|nullable|string|max:4000',
            'template_name' => 'required_if:kind,template|nullable|string|max:512',
            'template_language' => 'nullable|string|max:10',
            'body_params' => 'nullable|array|max:10',
            'body_params.*' => 'nullable|string|max:1000',
            'product_id' => 'required_if:kind,product|nullable|integer|exists:products,id',
            'link_url' => 'nullable|url|max:500',
        ]);

        $log = ['sent_by_user_id' => $request->user()->id];

        if ($data['channel'] === 'instagram') {
            if ($data['kind'] !== 'text') {
                return $this->refuse('On Instagram you can send text replies only.');
            }
            if (! $contact->ig_user_id) {
                return $this->refuse('This contact has no Instagram conversation.');
            }
            if (! $contact->instagramWindowOpen()) {
                return $this->refuse('Instagram only allows replies within 24 hours of their last message. Ask them to message you on WhatsApp instead.');
            }

            $message = $instagram->text($contact, $data['text'], $log);

            return $this->sent($message);
        }

        if (! $contact->wa_id) {
            return $this->refuse('This contact has no WhatsApp number yet.');
        }

        if ($data['kind'] === 'template') {
            if ($contact->opted_out_at) {
                return $this->refuse('This contact unsubscribed (STOP). They must message you or reply START first.');
            }

            $language = $data['template_language'] ?? 'en';
            // A tracked URL button (/r/{{1}}) must be filled in, or WhatsApp rejects the template
            [$button] = app(ClickTracker::class)->templateButton($data['template_name'], $language,
                $data['link_url'] ?? MarketingSettings::get('marketing_shop_url'), $contact, 'inbox');

            $message = $whatsapp->template($contact, $data['template_name'], $language,
                array_map(fn ($p) => MarketingSettings::personalize((string) $p, $contact), $data['body_params'] ?? []), null, $log, [$button]);

            return $this->sent($message);
        }

        if (! $contact->whatsappWindowOpen()) {
            return $this->refuse('The 24-hour reply window is closed: WhatsApp only allows an approved template until they write back.');
        }

        // The bot stays quiet while a person is handling the chat
        $contact->forceFill(['needs_human' => false])->save();

        $message = match ($data['kind']) {
            'text' => $whatsapp->text($contact, $data['text'], $log),
            'product' => $this->withSender(fn () => $bot->sendProduct($contact, Product::findOrFail($data['product_id'])), $contact, $request),
            'catalog' => $this->withSender(fn () => $bot->sendCatalog($contact), $contact, $request),
            'menu' => $this->withSender(fn () => $bot->sendMenu($contact), $contact, $request),
        };

        return $this->sent($message);
    }

    public function update(Request $request, MarketingContact $contact, ContactService $contacts): JsonResponse
    {
        $data = $request->validate([
            'name' => 'sometimes|nullable|string|max:255',
            'stage' => ['sometimes', Rule::in(MarketingContact::STAGES)],
            'tags' => 'sometimes|array|max:30',
            'tags.*' => 'string|max:40',
            'needs_human' => 'sometimes|boolean',
            'assigned_user_id' => 'sometimes|nullable|integer|exists:users,id',
            'subscribed' => 'sometimes|boolean',
        ]);

        if (array_key_exists('subscribed', $data)) {
            $data['subscribed']
                ? $contacts->optIn($contact, 'manual', explicit: true)
                : $contacts->optOut($contact);
            unset($data['subscribed']);
        }

        if (isset($data['tags'])) {
            $data['tags'] = array_values(array_unique(array_map(fn ($t) => strtolower(trim($t)), array_filter($data['tags']))));
        }

        $contact->fill($data)->save();

        return response()->json(['success' => true, 'data' => $this->contactRow($contact->fresh('assignee:id,name'))]);
    }

    public function team(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => User::whereIn('role', ['admin', 'marketing'])->orderBy('name')->get(['id', 'name', 'role'])]);
    }

    public function products(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => Product::where('is_active', true)->orderByDesc('is_featured')->orderBy('name')
            ->limit(200)->get(['id', 'name', 'base_price', 'discounted_price', 'primary_image_url'])]);
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    /**
     * Paid orders in the last $days days whose buyer got a WhatsApp message from us,
     * or clicked one of our tracked links, in the 7 days before ordering.
     *
     * @return array{orders: int, revenue: float}
     */
    private function whatsappRevenue(int $days): array
    {
        $contactByUser = MarketingContact::whereNotNull('user_id')->pluck('id', 'user_id');

        $orders = Order::where('payment_status', 'paid')
            ->where('created_at', '>=', now()->subDays($days))
            ->whereIn('user_id', $contactByUser->keys())
            ->get(['id', 'user_id', 'total_amount', 'created_at']);

        $influenced = $orders->filter(function (Order $order) use ($contactByUser) {
            $contactId = $contactByUser[$order->user_id];
            $window = [$order->created_at->copy()->subDays(7), $order->created_at];

            return MarketingMessage::where('contact_id', $contactId)->where('direction', 'out')->whereNotNull('sent_at')
                ->whereBetween('sent_at', $window)->exists()
                || MarketingClick::where('contact_id', $contactId)->whereBetween('first_clicked_at', $window)->exists();
        });

        return ['orders' => $influenced->count(), 'revenue' => round((float) $influenced->sum('total_amount'), 2)];
    }

    private function filtered($query, Request $request)
    {
        return $query
            ->when($request->query('channel') === 'whatsapp', fn ($q) => $q->whereNotNull('wa_id'))
            ->when($request->query('channel') === 'instagram', fn ($q) => $q->whereNotNull('ig_user_id'))
            ->when($request->query('stage'), fn ($q, $s) => $q->where('stage', $s))
            ->when($request->query('source'), fn ($q, $s) => $q->where('source', $s))
            ->when($request->query('tag'), fn ($q, $t) => $q->whereJsonContains('tags', strtolower($t)))
            ->when($request->query('min_score'), fn ($q, $s) => $q->where('score', '>=', (int) $s))
            ->when($request->query('filter'), function ($q, $filter) use ($request) {
                match ($filter) {
                    'unread' => $q->where('unread_count', '>', 0),
                    'needs_human' => $q->where('needs_human', true),
                    'hot' => $q->where('stage', 'qualified'),
                    'mine' => $q->where('assigned_user_id', $request->user()->id),
                    'subscribed' => $q->subscribed(),
                    default => null,
                };
            })
            ->when(trim((string) $request->query('search')), function ($q, $search) {
                $digits = preg_replace('/\D/', '', $search);
                $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")
                    ->orWhere('ig_username', 'like', '%' . ltrim($search, '@') . '%')
                    ->when(strlen($digits) >= 4, fn ($w) => $w->orWhere('wa_id', 'like', "%{$digits}%")));
            });
    }

    private function contactRow(MarketingContact $c): array
    {
        return [
            'id' => $c->id,
            'name' => $c->displayName(),
            'wa_id' => $c->wa_id,
            'ig_username' => $c->ig_username,
            'has_whatsapp' => (bool) $c->wa_id,
            'has_instagram' => (bool) $c->ig_user_id,
            'source' => $c->source,
            'source_ref' => $c->source_ref,
            'stage' => $c->stage,
            'score' => $c->score,
            'tags' => $c->tags ?? [],
            'subscribed' => $c->isSubscribed(),
            'needs_human' => $c->needs_human,
            'unread_count' => $c->unread_count,
            'assigned_to' => $c->assignee ? ['id' => $c->assignee->id, 'name' => $c->assignee->name] : null,
            'last_message_at' => $c->last_message_at,
            'last_message_preview' => $c->last_message_preview,
            'whatsapp_window_open' => $c->whatsappWindowOpen(),
            'instagram_window_open' => $c->instagramWindowOpen(),
            'created_at' => $c->created_at,
        ];
    }

    /** Bot helpers send without a sender; attribute the newest outbound message to the agent. */
    private function withSender(callable $send, MarketingContact $contact, Request $request): MarketingMessage
    {
        $before = (int) MarketingMessage::where('contact_id', $contact->id)->max('id');
        $send();

        MarketingMessage::where('contact_id', $contact->id)->where('id', '>', $before)->where('direction', 'out')
            ->update(['sent_by_user_id' => $request->user()->id]);

        return MarketingMessage::where('contact_id', $contact->id)->where('direction', 'out')->latest('id')->firstOrFail();
    }

    private function sent(MarketingMessage $message): JsonResponse
    {
        return response()->json([
            'success' => $message->status !== 'failed',
            'message' => $message->status === 'failed' ? ($message->error ?: 'Sending failed') : 'Sent',
            'data' => ['id' => $message->id, 'status' => $message->status, 'error' => $message->error],
        ], $message->status === 'failed' ? 422 : 200);
    }

    private function refuse(string $reason): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $reason], 422);
    }
}
