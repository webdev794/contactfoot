<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\Admin\AccountsController as AdminAccountsController;
use App\Http\Controllers\Admin\CareerChecksController as AdminCareerChecksController;
use App\Http\Controllers\Admin\ContractsController as AdminContractsController;
use App\Http\Controllers\Admin\GuardiansController as AdminGuardiansController;
use App\Http\Controllers\Admin\NewsController as AdminNewsController;
use App\Http\Controllers\Admin\ReportsController as AdminReportsController;
use App\Http\Controllers\Admin\RequestsController as AdminRequestsController;
use App\Http\Controllers\Admin\ScoresController as AdminScoresController;
use App\Http\Controllers\Admin\SettingsController as AdminSettingsController;
use App\Http\Controllers\Admin\SponsorTextsController as AdminSponsorTextsController;
use App\Http\Controllers\Admin\TwoFactorController as AdminTwoFactorController;
use App\Http\Controllers\Admin\VerificationsController as AdminVerificationsController;
use App\Http\Controllers\Admin\WebOffersController as AdminWebOffersController;
use App\Http\Controllers\AgentsController;
use App\Http\Controllers\AppController;
use App\Http\Controllers\CareerController;
use App\Http\Controllers\ClubDocumentsController;
use App\Http\Controllers\ClubOffersController;
use App\Http\Controllers\ClubsController;
use App\Http\Controllers\CoachCvController;
use App\Http\Controllers\CoachDiplomasController;
use App\Http\Controllers\CoachesController;
use App\Http\Controllers\ComingSoonController;
use App\Http\Controllers\CommunityController;
use App\Http\Controllers\CompareOffersController;
use App\Http\Controllers\ComparePlayersController;
use App\Http\Controllers\FreeAgentsController;
use App\Http\Controllers\GuardianController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\LegalController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\MessageAttachmentsController;
use App\Http\Controllers\MessagesController;
use App\Http\Controllers\NewsController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OfferActionsController;
use App\Http\Controllers\OpportunitiesController;
use App\Http\Controllers\PassportController;
use App\Http\Controllers\PhotographerPortfolioController;
use App\Http\Controllers\PhotographersController;
use App\Http\Controllers\PlansController;
use App\Http\Controllers\PlayerCardController;
use App\Http\Controllers\ProfilePhotoController;
use App\Http\Controllers\ProfileReportsController;
use App\Http\Controllers\ProtectController;
use App\Http\Controllers\ScholarshipsController;
use App\Http\Controllers\SponsorsController;
use App\Http\Controllers\TrainingController;
use App\Http\Controllers\TrainingRewardsController;
use App\Http\Controllers\TrialDaysController;
use App\Http\Controllers\ValueController;
use App\Http\Controllers\VideoStudioController;
use App\Http\Controllers\VirtualTrialsController;
use App\Http\Controllers\WomensFootballController;
use App\Services\AdminChecks;
use App\Services\AdminReports;
use App\Services\AdminRequests;
use App\Services\ProfileReports;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');

// The starter kit's dashboard is replaced by the Home page.
// (Not Route::redirect('dashboard', '/'): that sends "/" as is, i.e. to the domain root, out of a subfolder install.)
Route::get('dashboard', fn () => redirect()->route('home'))->name('dashboard');

// Opportunities: the offers board (filters are query params) and the signed-in actions on an offer.
Route::get('opportunities', OpportunitiesController::class)->name('opportunities');
Route::middleware('auth')->prefix('opportunities/{offer}')->name('offers.')->group(function () {
    Route::post('save', [OfferActionsController::class, 'save'])->middleware('throttle:offers-actions')->name('save');
    Route::delete('save', [OfferActionsController::class, 'unsave'])->middleware('throttle:offers-actions')->name('unsave');
    Route::post('apply', [OfferActionsController::class, 'apply'])->middleware('throttle:offers-apply')->name('apply');
    Route::post('report', [OfferActionsController::class, 'report'])->middleware('throttle:reports')->name('report');
});

// My space › My passport: everyone may open the page (guests and other roles get a message); only
// players and coaches save, and only their own passport.
Route::get('passport', [PassportController::class, 'show'])->name('passport');
Route::middleware(['auth', 'throttle:passport'])->group(function () {
    Route::put('passport', [PassportController::class, 'update'])->name('passport.update');
    Route::patch('passport/countries', [PassportController::class, 'updateCountries'])->name('passport.countries');
});

// Shareable player card (decisions.md 2026-12-28): on My passport a player 18 or over turns sharing on, makes a new link
// or turns it off; /card/{token} is the public card (guests too), only the player's public facts, 404 for a link that is
// off, replaced, of a suspended or deleted account or of someone under 18. Page loads and the photo share one limiter.
Route::middleware(['auth', 'throttle:player-card-edit'])->prefix('passport/card')->name('passport.card.')->group(function () {
    Route::post('/', [PlayerCardController::class, 'share'])->name('share');
    Route::post('new', [PlayerCardController::class, 'renew'])->name('renew');
    Route::delete('/', [PlayerCardController::class, 'stop'])->name('stop');
});
// Coach CV (decisions.md 2026-12-30): built like the player card: on My passport a coach 18 or over turns sharing on,
// makes a new link or turns it off; /cv/{token} is the public CV (guests too), 404 for a link that is off, replaced, of a
// suspended or deleted account or of someone now under 18.
Route::middleware(['auth', 'throttle:coach-cv-edit'])->prefix('passport/cv')->name('passport.cv.')->group(function () {
    Route::post('/', [CoachCvController::class, 'share'])->name('share');
    Route::post('new', [CoachCvController::class, 'renew'])->name('renew');
    Route::delete('/', [CoachCvController::class, 'stop'])->name('stop');
});
Route::middleware('throttle:coach-cv')->prefix('cv/{token}')->name('cv.')->group(function () {
    Route::get('/', [CoachCvController::class, 'show'])->name('show');
    Route::get('photo', [CoachCvController::class, 'photo'])->name('photo');
});
Route::middleware('throttle:player-card')->prefix('card/{token}')->name('card.')->group(function () {
    Route::get('/', [PlayerCardController::class, 'show'])->name('show');
    Route::get('photo', [PlayerCardController::class, 'photo'])->name('photo');
});

// Guardian link (Q20), on My passport › "Parent or guardian": a child under 18 names a parent or guardian by email
// (same answer whether or not an account has it), that account accepts or declines; either side ends the link; the
// child reports it (on hold until an admin checks). Rules in GuardianInvitation / Guardian.
Route::middleware('auth')->prefix('guardian')->name('guardian.')->group(function () {
    Route::post('invitations', [GuardianController::class, 'invite'])->middleware('throttle:guardian-invites')->name('invite');
    // A request made before email was set up (or whose email failed): the child sends its email now (decisions.md 2026-12-30).
    Route::post('invitations/{invitation}/send-email', [GuardianController::class, 'sendEmailNow'])
        ->whereNumber('invitation')->middleware('throttle:guardian-email-now')->name('send_email');
    Route::middleware('throttle:guardian')->group(function () {
        Route::delete('invitations/{invitation}', [GuardianController::class, 'cancel'])->name('cancel');
        Route::post('invitations/{invitation}/accept', [GuardianController::class, 'accept'])->name('accept');
        // Part 3a (B99): the link emailed with a request while email is set up (signed, checked in the controller).
        Route::get('invitations/{invitation}/email/{token}', [GuardianController::class, 'emailLink'])
            ->whereNumber('invitation')->where('token', '[A-Za-z0-9]{48}')->name('email');
        Route::post('invitations/{invitation}/decline', [GuardianController::class, 'decline'])->name('decline');
        Route::delete('links/{link}', [GuardianController::class, 'end'])->name('end');
    });
    Route::post('links/{link}/report', [GuardianController::class, 'report'])->middleware('throttle:reports')->name('report');
});

// My space › My career: everyone may open the page (guests and other roles get a message); players change their own
// entries (CareerEntryPolicy), coaches their own coaching career (career/coach: CoachCareerEntry, owner checked in
// CareerController; shown on Network › Coaches with a listed passport).
Route::get('career', [CareerController::class, 'show'])->name('career');
// Administration part 3c (decisions.md 2026-12-28): a verified club's staff confirm or reject the career entries that
// name their club (Career confirmations on My career, CareerChecks); their own limiter.
Route::post('career/confirmations/{entry}', [CareerController::class, 'confirm'])->whereNumber('entry')
    ->middleware(['auth', 'throttle:career-confirmations'])->name('career.confirm');
Route::middleware(['auth', 'throttle:career'])->prefix('career')->name('career.')->group(function () {
    Route::post('/', [CareerController::class, 'store'])->name('store');
    Route::put('{entry}', [CareerController::class, 'update'])->name('update');
    Route::delete('{entry}', [CareerController::class, 'destroy'])->name('destroy');
    Route::post('{entry}/check', [CareerController::class, 'requestCheck'])->name('check');
    Route::post('coach', [CareerController::class, 'storeCoach'])->name('coach.store');
    Route::put('coach/{coachEntry}', [CareerController::class, 'updateCoach'])->whereNumber('coachEntry')->name('coach.update');
    Route::delete('coach/{coachEntry}', [CareerController::class, 'destroyCoach'])->whereNumber('coachEntry')->name('coach.destroy');
    Route::post('coach/{coachEntry}/check', [CareerController::class, 'requestCoachCheck'])->whereNumber('coachEntry')->name('coach.check');
});
// Coaches' diplomas and licences (decisions.md 2026-12-30): the coach adds, edits (POST: a file can't come with PUT),
// deletes and asks for a check; the document opens only for the coach and active admins (404 for everyone else).
Route::middleware(['auth', 'throttle:coach-diplomas'])->prefix('career/diplomas')->name('career.diplomas.')->group(function () {
    Route::post('/', [CoachDiplomasController::class, 'store'])->name('store');
    Route::post('{diploma}', [CoachDiplomasController::class, 'update'])->whereNumber('diploma')->name('update');
    Route::delete('{diploma}', [CoachDiplomasController::class, 'destroy'])->whereNumber('diploma')->name('destroy');
    Route::post('{diploma}/check', [CoachDiplomasController::class, 'requestCheck'])->whereNumber('diploma')->name('check');
});
Route::get('career/diplomas/{diploma}/document', [CoachDiplomasController::class, 'open'])->whereNumber('diploma')
    ->middleware(['auth', 'throttle:coach-diploma-open'])->name('career.diplomas.document');

// My space › Video studio: everyone may open the page (guests and other roles get a message); players
// and coaches upload, rename, change the visibility of and delete their own media (also from My passport).
Route::get('video-studio', [VideoStudioController::class, 'show'])->name('video_studio');
Route::post('video-studio', [VideoStudioController::class, 'store'])->middleware(['auth', 'throttle:video-upload'])->name('video_studio.store');
Route::middleware(['auth', 'throttle:media-edit'])->prefix('media/{media}')->name('media.')->group(function () {
    Route::patch('/', [VideoStudioController::class, 'update'])->name('update');
    Route::delete('/', [VideoStudioController::class, 'destroy'])->name('destroy');
});
// Watching: short-lived link (expires + token, bound to the viewer) and MediaPolicy::view on each request.
// No auth middleware: public videos of adults may be watched by guests. Not throttled: players send many Range requests.
Route::get('media/{media}/stream', [VideoStudioController::class, 'stream'])->name('media.stream');
// My passport › Profile photo (decisions.md 2026-12-29): one photo per player or coach (a new one replaces the old; visibility
// and removal through media.update / media.destroy). Seen only through short-lived links bound to the viewer, MediaPolicy::view
// checked on every request (no auth middleware: a public photo of an adult may be seen by guests with a link).
Route::post('passport/photo', [ProfilePhotoController::class, 'store'])->middleware(['auth', 'throttle:passport-photo'])->name('passport.photo');
Route::get('media/{media}/photo', [ProfilePhotoController::class, 'show'])->whereNumber('media')->middleware('throttle:passport-photo-view')->name('media.photo');

// My space › Virtual trials: everyone may open the page (guests and other roles see the open trials with a
// message); players answer drills with their own videos and send; clubs post, close and review; parents or guardians see
// their child's sent trials; anyone signed in reports a trial.
Route::get('virtual-trials', [VirtualTrialsController::class, 'show'])->name('virtual_trials');
Route::middleware('auth')->prefix('virtual-trials')->name('virtual_trials.')->group(function () {
    Route::post('/', [VirtualTrialsController::class, 'store'])->middleware('throttle:trials-edit')->name('store');
    Route::post('{trial}/drills/{drill}', [VirtualTrialsController::class, 'attach'])->middleware('throttle:trials-edit')->name('attach');
    Route::delete('{trial}/drills/{drill}', [VirtualTrialsController::class, 'detach'])->middleware('throttle:trials-edit')->name('detach');
    Route::post('{trial}/send', [VirtualTrialsController::class, 'send'])->middleware('throttle:trials-edit')->name('send');
    Route::post('{trial}/close', [VirtualTrialsController::class, 'close'])->middleware('throttle:trials-edit')->name('close');
    Route::patch('submissions/{submission}', [VirtualTrialsController::class, 'review'])->middleware('throttle:trials-review')->name('review');
    // Anyone signed in reports a club's trial (decisions.md 2026-12-31; asks for money → hidden pending review).
    Route::post('{trial}/report', [VirtualTrialsController::class, 'report'])->middleware('throttle:reports')->name('report');
});

// My space › Training: public lessons; answering a quiz (which stores the progress) needs an account.
Route::get('training', [TrainingController::class, 'show'])->name('training');
Route::post('training/{lesson}/answer', [TrainingController::class, 'answer'])->middleware(['auth', 'throttle:training'])->name('training.answer');

// My space › Scholarships: public steps and open scholarships; the private tracker needs an account (players).
Route::get('scholarships', [ScholarshipsController::class, 'show'])->name('scholarships');
Route::middleware(['auth', 'throttle:scholarships'])->prefix('scholarships')->name('scholarships.')->group(function () {
    Route::post('applications', [ScholarshipsController::class, 'store'])->name('store');
    Route::patch('applications/{application}', [ScholarshipsController::class, 'update'])->name('update');
    Route::delete('applications/{application}', [ScholarshipsController::class, 'destroy'])->name('destroy');
    Route::post('{scholarship}/track', [ScholarshipsController::class, 'track'])->name('track');
    // Clubs and academies post, edit, close and reopen their own scholarships ("Our scholarships", 2026-12-23).
    Route::post('posted', [ScholarshipsController::class, 'postScholarship'])->name('posted.store');
    Route::put('posted/{scholarship}', [ScholarshipsController::class, 'editScholarship'])->name('posted.update');
    Route::post('posted/{scholarship}/close', [ScholarshipsController::class, 'closeScholarship'])->name('posted.close');
    Route::post('posted/{scholarship}/reopen', [ScholarshipsController::class, 'reopenScholarship'])->name('posted.reopen');
    // The Contactfoot team marks its own scholarships as women's football (decisions.md 2026-12-29; clubs mark theirs in the form).
    Route::post('{scholarship}/womens', [ScholarshipsController::class, 'markWomens'])->name('womens');
});
// Anyone signed in reports a listed scholarship (decisions.md 2026-12-29: "asks for money" hides a club's one pending review).
Route::post('scholarships/{scholarship}/report', [ScholarshipsController::class, 'report'])
    ->middleware(['auth', 'throttle:scholarship-reports'])->name('scholarships.report');

// My space › Messages: the protected inbox (rules in App\Models\Conversation). Guests see a sign-in prompt.
// Conversations open from an application, a sent virtual trial, a trial day registration or a "Contact" button (messages.contact).
Route::get('messages', [MessagesController::class, 'show'])->name('messages');
Route::middleware('auth')->prefix('messages')->name('messages.')->group(function () {
    Route::get('unread', [MessagesController::class, 'unread'])->middleware('throttle:messages-poll')->name('unread');
    Route::middleware('throttle:messages')->group(function () {
        Route::post('contact/{user}', [MessagesController::class, 'contact'])->name('contact');
        Route::post('applications/{application}', [MessagesController::class, 'application'])->name('application');
        Route::post('trials/{submission}', [MessagesController::class, 'trial'])->name('trial');
        Route::post('trial-days/{registration}', [MessagesController::class, 'trialDay'])->name('trial_day');
        Route::post('scholarships/{scholarship}', [MessagesController::class, 'scholarship'])->name('scholarship');
        Route::post('{conversation}', [MessagesController::class, 'send'])->name('send');
        // Attachments (decisions.md 2026-12-31): one photo or PDF with an optional caption; counts as a message too.
        Route::post('{conversation}/files', [MessageAttachmentsController::class, 'store'])
            ->middleware('throttle:message-attachments')->name('files.store');
        Route::post('{conversation}/block', [MessagesController::class, 'block'])->name('block');
        Route::delete('{conversation}/block', [MessagesController::class, 'unblock'])->name('unblock');
    });
    Route::post('{conversation}/report', [MessagesController::class, 'report'])->middleware('throttle:reports')->name('report');
});
// A message's file, for whoever may read the conversation now (MessageAttachment::canBeOpenedBy, checked on every request;
// everyone else 404, guests too): photos inline, PDF files only as a download.
Route::get('messages/files/{attachment}', [MessageAttachmentsController::class, 'show'])->whereNumber('attachment')
    ->middleware('throttle:message-attachments-view')->name('messages.files.show');

// My space › My posted offers (clubs and academies): post, edit, close/reopen offers, delete drafts and handle
// applications. Publishing only through the Offer model methods. Guests see a sign-in prompt, other roles a message.
Route::get('my-offers', [ClubOffersController::class, 'show'])->name('club_offers');
Route::middleware(['auth', 'throttle:club-offers'])->prefix('my-offers')->name('club_offers.')->group(function () {
    Route::post('/', [ClubOffersController::class, 'store'])->name('store');
    Route::put('{offer}', [ClubOffersController::class, 'update'])->name('update');
    Route::post('{offer}/publish', [ClubOffersController::class, 'publish'])->name('publish');
    Route::post('{offer}/close', [ClubOffersController::class, 'close'])->name('close');
    Route::delete('{offer}', [ClubOffersController::class, 'destroy'])->name('destroy');
});
Route::patch('my-offers/applications/{application}', [ClubOffersController::class, 'decide'])
    ->middleware(['auth', 'throttle:club-applications'])->name('club_offers.decide');
// My posted offers › Verification documents (decisions.md 2026-12-31): a club's active staff send a new proof document
// while the club is not verified (ClubDocumentsController::store; others 403). Own limiter: each one is a file kept.
Route::post('my-offers/clubs/{club}/documents', [ClubDocumentsController::class, 'store'])->whereNumber('club')
    ->middleware(['auth', 'throttle:club-document-uploads'])->name('club_documents.store');

// Network › Licensed agents: public directory (licences declared, not checked); agent accounts edit their profile.
// "Contact" uses messages.contact (Messages safety rules); "Report this profile" opens its dialog (profiles.report below).
Route::get('agents', [AgentsController::class, 'show'])->name('agents');
// "Show more" (JSON pages after the first 300 agents, the page's filters; guests too, by IP).
Route::get('agents/more', [AgentsController::class, 'more'])->middleware('throttle:agents-pages')->name('agents.more');
Route::put('agents/profile', [AgentsController::class, 'update'])->middleware(['auth', 'throttle:agents'])->name('agents.profile');

// Network › Coaches: public directory of listed coach passports (licences declared, not checked); coaches show or
// hide their own profile. "Message" uses messages.contact; "Report this profile" opens its dialog (profiles.report below).
Route::get('coaches', [CoachesController::class, 'show'])->name('coaches');
// "Show more" (JSON pages after the first 300 coaches, the page's filters; guests too, by IP).
Route::get('coaches/more', [CoachesController::class, 'more'])->middleware('throttle:coaches-pages')->name('coaches.more');
Route::put('coaches/listing', [CoachesController::class, 'listing'])->middleware(['auth', 'throttle:coaches'])->name('coaches.listing');

// Network › Photographers: public directory of listed photographer profiles (declared, not checked; rates are the
// photographer's own). Photographer accounts edit their profile (and ask for Photographer Pro: no payment yet);
// "Book" sends a booking request through Messages (PhotoBooking: Messages safety rules); "Report this profile" opens its
// dialog (profiles.report below).
Route::get('photographers', [PhotographersController::class, 'show'])->name('photographers');
// "Show more" (JSON pages after the first 300 photographers, the page's filters; guests too, by IP).
Route::get('photographers/more', [PhotographersController::class, 'more'])->middleware('throttle:photographers-pages')->name('photographers.more');
Route::put('photographers/profile', [PhotographersController::class, 'update'])->middleware(['auth', 'throttle:photographers'])->name('photographers.profile');
Route::post('photographers/{user}/book', [PhotographersController::class, 'book'])->middleware(['auth', 'throttle:photographer-bookings'])->name('photographers.book');
// Portfolio (decisions.md 2026-12-31): the photographer adds (photo + "no player under 18" confirmation) and removes its
// photos; the photo itself is served with PortfolioItem::canBeSeenBy checked on every request; the team hides one with a
// reason or shows it again (admin accounts only, as the Administration page's decisions).
Route::post('photographers/portfolio', [PhotographerPortfolioController::class, 'store'])->middleware(['auth', 'throttle:photographer-portfolio'])->name('photographers.portfolio.store');
Route::delete('photographers/portfolio/{item}', [PhotographerPortfolioController::class, 'destroy'])->whereNumber('item')
    ->middleware(['auth', 'throttle:photographer-portfolio'])->name('photographers.portfolio.destroy');
Route::get('photographers/portfolio/{item}/photo', [PhotographerPortfolioController::class, 'photo'])->whereNumber('item')
    ->middleware('throttle:photographer-portfolio-view')->name('photographers.portfolio.photo');
Route::middleware(['auth', 'admin', 'throttle:admin-actions'])->prefix('photographers/portfolio/{item}')
    ->name('photographers.portfolio.')->group(function () {
        Route::post('hide', [PhotographerPortfolioController::class, 'hide'])->whereNumber('item')->name('hide');
        Route::post('show', [PhotographerPortfolioController::class, 'show'])->whereNumber('item')->name('show');
    });

// Network › Community: public feed (guests read). Signed-in adults post (club staff for their verified club; under-18s
// and players without a date of birth read, like and report only: CommunityPost::postBlockReason). No contact button:
// no conversation starts from a post. Reports for money / a minor at risk hide the post pending review.
Route::get('community', [CommunityController::class, 'show'])->name('community');
// "Show older posts" (JSON, keyset pages of 50; guests too, by IP).
Route::get('community/posts', [CommunityController::class, 'older'])->middleware('throttle:community-pages')->name('community.older');
Route::post('community', [CommunityController::class, 'store'])->middleware(['auth', 'throttle:community-posts'])->name('community.store');
Route::delete('community/{post}', [CommunityController::class, 'destroy'])->middleware(['auth', 'throttle:community-posts'])->name('community.destroy');
Route::post('community/{post}/like', [CommunityController::class, 'like'])->middleware(['auth', 'throttle:community-likes'])->name('community.like');
Route::delete('community/{post}/like', [CommunityController::class, 'unlike'])->middleware(['auth', 'throttle:community-likes'])->name('community.unlike');
Route::post('community/{post}/report', [CommunityController::class, 'report'])->middleware(['auth', 'throttle:community-reports'])->name('community.report');

// Network › Sponsors: public page of listed sponsor programmes (declared, not checked) and sponsor packs. Sponsor
// accounts edit their programme (and ask for a pack: no payment yet); adult players apply, under-18s only through a
// consented parent who applies for them (SponsorApplication). Sponsors answer in Messages (messages.contact, B50 rules).
Route::get('sponsors', [SponsorsController::class, 'show'])->name('sponsors');
Route::put('sponsors/profile', [SponsorsController::class, 'update'])->middleware(['auth', 'throttle:sponsors'])->name('sponsors.profile');
Route::post('sponsors/{user}/apply', [SponsorsController::class, 'apply'])->middleware(['auth', 'throttle:sponsor-applications'])->name('sponsors.apply');
Route::delete('sponsors/{user}/apply', [SponsorsController::class, 'withdraw'])->middleware(['auth', 'throttle:sponsor-applications'])->name('sponsors.withdraw');

// "Report this profile" (decisions.md 2026-12-31, ProfileReportsController): the cards of Network › Coaches, Licensed
// agents, Photographers and Sponsors ({user}: the card's id) and the public player card. Signed-in members (guests sign
// in first), the "reports" limiter and 10 an hour per account; the team decides on Administration › Reports.
Route::middleware(['auth', 'throttle:reports'])->group(function () {
    Route::post('profiles/{directory}/{user}/report', [ProfileReportsController::class, 'directory'])
        ->whereIn('directory', array_keys(ProfileReports::DIRECTORIES))->whereNumber('user')->name('profiles.report');
    Route::post('card/{token}/report', [ProfileReportsController::class, 'card'])->name('card.report');
});

// Football › News and scores: public, read only. Articles are written by Contactfoot admins (NewsArticle, no user posts);
// scores come from App\Services\Scores (admins' scores until a data provider is chosen, config/scores.php).
Route::get('news', [NewsController::class, 'index'])->name('news');
// "Show older articles" (JSON pages after the 60 newest, in the chosen section; guests too, by IP).
Route::get('news/older', [NewsController::class, 'older'])->middleware('throttle:news-pages')->name('news.older');
Route::get('news/{article}', [NewsController::class, 'show'])->whereNumber('article')->name('news.show');

// Football › Trial days: public list of open events of verified clubs/academies. Players register and withdraw (rules in
// User::trialDayBlockReason / TrialDayRegistration); clubs post (TrialDay::post: verified club, free, texts checked) and
// cancel; anyone signed in reports (asks for money → hidden pending review). Clubs write to registered players in Messages.
Route::get('trial-days', [TrialDaysController::class, 'show'])->name('trial_days');
Route::middleware('auth')->prefix('trial-days')->name('trial_days.')->group(function () {
    Route::post('/', [TrialDaysController::class, 'store'])->middleware('throttle:trial-days')->name('store');
    Route::patch('{trialDay}', [TrialDaysController::class, 'update'])->middleware('throttle:trial-day-edits')->name('update');
    Route::post('{trialDay}/cancel', [TrialDaysController::class, 'cancel'])->middleware('throttle:trial-days')->name('cancel');
    Route::post('{trialDay}/register', [TrialDaysController::class, 'register'])->middleware('throttle:trial-day-registrations')->name('register');
    Route::delete('{trialDay}/register', [TrialDaysController::class, 'withdraw'])->middleware('throttle:trial-day-registrations')->name('withdraw');
    Route::post('{trialDay}/report', [TrialDaysController::class, 'report'])->middleware('throttle:reports')->name('report');
    // Trial days: attendance (decisions.md 2026-12-30): the organising club marks a registered player present / absent after
    // the event, and checks the career entries of a player marked present.
    Route::patch('attendance/{registration}', [TrialDaysController::class, 'attendance'])->middleware('throttle:trial-day-attendance')->name('attendance');
    Route::post('attendance/{registration}/entries/{entry}', [TrialDaysController::class, 'checkEntry'])->whereNumber('entry')->middleware('throttle:trial-day-attendance')->name('entry_check');
    Route::delete('attendance/{registration}/entries/{entry}', [TrialDaysController::class, 'uncheckEntry'])->whereNumber('entry')->middleware('throttle:trial-day-attendance')->name('entry_uncheck');
});

// Football › Women's football: public, read only. Offers, players (names for verified clubs only), coaches, trial days and
// news marked women's football, from the tables of the other pages (WomensFootballController).
Route::get('womens-football', [WomensFootballController::class, 'show'])->name('womens_football');

// Data › My estimated value: the player's private, rule-based estimate (not AI). Guests get "sign in", other roles an
// explanation; a parent or guardian whose link counts sees their child's (?child=), read only. Players save their settings.
Route::get('value', [ValueController::class, 'show'])->name('value');
Route::put('value/settings', [ValueController::class, 'update'])->middleware(['auth', 'throttle:value'])->name('value.settings');

// Data › Compare players: up to three players of the talent search side by side, for members of a verified club/academy
// (Club::recruitingFor); players see only their own column ("compare me"); everyone else an explanation. Each selection
// is a page visit, so the page has its own limiter (stops scripts reading the talent search through it).
Route::get('compare-players', [ComparePlayersController::class, 'show'])->middleware('throttle:compare')->name('compare_players');

// Data › Free agents: adults of the talent search whose contract status (free agent / months left) their current club
// confirmed, for members of a verified club/academy (Club::recruitingFor); players see their own status; everyone else an
// explanation. The club's staff confirm or reject what players declared (Contract confirmations; ContractStatus).
Route::get('free-agents', [FreeAgentsController::class, 'show'])->middleware('throttle:free-agents')->name('free_agents');
Route::post('free-agents/confirmations/{player}', [FreeAgentsController::class, 'decide'])->whereNumber('player')
    ->middleware(['auth', 'throttle:contract-confirmations'])->name('free_agents.decide');

// Network › For clubs: talent search, shortlist, scouting notes, academy tracker and trial invitations, for members of a
// verified club/academy only (Club::recruitingFor; everyone else sees an explanation and gets 403). Invitations go
// through Messages (TrialInvitation::send). Players show or hide their passport in the search.
Route::get('clubs', [ClubsController::class, 'show'])->name('clubs');
Route::put('clubs/listing', [ClubsController::class, 'listing'])->middleware(['auth', 'throttle:passport'])->name('clubs.listing');
Route::middleware('auth')->prefix('clubs')->name('clubs.')->group(function () {
    Route::post('players/{player}/invite', [ClubsController::class, 'invite'])->middleware('throttle:talent-invites')->name('invite');
    Route::middleware('throttle:talent')->group(function () {
        Route::post('players/{player}/shortlist', [ClubsController::class, 'shortlist'])->name('shortlist');
        Route::delete('players/{player}/shortlist', [ClubsController::class, 'unshortlist'])->name('unshortlist');
        Route::post('notes', [ClubsController::class, 'storeNote'])->name('notes.store');
        Route::delete('notes/{note}', [ClubsController::class, 'destroyNote'])->name('notes.destroy');
        Route::post('academy', [ClubsController::class, 'storeAcademy'])->name('academy.store');
        Route::patch('academy/{academyPlayer}', [ClubsController::class, 'updateAcademy'])->name('academy.update');
        Route::delete('academy/{academyPlayer}', [ClubsController::class, 'destroyAcademy'])->name('academy.destroy');
    });
});

// My space › Contactfoot Protect: public page (safety rules, agent check, rule-based checker); reporting needs an account.
Route::get('protect', [ProtectController::class, 'show'])->name('protect');
Route::get('protect/agents', [ProtectController::class, 'agents'])->middleware('throttle:protect-lookup')->name('protect.agents');
Route::post('protect/reports', [ProtectController::class, 'report'])->middleware(['auth', 'throttle:protect-report'])->name('protect.report');
// "Report a parent or guardian link" (decisions.md 2026-12-31): the child, or another parent or guardian of the child.
Route::post('protect/guardian-links/{link}/report', [ProtectController::class, 'guardianReport'])->whereNumber('link')
    ->middleware(['auth', 'throttle:reports'])->name('protect.guardian_report');

// Data › Compare offers: public, rule-based comparison of up to three offers (not AI). Computed in the browser only:
// nothing typed on the page is sent or stored, so there is no other route (CompareOffersController).
Route::get('compare-offers', CompareOffersController::class)->name('compare_offers');

// Data › FIFA training rewards: public calculator of the solidarity contribution owed to training clubs (FIFA RSTP
// Annexe 5, simplified by whole years). Computed in the browser only: nothing typed is sent or stored, so there is no
// other route; a signed-in player gets their own My career clubs as ages to fill it in (TrainingRewardsController).
Route::get('training-rewards', TrainingRewardsController::class)->name('training_rewards');

// Plans: public page of the five plans with indicative prices (no payment on Contactfoot for now). Members ask for the
// plan of their account type and parents or adults ask to gift Player Pro: requests only, nothing paid or sent to anyone
// (PlanRequest / PlanGift rules: never under 18, a gift for a child only from their parent or guardian).
Route::get('plans', [PlansController::class, 'show'])->name('plans');
Route::middleware(['auth', 'throttle:plans'])->prefix('plans')->name('plans.')->group(function () {
    Route::post('request', [PlansController::class, 'request'])->name('request');
    Route::delete('request', [PlansController::class, 'cancel'])->name('cancel');
    Route::post('gifts', [PlansController::class, 'gift'])->name('gift');
    Route::delete('gifts/{gift}', [PlansController::class, 'cancelGift'])->whereNumber('gift')->name('gift.cancel');
});

// Administration (/admin): the Contactfoot team's moderation console, for admin accounts only (EnsureUserIsAdmin: guests
// are sent to sign in, every other account and a suspended admin get 403). Each tab is its own page with the same frame
// (AdminConsole). Part 1: Verifications (clubs and academies, licences of agents and coaches, photographer and sponsor
// profiles: AdminChecks) and Accounts (find members, suspend or reactivate with a reason: AdminAccounts). Decisions have
// their own limiter (admin-actions), searches theirs (admin-search). Later parts add their tabs here.
// A club's verification documents (decisions.md 2026-12-29): opened by id only, streamed from the private disk, for
// active admins and the club's own staff (everyone else 404; ClubDocumentsController). Own limiter: each opening reads a file.
Route::get('club-documents/{document}', [ClubDocumentsController::class, 'open'])->whereNumber('document')
    ->middleware(['auth', 'throttle:club-documents'])->name('club_documents.open');

Route::middleware(['auth', 'admin'])->group(function () {
    Route::get('admin', [AdminVerificationsController::class, 'show'])->name('admin');
    Route::get('admin/accounts', [AdminAccountsController::class, 'show'])->middleware('throttle:admin-search')->name('admin.accounts');
    // Part 2a (decisions.md 2026-12-24): Reports (AdminReports) and Guardian links on hold (AdminGuardians).
    Route::get('admin/reports', [AdminReportsController::class, 'show'])->name('admin.reports');
    Route::get('admin/guardians', [AdminGuardiansController::class, 'show'])->name('admin.guardians');
    // Part 2b (decisions.md 2026-12-24): Sponsor texts held for review (AdminSponsorTexts, B84), and the News and Scores
    // editors of Football › News and scores (NewsArticle and FootballMatch model methods; their own limiters).
    Route::get('admin/sponsor-texts', [AdminSponsorTextsController::class, 'show'])->name('admin.sponsor_texts');
    Route::get('admin/news', [AdminNewsController::class, 'show'])->name('admin.news');
    Route::get('admin/news/{article}', [AdminNewsController::class, 'article'])->whereNumber('article')->name('admin.news.article');
    Route::get('admin/scores', [AdminScoresController::class, 'show'])->name('admin.scores');
    Route::middleware('throttle:admin-news')->prefix('admin')->name('admin.')->group(function () {
        Route::post('news', [AdminNewsController::class, 'store'])->name('news.store');
        Route::post('news/{article}', [AdminNewsController::class, 'update'])->whereNumber('article')->name('news.update');
        Route::post('news/{article}/publish', [AdminNewsController::class, 'publish'])->whereNumber('article')->name('news.publish');
        Route::post('news/{article}/hide', [AdminNewsController::class, 'hide'])->whereNumber('article')->name('news.hide');
    });
    Route::middleware('throttle:admin-scores')->prefix('admin')->name('admin.')->group(function () {
        Route::post('scores', [AdminScoresController::class, 'store'])->name('scores.store');
        Route::post('scores/{match}', [AdminScoresController::class, 'update'])->whereNumber('match')->name('scores.update');
        Route::post('scores/{match}/remove', [AdminScoresController::class, 'remove'])->whereNumber('match')->name('scores.remove');
    });
    // Part 3a (Q21, decisions.md 2026-12-24): Settings, the outgoing email settings (MailSettings); its own limiter (each
    // test email connects to the mail server).
    Route::get('admin/settings', [AdminSettingsController::class, 'show'])->name('admin.settings');
    Route::middleware('throttle:admin-settings')->prefix('admin')->name('admin.')->group(function () {
        Route::post('settings/mail', [AdminSettingsController::class, 'save'])->name('settings.save');
        Route::post('settings/mail/test', [AdminSettingsController::class, 'test'])->name('settings.test');
        Route::post('settings/mail/remove', [AdminSettingsController::class, 'remove'])->name('settings.remove');
        // Admin two-factor sign-in (decisions.md 2026-12-30): the site switch "Require two-factor sign-in for admin accounts".
        Route::post('settings/two-factor', [AdminSettingsController::class, 'twoFactor'])->name('settings.two_factor');
    });
    // Admin two-factor sign-in (decisions.md 2026-12-30): the admin's own set-up and the team's states (AdminTwoFactors); its
    // own limiter (each code typed counts). With the switch on, the only page an admin without it reaches (AdminTwoFactorGate).
    Route::get('admin/two-factor', [AdminTwoFactorController::class, 'show'])->name('admin.two_factor');
    Route::middleware('throttle:admin-two-factor')->prefix('admin/two-factor')->name('admin.two_factor.')->group(function () {
        Route::post('start', [AdminTwoFactorController::class, 'start'])->name('start');
        Route::post('confirm', [AdminTwoFactorController::class, 'confirm'])->name('confirm');
        Route::post('recovery-codes', [AdminTwoFactorController::class, 'recoveryCodes'])->name('recovery_codes');
        Route::post('reset/{user}', [AdminTwoFactorController::class, 'reset'])->whereNumber('user')->name('reset');
    });
    Route::middleware('throttle:admin-actions')->prefix('admin')->name('admin.')->group(function () {
        Route::post('verifications/{kind}/{id}', [AdminVerificationsController::class, 'decide'])
            ->whereIn('kind', array_keys(AdminChecks::KINDS))->whereNumber('id')->name('verifications.decide');
        // A club's proof documents, one by one (decisions.md 2026-12-29): accept, refuse with a reason, undo.
        Route::post('club-documents/{document}', [ClubDocumentsController::class, 'decide'])->whereNumber('document')->name('club_documents.decide');
        Route::post('accounts/{user}/suspend', [AdminAccountsController::class, 'suspend'])->whereNumber('user')->name('accounts.suspend');
        Route::post('accounts/{user}/reactivate', [AdminAccountsController::class, 'reactivate'])->whereNumber('user')->name('accounts.reactivate');
        Route::post('reports/{kind}/{id}', [AdminReportsController::class, 'decide'])
            ->whereIn('kind', AdminReports::CASE_KINDS)->whereNumber('id')->name('reports.decide');
        Route::post('reports/decisions/{decision}/undo', [AdminReportsController::class, 'undo'])->whereNumber('decision')->name('reports.undo');
        Route::post('guardians/{link}', [AdminGuardiansController::class, 'decide'])->whereNumber('link')->name('guardians.decide');
        Route::post('guardians/decisions/{decision}/undo', [AdminGuardiansController::class, 'undo'])->whereNumber('decision')->name('guardians.undo');
        Route::post('sponsor-texts/{text}', [AdminSponsorTextsController::class, 'decide'])->whereNumber('text')->name('sponsor_texts.decide');
        Route::post('sponsor-texts/decisions/{decision}/undo', [AdminSponsorTextsController::class, 'undo'])->whereNumber('decision')->name('sponsor_texts.undo');
    });
    // Part 3b (decisions.md 2026-12-24): Requests (plan, gift and Photographer Pro requests, AdminRequests) and Contract
    // status (Free agents statuses no club on Contactfoot can confirm, AdminContracts); decisions under admin-actions.
    Route::get('admin/requests', [AdminRequestsController::class, 'show'])->name('admin.requests');
    Route::get('admin/contracts', [AdminContractsController::class, 'show'])->name('admin.contracts');
    Route::middleware('throttle:admin-actions')->prefix('admin')->name('admin.')->group(function () {
        Route::post('requests/{type}/{id}', [AdminRequestsController::class, 'decide'])
            ->whereIn('type', AdminRequests::TYPES)->whereNumber('id')->name('requests.decide');
        Route::post('requests/decisions/{decision}/undo', [AdminRequestsController::class, 'undo'])->whereNumber('decision')->name('requests.undo');
        Route::post('contracts/{player}', [AdminContractsController::class, 'decide'])->whereNumber('player')->name('contracts.decide');
        Route::post('contracts/decisions/{decision}/undo', [AdminContractsController::class, 'undo'])->whereNumber('decision')->name('contracts.undo');
    });
    // Part 3c (decisions.md 2026-12-28): Career checks (find a player, mark an entry checked at a trial day or back to
    // "Declared": AdminCareerChecks); searches under admin-search (they list emails), decisions under admin-actions.
    Route::get('admin/career-checks', [AdminCareerChecksController::class, 'show'])->middleware('throttle:admin-search')->name('admin.career_checks');
    Route::post('admin/career-checks/{entry}', [AdminCareerChecksController::class, 'decide'])->whereNumber('entry')
        ->middleware('throttle:admin-actions')->name('admin.career_checks.decide');
    Route::post('admin/career-checks/coach-entries/{entry}', [AdminCareerChecksController::class, 'decideCoachEntry'])->whereNumber('entry')
        ->middleware('throttle:admin-actions')->name('admin.career_checks.coach_entry');
    Route::post('admin/career-checks/diplomas/{diploma}', [AdminCareerChecksController::class, 'decideDiploma'])->whereNumber('diploma')
        ->middleware('throttle:admin-actions')->name('admin.career_checks.diploma');
    // B33 follow-up (decisions.md 2026-12-29): Accounts › correct a player's or coach's date of birth with a reason
    // (AdminAccounts::correctDateOfBirth); its own limiter (admin-dob).
    Route::post('admin/accounts/{user}/date-of-birth', [AdminAccountsController::class, 'correctDateOfBirth'])->whereNumber('user')
        ->middleware('throttle:admin-dob')->name('admin.accounts.dob');
    // "Found on the web" offers (client request 2026-12-17, decisions.md 2026-12-31): the team pastes an announcement's link and
    // fills in the offer (Admin\WebOffersController, Offer model methods); every change under admin-actions.
    Route::get('admin/web-offers', [AdminWebOffersController::class, 'show'])->name('admin.web_offers');
    Route::middleware('throttle:admin-actions')->prefix('admin/web-offers')->name('admin.web_offers.')->group(function () {
        Route::post('/', [AdminWebOffersController::class, 'store'])->name('store');
        Route::post('{offer}', [AdminWebOffersController::class, 'update'])->whereNumber('offer')->name('update');
        Route::post('{offer}/publish', [AdminWebOffersController::class, 'publish'])->whereNumber('offer')->name('publish');
        Route::post('{offer}/unpublish', [AdminWebOffersController::class, 'unpublish'])->whereNumber('offer')->name('unpublish');
        Route::post('{offer}/remove', [AdminWebOffersController::class, 'remove'])->whereNumber('offer')->name('remove');
    });
});

Route::post('locale', [LocaleController::class, 'update'])->name('locale.update');

// Website app mode (decisions.md 2026-12-24, App\Services\AppMode): the phone app shows these pages in a WebView. The badge
// gives its bell and Messages tab the session member's unread counts (own limiter: the app asks on every page and while
// open); the notifications page is the bell's panel as a page.
Route::get('app/badge', [AppController::class, 'badge'])->middleware('throttle:app-badge')->name('app.badge');
Route::get('app/notifications', [AppController::class, 'notifications'])->name('app.notifications');

// Privacy policy and account deletion (decisions.md 2026-12-28): public pages (Google Play asks for both URLs), drafts for
// the client's lawyer; nothing is sent or stored from them (LegalController).
Route::get('privacy', [LegalController::class, 'privacy'])->name('privacy');
Route::get('account-deletion', [LegalController::class, 'accountDeletion'])->name('account_deletion');

Route::middleware('auth')->group(function () {
    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('notifications/read', [NotificationController::class, 'markRead'])->name('notifications.read');
    Route::get('account/export', [AccountController::class, 'export'])->middleware('throttle:account-export')->name('account.export');
});

// Menu pages, generated from packages/shared/src/nav.ts (see vite.config.js). Pages that are not
// built yet show the "Coming soon" page; built pages get their own route above.
$pages = json_decode(file_get_contents(__DIR__.'/pages.json'), true, flags: JSON_THROW_ON_ERROR);
foreach ($pages as $page) {
    if ($page['built']) {
        continue;
    }
    $route = Route::get($page['path'], ComingSoonController::class)
        ->defaults('page', $page['id'])
        ->name('pages.'.$page['id']);
    if ($page['adminOnly'] ?? false) {
        $route->middleware(['auth', 'admin']);
    }
}

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
