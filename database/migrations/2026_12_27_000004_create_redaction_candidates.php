<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('redaction_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('redaction_id')->constrained('pii_redactions')->cascadeOnDelete();
            // The immutable revision's ID, including staged attachments.
            // A null file_id identifies the private text snapshot.
            $table->bigInteger('file_id')->nullable();
            $table->string('action');
            $table->string('status')->default('running');
            $table->string('input_hash', 64)->index();
            $table->string('original_location')->nullable();
            $table->string('candidate_location')->nullable();
            $table->string('candidate_hash', 64)->nullable();
            $table->json('text')->nullable();
            $table->json('details')->nullable();
            $table->string('publication_status')->default('private');
            $table->string('public_location')->nullable();
            $table->timestamps();
            $table->index(['redaction_id', 'file_id', 'id']);
        });

        Schema::create('redaction_verifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('redaction_file_id')->constrained('redaction_files')->cascadeOnDelete();
            $table->string('candidate_hash', 64)->nullable();
            $table->string('verifier_version');
            $table->boolean('passed');
            $table->json('checks');
            $table->string('reason')->nullable();
            $table->timestamps();
            $table->index(['redaction_file_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('redaction_verifications');
        Schema::dropIfExists('redaction_files');
    }
};
