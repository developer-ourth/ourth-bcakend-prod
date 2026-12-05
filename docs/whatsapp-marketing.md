# WhatsApp & Instagram marketing

Instagram brings people in, and WhatsApp is where they're answered, followed up and sold to. Everything is managed from **Admin → WhatsApp & Instagram** on the website.

| Page | What it does |
|---|---|
| Overview | Contacts, subscribers, hot leads, unread chats, leads by source |
| Inbox | One team inbox for WhatsApp and Instagram. Reply, send products or the catalogue, assign, tag, move the stage |
| Leads | Pipeline (new → engaged → hot lead → customer), filters, CSV export |
| Campaigns | Send approved templates to an audience, now or scheduled; delivered / read / replied / orders / revenue per campaign |
| Follow-ups | Automatic template sequences for new contacts from a source (e.g. lead-form leads: day 0, day 2, day 5). Stop on reply, order or STOP |
| Links & QR | Tracked `healingourth.com/wa/<code>` links for bio, stories, influencers, packaging QR codes and the website pop-up: clicks, leads, customers. Download each as a QR code; set an optional welcome message (e.g. a coupon) |
| Automations | Order confirmed / shipped / delivered, abandoned cart and reorder reminders, each sent as an approved template |
| Auto-replies | Keyword rules for WhatsApp, Instagram DMs and Instagram comments |
| Settings | WhatsApp / Instagram IDs and tokens, bot texts, hot-lead threshold, AI assistant, coupon, reminder timing, website pop-up, webhook URLs |

## How leads arrive

| Entry point | How it's recorded |
|---|---|
| Someone messages the WhatsApp number | Contact `whatsapp_inbound`; gets the welcome menu (Shop / Bulk order / Talk to us) |
| Click-to-WhatsApp ad (Instagram or Facebook) | Contact `whatsapp_ctwa`, with the ad headline as reference |
| Tracked link in the bio or a story | Contact `link`, with the link code (the pre-filled message ends with `(ref CODE)`) |
| Instagram lead-form ad | Contact `meta_lead_ad`, opted in by the form; the `meta_lead_ad` follow-up sequence starts |
| Instagram DM | Contact `instagram_dm`; automatic reply with a **Chat on WhatsApp** button. That link carries the contact's personal code, so the Instagram and WhatsApp conversations merge |
| Instagram comment matching a keyword rule | Contact `instagram_comment`; one private DM with the WhatsApp link, plus an optional public reply |
| QR code on the packaging, or the website pop-up | Contact `link` with that link's code; the first message gets the link's welcome text (e.g. a coupon) |
| Tick-box "Send me updates on WhatsApp" at sign-up or checkout | Contact `signup` or `checkout`, opted in |
| Any website order | Contact `website_order` for order updates; **not** opted in to marketing unless they ticked the box or messaged us |

## Consent (Meta policy)

- **Who receives campaigns and follow-ups:** only contacts who are **subscribed**, meaning they messaged us, filled a lead form, or were opted in manually, and never sent STOP.
- **STOP / UNSUBSCRIBE** unsubscribes the contact immediately. **START** subscribes them again.
- **Messaging rules:**
  - Free-form WhatsApp messages only within 24 hours of the person's last message. After that, the inbox offers approved templates only.
  - Instagram allows replies only within 24 hours of their last DM, and never broadcasts.

## Lead scoring

| Event | Points |
|---|---|
| First message | 10 |
| Reply after 12h+ silence | 3 |
| Opened the catalogue or a product | 5 |
| Clicked a tracked link (first click) | 2 |
| Asked the AI assistant about a product | 5 |
| "Talk to us" | 10 |
| Bulk/B2B enquiry (also tagged `b2b` and flagged for a person) | 20 |
| Paid order (becomes **Customer**; follow-ups stop) | 50 |

- **Engaged:** 10 points or more.
- **Hot lead:** at or above the threshold in Settings (default 40). The sales inbox gets an email (`MARKETING_LEADS_EMAIL`, otherwise `ADMIN_NOTIFICATION_EMAIL`).

## Automated messages

Set up in **Automations**. Each one needs an approved template. Pick it, then map the template's `{{1}}`, `{{2}}`… to placeholders such as `{first_name}`, `{order_number}`, `{product_name}`, `{coupon}`, `{cart_url}`.

| Automation | When | Who gets it |
|---|---|---|
| Order confirmed | Order status becomes *confirmed* | Every customer with a phone number (utility template, no opt-in needed) |
| Order shipped | Status becomes *dispatched* | Same as above |
| Order delivered | Status becomes *delivered* | Same as above |
| Abandoned cart | Cart untouched for 60 min (Settings), checked every 15 min, within the last day | **Subscribed contacts only**; 10am–8pm India time |
| Reorder reminder | 30 days (Settings) after delivery, if they haven't ordered again | **Subscribed contacts only**; 10am–8pm India time |

- Each message is sent **once** per order or cart.
- Until an *Order confirmed* template is set, the old plain-text confirmation is still sent.
- Abandoned-cart and reorder reminders send nothing until they are switched on with a template.
- If the template has a URL button ending in `https://www.healingourth.com/r/{{1}}`, the button gets a tracked link (order page, cart, or the product to reorder).

## AI sales assistant

Claude answers WhatsApp messages that don't match a keyword rule or a menu button.

- **What it knows:** the live product catalogue (names, packs, prices, minimum order) and the business info written in Settings (delivery areas, timelines, return policy, bulk pricing).
- **Rules it follows:** it never invents prices, stock or delivery dates.
- **Handing over to a person:** for bulk quotes, complaints, or anything it isn't sure about, it marks the chat **Needs a person**. It also does this if the API fails.
- **Lead details:** it reads interest, quantity and city from the chat. Bulk enquiries are tagged `b2b` and scored.
- **When it stays quiet:**
  - for an hour after a team member replies;
  - once a contact reaches the daily limit (30 replies by default).
- **AI replies in the inbox** carry an **AI** badge.
- **Setup:**
  - set `ANTHROPIC_API_KEY` on the server;
  - then switch it on in Settings;
  - optionally set `AI_SALES_MODEL` (default `claude-opus-5-5`) and `AI_SALES_EFFORT` (default `low`).
- **Fallbacks:** requests have server-side fallbacks enabled. If the model is overloaded, Anthropic answers with a fallback model instead of failing.

## Click & revenue tracking

- **Which links are tracked:** every shop link the bot, the AI, campaigns, follow-ups and automations send becomes a personal short link, `healingourth.com/r/<token>`.
- **What a click does:**
  - counts toward the campaign (the **Clicked** column);
  - adds 2 points to the lead the first time;
  - opens the shop page with `utm_source=whatsapp` so Google Analytics attributes the visit.
- **Campaigns:** the template needs a URL button `https://www.healingourth.com/r/{{1}}`. Then enter the page to send people to in the campaign's **Link** field.
- **Overview revenue:** *Revenue from WhatsApp (30 days)* counts paid orders placed within 7 days after the customer received a WhatsApp message or clicked a tracked link.

## Go-live checklist

1. **Meta business verification**, plus the **production WhatsApp number** and a permanent system-user token.
2. **Admin → WhatsApp & Instagram → Settings:**
   - phone number ID;
   - WhatsApp Business Account ID;
   - business number for links;
   - access token.
3. **Meta App → Webhooks.** The URLs are shown in Settings.
   - **WhatsApp Business Account:** `…/api/v1/webhooks/whatsapp`, field `messages`.
   - **Instagram:** `…/api/v1/webhooks/instagram`, fields `messages`, `messaging_postbacks`, `comments`.
   - **Page:** `…/api/v1/webhooks/meta-lead-form`, field `leadgen`.
   - Server env needs `META_APP_SECRET` and `META_WEBHOOK_VERIFY_TOKEN`.
4. **Templates.** Create templates in WhatsApp Manager, wait for approval, then use **Campaigns → Sync templates**.
   - Order confirmed / shipped / delivered: category **Utility**.
   - Campaigns, abandoned cart, reorder: category **Marketing**.
   - Give each a URL button `https://www.healingourth.com/r/{{1}}` (example value `abc123`) for click tracking.
   - Then set them up in **Automations**.
5. **Instagram:**
   - link the Instagram professional account to the Facebook Page;
   - in Settings, add the Instagram account ID, Page ID and a Page access token;
   - in **App Review**, request `instagram_manage_messages` and `instagram_manage_comments` (Advanced Access, about 1–3 weeks);
   - in the Instagram app, turn on *Settings → Messages → Connected tools → Allow access to messages*.
6. **Server:**
   - the queue worker must be running;
   - the scheduler runs `marketing:tick` every minute (campaign schedule and follow-ups), `carts:send-abandoned-reminders` every 15 minutes and `marketing:automations` hourly (reorder reminders);
   - for the AI assistant, set `ANTHROPIC_API_KEY`.
7. **Packaging & website:**
   - create a link with channel *Packaging*, add a welcome text with a coupon, and download the QR for the box print;
   - create one with channel *Website pop-up* and select it in Settings → Website pop-up.

## Technical notes

- **Code:**
  - services: `app/Services/Marketing/*`;
  - admin API: `app/Http/Controllers/Api/Admin/Marketing/*` (`/api/v1/admin/marketing/*`, roles admin and marketing);
  - jobs: `app/Jobs/Marketing/*`.
- **Webhooks:**
  - processing is idempotent (dedupe on the WhatsApp/Instagram message id), so Meta's retries are safe;
  - delivery statuses never move backwards.
- **Campaigns:**
  - one queued message per recipient, sent at ~20 per second;
  - Meta rate-limit errors are retried, and the message isn't marked failed.
- **Automations:**
  - `AutomatedMessages` sends them;
  - `marketing_automation_runs` (unique per event + order/cart) ensures nothing is sent twice.
- **Tests:** `tests/Feature/Marketing/WhatsAppMarketingTest.php`, `tests/Feature/Marketing/GrowthAutomationTest.php`.
