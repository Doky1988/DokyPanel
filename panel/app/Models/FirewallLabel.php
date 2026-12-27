<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FirewallLabel extends Model
{
    protected $fillable = ['rule_key', 'label'];
}
