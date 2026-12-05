<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every link we send in WhatsApp goes through /r/<token>, so clicks and the sales after them are counted
        Schema::create('marketing_clicks', function (Blueprint $table) {
            $table->id();
            $table->string('token', 16)->unique();
            $table->foreignId('contact_id')->nullable()->constrained('marketing_contacts')->cascadeOnDelete();
            $table->foreignId('message_id')->nullable()->constrained('marketing_messages')->nullOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained('marketing_campaigns')->nullOnDelete();
            $table->string('source', 40)->nullable();          // bot_product, campaign, reorder, order_update, ai, instagram, ...
            $table->text('url');
            $table->unsignedInteger('clicks')->default(0);
            $table->timestamp('first_clicked_at')->nullable()->index();
            $table->timestamp('last_clicked_at')->nullable();
            $table->timestamps();
        });

        // Automatic messages (order updates, abandoned cart, reorder): each is sent at most once per subject
        Schema::create('marketing_automation_runs', function (Blueprint $table) {
            $table->id();
            $table->string('event', 40);
            $table->string('subject_key', 80);                  // e.g. order:123, cart:45:1701234567
            $table->foreignId('contact_id')->nullable()->constrained('marketing_contacts')->nullOnDelete();
            $table->foreignId('message_id')->nullable()->constrained('marketing_messages')->nullOnDelete();
            $table->timestamps();
            $table->unique(['event', 'subject_key']);
        });

        Schema::table('marketing_links', function (Blueprint $table) {
            // Sent when someone arrives through this link (e.g. a coupon for QR-on-pack scans)
            $table->text('welcome_text')->nullable();
        });

        Schema::table('marketing_campaigns', function (Blueprint $table) {
            // Where the template's tracked button (/r/{{1}}) leads
            $table->string('link_url', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('marketing_campaigns', fn (Blueprint $table) => $table->dropColumn('link_url'));
        Schema::table('marketing_links', fn (Blueprint $table) => $table->dropColumn('welcome_text'));
        Schema::dropIfExists('marketing_automation_runs');
        Schema::dropIfExists('marketing_clicks');
    }
};
