import { router, usePage } from '@inertiajs/react';
import { Bell, ChevronRight } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';

type NotificationItem = { id: number; title: string; message: string; link_url?: string | null; priority?: string; created_at?: string | null };

export function NotificationMenu({ mobile = false }: { mobile?: boolean }) {
    const { notifications } = usePage<{ notifications?: { count?: number; items?: NotificationItem[] } }>().props;
    const items = notifications?.items ?? [];
    const count = notifications?.count ?? items.length;
    const openNotification = (item: NotificationItem) => {
        router.post(`/notifications/${item.id}/open`, {}, {
            preserveState: true,
            preserveScroll: true,
            onSuccess: () => {
                if (item.link_url) router.visit(item.link_url);
            },
        });
    };

    return <DropdownMenu>
        <DropdownMenuTrigger asChild>
            <Button variant="ghost" size="icon" className={`relative ${mobile ? 'size-11 rounded-full text-muted-foreground' : 'size-9'}`} title="Notifikasi" aria-label={`Notifikasi${count > 0 ? `, ${count} belum dibaca` : ''}`}>
                <Bell className={mobile ? 'size-5' : 'size-4'} />
                {count > 0 && <span className="pointer-events-none absolute right-0.5 top-0.5 z-10 flex h-3.5 min-w-3.5 items-center justify-center rounded-full border-2 border-background bg-destructive px-0 text-[8px] font-semibold leading-none text-white">{count > 99 ? '99+' : count}</span>}
            </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" side={mobile ? 'top' : 'bottom'} className="w-[min(24rem,calc(100vw-2rem))] p-0">
            <div className="border-b px-4 py-3"><div className="font-medium">Notifikasi</div><div className="mt-0.5 text-xs text-muted-foreground">Aktivitas terbaru yang perlu Anda ketahui.</div></div>
            <div className="max-h-[min(28rem,calc(100vh-8rem))] overflow-y-auto">
                {items.length === 0 ? <div className="px-4 py-8 text-center text-sm text-muted-foreground">Belum ada notifikasi terbaru.</div> : items.map((item) => <button type="button" key={item.id} onClick={() => openNotification(item)} className="flex w-full gap-3 border-b px-4 py-3 text-left transition-colors last:border-b-0 hover:bg-muted/50"><span className={`mt-1.5 size-2 shrink-0 rounded-full ${item.priority === 'critical' ? 'bg-destructive' : item.priority === 'important' ? 'bg-amber-500' : 'bg-primary'}`} /><span className="min-w-0 flex-1"><span className="block text-sm font-medium">{item.title}</span><span className="mt-0.5 block text-xs leading-5 text-muted-foreground">{item.message}</span><span className="mt-1 block text-[11px] text-muted-foreground">{item.created_at ?? 'Baru'}</span></span><ChevronRight className="mt-1 size-4 shrink-0 text-muted-foreground" /></button>)}
            </div>
        </DropdownMenuContent>
    </DropdownMenu>;
}
