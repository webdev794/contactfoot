import { btnGhost } from '@/components/opportunities/offer-card';
import { useT } from '@/lib/i18n';
import { encodeQr, qrPath, qrSvg, type QrCode } from '@shared/qr';
import { useMemo } from 'react';

/** Modules of white around the code: scanners need 4. */
const BORDER = 4;

function download(blob: Blob, name: string) {
    const href = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = href;
    a.download = name;
    document.body.appendChild(a);
    a.click();
    a.remove();
    window.setTimeout(() => URL.revokeObjectURL(href), 10_000);
}

/** A PNG about 1000 px wide (sharp on a printed CV), black on white. */
function downloadPng(qr: QrCode, file: string) {
    const n = qr.size + BORDER * 2;
    const scale = Math.max(8, Math.floor(1000 / n));
    const canvas = document.createElement('canvas');
    canvas.width = canvas.height = n * scale;
    const ctx = canvas.getContext('2d');
    if (!ctx) return;
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.fillStyle = '#000000';
    qr.modules.forEach((row, y) =>
        row.forEach((dark, x) => {
            if (dark) ctx.fillRect((x + BORDER) * scale, (y + BORDER) * scale, scale, scale);
        }),
    );
    canvas.toBlob((blob) => blob && download(blob, `${file}.png`), 'image/png');
}

/**
 * My passport › "Share my player card": the QR code of the card's public link (decisions.md 2026-12-30). Made in the
 * browser by our own encoder (packages/shared/src/qr.ts): the link is never sent to an outside QR service. It holds
 * exactly the shared link (no ?lang=, B266), so a new link or "Turn sharing off" ends it like the link itself.
 * Always black on white (dark mode too): scanners need the contrast.
 */
/** The texts and file name of the QR code: the player card's (default) or the Coach CV's. */
export interface QrTexts {
    title: string;
    alt: string;
    hint: string;
    file: string;
}

const PLAYER_CARD_QR: QrTexts = {
    title: 'player_card.qr.title',
    alt: 'player_card.qr.alt',
    hint: 'player_card.qr.hint',
    file: 'contactfoot-player-card-qr',
};

export function CardQr({ url, texts = PLAYER_CARD_QR }: { url: string; texts?: QrTexts }) {
    const t = useT();
    const qr = useMemo(() => {
        try {
            return encodeQr(url, 'M');
        } catch {
            return null;
        }
    }, [url]);
    if (!qr) return null;
    const n = qr.size + BORDER * 2;

    return (
        <div className="mt-3">
            <h4 className="font-semibold">{t(texts.title)}</h4>
            <div className="mt-2 flex flex-wrap items-start gap-4">
                <svg
                    viewBox={`0 0 ${n} ${n}`}
                    role="img"
                    aria-label={t(texts.alt)}
                    shapeRendering="crispEdges"
                    className="border-line h-56 w-56 max-w-full shrink-0 rounded-[10px] border bg-white"
                >
                    <rect width={n} height={n} fill="#ffffff" />
                    <path d={qrPath(qr, BORDER)} fill="#000000" />
                </svg>
                <div className="min-w-0 flex-[1_1_200px]">
                    <p className="text-sm">{t(texts.hint)}</p>
                    <div className="mt-2 flex flex-wrap gap-2">
                        <button type="button" onClick={() => downloadPng(qr, texts.file)} className={btnGhost}>
                            {t('player_card.qr.png')}
                        </button>
                        <button
                            type="button"
                            onClick={() => download(new Blob([qrSvg(qr, BORDER)], { type: 'image/svg+xml' }), `${texts.file}.svg`)}
                            className={btnGhost}
                        >
                            {t('player_card.qr.svg')}
                        </button>
                    </div>
                </div>
            </div>
        </div>
    );
}
