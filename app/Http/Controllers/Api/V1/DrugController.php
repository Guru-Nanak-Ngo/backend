<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\StockMovementReason;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Drug;
use App\Models\DrugStockMovement;
use App\Services\Pharmacy\StockLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Pharmacy drug catalogue and stock on hand.
 */
class DrugController extends Controller
{
    public function __construct(private StockLedger $stock) {}

    /**
     * Catalogue for the pharmacy and the doctor's prescription picker.
     */
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('pharmacy.view') || $request->user()->can('prescriptions.create'), 403);
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:60'],
            'low_stock' => ['nullable', 'boolean'],
            'include_inactive' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $drugs = Drug::query()
            ->when(! $request->boolean('include_inactive'), fn ($query) => $query->where('is_active', true))
            ->when($data['q'] ?? null, fn ($query, string $term) => $query->search($term))
            ->when($request->boolean('low_stock'), fn ($query) => $query->lowStock())
            ->orderBy('name')->orderBy('strength')
            ->paginate($data['per_page'] ?? 50);

        return ApiResponse::success($drugs->through(fn (Drug $drug) => self::present($drug)));
    }

    public function show(Drug $drug): JsonResponse
    {
        Gate::authorize('pharmacy.view');

        return ApiResponse::success(self::present($drug));
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('pharmacy.create');
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', 'alpha_dash', Rule::unique('drugs', 'code')],
            ...$this->rules(),
            'stock_quantity' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ]);
        $opening = (int) ($data['stock_quantity'] ?? 0);

        $drug = Drug::query()->create([...$data, 'code' => strtoupper($data['code']), 'stock_quantity' => 0]);

        if ($opening > 0) {
            $this->stock->move($drug, $opening, StockMovementReason::Restock, $request->user(), null, 'Opening stock');
        }

        return ApiResponse::created(self::present($drug->refresh()), "{$drug->displayName()} added to the catalogue.");
    }

    public function update(Request $request, Drug $drug): JsonResponse
    {
        Gate::authorize('pharmacy.update');
        $data = $request->validate(collect($this->rules())->map(fn (array $rules) => ['sometimes', ...array_diff($rules, ['required'])])->all());

        $drug->update($data);

        return ApiResponse::success(self::present($drug), 'Drug updated.');
    }

    /**
     * Restock (+), adjust (+/-) or record a return (+). Dispensing deducts automatically.
     */
    public function adjustStock(Request $request, Drug $drug): JsonResponse
    {
        Gate::authorize('pharmacy.update');
        $data = $request->validate([
            'change' => ['required', 'integer', 'between:-1000000,1000000', 'not_in:0'],
            'reason' => ['required', Rule::in(['restock', 'adjustment', 'return'])],
            'note' => [$request->input('reason') === 'adjustment' ? 'required' : 'nullable', 'string', 'max:500'],
            'reference' => ['nullable', 'string', 'max:50'],
        ], ['note.required' => 'Explain the adjustment (e.g. "expired", "count correction").']);

        if ($data['reason'] !== 'adjustment' && $data['change'] < 0) {
            return ApiResponse::error('Restocks and returns add stock. Use an adjustment to remove stock.', 422);
        }

        $this->stock->move($drug, (int) $data['change'], StockMovementReason::from($data['reason']), $request->user(), $data['reference'] ?? null, $data['note'] ?? null);

        return ApiResponse::success(self::present($drug->refresh()), "Stock updated: {$drug->stock_quantity} {$this->stock->plural($drug->unit, $drug->stock_quantity)} on hand.");
    }

    public function movements(Drug $drug): JsonResponse
    {
        Gate::authorize('pharmacy.view');

        $movements = $drug->movements()->with('user')->reorder()->latest('id')->paginate(50)
            ->through(fn (DrugStockMovement $movement) => [
                'change' => $movement->change,
                'balance_after' => $movement->balance_after,
                'reason' => $movement->reason->value,
                'reference' => $movement->reference,
                'note' => $movement->note,
                'by' => $movement->user?->name,
                'at' => $movement->created_at->toIso8601String(),
            ]);

        return ApiResponse::success($movements);
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(Drug $drug): array
    {
        return [
            'code' => $drug->code,
            'name' => $drug->name,
            'generic_name' => $drug->generic_name,
            'form' => $drug->form,
            'strength' => $drug->strength,
            'display_name' => $drug->displayName(),
            'unit' => $drug->unit,
            'unit_price' => (float) $drug->unit_price,
            'stock_quantity' => $drug->stock_quantity,
            'reorder_level' => $drug->reorder_level,
            'low_stock' => $drug->isLowStock(),
            'in_stock' => $drug->stock_quantity > 0,
            'is_active' => $drug->is_active,
        ];
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'generic_name' => ['nullable', 'string', 'max:150'],
            'form' => ['required', 'string', 'max:30'],
            'strength' => ['nullable', 'string', 'max:50'],
            'unit' => ['required', 'string', 'max:20'],
            'unit_price' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'reorder_level' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
