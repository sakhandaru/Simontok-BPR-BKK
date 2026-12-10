import { Link, usePage } from '@inertiajs/react';
import {
    Archive,
    ArrowLeft,
    ArrowRight,
    BarChart3,
    BriefcaseBusiness,
    Building2,
    ChevronRight,
    ClipboardList,
    FileText,
    Files,
    KeyRound,
    LayoutGrid,
    ListTodo,
    Megaphone,
    Menu,
    Plus,
    Scale,
    Settings2,
    UserCheck,
    UserRoundCog,
    Users,
} from 'lucide-react';
import { useRef, useState, type PointerEvent as ReactPointerEvent } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { useCanGoBack } from '@/hooks/use-can-go-back';
import { useCurrentUrl } from '@/hooks/use-current-url';
import type { LucideIcon } from 'lucide-react';

type MobileMenuItem = {
    label: string;
    href: string;
    icon: LucideIcon;
};

export function MobileBottomNav() {
    const { auth } = usePage<{ auth: { user?: { notary_id?: number | null }; permissions?: string[] } }>().props;
    const canGoBack = useCanGoBack();
    const { isCurrentOrParentUrl } = useCurrentUrl();
    const [menuOpen, setMenuOpen] = useState(false);
    const sheetRef = useRef<HTMLDivElement>(null);
    const dragStartY = useRef<number | null>(null);

    const can = (permission: string) => auth.permissions?.includes(permission) ?? false;
    const isNotary = Boolean(auth.user?.notary_id);
    const canWorkQueue = ['orders.approve', 'documents.validate', 'covernotes.approve', 'payments.verify', 'payments.approve', 'handovers.manage', 'orders.manage'].some(can);

    const allItems: MobileMenuItem[] = isNotary
        ? [
              ...(can('notary.portal') ? [
                  { label: 'Portal Notaris', href: '/notary/orders', icon: UserCheck },
                  { label: 'Arsip Dokumen Saya', href: '/notary/document-archives', icon: Archive },
              ] : []),
              { label: 'Pengaturan Akun', href: '/settings/profile', icon: UserRoundCog },
          ]
        : [
              ...(can('dashboard.view') ? [{ label: 'Dashboard', href: '/dashboard', icon: LayoutGrid }] : []),
              ...(can('orders.view') ? [{ label: 'Order', href: '/orders', icon: FileText }] : []),
              ...(canWorkQueue ? [{ label: 'Antrian Kerja', href: '/work-queue', icon: ListTodo }] : []),
              ...(can('reports.view') ? [{ label: 'Laporan', href: '/reports', icon: BarChart3 }] : []),
              ...(can('branches.monitor') ? [{ label: 'Monitoring Cabang', href: '/branch-monitoring', icon: Building2 }] : []),
              ...(can('branches.manage') ? [{ label: 'Kantor Cabang', href: '/branches', icon: Building2 }] : []),
              ...(can('notaries.manage') ? [{ label: 'Notaris', href: '/notaries', icon: Scale }] : []),
              ...(can('job_types.manage') ? [
                  { label: 'Jenis Pekerjaan', href: '/job-types', icon: BriefcaseBusiness },
                  { label: 'Master Dokumen', href: '/document-masters', icon: Files },
              ] : []),
              ...(can('documents.archive.view') ? [{ label: 'Arsip Dokumen', href: '/document-archives', icon: Archive }] : []),
              ...(can('announcements.manage') ? [{ label: 'Siaran Operasional', href: '/announcements', icon: Megaphone }] : []),
              ...(can('notary.portal') ? [{ label: 'Portal Notaris', href: '/notary/orders', icon: UserCheck }] : []),
              ...(can('audit.view') ? [{ label: 'Audit Log', href: '/audit-logs', icon: ClipboardList }] : []),
              ...(can('users.manage') ? [{ label: 'Pengguna', href: '/users', icon: Users }] : []),
              ...(can('roles.manage') ? [{ label: 'Role', href: '/roles', icon: KeyRound }] : []),
              ...(can('system.settings') ? [{ label: 'Pengaturan Sistem', href: '/system-settings', icon: Settings2 }] : []),
              { label: 'Pengaturan Akun', href: '/settings/profile', icon: UserRoundCog },
          ];

    const quickItems = isNotary
        ? allItems.filter((item) => item.href === '/notary/orders')
        : allItems.filter((item) => ['/dashboard', '/orders', '/work-queue'].includes(item.href));
    const compactQueueItem = quickItems.find((item) => item.href === '/work-queue');
    const menuItems = allItems.filter((item) => !quickItems.some((quickItem) => quickItem.href === item.href));

    const handleDragStart = (event: ReactPointerEvent<HTMLDivElement>) => {
        if (event.button !== 0) return;
        event.currentTarget.setPointerCapture(event.pointerId);
        dragStartY.current = event.clientY;
        sheetRef.current?.style.setProperty('transition', 'none');
    };

    const handleDragMove = (event: ReactPointerEvent<HTMLDivElement>) => {
        if (dragStartY.current === null || !sheetRef.current) return;
        const offset = Math.max(0, event.clientY - dragStartY.current);
        sheetRef.current.style.setProperty('translate', `0 ${offset}px`);
    };

    const finishDrag = (event: ReactPointerEvent<HTMLDivElement>, allowDismiss: boolean) => {
        if (dragStartY.current === null) return;
        const offset = Math.max(0, event.clientY - dragStartY.current);
        dragStartY.current = null;

        const sheet = sheetRef.current;
        if (!sheet) return;

        if (allowDismiss && offset > 96) {
            sheet.style.removeProperty('transition');
            setMenuOpen(false);
            return;
        }

        const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        sheet.style.setProperty('transition', reduceMotion ? 'none' : 'translate 180ms ease-out');
        sheet.style.setProperty('translate', '0 0');
        window.setTimeout(() => {
            sheet.style.removeProperty('translate');
            sheet.style.removeProperty('transition');
        }, reduceMotion ? 0 : 200);
    };

    const renderMenuItem = (item: MobileMenuItem, className = '') => {
        const active = isCurrentOrParentUrl(item.href);

        return (
            <Link
                key={item.href}
                href={item.href}
                onClick={() => setMenuOpen(false)}
                aria-current={active ? 'page' : undefined}
                className={`flex min-h-12 w-full items-center gap-3 border-b border-border/70 px-2 py-2.5 text-left text-sm transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring ${active ? 'bg-muted/60 font-medium text-foreground' : 'text-foreground hover:bg-muted/50'} ${className}`}
            >
                <item.icon className="size-[18px] shrink-0 text-muted-foreground" aria-hidden="true" />
                <span className="min-w-0 flex-1">{item.label}</span>
                <ChevronRight className="size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
            </Link>
        );
    };

    return (
        <div className="fixed bottom-[calc(env(safe-area-inset-bottom)+0.5rem)] left-1/2 z-50 flex w-max max-w-[calc(100%-0.75rem)] -translate-x-1/2 items-center gap-1 lg:hidden">
            <nav className="flex h-14 min-w-0 items-center rounded-full border border-zinc-300/80 bg-zinc-200/90 p-1 shadow-[0_8px_30px_rgb(0_0_0/0.12)] backdrop-blur-xl supports-[backdrop-filter]:bg-zinc-200/75 dark:border-zinc-700/70 dark:bg-zinc-900/70 dark:shadow-[0_8px_30px_rgb(0_0_0/0.35)] dark:supports-[backdrop-filter]:bg-zinc-900/55" aria-label="Navigasi utama">
                <div className="flex shrink-0 items-center gap-0.5 border-r border-zinc-400/40 pr-0.5 dark:border-zinc-600/50" role="group" aria-label="Riwayat halaman">
                    <Button variant="ghost" size="icon" className="size-11 rounded-full text-muted-foreground" onClick={() => window.history.back()} disabled={!canGoBack} aria-label="Halaman sebelumnya"><ArrowLeft className="size-4" aria-hidden="true" /></Button>
                    <Button variant="ghost" size="icon" className="size-11 rounded-full text-muted-foreground" onClick={() => window.history.forward()} aria-label="Halaman berikutnya"><ArrowRight className="size-4" aria-hidden="true" /></Button>
                </div>
                <div className="flex min-w-0 items-center">
                    {quickItems.map((item) => {
                        const active = isCurrentOrParentUrl(item.href);
                        const isCompactQueue = item.href === '/work-queue';

                        return (
                            <Link
                                key={item.href}
                                href={item.href}
                                aria-current={active ? 'page' : undefined}
                                aria-label={item.label}
                                className={`flex h-11 w-[3.375rem] shrink-0 flex-col items-center justify-center gap-0.5 rounded-full text-[10px] leading-3 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring ${active ? 'bg-zinc-300/80 font-medium text-foreground dark:bg-zinc-700/80' : 'text-muted-foreground hover:bg-zinc-300/50 hover:text-foreground dark:hover:bg-zinc-700/60'} ${isCompactQueue ? 'max-[370px]:hidden' : ''}`}
                            >
                                <item.icon className="size-4" aria-hidden="true" />
                                <span className="max-w-full truncate px-0.5">{item.label}</span>
                            </Link>
                        );
                    })}
                    <Dialog open={menuOpen} onOpenChange={setMenuOpen}>
                        <DialogTrigger asChild>
                            <Button variant="ghost" size="icon" className="flex h-11 w-12 shrink-0 flex-col items-center justify-center gap-0.5 rounded-full p-0 text-[10px] leading-3 text-muted-foreground" aria-label="Buka menu navigasi" aria-expanded={menuOpen}>
                                <Menu className="size-4" aria-hidden="true" />
                                <span>Lainnya</span>
                            </Button>
                        </DialogTrigger>
                        <DialogContent
                            ref={sheetRef}
                            closeLabel="Tutup menu"
                            closeClassName="top-2 right-2 size-11 border-0 bg-transparent shadow-none opacity-100 [&_svg]:size-4"
                            className="fixed top-auto bottom-0 left-0 flex max-h-[min(72dvh,42rem)] w-full max-w-none translate-x-0 translate-y-0 flex-col gap-0 overflow-hidden rounded-t-2xl rounded-b-none border-x-0 border-b-0 p-0 shadow-xl duration-200 data-[state=open]:slide-in-from-bottom-8 data-[state=closed]:slide-out-to-bottom-8"
                        >
                            <div
                                className="flex h-7 shrink-0 touch-none cursor-grab items-center justify-center active:cursor-grabbing"
                                onPointerDown={handleDragStart}
                                onPointerMove={handleDragMove}
                                onPointerUp={(event) => finishDrag(event, true)}
                                onPointerCancel={(event) => finishDrag(event, false)}
                                aria-hidden="true"
                            >
                                <span className="h-1 w-9 rounded-full bg-muted-foreground/35" />
                            </div>
                            <DialogHeader className="shrink-0 border-b px-4 pb-3 pt-0 text-left">
                                <DialogTitle className="text-base">Menu</DialogTitle>
                            </DialogHeader>
                            <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain px-4 pb-[max(1rem,env(safe-area-inset-bottom))] pt-1">
                                {menuItems.map((item) => renderMenuItem(item))}
                                {compactQueueItem && renderMenuItem(compactQueueItem, 'hidden max-[370px]:flex')}
                            </div>
                        </DialogContent>
                    </Dialog>
                </div>
            </nav>
            {can('orders.create') && <Button asChild size="icon" className="sim-brand-blue-gradient size-11 shrink-0 rounded-full text-[var(--brand-yellow-middle)] shadow-sm hover:opacity-95" aria-label="Buat order" title="Buat order"><Link href="/orders/create"><Plus className="size-5" strokeWidth={3} aria-hidden="true" /></Link></Button>}
        </div>
    );
}
