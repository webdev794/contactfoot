<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\User;
use App\Services\MessageFiles;
use App\Services\TypedText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * My space › Messages: attachments (decisions.md 2026-12-31 "Messages: attachments").
 * - store: POST messages/{conversation}/files — a participant who may write in the conversation now sends one photo or
 *   PDF with an optional caption (App\Services\MessageFiles: types from the bytes, sizes, no PDF with a player under 18,
 *   photos re-saved without hidden data). Not a participant: 404. Limiters `messages` and `message-attachments`.
 * - show: GET messages/files/{attachment}[?size=small] — the file, only for whoever may read the conversation now
 *   (MessageAttachment::canBeOpenedBy, checked on every request; everyone else 404, guests too): a photo inline as
 *   image/jpeg, a PDF always as a download (Content-Disposition: attachment, nosniff, a sandbox CSP). Openings by the
 *   Contactfoot team (Administration › Reports) of the full photo or the PDF are written to the audit log.
 */
class MessageAttachmentsController extends Controller
{
    public function __construct(private MessageFiles $files) {}

    public function store(Request $request, Conversation $conversation): RedirectResponse
    {
        /** @var User $me */
        $me = $request->user();
        // Not part of it: 404, so conversation ids are not revealed.
        abort_unless($conversation->participants()->where('user_id', $me->id)->current()->exists(), 404);
        $request->validate([
            // "uploaded" fails when PHP itself refused the file (bigger than upload_max_filesize). The type and its own size
            // limit (photo or PDF) are checked by MessageFiles from the bytes, with their own messages.
            'file' => ['required', 'file'],
            'body' => ['nullable', 'string', 'max:'.Message::MAX_LENGTH],
        ], [
            'file.required' => 'messages.errors.file_required',
            'file.file' => 'messages.errors.file_required',
            'file.uploaded' => 'messages.errors.file_too_big',
            'body.*' => 'messages.errors.body_invalid',
        ]);
        /** @var UploadedFile $file */
        $file = $request->file('file');
        $this->files->send($conversation, $me, $file, self::caption($request->input('body')));

        return to_route('messages', ['c' => $conversation->id]);
    }

    public function show(Request $request, MessageAttachment $attachment): BinaryFileResponse
    {
        /** @var User|null $viewer */
        $viewer = $request->user();
        abort_unless($attachment->canBeOpenedBy($viewer), 404);
        $size = $request->query('size');
        abort_unless($size === null || ($size === 'small' && $attachment->kind === MessageAttachment::PHOTO), 404);
        $file = $attachment->storedFile($size === 'small');
        abort_unless($file !== null, 404);

        if ($size === null && $attachment->openedAsTeam($viewer)) {
            AuditLog::record($viewer, 'message_file.opened', $attachment, ['kind' => $attachment->kind, 'conversation_id' => $attachment->message?->conversation_id]);
        }
        [$name, $ascii] = $attachment->downloadName();
        $pdf = $attachment->kind === MessageAttachment::PDF;
        $response = new BinaryFileResponse($file, 200, [
            'Content-Type' => $pdf ? 'application/pdf' : 'image/jpeg',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer',
            // Never run anything from it, even if a browser showed it in place.
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
            // Private: a file shown to someone whose access ends stops being served at the next request (a few minutes in
            // the browser's own cache for photos at most; a PDF is not kept).
            'Cache-Control' => $pdf ? 'private, no-store' : 'private, max-age='.max(0, (int) config('message_files.cache_seconds', 300)),
        ], false, null, ! $pdf, ! $pdf);
        $response->setContentDisposition($pdf ? ResponseHeaderBag::DISPOSITION_ATTACHMENT : ResponseHeaderBag::DISPOSITION_INLINE, $name, $ascii);

        return $response;
    }

    /** The caption: the message's text rules (no direction controls, spaces collapsed, line breaks kept); null when empty. */
    private static function caption(mixed $body): ?string
    {
        $text = trim(preg_replace("/[ \t]+/u", ' ', str_replace("\r\n", "\n", TypedText::withoutDirectionControls(is_string($body) ? $body : null))) ?? '');

        return $text === '' ? null : $text;
    }
}
