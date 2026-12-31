<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The file of a message (decisions.md 2026-12-31 "Messages: attachments"): a photo (re-saved by the server as a new JPEG
 * without hidden data, with a small preview) or a PDF (kept as sent, only ever served as a download). At most one per
 * message; written only through Conversation::send() (App\Services\MessageFiles checks and stores the upload).
 * Files live on the private disk under attachments/{conversation}/ and are served only by
 * MessageAttachmentsController::show, which checks canBeOpenedBy() on every request.
 *
 * - removeFile(): the sender erased their account: the files go, the row stays as "File deleted" (no name, no size).
 * - delete(): the message or the conversation is deleted: the files go with the row (deleted hook).
 */
class MessageAttachment extends Model
{
    public const PHOTO = 'photo';

    public const PDF = 'pdf';

    public const FOLDER = 'attachments';

    /** "Copy my data" and every other serialization: never where the files are stored. */
    protected $hidden = ['path', 'preview_path'];

    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'removed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // The files go with the row: a message or a conversation deleted (their hooks delete the rows one by one).
        static::deleted(fn (MessageAttachment $a) => $a->deleteFiles());
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    public function isRemoved(): bool
    {
        return $this->removed_at !== null || $this->path === null;
    }

    /**
     * Who may open the file now (decisions.md 2026-12-31): anyone who may read the conversation (a current participant:
     * both sides, past staff of the club as for its messages, and a parent or guardian while their link counts:
     * ConversationParticipant::scopeCurrent), never a PDF for a player under 18 (Conversation::isProtected: they receive
     * photos only); an active administrator only for a file sent before a report of the conversation (what the reporter
     * saw, Administration › Reports). Anyone else (guests too): no.
     */
    public function canBeOpenedBy(?User $viewer): bool
    {
        $message = $this->message;
        if ($viewer === null || $message === null || $this->isRemoved()) {
            return false;
        }
        $participant = ConversationParticipant::where('conversation_id', $message->conversation_id)
            ->where('user_id', $viewer->id)->current()->exists();
        if ($participant) {
            return ! ($this->kind === self::PDF && Conversation::isProtected($viewer));
        }

        return $viewer->isActiveAdmin() && $this->reportedAfterSending();
    }

    /** A report of the conversation was made when this file was already in it (Administration › Reports shows it). */
    public function reportedAfterSending(): bool
    {
        $message = $this->message;

        return $message !== null && Report::where('reportable_type', (new Conversation)->getMorphClass())
            ->where('reportable_id', $message->conversation_id)
            ->where('created_at', '>=', $message->created_at)
            ->exists();
    }

    /** Opened by a member of the Contactfoot team (not as a participant): such openings are written to the audit log. */
    public function openedAsTeam(User $viewer): bool
    {
        $message = $this->message;

        return $viewer->isActiveAdmin() && $message !== null && ! ConversationParticipant::where('conversation_id', $message->conversation_id)
            ->where('user_id', $viewer->id)->current()->exists();
    }

    /**
     * The absolute path of the file to send (?size=small: the photo's preview when there is one), or null when the stored
     * path is not a plain file under attachments/{conversation}/ (no "..", no other folder, no link) or the file is gone.
     */
    public function storedFile(bool $small = false): ?string
    {
        $path = (string) ($small && $this->kind === self::PHOTO && $this->preview_path ? $this->preview_path : $this->path);
        $conversation = (int) $this->message?->conversation_id;
        if ($conversation < 1 || ! preg_match('#^'.self::FOLDER.'/'.$conversation.'/[A-Za-z0-9][A-Za-z0-9._-]{0,150}$#D', $path) || str_contains($path, '..')) {
            return null;
        }
        $disk = Storage::disk('local');
        $full = $disk->path($path);
        $dir = realpath($disk->path(self::FOLDER.'/'.$conversation));
        if ($dir === false || is_link($full) || ! is_file($full)) {
            return null;
        }
        $real = realpath($full);

        return $real !== false && dirname($real) === $dir ? $real : null;
    }

    /**
     * The name the browser saves a PDF under: the name it was sent with (cleaned: no folder, quotes, control, invisible
     * or direction characters), always ending in ".pdf", at most 100 characters; else "file-<id>.pdf". Photos:
     * "photo-<id>.jpg". Second value: the ASCII fallback (filename=).
     *
     * @return array{0: string, 1: string}
     */
    public function downloadName(): array
    {
        $fallback = $this->kind === self::PDF ? 'file-'.$this->id.'.pdf' : 'photo-'.$this->id.'.jpg';
        if ($this->kind !== self::PDF) {
            return [$fallback, $fallback];
        }
        $name = preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}"\\\\\/:*?<>|%]+/u', '_', (string) $this->name) ?? '';
        $name = trim(preg_replace('/\.{2,}/', '.', $name) ?? '', ' ._');
        $base = preg_replace('/\.pdf$/i', '', $name) ?? '';
        $base = $base === '' ? 'file-'.$this->id : mb_substr($base, 0, 96);
        $ascii = trim(preg_replace('/[^A-Za-z0-9._-]+/', '_', Str::ascii($base)) ?? '', '._');
        if ($ascii === '' || ! preg_match('/[A-Za-z0-9]/', $ascii)) {
            $ascii = 'file-'.$this->id;
        }

        return [$base.'.pdf', $ascii.'.pdf'];
    }

    /** The sender erased their account: the files go, the row stays as "File deleted" (no name, size or place). */
    public function removeFile(): void
    {
        $this->deleteFiles();
        $this->forceFill([
            'name' => null, 'size' => null, 'path' => null, 'preview_path' => null, 'width' => null, 'height' => null,
            'removed_at' => $this->removed_at ?? now(),
        ])->save();
    }

    private function deleteFiles(): void
    {
        $paths = array_values(array_filter([$this->path, $this->preview_path]));
        if ($paths !== []) {
            Storage::disk('local')->delete($paths);
        }
    }
}
