<?php

namespace App\Modules\HRM\Infrastructure\Persistence\Models;

use App\Shared\Contracts\ScopedRecord;
use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Database\Factories\EmployeeFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * HR profile of a person inside one tenant. department_id is only a column: the Department model belongs to
 * the Organization module, which HRM reaches through its public contract, never through its models.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string|null $user_id
 * @property string|null $department_id
 * @property string $employee_code
 * @property string $full_name
 * @property string $email
 * @property string|null $phone
 * @property string $status
 * @property Carbon|null $joined_date
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 */
class Employee extends Model implements ScopedRecord
{
    use BelongsToTenant;

    /** @use HasFactory<EmployeeFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    protected $table = 'employees';

    /** status (including termination) and the user link change through their own flows. */
    protected $fillable = ['employee_code', 'full_name', 'email', 'phone', 'joined_date', 'department_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['joined_date' => 'date'];
    }

    public function scopeEmployeeId(): ?string
    {
        return $this->id;
    }

    public function scopeDepartmentId(): ?string
    {
        return $this->department_id;
    }

    protected static function newFactory(): EmployeeFactory
    {
        return EmployeeFactory::new();
    }
}
