export default function HeadingSmall({ title, description }: { title: string; description?: string }) {
    return (
        <header>
            {/* h2: the page title (green band) is the h1, so a section heading is the next level (accessibility pass). */}
            <h2 className="mb-1 text-xl">{title}</h2>
            {description && <p className="text-muted-foreground text-sm">{description}</p>}
        </header>
    );
}
