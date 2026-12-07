<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['user_id', 'referee_test_id'])]
class UserRefereeTest extends Model
{
    protected $table = 'user_referee_tests';
}
