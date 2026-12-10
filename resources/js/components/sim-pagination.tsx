import { Link } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { Button } from '@/components/ui/button';

export type SimPaginationLink = { url: string | null; label: string; active: boolean };

export function SimPagination({ links }: { links: SimPaginationLink[] }) {
    if (links.length < 4) return null;

    const previous = links[0];
    const next = links[links.length - 1];
    const activePage = links.find((link) => link.active)?.label ?? '1';
    const lastPage = links
        .map((link) => Number(link.label))
        .filter((page) => Number.isInteger(page) && page > 0)
        .at(-1) ?? activePage;

    return (
        <nav aria-label="Navigasi halaman" className="w-full md:w-auto">
            <div className="flex w-full items-center justify-between gap-3 rounded-md border border-border bg-card p-1 md:hidden">
                <PageControl link={previous} direction="previous" />
                <span className="min-w-0 flex-1 text-center text-sm tabular-nums" aria-live="polite">
                    Halaman <span className="font-semibold text-foreground">{activePage}</span> dari {lastPage}
                </span>
                <PageControl link={next} direction="next" />
            </div>
            <div className="hidden flex-wrap items-center justify-end gap-2 md:flex">
                {links.map((link, index) => (
                    <Button
                        key={`${link.label}-${index}`}
                        size={index === 0 || index === links.length - 1 ? 'icon' : 'sm'}
                        variant={link.active ? 'default' : index === 0 || index === links.length - 1 ? 'ghost' : 'outline'}
                        className={link.active ? 'min-h-11 min-w-11 bg-primary text-primary-foreground hover:bg-primary/90' : index === 0 || index === links.length - 1 ? 'min-h-11 min-w-11 px-1 text-muted-foreground hover:bg-muted hover:text-foreground' : 'min-h-11 border-border bg-background text-foreground hover:bg-muted'}
                        disabled={!link.url}
                        asChild={Boolean(link.url)}
                    >
                        {link.url ? <Link href={link.url} preserveState preserveScroll aria-label={index === 0 ? 'Halaman sebelumnya' : index === links.length - 1 ? 'Halaman berikutnya' : `Halaman ${link.label}`}>
                            {index === 0 ? <ChevronLeft className="size-4" /> : index === links.length - 1 ? <ChevronRight className="size-4" /> : link.label}
                        </Link> : <span aria-label={index === 0 ? 'Halaman sebelumnya' : 'Halaman berikutnya'}>{index === 0 ? <ChevronLeft className="size-4" /> : <ChevronRight className="size-4" />}</span>}
                    </Button>
                ))}
            </div>
        </nav>
    );
}

function PageControl({ link, direction }: { link: SimPaginationLink; direction: 'previous' | 'next' }) {
    const label = direction === 'previous' ? 'Halaman sebelumnya' : 'Halaman berikutnya';
    const Icon = direction === 'previous' ? ChevronLeft : ChevronRight;

    return (
        <Button
            type="button"
            size="icon"
            variant="ghost"
            className="size-11 shrink-0 text-muted-foreground hover:bg-muted hover:text-foreground"
            disabled={!link.url}
            asChild={Boolean(link.url)}
            aria-label={label}
        >
            {link.url ? <Link href={link.url} preserveState preserveScroll><Icon className="size-4" aria-hidden="true" /></Link> : <Icon className="size-4" aria-hidden="true" />}
        </Button>
    );
}
