<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const LINKED = ['pii_extractions', 'pii_assessments', 'pii_redactions', 'review_items'];

    public function up(): void
    {
        Schema::create('document_revisions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('document_id')->constrained()->cascadeOnDelete();
            $t->string('fingerprint', 64);
            $t->json('metadata');
            $t->json('files');
            $t->boolean('needs_review')->default(false);
            $t->boolean('staged')->default(false);
            $t->timestamps();
            $t->index(['document_id', 'id']);
        });
        Schema::create('document_heads', function (Blueprint $t) {
            $t->foreignId('document_id')->primary()->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('current_id');
            $t->unsignedBigInteger('published_id');
            $t->string('public_hash', 64);
            $t->string('transition')->nullable();
        });
        foreach (self::LINKED as $table) {
            Schema::table($table, fn(Blueprint $t) => $t->unsignedBigInteger('revision_id')->nullable()->index());
        }
        Schema::table('pii_redactions', function (Blueprint $t) {
            $t->unsignedBigInteger('decision_id')->nullable()->unique();
            $t->string('revert_requested_by')->nullable();
            $t->timestamp('revert_requested_at')->nullable();
        });
        Schema::create('document_decisions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('document_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('revision_id')->index();
            $t->unsignedBigInteger('review_item_id')->nullable();
            $t->string('decision');
            $t->string('actor');
            $t->string('authority');
            $t->text('reason');
            $t->string('plan_hash', 64)->nullable();
            $t->string('outcome');
            $t->timestamp('superseded_at')->nullable();
            $t->timestamps();
        });
        Schema::create('publication_operations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('document_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('redaction_id')->nullable();
            $t->string('operation');
            $t->string('operation_key', 64)->unique();
            $t->text('location');
            $t->string('status');
            $t->unsignedInteger('attempts')->default(0);
            $t->string('error')->nullable();
            $t->timestamps();
            $t->index(['document_id', 'status']);
        });
        Schema::create('pipeline_runs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('document_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('revision_id')->index();
            $t->string('actor');
            $t->json('inputs');
            $t->string('status');
            $t->timestamps();
        });
        Schema::create('pipeline_steps', function (Blueprint $t) {
            $t->id();
            $t->foreignId('run_id')->constrained('pipeline_runs')->cascadeOnDelete();
            $t->string('stage');
            $t->string('input_key', 64)->index();
            $t->string('status');
            $t->json('inputs');
            $t->json('outputs')->nullable();
            $t->unsignedBigInteger('duration_ms')->nullable();
            $t->unsignedBigInteger('tokens')->default(0);
            $t->string('error')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['pipeline_steps', 'pipeline_runs', 'publication_operations', 'document_decisions', 'document_heads', 'document_revisions'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::table('pii_redactions', fn(Blueprint $t) => $t->dropUnique(['decision_id']));
        Schema::table('pii_redactions', fn(Blueprint $t) => $t->dropColumn(['decision_id','revert_requested_by','revert_requested_at']));
        foreach (self::LINKED as $table) {
            Schema::table($table, fn(Blueprint $t) => $t->dropIndex(['revision_id']));
            Schema::table($table, fn(Blueprint $t) => $t->dropColumn('revision_id'));
        }
    }
};
