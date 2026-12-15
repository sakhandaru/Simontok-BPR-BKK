<?php

namespace App\Enums;

enum TrackAStatus: string
{
    case Draft = 'draft';
    case Diajukan = 'diajukan';
    case MenungguApproval = 'menunggu_approval';
    case PerluPerbaikanOrder = 'perlu_perbaikan_order';
    case DisetujuiKepalaCabang = 'disetujui_kepala_cabang';
    case MenungguVerifikasiNotaris = 'menunggu_verifikasi_notaris';
    case PerbaikanDokumen = 'perbaikan_dokumen';
    case PerluPengalihanNotaris = 'perlu_pengalihan_notaris';
    case PersiapanPekerjaan = 'persiapan_pekerjaan';
    case MenungguPersiapanBiaya = 'menunggu_persiapan_biaya';
    case MenungguApprovalCovernote = 'menunggu_approval_covernote';
    case MenungguApprovalCovernoteKepalaCabang = 'menunggu_approval_covernote_kepala_cabang';
    case PerbaikanCovernote = 'perbaikan_covernote';
    case CovernoteDisetujui = 'covernote_disetujui';
    case DokumenValid = 'dokumen_valid';
    case ProsesAkta = 'proses_akta';
    case ProsesBpnSamsat = 'proses_bpn_samsat';
    case DraftDiunggah = 'draft_diunggah';
    case MenungguValidasiBpr = 'menunggu_validasi_bpr';
    case DokumenFinalDiunggah = 'dokumen_final_diunggah';
    case DokumenFisikDiterima = 'dokumen_fisik_diterima';
    case Selesai = 'selesai';
    case DitolakNotaris = 'ditolak_notaris';
    case Dibatalkan = 'dibatalkan';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Diajukan => 'Diajukan',
            self::MenungguApproval => 'Menunggu approval order',
            self::PerluPerbaikanOrder => 'Perlu perbaikan order',
            self::DisetujuiKepalaCabang => 'Siap dikirim ke notaris',
            self::MenungguVerifikasiNotaris => 'Menunggu verifikasi notaris',
            self::PerbaikanDokumen => 'Perbaikan dokumen',
            self::PerluPengalihanNotaris => 'Perlu pengalihan notaris',
            self::PersiapanPekerjaan => 'Menunggu covernote awal dari Admin Legal',
            self::MenungguPersiapanBiaya => 'Menunggu persiapan biaya notaris',
            self::MenungguApprovalCovernote => 'Menunggu approval biaya notaris',
            self::MenungguApprovalCovernoteKepalaCabang => 'Menunggu approval biaya notaris',
            self::PerbaikanCovernote => 'Perbaikan biaya notaris',
            self::CovernoteDisetujui => 'Pekerjaan berlangsung',
            self::DokumenValid => 'Pekerjaan berlangsung',
            self::ProsesAkta => 'Pekerjaan berlangsung',
            self::ProsesBpnSamsat => 'Pekerjaan berlangsung',
            self::DraftDiunggah => 'Menunggu validasi dokumen final',
            self::MenungguValidasiBpr => 'Menunggu validasi dokumen final',
            self::DokumenFinalDiunggah => 'Dokumen final diunggah',
            self::DokumenFisikDiterima => 'Dokumen final tervalidasi',
            self::Selesai => 'Selesai',
            self::DitolakNotaris => 'Ditolak notaris',
            self::Dibatalkan => 'Dibatalkan',
        };
    }
}
