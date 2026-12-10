import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { AlertTriangle, ArrowRight, ClipboardList, FileText, Plus, ReceiptText, Save, TimerReset } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { SimEmptyState } from '@/components/sim-empty-state';
import { SimPageHeader } from '@/components/sim-page-header';
import { SimStatusBadge, toneForStatus } from '@/components/sim-status-badge';
import { SimFilterBar } from '@/components/sim-filter-bar';
import { journeyCurrentLabel, SimJourneyNodes } from '@/components/sim-journey-nodes';
import { SimSelect } from '@/components/sim-select';
import type { OrderListItem, Paginated } from '@/types';
import { SimTableSortHeader } from '@/components/sim-table';
import { SimTable } from '@/components/sim-table';
import { useSimTableSort } from '@/components/sim-table';
import { SimPagination } from '@/components/sim-pagination';

type StatusOption = { value: string; label: string };
type OrderItem = OrderListItem & {
    risk_flag: boolean;
    sla_due_at: string | null;
    sla_state: 'overdue' | 'due_soon' | 'on_track' | 'none';
    payment_status: string;
    collaterals_count: number;
    documents_count: number;
    handovers_count: number;
};

export default function OrdersIndex({
    orders,
    filters,
    statuses,
    stages,
    orderSummary,
}: {
    orders: Paginated<OrderItem>;
    filters: {
        search: string;
        status: string;
        risk: string;
        sla: string;
        payment: string;
        active: string;
        stage: string;
        age: string;
        covernote: string;
        handover: string;
        doc: string;
    };
    statuses: StatusOption[];
    stages: StatusOption[];
    orderSummary: { total: number; active: number; risk: number; invoice_queue: number };
}) {
    const { auth } = usePage<{ auth: { permissions?: string[] } }>().props;
    const canCreate = auth.permissions?.includes('orders.create') ?? false;
    const canViewAudit = auth.permissions?.includes('audit.view') ?? false;
    const { data, setData } = useForm(filters);
    const { sortedRows: sortedOrders, sort, setSort, toggleSort } = useSimTableSort(orders.data, 'created_at', 'desc');
    const submit = () => {
        router.get('/orders', data, { preserveState: true, replace: true });
    };

    const go = (params: Record<string, string>, reset = false) => {
        if (reset) {
            router.get('/orders', {}, { preserveState: false, replace: true });
            return;
        }

        const nextData = { ...data, ...params };
        setData(nextData);
        router.get('/orders', nextData, { preserveState: true, replace: true });
    };

    const chipLabels: Array<[keyof typeof filters, (value: string) => string]> = [
        ['status', (value) => `Status: ${statuses.find((item) => item.value === value)?.label ?? value}`],
        ['stage', (value) => `Tahap: ${stages.find((item) => item.value === value)?.label ?? value}`],
        ['age', (value) => `Umur: ${value === 'gt-30' ? '>30 hari' : `${value} hari`}`],
        ['sla', (value) => (value === 'overdue' ? 'SLA terlampaui' : 'SLA H-7')],
        ['payment', (value) => `Pembayaran: ${{ none: 'belum invoice', requested: 'diajukan', verified: 'diverifikasi', approved: 'disetujui', paid: 'dibayar' }[value] ?? value}`],
        ['covernote', (value) => `Covernote: ${{ expired: 'kedaluwarsa', due7: '0-7 hari', due14: '8-14 hari', due30: '15-30 hari' }[value] ?? value}`],
        ['doc', (value) => `Dokumen: ${{ menunggu_verifikasi: 'menunggu verifikasi', perlu_perbaikan: 'perlu perbaikan', dokumen_valid: 'dokumen valid', draft_diunggah: 'draft diunggah', final_diunggah: 'final diunggah', final_divalidasi: 'final divalidasi' }[value] ?? value}`],
        ['risk', () => 'Prioritas: risiko aktif'],
        ['active', () => 'Order aktif'],
        ['handover', () => 'Handover tertunda'],
    ];
    const activeChips = chipLabels
        .filter(([key]) => Boolean(filters[key]))
        .map(([key, labelFor]) => ({
            key,
            label: labelFor(filters[key]),
            onRemove: () => go({ [key]: '' }),
        }));

    return (
        <>
            <Head title="Order" />
            <div className="sim-workspace">
                <SimPageHeader
                    title="Order"
                    description="Daftar pekerjaan notaris dengan posisi, risiko, SLA, dan pembayaran."
                    actions={canCreate ? <Button asChild><Link href="/orders/create"><Plus className="size-4" />Buat order</Link></Button> : undefined}
                />

                <section className="grid grid-cols-4 divide-x rounded-md border bg-card md:hidden" aria-label="Ringkasan order">
                    <SummaryCompact label="Total" value={orderSummary.total} onClick={() => go({}, true)} />
                    <SummaryCompact label="Aktif" value={orderSummary.active} onClick={() => go({ active: '1' })} />
                    <SummaryCompact label="Risiko" value={orderSummary.risk} onClick={() => go({ risk: '1' })} />
                    <SummaryCompact label="Invoice" value={orderSummary.invoice_queue} onClick={() => go({ payment: 'requested' })} />
                </section>

                <section className="hidden grid-cols-2 gap-2 sm:gap-3 md:grid xl:grid-cols-4">
                    <Summary label="Total order" value={orderSummary.total} note="Seluruh order yang tercatat" icon={FileText} onClick={() => go({}, true)} tone="info" />
                    <Summary label="Aktif" value={orderSummary.active} note="Masih dalam proses pengerjaan" icon={TimerReset} onClick={() => go({ active: '1' })} tone="success" />
                    <Summary label="Risiko" value={orderSummary.risk} note="Perlu perhatian atau tindak lanjut" icon={AlertTriangle} onClick={() => go({ risk: '1' })} tone="danger" />
                    <Summary label="Antrian invoice" value={orderSummary.invoice_queue} note="Menunggu pemeriksaan pembayaran" icon={ReceiptText} onClick={() => go({ payment: 'requested' })} tone="warning" />
                </section>

                <SimFilterBar search={data.search} searchPlaceholder="Cari no order, nasabah, atau rekening" onSearchChange={(value) => setData('search', value)} onApply={submit} onReset={() => go({}, true)} activeFilterCount={[data.status, data.risk, data.sla, data.payment, data.active, data.stage, data.age, data.covernote, data.handover, data.doc].filter(Boolean).length} quickFilters={[
                    { label: 'Order aktif', active: data.active === '1', onSelect: () => go({ active: '1' }) },
                    { label: 'Handover tertunda', active: data.handover === 'pending', onSelect: () => go({ handover: 'pending' }) },
                    { label: 'Risiko aktif', active: data.risk === '1', onSelect: () => go({ risk: '1' }) },
                    { label: 'Menunggu notaris', active: data.status === 'menunggu_verifikasi_notaris', onSelect: () => go({ status: 'menunggu_verifikasi_notaris' }) },
                    { label: 'Validasi BPR', active: data.status === 'menunggu_validasi_bpr', onSelect: () => go({ status: 'menunggu_validasi_bpr' }) },
                    { label: 'Siap approval', active: data.payment === 'verified', onSelect: () => go({ payment: 'verified' }) },
                ]} activeChips={activeChips}>
                    <div className="grid gap-2"><label className="text-sm font-medium">Status order</label><SimSelect ariaLabel="Status order" value={data.status} onChange={(value) => setData('status', value)} options={statuses.map((status) => ({ value: status.value, label: status.label }))} placeholder="Semua status" /></div>
                    <div className="grid gap-2"><label className="text-sm font-medium">Tahap</label><SimSelect ariaLabel="Tahap" value={data.stage} onChange={(value) => setData('stage', value)} options={stages} placeholder="Semua tahap" /></div>
                    <div className="grid gap-2"><label className="text-sm font-medium">Umur order</label><SimSelect ariaLabel="Umur order" value={data.age} onChange={(value) => setData('age', value)} options={[{ value: '0-7', label: '0-7 hari' }, { value: '8-14', label: '8-14 hari' }, { value: '15-30', label: '15-30 hari' }, { value: 'gt-30', label: 'Lebih dari 30 hari' }]} placeholder="Semua umur" /></div>
                    <div className="grid gap-2"><label className="text-sm font-medium">SLA</label><SimSelect ariaLabel="SLA" value={data.sla} onChange={(value) => setData('sla', value)} options={[{ value: 'due_soon', label: 'SLA H-7' }, { value: 'overdue', label: 'SLA terlampaui' }]} placeholder="Semua SLA" /></div>
                    <div className="grid gap-2"><label className="text-sm font-medium">Pembayaran</label><SimSelect ariaLabel="Pembayaran" value={data.payment} onChange={(value) => setData('payment', value)} options={[{ value: 'none', label: 'Belum invoice' }, { value: 'requested', label: 'Diajukan' }, { value: 'verified', label: 'Diverifikasi' }, { value: 'approved', label: 'Disetujui' }, { value: 'paid', label: 'Dibayar' }]} placeholder="Semua pembayaran" /></div>
                    <div className="grid gap-2"><label className="text-sm font-medium">Covernote</label><SimSelect ariaLabel="Covernote" value={data.covernote} onChange={(value) => setData('covernote', value)} options={[{ value: 'expired', label: 'Kedaluwarsa' }, { value: 'due7', label: 'Jatuh tempo 0-7 hari' }, { value: 'due14', label: 'Jatuh tempo 8-14 hari' }, { value: 'due30', label: 'Jatuh tempo 15-30 hari' }]} placeholder="Semua covernote" /></div>
                    <div className="grid gap-2"><label className="text-sm font-medium">Dokumen agunan</label><SimSelect ariaLabel="Dokumen agunan" value={data.doc} onChange={(value) => setData('doc', value)} options={[
                        { value: 'menunggu_verifikasi', label: 'Menunggu verifikasi' },
                        { value: 'perlu_perbaikan', label: 'Perlu perbaikan' },
                        { value: 'dokumen_valid', label: 'Dokumen valid' },
                        { value: 'draft_diunggah', label: 'Draft diunggah' },
                        { value: 'final_diunggah', label: 'Final diunggah' },
                        { value: 'final_divalidasi', label: 'Final divalidasi' },
                    ]} placeholder="Semua dokumen" /></div>
                    <div className="grid gap-2"><label className="text-sm font-medium">Prioritas</label><SimSelect ariaLabel="Prioritas" value={data.risk} onChange={(value) => setData('risk', value)} options={[{ value: '1', label: 'Risiko aktif' }]} placeholder="Semua order" /></div>
                </SimFilterBar>

                <section className="sim-panel border-0 bg-transparent p-0 shadow-none md:border md:bg-card md:p-0 md:shadow-none">
                    <div className="md:block">
                    <SimTable raw className="hidden md:block">
                        <table className="sim-table min-w-[1240px]">
                            <thead className="bg-muted/30 text-left text-xs text-muted-foreground">
                                <tr>
                                    <SimTableSortHeader active={sort.key === 'order_no'} direction={sort.direction} onClick={() => toggleSort('order_no')}>Order</SimTableSortHeader>
                                    <SimTableSortHeader active={sort.key === 'customer_name'} direction={sort.direction} onClick={() => toggleSort('customer_name')}>Nasabah</SimTableSortHeader>
                                    <SimTableSortHeader active={sort.key === 'branch'} direction={sort.direction} onClick={() => toggleSort('branch')}>Cabang / Notaris</SimTableSortHeader>
                                    <SimTableSortHeader active={sort.key === 'status'} direction={sort.direction} onClick={() => toggleSort('status')}>Posisi / status</SimTableSortHeader>
                                    <th className="px-4 py-3 font-medium">SLA</th>
                                    <SimTableSortHeader active={sort.key === 'documents_count'} direction={sort.direction} onClick={() => toggleSort('documents_count')}>Dokumen</SimTableSortHeader>
                                    <SimTableSortHeader active={sort.key === 'payment_status'} direction={sort.direction} onClick={() => toggleSort('payment_status')}>Pembayaran</SimTableSortHeader>
                                    <SimTableSortHeader active={sort.key === 'created_at'} direction={sort.direction} onClick={() => toggleSort('created_at')}>Tanggal</SimTableSortHeader>
                                    <th className="px-4 py-3 text-right font-medium">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                {orders.data.length === 0 ? (
                                    <tr><td colSpan={9}><SimEmptyState title="Tidak ada order sesuai filter" description="Coba ubah kata kunci atau hapus sebagian filter." action={<Button type="button" size="sm" variant="outline" onClick={() => go({}, true)}>Hapus semua filter</Button>} /></td></tr>
                                ) : sortedOrders.map((order) => (
                                    <tr key={order.id} className={`border-t border-l-2 align-top ${order.risk_flag ? 'border-l-red-500/80' : toneBorder(order.status)}`}>
                                        <td className="px-4 py-3">
                                            <Link href={`/orders/${order.id}`} className="font-medium underline-offset-4 hover:underline">{order.order_no}</Link>
                                            {order.risk_flag && <div className="mt-2"><SimStatusBadge label="Risiko" tone="danger" /></div>}
                                        </td>
                                        <td className="px-4 py-3">
                                            <div className="font-medium">{order.customer_name}</div>
                                            <div className="text-muted-foreground">{order.no_rekening}</div>
                                        </td>
                                        <td className="px-4 py-3">
                                            <div>{order.branch ?? '-'}</div>
                                            <div className="text-muted-foreground">{order.notary ?? '-'}</div>
                                        </td>
                                        <td className="px-4 py-3">
                                            <div className="inline-block rounded-md px-2 py-1"><SimJourneyNodes status={order.status} /></div>
                                        </td>
                                        <td className="px-4 py-3"><SlaInfo dueAt={order.sla_due_at} state={order.sla_state} /></td>
                                        <td className="px-4 py-3">
                                            <div>{order.documents_count} file / {order.collaterals_count} agunan</div>
                                            <div className="mt-1 text-muted-foreground">{order.handovers_count} handover fisik</div>
                                        </td>
                                        <td className="px-4 py-3"><SimStatusBadge label={order.payment_status} tone={toneForStatus(order.payment_status)} /></td>
                                        <td className="px-4 py-3">{order.created_at}</td>
                                        <td className="px-4 py-3 text-right">
                                            <div className="inline-flex items-center gap-1">
                                                {canViewAudit && <Button variant="ghost" size="sm" asChild><Link href={`/audit-logs?entity_type=Order&entity_id=${order.id}`} aria-label={`Audit order ${order.order_no}`} title="Lihat audit order"><ClipboardList className="size-4" /></Link></Button>}
                                                <Button variant="ghost" size="sm" asChild><Link href={`/orders/${order.id}`}>Buka <ArrowRight className="size-4" /></Link></Button>
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </SimTable>
                    </div>
                    <div className="space-y-3 md:hidden">
                        <label className="flex min-h-11 items-center gap-2 rounded-md border bg-card px-3 text-sm">
                            <span className="shrink-0 text-muted-foreground">Urutkan</span>
                            <select
                                aria-label="Urutkan daftar order"
                                className="min-w-0 flex-1 bg-transparent text-right outline-none"
                                value={`${String(sort.key)}:${sort.direction}`}
                                onChange={(event) => {
                                    const [key, direction] = event.target.value.split(':') as [keyof OrderItem, 'asc' | 'desc'];
                                    setSort({ key, direction });
                                }}
                            >
                                <option value="created_at:desc">Tanggal terbaru</option>
                                <option value="created_at:asc">Tanggal terlama</option>
                                <option value="order_no:asc">Nomor order A–Z</option>
                                <option value="customer_name:asc">Nasabah A–Z</option>
                            </select>
                        </label>
                        {orders.data.length === 0 ? (
                            <SimEmptyState title="Tidak ada order sesuai filter" description="Coba ubah kata kunci atau hapus sebagian filter." action={<Button type="button" size="sm" variant="outline" onClick={() => go({}, true)}>Hapus semua filter</Button>} />
                        ) : sortedOrders.map((order) => (
                            <article key={order.id} className={`space-y-3 rounded-md border border-l-2 bg-card p-3 ${order.risk_flag ? 'border-red-500/50 border-l-red-500/80' : `border-border ${toneBorder(order.status)}`}`}>
                                <div className="flex items-start justify-between gap-3">
                                    <div className="min-w-0">
                                        <Link href={`/orders/${order.id}`} className="font-medium underline-offset-4 hover:underline">{order.order_no}</Link>
                                        <div className="mt-0.5 truncate text-sm text-muted-foreground">{order.customer_name}</div>
                                        <div className="text-xs text-muted-foreground">{order.no_rekening}</div>
                                    </div>
                                    {order.risk_flag && <SimStatusBadge label="Risiko" tone="danger" />}
                                </div>
                                <div className="grid grid-cols-2 gap-3 border-y py-2.5">
                                    <div className="min-w-0">
                                        <div className="text-[11px] text-muted-foreground">Posisi</div>
                                        <div className="truncate text-sm font-medium">{journeyCurrentLabel(order.status)}</div>
                                    </div>
                                    <div className="min-w-0 text-right">
                                        <div className="text-[11px] text-muted-foreground">SLA</div>
                                        <SlaInfo dueAt={order.sla_due_at} state={order.sla_state} />
                                    </div>
                                </div>
                                <div className="grid grid-cols-2 gap-x-3 gap-y-2 text-sm">
                                    <div className="min-w-0"><div className="text-[11px] text-muted-foreground">Cabang / notaris</div><div className="truncate">{order.branch ?? '-'}</div><div className="truncate text-xs text-muted-foreground">{order.notary ?? '-'}</div></div>
                                    <div className="min-w-0 text-right"><div className="text-[11px] text-muted-foreground">Pembayaran</div><div className="mt-0.5"><SimStatusBadge className="ml-auto" label={order.payment_status} tone={toneForStatus(order.payment_status)} /></div></div>
                                    <div><div className="text-[11px] text-muted-foreground">Dokumen / agunan</div><div>{order.documents_count} file · {order.collaterals_count} agunan</div></div>
                                    <div className="text-right"><div className="text-[11px] text-muted-foreground">Handover · dibuat</div><div>{order.handovers_count} · {order.created_at}</div></div>
                                </div>
                                <div className={`grid gap-2 ${canViewAudit ? 'grid-cols-2' : 'grid-cols-1'}`}>
                                    {canViewAudit && <Button variant="outline" size="sm" className="h-11" asChild><Link href={`/audit-logs?entity_type=Order&entity_id=${order.id}`}><ClipboardList className="size-4" />Audit</Link></Button>}
                                    <Button variant="outline" size="sm" className="h-11" asChild><Link href={`/orders/${order.id}`}>Buka detail <ArrowRight className="size-4" /></Link></Button>
                                </div>
                            </article>
                        ))}
                    </div>
                    <div className="flex flex-wrap items-center justify-between gap-3 border-t p-4">
                        <p className="text-xs text-muted-foreground">Menampilkan {orders.data.length} order pada halaman ini.</p>
                        <SimPagination links={orders.links} />
                    </div>
                </section>
            </div>
        </>
    );
}

function Summary({ label, value, note, icon: Icon, onClick, tone }: { label: string; value: number; note: string; icon: typeof FileText; onClick: () => void; tone: 'info' | 'success' | 'warning' | 'danger' }) {
    const labelStyles = {
        info: 'border-sky-500/30 bg-sky-500/10 text-sky-700 dark:text-sky-300',
        success: 'border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300',
        warning: 'border-amber-500/30 bg-amber-500/10 text-amber-700 dark:text-amber-300',
        danger: 'border-red-500/30 bg-red-500/10 text-red-700 dark:text-red-300',
    };
    return (
        <button type="button" onClick={onClick} className="sim-metric min-w-0 p-3 text-left transition-colors hover:bg-muted/30 sm:p-4">
            <div className="flex items-center justify-between gap-3">
                <span className={`inline-flex h-6 items-center rounded-full border px-2.5 text-xs font-medium ${labelStyles[tone]}`}>{label}</span>
                <Icon className="size-4 text-muted-foreground" />
            </div>
            <div className="mt-2 text-xl font-semibold sm:mt-3 sm:text-2xl">{value}</div>
            <div className="mt-1 line-clamp-1 text-[11px] leading-4 text-muted-foreground sm:mt-2 sm:text-xs sm:leading-5">{note}</div>
            <div className="mt-2 hidden items-center gap-1 text-xs font-medium text-muted-foreground sm:mt-3 sm:flex">Buka daftar <ArrowRight className="size-3.5" /></div>
        </button>
    );
}

function SummaryCompact({ label, value, onClick }: { label: string; value: number; onClick: () => void }) {
    return (
        <button type="button" onClick={onClick} aria-label={`${label}: ${value}`} className="flex min-h-14 min-w-0 flex-col items-center justify-center gap-0.5 px-1 py-1.5 text-center transition-colors hover:bg-muted/50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
            <span className="text-base font-semibold leading-5 tabular-nums">{value}</span>
            <span className="text-[10px] leading-3 text-muted-foreground">{label}</span>
        </button>
    );
}

function SlaInfo({ dueAt, state }: { dueAt: string | null; state: OrderItem['sla_state'] }) {
    if (!dueAt) return <div className="text-sm text-muted-foreground">Belum dijadwalkan</div>;

    const label = state === 'overdue' ? 'Terlambat' : state === 'due_soon' ? 'Mendekati' : 'Sesuai target';
    const tone = state === 'overdue' ? 'font-medium text-destructive' : state === 'due_soon' ? 'font-medium text-amber-700 dark:text-amber-300' : 'font-medium';

    return <div className="text-sm"><span className={tone}>{label}</span><span className="ml-1 text-muted-foreground">· {dueAt}</span></div>;
}

function toneBorder(status: string): string {
    const tone = toneForStatus(status);
    return tone === 'success' ? 'border-l-emerald-500/60' : tone === 'warning' ? 'border-l-amber-500/60' : tone === 'danger' ? 'border-l-red-500/60' : tone === 'info' ? 'border-l-sky-500/60' : 'border-l-transparent';
}

OrdersIndex.layout = {
    breadcrumbs: [{ title: 'Order', href: '/orders' }],
};
