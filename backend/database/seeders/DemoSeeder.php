<?php

namespace Database\Seeders;

use App\Models\AcademyPlayer;
use App\Models\AdminDecision;
use App\Models\AgentProfile;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\CareerConfirmation;
use App\Models\CareerEntry;
use App\Models\Club;
use App\Models\ClubDocument;
use App\Models\ClubShortlist;
use App\Models\CoachDiploma;
use App\Models\CoachProfile;
use App\Models\CommunityPost;
use App\Models\ContractConfirmation;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\FootballMatch;
use App\Models\Guardian;
use App\Models\GuardianInvitation;
use App\Models\Media;
use App\Models\NewsArticle;
use App\Models\Offer;
use App\Models\PhotoBooking;
use App\Models\PhotographerProfile;
use App\Models\PlanGift;
use App\Models\PlanRequest;
use App\Models\PlayerProfile;
use App\Models\PortfolioItem;
use App\Models\Report;
use App\Models\Scholarship;
use App\Models\ScoutingNote;
use App\Models\SponsorApplication;
use App\Models\SponsorProfile;
use App\Models\SponsorText;
use App\Models\TrialDay;
use App\Models\TrialDayRegistration;
use App\Models\TrialInvitation;
use App\Models\User;
use App\Models\ValueSetting;
use App\Models\VirtualTrial;
use App\Models\VirtualTrialSubmission;
use App\Notifications\NewMessage;
use App\Services\ContractBells;
use App\Services\ContractStatus;
use App\Services\DemoDates;
use App\Services\MessageFiles;
use App\Services\ProfilePhoto;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Local demo data matching the prototype (page screenshots/opportunities.png).
 * All test accounts use the password "password". Deadlines are today + DemoDates' days (6 to 12 months ahead);
 * on the test site `php artisan demo:refresh-dates` (or /_deploy with the demo data ticked) moves them ahead again (B57).
 * Run with: php artisan migrate:fresh --seed
 */
class DemoSeeder extends Seeder
{
    /** Audit-log action written when coachDirectory() lists the demo coach: also its "done once" marker (B71). */
    public const COACH_LISTED_ACTION = 'demo.coach_listed';

    /** Audit-log action written when talentSearch() fills Network › For clubs for FC Rivière-Nord: its "done once" marker. */
    public const TALENT_SEEDED_ACTION = 'demo.talent_search';

    /** Audit-log action written when photographerDirectory() fills Network › Photographers: its "done once" marker. */
    public const PHOTOGRAPHERS_SEEDED_ACTION = 'demo.photographers';

    /** Audit-log action written when communityPosts() fills Network › Community: its "done once" marker. */
    public const COMMUNITY_SEEDED_ACTION = 'demo.community';

    /** Audit-log action written when sponsorProgrammes() fills Network › Sponsors: its "done once" marker. */
    public const SPONSORS_SEEDED_ACTION = 'demo.sponsors';

    /** Audit-log action written when sponsorConversation() adds Sahel Telecom's conversation with Yaya: its "done once" marker. */
    public const SPONSOR_CONVERSATION_ACTION = 'demo.sponsor_conversation';

    /** Audit-log action written when guardianInvitation() adds minor@'s invitation to parent@: its "done once" marker. */
    public const GUARDIAN_INVITATION_ACTION = 'demo.guardian_invitation';

    /** Audit-log action written when newsAndScores() adds the example news and matches: its "done once" marker. */
    public const NEWS_SEEDED_ACTION = 'demo.news_scores';

    /** Audit-log action written when trialDays() adds the example trial days: its "done once" marker. */
    public const TRIAL_DAYS_SEEDED_ACTION = 'demo.trial_days';

    /** Audit-log action written when womensFootball() adds the women's football demo coach and trial day: its "done once" marker. */
    public const WOMENS_SEEDED_ACTION = 'demo.womens_football';

    /** Audit-log action written when valueSettings() fills in the demo settings of Data › My estimated value: its "done once" marker. */
    public const VALUE_SEEDED_ACTION = 'demo.value_settings';

    /** Audit-log action written when comparePlayers() fills in the demo data of Data › Compare players: its "done once" marker. */
    public const COMPARE_SEEDED_ACTION = 'demo.compare_players';

    /** Audit-log action written when freeAgents() adds the demo contract statuses of Data › Free agents: its "done once" marker. */
    public const FREE_AGENTS_SEEDED_ACTION = 'demo.free_agents';

    /** Audit-log action written when clubScholarships() adds the scholarships demo clubs posted: its "done once" marker. */
    public const CLUB_SCHOLARSHIPS_SEEDED_ACTION = 'demo.club_scholarships';

    /** Audit-log action written when coachCareers() adds the demo coaches' coaching careers (My career): its "done once" marker. */
    public const COACH_CAREERS_SEEDED_ACTION = 'demo.coach_careers';

    /**
     * My career for coaches (decisions.md 2026-12-24): the demo coaches' coaching careers, by email:
     * [from, to (null: one year), still held, club or team, role, team, age group, country, level, achievements].
     */
    private const COACH_CAREERS = [
        'coach@example.com' => [
            [2023, null, true, 'Stade Malien', 'assistant_coach', 'youth', 'U19', 'ML', 'academy', 'Six U19 players moved up to the first team.'],
            [2019, 2022, false, 'Académie Sahel Espoir', 'head_coach', 'youth', 'U17', 'ML', 'academy', 'Regional U17 cup winners.'],
            [2015, 2018, false, 'AS Bamako Centre', 'fitness_coach', 'men', null, 'ML', 'second_tier', null],
        ],
        'salma.benjelloun@example.com' => [
            [2024, null, true, 'Académie Atlas Féminine', 'head_coach', 'youth', 'U19', 'MA', 'academy', 'Regional U19 champions.'],
            [2020, 2023, false, 'Racing Atlas Féminin', 'assistant_coach', 'women', null, 'MA', 'first_tier', 'League runners-up.'],
        ],
    ];

    /**
     * Example articles of Football › News and scores (the prototype's headlines, in its 8 languages):
     * [category, [locale => [title, summary or null]]]. Publication times: DemoDates::NEWS.
     */
    private const NEWS_EXAMPLES = [
        ['africa', [
            'fr' => ['Les académies ouest-africaines ont placé un nombre record de joueurs en Europe cette saison', 'Belgique, Portugal et Scandinavie restent les premières portes d\'entrée pour les moins de 21 ans.'],
            'en' => ['West African academies placed a record number of players in Europe this season', 'Belgium, Portugal and Scandinavia remain the main entry points for under-21s.'],
            'es' => ['Las academias de África Occidental colocaron un número récord de jugadores en Europa esta temporada', 'Bélgica, Portugal y Escandinavia siguen siendo la principal puerta de entrada para los sub-21.'],
            'pt' => ['As academias da África Ocidental colocaram um número recorde de jogadores na Europa esta época', 'Bélgica, Portugal e Escandinávia continuam a ser a principal porta de entrada para os sub-21.'],
            'de' => ['Westafrikanische Akademien haben in dieser Saison eine Rekordzahl an Spielern nach Europa vermittelt', 'Belgien, Portugal und Skandinavien bleiben die wichtigsten Einstiegsländer für U21-Spieler.'],
            'ru' => ['Академии Западной Африки отправили в Европу рекордное число игроков в этом сезоне', 'Бельгия, Португалия и Скандинавия остаются главными воротами для игроков до 21 года.'],
            'zh' => ['本赛季西非青训学院输送到欧洲的球员人数创纪录', '比利时、葡萄牙和北欧仍是 21 岁以下球员的主要入口。'],
            'ar' => ['أكاديميات غرب أفريقيا أرسلت عددًا قياسيًا من اللاعبين إلى أوروبا هذا الموسم', 'تبقى بلجيكا والبرتغال وإسكندنافيا البوابة الرئيسية للاعبين دون 21 سنة.'],
        ]],
        ['transfers', [
            'fr' => ['Mercato d\'hiver : ce que les clubs de deuxième division recherchent en priorité', 'Latéraux polyvalents et milieux box-to-box en tête des demandes.'],
            'en' => ['Winter window: what second-tier clubs want most', 'Versatile full-backs and box-to-box midfielders top the list.'],
            'es' => ['Mercado de invierno: lo que más buscan los clubes de segunda división', 'Laterales polivalentes y centrocampistas box-to-box encabezan la lista.'],
            'pt' => ['Mercado de inverno: o que os clubes da segunda divisão mais procuram', 'Laterais polivalentes e médios box-to-box lideram a lista.'],
            'de' => ['Winter-Transferfenster: Was Zweitligisten am dringendsten suchen', 'Vielseitige Außenverteidiger und Box-to-Box-Mittelfeldspieler stehen ganz oben.'],
            'ru' => ['Зимнее окно: кого больше всего ищут клубы второго дивизиона', 'Универсальные крайние защитники и полузащитники box-to-box — в начале списка.'],
            'zh' => ['冬季转会窗：乙级俱乐部最需要什么球员', '多面手边后卫和全能型中场最受欢迎。'],
            'ar' => ['سوق الانتقالات الشتوية: ما تبحث عنه أندية الدرجة الثانية أولًا', 'الظهيرون متعددو المهام ولاعبو الوسط الشاملون في صدارة الطلب.'],
        ]],
        ['development', [
            'fr' => ['Licence CAF B : calendrier des prochaines sessions dans six pays', null],
            'en' => ['CAF B licence: upcoming course dates in six countries', null],
            'es' => ['Licencia CAF B: próximas convocatorias en seis países', null],
            'pt' => ['Licença CAF B: próximas datas de curso em seis países', null],
            'de' => ['CAF-B-Lizenz: kommende Lehrgangstermine in sechs Ländern', null],
            'ru' => ['Лицензия CAF B: ближайшие курсы в шести странах', null],
            'zh' => ['CAF B 级执照：六个国家的近期课程日期', null],
            'ar' => ['رخصة CAF B: مواعيد الدورات القادمة في ست دول', null],
        ]],
        ['europe', [
            'fr' => ['Les clubs nordiques ouvrent leurs essais de pré-saison dès janvier', null],
            'en' => ['Nordic clubs open pre-season trials from January', null],
            'es' => ['Los clubes nórdicos abren sus pruebas de pretemporada en enero', null],
            'pt' => ['Os clubes nórdicos abrem os testes de pré-época a partir de janeiro', null],
            'de' => ['Nordische Vereine öffnen ihre Probetrainings zur Vorbereitung ab Januar', null],
            'ru' => ['Северные клубы открывают предсезонные просмотры с января', null],
            'zh' => ['北欧俱乐部一月起开放季前试训', null],
            'ar' => ['الأندية الشمالية تفتح اختبارات ما قبل الموسم ابتداءً من يناير', null],
        ]],
        ['africa', [
            'fr' => ['Championnats locaux : les meilleurs buteurs de la mi-saison', null],
            'en' => ['Domestic leagues: top scorers at mid-season', null],
            'es' => ['Ligas nacionales: los máximos goleadores a mitad de temporada', null],
            'pt' => ['Campeonatos nacionais: os melhores marcadores a meio da época', null],
            'de' => ['Nationale Ligen: die besten Torschützen zur Saisonhälfte', null],
            'ru' => ['Национальные чемпионаты: лучшие бомбардиры к середине сезона', null],
            'zh' => ['各国联赛：半程最佳射手', null],
            'ar' => ['الدوريات المحلية: أفضل الهدافين في منتصف الموسم', null],
        ]],
        ['transfers', [
            'fr' => ['Comment lire une offre de contrat professionnel avant de signer', null],
            'en' => ['How to read a pro contract offer before you sign', null],
            'es' => ['Cómo leer una oferta de contrato profesional antes de firmar', null],
            'pt' => ['Como ler uma proposta de contrato profissional antes de assinar', null],
            'de' => ['So liest man ein Profivertragsangebot vor der Unterschrift', null],
            'ru' => ['Как читать предложение профессионального контракта перед подписанием', null],
            'zh' => ['签约前如何读懂职业合同', null],
            'ar' => ['كيف تقرأ عرض عقد احترافي قبل التوقيع', null],
        ]],
    ];

    private string $password;

    public function run(): void
    {
        $this->password = Hash::make('password');

        if (Club::where('name', 'FC Rivière-Nord')->exists()) {
            $this->otherRoleAccounts(); // idempotent: adds accounts for roles added later
            $this->virtualTrials();     // idempotent: adds the virtual trials demo once
            $this->wardVirtualTrial();  // idempotent: Kofi (ward@) sent Académie Horizon's virtual trial, guardian@ sees it, once
            $this->scholarships();      // idempotent: adds the demo scholarships once
            $this->conversations();     // idempotent: adds the demo conversations once
            $this->coachDirectory();    // idempotent: lists coach@example.com on Network › Coaches once
            $this->talentSearch();      // idempotent: Network › For clubs demo players and club@'s tools, once
            $this->photographerDirectory(); // idempotent: Network › Photographers demo profiles, once
            $this->communityPosts();    // idempotent: Network › Community demo posts and likes, once
            $this->sponsorProgrammes(); // idempotent: Network › Sponsors demo programmes and applications, once
            $this->sponsorConversation(); // idempotent: Sahel Telecom's Messages conversation with Yaya, once
            $this->guardianInvitation(); // idempotent: Ibrahima (minor@) asks parent@ to be his guardian, once
            $this->newsAndScores();     // idempotent: Football › News and scores example articles and matches, once
            $this->trialDays();         // idempotent: Football › Trial days example events and registrations, once
            $this->womensFootball();    // idempotent: Football › Women's football demo coach and trial day, once
            $this->valueSettings();     // idempotent: Data › My estimated value settings of Yaya and Kofi, once
            $this->comparePlayers();    // idempotent: Data › Compare players contracts shown to clubs and seasons, once
            $this->freeAgents();        // idempotent: Data › Free agents contract statuses confirmed by demo clubs, once
            $this->adminReports();      // idempotent: Administration › Reports and Guardian links demo reports, once
            $this->clubScholarships();  // idempotent: My space › Scholarships posted by FC Rivière-Nord and Académie Horizon, once
            $this->coachCareers();      // idempotent: My career of the demo coaches (coach@, Salma Benjelloun), once
            $this->sponsorTexts();      // idempotent: Administration › Sponsor texts: demo texts approved, one new text waiting, once
            $this->adminRequests();     // idempotent: Administration › Requests: demo plan, gift and Photographer Pro requests, once
            $this->careerChecks();      // idempotent: career entries confirmed by demo clubs, checks waiting for club@ and academy@, once
            $this->playerCard();        // idempotent: Yaya's (test@) shareable player card turned on, once
            $this->coachCv();           // idempotent: Moussa (coach@): a verified diploma, a checked entry, a check waiting, CV shared, once
            $this->photographerPortfolio(); // idempotent: Studio Lagune Sport (photographer@): portfolio photos drawn by the seeder, once
            $this->messageAttachment(); // idempotent: club@ sends Awa Diallo a drawn photo of its training ground in Messages, once
            $this->trialDayAttendance(); // idempotent: a past trial day of FC Rivière-Nord for club@ to mark attendance, once
            $this->scholarshipReports(); // idempotent: Administration › Reports: a report on Académie Horizon's scholarship, once
            $this->contractBells();    // idempotent: club@'s bell for Jean Mukendi's contract status waiting, once
            $this->womensScholarship(); // idempotent: FC Rivière-Nord's example scholarship marked women's football, once
            $this->womensSponsor();     // idempotent: Atlas Sportswear's programme marked women's football, once
            $this->clubDocumentFiles(); // idempotent: example files of the demo clubs' proof documents, when missing
            $this->command?->warn('Demo data already present; run "php artisan migrate:fresh --seed" to rebuild it.');

            return;
        }

        $admin = $this->user('admin@example.com', 'Contactfoot Admin', 'admin', 'en');

        // ---- Players ------------------------------------------------------
        $yaya = $this->user('test@example.com', 'Yaya Kouamé', 'player');
        $yayaProfile = PlayerProfile::create([
            'user_id' => $yaya->id,
            'name' => 'Yaya Kouamé',
            'position' => 'attacking_midfielder',
            'strong_foot' => 'left',
            'date_of_birth' => now()->subYears(21)->subMonths(4)->toDateString(),
            'height_cm' => 176,
            'origin_country' => 'CI',
            'residence_country' => 'CI',
            'current_club' => 'Ivorian Ligue 2',
            'plan' => 'player_pro',
        ]);
        $this->career($yayaProfile, 2025, 'season', 'ASC Bouaké', 14, 5, 4, 'declared');
        // ASC Bouaké is not on Contactfoot: no club can confirm it (part 3c, 2026-12-28: "Confirmed by the club" is real).
        $this->career($yayaProfile, 2024, 'season', 'ASC Bouaké', 22, 7, 6, 'declared');
        $this->career($yayaProfile, 2023, 'season', 'Académie Sol Béni', 18, 9, 3, 'trial_day');
        $this->career($yayaProfile, 2024, 'national_call_up', "Côte d'Ivoire U20", 2, 0, 1, 'declared', 'U20 Africa Cup of Nations qualifiers');
        $yayaVideo = Media::create([
            'user_id' => $yaya->id, 'kind' => 'video', 'video_uid' => 'demo-yaya-highlights-2026',
            'category' => 'highlights', 'title' => 'Highlights 2026', 'visibility' => 'public', 'duration_seconds' => 180,
        ]);
        // Bio and photo left empty on purpose: completeness = 80 ("add a photo and a bio").

        $minor = $this->user('minor@example.com', 'Ibrahima Sow', 'player');
        PlayerProfile::create([
            'user_id' => $minor->id, 'name' => 'Ibrahima Sow', 'position' => 'striker', 'strong_foot' => 'right',
            'date_of_birth' => now()->subYears(16)->subMonths(2)->toDateString(), 'height_cm' => 172,
            'origin_country' => 'SN', 'residence_country' => 'SN', 'current_club' => 'Génération Foot U17',
        ]);
        // Asked to be public: the model forces verified_clubs because he is 16.
        Media::create(['user_id' => $minor->id, 'kind' => 'video', 'video_uid' => 'demo-minor-skills',
            'category' => 'skills', 'title' => 'Skills U17', 'visibility' => 'public', 'duration_seconds' => 95]);

        $guardian = $this->user('guardian@example.com', 'Akosua Mensah', 'player', 'en');
        $ward = $this->user('ward@example.com', 'Kofi Mensah', 'player', 'en');
        PlayerProfile::create([
            'user_id' => $ward->id, 'name' => 'Kofi Mensah', 'position' => 'winger', 'strong_foot' => 'right',
            'date_of_birth' => now()->subYears(15)->subMonths(7)->toDateString(), 'height_cm' => 168,
            'origin_country' => 'GH', 'residence_country' => 'GH', 'current_club' => 'Right to Dream U16',
        ]);
        Guardian::create([
            'guardian_user_id' => $guardian->id, 'minor_user_id' => $ward->id,
            'relationship' => 'parent', 'consent_at' => now()->subDays(20),
        ]);

        $extraPlayers = [
            ['awa.diallo@example.com', 'Awa Diallo', 'winger', 'SN', 20],
            ['samuel.owusu@example.com', 'Samuel Owusu', 'attacking_midfielder', 'GH', 19],
            ['chinedu.okafor@example.com', 'Chinedu Okafor', 'central_midfielder', 'NG', 22],
            ['ousmane.camara@example.com', 'Ousmane Camara', 'striker', 'GN', 23],
        ];
        $applicants = [];
        foreach ($extraPlayers as [$email, $name, $position, $country, $age]) {
            $u = $this->user($email, $name, 'player');
            PlayerProfile::create([
                'user_id' => $u->id, 'name' => $name, 'position' => $position, 'strong_foot' => 'right',
                'date_of_birth' => now()->subYears($age)->subMonths(5)->toDateString(), 'height_cm' => 178,
                'origin_country' => $country, 'residence_country' => $country,
            ]);
            Media::create(['user_id' => $u->id, 'kind' => 'video', 'video_uid' => 'demo-'.Str::slug($name),
                'category' => 'highlights', 'title' => 'Highlights', 'visibility' => 'verified_clubs', 'duration_seconds' => 150]);
            $applicants[] = $u;
        }

        // ---- Coach --------------------------------------------------------
        $coach = $this->user('coach@example.com', 'Moussa Traoré', 'coach');
        CoachProfile::create([
            'user_id' => $coach->id, 'name' => 'Moussa Traoré', 'declared_licence' => 'CAF B',
            'speciality' => 'assistant_coach', 'languages' => ['fr', 'en'], 'availability' => 'Immediately',
            'date_of_birth' => now()->subYears(38)->toDateString(), 'origin_country' => 'ML', 'residence_country' => 'ML',
            'current_club' => 'Stade Malien (U19)', 'bio' => 'UEFA-style pressing, youth development.',
        ]);
        $this->coachDirectory();

        // ---- Clubs and offers (opportunities.png) --------------------------
        // [club, country, level, league, crest1, crest2, womens, role, position, type, ageMin, ageMax, requirement]
        // Deadline and "New" (published days ago) come from DemoDates::OFFERS, shared with demo:refresh-dates.
        $rows = [
            ['FC Rivière-Nord', 'BE', 'second_tier', null, '#c8102e', '#ffffff', false, 'player', 'attacking_midfielder', 'trial', 18, 23, null],
            ['Atlas Union FC', 'MA', 'second_tier', 'Botola 2', '#065f46', '#dc2626', false, 'player', 'attacking_midfielder', 'pro_contract', 19, 25, null],
            ['Académie Horizon', 'PT', 'academy', null, '#1d4ed8', '#ffc531', false, 'player', 'striker', 'academy_place', 16, 18, null],
            ['SK Nordvik', 'NO', 'third_tier', '2. divisjon', '#0f172a', '#e11d48', false, 'player', 'centre_back', 'pro_contract', 20, 26, null],
            ['EC Litoral', 'BR', 'third_tier', 'Série C', '#facc15', '#15803d', false, 'player', 'winger', 'trial', 18, 22, null],
            ['Union Saint-Clair', 'FR', 'fourth_tier', 'National 2', '#0b5d3b', '#ffffff', false, 'coach', 'assistant_coach', 'coaching_job', null, null, 'CAF B licence min.'],
            ['FC Lysa Féminines', 'FR', 'second_tier', null, '#7c3aed', '#ffffff', true, 'player', 'striker', 'trial', 18, 25, null],
            ['Al-Sahel SC', 'QA', 'second_tier', 'Qatari Second Division', '#7c2d12', '#fde68a', false, 'player', 'winger', 'pro_contract', 21, 28, null],
            ['Académie Horizon Féminine', 'PT', 'academy', null, '#1d4ed8', '#ffc531', true, 'player', 'midfielder', 'academy_place', 16, 18, null],
            ['Lakeshore United', 'US', 'third_tier', 'USL League One', '#0369a1', '#ffffff', false, 'player', 'goalkeeper', 'trial', 19, 25, null],
            ['Harbour City FC', 'AU', 'second_tier', 'NPL', '#1e3a8a', '#38bdf8', false, 'player', 'centre_back', 'pro_contract', 20, 28, null],
            ['Atlético Mareval', 'ES', 'fourth_tier', 'Segunda Federación', '#b91c1c', '#1e3a8a', false, 'coach', 'fitness_coach', 'coaching_job', null, null, 'Sports science degree or equiv.'],
            ['Simba Nova SC', 'TZ', 'second_tier', 'Championship', '#b91c1c', '#ffffff', false, 'coach', 'goalkeeping_coach', 'coaching_job', null, null, 'CAF C licence min.'],
        ];

        $offers = [];
        foreach ($rows as $i => [$name, $country, $level, $league, $c1, $c2, $womens, $role, $position, $type, $min, $max, $req]) {
            [, , , , $days, $newDaysAgo] = DemoDates::OFFERS[$name];
            $club = $this->verifiedClub($admin, $name, $country, $level, $league, $c1, $c2, $womens);
            $offers[$name] = $this->publishedOffer($club, [
                'role' => $role, 'position' => $position, 'type' => $type, 'country' => $country,
                'level' => $level, 'league' => $league, 'age_min' => $min, 'age_max' => $max,
                'requirement' => $req, 'is_womens' => $womens, 'deadline' => DemoDates::deadline($days)->toDateString(),
                'description' => $this->description($type, $name),
            ], $newDaysAgo !== null ? now()->subDays($newDaysAgo) : now()->subDays(10 + $i * 2));
        }

        // A verified club with no offer yet (mentioned in the notifications).
        $this->verifiedClub($admin, 'Kristall FK', 'LV', 'second_tier', 'Virslīga', '#0ea5e9', '#ffffff', false);

        // club@example.com manages FC Rivière-Nord.
        $clubUser = $this->user('club@example.com', 'Rivière-Nord recruitment', 'club');
        $riviere = Club::where('name', 'FC Rivière-Nord')->first();
        $riviere->members()->attach($clubUser->id, ['member_role' => 'owner']);
        ClubDocument::create([
            'club_id' => $riviere->id, 'type' => 'federation_registration',
            'file_path' => 'club-documents/demo-riviere-nord-federation.pdf', 'original_name' => 'affiliation-urbsfa.pdf',
            'uploaded_by' => $clubUser->id,
        ])->decide($admin, 'approved');

        // A club waiting for verification, with a draft offer it cannot publish yet.
        $pendingUser = $this->user('newclub@example.com', 'Étoile de Kribi staff', 'club');
        $pending = Club::create([
            'name' => 'Étoile de Kribi', 'country' => 'CM', 'city' => 'Kribi', 'federation' => 'FECAFOOT',
            'level' => 'second_tier', 'league' => 'Elite Two', 'crest_primary' => '#f59e0b', 'crest_secondary' => '#0f172a',
        ]);
        $pending->members()->attach($pendingUser->id, ['member_role' => 'owner']);
        ClubDocument::create([
            'club_id' => $pending->id, 'type' => 'federation_registration',
            'file_path' => 'club-documents/demo-etoile-kribi-fecafoot.pdf', 'original_name' => 'fecafoot-affiliation.pdf',
            'uploaded_by' => $pendingUser->id,
        ]);
        Offer::create([
            'club_id' => $pending->id, 'created_by' => $pendingUser->id, 'role' => 'player', 'position' => 'right_back',
            'type' => 'trial', 'country' => 'CM', 'level' => 'second_tier', 'league' => 'Elite Two', 'age_min' => 17, 'age_max' => 21,
            'deadline' => DemoDates::deadline(DemoDates::DRAFT[5])->toDateString(), 'free_trial_declared' => true,
            'description' => 'Open trial for right-backs, Kribi stadium.',
        ]); // stays "draft"

        // A reported offer: published, then reported for asking money -> hidden automatically.
        $scamClub = $this->verifiedClub($admin, 'Golden Coast Academy', 'GH', 'academy', null, '#ca8a04', '#14532d', false);
        $scamOffer = $this->publishedOffer($scamClub, [
            'role' => 'player', 'position' => 'striker', 'type' => 'trial', 'country' => 'GH', 'level' => 'academy',
            'age_min' => 16, 'age_max' => 20, 'deadline' => DemoDates::deadline(DemoDates::REPORTED_OFFER_DAYS)->toDateString(),
            'description' => 'European trial tour, visa guaranteed.',
        ], now()->subDays(3));
        Report::create([
            'reporter_id' => $yaya->id, 'is_anonymous' => true, 'type' => 'asks_for_money',
            'reportable_type' => $scamOffer->getMorphClass(), 'reportable_id' => $scamOffer->id,
            'description' => 'They asked for a 150,000 CFA "registration fee" by Western Union before the trial.',
        ]);

        // ---- Yaya's saved offer, applications, notifications ---------------
        $yaya->savedOffers()->attach($offers['FC Rivière-Nord']->id);

        $this->application($yaya, $offers['SK Nordvik'], 'I am a left-footed attacking midfielder who can also play deeper.', $yayaVideo,
            [['sent', 6], ['seen', 4]]);
        $this->application($yaya, $offers['Al-Sahel SC'], 'Ready to travel for a trial, highlights attached.', $yayaVideo,
            [['sent', 9], ['seen', 7], ['trial_offered', 2]]);

        // Applicants for club@example.com's dashboard.
        $statuses = [[['sent', 2]], [['sent', 4], ['seen', 3]], [['sent', 5], ['seen', 4], ['trial_offered', 1]], [['sent', 6], ['declined', 3]]];
        foreach ($applicants as $n => $player) {
            $this->application($player, $offers['FC Rivière-Nord'], 'I would love to join the trial.', $player->media()->first(), $statuses[$n], $clubUser);
        }

        $this->otherRoleAccounts();
        $this->virtualTrials();
        $this->wardVirtualTrial();
        $this->scholarships();
        $this->conversations();
        $this->talentSearch();
        $this->photographerDirectory();
        $this->communityPosts();
        $this->sponsorProgrammes();
        $this->sponsorConversation();
        $this->guardianInvitation();
        $this->newsAndScores();
        $this->trialDays();
        $this->womensFootball();
        $this->valueSettings();
        $this->comparePlayers();
        $this->freeAgents();
        $this->adminReports();
        $this->clubScholarships();
        $this->coachCareers();
        $this->sponsorTexts();
        $this->adminRequests();
        $this->careerChecks();
        $this->playerCard();
        $this->coachCv();
        $this->photographerPortfolio();
        $this->messageAttachment();
        $this->trialDayAttendance();
        $this->scholarshipReports();
        $this->womensScholarship();
        $this->womensSponsor();
        $this->contractBells();
        $this->clubDocumentFiles();

        $this->notification($yaya, 'new_match', ['percent' => 88, 'club' => 'Kristall FK', 'country' => 'LV'], now()->subMinutes(10));
        $this->notification($yaya, 'video_viewed', ['club' => 'SK Nordvik'], now()->subHours(3));
        $this->notification($yaya, 'trial_reminder', ['city' => 'Dakar', 'date' => now()->addDays(3)->toDateString()], now()->subDay());
    }

    /**
     * Network › Coaches: Moussa Traoré (coach@example.com) shown in the directory, available. Done once per profile:
     * the change is written to the audit log (actor "system", action COACH_LISTED_ACTION), and that row is the
     * "seeded once" marker (B71), so a later db:seed never undoes the coach's own choices, even hidden + "Not said".
     * A profile set before the marker existed (status chosen or already listed) only gets the marker.
     */
    private function coachDirectory(): void
    {
        $coach = User::where('email', 'coach@example.com')->first();
        if ($coach === null) {
            return;
        }
        $profile = $coach->coachProfile()->first() ?? new CoachProfile(['user_id' => $coach->id, 'name' => $coach->name]);
        if ($profile->exists && AuditLog::where('action', self::COACH_LISTED_ACTION)
            ->where('target_type', $profile->getMorphClass())->where('target_id', $profile->id)->exists()) {
            return;
        }
        if (! $profile->exists || ($profile->availability_status === null && ! $profile->listed)) {
            // Only empty fields are filled: anything the coach wrote stays.
            foreach ([
                'declared_licence' => 'CAF B', 'speciality' => 'assistant_coach', 'languages' => ['fr', 'en'],
                'availability' => 'Immediately', 'origin_country' => 'ML', 'residence_country' => 'ML',
                'current_club' => 'Stade Malien (U19)', 'bio' => 'UEFA-style pressing, youth development.',
            ] as $field => $value) {
                if (blank($profile->{$field})) {
                    $profile->{$field} = $value;
                }
            }
            $profile->date_of_birth ??= now()->subYears(38)->toDateString();
            $profile->availability_status = 'available';
            $profile->listed = true;
            $profile->save();
        }
        AuditLog::record(null, self::COACH_LISTED_ACTION, $profile);
    }

    /**
     * Network › For clubs (network_forclubs.png): seven more demo players from the prototype's talent search, men's or
     * women's football on the earlier demo players, and for FC Rivière-Nord (club@example.com) a shortlist, two
     * scouting notes, the prototype's three academy players and one trial invitation (sent through Messages to
     * Youssef El Idrissi). Done once: the audit-log row (actor "system", action TALENT_SEEDED_ACTION, target the club)
     * is the marker (as B71), so a later db:seed never undoes what the club or the players changed since.
     */
    private function talentSearch(): void
    {
        $club = Club::where('name', 'FC Rivière-Nord')->first();
        $clubUser = User::where('email', 'club@example.com')->first();
        if (! $club || ! $clubUser || AuditLog::where('action', self::TALENT_SEEDED_ACTION)
            ->where('target_type', $club->getMorphClass())->where('target_id', $club->id)->exists()) {
            return;
        }

        // [email, name, position, country of origin, age, foot, height, sex, second nationality, has a video]
        $rows = [
            ['aicha.kone@example.com', 'Aïcha Koné', 'striker', 'CI', 21, 'right', 168, 'female', 'FR', true],
            ['grace.wanjiru@example.com', 'Grace Wanjiru', 'midfielder', 'KE', 19, 'right', 165, 'female', null, true],
            ['youssef.elidrissi@example.com', 'Youssef El Idrissi', 'winger', 'MA', 20, 'left', 171, 'male', 'ES', true],
            ['jean.mukendi@example.com', 'Jean Mukendi', 'left_back', 'CD', 18, 'left', 176, 'male', 'BE', true],
            ['karim.haddad@example.com', 'Karim Haddad', 'winger', 'TN', 21, 'right', 175, 'male', 'FR', true],
            ['lungile.dlamini@example.com', 'Lungile Dlamini', 'goalkeeper', 'ZA', 22, 'right', 190, 'male', null, true],
            ['tendai.moyo@example.com', 'Tendai Moyo', 'goalkeeper', 'ZW', 24, 'right', 191, 'male', null, false],
        ];
        $players = [];
        foreach ($rows as [$email, $name, $position, $country, $age, $foot, $height, $sex, $second, $video]) {
            $u = User::where('email', $email)->first() ?? $this->user($email, $name, 'player');
            if (! $u->playerProfile()->exists()) {
                PlayerProfile::create([
                    'user_id' => $u->id, 'name' => $name, 'position' => $position, 'strong_foot' => $foot,
                    'date_of_birth' => now()->subYears($age)->subMonths(3)->toDateString(), 'height_cm' => $height,
                    'origin_country' => $country, 'second_nationality' => $second, 'residence_country' => $country, 'sex' => $sex,
                ]);
                if ($video) {
                    Media::create(['user_id' => $u->id, 'kind' => 'video', 'video_uid' => 'demo-'.Str::slug($name),
                        'category' => 'highlights', 'title' => 'Highlights', 'visibility' => 'verified_clubs', 'duration_seconds' => 160]);
                }
            }
            $players[$email] = $u;
        }

        // Men's or women's football on the earlier demo players, only where nobody chose yet (one by one, model rules).
        foreach (['awa.diallo@example.com' => 'female', 'test@example.com' => 'male', 'minor@example.com' => 'male', 'ward@example.com' => 'male',
            'samuel.owusu@example.com' => 'male', 'chinedu.okafor@example.com' => 'male', 'ousmane.camara@example.com' => 'male'] as $email => $sex) {
            $profile = User::where('email', $email)->first()?->playerProfile()->first();
            if ($profile && $profile->sex === null) {
                $profile->sex = $sex;
                $profile->save();
            }
        }

        // FC Rivière-Nord's private tools (the club writes in French, like its demo offers).
        $aicha = $players['aicha.kone@example.com'];
        $youssef = $players['youssef.elidrissi@example.com'];
        foreach ([$aicha, User::where('email', 'test@example.com')->first()] as $p) {
            if ($p) {
                ClubShortlist::firstOrCreate(['club_id' => $club->id, 'player_user_id' => $p->id], ['added_by' => $clubUser->id]);
            }
        }
        ScoutingNote::create(['club_id' => $club->id, 'player_user_id' => $aicha->id, 'author_id' => $clubUser->id, 'rating' => 5,
            'body' => 'Très explosive sur 20 mètres, finit des deux pieds. Demander la vidéo d\'un match complet.']);
        ScoutingNote::create(['club_id' => $club->id, 'player_user_id' => $youssef->id, 'author_id' => $clubUser->id, 'rating' => 4,
            'body' => 'Bonne première touche sous pression ; doit davantage revenir défendre.']);
        foreach ([['Ismaël Bamba', 'U17', 'Améliorer le pied faible', 60], ['Fatoumata Sylla', 'U15', 'Placement défensif', 35],
            ['Junior Ekane', 'U19', 'Préparation à un essai en Europe', 80]] as [$name, $category, $goal, $progress]) {
            AcademyPlayer::create(['club_id' => $club->id, 'name' => $name, 'category' => $category, 'goal' => $goal, 'progress' => $progress, 'added_by' => $clubUser->id]);
        }
        $date = today()->addDays(45);
        if ($club->isVerified() && ! TrialInvitation::blockReason($club, $youssef, $clubUser, $date)) {
            TrialInvitation::send($club, $youssef, $clubUser, $date,
                'Bonjour, notre club souhaite vous voir lors d\'un essai d\'une semaine. Le voyage et l\'hébergement sont pris en charge par le club.');
        }

        AuditLog::record(null, self::TALENT_SEEDED_ACTION, $club);
    }

    /**
     * Network › Photographers (network_photographers.png): the prototype's six studios, all declared (not checked), with
     * their starting rates; photographer@example.com is Studio Lagune Sport (his demo conversation with Yaya becomes a
     * booking request). Done once: the audit-log row (actor "system", action PHOTOGRAPHERS_SEEDED_ACTION) is the marker
     * (as B71), so a later db:seed never undoes what the photographers changed since (hidden, edited, erased).
     * A photographer who already filled in a profile keeps it.
     */
    private function photographerDirectory(): void
    {
        $main = User::where('email', 'photographer@example.com')->first();
        if ($main === null || AuditLog::where('action', self::PHOTOGRAPHERS_SEEDED_ACTION)->exists()) {
            return;
        }
        $studios = [
            ['photographer@example.com', 'Kwame Asante', 'en', 'Studio Lagune Sport', 'Abidjan', 'CI', ['full_match', 'highlights', 'photo_shoot'], 25000, 'XOF', 48],
            ['moussa.films@example.com', 'Moussa Ndiaye', 'fr', 'Moussa Films', 'Dakar', 'SN', ['full_match', 'highlights', 'drone'], 30000, 'XOF', 72],
            ['douala.pix@example.com', 'Jean-Paul Mbarga', 'fr', 'Douala Action Pix', 'Douala', 'CM', ['highlights', 'photo_shoot'], 20000, 'XAF', 48],
            ['kofi.lens@example.com', 'Kofi Boateng', 'en', 'Kofi Lens', 'Accra', 'GH', ['full_match', 'highlights'], 35000, 'XOF', 48],
            ['lagos.pitch@example.com', 'Chidi Eze', 'en', 'Lagos Pitch Media', 'Lagos', 'NG', ['full_match', 'highlights', 'drone'], 40000, 'XOF', 72],
            ['atlas.vision@example.com', 'Yassine Alaoui', 'fr', 'Atlas Sport Vision', 'Casablanca', 'MA', ['full_match', 'highlights', 'photo_shoot', 'drone'], 45000, 'XOF', 48],
        ];
        foreach ($studios as [$email, $person, $language, $studio, $city, $country, $services, $rate, $currency, $hours]) {
            $user = User::where('email', $email)->first() ?? $this->user($email, $person, 'photographer', $language);
            if (! $user->isPhotographer()) {
                continue;
            }
            PhotographerProfile::firstOrCreate(['user_id' => $user->id], [
                'name' => $studio, 'city' => $city, 'country' => $country, 'services' => $services,
                'rate_from' => $rate, 'rate_currency' => $currency, 'delivery_hours' => $hours, 'listed' => true,
            ]);
        }

        // Yaya's first message to the photographer (conversations()) is a booking request for a match in two weeks.
        $yaya = User::where('email', 'test@example.com')->first();
        $conversation = $yaya ? PhotoBooking::conversationFor($yaya, $main) : null;
        $first = $conversation?->messages()->where('user_id', $yaya->id)->orderBy('id')->first();
        if ($first && ! PhotoBooking::where('message_id', $first->id)->exists()) {
            PhotoBooking::create([
                'photographer_user_id' => $main->id, 'requester_user_id' => $yaya->id, 'service' => 'full_match',
                'match_date' => now()->addDays(14)->toDateString(), 'venue' => 'Abidjan',
                'conversation_id' => $conversation->id, 'message_id' => $first->id,
            ]);
        }

        AuditLog::record(null, self::PHOTOGRAPHERS_SEEDED_ACTION, $main);
    }

    /**
     * Network › Community (network_community.png): the prototype's four posts, by demo accounts (a coach, Académie
     * Horizon through academy@, two adult players), with a few likes from other demo accounts (real likes, so the
     * counts are smaller than in the design). Done once: the audit-log row (actor "system", action
     * COMMUNITY_SEEDED_ACTION) is the marker (as B71), so a later db:seed never brings back deleted posts or likes.
     */
    private function communityPosts(): void
    {
        if (AuditLog::where('action', self::COMMUNITY_SEEDED_ACTION)->exists()) {
            return;
        }
        $posts = [
            ['coach@example.com', 'tip', 'Before a trial, sleep well for the two nights before, not just the last one. Freshness shows on the pitch.', now()->subHours(2),
                ['test@example.com', 'awa.diallo@example.com', 'samuel.owusu@example.com', 'chinedu.okafor@example.com', 'scout@example.com']],
            ['academy@example.com', 'announcement', 'Our U19 virtual trial is open until 20 January, in the Virtual trials tab.', now()->subHours(5),
                ['test@example.com', 'awa.diallo@example.com', 'samuel.owusu@example.com', 'chinedu.okafor@example.com', 'ousmane.camara@example.com', 'coach@example.com', 'agent@example.com']],
            ['awa.diallo@example.com', 'result', "First start in the women's top flight this weekend. Thanks to my coach for the trust!", now()->subDays(5),
                ['test@example.com', 'samuel.owusu@example.com', 'chinedu.okafor@example.com', 'ousmane.camara@example.com', 'coach@example.com', 'club@example.com', 'photographer@example.com', 'scout@example.com']],
            ['samuel.owusu@example.com', 'question', 'Has anyone done a trial in Norway? How do you train there in winter?', now()->subDays(5)->subHours(3),
                ['test@example.com', 'coach@example.com']],
        ];
        $first = null;
        foreach ($posts as [$email, $category, $body, $at, $likers]) {
            $author = User::where('email', $email)->first();
            if ($author === null || CommunityPost::postBlockReason($author) !== null) {
                continue;
            }
            $post = CommunityPost::publish($author, $category, $body);
            $post->forceFill(['created_at' => $at, 'updated_at' => $at])->save();
            foreach (User::whereIn('email', $likers)->where('status', 'active')->get() as $liker) {
                $post->like($liker);
            }
            $first ??= $post;
        }

        AuditLog::record(null, self::COMMUNITY_SEEDED_ACTION, $first);
    }

    /**
     * Network › Sponsors (network_sponsors.png): three demo programmes (the design's brands, sponsor@example.com is
     * Sahel Telecom), all declared (not checked); Yaya applied to Sahel Telecom, and Akosua Mensah (guardian@) applied for
     * her son Kofi (ward@), so sponsor@ sees both kinds. Done once: the audit-log row (actor "system", action
     * SPONSORS_SEEDED_ACTION) is the marker (as B71), so a later db:seed never undoes what sponsors or players changed.
     */
    private function sponsorProgrammes(): void
    {
        $main = User::where('email', 'sponsor@example.com')->first();
        if ($main === null || AuditLog::where('action', self::SPONSORS_SEEDED_ACTION)->exists()) {
            return;
        }
        $programmes = [
            ['sponsor@example.com', 'Sahel Telecom', 'fr', 'Sahel Telecom', 'mobile_operator', 'SN', 'Free data bundle to upload your videos.'],
            ['atlas.sportswear@example.com', 'Atlas Sportswear', 'fr', 'Atlas Sportswear', 'kit_supplier', 'MA', 'Full kit for 20 young players each season.'],
            ['club100.diaspora@example.com', 'Club des 100 Diaspora', 'fr', 'Club des 100 Diaspora', 'diaspora_fund', 'FR', 'Free Player Pro plans for selected players.'],
        ];
        foreach ($programmes as [$email, $person, $language, $brand, $kind, $country, $offer]) {
            $user = User::where('email', $email)->first() ?? $this->user($email, $person, 'sponsor', $language);
            if (! $user->isSponsor()) {
                continue;
            }
            SponsorProfile::firstOrCreate(['user_id' => $user->id], [
                'name' => $brand, 'kind' => $kind, 'country' => $country, 'offer' => $offer, 'listed' => true,
            ]);
        }

        $profile = $main->sponsorProfile()->first();
        foreach ([['test@example.com', false, 3], ['guardian@example.com', true, 1]] as [$email, $forChild, $daysAgo]) {
            $applicant = User::where('email', $email)->first();
            if ($profile === null || $applicant === null || SponsorApplication::blockReason($applicant, $forChild) !== null
                || $profile->applications()->where('user_id', $applicant->id)->exists()) {
                continue;
            }
            $application = SponsorApplication::submit($profile, $applicant, $forChild);
            $at = now()->subDays($daysAgo);
            $application->forceFill(['created_at' => $at, 'updated_at' => $at])->save();
        }

        AuditLog::record(null, self::SPONSORS_SEEDED_ACTION, $main);
    }

    /**
     * Football › News and scores (football_newsandscores.png): the prototype's six headlines and four matches, written by
     * admin@ through the model methods (audit_log) and marked is_example, so the page shows them with an "Example" tag
     * (they are not real news or real scores). Done once: the audit-log row (actor "system", action NEWS_SEEDED_ACTION)
     * is the marker (as B71), so a later db:seed never brings back an example an admin hid or removed. Times relative to
     * now (DemoDates::NEWS / MATCHES); demo:refresh-dates keeps them there on the test site.
     */
    private function newsAndScores(): void
    {
        $admin = User::where('email', 'admin@example.com')->first();
        if ($admin === null || ! $admin->isAdmin() || AuditLog::where('action', self::NEWS_SEEDED_ACTION)->exists()) {
            return;
        }
        $first = null;
        foreach (self::NEWS_EXAMPLES as [$category, $texts]) {
            [$title, $summary] = $texts['en'];
            $translations = [];
            foreach ($texts as $locale => [$t, $s]) {
                if ($locale !== 'en') {
                    $translations[$locale] = ['title' => $t, 'summary' => $s];
                }
            }
            $article = NewsArticle::write($admin, [
                'category' => $category, 'language' => 'en', 'title' => $title, 'summary' => $summary, 'translations' => $translations,
            ], publish: true);
            $article->forceFill(['is_example' => true, 'published_at' => now()->subHours(DemoDates::NEWS[$title])])->save();
            $first ??= $article;
        }
        foreach (DemoDates::MATCHES as $teams => [$status, $home, $away, $minute, $minutes]) {
            [$homeTeam, $awayTeam] = explode('|', $teams);
            $match = FootballMatch::enter($admin, [
                'home_team' => $homeTeam, 'away_team' => $awayTeam, 'status' => $status, 'home_score' => $home, 'away_score' => $away,
                'minute' => $minute, 'kickoff_at' => DemoDates::exampleKickoff($minutes)->toIso8601String(),
            ]);
            $match->forceFill(['is_example' => true])->save();
        }

        AuditLog::record(null, self::NEWS_SEEDED_ACTION, $first);
    }

    /**
     * Football › Trial days (football_trialdays.png): the prototype's three verified events (the paid and the "guaranteed"
     * ones are not seeded: the rules refuse them), marked is_example ("Example" tag). ward@ (15, consented guardian) is
     * registered for Académie Horizon's Dakar day (guardian@ gets the copy bell; academy@ sees him); awa.diallo@ and
     * samuel.owusu@ for FC Rivière-Nord's Abidjan day (club@ sees them). test@ (21) is left free to register, and is
     * outside the Dakar age range (Q16). Saved through the model, so the publishing rules run. Done once: the audit-log
     * row (actor "system", action TRIAL_DAYS_SEEDED_ACTION) is the marker (as B71), so a later db:seed never brings back
     * an event a club cancelled or a registration a player withdrew. Dates: DemoDates::TRIAL_DAYS (demo:refresh-dates).
     */
    private function trialDays(): void
    {
        if (AuditLog::where('action', self::TRIAL_DAYS_SEEDED_ACTION)->exists()) {
            return;
        }
        $descriptions = [
            'U17–U21 trial day' => "Morning: warm-up, sprints and small-sided games.\nAfternoon: 11-a-side matches watched by the academy's coaches.\nBring boots, shin pads and water.",
            'Pro player trial day' => "Two training sessions and a match in front of the club's recruitment team.\nBring boots and shin pads.",
            'Goalkeeper camp' => "Half-day session with our goalkeeping coach: handling, diving, distribution and one-on-ones.\nBring gloves and boots.",
        ];
        $first = null;
        foreach (DemoDates::TRIAL_DAYS as $title => [$clubName, $clubCountry, $country, $city, $days, $time, $position, $min, $max, $places]) {
            if (! isset($descriptions[$title])) {
                continue; // added by another block (the women's football trial day: womensFootball())
            }
            $club = Club::where('name', $clubName)->where('country', $clubCountry)->where('verification_status', 'verified')->first();
            if (! $club) {
                continue;
            }
            $day = new TrialDay([
                'club_id' => $club->id, 'title' => $title, 'city' => $city, 'country' => $country, 'event_date' => DemoDates::deadline($days)->toDateString(),
                'start_time' => $time, 'position' => $position, 'age_min' => $min, 'age_max' => $max, 'capacity' => $places,
                'description' => $descriptions[$title], 'free_trial_declared' => true,
            ]);
            $day->created_by = $club->members()->first()?->id;
            $day->is_example = true;
            $day->save();
            $first ??= $day;
        }
        $registrations = ['U17–U21 trial day' => ['ward@example.com'], 'Pro player trial day' => ['awa.diallo@example.com', 'samuel.owusu@example.com']];
        foreach ($registrations as $title => $emails) {
            $day = TrialDay::where('is_example', true)->where('title', $title)->first();
            foreach ($emails as $email) {
                $player = User::where('email', $email)->first();
                if ($day && $player && $player->trialDayBlockReason($day) === null) {
                    TrialDayRegistration::register($player, $day);
                }
            }
        }

        AuditLog::record(null, self::TRIAL_DAYS_SEEDED_ACTION, $first);
    }

    /**
     * Football › Women's football: the prototype's women's football coach (Salma Benjelloun, Morocco, CAF B declared,
     * listed on Network › Coaches, "I coach in women's football") and one example women's football trial day by
     * FC Lysa Féminines (tagged "Example", kept ahead by demo:refresh-dates). Offers (FC Lysa Féminines, Académie
     * Horizon Féminine) and players (Aïcha Koné, Grace Wanjiru, Awa Diallo) are already in the demo data. Done once
     * (marker row WOMENS_SEEDED_ACTION), so later changes by the coach or the club are kept.
     */
    private function womensFootball(): void
    {
        if (AuditLog::where('action', self::WOMENS_SEEDED_ACTION)->exists()) {
            return;
        }

        $salma = User::where('email', 'salma.benjelloun@example.com')->first() ?? $this->user('salma.benjelloun@example.com', 'Salma Benjelloun', 'coach');
        $profile = $salma->isCoach() ? ($salma->coachProfile()->first() ?? CoachProfile::create([
            'user_id' => $salma->id, 'name' => 'Salma Benjelloun', 'declared_licence' => 'CAF B', 'speciality' => 'head_coach',
            'languages' => ['ar', 'fr'], 'availability' => 'From next season', 'availability_status' => 'available',
            'date_of_birth' => now()->subYears(34)->toDateString(), 'origin_country' => 'MA', 'residence_country' => 'MA',
            'current_club' => 'Académie Atlas Féminine (U19)', 'bio' => 'Women\'s football: youth development and pressing.',
            'listed' => true, 'womens_football' => true,
        ])) : null;

        $title = DemoDates::WOMENS_TRIAL_DAY;
        [$clubName, $clubCountry, $country, $city, $days, $time, $position, $min, $max, $places] = DemoDates::TRIAL_DAYS[$title];
        $club = Club::where('name', $clubName)->where('country', $clubCountry)->where('verification_status', 'verified')->first();
        $day = null;
        if ($club && ! TrialDay::where('is_example', true)->where('title', $title)->where('club_id', $club->id)->exists()) {
            $day = new TrialDay([
                'club_id' => $club->id, 'title' => $title, 'city' => $city, 'country' => $country,
                'event_date' => DemoDates::deadline($days)->toDateString(), 'start_time' => $time, 'position' => $position,
                'age_min' => $min, 'age_max' => $max, 'capacity' => $places, 'is_womens' => true, 'free_trial_declared' => true,
                'description' => "Morning: technical drills and sprints.\nAfternoon: 11-a-side matches watched by the club's women's team staff.\nBring boots, shin pads and water.",
            ]);
            $day->created_by = $club->members()->first()?->id;
            $day->is_example = true;
            $day->save();
        }

        AuditLog::record(null, self::WOMENS_SEEDED_ACTION, $day ?? $profile);
    }

    /**
     * Data › My estimated value: the prototype's settings for Yaya Kouamé (test@example.com: African second tier, 75 %
     * playing time, 12 months left), so his page shows a full estimate (age, goals + assists and checks come from his
     * passport and career). Kofi Mensah (ward@example.com, 15) gets a league level and playing time, so his parent
     * (guardian@example.com) sees his estimate without a price. Done once (marker row VALUE_SEEDED_ACTION): the players'
     * later changes are kept, and a setting they clear is not brought back.
     */
    private function valueSettings(): void
    {
        if (AuditLog::where('action', self::VALUE_SEEDED_ACTION)->exists()) {
            return;
        }
        $done = null;
        foreach ([
            'test@example.com' => ['league_level' => 'african_second_tier', 'playing_time_pct' => 75, 'contract_months' => 12],
            'ward@example.com' => ['league_level' => 'local_amateur', 'playing_time_pct' => 90, 'contract_months' => null],
        ] as $email => $values) {
            $player = User::where('email', $email)->where('role', 'player')->first();
            if (! $player || ValueSetting::where('user_id', $player->id)->exists()) {
                continue;
            }
            $done = ValueSetting::create(['user_id' => $player->id, ...$values,
                'contract_set_on' => $values['contract_months'] === null ? null : today()]);
        }

        AuditLog::record(null, self::VALUE_SEEDED_ACTION, $done);
    }

    /**
     * Data › Compare players (data_compareplayers.png): so club@example.com's comparison of its shortlist shows real
     * rows. Yaya Kouamé (test@) chooses to show his months left (12, from valueSettings()) to clubs; Aïcha Koné gets
     * 18 months shown and a declared 2025 season; Youssef El Idrissi 0 months shown (free agent) and a 2025 season
     * checked at a trial day. Only where the player has no setting / no career entry yet. Done once (marker row
     * COMPARE_SEEDED_ACTION): a player who later hides the contract or deletes the season keeps it that way.
     */
    private function comparePlayers(): void
    {
        if (AuditLog::where('action', self::COMPARE_SEEDED_ACTION)->exists()) {
            return;
        }
        $done = null;
        $yaya = User::where('email', 'test@example.com')->where('role', 'player')->first();
        $settings = $yaya ? ValueSetting::where('user_id', $yaya->id)->first() : null;
        if ($settings && ! $settings->contract_visible_to_clubs) {
            $settings->update(['contract_visible_to_clubs' => true]);
            $done = $settings;
        }

        // [email, months left shown to clubs, [year, club, matches, goals, assists, check level]]
        foreach ([
            ['aicha.kone@example.com', 18, [2025, 'AS Lagune Féminines', 16, 11, 4, 'declared']],
            ['youssef.elidrissi@example.com', 0, [2025, 'Atlas Espoirs FC', 20, 6, 8, 'trial_day']],
        ] as [$email, $months, [$year, $clubName, $matches, $goals, $assists, $level]]) {
            $player = User::where('email', $email)->where('role', 'player')->first();
            $profile = $player?->playerProfile()->first();
            if (! $player || ! $profile) {
                continue;
            }
            if (! ValueSetting::where('user_id', $player->id)->exists()) {
                $done = ValueSetting::create(['user_id' => $player->id, 'contract_months' => $months, 'contract_set_on' => today(),
                    'contract_visible_to_clubs' => true]);
            }
            if (! $profile->careerEntries()->exists()) {
                $this->career($profile, $year, 'season', $clubName, $matches, $goals, $assists, $level);
            }
        }

        AuditLog::record(null, self::COMPARE_SEEDED_ACTION, $done);
    }

    /**
     * Data › Free agents (data_freeagents.png): nine demo players declare their contract status (shown to verified
     * clubs) and name their club on a 2025 season in My career; for eight of them that verified demo club confirmed it
     * (no staff member: decided_by null, audit rows without actor). Jean Mukendi's status waits for FC Rivière-Nord,
     * so club@example.com has one line to confirm or reject; Grace Wanjiru joins club@'s shortlist. Yaya, Aïcha and
     * Youssef keep their clubs that are not on Contactfoot (not listed: test@ sees why). Only for players without value
     * settings and career entries yet. Done once (marker row FREE_AGENTS_SEEDED_ACTION): later changes by players or
     * clubs are kept. Declared a few days ago, so the counts down start now (demo:refresh-dates does not move them, B134).
     */
    private function freeAgents(): void
    {
        if (AuditLog::where('action', self::FREE_AGENTS_SEEDED_ACTION)->exists()) {
            return;
        }
        $done = null;
        // [email, club named on the 2025 season, months left (0 = free agent), declared days ago, confirmed by the club,
        //  [matches, goals, assists]]
        foreach ([
            ['grace.wanjiru@example.com', 'FC Lysa Féminines', 0, 12, true, [21, 4, 7]],
            ['tendai.moyo@example.com', 'Simba Nova SC', 0, 20, true, [26, 0, 0]],
            ['chinedu.okafor@example.com', 'Kristall FK', 2, 9, true, [24, 3, 5]],
            ['samuel.owusu@example.com', 'SK Nordvik', 4, 15, true, [19, 5, 6]],
            ['lungile.dlamini@example.com', 'Harbour City FC', 5, 6, true, [22, 0, 0]],
            ['ousmane.camara@example.com', 'Al-Sahel SC', 9, 21, true, [23, 11, 3]],
            ['awa.diallo@example.com', 'FC Lysa Féminines', 11, 25, true, [18, 7, 5]],
            ['karim.haddad@example.com', 'Atlas Union FC', 30, 18, true, [25, 6, 9]],
            ['jean.mukendi@example.com', 'FC Rivière-Nord', 24, 3, false, [17, 1, 4]],
        ] as [$email, $clubName, $months, $daysAgo, $confirmed, [$matches, $goals, $assists]]) {
            $player = User::where('email', $email)->where('role', 'player')->first();
            $profile = $player?->playerProfile()->first();
            $club = Club::where('name', $clubName)->where('verification_status', 'verified')->first();
            if (! $player || ! $profile || ! $club || ValueSetting::where('user_id', $player->id)->exists()
                || $profile->careerEntries()->exists()) {
                continue;
            }
            $this->career($profile, 2025, 'season', $clubName, $matches, $goals, $assists, 'declared');
            $settings = new ValueSetting(['user_id' => $player->id, 'contract_months' => $months,
                'contract_set_on' => today()->subDays($daysAgo), 'contract_visible_to_clubs' => true]);
            // Statuses the demo clubs already confirmed: no "waiting for your confirmation" bell (ContractBells); Jean's
            // gets one (club@).
            if ($confirmed) {
                $settings->contract_bell_sent_for = $club->id.'|'.$months.'|'.today()->subDays($daysAgo)->toDateString();
            }
            $settings->save();
            $done = $settings;
            if ($confirmed) {
                $decision = ContractConfirmation::decide($club, $player, $settings, ContractConfirmation::CONFIRMED, null);
                $decision->forceFill(['decided_at' => now()->subDays(max(0, $daysAgo - 2))])->save();
            }
        }

        $club = Club::where('name', 'FC Rivière-Nord')->first();
        $clubUser = User::where('email', 'club@example.com')->first();
        $grace = User::where('email', 'grace.wanjiru@example.com')->where('role', 'player')->first();
        if ($club && $clubUser && $grace) {
            ClubShortlist::firstOrCreate(['club_id' => $club->id, 'player_user_id' => $grace->id], ['added_by' => $clubUser->id]);
        }

        AuditLog::record(null, self::FREE_AGENTS_SEEDED_ACTION, $done);
    }

    /**
     * My space › Scholarships for clubs (decisions.md 2026-12-23): FC Rivière-Nord (club@example.com) and Académie
     * Horizon (academy@example.com) each post one demo scholarship with a made-up university (is_demo: "Example" tag),
     * saved through the model so the listing rules run (verified club, no-money declaration, texts checked).
     * awa.diallo@ (20) and samuel.owusu@ (19) track Maple Crest University, so club@ sees "Tracked by 2 players";
     * Silver Pine College is not tracked yet, and test@ is left free to track both. Done once (marker row
     * CLUB_SCHOLARSHIPS_SEEDED_ACTION): a scholarship a club closed or a line a player removed never comes back.
     * Deadlines: DemoDates::CLUB_SCHOLARSHIPS (moved ahead by demo:refresh-dates).
     */
    private function clubScholarships(): void
    {
        if (AuditLog::where('action', self::CLUB_SCHOLARSHIPS_SEEDED_ACTION)->exists()) {
            return;
        }
        // institution => [level, funding, age min, age max, about, how to apply]
        $texts = [
            'Maple Crest University' => ['u_sports', 'full', 18, 22,
                'One full scholarship (tuition, housing and meals) for a goalkeeper or centre-back joining the 2027 intake. Our coaches have followed the university\'s soccer programme for years.',
                'Apply on the university\'s official website before the deadline and name FC Rivière-Nord as your club in the athletics form.'],
            'Silver Pine College' => ['njcaa', 'partial', 17, 20,
                'A partial scholarship for a winger or a striker of our academy teams, for the autumn 2027 season.',
                'Apply on the college\'s official website before the deadline and name Académie Horizon as your academy.'],
        ];
        $first = null;
        foreach (DemoDates::CLUB_SCHOLARSHIPS as $institution => [$clubName, $clubCountry, $days]) {
            $club = Club::where('name', $clubName)->where('country', $clubCountry)->where('verification_status', 'verified')->first();
            if (! $club || ! isset($texts[$institution])) {
                continue;
            }
            [$level, $funding, $min, $max, $about, $howToApply] = $texts[$institution];
            $scholarship = new Scholarship([
                'club_id' => $club->id, 'institution' => $institution, 'country' => Scholarship::LEVEL_COUNTRIES[$level],
                'level' => $level, 'funding' => $funding, 'deadline' => DemoDates::deadline($days)->toDateString(),
                'age_min' => $min, 'age_max' => $max, 'description' => $about, 'how_to_apply' => $howToApply, 'free_declared' => true,
            ]);
            $scholarship->is_demo = true;
            $scholarship->save(); // the saving hook checks the listing rules
            $first ??= $scholarship;
        }

        $maple = Scholarship::where('is_demo', true)->where('institution', 'Maple Crest University')->whereNotNull('club_id')->first();
        foreach (['awa.diallo@example.com', 'samuel.owusu@example.com'] as $email) {
            $player = User::where('email', $email)->first();
            if ($maple && $player && $player->scholarshipBlockReason($maple) === null) {
                $player->scholarshipApplications()->create(['scholarship_id' => $maple->id, 'institution' => $maple->institution,
                    'level' => $maple->level, 'deadline' => $maple->deadline->toDateString()]);
            }
        }

        AuditLog::record(null, self::CLUB_SCHOLARSHIPS_SEEDED_ACTION, $first);
    }

    /**
     * My career for coaches (decisions.md 2026-12-24): Moussa Traoré (coach@example.com, 3 entries, assistant coach of
     * Stade Malien's U19 now) and Salma Benjelloun (salma.benjelloun@example.com, 2 entries, head coach of Académie Atlas
     * Féminine's U19 now), declared, shown on Network › Coaches with their listed passports. Saved through the model (texts
     * cleaned and checked). Only for a coach with no career entry yet. Done once (marker row COACH_CAREERS_SEEDED_ACTION):
     * an entry a coach changed or deleted never comes back.
     */
    private function coachCareers(): void
    {
        if (AuditLog::where('action', self::COACH_CAREERS_SEEDED_ACTION)->exists()) {
            return;
        }
        $first = null;
        foreach (self::COACH_CAREERS as $email => $entries) {
            $profile = User::where('email', $email)->where('role', 'coach')->first()?->coachProfile()->first();
            if ($profile === null || $profile->careerEntries()->exists()) {
                continue;
            }
            foreach ($entries as [$from, $to, $current, $club, $role, $team, $ageGroup, $country, $level, $achievements]) {
                $entry = $profile->careerEntries()->create([
                    'start_year' => $from, 'end_year' => $to, 'is_current' => $current, 'club_name' => $club, 'role' => $role,
                    'team_category' => $team, 'age_group' => $ageGroup, 'country' => $country, 'level' => $level,
                    'achievements' => $achievements,
                ]);
                $first ??= $entry;
            }
        }

        AuditLog::record(null, self::COACH_CAREERS_SEEDED_ACTION, $first);
    }

    /** One account per extra "I am" role; academy@ manages the verified Académie Horizon. Safe to run twice. */
    private function otherRoleAccounts(): void
    {
        $academy = $this->user('academy@example.com', 'Académie Horizon staff', 'academy', 'pt');
        Club::where('name', 'Académie Horizon')->first()?->members()->syncWithoutDetaching([$academy->id => ['member_role' => 'owner']]);

        $agent = $this->user('agent@example.com', 'Karim Benali', 'agent');
        // Network › Licensed agents: Karim's directory profile (declared, licence not checked). Created once, so the
        // agent's own later edits are kept.
        AgentProfile::firstOrCreate(['user_id' => $agent->id], [
            'country' => 'MA',
            'work_countries' => ['ES'],
            'languages' => ['ar', 'fr', 'es'],
            'licence_number' => 'DEMO-0001', // demo account: not a real licence number
            'licence_body' => 'FIFA',
            'specialities' => 'LaLiga, Segunda and Gulf clubs',
            'represents_minors' => true,
        ]);
        $this->user('scout@example.com', 'Lena Hoffmann', 'scout', 'de');
        $this->user('photographer@example.com', 'Kwame Asante', 'photographer', 'en');
        $this->user('sponsor@example.com', 'Sahel Telecom', 'sponsor');
    }

    /**
     * Virtual trials from myspace_virtualtrials.png, posted by verified clubs; two players have sent the
     * FC Rivière-Nord trial (club@example.com reviews them). test@example.com has none yet, to try the flow.
     * Safe to run on a database seeded before virtual trials existed (skipped when any trial exists).
     */
    private function virtualTrials(): void
    {
        if (VirtualTrial::exists()) {
            return;
        }
        $club = fn (string $name) => Club::where('name', $name)->where('verification_status', 'verified')->first();
        $rows = [
            ['Académie Horizon', null, 15, 19, ['sprint', 'slalom', 'wall_passes', 'shots']],
            ['FC Rivière-Nord', 'striker', 18, 23, ['sprint', 'shots', 'wall_passes', 'juggling']],
            ['Lakeshore United', 'goalkeeper', 18, 25, ['diving_saves', 'reflexes', 'distribution', 'sprint']],
        ];
        $trials = [];
        foreach ($rows as [$name, $position, $min, $max, $drills]) {
            [$country, $title, $days] = DemoDates::TRIALS[$name]; // shared with demo:refresh-dates
            if (! $c = $club($name)) {
                continue;
            }
            $trials[$name] = VirtualTrial::create([
                'club_id' => $c->id, 'created_by' => $c->members()->first()?->id, 'title' => $title, 'position' => $position,
                'country' => $country, 'age_min' => $min, 'age_max' => $max, 'drills' => $drills,
                'deadline' => DemoDates::deadline($days)->toDateString(), 'free_trial_declared' => true,
            ]);
        }
        $riviere = $trials['FC Rivière-Nord'] ?? null;
        if (! $riviere) {
            return;
        }
        // [player email, status set by the club]
        foreach ([['ousmane.camara@example.com', 'shortlisted'], ['awa.diallo@example.com', 'seen'], ['samuel.owusu@example.com', null]] as [$email, $status]) {
            $player = User::where('email', $email)->first();
            if (! $player || $player->trialBlockReason($riviere)) {
                continue;
            }
            $submission = VirtualTrialSubmission::draftFor($player, $riviere);
            foreach ($riviere->drills as $drill) {
                $media = Media::create(['user_id' => $player->id, 'kind' => 'video', 'video_uid' => 'demo-trial-'.Str::slug($player->name).'-'.$drill,
                    'category' => 'skills', 'title' => 'Virtual trial: '.str_replace('_', ' ', $drill), 'visibility' => 'verified_clubs', 'duration_seconds' => 40]);
                $submission->attach($drill, $media);
            }
            $submission->send();
            if ($status) {
                $submission->review($status);
            }
        }
    }

    /** Marker row of wardVirtualTrial(): done once. */
    public const WARD_VIRTUAL_TRIAL_SEEDED_ACTION = 'demo.ward_virtual_trial';

    /**
     * Virtual trials follow-ups (decisions.md 2026-12-31): Kofi Mensah (ward@example.com, 15, consented guardian) sent
     * Académie Horizon's virtual trial (ages 15–19) and academy@ shortlisted it, so his parent Akosua (guardian@) sees it
     * under "Kofi Mensah's virtual trials" (and got the copy bell). Done once (marker row): what the club or the player
     * changed later never comes back. Skipped when the trial or the rules don't allow it.
     */
    private function wardVirtualTrial(): void
    {
        if (AuditLog::where('action', self::WARD_VIRTUAL_TRIAL_SEEDED_ACTION)->exists()) {
            return;
        }
        $ward = User::where('email', 'ward@example.com')->where('role', 'player')->first();
        $trial = VirtualTrial::whereHas('club', fn ($q) => $q->where('name', 'Académie Horizon'))->where('status', 'published')->orderBy('id')->first();
        if (! $ward || ! $trial || $ward->trialBlockReason($trial) !== null
            || VirtualTrialSubmission::where('virtual_trial_id', $trial->id)->where('user_id', $ward->id)->exists()) {
            return;
        }
        $submission = VirtualTrialSubmission::draftFor($ward, $trial);
        foreach ($trial->drills as $drill) {
            // A minor's video: never public (Media forces verified_clubs for under-18s).
            $media = Media::create(['user_id' => $ward->id, 'kind' => 'video', 'video_uid' => 'demo-trial-kofi-mensah-'.$drill,
                'category' => 'skills', 'title' => 'Virtual trial: '.str_replace('_', ' ', $drill), 'visibility' => 'verified_clubs', 'duration_seconds' => 35]);
            $submission->attach($drill, $media);
        }
        $submission->send();
        $submission->review('shortlisted');
        AuditLog::record(null, self::WARD_VIRTUAL_TRIAL_SEEDED_ACTION, $submission);
    }

    /**
     * The three demo universities of the prototype (myspace_scholarship.png), deadlines from DemoDates; the page says
     * they are demo universities (is_demo). test@example.com tracks the first one, status "Application sent".
     * Safe to run on a database seeded before scholarships existed (skipped when any demo scholarship exists).
     */
    private function scholarships(): void
    {
        if (Scholarship::where('is_demo', true)->exists()) {
            return;
        }
        $rows = [
            ['Lakeshore State University', 'US', 'ncaa_d2', 'partial'],
            ['Prairie Valley College', 'US', 'njcaa', 'full'],
            ['Northern Lakes University', 'CA', 'u_sports', 'partial'],
        ];
        $created = [];
        foreach ($rows as [$institution, $country, $level, $funding]) {
            $deadline = DemoDates::deadline(DemoDates::SCHOLARSHIPS[$institution])->toDateString(); // shared with demo:refresh-dates
            $created[] = Scholarship::create(['institution' => $institution, 'country' => $country, 'level' => $level,
                'funding' => $funding, 'deadline' => $deadline, 'is_demo' => true]);
        }
        $yaya = User::where('email', 'test@example.com')->first();
        if ($yaya && $yaya->scholarshipBlockReason($created[0]) === null) {
            $yaya->scholarshipApplications()->create(['scholarship_id' => $created[0]->id, 'institution' => $created[0]->institution,
                'level' => $created[0]->level, 'deadline' => $created[0]->deadline->toDateString(), 'status' => 'sent']);
        }
    }

    /**
     * Demo conversations (myspace_messages.png), written through the same rules as the site: an agent and a
     * photographer talk with test@example.com; FC Rivière-Nord (club@example.com) writes to test@, to Awa Diallo
     * about her application, to Ousmane Camara about his virtual trial, and to Kofi (ward@example.com, 15), whose
     * guardian@example.com gets a read-only copy. Skipped when any conversation exists (then only the bells of
     * conversations already read are marked read: older seeds left club@'s bell for Awa's reply, B51).
     */
    private function conversations(): void
    {
        if (Conversation::exists()) {
            $this->readBellsOfReadConversations();

            return;
        }
        $u = fn (string $email) => User::where('email', $email)->first();
        $yaya = $u('test@example.com');
        $riviere = Club::where('name', 'FC Rivière-Nord')->first();
        $clubUser = $u('club@example.com');
        if (! $yaya || ! $riviere || ! $clubUser) {
            return;
        }

        if (($agent = $u('agent@example.com')) && ! Conversation::directBlockReason($agent, $yaya)) {
            $this->say(Conversation::openDirect($agent, $yaya), $agent, 'Hello Yaya, I watched your video. Could you send me your season stats?', 60);
        }
        if (($photo = $u('photographer@example.com')) && ! Conversation::directBlockReason($yaya, $photo)) {
            $c = Conversation::openDirect($yaya, $photo);
            $this->say($c, $yaya, "Hello, I'd like my next match filmed and a 3-minute highlights video edited for my Contactfoot profile.", 26 * 60);
            $this->say($c, $photo, 'Yes, quote sent: 25,000 F for the full match.', 20 * 60);
            $c->markReadFor($yaya); // also marks its bell read
        }
        if (! Conversation::clubBlockReason($riviere, $yaya, $clubUser)) {
            $this->say(Conversation::openWithClub($riviere, $yaya, $clubUser), $clubUser,
                'Hello Yaya, we saw your Contactfoot passport. Our trial for attacking midfielders closes soon: you can apply on the Opportunities page.', 150);
        }
        $awa = $u('awa.diallo@example.com');
        $application = $awa ? Application::where('user_id', $awa->id)->whereHas('offer', fn ($q) => $q->where('club_id', $riviere->id))->first() : null;
        if ($application && ! Conversation::clubBlockReason($riviere, $awa, $clubUser)) {
            $c = Conversation::openWithClub($riviere, $awa, $clubUser, $application);
            $this->say($c, $clubUser, 'Hello Awa, thank you for your application. Which dates would suit you for the trial?', 3 * 24 * 60);
            $this->say($c, $awa, 'Hello, any date after the 10th works for me. Thank you!', 2 * 24 * 60);
            $c->markReadFor($clubUser);
        }
        $ousmane = $u('ousmane.camara@example.com');
        $submission = $ousmane ? VirtualTrialSubmission::where('user_id', $ousmane->id)->where('status', '!=', 'draft')->first() : null;
        if ($submission && $submission->trial?->club_id === $riviere->id && ! Conversation::clubBlockReason($riviere, $ousmane, $clubUser)) {
            $this->say(Conversation::openWithClub($riviere, $ousmane, $clubUser, $submission), $clubUser,
                'Well done Ousmane, you are on our shortlist. Our coach will call you this week through Contactfoot.', 24 * 60);
        }
        if (($ward = $u('ward@example.com')) && ! Conversation::clubBlockReason($riviere, $ward, $clubUser)) {
            $c = Conversation::openWithClub($riviere, $ward, $clubUser);
            $this->say($c, $clubUser, 'Hello Kofi, our youth coach liked your skills video. We would like to talk with you and your parent about a trial.', 5 * 60);
            $this->say($c, $ward, 'Thank you! My mother reads our messages too.', 4 * 60);
        }
        // Those who replied had read the conversation: no bell left for it (B53), as after a later db:seed.
        $this->readBellsOfReadConversations();
    }

    /**
     * Network › Sponsors: Sahel Telecom (sponsor@example.com) answers Yaya's (test@example.com) application for himself
     * through the sponsor's "Message" button (messages.contact: directBlockReason + openDirect, so all Messages rules
     * apply), and Yaya replies. Never with guardian@ or her child. Done once: the audit-log row (actor "system", action
     * SPONSOR_CONVERSATION_ACTION) is the marker (as B71), also on databases where demo.sponsors already exists, so a
     * later db:seed never brings back a withdrawn application's conversation or adds to one the users started.
     */
    private function sponsorConversation(): void
    {
        $sponsor = User::where('email', 'sponsor@example.com')->first();
        $yaya = User::where('email', 'test@example.com')->first();
        if ($sponsor === null || $yaya === null || AuditLog::where('action', self::SPONSOR_CONVERSATION_ACTION)->exists()) {
            return;
        }
        $profile = $sponsor->isSponsor() ? $sponsor->sponsorProfile()->first() : null;
        $application = $profile?->applications()->where('user_id', $yaya->id)->where('for_child', false)->first();
        $alreadyTalking = Conversation::whereNull('club_id')->whereNull('context_type')
            ->whereHas('participants', fn ($q) => $q->where('user_id', $sponsor->id))
            ->whereHas('participants', fn ($q) => $q->where('user_id', $yaya->id))->exists();
        if ($application !== null && ! $alreadyTalking && Conversation::directBlockReason($sponsor, $yaya) === null) {
            $c = Conversation::openDirect($sponsor, $yaya);
            $this->say($c, $sponsor, 'Hello Yaya, thank you for applying to our programme. We liked your highlights video. Which club do you play for this season?', 2 * 24 * 60);
            $c->markReadFor($yaya); // he read it before replying: no bell left for it (B53)
            $this->say($c, $yaya, 'Hello, thank you! I play for ASC Bouaké in the Ivorian Ligue 2. The data bundle would help me upload a video after every match.', 2 * 24 * 60 - 90);
            $this->say($c, $sponsor, 'Great. We are adding you to the January group of the programme and will confirm here on Contactfoot.', 6 * 60);
            $c->markReadFor($sponsor); // also marks its bell read
        }

        AuditLog::record(null, self::SPONSOR_CONVERSATION_ACTION, $application ?? $sponsor);
    }

    /**
     * Guardian link (Q20): Ibrahima Sow (minor@, 16, no guardian yet) has asked his mother Aminata Sow (parent@, a player
     * account without a passport, as guardians sign up, Q10) to be his guardian; she sees the invitation (bell, Home step,
     * My passport) and can accept or decline. guardian@ <-> ward@ stays the consented example. Done once: the audit-log
     * row (actor "system", action GUARDIAN_INVITATION_ACTION) is the marker (as B71), so a later db:seed never brings
     * back an invitation that was accepted, declined or cancelled.
     */
    private function guardianInvitation(): void
    {
        $minor = User::where('email', 'minor@example.com')->first();
        if ($minor === null || AuditLog::where('action', self::GUARDIAN_INVITATION_ACTION)->exists()) {
            return;
        }
        $parent = User::where('email', 'parent@example.com')->first() ?? $this->user('parent@example.com', 'Aminata Sow', 'player');
        $invitation = null;
        if (GuardianInvitation::inviteBlockReason($minor, $parent->email) === null) {
            $invitation = GuardianInvitation::invite($minor, $parent->email);
            $at = now()->subDay();
            $invitation->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
        }

        AuditLog::record(null, self::GUARDIAN_INVITATION_ACTION, $invitation ?? $minor);
    }

    /** Sends $body as $by through the site's rules (skipped when blocked), dated $minutesAgo with its bell. */
    private function say(Conversation $c, User $by, string $body, int $minutesAgo): void
    {
        $c->load('participants.user', 'club');
        if ($c->sendBlockReason($by) !== null) {
            return;
        }
        $m = $c->send($by, $body);
        $at = now()->subMinutes($minutesAgo);
        $m->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
        $c->forceFill(['last_message_at' => $at])->saveQuietly();
        // The bell notification it rang carries the same time.
        DB::table('notifications')->where('data', 'like', '%"conversation_id":'.$c->id.'}')->where('created_at', '>=', now()->subMinute())
            ->update(['created_at' => $at, 'updated_at' => $at]);
    }

    /** Idempotent: a participant who read every message of a conversation has no unread bell for it (B51). */
    private function readBellsOfReadConversations(): void
    {
        foreach (ConversationParticipant::with('user', 'conversation')->get() as $p) {
            $max = $p->conversation?->messages()->max('id');
            if ($p->user && $max !== null && (int) $p->last_read_message_id >= (int) $max) {
                $p->user->unreadNotifications()->whereIn('type', [NewMessage::TYPE, NewMessage::WARD_TYPE])
                    ->where('data->conversation_id', $p->conversation_id)->update(['read_at' => now()]);
            }
        }
    }

    private function user(string $email, string $name, string $role, string $language = 'fr'): User
    {
        $user = User::firstOrNew(['email' => $email]);
        $user->forceFill([
            'name' => $name, 'role' => $role, 'language' => $language, 'status' => 'active',
            'password' => $this->password, 'email_verified_at' => now(), 'remember_token' => Str::random(10),
        ]); // the "hashed" cast keeps an already-hashed value as is
        $user->save();

        return $user;
    }

    private function verifiedClub(User $admin, string $name, string $country, string $level, ?string $league, string $c1, string $c2, bool $womens): Club
    {
        $club = Club::create([
            'name' => $name, 'country' => $country, 'level' => $level, 'league' => $league, 'is_womens' => $womens,
            'crest_primary' => $c1, 'crest_secondary' => $c2, 'federation' => $this->federation($country),
        ]);
        $club->verify($admin);

        return $club;
    }

    private function publishedOffer(Club $club, array $attributes, Carbon $publishedAt): Offer
    {
        $offer = new Offer(array_merge(['club_id' => $club->id, 'free_trial_declared' => true], $attributes));
        $offer->published_at = $publishedAt;
        $offer->created_at = $publishedAt->copy()->subDay();
        $offer->publish();

        return $offer;
    }

    private function career(PlayerProfile $profile, int $year, string $type, string $club, int $matches, int $goals, int $assists, string $level, ?string $title = null): void
    {
        $entry = CareerEntry::create([
            'player_profile_id' => $profile->id, 'year' => $year, 'type' => $type, 'club_name' => $club, 'title' => $title,
            'season' => $type === 'season' ? $year.'/'.substr((string) ($year + 1), 2) : null,
            'matches' => $matches, 'goals' => $goals, 'assists' => $assists,
        ]);
        if ($level === 'trial_day') {
            // Checked by the Contactfoot team at a trial day (Administration › Career checks).
            $entry->forceFill(['team_checked_at' => now()->subMonths(2)])->save();
            $entry->refreshVerificationLevel();
        } elseif ($level !== 'declared') {
            $entry->setVerificationLevel($level);
        }
    }

    /** @param list<array{0: string, 1: int}> $steps [status, days ago], first must be "sent" */
    private function application(User $user, Offer $offer, string $message, ?Media $media, array $steps, ?User $clubUser = null): Application
    {
        $application = Application::submit($user, $offer, $message, $media);
        $sentAt = now()->subDays($steps[0][1]);
        $application->forceFill(['created_at' => $sentAt, 'updated_at' => $sentAt, 'status_changed_at' => $sentAt])->saveQuietly();
        $application->statusHistory()->update(['created_at' => $sentAt]);

        foreach (array_slice($steps, 1) as [$status, $daysAgo]) {
            $application->moveTo($status, $clubUser);
            $at = now()->subDays($daysAgo);
            $application->statusHistory()->where('to_status', $status)->update(['created_at' => $at]);
            $application->forceFill(['status_changed_at' => $at])->saveQuietly();
        }

        return $application;
    }

    private function notification(User $user, string $key, array $params, Carbon $at): void
    {
        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(),
            'type' => "notifications.$key",
            'notifiable_type' => $user->getMorphClass(),
            'notifiable_id' => $user->id,
            'data' => json_encode(['key' => "notifications.$key", 'params' => $params], JSON_UNESCAPED_UNICODE),
            'read_at' => null,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    private function federation(string $country): string
    {
        return [
            'BE' => 'Royal Belgian FA', 'MA' => 'FRMF', 'PT' => 'FPF', 'NO' => 'NFF', 'BR' => 'CBF', 'FR' => 'FFF',
            'QA' => 'QFA', 'US' => 'U.S. Soccer', 'AU' => 'Football Australia', 'ES' => 'RFEF', 'TZ' => 'TFF',
            'LV' => 'LFF', 'GH' => 'GFA', 'CM' => 'FECAFOOT',
        ][$country] ?? 'National federation';
    }

    private function description(string $type, string $club): string
    {
        return match ($type) {
            'trial' => "Free trial week with $club's first team. Travel advice provided; no fee is ever asked.",
            'pro_contract' => "$club is looking to sign a player on a professional contract after a free trial.",
            'academy_place' => "Places in $club's residential academy, schooling included. Under-18s apply with a guardian.",
            'coaching_job' => "$club is hiring for its technical staff. Full-time position.",
            default => '',
        };
    }

    // ---- Administration › Reports and Guardian links (part 2a, decisions.md 2026-12-24) ----------------------------

    /** Marker row of adminReports(): the demo reports are added once. */
    public const ADMIN_REPORTS_SEEDED_ACTION = 'demo.admin_reports';

    /**
     * Open reports of every kind for admin@example.com to decide on, saved through the Report model (its rules run:
     * money reports hide, a child's report holds the guardian link). Golden Coast Academy's offer, hidden after Yaya's
     * anonymous money report (main seed), is in the queue too.
     * - Contactfoot Protect: Samuel Owusu (anonymous) about "M. Okoro, agent (WhatsApp)" asking 300,000 F by Wave; Awa
     *   Diallo about "Étoile Dorée FC", already taken in hand (In progress);
     * - a trial day: Chinedu Okafor reports Lakeshore United's "Goalkeeper camp" in Lagos as a fake club (only money
     *   reports hide it);
     * - a conversation: Yaya (test@) reports Kwame Asante's (photographer@) quote of 25,000 F (a case to dismiss);
     * - a Community post: Ousmane Camara reports Académie Horizon's announcement as spam (one report hides nothing);
     * - a guardian link on hold: Fatou Ndiaye (fatou.ndiaye@, 15) and Ibou Ndiaye (ibou.ndiaye@), who accepted her
     *   request; she reports it ("it is not my father"), so the link counts for nothing until the team decides.
     * No bell to anyone (reports send none). Done once (marker row ADMIN_REPORTS_SEEDED_ACTION): decisions taken on the
     * page are never undone by a later db:seed.
     */
    private function adminReports(): void
    {
        if (AuditLog::where('action', self::ADMIN_REPORTS_SEEDED_ACTION)->exists()) {
            return;
        }
        $u = fn (string $email) => User::where('email', $email)->first();
        $report = function (?User $by, array $data, int $hoursAgo): ?Report {
            if ($by === null) {
                return null;
            }
            $report = Report::create(['reporter_id' => $by->id, ...$data]);
            $at = now()->subHours($hoursAgo);
            $report->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();

            return $report;
        };

        $first = $report($u('samuel.owusu@example.com'), [
            'is_anonymous' => true, 'type' => 'asks_for_money', 'subject' => 'M. Okoro, agent (WhatsApp)',
            'description' => 'He says he can get me a trial in Portugal if I first send 300,000 F by Wave for the visa file.',
        ], 2);
        $etoile = $report($u('awa.diallo@example.com'), [
            'type' => 'fake_club', 'subject' => 'Étoile Dorée FC (Abidjan)',
            'description' => "A coach of this club invited me to a trial in Abidjan by SMS, but I can't find the club in any federation list.",
        ], 30);
        if ($etoile && ($admin = $u('admin@example.com'))) {
            $etoile->resolve($admin, 'reviewing');
        }

        // A trial day, not an offer: demo:refresh-dates leaves offers with an open report as they are.
        $camp = TrialDay::where('is_example', true)->where('title', 'Goalkeeper camp')->where('status', 'published')->first();
        if ($camp) {
            $report($u('chinedu.okafor@example.com'), [
                'type' => 'fake_club', 'reportable_type' => $camp->getMorphClass(), 'reportable_id' => $camp->id,
                'description' => "I can't find this club on any federation's website. Is the camp in Lagos real?",
            ], 6);
        }

        $yaya = $u('test@example.com');
        $photographer = $u('photographer@example.com');
        $quote = $yaya && $photographer ? Conversation::whereNull('club_id')
            ->whereHas('participants', fn ($q) => $q->where('user_id', $yaya->id))
            ->whereHas('participants', fn ($q) => $q->where('user_id', $photographer->id))->first() : null;
        if ($quote) {
            $report($yaya, [
                'type' => 'asks_for_money', 'reportable_type' => $quote->getMorphClass(), 'reportable_id' => $quote->id,
                'description' => 'He wants 25,000 F before filming my match. Is this allowed?',
            ], 4);
        }

        $academy = $u('academy@example.com');
        $announcement = $academy ? CommunityPost::where('user_id', $academy->id)->where('category', 'announcement')->where('status', 'published')->first() : null;
        if ($announcement) {
            $report($u('ousmane.camara@example.com'), [
                'type' => 'spam', 'reportable_type' => $announcement->getMorphClass(), 'reportable_id' => $announcement->id,
                'description' => 'Looks like an advert to me.',
            ], 1);
        }

        $fatou = $this->user('fatou.ndiaye@example.com', 'Fatou Ndiaye', 'player');
        $ibou = $this->user('ibou.ndiaye@example.com', 'Ibou Ndiaye', 'player');
        PlayerProfile::firstOrCreate(['user_id' => $fatou->id], [
            'name' => 'Fatou Ndiaye', 'position' => 'central_midfielder', 'strong_foot' => 'right',
            'date_of_birth' => now()->subYears(15)->subMonths(3)->toDateString(), 'origin_country' => 'SN', 'residence_country' => 'SN',
            'in_talent_search' => false,
        ]);
        $link = Guardian::firstOrCreate(['guardian_user_id' => $ibou->id, 'minor_user_id' => $fatou->id], [
            'relationship' => 'parent', 'consent_at' => now()->subDays(12),
        ]);
        $held = $report($fatou, [
            'type' => 'minor_safety', 'reportable_type' => $link->getMorphClass(), 'reportable_id' => $link->id,
            'description' => "This account accepted my request, but it is not my father. I don't know who it is.",
        ], 3);
        if ($held && $link->fresh()->isOnHold()) {
            $link->forceFill(['on_hold_at' => $held->created_at])->saveQuietly();
        }

        AuditLog::record(null, self::ADMIN_REPORTS_SEEDED_ACTION, $first ?? $link);
    }

    // ---- Administration › Sponsor texts (part 2b, decisions.md 2026-12-24) ------------------------------------------

    /** Marker row of sponsorTexts(): done once. */
    public const SPONSOR_TEXTS_SEEDED_ACTION = 'demo.sponsor_texts';

    /**
     * The demo sponsors' texts stay public: those without an approved version (a fresh seed; the migration approved the
     * texts of a database seeded before) are approved as they are, by no one (seeded). Then Sahel Telecom (sponsor@) sends
     * a new text, two hours ago, that waits for admin@ on Administration › Sponsor texts with the checker's "pressure to
     * decide quickly" warning: players keep seeing "Free data bundle to upload your videos." until the team decides, and
     * sponsor@ sees "waiting for review" on the page and in the form. No bell. Done once (marker row
     * SPONSOR_TEXTS_SEEDED_ACTION): what sponsors and the team did on the pages is never undone by a later db:seed.
     */
    private function sponsorTexts(): void
    {
        if (AuditLog::where('action', self::SPONSOR_TEXTS_SEEDED_ACTION)->exists()) {
            return;
        }
        $emails = ['sponsor@example.com', 'atlas.sportswear@example.com', 'club100.diaspora@example.com'];
        $profiles = SponsorProfile::with('user')->whereHas('user', fn ($q) => $q->whereIn('email', $emails))->get();
        foreach ($profiles as $profile) {
            if ($profile->approvedText()->exists()) {
                continue;
            }
            $text = SponsorText::where('sponsor_profile_id', $profile->id)->where('status', SponsorText::PENDING)->latest('id')->first()
                ?? SponsorText::create(['sponsor_profile_id' => $profile->id, 'name' => $profile->name, 'offer' => $profile->offer]);
            $text->forceFill(['status' => SponsorText::APPROVED, 'decided_at' => now()])->save();
        }

        $sahel = $profiles->first(fn (SponsorProfile $p) => $p->user?->email === 'sponsor@example.com');
        if ($sahel !== null && $sahel->offer === 'Free data bundle to upload your videos.') {
            $sahel->update(['offer' => 'Free data bundle to upload your videos. Hurry: only 50 bundles left this month, apply today!']);
            $at = now()->subHours(2);
            SponsorText::where('sponsor_profile_id', $sahel->id)->where('status', SponsorText::PENDING)->latest('id')->first()
                ?->forceFill(['created_at' => $at, 'updated_at' => $at])->save();
        }

        AuditLog::record(null, self::SPONSOR_TEXTS_SEEDED_ACTION, $sahel ?? $profiles->first());
    }
    // ---- Administration › Requests (part 3b, decisions.md 2026-12-24) -----------------------------------------------

    /** Marker row of adminRequests(): done once. */
    public const ADMIN_REQUESTS_SEEDED_ACTION = 'demo.admin_requests';

    /**
     * A few requests for Administration › Requests (nothing is paid, no plan changes): Moussa Traoré (coach@) asks for
     * Coach Pro yearly two days ago; Karim Benali (agent@) for Club / Agent monthly five days ago, marked "contacted" by
     * admin@ yesterday with a note; Akosua Mensah (guardian@) asks to gift Player Pro for 6 months to her son Kofi
     * (ward@, link counting); Club des 100 Diaspora gifts 12 months to "Tendai Moyo" (typed, never matched); Studio
     * Lagune Sport (photographer@) asks for Photographer Pro. Only where the account has no such request yet. The Free
     * agents demo already has statuses waiting for the team (Aïcha Koné, Youssef El Idrissi and Yaya Kouamé name clubs
     * that are not on Contactfoot). Done once (marker row ADMIN_REQUESTS_SEEDED_ACTION).
     */
    private function adminRequests(): void
    {
        if (AuditLog::where('action', self::ADMIN_REQUESTS_SEEDED_ACTION)->exists()) {
            return;
        }
        $admin = User::where('email', 'admin@example.com')->where('role', 'admin')->first();
        $done = null;
        foreach ([['coach@example.com', 'coach_pro', 'yearly', 2, false], ['agent@example.com', 'club_agent', 'monthly', 5, true]] as [$email, $plan, $period, $daysAgo, $contacted]) {
            $user = User::where('email', $email)->first();
            if ($user === null || PlanRequest::where('user_id', $user->id)->exists() || PlanRequest::planFor($user) !== $plan) {
                continue;
            }
            $at = now()->subDays($daysAgo);
            $done = PlanRequest::create(['user_id' => $user->id, 'plan' => $plan, 'period' => $period, 'requested_at' => $at]);
            $done->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
            if ($contacted && $admin !== null) {
                $on = now()->subDay();
                $done->forceFill(['review_status' => AdminDecision::CONTACTED, 'reviewed_at' => $on])->saveQuietly();
                $decision = AdminDecision::record($admin, AdminDecision::REQUEST, AdminDecision::CONTACTED, null, null,
                    'Called back: interested in the monthly Club / Agent plan when plans open.', $done);
                $decision->forceFill(['created_at' => $on])->save();
                AuditLog::record($admin, 'request.contacted', $done, ['decision_id' => $decision->id, 'from' => 'waiting']);
            }
        }

        $parent = User::where('email', 'guardian@example.com')->first();
        $kofi = User::where('email', 'ward@example.com')->first();
        if ($parent && $kofi && $parent->isGuardianOf($kofi) && ! PlanGift::where('user_id', $parent->id)->exists()) {
            $done = PlanGift::create(['user_id' => $parent->id, 'for_user_id' => $kofi->id, 'months' => 6]);
            $done->forceFill(['created_at' => now()->subDay(), 'updated_at' => now()->subDay()])->saveQuietly();
        }
        $fund = User::where('email', 'club100.diaspora@example.com')->first();
        if ($fund && ! PlanGift::where('user_id', $fund->id)->exists()) {
            $done = PlanGift::create(['user_id' => $fund->id, 'recipient' => 'Tendai Moyo', 'months' => 12]);
            $done->forceFill(['created_at' => now()->subDays(3), 'updated_at' => now()->subDays(3)])->saveQuietly();
        }
        $studio = PhotographerProfile::whereHas('user', fn ($q) => $q->where('email', 'photographer@example.com'))->first();
        if ($studio && $studio->pro_requested_at === null) {
            $studio->forceFill(['pro_requested_at' => now()->subDays(3)])->save();
            $done = $studio;
        }

        AuditLog::record(null, self::ADMIN_REQUESTS_SEEDED_ACTION, $done);
    }

    // ---- Career entry checks (Administration part 3c, decisions.md 2026-12-28) -----------------------------------

    /** Marker row of careerChecks(): done once. */
    public const CAREER_CHECKS_SEEDED_ACTION = 'demo.career_checks';

    /** Marker row of playerCard(): done once. */
    public const PLAYER_CARD_SEEDED_ACTION = 'demo.player_card';

    /** Marker row of trialDayAttendance(): done once. */
    public const ATTENDANCE_SEEDED_ACTION = 'demo.trial_day_attendance';

    /** Title of the past example trial day of trialDayAttendance() (not in DemoDates: demo:refresh-dates leaves it). */
    public const ATTENDANCE_TRIAL_DAY = 'Trial day (over): mark attendance';

    // ---- Scholarships: Report button and moderation (decisions.md 2026-12-29) ----------------------------------------

    /** Marker row of womensScholarship(): the demo mark is set once. */
    public const WOMENS_SCHOLARSHIP_SEEDED_ACTION = 'demo.womens_scholarship';

    /**
     * Scholarships follow-ups (decisions.md 2026-12-29): FC Rivière-Nord's example "Maple Crest University" (club@) marked
     * women's football, so Football › Women's football lists a scholarship and the filter on /scholarships finds one. Saved
     * through the model; done once (marker row WOMENS_SCHOLARSHIP_SEEDED_ACTION): a mark the club took off never comes back.
     */
    private function womensScholarship(): void
    {
        if (AuditLog::where('action', self::WOMENS_SCHOLARSHIP_SEEDED_ACTION)->exists()) {
            return;
        }
        $maple = Scholarship::where('is_demo', true)->where('institution', 'Maple Crest University')->whereNotNull('club_id')->first();
        $maple?->forceFill(['is_womens' => true])->save();
        AuditLog::record(null, self::WOMENS_SCHOLARSHIP_SEEDED_ACTION, $maple);
    }

    // ---- Women's football: sponsors mark their programme (decisions.md 2026-12-31) ---------------------------------

    /** Marker row of womensSponsor(): the demo mark is set once. */
    public const WOMENS_SPONSOR_SEEDED_ACTION = 'demo.womens_sponsor';

    /**
     * Atlas Sportswear (atlas.sportswear@example.com, sponsorProgrammes()) marked "Women's football programme", so its card
     * on Network › Sponsors has the tag and Football › Women's football lists a sponsor. Only the mark: its texts stay as
     * the team approved them (sponsorTexts()). Done once (marker row WOMENS_SPONSOR_SEEDED_ACTION): a mark the sponsor
     * took off never comes back.
     */
    private function womensSponsor(): void
    {
        if (AuditLog::where('action', self::WOMENS_SPONSOR_SEEDED_ACTION)->exists()) {
            return;
        }
        $atlas = User::where('email', 'atlas.sportswear@example.com')->first()?->sponsorProfile()->first();
        $atlas?->forceFill(['is_womens' => true])->save();
        AuditLog::record(null, self::WOMENS_SPONSOR_SEEDED_ACTION, $atlas);
    }

    /** Marker row of contractBells(): run once. */
    public const CONTRACT_BELLS_SEEDED_ACTION = 'demo.contract_bells';

    /**
     * Free agents follow-ups (decisions.md 2026-12-29): FC Rivière-Nord's staff (club@example.com) get the bell for Jean
     * Mukendi's contract status waiting for their confirmation (freeAgents()), on databases seeded before the bells
     * existed. ContractBells sends it only while the status still waits for the club and once per declaration (a fresh
     * seed already sent it). Done once (marker row).
     */
    private function contractBells(): void
    {
        if (AuditLog::where('action', self::CONTRACT_BELLS_SEEDED_ACTION)->exists()) {
            return;
        }
        $jean = User::where('email', 'jean.mukendi@example.com')->where('role', 'player')->first();
        if ($jean !== null) {
            ContractBells::waitingFor($jean->id);
        }
        AuditLog::record(null, self::CONTRACT_BELLS_SEEDED_ACTION, $jean);
    }

    /**
     * Administration › Verifications (2026-12-29): the demo clubs' proof documents (FC Rivière-Nord, Étoile de Kribi) get
     * a small example PDF on the private disk when their file is missing, so the team and the club's staff can open
     * them. Files only (no rows): written again only when missing, never over a file that is there. The release never
     * ships storage/, so on a server without these files the pages say the file is missing.
     */
    private function clubDocumentFiles(): void
    {
        $disk = Storage::disk('local');
        foreach (ClubDocument::whereIn('file_path', [
            'club-documents/demo-riviere-nord-federation.pdf', 'club-documents/demo-etoile-kribi-fecafoot.pdf',
        ])->with('club')->get() as $document) {
            if (! $disk->exists($document->file_path)) {
                $disk->put($document->file_path, self::examplePdf('Example document (demo): '.Str::ascii((string) $document->club?->name)));
            }
        }
    }

    /** A one-page PDF with one line of text (ASCII), for the demo documents. */
    public static function examplePdf(string $line): string
    {
        $text = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line);
        $stream = "BT /F1 18 Tf 60 760 Td ($text) Tj ET";
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length '.strlen($stream)." >>\nstream\n$stream\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n$object\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf."trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }

    /** Marker row of scholarshipReports(): the demo report is added once. */
    public const SCHOLARSHIP_REPORTS_SEEDED_ACTION = 'demo.scholarship_reports';

    /**
     * One open report for admin@example.com to decide on: Ousmane Camara asks the team to check Académie Horizon's
     * (academy@) "Silver Pine College" ("other": only "asks for money" hides it, so it stays listed). Saved through the
     * Report model (its rules run); no bell. Done once (marker row): a decision taken on the page is never undone by a
     * later db:seed.
     */
    private function scholarshipReports(): void
    {
        if (AuditLog::where('action', self::SCHOLARSHIP_REPORTS_SEEDED_ACTION)->exists()) {
            return;
        }
        $by = User::where('email', 'ousmane.camara@example.com')->first();
        $s = Scholarship::where('is_demo', true)->whereNotNull('club_id')->where('institution', 'Silver Pine College')->first();
        if ($by === null || $s === null) {
            return;
        }
        $report = Report::create([
            'reporter_id' => $by->id, 'type' => 'other', 'reportable_type' => $s->getMorphClass(), 'reportable_id' => $s->id,
            'description' => 'The academy coach told me the scholarship covers nothing in the first year. Can Contactfoot check what it really covers?',
        ]);
        $report->forceFill(['created_at' => now()->subHours(3), 'updated_at' => now()->subHours(3)])->saveQuietly();
        AuditLog::record(null, self::SCHOLARSHIP_REPORTS_SEEDED_ACTION, $s);
    }

    /**
     * Shareable player card (decisions.md 2026-12-28): Yaya Kouamé (test@example.com, an adult) shares his card, so the
     * public page /card/{token} can be shown (the link is on his My passport). Done once (the audit-log marker): a later
     * db:seed never turns it on again after he turned it off or made a new link.
     */
    /** Marker row of coachCv(): done once. */
    public const COACH_CV_SEEDED_ACTION = 'demo.coach_cv';

    /**
     * Coaches: checks, diplomas and the Coach CV (decisions.md 2026-12-30). Moussa Traoré (coach@example.com): a "CAF B
     * licence" diploma (no document: the demo never writes files) verified by admin@, his 2019–2022 entry with Académie
     * Sahel Espoir checked by admin@ (reason in admin_decisions, no bell), a check asked on his AS Bamako Centre entry
     * (waiting on Administration › Career checks, coaches), and his Coach CV shared. Done once (marker row): what the coach
     * or the team changed later never comes back.
     */
    private function coachCv(): void
    {
        if (AuditLog::where('action', self::COACH_CV_SEEDED_ACTION)->exists()) {
            return;
        }
        $admin = User::where('email', 'admin@example.com')->first();
        $profile = User::where('email', 'coach@example.com')->where('role', 'coach')->first()?->coachProfile()->first();
        if ($admin === null || ! $admin->isActiveAdmin() || $profile === null) {
            return;
        }
        if (! $profile->diplomas()->exists()) {
            $diploma = new CoachDiploma(['title' => 'CAF B licence', 'issuer' => 'Confédération africaine de football (CAF)', 'year' => 2014]);
            $diploma->coach_profile_id = $profile->id;
            $diploma->save();
            $diploma->decide($admin, 'verified');
            AdminDecision::record($admin, AdminDecision::COACH_DIPLOMA, AdminDecision::VERIFIED, null, $profile->user, null, $diploma);
        }
        $entry = $profile->careerEntries()->where('club_name', 'Académie Sahel Espoir')->first();
        if ($entry !== null && $entry->team_checked_at === null) {
            $entry->markCheckedByTeam($admin);
            AdminDecision::record($admin, AdminDecision::COACH_CAREER_CHECK, AdminDecision::CHECKED, null, $profile->user, 'Confirmed with the academy (example).', $entry);
        }
        $profile->careerEntries()->where('club_name', 'AS Bamako Centre')->first()?->requestCheck();
        if ($profile->canShareCv()) {
            $profile->shareCv();
        }
        AuditLog::record(null, self::COACH_CV_SEEDED_ACTION, $profile);
    }

    /** Marker row of photographerPortfolio(): done once. */
    public const PORTFOLIO_SEEDED_ACTION = 'demo.photographer_portfolio';

    /**
     * Network › Photographers › Portfolio (decisions.md 2026-12-31): four photos for Studio Lagune Sport
     * (photographer@example.com). They are DRAWN here (pitch, goal, ball, stadium lights: no person, never a real
     * photo), saved as the upload would be (JPEG + small copy on the private disk). Done once (marker row): photos the
     * photographer removed or the team hid never come back. Skipped without GD.
     */
    private function photographerPortfolio(): void
    {
        if (AuditLog::where('action', self::PORTFOLIO_SEEDED_ACTION)->exists() || ! function_exists('imagecreatetruecolor') || ! function_exists('imagejpeg')) {
            return;
        }
        $user = User::where('email', 'photographer@example.com')->where('role', 'photographer')->first();
        if ($user === null || $user->photographerProfile()->first() === null || $user->portfolioItems()->exists()) {
            return;
        }
        $disk = Storage::disk('local');
        $captions = ['Match day under the lights (example)', 'Goalmouth before kick-off (example)', 'Ball on the centre spot (example)', 'Stadium at dusk (example)'];
        foreach ($captions as $n => $caption) {
            $jpeg = self::examplePitchJpeg($n);
            $path = PortfolioItem::FOLDER.'/'.$user->id.'/demo-'.($n + 1).'-'.Str::random(16).'.jpg';
            if ($disk->put($path, $jpeg) !== true) {
                continue;
            }
            if (($small = ProfilePhoto::smallJpeg($jpeg)) !== null) {
                $disk->put(ProfilePhoto::smallPath($path), $small);
            }
            $item = new PortfolioItem(['caption' => $caption]);
            $item->user_id = $user->id;
            $item->file_path = $path;
            $item->no_minors_confirmed_at = now();
            $item->created_at = now()->subDays(10 - $n);
            $item->save();
        }
        AuditLog::record(null, self::PORTFOLIO_SEEDED_ACTION, $user);
    }

    /** A drawn 960 × 640 football picture (no person): pitch, lines, and a goal, a ball or floodlights by $variant. */
    public static function examplePitchJpeg(int $variant): string
    {
        [$w, $h] = [960, 640];
        $img = imagecreatetruecolor($w, $h);
        $c = fn (int $r, int $g, int $b) => (int) imagecolorallocate($img, $r, $g, $b);
        $skies = [[18, 28, 60], [120, 170, 220], [90, 150, 210], [230, 120, 60]];
        [$r, $g, $b] = $skies[$variant % 4];
        // Sky fading towards the stands, mown stripes, lines.
        for ($y = 0; $y < 260; $y++) {
            $k = $y / 260 * 0.4;
            imageline($img, 0, $y, $w, $y, $c((int) ($r + (200 - $r) * $k), (int) ($g + (200 - $g) * $k), (int) ($b + (200 - $b) * $k)));
        }
        for ($i = 0; $i < 8; $i++) {
            imagefilledrectangle($img, 0, 260 + $i * 48, $w, 260 + ($i + 1) * 48, $i % 2 ? $c(46, 125, 50) : $c(56, 142, 60));
        }
        $white = $c(240, 240, 240);
        imagesetthickness($img, 4);
        imageline($img, 0, 300, $w, 300, $white);
        imageline($img, intdiv($w, 2), 300, intdiv($w, 2), $h, $white);
        imageellipse($img, intdiv($w, 2), 470, 360, 150, $white);
        if ($variant === 1) { // a goal
            imagerectangle($img, 330, 170, 630, 300, $white);
            for ($x = 340; $x < 630; $x += 18) {
                imageline($img, $x, 175, $x, 300, $c(200, 200, 200));
            }
        } elseif ($variant === 2) { // a ball on the centre spot
            imagefilledellipse($img, intdiv($w, 2), 470, 70, 70, $white);
            imagefilledpolygon($img, [480, 455, 495, 467, 489, 485, 471, 485, 465, 467], $c(30, 30, 30));
        } else { // floodlights over the stands
            imagefilledrectangle($img, 0, 200, $w, 260, $c(60, 60, 70));
            foreach ([120, 840] as $x) {
                imagefilledrectangle($img, $x - 4, 40, $x + 4, 200, $c(80, 80, 90));
                imagefilledrectangle($img, $x - 40, 20, $x + 40, 50, $c(255, 244, 200));
            }
        }
        ob_start();
        imagejpeg($img, null, 82);

        return (string) ob_get_clean();
    }

    /** Marker row of messageAttachment(): done once. */
    public const MESSAGE_ATTACHMENT_SEEDED_ACTION = 'demo.message_attachment';

    /**
     * Messages: attachments (decisions.md 2026-12-31): FC Rivière-Nord (club@example.com) sends Awa Diallo (awa.diallo@,
     * 20) a photo of its training ground in their conversation about her application, with a caption, a day before the
     * seed (or now, when the conversation has newer messages). The picture is DRAWN here (examplePitchJpeg: no person, never a real photo) and goes through the upload's own
     * path (MessageFiles::send: the Messages rules, re-saved as a new JPEG with its preview on the private disk; Awa's
     * bell rings as for any message). Done once (marker row): a later db:seed never sends it again. Skipped without GD.
     */
    private function messageAttachment(): void
    {
        if (AuditLog::where('action', self::MESSAGE_ATTACHMENT_SEEDED_ACTION)->exists() || ! function_exists('imagecreatetruecolor') || ! function_exists('imagejpeg')) {
            return;
        }
        $clubUser = User::where('email', 'club@example.com')->first();
        $awa = User::where('email', 'awa.diallo@example.com')->first();
        $conversation = $clubUser && $awa ? Conversation::where('context_type', (new Application)->getMorphClass())
            ->whereHas('club', fn ($q) => $q->where('name', 'FC Rivière-Nord'))
            ->whereHas('participants', fn ($q) => $q->where('user_id', $awa->id)->where('role', ConversationParticipant::PERSON))
            ->first() : null;
        $message = null;
        if ($conversation !== null && ! $awa->isMinor()) {
            $tmp = tempnam(sys_get_temp_dir(), 'cf-demo-');
            try {
                file_put_contents($tmp, self::examplePitchJpeg(3));
                $file = new UploadedFile($tmp, 'training-ground.jpg', 'image/jpeg', null, true);
                $message = app(MessageFiles::class)->send($conversation, $clubUser, $file, 'Our training ground for the trial (example photo).');
                // Dated a day before the seed when nothing newer was written there (the thread follows the order sent).
                $at = now()->subDay();
                if ($conversation->messages()->where('id', '<', $message->id)->where('created_at', '>', $at)->doesntExist()) {
                    $message->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
                    $message->attachment?->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
                    $conversation->forceFill(['last_message_at' => $at])->saveQuietly();
                    // The bell it rang carries the same time.
                    DB::table('notifications')->where('data', 'like', '%"conversation_id":'.$conversation->id.'}')->where('created_at', '>=', now()->subMinute())
                        ->update(['created_at' => $at, 'updated_at' => $at]);
                }
            } catch (ValidationException) {
                $message = null; // refused by the Messages rules (e.g. a changed demo): nothing sent
            } finally {
                @unlink($tmp);
            }
        }

        AuditLog::record(null, self::MESSAGE_ATTACHMENT_SEEDED_ACTION, $message ?? $conversation ?? $clubUser);
    }

    private function playerCard(): void
    {
        if (AuditLog::where('action', self::PLAYER_CARD_SEEDED_ACTION)->exists()) {
            return;
        }
        $profile = User::where('email', 'test@example.com')->where('role', 'player')->first()?->playerProfile()->first();
        if ($profile === null || ! $profile->canShareCard()) {
            return;
        }
        $profile->shareCard();
        AuditLog::record(null, self::PLAYER_CARD_SEEDED_ACTION, $profile);
    }

    /**
     * Career confirmations: the 2025 seasons of Chinedu Okafor (Kristall FK), Samuel Owusu (SK Nordvik), Awa Diallo (FC
     * Lysa Féminines) and Karim Haddad (Atlas Union FC), from the Free agents demo, asked for a check and were confirmed by
     * those verified demo clubs (no staff member: decided_by null), so they read "Confirmed by the club". Waiting: Jean
     * Mukendi's 2025 season with FC Rivière-Nord (club@example.com) and Kofi Mensah's (ward@, 15, his parent's link
     * counts) 2025 development year with Académie Horizon (academy@example.com); Ibrahima (minor@, 16, no link that counts)
     * asks Académie Horizon too, which doesn't see it. Yaya Kouamé (test@) asks for his 2025 season with ASC Bouaké, a club
     * not on Contactfoot: the team can check it on Administration › Career checks. Done once (marker row).
     */
    private function careerChecks(): void
    {
        if (AuditLog::where('action', self::CAREER_CHECKS_SEEDED_ACTION)->exists()) {
            return;
        }
        $done = null;
        $latest = function (string $email, ?string $club = null): ?CareerEntry {
            $profile = User::where('email', $email)->where('role', 'player')->first()?->playerProfile()->first();

            return $profile?->careerEntries()->reorder()->whereIn('type', ContractStatus::CLUB_ENTRY_TYPES)
                ->when($club !== null, fn ($q) => $q->where('club_name', $club))
                ->orderByDesc('year')->orderByDesc('id')->first();
        };
        $clubs = ContractStatus::verifiedClubsByKey();
        foreach (['chinedu.okafor@example.com', 'samuel.owusu@example.com', 'awa.diallo@example.com', 'karim.haddad@example.com'] as $i => $email) {
            $entry = $latest($email);
            $club = $entry ? ($clubs[ContractStatus::clubKey($entry->club_name)] ?? null) : null;
            if ($entry === null || $club === null || $entry->verification_requested_at !== null || $entry->confirmation()->exists()) {
                continue;
            }
            $entry->forceFill(['verification_requested_at' => now()->subDays(12 + $i)])->save();
            $done = CareerConfirmation::decide($club, $entry, CareerConfirmation::CONFIRMED, null);
            $done->forceFill(['decided_at' => now()->subDays(9 + $i)])->save();
        }

        foreach ([['ward@example.com', 14, 6, 2], ['minor@example.com', 11, 3, 1]] as [$email, $matches, $goals, $assists]) {
            $profile = User::where('email', $email)->where('role', 'player')->first()?->playerProfile()->first();
            if ($profile && ! $profile->careerEntries()->where('club_name', 'Académie Horizon')->exists()) {
                $this->career($profile, 2025, 'academy', 'Académie Horizon', $matches, $goals, $assists, 'declared');
            }
        }
        foreach ([['jean.mukendi@example.com', null, 2], ['ward@example.com', 'Académie Horizon', 3], ['minor@example.com', 'Académie Horizon', 1], ['test@example.com', null, 4]] as [$email, $club, $daysAgo]) {
            $entry = $latest($email, $club);
            if ($entry && $entry->verification_requested_at === null && $entry->verification_level === 'declared') {
                $entry->forceFill(['verification_requested_at' => now()->subDays($daysAgo)])->save();
                $done ??= $entry;
            }
        }

        AuditLog::record(null, self::CAREER_CHECKS_SEEDED_ACTION, $done);
    }

    /**
     * Trial days: attendance (decisions.md 2026-12-30): an example trial day of FC Rivière-Nord (club@example.com) in
     * Abidjan that took place 2 days before the seed, with Jean Mukendi (his 2025 season with FC Rivière-Nord asked for a
     * check) and Yaya Kouamé (test@, his 2025 season with ASC Bouaké asked for a check) registered and not marked yet:
     * club@ marks them present / absent on Trial days for 14 days and checks their entries. Registered while the event was
     * ahead (the rules run), then moved to its past date in the table (the publishing rules refuse a past date). Done once
     * (marker row): later marks are never undone; not moved by demo:refresh-dates (the window then closes).
     */
    private function trialDayAttendance(): void
    {
        if (AuditLog::where('action', self::ATTENDANCE_SEEDED_ACTION)->exists()) {
            return;
        }
        $club = Club::where('name', 'FC Rivière-Nord')->where('verification_status', 'verified')->first();
        $day = null;
        if ($club) {
            $day = new TrialDay([
                'club_id' => $club->id, 'title' => self::ATTENDANCE_TRIAL_DAY, 'city' => 'Abidjan', 'country' => 'CI', 'venue' => 'Stade Félix-Houphouët-Boigny',
                'event_date' => today()->addDay()->toDateString(), 'start_time' => '09:00', 'capacity' => 30,
                'description' => "Training session and an 11-a-side match in front of the club's recruitment team.", 'free_trial_declared' => true,
            ]);
            $day->created_by = $club->members()->first()?->id;
            $day->is_example = true;
            $day->save();
            foreach (['jean.mukendi@example.com', 'test@example.com'] as $email) {
                $player = User::where('email', $email)->first();
                if ($player && $player->trialDayBlockReason($day) === null) {
                    TrialDayRegistration::register($player, $day);
                }
            }
            DB::table('trial_days')->where('id', $day->id)->update(['event_date' => $day->fromDateTime(today()->subDays(2))]);
        }

        AuditLog::record(null, self::ATTENDANCE_SEEDED_ACTION, $day);
    }
}
