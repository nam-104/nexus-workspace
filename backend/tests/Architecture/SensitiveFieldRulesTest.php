<?php

use Tests\Architecture\SourceScanner;

// Rule of docs/security/security-policy.md (mục 3): an API Resource that returns a field which looks sensitive
// (salary, contract, personal data) extends GuardedResource and names the permission that guards that field.

/** Words that make a response field sensitive. A false alarm is fixed by declaring the field, never by renaming it. */
const SENSITIVE_FIELD = '/salary|wage|payroll|allowance|bonus|bank|contract|national_id|citizen|identity|id_card|id_number|'
    .'passport|tax_code|insurance|birth|gender|marital|religion|ethnic|home_address|permanent_address|personal|health/';

/**
 * Sensitive-looking fields a resource returns without guarding them.
 *
 * @return list<string>
 */
function unguardedSensitiveFields(string $source): array
{
    $code = SourceScanner::code($source);

    preg_match_all('/[\'"]([A-Za-z0-9_]+)[\'"]\s*=>/', $code, $keys);
    $sensitive = array_unique(array_filter($keys[1], fn (string $key) => preg_match(SENSITIVE_FIELD, strtolower($key)) === 1));

    $guarded = [];
    if (preg_match('/\bextends\s+GuardedResource\b/', $code) === 1
        && preg_match('/function\s+guardedFields\s*\([^)]*\)[^{]*\{(.*?)\n    \}/s', $code, $body) === 1) {
        preg_match_all('/[\'"]([A-Za-z0-9_]+)[\'"]\s*=>/', $body[1], $declared);
        $guarded = $declared[1];
    }

    return array_values(array_diff($sensitive, $guarded));
}

it('makes every resource with a sensitive field guard it with a permission', function () {
    $violations = [];

    foreach (SourceScanner::files('app') as $path => $source) {
        if (preg_match('/\bextends\s+\w*(Resource|Collection)\b/', SourceScanner::code($source)) !== 1) {
            continue;
        }

        foreach (unguardedSensitiveFields($source) as $field) {
            $violations[] = "$path returns [$field] without guarding it (extend GuardedResource and declare it in guardedFields())";
        }
    }

    expect($violations)->toBe([]);
});

it('catches an unguarded sensitive field, and only that', function (string $source, array $unguarded) {
    expect(unguardedSensitiveFields("<?php\n".$source))->toBe($unguarded);
})->with([
    'plain resource with a salary' => ["class A extends JsonResource\n{\n    public function toArray(\$r): array\n    {\n        return ['id' => 1, 'base_salary' => 2];\n    }\n}", ['base_salary']],
    'guarded resource that declares it' => ["class A extends GuardedResource\n{\n    protected function guardedFields(): array\n    {\n        return ['salary' => 'employee.salary.view'];\n    }\n\n    protected function fields(\$r): array\n    {\n        return ['id' => 1, 'salary' => 2];\n    }\n}", []],
    'guarded resource that forgets one' => ["class A extends GuardedResource\n{\n    protected function guardedFields(): array\n    {\n        return ['salary' => 'employee.salary.view'];\n    }\n\n    protected function fields(\$r): array\n    {\n        return ['salary' => 2, 'date_of_birth' => 3];\n    }\n}", ['date_of_birth']],
    'declared outside guardedFields' => ["class A extends GuardedResource\n{\n    protected function guardedFields(): array\n    {\n        return [];\n    }\n\n    protected function fields(\$r): array\n    {\n        return ['contract_number' => 2];\n    }\n}", ['contract_number']],
    'plain resource with a guardedFields method' => ["class A extends JsonResource\n{\n    protected function guardedFields(): array\n    {\n        return ['salary' => 'employee.salary.view'];\n    }\n\n    public function toArray(\$r): array\n    {\n        return ['salary' => 2];\n    }\n}", ['salary']],
    'named in a comment only' => ["class A extends JsonResource\n{\n    // 'salary' => is left out on purpose\n    public function toArray(\$r): array\n    {\n        return ['id' => 1];\n    }\n}", []],
    'nothing sensitive' => ["class A extends JsonResource\n{\n    public function toArray(\$r): array\n    {\n        return ['id' => 1, 'name' => 'x'];\n    }\n}", []],
]);
