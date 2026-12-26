<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_parse_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained()->cascadeOnDelete();
            $table->foreignId('revision_id')->constrained('document_revisions')->cascadeOnDelete();
            // The input may be a private staged file without a public files row.
            $table->bigInteger('file_id');
            $table->string('stage');
            $table->string('version');
            $table->string('input_key', 64)->index();
            $table->json('options');
            $table->string('parser');
            $table->string('status');
            $table->longText('contents')->nullable();
            $table->longText('html')->nullable();
            $table->json('pages');
            $table->json('signatures');
            $table->json('attachments');
            $table->json('diagnostics');
            $table->timestamps();
            $table->index(['revision_id', 'file_id', 'stage', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('file_parse_results');
    }
};
