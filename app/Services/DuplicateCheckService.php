<?php

namespace App\Services;

use App\Models\Classification;
use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Personnel;
use App\Models\Plant;
use App\Models\Supplier;
use App\Models\SupplierCatalogItem;
use App\Models\User;
use Illuminate\Support\Carbon;

class DuplicateCheckService
{
    public function normalizeText(?string $value): string
    {
        $clean = preg_replace('/\s+/', ' ', trim((string) ($value ?? ''))) ?? '';
        if ($clean === '' || strtoupper($clean) === 'N/A') {
            return '';
        }

        return mb_strtolower($clean);
    }

    public function normalizePhone(?string $value): string
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '' || strtoupper($raw) === 'N/A') {
            return '';
        }

        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (strlen($digits) < 7) {
            return '';
        }

        // Normalize Philippine mobile formats (+639XXXXXXXXX / 639XXXXXXXXX / 9XXXXXXXXX -> 09XXXXXXXXX)
        if (str_starts_with($digits, '639') && strlen($digits) === 12) {
            return '0'.substr($digits, 2);
        }
        if (str_starts_with($digits, '9') && strlen($digits) === 10) {
            return '0'.$digits;
        }

        return $digits;
    }

    /**
     * Find existing customers matching phone number, FB/display name, or full name.
     *
     * @param  array<string, mixed>  $input
     * @return array<int, array<string, mixed>>
     */
    public function findDuplicateCustomers(array $input, ?int $ignoreId = null): array
    {
        $fbNorm = $this->normalizeText($input['fb_name'] ?? null);
        $firstRaw = trim((string) ($input['first_name'] ?? ''));
        $lastRaw = trim((string) ($input['last_name'] ?? ''));
        $combinedName = trim($firstRaw.' '.$lastRaw);
        if ($combinedName === '' && ! empty($input['full_name'])) {
            $combinedName = trim((string) $input['full_name']);
        }
        $nameNorm = $this->normalizeText($combinedName);
        $phoneNorm = $this->normalizePhone($input['contact_no'] ?? null);

        if ($fbNorm === '' && $nameNorm === '' && $phoneNorm === '') {
            return [];
        }

        $customers = Customer::query()
            ->withCount('orders')
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->get(['id', 'first_name', 'last_name', 'fb_name', 'contact_no', 'address', 'landmark']);

        $matches = [];
        foreach ($customers as $c) {
            $cFb = $this->normalizeText($c->fb_name);
            $cName = $this->normalizeText(trim(($c->first_name ?? '').' '.($c->last_name ?? '')));
            $cPhone = $this->normalizePhone($c->contact_no);

            $reasons = [];
            if ($phoneNorm !== '' && $cPhone !== '' && $phoneNorm === $cPhone) {
                $reasons[] = 'Same phone number';
            }
            if ($fbNorm !== '' && ($cFb === $fbNorm || ($cName !== '' && $cName === $fbNorm))) {
                $reasons[] = 'Same FB / display name';
            }
            if ($nameNorm !== '' && ($cName === $nameNorm || ($cFb !== '' && $cFb === $nameNorm))) {
                if (! in_array('Same FB / display name', $reasons, true) || $cName === $nameNorm) {
                    $reasons[] = 'Same name';
                }
            }

            if ($reasons === []) {
                continue;
            }

            $matches[] = [
                'id' => $c->id,
                'full_name' => $c->displayName(),
                'real_name' => $c->realName(),
                'secondary_name' => $c->secondaryName(),
                'fb_name' => $c->fb_name,
                'contact_no' => $c->contact_no,
                'address' => $c->address,
                'landmark' => $c->landmark,
                'orders_count' => (int) $c->orders_count,
                'reasons' => array_values(array_unique($reasons)),
            ];
        }

        // Prioritize phone matches first, then customers with existing orders
        usort($matches, function (array $a, array $b): int {
            $aPhone = in_array('Same phone number', $a['reasons'], true) ? 1 : 0;
            $bPhone = in_array('Same phone number', $b['reasons'], true) ? 1 : 0;
            if ($aPhone !== $bPhone) {
                return $bPhone <=> $aPhone;
            }

            return $b['orders_count'] <=> $a['orders_count'];
        });

        return array_slice($matches, 0, 5);
    }

    /**
     * Find identical orders created recently for the same customer to guard against accidental double-submission.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    public function findRecentDuplicateOrders(
        int $customerId,
        array $items,
        string $priceType = 'retail',
        float $orderDiscount = 0.0,
        string $status = 'waiting_delivery',
        int $windowMinutes = 10,
        float $shippingFee = 0.0,
    ): array {
        if ($customerId <= 0) {
            return [];
        }

        $targetSignature = $this->buildItemsSignature($items);
        $cutoff = Carbon::now()->subMinutes(max(1, $windowMinutes));

        $recentOrders = Order::query()
            ->where('customer_id', $customerId)
            ->where('status', '!=', 'cancelled')
            ->where('created_at', '>=', $cutoff)
            ->with(['items.plant:id,name'])
            ->orderByDesc('id')
            ->limit(15)
            ->get();

        $matches = [];
        foreach ($recentOrders as $order) {
            $orderItemsArr = $order->items->map(fn (OrderItem $i) => [
                'plant_id' => (int) $i->plant_id,
                'quantity' => (int) $i->quantity,
                'is_freebie' => (bool) $i->is_freebie,
            ])->all();

            $orderSignature = $this->buildItemsSignature($orderItemsArr);
            if ($orderSignature !== $targetSignature) {
                continue;
            }

            if ($order->status !== $status) {
                continue;
            }

            if ($order->price_type !== $priceType) {
                continue;
            }

            if (abs((float) ($order->order_discount ?? 0) - $orderDiscount) > 0.01) {
                continue;
            }

            if (abs((float) ($order->shipping_fee ?? 0) - $shippingFee) > 0.01) {
                continue;
            }

            $gross = (float) $order->items->sum(fn (OrderItem $i) => (float) ($i->unit_price ?? 0) * (int) $i->quantity);
            $net = round(max(0.0, $gross - (float) ($order->order_discount ?? 0)) + max(0.0, (float) ($order->shipping_fee ?? 0)), 2);
            $summary = $order->items->isEmpty()
                ? 'No plants yet'
                : $order->items
                    ->map(fn (OrderItem $i) => "{$i->quantity}× ".($i->plant?->name ?? 'Plant').($i->is_freebie ? ' (Freebie)' : ''))
                    ->take(3)
                    ->implode(', ')
                    .($order->items->count() > 3 ? ' +'.($order->items->count() - 3).' more' : '');

            $matches[] = [
                'id' => $order->id,
                'status' => $order->status,
                'ordered_at' => $order->ordered_at,
                'created_at_human' => $order->created_at?->diffForHumans() ?? 'just now',
                'items_summary' => $summary,
                'net_total' => $net,
            ];
        }

        return array_slice($matches, 0, 3);
    }

    /**
     * Build a canonical order item signature like "3:2|7:5" sorted by plant_id.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private function buildItemsSignature(array $items): string
    {
        if ($items === []) {
            return 'empty';
        }

        $grouped = [];
        foreach ($items as $item) {
            $pid = (int) ($item['plant_id'] ?? 0);
            $qty = (int) ($item['quantity'] ?? 0);
            if ($pid <= 0 || $qty <= 0) {
                continue;
            }
            $key = "{$pid}:".(! empty($item['is_freebie']) ? '1' : '0');
            $grouped[$key] = ($grouped[$key] ?? 0) + $qty;
        }

        if ($grouped === []) {
            return 'empty';
        }

        ksort($grouped);
        $parts = [];
        foreach ($grouped as $key => $qty) {
            $parts[] = "{$key}:{$qty}";
        }

        return implode('|', $parts);
    }

    public function findDuplicatePlant(string $name, ?int $ignoreId = null, ?string $size = null): ?Plant
    {
        $target = $this->normalizeText($name);
        if ($target === '') {
            return null;
        }
        $targetSize = $this->normalizeText($size);

        $plants = Plant::query()
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->get(['id', 'name', 'size']);

        foreach ($plants as $plant) {
            if ($this->normalizeText($plant->name) === $target && $this->normalizeText($plant->size) === $targetSize) {
                return $plant;
            }
        }

        return null;
    }

    public function findDuplicateClassification(string $name, ?int $ignoreId = null): ?Classification
    {
        $target = $this->normalizeText($name);
        if ($target === '') {
            return null;
        }

        $rows = Classification::query()
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->get(['id', 'name']);

        foreach ($rows as $row) {
            if ($this->normalizeText($row->name) === $target) {
                return $row;
            }
        }

        return null;
    }

    public function findDuplicateSupplier(string $name, ?int $ignoreId = null): ?Supplier
    {
        $target = $this->normalizeText($name);
        if ($target === '') {
            return null;
        }

        $rows = Supplier::query()
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->get(['id', 'name']);

        foreach ($rows as $row) {
            if ($this->normalizeText($row->name) === $target) {
                return $row;
            }
        }

        return null;
    }

    public function findMatchingSupplierCatalogItem(int $supplierId, string $name, string $size = ''): ?SupplierCatalogItem
    {
        $nameNorm = $this->normalizeText($name);
        $sizeNorm = $this->normalizeText($size);

        $rows = SupplierCatalogItem::query()
            ->where('supplier_id', $supplierId)
            ->get();

        foreach ($rows as $row) {
            if ($this->normalizeText($row->name) === $nameNorm && $this->normalizeText($row->size) === $sizeNorm) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Check if a personnel record duplicates an existing staff member's full name, phone, or email.
     *
     * @param  array<string, mixed>  $input
     * @return array{field: string, message: string}|null
     */
    public function findDuplicatePersonnel(array $input, ?int $ignoreId = null): ?array
    {
        $nameNorm = $this->normalizeText(trim(((string) ($input['first_name'] ?? '')).' '.((string) ($input['last_name'] ?? ''))));
        $phoneNorm = $this->normalizePhone($input['contact_no'] ?? null);
        $emailNorm = $this->normalizeText($input['email'] ?? null);

        $rows = Personnel::query()
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->get(['id', 'first_name', 'last_name', 'contact_no', 'email']);

        foreach ($rows as $p) {
            $existingName = trim($p->first_name.' '.$p->last_name);
            if ($nameNorm !== '' && $this->normalizeText($existingName) === $nameNorm) {
                return [
                    'field' => 'first_name',
                    'message' => "Personnel '{$existingName}' already exists.",
                ];
            }
            if ($phoneNorm !== '' && $this->normalizePhone($p->contact_no) === $phoneNorm) {
                return [
                    'field' => 'contact_no',
                    'message' => "That contact number is already used by {$existingName}.",
                ];
            }
            if ($emailNorm !== '' && $this->normalizeText($p->email) === $emailNorm) {
                return [
                    'field' => 'email',
                    'message' => "That email address is already used by {$existingName}.",
                ];
            }
        }

        return null;
    }

    public function findDuplicateExpenseCategory(string $name, ?int $ignoreId = null): ?ExpenseCategory
    {
        $target = $this->normalizeText($name);
        if ($target === '') {
            return null;
        }

        $rows = ExpenseCategory::query()
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->get(['id', 'name']);

        foreach ($rows as $row) {
            if ($this->normalizeText($row->name) === $target) {
                return $row;
            }
        }

        return null;
    }

    public function findDuplicateUserEmail(string $email, ?int $ignoreId = null): ?User
    {
        $target = $this->normalizeText($email);
        if ($target === '') {
            return null;
        }

        $rows = User::query()
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->get(['id', 'email']);

        foreach ($rows as $row) {
            if ($this->normalizeText($row->email) === $target) {
                return $row;
            }
        }

        return null;
    }
}
