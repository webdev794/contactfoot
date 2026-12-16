import { AssistantButton } from '@/components/site/assistant-button';
import { RequestNotice } from '@/components/site/request-notice';
import { SiteHeader } from '@/components/site/site-header';
import { useT } from '@/lib/i18n';
import { CONTACT } from '@/lib/site';
import { ReactNode } from 'react';

/** Public website frame: header, page content, green footer and the floating AI assistant button. */
export default function SiteLayout({ hero, children }: { hero?: ReactNode; children: ReactNode }) {
    const t = useT();

    return (
        <div className="bg-page text-ink flex min-h-screen flex-col overflow-x-clip">
            <a
                href="#main"
                className="bg-sun sr-only z-50 rounded-lg px-4 py-2 font-semibold text-[#2b2000] focus:not-sr-only focus:absolute focus:start-4 focus:top-4"
            >
                {t('header.skip')}
            </a>
            <SiteHeader />
            {hero}
            <main id="main" className="mx-auto w-full max-w-[1320px] flex-1 px-[max(4vw,16px)] pt-6 pb-12">
                {children}
            </main>
            <footer className="bg-pitch text-chalk text-sm">
                <div className="mx-auto flex max-w-[1320px] flex-wrap justify-between gap-5 px-[max(4vw,16px)] pt-[22px] pb-[84px]">
                    <span>{t('footer.copyright', { year: new Date().getFullYear() })}</span>
                    <span className="flex flex-wrap gap-x-3">
                        <a href={`mailto:${CONTACT.email}`} className="hover:text-white hover:underline">
                            {CONTACT.email}
                        </a>
                        <a href={`tel:${CONTACT.phone.replace(/\s/g, '')}`} dir="ltr" className="hover:text-white hover:underline">
                            {CONTACT.phone}
                        </a>
                    </span>
                </div>
            </footer>
            <AssistantButton />
            <RequestNotice />
        </div>
    );
}
