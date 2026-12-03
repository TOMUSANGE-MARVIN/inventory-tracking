<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** How the last copy of one kind of record from the existing system went. */
class IntegrationSyncState extends Model
{
    protected $fillable = ['resource', 'status', 'records', 'last_started_at', 'last_succeeded_at', 'error'];

    protected function casts(): array
    {
        return ['last_started_at' => 'datetime', 'last_succeeded_at' => 'datetime'];
    }
}
