<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('pii_extractions', function (Blueprint $table) {
            $table->boolean('automatic')->default(false);
            $table->boolean('page_check_required')->default(false);
        });

        Schema::table('redaction_files', function (Blueprint $table) {
            $table->index(['publication_status', 'id']);
        });

        DB::statement('CREATE INDEX document_heads_staged ON document_heads(document_id) WHERE current_id != published_id');
        Schema::table('takedown_requests', function (Blueprint $table) {
            $table->index(['status', 'document_id']);
        });

        Schema::create('pipeline_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained()->cascadeOnDelete();
            // The final exposure check outlives the original revision.
            $table->unsignedBigInteger('revision_id')->nullable();
            $table->unsignedBigInteger('extraction_id')->nullable()->index();
            $table->unsignedBigInteger('redaction_id')->nullable();
            $table->bigInteger('file_id')->nullable();
            $table->string('kind', 32);
            $table->string('configuration', 64)->nullable();
            $table->unsignedBigInteger('parse_cursor')->default(0);
            $table->string('task_key', 64)->unique();
            $table->string('status', 24)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('available_at');
            $table->string('claim', 36)->nullable();
            $table->string('error')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'available_at']);
            $table->index(['document_id', 'revision_id', 'kind']);
            $table->index(['redaction_id', 'file_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pipeline_tasks');
        DB::statement('DROP INDEX IF EXISTS document_heads_staged');
        Schema::table('takedown_requests', function (Blueprint $table) {
            $table->dropIndex(['status', 'document_id']);
        });
        Schema::table('redaction_files', function (Blueprint $table) {
            $table->dropIndex(['publication_status', 'id']);
        });
        Schema::table('pii_extractions', function (Blueprint $table) {
            $table->dropColumn(['automatic', 'page_check_required']);
        });
    }
};
