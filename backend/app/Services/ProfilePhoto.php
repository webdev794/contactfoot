<?php

namespace App\Services;

use App\Models\Guardian;
use App\Models\Media;
use App\Models\User;
use App\Services\Video\VideoStorage;
use App\Services\Video\VideoUpload;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Profile photo of a player or coach (My passport; decisions.md 2026-12-29 "Profile photo"): ONE Media row of kind
 * "photo", category "portrait". The upload is decoded with GD, resized, turned upright (EXIF orientation) and saved again
 * as a new JPEG, so no EXIF / GPS / camera data and never the original file is kept or served. Files live on the private
 * disk; links are short-lived, bound to the viewer and checked against MediaPolicy::view on every request (as videos).
 * A new photo replaces the old one (its row and file are deleted) and keeps its visibility when still allowed.
 *
 * Shared hosting safety (B279–B285): a JPEG is walked marker by marker as libjpeg reads it before anything is decoded
 * (its size from that walk, at most photos.max_scans scans, no parameterless or unknown marker before the first scan,
 * one frame); the memory the decode needs is estimated and the limit raised only that far (photos.max_memory_mb at
 * most), else a clear refusal instead of a fatal error; one upload at a time per account and photos.parallel decodes at
 * a time on the site; a failed write keeps the old photo. Errors are passport.photo.errors.* keys (spec 69l).
 * Second review (B292–B295): WebP only lossy (no VP8L or ALPH chunk), a PNG's data unpacked in small steps and refused
 * when it gives more than its rows, libjpeg's coefficients counted for any multi-scan JPEG, a linear marker walk, and
 * the locks released at shutdown also after a fatal error.
 */
class ProfilePhoto
{
    /** Smallest side accepted, in pixels, also for the stored copy (link previews need 200 × 200; the texts say so). */
    public const MIN_SIDE = 200;

    public const FOLDER = 'photos';

    /** Size option of the photo links for lists (urlFor / urlsFor / url): the small copy. */
    public const SMALL = 'small';

    /** The member's profile photo (the latest, there is at most one). */
    public static function of(User|int $user): ?Media
    {
        return Media::where('user_id', $user instanceof User ? $user->id : $user)->where('kind', 'photo')
            ->whereNotNull('file_path')->latest()->latest('id')->first();
    }

    /** Upload limit in bytes: the site's own and PHP's, whichever is lower. */
    public static function maxBytes(): int
    {
        $own = max(1, (int) config('photos.max_mb', 15)) * 1048576;
        $php = VideoStorage::phpUploadLimit();

        return $php === null ? $own : min($own, $php);
    }

    /** The accepted types this server's GD can read (WebP is dropped when GD was built without it: B284). */
    public static function supportedMimes(): array
    {
        return array_values(array_filter((array) config('photos.mimes'), fn (string $mime) => self::canDecode($mime)));
    }

    private static function canDecode(string $mime): bool
    {
        $gd = ['image/jpeg' => ['imagecreatefromjpeg', 'IMG_JPG'], 'image/png' => ['imagecreatefrompng', 'IMG_PNG'], 'image/webp' => ['imagecreatefromwebp', 'IMG_WEBP']][$mime] ?? null;

        if ($mime === 'image/png' && ! function_exists('inflate_init')) {
            return false; // R2-2: the PNG data is measured with zlib before decoding
        }

        return $gd !== null && function_exists('imagetypes') && function_exists('imagejpeg') && function_exists($gd[0])
            && defined($gd[1]) && (imagetypes() & constant($gd[1])) !== 0;
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'photo.required' => 'passport.photo.errors.required',
            'photo.file' => 'passport.photo.errors.required',
            'photo.uploaded' => 'passport.photo.errors.too_big',
            'photo.mimetypes' => 'passport.photo.errors.format',
            'photo.max' => 'passport.photo.errors.too_big',
        ];
    }

    private static function fail(string $key): ValidationException
    {
        return ValidationException::withMessages(['photo' => "passport.photo.errors.$key"]);
    }

    private static function lockSeconds(): int
    {
        return max(30, (int) config('photos.lock_seconds', 90));
    }

    /**
     * Stores a new profile photo for the member, replacing the old one. One upload at a time per account (B285): a second
     * one sent meanwhile is refused with "busy" instead of leaving two photos.
     *
     * @throws ValidationException
     */
    public function store(UploadedFile $file, User $user): Media
    {
        $own = Cache::lock('profile-photo-user:'.$user->id, self::lockSeconds());
        if (! $own->get()) {
            throw self::fail('busy');
        }
        self::hold($own);
        try {
            return $this->save($this->reencode($file), $user);
        } finally {
            self::let($own);
        }
    }

    /** @var array<int, Lock> locks this request holds (account lock, decode slot) */
    private static array $held = [];

    private static bool $shutdownSet = false;

    /**
     * R2-1 / R2-2: a fatal error (memory, time limit) skips the finally blocks, so the locks would stay taken for
     * lock_seconds. PHP still runs shutdown functions after such an error: they release whatever this request holds.
     */
    private static function hold(Lock $lock): void
    {
        if (! self::$shutdownSet) {
            register_shutdown_function([self::class, 'releaseHeld']);
            self::$shutdownSet = true;
        }
        self::$held[spl_object_id($lock)] = $lock;
    }

    private static function let(Lock $lock): void
    {
        unset(self::$held[spl_object_id($lock)]);
        $lock->release();
    }

    /** Releases the locks a request still holds (called at shutdown, also after a fatal error). */
    public static function releaseHeld(): void
    {
        if (self::$held === []) {
            return;
        }
        // After "memory exhausted" the limit is still the one reached: leave a little room for the release queries.
        $limit = VideoStorage::iniBytes((string) ini_get('memory_limit'));
        if ($limit > 0) {
            @ini_set('memory_limit', (string) ((int) ceil($limit / 1048576) + 16).'M');
        }
        foreach (self::$held as $id => $lock) {
            unset(self::$held[$id]);
            try {
                $lock->release();
            } catch (\Throwable) {
                // the lock expires by itself after lock_seconds
            }
        }
    }

    /** Writes the new JPEG, then the row, then removes every older photo of the member; a failed write keeps the old one. */
    private function save(string $jpeg, User $user): Media
    {
        $latest = self::of($user);
        $visibility = $latest?->visibility ?? 'verified_clubs';
        if ($visibility === 'public' && VideoUpload::publicBlock($user) !== null) {
            $visibility = 'verified_clubs';
        }

        // B283: the private disk does not throw ('throw' => false): check the write, and never touch the old photo if it failed.
        $disk = Storage::disk('local');
        $path = self::FOLDER.'/'.$user->id.'/'.Str::random(40).'.jpg';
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

            throw self::fail('not_saved');
        }

        $media = new Media(['kind' => 'photo', 'category' => 'portrait', 'visibility' => $visibility]);
        $media->file_path = $path;
        $media->user_id = $user->id;
        try {
            $media->save();
        } catch (\Throwable $e) {
            $disk->delete($path); // no orphan file when the row cannot be saved

            throw $e;
        }
        // The small copy for lists (decisions.md 2026-12-30 "Small profile photo copies"), made from the JPEG just saved
        // (our own pixels, at most max_side); a failed write only means lists use the large one until the next request
        // makes it (smallPathFor).
        self::writeSmall($path, $jpeg);
        // One photo: every older photo row of the member goes, one by one through the model (Media::deleted removes the
        // files), also a stray one left by an upload that ran at the same time (B285).
        Media::where('user_id', $user->id)->where('kind', 'photo')->where('id', '<', $media->id)->get()->each->delete();

        return $media;
    }

    /**
     * A new JPEG made from the upload's pixels only. $minSide: the smallest side accepted, also for the stored copy
     * (profile and portfolio photos: MIN_SIDE; a photo sent in Messages: 1 px); $maxSide: the stored copy's longest side
     * (null: photos.max_side).
     *
     * @throws ValidationException
     */
    public function reencode(UploadedFile $file, int $minSide = self::MIN_SIDE, ?int $maxSide = null): string
    {
        $minSide = max(1, $minSide);
        $maxSide = max(1, $maxSide ?? (int) config('photos.max_side', 1024));
        $path = $file->getRealPath();
        $mime = $path ? (new \finfo(FILEINFO_MIME_TYPE))->file($path) : false; // real type from the content, not the name
        if (! $path || ! in_array($mime, (array) config('photos.mimes'), true)) {
            throw self::fail('format');
        }
        if (! self::canDecode($mime)) { // B284: GD missing, or built without WebP
            throw self::fail($mime === 'image/webp' && self::canDecode('image/jpeg') ? 'webp_unsupported' : 'unavailable');
        }
        $info = @getimagesize($path);
        $types = ['image/jpeg' => IMAGETYPE_JPEG, 'image/png' => IMAGETYPE_PNG, 'image/webp' => IMAGETYPE_WEBP];
        if ($info === false || ($info[2] ?? null) !== $types[$mime]) {
            throw self::fail('unreadable');
        }
        [$width, $height] = $info;
        $size = (int) filesize($path);

        $orientation = 1;
        $external = 0; // memory the decoder takes outside PHP's memory_limit (libjpeg, libwebp)
        $extra = 0;    // memory the decoder takes inside it besides the picture
        if ($mime === 'image/jpeg') {
            // B279 + B280: the size, the frame and the scans as libjpeg will read them, before decoding anything.
            $layout = self::jpegLayout((string) file_get_contents($path));
            if ($layout === null || $layout['width'] !== $width || $layout['height'] !== $height) {
                throw self::fail('unreadable');
            }
            $orientation = $layout['orientation'];
            $external = $layout['coefficients'];
        } elseif ($mime === 'image/png') {
            // libgd keeps the raw rows next to the picture while reading a PNG (16 bits a channel: twice as much).
            $header = (string) file_get_contents($path, false, null, 0, 33);
            $extra = $width * $height * 4 * (ord($header[24] ?? "\x08") === 16 ? 2 : 1);
        } else {
            // R2-1: only a plain lossy WebP ("VP8 " picture, no alpha chunk). A lossless one (VP8L, also inside ALPH) can
            // make libwebp take hundreds of MB that cannot be estimated from its size; "save it again as a JPEG".
            if (! self::webpIsLossy((string) file_get_contents($path))) {
                throw self::fail('unreadable');
            }
            $extra = 2 * $size;                // libgd reads the whole file into memory
            $external = $width * $height * 4;  // libwebp decodes to its own ARGB buffer
        }

        if ($width < $minSide || $height < $minSide) {
            throw self::fail('too_small');
        }
        if ($width * $height > (int) config('photos.max_pixels', 25_000_000)) {
            throw self::fail('too_many_pixels');
        }
        [$nw, $nh] = self::fitted($width, $height, $maxSide);
        if (min($nw, $nh) < $minSide) { // B288: the stored copy keeps both sides at $minSide px or more (200 for profiles)
            throw self::fail('too_narrow');
        }
        // R2-2: the PNG's compressed data may unpack to no more than its rows (one normal unpack at most), checked once
        // the picture's size is known to be within limits.
        if ($mime === 'image/png' && ! self::pngDataFits((string) file_get_contents($path), $width, $height)) {
            throw self::fail('unreadable');
        }

        // B281 + B282: room for the decode, the resized copy and its turned copy, or a clear refusal (never a fatal error).
        $counted = self::gdBytes($width, $height) + 2 * self::gdBytes($maxSide, $maxSide) + $extra + 8 * 1048576;
        if (! self::reserveMemory($counted, $external)) {
            throw self::fail('too_big_to_process');
        }

        $slot = self::decodeSlot();
        if ($slot === null) {
            throw self::fail('busy');
        }
        self::hold($slot);
        try {
            return self::convert($path, $mime, $width, $height, $orientation, $maxSide);
        } finally {
            self::let($slot);
        }
    }

    // ---- WebP and PNG structure (R2-1, R2-2) ------------------------------------------------------------------------

    /**
     * True for a WebP whose picture is lossy ("VP8 "), as libwebp finds it: the first chunk, or after a VP8X header and
     * optional chunks (ICC profile, EXIF, XMP). False for lossless (VP8L), an alpha channel (ALPH, coded losslessly),
     * animation, or a broken chunk list.
     */
    public static function webpIsLossy(string $b): bool
    {
        $n = strlen($b);
        if ($n < 20 || ! str_starts_with($b, 'RIFF') || substr($b, 8, 4) !== 'WEBP') {
            return false;
        }
        $p = 12;
        for ($i = 0; $i < 64 && $p + 8 <= $n; $i++) {
            $type = substr($b, $p, 4);
            $length = unpack('V', substr($b, $p + 4, 4))[1];
            if ($type === 'VP8 ') {
                return true;
            }
            if (in_array($type, ['VP8L', 'ALPH', 'ANIM', 'ANMF'], true) || ($type === 'VP8X') !== ($i === 0)) {
                return false; // VP8X only as the first chunk
            }
            $p += 8 + $length + ($length & 1); // chunks are padded to an even length
        }

        return false;
    }

    /**
     * Walks a PNG's chunks and unpacks its picture data (all IDAT chunks, one zlib stream) in small steps, stopping as
     * soon as it gives more than the rows need: a few MB of "surplus zeros" after the picture would otherwise keep
     * libpng busy for many seconds (R2-2). At most 16 compressed text / colour-profile chunks (libpng unpacks each, up to
     * 8 MB). False = refuse as unreadable.
     */
    public static function pngDataFits(string $b, int $width, int $height): bool
    {
        $n = strlen($b);
        if ($n < 33 || ! str_starts_with($b, "\x89PNG\r\n\x1a\n") || substr($b, 12, 4) !== 'IHDR') {
            return false;
        }
        $depth = ord($b[24]);
        $channels = [0 => 1, 2 => 3, 3 => 1, 4 => 2, 6 => 4][ord($b[25])] ?? 0;
        if ($channels === 0 || ! in_array($depth, [1, 2, 4, 8, 16], true)) {
            return false;
        }
        $bits = $channels * $depth;
        $rows = fn (int $w, int $h) => $w > 0 && $h > 0 ? $h * (1 + intdiv($w * $bits + 7, 8)) : 0;
        if (ord($b[28]) === 1) { // Adam7: seven passes, each a smaller picture of its own
            $raw = 0;
            foreach ([[0, 0, 8, 8], [4, 0, 8, 8], [0, 4, 4, 8], [2, 0, 4, 4], [0, 2, 2, 4], [1, 0, 2, 2], [0, 1, 1, 2]] as [$x0, $y0, $dx, $dy]) {
                $raw += $rows(intdiv($width - $x0 + $dx - 1, $dx), intdiv($height - $y0 + $dy - 1, $dy));
            }
        } else {
            $raw = $rows($width, $height);
        }
        $allowed = $raw + 65536;

        $inflate = @inflate_init(ZLIB_ENCODING_DEFLATE);
        if ($inflate === false) {
            return false;
        }
        $out = 0;
        $ended = false;
        $compressed = 0;
        $p = 8;
        for ($chunks = 0; $p + 12 <= $n; $chunks++) {
            if ($chunks > 20000) {
                return false;
            }
            $length = unpack('N', substr($b, $p, 4))[1];
            $type = substr($b, $p + 4, 4);
            if ($length > 0x7FFFFFFF || $p + 12 + $length > $n) {
                return false;
            }
            if ($type === 'IEND') {
                break;
            }
            if (in_array($type, ['zTXt', 'iTXt', 'iCCP'], true) && ++$compressed > 16) {
                return false;
            }
            if ($type === 'IDAT' && ! $ended) {
                // 8 KB at a time: one step gives at most about 8 MB (deflate packs about 1032 to 1).
                for ($at = 0; $at < $length && ! $ended; $at += 8192) {
                    $piece = @inflate_add($inflate, substr($b, $p + 8 + $at, min(8192, $length - $at)), ZLIB_SYNC_FLUSH);
                    if ($piece === false) {
                        return false;
                    }
                    $out += strlen($piece);
                    if ($out > $allowed) {
                        return false;
                    }
                    $ended = inflate_get_status($inflate) === ZLIB_STREAM_END;
                }
            }
            $p += 12 + $length;
        }

        return $out > 0;
    }

    /** Decode, resize (longest side $maxSide at most), turn upright, encode. */
    private static function convert(string $path, string $mime, int $width, int $height, int $orientation, int $maxSide): string
    {
        try {
            $image = match ($mime) {
                'image/jpeg' => @imagecreatefromjpeg($path),
                'image/png' => @imagecreatefrompng($path),
                'image/webp' => @imagecreatefromwebp($path), // animated WebP: false
            };
        } catch (\Throwable) {
            $image = false;
        }
        if (! $image instanceof \GdImage) {
            throw self::fail('unreadable');
        }
        if (imagesx($image) !== $width || imagesy($image) !== $height) {
            imagedestroy($image);

            throw self::fail('unreadable');
        }

        // Resize first (never enlarge) and flatten transparency onto white (JPEG has none); then the small copy is turned.
        [$nw, $nh] = self::fitted($width, $height, $maxSide);
        $out = imagecreatetruecolor($nw, $nh);
        imagefill($out, 0, 0, (int) imagecolorallocate($out, 255, 255, 255));
        imagecopyresampled($out, $image, 0, 0, 0, 0, $nw, $nh, $width, $height);
        imagedestroy($image);
        $out = self::orient($out, $orientation);

        ob_start();
        imagejpeg($out, null, (int) config('photos.quality', 82));
        $jpeg = (string) ob_get_clean();
        imagedestroy($out);
        if ($jpeg === '') {
            throw self::fail('unreadable');
        }

        return $jpeg;
    }

    /** Size of the stored copy: the longest side at most $maxSide (photos.max_side), never enlarged. @return array{int, int} */
    private static function fitted(int $w, int $h, ?int $maxSide = null): array
    {
        $scale = min(1, ($maxSide ?? (int) config('photos.max_side', 1024)) / max($w, $h));

        return [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];
    }

    /**
     * Turns a picture as its EXIF orientation says (1–8), so it shows as a browser shows the original file (B286).
     * The saved copy has no EXIF to say it. imagerotate turns anticlockwise.
     */
    public static function orient(\GdImage $image, int $orientation): \GdImage
    {
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
            // After a left-right mirror: 2 = upright, 4 = half a turn, 5 = a quarter anticlockwise, 7 = a quarter clockwise.
            $orientation = [2 => 1, 4 => 3, 5 => 8, 7 => 6][$orientation];
        }
        $angle = [3 => 180, 6 => 270, 8 => 90][$orientation] ?? 0;
        if ($angle === 0) {
            return $image;
        }
        $rotated = imagerotate($image, $angle, 0);
        if ($rotated instanceof \GdImage) {
            imagedestroy($image);

            return $rotated;
        }

        return $image;
    }

    // ---- JPEG structure (B279, B280) --------------------------------------------------------------------------------

    /**
     * Walks a JPEG's markers the way libjpeg reads them. Null (= unreadable) for anything a camera or an image program
     * does not write and where PHP's getimagesize() and libjpeg could disagree: bytes between segments, a parameterless
     * (TEM, RST0–7) or unknown marker before the first scan, a frame other than baseline / extended / progressive 8-bit,
     * a second frame, a scan before the frame, more than photos.max_scans scans (a progressive photo has about 10).
     *
     * @return array{width: int, height: int, progressive: bool, scans: int, orientation: int, coefficients: int}|null
     */
    public static function jpegLayout(string $b): ?array
    {
        $n = strlen($b);
        if ($n < 4 || ! str_starts_with($b, "\xFF\xD8")) {
            return null;
        }
        $p = 2;
        $frame = null;
        $orientation = null;
        $segments = 0;
        // Header: up to the first scan.
        while (true) {
            if ($p >= $n || $b[$p] !== "\xFF" || ++$segments > 1000) {
                return null;
            }
            while ($p < $n && $b[$p] === "\xFF") {
                $p++; // fill bytes
            }
            if ($p + 2 >= $n) {
                return null;
            }
            $marker = ord($b[$p++]);
            $allowed = in_array($marker, [0xC0, 0xC1, 0xC2, 0xC4, 0xCC, 0xDA, 0xDB, 0xDD, 0xFE], true) || ($marker >= 0xE0 && $marker <= 0xEF);
            if (! $allowed) {
                return null;
            }
            $length = unpack('n', substr($b, $p, 2))[1];
            if ($length < 2 || $p + $length > $n) {
                return null;
            }
            if ($marker === 0xDA) {
                break;
            }
            $data = substr($b, $p + 2, $length - 2);
            if ($marker <= 0xC2) {
                if ($frame !== null || ($frame = self::frame($marker, $data)) === null) {
                    return null;
                }
            } elseif ($marker === 0xE1 && $orientation === null && str_starts_with($data, "Exif\0\0")) {
                $orientation = self::exifOrientation(substr($data, 6)); // the first Exif block counts, as for exif_read_data
            }
            $p += $length;
        }
        if ($frame === null || $length < 3) {
            return null;
        }
        // R2-3: libjpeg keeps every coefficient when the picture comes in several scans: a progressive frame, or a first
        // scan with fewer components than the frame (one scan per component). One interleaved scan keeps none.
        if (! $frame['progressive'] && ord($b[$p + 2]) >= $frame['components']) {
            $frame['coefficients'] = 0;
        }
        unset($frame['components']);

        // Scans: count every SOS up to the end of the image (EOI); markers inside the coded data are found as libjpeg finds
        // them (0xFF followed by anything but 0x00, RST0–7 or another 0xFF). Data after EOI (e.g. a motion photo) is ignored.
        // R2-4: a plain loop over the bytes (linear also on long runs of 0xFF, where a regular expression without PCRE's
        // JIT goes back over the run at every byte).
        $max = max(1, (int) config('photos.max_scans', 64));
        $scans = 1;
        $p += $length; // past the first scan's header
        while (($q = strpos($b, "\xFF", $p)) !== false) {
            $q += strspn($b, "\xFF", $q); // the run of 0xFF: the marker is the byte after it
            if ($q >= $n) {
                break; // the file ends inside the run
            }
            $marker = ord($b[$q]);
            $p = $q + 1;
            if ($marker === 0x00 || ($marker >= 0xD0 && $marker <= 0xD7)) {
                continue; // a stuffed 0xFF or a restart marker inside the coded data
            }
            if (++$segments > 2000) {
                return null;
            }
            if ($marker === 0xD9) {
                break;
            }
            if ($marker === 0x01) {
                continue; // TEM: no length
            }
            $between = in_array($marker, [0xC4, 0xCC, 0xDA, 0xDB, 0xDC, 0xDD, 0xFE], true) || ($marker >= 0xE0 && $marker <= 0xEF);
            if (! $between || $p + 2 > $n) {
                return null; // a second frame, another image (SOI) or an unknown marker
            }
            if ($marker === 0xDA && ++$scans > $max) {
                return null;
            }
            $length = unpack('n', substr($b, $p, 2))[1];
            if ($length < 2) {
                return null;
            }
            $p += $length;
        }

        return $frame + ['scans' => $scans, 'orientation' => $orientation ?? 1];
    }

    /** A baseline (C0), extended (C1) or progressive (C2) 8-bit frame with 1, 3 or 4 components. */
    private static function frame(int $marker, string $data): ?array
    {
        if (strlen($data) < 6) {
            return null;
        }
        ['p' => $precision, 'h' => $height, 'w' => $width, 'c' => $count] = unpack('Cp/nh/nw/Cc', $data);
        if ($precision !== 8 || $width < 1 || $height < 1 || ! in_array($count, [1, 3, 4], true) || strlen($data) !== 6 + 3 * $count) {
            return null;
        }
        $factors = [];
        for ($i = 0; $i < $count; $i++) {
            $hv = ord($data[6 + 3 * $i + 1]);
            [$h, $v] = [$hv >> 4, $hv & 15];
            if ($h < 1 || $h > 4 || $v < 1 || $v > 4) {
                return null;
            }
            $factors[] = [$h, $v];
        }
        // Every coefficient of the picture (2 bytes × 64 per 8 × 8 block and component): what libjpeg keeps while it reads
        // a picture coded in several scans (jpegLayout decides whether it is).
        $coefficients = 0;
        $hmax = max(array_column($factors, 0));
        $vmax = max(array_column($factors, 1));
        foreach ($factors as [$h, $v]) {
            $coefficients += (int) (ceil($width * $h / $hmax / 8) + 1) * (int) (ceil($height * $v / $vmax / 8) + 1) * 128;
        }

        return ['width' => $width, 'height' => $height, 'progressive' => $marker === 0xC2, 'coefficients' => $coefficients, 'components' => $count];
    }

    /** The Orientation tag (0x0112) of IFD0 in an Exif TIFF block, 1 when missing or odd (no exif extension needed: B284). */
    public static function exifOrientation(string $tiff): int
    {
        $order = substr($tiff, 0, 2);
        if ($order !== 'II' && $order !== 'MM' || strlen($tiff) < 8) {
            return 1;
        }
        $short = fn (int $at) => unpack($order === 'II' ? 'v' : 'n', substr($tiff, $at, 2))[1];
        $long = fn (int $at) => unpack($order === 'II' ? 'V' : 'N', substr($tiff, $at, 4))[1];
        if ($short(2) !== 42) {
            return 1;
        }
        $ifd = $long(4);
        if ($ifd < 8 || $ifd + 2 > strlen($tiff)) {
            return 1;
        }
        $entries = min($short($ifd), 500);
        for ($i = 0; $i < $entries; $i++) {
            $at = $ifd + 2 + 12 * $i;
            if ($at + 12 > strlen($tiff)) {
                return 1;
            }
            if ($short($at) === 0x0112) {
                $value = $short($at + 2) === 3 ? $short($at + 8) : 1; // type SHORT, value in the entry itself

                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }

        return 1;
    }

    // ---- Memory and load (B281, B282) ------------------------------------------------------------------------------

    /** What GD takes in PHP's memory for a true-colour picture: one block per row (rounded up to 4 KB pages) + pointers. */
    private static function gdBytes(int $w, int $h): int
    {
        $row = $w * 4;
        $row = $row <= 3072 ? (int) ceil($row * 1.25) : (int) ceil($row / 4096) * 4096;

        return $row * $h + 8 * $h;
    }

    /**
     * Makes sure PHP's memory limit leaves room for $counted more bytes, raising it only as far as needed, and that the
     * whole cost (with what the decoders take outside the limit) stays under photos.max_memory_mb. False = refuse.
     */
    private static function reserveMemory(int $counted, int $external): bool
    {
        $used = memory_get_usage(true);
        $cap = max(32, (int) config('photos.max_memory_mb', 320)) * 1048576;
        if ($used + $counted + $external > $cap) {
            return false;
        }
        $need = $used + $counted;
        $limit = VideoStorage::iniBytes((string) ini_get('memory_limit')); // 0 = no limit ("-1")
        if ($limit === 0 || $limit >= $need) {
            return true;
        }
        @ini_set('memory_limit', (string) (int) ceil($need / 1048576).'M');

        return VideoStorage::iniBytes((string) ini_get('memory_limit')) >= $need; // the host may forbid raising it
    }

    /** One of photos.parallel decode slots for the whole site, waiting up to photos.wait_seconds; null when all stay busy. */
    private static function decodeSlot(): ?Lock
    {
        $slots = max(1, (int) config('photos.parallel', 2));
        $until = microtime(true) + max(0, (float) config('photos.wait_seconds', 8));
        while (true) {
            for ($i = 0; $i < $slots; $i++) {
                $lock = Cache::lock('profile-photo-decode:'.$i, self::lockSeconds());
                if ($lock->get()) {
                    return $lock;
                }
            }
            if (microtime(true) >= $until) {
                return null;
            }
            usleep(250_000);
        }
    }

    // ---- Short-lived links ----------------------------------------------------------------------------------------
    // As video watch links (VideoStorage): own HMAC token, bound to the viewer (0 = guest), MediaPolicy::view re-checked.

    public static function token(Media $media, ?User $viewer, int $expires): string
    {
        return hash_hmac('sha256', 'media-photo|'.$media->id.'|'.($viewer?->id ?? 0).'|'.$expires, (string) config('app.key'));
    }

    /**
     * A link to the photo for this viewer, or null when they may not see it (or there is no file). $size: null = the
     * stored copy (longest side 1024 px), 'small' = the copy for lists (an explicit opt-in: the default is unchanged).
     */
    public static function url(?Media $media, ?User $viewer, ?string $size = null): ?string
    {
        if ($media === null || $media->kind !== 'photo' || ! $media->file_path || ! Gate::forUser($viewer)->allows('view', $media)) {
            return null;
        }

        return self::link($media, $viewer, $size);
    }

    /** The signed link itself (the caller has checked MediaPolicy::view). */
    private static function link(Media $media, ?User $viewer, ?string $size = null): string
    {
        // Rounded to the minute: the same link for a minute, so the browser's cache can serve repeated page loads.
        $expires = now()->addMinutes(max(1, (int) config('photos.link_minutes', 60)))->startOfMinute()->getTimestamp();
        $params = ['media' => $media->id, 'expires' => $expires, 'token' => self::token($media, $viewer, $expires)];
        if ($size === self::SMALL) {
            $params['size'] = self::SMALL; // same token: both copies are the same picture with the same rules
        }

        return route('media.photo', $params);
    }

    /** Link to a member's profile photo for this viewer (for pages that show the member's profile). */
    public static function urlFor(User|int $owner, ?User $viewer, ?string $size = null): ?string
    {
        return self::url(self::of($owner), $viewer, $size);
    }

    // ---- Small copy for lists (decisions.md 2026-12-30 "Small profile photo copies") ------------------------------

    /** Where the small copy of a stored photo lives: next to it, same private folder ("<name>.small.jpg"). */
    public static function smallPath(string $path): string
    {
        return (str_ends_with($path, '.jpg') ? substr($path, 0, -4) : $path).'.small.jpg';
    }

    /**
     * The small copy made from one of OUR stored JPEGs (never from an upload): its shorter side photos.small_side px
     * (the list circles crop the centre), its longer side at most 3 times that, never enlarged. Null when the bytes are
     * not such a JPEG (bigger than photos.max_side, another type) or GD can't, so the caller keeps the large copy.
     */
    public static function smallJpeg(string $jpeg): ?string
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagejpeg')) {
            return null;
        }
        $info = @getimagesizefromstring($jpeg);
        $max = (int) config('photos.max_side', 1024);
        if ($info === false || ($info[2] ?? null) !== IMAGETYPE_JPEG || $info[0] < 1 || $info[1] < 1 || max($info[0], $info[1]) > $max) {
            return null;
        }
        [$w, $h] = $info;
        $side = max(1, (int) config('photos.small_side', 160));
        $scale = min(1, $side / min($w, $h), 3 * $side / max($w, $h));
        [$nw, $nh] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];
        try {
            $image = @imagecreatefromstring($jpeg);
        } catch (\Throwable) {
            $image = false;
        }
        if (! $image instanceof \GdImage) {
            return null;
        }
        $out = imagecreatetruecolor($nw, $nh);
        imagecopyresampled($out, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);
        unset($image);
        ob_start();
        imagejpeg($out, null, (int) config('photos.small_quality', 80));
        $small = (string) ob_get_clean();
        unset($out);

        return $small === '' ? null : $small;
    }

    /** Writes the small copy of a stored photo; false when it could not be made or written (lists then get the large one). */
    private static function writeSmall(string $path, string $jpeg): bool
    {
        $small = self::smallJpeg($jpeg);
        if ($small === null) {
            return false;
        }
        $disk = Storage::disk('local');
        $target = self::smallPath($path);
        try {
            if ($disk->put($target, $small) === true && $disk->size($target) === strlen($small)) {
                return true;
            }
        } catch (\Throwable $e) {
            report($e);
        }
        try {
            $disk->delete($target); // never a short file served as the photo
        } catch (\Throwable) {
            // nothing more to clean
        }

        return false;
    }

    /**
     * The file to serve for the small size: the small copy, made now for a photo saved before small copies existed
     * (or whose copy could not be written), else the stored photo itself.
     */
    public static function smallPathFor(Media $media): string
    {
        $disk = Storage::disk('local');
        $target = self::smallPath((string) $media->file_path);
        if ($disk->exists($target)) {
            return $target;
        }
        $jpeg = $disk->get((string) $media->file_path);
        if (! is_string($jpeg) || ! self::writeSmall((string) $media->file_path, $jpeg)) {
            return (string) $media->file_path;
        }
        // Replaced or removed meanwhile: its files are gone, so the copy just made must go too (no orphan file).
        if (! Media::whereKey($media->id)->exists()) {
            $disk->delete($target);

            return (string) $media->file_path;
        }

        return $target;
    }

    /**
     * urlFor() for a whole list (applicants, directory cards) in a fixed number of queries: the link per owner id, null
     * when there is no photo or the viewer may not see it. The same rules as MediaPolicy::view, checked once per viewer
     * (team, verified club) or for all owners at once (counting guardian links); a test keeps both equal.
     *
     * @param  iterable<User|int>  $owners
     * @return array<int, string|null>
     */
    public static function urlsFor(iterable $owners, ?User $viewer, ?string $size = null): array
    {
        $ids = [];
        foreach ($owners as $owner) {
            $ids[$owner instanceof User ? $owner->id : (int) $owner] = null;
        }
        if ($ids === []) {
            return [];
        }
        // The latest photo of each owner (as of()); the owner's profiles give the age for the "public" rule.
        $photos = Media::whereIn('user_id', array_keys($ids))->where('kind', 'photo')->whereNotNull('file_path')
            ->with(['user.playerProfile', 'user.coachProfile'])
            ->latest()->latest('id')->get()->unique('user_id');
        if ($photos->isEmpty()) {
            return $ids;
        }
        $everyone = $viewer !== null && ($viewer->isActiveAdmin() || $viewer->isMemberOfVerifiedClub() || $viewer->isVerifiedScoutOrAgent());
        $wards = $viewer === null || $everyone ? [] : array_flip(Guardian::counting()->where('guardian_user_id', $viewer->id)
            ->whereIn('minor_user_id', $photos->pluck('user_id'))->pluck('minor_user_id')->all());
        foreach ($photos as $photo) {
            $sees = $photo->isPublic() || ($viewer !== null && ($everyone || $photo->user_id === $viewer->id || isset($wards[$photo->user_id])));
            $ids[$photo->user_id] = $sees ? self::link($photo, $viewer, $size) : null;
        }

        return $ids;
    }

    public static function validToken(Media $media, ?User $viewer, mixed $expires, mixed $token): bool
    {
        if (! is_string($token) || ! is_numeric($expires) || (int) $expires < now()->getTimestamp()) {
            return false;
        }

        return hash_equals(self::token($media, $viewer, (int) $expires), $token);
    }
}
