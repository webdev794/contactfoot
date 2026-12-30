# Contactfoot: what we need from you

Hello,

Work on the Contactfoot website and app has started, based on the demo you sent. To finish it and put it online, we need a few things from you. Please reply to each point below.

**Please send passwords privately**, not in a group chat.

---

## 1. Website address and hosting (needed before going live)

1. What is the website address (domain name)? For example: contactfoot.com.
2. Have you already bought this domain? If yes, where?
3. Do you already have web hosting? If yes:
   - Which company is it with?
   - Please send the login for the hosting control panel (cPanel or similar).
4. If you don't have hosting yet, we can suggest a good, low-cost option.
5. Your hosting must allow a **scheduled task** (a "cron job"; cPanel and most hosting panels have it). We set it up when the site goes live: it sends the "Trial days" reminders (a bell the day before each event) and the "Scholarships" deadline reminders (a bell a week before the deadline of a tracked scholarship).
6. **When the site goes live** (our launch checklist, nothing to send): each Contactfoot admin account sets up its two-factor sign-in (Administration › Two-factor sign-in, an authenticator app on the phone), then we turn on **Administration › Settings › "Require two-factor sign-in for admin accounts"** (off on the test server so the demo admin keeps working).

## 2. Contact details for the website (needed before going live)

The website footer still shows the demo's example details. Please send the real ones:

1. Contact email address:
2. Contact phone or WhatsApp number:

## 3. Online accounts (needed later)

These accounts should be in **your name**, so you own them. We can help you create each one.

1. **Video storage (Cloudflare):** lets players upload and watch videos. Costs about $5 a month per 1,000 minutes of video stored, and $1 per 1,000 minutes watched.
2. **Email sending (for example Brevo or Mailgun):** sends sign-up and password emails. Usually free at the start.
3. **Expo:** builds the Android and iPhone apps. Free. Not needed from you: we build the apps with our own Expo account and hand the app (and its signing key) to you for publishing.
4. **Firebase (Google):** sends notifications to Android phones. Free.
5. **Google Play developer account:** to publish the Android app. $25, paid once.
6. **Apple developer account:** to publish the iPhone app. $99 per year.
7. **SMS service (later):** for sign-in with a code sent by text message. Paid per message.
8. **Payment service (later):** for subscriptions by mobile money and card, for example CinetPay. They take a fee per payment.

For each account, please tell us: do you already have it? If not, should we help you create it?

## 4. Please confirm these choices

We followed your demo. Please reply "OK" or tell us what to change:

1. **Name and look:** the app is called "Contactfoot", with the logo, colours and fonts from the demo.
2. **Languages:** French, English, Spanish, Portuguese, German, Russian, Chinese and Arabic, all from the demo. Could a native speaker check the texts before launch?
3. **Countries:** the full country list, as in the demo.
4. **Account types:** Player, Coach, Club, Academy, Agent, Scout, Photographer and Sponsor, as in the demo.
5. **Sign-in:** by email and password for now. Sign-in by text-message code comes later.
6. **Pages that need an account:**
   - Personal pages (my passport, my career, messages, my videos, my value) need the user to be signed in.
   - Everyone can see the offers, directories, news, trial days and plans. Signing in is only needed to apply, contact or save.
7. **Players under 18:**
   - They need a parent or guardian account to apply.
   - Clubs' replies go to the guardian.
   - Their videos are never public.
8. **Players who haven't entered a date of birth:** their videos and photos stay private until they add it.
9. **Clubs:** the Contactfoot team checks every club before its offers appear. If a club fails the check later, its offers are hidden automatically.
10. **Admins:** who in your team will check clubs and handle reports? Please send their names and email addresses.

## 5. Legal texts (needed before going live)

1. A **privacy policy**: how users' data is used and protected.
2. **Terms of use**, saying that Contactfoot is a listing service, not an agent, and takes no money from transfers.
3. We recommend a lawyer checks these, especially the rules for players under 18 (including our short summary of FIFA's rules for minors on the "Compare offers" page) and the rules of the app stores.

Do you have these texts, or should we prepare a first draft for you to check?

## 6. AI features (asked 2026-12-16)

The demo shows AI in several places: scoring of players' videos, player ratings, AI video editing, an AI scout that collects offers, and an AI assistant. These are not built yet; the site shows them as "coming later".

1. Do you want them in the first version, or after launch?
2. When we add them, the AI service account should be in your name, like the video and email accounts. It is paid per use: the AI assistant costs only a few dollars a month at the start, and video scoring costs the most.

3. **Collecting job announcements (your request, 2026-12-17):** LinkedIn does not allow automatic collection, so your team will paste LinkedIn links in the admin page and the offer is filled in for them to check. Automatic daily collection from other football job sites can be switched on once you share the AI account. Please send any job sites you know.

## 7. Football news and live scores (asked 2026-12-21)

The "News and scores" page is ready. For now, your team writes the news articles and types in the scores of the matches you choose; the page shows a few examples until then.

1. Which competitions and leagues matter most for your users (for example: national leagues in Côte d'Ivoire and Senegal, CAF competitions, African Cup of Nations, European leagues, youth tournaments)?
2. Do you want live scores to update by themselves? That needs a paid sports data service (a live-scores provider), with the account in your name. Prices vary a lot with the provider and the number of leagues covered. If yes, we will send you a few options with their prices once we know the leagues.
3. Who in your team will write the news articles? We will give them access on the admin page.

## 8. "My estimated value" figures (asked 2026-12-22)

The "My estimated value" page is ready. It gives each player a private, rule-based estimate (not AI) that shows every factor line by line. It starts from a base value for the level of the league the player plays in, then applies the player's age, playing time, goals and assists per match, months left on the contract and how well the data is checked. For now we use the demo's base values:

| League level | Base value |
|---|---|
| Local or amateur league | €8,000 |
| African second tier | €30,000 |
| African top flight | €90,000 |
| European 2nd–3rd tier, MLS, Gulf | €300,000 |
| European top flight | €1,200,000 |

1. Are these base values right for your market, or do you want other figures (or other league levels, for example one per country)?
2. Should the estimate also be shown in CFA francs (as now, at the fixed rate of 655.957 F per euro) and in no other currency?
3. To keep players safe, the estimate is private: only the player sees it (and a parent or guardian for under-18s), clubs never do, and players under 18 see no price at all, only the factors and how to improve. Is that what you want?

---

Thank you! Once we have these, we can put the website online and publish the apps.
