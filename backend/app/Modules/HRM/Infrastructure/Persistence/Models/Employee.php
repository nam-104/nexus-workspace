<?php

namespace App\Modules\HRM\Infrastructure\Persistence\Models;

use App\Modules\HRM\Domain\NationalIdNormalizer;
use App\Shared\Contracts\ScopedRecord;
use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use App\Shared\MultiTenancy\TenantContext;
use App\Shared\Security\Encryption\EncryptedAttribute;
use App\Shared\Security\Hashing\BlindIndex;
use Database\Factories\EmployeeFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * HR profile of a person inside one tenant. department_id is only a column: the Department model belongs to
 * the Organization module, which HRM reaches through its public contract, never through its models.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string|null $user_id
 * @property string|null $department_id
 * @property string|null $position_id
 * @property string $employee_code
 * @property string $full_name
 * @property string $email
 * @property string|null $phone
 * @property string $status
 * @property Carbon|null $joined_date
 * @property array{amount: int, currency: string}|null $salary encrypted at rest
 * @property array{type: string, start_date: string, end_date: string|null}|null $contract encrypted at rest
 * @property string|null $national_id encrypted at rest, in the form of NationalIdNormalizer
 * @property string|null $national_id_index blind index of national_id, filled when the employee is saved
 * @property string|null $date_of_birth encrypted at rest, Y-m-d
 * @property string|null $address encrypted at rest
 * @property string|null $bank_account encrypted at rest
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 */
class Employee extends Model implements ScopedRecord
{
    use BelongsToTenant;

    /** @use HasFactory<EmployeeFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    /**
     * The confidential columns (docs/security/security-policy.md, mục 1) and how each is encoded before it is
     * encrypted: a column here is cast through EncryptedAttribute with the purpose "employees.<column>".
     */
    public const CONFIDENTIAL = [
        'salary' => 'json',
        'contract' => 'json',
        'national_id' => 'string',
        'date_of_birth' => 'string',
        'address' => 'string',
        'bank_account' => 'string',
    ];

    protected $table = 'employees';

    /**
     * status (including termination) and the user link change through their own flows; national_id_index is derived
     * from national_id when the employee is saved.
     */
    protected $fillable = [
        'employee_code', 'full_name', 'email', 'phone', 'joined_date', 'department_id', 'position_id',
        'salary', 'contract', 'national_id', 'date_of_birth', 'address', 'bank_account',
    ];

    protected static function booted(): void
    {
        static::saving(function (Employee $employee): void {
            if (! $employee->isDirty('national_id')) {
                return;
            }

            $plain = $employee->national_id;
            if ($plain === null) {
                $employee->setAttribute('national_id_index', null);

                return;
            }

            $normalized = NationalIdNormalizer::normalize($plain)
                ?? throw new InvalidArgumentException('A national id has 9 or 12 digits.');
            $tenantId = app(TenantContext::class)->current()
                ?? throw new InvalidArgumentException('The national id of an employee is written inside a workspace.');

            if ($normalized !== $plain) {
                $employee->national_id = $normalized;
            }
            $employee->setAttribute('national_id_index', app(BlindIndex::class)->compute('employees.national_id', $tenantId, $normalized));
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        $casts = ['joined_date' => 'date'];
        foreach (self::CONFIDENTIAL as $column => $format) {
            $casts[$column] = EncryptedAttribute::class.':employees.'.$column.($format === 'json' ? ',json' : '');
        }

        return $casts;
    }

    public function scopeEmployeeId(): ?string
    {
        return $this->id;
    }

    public function scopeDepartmentId(): ?string
    {
        return $this->department_id;
    }

    public function scopeTeamId(): ?string
    {
        return null;
    }

    public function scopeWorkspaceId(): ?string
    {
        return null;
    }

    public function scopeProjectId(): ?string
    {
        return null;
    }

    public function scopeOwners(): ?array
    {
        return null;
    }

    protected static function newFactory(): EmployeeFactory
    {
        return EmployeeFactory::new();
    }
}
