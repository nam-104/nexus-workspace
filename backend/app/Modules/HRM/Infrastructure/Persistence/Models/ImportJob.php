<?php

namespace App\Modules\HRM\Infrastructure\Persistence\Models;

use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A file that somebody asked to import into the workspace, and how it went. file_path is cleared when the file has been
 * dealt with; errors is the report (the row, the column and what is wrong, never a value).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $kind EMPLOYEES
 * @property string $mode DRY_RUN or COMMIT
 * @property string $status PENDING, RUNNING, SUCCEEDED or FAILED
 * @property string|null $file_path
 * @property int|null $total_rows
 * @property int $created_count
 * @property int $error_count
 * @property list<array{row: int, column: string|null, code: string}>|null $errors
 * @property string|null $created_by_user_id
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class ImportJob extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'import_jobs';

    /** Everything is set by the use cases, never by mass assignment. */
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['errors' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }
}
