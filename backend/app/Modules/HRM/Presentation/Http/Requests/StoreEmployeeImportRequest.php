<?php

namespace App\Modules\HRM\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreEmployeeImportRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            // What the file is, is decided by its content (CsvReader), not by its name or the type the browser says.
            'file' => ['required', 'file', 'max:'.(int) ceil((int) config('imports.max_bytes') / 1024)],
            'mode' => ['required', 'string', Rule::in(['dry_run', 'commit'])],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'file' => ['description' => 'The CSV file: UTF-8 (a byte order mark is fine), comma separated, the first row the names of the columns, at most 10 MB and 10,000 rows (`IMPORT_MAX_BYTES`, `IMPORT_MAX_ROWS`). Columns: `employee_code`, `full_name`, `email` (needed) and `phone`, `joined_date` (Y-m-d), `department_code`, `position_code`; confidential, each needing the matching `employee.*.update` permission: `salary` (whole number) and `salary_currency`, `contract_type`, `contract_start_date`, `contract_end_date`, `national_id`, `date_of_birth`, `address`, `bank_account`.', 'type' => 'file'],
            'mode' => ['description' => '`dry_run` checks the whole file and writes nothing; `commit` writes every row if all are right, and nothing if one is not.', 'example' => 'dry_run'],
        ];
    }
}
