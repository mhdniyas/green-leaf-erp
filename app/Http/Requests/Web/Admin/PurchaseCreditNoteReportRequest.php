<?php

declare(strict_types=1);

namespace App\Http\Requests\Web\Admin;

use App\Enums\Purchasing\PurchaseCreditInventoryAction;
use App\Enums\Purchasing\PurchaseCreditMoneyEffect;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PurchaseCreditNoteReportRequest extends FormRequest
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
            'supplier_id' => ['nullable', 'integer', 'min:1', 'exists:suppliers,id'],
            'purchaser_id' => ['nullable', 'string', 'max:32'],
            'money_effect' => ['nullable', 'string', Rule::in(array_merge(['all', ''], array_column(PurchaseCreditMoneyEffect::cases(), 'value')))],
            'inventory_action' => ['nullable', 'string', Rule::in(array_merge(['all', ''], array_column(PurchaseCreditInventoryAction::cases(), 'value')))],
            'report_type' => ['nullable', 'string', Rule::in(['detailed', 'summary'])],
            'dataset' => ['nullable', 'string', Rule::in(['register', 'adjustments', 'applications', 'daily', 'vendor', 'daily_vendor', 'purchaser', 'bundle'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
