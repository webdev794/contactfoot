<?php

namespace App\Services;

use App\Mail\BellMail;
use App\Models\AuditLog;
use App\Models\ConversationParticipant;
use App\Models\EmailCheck;
use App\Models\User;
use App\Notifications\ContractStatusNotice;
use App\Notifications\GuardianNotice;
use App\Notifications\NewMessage;
use App\Notifications\OfferRemovedNotice;
use App\Notifications\ScholarshipDeadlineNotice;
use App\Notifications\TrialDayAttendanceNotice;
use App\Notifications\TrialDayNotice;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Bell emails (spec version 1: "Notifications: in-app list, push, email"; decisions.md 2026-12-30). Once email is set up
 * (MailSettings::isSetUp, the guardian emails' and the email check's test), the important bells are ALSO emailed to the
 * person, in their language: the same text as the bell (lang/<locale>/bells.php, copied from the website's texts by
 * scripts/i18n/build-mail-bells.mjs) and a link to the same page. Nothing changes until email is set up.
 *
 * Which bells: "updates" (updateTypes(), trial day attendance included, and every admin_* decision about the member) and "messages" (NewMessage::TYPES),
 * each with its own choice on Settings › Emails (both on by default). Never: activity bells for clubs and sponsors (a
 * new application, virtual trial or trial day registration, a sponsor application), a Community post hidden for checking
 * (the team's decision is emailed), the guardian request bell (that request has its own email).
 * Not sent: an address still to confirm (EmailCheck), an under-18's own address for anything about clubs (messages,
 * applications, trials, trial days, offers, contracts: those go to the parents or guardians whose link counts, who get
 * their own bell; the child only gets the parent or guardian link news, the team's decisions and the scholarship
 * reminder), a conversation emailed less than 3 hours ago to the same person, a bell already read.
 * Messages: never the message text (only who wrote, as the bell); a name that gives an outside contact is replaced by a
 * text without names. Sent after the response (no queue worker on the hosting): the page never waits; a failure is in
 * the log and audit_log (bell_email.failed) without the address or the server's answer, and once the server cannot be
 * reached the remaining emails of that request are not tried (each would wait for the timeout).
 */
final class BellEmails
{
    public const UPDATES = 'updates';

    public const MESSAGES = 'messages';

    public const KINDS = [self::UPDATES, self::MESSAGES];

    /** At most one email per conversation and person in this time. */
    public const MESSAGE_HOURS = 3;

    /** Subject length (the bell text can hold a reason of 300 characters). */
    public const SUBJECT_MAX = 150;

    /** Bell params that name a person: checked for outside contacts before an email names them. */
    private const NAME_PARAMS = ['name', 'ward', 'player', 'from'];

    /** @var list<array{user: int, notification: string}> */
    private array $pending = [];

    private bool $flushing = false;

    private ?bool $setUp = null;

    /** @return list<string> */
    public static function updateTypes(): array
    {
        return [
            'notifications.application_trial_offered', 'notifications.application_contract', 'notifications.application_declined',
            'notifications.trial_shortlisted', 'notifications.trial_declined',
            ...array_map(TrialDayNotice::typeFor(...), array_values(array_diff(TrialDayNotice::KINDS, ['registered']))),
            // Trial day attendance (decisions.md 2026-12-30): present / absent and the entry the club checked for the player
            // (an under-18's own address never: forMinors), the child's mark for a parent or guardian whose link counts.
            ...array_map(TrialDayAttendanceNotice::typeFor(...), TrialDayAttendanceNotice::KINDS),
            ...array_map(OfferRemovedNotice::typeFor(...), OfferRemovedNotice::KINDS),
            ...array_map(fn ($k) => GuardianNotice::TYPE_PREFIX.$k, array_values(array_diff(GuardianNotice::KEYS, ['guardian_invited']))),
            ...ContractStatusNotice::types(),
            ScholarshipDeadlineNotice::TYPE,
        ];
    }

    /** 'updates', 'messages' or null (not emailed). */
    public static function kindOf(string $type): ?string
    {
        if (in_array($type, NewMessage::TYPES, true)) {
            return self::MESSAGES;
        }
        if (str_starts_with($type, 'notifications.admin_') || in_array($type, self::updateTypes(), true)) {
            return self::UPDATES;
        }

        return null;
    }

    /** May an under-18's own address get this bell by email? Only what is not about clubs. */
    public static function forMinors(string $type): bool
    {
        return str_starts_with($type, 'notifications.admin_') || str_starts_with($type, GuardianNotice::TYPE_PREFIX.'guardian_')
            || $type === ScholarshipDeadlineNotice::TYPE;
    }

    /** Listener of NotificationSent: remembers the bell, sent after the response. */
    public function noticed(NotificationSent $event): void
    {
        if ($event->channel !== 'database' || ! $event->response instanceof DatabaseNotification || ! $event->notifiable instanceof User) {
            return;
        }
        if (self::kindOf((string) $event->response->type) === null) {
            return;
        }
        $this->setUp ??= MailSettings::isSetUp();
        if (! $this->setUp) {
            return;
        }
        if ($this->pending === []) {
            // After the response (no queue worker on shared hosting): the page never waits for the mail server.
            app()->terminating(fn () => $this->flush());
        }
        $this->pending[] = ['user' => $event->notifiable->id, 'notification' => (string) $event->response->id];
    }

    /** Sends the remembered bells (called after the response; tests call it directly). */
    public function flush(): void
    {
        if ($this->flushing) {
            return;
        }
        $this->flushing = true;
        $pending = $this->pending;
        $this->pending = [];
        try {
            if ($pending === [] || ! MailSettings::isSetUp()) {
                return;
            }
            try {
                MailSettings::apply();
            } catch (Throwable $e) {
                Log::warning('Bell emails: mail settings not applied', ['class' => $e::class]); // each sending below logs its failure
            }
            $unreachable = false;
            $done = [];
            foreach ($pending as $item) {
                if (isset($done[$item['notification']])) {
                    continue;
                }
                $done[$item['notification']] = true;
                $unreachable = $this->sendOne($item['user'], $item['notification'], $unreachable) || $unreachable;
            }
        } catch (Throwable $e) {
            Log::warning('Bell emails failed', ['class' => $e::class]);
        } finally {
            $this->flushing = false;
        }
    }

    /** Sends one bell's email if every rule allows it. True when the mail server could not be reached. */
    private function sendOne(int $userId, string $notificationId, bool $skip): bool
    {
        $notification = DatabaseNotification::find($notificationId);
        $user = User::with('playerProfile', 'coachProfile')->find($userId);
        if ($notification === null || $user === null || $notification->read_at !== null || (int) $notification->notifiable_id !== $user->id) {
            return false;
        }
        $type = (string) $notification->type;
        $kind = self::kindOf($type);
        if ($kind === null || ! self::wants($user, $kind) || blank($user->email) || EmailCheck::pendingFor($user) !== null) {
            return false;
        }
        if ($user->isMinor() && ! self::forMinors($type)) {
            return false;
        }
        $data = (array) $notification->data;
        $participant = null;
        if ($kind === self::MESSAGES) {
            $participant = ConversationParticipant::where('conversation_id', (int) ($data['conversation_id'] ?? 0))->where('user_id', $user->id)->first();
            if ($participant === null || ($participant->emailed_at !== null && $participant->emailed_at->gt(now()->subHours(self::MESSAGE_HOURS)))) {
                return false;
            }
        }
        if ($skip) {
            AuditLog::record(null, 'bell_email.failed', $user, ['type' => $type, 'error' => 'skipped']);

            return false;
        }
        $locale = self::localeOf($user);
        try {
            $mail = new BellMail(
                text: self::text($data, $locale, $kind),
                link: BellLinks::href($data) ?? route('home'),
                kind: $kind,
                unsubscribe: self::unsubscribeLink($user, $kind),
            );
            Mail::to($user->email)->locale($locale)->send($mail);
            $participant?->forceFill(['emailed_at' => now()])->save();

            return false;
        } catch (Throwable $e) {
            // Only the kind of failure: the server's answer may hold the address or the user name.
            Log::warning('Bell email failed', ['user' => $user->id, 'type' => $type, 'class' => $e::class]);
            AuditLog::record(null, 'bell_email.failed', $user, ['type' => $type, 'error' => $e instanceof TransportExceptionInterface ? 'transport' : 'send']);

            $text = strtolower($e->getMessage());

            return $e instanceof TransportExceptionInterface && (str_contains($text, 'connect') || str_contains($text, 'timed out'));
        }
    }

    public static function wants(User $user, string $kind): bool
    {
        return (bool) ($kind === self::MESSAGES ? $user->email_messages : $user->email_updates);
    }

    /** The account's language (as the email check), else English. */
    public static function localeOf(User $user): string
    {
        $language = $user->language;

        return is_string($language) && preg_match('/^[a-z]{2}$/', $language) === 1 && is_dir(lang_path($language)) ? $language : 'en';
    }

    /** One-click link that stops this kind of email (signed, never expires, no sign-in; relative signature for the subfolder). */
    public static function unsubscribeLink(User $user, string $kind): string
    {
        return url(URL::signedRoute('emails.unsubscribe', ['user' => $user->id, 'kind' => $kind], null, false));
    }

    /**
     * The bell's text in $locale, filled as the bell panel does (dates as local dates, offer kinds and countries named), or
     * a text without names when a person's name gives an outside contact or the text is unknown.
     *
     * @param  array<string, mixed>  $data
     */
    public static function text(array $data, string $locale, string $kind): string
    {
        $generic = __($kind === self::MESSAGES ? 'mails.bells.generic_message' : 'mails.bells.generic_update', [], $locale);
        $key = is_string($data['key'] ?? null) ? $data['key'] : '';
        if (preg_match('/^notifications\.[a-z_]+$/', $key) !== 1 || ! Lang::has('bells.'.$key, $locale)) {
            return $generic;
        }
        $params = is_array($data['params'] ?? null) ? $data['params'] : [];
        foreach (self::NAME_PARAMS as $name) {
            if (is_string($params[$name] ?? null) && ScamSignals::hasOutsideContact($params[$name])) {
                return $generic;
            }
        }
        $template = (string) __('bells.'.$key, [], $locale);

        return trim((string) preg_replace_callback('/\{(\w+)\}/', function (array $m) use ($params, $locale) {
            $value = self::param($params[$m[1]] ?? '', $m[1], $locale);

            // Arabic: a Latin name or reason keeps its full stops and brackets in place (as the bell, B242).
            return $locale === 'ar' && $value !== '' ? "\u{2068}".$value."\u{2069}" : $value;
        }, $template));
    }

    private static function param(mixed $value, string $name, string $locale): string
    {
        if (! is_scalar($value)) {
            return '';
        }
        $value = TypedText::clean((string) $value);
        if ($name === 'what' && preg_match('/^(positions|offer_types)\.[a-z_]+$/', $value) === 1) {
            return Lang::has('bells.'.$value, $locale) ? (string) __('bells.'.$value, [], $locale) : '';
        }
        if (preg_match('/^[A-Z]{2}$/', $value) === 1 && class_exists(\Locale::class)) {
            return \Locale::getDisplayRegion('-'.$value, $locale) ?: $value;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            try {
                return Carbon::parse($value)->locale($locale)->isoFormat('LL');
            } catch (Throwable) {
                return $value;
            }
        }

        return $value;
    }

    /** The email's subject: the bell text on one line, cut at SUBJECT_MAX characters. */
    public static function subject(string $text): string
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($line) > self::SUBJECT_MAX ? rtrim(mb_substr($line, 0, self::SUBJECT_MAX - 1)).'…' : $line;
    }
}
