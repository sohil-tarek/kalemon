<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Media assets, content types, their fields, per-course availability, proposals.
     * See docs/database.md §6.
     */
    public function up(): void
    {
        Schema::create('media_assets', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 32);                       // MediaKind: image, audio, video, transcript, xlsx
            $table->string('disk', 32)->nullable();
            $table->string('path')->nullable();
            $table->string('external_url', 500)->nullable();  // YouTube / Vimeo
            $table->string('external_provider', 32)->nullable();
            $table->string('mime_type', 100)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->string('original_name')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->index('kind');
        });

        Schema::create('content_types', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('symbol', 2)->unique();             // ف، م، ن …
            $table->boolean('is_core')->default(false);        // rule 17
            $table->string('status', 32)->default('active');   // ActiveStatus
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
        });

        Schema::create('content_type_fields', function (Blueprint $table) {
            $table->id();
            $table->foreignId('content_type_id')->constrained()->cascadeOnDelete();
            $table->string('field_key', 50);                   // key inside lesson_elements.data ("key" is reserved in MySQL)
            $table->string('name', 100);
            $table->string('data_kind', 32);                   // FieldDataKind
            $table->boolean('is_required')->default(false);    // rule 8
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['content_type_id', 'field_key']);
        });

        Schema::create('content_type_course', function (Blueprint $table) {
            $table->foreignId('content_type_id')->constrained()->cascadeOnDelete();
            $table->foreignId('course_id')->constrained()->cascadeOnDelete();

            $table->primary(['content_type_id', 'course_id']);
        });

        Schema::create('content_type_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proposed_by')->constrained('users');
            $table->string('name', 100);
            $table->text('description')->nullable();
            $table->string('status', 32)->default('pending');  // ProposalStatus
            $table->text('review_note')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users');
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('content_type_id')->nullable()->constrained(); // created on approval
            $table->timestamps();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_type_proposals');
        Schema::dropIfExists('content_type_course');
        Schema::dropIfExists('content_type_fields');
        Schema::dropIfExists('content_types');
        Schema::dropIfExists('media_assets');
    }
};
