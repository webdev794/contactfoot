// Run: node --test packages/shared/src/offerChecker.test.ts   (Node 23.6+ runs TypeScript directly)
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { checkOffer } from './offerChecker.ts';

test("prototype sample (English) is high risk with every signal but ID", () => {
    const r = checkOffer(
        'Hello, European club FC Atlantique invites you to a trial. Guaranteed contract and guaranteed visa. Send a 150,000 CFA application fee by Western Union by Friday, limited places. WhatsApp contact only.',
    );
    assert.equal(r.level, 'high');
    assert.deepEqual(r.flags, ['asks_for_money', 'guaranteed_visa', 'guaranteed_contract', 'private_contact', 'urgency']);
    assert.equal(r.score, 100);
});

test('prototype sample (French) is high risk', () => {
    const r = checkOffer(
        "Bonjour, le club européen FC Atlantique vous invite à un essai. Contrat garanti et visa garanti. Envoyez 150 000 FCFA de frais de dossier par Western Union avant vendredi, places limitées. Contact WhatsApp uniquement.",
    );
    assert.equal(r.level, 'high');
    assert.ok(r.flags.includes('asks_for_money'));
    assert.ok(r.flags.includes('guaranteed_visa'));
    assert.ok(r.flags.includes('urgency'));
});

test('mobile money and ID requests are flagged', () => {
    assert.deepEqual(checkOffer('Envoyez la caution par Orange Money').flags, ['asks_for_money']);
    assert.deepEqual(checkOffer('Pay via M-Pesa').flags, ['asks_for_money']);
    assert.deepEqual(checkOffer('Send us a scan of your passport').flags, ['identity_documents']);
    assert.deepEqual(checkOffer("Envoyez une copie de votre pièce d'identité").flags, ['identity_documents']);
});

test('a normal offer has no warning sign', () => {
    const r = checkOffer(
        "Le club FC Rivière-Nord organise un essai gratuit pour milieux offensifs nés entre 2003 et 2008, dans tout le pays. Candidature via la plateforme Contactfoot. Contact : recrutement@riviere-nord.be",
    );
    assert.deepEqual(r.flags, []);
    assert.equal(r.level, 'low');
    assert.equal(r.score, 0);
});

test('"pays" (country) is not read as "pay"', () => {
    assert.deepEqual(checkOffer('Joueurs de tous les pays bienvenus').flags, []);
});

test('medium risk between 20 and 49', () => {
    const r = checkOffer('Guaranteed contract, contact us on WhatsApp');
    assert.equal(r.score, 30);
    assert.equal(r.level, 'medium');
});
