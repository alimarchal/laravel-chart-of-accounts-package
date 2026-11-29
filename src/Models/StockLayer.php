<?php

namespace Alimarchal\LaravelChartOfAccounts\Models;

use Alimarchal\LaravelChartOfAccounts\Concerns\BelongsToCompany;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * What is left of one receipt of a first-in-first-out item: the quantity and the cost it still carries (the oldest layer is issued first).
 *
 * @property int $id
 * @property int $item_id
 * @property int|null $movement_id
 * @property CarbonInterface $movement_date
 * @property string $remaining_quantity
 * @property string $remaining_value
 */
class StockLayer extends Model
{
    use BelongsToCompany;

    protected $table = 'accounting_stock_layers';

    protected $fillable = ['item_id', 'movement_id', 'movement_date', 'remaining_quantity', 'remaining_value'];

    protected function casts(): array
    {
        return ['movement_date' => 'date', 'remaining_quantity' => 'decimal:4', 'remaining_value' => 'decimal:2'];
    }
}
