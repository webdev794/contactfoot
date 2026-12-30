import { useT } from '@/lib/i18n';
import * as Dialog from '@radix-ui/react-dialog';
import { CircleAlert, CircleCheck, Info } from 'lucide-react';
import { ReactNode } from 'react';

/** Shared by the Network directories (Licensed agents, Coaches, Photographers). */
export const panel = 'rounded-[14px] border border-line bg-surface p-[18px]';
export const linkBtn = 'hit-area text-pitch-2 dark:text-sun text-sm font-semibold underline underline-offset-2';
export const fieldLabel = 'flex flex-col gap-1 text-sm font-semibold';

/** Lower case without accents, for the search boxes. */
export const fold = (s: string) => s.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();

/**
 * Licences are declared by the person: "declared, not checked" until the Contactfoot team checks it on the
 * Administration page — "checked by Contactfoot" or "not confirmed by Contactfoot" (the team could not confirm it);
 * never "verified". Same wording for agents and coaches; photographers and sponsors pass their own texts (profile).
 */
export function LicenceBadge({
    checked,
    notConfirmed = false,
    checkedKey = 'agents.card.checked',
    declaredKey = 'agents.card.declared',
    notConfirmedKey = 'agents.card.not_confirmed',
}: {
    checked: boolean;
    notConfirmed?: boolean;
    checkedKey?: string;
    declaredKey?: string;
    notConfirmedKey?: string;
}) {
    const t = useT();
    if (checked) {
        return (
            <span className="text-pitch-2 dark:text-sun inline-flex items-center gap-1.5 text-[13px] font-bold">
                <CircleCheck className="size-4" aria-hidden />
                {t(checkedKey)}
            </span>
        );
    }
    if (notConfirmed) {
        return (
            <span className="bg-alert/15 text-alert dark:bg-alert/25 inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-[13px] font-bold dark:text-[#ffb4ab]">
                <CircleAlert className="size-4" aria-hidden />
                {t(notConfirmedKey)}
            </span>
        );
    }
    return (
        <span className="inline-flex items-center gap-1.5 rounded-full bg-[#fff4d0] px-2.5 py-0.5 text-[13px] font-semibold text-[#5a4300]">
            <Info className="size-4" aria-hidden />
            {t(declaredKey)}
        </span>
    );
}

/** The badge's text for a one-line mention (popups): licence checked, not confirmed, or declared. */
export const licenceStateKey = (p: { licence_checked: boolean; licence_not_confirmed?: boolean }) =>
    p.licence_checked ? 'agents.card.checked' : p.licence_not_confirmed ? 'agents.card.not_confirmed' : 'agents.card.declared';

/** Popup frame of the directories (Contact / Message, own profile). */
export function DirectoryDialog({ open, onClose, title, children }: { open: boolean; onClose: () => void; title: string; children: ReactNode }) {
    return (
        <Dialog.Root open={open} onOpenChange={(o) => !o && onClose()}>
            <Dialog.Portal>
                <Dialog.Overlay className="fixed inset-0 z-50 bg-[rgba(5,20,12,.6)]" />
                <Dialog.Content
                    aria-describedby={undefined}
                    className="bg-surface text-ink fixed top-1/2 left-1/2 z-50 max-h-[92vh] w-[min(520px,94vw)] -translate-x-1/2 -translate-y-1/2 overflow-y-auto rounded-2xl p-[22px] shadow-xl"
                >
                    <Dialog.Title className="font-display text-[28px] leading-tight font-extrabold break-words" dir="auto">
                        {title}
                    </Dialog.Title>
                    {children}
                </Dialog.Content>
            </Dialog.Portal>
        </Dialog.Root>
    );
}
