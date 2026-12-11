<?php

namespace App\Services;

use App\Models\Delivery;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExpenseService
{
    public function ensureDefaultCategories(): void
    {
        if (ExpenseCategory::query()->exists()) {
            return;
        }

        foreach (ExpenseCategory::DEFAULT_CATEGORIES as $name) {
            ExpenseCategory::firstOrCreate(['name' => $name]);
        }
    }

    /**
     * @return array<int, array{id: int, name: string}>
     */
    public function listCategories(): array
    {
        $this->ensureDefaultCategories();

        $categories = ExpenseCategory::query()
            ->get(['id', 'name'])
            ->all();

        usort($categories, function (ExpenseCategory $a, ExpenseCategory $b): int {
            $aOther = strcasecmp($a->name, 'Other') === 0 ? 1 : 0;
            $bOther = strcasecmp($b->name, 'Other') === 0 ? 1 : 0;
            if ($aOther !== $bOther) {
                return $aOther <=> $bOther;
            }

            return strnatcasecmp($a->name, $b->name);
        });

        return array_map(fn (ExpenseCategory $c) => [
            'id' => $c->id,
            'name' => $c->name,
        ], $categories);
    }

    public function getOtherCategoryId(): int
    {
        $this->ensureDefaultCategories();

        $category = ExpenseCategory::firstOrCreate(['name' => 'Other']);

        return $category->id;
    }

    public function createCategory(string $name): ExpenseCategory
    {
        $clean = trim($name);
        if ($clean === '') {
            throw ValidationException::withMessages([
                'name' => 'Enter an expense category name.',
            ]);
        }

        $exists = ExpenseCategory::query()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($clean)])
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'name' => 'This expense category already exists.',
            ]);
        }

        return ExpenseCategory::create(['name' => $clean]);
    }

    public function createExpense(array $data, ?int $userId = null): Expense
    {
        return DB::transaction(function () use ($data, $userId): Expense {
            $deliveryId = ! empty($data['delivery_id']) ? (int) $data['delivery_id'] : null;

            $expense = Expense::create([
                'expense_date' => (string) $data['expense_date'],
                'expense_category_id' => (int) $data['expense_category_id'],
                'delivery_id' => $deliveryId,
                'user_id' => $userId,
                'amount' => round((float) $data['amount'], 2),
                'description' => isset($data['description']) && trim((string) $data['description']) !== ''
                    ? trim((string) $data['description'])
                    : null,
            ]);

            if ($deliveryId !== null) {
                $this->syncDeliveryOtherExpenses($deliveryId);
            }

            return $expense->fresh(['category', 'delivery', 'user']);
        });
    }

    public function updateExpense(Expense $expense, array $data): Expense
    {
        return DB::transaction(function () use ($expense, $data): Expense {
            $oldDeliveryId = $expense->delivery_id ? (int) $expense->delivery_id : null;
            $newDeliveryId = ! empty($data['delivery_id']) ? (int) $data['delivery_id'] : null;

            $expense->update([
                'expense_date' => (string) $data['expense_date'],
                'expense_category_id' => (int) $data['expense_category_id'],
                'delivery_id' => $newDeliveryId,
                'amount' => round((float) $data['amount'], 2),
                'description' => isset($data['description']) && trim((string) $data['description']) !== ''
                    ? trim((string) $data['description'])
                    : null,
            ]);

            if ($oldDeliveryId !== null && $oldDeliveryId !== $newDeliveryId) {
                $this->syncDeliveryOtherExpenses($oldDeliveryId);
            }
            if ($newDeliveryId !== null) {
                $this->syncDeliveryOtherExpenses($newDeliveryId);
            }

            return $expense->fresh(['category', 'delivery', 'user']);
        });
    }

    public function deleteExpense(Expense $expense): void
    {
        DB::transaction(function () use ($expense): void {
            $deliveryId = $expense->delivery_id ? (int) $expense->delivery_id : null;
            $expense->delete();

            if ($deliveryId !== null) {
                $this->syncDeliveryOtherExpenses($deliveryId);
            }
        });
    }

    public function syncDeliveryOtherExpenses(?int $deliveryId): void
    {
        if ($deliveryId === null) {
            return;
        }

        $delivery = Delivery::find($deliveryId);
        if (! $delivery) {
            return;
        }

        $sum = round((float) Expense::query()->where('delivery_id', $deliveryId)->sum('amount'), 2);
        $delivery->update(['other_expenses' => $sum]);
    }

    /**
     * Build shared filtered Expenses query for list and CSV export.
     */
    public function buildFilteredQuery(array $filters): Builder
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $scope = (string) ($filters['scope'] ?? 'all');
        $categoryId = (int) ($filters['category_id'] ?? 0);
        $deliveryId = (int) ($filters['delivery_id'] ?? 0);
        $dateFrom = trim((string) ($filters['date_from'] ?? ''));
        $dateTo = trim((string) ($filters['date_to'] ?? ''));

        return Expense::query()
            ->when($search !== '', function (Builder $q) use ($search): void {
                $q->where(function (Builder $sub) use ($search): void {
                    $sub->where('description', 'like', "%{$search}%")
                        ->orWhereHas('category', fn (Builder $c) => $c->where('name', 'like', "%{$search}%"))
                        ->orWhereHas('delivery', fn (Builder $d) => $d->where('area', 'like', "%{$search}%"));
                });
            })
            ->when($scope === 'general', fn (Builder $q) => $q->whereNull('delivery_id'))
            ->when($scope === 'delivery', fn (Builder $q) => $q->whereNotNull('delivery_id'))
            ->when($categoryId > 0, fn (Builder $q) => $q->where('expense_category_id', $categoryId))
            ->when($deliveryId > 0, fn (Builder $q) => $q->where('delivery_id', $deliveryId))
            ->when($dateFrom !== '', fn (Builder $q) => $q->where('expense_date', '>=', $dateFrom))
            ->when($dateTo !== '', fn (Builder $q) => $q->where('expense_date', '<=', $dateTo));
    }
}
