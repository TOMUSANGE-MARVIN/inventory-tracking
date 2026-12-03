<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A role (user group) in the existing system, with its permission codes. */
class ExternalRole extends Model
{
    protected $fillable = ['external_id', 'name', 'status', 'permissions'];

    protected function casts(): array
    {
        return ['status' => 'boolean', 'permissions' => 'array'];
    }
}
