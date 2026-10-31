<?php

namespace App\Modules\Authorization\Infrastructure\Persistence\Models;

use Database\Factories\PermissionFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An atomic permission such as employee.view, from the master list shared by every tenant (global table).
 *
 * @property string $id
 * @property string $module
 * @property string $action
 * @property string|null $description
 * @property Carbon $created_at
 */
class Permission extends Model
{
    /** @use HasFactory<PermissionFactory> */
    use HasFactory, HasUuids;

    /** The table only records when a permission was created. */
    public const UPDATED_AT = null;

    protected $table = 'permissions';

    protected $fillable = ['module', 'action', 'description'];

    protected static function newFactory(): PermissionFactory
    {
        return PermissionFactory::new();
    }
}
