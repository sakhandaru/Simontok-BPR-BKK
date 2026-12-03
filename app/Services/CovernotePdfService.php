<?php

namespace App\Services;

use App\Models\Order;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;

class CovernotePdfService
{
    public function generate(Order $order, Carbon|string $issuedOn, Carbon|string $validFrom, Carbon|string $validUntil, bool $extension = false): string
    {
        $order->loadMissing([
            'branch:id,code,name,address',
            'notary:id,name,address',
            'collaterals.jobs.jobType:id,code,name',
            'stepFees' => fn ($query) => $query->orderBy('order_collateral_id')->orderBy('sort_order')->orderBy('id'),
        ]);

        return Pdf::loadView('pdf.covernote', [
            'order' => $order,
            'issuedOn' => Carbon::parse($issuedOn),
            'validFrom' => Carbon::parse($validFrom),
            'validUntil' => Carbon::parse($validUntil),
            'extension' => $extension,
        ])->setPaper('a4')->output();
    }
}
