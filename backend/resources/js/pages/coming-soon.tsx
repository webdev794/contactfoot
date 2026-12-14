import { SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useT } from '@/lib/i18n';
import type { PageId } from '@/lib/site';
import { appUrl } from '@/lib/site';
import { Head, Link } from '@inertiajs/react';

/** Branded placeholder for menu pages that are not built yet. */
export default function ComingSoon({ page }: { page: PageId }) {
    const t = useT();
    const label = t(`nav.${page}`);

    return (
        <SiteLayout hero={<SiteHero title={t(`pages.${page}.title`)} subtitle={t(`pages.${page}.subtitle`)} />}>
            <Head title={label} />
            <section className="border-line bg-surface mx-auto flex max-w-2xl flex-col items-center gap-3 rounded-[14px] border px-6 py-12 text-center">
                <span className="bg-sun rounded-full px-3 py-1 text-[13px] font-semibold text-[#3a2a00]">{t('coming_soon.badge')}</span>
                <h2 className="text-[clamp(28px,3vw,40px)]">{label}</h2>
                <p className="text-mute max-w-[48ch]">{t('coming_soon.text')}</p>
                <Link
                    href={appUrl('/')}
                    className="bg-pitch hover:bg-pitch-2 mt-2 inline-flex min-h-11 items-center rounded-[10px] px-4 py-2.5 font-semibold text-white"
                >
                    {t('coming_soon.back')}
                </Link>
            </section>
        </SiteLayout>
    );
}
