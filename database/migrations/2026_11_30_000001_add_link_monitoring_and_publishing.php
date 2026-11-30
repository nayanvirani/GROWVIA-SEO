<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backlinks', function (Blueprint $table) {
            $table->timestamp('missing_since')->nullable()->after('last_seen_at');
            $table->timestamp('last_checked_at')->nullable()->after('missing_since');
        });

        // Immutable history: rows are only ever inserted.
        Schema::create('backlink_checks', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('website_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('backlink_id')->constrained()->cascadeOnDelete();
            $table->string('result', 16); // found | missing | inaccessible | blocked | unknown
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('final_url', 2048)->nullable();
            $table->string('anchor_text')->nullable();
            $table->string('rel_attributes')->nullable();
            $table->string('note', 300)->nullable();
            $table->timestamps();
            $table->index(['backlink_id', 'created_at']);
        });

        Schema::create('domain_suppressions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('website_id')->constrained()->cascadeOnDelete();
            $table->string('domain');
            $table->string('reason', 200)->nullable();
            $table->timestamps();
            $table->unique(['website_id', 'domain']);
        });

        Schema::table('outreach_drafts', function (Blueprint $table) {
            $table->boolean('is_follow_up')->default(false)->after('status');
        });

        Schema::create('submissions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('website_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('content_draft_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 24);
            $table->string('status', 16)->default('queued'); // queued | sending | draft | failed | needs_action
            $table->string('external_id', 64)->nullable();
            $table->string('external_url', 2048)->nullable();
            $table->string('error', 400)->nullable();
            $table->timestamps();
            // Idempotency: one post per article and platform.
            $table->unique(['content_draft_id', 'platform']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('submissions');
        Schema::table('outreach_drafts', fn (Blueprint $t) => $t->dropColumn('is_follow_up'));
        Schema::dropIfExists('domain_suppressions');
        Schema::dropIfExists('backlink_checks');
        Schema::table('backlinks', fn (Blueprint $t) => $t->dropColumn(['missing_since', 'last_checked_at']));
    }
};
