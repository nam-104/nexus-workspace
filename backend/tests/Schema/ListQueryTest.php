<?php

use App\Modules\Tenant\Infrastructure\Persistence\Models\Tenant;
use App\Shared\Database\Query\ListQuery;
use App\Shared\Database\Query\ListResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\ValidationException;
use Tests\Support\SchemaFixtures as Fx;

// Task P1-10 (step 10.4a): the shared list helper: whitelisted filters and sorts, pagination limits, { data, meta }.

/** Lists the tenants table (a global table, so no context is needed) the way an endpoint would. */
function tenantList(): ListQuery
{
    return new ListQuery(
        sortable: ['name' => 'name', 'created_at' => 'created_at', 'state' => 'status'],
        filterable: ['state' => 'status'],
        defaultSort: 'name',
    );
}

/**
 * @param  array<string, mixed>  $input
 * @return list<string> tenant names of one page
 */
function tenantNames(array $input, ?ListQuery $list = null): array
{
    return array_values(array_map(fn ($row) => (string) $row->name, ($list ?? tenantList())->paginate(Fx::db()->table('tenants'), $input)->items()));
}

/**
 * @param  array<string, mixed>  $input
 * @return array<string, list<string>> field => messages of the 422 the input causes, or []
 */
function listErrors(array $input): array
{
    try {
        tenantList()->paginate(Fx::db()->table('tenants'), $input);
    } catch (ValidationException $e) {
        return $e->errors();
    }

    return [];
}

function namedTenants(string ...$names): void
{
    foreach (array_values($names) as $i => $name) {
        Fx::db()->table('tenants')->insert(['name' => $name, 'slug' => 'list-'.$i.'-'.strtolower($name), 'status' => $i % 2 === 0 ? 'ACTIVE' : 'SUSPENDED']);
    }
}

it('pages with 20 rows by default and reports the page, its size and the total', function () {
    namedTenants(...array_map(fn (int $i) => sprintf('T%02d', $i), range(1, 25)));

    $first = tenantList()->paginate(Fx::db()->table('tenants'), []);
    $second = tenantList()->paginate(Fx::db()->table('tenants'), ['page' => '2']);

    expect(count($first->items()))->toBe(20)
        ->and([$first->currentPage(), $first->perPage(), $first->total()])->toBe([1, 20, 25])
        ->and(count($second->items()))->toBe(5)
        ->and(tenantNames(['page' => '2']))->toBe(['T21', 'T22', 'T23', 'T24', 'T25']);
})->group('db');

it('cuts per_page down to 100 and accepts any size up to it', function () {
    namedTenants('A', 'B', 'C');

    expect(tenantList()->paginate(Fx::db()->table('tenants'), ['per_page' => '500'])->perPage())->toBe(100)
        ->and(tenantList()->paginate(Fx::db()->table('tenants'), ['per_page' => '100'])->perPage())->toBe(100)
        ->and(tenantList()->paginate(Fx::db()->table('tenants'), ['per_page' => '1'])->perPage())->toBe(1)
        ->and(tenantNames(['per_page' => '2', 'page' => '2']))->toBe(['C']);
})->group('db');

it('sorts by whitelisted fields, descending with "-", several at once', function () {
    namedTenants('Bravo', 'Alpha', 'Delta', 'Charlie');
    Fx::db()->table('tenants')->where('name', 'Bravo')->update(['name' => 'Bravo']);

    expect(tenantNames([]))->toBe(['Alpha', 'Bravo', 'Charlie', 'Delta'], 'default sort')
        ->and(tenantNames(['sort' => '-name']))->toBe(['Delta', 'Charlie', 'Bravo', 'Alpha'])
        ->and(tenantNames(['sort' => 'state,-name']))->toBe(['Delta', 'Bravo', 'Charlie', 'Alpha'])
        ->and(tenantNames(['sort' => '']))->toBe(['Bravo', 'Alpha', 'Delta', 'Charlie'], 'empty sort: only the tie-breaker (insertion order of UUIDv7)');
})->group('db');

it('breaks ties on the unique column so pages neither overlap nor skip rows', function () {
    foreach (range(1, 7) as $i) {
        Fx::db()->table('tenants')->insert(['name' => 'Same', 'slug' => "same-{$i}", 'status' => 'ACTIVE']);
    }
    // An update writes a new row version at the end of the table: the physical order no longer follows the ids.
    Fx::db()->table('tenants')->whereIn('slug', ['same-1', 'same-2', 'same-3'])->update(['status' => 'SUSPENDED']);
    Fx::db()->table('tenants')->whereIn('slug', ['same-1', 'same-2', 'same-3'])->update(['status' => 'ACTIVE']);

    $seen = [];
    foreach (range(1, 4) as $page) {
        foreach (tenantList()->paginate(Fx::db()->table('tenants'), ['per_page' => '2', 'page' => (string) $page, 'sort' => 'name'])->items() as $row) {
            $seen[] = (string) $row->slug;
        }
    }

    expect($seen)->toBe(['same-1', 'same-2', 'same-3', 'same-4', 'same-5', 'same-6', 'same-7'], 'id order (UUIDv7: creation order)');
})->group('db');

it('filters by whitelisted fields only, on one value', function () {
    namedTenants('A', 'B', 'C', 'D');

    expect(tenantNames(['filter' => ['state' => 'ACTIVE']]))->toBe(['A', 'C'])
        ->and(tenantNames(['filter' => ['state' => 'SUSPENDED'], 'sort' => '-name']))->toBe(['D', 'B'])
        ->and(tenantNames(['filter' => ['state' => 'GONE']]))->toBe([]);
})->group('db');

it('refuses what it does not know with a 422, naming the field', function (array $input, string $field) {
    expect(array_keys(listErrors($input)))->toBe([$field]);
})->with([
    'sort by a column outside the whitelist' => [['sort' => 'slug'], 'sort'],
    'sort by a column name instead of the public name' => [['sort' => 'status'], 'sort'],
    'sort with two minus signs' => [['sort' => '--name'], 'sort'],
    'sort with a trailing comma' => [['sort' => 'name,'], 'sort'],
    'sort listing a field twice' => [['sort' => 'name,-name'], 'sort'],
    'sort as an array' => [['sort' => ['name']], 'sort'],
    'sql in sort' => [['sort' => 'name;drop table tenants'], 'sort'],
    'filter outside the whitelist' => [['filter' => ['slug' => 'x']], 'filter'],
    'filter by a column name' => [['filter' => ['status' => 'ACTIVE']], 'filter'],
    'filter without a field' => [['filter' => 'ACTIVE'], 'filter'],
    'filter with a list of values' => [['filter' => ['state' => ['ACTIVE', 'SUSPENDED']]], 'filter.state'],
    'page zero' => [['page' => '0'], 'page'],
    'negative page' => [['page' => '-1'], 'page'],
    'page with letters' => [['page' => '2abc'], 'page'],
    'fractional page' => [['page' => '1.5'], 'page'],
    'huge page' => [['page' => '99999999999'], 'page'],
    'per_page zero' => [['per_page' => '0'], 'per_page'],
    'per_page empty' => [['per_page' => ''], 'per_page'],
    'per_page as an array' => [['per_page' => ['10']], 'per_page'],
    'page zero as an integer' => [['page' => 0], 'page'],
    'negative per_page as an integer' => [['per_page' => -5], 'per_page'],
])->group('db');

it('accepts whole numbers given as integers too', function () {
    namedTenants('A', 'B', 'C');

    expect(tenantNames(['per_page' => 2, 'page' => 2]))->toBe(['C'])
        ->and(listErrors(['per_page' => 2, 'page' => 2]))->toBe([]);
})->group('db');

it('works on an Eloquent query as well', function () {
    namedTenants('B', 'A');

    $page = tenantList()->paginate(Tenant::query(), ['sort' => '-name']);

    expect(array_map(fn (Tenant $t) => $t->name, $page->items()))->toBe(['B', 'A']);
})->group('db');

it('refuses a default sort that its own whitelist does not allow', function () {
    expect(fn () => new ListQuery(sortable: ['name' => 'name'], defaultSort: '-created_at'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ListQuery(sortable: ['name' => 'name'], defaultSort: 'name,-name'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ListQuery(sortable: ['name' => 'name'], defaultSort: '--name'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ListQuery(sortable: ['name' => 'name', 'id' => 'id'], defaultSort: '-name,id'))->not->toThrow(InvalidArgumentException::class);
})->group('db');

it('shapes a page as { data, meta } through the API Resource', function () {
    namedTenants('A', 'B', 'C');
    $page = tenantList()->paginate(Fx::db()->table('tenants'), ['per_page' => '2']);

    $body = ListResponse::of($page, ListQueryProbeResource::class);

    expect($body)->toBe([
        'data' => [['label' => 'A'], ['label' => 'B']],
        'meta' => ['current_page' => 1, 'per_page' => 2, 'total' => 3],
    ]);
})->group('db');

/** Test resource: shows that every item goes through the resource class. */
class ListQueryProbeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return ['label' => $this->resource->name];
    }
}

it('reads newest first with a cursor, over a plain query too, and ends without one', function () {
    namedTenants('A', 'B', 'C');
    Fx::db()->table('tenants')->update(['created_at' => '2026-12-01 10:00:00.5+07']);
    $list = new ListQuery(sortable: [], filterable: ['state' => 'status']);
    $read = fn (array $input) => $list->paginateByCursor(Fx::db()->table('tenants'), $input, 'tenants.created_at');
    $ids = Fx::db()->table('tenants')->orderByDesc('id')->pluck('id')->all();
    // The times come back in the zone of the session; the cursor holds them in UTC.
    Fx::db()->statement("set time zone 'Asia/Ho_Chi_Minh'");

    $first = $read(['per_page' => '2']);
    $second = $read(['per_page' => '2', 'cursor' => $first->nextCursor]);

    expect(array_column($first->items, 'id'))->toBe(array_slice($ids, 0, 2))
        ->and(array_column($second->items, 'id'))->toBe(array_slice($ids, 2))
        ->and([$first->perPage, $second->nextCursor])->toBe([2, null])
        ->and(base64_decode(strtr((string) $first->nextCursor, '-_', '+/')))->toBe('2026-12-01 03:00:00.500000+00:00|'.$ids[1])
        ->and($read(['filter' => ['state' => 'SUSPENDED']])->items)->toHaveCount(1)
        ->and(fn () => $read(['sort' => '']))->toThrow(ValidationException::class);
    Fx::db()->statement('reset time zone');
})->group('db');
