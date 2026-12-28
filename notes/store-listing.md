# Google Play store listing (draft)

Draft written 2026-12-28 from the spec, the prototype and what the code really does. The client checks the texts (and the lawyer the privacy answers) before the first upload. Nothing here is uploaded yet: the Play Console account is the client's (`requirements.md`).

## App details

| Field | Value |
|---|---|
| App name | Contactfoot (Q8: from the prototype) |
| Package | `com.contactfoot.app` (cannot change after the first upload) |
| Category | Sports |
| Tags (suggestion) | Football, Sports news, Careers |
| Contains ads | No |
| In-app purchases | No (nothing is paid on Contactfoot for now: Plans only records requests) |
| Contact email | contact@contactfoot.app (demo placeholder, `CONTACT_IS_DEMO`: replace with the client's real address, `requirements.md` section 2) |
| Contact phone (optional) | +225 07 00 00 00 00 (demo placeholder, same) |
| Website | https://testcaresortwork.co.in/ContactFoot/ until the client's domain |
| Privacy policy URL | https://testcaresortwork.co.in/ContactFoot/privacy |
| Account deletion URL | https://testcaresortwork.co.in/ContactFoot/account-deletion |

Both pages are public (no sign-in), in the 8 languages (`?lang=fr` … `?lang=ar`), marked as drafts for the lawyer. Move both URLs to the client's domain before the store review.

## English

**Short description** (80 characters max):
Football opportunities in Africa: verified clubs, trials and safe contact.

**Full description:**
Contactfoot connects African football players and coaches with verified clubs, safely.

PLAYERS AND COACHES
• Browse offers, trial days and scholarships posted by clubs that Contactfoot has verified.
• Build your football passport and your career: position, clubs, seasons, licences, videos.
• Apply in a few taps and follow your applications.
• Talk to clubs in Messages, with warnings when someone asks for money or an outside contact.

CLUBS AND ACADEMIES
• Post offers and trial days once your club is verified.
• Search for players who chose to be found, shortlist them and compare them.
• Confirm your players' contract status for the Free agents list.

SAFETY FIRST
• Never pay for a trial: offers and trial days that ask for money are refused or hidden.
• Players under 18 are protected: limited visibility, a linked parent or guardian, and only verified clubs can write to them.
• Contactfoot Protect: check an agent's licence and report a scam.

ALSO IN THE APP
• Football news and scores, women's football, coaches, licensed agents, photographers and sponsors.
• Tools: compare contract offers, FIFA training rewards, my estimated value (rule-based, not AI).
• 8 languages: French, English, Spanish, Portuguese, German, Russian, Chinese and Arabic.

Everything is free for now.

## Français

**Description courte** (80 caractères max) :
Opportunités foot en Afrique : clubs vérifiés, essais et contact sécurisé.

**Description complète :**
Contactfoot met en relation les joueurs et entraîneurs africains avec des clubs vérifiés, en toute sécurité.

JOUEURS ET ENTRAÎNEURS
• Consultez les offres, journées d'essai et bourses publiées par des clubs vérifiés par Contactfoot.
• Créez votre passeport football et votre carrière : poste, clubs, saisons, licences, vidéos.
• Postulez en quelques gestes et suivez vos candidatures.
• Échangez avec les clubs dans la messagerie, avec une alerte quand quelqu'un demande de l'argent ou un contact extérieur.

CLUBS ET ACADÉMIES
• Publiez des offres et des journées d'essai une fois votre club vérifié.
• Recherchez les joueurs qui ont choisi d'être visibles, ajoutez-les à vos favoris et comparez-les.
• Confirmez la situation contractuelle de vos joueurs pour la liste des joueurs libres.

LA SÉCURITÉ D'ABORD
• Ne payez jamais un essai : les offres et journées d'essai qui demandent de l'argent sont refusées ou masquées.
• Les joueurs de moins de 18 ans sont protégés : visibilité limitée, parent ou tuteur lié, et seuls les clubs vérifiés peuvent leur écrire.
• Contactfoot Protect : vérifiez la licence d'un agent et signalez une arnaque.

AUSSI DANS L'APPLICATION
• Actualités et scores, football féminin, entraîneurs, agents licenciés, photographes et sponsors.
• Outils : comparer des offres de contrat, primes de formation FIFA, ma valeur estimée (règles fixes, pas d'IA).
• 8 langues : français, anglais, espagnol, portugais, allemand, russe, chinois et arabe.

Tout est gratuit pour le moment.

## Data safety answers (from the code, 2026-12-28)

The app is the website in a WebView (decisions.md 2026-12-24): everything below is collected by the website's server when the member uses it, in the app or in a browser. The app itself adds no SDK that collects data (no analytics, ads, crash reporting or location; `mobile/package.json`); it keeps only its language choice on the phone.

**Overview**
- Does the app collect or share user data? **Collects: yes. Shares: no** (no data goes to third parties; the hosting provider and, later, the email service, Cloudflare Stream and Firebase are service providers acting for Contactfoot, which Google does not count as sharing).
- Is all data encrypted in transit? **Yes** (HTTPS only; the test site and the client's site must keep HTTPS).
- Can users ask for their data to be deleted? **Yes**: in the app and on the website (account dialog "Erase my data", or Settings › Profile › Delete account), and by email without signing in (Account deletion URL above).
- Account creation: **username (email) and password**; no sign-in with Google or another service.

**Data types collected** (all "collected", none "shared"; none processed only on the device)

| Google Play type | What Contactfoot stores | Required? | Purposes |
|---|---|---|---|
| Personal info › Name | account name; name on My passport | Required | App functionality, Account management |
| Personal info › Email address | sign-in email | Required | Account management, App functionality (guardian requests by email once email is set up) |
| Personal info › Phone number | optional phone at sign-up | Optional | Account management |
| Personal info › Other info | date of birth (under-18 rules), nationalities, position, height, strong foot, clubs, seasons, licences, achievements | Optional | App functionality, Fraud prevention / security and compliance (under-18 protection) |
| Photos and videos › Photos | photos uploaded to My passport and other profiles | Optional | App functionality |
| Photos and videos › Videos | videos uploaded (Video studio, virtual trials) and video links | Optional | App functionality |
| Messages › Other in-app messages | Messages conversations, trial invitations, Community posts | Optional | App functionality, Fraud prevention / security (warnings, reports) |
| App activity › Other user-generated content | applications, trial day registrations, saved offers, followed scholarships, plan and gift requests, reports, club offers and trial days | Optional | App functionality |
| App activity › Other actions | parent or guardian links and consent date | Optional | App functionality, Security and compliance |
| Device or other IDs | **Not collected** as identifiers. The server keeps the internet address and the browser / app name with the sign-in session (security, see note) | — | — |

Not collected: location (precise or approximate), contacts, calendar, financial or payment info, health and fitness, web browsing history, audio files, files and documents from the phone **other than** what the member chooses to upload (a club's verification documents are uploaded by club staff: declare them under "Files and docs" if the client prefers to be complete), app performance or crash data, advertising ID.

Notes for the client and the lawyer:
- Sessions keep the IP address and user agent (Laravel `sessions` table) for security and rate limits; Google lists IP address under location only when it is used to work out a location, which Contactfoot never does. The lawyer may still prefer to declare "Device or other IDs" for security.
- The website loads its fonts from Google Fonts (Google sees the device's internet address): said in the privacy policy; change if the client prefers fonts served from the site.
- Push notifications (Firebase) and Cloudflare Stream are not in the app yet: update these answers when they are added.

**Target audience and children** (to decide with the lawyer before upload): the website accepts players from age 8 by date of birth (`PassportController::MIN_AGE`), with the under-18 rules (guardian link, limited visibility, only verified clubs write to them). An honest audience therefore includes children, which brings Google Play's Families policy (no ads, only Families-certified SDKs: the app has none; a privacy policy that covers children: ours has an under-18 section). The other choice is a minimum age of 13 for the app and the site, which changes the product. Not decided in code.

**Permissions** (`mobile/app.json`): `CAMERA` only (photo and video uploads from the page's file fields). Internet access is implicit. No location, contacts, microphone (Android) or storage permissions.

## Before the first upload (checklist)
- [ ] Client's Play Console account; the EAS upload key handed over (decisions.md 2026-12-24).
- [ ] Real contact email and phone; the two URLs on the client's domain.
- [ ] Lawyer: privacy policy, account deletion page, Data safety answers, target audience.
- [ ] Square app icon (512 × 512) and feature graphic (1024 × 500) from the client; phone screenshots (at least 2).
- [ ] Content rating questionnaire (IARC): user-generated content and messaging between users, no violence, no gambling.
