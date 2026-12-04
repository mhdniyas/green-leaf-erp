<?php

declare(strict_types=1);

namespace App\Http\Requests\Web\Inventory;

use App\Enums\Inventory\ProductGrade;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StoreStockAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user?->can('inventory.stock.adjust')
            && ($user->isMainAdmin() || $user->hasRole('admin') || $user->canAccessWarehouse((int) $this->input('warehouse_id')));
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('grade') && $this->input('grade') !== null && $this->input('grade') !== '') {
            $resolved = ProductGrade::tryResolve((string) $this->input('grade'));
            if ($resolved !== null) {
                $this->merge(['grade' => $resolved->value]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'counted_qty' => ['required', 'numeric', 'min:0'],
            'system_qty' => ['required', 'numeric'],
            'business_date' => ['required', 'date', 'before_or_equal:today'],
            'preset_reason' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'grade' => [
                'required',
                'string',
                'max:20',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if ($value !== null && $value !== '' && ProductGrade::tryResolve((string) $value) === null) {
                        $fail('The selected grade is invalid.');
                    }
                },
            ],
        ];
    }
}
