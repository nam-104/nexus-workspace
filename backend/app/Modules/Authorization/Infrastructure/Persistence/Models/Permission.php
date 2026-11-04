<?php

namespace App\Modules\Authorization\Infrastructure\Persistence\Models;

use Database\Factories\PermissionFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An atomic permission such as employee.view, from the master list shared by every tenant (global table).
 * The rows are a copy of PermissionCatalog; the application role can only read them.
 *
 * @property string $id
 * @property string $module
 * @property string $action
 * @property string|null $description
 * @property Carbon $created_at
 * @property Carbon|null $deprecated_at set when the code left the catalog
 * @property-read RolePermission $grant the role's grant, when loaded through Role::permissions()
 */
class Permission extends Model
{
    /** @use HasFactory<PermissionFactory> */
    use HasFactory, HasUuids;

    /** The table only records when a permission was created. */
    public const UPDATED_AT = null;

    protected $table = 'permissions';

    protected $fillable = ['module', 'action', 'description'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['deprecated_at' => 'datetime'];
    }

    /**
     * Permissions still in the catalog.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->whereNull('deprecated_at');
    }

    protected static function newFactory(): PermissionFactory
    {
        return PermissionFactory::new();
    }
}
