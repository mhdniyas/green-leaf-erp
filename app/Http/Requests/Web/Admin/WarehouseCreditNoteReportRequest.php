<?php

declare(strict_types=1);

namespace App\Http\Requests\Web\Admin;

use App\Enums\Inventory\ProductGrade;
use App\Enums\Warehouse\WarehouseCreditInventoryAction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class WarehouseCreditNoteReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'timeframe' => ['nullable', 'string', Rule::in(['today', 'yesterday', 'this_week', 'this_month', 'prev_month', 'custom'])],
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from_date'],
            'warehouse_id' => ['nullable', 'integer', 'min:1', 'exists:warehouses,id'],
            'inventory_action' => ['nullable', 'string', Rule::in(array_merge(['all', ''], array_column(WarehouseCreditInventoryAction::cases(), 'value')))],
            'product_id' => ['nullable', 'integer', 'min:1', 'exists:products,id'],
            'grade' => ['nullable', 'string', Rule::in(array_merge(['all', ''], array_column(ProductGrade::cases(), 'value')))],
            'report_type' => ['nullable', 'string', Rule::in(['detailed', 'summary'])],
            'dataset' => ['nullable', 'string', Rule::in(['register', 'adjustments', 'daily', 'warehouse', 'daily_warehouse', 'bundle'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
