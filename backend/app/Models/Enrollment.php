<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Enrollment extends Model
{
    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'student_id',
        'course_id',
        'payment_status',
        'amount_paid',
        'total_price',
        'balance_due',
        'payment_deadline',
        'access_locked',
    ];

    protected $casts = [
        'amount_paid' => 'decimal:2',
        'total_price' => 'decimal:2',
        'balance_due' => 'decimal:2',
        'payment_deadline' => 'datetime',
        'access_locked' => 'boolean',
    ];
}
