<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * WhatsApp + Instagram marketing: contacts (with consent), the message log
     * behind the team inbox, campaigns, follow-up sequences, tracked links and
     * auto-reply rules.
     */
    public function up(): void
    {
        Schema::create('marketing_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('wa_id', 20)->nullable()->unique();          // WhatsApp number, digits with country code
            $table->string('ig_user_id', 64)->nullable()->unique();     // Instagram-scoped user id
            $table->string('ig_username', 100)->nullable();
            $table->string('name')->nullable();
            $table->string('source', 40)->nullable()->index();         // whatsapp_inbound, whatsapp_ctwa, meta_lead_ad, link, instagram_dm, instagram_comment, import
            $table->string('source_ref', 120)->nullable();             // ad id, link code, campaign name
            $table->string('stage', 20)->default('new')->index();      // new, engaged, qualified, customer, lost
            $table->integer('score')->default(0)->index();
            $table->json('tags')->nullable();
            $table->timestamp('opted_in_at')->nullable();
            $table->string('opt_in_source', 40)->nullable();
            $table->timestamp('opted_out_at')->nullable();
            $table->boolean('needs_human')->default(false)->index();
            $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_inbound_at')->nullable();          // WhatsApp 24-hour window
            $table->timestamp('last_ig_inbound_at')->nullable();       // Instagram 24-hour window
            $table->timestamp('last_message_at')->nullable()->index();
            $table->string('last_message_preview', 200)->nullable();
            $table->unsignedInteger('unread_count')->default(0);
            $table->string('ref_code', 12)->nullable()->unique();      // links an Instagram contact to WhatsApp
            $table->timestamps();
        });

        Schema::create('marketing_campaigns', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('template_name');
            $table->string('template_language', 10)->default('en');
            $table->json('body_params')->nullable();                   // e.g. ["{first_name}", "20% off"]
            $table->string('header_media_url', 500)->nullable();
            $table->json('audience')->nullable();                      // filters, see AudienceQuery
            $table->string('status', 20)->default('draft')->index();   // draft, scheduled, sending, sent, cancelled, failed
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('recipients_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('error')->nullable();
            $table->timestamps();
        });

        Schema::create('marketing_sequences', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('trigger_source', 40)->index();             // a contact source, or "any"
            $table->json('steps');                                     // [{delay_hours, template_name, template_language, body_params}]
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('marketing_enrollments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sequence_id')->constrained('marketing_sequences')->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained('marketing_contacts')->cascadeOnDelete();
            $table->unsignedInteger('step_index')->default(0);
            $table->timestamp('next_run_at')->nullable()->index();
            $table->string('status', 20)->default('active')->index();  // active, completed, stopped
            $table->string('stop_reason', 40)->nullable();             // replied, ordered, opted_out, manual
            $table->timestamps();
            $table->unique(['sequence_id', 'contact_id']);
        });

        Schema::create('marketing_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('marketing_contacts')->cascadeOnDelete();
            $table->string('channel', 12);                             // whatsapp, instagram
            $table->string('direction', 3);                            // in, out
            $table->string('type', 24);                                // text, template, image, interactive, button_reply, comment, ...
            $table->text('body')->nullable();
            $table->json('payload')->nullable();
            $table->string('external_id', 191)->nullable()->unique();  // wamid / Instagram message id
            $table->string('status', 12)->default('queued')->index();  // queued, sent, delivered, read, failed, received
            $table->text('error')->nullable();
            $table->foreignId('campaign_id')->nullable()->constrained('marketing_campaigns')->nullOnDelete();
            $table->foreignId('enrollment_id')->nullable()->constrained('marketing_enrollments')->nullOnDelete();
            $table->foreignId('sent_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();
            $table->index(['contact_id', 'id']);
            $table->index(['campaign_id', 'status']);
        });

        Schema::create('marketing_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('language', 10);
            $table->string('category', 30)->nullable();
            $table->string('status', 30)->nullable();
            $table->json('components')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
            $table->unique(['name', 'language']);
        });

        Schema::create('marketing_links', function (Blueprint $table) {
            $table->id();
            $table->string('code', 16)->unique();
            $table->string('name');
            $table->string('channel', 30)->default('instagram_bio');   // instagram_bio, instagram_story, instagram_post, influencer, other
            $table->string('prefill_text', 500);
            $table->unsignedInteger('clicks')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('marketing_auto_replies', function (Blueprint $table) {
            $table->id();
            $table->string('channel', 20);                             // whatsapp, instagram_dm, instagram_comment
            $table->json('keywords');
            $table->text('reply_text');
            $table->string('action', 20)->default('text');             // text, menu, catalog, wa_link, handoff
            $table->text('public_reply')->nullable();                  // Instagram comments: public answer under the post
            $table->string('add_tag', 40)->nullable();
            $table->unsignedInteger('priority')->default(100);
            $table->boolean('active')->default(true);
            $table->unsignedInteger('hits')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_auto_replies');
        Schema::dropIfExists('marketing_links');
        Schema::dropIfExists('marketing_templates');
        Schema::dropIfExists('marketing_messages');
        Schema::dropIfExists('marketing_enrollments');
        Schema::dropIfExists('marketing_sequences');
        Schema::dropIfExists('marketing_campaigns');
        Schema::dropIfExists('marketing_contacts');
    }
};
