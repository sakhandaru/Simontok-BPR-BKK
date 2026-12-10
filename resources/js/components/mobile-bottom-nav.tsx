import { Link, usePage } from '@inertiajs/react';
import {
    Archive,
    BarChart3,
    BriefcaseBusiness,
    Building2,
    ClipboardList,
    FileText,
    Files,
    KeyRound,
    LayoutGrid,
    ListTodo,
    Megaphone,
    ChevronRight,
    Menu,
    Plus,
    Scale,
    Settings2,
    UserCheck,
    UserRoundCog,
    Users,
} from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { useCurrentUrl } from '@/hooks/use-current-url';
import type { LucideIcon } from 'lucide-react';

type MobileMenuItem = {
    label: string;
    href: string;
    icon: LucideIcon;
};

export function MobileBottomNav() {
    const { auth } = usePage<{ auth: { user?: { notary_id?: number | null }; permissions?: string[] } }>().props;
    const { isCurrentOrParentUrl } = useCurrentUrl();
    const [menuOpen, setMenuOpen] = useState(false);

    const can = (permission: string) => auth.permissions?.includes(permission) ?? false;
    const isNotary = Boolean(auth.user?.notary_id);
    const canWorkQueue = ['orders.approve', 'documents.validate', 'covernotes.approve', 'payments.verify', 'payments.approve', 'handovers.manage', 'orders.manage'].some(can);

    const sections: { label: string; items: MobileMenuItem[] }[] = isNotary
        ? [
              {
                  label: 'Portal Notaris',
                  items: can('notary.portal')
                      ? [
                            { label: 'Portal Notaris', href: '/notary/orders', icon: UserCheck },
                            { label: 'Arsip Dokumen Saya', href: '/notary/document-archives', icon: Archive },
                        ]
                      : [],
              },
          ]
        : [
              {
                  label: 'Operasional',
                  items: [
                      ...(can('dashboard.view') ? [{ label: 'Dashboard', href: '/dashboard', icon: LayoutGrid }] : []),
                      ...(can('orders.view') ? [{ label: 'Order', href: '/orders', icon: FileText }] : []),
                      ...(canWorkQueue ? [{ label: 'Antrian Kerja', href: '/work-queue', icon: ListTodo }] : []),
                      ...(can('reports.view') ? [{ label: 'Laporan', href: '/reports', icon: BarChart3 }] : []),
                      ...(can('branches.monitor') ? [{ label: 'Monitoring Cabang', href: '/branch-monitoring', icon: Building2 }] : []),
                  ],
              },
              {
                  label: 'Referensi',
                  items: [
                      ...(can('branches.manage') ? [{ label: 'Kantor Cabang', href: '/branches', icon: Building2 }] : []),
                      ...(can('notaries.manage') ? [{ label: 'Notaris', href: '/notaries', icon: Scale }] : []),
                      ...(can('job_types.manage') ? [{ label: 'Jenis Pekerjaan', href: '/job-types', icon: BriefcaseBusiness }] : []),
                      ...(can('job_types.manage') ? [{ label: 'Master Dokumen', href: '/document-masters', icon: Files }] : []),
                  ],
              },
              {
                  label: 'Administrasi',
                  items: [
                      ...(can('documents.archive.view') ? [{ label: 'Arsip Dokumen', href: '/document-archives', icon: Archive }] : []),
                      ...(can('announcements.manage') ? [{ label: 'Siaran Operasional', href: '/announcements', icon: Megaphone }] : []),
                      ...(can('notary.portal') ? [{ label: 'Portal Notaris', href: '/notary/orders', icon: UserCheck }] : []),
                      ...(can('audit.view') ? [{ label: 'Audit Log', href: '/audit-logs', icon: ClipboardList }] : []),
                      ...(can('users.manage') ? [{ label: 'Pengguna', href: '/users', icon: Users }] : []),
                      ...(can('roles.manage') ? [{ label: 'Role', href: '/roles', icon: KeyRound }] : []),
                      ...(can('system.settings') ? [{ label: 'Pengaturan Sistem', href: '/system-settings', icon: Settings2 }] : []),
                  ],
              },
              {
                  label: 'Akun',
                  items: [{ label: 'Pengaturan Akun', href: '/settings/profile', icon: UserRoundCog }],
              },
          ];
    if (isNotary) {
        sections.push({
            label: 'Akun',
            items: [{ label: 'Pengaturan Akun', href: '/settings/profile', icon: UserRoundCog }],
        });
    }
    const menuItems = sections.flatMap((section) => section.items);
    const quickItems = isNotary
        ? can('notary.portal') ? [{ label: 'Portal Notaris', href: '/notary/orders', icon: LayoutGrid }] : []
        : [
              ...(can('dashboard.view') ? [{ label: 'Dashboard', href: '/dashboard', icon: LayoutGrid }] : []),
              ...(can('orders.view') ? [{ label: 'Order', href: '/orders', icon: FileText }] : []),
          ];

    return (
        <div className="fixed bottom-4 left-1/2 z-50 flex w-max max-w-[calc(100%-1rem)] -translate-x-1/2 items-center gap-2 lg:hidden">
            <nav className="flex h-16 w-max items-center rounded-full border border-zinc-300/80 bg-zinc-200/90 p-1 shadow-[0_8px_30px_rgb(0_0_0/0.12)] backdrop-blur-xl supports-[backdrop-filter]:bg-zinc-200/75 dark:border-zinc-700/70 dark:bg-zinc-900/70 dark:shadow-[0_8px_30px_rgb(0_0_0/0.35)] dark:supports-[backdrop-filter]:bg-zinc-900/55" aria-label="Navigasi utama">
                <div className="flex items-center gap-0.5 rounded-full p-0.5">
                    {quickItems.map((item) => (
                        <Link key={item.href} href={item.href} aria-current={isCurrentOrParentUrl(item.href) ? 'page' : undefined} className={`flex h-14 min-w-[4.25rem] flex-col items-center justify-center gap-0.5 rounded-full px-2 text-[10px] leading-3 transition-colors hover:bg-zinc-200/70 hover:text-foreground dark:hover:bg-zinc-700/70 ${isCurrentOrParentUrl(item.href) ? 'bg-zinc-200 text-foreground dark:bg-zinc-700' : 'text-muted-foreground'}`}>
                            <item.icon className="size-[18px]" aria-hidden="true" />
                            <span>{item.label}</span>
                        </Link>
                    ))}
                    <Dialog open={menuOpen} onOpenChange={setMenuOpen}>
                        <DialogTrigger asChild>
                            <Button variant="ghost" size="icon" className="flex h-14 min-w-[4.25rem] flex-col items-center justify-center gap-0.5 rounded-full px-2 text-[10px] leading-3 text-muted-foreground" aria-label="Buka semua menu" aria-expanded={menuOpen}>
                                <Menu className="size-[18px]" aria-hidden="true" />
                                <span>Lainnya</span>
                            </Button>
                        </DialogTrigger>
                        <DialogContent closeClassName="top-3 right-3 size-8 border-0 bg-transparent shadow-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 [&_svg]:size-4" className="fixed top-auto bottom-0 left-0 max-h-[min(68dvh,38rem)] w-full max-w-none translate-x-0 translate-y-0 gap-0 overflow-hidden rounded-t-2xl rounded-b-none border-x-0 border-b-0 p-0 shadow-xl duration-200 data-[state=open]:slide-in-from-bottom-8 data-[state=closed]:slide-out-to-bottom-8 sm:left-1/2 sm:bottom-5 sm:w-[min(42rem,calc(100%-2rem))] sm:-translate-x-1/2 sm:rounded-xl sm:border sm:data-[state=open]:slide-in-from-bottom-4 sm:data-[state=closed]:slide-out-to-bottom-4">
                            <DialogHeader className="shrink-0 border-b px-4 py-3 text-left">
                                <DialogTitle className="text-sm">Menu</DialogTitle>
                            </DialogHeader>
                            <div className="min-h-0 overflow-y-auto overscroll-contain px-4 pb-[max(1rem,env(safe-area-inset-bottom))] pt-1">
                                {menuItems.map((item) => {
                                    const active = isCurrentOrParentUrl(item.href);
                                    return (
                                        <Link
                                            key={item.href}
                                            href={item.href}
                                            onClick={() => setMenuOpen(false)}
                                            aria-current={active ? 'page' : undefined}
                                            className={`flex min-h-11 w-full items-center gap-3 border-b px-2 py-2 text-left text-sm transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring ${active ? 'font-medium text-foreground' : 'text-foreground hover:bg-muted/70'}`}
                                        >
                                            <item.icon className="size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
                                            <span>{item.label}</span>
                                            <ChevronRight className="ml-auto size-4 text-muted-foreground" aria-hidden="true" />
                                        </Link>
                                    );
                                })}
                            </div>
                        </DialogContent>
                    </Dialog>
                </div>
            </nav>
            {can('orders.create') && <Button asChild size="icon" className="sim-brand-blue-gradient size-14 shrink-0 rounded-full text-[var(--brand-yellow-middle)] shadow-sm hover:opacity-95" aria-label="Buat order"><Link href="/orders/create"><Plus className="size-6" strokeWidth={3} /></Link></Button>}
        </div>
    );
}
