<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class InstallmentPlanItem extends Model
{
    use HasUuids;

    protected $fillable = ['plan_id', 'sequence', 'amount_minor', 'due_on', 'description'];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'amount_minor' => 'integer',
            'due_on' => 'date',
        ];
    }
}
