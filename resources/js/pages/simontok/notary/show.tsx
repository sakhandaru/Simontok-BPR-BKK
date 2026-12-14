import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    ArrowLeft,
    Check,
    ChevronDown,
    Clock3,
    Download,
    Eye,
    FileText,
    FileUp,
    Plus,
    Save,
    Send,
    X,
} from 'lucide-react';
import { FormEvent, useMemo, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { SimSelect } from '@/components/sim-select';
import { SimFileUpload } from '@/components/sim-file-upload';
import { SimStatusBadge, toneForStatus } from '@/components/sim-status-badge';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
    SheetTrigger,
} from '@/components/ui/sheet';

const todayInput = () => {
    const date = new Date();
    const localDate = new Date(date.getTime() - date.getTimezoneOffset() * 60_000);
    return localDate.toISOString().slice(0, 10);
};
const dateInput = (value: string | null | undefined) => value ? String(value).slice(0, 10) : '';

export default function NotaryOrdersShow({
    order,
    canReview,
    initialDocumentsComplete,
    canViewDocuments,
    canAddProgress,
    canSubmitFinal,
    canRequestAdditionalDocuments,
    canExtendCovernote,
    canValidateProgress,
    covernoteApprovalPending,
    paymentBlockers,
    agreement,
    stepFees,
}: {
    order: any;
    canReview: boolean;
    initialDocumentsComplete: boolean;
    canViewDocuments: boolean;
    canAddProgress: boolean;
    canSubmitFinal: boolean;
    canRequestAdditionalDocuments: boolean;
    canExtendCovernote: boolean;
    canValidateProgress: boolean;
    covernoteApprovalPending: boolean;
    paymentBlockers: string[];
    agreement: any | null;
    stepFees: any[];
}) {
    const [revisionOpen, setRevisionOpen] = useState(false);
    const [rejectOpen, setRejectOpen] = useState(false);
    const [evidencePreview, setEvidencePreview] = useState<any | null>(null);
    const [finalDocumentsPreview, setFinalDocumentsPreview] = useState<any[] | null>(null);
    const [paymentProofPreview, setPaymentProofPreview] = useState<any | null>(null);
    const [documentRequestOpen, setDocumentRequestOpen] = useState(false);
    const [acceptRequestOpen, setAcceptRequestOpen] = useState(false);
    const [covernoteOpen, setCovernoteOpen] = useState(false);
    const latestRejectedCovernoteExtension = (order.covernote_extensions ?? [])
        .filter((extension: any) => extension.status === 'ditolak')
        .sort((left: any, right: any) => String(right.created_at ?? '').localeCompare(String(left.created_at ?? '')))[0];
    const progressOptions = useMemo(() => Object.fromEntries(
        order.collaterals.flatMap((collateral: any) => (collateral.jobs ?? []).map((job: any) => {
            const savedSteps = stepFees
                .filter((fee: any) => Number(fee.order_collateral_job_id) === Number(job.id))
                .sort((left: any, right: any) => Number(left.sort_order ?? 0) - Number(right.sort_order ?? 0))
                .map((fee: any) => fee.step_name)
                .filter(Boolean);
            const fallbackSteps = job.job_type?.steps
                ?.filter((step: any) => step.is_active !== false)
                ?.sort((left: any, right: any) => Number(left.sort_order ?? 0) - Number(right.sort_order ?? 0))
                ?.map((step: any) => step.name) ?? [];
            return [job.id, savedSteps.length > 0 ? savedSteps : fallbackSteps];
        })),
    ), [order.collaterals, stepFees]);

    const revision = useForm({ order_collateral_id: '', alasan: '' });
    const reject = useForm({ reason: '' });
    const progress = useForm({
        order_collateral_id: String(order.collaterals[0]?.id ?? ''),
        order_collateral_job_id: String(order.collaterals[0]?.jobs?.[0]?.id ?? ''),
        status: '',
        catatan: '',
        kendala: '',
        evidence: null as File | null,
        final_documents: [] as File[],
    });
    const covernote = useForm({
        source: 'generate',
        issued_on: todayInput(),
        new_end: '',
        catatan: '',
        file: null as File | null,
    });
    const documentRequest = useForm({
        order_collateral_id: '',
        name: '',
        reason: '',
    });
    const acceptRequest = useForm({
        requests: [{ order_collateral_id: '', name: '', reason: '' }],
    });
    const selectedProgressSteps =
        progressOptions[progress.data.order_collateral_job_id] ?? [];
    const selectedCollateral = order.collaterals.find(
        (collateral: any) => String(collateral.id) === progress.data.order_collateral_id,
    );
    const completedProgressStepNames = new Set(
        (order.progress ?? [])
            .filter((item: any) =>
                String(item.order_collateral_job_id) === progress.data.order_collateral_job_id &&
                item.completed_at,
            )
            .map((item: any) => item.status),
    );
    const completedProgressStepCount = selectedProgressSteps.filter((step: string) => completedProgressStepNames.has(step)).length;
    const isFinalProgressStep =
        selectedProgressSteps.length > 0 &&
        progress.data.status ===
            selectedProgressSteps[selectedProgressSteps.length - 1];
    const missingInitialDocuments = order.collaterals.flatMap(
        (collateral: any) =>
            groupNotaryChecklistItems(collateral.checklists ?? [])
                .filter(
                    (checklist: any) =>
                        checklist.document_checklist?.is_active !== false &&
            checklist.is_required === true &&
                        (!checklist.is_checked || !checklist.order_document),
                )
                .map(
                    (checklist: any) =>
                        `${collateral.nama_agunan || collateral.job_type?.name || 'Agunan'} - ${checklist.document_checklist?.name ?? 'Dokumen checklist'}`,
                ),
    );

    const acceptDocuments = () => {
        router.post(
            `/notary/orders/${order.id}/accept-documents`,
            {},
            { preserveScroll: true },
        );
    };

    const submitAcceptRequest = (event: FormEvent) => {
        event.preventDefault();
        acceptRequest.post(`/notary/orders/${order.id}/accept-and-request-documents`, {
            preserveScroll: true,
            onSuccess: () => {
                acceptRequest.reset();
                setAcceptRequestOpen(false);
            },
        });
    };

    const submitRevision = (event: FormEvent) => {
        event.preventDefault();
        revision.post(`/notary/orders/${order.id}/request-revision`, {
            preserveScroll: true,
            onSuccess: () => revision.reset(),
        });
    };

    const submitReject = (event: FormEvent) => {
        event.preventDefault();
        reject.post(`/notary/orders/${order.id}/reject`, {
            preserveScroll: true,
            onSuccess: () => reject.reset(),
        });
    };

    const submitProgress = (event: FormEvent) => {
        event.preventDefault();
        progress.post(`/notary/orders/${order.id}/progress`, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () =>
                progress.reset(
                    'status',
                    'order_collateral_job_id',
                    'catatan',
                    'kendala',
                    'evidence',
                    'final_documents',
                ),
        });
    };

    const addFinalDocuments = (files: FileList | null) => {
        const selectedFiles = Array.from(files ?? []);
        const existingFiles = progress.data.final_documents;
        const newFiles = selectedFiles.filter(
            (file) =>
                !existingFiles.some(
                    (existingFile) =>
                        existingFile.name === file.name &&
                        existingFile.size === file.size &&
                        existingFile.lastModified === file.lastModified,
                ),
        );
        progress.setData('final_documents', [
            ...existingFiles,
            ...newFiles,
        ]);
    };

    const removeFinalDocument = (index: number) => {
        progress.setData(
            'final_documents',
            progress.data.final_documents.filter((_, fileIndex) => fileIndex !== index),
        );
    };
    const submitFinal = () =>
        router.post(
            `/notary/orders/${order.id}/documents/submit-final`,
            {},
            { preserveScroll: true },
        );
    const submitCovernote = (event: FormEvent) => {
        event.preventDefault();
        covernote.post(`/notary/orders/${order.id}/covernote-extensions`, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                covernote.reset();
                setCovernoteOpen(false);
            },
        });
    };
    const submitDocumentRequest = (event: FormEvent) => {
        event.preventDefault();
        documentRequest.post(`/notary/orders/${order.id}/document-requests`, {
            preserveScroll: true,
            onSuccess: () => {
                documentRequest.reset();
                setDocumentRequestOpen(false);
            },
        });
    };
    const supportingDocuments = order.documents.filter(
        (document: any) => document.document_type !== 'final',
    );

    return (
        <>
            <Head title={`Portal ${order.order_no}`} />
            <div className={`flex h-full flex-1 flex-col gap-4 p-4 md:gap-6 md:p-6 ${canAddProgress ? 'pb-20 md:pb-20 lg:pb-6' : ''}`}>
                {covernoteApprovalPending && (
                    <div className="rounded-lg border border-warning/40 bg-warning/10 p-4 text-sm">
                        <div className="flex items-start gap-3">
                            <Clock3 className="mt-0.5 size-5 shrink-0 text-amber-700 dark:text-amber-300" />
                            <div>
                                <p className="font-medium">Aktivitas pekerjaan dikunci sementara</p>
                                <p className="mt-1 text-muted-foreground">
                                    Covernote baru sedang menunggu approval Admin Legal. Pekerjaan dapat dilanjutkan setelah covernote disetujui.
                                </p>
                            </div>
                        </div>
                    </div>
                )}
                <div className="flex flex-col gap-3 md:flex-row md:items-start md:justify-between">
                    <div>
                        <div className="flex flex-wrap items-center gap-2">
                            <h1 className="text-xl font-semibold md:text-2xl">
                                {order.order_no}
                            </h1>
                            <SimStatusBadge
                                label={orderStatusLabel(order.status, order)}
                                tone={toneForStatus(orderStatusLabel(order.status, order))}
                            />
                        </div>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {order.customer_name} - {order.no_rekening}
                        </p>
                    </div>
                    <div className="grid grid-cols-2 gap-2 md:flex md:flex-wrap">
                        <NotaryActivityDrawer
                            order={order}
                            canValidateProgress={canValidateProgress}
                            onOpenEvidence={setEvidencePreview}
                            onOpenFinalDocuments={setFinalDocumentsPreview}
                        />
                        <Button
                            variant="outline"
                            asChild
                            className="w-full border-[var(--brand-yellow-start)] bg-[var(--brand-yellow-middle)] text-[var(--brand-blue)] hover:bg-[var(--brand-yellow-end)] hover:text-[var(--brand-blue)] md:w-auto"
                        >
                            <Link href="/notary/orders">
                                <ArrowLeft className="size-4" />
                                Kembali
                            </Link>
                        </Button>
                    </div>
                </div>

                <section className="sim-panel grid grid-cols-2 gap-3 p-3 md:grid-cols-3 md:gap-4 md:p-4">
                    <Info
                        label="Cabang"
                        value={`${order.branch?.code ?? ''} ${order.branch?.name ?? ''}`}
                    />
                    <Info label="Plafon" value={money(order.plafon)} />
                    <div className="col-span-2 md:col-span-1">
                        <Info
                            label="Tanggal mulai SLA"
                            value={dateOnly(order.tgl_masuk_notaris) || 'Menunggu persetujuan covernote'}
                        />
                    </div>
                </section>

                <section className="sim-panel overflow-hidden">
                    <div className="sim-panel-header">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <h2 className="font-medium">PKS notaris</h2>
                                <p className="mt-1 text-sm text-muted-foreground">Baca dan setujui PKS yang berlaku sebelum mengisi langkah dan biaya pekerjaan.</p>
                            </div>
                            {agreement && <span className="rounded-full border px-2.5 py-1 text-xs font-medium">Versi {agreement.version}</span>}
                        </div>
                    </div>
                    <div className="grid gap-4 p-4 md:grid-cols-[1fr_auto] md:items-center">
                        {agreement ? <>
                            <div className="flex items-start gap-3"><FileText className="mt-0.5 size-5 text-primary" /><div><div className="font-medium">{agreement.original_name}</div><div className="mt-1 text-sm text-muted-foreground">{agreement.agreement_type ?? 'Perjanjian'} · Nomor {agreement.pks_no ?? '-'} · Berlaku {dateOnly(agreement.pks_start)} - {dateOnly(agreement.pks_end)}</div>{agreement.acknowledged && <div className="mt-2 text-xs text-emerald-600">PKS disetujui pada {agreement.acknowledged_at}.</div>}</div></div>
                            <Button type="button" variant="outline" asChild><a href={`/notary/orders/${order.id}/agreement/preview`} target="_blank" rel="noreferrer"><Eye className="size-4" /> Buka preview</a></Button>
                        </> : <div className="rounded-md border border-amber-500/30 bg-amber-500/5 p-3 text-sm text-amber-700 dark:text-amber-300">PKS aktif belum tersedia. Hubungi Admin Legal sebelum melanjutkan.</div>}
                    </div>
                </section>

                {canViewDocuments && order.payment_request && (
                    <section className="sim-panel overflow-hidden">
                        <div className="sim-panel-header">
                            <h2 className="font-medium">Rincian tagihan</h2>
                            <p className="mt-1 text-sm text-muted-foreground">
                                Tagihan dibuat otomatis setelah seluruh dokumen final tervalidasi. Admin Legal memeriksa dan mencatat pembayaran.
                            </p>
                        </div>
                        <div className="grid gap-4 p-4">
                            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                <div>
                                    <div className="text-sm text-muted-foreground">Status pembayaran</div>
                                    <div className="mt-1">
                                        <SimStatusBadge
                                            label={paymentStatusLabel(order.payment_request.status)}
                                            tone={toneForStatus(statusValue(order.payment_request.status))}
                                        />
                                    </div>
                                </div>
                                <Info label="Total tagihan" value={money(order.payment_request.nominal)} />
                                <Info label="Skema pembayaran" value={order.payment_request.skema_pembayaran ?? order.skema_pembayaran} />
                                <Info label="Dibuat" value={dateOnly(order.payment_request.requested_at)} />
                            </div>
                            {paymentBlockers.length > 0 && statusValue(order.payment_request.status) !== 'dibayar' && (
                                <div className="rounded-md border border-amber-500/30 bg-amber-500/5 p-3 text-sm">
                                    <div className="font-medium">Pembayaran menunggu penyelesaian kendala</div>
                                    <ul className="mt-2 list-disc space-y-1 pl-5 text-muted-foreground">
                                        {paymentBlockers.map((item) => <li key={item}>{item}</li>)}
                                    </ul>
                                </div>
                            )}
                        </div>
                        {order.payment_request.payments?.length > 0 && (
                            <div className="border-t px-4 py-3">
                                <div className="font-medium">Bukti transaksi</div>
                                <div className="mt-3 divide-y rounded-md border">
                                    {order.payment_request.payments.map((payment: any) => (
                                        <div key={payment.id} className="flex flex-col gap-2 p-3 text-sm md:flex-row md:items-center md:justify-between">
                                            <div>
                                                <div>{dateOnly(payment.paid_at)} - {money(payment.nominal)}</div>
                                                <div className="text-muted-foreground">{payment.catatan ?? '-'}</div>
                                            </div>
                                            {payment.bukti_path && (
                                                <Button type="button" variant="outline" size="sm" onClick={() => setPaymentProofPreview(payment)}>
                                                    <Eye className="size-4" />Lihat bukti
                                                </Button>
                                            )}
                                        </div>
                                    ))}
                                </div>
                            </div>
                        )}
                    </section>
                )}

                {canReview && (
                    <>
                        <section className="sim-panel overflow-hidden">
                            <div className="sim-panel-header">
                                <h2 className="font-medium">
                                    Data dan dokumen untuk pemeriksaan
                                </h2>
                                <p className="mt-1 text-sm text-muted-foreground">
                                    Periksa data order, agunan, dan file sebelum
                                    menerima atau meminta perbaikan.
                                </p>
                            </div>
                            <div className="grid gap-4 p-4 md:grid-cols-2 lg:grid-cols-4">
                                <Info label="Nama nasabah" value={order.customer_name} />
                                <Info label="Nomor rekening" value={order.no_rekening} />
                                <Info label="Tanggal akad (realisasi)" value={dateOnly(order.tgl_realisasi) || 'Belum realisasi'} />
                                <Info label="Nominal pengikatan" value={money(order.nominal)} />
                                <Info label="Skema pembayaran" value={order.skema_pembayaran} />
                            </div>
                            <div className="divide-y border-t">
                                {order.collaterals.map((collateral: any) => (
                                    <div key={collateral.id} className="p-4">
                                        <div className="font-medium">
                                            {collateral.nama_agunan || 'Jenis agunan'}
                                            {collateral.agunan_id
                                                ? ` - ${collateral.agunan_id}`
                                                : ` - AGN-${collateral.id}`}
                                        </div>
                                        <p className="mt-1 text-sm text-muted-foreground">
                                            {collateral.deskripsi_agunan || '-'}
                                        </p>
                                        <div className="mt-3 space-y-2">
                                            {(collateral.jobs?.length ? collateral.jobs : [collateral]).map((job: any, index: number) => (
                                                <div key={job.id ?? index} className="rounded-md border bg-muted/20 p-3 text-sm">
                                                    <div className="font-medium">{job.job_type?.name ?? 'Pekerjaan'}</div>
                                                    <p className="mt-1 text-muted-foreground">{job.deskripsi_pekerjaan || 'Deskripsi pekerjaan belum diisi.'}</p>
                                                </div>
                                            ))}
                                        </div>
                                        <div className="mt-3 grid gap-2 md:grid-cols-2">
                                            {groupNotaryChecklistItems(collateral.checklists ?? [])
                                                .filter(
                                                    (checklist: any) =>
                                                        checklist.is_required === true ||
                                                        Boolean(checklist.order_document),
                                                )
                                                .map(
                                                (checklist: any) => (
                                                    <div
                                                        key={checklist.id}
                                                        className="rounded-md border p-3 text-sm"
                                                    >
                                                        {checklist.order_document && (
                                                            <a
                                                                href={`/notary/orders/${order.id}/documents/${checklist.order_document.id}/preview`}
                                                                target="_blank"
                                                                rel="noreferrer"
                                                                className="relative -mx-3 -mt-3 mb-3 block h-36 overflow-hidden border-b bg-muted/20"
                                                                aria-label={`Preview ${checklist.document_checklist?.name ?? 'dokumen checklist'}`}
                                                            >
                                                                <iframe
                                                                    src={`/notary/orders/${order.id}/documents/${checklist.order_document.id}/preview`}
                                                                    title={`Preview ${checklist.document_checklist?.name ?? 'dokumen checklist'}`}
                                                                    className="pointer-events-none h-full w-full bg-white"
                                                                />
                                                                <span className="absolute inset-x-0 bottom-0 bg-background/90 px-3 py-2 text-xs font-medium opacity-0 transition-opacity hover:opacity-100">
                                                                    Buka preview · {checklist.order_document.original_name}
                                                                </span>
                                                            </a>
                                                        )}
                                                        <div className="flex items-start gap-2">
                                                            <span
                                                                className={
                                                                    checklist.order_document
                                                                        ? 'flex size-5 shrink-0 items-center justify-center rounded bg-emerald-500 text-xs text-white'
                                                                        : 'flex size-5 shrink-0 items-center justify-center rounded border text-xs text-muted-foreground'
                                                                }
                                                            >
                                                                {checklist.order_document ? '✓' : ''}
                                                            </span>
                                                            <span className="font-medium">
                                                                {checklist.document_checklist?.name ?? 'Dokumen checklist'}
                                                            </span>
                                                        </div>
                                                        {checklist.order_document ? (
                                                            <div className="mt-2 truncate text-xs text-muted-foreground">
                                                                File: {checklist.order_document.display_name ?? checklist.order_document.original_name} · v{checklist.order_document.version} · {formatBytes(checklist.order_document.file_size)}
                                                            </div>
                                                        ) : (
                                                            <div className="mt-2 text-xs text-muted-foreground">
                                                                Belum tersedia
                                                            </div>
                                                        )}
                                                    </div>
                                                ),
                                                )}
                                        </div>
                                        {(collateral.documents ?? []).filter(
                                            (document: any) =>
                                                (document.document_type?.value ?? document.document_type) === 'lainnya',
                                        ).length > 0 && (
                                            <div className="mt-3 rounded-md border border-dashed p-3">
                                                <div className="text-sm font-medium">Dokumen pendukung</div>
                                                <div className="mt-2 grid gap-2 md:grid-cols-2">
                                                    {(collateral.documents ?? [])
                                                        .filter(
                                                            (document: any) =>
                                                                (document.document_type?.value ?? document.document_type) === 'lainnya',
                                                        )
                                                        .map((document: any) => (
                                                            <div
                                                                key={document.id}
                                                                className="group overflow-hidden rounded-md border bg-card text-sm"
                                                            >
                                                                <a
                                                                    href={`/notary/orders/${order.id}/documents/${document.id}/preview`}
                                                                    target="_blank"
                                                                    rel="noreferrer"
                                                                    className="relative block h-32 overflow-hidden border-b bg-muted/20"
                                                                    aria-label={`Preview ${document.display_name ?? document.original_name}`}
                                                                >
                                                                    <iframe
                                                                        src={`/notary/orders/${order.id}/documents/${document.id}/preview`}
                                                                        title={`Preview ${document.display_name ?? document.original_name}`}
                                                                        className="pointer-events-none h-full w-full bg-white"
                                                                    />
                                                                    <span className="absolute inset-x-0 bottom-0 bg-background/90 px-3 py-2 text-xs font-medium opacity-0 transition-opacity group-hover:opacity-100">
                                                                        <Eye className="mr-1 inline size-3.5" />Buka preview
                                                                    </span>
                                                                </a>
                                                                <div className="p-3">
                                                                    <div className="truncate font-medium">{document.display_name ?? document.original_name}</div>
                                                                    <div className="mt-1 text-xs text-muted-foreground">{formatBytes(document.file_size)}</div>
                                                                </div>
                                                            </div>
                                                        ))}
                                                </div>
                                            </div>
                                        )}
                                    </div>
                                ))}
                            </div>
                        </section>
                    <section className="sim-panel p-4">
                        <h2 className="font-medium">Verifikasi dokumen awal</h2>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Pilih keputusan setelah memeriksa data nasabah,
                            agunan, dan checklist dokumen.
                        </p>
                        {!initialDocumentsComplete && (
                            <div className="mt-4 rounded-md border border-amber-500/30 bg-amber-500/5 p-3 text-sm text-amber-700 dark:text-amber-300">
                                Dokumen awal belum lengkap. Anda dapat menerima order sambil meminta dokumen berikut dilengkapi:{' '}
                                {missingInitialDocuments.join(', ') || 'dokumen awal'}.
                            </div>
                        )}
                        <div className="mt-4 flex flex-wrap gap-2">
                            <Button
                                type="button"
                                onClick={acceptDocuments}
                                disabled={!initialDocumentsComplete}
                            >
                                <Check className="size-4" />
                                Terima
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                className="border-[var(--brand-yellow-start)] bg-[var(--brand-yellow-middle)] text-[var(--brand-blue)] hover:bg-[var(--brand-yellow-end)] hover:text-[var(--brand-blue)]"
                                onClick={() => setAcceptRequestOpen(true)}
                            >
                                <FileText className="size-4" />
                                Terima dan minta dokumen tambahan
                            </Button>
                            <Button
                                type="button"
                                variant="destructive"
                                className="ml-auto"
                                onClick={() => setRejectOpen(!rejectOpen)}
                            >
                                <X className="size-4" />
                                Tolak order
                            </Button>
                        </div>

                        {rejectOpen && (
                            <form
                                onSubmit={submitReject}
                                className="mt-4 grid gap-3 border-t pt-4"
                            >
                                <div className="grid gap-2">
                                    <Label>Alasan penolakan</Label>
                                    <textarea
                                        className="min-h-24 rounded-md border bg-background px-3 py-2 text-sm"
                                        value={reject.data.reason}
                                        onChange={(e) =>
                                            reject.setData(
                                                'reason',
                                                e.target.value,
                                            )
                                        }
                                    />
                                    <InputError
                                        message={reject.errors.reason}
                                    />
                                </div>
                                <Button
                                    className="w-fit"
                                    variant="destructive"
                                    disabled={reject.processing}
                                >
                                    Tolak order
                                </Button>
                            </form>
                        )}
                        </section>
                    <Dialog open={acceptRequestOpen} onOpenChange={setAcceptRequestOpen}>
                        <DialogContent className="max-h-[calc(100dvh-2rem)] overflow-y-auto sm:max-w-xl">
                            <DialogHeader>
                                <DialogTitle>Terima dan minta dokumen tambahan</DialogTitle>
                                <DialogDescription>
                                    Order akan diterima dan Admin Legal akan menerima daftar dokumen yang perlu dilengkapi.
                                </DialogDescription>
                            </DialogHeader>
                            <form onSubmit={submitAcceptRequest} className="grid gap-4">
                                {acceptRequest.data.requests.map((item, index) => (
                                    <div key={index} className="grid gap-3 rounded-md border p-3">
                                        <div className="flex items-center justify-between gap-2">
                                            <div className="text-sm font-medium">Dokumen {index + 1}</div>
                                            {acceptRequest.data.requests.length > 1 && (
                                                <Button type="button" variant="ghost" size="sm" onClick={() => acceptRequest.setData('requests', acceptRequest.data.requests.filter((_, itemIndex) => itemIndex !== index))}>
                                                    <X className="size-4" />Hapus
                                                </Button>
                                            )}
                                        </div>
                                        <div className="grid gap-2">
                                            <Label>Agunan (opsional)</Label>
                                            <SimSelect
                                                value={item.order_collateral_id}
                                                onChange={(value) => acceptRequest.setData('requests', acceptRequest.data.requests.map((requestItem, itemIndex) => itemIndex === index ? { ...requestItem, order_collateral_id: value } : requestItem))}
                                                options={order.collaterals.map((collateral: any) => ({ value: String(collateral.id), label: `${collateral.nama_agunan || 'Jenis agunan'} - ${collateral.agunan_id || `AGN-${collateral.id}`} - ${collateral.deskripsi_agunan || 'Tanpa deskripsi'}` }))}
                                                placeholder="Pilih agunan"
                                            />
                                        </div>
                                        <div className="grid gap-2">
                                            <Label>Nama dokumen</Label>
                                            <Input value={item.name} onChange={(event) => acceptRequest.setData('requests', acceptRequest.data.requests.map((requestItem, itemIndex) => itemIndex === index ? { ...requestItem, name: event.target.value } : requestItem))} placeholder="Contoh: Surat kuasa" />
                                            <InputError message={(acceptRequest.errors as any)[`requests.${index}.name`]} />
                                        </div>
                                        <div className="grid gap-2">
                                            <Label>Alasan/keterangan (opsional)</Label>
                                            <Input value={item.reason} onChange={(event) => acceptRequest.setData('requests', acceptRequest.data.requests.map((requestItem, itemIndex) => itemIndex === index ? { ...requestItem, reason: event.target.value } : requestItem))} placeholder="Tambahkan keterangan jika diperlukan" />
                                            <InputError message={(acceptRequest.errors as any)[`requests.${index}.reason`]} />
                                        </div>
                                    </div>
                                ))}
                                <Button type="button" variant="outline" className="w-fit" onClick={() => acceptRequest.setData('requests', [...acceptRequest.data.requests, { order_collateral_id: '', name: '', reason: '' }])}>
                                    <Plus className="size-4" />Tambah dokumen
                                </Button>
                                <InputError message={acceptRequest.errors.requests} />
                                <div className="flex justify-end gap-2">
                                    <Button type="button" variant="outline" onClick={() => setAcceptRequestOpen(false)}>Batal</Button>
                                    <Button disabled={acceptRequest.processing}><Check className="size-4" />Terima dan kirim permintaan</Button>
                                </div>
                            </form>
                        </DialogContent>
                    </Dialog>
                    </>
                )}

                {canViewDocuments &&
                    ((canRequestAdditionalDocuments && (order.document_requests?.length ?? 0) > 0) ||
                        (Boolean(latestRejectedCovernoteExtension) && canExtendCovernote) ||
                        (!canAddProgress && (canRequestAdditionalDocuments || canExtendCovernote))) && (
                    <section className="sim-panel space-y-4 p-4">
                        {!canAddProgress && (
                            <div className="flex flex-wrap gap-2">
                                {canRequestAdditionalDocuments && (
                                    <Button type="button" variant="outline" className="border-[var(--brand-yellow-start)] bg-[var(--brand-yellow-middle)] text-[var(--brand-blue)] hover:bg-[var(--brand-yellow-end)] hover:text-[var(--brand-blue)]" onClick={() => setDocumentRequestOpen(true)}>
                                        <FileText className="size-4" />
                                        Minta dokumen tambahan
                                    </Button>
                                )}
                                {canExtendCovernote && (
                                    <Button type="button" variant="outline" className="border-[var(--brand-yellow-start)] bg-[var(--brand-yellow-middle)] text-[var(--brand-blue)] hover:bg-[var(--brand-yellow-end)] hover:text-[var(--brand-blue)]" onClick={() => setCovernoteOpen(true)}>
                                        <Save className="size-4" />
                                        Perpanjang covernote
                                    </Button>
                                )}
                            </div>
                        )}
                        {latestRejectedCovernoteExtension && canExtendCovernote && (
                            <div className="rounded-md border border-destructive/40 bg-destructive/5 p-3 text-sm">
                                <div className="flex flex-wrap items-center gap-2 font-medium text-destructive">
                                    <SimStatusBadge label="Ditolak Admin Legal" tone="danger" />
                                    <span>Perpanjangan sebelumnya perlu diperbaiki.</span>
                                </div>
                                <p className="mt-2 text-foreground">
                                    Alasan Admin Legal: {latestRejectedCovernoteExtension.rejection_reason || 'Admin Legal meminta perbaikan data atau dokumen.'}
                                </p>
                            </div>
                        )}
                        {canRequestAdditionalDocuments && order.document_requests?.length > 0 && (
                            <div className="divide-y rounded-md border">
                                {order.document_requests.map((item: any) => (
                                    <div key={item.id} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm">
                                        <span>{item.name} - {item.reason}</span>
                                        <SimStatusBadge
                                            label={item.status === 'diunggah' ? 'Dokumen tersedia' : 'Menunggu Admin Legal'}
                                            tone={item.status === 'diunggah' ? 'success' : 'warning'}
                                        />
                                    </div>
                                ))}
                            </div>
                        )}
                    </section>

                )}

                {(order.covernote_extensions ?? []).length > 0 && (
                    <section className="sim-panel">
                        <div className="sim-panel-header">
                            <div className="sim-panel-title">Riwayat perpanjangan covernote</div>
                            <p className="sim-panel-subtitle">Setiap pengajuan tersimpan pada arsip order, termasuk yang ditolak.</p>
                        </div>
                        <div className="divide-y">
                            {[...order.covernote_extensions]
                                .sort((left: any, right: any) => String(right.created_at ?? '').localeCompare(String(left.created_at ?? '')))
                                .map((extension: any) => (
                                    <div key={extension.id} className="flex flex-wrap items-center justify-between gap-3 p-4 text-sm">
                                        <div>
                                            <div className="font-medium">Diajukan {dateOnly(extension.created_at)} · berlaku sampai {dateOnly(extension.new_end)}</div>
                                            <div className="mt-1 text-muted-foreground">Tanggal penerbitan {dateOnly(extension.issued_on)} · {extension.source === 'generate' ? 'Dibuat oleh sistem' : 'PDF diunggah'}{extension.catatan ? ` · ${extension.catatan}` : ''}</div>
                                            {extension.rejection_reason && <div className="mt-1 text-destructive">Alasan pengembalian: {extension.rejection_reason}</div>}
                                        </div>
                                        <div className="flex items-center gap-2">
                                            <SimStatusBadge label={extension.status === 'disetujui' ? 'Disetujui' : extension.status === 'ditolak' ? 'Ditolak' : 'Menunggu approval'} tone={extension.status === 'disetujui' ? 'success' : extension.status === 'ditolak' ? 'danger' : 'warning'} />
                                            {extension.file_path && <Button type="button" variant="outline" size="sm" asChild><a href={`/notary/orders/${order.id}/covernote-extensions/${extension.id}/preview`} target="_blank" rel="noreferrer"><Eye className="size-4" />Preview</a></Button>}
                                        </div>
                                    </div>
                                ))}
                        </div>
                    </section>
                )}

                <Dialog open={documentRequestOpen} onOpenChange={setDocumentRequestOpen}>
                    <DialogContent className="max-h-[calc(100dvh-2rem)] overflow-y-auto sm:max-w-xl">
                        <DialogHeader>
                            <DialogTitle>Minta dokumen tambahan</DialogTitle>
                            <DialogDescription>
                                Ajukan dokumen yang perlu dilengkapi Admin Legal.
                            </DialogDescription>
                        </DialogHeader>
                        <form onSubmit={submitDocumentRequest} className="grid gap-4">
                            <div className="grid gap-2">
                                <Label>Agunan (opsional)</Label>
                                <SimSelect
                                    value={documentRequest.data.order_collateral_id}
                                    onChange={(value) => documentRequest.setData('order_collateral_id', value)}
                                    options={order.collaterals.map((item: any) => ({
                                        value: String(item.id),
                                        label: `${item.nama_agunan || 'Jenis agunan'} - ${item.agunan_id || `AGN-${item.id}`} - ${item.deskripsi_agunan || 'Tanpa deskripsi'}`,
                                    }))}
                                    placeholder="Pilih agunan"
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="requested-document-name">Nama dokumen</Label>
                                <Input
                                    id="requested-document-name"
                                    value={documentRequest.data.name}
                                    onChange={(event) => documentRequest.setData('name', event.target.value)}
                                    placeholder="Contoh: Surat kuasa"
                                />
                                <InputError message={documentRequest.errors.name} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="requested-document-reason">Alasan/keterangan</Label>
                                <Input
                                    id="requested-document-reason"
                                    value={documentRequest.data.reason}
                                    onChange={(event) => documentRequest.setData('reason', event.target.value)}
                                    placeholder="Jelaskan dokumen yang perlu dilengkapi"
                                />
                                <InputError message={documentRequest.errors.reason} />
                            </div>
                            <div className="flex justify-end gap-2">
                                <Button type="button" variant="outline" onClick={() => setDocumentRequestOpen(false)}>Batal</Button>
                                <Button disabled={documentRequest.processing}>
                                    <Send className="size-4" />
                                    Kirim permintaan
                                </Button>
                            </div>
                        </form>
                    </DialogContent>
                </Dialog>

                <Dialog open={covernoteOpen} onOpenChange={setCovernoteOpen}>
                    <DialogContent className="max-h-[calc(100dvh-2rem)] overflow-y-auto sm:max-w-xl">
                        <DialogHeader>
                            <DialogTitle>Perpanjang covernote</DialogTitle>
                            <DialogDescription>
                                Perpanjangan berlaku untuk seluruh order. Masa berlaku saat ini sampai {dateOnly(order.covernote_end) || '-'}.
                            </DialogDescription>
                        </DialogHeader>
                        <form onSubmit={submitCovernote} className="grid gap-4">
                            <div className="grid gap-2">
                                <Label>Cara membuat covernote</Label>
                                <div className="flex flex-wrap gap-2">
                                    <Button type="button" variant={covernote.data.source === 'upload' ? 'default' : 'outline'} onClick={() => covernote.setData('source', 'upload')}>Upload covernote biasa</Button>
                                    <Button type="button" variant={covernote.data.source === 'generate' ? 'default' : 'outline'} onClick={() => covernote.setData('source', 'generate')}>Generate covernote</Button>
                                </div>
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="covernote-issued-on">Tanggal penerbitan perpanjangan</Label>
                                {covernote.data.source === 'generate' ? (
                                    <div className="flex h-10 items-center rounded-md border bg-muted/40 px-3 text-sm">{dateOnly(covernote.data.issued_on)}</div>
                                ) : (
                                    <Input id="covernote-issued-on" type="date" value={covernote.data.issued_on} onChange={(event) => covernote.setData('issued_on', event.target.value)} />
                                )}
                                <InputError message={covernote.errors.issued_on} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="covernote-new-end">Tanggal jatuh tempo baru</Label>
                                <Input
                                    id="covernote-new-end"
                                    type="date"
                                    min={dateInput(order.covernote_end)}
                                    value={covernote.data.new_end}
                                    onChange={(event) => covernote.setData('new_end', event.target.value)}
                                />
                                <InputError message={covernote.errors.new_end} />
                            </div>
                            <div className="grid gap-2">
                                    <Label htmlFor="covernote-extension-note">Catatan (opsional)</Label>
                                <textarea
                                    id="covernote-extension-note"
                                    className="min-h-20 rounded-md border bg-background px-3 py-2 text-sm"
                                    value={covernote.data.catatan}
                                    onChange={(event) => covernote.setData('catatan', event.target.value)}
                                    placeholder="Catatan perpanjangan"
                                />
                                <InputError message={covernote.errors.catatan} />
                            </div>
                            {covernote.data.source === 'upload' && <div className="grid gap-2">
                                <SimFileUpload
                                    value={covernote.data.file}
                                    onChange={(file) => covernote.setData('file', file)}
                                    label="Pilih covernote PDF"
                                />
                                <InputError message={covernote.errors.file} />
                            </div>}
                            <div className="flex justify-end gap-2">
                                <Button type="button" variant="outline" onClick={() => setCovernoteOpen(false)}>Batal</Button>
                                <Button disabled={covernote.processing || !covernote.data.new_end || (covernote.data.source === 'upload' && !covernote.data.file)}>
                                    <Save className="size-4" />
                                    Ajukan perpanjangan
                                </Button>
                            </div>
                        </form>
                    </DialogContent>
                </Dialog>

                {canViewDocuments && canAddProgress && (
                    <form onSubmit={submitProgress} className="sim-panel p-4">
                        <h2 className="font-medium">Tambah progres</h2>
                        <div className="mt-4 grid gap-4 md:grid-cols-2">
                            <div className="grid gap-2">
                                <Label>Agunan</Label>
                                <SimSelect
                                    value={progress.data.order_collateral_id}
                                    onChange={(value) => {
                                        const collateral = order.collaterals.find((item: any) => String(item.id) === value);
                                        progress.setData((data) => ({
                                            ...data,
                                            order_collateral_id: value,
                                            order_collateral_job_id: String(collateral?.jobs?.[0]?.id ?? ''),
                                            status: '',
                                        }));
                                    }}
                                    options={order.collaterals.map((collateral: any) => ({
                                        value: String(collateral.id),
                                        label: `${collateral.nama_agunan || 'Jenis agunan'} - ${collateral.agunan_id || collateral.id}`,
                                    }))}
                                    placeholder="Pilih agunan"
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label>Pekerjaan</Label>
                                <SimSelect
                                    value={progress.data.order_collateral_job_id}
                                    onChange={(value) => progress.setData((data) => ({
                                        ...data,
                                        order_collateral_job_id: value,
                                        status: '',
                                    }))}
                                    options={(selectedCollateral?.jobs ?? []).map((job: any) => ({
                                        value: String(job.id),
                                        label: job.job_type?.name ?? `Pekerjaan ${job.id}`,
                                    }))}
                                    placeholder="Pilih pekerjaan"
                                />
                                <InputError message={progress.errors.order_collateral_job_id} />
                            </div>
                            <fieldset className="grid gap-2 md:col-span-2">
                                <legend className="mb-1 text-sm font-medium">Langkah</legend>
                                <p className="text-sm text-muted-foreground">Pilih langkah berikutnya sesuai urutan. Langkah yang sudah tercatat dapat dipilih untuk diperbarui.</p>
                                {selectedProgressSteps.length > 0 ? (
                                    <div className="flex flex-wrap gap-2">
                                        {selectedProgressSteps.map((step: string, index: number) => {
                                            const isCompleted = completedProgressStepNames.has(step);
                                            const isNextStep = index === completedProgressStepCount;
                                            const isFinalStep = index === selectedProgressSteps.length - 1;
                                            const isFinalReupload = isFinalStep && completedProgressStepCount >= selectedProgressSteps.length - 1;
                                            const isAvailable = isCompleted || isNextStep || isFinalReupload;
                                            const isSelected = progress.data.status === step;
                                            const stateLabel = isCompleted
                                                ? 'Sudah tercatat'
                                                : isNextStep
                                                    ? isFinalStep
                                                        ? 'Langkah berikutnya · dokumen final wajib'
                                                        : 'Langkah berikutnya'
                                                    : isFinalReupload
                                                        ? 'Langkah terakhir · dokumen final wajib'
                                                        : 'Selesaikan langkah sebelumnya';

                                            return (
                                                <label
                                                    key={`${index}-${step}`}
                                                    className={`flex min-h-14 min-w-full items-center gap-2.5 rounded-md border px-3 py-2 transition-colors sm:min-w-[220px] sm:max-w-sm sm:flex-1 ${
                                                        !isAvailable
                                                            ? 'cursor-not-allowed bg-muted/30 text-muted-foreground opacity-70'
                                                            : isSelected
                                                                ? 'cursor-pointer border-primary bg-primary/5 ring-1 ring-primary'
                                                                : 'cursor-pointer bg-background hover:border-primary/50 hover:bg-muted/30'
                                                    }`}
                                                >
                                                    <input
                                                        type="radio"
                                                        name="progress-step"
                                                        value={step}
                                                        checked={isSelected}
                                                        disabled={!isAvailable}
                                                        onChange={() => progress.setData('status', step)}
                                                        className="size-4 shrink-0 accent-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                                                    />
                                                    <span className="min-w-0">
                                                        <span className="block truncate text-sm font-medium" title={`${index + 1}. ${step}`}>{index + 1}. {step}</span>
                                                        <span className={`block truncate text-xs ${isSelected ? 'text-primary' : 'text-muted-foreground'}`} title={stateLabel}>{stateLabel}</span>
                                                    </span>
                                                    {isCompleted && (
                                                        <span
                                                            className="ml-auto flex size-5 shrink-0 items-center justify-center rounded-full bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300"
                                                            aria-label="Langkah sudah selesai"
                                                        >
                                                            <Check className="size-3.5" />
                                                        </span>
                                                    )}
                                                </label>
                                            );
                                        })}
                                    </div>
                                ) : (
                                    <p className="rounded-md border border-dashed p-3 text-sm text-muted-foreground">Langkah pekerjaan belum tersedia.</p>
                                )}
                                <InputError message={progress.errors.status} />
                            </fieldset>
                            <div className="grid gap-4 md:col-span-2 lg:grid-cols-3">
                                <div className="grid content-start gap-2">
                                    <Label>Catatan progres (opsional)</Label>
                                    <textarea
                                        className="min-h-24 rounded-md border bg-background px-3 py-2 text-sm lg:min-h-32"
                                        value={progress.data.catatan}
                                        placeholder="Tambahkan keterangan jika diperlukan"
                                        onChange={(e) =>
                                            progress.setData(
                                                'catatan',
                                                e.target.value,
                                            )
                                        }
                                    />
                                    <InputError message={progress.errors.catatan} />
                                </div>
                                <div className="grid content-start gap-2">
                                    <Label>Kendala (opsional)</Label>
                                    <textarea
                                        className="min-h-24 rounded-md border bg-background px-3 py-2 text-sm lg:min-h-32"
                                        value={progress.data.kendala}
                                        placeholder="Tuliskan kendala yang menghambat pekerjaan"
                                        onChange={(e) =>
                                            progress.setData('kendala', e.target.value)
                                        }
                                    />
                                    <InputError message={progress.errors.kendala} />
                                </div>
                                <div className="grid content-start gap-2">
                                    <Label>Bukti pendukung (opsional)</Label>
                                    <SimFileUpload
                                        className="flex min-h-24 flex-col justify-center lg:min-h-32"
                                        value={progress.data.evidence}
                                        accept="application/pdf,image/*"
                                        onChange={(file) =>
                                            progress.setData('evidence', file)
                                        }
                                        label="Pilih bukti progres"
                                    />
                                </div>
                            </div>
                            {isFinalProgressStep && (
                                <div className="grid gap-2 md:col-span-2">
                                    <Label htmlFor="final-documents">
                                        Dokumen final wajib
                                    </Label>
                                    <label
                                        htmlFor="final-documents"
                                        className="flex min-h-16 cursor-pointer items-center gap-3 rounded-md border border-dashed border-input bg-muted/20 px-3 py-2.5 transition-colors hover:border-ring hover:bg-accent/40"
                                    >
                                        <span className="flex size-8 shrink-0 items-center justify-center rounded-md border bg-background text-muted-foreground">
                                            <FileUp className="size-4" />
                                        </span>
                                        <span className="min-w-0 flex-1 text-sm">
                                            <span className="block font-medium">
                                                Tambah dokumen final
                                            </span>
                                            <span className="block text-xs text-muted-foreground">
                                                PDF, maksimal 10 MB per file ·
                                                bisa ditambahkan bertahap
                                            </span>
                                        </span>
                                        <Input
                                            id="final-documents"
                                            type="file"
                                            accept="application/pdf"
                                            multiple
                                            className="sr-only"
                                            onChange={(event) => {
                                                addFinalDocuments(
                                                    event.target.files,
                                                );
                                                event.currentTarget.value = '';
                                            }}
                                        />
                                    </label>
                                    <p className="text-xs text-muted-foreground">
                                        Pilih satu atau beberapa PDF. Minimal
                                        satu dokumen wajib diunggah untuk
                                        menyelesaikan langkah terakhir.
                                    </p>
                                    {progress.data.final_documents.length >
                                        0 && (
                                        <div className="rounded-md border bg-muted/20 p-3 text-sm">
                                            <div className="font-medium">
                                                {progress.data.final_documents.length}{' '}
                                                dokumen dipilih
                                            </div>
                                            <ul className="mt-2 space-y-1 text-xs text-muted-foreground">
                                                {progress.data.final_documents.map(
                                                    (file, index) => (
                                                        <li
                                                            key={`${file.name}-${file.size}`}
                                                            className="flex items-center gap-2"
                                                        >
                                                            <span className="min-w-0 flex-1 truncate">
                                                                {file.name}
                                                            </span>
                                                            <button
                                                                type="button"
                                                                className="rounded p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                                                                aria-label={`Hapus ${file.name}`}
                                                                onClick={() =>
                                                                    removeFinalDocument(
                                                                        index,
                                                                    )
                                                                }
                                                            >
                                                                <X className="size-3.5" />
                                                            </button>
                                                        </li>
                                                    ),
                                                )}
                                            </ul>
                                        </div>
                                    )}
                                    <InputError
                                        message={
                                            progress.errors.final_documents
                                        }
                                    />
                                </div>
                            )}
                        </div>
                        <div className="mt-4 flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                            <div className="grid w-full gap-2 lg:w-auto lg:flex lg:flex-wrap">
                                {canViewDocuments && canRequestAdditionalDocuments && (
                                    <Button type="button" variant="outline" className="w-full border-[var(--brand-yellow-start)] bg-[var(--brand-yellow-middle)] text-[var(--brand-blue)] hover:bg-[var(--brand-yellow-end)] hover:text-[var(--brand-blue)] lg:w-auto" onClick={() => setDocumentRequestOpen(true)}>
                                        <FileText className="size-4" />
                                        Minta dokumen tambahan
                                    </Button>
                                )}
                                {canViewDocuments && canExtendCovernote && (
                                    <Button type="button" variant="outline" className="w-full border-[var(--brand-yellow-start)] bg-[var(--brand-yellow-middle)] text-[var(--brand-blue)] hover:bg-[var(--brand-yellow-end)] hover:text-[var(--brand-blue)] lg:w-auto" onClick={() => setCovernoteOpen(true)}>
                                        <Save className="size-4" />
                                        Perpanjang covernote
                                    </Button>
                                )}
                            </div>
                            <Button className="hidden w-full lg:inline-flex lg:w-auto" disabled={progress.processing}>
                                <Save className="size-4" />
                                Simpan progres
                            </Button>
                        </div>
                        <div className="fixed inset-x-0 bottom-24 z-40 border-t bg-background/95 p-3 shadow-lg backdrop-blur lg:hidden">
                            <Button className="min-h-12 w-full" disabled={progress.processing}>
                                <Save className="size-4" />
                                Simpan progres
                            </Button>
                        </div>
                    </form>
                )}

                {canViewDocuments && (
                    <details open className="sim-panel group overflow-hidden">
                        <summary className="sim-panel-header flex cursor-pointer list-none items-start justify-between gap-4 [&::-webkit-details-marker]:hidden">
                            <div>
                                <h2 className="font-medium">Dokumen pendukung</h2>
                                <p className="mt-1 text-sm text-muted-foreground">
                                    Preview dokumen awal dan dokumen pendukung
                                    pada order ini. Dokumen final direview dari
                                    progres Selesai.
                                </p>
                            </div>
                            <ChevronDown className="mt-0.5 size-5 shrink-0 text-muted-foreground transition-transform group-open:rotate-180" />
                        </summary>
                        <div className="p-3 md:p-4">
                            {supportingDocuments.length === 0 ? (
                                <div className="px-1 py-8 text-center text-sm text-muted-foreground">
                                    Belum ada dokumen.
                                </div>
                            ) : (
                                <>
                                    <div className="grid grid-cols-2 gap-2 md:hidden">
                                        {supportingDocuments.map((document: any) => {
                                            const documentName =
                                                document.display_name ||
                                                checklistNameForDocument(order, document.id) ||
                                                documentTypeLabel(document.document_type);
                                            const previewUrl = `/notary/orders/${order.id}/documents/${document.id}/preview`;
                                            const thumbnailUrl = `${previewUrl}#toolbar=0&view=Fit`;
                                            const downloadUrl = `/notary/orders/${order.id}/documents/${document.id}/download`;

                                            return (
                                                <article key={`mobile-${document.id}`} className="flex min-w-0 flex-col overflow-hidden rounded-md border bg-card">
                                                    <a href={previewUrl} target="_blank" rel="noreferrer" className="relative block h-28 overflow-hidden border-b bg-muted/20" aria-label={`Buka preview ${documentName}`}>
                                                        <iframe src={thumbnailUrl} title={`Preview ${documentName}`} className="pointer-events-none h-full w-full bg-white" />
                                                        <span className="absolute inset-x-0 bottom-0 flex items-center gap-1.5 bg-background/90 px-2 py-1.5 text-[11px] font-medium">
                                                            <Eye className="size-3.5 shrink-0" />
                                                            <span className="truncate">Buka preview</span>
                                                        </span>
                                                    </a>
                                                    <div className="space-y-2 p-2.5">
                                                        <div className="flex min-w-0 items-start gap-2">
                                                            <FileText className="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                                                            <div className="min-w-0">
                                                                <h3 className="truncate text-xs font-medium" title={documentName}>{documentName}</h3>
                                                                <p className="mt-0.5 text-[11px] text-muted-foreground">{document.document_type === 'lainnya' ? 'Dokumen susulan' : documentTypeLabel(document.document_type)}</p>
                                                            </div>
                                                        </div>
                                                        <div className="grid gap-1 text-[11px]">
                                                            <div>
                                                                <div className="text-muted-foreground">Agunan</div>
                                                                <div className="mt-0.5 truncate">{document.collateral?.job_type?.name ?? '-'}</div>
                                                            </div>
                                                            <div>
                                                                <div className="text-muted-foreground">Versi / ukuran</div>
                                                                <div className="mt-0.5">v{document.version} · {formatBytes(document.file_size)}</div>
                                                            </div>
                                                        </div>
                                                        <div className="flex items-center justify-between gap-1.5 border-t pt-2 text-[11px] text-muted-foreground">
                                                            <span className="truncate">{document.uploader?.name ?? 'Notaris'} · {formatTimelineDate(document.created_at)}</span>
                                                            <a href={downloadUrl} className="sim-icon-button min-h-11 min-w-11" aria-label={`Unduh ${documentName}`} title={`Unduh ${documentName}`}>
                                                                <Download className="size-4" />
                                                            </a>
                                                        </div>
                                                    </div>
                                                </article>
                                            );
                                        })}
                                    </div>
                                    <div className="hidden gap-4 md:grid md:grid-cols-2 xl:grid-cols-3">
                                    {supportingDocuments.map((document: any) => {
                                        const documentName =
                                            document.display_name ||
                                            checklistNameForDocument(
                                                order,
                                                document.id,
                                            ) ||
                                            documentTypeLabel(
                                                document.document_type,
                                            );
                                        const previewUrl = `/notary/orders/${order.id}/documents/${document.id}/preview`;
                                        const thumbnailUrl = `${previewUrl}#toolbar=0&view=Fit`;
                                        const downloadUrl = `/notary/orders/${order.id}/documents/${document.id}/download`;

                                        return (
                                            <article
                                                key={document.id}
                                                className="group overflow-hidden rounded-md border border-border bg-card"
                                            >
                                                <a
                                                    href={previewUrl}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="relative block h-44 overflow-hidden border-b border-border bg-muted/20"
                                                    aria-label={`Preview ${documentName}`}
                                                >
                                                    <iframe
                                                        src={thumbnailUrl}
                                                        title={`Preview ${documentName}`}
                                                        className="pointer-events-none h-full w-full bg-white"
                                                    />
                                                    <span className="absolute inset-x-0 bottom-0 flex items-center justify-between bg-background/90 px-3 py-2 text-xs font-medium text-foreground opacity-0 transition-opacity group-hover:opacity-100">
                                                        <span className="inline-flex items-center gap-1.5">
                                                            <Eye className="size-3.5" />
                                                            Buka preview
                                                        </span>
                                                        <span>
                                                            {
                                                                document.original_name
                                                            }
                                                        </span>
                                                    </span>
                                                </a>
                                                <div className="space-y-3 p-3.5">
                                                    <div className="flex items-start justify-between gap-3">
                                                        <div className="flex min-w-0 items-start gap-2.5">
                                                            <FileText className="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                                                            <div className="min-w-0">
                                                                <h3
                                                                    className="truncate font-medium"
                                                                    title={
                                                                        documentName
                                                                    }
                                                                >
                                                                    {
                                                                        documentName
                                                                    }
                                                                </h3>
                                                                <p className="mt-0.5 text-xs text-muted-foreground">
                                                                    {document.document_type ===
                                                                    'lainnya'
                                                                        ? 'Dokumen susulan'
                                                                        : documentTypeLabel(
                                                                              document.document_type,
                                                                          )}
                                                                </p>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <div className="grid grid-cols-2 gap-3 text-xs">
                                                        <div>
                                                            <div className="text-muted-foreground">
                                                                Agunan
                                                            </div>
                                                            <div className="mt-1 text-sm">
                                                                {document
                                                                    .collateral
                                                                    ?.job_type
                                                                    ?.name ??
                                                                    '-'}
                                                            </div>
                                                        </div>
                                                        <div>
                                                            <div className="text-muted-foreground">
                                                                Versi / ukuran
                                                            </div>
                                                            <div className="mt-1 text-sm">
                                                                v
                                                                {
                                                                    document.version
                                                                }{' '}
                                                                ·{' '}
                                                                {formatBytes(
                                                                    document.file_size,
                                                                )}
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <div className="flex items-center justify-between gap-3 border-t border-border pt-3 text-xs text-muted-foreground">
                                                        <span className="truncate">
                                                            {document.uploader
                                                                ?.name ??
                                                                '-'}{' '}
                                                            ·{' '}
                                                            {formatTimelineDate(
                                                                document.created_at,
                                                            )}
                                                        </span>
                                                        <a
                                                            href={downloadUrl}
                                                            title={`Unduh ${documentName}`}
                                                            aria-label={`Unduh ${documentName}`}
                                                            className="sim-icon-button"
                                                        >
                                                            <Download className="size-4" />
                                                        </a>
                                                    </div>
                                                </div>
                                            </article>
                                        );
                                        })}
                                </div>
                                </>
                            )}
                        </div>
                    </details>
                )}

                {false && canViewDocuments && (
                    <section className="sim-panel">
                        <div className="sim-panel-header font-medium">
                            Riwayat progres
                        </div>
                        <div className="divide-y">
                            {order.progress.length === 0 ? (
                                <div className="px-4 py-6 text-sm text-muted-foreground">
                                    Belum ada progres.
                                </div>
                            ) : (
                                order.progress.map((item: any) => (
                                    <div
                                        key={item.id}
                                        className="grid gap-2 px-4 py-3 text-sm md:grid-cols-[145px_minmax(0,1fr)_180px] md:items-center"
                                    >
                                        <div className="flex items-center gap-2 text-xs whitespace-nowrap text-muted-foreground">
                                            <span className="size-2 shrink-0 rounded-full bg-primary" />
                                            Proses notaris
                                        </div>
                                        <div className="min-w-0">
                                            <div className="font-medium">
                                                {progressLabel(item.status)}
                                            </div>
                                                <div className="mt-1 text-xs text-muted-foreground">
                                                    {item.job?.job_type?.name ?? item.collateral?.job_type?.name ?? 'Agunan'}
                                                </div>
                                            {item.catatan && (
                                                <div
                                                    className="mt-1 truncate text-xs text-muted-foreground"
                                                    title={item.catatan}
                                                >
                                                    {item.catatan}
                                                </div>
                                            )}
                                            {item.evidence_path && (
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    className="mt-2"
                                                    onClick={() =>
                                                        setEvidencePreview(item)
                                                    }
                                                >
                                                    <Eye className="size-4" />
                                                    Lihat bukti
                                                </Button>
                                            )}
                                            {item.status ===
                                                (progressOptions[
                                                    item.order_collateral_id
                                                ] ?? [])[(
                                                    progressOptions[
                                                        item.order_collateral_id
                                                    ] ?? []
                                                ).length - 1] &&
                                                order.documents.filter(
                                                    (document: any) =>
                                                        document.document_type ===
                                                            'final' &&
                                                        document.order_collateral_id ===
                                                            item.order_collateral_id,
                                                ).length > 0 && (
                                                    <div className="mt-2 flex flex-wrap items-center gap-2">
                                                        <SimStatusBadge
                                                            label={
                                                                order.documents
                                                                    .filter(
                                                                        (document: any) =>
                                                                            document.document_type ===
                                                                                'final' &&
                                                                            document.order_collateral_id ===
                                                                                item.order_collateral_id,
                                                                    )
                                                                    .every(
                                                                        (document: any) =>
                                                                            document.validated_at,
                                                                    )
                                                                    ? 'Tervalidasi'
                                                                    : 'Menunggu validasi'
                                                            }
                                                            tone={
                                                                order.documents
                                                                    .filter(
                                                                        (document: any) =>
                                                                            document.document_type ===
                                                                                'final' &&
                                                                            document.order_collateral_id ===
                                                                                item.order_collateral_id,
                                                                    )
                                                                    .every(
                                                                        (document: any) =>
                                                                            document.validated_at,
                                                                    )
                                                                    ? 'success'
                                                                    : 'warning'
                                                            }
                                                        />
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() =>
                                                                setFinalDocumentsPreview(
                                                                    order.documents.filter(
                                                                        (document: any) =>
                                                                            document.document_type ===
                                                                                'final' &&
                                                                            document.order_collateral_id ===
                                                                                item.order_collateral_id,
                                                                    ),
                                                                )
                                                            }
                                                        >
                                                            <Eye className="size-4" />
                                                            Lihat dokumen final
                                                        </Button>
                                                    </div>
                                                )}
                                            <div className="mt-1 text-xs text-muted-foreground">
                                                Oleh{' '}
                                                {item.user?.name ?? 'Notaris'}
                                            </div>
                                        </div>
                                        <div className="text-xs text-muted-foreground md:text-right">
                                            {formatTimelineDate(
                                                item.created_at,
                                            )}
                                        </div>
                                    </div>
                                ))
                            )}
                        </div>
                    </section>
                )}

                <Dialog
                    open={Boolean(evidencePreview)}
                    onOpenChange={(open) => !open && setEvidencePreview(null)}
                >
                    <DialogContent className="max-h-[calc(100dvh-2rem)] overflow-y-auto sm:max-w-4xl">
                        <DialogHeader>
                            <DialogTitle>
                                Bukti progres —{' '}
                                {evidencePreview
                                    ? progressLabel(evidencePreview.status)
                                    : ''}
                            </DialogTitle>
                            <DialogDescription>
                                Bukti yang diunggah notaris untuk langkah ini.
                            </DialogDescription>
                        </DialogHeader>
                        {evidencePreview && (
                            <iframe
                                title={`Bukti ${progressLabel(evidencePreview.status)}`}
                                src={`/notary/orders/${order.id}/progress/${evidencePreview.id}/evidence`}
                                className="h-[min(70vh,42rem)] w-full rounded-md border bg-white"
                            />
                        )}
                    </DialogContent>
                </Dialog>

                <Dialog
                    open={Boolean(finalDocumentsPreview)}
                    onOpenChange={(open) =>
                        !open && setFinalDocumentsPreview(null)
                    }
                >
                    <DialogContent className="max-h-[calc(100dvh-2rem)] overflow-y-auto sm:max-w-3xl">
                        <DialogHeader>
                            <DialogTitle>Dokumen final</DialogTitle>
                            <DialogDescription>
                                Dokumen final yang diunggah pada progres selesai.
                            </DialogDescription>
                        </DialogHeader>
                        <div className="space-y-2">
                            {(finalDocumentsPreview ?? []).map(
                                (document: any) => (
                                    <a
                                        key={document.id}
                                        href={`/notary/orders/${order.id}/documents/${document.id}/preview`}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="flex items-center gap-3 rounded-md border p-3 text-sm hover:bg-muted/50"
                                    >
                                        <FileText className="size-4 shrink-0 text-muted-foreground" />
                                        <span className="min-w-0 flex-1 truncate">
                                            {document.original_name}
                                        </span>
                                        <Eye className="size-4 shrink-0 text-muted-foreground" />
                                    </a>
                                ),
                            )}
                        </div>
                    </DialogContent>
                </Dialog>

                <Dialog
                    open={Boolean(paymentProofPreview)}
                    onOpenChange={(open) => !open && setPaymentProofPreview(null)}
                >
                    <DialogContent className="max-h-[calc(100dvh-2rem)] overflow-y-auto sm:max-w-3xl">
                        <DialogHeader>
                            <DialogTitle>Bukti pelunasan</DialogTitle>
                            <DialogDescription>
                                Pratinjau bukti pelunasan sebelum diunduh.
                            </DialogDescription>
                        </DialogHeader>
                        {paymentProofPreview && order.payment_request?.id && (
                            <div className="grid gap-3">
                                <iframe
                                    title="Preview bukti pelunasan"
                                    src={`/notary/orders/${order.id}/payment-requests/${order.payment_request.id}/payments/${paymentProofPreview.id}/preview`}
                                    className="h-[min(70vh,42rem)] w-full rounded-md border bg-white"
                                />
                                <div className="flex justify-end">
                                    <Button asChild>
                                        <a href={`/notary/orders/${order.id}/payment-requests/${order.payment_request.id}/payments/${paymentProofPreview.id}/download`}>
                                            <Download className="size-4" />
                                            Unduh bukti
                                        </a>
                                    </Button>
                                </div>
                            </div>
                        )}
                    </DialogContent>
                </Dialog>
            </div>
        </>
    );
}

function NotaryActivityDrawer({
    order,
    canValidateProgress,
    onOpenEvidence,
    onOpenFinalDocuments,
}: {
    order: any;
    canValidateProgress: boolean;
    onOpenEvidence: (item: any) => void;
    onOpenFinalDocuments: (documents: any[]) => void;
}) {
    const [tab, setTab] = useState<'status' | 'progress'>('status');
    const statusHistories = [...(order.status_histories ?? [])].sort(newestFirst);
    const progressItems = [...(order.progress ?? [])].sort(newestFirst);
    const items = tab === 'status' ? statusHistories : progressItems;

    return (
        <Sheet>
            <SheetTrigger asChild>
                <Button
                    type="button"
                    className="border-[var(--brand-blue)] bg-[var(--brand-blue)] text-white hover:border-[var(--brand-blue-end)] hover:bg-[var(--brand-blue-end)]"
                >
                    <Clock3 className="size-4" />
                    Aktivitas order
                    <span className="text-xs text-white/80">({statusHistories.length + progressItems.length})</span>
                </Button>
            </SheetTrigger>
            <SheetContent className="w-[min(100vw,560px)] gap-0 overflow-x-hidden overflow-y-hidden p-0 sm:max-w-xl">
                <SheetHeader className="border-b pr-14">
                    <SheetTitle>Aktivitas order</SheetTitle>
                    <SheetDescription>Status dan langkah terbaru dalam order ini.</SheetDescription>
                </SheetHeader>
                <div className="grid grid-cols-2 border-b" role="tablist" aria-label="Aktivitas order">
                    {([
                        ['status', 'Status', statusHistories.length],
                        ['progress', 'Progres', progressItems.length],
                    ] as const).map(([value, label, count]) => (
                        <button
                            key={value}
                            type="button"
                            role="tab"
                            aria-selected={tab === value}
                            onClick={() => setTab(value)}
                            className={`border-b-2 px-3 py-2.5 text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring ${tab === value ? 'border-primary text-foreground' : 'border-transparent text-muted-foreground hover:text-foreground'}`}
                        >
                            {label} <span className="text-xs text-muted-foreground">({count})</span>
                        </button>
                    ))}
                </div>
                <div className="min-h-0 flex-1 overflow-y-auto divide-y">
                    {items.length === 0 ? (
                        <div className="p-4 text-sm text-muted-foreground">
                            Belum ada aktivitas pada order ini.
                        </div>
                    ) : tab === 'status' ? (
                        items.map((history: any) => (
                            <div key={history.id} className="grid min-w-0 gap-2 p-3 text-sm">
                                <div className="flex min-w-0 items-start gap-2">
                                    <span className="mt-1.5 size-2 shrink-0 rounded-full bg-primary" />
                                    <div className="min-w-0 flex-1">
                                        <div className="break-words font-medium">{orderStatusLabel(history.to_status, order)}</div>
                                        <div className="mt-1 flex flex-wrap items-center gap-1.5 text-xs">
                                            {history.from_status && <SimStatusBadge label={orderStatusLabel(history.from_status, order)} tone={toneForStatus(orderStatusLabel(history.from_status, order))} />}
                                            {history.from_status && <span className="text-muted-foreground" aria-hidden="true">→</span>}
                                            <SimStatusBadge label={orderStatusLabel(history.to_status, order)} tone={toneForStatus(orderStatusLabel(history.to_status, order))} />
                                        </div>
                                        {history.reason && <p className="mt-1 break-words text-xs text-muted-foreground">{history.reason}</p>}
                                        <p className="mt-1 break-words text-xs text-muted-foreground">Oleh {history.actor?.name ?? history.actor_name ?? '-'}</p>
                                    </div>
                                </div>
                                <time className="pl-4 text-xs text-muted-foreground">{formatTimelineDate(history.created_at)}</time>
                            </div>
                        ))
                    ) : (
                        items.map((item: any) => {
                            const finalDocuments = (order.documents ?? []).filter(
                                (document: any) => document.document_type === 'final' && Number(document.order_collateral_id) === Number(item.order_collateral_id),
                            );
                            const stepNames = order.collaterals
                                .find((collateral: any) => Number(collateral.id) === Number(item.order_collateral_id))
                                ?.jobs?.flatMap((job: any) => job.job_type?.steps ?? [])
                                ?.filter((step: any) => step.is_active !== false)
                                ?.sort((left: any, right: any) => Number(left.sort_order ?? 0) - Number(right.sort_order ?? 0))
                                ?.map((step: any) => step.name) ?? [];
                            const isFinal = stepNames.at(-1)?.toLowerCase() === String(item.status ?? '').toLowerCase();
                            const kendalaItems = String(item.kendala ?? '')
                                .split(/\r?\n/)
                                .map((entry: string) => entry.trim())
                                .filter(Boolean);

                            return (
                                <div key={item.id} className="grid min-w-0 gap-2 p-3 text-sm">
                                    <div className="flex min-w-0 items-start justify-between gap-3">
                                        <div className="flex min-w-0 items-start gap-2">
                                            <span className="mt-1.5 size-2 shrink-0 rounded-full bg-primary" />
                                            <div className="min-w-0 flex-1">
                                            <div className="break-words font-medium">{progressLabel(item.status)}</div>
                                            <div className="mt-1 break-words text-xs text-muted-foreground">{item.job?.job_type?.name ?? item.collateral?.job_type?.name ?? 'Agunan'}</div>
                                            {item.catatan && <p className="mt-1 break-words text-xs text-muted-foreground">{item.catatan}</p>}
                                            {kendalaItems.length > 0 && (
                                                <div className="mt-2 rounded-md border bg-muted/20 p-2.5">
                                                    <div className="mb-1.5 text-xs font-medium">Riwayat kendala ({kendalaItems.length})</div>
                                                    <div className="space-y-2">
                                                        {kendalaItems.map((entry: string, index: number) => {
                                                            const separatorIndex = entry.indexOf(' — ');
                                                            const timestamp = separatorIndex >= 0 ? entry.slice(0, separatorIndex) : null;
                                                            const description = separatorIndex >= 0 ? entry.slice(separatorIndex + 3) : entry;

                                                            return (
                                                                <div key={`${item.id}-kendala-${index}`} className="border-t pt-2 first:border-t-0 first:pt-0">
                                                                    {timestamp && <time className="block text-[11px] text-muted-foreground">{timestamp}</time>}
                                                                    <p className="break-words text-xs">{description}</p>
                                                                </div>
                                                            );
                                                        })}
                                                    </div>
                                                </div>
                                            )}
                                            <p className="mt-1 break-words text-xs text-muted-foreground">Oleh {item.user?.name ?? 'Notaris'}</p>
                                            {item.validated_at && <p className="mt-1 break-words text-xs text-muted-foreground">Divalidasi oleh {item.validator?.name ?? 'Admin Legal'} · {formatTimelineDate(item.validated_at)}</p>}
                                            <div className="mt-2 flex flex-wrap gap-2">
                                                {item.evidence_path && <Button type="button" variant="outline" size="sm" onClick={() => onOpenEvidence(item)}><Eye className="size-4" />Lihat bukti</Button>}
                                                {isFinal && finalDocuments.length > 0 && <Button type="button" variant="outline" size="sm" onClick={() => onOpenFinalDocuments(finalDocuments)}><Eye className="size-4" />Dokumen final ({finalDocuments.length})</Button>}
                                            </div>
                                        </div>
                                        </div>
                                        {item.validated_at ? (
                                            <SimStatusBadge label="Tervalidasi" tone="success" className="shrink-0" />
                                        ) : canValidateProgress ? (
                                            <Button type="button" variant="outline" size="sm" className="shrink-0" onClick={() => router.post(`/orders/${order.id}/progress/${item.id}/validate`, {}, { preserveScroll: true })}>Validasi</Button>
                                        ) : (
                                            <SimStatusBadge label="Belum divalidasi" tone="neutral" className="shrink-0" />
                                        )}
                                    </div>
                                    <time className="pl-4 text-xs text-muted-foreground">{formatTimelineDate(item.created_at)}</time>
                                </div>
                            );
                        })
                    )}
                </div>
            </SheetContent>
        </Sheet>
    );
}

function newestFirst(left: any, right: any): number {
    const leftTime = Date.parse(left.created_at ?? left.updated_at ?? '') || 0;
    const rightTime = Date.parse(right.created_at ?? right.updated_at ?? '') || 0;

    return rightTime - leftTime || Number(right.id ?? 0) - Number(left.id ?? 0);
}

function Info({ label, value }: { label: string; value?: string | null }) {
    return (
        <div>
            <div className="text-sm text-muted-foreground">{label}</div>
            <div className="mt-1 font-medium">{value || '-'}</div>
        </div>
    );
}

function dateOnly(value?: string | null) {
    return value?.slice(0, 10) ?? '';
}

function statusValue(value?: string | { value?: string } | null): string {
    return typeof value === 'object' ? value?.value ?? '' : value ?? '';
}

function paymentStatusLabel(
    value?: string | { value?: string } | null,
): string {
    const labels: Record<string, string> = {
        diajukan: 'Menunggu pemeriksaan dan pembayaran',
        diverifikasi_admin: 'Menunggu pemeriksaan dan pembayaran',
        disetujui: 'Menunggu pemeriksaan dan pembayaran',
        ditolak_admin: 'Ditolak Admin Legal',
        ditolak_manajemen: 'Ditolak Manajemen',
        dibayar: 'Sudah dilunasi',
    };

    const key = statusValue(value);

    return labels[key] ?? (key || 'Belum ada tagihan');
}

function formatTimelineDate(value?: string | null): string {
    if (!value) return '-';
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return value;
    return new Intl.DateTimeFormat('id-ID', {
        dateStyle: 'medium',
        timeStyle: 'short',
    }).format(date);
}

function progressLabel(value?: string | null): string {
    if (!value) return 'Progres diperbarui';
    return value
        .replaceAll('_', ' ')
        .replace(/\b\w/g, (letter) => letter.toUpperCase());
}

function orderStatusLabel(
    value?: string | { value?: string } | null,
    order?: any,
): string {
    const key = typeof value === 'object' ? value?.value : value;
    const labels: Record<string, string> = {
        draft: 'Draft',
        diajukan: 'Diajukan',
        menunggu_approval: 'Menunggu approval',
        perlu_perbaikan_order: 'Perlu perbaikan order',
        disetujui_kepala_cabang: 'Disetujui approver cabang',
        menunggu_verifikasi_notaris: 'Menunggu verifikasi notaris',
        perlu_pengalihan_notaris: 'Perlu pengalihan notaris',
        persiapan_pekerjaan: 'Persiapan pekerjaan notaris',
        menunggu_approval_covernote: 'Menunggu approval biaya & covernote',
        menunggu_approval_covernote_kepala_cabang:
            'Menunggu approval covernote Kepala Cabang',
        perbaikan_covernote: 'Perbaikan biaya & covernote',
        covernote_disetujui: 'Covernote disetujui',
        perbaikan_dokumen: 'Perbaikan dokumen',
        dokumen_valid: 'Dokumen valid',
        proses_akta: 'Proses akta',
        proses_bpn_samsat: 'Proses BPN/Samsat',
        draft_diunggah: 'Draft diunggah',
        menunggu_validasi_bpr: 'Menunggu validasi BPR',
        dokumen_final_diunggah: 'Dokumen final diunggah',
        dokumen_fisik_diterima: 'Dokumen final tervalidasi',
        selesai: 'Selesai',
        ditolak_notaris: 'Ditolak notaris',
        dibatalkan: 'Dibatalkan',
    };

    const covernoteComplete = Boolean(
        order?.covernote_start && order?.covernote_end && order?.covernote_file_path,
    );

    if (key === 'menunggu_approval_covernote' && !covernoteComplete) {
        return 'Menunggu covernote notaris';
    }

    return key ? (labels[key] ?? progressLabel(key)) : 'Status order';
}

function formatBytes(bytes?: number | null): string {
    if (!bytes) return '-';
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

function documentTypeLabel(type?: string | null): string {
    const labels: Record<string, string> = {
        dokumen_awal: 'Dokumen awal',
        draft: 'Draft',
        resi_bpn: 'Resi BPN',
        final: 'Dokumen final',
        bukti_bayar: 'Bukti pelunasan',
        tanda_terima: 'Tanda terima',
        lainnya: 'Dokumen lainnya',
    };

    return type ? (labels[type] ?? type) : 'Dokumen';
}

function checklistNameForDocument(
    order: any,
    documentId: number,
): string | null {
    for (const collateral of order.collaterals ?? []) {
        const checklist = (collateral.checklists ?? []).find(
            (item: any) => item.order_document_id === documentId,
        );
        if (checklist?.document_checklist?.name)
            return checklist.document_checklist.name;
    }
    return null;
}

function groupNotaryChecklistItems(items: any[]) {
    const groups = new Map<string, any[]>();
    for (const item of items) {
        const name = String(item.document_checklist?.name ?? '').trim();
        const key = name.toLocaleLowerCase('id-ID');
        if (!key) continue;
        groups.set(key, [...(groups.get(key) ?? []), item]);
    }

    return [...groups.entries()].map(([key, group]) => {
        const withDocument = group.find((item) => item.order_document);
        return {
            ...(withDocument ?? group[0]),
            id: `shared-${key}`,
            is_required: group.some((item) => item.is_required),
            order_document: withDocument?.order_document ?? null,
        };
    });
}

function money(value?: string | number | null) {
    if (!value) return '-';
    return new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0,
    }).format(Number(value));
}

NotaryOrdersShow.layout = {
    breadcrumbs: [{ title: 'Portal Notaris', href: '/notary/orders' }],
};
