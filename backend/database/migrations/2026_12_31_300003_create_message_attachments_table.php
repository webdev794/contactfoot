<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Messages: attachments (decisions.md 2026-12-31 "Messages: attachments"). At most one file per message: a photo
// (JPEG, PNG or WebP, re-saved by the server as a new JPEG without hidden data, with a small preview) or a PDF (kept
// as sent, served only as a download). Files live on the PRIVATE disk under attachments/{conversation}/ with random
// names, served only through MessageAttachmentsController::show (who may read the conversation). Erasing the sender's
// account deletes the file and keeps the row as "File deleted" (path, name and size emptied, removed_at set); a
// message or conversation deleted takes its files with it (model hooks).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->unique()->constrained()->cascadeOnDelete();
            // photo | pdf
            $table->string('kind', 10);
            // The name it was sent with, cleaned (shown for PDF files, listed in "Copy my data"); null once deleted.
            $table->string('name', 150)->nullable();
            // Bytes of the stored file (the re-saved photo, or the PDF).
            $table->unsignedInteger('size')->nullable();
            $table->string('path', 200)->nullable();
            // Photos: the small copy shown first (data saver); null when it could not be made (the photo itself is used).
            $table->string('preview_path', 200)->nullable();
            // Photos: the stored copy's size in pixels, so the page keeps its place before the preview loads.
            $table->unsignedSmallInteger('width')->nullable();
            $table->unsignedSmallInteger('height')->nullable();
            // The file was deleted (the sender erased their account): the message shows "File deleted".
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_attachments');
    }
};
