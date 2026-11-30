<?php

use App\Shared\Contracts\SensitiveDataAccess;
use App\Shared\Http\Resources\GuardedResource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

// Task P2-03, step 5: GuardedResource notes, per request, which guarded fields it really kept for which record, so that
// the one who audits reads cannot disagree with the response.

/**
 * A record that is a model with an id, and a resource of it with two guarded fields.
 */
function disclosureRecord(string $id): Model
{
    $model = new class extends Model
    {
        public $incrementing = false;

        protected $keyType = 'string';

        protected $guarded = [];
    };
    $model->setAttribute('id', $id);

    return $model;
}

function disclosureResource(Model $record): GuardedResource
{
    return new class($record) extends GuardedResource
    {
        protected function guardedFields(): array
        {
            return ['salary' => 'employee.salary.view', 'address' => 'employee.personal_data.view'];
        }

        protected function fields(Request $request): array
        {
            return ['name' => 'x', 'salary' => 1, 'address' => 'y'];
        }
    };
}

beforeEach(function () {
    app()->instance(SensitiveDataAccess::class, new class implements SensitiveDataAccess
    {
        public function allows(Request $request, string $permission, mixed $record): bool
        {
            return $permission === 'employee.salary.view' || $record->id === 'both';
        }
    });
});

it('notes the guarded fields that were kept, per record', function () {
    $request = Request::create('/x');

    disclosureResource(disclosureRecord('a'))->resolve($request);
    disclosureResource(disclosureRecord('both'))->resolve($request);

    expect(GuardedResource::takeDisclosed($request))->toBe(['a' => ['salary'], 'both' => ['salary', 'address']]);
})->group('sec');

it('hands the notes over once, so one request audits them once', function () {
    $request = Request::create('/x');
    disclosureResource(disclosureRecord('a'))->resolve($request);

    GuardedResource::takeDisclosed($request);

    expect(GuardedResource::takeDisclosed($request))->toBe([]);
})->group('sec');

it('notes nothing when every guarded field was dropped', function () {
    app()->instance(SensitiveDataAccess::class, new class implements SensitiveDataAccess
    {
        public function allows(Request $request, string $permission, mixed $record): bool
        {
            return false;
        }
    });
    $request = Request::create('/x');

    disclosureResource(disclosureRecord('a'))->resolve($request);

    expect(GuardedResource::takeDisclosed($request))->toBe([]);
})->group('sec');

it('keeps the response of a resource that is not a model as it was', function () {
    $request = Request::create('/x');
    $resource = new class(['id' => 'a']) extends GuardedResource
    {
        protected function guardedFields(): array
        {
            return ['salary' => 'employee.salary.view'];
        }

        protected function fields(Request $request): array
        {
            return ['salary' => 1];
        }
    };

    expect($resource->resolve($request))->toBe(['salary' => 1])
        ->and(GuardedResource::takeDisclosed($request))->toBe([]);
})->group('sec');
