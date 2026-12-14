<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->string('category', 40)->default('Other');
            $table->json('tags')->nullable();
            $table->string('financial_year', 20)->nullable();
            $table->text('notes')->nullable();
            $table->date('expiry_date')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_viewed_at')->nullable();
            $table->softDeletes();
            $table->timestamps();
            $table->index(['company_id', 'category']);
            $table->index(['company_id', 'expiry_date']);
            $table->index(['company_id', 'financial_year']);
        });

        Schema::create('company_document_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_document_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version_number');
            $table->string('original_filename');
            $table->string('extension', 10);
            $table->string('mime_type', 120);
            $table->string('stored_path');
            $table->string('storage_encoding', 20)->default('none');
            $table->unsignedBigInteger('original_size')->default(0);
            $table->unsignedBigInteger('stored_size')->default(0);
            $table->char('original_sha256', 64)->nullable()->index();
            $table->string('compression_status', 40)->default('original_kept');
            $table->text('compression_note')->nullable();
            $table->string('processing_status', 40)->default('pending');
            $table->text('processing_error')->nullable();
            $table->unsignedInteger('page_count')->default(0);
            $table->string('thumbnail_path')->nullable();
            $table->unsignedBigInteger('thumbnail_size')->default(0);
            $table->string('thumbnail_mime', 120)->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_document_id', 'version_number']);
        });

        Schema::create('company_document_pages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_document_version_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('page_number');
            $table->longText('text')->nullable();
            $table->timestamps();
            $table->unique(['company_document_version_id', 'page_number']);
        });

        // company_document_id is nullable with nullOnDelete so a
        // permanent_deleted audit row survives the document it describes.
        Schema::create('company_document_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_document_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('document_title')->nullable();
            $table->string('action', 40);
            $table->text('details')->nullable();
            $table->timestamps();
            $table->index(['company_document_id', 'created_at']);
        });

        Schema::create('company_document_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_document_id')->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('company_document_user_flags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_document_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->boolean('pinned')->default(false);
            $table->boolean('favourite')->default(false);
            $table->timestamp('last_viewed_at')->nullable();
            $table->timestamps();
            $table->unique(['company_document_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_document_user_flags');
        Schema::dropIfExists('company_document_shares');
        Schema::dropIfExists('company_document_audits');
        Schema::dropIfExists('company_document_pages');
        Schema::dropIfExists('company_document_versions');
        Schema::dropIfExists('company_documents');
    }
};
