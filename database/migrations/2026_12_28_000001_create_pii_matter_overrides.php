<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('pii_matter_overrides', function (Blueprint $t) {
            $t->id();
            $t->foreignId('document_id')->constrained()->cascadeOnDelete();
            $t->foreignId('revision_id')->constrained('document_revisions')->cascadeOnDelete();
            $t->foreignId('content_id')->constrained('document_contents')->cascadeOnDelete();
            $t->foreignId('extraction_id')->constrained('pii_extractions')->cascadeOnDelete();
            $t->string('old_matter', 40)->nullable();
            $t->string('matter', 40)->nullable();
            $t->string('actor', 64);
            $t->text('note');
            $t->timestamp('created_at');
            $t->index(['content_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pii_matter_overrides');
    }
};
