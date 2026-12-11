<?php

namespace App\Http\Controllers;

use App\Models\Delivery;
use App\Models\Expense;
use App\Services\ExpenseService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExpenseController extends Controller
{
    public function index(Request $request, ExpenseService $service): Response
    {
        $filters = [
            'search' => trim((string) $request->query('search', '')),
            'scope' => in_array($request->query('scope'), ['all', 'general', 'delivery'], true)
                ? (string) $request->query('scope')
                : 'all',
            'category_id' => $request->query('category_id') ? (int) $request->query('category_id') : '',
            'delivery_id' => $request->query('delivery_id') ? (int) $request->query('delivery_id') : '',
            'date_from' => trim((string) $request->query('date_from', '')),
            'date_to' => trim((string) $request->query('date_to', '')),
        ];

        $sort = (string) $request->query('sort', 'expense_date');
        $dir = strtolower((string) $request->query('dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $baseQuery = $service->buildFilteredQuery($filters);

        $summaryRow = (clone $baseQuery)
            ->selectRaw('COUNT(*) as entry_count')
            ->selectRaw('COALESCE(SUM(amount), 0) as total_expenses')
            ->selectRaw('COALESCE(SUM(CASE WHEN delivery_id IS NULL THEN amount ELSE 0 END), 0) as general_expenses')
            ->selectRaw('COALESCE(SUM(CASE WHEN delivery_id IS NOT NULL THEN amount ELSE 0 END), 0) as delivery_expenses')
            ->first();

        $listQuery = (clone $baseQuery)
            ->with([
                'category:id,name',
                'delivery:id,area,delivery_date,status',
                'user:id,name,username',
            ]);

        match ($sort) {
            'amount' => $listQuery->orderBy('amount', $dir)->orderByDesc('id'),
            'category' => $listQuery->orderBy('expense_category_id', $dir)->orderByDesc('expense_date')->orderByDesc('id'),
            'delivery' => $listQuery->orderBy('delivery_id', $dir)->orderByDesc('expense_date')->orderByDesc('id'),
            default => $listQuery->orderBy('expense_date', $dir)->orderBy('id', $dir),
        };

        $expenses = $listQuery->paginate(25)->withQueryString()->through(function (Expense $e): array {
            return [
                'id' => $e->id,
                'expense_date' => $e->expense_date,
                'expense_category_id' => $e->expense_category_id,
                'category_name' => $e->category?->name ?? 'Other',
                'delivery_id' => $e->delivery_id,
                'delivery_label' => $e->delivery
                    ? "Trip #{$e->delivery->id} · {$e->delivery->area} ({$e->delivery->delivery_date})"
                    : null,
                'delivery_status' => $e->delivery?->status,
                'amount' => round((float) $e->amount, 2),
                'description' => $e->description,
                'logged_by' => $e->user?->name ?? $e->user?->username,
            ];
        });

        $deliveries = Delivery::query()
            ->select(['id', 'area', 'delivery_date', 'status'])
            ->orderByDesc('delivery_date')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (Delivery $d) => [
                'id' => $d->id,
                'area' => $d->area,
                'delivery_date' => $d->delivery_date,
                'status' => $d->status,
                'label' => "Trip #{$d->id} · {$d->area} ({$d->delivery_date})",
            ])
            ->values()
            ->all();

        return Inertia::render('Expenses/Index', [
            'expenses' => $expenses,
            'summary' => [
                'total_expenses' => round((float) ($summaryRow->total_expenses ?? 0), 2),
                'general_expenses' => round((float) ($summaryRow->general_expenses ?? 0), 2),
                'delivery_expenses' => round((float) ($summaryRow->delivery_expenses ?? 0), 2),
                'count' => (int) ($summaryRow->entry_count ?? 0),
            ],
            'categories' => $service->listCategories(),
            'deliveries' => $deliveries,
            'filters' => [
                ...$filters,
                'sort' => in_array($sort, ['expense_date', 'category', 'amount', 'delivery'], true) ? $sort : 'expense_date',
                'dir' => $dir,
            ],
        ]);
    }

    public function store(Request $request, ExpenseService $service): RedirectResponse
    {
        $validated = $this->validateExpense($request);
        $expense = $service->createExpense($validated, $request->user()?->id);

        $msg = $expense->delivery_id
            ? "Added expense to Trip #{$expense->delivery_id} (₱".number_format((float) $expense->amount, 2).').'
            : 'Daily expense recorded (₱'.number_format((float) $expense->amount, 2).').';

        return back()->with('success', $msg);
    }

    public function update(Request $request, Expense $expense, ExpenseService $service): RedirectResponse
    {
        $validated = $this->validateExpense($request);
        $updated = $service->updateExpense($expense, $validated);

        return back()->with('success', 'Expense updated (₱'.number_format((float) $updated->amount, 2).').');
    }

    public function destroy(Expense $expense, ExpenseService $service): RedirectResponse
    {
        $service->deleteExpense($expense);

        return back()->with('success', 'Expense removed.');
    }

    public function storeCategory(Request $request, ExpenseService $service): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
        ]);

        $category = $service->createCategory($validated['name']);

        return back()->with('success', "Expense category \"{$category->name}\" added.");
    }

    public function exportCsv(Request $request, ExpenseService $service): StreamedResponse
    {
        $filters = [
            'search' => trim((string) $request->query('search', '')),
            'scope' => in_array($request->query('scope'), ['all', 'general', 'delivery'], true)
                ? (string) $request->query('scope')
                : 'all',
            'category_id' => $request->query('category_id') ? (int) $request->query('category_id') : '',
            'delivery_id' => $request->query('delivery_id') ? (int) $request->query('delivery_id') : '',
            'date_from' => trim((string) $request->query('date_from', '')),
            'date_to' => trim((string) $request->query('date_to', '')),
        ];

        $rows = $service->buildFilteredQuery($filters)
            ->with(['category:id,name', 'delivery:id,area,delivery_date', 'user:id,name,username'])
            ->orderByDesc('expense_date')
            ->orderByDesc('id')
            ->get();

        $filename = 'lenis-nursery-expenses-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF));
            fputcsv($out, ['Date', 'Category', 'Type', 'Delivery Trip', 'Description', 'Amount', 'Logged By']);

            foreach ($rows as $e) {
                fputcsv($out, [
                    $e->expense_date,
                    $e->category?->name ?? 'Other',
                    $e->delivery_id ? 'Delivery Trip' : 'General Daily',
                    $e->delivery ? "Trip #{$e->delivery->id} · {$e->delivery->area} ({$e->delivery->delivery_date})" : '—',
                    $e->description ?? '',
                    number_format((float) $e->amount, 2, '.', ''),
                    $e->user?->name ?? $e->user?->username ?? '—',
                ]);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function validateExpense(Request $request): array
    {
        return $request->validate([
            'expense_date' => ['required', 'date'],
            'expense_category_id' => ['required', 'integer', 'exists:expense_categories,id'],
            'delivery_id' => ['nullable', 'integer', 'exists:deliveries,id'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);
    }
}
