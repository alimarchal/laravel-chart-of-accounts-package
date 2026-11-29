<?php

use Alimarchal\LaravelChartOfAccounts\Database\Seeders\AccountingDatabaseSeeder;
use Alimarchal\LaravelChartOfAccounts\Exceptions\AccountingException;
use Alimarchal\LaravelChartOfAccounts\Models\AccountingPeriod;
use Alimarchal\LaravelChartOfAccounts\Models\InventoryItem;
use Alimarchal\LaravelChartOfAccounts\Models\StockMovement;
use Alimarchal\LaravelChartOfAccounts\Models\Warehouse;
use Alimarchal\LaravelChartOfAccounts\Services\InventoryService;
use Alimarchal\LaravelChartOfAccounts\Services\PartyDocumentService;
use Alimarchal\LaravelChartOfAccounts\Services\PartyService;
use Alimarchal\LaravelChartOfAccounts\Tests\Fixtures\User;

beforeEach(function (): void {
    $this->seed(AccountingDatabaseSeeder::class);
    $this->actingAs(tap(User::factory()->create(), fn ($user) => $user->assignRole('super-admin')));
    account('1103')->forceFill(['control_type' => 'receivables'])->save();
    account('2101')->forceFill(['control_type' => 'payables'])->save();
    $this->start = AccountingPeriod::query()->orderBy('start_date')->firstOrFail()->start_date->copy()->startOfMonth();
    $this->day = fn (int $n = 1): string => $this->start->copy()->addDays($n - 1)->toDateString();
    $this->inventory = fn () => app(InventoryService::class);
    $this->warehouse = Warehouse::query()->create(['code' => 'MAIN', 'name' => 'Main']);
    $this->item = function (string $sku, string $method) {
        $service = ($this->inventory)();

        return $service->createItem($service->validateItem(['sku' => $sku, 'name' => $sku, 'inventory_account_id' => account('1151')->id, 'cogs_account_id' => account('5202')->id, 'valuation_method' => $method]));
    };
    $this->receive = fn (InventoryItem $item, string $qty, string $cost, int $day) => ($this->inventory)()->move(['type' => 'receipt', 'item_id' => $item->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => $qty, 'unit_cost' => $cost, 'offset_account_id' => account('1101')->id, 'movement_date' => ($this->day)($day)]);
    $this->issue = fn (InventoryItem $item, string $qty, int $day) => ($this->inventory)()->move(['type' => 'issue', 'item_id' => $item->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => $qty, 'movement_date' => ($this->day)($day)])[0];
});

it('issues the oldest cost first for a FIFO item, where the average item blends the costs', function (): void {
    $fifo = ($this->item)('F-1', 'fifo');
    $average = ($this->item)('A-1', 'average');

    foreach ([$fifo, $average] as $item) {
        ($this->receive)($item, '10', '5.00', 1);
        ($this->receive)($item, '10', '7.00', 2);
    }

    // 15 units: FIFO takes 10 at 5 and 5 at 7 = 85.00; the average of 6.00 gives 90.00.
    expect(($this->issue)($fifo, '15', 3)->value)->toBe('-85.00')->and(($this->issue)($average, '15', 3)->value)->toBe('-90.00');
    expect($fifo->refresh()->on_hand_value)->toBe('35.00')->and($fifo->on_hand_quantity)->toBe('5.0000');

    // The rest is the newest layer, issued at its own cost, down to zero.
    expect(($this->issue)($fifo, '5', 4)->value)->toBe('-35.00')->and($fifo->refresh()->on_hand_value)->toBe('0.00');
    expect(($this->inventory)()->reconcile(($this->day)(5))['difference'])->toBe('0.00');

    // The method cannot change once the item has moved.
    expect(fn () => ($this->inventory)()->updateItem($fifo, ['valuation_method' => 'average']))->toThrow(AccountingException::class, 'valuation method');
});

it('moves stock with the lines of a bill (in) and an invoice (out), at cost, and keeps the stock ledger on the general ledger', function (): void {
    $item = ($this->item)('F-2', 'fifo');
    $parties = app(PartyService::class);
    $supplier = $parties->create($parties->validate(['type' => 'supplier', 'code' => 'S1', 'name' => 'Paper Mart', 'payment_terms_days' => 30]));
    $customer = $parties->create($parties->validate(['type' => 'customer', 'code' => 'C1', 'name' => 'Parent', 'payment_terms_days' => 30]));
    $docs = app(PartyDocumentService::class);
    $post = fn (array $data) => $docs->post($docs->create($docs->validate($data)));
    $bill = fn (int $day, int $qty, int $price) => $post(['party_id' => $supplier->id, 'kind' => 'bill', 'issue_date' => ($this->day)($day), 'lines' => [['chart_of_account_id' => account('1151')->id, 'item_id' => $item->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => $qty, 'unit_price' => $price]]]);

    $bill(1, 10, 5);
    $bill(2, 10, 7);
    expect($item->refresh()->on_hand_quantity)->toBe('20.0000')->and($item->on_hand_value)->toBe('120.00');

    // A bill line must go to the item's inventory account.
    expect(fn () => $docs->validate(['party_id' => $supplier->id, 'kind' => 'bill', 'issue_date' => ($this->day)(3), 'lines' => [['chart_of_account_id' => account('5102')->id, 'item_id' => $item->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => 1, 'unit_price' => 5]]]) && $docs->compute($docs->validate(['party_id' => $supplier->id, 'kind' => 'bill', 'issue_date' => ($this->day)(3), 'lines' => [['chart_of_account_id' => account('5102')->id, 'item_id' => $item->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => 1, 'unit_price' => 5]]]))
    )->toThrow(AccountingException::class, 'inventory account');

    // Selling 15 at 20: revenue 300, cost of sales 85 (FIFO), stock left 35.
    $invoice = $post(['party_id' => $customer->id, 'kind' => 'invoice', 'issue_date' => ($this->day)(4), 'lines' => [['chart_of_account_id' => account('4101')->id, 'item_id' => $item->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => 15, 'unit_price' => 20]]]);
    $move = StockMovement::query()->where('reference', $invoice->number)->sole();

    expect($move->type)->toBe('issue')->and($move->value)->toBe('-85.00')->and($move->quantity)->toBe('-15.0000')
        ->and($item->refresh()->on_hand_value)->toBe('35.00')
        ->and(($this->inventory)()->reconcile(($this->day)(5))['difference'])->toBe('0.00');
    $this->assertDatabaseHas('accounting_journal_entry_lines', ['journal_entry_id' => $move->journal_entry_id, 'chart_of_account_id' => account('5202')->id, 'debit' => '85.00']);

    // A document that moved stock is not voided; a credit note cannot carry stock lines.
    expect(fn () => $docs->void($invoice))->toThrow(AccountingException::class, 'moved stock')
        ->and(fn () => $docs->compute($docs->validate(['party_id' => $customer->id, 'kind' => 'credit_note', 'issue_date' => ($this->day)(5), 'lines' => [['chart_of_account_id' => account('4101')->id, 'item_id' => $item->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => 1, 'unit_price' => 20]]])))->toThrow(AccountingException::class, 'invoices and bills only');
});
