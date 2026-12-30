<?php

use App\Modules\Project\Contracts\WorkPlace;
use App\Modules\Work\Application\Attachments\DeleteAttachment;
use App\Modules\Work\Infrastructure\Persistence\Models\Attachment;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;

// Task P3-08: the files of tasks, projects and comments (upload, list, signed download, delete, cleanup), over HTTP as people with a
// phone token. Expectations are typed in.

const ATT_GRANTS = ['task.view' => 'PARTICIPANT', 'project.view' => 'PARTICIPANT', 'comment.create' => 'TENANT', 'attachment.create' => 'TENANT'];

const ATT_WORD = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

const ATT_PNG = "\x89PNG\r\n\x1a\n\0\0\0\rIHDR\0\0\0\x01\0\0\0\x01\x08\x06\0\0\0\x1f\x15\xc4\x89";

/**
 * @param  array<string, string>  $grants
 * @return array{user: string, tu: string, token: string}
 */
function attPerson(string $tenant, array $grants = ATT_GRANTS): array
{
    $user = ScopeFixtures::person($tenant, null, $grants);
    $tu = (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user->id)->value('id');

    return ['user' => (string) $user->id, 'tu' => $tu, 'token' => ScopeFixtures::token($user)];
}

/**
 * Projects P (ACTIVE) and A (ARCHIVED) with tasks P1 (made by mem), P2 (made by mgr), Pd (deleted) and A1.
 * People: mgr MANAGER, mem MEMBER, vie VIEWER of both; solo (task.view OWN) MEMBER of P; mute (no attachment.create)
 * MEMBER of P; out in nothing.
 *
 * @return array{tenant: string, p: array<string, string>, t: array<string, string>, who: array<string, array{user: string, tu: string, token: string}>}
 */
function attWorld(): array
{
    $tenant = Fx::tenant();
    $ws = Fx::workspace($tenant, 'alpha');
    $p = ['P' => Fx::project($tenant, $ws, 'P', 'ACTIVE'), 'A' => Fx::project($tenant, $ws, 'A', 'ARCHIVED', 'ACTIVE')];
    $who = [];
    foreach (['mgr', 'mem', 'vie', 'out'] as $name) {
        $who[$name] = attPerson($tenant);
    }
    $who['solo'] = attPerson($tenant, ['task.view' => 'OWN'] + ATT_GRANTS);
    $who['mute'] = attPerson($tenant, array_diff_key(ATT_GRANTS, ['attachment.create' => 1]));

    foreach ($p as $id) {
        foreach (['mgr' => 'MANAGER', 'mem' => 'MEMBER', 'vie' => 'VIEWER'] as $name => $role) {
            Fx::projectMember($tenant, $id, $who[$name]['tu'], $role);
        }
    }
    Fx::projectMember($tenant, $p['P'], $who['solo']['tu'], 'MEMBER');
    Fx::projectMember($tenant, $p['P'], $who['mute']['tu'], 'MEMBER');

    $t = [
        'P1' => Fx::task($tenant, $p['P'], ['created_by' => $who['mem']['user']]),
        'P2' => Fx::task($tenant, $p['P'], ['created_by' => $who['mgr']['user']]),
        'Pd' => Fx::task($tenant, $p['P'], ['created_by' => $who['mem']['user'], 'deleted_at' => now()]),
        'A1' => Fx::task($tenant, $p['A'], ['created_by' => $who['mem']['user']]),
    ];

    return compact('tenant', 'p', 't', 'who');
}

/**
 * @param  array{tenant: string, p: array<string, string>, t: array<string, string>, who: array<string, array{user: string, tu: string, token: string}>}  $w
 * @return array<string, string>
 */
function attHeaders(array $w, string $who): array
{
    return ['Authorization' => 'Bearer '.$w['who'][$who]['token'], 'X-Tenant-ID' => $w['tenant']];
}

/**
 * @param  array{tenant: string, p: array<string, string>, t: array<string, string>, who: array<string, array{user: string, tu: string, token: string}>}  $w
 * @return TestResponse<Response>
 */
function attUpload(array $w, string $who, string $on, string $content = 'hello', string $name = 'note.txt'): TestResponse
{
    return Http::upload("/api/v1/{$on}/attachments", attHeaders($w, $who), [], $content, $name);
}

/**
 * @param  array{tenant: string, p: array<string, string>, t: array<string, string>, who: array<string, array{user: string, tu: string, token: string}>}  $w
 * @return TestResponse<Response>
 */
function attGet(array $w, string $who, string $uri): TestResponse
{
    return Http::send('GET', "/api/v1/{$uri}", attHeaders($w, $who));
}

/** @param  array<string, string>  $entries */
function attZip(array $entries): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'att');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
    }
    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}

/**
 * An Office file of one main part, and whatever else is named.
 *
 * @param  array<string, string>  $extra
 */
function attOffice(string $part = 'word/document.xml', string $type = ATT_WORD.'.main+xml', array $extra = [], string $before = ''): string
{
    $list = $before.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/><Override PartName="/'.$part.'" ContentType="'.$type.'"/></Types>';

    return attZip(['[Content_Types].xml' => $list, $part => '<document/>', ...$extra]);
}

/** @return list<string> the files on the disk */
function attFiles(): array
{
    return Storage::disk()->allFiles();
}

beforeEach(fn () => Storage::fake(config('filesystems.default')));

it('keeps a file of each allowed kind under a name of its own, with the type of its extension', function (string $name, Closure $content, string $mime) {
    $w = attWorld();
    $bytes = $content();

    $response = attUpload($w, 'mem', "tasks/{$w['t']['P1']}", $bytes, $name)->assertCreated();

    expect($response->json('data.file_name'))->toBe($name)
        ->and($response->json('data.mime_type'))->toBe($mime)
        ->and($response->json('data.size_bytes'))->toBe(strlen($bytes))
        ->and($response->json('data.task_id'))->toBe($w['t']['P1'])
        ->and($response->json('data.project_id'))->toBe($w['p']['P'])
        ->and($response->json('data.comment_id'))->toBeNull()
        ->and($response->json('data.uploaded_by.id'))->toBe($w['who']['mem']['user'])
        ->and($response->json('data'))->not->toHaveKey('storage_path');

    $row = Fx::db()->table('attachments')->where('id', $response->json('data.id'))->sole();
    expect($row->storage_path)->toMatch('~^attachments/[0-9a-f-]{36}$~')
        ->and(Storage::disk()->get("tenants/{$w['tenant']}/{$row->storage_path}"))->toBe($bytes);
})->with([
    'png' => ['shot.png', fn () => ATT_PNG, 'image/png'],
    'jpg' => ['photo.jpg', fn () => "\xFF\xD8\xFF\xE0\0\x10JFIF\0\x01\x01\0\0\x01\0\x01\0\0\xFF\xD9", 'image/jpeg'],
    'JPEG' => ['PHOTO.JPEG', fn () => "\xFF\xD8\xFF\xE0\0\x10JFIF\0\x01\x01\0\0\x01\0\x01\0\0\xFF\xD9", 'image/jpeg'],
    'gif' => ['loop.gif', fn () => "GIF89a\x01\0\x01\0\x80\0\0\0\0\0\xff\xff\xff;", 'image/gif'],
    'webp' => ['pic.webp', fn () => "RIFF\x24\0\0\0WEBPVP8 \x18\0\0\0\x30\x01\0\x9d\x01\x2a\x01\0\x01\0\x02\0\x34\x25\xa4\0\x03p\0\xfe\xfb\x94\0\0", 'image/webp'],
    'pdf' => ['report.pdf', fn () => "%PDF-1.7\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF", 'application/pdf'],
    'txt' => ['note.txt', fn () => "Ghi chú hôm nay\n", 'text/plain'],
    'csv' => ['data.csv', fn () => "a,b,c\n1,2,3\n4,5,6\n", 'text/csv'],
    'docx' => ['plan.docx', fn () => attOffice(), ATT_WORD],
    'xlsx' => ['sheet.xlsx', fn () => attOffice('xl/workbook.xml', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml'), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
    'pptx' => ['deck.pptx', fn () => attOffice('ppt/presentation.xml', 'application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml'), 'application/vnd.openxmlformats-officedocument.presentationml.presentation'],
]);

it('refuses a kind that is not allowed, or content that is not what the extension says', function (string $name, Closure $content) {
    $w = attWorld();

    attUpload($w, 'mem', "tasks/{$w['t']['P1']}", $content(), $name)
        ->assertUnprocessable()->assertJsonPath('error.code', 'attachment_type_not_allowed');

    expect(attFiles())->toBe([])->and(Fx::db()->table('attachments')->count())->toBe(0);
})->with([
    'svg' => ['logo.svg', fn () => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
    'html' => ['page.html', fn () => '<!DOCTYPE html><html><body>x</body></html>'],
    'program' => ['setup.exe', fn () => "MZ\x90\0\x03\0\0\0\x04\0\0\0\xff\xff\0\0"],
    'zip' => ['all.zip', fn () => attZip(['a.txt' => 'a'])],
    'no extension' => ['README', fn () => 'text'],
    'extension last' => ['shot.png.exe', fn () => ATT_PNG],
    'docm' => ['plan.docm', fn () => attOffice()],
    'xlsm' => ['sheet.xlsm', fn () => attOffice()],
    'pptm' => ['deck.pptm', fn () => attOffice()],
    'empty' => ['empty.txt', fn () => ''],
    'png called pdf' => ['report.pdf', fn () => ATT_PNG],
    'html called txt' => ['note.txt', fn () => '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>'],
    'php called txt' => ['note.txt', fn () => "<?php\necho 1;\n"],
    'svg called png' => ['logo.png', fn () => '<svg xmlns="http://www.w3.org/2000/svg"/>'],
    'program called csv' => ['data.csv', fn () => "MZ\x90\0\x03\0\0\0\x04\0\0\0\xff\xff\0\0\xb8\0\0\0"],
    'plain zip called docx' => ['plan.docx', fn () => attZip(['a.txt' => 'a'])],
    'workbook called docx' => ['plan.docx', fn () => attOffice('xl/workbook.xml', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml')],
    'docx with a macro project' => ['plan.docx', fn () => attOffice(extra: ['word/vbaProject.bin' => 'x'])],
    'docx declared macro enabled' => ['plan.docx', fn () => attOffice(type: 'application/vnd.ms-word.document.macroEnabled.main+xml')],
    'macro type spelled with references' => ['plan.docx', fn () => attZip(['[Content_Types].xml' => '<Types><Override PartName="/word/document.xml" ContentType="'.ATT_WORD.'.main+xml"/><Override PartName="/word/a.bin" ContentType="application/vnd.ms-office.&#118;baProject"/></Types>', 'word/document.xml' => '<d/>', 'word/a.bin' => 'x'])],
    'part list with a document type' => ['plan.docx', fn () => attOffice(before: '<!DOCTYPE Types>')],
    'part list that is not XML' => ['plan.docx', fn () => attZip(['[Content_Types].xml' => '<Types', 'word/document.xml' => '<d/>'])],
    'main part missing' => ['plan.docx', fn () => attZip(['[Content_Types].xml' => '<Types><Override PartName="/word/document.xml" ContentType="'.ATT_WORD.'.main+xml"/></Types>'])],
    'huge part list' => ['plan.docx', fn () => attOffice(before: '<!--'.str_repeat('a', 1100000).'-->')],
    'something before the zip' => ['plan.docx', fn () => "MZ\x90\0\x03\0".attOffice()],
    'unknown bytes before the zip' => ['plan.docx', fn () => str_repeat("\x01", 8).attOffice()],
]);

it('refuses a file over the limit, a missing one and several at once', function () {
    $w = attWorld();
    $on = "tasks/{$w['t']['P1']}";

    config(['attachments.max_bytes' => 2048]);
    attUpload($w, 'mem', $on, str_repeat('a', 2048))->assertCreated();
    attUpload($w, 'mem', $on, str_repeat('a', 2049))->assertUnprocessable()->assertJsonValidationErrorFor('file', 'error.details.fields');
    Http::send('POST', "/api/v1/{$on}/attachments", attHeaders($w, 'mem'))->assertUnprocessable();
    Http::send('POST', "/api/v1/{$on}/attachments", attHeaders($w, 'mem'), ['file' => 'not a file'])->assertUnprocessable();

    expect(attFiles())->toHaveCount(1);
});

it('shows a file under the name it was given, without paths and invisible characters', function (string $sent, string $kept) {
    $w = attWorld();

    attUpload($w, 'mem', "tasks/{$w['t']['P1']}", 'hello', $sent)->assertCreated()->assertJsonPath('data.file_name', $kept);

    expect(attFiles()[0])->toStartWith("tenants/{$w['tenant']}/attachments/");
})->with([
    'climbing' => ['../../etc/passwd.txt', 'passwd.txt'],
    'windows path' => ['C:\\Users\\a\\note.txt', 'note.txt'],
    'reversed reading order' => ["bao\u{202E}cao.txt", 'baocao.txt'],
    'characters of a file system' => ['a<b>:"c|?*.txt', 'a_b___c___.txt'],
    'Vietnamese' => ['Kế hoạch quý 4.txt', 'Kế hoạch quý 4.txt'],
    'dots and spaces around' => [' .note.txt. ', 'note.txt'],
    'very long' => [str_repeat('ă', 300).'.txt', str_repeat('ă', 251).'.txt'],
]);

it('lets those who may write there attach, and leaves nothing behind otherwise', function (string $who, string $on, int $status) {
    $w = attWorld();
    $target = strtr($on, ['P1' => $w['t']['P1'], 'P2' => $w['t']['P2'], 'Pd' => $w['t']['Pd'], 'A1' => $w['t']['A1'], '{P}' => $w['p']['P'], '{A}' => $w['p']['A']]);

    attUpload($w, $who, $target)->assertStatus($status);

    expect(attFiles())->toHaveCount($status === 201 ? 1 : 0)
        ->and(Fx::db()->table('attachments')->count())->toBe($status === 201 ? 1 : 0);
})->with([
    'member, task' => ['mem', 'tasks/P1', 201],
    'member, project' => ['mem', 'projects/{P}', 201],
    'manager, task' => ['mgr', 'tasks/P1', 201],
    'viewer, task' => ['vie', 'tasks/P1', 403],
    'viewer, project' => ['vie', 'projects/{P}', 403],
    'outsider' => ['out', 'tasks/P1', 403],
    'own scope, another task' => ['solo', 'tasks/P2', 403],
    'no attachment.create' => ['mute', 'tasks/P1', 403],
    'deleted task' => ['mem', 'tasks/Pd', 404],
    // refused when the row is written, after the file: it is removed
    'archived, task' => ['mem', 'tasks/A1', 409],
    'archived, project' => ['mem', 'projects/{A}', 409],
])->group('sec');

it('lets only the writer add a file to a comment, and shows the files with it', function () {
    $w = attWorld();
    $comment = Fx::comment($w['tenant'], $w['p']['P'], ['task_id' => $w['t']['P1'], 'created_by' => $w['who']['mem']['user']]);

    attUpload($w, 'mgr', "comments/{$comment}")->assertForbidden();
    $id = (string) attUpload($w, 'mem', "comments/{$comment}", name: 'first.txt')->assertCreated()
        ->assertJsonPath('data.comment_id', $comment)->assertJsonPath('data.task_id', $w['t']['P1'])->json('data.id');
    attUpload($w, 'mem', "tasks/{$w['t']['P1']}", name: 'second.txt')->assertCreated();

    attGet($w, 'vie', "comments/{$comment}/attachments")->assertOk()->assertJsonPath('data.*.id', [$id]);
    attGet($w, 'vie', "tasks/{$w['t']['P1']}/attachments")->assertOk()->assertJsonPath('data.*.file_name', ['first.txt', 'second.txt']);
    $listed = attGet($w, 'vie', "tasks/{$w['t']['P1']}/comments")->assertOk();
    expect($listed->json('data.0.attachments.*.file_name'))->toBe(['first.txt'])
        ->and($listed->json('data.0.attachments.0.uploaded_by.id'))->toBe($w['who']['mem']['user']);
    attGet($w, 'out', "comments/{$comment}/attachments")->assertForbidden();

    // Deleted: its files are shown nowhere, and it takes no more.
    Fx::comment($w['tenant'], $w['p']['P'], ['task_id' => $w['t']['P1'], 'parent_comment_id' => $comment]);
    Fx::db()->table('comments')->where('id', $comment)->update(['deleted_at' => now()]);
    attGet($w, 'vie', "tasks/{$w['t']['P1']}/comments")->assertOk()->assertJsonPath('data.0.attachments', []);
    attGet($w, 'vie', "tasks/{$w['t']['P1']}/attachments")->assertOk()->assertJsonPath('data.*.file_name', ['second.txt']);
    attGet($w, 'vie', "comments/{$comment}/attachments")->assertNotFound();
    attUpload($w, 'mem', "comments/{$comment}")->assertNotFound();
    expect(attFiles())->toHaveCount(2);
});

it('lists the files of a project without those of its tasks, a page at a time and with the same statements', function () {
    $w = attWorld();
    attUpload($w, 'mem', "tasks/{$w['t']['P1']}", name: 'task.txt')->assertCreated();
    attUpload($w, 'mem', "projects/{$w['p']['P']}", name: 'one.txt')->assertCreated();
    $uri = "projects/{$w['p']['P']}/attachments";

    $count = function () use ($w, $uri): int {
        // Sanctum writes last_used_at once per second of the clock: with the clock frozen the first read does, not the one
        // that counts. The first also fills the permission cache.
        Carbon::setTestNow(Carbon::now());
        try {
            attGet($w, 'vie', $uri)->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            attGet($w, 'vie', $uri)->assertOk();
            DB::disableQueryLog();
        } finally {
            Carbon::setTestNow();
        }

        return count(DB::getQueryLog());
    };
    $before = $count();

    attUpload($w, 'mgr', "projects/{$w['p']['P']}", name: 'two.txt')->assertCreated();

    attGet($w, 'vie', $uri)->assertJsonPath('data.*.file_name', ['one.txt', 'two.txt'])->assertJsonPath('meta.total', 2);
    attGet($w, 'vie', "{$uri}?sort=-created_at&per_page=1")->assertJsonPath('data.*.file_name', ['two.txt'])->assertJsonPath('meta.total', 2);
    attGet($w, 'vie', "{$uri}?sort=original_name")->assertUnprocessable();
    attGet($w, 'vie', "{$uri}?per_page=101")->assertOk()->assertJsonPath('meta.per_page', 100);
    expect($count())->toBe($before);
});

it('takes so many uploads of one person in a minute, wherever they go', function () {
    $w = attWorld();
    config(['attachments.uploads_per_minute' => 2]);

    attUpload($w, 'mem', "tasks/{$w['t']['P1']}")->assertCreated();
    attUpload($w, 'mem', "projects/{$w['p']['P']}")->assertCreated();
    attUpload($w, 'mem', "tasks/{$w['t']['P2']}")->assertTooManyRequests()->assertJsonPath('error.code', 'too_many_requests');
    attUpload($w, 'mgr', "tasks/{$w['t']['P1']}")->assertCreated();

    expect(attFiles())->toHaveCount(3);
})->group('sec');

// --- Step 8.3: download links, deleting, cleanup -----------------------------------------------------------------

/**
 * A file uploaded by a member to task P1.
 *
 * @param  array{tenant: string, p: array<string, string>, t: array<string, string>, who: array<string, array{user: string, tu: string, token: string}>}  $w
 */
function attMade(array $w, string $on = '', string $who = 'mem', string $name = 'note.txt'): string
{
    return (string) attUpload($w, $who, $on === '' ? "tasks/{$w['t']['P1']}" : $on, 'the content', $name)->assertCreated()->json('data.id');
}

/** @param  array{tenant: string, p: array<string, string>, t: array<string, string>, who: array<string, array{user: string, tu: string, token: string}>}  $w */
function attLink(array $w, string $id, string $who = 'mem'): string
{
    return (string) attGet($w, $who, "attachments/{$id}/link")->assertOk()->json('data.url');
}

/**
 * @param  array{tenant: string, p: array<string, string>, t: array<string, string>, who: array<string, array{user: string, tu: string, token: string}>}  $w
 * @return TestResponse<Response>
 */
function attDelete(array $w, string $who, string $id): TestResponse
{
    return Http::send('DELETE', "/api/v1/attachments/{$id}", attHeaders($w, $who));
}

it('gives a link that downloads the file without signing in, to be saved and never shown', function () {
    $w = attWorld();
    $id = attMade($w, name: 'Kế hoạch.txt');
    Carbon::setTestNow(now()->startOfSecond());

    $link = attGet($w, 'vie', "attachments/{$id}/link")->assertOk();
    expect($link->json('data.expires_at'))->toBe(now()->addMinutes(5)->toIso8601String())
        ->and($link->headers->get('Cache-Control'))->toContain('no-store')
        ->and($link->json('data.url'))->not->toContain('attachments/'.Fx::db()->table('attachments')->where('id', $id)->value('storage_path'));

    $file = Http::send('GET', (string) $link->json('data.url'))->assertOk();

    expect($file->streamedContent())->toBe('the content')
        ->and($file->headers->get('Content-Disposition'))->toStartWith('attachment;')->toContain("filename*=utf-8''".rawurlencode('Kế hoạch.txt'))
        ->and($file->headers->get('Content-Type'))->toStartWith('text/plain')
        ->and($file->headers->get('Content-Length'))->toBe('11')
        ->and($file->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($file->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and($file->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
})->group('sec');

it('refuses a link that was changed, is unsigned or has expired', function (Closure $change) {
    $w = attWorld();
    $id = attMade($w);
    $other = attMade($w);
    $url = attLink($w, $id);

    Http::send('GET', $change($url, ['id' => $id, 'other' => $other, 'user' => $w['who']['mem']['user'], 'mgr' => $w['who']['mgr']['user']]))->assertForbidden();
})->with([
    'another file' => [fn (string $url, array $ids) => str_replace($ids['id'], $ids['other'], $url)],
    'another person' => [fn (string $url, array $ids) => str_replace($ids['user'], $ids['mgr'], $url)],
    'another workspace' => [fn (string $url) => (string) preg_replace('/tenant=[^&]+/', 'tenant=0198a1c2-0000-7000-8000-000000000001', $url)],
    'later expiry' => [fn (string $url) => (string) preg_replace('/expires=(\d)/', 'expires=9$1', $url)],
    'no signature' => [fn (string $url) => (string) preg_replace('/&signature=[^&]+/', '', $url)],
    'more in the query' => [fn (string $url) => $url.'&inline=1'],
])->group('sec');

it('stops a link after five minutes', function () {
    $w = attWorld();
    $url = attLink($w, attMade($w));

    Carbon::setTestNow(now()->addMinutes(4));
    Http::send('GET', $url)->assertOk();
    Carbon::setTestNow(now()->addMinutes(2));
    Http::send('GET', $url)->assertForbidden();
})->group('sec');

it('asks again at the download whether the person may still have the file', function (Closure $lose, int $status) {
    $w = attWorld();
    $comment = Fx::comment($w['tenant'], $w['p']['P'], ['task_id' => $w['t']['P1'], 'created_by' => $w['who']['mem']['user']]);
    $id = attMade($w, "comments/{$comment}");
    $url = attLink($w, $id);
    Http::send('GET', $url)->assertOk();

    $lose($w, $comment, $id);

    Http::send('GET', $url)->assertStatus($status);
})->with([
    'left the project' => [fn (array $w) => Fx::db()->table('project_members')->where('tenant_user_id', $w['who']['mem']['tu'])->delete(), 403],
    'left the workspace' => [fn (array $w) => Fx::db()->table('tenant_users')->where('id', $w['who']['mem']['tu'])->update(['status' => 'SUSPENDED']), 404],
    'account locked' => [fn (array $w) => Fx::db()->table('users')->where('id', $w['who']['mem']['user'])->update(['status' => 'BLOCKED']), 404],
    'workspace suspended' => [fn (array $w) => Fx::db()->table('tenants')->where('id', $w['tenant'])->update(['status' => 'SUSPENDED']), 404],
    'task deleted' => [fn (array $w) => Fx::db()->table('tasks')->where('id', $w['t']['P1'])->update(['deleted_at' => now()]), 404],
    'project deleted' => [fn (array $w) => Fx::db()->table('projects')->where('id', $w['p']['P'])->update(['deleted_at' => now()]), 404],
    'comment deleted' => [fn (array $w, string $comment) => Fx::db()->table('comments')->where('id', $comment)->update(['deleted_at' => now()]), 404],
    'file deleted' => [fn (array $w, string $comment, string $id) => Fx::db()->table('attachments')->where('id', $id)->update(['deleted_at' => now()]), 404],
    'gone from the disk' => [fn () => Storage::disk()->delete(attFiles()), 404],
])->group('sec');

it('gives no link to who does not see the file', function (string $who, int $status) {
    $w = attWorld();
    $id = attMade($w, "tasks/{$w['t']['P1']}");

    attGet($w, $who, "attachments/{$id}/link")->assertStatus($status);
})->with(['outsider' => ['out', 403], 'viewer' => ['vie', 200], 'own scope, task of another' => ['solo', 403]])->group('sec');

it('takes so many downloads from one address in a minute', function () {
    $w = attWorld();
    $url = attLink($w, attMade($w));
    config(['attachments.downloads_per_minute' => 2]);

    Http::send('GET', $url)->assertOk();
    Http::send('GET', $url)->assertOk();
    Http::send('GET', $url)->assertTooManyRequests();
})->group('sec');

it('lets the uploader and who runs the project delete a file, and removes it from the disk', function (string $who, int $status) {
    $w = attWorld();
    $w['who']['mod'] = attPerson($w['tenant'], ['task.view' => 'TENANT', 'attachment.moderate' => 'TENANT']);
    $w['who']['mem2'] = attPerson($w['tenant']);
    Fx::projectMember($w['tenant'], $w['p']['P'], $w['who']['mem2']['tu'], 'MEMBER');
    $id = attMade($w);

    attDelete($w, $who, $id)->assertStatus($status);

    $gone = $status === 204;
    expect(attFiles())->toHaveCount($gone ? 0 : 1)
        ->and(Fx::db()->table('attachments')->where('id', $id)->value('deleted_at') !== null)->toBe($gone);
    if ($gone) {
        attDelete($w, $who, $id)->assertNotFound();
        attGet($w, 'mem', "attachments/{$id}/link")->assertNotFound();
        attGet($w, 'mem', "tasks/{$w['t']['P1']}/attachments")->assertJsonPath('data', []);
    }
})->with([
    'uploader' => ['mem', 204],
    'manager' => ['mgr', 204],
    'attachment.moderate' => ['mod', 204],
    'another member' => ['mem2', 403],
    'viewer' => ['vie', 403],
    'outsider' => ['out', 403],
])->group('sec');

it('keeps the file of a deletion that may not happen, or that is rolled back', function () {
    $w = attWorld();
    $id = attMade($w);

    Fx::db()->table('project_members')->where('tenant_user_id', $w['who']['mem']['tu'])->update(['role' => 'VIEWER']);
    attDelete($w, 'mem', $id)->assertForbidden();
    Fx::db()->table('projects')->where('id', $w['p']['P'])->update(['status' => 'ARCHIVED', 'status_before_archive' => 'ACTIVE']);
    attDelete($w, 'mgr', $id)->assertConflict();

    Fx::db()->table('projects')->where('id', $w['p']['P'])->update(['status' => 'ACTIVE', 'status_before_archive' => null]);
    expect(fn () => TenantRun::as($w['tenant'], function () use ($w, $id): void {
        app(DeleteAttachment::class)->delete(new WorkPlace($w['p']['P'], $w['t']['P1']), Attachment::query()->findOrFail($id));

        throw new RuntimeException('after the deletion');
    }))->toThrow(RuntimeException::class, 'after the deletion');

    expect(attFiles())->toHaveCount(1)->and(Fx::db()->table('attachments')->where('id', $id)->value('deleted_at'))->toBeNull();
});

it('removes old files that no attachment points at, and no others', function () {
    $w = attWorld();
    $kept = attMade($w);
    $deleted = attMade($w);
    $path = fn (string $id): string => "tenants/{$w['tenant']}/".Fx::db()->table('attachments')->where('id', $id)->value('storage_path');
    Fx::db()->table('attachments')->where('id', $deleted)->update(['deleted_at' => now()]);
    $old = "tenants/{$w['tenant']}/attachments/orphan-old";
    $young = "tenants/{$w['tenant']}/attachments/orphan-young";
    $elsewhere = "tenants/{$w['tenant']}/other/orphan";
    foreach ([$old, $young, $elsewhere] as $file) {
        Storage::disk()->put($file, 'x');
    }
    foreach ([$old, $elsewhere, $path($kept), $path($deleted)] as $file) {
        touch(Storage::disk()->path($file), time() - 7200);
    }

    expect(Artisan::call('work:purge-orphan-files', ['--min-age' => 'soon']))->toBe(1);
    expect(Artisan::call('work:purge-orphan-files'))->toBe(0);

    $left = attFiles();
    sort($left);
    $expected = [$path($kept), $young, $elsewhere];
    sort($expected);
    expect($left)->toBe($expected);
});
