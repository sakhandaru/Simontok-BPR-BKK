import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowDown,
    ArrowDownUp,
    ArrowUp,
    Building2,
    CalendarDays,
    ChevronRight,
    Download,
    FolderOpen,
    Printer,
    FileCheck2,
    FileText,
    RotateCcw,
    TimerReset,
    Users,
} from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { Area, AreaChart, Bar, BarChart, CartesianGrid, Line, LineChart, Tooltip as RechartsTooltip, XAxis, YAxis } from 'recharts';
import type { LucideIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { SimPageHeader } from '@/components/sim-page-header';
import { SimKpiCard } from '@/components/sim-kpi-card';
import { SimSearchableSelect } from '@/components/sim-searchable-select';
import { SimStatusBadge, toneForStatus } from '@/components/sim-status-badge';
import { SimTable } from '@/components/sim-table';
import { SimPagination, type SimPaginationLink } from '@/components/sim-pagination';
import { ChartContainer, ChartLegend, ChartLegendContent, ChartTooltip, ChartTooltipContent, type ChartConfig } from '@/components/ui/chart';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';

type Option = { id: number; code?: string; name: string };
type ReportTone = 'neutral' | 'info' | 'success' | 'warning' | 'danger';
type PaginatedRows<T> = { data: T[]; links: SimPaginationLink[] };
type ExportType = 'overall' | 'branches' | 'notaries' | 'debtors' | 'orders' | 'stalled';
type BranchSortKey = 'code' | 'total_orders' | 'active_orders' | 'completed_orders' | 'completion_rate' | 'risk_orders';
type SortDirection = 'asc' | 'desc';
type ReportDatePreset = { label: string; from: string; to: string };

function toLocalDateInputValue(date: Date) {
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
}

function getReportDatePresets(now = new Date()): ReportDatePreset[] {
    const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
    const monthStart = new Date(now.getFullYear(), now.getMonth(), 1);
    const lastMonthStart = new Date(now.getFullYear(), now.getMonth() - 1, 1);
    const yearStart = new Date(now.getFullYear(), 0, 1);
    const lastYearStart = new Date(now.getFullYear() - 1, 0, 1);
    const lastMonthEnd = new Date(monthStart);
    lastMonthEnd.setDate(lastMonthEnd.getDate() - 1);
    const lastYearEnd = new Date(yearStart);
    lastYearEnd.setDate(lastYearEnd.getDate() - 1);

    return [
        { label: 'Hari ini', from: toLocalDateInputValue(today), to: toLocalDateInputValue(today) },
        { label: 'Bulan ini', from: toLocalDateInputValue(monthStart), to: toLocalDateInputValue(today) },
        { label: 'Bulan lalu', from: toLocalDateInputValue(lastMonthStart), to: toLocalDateInputValue(lastMonthEnd) },
        { label: 'Tahun ini', from: toLocalDateInputValue(yearStart), to: toLocalDateInputValue(today) },
        { label: 'Tahun lalu', from: toLocalDateInputValue(lastYearStart), to: toLocalDateInputValue(lastYearEnd) },
    ];
}

type ReportDebtor = {
    id: number;
    order_no: string;
    customer_name: string;
    no_rekening: string;
    branch: string | null;
    notary: string | null;
    status_kredit: string | null;
    tgl_realisasi: string | null;
    tgl_jatuh_tempo: string | null;
    kolek: number | string | null;
};

const reportTrendConfig = {
    incoming: { label: 'Order dibuat', color: 'var(--status-info)' },
    completed: { label: 'Sudah selesai', color: 'var(--track-success)' },
} satisfies ChartConfig;

const reportStageConfig = {
    total: { label: 'Order aktif', color: 'var(--status-info)' },
} satisfies ChartConfig;

export default function ReportsIndex({
    filters,
    initialTab,
    branchLocked,
    globalScope,
    branches,
    notaries,
    summary,
    reportKpis,
    byBranch,
    branchDirectory,
    branchTrendMonths,
    branchMonthlyTrend,
    branchTableSort,
    byNotary,
    notaryPerformance,
    notaryChartData,
    covernoteReport,
    outstandingOrders,
    documentValidation,
    stageSummary,
    monthlyTrend,
    stalledOrders,
    reportDebtors,
}: {
    initialTab: 'summary' | 'orders' | 'debtors' | 'branches' | 'notaries';
    branchLocked: boolean;
    globalScope: boolean;
    filters: {
        branch_id: string;
        notary_id: string;
        date_from: string;
        date_to: string;
    };
    branches: Option[];
    notaries: Option[];
    summary: {
        total_orders: number;
        active_orders: number;
        completed_orders: number;
        risk_orders: number;
    };
    reportKpis: {
        completion_rate: number;
        validation_rate: number;
        covernote_attention: number;
        overdue_sla: number;
    };
    byBranch: PaginatedRows<{
        branch_id: number;
        code: string;
        name: string;
        total_orders: number;
        completed_orders: number;
        active_orders?: number;
        risk_orders: number;
    }>;
    branchDirectory: {
        branch_id: number;
        code: string;
        name: string;
        total_orders: number;
        completed_orders: number;
        active_orders: number;
        risk_orders: number;
    }[];
    branchTrendMonths: string[];
    branchMonthlyTrend: {
        branch_id: number;
        total_orders: number[];
        active_orders: number[];
        completed_orders: number[];
        completion_rate: number[];
        risk_orders: number[];
    }[];
    branchTableSort: { key: BranchSortKey; direction: SortDirection };
    byNotary: PaginatedRows<{
        notary_id: number;
        legacy_id?: string | null;
        name: string;
        total_orders: number;
        completed_orders: number;
        active_orders?: number;
        risk_orders: number;
        branches?: string;
    }>;
    notaryPerformance: {
        notary_id: number;
        name: string;
        active_orders: number;
        overdue_active_orders: number;
        completed_orders: number;
        period_completed_orders: number;
        late_completed_orders: number;
        late_completion_rate: number;
        period_median_days: number | null;
        median_days: (number | null)[];
        completed_counts: number[];
    }[];
    notaryChartData: { month: string; label: string; [key: string]: string | number | null }[];
    covernoteReport: { status: string; total: number }[];
    outstandingOrders: PaginatedRows<{
        id: number;
        order_no: string;
        customer_name: string;
        no_rekening: string;
        branch: string | null;
        notary: string | null;
        status: string;
        risk_flag: boolean;
        created_at: string;
        status_kredit: string | null;
        tgl_realisasi: string | null;
        tgl_jatuh_tempo: string | null;
        kolek: number | string | null;
    }>;
    documentValidation: { final_validated: number; final_uploaded: number };
    stageSummary: { key: string; label: string; total: number }[];
    monthlyTrend: { month: string; total_orders: number; completed_orders: number }[];
    stalledOrders: {
        id: number;
        order_no: string;
        customer_name: string;
        branch: string | null;
        notary: string | null;
        status: string;
        risk_flag: boolean;
        updated_at: string;
    }[];
    reportDebtors: ReportDebtor[];
}) {
    const { data, setData } = useForm(filters);
    const [activeTab, setActiveTab] = useState<'summary' | 'orders' | 'debtors' | 'branches' | 'notaries' | 'actions' | 'progress' | 'performance'>(initialTab === 'branches' && !globalScope ? 'summary' : initialTab);
    const [previewType, setPreviewType] = useState<ExportType | null>(null);
    const [filtering, setFiltering] = useState(false);
    const [dateRangeInvalid, setDateRangeInvalid] = useState(false);
    const filterTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
    const filterRequestId = useRef(0);
    const selectedBranch = branches.find((branch) => String(branch.id) === filters.branch_id);
    const branchName = selectedBranch?.name?.replace(/^Kc\.\s*/i, '') ?? 'cabang ini';
    const scopeLabel = branchLocked
        ? `Cabang ${branchName === 'cabang ini' ? 'akun Anda' : branchName}`
        : filters.branch_id && selectedBranch
          ? `Cabang ${branchName}`
          : 'Seluruh cabang';
    const datePresets = getReportDatePresets();
    const activeDatePreset = datePresets.find((preset) => preset.from === data.date_from && preset.to === data.date_to);

    const applyReportFilters = (nextData: typeof data) => {
        if (filterTimer.current) clearTimeout(filterTimer.current);
        filterTimer.current = null;
        if (nextData.date_from && nextData.date_to && nextData.date_from > nextData.date_to) {
            setDateRangeInvalid(true);
            setFiltering(false);
            return;
        }
        setDateRangeInvalid(false);
        setFiltering(true);
        const requestId = ++filterRequestId.current;
        router.get('/reports', { ...nextData, view: activeTab, ...(globalScope ? { scope: 'global' } : {}) }, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onFinish: () => {
                if (requestId === filterRequestId.current) setFiltering(false);
            },
        });
    };
    const scheduleDateFilter = (nextData: typeof data) => {
        if (filterTimer.current) clearTimeout(filterTimer.current);
        if (nextData.date_from && nextData.date_to && nextData.date_from > nextData.date_to) {
            setDateRangeInvalid(true);
            setFiltering(false);
            return;
        }
        setDateRangeInvalid(false);
        setFiltering(true);
        filterTimer.current = setTimeout(() => applyReportFilters(nextData), 350);
    };
    useEffect(() => () => {
        if (filterTimer.current) clearTimeout(filterTimer.current);
    }, []);
    const exportUrl = (type: ExportType) => {
        const params = new URLSearchParams({ type });
        if (data.branch_id) params.set('branch_id', data.branch_id);
        if (data.notary_id) params.set('notary_id', data.notary_id);
        if (data.date_from) params.set('date_from', data.date_from);
        if (data.date_to) params.set('date_to', data.date_to);
        return `/reports/export?${params.toString()}`;
    };
    const exportAction = <ExportReportMenu onSelect={setPreviewType} />;
    const sortBranches = (key: BranchSortKey) => {
        const direction = branchTableSort.key === key
            ? branchTableSort.direction === 'desc' ? 'asc' : 'desc'
            : key === 'code' ? 'asc' : 'desc';
        router.get(buildReportUrl(filters, { scope: 'global', view: 'branches', branch_sort: key, branch_direction: direction }), {}, { preserveScroll: true });
    };

    if (!filters.branch_id && !globalScope) {
        return (
            <>
                <Head title="Laporan" />
                <div className="sim-workspace">
                    {branchDirectory.length === 0 ? (
                        <EmptyReport message="Belum ada data cabang pada laporan ini." />
                    ) : (
                        <section aria-label="Daftar laporan" className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                            <GlobalReportCard filters={filters} />
                            {branchDirectory.map((branch) => <BranchFolderCard key={branch.branch_id} branch={branch} filters={filters} />)}
                        </section>
                    )}
                </div>
            </>
        );
    }

    return (
        <>
            <Head title="Laporan" />
            <div className="sim-workspace">
                <SimPageHeader
                    title={filters.branch_id ? `Laporan Cabang ${branchName}` : 'Laporan semua cabang'}
                    description={filters.branch_id ? undefined : 'Ringkasan gabungan seluruh cabang.'}
                />

                <Dialog open={previewType !== null} onOpenChange={(open) => !open && setPreviewType(null)}>
                    <DialogContent className="max-h-[calc(100dvh-2rem)] overflow-y-auto sm:max-w-5xl">
                        <DialogHeader><DialogTitle>{previewType ? exportTitle(previewType ?? 'overall') : 'Preview laporan'}</DialogTitle><DialogDescription>Periksa isi laporan sebelum dicetak atau diunduh.</DialogDescription></DialogHeader>
                        {previewType && <div id="report-export-preview" className="rounded-md border border-border bg-background p-4"><ExportPreview type={previewType ?? 'overall'} summary={summary} reportKpis={reportKpis} documentValidation={documentValidation} byBranch={byBranch.data} byNotary={byNotary.data} debtors={reportDebtors} orders={outstandingOrders.data} stalledOrders={stalledOrders} scopeLabel={scopeLabel} filters={filters} /></div>}
                        <DialogFooter><Button type="button" variant="outline" onClick={() => previewType && printReport(previewType ?? 'overall')}><Printer className="size-4" />Cetak</Button>{previewType && <Button asChild><a href={exportUrl(previewType ?? 'overall')}><Download className="size-4" />Unduh CSV untuk Excel</a></Button>}</DialogFooter>
                    </DialogContent>
                </Dialog>

                <form onSubmit={(event) => { event.preventDefault(); applyReportFilters(data); }} aria-label="Filter laporan" className="mb-4 rounded-md border border-border bg-card">
                    <div className={`grid gap-2.5 p-2.5 md:grid-cols-2 md:p-3 ${filters.branch_id ? 'lg:grid-cols-[1.25fr_0.8fr_0.8fr_auto]' : 'lg:grid-cols-[1.25fr_1.25fr_0.8fr_0.8fr_auto]'} lg:items-end`}>
                        {!filters.branch_id && <ReportField label="Cabang">
                            <SimSearchableSelect className="!h-9" ariaLabel="Cabang" searchPlaceholder="Cari cabang..." value={data.branch_id} onChange={(value) => { const nextData = { ...data, branch_id: value }; setData('branch_id', value); applyReportFilters(nextData); }} options={branches.map((branch) => ({ value: String(branch.id), label: `${branch.code} - ${branch.name}` }))} placeholder="Semua cabang" />
                        </ReportField>}
                        <ReportField label="Notaris">
                            <SimSearchableSelect className="!h-9" ariaLabel="Notaris" searchPlaceholder="Cari notaris..." value={data.notary_id} onChange={(value) => { const nextData = { ...data, notary_id: value }; setData('notary_id', value); applyReportFilters(nextData); }} options={notaries.map((notary) => ({ value: String(notary.id), label: `${notary.name}` }))} placeholder="Semua notaris" />
                        </ReportField>
                        <ReportField label="Mulai"><Input className="h-9" aria-label="Tanggal mulai" type="date" value={data.date_from} onChange={(event) => { const nextData = { ...data, date_from: event.target.value }; setData('date_from', event.target.value); scheduleDateFilter(nextData); }} /></ReportField>
                        <ReportField label="Sampai"><Input className="h-9" aria-label="Tanggal akhir" type="date" value={data.date_to} onChange={(event) => { const nextData = { ...data, date_to: event.target.value }; setData('date_to', event.target.value); scheduleDateFilter(nextData); }} /></ReportField>
                        <div className="flex gap-2 md:col-span-2 lg:col-span-1">
                            <Button type="button" size="sm" variant="outline" onClick={() => { if (filterTimer.current) clearTimeout(filterTimer.current); setData({ branch_id: '', notary_id: '', date_from: '', date_to: '' }); applyReportFilters({ branch_id: '', notary_id: '', date_from: '', date_to: '' }); }}><RotateCcw className="size-3.5" />Reset</Button>
                            {filtering && <span role="status" className="self-center whitespace-nowrap text-xs text-muted-foreground">Memperbarui...</span>}
                        </div>
                        <div className="flex flex-wrap items-center gap-1.5 border-t border-border pt-2 md:col-span-2 lg:col-span-full">
                            <span className="mr-1 flex items-center gap-1.5 text-xs text-muted-foreground"><CalendarDays className="size-3.5" />Periode cepat</span>
                            <Button type="button" size="sm" variant={!data.date_from && !data.date_to ? 'secondary' : 'ghost'} aria-pressed={!data.date_from && !data.date_to} className="h-7 px-2.5 text-xs" onClick={() => {
                                const nextData = { ...data, date_from: '', date_to: '' };
                                setData((current) => ({ ...current, date_from: '', date_to: '' }));
                                applyReportFilters(nextData);
                            }}>Semua periode</Button>
                            {datePresets.map((preset) => {
                                const selected = activeDatePreset?.label === preset.label;
                                return <Button key={preset.label} type="button" size="sm" variant={selected ? 'secondary' : 'ghost'} aria-pressed={selected} className="h-7 px-2.5 text-xs" onClick={() => {
                                    const nextData = { ...data, date_from: preset.from, date_to: preset.to };
                                    setData((current) => ({ ...current, date_from: preset.from, date_to: preset.to }));
                                    applyReportFilters(nextData);
                                }}>{preset.label}</Button>;
                            })}
                        </div>
                        {dateRangeInvalid && <p role="alert" className="text-xs text-[var(--status-danger)] md:col-span-2 lg:col-span-full">Tanggal mulai harus sebelum atau sama dengan tanggal akhir.</p>}
                    </div>
                </form>

                {!filters.branch_id && !globalScope && <section className="sim-panel mb-5 overflow-hidden">
                    <div className="flex items-start justify-between gap-4 border-b bg-muted/30 px-4 py-3 md:px-5">
                        <div>
                            <h2 className="text-base font-semibold">Pilih cabang</h2>
                            <p className="mt-1 text-sm text-muted-foreground">Buka folder cabang untuk melihat laporan dalam satu konteks.</p>
                        </div>
                        <Building2 className="mt-0.5 size-5 shrink-0 text-muted-foreground" aria-hidden="true" />
                    </div>
                    {branchDirectory.length === 0 ? <EmptyReport message="Belum ada data cabang pada filter ini." /> : <div className="grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 md:p-5">{branchDirectory.map((branch) => <BranchFolderCard key={branch.branch_id} branch={branch} filters={filters} />)}</div>}
                </section>}

                <nav aria-label="Bagian laporan" className={`mb-5 grid grid-cols-2 border-b border-border ${globalScope ? 'sm:grid-cols-5' : 'sm:grid-cols-4'}`}>
                    <ReportTab active={activeTab === 'summary'} onClick={() => setActiveTab('summary')}>Ringkasan</ReportTab>
                    <ReportTab active={activeTab === 'orders'} onClick={() => setActiveTab('orders')}>Order</ReportTab>
                    <ReportTab active={activeTab === 'debtors'} onClick={() => setActiveTab('debtors')}>Debitur</ReportTab>
                    {globalScope && <ReportTab active={activeTab === 'branches'} onClick={() => setActiveTab('branches')}>Cabang</ReportTab>}
                    <ReportTab active={activeTab === 'notaries'} onClick={() => setActiveTab('notaries')}>Notaris</ReportTab>
                </nav>

                {activeTab === 'summary' && <SummaryReportTable summary={summary} reportKpis={reportKpis} documentValidation={documentValidation} stageSummary={stageSummary} monthlyTrend={monthlyTrend} exportAction={exportAction} />}
                {activeTab === 'orders' && <OrderReportTable orders={outstandingOrders} stalledOrders={stalledOrders} onExport={setPreviewType} />}
                {activeTab === 'debtors' && <DebtorReportTable debtors={reportDebtors} exportAction={exportAction} />}
                {activeTab === 'branches' && <ReportPanel title="Laporan cabang" subtitle="Grafik mini mengikuti filter tanggal dan menampilkan maksimal lima bulan." icon={Building2} action={exportAction}><DistributionTable rows={byBranch} branchTrendMonths={branchTrendMonths} branchMonthlyTrend={branchMonthlyTrend} sortState={branchTableSort} onSort={sortBranches} firstLabel="Cabang" firstValue={(row) => `${row.code} - ${row.name}`} action={(row) => <Button variant="outline" size="sm" asChild><Link href={buildReportUrl(filters, { branch_id: String(row.branch_id), view: 'summary' })}>Buka</Link></Button>} /></ReportPanel>}
                {activeTab === 'notaries' && <div className="grid items-start gap-4">
                    <NotaryPerformanceReport performance={notaryPerformance} chartData={notaryChartData} />
                    <ReportPanel title="Performa notaris" subtitle="Jumlah order, penyelesaian, dan beban aktif pada filter yang dipilih." icon={Users} action={exportAction}><DistributionTable rows={byNotary} firstLabel="Notaris" firstValue={(row) => row.name} action={(row) => <Button variant="outline" size="sm" asChild><Link href={buildReportUrl(filters, { notary_id: String(row.notary_id), view: 'debtors' })}>Buka</Link></Button>} /></ReportPanel>
                </div>}

                {activeTab === 'actions' && <>
                {!filters.branch_id && !globalScope && <section className="sim-panel mb-4 overflow-hidden">
                    <div className="flex items-start justify-between gap-4 border-b bg-muted/30 px-4 py-3 md:px-5">
                        <div>
                            <h2 className="text-base font-semibold">Pilih cabang</h2>
                            <p className="mt-1 text-sm text-muted-foreground">Buka folder cabang untuk melihat laporan dan pekerjaan yang perlu ditindaklanjuti.</p>
                        </div>
                        <Building2 className="mt-0.5 size-5 shrink-0 text-muted-foreground" aria-hidden="true" />
                    </div>
                    {branchDirectory.length === 0 ? <EmptyReport message="Belum ada data cabang pada filter ini." /> : <div className="grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 md:p-5">{branchDirectory.map((branch) => <BranchFolderCard key={branch.branch_id} branch={branch} filters={filters} />)}</div>}
                </section>}
                <section className="mb-4 grid grid-cols-2 gap-2 xl:grid-cols-4">
                    <SimKpiCard label="Total order" value={summary.total_orders} note="Seluruh order pada cakupan laporan" icon={FileText} tone="info" />
                    <SimKpiCard label="Sedang diproses" value={summary.active_orders} note="Order yang belum selesai" icon={TimerReset} tone="info" />
                    <SimKpiCard label="Order selesai" value={summary.completed_orders} note="Order yang sudah ditutup" icon={FileCheck2} tone="success" />
                    <SimKpiCard label="Order berisiko" value={summary.risk_orders} note="Perlu perhatian operasional" icon={AlertTriangle} tone="danger" />
                </section>

                <section className="grid grid-cols-2 gap-2 xl:grid-cols-4">
                    <SimKpiCard
                        label="Penyelesaian"
                        value={`${reportKpis.completion_rate}%`}
                        note="Order selesai dari total periode terpilih"
                        icon={FileText}
                        tone="success"
                        href="/orders?status=selesai"
                        linkLabel="Buka order selesai"
                    />
                    <SimKpiCard
                        label="Validasi final"
                        value={`${reportKpis.validation_rate}%`}
                        note="Dokumen final yang sudah tervalidasi"
                        icon={FileCheck2}
                        tone="success"
                        href="/orders?doc=final_divalidasi"
                        linkLabel="Buka dokumen final tervalidasi"
                    />
                    <SimKpiCard
                        label="Covernote perhatian"
                        value={reportKpis.covernote_attention}
                        note="Jumlah agunan kedaluwarsa atau mendekati jatuh tempo"
                        icon={CalendarDays}
                        tone="warning"
                        href="/orders?covernote=expired"
                        linkLabel="Buka covernote perlu perhatian"
                    />
                    <SimKpiCard
                        label="SLA terlambat"
                        value={reportKpis.overdue_sla}
                        note="Jumlah agunan melewati batas SLA"
                        icon={AlertTriangle}
                        tone="danger"
                        href="/orders?sla=overdue"
                        linkLabel="Buka SLA terlambat"
                    />
                </section>

                </>}

                {activeTab === 'progress' && <div className="grid items-start gap-4 xl:grid-cols-12">
                    <ReportPanel
                        className="xl:col-span-7 xl:h-full"
                        title="Covernote"
                        subtitle="Posisi covernote pada agunan yang masuk dalam laporan."
                        icon={FileCheck2}
                    >
                        {covernoteReport.length === 0 ? (
                            <EmptyReport message="Belum ada data covernote pada cakupan ini." />
                        ) : (
                            <div className="flex flex-1 flex-col divide-y divide-border">
                                {covernoteReport.map((item) => (
                                    <div
                                        key={item.status}
                                        className="flex flex-1 items-center justify-between gap-3 px-4 py-3"
                                    >
                                        <SimStatusBadge
                                            label={covernoteStatusLabel(
                                                item.status,
                                            )}
                                            tone={toneForStatus(
                                                covernoteStatusLabel(
                                                    item.status,
                                                ),
                                            )}
                                        />

                                        <span className="text-lg font-semibold tabular-nums">
                                            {item.total}
                                        </span>
                                    </div>
                                ))}
                            </div>
                        )}
                    </ReportPanel>

                    <ReportPanel
                        className="xl:col-span-5 xl:h-full"
                        title="Dokumen final"
                        subtitle="Perbandingan dokumen yang diunggah dan divalidasi."
                        icon={FileCheck2}
                    >
                        <div className="grid min-h-0 flex-1 grid-rows-[minmax(0,1fr)_minmax(0,1fr)] divide-y divide-border">
                            <div className="flex min-h-0 items-center justify-between gap-4 px-4 py-3">
                                <div>
                                    <div className="text-sm text-muted-foreground">Diunggah</div>
                                    <div className="mt-1 text-xs text-muted-foreground">Dokumen final yang masuk</div>
                                </div>
                                <div className="text-2xl font-semibold tabular-nums text-[var(--status-info)]">{documentValidation.final_uploaded}</div>
                            </div>
                            <div className="flex min-h-0 items-center justify-between gap-4 px-4 py-3">
                                <div>
                                    <div className="text-sm text-muted-foreground">Divalidasi</div>
                                    <div className="mt-1 text-xs text-muted-foreground">Dokumen final yang lolos pemeriksaan</div>
                                </div>
                                <div className="text-2xl font-semibold tabular-nums text-[var(--track-success)]">{documentValidation.final_validated}</div>
                            </div>
                        </div>
                    </ReportPanel>

                    <ReportPanel
                        className="xl:col-span-5 xl:h-[26rem]"
                        title="Tahap pekerjaan aktif"
                        subtitle="Distribusi order yang masih berjalan di pipeline."
                        icon={TimerReset}
                    >
                        <div className="divide-y divide-border overflow-y-auto">
                            {stageSummary.map((stage) => (
                                <div key={stage.key} className="flex items-center justify-between gap-4 px-4 py-3">
                                    <span className="text-sm">{stage.label}</span>
                                    <span className="text-lg font-semibold tabular-nums">{stage.total}</span>
                                </div>
                            ))}
                        </div>
                    </ReportPanel>

                    <ReportPanel
                        className="xl:col-span-7 xl:h-[26rem]"
                        title="Tren order"
                        subtitle="Perbandingan order masuk dan selesai per bulan."
                        icon={CalendarDays}
                    >
                        {monthlyTrend.length === 0 ? <EmptyReport message="Belum ada tren pada cakupan ini." /> : (
                            <div className="p-4">
                                <ChartContainer config={reportTrendConfig} className="h-64 w-full">
                                    <LineChart data={monthlyTrend.map((month) => ({
                                        label: formatMonth(month.month),
                                        incoming: month.total_orders,
                                        completed: month.completed_orders,
                                    }))} margin={{ top: 8, right: 12, bottom: 0, left: 0 }}>
                                        <CartesianGrid vertical={false} stroke="var(--border)" />
                                        <XAxis dataKey="label" tickLine={false} axisLine={false} tickMargin={8} tick={{ fontSize: 12 }} />
                                        <YAxis tickLine={false} axisLine={false} tick={{ fontSize: 12 }} width={32} allowDecimals={false} />
                                        <ChartTooltip content={<ChartTooltipContent />} />
                                        <Line dataKey="incoming" stroke="var(--color-incoming)" strokeWidth={2.5} dot={{ r: 3 }} activeDot={{ r: 5 }} isAnimationActive={false} />
                                        <Line dataKey="completed" stroke="var(--color-completed)" strokeWidth={2.5} dot={{ r: 3 }} activeDot={{ r: 5 }} isAnimationActive={false} />
                                        <ChartLegend content={<ChartLegendContent />} />
                                    </LineChart>
                                </ChartContainer>
                            </div>
                        )}
                    </ReportPanel>

                    <ReportPanel
                        className="xl:col-span-12"
                        title={filters.notary_id ? `Debitur yang ditangani ${notaries.find((notary) => String(notary.id) === filters.notary_id)?.name ?? 'notaris'}` : filters.branch_id ? `Debitur pada ${selectedBranch?.name ?? 'cabang ini'}` : 'Debitur dan order yang sedang berjalan'}
                        subtitle={filters.notary_id || filters.branch_id ? 'Daftar ini mengikuti cakupan dan periode yang dipilih.' : 'Pilih Lihat debitur pada tab Performa untuk melihat pekerjaan satu cabang atau notaris.'}
                        icon={Users}
                    >
                        {filters.notary_id || filters.branch_id ? (
                            <div className="overflow-x-auto">
                                <table className="sim-table min-w-[720px]">
                                    <thead className="bg-muted/20 text-left text-xs text-muted-foreground">
                                        <tr><th>Debitur</th><th>Status kredit</th><th>Realisasi</th><th>Jatuh tempo</th><th>Kolek</th><th>Order</th><th>Status pekerjaan</th><th className="text-right">Aksi</th></tr>
                                    </thead>
                                    <tbody>
                                        {outstandingOrders.data.length === 0 ? (
                                            <tr><td colSpan={8}><EmptyReport message="Tidak ada order aktif pada cakupan yang dipilih." /></td></tr>
                                        ) : outstandingOrders.data.map((order) => (
                                            <tr key={order.id} className="border-t">
                                                <td><div className="font-medium">{order.customer_name}</div><div className="text-sm text-muted-foreground">{order.no_rekening}</div></td>
                                                <td>{order.status_kredit || '—'}</td>
                                                <td>{order.tgl_realisasi || '—'}</td>
                                                <td>{order.tgl_jatuh_tempo || '—'}</td>
                                                <td>{order.kolek ?? '—'}</td>
                                                <td>{order.order_no}</td>
                                                <td><SimStatusBadge label={order.status} tone={order.risk_flag ? 'danger' : toneForStatus(order.status)} /></td>
                                                <td className="text-right"><Button variant="outline" size="sm" asChild><Link href={`/orders/${order.id}`}>Buka order</Link></Button></td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        ) : <EmptyReport message="Pilih cabang atau notaris dari tab Performa untuk melihat debiturnya." />}
                        {(filters.notary_id || filters.branch_id) && <SimPagination links={outstandingOrders.links} />}
                    </ReportPanel>

                </div>}

                {activeTab === 'performance' && <div className="grid items-start gap-4 xl:grid-cols-12">
                    <ReportPanel
                        className="xl:col-span-6"
                        title="Performa cabang"
                        subtitle="Bandingkan beban kerja, penyelesaian, dan risiko per cabang."
                        icon={Building2}
                    >
                        <DistributionTable
                            rows={byBranch}
                            firstLabel="Cabang"
                            firstValue={(row) => `${row.code} - ${row.name}`}
                            action={(row) => <Button variant="outline" size="sm" asChild><Link href={`/reports?branch_id=${row.branch_id}&view=progress`}>Lihat debitur</Link></Button>}
                        />
                    </ReportPanel>

                    <ReportPanel
                        className="xl:col-span-6"
                        title="Performa notaris"
                        subtitle="Lihat beban kerja, penyelesaian, dan risiko setiap notaris."
                        icon={Users}
                    >
                        <DistributionTable
                            rows={byNotary}
                            firstLabel="Notaris"
                            firstValue={(row) => row.name}
                            action={(row) => <Button variant="outline" size="sm" asChild><Link href={`/reports?notary_id=${row.notary_id}&view=progress`}>Lihat debitur</Link></Button>}
                        />
                    </ReportPanel>

                </div>}

                {activeTab === 'actions' && <div className="grid items-start gap-4 xl:grid-cols-12">
                    <ReportPanel
                        className="xl:col-span-12"
                        title="Pekerjaan yang masih berjalan"
                        subtitle="Order aktif yang perlu dipantau atau ditindaklanjuti."
                        icon={AlertTriangle}
                    >
                        <SimTable
                            raw
                            className="!rounded-none !border-0 !bg-transparent !shadow-none"
                        >
                            <table className="sim-table min-w-[840px]">
                                <thead className="bg-muted/30 text-left text-xs text-muted-foreground">
                                    <tr>
                                        <th>Order</th>
                                        <th>Nasabah</th>
                                        <th>Cabang / Notaris</th>
                                        <th>Status</th>
                                        <th>Tanggal</th>
                                        <th className="text-right">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {outstandingOrders.data.length === 0 ? (
                                        <tr>
                                            <td colSpan={6}>
                                                <EmptyReport message="Tidak ada pekerjaan yang masih berjalan." />
                                            </td>
                                        </tr>
                                    ) : (
                                        outstandingOrders.data.map((order) => (
                                            <tr
                                                key={order.id}
                                                className={`border-t align-top ${order.risk_flag ? 'border-l-2 border-l-[var(--status-danger)]' : ''}`}
                                            >
                                                <td>
                                                    <Link
                                                        className="font-medium underline-offset-4 hover:underline"
                                                        href={`/orders/${order.id}`}
                                                    >
                                                        {order.order_no}
                                                    </Link>
                                                    {order.risk_flag && (
                                                        <div className="mt-2">
                                                            <SimStatusBadge
                                                                label="Risiko"
                                                                tone="danger"
                                                            />
                                                        </div>
                                                    )}
                                                </td>
                                                <td>
                                                    <div className="font-medium">
                                                        {order.customer_name}
                                                    </div>
                                                    <div className="text-muted-foreground">
                                                        {order.no_rekening}
                                                    </div>
                                                </td>
                                                <td>
                                                    <div>
                                                        {order.branch ?? '-'}
                                                    </div>
                                                    <div className="text-muted-foreground">
                                                        {order.notary ?? '-'}
                                                    </div>
                                                </td>
                                                <td>
                                                    <SimStatusBadge
                                                        label={order.status}
                                                        tone={
                                                            order.risk_flag
                                                                ? 'danger'
                                                                : toneForStatus(
                                                                      order.status,
                                                                  )
                                                        }
                                                    />
                                                </td>
                                                <td>{order.created_at}</td>
                                                <td className="text-right">
                                                    <Button
                                                        variant="ghost"
                                                        size="sm"
                                                        asChild
                                                    >
                                                        <Link
                                                            href={`/orders/${order.id}`}
                                                        >
                                                            Buka
                                                        </Link>
                                                    </Button>
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </SimTable>
                        <div className="space-y-3 p-3 md:hidden">
                            {outstandingOrders.data.length === 0 ? (
                                <EmptyReport message="Tidak ada pekerjaan yang masih berjalan." />
                            ) : (
                                outstandingOrders.data.map((order) => (
                                    <article
                                        key={order.id}
                                        className={`space-y-4 border border-border bg-card p-4 ${order.risk_flag ? 'border-l-2 border-l-[var(--status-danger)]' : ''}`}
                                    >
                                        <div className="flex items-start justify-between gap-3">
                                            <div className="min-w-0">
                                                <Link
                                                    className="font-medium underline-offset-4 hover:underline"
                                                    href={`/orders/${order.id}`}
                                                >
                                                    {order.order_no}
                                                </Link>
                                                <div className="mt-1 truncate text-sm text-muted-foreground">
                                                    {order.customer_name}
                                                </div>
                                            </div>
                                            <SimStatusBadge
                                                label={order.status}
                                                tone={
                                                    order.risk_flag
                                                        ? 'danger'
                                                        : toneForStatus(
                                                              order.status,
                                                          )
                                                }
                                            />
                                        </div>
                                        <div className="grid grid-cols-2 gap-3 text-sm">
                                            <ReportValue
                                                label="Cabang"
                                                value={order.branch ?? '-'}
                                            />
                                            <ReportValue
                                                label="Notaris"
                                                value={order.notary ?? '-'}
                                            />
                                            <ReportValue
                                                label="Tanggal"
                                                value={order.created_at}
                                            />
                                        </div>
                                        <Button
                                            variant="outline"
                                            className="w-full"
                                            asChild
                                        >
                                            <Link href={`/orders/${order.id}`}>
                                                Buka detail
                                            </Link>
                                        </Button>
                                    </article>
                                ))
                            )}
                        </div>
                        <SimPagination links={outstandingOrders.links} />
                    </ReportPanel>

                    <ReportPanel
                        className="xl:col-span-12"
                        title="Order tidak bergerak lebih dari 7 hari"
                        subtitle="Order aktif yang tidak mengalami pembaruan terbaru."
                        icon={TimerReset}
                    >
                        {stalledOrders.length === 0 ? <EmptyReport message="Tidak ada order yang terindikasi macet." /> : (
                            <div className="divide-y divide-border">
                                {stalledOrders.map((order) => (
                                    <div key={order.id} className="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                                        <div className="min-w-0">
                                            <Link href={`/orders/${order.id}`} className="font-medium underline-offset-4 hover:underline">{order.order_no}</Link>
                                            <div className="mt-1 text-sm text-muted-foreground">{order.customer_name} · {order.branch ?? '-'} · {order.notary ?? '-'}</div>
                                        </div>
                                        <div className="flex items-center gap-3 text-right">
                                            <div><SimStatusBadge label={order.status} tone={order.risk_flag ? 'danger' : toneForStatus(order.status)} /><div className="mt-1 text-xs text-muted-foreground">Update {order.updated_at}</div></div>
                                            <Button variant="outline" size="sm" asChild><Link href={`/orders/${order.id}`}>Buka</Link></Button>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </ReportPanel>
                </div>}
            </div>
        </>
    );
}

function ExportReportMenu({ onSelect, types = ['overall', 'debtors', 'branches', 'notaries'] }: { onSelect: (type: ExportType) => void; types?: ExportType[] }) {
    const labels: Record<ExportType, string> = {
        overall: 'Ringkasan keseluruhan',
        debtors: 'Data debitur',
        branches: 'Rekap cabang',
        notaries: 'Rekap notaris',
        orders: 'Data order aktif',
        stalled: 'Order tidak bergerak',
    };

    return <details className="relative">
        <summary className="flex min-h-9 cursor-pointer list-none items-center gap-2 rounded-md border border-input bg-background px-3 py-2 text-sm font-medium shadow-xs transition-colors hover:bg-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring [&::-webkit-details-marker]:hidden">
            <Download className="size-4" aria-hidden="true" />
            <span>Unduh laporan</span>
        </summary>
        <div className="absolute right-0 z-20 mt-2 grid w-64 gap-1 rounded-md border border-border bg-popover p-1.5 text-popover-foreground shadow-md">
            {types.map((type) => <ExportMenuButton key={type} label={labels[type]} onClick={() => onSelect(type)} />)}
        </div>
    </details>;
}

function ExportMenuButton({ label, onClick }: { label: string; onClick: () => void }) {
    return (
        <button type="button" onClick={onClick} className="flex min-h-10 items-center gap-2 rounded-sm px-3 text-left text-sm font-medium hover:bg-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
            <Download className="size-4 text-muted-foreground" aria-hidden="true" />
            {label}
        </button>
    );
}

function SummaryReportTable({
    summary,
    reportKpis,
    documentValidation,
    stageSummary,
    monthlyTrend,
    exportAction,
}: {
    summary: { total_orders: number; active_orders: number; completed_orders: number; risk_orders: number };
    reportKpis: { completion_rate: number; validation_rate: number; covernote_attention: number; overdue_sla: number };
    documentValidation: { final_validated: number; final_uploaded: number };
    stageSummary: { key: string; label: string; total: number }[];
    monthlyTrend: { month: string; total_orders: number; completed_orders: number }[];
    exportAction: ReactNode;
}) {
    const trendData = monthlyTrend.slice(-12).map((month) => ({
        label: formatMonth(month.month),
        incoming: month.total_orders,
        completed: month.completed_orders,
    }));
    const stageData = stageSummary.map((stage) => ({ label: stage.label, total: stage.total }));
    const detailMetrics = [
        { label: 'Rasio penyelesaian', value: `${reportKpis.completion_rate}%`, tone: 'text-foreground' },
        { label: 'Dokumen final diunggah', value: documentValidation.final_uploaded, tone: 'text-foreground' },
        { label: 'Dokumen final tervalidasi', value: documentValidation.final_validated, tone: 'text-[var(--track-success)]' },
        { label: 'Covernote perlu perhatian', value: reportKpis.covernote_attention, tone: reportKpis.covernote_attention ? 'text-[var(--status-warning)]' : 'text-foreground' },
        { label: 'SLA terlambat', value: reportKpis.overdue_sla, tone: reportKpis.overdue_sla ? 'text-[var(--status-danger)]' : 'text-foreground' },
    ];

    return <div className="grid items-start gap-4">
        <ReportPanel
            title="Tren order"
            subtitle="Order masuk dan selesai per bulan pada cakupan serta periode yang dipilih."
            icon={CalendarDays}
            action={exportAction}
        >
            {trendData.length === 0 ? <EmptyReport message="Belum ada tren order pada cakupan ini." /> : (
                <div className="px-3 py-4 sm:px-5 sm:py-5">
                    <ChartContainer config={reportTrendConfig} className="h-[320px] w-full sm:h-[380px]">
                        <AreaChart data={trendData} margin={{ top: 12, right: 12, bottom: 0, left: 0 }}>
                            <CartesianGrid vertical={false} stroke="var(--border)" />
                            <XAxis dataKey="label" tickLine={false} axisLine={false} tickMargin={10} tick={{ fontSize: 12 }} />
                            <YAxis tickLine={false} axisLine={false} tick={{ fontSize: 12 }} width={36} allowDecimals={false} />
                            <ChartTooltip content={<ChartTooltipContent />} />
                            <Area dataKey="incoming" type="monotone" stroke="var(--color-incoming)" fill="var(--color-incoming)" fillOpacity={0.12} strokeWidth={2.5} activeDot={{ r: 5 }} isAnimationActive={false} />
                            <Area dataKey="completed" type="monotone" stroke="var(--color-completed)" fill="var(--color-completed)" fillOpacity={0.1} strokeWidth={2.5} activeDot={{ r: 5 }} isAnimationActive={false} />
                            <ChartLegend content={<ChartLegendContent />} />
                        </AreaChart>
                    </ChartContainer>
                </div>
            )}
        </ReportPanel>

        <section aria-label="Indikator laporan" className="grid grid-cols-2 gap-2 md:grid-cols-4">
            <SimKpiCard label="Total order" value={summary.total_orders} note="Pada periode terpilih" icon={FileText} tone="info" />
            <SimKpiCard label="Sedang diproses" value={summary.active_orders} note="Belum ditutup" icon={TimerReset} tone="info" />
            <SimKpiCard label="Order selesai" value={summary.completed_orders} note="Sudah ditutup" icon={FileCheck2} tone="success" />
            <SimKpiCard label="Order berisiko" value={summary.risk_orders} note="Perlu perhatian" icon={AlertTriangle} tone="danger" />
        </section>

        <div className="grid items-start gap-4 xl:grid-cols-[1.2fr_0.8fr]">
            <ReportPanel title="Tahap pekerjaan aktif" subtitle="Jumlah order pada setiap tahap yang masih berjalan." icon={TimerReset}>
                {stageData.length === 0 ? <EmptyReport message="Belum ada tahap pekerjaan pada cakupan ini." /> : (
                    <div className="p-3 sm:p-4">
                        <ChartContainer config={reportStageConfig} className="h-64 w-full">
                            <BarChart data={stageData} layout="vertical" margin={{ top: 4, right: 20, bottom: 4, left: 4 }}>
                                <CartesianGrid horizontal={false} stroke="var(--border)" />
                                <XAxis type="number" tickLine={false} axisLine={false} allowDecimals={false} />
                                <YAxis type="category" dataKey="label" tickLine={false} axisLine={false} width={132} tick={{ fontSize: 12 }} />
                                <ChartTooltip content={<ChartTooltipContent />} />
                                <Bar dataKey="total" fill="var(--color-total)" radius={[0, 4, 4, 0]} maxBarSize={24} isAnimationActive={false} />
                            </BarChart>
                        </ChartContainer>
                    </div>
                )}
            </ReportPanel>

            <ReportPanel title="Dokumen & kepatuhan" subtitle="Validasi dokumen dan indikator yang perlu dipantau." icon={FileCheck2}>
                <dl className="divide-y divide-border">
                    {detailMetrics.map((metric) => <div key={metric.label} className="flex items-center justify-between gap-4 px-4 py-3">
                        <dt className="text-sm text-muted-foreground">{metric.label}</dt>
                        <dd className={`shrink-0 text-lg font-semibold tabular-nums ${metric.tone}`}>{metric.value}</dd>
                    </div>)}
                </dl>
            </ReportPanel>
        </div>
    </div>;
}

function OrderReportTable({
    orders,
    stalledOrders,
    onExport,
}: {
    orders: PaginatedRows<{ id: number; order_no: string; customer_name: string; no_rekening: string; branch: string | null; notary: string | null; status: string; risk_flag: boolean; created_at: string; }>;
    stalledOrders: { id: number; order_no: string; customer_name: string; branch: string | null; notary: string | null; status: string; risk_flag: boolean; updated_at: string }[];
    onExport: (type: ExportType) => void;
}) {
    return <div className="grid gap-4">
        <ReportPanel title="Order aktif" subtitle="Daftar order aktif yang perlu dipantau pada cakupan ini." icon={FileText} action={<ExportReportMenu onSelect={onExport} types={['orders']} />}>
        <div className="overflow-x-auto">
            <table className="sim-table min-w-[900px] table-fixed">
                <colgroup><col className="w-[18%]" /><col className="w-[23%]" /><col className="w-[25%]" /><col className="w-[15%]" /><col className="w-[11%]" /><col className="w-[8%]" /></colgroup>
                <thead className="bg-muted/30 text-left text-xs text-muted-foreground"><tr><th>Order</th><th>Debitur</th><th>Cabang / Notaris</th><th>Status</th><th>Tanggal masuk</th><th className="text-right">Aksi</th></tr></thead>
                <tbody>{orders.data.length === 0 ? <tr><td colSpan={6}><EmptyReport message="Belum ada order aktif pada cakupan ini." /></td></tr> : orders.data.map((order) => <tr key={order.id} className={`border-t align-top ${order.risk_flag ? 'border-l-2 border-l-[var(--status-danger)]' : ''}`}><td><Link className="font-medium underline-offset-4 hover:underline" href={`/orders/${order.id}`}>{order.order_no}</Link>{order.risk_flag && <div className="mt-2"><SimStatusBadge label="Risiko" tone="danger" /></div>}</td><td><div className="truncate font-medium">{order.customer_name}</div><div className="truncate text-sm text-muted-foreground">{order.no_rekening}</div></td><td><div className="truncate">{order.branch ?? '—'}</div><div className="truncate text-sm text-muted-foreground">{order.notary ?? '—'}</div></td><td><SimStatusBadge label={order.status} tone={order.risk_flag ? 'danger' : toneForStatus(order.status)} /></td><td className="whitespace-nowrap text-sm">{order.created_at}</td><td className="text-right"><Button variant="outline" size="sm" asChild><Link href={`/orders/${order.id}`}>Buka</Link></Button></td></tr>)}</tbody>
            </table>
        </div>
        <div className="flex justify-end border-t border-border px-4 py-3 md:px-5"><SimPagination links={orders.links} /></div>
        </ReportPanel>
        <ReportPanel title="Order tidak bergerak lebih dari 7 hari" subtitle="Order aktif yang belum mengalami pembaruan terbaru." icon={TimerReset} action={<ExportReportMenu onSelect={onExport} types={['stalled']} />}>
            {stalledOrders.length === 0 ? <EmptyReport message="Tidak ada order yang terindikasi macet." /> : <SimpleReportTable headers={['Order', 'Debitur', 'Cabang / Notaris', 'Terakhir diperbarui']} rows={stalledOrders.map((order) => [order.order_no, order.customer_name, `${order.branch ?? '—'} / ${order.notary ?? '—'}`, order.updated_at])} />}
        </ReportPanel>
    </div>;
}

function DebtorReportTable({ debtors, exportAction }: { debtors: ReportDebtor[]; exportAction: ReactNode }) {
    return <ReportPanel title="Laporan debitur" subtitle="Daftar debitur dan rekening pada cakupan laporan." icon={Users} action={exportAction}>
        <div className="overflow-x-auto"><table className="sim-table min-w-[980px]"><thead className="bg-muted/30 text-left text-xs text-muted-foreground"><tr><th>Debitur</th><th>No. rekening</th><th>Status kredit</th><th>Realisasi</th><th>Jatuh tempo</th><th>Kolek</th><th>Cabang</th><th>Notaris</th><th>Order</th></tr></thead><tbody>{debtors.length === 0 ? <tr><td colSpan={9}><EmptyReport message="Belum ada data debitur pada cakupan ini." /></td></tr> : debtors.map((debtor) => <tr key={debtor.id} className="border-t"><td className="font-medium">{debtor.customer_name}</td><td>{debtor.no_rekening}</td><td>{debtor.status_kredit || '—'}</td><td>{debtor.tgl_realisasi || '—'}</td><td>{debtor.tgl_jatuh_tempo || '—'}</td><td>{debtor.kolek ?? '—'}</td><td>{debtor.branch || '—'}</td><td>{debtor.notary || '—'}</td><td><Link className="font-medium underline-offset-4 hover:underline" href={`/orders/${debtor.id}`}>{debtor.order_no}</Link></td></tr>)}</tbody></table></div>
        {debtors.length === 25 && <div className="border-t px-4 py-3 text-sm text-muted-foreground">Menampilkan 25 debitur terbaru. Gunakan filter atau buka laporan Order untuk daftar lengkap.</div>}
    </ReportPanel>;
}

function SimpleReportTable({ headers, rows }: { headers: string[]; rows: (string | number)[][] }) {
    return <div className="overflow-x-auto"><table className="sim-table min-w-[420px]"><thead className="bg-muted/30 text-left text-xs text-muted-foreground"><tr>{headers.map((header) => <th key={header} className="last:text-right">{header}</th>)}</tr></thead><tbody>{rows.length === 0 ? <tr><td colSpan={headers.length}><EmptyReport message="Belum ada data pada cakupan ini." /></td></tr> : rows.map((row, rowIndex) => <tr key={rowIndex} className="border-t">{row.map((value, cellIndex) => <td key={cellIndex} className={cellIndex === row.length - 1 ? 'text-right tabular-nums' : ''}>{value}</td>)}</tr>)}</tbody></table></div>;
}

function GlobalReportCard({
    filters,
}: {
    filters: { branch_id: string; notary_id: string; date_from: string; date_to: string };
}) {
    return <ReportFolderCard href={buildReportUrl(filters, { scope: 'global', view: 'summary' })} code="GLOBAL" name="Semua cabang" ariaLabel="Buka laporan semua cabang" />;
}

function BranchFolderCard({
    branch,
    filters,
}: {
    branch: {
        branch_id: number;
        code: string;
        name: string;
        total_orders: number;
        completed_orders: number;
        active_orders: number;
        risk_orders: number;
    };
    filters: { branch_id: string; notary_id: string; date_from: string; date_to: string };
}) {
    return <ReportFolderCard href={buildReportUrl(filters, { branch_id: String(branch.branch_id), view: 'summary' })} code={branch.code} name={branch.name} ariaLabel={`Buka laporan cabang ${branch.code} ${branch.name}`} />;
}

function ReportFolderCard({ href, code, name, ariaLabel }: { href: string; code: string; name: string; ariaLabel: string }) {
    return <Link href={href} className="group flex min-h-28 items-center gap-4 rounded-md border border-border bg-card p-4 transition-colors hover:border-[var(--status-info)]/50 hover:bg-[var(--status-info)]/5 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2" aria-label={ariaLabel}>
        <div className="shrink-0"><FolderOpen className="size-14 stroke-[1.25] text-[var(--status-info)]" aria-hidden="true" /></div>
        <div className="min-w-0"><div className="text-xs font-medium text-muted-foreground">{code}</div><h3 className="mt-0.5 truncate text-base font-semibold leading-6">{name}</h3></div>
        <ChevronRight className="ml-auto size-6 shrink-0 text-muted-foreground transition-colors transition-transform group-hover:translate-x-0.5 group-hover:text-[var(--status-info)]" aria-hidden="true" />
    </Link>;
}

function buildReportUrl(
    filters: { branch_id: string; notary_id: string; date_from: string; date_to: string },
    overrides: Partial<typeof filters> & { view?: string; scope?: string; branch_sort?: BranchSortKey; branch_direction?: SortDirection },
) {
    const params = new URLSearchParams();
    const values = { ...filters, ...overrides };
    Object.entries(values).forEach(([key, value]) => {
        if (value) params.set(key, value);
    });
    const query = params.toString();
    return query ? `/reports?${query}` : '/reports';
}

function NotaryPerformanceReport({
    performance,
    chartData,
}: {
    performance: {
        notary_id: number;
        name: string;
        active_orders: number;
        overdue_active_orders: number;
        completed_orders: number;
        period_completed_orders: number;
        late_completed_orders: number;
        late_completion_rate: number;
        period_median_days: number | null;
        median_days: (number | null)[];
        completed_counts: number[];
    }[];
    chartData: { month: string; label: string; [key: string]: string | number | null }[];
}) {
    const palette = ['var(--status-info)', 'var(--track-success)', 'var(--status-warning)', 'var(--status-danger)', 'var(--chart-5)', 'var(--chart-2)'];
    const chartConfig = Object.fromEntries(performance.map((notary, index) => [
        `notary_${notary.notary_id}`,
        { label: notary.name, color: palette[index % palette.length] },
    ])) satisfies ChartConfig;
    const activeTotal = performance.reduce((sum, item) => sum + item.active_orders, 0);
    const completedTotal = performance.reduce((sum, item) => sum + item.completed_orders, 0);
    const overdueActiveTotal = performance.reduce((sum, item) => sum + item.overdue_active_orders, 0);
    const periodCompletedTotal = performance.reduce((sum, item) => sum + item.period_completed_orders, 0);
    const lateCompletedTotal = performance.reduce((sum, item) => sum + item.late_completed_orders, 0);
    const lateRate = periodCompletedTotal > 0 ? Math.round((lateCompletedTotal / periodCompletedTotal) * 100) : 0;

    return <>
        <section className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <SimKpiCard label="Notaris dibandingkan" value={performance.length} note="Mengikuti filter cabang dan notaris" icon={Users} />
            <SimKpiCard label="Selesai lewat SLA" value={`${lateCompletedTotal} (${lateRate}%)`} note={`Dari ${periodCompletedTotal} order selesai pada periode`} icon={FileCheck2} tone={lateCompletedTotal ? 'warning' : 'success'} />
            <SimKpiCard label="Aktif terlambat" value={overdueActiveTotal} note={`Dari ${activeTotal} order aktif saat ini`} icon={TimerReset} tone={overdueActiveTotal ? 'warning' : 'info'} />
            <SimKpiCard label="Order selesai" value={completedTotal} note="Dalam cakupan filter laporan" icon={FileCheck2} tone="success" />
        </section>
        <ReportPanel title="Median durasi penyelesaian" subtitle="Hari sejak biaya disetujui Admin Legal sampai order selesai. Hanya order selesai yang dihitung; titik kosong berarti belum ada penyelesaian pada bulan itu." icon={Users}>
            {chartData.length === 0 || performance.length === 0 ? <EmptyReport message="Belum ada order selesai pada cakupan filter ini." /> : <div className="p-4">
                <ChartContainer config={chartConfig} className="h-[22rem] w-full">
                    <AreaChart data={chartData} margin={{ top: 10, right: 12, bottom: 0, left: 0 }}>
                        <CartesianGrid vertical={false} stroke="var(--border)" />
                        <XAxis dataKey="label" tickLine={false} axisLine={false} tickMargin={8} tick={{ fontSize: 12 }} />
                        <YAxis tickLine={false} axisLine={false} tick={{ fontSize: 12 }} width={42} tickFormatter={(value) => `${value}h`} />
                        <ChartTooltip content={<ChartTooltipContent formatter={(value, name, item) => {
                            const dataKey = String(item.dataKey ?? name);
                            const count = Number((item.payload as any)?.[`${dataKey}_count`] ?? 0);
                            return <span>{Number(value).toLocaleString('id-ID', { maximumFractionDigits: 1 })} hari · {count} order selesai</span>;
                        }} />} />
                        {performance.map((notary, index) => <Area key={notary.notary_id} type="monotone" dataKey={`notary_${notary.notary_id}`} stroke={`var(--color-notary_${notary.notary_id})`} fill={`var(--color-notary_${notary.notary_id})`} fillOpacity={0.08} strokeWidth={2} dot={{ r: 3 }} activeDot={{ r: 5 }} connectNulls={false} isAnimationActive={false} />)}
                        <ChartLegend content={<ChartLegendContent />} />
                    </AreaChart>
                </ChartContainer>
                <p className="mt-2 text-xs text-muted-foreground">Tanpa filter notaris, grafik menampilkan maksimal enam notaris dengan order selesai terbanyak dalam cakupan. Pilih notaris pada filter untuk melihat satu garis secara khusus.</p>
            </div>}
        </ReportPanel>
        <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
            {performance.map((notary) => <section key={notary.notary_id} className="sim-panel p-4">
                <div className="flex items-start justify-between gap-3">
                    <div className="font-medium">{notary.name}</div>
                    <span className="size-2.5 rounded-full" style={{ backgroundColor: palette[performance.indexOf(notary) % palette.length] }} aria-hidden="true" />
                </div>
                <div className="mt-4 grid grid-cols-2 gap-x-3 gap-y-3 text-sm sm:grid-cols-4">
                    <div><div className="text-xs text-muted-foreground">Median</div><div className="mt-1 font-semibold tabular-nums">{notary.period_median_days === null ? '—' : `${notary.period_median_days.toLocaleString('id-ID', { maximumFractionDigits: 1 })} hari`}</div></div>
                    <div><div className="text-xs text-muted-foreground">Selesai</div><div className="mt-1 font-semibold tabular-nums">{notary.period_completed_orders}</div></div>
                    <div><div className="text-xs text-muted-foreground">Lewat SLA</div><div className="mt-1 font-semibold tabular-nums">{notary.late_completed_orders} ({notary.late_completion_rate}%)</div></div>
                    <div><div className="text-xs text-muted-foreground">Aktif terlambat</div><div className="mt-1 font-semibold tabular-nums">{notary.overdue_active_orders}</div></div>
                </div>
            </section>)}
        </div>
    </>;
}

function ReportPanel({
    title,
    subtitle,
    icon: Icon,
    action,
    className = '',
    children,
}: {
    title: string;
    subtitle: string;
    icon: LucideIcon;
    action?: ReactNode;
    className?: string;
    children: ReactNode;
}) {
    return (
        <section className={`sim-panel flex min-h-0 min-w-0 flex-col overflow-hidden ${className}`}>
            <div className="flex items-start justify-between gap-4 border-b bg-muted/30 px-4 py-3 md:px-5">
                <div className="flex min-w-0 items-start gap-3">
                    <Icon className="mt-0.5 size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
                    <div>
                        <h2 className="text-base leading-6 font-semibold">{title}</h2>
                        <p className="mt-1 text-[13px] leading-5 text-muted-foreground">{subtitle}</p>
                    </div>
                </div>
                {action && <div className="shrink-0">{action}</div>}
            </div>
            {children}
        </section>
    );
}

function ReportTab({
    active,
    onClick,
    children,
}: {
    active: boolean;
    onClick: () => void;
    children: ReactNode;
}) {
    return (
        <button
            type="button"
            onClick={onClick}
            aria-pressed={active}
            className={`min-h-11 border-b-2 px-3 py-2 text-sm font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 ${active ? 'border-primary text-foreground' : 'border-transparent text-muted-foreground hover:border-border hover:text-foreground'}`}
        >
            {children}
        </button>
    );
}

function DistributionTable({
    rows,
    branchTrendMonths,
    branchMonthlyTrend,
    sortState,
    onSort,
    firstLabel,
    firstValue,
    action,
}: {
    rows: PaginatedRows<any>;
    branchTrendMonths?: string[];
    branchMonthlyTrend?: { branch_id: number; total_orders: number[]; active_orders: number[]; completed_orders: number[]; completion_rate: number[]; risk_orders: number[] }[];
    sortState?: { key: BranchSortKey; direction: SortDirection };
    onSort?: (key: BranchSortKey) => void;
    firstLabel: string;
    firstValue: (row: any) => string;
    action?: (row: any) => ReactNode;
}) {
    const trendsByBranch = new Map((branchMonthlyTrend ?? []).map((trend) => [trend.branch_id, trend]));

    if (rows.data.length === 0)
        return <EmptyReport message="Belum ada data pada cakupan ini." />;
    return (
        <>
            <div className="hidden max-h-[26rem] overflow-auto md:block">
                <table className={`sim-table ${branchMonthlyTrend ? 'min-w-[880px]' : 'min-w-[520px]'}`}>
                    <thead className={`text-left text-xs text-muted-foreground ${branchMonthlyTrend ? 'bg-muted/50' : 'bg-muted/20'}`}>
                        <tr>
                            <SortableHeader label={firstLabel} sortKey="code" sortState={sortState} onSort={onSort} />
                            <SortableHeader label="Total" sortKey="total_orders" align="right" sortState={sortState} onSort={onSort} />
                            <SortableHeader label="Aktif" sortKey="active_orders" align="right" sortState={sortState} onSort={onSort} />
                            <SortableHeader label="Selesai" sortKey="completed_orders" align="right" sortState={sortState} onSort={onSort} />
                            <SortableHeader label="Rasio" sortKey="completion_rate" align="right" sortState={sortState} onSort={onSort} />
                            <SortableHeader label="Risiko" sortKey="risk_orders" align="right" sortState={sortState} onSort={onSort} />
                            {action && <th className="text-right">Aksi</th>}
                        </tr>
                    </thead>
                    <tbody>
                        {rows.data.map((row) => {
                            const trend = trendsByBranch.get(row.branch_id);

                            return <tr key={firstValue(row)} className="border-t">
                                <td className="font-medium">{firstValue(row)}</td>
                                <td className="text-right tabular-nums">
                                    {branchMonthlyTrend ? <MiniAreaMetric value={row.total_orders} values={trend?.total_orders ?? []} months={branchTrendMonths ?? []} label={`${firstValue(row)} total order`} /> : row.total_orders}
                                </td>
                                <td className="text-right tabular-nums">
                                    {branchMonthlyTrend ? <MiniAreaMetric value={row.active_orders ?? 0} values={trend?.active_orders ?? []} months={branchTrendMonths ?? []} label={`${firstValue(row)} order aktif`} /> : row.active_orders ?? '-'}
                                </td>
                                <td className="text-right tabular-nums">
                                    {branchMonthlyTrend ? <MiniAreaMetric value={row.completed_orders} values={trend?.completed_orders ?? []} months={branchTrendMonths ?? []} label={`${firstValue(row)} order selesai`} tone="success" /> : row.completed_orders}
                                </td>
                                <td className="text-right tabular-nums">
                                    {branchMonthlyTrend ? <MiniAreaMetric value={row.completion_rate ?? 0} values={trend?.completion_rate ?? []} months={branchTrendMonths ?? []} label={`${firstValue(row)} rasio selesai`} tone="success" suffix="%" /> : `${row.completion_rate ?? 0}%`}
                                </td>
                                <td className={`text-right tabular-nums ${row.risk_orders > 0 ? 'font-semibold text-[var(--status-danger)]' : 'text-muted-foreground'}`}>
                                    {branchMonthlyTrend ? <MiniAreaMetric value={row.risk_orders} values={trend?.risk_orders ?? []} months={branchTrendMonths ?? []} label={`${firstValue(row)} order berisiko`} tone="danger" /> : row.risk_orders}
                                </td>
                                {action && <td className="text-right">{action(row)}</td>}
                            </tr>;
                        })}
                    </tbody>
                </table>
            </div>
            <div className="max-h-[26rem] space-y-3 overflow-y-auto p-3 md:hidden">
                {rows.data.map((row) => (
                    <article
                        key={firstValue(row)}
                        className="border border-border bg-card p-3.5"
                    >
                        <div className="font-medium">{firstValue(row)}</div>
                        <div className="mt-3 grid grid-cols-4 gap-2 text-sm">
                            <ReportMetric
                                label="Total"
                                value={row.total_orders}
                            />
                            <ReportMetric
                                label="Selesai"
                                value={row.completed_orders}
                                tone="success"
                            />
                            <ReportMetric
                                label="Rasio"
                                value={`${row.completion_rate ?? 0}%`}
                                tone="info"
                            />
                            <ReportMetric
                                label="Risiko"
                                value={row.risk_orders}
                                tone={
                                    row.risk_orders > 0 ? 'danger' : 'neutral'
                                }
                            />
                            {action && <div className="col-span-4">{action(row)}</div>}
                        </div>
                    </article>
                ))}
            </div>
            <SimPagination links={rows.links} />
        </>
    );
}

function SortableHeader({ label, sortKey, align = 'left', sortState, onSort }: { label: string; sortKey: BranchSortKey; align?: 'left' | 'right'; sortState?: { key: BranchSortKey; direction: SortDirection }; onSort?: (key: BranchSortKey) => void }) {
    const active = sortState?.key === sortKey;
    const Icon = active ? sortState.direction === 'asc' ? ArrowUp : ArrowDown : ArrowDownUp;

    return <th aria-sort={active ? sortState.direction === 'asc' ? 'ascending' : 'descending' : 'none'} className={align === 'right' ? 'text-right' : undefined}>
        {onSort ? <button type="button" onClick={() => onSort(sortKey)} className={`inline-flex items-center gap-1.5 rounded-sm py-1 hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring ${align === 'right' ? 'justify-end' : 'justify-start'}`}>
            <span>{label}</span><Icon className={`size-3.5 ${active ? 'text-foreground' : 'text-muted-foreground'}`} aria-hidden="true" />
        </button> : label}
    </th>;
}

function MiniAreaMetric({ value, values, months, label, tone = 'info', suffix = '' }: { value: number; values: number[]; months: string[]; label: string; tone?: 'info' | 'success' | 'danger'; suffix?: string }) {
    const color = tone === 'success' ? 'var(--track-success)' : tone === 'danger' ? 'var(--status-danger)' : 'var(--status-info)';
    const series = months.map((_, index) => values[index] ?? 0);
    const data = series.map((point, index) => ({ month: series.length === 1 ? 2 : (index * 4) / (series.length - 1), monthLabel: formatMonth(months[index] ?? ''), value: point }));
    const maxValue = Math.max(1, ...series);

    return <div className="ml-auto flex w-[6.25rem] items-center justify-end gap-2">
        <span role="img" aria-label={`${label}, tren bulanan`} className="shrink-0">
            <AreaChart width={48} height={24} data={data} margin={{ top: 2, right: 1, bottom: 1, left: 1 }}>
                <XAxis hide dataKey="month" type="number" domain={[0, 4]} />
                <YAxis hide domain={[0, maxValue]} />
                <Area type="monotone" dataKey="value" stroke={color} fill={color} fillOpacity={0.16} strokeWidth={1.5} dot={data.length === 1 ? { r: 2, fill: color } : false} isAnimationActive={false} />
                <RechartsTooltip content={<MiniAreaTooltip metricLabel={label} suffix={suffix} />} allowEscapeViewBox={{ x: true, y: true }} />
            </AreaChart>
        </span>
        <span className="min-w-7 text-right">{value}{suffix}</span>
    </div>;
}

function MiniAreaTooltip({ active, payload, metricLabel, suffix }: { active?: boolean; payload?: { payload?: { monthLabel?: string; value?: number } }[]; metricLabel: string; suffix: string }) {
    const point = payload?.[0]?.payload;
    if (!active || !point) return null;

    return <div className="pointer-events-none whitespace-nowrap rounded-md border border-border bg-popover px-2 py-1 text-xs text-popover-foreground shadow-md">
        <div className="text-muted-foreground">{point.monthLabel}</div>
        <div className="font-medium">{metricLabel}: {point.value ?? 0}{suffix}</div>
    </div>;
}

function ReportMetric({
    label,
    value,
    tone = 'neutral',
}: {
    label: string;
    value: number | string;
    tone?: ReportTone;
}) {
    return (
        <div className="sim-metric min-w-0 p-3">
            <div className="text-xs text-muted-foreground">{label}</div>
            <div
                className={`mt-1 text-xl font-semibold tabular-nums ${toneText(tone)}`}
            >
                {value}
            </div>
        </div>
    );
}

function ReportField({
    label,
    children,
}: {
    label: string;
    children: ReactNode;
}) {
    return (
        <div className="grid gap-1 text-xs font-medium text-muted-foreground">
            <span>{label}</span>
            {children}
        </div>
    );
}

function ReportValue({ label, value }: { label: string; value: string }) {
    return (
        <div className="min-w-0">
            <div className="text-xs text-muted-foreground">{label}</div>
            <div className="mt-1 truncate">{value}</div>
        </div>
    );
}

function EmptyReport({ message }: { message: string }) {
    return (
        <div className="px-4 py-8 text-center text-sm text-muted-foreground">
            {message}
        </div>
    );
}

function toneText(tone: ReportTone) {
    return {
        neutral: 'text-foreground',
        info: 'text-[var(--status-info)]',
        success: 'text-[var(--track-success)]',
        warning: 'text-[var(--status-warning)]',
        danger: 'text-[var(--status-danger)]',
    }[tone];
}

function formatMonth(value: string) {
    const [year, month] = value.split('-');
    if (!year || !month) return value;

    return new Intl.DateTimeFormat('id-ID', { month: 'short', year: 'numeric' }).format(new Date(Number(year), Number(month) - 1, 1));
}

function covernoteStatusLabel(status: string) {
    return (
        {
            aktif: 'Aktif',
            mendekati_jatuh_tempo: 'Mendekati jatuh tempo',
            diperpanjang: 'Diperpanjang',
            diganti_sertifikat: 'Diganti sertifikat',
            kedaluwarsa: 'Kedaluwarsa',
            belum_ada: 'Belum ada covernote',
        }[status] ?? 'Status tidak diketahui'
    );
}

function exportTitle(type: ExportType) {
    return ({ overall: 'Preview ringkasan keseluruhan', debtors: 'Preview data debitur', branches: 'Preview rekap cabang', notaries: 'Preview rekap notaris', orders: 'Preview order aktif', stalled: 'Preview order tidak bergerak' })[type];
}

function ExportPreview({ type, summary, reportKpis, documentValidation, byBranch, byNotary, debtors, orders, stalledOrders, scopeLabel, filters }: { type: ExportType; summary: { total_orders: number; active_orders: number; completed_orders: number; risk_orders: number }; reportKpis: { completion_rate: number; validation_rate: number; covernote_attention: number; overdue_sla: number }; documentValidation: { final_validated: number; final_uploaded: number }; byBranch: { code: string; name: string; total_orders: number; completed_orders: number; active_orders?: number; risk_orders: number }[]; byNotary: { name: string; notary_id: number; legacy_id?: string | null; total_orders: number; completed_orders: number; active_orders?: number; risk_orders: number; branches?: string }[]; debtors: ReportDebtor[]; orders: { order_no: string; customer_name: string; no_rekening: string; branch: string | null; notary: string | null; status: string; risk_flag: boolean; created_at: string }[]; stalledOrders: { order_no: string; customer_name: string; branch: string | null; notary: string | null; updated_at: string }[]; scopeLabel: string; filters: { date_from: string; date_to: string } }) {
    const period = filters.date_from || filters.date_to ? `${filters.date_from || 'awal'} s.d. ${filters.date_to || 'sekarang'}` : 'Semua periode';
    if (type === 'overall') {
        const rows = [['Total order', summary.total_orders], ['Order aktif', summary.active_orders], ['Order selesai', summary.completed_orders], ['Order berisiko', summary.risk_orders], ['Rasio penyelesaian', `${reportKpis.completion_rate}%`], ['Dokumen final diunggah', documentValidation.final_uploaded], ['Dokumen final tervalidasi', documentValidation.final_validated], ['Covernote perhatian', reportKpis.covernote_attention], ['SLA terlambat', reportKpis.overdue_sla]];
        return <ExportTable title="Ringkasan keseluruhan" subtitle={`${scopeLabel} · ${period}`} headers={['Indikator', 'Nilai']} rows={rows} />;
    }
    if (type === 'debtors') {
        const rows = debtors.map((row) => [row.customer_name, row.no_rekening, row.status_kredit || '—', row.tgl_realisasi || '—', row.tgl_jatuh_tempo || '—', row.kolek ?? '—', row.branch || '—', row.notary || '—', row.order_no]);
        return <ExportTable title="Data debitur" subtitle={`${scopeLabel} · ${period} · Maksimal 25 baris pada preview`} headers={['Debitur', 'No. rekening', 'Status kredit', 'Realisasi', 'Jatuh tempo', 'Kolek', 'Cabang', 'Notaris', 'Order']} rows={rows} />;
    }
    if (type === 'orders') {
        const rows = orders.map((row) => [row.order_no, row.customer_name, row.no_rekening, row.branch || '—', row.notary || '—', row.status, row.risk_flag ? 'Ya' : 'Tidak', row.created_at]);
        return <ExportTable title="Order aktif" subtitle={`${scopeLabel} · ${period} · Maksimal 10 baris pada preview`} headers={['Nomor order', 'Debitur', 'No. rekening', 'Cabang', 'Notaris', 'Status', 'Risiko', 'Tanggal masuk']} rows={rows} />;
    }
    if (type === 'stalled') {
        const rows = stalledOrders.map((row) => [row.order_no, row.customer_name, row.branch || '—', row.notary || '—', row.updated_at]);
        return <ExportTable title="Order tidak bergerak" subtitle={`${scopeLabel} · ${period}`} headers={['Nomor order', 'Debitur', 'Cabang', 'Notaris', 'Terakhir diperbarui']} rows={rows} />;
    }
    const rows = type === 'branches' ? byBranch.map((row) => [row.name, row.total_orders, row.completed_orders, row.active_orders ?? row.total_orders - row.completed_orders, row.risk_orders, `${row.total_orders ? Math.round((row.completed_orders / row.total_orders) * 100) : 0}%`]) : byNotary.map((row) => [row.legacy_id || row.notary_id, row.name, row.branches ?? '—', row.total_orders, row.completed_orders, row.active_orders ?? row.total_orders - row.completed_orders, row.risk_orders, `${row.total_orders ? Math.round((row.completed_orders / row.total_orders) * 100) : 0}%`]);
    const headers = type === 'branches' ? ['Nama', 'Total order', 'Order selesai', 'Order aktif', 'Order berisiko', 'Rasio selesai'] : ['ID Notaris', 'Nama', 'Cabang rekanan', 'Total order', 'Order selesai', 'Order aktif', 'Order berisiko', 'Rasio selesai'];
    return <ExportTable title={type === 'branches' ? 'Rekap cabang' : 'Rekap notaris'} subtitle={`${scopeLabel} · ${period}`} headers={headers} rows={rows} />;
}

function ExportTable({ title, subtitle, headers, rows }: { title: string; subtitle: string; headers: string[]; rows: (string | number)[][] }) {
    return <div><div className="mb-3"><div className="text-lg font-semibold">{title}</div><div className="text-sm text-muted-foreground">{subtitle}</div></div><div className="overflow-x-auto"><table className="w-full min-w-[680px] text-left text-sm"><thead><tr className="border-b text-xs text-muted-foreground">{headers.map((header) => <th key={header} className="px-3 py-2 font-medium">{header}</th>)}</tr></thead><tbody>{rows.map((row, index) => <tr key={index} className="border-b last:border-0">{row.map((value, cellIndex) => <td key={cellIndex} className="px-3 py-2">{value}</td>)}</tr>)}</tbody></table>{rows.length === 0 && <div className="py-8 text-center text-sm text-muted-foreground">Belum ada data pada filter ini.</div>}</div></div>;
}

function printReport(title: string) {
    const content = document.getElementById('report-export-preview')?.innerHTML;
    if (!content) return;
    const printWindow = window.open('', '_blank', 'width=1200,height=800');
    if (!printWindow) return;
    printWindow.document.write(`<html><head><title>${title}</title><style>body{font-family:Arial,sans-serif;color:#111;padding:32px}table{border-collapse:collapse;width:100%}th,td{border-bottom:1px solid #ddd;padding:8px;text-align:left;font-size:12px}.text-muted-foreground{color:#666}.text-xl{font-size:20px}.text-lg{font-size:18px}.font-semibold{font-weight:600}.grid{display:grid;grid-template-columns:repeat(4,1fr);gap:12px}.rounded-md{border:1px solid #ddd;border-radius:6px;padding:12px}.mt-1{margin-top:4px}.mb-3{margin-bottom:12px}.space-y-4>*+*{margin-top:16px}</style></head><body>${content}</body></html>`);
    printWindow.document.close();
    printWindow.focus();
    window.setTimeout(() => printWindow.print(), 250);
}

ReportsIndex.layout = {
    breadcrumbs: [{ title: 'Laporan', href: '/reports' }],
};
