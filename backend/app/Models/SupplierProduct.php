<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupplierProduct extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = ['supplier_id', 'product_code', 'is_shared_pool'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_shared_pool' => 'boolean'];
    }
}
