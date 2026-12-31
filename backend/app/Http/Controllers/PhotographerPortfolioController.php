<?php

namespace App\Http\Controllers;

use App\Models\PortfolioItem;
use App\Models\User;
use App\Services\ProfilePhoto;
use App\Services\TypedText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Network › Photographers › Portfolio (decisions.md 2026-12-31 "Photographers: portfolio"): a photographer account adds
 * up to PortfolioItem::MAX_PER_PHOTOGRAPHER photos of its own work (JPEG, PNG or WebP, the profile photo's checks and
 * size limit: ProfilePhoto::reencode re-saves only the pixels as a new JPEG), confirming each one shows no player under
 * 18, and removes them; the Contactfoot team hides one (with a reason) or shows it again. Photos are served only here,
 * with PortfolioItem::canBeSeenBy checked on every request (public by PortfolioItem::publiclyVisible). Errors are
 * translation keys (photographers.portfolio.errors.*, and the profile photo's passport.photo.errors.*).
 */
class PhotographerPortfolioController extends Controller
{
    public function __construct(private ProfilePhoto $photos) {}

    public function store(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isPhotographer(), 403);
        abort_if($user->isSuspended(), 403);

        $data = $request->validate([
            // "uploaded" fails when PHP itself refused the file (bigger than upload_max_filesize).
            'photo' => ['required', 'file', 'mimetypes:'.implode(',', (array) config('photos.mimes')), 'max:'.intdiv(ProfilePhoto::maxBytes(), 1024)],
            'caption' => ['nullable', 'string', 'max:'.PortfolioItem::MAX_CAPTION],
            'no_minors' => ['accepted'],
        ], [
            ...ProfilePhoto::messages(),
            'caption.*' => 'photographers.portfolio.errors.caption',
            'no_minors.*' => 'photographers.portfolio.errors.no_minors',
        ]);
        if ($user->photographerProfile()->first() === null) {
            throw ValidationException::withMessages(['photo' => 'photographers.portfolio.errors.no_profile']);
        }

        // One upload at a time per account, so two uploads sent together never pass the limit.
        $lock = Cache::lock('portfolio-user:'.$user->id, max(30, (int) config('photos.lock_seconds', 90)));
        if (! $lock->get()) {
            throw ValidationException::withMessages(['photo' => 'passport.photo.errors.busy']);
        }
        try {
            if (PortfolioItem::where('user_id', $user->id)->count() >= PortfolioItem::MAX_PER_PHOTOGRAPHER) {
                throw ValidationException::withMessages(['photo' => 'photographers.portfolio.errors.full']);
            }
            $jpeg = $this->photos->reencode($request->file('photo'));
            $this->save($user, $jpeg, $data['caption'] ?? null);
        } finally {
            $lock->release();
        }

        return back();
    }

    /** The photographer removes one of its photos (with its files). */
    public function destroy(Request $request, PortfolioItem $item): RedirectResponse
    {
        abort_unless($item->user_id === $request->user()->id, 403);
        $item->delete();

        return back();
    }

    /** The Contactfoot team hides a photo (reason shown to the photographer). Admin routes only. */
    public function hide(Request $request, PortfolioItem $item): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:'.PortfolioItem::MIN_REASON, 'max:'.PortfolioItem::MAX_REASON],
        ], ['reason.*' => 'photographers.portfolio.errors.reason']);
        $reason = trim(preg_replace('/\s+/u', ' ', TypedText::withoutDirectionControls($data['reason'])) ?? '');
        if (mb_strlen($reason) < PortfolioItem::MIN_REASON) {
            throw ValidationException::withMessages(['reason' => 'photographers.portfolio.errors.reason']);
        }
        if ($item->hidden_at === null) {
            $item->hideByTeam($request->user(), $reason);
        }

        return back();
    }

    /** The team shows a photo it hid again. Admin routes only. */
    public function show(Request $request, PortfolioItem $item): RedirectResponse
    {
        if ($item->hidden_at !== null) {
            $item->showByTeam($request->user());
        }

        return back();
    }

    /** The photo (?size=small: the copy for the cards), for whoever may see it now; never cached by shared caches. */
    public function photo(Request $request, PortfolioItem $item): Response
    {
        abort_unless($item->canBeSeenBy($request->user()), 404);
        $size = $request->query('size');
        abort_unless($size === null || $size === ProfilePhoto::SMALL, 404);
        $disk = Storage::disk('local');
        $path = $item->file_path;
        if ($size === ProfilePhoto::SMALL && $disk->exists(ProfilePhoto::smallPath($path))) {
            $path = ProfilePhoto::smallPath($path);
        }
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, null, [
            'Content-Type' => 'image/jpeg',
            // Short: a photo the team hides stops showing within minutes, also in the browser's cache.
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    /**
     * What the page shows of these photographers' portfolios, by photographer id: public photos for everyone, every photo
     * for the Contactfoot team (hidden ones marked). Newest first.
     *
     * @param  array<int>  $userIds
     * @return array<int, list<array<string, mixed>>>
     */
    public static function forCards(array $userIds, ?User $viewer): array
    {
        if ($userIds === []) {
            return [];
        }
        $team = (bool) $viewer?->isActiveAdmin();
        $query = $team
            ? PortfolioItem::whereIn('user_id', $userIds)->whereNotNull('no_minors_confirmed_at')
            : PortfolioItem::publiclyVisible()->whereIn('user_id', $userIds);

        return $query->orderByDesc('created_at')->orderByDesc('id')->get()
            ->groupBy('user_id')
            ->map(fn (Collection $items) => $items->take(PortfolioItem::MAX_PER_PHOTOGRAPHER)
                ->map(fn (PortfolioItem $i) => [
                    ...self::itemData($i),
                    // Only the team gets hidden photos here, and why.
                    'hidden' => $team && $i->hidden_at !== null,
                    'hidden_reason' => $team ? $i->hidden_reason : null,
                ])->values()->all())
            ->all();
    }

    /** @return array<string, mixed> the photographer's own photos, with whether each one is public now */
    public static function own(User $user): array
    {
        $items = PortfolioItem::where('user_id', $user->id)->orderByDesc('created_at')->orderByDesc('id')->get();
        $public = PortfolioItem::publiclyVisible()->where('user_id', $user->id)->pluck('id')->flip();

        return [
            'items' => $items->map(fn (PortfolioItem $i) => [
                ...self::itemData($i),
                'public' => $public->has($i->id),
                'hidden' => $i->hidden_at !== null,
                'hidden_reason' => $i->hidden_reason,
            ])->values()->all(),
            'max' => PortfolioItem::MAX_PER_PHOTOGRAPHER,
            'maxCaption' => PortfolioItem::MAX_CAPTION,
            'maxMb' => max(1, (int) floor(ProfilePhoto::maxBytes() / 1048576)),
            'minSide' => ProfilePhoto::MIN_SIDE,
            'accept' => implode(',', ProfilePhoto::supportedMimes()),
        ];
    }

    /** @return array<string, mixed> */
    private static function itemData(PortfolioItem $i): array
    {
        return [
            'id' => $i->id,
            'caption' => $i->caption,
            'url' => route('photographers.portfolio.photo', ['item' => $i->id]),
            'thumb' => route('photographers.portfolio.photo', ['item' => $i->id, 'size' => ProfilePhoto::SMALL]),
        ];
    }

    /** Writes the JPEG and its small copy, then the row; a failed write leaves nothing behind. */
    private function save(User $user, string $jpeg, ?string $caption): PortfolioItem
    {
        $disk = Storage::disk('local');
        $path = PortfolioItem::FOLDER.'/'.$user->id.'/'.Str::random(40).'.jpg';
        try {
            $written = $disk->put($path, $jpeg) === true && $disk->size($path) === strlen($jpeg);
        } catch (\Throwable $e) {
            report($e);
            $written = false;
        }
        if (! $written) {
            try {
                $disk->delete($path);
            } catch (\Throwable) {
                // nothing more to clean
            }

            throw ValidationException::withMessages(['photo' => 'photographers.portfolio.errors.not_saved']);
        }
        // The small copy for the cards (decisions.md 2026-12-30 "Small profile photo copies"); without it, the card uses the large one.
        $small = ProfilePhoto::smallJpeg($jpeg);
        if ($small !== null) {
            try {
                if ($disk->put(ProfilePhoto::smallPath($path), $small) !== true || $disk->size(ProfilePhoto::smallPath($path)) !== strlen($small)) {
                    $disk->delete(ProfilePhoto::smallPath($path));
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $item = new PortfolioItem(['caption' => $caption]);
        $item->user_id = $user->id;
        $item->file_path = $path;
        $item->no_minors_confirmed_at = now();
        try {
            $item->save();
        } catch (\Throwable $e) {
            $disk->delete([$path, ProfilePhoto::smallPath($path)]); // no orphan file when the row cannot be saved

            throw $e;
        }

        return $item;
    }
}
