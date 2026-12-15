import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';

type SimSelectOption = { value: string; label: string };

export function SimSelect({ value, onChange, options, placeholder = 'Pilih...', disabled = false, ariaLabel, className }: { value: string; onChange: (value: string) => void; options: SimSelectOption[]; placeholder?: string; disabled?: boolean; ariaLabel?: string; className?: string }) {
    return <Select value={value || undefined} onValueChange={(next) => onChange(next === '__empty__' ? '' : next)}>
        <SelectTrigger disabled={disabled} aria-label={ariaLabel} className={`min-w-0 w-full overflow-hidden bg-background !pr-5 ${className ?? ''}`}>
            <SelectValue className="min-w-0 truncate" placeholder={placeholder} />
        </SelectTrigger>
        <SelectContent>
            <SelectItem value="__empty__">{placeholder}</SelectItem>
            {options.map((option) => <SelectItem key={option.value} value={option.value}>{option.label}</SelectItem>)}
        </SelectContent>
    </Select>;
}
