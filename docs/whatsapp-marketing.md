# WhatsApp & Instagram marketing

Instagram brings people in, and WhatsApp is where they're answered, followed up and sold to. Everything is managed from **Admin → WhatsApp & Instagram** on the website.

| Page | What it does |
|---|---|
| Overview | Contacts, subscribers, hot leads, unread chats, leads by source |
| Inbox | One team inbox for WhatsApp and Instagram. Reply, send products or the catalogue, assign, tag, move the stage |
| Leads | Pipeline (new → engaged → hot lead → customer), filters, CSV export |
| Campaigns | Send approved templates to an audience, now or scheduled; delivered / read / replied / orders / revenue per campaign |
| Follow-ups | Automatic template sequences for new contacts from a source (e.g. lead-form leads: day 0, day 2, day 5). Stop on reply, order or STOP |
| Instagram Links | Tracked `healingourth.com/wa/<code>` links for bio, stories, influencers: clicks, leads, customers |
| Auto-replies | Keyword rules for WhatsApp, Instagram DMs and Instagram comments |
| Settings | WhatsApp / Instagram IDs and tokens, bot texts, hot-lead threshold, webhook URLs |

## How leads arrive

| Entry point | How it's recorded |
|---|---|
| Someone messages the WhatsApp number | Contact `whatsapp_inbound`; gets the welcome menu (Shop / Bulk order / Talk to us) |
| Click-to-WhatsApp ad (Instagram or Facebook) | Contact `whatsapp_ctwa`, with the ad headline as reference |
| Tracked link in the bio or a story | Contact `link`, with the link code (the pre-filled message ends with `(ref CODE)`) |
| Instagram lead-form ad | Contact `meta_lead_ad`, opted in by the form; the `meta_lead_ad` follow-up sequence starts |
| Instagram DM | Contact `instagram_dm`; automatic reply with a **Chat on WhatsApp** button. That link carries the contact's personal code, so the Instagram and WhatsApp conversations merge |
| Instagram comment matching a keyword rule | Contact `instagram_comment`; one private DM with the WhatsApp link, plus an optional public reply |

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
| "Talk to us" | 10 |
| Bulk/B2B enquiry (also tagged `b2b` and flagged for a person) | 20 |
| Paid order (becomes **Customer**; follow-ups stop) | 50 |

- **Engaged:** 10 points or more.
- **Hot lead:** at or above the threshold in Settings (default 40). The sales inbox gets an email (`MARKETING_LEADS_EMAIL`, otherwise `ADMIN_NOTIFICATION_EMAIL`).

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
4. **Templates.** Create marketing templates in WhatsApp Manager, wait for approval, then use **Campaigns → Sync templates**.
5. **Instagram:**
   - link the Instagram professional account to the Facebook Page;
   - in Settings, add the Instagram account ID, Page ID and a Page access token;
   - in **App Review**, request `instagram_manage_messages` and `instagram_manage_comments` (Advanced Access, about 1–3 weeks);
   - in the Instagram app, turn on *Settings → Messages → Connected tools → Allow access to messages*.
6. **Server:**
   - the queue worker must be running;
   - the scheduler runs `marketing:tick` every minute (campaign schedule and follow-ups).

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
- **Tests:** `tests/Feature/Marketing/WhatsAppMarketingTest.php`.
