<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Vimatech\AuditLog\Facades\Audit;
use Vimatech\AuditLog\Http\Middleware\SetAuditContext;
use Vimatech\AuditLog\Models\AuditEntry;
use Vimatech\AuditLog\Tests\Fixtures\AdminUser;
use Vimatech\AuditLog\Tests\Fixtures\User;

it('fills the context from the request and the default guard', function (): void {
    $user = User::create(['name' => 'U']);

    Route::middleware(SetAuditContext::class)->get('/probe', fn () => Audit::record('probe')->id);

    $this->actingAs($user)
        ->withHeaders(['X-Request-Id' => 'abc-123', 'User-Agent' => 'pest/1.0'])
        ->get('/probe')
        ->assertOk();

    $entry = AuditEntry::query()->sole();

    expect($entry->actor->is($user))->toBeTrue()
        ->and($entry->actor_guard)->toBeNull()
        ->and($entry->request_id)->toBe('abc-123')
        ->and($entry->user_agent)->toBe('pest/1.0')
        ->and($entry->ip)->toBe('127.0.0.1');
});

it('picks the first authenticated guard from the configured list', function (): void {
    config()->set('auth.guards.admin', ['driver' => 'session', 'provider' => 'admins']);
    config()->set('auth.providers.admins', ['driver' => 'eloquent', 'model' => AdminUser::class]);
    config()->set('audit-log.guards', ['admin', 'web']);

    $admin = AdminUser::create(['name' => 'Support']);

    Route::middleware(SetAuditContext::class)->get('/probe', fn () => Audit::record('probe')->id);

    $this->actingAs($admin, 'admin')->get('/probe')->assertOk();

    $entry = AuditEntry::query()->sole();

    expect($entry->actor->is($admin))->toBeTrue()
        ->and($entry->actor_guard)->toBe('admin')
        ->and($entry->request_id)->not->toBeEmpty();
});

it('truncates an oversized X-Request-Id to the column length', function (): void {
    Route::middleware(SetAuditContext::class)->get('/probe', fn () => Audit::record('probe')->id);

    $this->withHeaders(['X-Request-Id' => str_repeat('a', 100)])->get('/probe')->assertOk();

    expect(AuditEntry::query()->sole()->request_id)->toBe(str_repeat('a', AuditEntry::REQUEST_ID_LENGTH));
});

it('generates a request id when the header is blank', function (): void {
    Route::middleware(SetAuditContext::class)->get('/probe', fn () => Audit::record('probe')->id);

    $this->withHeaders(['X-Request-Id' => '   '])->get('/probe')->assertOk();

    expect(AuditEntry::query()->sole()->request_id)->toBeUuid();
});

it('ignores the client X-Request-Id when the header is not trusted', function (): void {
    config()->set('audit-log.trust_request_id_header', false);

    Route::middleware(SetAuditContext::class)->get('/probe', fn () => Audit::record('probe')->id);

    $this->withHeaders(['X-Request-Id' => 'someone-elses-request'])->get('/probe')->assertOk();

    expect(AuditEntry::query()->sole()->request_id)->toBeUuid();
});

it('records a request whose client headers carry invalid UTF-8 or control characters', function (array $server): void {
    Route::middleware(SetAuditContext::class)->get('/probe', fn () => Audit::record('probe')->id);

    $this->call('GET', '/probe', server: $server)->assertOk();

    $entry = AuditEntry::query()->sole();

    foreach ([$entry->request_id, $entry->user_agent] as $value) {
        expect(mb_check_encoding((string) $value, 'UTF-8'))->toBeTrue()
            ->and(preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', (string) $value))->toBe(0);
    }
})->with([
    'user agent with invalid UTF-8' => [['HTTP_USER_AGENT' => "Mozilla\xff\xfe"]],
    'request id with invalid UTF-8' => [['HTTP_X_REQUEST_ID' => "abc\xff"]],
    'request id with a NUL byte' => [['HTTP_X_REQUEST_ID' => "abc\0def"]],
    'request id with terminal escapes' => [['HTTP_X_REQUEST_ID' => "\e[31mFAKE\e[0m other-request"]],
    'user agent with terminal escapes' => [['HTTP_USER_AGENT' => "\e[2Jcurl/8.0"]],
    'request id with a bidi override' => [['HTTP_X_REQUEST_ID' => "req-\u{202E}321-cba"]],
    'request id with a zero-width space' => [['HTTP_X_REQUEST_ID' => "req\u{200B}-1"]],
    'user agent with a line separator' => [['HTTP_USER_AGENT' => "curl/8.0\u{2028}forged line"]],
]);

it('cuts the client headers to a fixed length instead of failing the request', function (): void {
    Route::middleware(SetAuditContext::class)->get('/probe', fn () => Audit::record('probe')->id);

    $this->call('GET', '/probe', server: [
        'HTTP_X_REQUEST_ID' => str_repeat('é', 100),
        'HTTP_USER_AGENT' => str_repeat('u', 5000),
    ])->assertOk();

    $entry = AuditEntry::query()->sole();

    expect($entry->request_id)->toBe(str_repeat('é', AuditEntry::REQUEST_ID_LENGTH))
        ->and(mb_strlen((string) $entry->user_agent))->toBe(SetAuditContext::USER_AGENT_LENGTH);
});
