<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class WarehouseCreditNoteStockDisplayTest extends TestCase
{
    public function test_form_displays_all_available_stock_with_sorted_breakdown_and_rejects_stale_responses(): void
    {
        $script = <<<'JS'
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const blade = fs.readFileSync(process.argv[1], 'utf8');
const start = blade.indexOf('function warehouseCreditNoteForm(config)');
vm.runInThisContext(blade.slice(start, blade.indexOf('</script>', start)));
assert.match(blade, /x-text="stockQuantity\(row\.warehouse_stock_total, row\)"/);
const form = warehouseCreditNoteForm({
    warehouseId: '2', stockUrl: '/single', bulkStockUrl: '/bulk',
    rows: [{product_id: 3, grade: 'A', unit: 'BAG 50 KG', units: [{unit: 'kg'}, {unit: 'BAG 50 KG'}], valuation_rate: 0}],
});
const row = form.rows[0];
const mixed = {available_qty: 0, warehouse_stock_total: 825, grade_stock: {A: 0, B: 0, C: 0, U: 825}, estimated_fifo_rate: 0};
let summary = mixed;
const response = data => ({ok: true, json: async () => data});
global.fetch = async url => response(url === '/bulk' ? {items: {'3:A': summary}} : summary);
(async () => {
    await form.fetchBulkRowStock();
    assert.equal(row.available_qty, 0);
    assert.equal(row.warehouse_stock_total, 825);
    assert.equal(form.stockQuantity(row.warehouse_stock_total, row), '825.000 kg');
    assert.equal(form.stockBreakdown(row), 'Mixed: 825.000 kg');
    assert.equal(row.grade, 'A');

    row.grade = 'U';
    summary = {...mixed, available_qty: 825};
    await form.fetchRowStock(0);
    assert.equal(row.available_qty, 825);
    assert.equal(row.warehouse_stock_total, 825);

    summary = {available_qty: 225, warehouse_stock_total: 825, grade_stock: {A: 600, B: 0, C: 0, U: 225}};
    await form.fetchRowStock(0);
    assert.equal(form.stockQuantity(row.warehouse_stock_total, row), '825.000 kg');
    assert.equal(form.stockBreakdown(row), 'Sorted A: 600.000 kg · Mixed: 225.000 kg');

    let finishOld;
    global.fetch = () => new Promise(resolve => {finishOld = resolve;});
    const pending = form.fetchRowStock(0);
    form.warehouseId = '';
    form.refreshAllStock();
    assert.equal(row.warehouse_stock_total, null);
    assert.equal(row.loading_stock, false);
    finishOld(response(mixed));
    await pending;
    assert.equal(row.warehouse_stock_total, null);
    assert.equal(form.stockQuantity(row.warehouse_stock_total, row), '—');

    form.warehouseId = '1';
    global.fetch = async () => {throw new Error('Offline');};
    await form.fetchRowStock(0);
    assert.equal(row.warehouse_stock_total, null);
    assert.notEqual(row.stock_error, '');
    console.log('All-grade stock display and stale response checks passed.');
})().catch(error => {console.error(error); process.exitCode = 1;});
JS;

        $process = new Process(['node', '-e', $script, dirname(__DIR__, 2).'/resources/views/admin/cashbook/warehouse-credit-notes/create.blade.php']);
        $process->run();

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $this->assertStringContainsString('All-grade stock display and stale response checks passed.', $process->getOutput());
    }
}
