<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Models\Concerns\PreventsForceDeletion;
use Database\Factories\CatalogItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A product or service an organization bills often. Invoice and quote lines will copy its values, never point at it,
 * so deleting an item never touches a document. Prices are in the organization's home currency.
 */
class CatalogItem extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<CatalogItemFactory> */
    use HasFactory;

    use PreventsForceDeletion;
    use SoftDeletes;

    protected $fillable = [
        'organization_id',
        'name',
        'description',
        'unit_price',
        'tax_rate',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'tax_rate' => 'decimal:2',
        ];
    }

    /**
     * The tax rate for people, e.g. 5.5%, or null when the item follows the default rate of the document.
     */
    public function displayTaxRate(): ?string
    {
        if ($this->tax_rate === null) {
            return null;
        }

        return rtrim(rtrim(number_format((float) $this->tax_rate, 2, '.', ''), '0'), '.').'%';
    }

    /**
     * The text printed on a line made from this item: the line description, or the name when it is blank.
     */
    public function lineDescription(): string
    {
        return filled($this->description) ? $this->description : $this->name;
    }
}
