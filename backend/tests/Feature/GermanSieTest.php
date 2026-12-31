<?php

/*
 * German addresses the reader as "Sie" everywhere (decisions.md 2026-12-31 "German: Sie everywhere"): the site's texts
 * (packages/shared de.json), the bells and emails (lang/de/*.php) and Laravel's own messages (lang/de.json).
 */

/** du, dich, dir, dein…, euch, euer… as whole words. */
const DU_PRONOUNS = '/(?<![\p{L}\p{N}])(du|dich|dir|dein|deine|deinen|deinem|deiner|deines|euch|euer|eure|euren|eurem|eurer|eures)(?![\p{L}\p{N}])/iu';

/** A du-imperative opening a sentence or a clause ("Prüfe deine Verbindung", "…, dann bestätige"), not "Prüfen Sie". */
const DU_IMPERATIVES = '/(?:^|[.!?:;]\s+|,\s+(?:und|oder|dann)\s+|\s(?:und|oder|dann)\s+)(Prüfe|Gib|Kläre|Notiere|Versuche|Tippe|Bestätige|Kontaktiere|Markiere|Schließe|Wähle|Lege|Schreib|Schreibe|Öffne|Klicke|Ergänze|Trage|Erstelle|Zeige|Aktualisiere|Sprich|Korrigiere|Lösche|Lade|Sende|Füge|Nutze|Teile|Speichere|Melde|Gehe|Warte|Lies|Sieh|Nimm|Hilf|Frag|Hol|Schau)(?![\p{L}])/iu';

/** Every string of a nested lang/de/*.php array, by dotted key. */
function germanSieFlatten(array $texts, string $prefix = ''): array
{
    $out = [];
    foreach ($texts as $key => $value) {
        if (is_array($value)) {
            $out += germanSieFlatten($value, $prefix.$key.'.');
        } elseif (is_string($value)) {
            $out[$prefix.$key] = $value;
        }
    }

    return $out;
}

/** Keys whose text still says "du". Sentences in the first person ("Ich lehne ab und melde das Angebot") are no order. */
function germanSieDuTexts(array $texts): array
{
    return array_keys(array_filter($texts, fn (string $text) => preg_match(DU_PRONOUNS, $text)
        || preg_match(DU_IMPERATIVES, preg_replace('/(?:^|(?<=[.!?:;]\s))Ich\b[^.!?]*/u', '', $text))));
}

it('has no du-form in any German text of the site, the bells and the emails', function () {
    $site = json_decode(file_get_contents(base_path('../packages/shared/src/i18n/locales/de.json')), true);
    expect(count($site))->toBeGreaterThan(3000)
        ->and(germanSieDuTexts(array_filter($site, 'is_string')))->toBe([]);

    $files = glob(lang_path('de/*.php'));
    expect(count($files))->toBeGreaterThanOrEqual(7);
    foreach ($files as $file) {
        expect(germanSieDuTexts(germanSieFlatten(require $file)))->toBe([], basename($file));
    }

    $laravel = json_decode(file_get_contents(lang_path('de.json')), true);
    // "Zeige 1 bis 10 von 50 Ergebnissen": a status line of Laravel's Blade pagination (not used by the site's pages),
    // not an order to the reader.
    unset($laravel['Showing']);
    expect(germanSieDuTexts($laravel))->toBe([]);
});

it('catches the du-forms it is meant to catch, and leaves the Sie-forms and the nouns alone', function () {
    $texts = [
        'a' => 'Du bist offline: gespeicherte Kopie',
        'b' => 'Prüfe deine Verbindung.',
        'c' => 'Contactfoot ist nicht erreichbar. Versuche es in ein paar Minuten noch einmal.',
        'd' => 'Kläre es mit dem Verein, dann bestätige oder lehne ab.',
        'e' => 'Sie sind offline: gespeicherte Kopie',
        'f' => 'Prüfen Sie Ihre Verbindung und versuchen Sie es noch einmal.',
        'g' => 'Suche',
        'h' => 'Ich bestätige, dass dieses Angebot kostenlos ist.',
        'i' => 'Die Seiten laden ihre Schriften von Google.',
        'j' => 'Ich lehne ab und melde das Angebot',
        'k' => 'Ich lehne ab. Melde das Angebot',
    ];

    expect(germanSieDuTexts($texts))->toBe(['a', 'b', 'c', 'd', 'k']);
});

it('keeps the German texts rewritten to "Sie" in place of the du-forms', function () {
    $de = json_decode(file_get_contents(base_path('../packages/shared/src/i18n/locales/de.json')), true);

    expect($de['app.offline_saved'])->toBe('Sie sind offline: gespeicherte Kopie')
        ->and($de['deletion.title'])->toBe('Ihr Konto löschen')
        ->and($de['compare.how.title'])->toBe('Wen Sie vergleichen können')
        ->and($de['free_agents.self.title'])->toBe('Ihr Vertragsstatus')
        ->and($de['admin.requests.contacted_text'])->toContain('„Contactfoot hat Sie dazu kontaktiert“')
        ->and($de['pricing.review.contacted'])->toBe('Contactfoot hat Sie am {date} dazu kontaktiert.')
        // the players' videos, not the reader's ("Ihre Videos" would read as "your videos")
        ->and($de['compare.attributes.no_made_up'])->toContain('Die Videos der Spieler sehen Sie in der Talentsuche.');

    expect(trans('bells.notifications.contract_club_rejected', [], 'de'))->toStartWith('Ihr Verein „{club}“ hat Ihren Vertragsstatus nicht bestätigt')
        ->and(trans('Go to page :page', ['page' => 2], 'de'))->toBe('Zur Seite 2');
});
