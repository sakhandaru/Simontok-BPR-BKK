import { Link, usePage } from '@inertiajs/react';
import {
    Archive,
    ArrowLeft,
    ArrowRight,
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
    const visibleSections = sections.filter((section) => section.items.length > 0);
    const quickItems = isNotary
        ? can('notary.portal') ? [{ label: 'Portal Notaris', href: '/notary/orders', icon: LayoutGrid }] : []
        : [
              ...(can('dashboard.view') ? [{ label: 'Dashboard', href: '/dashboard', icon: LayoutGrid }] : []),
              ...(can('orders.view') ? [{ label: 'Order', href: '/orders', icon: FileText }] : []),
          ];

    return (
        <div className="fixed bottom-4 left-1/2 z-50 flex w-max max-w-[calc(100%-1rem)] -translate-x-1/2 items-center gap-2 lg:hidden">
            <nav className="flex h-14 w-max items-center rounded-full border border-zinc-300/80 bg-zinc-200/90 p-1.5 shadow-[0_8px_30px_rgb(0_0_0/0.12)] backdrop-blur-xl supports-[backdrop-filter]:bg-zinc-200/75 dark:border-zinc-700/70 dark:bg-zinc-900/70 dark:shadow-[0_8px_30px_rgb(0_0_0/0.35)] dark:supports-[backdrop-filter]:bg-zinc-900/55" aria-label="Navigasi mobile">
                <div className="flex items-center gap-0.5 rounded-full p-0.5">
                    <Button variant="ghost" size="icon" className="size-11 rounded-full text-muted-foreground" onClick={() => window.history.back()} disabled={!canGoBack} aria-label="Halaman sebelumnya"><ArrowLeft className="size-4" /></Button>
                    <Button variant="ghost" size="icon" className="size-11 rounded-full text-muted-foreground" onClick={() => window.history.forward()} aria-label="Halaman berikutnya"><ArrowRight className="size-4" /></Button>
                    {quickItems.map((item) => (
                        <Link key={item.href} href={item.href} aria-label={item.label} className="flex size-11 items-center justify-center rounded-full text-muted-foreground transition-colors hover:bg-zinc-200/70 hover:text-foreground dark:hover:bg-zinc-700/70">
                            <item.icon className="size-5" />
                        </Link>
                    ))}
                    <Dialog open={menuOpen} onOpenChange={setMenuOpen}>
                        <DialogTrigger asChild>
                            <Button variant="ghost" size="icon" className="size-11 justify-center rounded-full text-muted-foreground" aria-label="Buka menu" aria-expanded={menuOpen}>
                                <Menu className="size-5" />
                            </Button>
                        </DialogTrigger>
                        <DialogContent className="fixed top-auto bottom-0 left-0 max-h-[min(68dvh,38rem)] w-full max-w-none translate-x-0 translate-y-0 gap-0 overflow-hidden rounded-t-2xl rounded-b-none border-x-0 border-b-0 p-0 shadow-xl duration-200 data-[state=open]:slide-in-from-bottom-8 data-[state=closed]:slide-out-to-bottom-8 sm:left-1/2 sm:bottom-5 sm:w-[min(42rem,calc(100%-2rem))] sm:-translate-x-1/2 sm:rounded-xl sm:border sm:data-[state=open]:slide-in-from-bottom-4 sm:data-[state=closed]:slide-out-to-bottom-4">
                            <DialogHeader className="shrink-0 border-b px-4 py-3 text-left">
                                <DialogTitle className="text-sm">Menu</DialogTitle>
                            </DialogHeader>
                            <div className="overflow-y-auto overscroll-contain px-4 pb-[max(1rem,env(safe-area-inset-bottom))] pt-3">
                                {visibleSections.map((section) => (
                                    <section key={section.label} className="mb-3 last:mb-0">
                                        <h2 className="mb-1.5 text-[11px] font-medium text-muted-foreground">{section.label}</h2>
                                        <div className="grid grid-cols-3 gap-1.5 sm:grid-cols-4">
                                            {section.items.map((item) => {
                                                const active = isCurrentOrParentUrl(item.href);
                                                return (
                                                    <Link
                                                        key={item.href}
                                                        href={item.href}
                                                        onClick={() => setMenuOpen(false)}
                                                        aria-current={active ? 'page' : undefined}
                                                        className={`flex min-h-14 flex-col items-center justify-center gap-1 rounded-md border px-1.5 py-2 text-center text-xs leading-tight transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring ${active ? 'border-foreground/20 bg-muted font-medium text-foreground' : 'border-transparent text-foreground hover:border-border hover:bg-muted/70'}`}
                                                    >
                                                        <item.icon className="size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
                                                        <span>{item.label}</span>
                                                    </Link>
                                                );
                                            })}
                                        </div>
                                    </section>
                                ))}
                            </div>
                        </DialogContent>
                    </Dialog>
                </div>
            </nav>
            {can('orders.create') && <Button asChild size="icon" className="sim-brand-blue-gradient size-14 shrink-0 rounded-full text-[var(--brand-yellow-middle)] shadow-sm hover:opacity-95" aria-label="Buat order"><Link href="/orders/create"><Plus className="size-6" strokeWidth={3} /></Link></Button>}
        </div>
    );
}
