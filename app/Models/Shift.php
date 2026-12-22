<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Shift extends Model
{
    protected $fillable = ['code', 'name', 'start_time', 'end_time'];

    public function policies()
    {
        return $this->hasMany(Policy::class);
    }

    public function employees()
    {
        return $this->hasMany(Employee::class);
    }
}
