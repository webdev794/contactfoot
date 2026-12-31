<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Club;
use App\Models\ClubDocument;
use App\Models\User;
use App\Services\Codes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * A club's verification documents (decisions.md 2026-12-29).
 * - open: GET /club-documents/{id}, by the document's id only (the file's place comes from the database row, never
 *   from the request), for active admins (Administration › Verifications) and the club's own staff while not suspended
 *   (My posted offers); everyone else 404. The file is streamed from the private disk: PDF and images inline with the
 *   type read from the file's bytes, anything else as a download, a cleaned name, X-Content-Type-Options: nosniff.
 *   A file missing on disk sends the member back to their page with a message (never a 500). Each opening: audit_log
 *   club_document.opened. Own limiter (club-documents).
 * - decide: an active admin accepts or refuses a document (reason shown to the club's staff) or takes the decision
 *   back, through ClubDocument::decide (audit_log). The page sends the state it showed: a document decided meanwhile
 *   by another admin is not changed (admin.errors.changed).
 * - store (decisions.md 2026-12-31): a club's active staff member sends a new proof document from "My posted offers"
 *   while the club is not verified (type + a PDF / JPG / PNG file up to 5 MB, its real type read from the bytes), through
 *   ClubDocument::send (private disk, audit_log; a refused club waits again). Others 403. Own limiter (club-document-uploads).
 */
class ClubDocumentsController extends Controller
{
    /** The page's decisions => the stored decision. */
    public const DECISIONS = ['accept' => 'approved', 'refuse' => 'rejected', 'undo' => 'pending'];

    public function store(Request $request, Club $club): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(ClubDocument::canBeSentBy($user, $club), 403);
        $request->validate([
            'type' => ['required', 'string', Rule::in(Codes::list('club_document_types'))],
            'file' => ['required', 'file', 'max:'.ClubDocument::MAX_KB],
        ], [
            'type.*' => 'club_documents.errors.type',
            'file.required' => 'club_documents.errors.file',
            'file.file' => 'diplomas.errors.document_type',
            'file.uploaded' => 'diplomas.errors.document_size',
            'file.max' => 'diplomas.errors.document_size',
        ]);
        /** @var UploadedFile $file */
        $file = $request->file('file');
        ClubDocument::send($user, $club, (string) $request->input('type'), $file);

        return back();
    }

    public function open(Request $request, ClubDocument $document): BinaryFileResponse|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($document->canBeOpenedBy($user), 404);

        $file = $document->storedFile();
        if ($file === null) {
            // The row is there but not its file (never uploaded on this server, removed): back to the member's page.
            return redirect()->to($user->isActiveAdmin() ? route('admin').'#admin-club' : route('club_offers'))
                ->withErrors(['document' => 'club_documents.errors.missing']);
        }

        $type = ClubDocument::contentType($file);
        $extension = ClubDocument::INLINE_TYPES[$type] ?? null;
        [$name, $ascii] = $document->downloadName($extension);
        AuditLog::record($user, 'club_document.opened', $document, ['by' => $user->isActiveAdmin() ? 'admin' : 'club']);

        $response = new BinaryFileResponse($file, 200, [
            'Content-Type' => $extension ? $type : 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
        ], false, null, false, false);
        $response->setContentDisposition($extension ? ResponseHeaderBag::DISPOSITION_INLINE : ResponseHeaderBag::DISPOSITION_ATTACHMENT, $name, $ascii);

        return $response;
    }

    public function decide(Request $request, ClubDocument $document): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'string', Rule::in(array_keys(self::DECISIONS))],
            'state' => ['required', 'string', 'max:20'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ], [
            'decision.*' => 'admin.errors.invalid',
            'state.*' => 'admin.errors.changed',
            'reason.*' => 'admin.errors.reason',
        ]);
        $decision = self::DECISIONS[$data['decision']];

        DB::transaction(function () use ($request, $document, $data, $decision) {
            $fresh = ClubDocument::query()->lockForUpdate()->find($document->id);
            // Accept / refuse a document that is not decided yet, undo a decision: never over a decision the page did not show.
            $expected = $decision === 'pending' ? $fresh?->decision !== 'pending' : $fresh?->decision === 'pending';
            if ($fresh === null || $fresh->decision !== $data['state'] || ! $expected) {
                throw ValidationException::withMessages(['decision' => 'admin.errors.changed']);
            }
            // B277: nobody could read a document whose file is not on the server, so it can't be accepted (the page
            // offers only Refuse then; a page opened before the file went missing, or a crafted request, gets the message).
            if ($decision === 'approved' && $fresh->storedFile() === null) {
                throw ValidationException::withMessages(['decision' => 'club_documents.missing']);
            }
            $fresh->decide($request->user(), $decision, $decision === 'rejected' ? ($data['reason'] ?? '') : null);
        });

        return back();
    }
}
