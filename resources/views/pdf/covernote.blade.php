<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 28mm 22mm 24mm; }
        body { color: #171717; font-family: DejaVu Sans, sans-serif; font-size: 10.5pt; line-height: 1.55; }
        h1 { font-size: 16pt; letter-spacing: .4pt; margin: 0; text-align: center; }
        h2 { border-bottom: 1px solid #a3a3a3; font-size: 11pt; margin: 22px 0 8px; padding-bottom: 4px; }
        p { margin: 8px 0; }
        table { border-collapse: collapse; width: 100%; }
        .identity td { border-bottom: 1px solid #d4d4d4; padding: 5px 0; vertical-align: top; }
        .identity td:first-child { color: #525252; width: 34%; }
        .grid th, .grid td { border: 1px solid #a3a3a3; padding: 6px; text-align: left; vertical-align: top; }
        .grid th { background: #f5f5f5; font-weight: bold; }
        .intro { margin: 22px 0; }
        .period { background: #f5f5f5; border: 1px solid #d4d4d4; margin-top: 10px; padding: 10px; }
        .signature { margin-top: 42px; text-align: right; }
        .signature-space { height: 64px; }
        .muted { color: #525252; }
        .small { font-size: 9pt; }
        .page-break { page-break-before: always; }
    </style>
</head>
<body>
    <table class="identity">
        <tr>
            <td><strong>{{ $order->notary?->name ?? 'Notaris' }}</strong><br>{{ $order->notary?->address ?? '' }}</td>
            <td style="text-align: right">{{ $order->branch?->name ?? 'PT BPR BKK Jateng (Perseroda)' }}<br>{{ $order->branch?->address ?? '' }}</td>
        </tr>
    </table>

    <h1 style="margin-top: 26px">{{ $extension ? 'COVERNOTE PERPANJANGAN' : 'COVERNOTE' }}</h1>
    <p style="text-align: center" class="muted">Ringkasan pekerjaan notaris untuk order {{ $order->order_no }}</p>

    <p class="intro">
        {{ $extension ? 'Dokumen ini mencatat perpanjangan masa berlaku covernote untuk order berikut.' : 'Dokumen ini merangkum informasi kredit, agunan, dan pekerjaan notaris pada order berikut.' }}
    </p>

    <h2>Informasi order dan kredit</h2>
    <table class="identity">
        <tr><td>Nomor order</td><td>{{ $order->order_no }}</td></tr>
        <tr><td>Nama debitur</td><td>{{ $order->customer_name }}</td></tr>
        <tr><td>Nomor rekening</td><td>{{ $order->no_rekening ?: '-' }}</td></tr>
        <tr><td>Jenis fasilitas</td><td>{{ $order->status_kredit ?: '-' }}</td></tr>
        <tr><td>Plafon kredit</td><td>{{ $order->plafon !== null ? 'Rp '.number_format((float) $order->plafon, 0, ',', '.') : '-' }}</td></tr>
        <tr><td>Tanggal realisasi</td><td>{{ $order->tgl_realisasi?->format('d/m/Y') ?? '-' }}</td></tr>
        <tr><td>Tanggal jatuh tempo kredit</td><td>{{ $order->tgl_jatuh_tempo?->format('d/m/Y') ?? '-' }}</td></tr>
        <tr><td>Cabang</td><td>{{ trim(($order->branch?->code ?? '').' '.($order->branch?->name ?? '')) ?: '-' }}</td></tr>
    </table>

    <div class="period">
        <strong>Masa berlaku covernote</strong><br>
        Tanggal penerbitan: {{ $issuedOn->format('d/m/Y') }}<br>
        Berlaku mulai: {{ $validFrom->format('d/m/Y') }}<br>
        Berlaku sampai: {{ $validUntil->format('d/m/Y') }}
        @if($extension && $order->covernote_end)
            <br>Masa berlaku sebelumnya sampai: {{ $order->covernote_end->format('d/m/Y') }}
        @endif
    </div>

    <h2>Rincian agunan dan pekerjaan</h2>
    @foreach($order->collaterals as $index => $collateral)
        <table class="identity" style="margin-bottom: 12px">
            <tr><td>Agunan {{ $index + 1 }}</td><td><strong>{{ $collateral->nama_agunan ?: $collateral->jobType?->name ?: 'Agunan' }}</strong></td></tr>
            <tr><td>ID agunan</td><td>{{ $collateral->agunan_id ?: '-' }}</td></tr>
            <tr><td>Deskripsi objek</td><td>{{ $collateral->deskripsi_agunan ?: '-' }}</td></tr>
            <tr><td>Jenis pekerjaan</td><td>{{ $collateral->jobs->pluck('jobType.name')->filter()->unique()->implode(', ') ?: $collateral->jobType?->name ?: '-' }}</td></tr>
            <tr><td>Deskripsi pekerjaan</td><td>{{ $collateral->jobs->pluck('deskripsi_pekerjaan')->filter()->unique()->implode('; ') ?: '-' }}</td></tr>
        </table>
    @endforeach

    @if($order->stepFees->isNotEmpty())
        <h2>Langkah pekerjaan dan biaya</h2>
        <table class="grid">
            <thead><tr><th>Agunan</th><th>Langkah</th><th>Nominal</th></tr></thead>
            <tbody>
                @foreach($order->stepFees as $fee)
                    <tr>
                        <td>{{ $order->collaterals->firstWhere('id', $fee->order_collateral_id)?->nama_agunan ?? 'Agunan' }}</td>
                        <td>{{ $fee->step_name }}</td>
                        <td>Rp {{ number_format((float) $fee->amount, 0, ',', '.') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if($order->komitmen_penyelesaian)
        <h2>Komitmen penyelesaian</h2>
        <p>Pekerjaan ditargetkan selesai pada {{ $order->komitmen_penyelesaian->format('d/m/Y') }}.</p>
    @endif

    @if($order->keterangan)
        <h2>Keterangan pekerjaan</h2>
        <p>{{ $order->keterangan }}</p>
    @endif

    <p class="intro">Informasi dalam covernote ini disusun dari data order yang tercatat di SIMONTOK.</p>
    <div class="signature">
        <div>{{ $order->branch?->name ?? '' }}, {{ $issuedOn->format('d/m/Y') }}</div>
        <div class="muted">Notaris</div>
        <div class="signature-space"></div>
        <strong>{{ $order->notary?->name ?? 'Notaris' }}</strong>
    </div>
    <p class="small muted" style="margin-top: 32px">Dihasilkan melalui SIMONTOK · Order {{ $order->order_no }} · {{ $issuedOn->format('d/m/Y H:i') }}</p>
</body>
</html>
