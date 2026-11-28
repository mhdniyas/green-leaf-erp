<?php

declare(strict_types=1);

namespace App\Http\Requests\Web\Admin;

use Illuminate\Foundation\Http\FormRequest;

class AllCreditNotesReportRequest extends FormRequest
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
            'timeframe' => ['nullable', 'string', 'in:today,yesterday,this_week,this_month,custom'],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date', 'after_or_equal:from_date'],
            'report_type' => ['nullable', 'string', 'in:detailed,summary'],
            'module' => ['nullable', 'string', 'in:all,shop,warehouse,purchase'],
            'shop_id' => ['nullable', 'integer', 'min:1'],
            'warehouse_id' => ['nullable', 'integer', 'min:1'],
            'supplier_id' => ['nullable', 'integer', 'min:1'],
            'purchaser_id' => ['nullable', 'integer', 'min:1'],
            'dataset' => ['nullable', 'string', 'in:bundle,daily_consolidated,shop_register,warehouse_register,purchase_register,shop_adjustments,warehouse_adjustments,purchase_adjustments,shop_summary,warehouse_summary,vendor_summary,purchaser_summary'],
            'date' => ['nullable', 'date'],
        ];
    }
}
