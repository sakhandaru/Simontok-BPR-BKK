import { router, useForm } from '@inertiajs/react';
import { Eye, Upload } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import InputError from '@/components/input-error';
import { SimFileUpload } from '@/components/sim-file-upload';
import { SimStatusBadge } from '@/components/sim-status-badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Extension = {
    id: number;
    old_end: string | null;
    new_end: string;
    issued_on: string | null;
    created_at: string | null;
    file_path: string | null;
    status: string;
    change_type?: string | null;
    correction_reason?: string | null;
    catatan?: string | null;
    extender?: { name: string } | null;
};

type SharedOrder = {
    id: number;
    order_no: string;
    covernote_start: string | null;
    covernote_end: string | null;
    covernote_file_path: string | null;
    covernote_extensions?: Extension[];
};

const dateValue = (value?: string | null) => value?.slice(0, 10) ?? '';
const today = () => {
    const now = new Date();
    return new Date(now.getTime() - now.getTimezoneOffset() * 60_000).toISOString().slice(0, 10);
};

export function CovernoteSharedCard({ order, canEdit, basePath }: { order: SharedOrder; canEdit: boolean; basePath: string }) {
    const [open, setOpen] = useState(false);
    const form = useForm({
        change_type: 'extension',
        correction_reason: '',
        base_file_path: order.covernote_file_path ?? '',
        issued_on: today(),
        new_end: '',
        catatan: '',
        file: null as File | null,
    });
    const versions = [...(order.covernote_extensions ?? [])].sort((a, b) => b.id - a.id);
    const active = order.covernote_file_path;

    const openForm = (changeType: 'extension' | 'correction') => {
        form.setData({
            change_type: changeType,
            correction_reason: '',
            base_file_path: order.covernote_file_path ?? '',
            issued_on: today(),
            new_end: changeType === 'correction' ? dateValue(order.covernote_end) : '',
            catatan: '',
            file: null,
        });
        form.clearErrors();
        setOpen(true);
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(`${basePath}/covernote-extensions`, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => setOpen(false),
        });
    };

    return <>
        <section className="sim-panel overflow-hidden">
            <div className="sim-panel-header flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 className="font-medium">Covernote bersama</h2>
                    <p className="mt-1 text-sm text-muted-foreground">Admin Legal dan notaris melihat versi aktif serta riwayat yang sama.</p>
                </div>
                {canEdit && active && <div className="flex flex-wrap gap-2">
                    <Button type="button" size="sm" onClick={() => openForm('extension')}><Upload className="size-4" /> Perpanjang</Button>
                    <Button type="button" size="sm" variant="outline" onClick={() => openForm('correction')}>Koreksi versi aktif</Button>
                </div>}
            </div>
            {active ? <div className="grid gap-4 border-t p-4 lg:grid-cols-[minmax(0,1fr)_280px]">
                <div className="space-y-2 text-sm">
                    <SimStatusBadge label="Versi aktif" tone="success" />
                    <div>Mulai berlaku: <strong>{dateValue(order.covernote_start) || '-'}</strong></div>
                    <div>Berakhir: <strong>{dateValue(order.covernote_end) || '-'}</strong></div>
                    <Button type="button" variant="outline" size="sm" asChild><a href={`${basePath}/covernote/preview`} target="_blank" rel="noreferrer"><Eye className="size-4" /> Buka PDF aktif</a></Button>
                </div>
                <iframe title={`Covernote aktif ${order.order_no}`} src={`${basePath}/covernote/preview`} className="h-48 w-full rounded-md border bg-muted" />
            </div> : <p className="border-t p-4 text-sm text-muted-foreground">Covernote aktif belum tersedia.</p>}
            {versions.length > 0 && <div className="border-t">
                <div className="px-4 py-3 text-sm font-medium">Riwayat versi</div>
                <div className="divide-y border-t">
                    {versions.map((version) => <div key={version.id} className="flex flex-wrap items-start justify-between gap-3 px-4 py-3 text-sm">
                        <div className="space-y-1">
                            <div className="font-medium">{version.change_type === 'correction' ? 'Koreksi' : 'Perpanjangan'} · berlaku sampai {dateValue(version.new_end)}</div>
                            <div className="text-muted-foreground">{version.extender?.name ?? 'Pengguna'} · {dateValue(version.created_at)} · sebelumnya {dateValue(version.old_end)}</div>
                            {version.correction_reason && <div>Alasan koreksi: {version.correction_reason}</div>}
                            {version.catatan && <div>Catatan: {version.catatan}</div>}
                        </div>
                        <div className="flex items-center gap-2">
                            <SimStatusBadge label={version.file_path === active ? 'Aktif' : version.status === 'diarsipkan' ? 'Diarsipkan' : 'Riwayat'} tone={version.file_path === active ? 'success' : 'neutral'} />
                            {version.file_path && <Button type="button" variant="outline" size="sm" asChild><a href={`${basePath}/covernote-extensions/${version.id}/preview`} target="_blank" rel="noreferrer"><Eye className="size-4" /> PDF</a></Button>}
                        </div>
                    </div>)}
                </div>
            </div>}
        </section>

        <Dialog open={open} onOpenChange={setOpen}>
            <DialogContent className="max-h-[calc(100dvh-2rem)] overflow-y-auto sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>{form.data.change_type === 'correction' ? 'Koreksi covernote aktif' : 'Perpanjang covernote'}</DialogTitle>
                    <DialogDescription>{form.data.change_type === 'correction' ? 'Koreksi disimpan sebagai versi baru. Jelaskan alasan perubahannya.' : 'Unggah PDF baru dengan tanggal akhir yang lebih jauh dari versi aktif.'}</DialogDescription>
                </DialogHeader>
                <form onSubmit={submit} className="grid gap-4">
                    <div className="grid gap-2"><Label htmlFor="shared-covernote-issued">Tanggal penerbitan</Label><Input id="shared-covernote-issued" type="date" value={form.data.issued_on} onChange={(event) => form.setData('issued_on', event.target.value)} /><InputError message={form.errors.issued_on} /></div>
                    <div className="grid gap-2"><Label htmlFor="shared-covernote-end">Tanggal akhir baru</Label><Input id="shared-covernote-end" type="date" min={form.data.change_type === 'extension' ? dateValue(order.covernote_end) : undefined} value={form.data.new_end} onChange={(event) => form.setData('new_end', event.target.value)} /><InputError message={form.errors.new_end} /></div>
                    {form.data.change_type === 'correction' && <div className="grid gap-2"><Label htmlFor="shared-covernote-reason">Alasan koreksi</Label><textarea id="shared-covernote-reason" className="min-h-20 rounded-md border bg-background px-3 py-2 text-sm" value={form.data.correction_reason} onChange={(event) => form.setData('correction_reason', event.target.value)} required /><InputError message={form.errors.correction_reason} /></div>}
                    <div className="grid gap-2"><Label htmlFor="shared-covernote-note">Catatan tambahan (opsional)</Label><textarea id="shared-covernote-note" className="min-h-16 rounded-md border bg-background px-3 py-2 text-sm" value={form.data.catatan} onChange={(event) => form.setData('catatan', event.target.value)} /><InputError message={form.errors.catatan} /></div>
                    <div className="grid gap-2"><Label>PDF covernote baru (maksimal 10 MB)</Label><SimFileUpload value={form.data.file} onChange={(file) => form.setData('file', file)} label="Pilih PDF covernote" /><InputError message={form.errors.file} /></div>
                    {form.errors.base_file_path && <div className="flex flex-wrap items-center gap-2"><p className="text-sm text-destructive">{form.errors.base_file_path}</p><Button type="button" size="sm" variant="outline" onClick={() => router.reload()}>Muat ulang</Button></div>}
                    <div className="flex justify-end gap-2"><Button type="button" variant="outline" onClick={() => setOpen(false)}>Batal</Button><Button type="submit" disabled={form.processing || !form.data.new_end || !form.data.file || (form.data.change_type === 'correction' && !form.data.correction_reason.trim())}><Upload className="size-4" /> Simpan versi baru</Button></div>
                </form>
            </DialogContent>
        </Dialog>
    </>;
}
