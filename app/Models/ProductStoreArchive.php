<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductStoreArchive extends Model
{
    protected $fillable = ['store_id'];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
