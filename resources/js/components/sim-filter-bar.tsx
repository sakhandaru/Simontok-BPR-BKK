import { Filter, Search, SlidersHorizontal, X } from 'lucide-react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle, SheetTrigger } from '@/components/ui/sheet';

export type SimQuickFilter = { label: string; onSelect: () => void; active?: boolean };

export type SimActiveChip = { key: string; label: string; onRemove: () => void };

type SimFilterBarProps = {
    search: string;
    searchPlaceholder?: string;
    onSearchChange: (value: string) => void;
    onApply: () => void;
    onReset: () => void;
    activeFilterCount?: number;
    quickFilters?: SimQuickFilter[];
    activeChips?: SimActiveChip[];
    children: ReactNode;
};

export function SimFilterBar({ search, searchPlaceholder = 'Cari...', onSearchChange, onApply, onReset, activeFilterCount = 0, quickFilters = [], activeChips = [], children }: SimFilterBarProps) {
    const [mobileOpen, setMobileOpen] = useState(false);
    const [desktopOpen, setDesktopOpen] = useState(false);
    const apply = () => {
        onApply();
        setMobileOpen(false);
        setDesktopOpen(false);
    };
    const reset = () => {
        onReset();
        setMobileOpen(false);
        setDesktopOpen(false);
    };
    const filterFields = () => <div className="grid gap-3">{children}</div>;
    const quickFilterFields = (mobile = false) => quickFilters.length > 0 && (
        <div className="mt-3 border-t pt-3">
            <p className="mb-2 text-xs font-medium text-muted-foreground">Filter cepat</p>
            <div className="flex flex-wrap gap-1.5">
                {quickFilters.map((filter) => (
                    <Button
                        key={filter.label}
                        type="button"
                        size="sm"
                        className={mobile ? 'min-h-11' : undefined}
                        variant={filter.active ? 'default' : 'outline'}
                        onClick={() => {
                            filter.onSelect();
                            setMobileOpen(false);
                            setDesktopOpen(false);
                        }}
                    >
                        {filter.label}
                    </Button>
                ))}
            </div>
        </div>
    );
    const filterTrigger = () => (
        <Button type="button" variant="outline" size="icon" className="relative size-11 shrink-0" aria-label="Buka filter" title="Buka filter">
            <SlidersHorizontal className="size-4" />
            {activeFilterCount > 0 && <span className="absolute -right-1 -top-1 flex size-4 items-center justify-center rounded-full bg-primary text-[10px] text-primary-foreground">{activeFilterCount}</span>}
        </Button>
    );

    return <form onSubmit={(event: FormEvent) => { event.preventDefault(); apply(); }} className="pb-4">
        <div className="flex gap-2">
            <div className="relative min-w-0 flex-1">
                <Search className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" aria-hidden="true" />
                <Input className="h-11 pl-9" value={search} onChange={(event) => onSearchChange(event.target.value)} placeholder={searchPlaceholder} aria-label={searchPlaceholder} enterKeyHint="search" />
            </div>
            <div className="hidden md:block">
                <DropdownMenu open={desktopOpen} onOpenChange={setDesktopOpen}>
                    <DropdownMenuTrigger asChild>{filterTrigger()}</DropdownMenuTrigger>
                    <DropdownMenuContent align="end" className="max-h-[min(480px,calc(100vh-6rem))] w-[min(320px,calc(100vw-2rem))] overflow-y-auto p-3" onCloseAutoFocus={(event) => event.preventDefault()}>
                        <div className="mb-3"><p className="text-sm font-semibold">Filter order</p></div>
                        {filterFields()}
                        {quickFilterFields()}
                        <div className="mt-3 flex justify-end gap-2 border-t pt-3">
                            <Button type="button" size="sm" variant="outline" onClick={reset}><Filter className="size-3.5" />Reset</Button>
                            <Button type="button" size="sm" onClick={apply}>Terapkan</Button>
                        </div>
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
            <div className="md:hidden">
                <Sheet open={mobileOpen} onOpenChange={setMobileOpen}>
                    <SheetTrigger asChild>{filterTrigger()}</SheetTrigger>
                    <SheetContent side="bottom" className="max-h-[85dvh] gap-0 overflow-hidden rounded-t-xl border-x-0 p-0">
                        <SheetHeader className="shrink-0 border-b px-4 py-3 pr-14 text-left">
                            <SheetTitle className="text-base">Filter order</SheetTitle>
                            <SheetDescription>Pilih kriteria untuk menyaring daftar.</SheetDescription>
                        </SheetHeader>
                        <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain px-4 py-3">
                            {filterFields()}
                            {quickFilterFields(true)}
                        </div>
                        <div className="flex shrink-0 gap-2 border-t bg-background px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]">
                            <Button type="button" className="h-11 flex-1" variant="outline" onClick={reset}><Filter className="size-3.5" />Reset</Button>
                            <Button type="button" className="h-11 flex-1" onClick={apply}>Terapkan</Button>
                        </div>
                    </SheetContent>
                </Sheet>
            </div>
        </div>
        {activeChips.length > 0 && (
            <div className="mt-2 flex flex-wrap items-center gap-1.5">
                <span className="text-xs text-muted-foreground">Filter aktif:</span>
                {activeChips.map((chip) => (
                    <button key={chip.key} type="button" onClick={chip.onRemove} className="inline-flex min-h-9 items-center gap-1 rounded-full border border-border bg-muted/40 px-2.5 py-1 text-xs font-medium hover:bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring" title={`Hapus filter ${chip.label}`}>
                        {chip.label}
                        <X className="size-3" aria-hidden="true" />
                    </button>
                ))}
            </div>
        )}
    </form>;
}
