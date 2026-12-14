<?php

namespace App\Http\Controllers\Simontok;

use App\Contracts\CoreAccountProvider;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CoreAccountController extends Controller
{
    public function __construct(private readonly CoreAccountProvider $provider) {}

    public function search(Request $request): JsonResponse
    {
        $data = $request->validate([
            'query' => ['required', 'string', 'min:3', 'max:100'],
            'branch_code' => ['nullable', 'string', 'max:10'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $accounts = $this->provider->search($data['query'], $this->branchCode($request, $data['branch_code'] ?? null), (int) ($data['limit'] ?? 20));

        return response()->json([
            'data' => $this->withStoredRealizationDates($accounts),
            'provider' => config('core.provider'),
        ]);
    }

    public function show(Request $request, string $accountId): JsonResponse
    {
        $data = $request->validate(['account_number' => ['nullable', 'string', 'min:3', 'max:30']]);
        $account = $this->provider->find($accountId, $this->branchCode($request), $data['account_number'] ?? null);

        abort_unless($account !== null, 404, 'Rekening tidak ditemukan.');
        $account = $this->withStoredRealizationDates([$account])[0];

        return response()->json([
            'data' => $account,
            'provider' => config('core.provider'),
        ]);
    }

    public function collaterals(Request $request, string $accountId): JsonResponse
    {
        $data = $request->validate(['account_number' => ['nullable', 'string', 'min:3', 'max:30']]);

        return response()->json([
            'data' => $this->provider->collaterals($accountId, $this->branchCode($request), $data['account_number'] ?? null),
            'provider' => config('core.provider'),
        ]);
    }

    public function branches(Request $request): JsonResponse
    {
        $active = $request->boolean('active', true);

        return response()->json([
            'data' => $this->provider->branches($active),
            'provider' => config('core.provider'),
        ]);
    }

    private function branchCode(Request $request, ?string $requestedCode = null): ?string
    {
        $branchId = $request->user()->branchScopeId();

        if ($branchId === null) {
            return $requestedCode;
        }
        $code = Branch::whereKey($branchId)->where('is_active', true)->value('code');
        abort_if($code === null, 403);

        abort_if($requestedCode !== null && $requestedCode !== $code, 403);

        return $code;
    }

    /** @param array<int, array<string, mixed>> $accounts
     *  @return array<int, array<string, mixed>>
     */
    private function withStoredRealizationDates(array $accounts): array
    {
        $accountNumbers = collect($accounts)->pluck('account_number')->filter()->unique()->values();
        if ($accountNumbers->isEmpty()) {
            return $accounts;
        }

        $storedDates = Order::query()
            ->with('branch:id,code')
            ->whereIn('no_rekening', $accountNumbers)
            ->whereNotNull('tgl_realisasi')
            ->orderByDesc('core_synced_at')
            ->orderByDesc('updated_at')
            ->get(['no_rekening', 'branch_id', 'tgl_realisasi'])
            ->reduce(function (array $dates, Order $order): array {
                $key = ($order->branch?->code ?? '').'|'.$order->no_rekening;
                if (! isset($dates[$key])) {
                    $dates[$key] = $order->tgl_realisasi?->format('Y-m-d');
                }

                return $dates;
            }, []);

        return array_map(function (array $account) use ($storedDates): array {
            $credit = (array) ($account['credit'] ?? []);
            $hasRealizationDate = filled($credit['realization_date'] ?? null);
            $key = (string) data_get($account, 'branch.code', '').'|'.($account['account_number'] ?? '');

            if (! $hasRealizationDate && filled($storedDates[$key] ?? null)) {
                $account['credit'] = [...$credit, 'realization_date' => $storedDates[$key]];
            }

            return $account;
        }, $accounts);
    }
}
