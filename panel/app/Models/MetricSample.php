<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MetricSample extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'captured_at', 'cpu', 'mem_used', 'mem_total',
        'disk_used', 'disk_total', 'net_rx', 'net_tx',
    ];

    protected function casts(): array
    {
        return ['captured_at' => 'datetime'];
    }
}
