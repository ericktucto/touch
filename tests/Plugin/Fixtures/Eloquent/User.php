<?php

namespace Touch\Tests\Plugin\Fixtures\Eloquent;

use Illuminate\Database\Eloquent\Model;

class User extends Model
{
    protected $table = 'users';
    protected $fillable = ['name'];
    public $timestamps = false;
}
