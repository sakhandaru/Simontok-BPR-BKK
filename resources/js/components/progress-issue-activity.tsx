import { router } from '@inertiajs/react';
import { Eye } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { SimStatusBadge } from '@/components/sim-status-badge';

export function ProgressIssueActivity({ issue, orderId, canResolve, resolvedEvent, evidenceBase }: {
    issue: any;
    orderId: number;
    canResolve: boolean;
    resolvedEvent: boolean;
    evidenceBase: 'orders' | 'notary/orders';
}) {
    const [editing, setEditing] = useState(false);
    const [note, setNote] = useState('');
    const [saving, setSaving] = useState(false);
    const submit = () => {
        if (!note.trim()) return;
        router.post(`/notary/orders/${orderId}/progress-issues/${issue.id}/resolve`, { resolution_note: note.trim() }, {
            preserveScroll: true,
            onStart: () => setSaving(true),
            onFinish: () => setSaving(false),
            onSuccess: () => { setEditing(false); setNote(''); },
        });
    };

    return (
        <div className="grid min-w-0 gap-2 p-3 text-sm">
            <div className="flex min-w-0 items-start justify-between gap-3">
                <div className="flex min-w-0 items-start gap-2">
                    <span className={`mt-1.5 size-2 shrink-0 rounded-full ${resolvedEvent ? 'bg-emerald-600' : 'bg-amber-600'}`} />
                    <div className="min-w-0 flex-1">
                        <div className="font-medium">{resolvedEvent ? 'Kendala teratasi' : 'Kendala dicatat'}</div>
                        <div className="mt-1 text-xs text-muted-foreground">{issue.collateral?.nama_agunan ?? issue.collateral?.job_type?.name ?? 'Agunan'} · {issue.job?.job_type?.name ?? 'Pekerjaan'}</div>
                        <p className="mt-1 break-words text-xs">{resolvedEvent ? issue.resolution_note : issue.description}</p>
                        <p className="mt-1 text-xs text-muted-foreground">Oleh {resolvedEvent ? issue.resolver?.name ?? 'Notaris' : issue.creator?.name ?? 'Notaris'}</p>
                        {!resolvedEvent && issue.evidence_path && <Button asChild type="button" variant="outline" size="sm" className="mt-2"><a href={`/${evidenceBase}/${orderId}/progress-issues/${issue.id}/evidence`} target="_blank" rel="noreferrer"><Eye className="size-4" />Bukti kendala</a></Button>}
                        {!resolvedEvent && canResolve && !issue.resolved_at && (
                            editing ? <div className="mt-3 grid gap-2">
                                <label htmlFor={`resolution-${issue.id}`} className="text-xs font-medium">Catatan penyelesaian *</label>
                                <textarea id={`resolution-${issue.id}`} className="min-h-20 rounded-md border bg-background px-3 py-2 text-sm" value={note} onChange={(event) => setNote(event.target.value)} maxLength={2000} />
                                <div className="flex gap-2"><Button type="button" size="sm" disabled={saving || !note.trim()} onClick={submit}>Simpan penyelesaian</Button><Button type="button" size="sm" variant="outline" onClick={() => setEditing(false)}>Batal</Button></div>
                            </div> : <Button type="button" size="sm" variant="outline" className="mt-2" onClick={() => setEditing(true)}>Tandai teratasi</Button>
                        )}
                    </div>
                </div>
                <SimStatusBadge label={resolvedEvent || issue.resolved_at ? 'Teratasi' : 'Terbuka'} tone={resolvedEvent || issue.resolved_at ? 'success' : 'warning'} className="shrink-0" />
            </div>
            <time className="pl-4 text-xs text-muted-foreground">{new Date(resolvedEvent ? issue.resolved_at : issue.created_at).toLocaleString('id-ID', { dateStyle: 'medium', timeStyle: 'short' })}</time>
        </div>
    );
}

export function withIssueEvents(progress: any[], issues: any[]): any[] {
    return [
        ...progress,
        ...issues.map((issue) => ({ ...issue, activity_type: 'issue', created_at: issue.created_at, activity_key: `issue-${issue.id}` })),
        ...issues.filter((issue) => issue.resolved_at).map((issue) => ({ ...issue, activity_type: 'issue-resolved', created_at: issue.resolved_at, activity_key: `issue-resolved-${issue.id}` })),
    ].sort((left, right) => Date.parse(right.created_at ?? '') - Date.parse(left.created_at ?? ''));
}

export function ActivityFilters({ collaterals, items, collateralId, jobId, onCollateralChange, onJobChange }: {
    collaterals: any[];
    items: any[];
    collateralId: string;
    jobId: string;
    onCollateralChange: (value: string) => void;
    onJobChange: (value: string) => void;
}) {
    const jobs = collaterals.find((collateral) => String(collateral.id) === collateralId)?.jobs ?? [];
    if (collaterals.length <= 1 && jobs.length <= 1) return null;
    return <div className="grid gap-2 border-b bg-muted/20 p-3 sm:grid-cols-2">
        <label className="grid gap-1 text-xs font-medium">Agunan
            <select className="h-9 min-w-0 rounded-md border bg-background px-2.5 text-sm font-normal" value={collateralId} onChange={(event) => onCollateralChange(event.target.value)}>
                <option value="all">Semua agunan</option>
                {collaterals.map((collateral) => <option key={collateral.id} value={String(collateral.id)}>{collateral.nama_agunan || collateral.job_type?.name || `Agunan ${collateral.id}`}</option>)}
            </select>
        </label>
        <label className="grid gap-1 text-xs font-medium">Pekerjaan
            <select className="h-9 min-w-0 rounded-md border bg-background px-2.5 text-sm font-normal disabled:opacity-60" value={jobId} disabled={collateralId === 'all' || jobs.length === 0} onChange={(event) => onJobChange(event.target.value)}>
                <option value="all">Semua pekerjaan</option>
                {jobs.map((job: any) => <option key={job.id} value={String(job.id)}>{job.job_type?.name || `Pekerjaan ${job.id}`}</option>)}
            </select>
        </label>
        <span className="text-xs text-muted-foreground sm:col-span-2">{items.length} aktivitas ditampilkan</span>
    </div>;
}

export function activityMatches(item: any, collateralId: string, jobId: string): boolean {
    return (collateralId === 'all' || String(item.order_collateral_id) === collateralId)
        && (jobId === 'all' || String(item.order_collateral_job_id) === jobId);
}
