import { Check, ChevronDown, Search } from 'lucide-react';
import { useEffect, useId, useMemo, useRef, useState } from 'react';

type SearchableOption = { value: string; label: string };

export function SimSearchableSelect({
    value,
    onChange,
    options,
    placeholder = 'Pilih...',
    searchPlaceholder = 'Cari pilihan...',
    ariaLabel,
    className = '',
}: {
    value: string;
    onChange: (value: string) => void;
    options: SearchableOption[];
    placeholder?: string;
    searchPlaceholder?: string;
    ariaLabel: string;
    className?: string;
}) {
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [activeIndex, setActiveIndex] = useState(-1);
    const rootRef = useRef<HTMLDivElement>(null);
    const searchRef = useRef<HTMLInputElement>(null);
    const listboxId = `sim-searchable-select-${useId().replace(/:/g, '')}`;
    const allOptions = useMemo(() => [{ value: '', label: placeholder }, ...options], [options, placeholder]);
    const filteredOptions = useMemo(() => {
        const search = query.trim().toLocaleLowerCase();
        return search ? allOptions.filter((option) => option.label.toLocaleLowerCase().includes(search)) : allOptions;
    }, [allOptions, query]);
    const selectedLabel = allOptions.find((option) => option.value === value)?.label ?? placeholder;

    useEffect(() => {
        if (!open) return;
        searchRef.current?.focus();

        const handlePointerDown = (event: PointerEvent) => {
            if (!rootRef.current?.contains(event.target as Node)) setOpen(false);
        };
        const handleKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape') setOpen(false);
        };

        document.addEventListener('pointerdown', handlePointerDown);
        document.addEventListener('keydown', handleKeyDown);
        return () => {
            document.removeEventListener('pointerdown', handlePointerDown);
            document.removeEventListener('keydown', handleKeyDown);
        };
    }, [open]);

    const choose = (option: SearchableOption) => {
        onChange(option.value);
        setQuery('');
        setOpen(false);
        setActiveIndex(-1);
    };

    const handleSearchKeyDown = (event: React.KeyboardEvent<HTMLInputElement>) => {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            setActiveIndex((index) => Math.min(index + 1, filteredOptions.length - 1));
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            setActiveIndex((index) => Math.max(index - 1, 0));
        } else if (event.key === 'Enter' && activeIndex >= 0 && filteredOptions[activeIndex]) {
            event.preventDefault();
            choose(filteredOptions[activeIndex]);
        }
    };

    return <div ref={rootRef} className="relative min-w-0">
        <button
            type="button"
            aria-label={ariaLabel}
            aria-haspopup="listbox"
            aria-expanded={open}
            onClick={() => {
                setOpen((current) => !current);
                setQuery('');
                setActiveIndex(-1);
            }}
            className={`flex h-10 w-full items-center justify-between gap-2 rounded-md border border-input bg-background px-3 text-left text-sm ring-offset-background hover:bg-accent/30 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 ${className}`}
        >
            <span className={`min-w-0 truncate ${value ? '' : 'text-muted-foreground'}`}>{selectedLabel}</span>
            <ChevronDown className="size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
        </button>

        {open && <div className="absolute left-0 top-[calc(100%+4px)] z-[60] w-full min-w-56 overflow-hidden rounded-md border border-border bg-popover text-popover-foreground shadow-md">
            <div className="flex items-center gap-2 border-b border-border px-3">
                <Search className="size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
                <input
                    ref={searchRef}
                    role="combobox"
                    aria-label={searchPlaceholder}
                    aria-autocomplete="list"
                    aria-expanded={open}
                    aria-controls={listboxId}
                    aria-activedescendant={activeIndex >= 0 ? `${listboxId}-${activeIndex}` : undefined}
                    value={query}
                    onChange={(event) => { setQuery(event.target.value); setActiveIndex(-1); }}
                    onKeyDown={handleSearchKeyDown}
                    placeholder={searchPlaceholder}
                    className="h-10 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                />
            </div>
            <div id={listboxId} role="listbox" aria-label={ariaLabel} className="max-h-60 overflow-y-auto p-1">
                {filteredOptions.length === 0 ? (
                    <div className="px-3 py-2 text-sm text-muted-foreground">Tidak ada hasil.</div>
                ) : filteredOptions.map((option, index) => (
                    <button
                        key={option.value || '__all__'}
                        id={`${listboxId}-${index}`}
                        type="button"
                        role="option"
                        aria-selected={value === option.value}
                        onMouseEnter={() => setActiveIndex(index)}
                        onClick={() => choose(option)}
                        className={`flex min-h-9 w-full items-center gap-2 rounded-sm px-2 text-left text-sm ${activeIndex === index ? 'bg-accent text-accent-foreground' : 'hover:bg-accent/60'}`}
                    >
                        <Check className={`size-4 shrink-0 ${value === option.value ? 'opacity-100' : 'opacity-0'}`} aria-hidden="true" />
                        <span className="min-w-0 truncate">{option.label}</span>
                    </button>
                ))}
            </div>
        </div>}
    </div>;
}
