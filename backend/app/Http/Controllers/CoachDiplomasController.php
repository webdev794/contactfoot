<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\CoachCareerEntry;
use App\Models\CoachDiploma;
use App\Models\CoachProfile;
use App\Models\User;
use App\Services\AdminCareerChecks;
use App\Services\TypedText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Coaches' diplomas and licences (My space › My career for coach accounts, decisions.md 2026-12-30): a coach adds,
 * edits and deletes their own (title, issuer, year, an optional PDF / JPG / PNG document up to CoachDiploma::MAX_KB),
 * and asks the team to check one. Documents are kept on the private disk and opened (open()) only by the coach and active
 * admins; everyone else gets 404. Under-18 coaches may add them too (private, as their career; the public Coach CV is
 * 18+ only). Errors are translation keys (diplomas.errors.*, scripts/i18n/specs/69q-coach-cv.json).
 */
class CoachDiplomasController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $user = $this->coach($request);
        $profile = $user->coachProfile()->first();
        if ($profile && $profile->diplomas()->count() >= CoachDiploma::MAX) {
            throw ValidationException::withMessages(['title' => 'diplomas.errors.too_many']);
        }
        $data = $this->validated($request, $profile);
        $profile ??= CoachProfile::create(['user_id' => $user->id, 'name' => TypedText::clean($user->name)]);

        $diploma = new CoachDiploma(['title' => $data['title'], 'issuer' => $data['issuer'], 'year' => $data['year']]);
        $diploma->coach_profile_id = $profile->id;
        if ($data['file'] !== null) {
            $diploma->forceFill($this->storeFile($data['file']));
        }
        $diploma->save();

        return back();
    }

    /** Edit (POST: a file can't come with PUT in PHP); a change makes a verified or refused diploma "declared" again. */
    public function update(Request $request, CoachDiploma $diploma): RedirectResponse
    {
        $user = $this->coach($request);
        $this->own($user, $diploma);
        $data = $this->validated($request, $diploma->coachProfile);
        $diploma->fill(['title' => $data['title'], 'issuer' => $data['issuer'], 'year' => $data['year']]);
        if ($data['file'] !== null) {
            $diploma->forceFill($this->storeFile($data['file']));
        } elseif ($request->boolean('remove_document')) {
            $diploma->forceFill(['file_path' => null, 'original_name' => null]);
        }
        $diploma->save();

        return back();
    }

    public function destroy(Request $request, CoachDiploma $diploma): RedirectResponse
    {
        $user = $this->coach($request);
        $this->own($user, $diploma);
        $diploma->delete();

        return back();
    }

    public function requestCheck(Request $request, CoachDiploma $diploma): RedirectResponse
    {
        $user = $this->coach($request);
        $this->own($user, $diploma);
        $diploma->requestCheck();

        return back();
    }

    /**
     * The document: the coach who owns it (not suspended) and active admins; everyone else 404. Streamed from the private
     * disk with the type read from its bytes (PDF and images inline), nosniff, no cache; an admin's opening is audited.
     */
    public function open(Request $request, CoachDiploma $diploma): BinaryFileResponse|RedirectResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($diploma->canBeOpenedBy($user), 404);
        $file = $diploma->storedFile();
        if ($file === null) {
            // B314: the coach goes back to My career; an admin to Career checks › Coaches searching for that coach (the
            // link opens a new tab without a referrer, so the admin's own search is unknown). Both pages show the message.
            return redirect()->to($user->isActiveAdmin() ? route('admin.career_checks', ['who' => 'coaches', 'q' => self::adminSearch($diploma)]) : route('career'))
                ->withErrors(['document' => 'diplomas.errors.missing']);
        }
        $type = (new \finfo(FILEINFO_MIME_TYPE))->file($file);
        $extension = is_string($type) ? (CoachDiploma::TYPES[strtolower($type)] ?? null) : null;
        if ($user->isActiveAdmin()) {
            AuditLog::record($user, 'coach_diploma.opened', $diploma);
        }
        $base = preg_replace('/[^A-Za-z0-9._-]+/', '_', Str::ascii(TypedText::clean($diploma->title))) ?: 'diploma';
        $name = mb_substr(trim($base, '._'), 0, 80).'-'.$diploma->id.'.'.($extension ?? 'bin');

        $response = new BinaryFileResponse($file, 200, [
            'Content-Type' => $extension ? strtolower((string) $type) : 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ], false, null, false, false);
        $response->setContentDisposition($extension ? ResponseHeaderBag::DISPOSITION_INLINE : ResponseHeaderBag::DISPOSITION_ATTACHMENT, $name, $name);

        return $response;
    }

    /** What Career checks › Coaches searches for to show the diploma's coach: the name on the cards, else the account email. */
    private static function adminSearch(CoachDiploma $diploma): string
    {
        $profile = $diploma->coachProfile;
        $name = (string) $profile?->displayName();
        $length = mb_strlen($name);
        if ($length >= AdminCareerChecks::MIN_QUERY && $length <= AdminCareerChecks::MAX_QUERY) {
            return $name;
        }

        return (string) $profile?->user?->email;
    }

    private function coach(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isCoach(), 403);
        abort_if($user->isSuspended(), 403);

        return $user;
    }

    /** Only the coach whose passport holds the diploma changes it (another coach's: 403, as coach career entries). */
    private function own(User $user, CoachDiploma $diploma): void
    {
        abort_unless($diploma->coachProfile?->user_id === $user->id, 403);
    }

    /** @return array{title: string, issuer: string, year: int, file: UploadedFile|null} */
    private function validated(Request $request, ?CoachProfile $profile): array
    {
        $min = max(CareerController::MIN_YEAR, (int) ($profile?->date_of_birth?->year ?? CareerController::MIN_YEAR));
        $max = (int) today()->year;
        $data = $request->validate([
            'title' => ['required', 'string', 'max:'.CoachDiploma::MAX_TEXT],
            'issuer' => ['required', 'string', 'max:'.CoachDiploma::MAX_TEXT],
            'year' => ['required', 'integer', 'min:'.$min, 'max:'.$max],
            'document' => ['nullable', 'file', 'max:'.CoachDiploma::MAX_KB],
            'remove_document' => ['sometimes', 'boolean'],
        ], [
            'required' => 'diplomas.errors.required',
            'string' => 'diplomas.errors.invalid',
            'boolean' => 'diplomas.errors.invalid',
            'title.max' => 'diplomas.errors.too_long',
            'issuer.max' => 'diplomas.errors.too_long',
            'year.integer' => 'diplomas.errors.year',
            'year.min' => $profile?->date_of_birth ? 'career.errors.before_birth' : 'career.errors.year_range',
            'year.max' => 'career.errors.future_year',
            'document.file' => 'diplomas.errors.document_type',
            'document.uploaded' => 'diplomas.errors.document_size',
            'document.max' => 'diplomas.errors.document_size',
        ]);
        $errors = [];
        foreach (['title', 'issuer'] as $field) {
            $text = TypedText::clean($data[$field]);
            if (! preg_match('/[\p{L}\p{N}]/u', $text)) {
                $errors[$field] = 'diplomas.errors.required';
            } elseif ($reason = CoachCareerEntry::textBlockReason($text)) {
                // A verified diploma is shown on the public Coach CV: no money request or outside contact in it.
                $errors[$field] = 'coach_career.errors.'.$reason;
            }
        }
        /** @var UploadedFile|null $file */
        $file = $request->file('document');
        if ($file !== null) {
            $type = $file->isValid() ? (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath()) : false;
            if (! is_string($type) || ! isset(CoachDiploma::TYPES[strtolower($type)])) {
                $errors['document'] = 'diplomas.errors.document_type';
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return ['title' => $data['title'], 'issuer' => $data['issuer'], 'year' => (int) $data['year'], 'file' => $file];
    }

    /** Saves the upload on the private disk under a random name; the type comes from the file's bytes. */
    private function storeFile(UploadedFile $file): array
    {
        $type = strtolower((string) (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath()));
        $name = Str::random(40).'.'.CoachDiploma::TYPES[$type];
        $path = Storage::disk('local')->putFileAs(CoachDiploma::DIR, $file, $name);
        if (! is_string($path) || $path === '') {
            throw ValidationException::withMessages(['document' => 'diplomas.errors.document_save']);
        }
        $original = TypedText::clean(TypedText::withoutDirectionControls((string) $file->getClientOriginalName()));

        return ['file_path' => $path, 'original_name' => mb_substr($original, -150) ?: null];
    }
}
