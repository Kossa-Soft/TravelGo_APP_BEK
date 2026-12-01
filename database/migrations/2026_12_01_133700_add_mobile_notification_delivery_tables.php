<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->json('notification_settings')->nullable();
            $table->char('notification_country', 2)->nullable()->index();
        });

        Schema::table('integration_settings', function (Blueprint $table): void {
            $table->boolean('push_enabled')->default(false);
            $table->timestamp('push_checked_at')->nullable();
            $table->timestamp('push_accepted_at')->nullable();
            $table->string('push_error', 32)->nullable();
        });
        DB::table('integration_settings')->insert(['provider' => 'firebase']);

        Schema::create('mobile_devices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('mobile_session_id')->index()->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->char('installation_hash', 64)->nullable()->index();
            $table->text('token');
            $table->string('platform', 7);
            $table->char('language', 2);
            $table->timestamps();
        });

        Schema::create('mobile_known_devices', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('installation_hash', 64);
            $table->timestamp('seen_at')->index();
            $table->primary(['user_id', 'installation_hash']);
        });

        Schema::create('notification_campaigns', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('admin_user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('category', 20);
            $table->json('title');
            $table->json('body');
            $table->json('link')->nullable();
            $table->json('audience');
            $table->timestamp('send_at');
            $table->timestamp('completed_at')->nullable();
            $table->unsignedBigInteger('last_user_id')->default(0);
            $table->unsignedBigInteger('sent_count')->default(0);
            $table->timestamps();
            $table->index(['completed_at', 'send_at', 'id']);
        });

        Schema::table('notifications', function (Blueprint $table): void {
            $table->foreignUuid('notification_campaign_id')->nullable()->constrained()->nullOnDelete();
            $table->unique(['notification_campaign_id', 'notifiable_id'], 'notifications_campaign_recipient_unique');
            $table->index(['notifiable_type', 'notifiable_id', 'created_at', 'id'], 'notifications_recipient_timeline_index');
            $table->index(['notifiable_type', 'notifiable_id', 'read_at'], 'notifications_recipient_unread_index');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table): void {
            $table->dropUnique('notifications_campaign_recipient_unique');
            $table->dropIndex('notifications_recipient_timeline_index');
            $table->dropIndex('notifications_recipient_unread_index');
            $table->dropIndex(['created_at']);
            $table->dropConstrainedForeignId('notification_campaign_id');
        });

        Schema::dropIfExists('notification_campaigns');
        Schema::dropIfExists('mobile_known_devices');
        Schema::dropIfExists('mobile_devices');
        DB::table('integration_audit_events')->whereIn('integration_setting_id',
            DB::table('integration_settings')->where('provider', 'firebase')->select('id'))->delete();
        DB::table('integration_settings')->where('provider', 'firebase')->delete();
        Schema::table('integration_settings', function (Blueprint $table): void {
            $table->dropColumn(['push_enabled', 'push_checked_at', 'push_accepted_at', 'push_error']);
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['notification_country']);
            $table->dropColumn(['notification_settings', 'notification_country']);
        });
    }
};
