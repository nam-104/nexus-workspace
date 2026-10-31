<?php

namespace Tests\Support;

use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Minimal tenant-bound model used to test the multi-tenancy kernel without a database table.
 */
class TenantProbe extends Model
{
    use BelongsToTenant;

    protected $table = 'tenant_probes';

    public $timestamps = false;

    protected $fillable = ['name'];
}
