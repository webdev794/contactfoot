// Run: node --test packages/shared/src/offerChecker.languages.test.ts   (Node 23.6+ runs TypeScript directly)
// 2026-12-29: the checker's words in Spanish, Portuguese, German, Russian, Chinese and Arabic ("manual": written by Claude,
// for a native speaker's review). The same texts are in offerChecker.fixtures.json, so the PHP copy reads them the same.
import assert from "node:assert/strict";
import { test } from "node:test";
import {
  checkOffer,
  SIMPLIFIED,
  TRADITIONAL,
  type OfferCheckFlag,
} from "./offerChecker.ts";

type Sign = readonly [OfferCheckFlag, string];

// Each sign of the French and English lists, written as a scam message would write it.
const SIGNS: Readonly<Record<string, readonly Sign[]>> = {
  es: [
    ["asks_for_money", "Tasa de licencia: 150 euros"],
    ["asks_for_money", "La tasa del visado es de 300 euros"],
    ["asks_for_money", "Los honorarios del agente son 500 euros"],
    ["asks_for_money", "Comision del agente: 200 euros"],
    ["asks_for_money", "Precio de la prueba: 100 euros"],
    ["asks_for_money", "La prueba cuesta 100 euros"],
    ["asks_for_money", "Haz un ingreso de 100 euros en esta cuenta"],
    ["asks_for_money", "Hay que adelantar el dinero del billete"],
    ["asks_for_money", "Mándanos el importe por giro postal"],
    ["guaranteed_contract", "Te garantizamos un contrato profesional"],
    ["guaranteed_contract", "Firma garantizada con un club de primera"],
    ["guaranteed_visa", "Te garantizamos el visado"],
    ["urgency", "Solo hoy, quedan pocas plazas"],
    ["urgency", "Responde cuanto antes"],
    ["private_contact", "Contáctame fuera de la plataforma"],
    ["identity_documents", "Mándame una foto de tu DNI"],
  ],
  pt: [
    ["asks_for_money", "Taxa de visto: 300 euros"],
    ["asks_for_money", "Os honorários do empresário são 500 euros"],
    ["asks_for_money", "O teste custa 100 euros"],
    ["asks_for_money", "Preço do teste: 100 euros"],
    ["asks_for_money", "Envie o valor por transferência"],
    ["guaranteed_contract", "Garantimos um contrato profissional"],
    ["guaranteed_contract", "Contrato assegurado na Europa"],
    ["guaranteed_visa", "Garantimos o visto"],
    ["urgency", "Só hoje, poucas vagas"],
    ["urgency", "Responda o mais rapido possivel"],
    ["private_contact", "Fala comigo fora da plataforma"],
    ["identity_documents", "Mande uma cópia do seu BI"],
    ["identity_documents", "Envie o seu RG e CPF"],
  ],
  de: [
    ["asks_for_money", "Du musst 300 Euro zahlen"],
    ["asks_for_money", "Das Probetraining kostet 200 Euro"],
    ["asks_for_money", "Kosten für das Probetraining: 300 Euro"],
    ["asks_for_money", "Die Provision für den Berater beträgt 500 Euro"],
    ["asks_for_money", "Vermittlungsprovision 500 Euro"],
    ["guaranteed_contract", "Wir garantieren dir einen Profivertrag"],
    ["guaranteed_contract", "Profivertrag sicher"],
    ["guaranteed_visa", "Wir garantieren dir das Visum"],
    ["urgency", "Nur heute, wenige Plätze frei"],
    ["urgency", "Antworte so schnell wie möglich"],
    ["private_contact", "Schreib mir außerhalb der Plattform"],
    ["private_contact", "Melde dich per Privatnachricht"],
    ["identity_documents", "Schick mir eine Ausweiskopie"],
  ],
  ru: [
    ["asks_for_money", "Переведи на карту"],
    ["asks_for_money", "Перевод по СБП"],
    ["asks_for_money", "Оплата через Qiwi"],
    ["asks_for_money", "Просмотр стоит 100 евро"],
    ["asks_for_money", "Сбор за оформление визы 300 евро"],
    ["asks_for_money", "Комиссия агента 500 евро"],
    ["guaranteed_contract", "Гарантируем профессиональный контракт"],
    ["guaranteed_visa", "Гарантируем визу"],
    ["urgency", "Только сегодня, осталось мало мест"],
    ["urgency", "Ответь как можно скорее"],
    ["private_contact", "Пиши мне в личные сообщения"],
    ["private_contact", "Свяжись со мной вне сайта"],
  ],
  zh: [
    ["asks_for_money", "签证费3000元"],
    ["asks_for_money", "需要交经纪费"],
    ["asks_for_money", "代理费五千"],
    ["asks_for_money", "请先交服务费500元再来试训"],
    ["asks_for_money", "用支付宝付"],
    ["asks_for_money", "打到我的银行卡"],
    ["asks_for_money", "办理签证需要费用2000元"],
    ["asks_for_money", "交钱才能试训"],
    ["guaranteed_contract", "百分百签约"],
    ["guaranteed_contract", "包进职业队"],
    ["guaranteed_contract", "一定能签合同"],
    ["guaranteed_visa", "包出签"],
    ["guaranteed_visa", "百分百出签"],
    ["urgency", "仅限今天，名额不多"],
    ["urgency", "抓紧时间报名"],
    ["urgency", "只剩三个名额"],
    ["private_contact", "私下联系我"],
    ["private_contact", "加我好友详聊"],
    ["identity_documents", "发一下证件照片"],
  ],
  ar: [
    ["asks_for_money", "مصاريف الفيزا على اللاعب"],
    ["asks_for_money", "عمولة الوكيل 500 دولار"],
    ["asks_for_money", "تحويل بنكي قبل الاختبار"],
    ["asks_for_money", "الدفع عن طريق موبايل موني"],
    ["asks_for_money", "دفعة مقدمة قبل السفر"],
    // Letter variants: Persian yeh, tatweel, short vowels.
    ["asks_for_money", "مصاریف الفیزا"],
    ["asks_for_money", "مـصـاريـف التـسـجـيـل"],
    ["asks_for_money", "مَصَارِيف المَلَف"],
    ["guaranteed_contract", "نضمن لك عقد احترافي"],
    ["guaranteed_contract", "عقد احتراف مضمون"],
    ["guaranteed_visa", "نضمن لك التأشيرة"],
    // Maghreb spelling of "visa" with veh.
    ["guaranteed_visa", "ڤيزا مضمونة"],
    ["urgency", "اليوم فقط، الأماكن محدودة"],
    ["urgency", "قبل فوات الأوان"],
    ["urgency", "عدد المقاعد محدود"],
    ["private_contact", "تواصل معي خارج الموقع"],
    ["private_contact", "كلمني خاص"],
    ["identity_documents", "أرسل صورة الهوية"],
    ["identity_documents", "صورة البطاقة الشخصية"],
    ["identity_documents", "بطاقة التعريف الوطنية"],
  ],
};

// Ordinary offers and club texts in each language: no warning sign.
const ORDINARY: Readonly<Record<string, readonly string[]>> = {
  es: [
    "El club CD Atlántico busca un delantero centro nacido entre 2004 y 2007. Prueba gratuita el 15 de marzo en nuestro estadio. Ofrecemos alojamiento, comida y un salario de 1.200 euros al mes. Candidaturas solo por Contactfoot.",
    "Buscamos lateral izquierdo con experiencia en segunda división. Contrato de una temporada con opción a otra. El club paga el viaje y el visado.",
    "Tasa de éxito de nuestra academia: 80 % de los jugadores siguen en el fútbol. La prueba es gratis.",
    "El club paga la tasa de licencia.",
    "Sin tasas ni honorarios para el jugador.",
    "No te garantizamos un contrato, solo una prueba justa.",
    "Nadie te garantiza un contrato.",
    "Haz un giro de 180 grados y dispara.",
    "La inscripción cuesta 0 euros.",
    "Contrato de una temporada con seguro médico.",
    "Trabajo en el sector privado, juego los fines de semana.",
  ],
  pt: [
    "O clube FC Atlântico procura um médio defensivo nascido entre 2003 e 2006. Teste gratuito no dia 10 de abril. Oferecemos alojamento, alimentação e um salário de 900 euros por mês. Candidaturas apenas pelo Contactfoot.",
    "Procuramos guarda-redes com experiência. O clube paga a viagem e o visto. Sem taxas.",
    "Contrato de duas temporadas para o vencedor do torneio. Inscrição gratuita.",
    "Não garantimos o visto.",
    "É bi-campeão e capitão da equipa.",
    "O teste é gratuito e a inscrição também.",
  ],
  de: [
    "Der FC Atlantik sucht einen Innenverteidiger (Jahrgang 2003–2006). Kostenloses Probetraining am 12. Mai. Wir bieten Unterkunft, Verpflegung und ein Gehalt von 1.500 Euro im Monat. Bewerbung nur über Contactfoot.",
    "Wir zahlen die Reise und das Visum. Keine Gebühren für Spieler.",
    "Die Zahlen sprechen für sich: 12 Tore in 20 Spielen.",
    "Die Kosten für die Anmeldung übernimmt der Verein.",
    "Das Probetraining kostet nichts.",
    "Bitte 2 Videos schicken.",
    "Wir können dir 1.500 Euro im Monat zahlen.",
    "Wir können dir keinen Vertrag garantieren.",
    "Wir garantieren dir keinen Vertrag.",
    "Der Spielerausweis wird vom Verband ausgestellt.",
  ],
  ru: [
    "Клуб ФК Атлантик ищет центрального защитника 2003–2006 годов рождения. Бесплатный просмотр 12 мая. Предоставляем жильё, питание и зарплату 1500 евро в месяц. Заявки только через Contactfoot.",
    "Клуб оплачивает дорогу и визу. Никаких сборов и комиссий с игроков.",
    "Карта стадиона есть на сайте клуба.",
    "Контракт на два сезона для лучшего игрока турнира.",
    "Мы не гарантируем визу.",
    "Никто не гарантирует контракт.",
    "Отправь видео на номер тренера.",
    "Просмотр ничего не стоит.",
  ],
  zh: [
    "大西洋足球俱乐部招募2003年至2006年出生的中后卫。5月12日免费试训。俱乐部提供住宿、伙食和每月1500欧元工资。仅通过Contactfoot申请。",
    "俱乐部承担机票和签证费用，球员无需付任何费用。",
    "今天下午六点训练，请准时到场。",
    "我们的青训营已有三名球员签约职业队。",
    "不一定能签约，要看试训表现。",
    "不保证出签。",
    "不收服务费，免培训费。",
    "不要转钱给任何人。",
  ],
  ar: [
    "نادي الأطلسي يبحث عن مدافع مواليد 2003 إلى 2006. اختبار مجاني يوم 12 مايو. نوفر السكن والطعام وراتب 1500 يورو في الشهر. التقديم عبر Contactfoot فقط.",
    "النادي يتكفل بتذاكر السفر والتأشيرة. لا توجد أي رسوم على اللاعبين.",
    "النادي يتحمل مصاريف الفيزا.",
    "النادي يتكفل برسوم التسجيل.",
    "لا توجد أي رسوم أو عمولة.",
    "لا نضمن لك عقد.",
    "لاعب يتميز بسرعة كبيرة.",
    "يعمل في القطاع الخاص.",
    "عقد لموسمين لأفضل لاعب في البطولة.",
  ],
};

for (const [lang, signs] of Object.entries(SIGNS)) {
  test(`${lang}: each scam sign is found (2026-12-29)`, () => {
    for (const [flag, text] of signs)
      assert.ok(checkOffer(text).flags.includes(flag), `${flag}: ${text}`);
  });
}

for (const [lang, texts] of Object.entries(ORDINARY)) {
  test(`${lang}: ordinary offers, denials and club-paid costs give no warning (2026-12-29)`, () => {
    for (const text of texts)
      assert.deepEqual(checkOffer(text).flags, [], text);
  });
}

test("the text's own language is read, whatever the page's language: there is no language setting", () => {
  // The rules read the 8 languages at once (checkOffer takes only the text): an Arabic offer seen on the French page or a
  // Chinese one on the English page gives the same warning signs.
  assert.equal(checkOffer.length, 1);
  assert.deepEqual(
    checkOffer("نضمن لك عقد احترافي. ادفع الرسوم اليوم فقط").flags,
    ["asks_for_money", "guaranteed_contract", "urgency"],
  );
});

// Offer checker follow-ups (2026-12-29): the misses listed after the first version (visa costs in German and Russian, a
// Russian contract "100%", the Arabic "ضمان عقد", traditional Chinese characters) and the false alarm on "不保证签约".
// The same texts are in offerChecker.fixtures.json (the PHP copy).
const FOLLOW_UP_SIGNS: readonly Sign[] = [
  ["asks_for_money", "Kosten für das Visum: 300 Euro"],
  ["asks_for_money", "Visakosten trägt der Spieler."],
  ["asks_for_money", "Стоимость визы 200 евро."],
  ["guaranteed_contract", "Контракт 100% будет, приезжай."],
  ["guaranteed_contract", "100% подпишешь контракт с клубом."],
  ["guaranteed_visa", "Виза 100% будет."],
  ["guaranteed_contract", "ضمان عقد احترافي مع نادي أوروبي"],
  ["asks_for_money", "簽證費500元，先交錢。"],
  ["asks_for_money", "需要費用2000元"],
  ["guaranteed_contract", "保證簽約職業隊"],
  ["guaranteed_visa", "保證簽證，費用自理"],
  ["private_contact", "請加我微信"],
  ["guaranteed_contract", "我们能保证签约。"],
];
const FOLLOW_UP_ORDINARY: readonly string[] = [
  "Die Kosten für das Visum übernimmt der Verein.",
  "Die Kosten für das Visum werden vom Verein bezahlt.",
  "Der Verein übernimmt die Kosten für das Visum.",
  "Стоимость визы оплачивает клуб.",
  "Стоимость визы оплачивается клубом.",
  "Стоимость визы за счёт клуба.",
  "Контракт: 100% зарплаты выплачивается вовремя.",
  "لا يوجد ضمان عقد، فقط اختبار عادل.",
  "بدون ضمان عقد.",
  "俱樂部承擔機票和簽證費用，球員無需付任何費用。",
  "不保证签约，要看试训表现。",
  "不保證簽約。",
  "我们不能保证签约。",
  "无法保证签证。",
];

test("follow-ups: the listed misses are found (2026-12-29)", () => {
  for (const [flag, text] of FOLLOW_UP_SIGNS)
    assert.ok(checkOffer(text).flags.includes(flag), `${flag}: ${text}`);
});

test("follow-ups: club-paid visa costs, denials and Chinese negations give no warning (2026-12-29)", () => {
  for (const text of FOLLOW_UP_ORDINARY)
    assert.deepEqual(checkOffer(text).flags, [], text);
});

test("traditional Chinese characters are read as their simplified forms, one for one (2026-12-29)", () => {
  const traditional = Array.from(TRADITIONAL);
  const simplified = Array.from(SIMPLIFIED);
  assert.equal(traditional.length, simplified.length);
  assert.equal(new Set(traditional).size, traditional.length);
  traditional.forEach((ch, i) => assert.notEqual(ch, simplified[i], ch));
  // A traditional text gives the same flags as the simplified one.
  assert.deepEqual(
    checkOffer("保證簽約，簽證費500元").flags,
    checkOffer("保证签约，签证费500元").flags,
  );
});

// B271: Latin look-alike letters typed inside Russian words; B272: honest denials of a contract in Spanish, Portuguese,
// Arabic and Chinese (also in offerChecker.fixtures.json, read by the PHP copy).
test("B271: Latin look-alikes inside Cyrillic words are read as Cyrillic", () => {
  for (const [flag, text] of [
    ["asks_for_money", "Пepeвeди дeньги нa кapту"],
    ["asks_for_money", "Переведи дeньги на кapту"],
    ["guaranteed_visa", "Мы гapaнтиpуeм визу"],
    ["urgency", "Тoлькo ceгoдня"],
    ["asks_for_money", "Oплaтa чepeз CБП"],
    ["private_contact", "Скинь на сбер, whаtsаpp +7 900 123 45 67"],
  ] as const)
    assert.ok(checkOffer(text).flags.includes(flag), `${flag}: ${text}`);
});

test("B272: a denied contract gives no warning, a promised one still does", () => {
  for (const text of [
    "No hay contrato garantizado",
    "Não há contrato garantido",
    "لا يوجد عقد مضمون",
    "我们不保证签约",
    "无法保证签约",
    "不包签约",
    "不保证合同",
    "没有包签约",
    "我们不收取任何费用，也不保证签约",
  ])
    assert.deepEqual(checkOffer(text).flags, [], text);
  for (const text of [
    "Contrato garantizado",
    "Contrato garantido",
    "عقد مضمون",
    "包签约",
  ])
    assert.deepEqual(checkOffer(text).flags, ["guaranteed_contract"], text);
});
