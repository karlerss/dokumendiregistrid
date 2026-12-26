<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('document_contents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('document_id')->constrained()->cascadeOnDelete();
            $t->foreignId('revision_id')->constrained('document_revisions')->cascadeOnDelete();
            $t->string('fingerprint', 64)->unique();
            $t->json('surfaces');
            $t->json('sources');
            $t->json('coverage');
            $t->json('parse_ids');
            $t->boolean('complete');
            $t->timestamps();
        });
        Schema::create('pii_detector_runs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('document_id')->constrained()->cascadeOnDelete();
            $t->foreignId('content_id')->constrained('document_contents')->cascadeOnDelete();
            $t->string('detector');
            $t->string('configuration', 64);
            $t->string('status');
            $t->json('results')->nullable();
            $t->boolean('truncated')->default(false);
            $t->timestamps();
            $t->index(['content_id', 'detector', 'configuration']);
        });
        Schema::create('pii_findings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('document_id')->constrained()->cascadeOnDelete();
            $t->foreignId('detector_run_id')->constrained('pii_detector_runs')->cascadeOnDelete();
            $t->string('detector');
            $t->unsignedInteger('chunk')->nullable();
            $t->string('source')->nullable();
            $t->bigInteger('file_id')->nullable(); // snapshot ID, even after replacement
            $t->unsignedInteger('page')->nullable();
            $t->unsignedInteger('offset')->nullable();
            $t->unsignedInteger('length')->nullable();
            $t->text('evidence');
            $t->string('confidence')->nullable();
            $t->index('detector_run_id');
        });
        Schema::create('pii_model_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('document_id')->constrained()->cascadeOnDelete();
            $t->foreignId('detector_run_id')->constrained('pii_detector_runs')->cascadeOnDelete();
            $t->string('requested_by');
            $t->unsignedInteger('chunk');
            $t->string('input_hash', 64);
            $t->unsignedInteger('input_chars');
            $t->json('ranges');
            $t->string('status');
            $t->string('model');
            $t->unsignedInteger('input_tokens')->default(0);
            $t->unsignedInteger('output_tokens')->default(0);
            $t->json('response')->nullable();
            $t->string('error')->nullable();
            $t->timestamps();
            $t->index(['detector_run_id', 'chunk']);
            $t->index(['requested_by', 'created_at']);
            $t->index('document_id');
        });
        Schema::create('pii_overrides', function (Blueprint $t) {
            $t->id();
            $t->foreignId('document_id')->constrained()->cascadeOnDelete();
            $t->foreignId('subject_id')->constrained('pii_subjects')->cascadeOnDelete();
            $t->string('evidence_hash', 64);
            $t->string('context')->nullable();
            $t->string('actor')->nullable();
            $t->text('note')->nullable();
            $t->timestamp('created_at');
            $t->index(['document_id', 'evidence_hash']);
            $t->index(['subject_id', 'id']);
        });
        // Keep the minute scheduler's lookups bounded to flagged documents,
        // new parser results and subjects of the selected extraction.
        DB::statement('CREATE INDEX document_remote_personal_restrictions ON document_remote_states(document_id) WHERE personal_data_restriction = 1');
        Schema::table('file_parse_results', fn(Blueprint $t) => $t->index(['revision_id', 'id']));
        Schema::table('pii_extractions', function (Blueprint $t) {
            $t->unsignedBigInteger('content_id')->nullable()->index();
            $t->json('detector_ids')->nullable();
            $t->boolean('full_run')->default(true);
            $t->string('configuration', 64)->nullable();
            $t->unsignedBigInteger('parse_cursor')->default(0);
            $t->json('review_reasons')->nullable();
            $t->timestamp('superseded_at')->nullable();
        });
        Schema::table('pii_subjects', function (Blueprint $t) {
            $t->json('provenance')->nullable();
            $t->index(['extraction_id', 'overridden_at']);
        });
        Schema::table('pii_assessments', function (Blueprint $t) {
            $t->string('evidence_hash', 64)->nullable();
            $t->unsignedBigInteger('last_override_id')->nullable();
            $t->index(['extraction_id', 'rules_version', 'id']);
        });
    }

    public function down(): void
    {
        DB::statement('DROP INDEX document_remote_personal_restrictions');
        Schema::table('pii_subjects', fn(Blueprint $t) => $t->dropIndex(['extraction_id', 'overridden_at']));
        Schema::table('pii_assessments', fn(Blueprint $t) => $t->dropIndex(['extraction_id', 'rules_version', 'id']));
        Schema::table('pii_subjects', fn(Blueprint $t) => $t->dropColumn('provenance'));
        Schema::table('pii_assessments', fn(Blueprint $t) => $t->dropColumn(['evidence_hash', 'last_override_id']));
        Schema::table('file_parse_results', fn(Blueprint $t) => $t->dropIndex(['revision_id', 'id']));
        Schema::table('pii_extractions', fn(Blueprint $t) => $t->dropIndex(['content_id']));
        Schema::table('pii_extractions', fn(Blueprint $t) => $t->dropColumn(['content_id', 'detector_ids', 'full_run', 'configuration', 'parse_cursor', 'review_reasons', 'superseded_at']));
        foreach (['pii_overrides', 'pii_model_requests', 'pii_findings', 'pii_detector_runs', 'document_contents'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
