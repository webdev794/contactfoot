import { panel } from '@/components/network/directory';
import { SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useLocale, useT } from '@/lib/i18n';
import { CONTACT, CONTACT_IS_DEMO } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head } from '@inertiajs/react';
import { longDate } from '@shared/i18n';
import type { ReactNode } from 'react';

export const legalLink = 'text-pitch-2 dark:text-sun font-semibold underline underline-offset-2 [overflow-wrap:anywhere]';
/** Standalone contact links: 44 px tall on phones, 24 px from 768 px (accessibility pass). */
const contactLink = 'inline-flex min-h-11 items-center md:min-h-6';

/**
 * Frame of the privacy policy and account deletion pages (decisions.md 2026-12-28): public, in the 8 languages, inside the
 * phone app too. A "draft" notice with the date of the texts (to be checked by the client's lawyer, requirements.md
 * section 5), then the sections.
 */
export function LegalPage({ title, subtitle, updated, children }: { title: string; subtitle: string; updated: string; children: ReactNode }) {
    const t = useT();
    const { intl } = useLocale();

    return (
        <SiteLayout hero={<SiteHero title={title} subtitle={subtitle} />}>
            <Head title={title} />
            <article className="mx-auto max-w-3xl space-y-5">
                <p role="note" className="border-sun bg-sun/15 text-ink rounded-[10px] border px-3 py-2.5 text-sm">
                    <span className="font-semibold">{t('legal.draft')}</span> {t('legal.updated', { date: longDate(updated, intl) })}
                </p>
                {children}
            </article>
        </SiteLayout>
    );
}

/** A titled section with a list of points (or any content). */
export function LegalSection({ id, title, items, children }: { id: string; title: string; items?: ReactNode[]; children?: ReactNode }) {
    const headingId = `legal-${id}`;
    return (
        <section aria-labelledby={headingId} className={panel}>
            <h2 id={headingId} className="font-sans text-lg font-bold">
                {title}
            </h2>
            {items && (
                <ul className="mt-2 list-disc space-y-1.5 ps-5 text-[15px] [overflow-wrap:anywhere]">
                    {items.map((item, i) => (
                        <li key={i}>{item}</li>
                    ))}
                </ul>
            )}
            {children}
        </section>
    );
}

/** The footer's contact details (email and phone links), with the "demo details" note while they are the prototype's. */
export function LegalContact() {
    const t = useT();
    return (
        <>
            <p className="mt-2 flex flex-wrap gap-x-4 gap-y-1">
                <a href={`mailto:${CONTACT.email}`} className={cn(legalLink, contactLink)} dir="ltr">
                    {CONTACT.email}
                </a>
                <a href={`tel:${CONTACT.phone.replace(/\s/g, '')}`} className={cn(legalLink, contactLink)} dir="ltr">
                    {CONTACT.phone}
                </a>
            </p>
            {CONTACT_IS_DEMO && <p className="text-mute mt-1 text-[13px]">{t('protect.help.demo_contact')}</p>}
        </>
    );
}
