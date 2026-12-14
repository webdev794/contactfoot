import { ReactNode } from 'react';

interface Props {
    title: string;
    subtitle?: string;
    /** Right-hand side, e.g. the Home page's headline numbers. */
    aside?: ReactNode;
}

/** Green striped band under the header with the page title (prototype "hero"). */
export function SiteHero({ title, subtitle, aside }: Props) {
    return (
        <section className="cf-hero border-b-4 border-white text-white">
            <div className="mx-auto grid max-w-[1320px] items-end gap-2.5 px-[max(4vw,16px)] pt-4 pb-[18px] sm:gap-5 sm:pt-[22px] sm:pb-[26px] md:grid-cols-[minmax(0,1fr)_auto]">
                <div>
                    <h1 className="text-[clamp(32px,4.4vw,50px)] text-balance">{title}</h1>
                    {subtitle && <p className="text-chalk mt-1.5 max-w-[62ch]">{subtitle}</p>}
                </div>
                {aside}
            </div>
        </section>
    );
}

export function HeroStat({ value, label }: { value: string; label: string }) {
    return (
        <div className="text-chalk text-[13px] sm:text-sm">
            <b className="font-display text-sun block text-2xl leading-none sm:text-[34px]">{value}</b>
            {label}
        </div>
    );
}
