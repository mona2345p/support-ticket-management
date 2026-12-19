<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['name', 'contact_identity', 'contact_details'])]
class Customer extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return [
            'contact_details' => 'array',
        ];
    }

    public function customerAccount(): HasOne
    {
        return $this->hasOne(CustomerAccount::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }
}
