<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Relación artículo de Zoho → producto de Siigo.
 *
 * @property int $id
 * @property string $organization_id
 * @property string $zoho_item_id
 * @property string|null $zoho_sku
 * @property string $siigo_code
 * @property string|null $siigo_product_id
 * @property string|null $name
 * @property bool $stock_control
 */
class SiigoProduct extends Model
{
    protected $table = 'siigo_products';

    protected $fillable = [
        'organization_id',
        'zoho_item_id',
        'zoho_sku',
        'siigo_code',
        'siigo_product_id',
        'name',
        'stock_control',
    ];

    protected $casts = [
        'stock_control' => 'boolean',
    ];
}
