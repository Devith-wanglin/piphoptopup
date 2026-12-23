<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\PinCode;
use App\Services\Roblox\PinStockService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AdminPinService
{
    private const int DEFAULT_PER_PAGE = 20;

    public function __construct(private readonly PinStockService $pins) {}

    /**
     * List the PINs, newest first, with the stock of every value. The codes are always masked.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function list(array $filters): array
    {
        $page = PinCode::with('order:id,order_number')
            ->when($filters['status'] ?? null, fn (Builder $query, string $status): Builder => $query->where('status', $status))
            ->when($filters['value_usd'] ?? null, fn (Builder $query, string $value): Builder => $query->where('value_usd', $value))
            ->orderByDesc('id')
            ->paginate(
                perPage: (int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE),
                page: (int) ($filters['page'] ?? 1),
            );
        $lowValues = array_column($this->pins->lowStockAlert(), 'value_usd');

        return [
            'data' => array_map(fn (PinCode $pin): array => [
                'id' => $pin->id,
                'masked_code' => $pin->maskedCode(),
                'value_usd' => $pin->value_usd,
                'status' => $pin->status->value,
                'order_id' => $pin->order_id,
                'order_number' => $pin->order?->order_number,
                'used_at' => $pin->used_at?->toIso8601ZuluString(),
                'created_at' => $pin->created_at->toIso8601ZuluString(),
            ], $page->items()),
            'stock' => array_map(
                fn (array $count): array => [...$count, 'is_low' => in_array($count['value_usd'], $lowValues, true)],
                $this->pins->counts(),
            ),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ];
    }

    /**
     * Add codes to the stock. A code that was ever added before is skipped, or two customers could buy the same one.
     *
     * @param  list<string>  $codes
     * @return array{added: int, skipped: int}
     */
    public function add(int $valueUsd, array $codes, int $adminId): array
    {
        $byHash = [];

        foreach ($codes as $code) {
            $byHash[PinCode::hashOf($code)] ??= $code;
        }

        $added = DB::transaction(function () use ($byHash, $valueUsd): int {
            $known = PinCode::whereIn('code_hash', array_keys($byHash))->pluck('code_hash')->all();
            $new = array_diff_key($byHash, array_flip($known));

            foreach ($new as $hash => $code) {
                PinCode::create(['code' => $code, 'code_hash' => $hash, 'value_usd' => $valueUsd]);
            }

            return count($new);
        });

        Log::info('admin.pin.added', ['value_usd' => $valueUsd, 'added' => $added, 'admin_id' => $adminId]);

        return ['added' => $added, 'skipped' => count($codes) - $added];
    }
}
