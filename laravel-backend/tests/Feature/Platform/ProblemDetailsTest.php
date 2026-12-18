<?php

declare(strict_types=1);

use App\Platform\Http\Problems\AccessDeniedProblem;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\FeatureDisabledProblem;
use App\Platform\Http\Problems\ForbiddenProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Http\Problems\ProblemRenderer;
use App\Platform\Http\Problems\StaleVersionProblem;
use App\Platform\Http\Problems\UnauthenticatedProblem;
use App\Platform\Tenancy\Contracts\RequestAuthenticator;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\Fixtures\Models\Widget;
use Tests\Support\Fakes\HeaderAuthenticator;

uses(RefreshDatabase::class);

const PD_TENANT = '0190a4c2-0000-7000-8000-0000000000d1';
const PD_OTHER = '0190a4c2-0000-7000-8000-0000000000d2';
const PD_USER = '0190a4c2-0000-7000-8000-0000000000e1';

/** @return array<string, string> */
function pdUser(): array
{
    return ['X-Test-User' => PD_USER, 'X-Test-Tenant' => PD_TENANT];
}

/** Every route throws what its closure throws, inside the normal API stack. */
function throwing(string $path, Closure $throw, string $method = 'get'): void
{
    Route::middleware('api')->{$method}('/api/v1/_test/'.$path, $throw);
}

beforeEach(function (): void {
    app()->instance(RequestAuthenticator::class, new HeaderAuthenticator);
});

it('renders a domain problem with the Kotlin problem shape', function (): void {
    throwing('domain', fn (): never => throw new DomainProblem('fee-already-paid', 'The fee is already paid', ['feeId' => 'f1']));

    $response = $this->getJson('/api/v1/_test/domain', ['X-Request-Id' => 'req-1']);

    $response->assertStatus(422)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertHeader('X-Request-Id', 'req-1');
    expect($response->json())->toBe([
        'type' => 'https://taallam.app/problems/fee-already-paid',
        'title' => 'Unprocessable Content',
        'status' => 422,
        'detail' => 'The fee is already paid',
        'instance' => '/api/v1/_test/domain',
        'code' => 'fee-already-paid',
        'requestId' => 'req-1',
        'feeId' => 'f1',
    ]);
});

it('renders a conflict with its extra members', function (): void {
    throwing('conflict', fn (): never => throw new ConflictProblem('schedule-conflict', 'Teacher is busy', ['conflicts' => [['kind' => 'TEACHER']]]));

    $this->getJson('/api/v1/_test/conflict')
        ->assertStatus(409)
        ->assertJsonPath('code', 'schedule-conflict')
        ->assertJsonPath('title', 'Conflict')
        ->assertJsonPath('conflicts.0.kind', 'TEACHER');
});

it('renders a rule-based forbidden problem with the module code', function (): void {
    throwing('forbidden', fn (): never => throw new ForbiddenProblem('not-own-child', 'Not your child'));

    $this->getJson('/api/v1/_test/forbidden')->assertStatus(403)->assertJsonPath('code', 'not-own-child');
});

it('answers a missing permission with 403 forbidden for a user and 401 without one', function (): void {
    throwing('perm', fn (): never => throw new AccessDeniedProblem('finance:payment:collect'));

    $this->getJson('/api/v1/_test/perm', pdUser())
        ->assertStatus(403)
        ->assertJsonPath('code', 'forbidden')
        ->assertJsonPath('detail', 'Missing permission finance:payment:collect');
    $this->getJson('/api/v1/_test/perm')
        ->assertStatus(401)
        ->assertJsonPath('code', 'unauthenticated')
        ->assertJsonPath('detail', 'Authentication required');
});

it('answers unauthenticated requests with 401', function (): void {
    throwing('auth', fn (): never => throw new AuthenticationException);
    throwing('creds', fn (): never => throw new UnauthenticatedProblem('invalid-credentials', 'Invalid credentials'));

    $this->getJson('/api/v1/_test/auth')->assertStatus(401)->assertJsonPath('code', 'unauthenticated');
    $this->getJson('/api/v1/_test/creds')->assertStatus(401)->assertJsonPath('code', 'invalid-credentials');
});

it('answers not found and records of another tenant with 404 not-found', function (): void {
    $this->actingInTenant(PD_OTHER);
    $foreign = Widget::query()->create(['name' => 'theirs']);
    $this->setContext(null);
    Route::middleware('api')->get('/api/v1/_test/widgets/{id}', fn (string $id) => Widget::query()->findOrFail($id));
    throwing('missing', fn (): never => throw new NotFoundProblem('Student', 's-1'));

    $this->getJson('/api/v1/_test/widgets/'.$foreign->id, pdUser())
        ->assertStatus(404)
        ->assertJsonPath('code', 'not-found')
        ->assertJsonPath('type', 'https://taallam.app/problems/not-found');
    $this->getJson('/api/v1/_test/missing')->assertStatus(404)->assertJsonPath('detail', 'Student s-1 not found');
});

it('answers a disabled feature with 404 feature-disabled', function (): void {
    throwing('feature', fn (): never => throw new FeatureDisabledProblem('canteen'));

    $this->getJson('/api/v1/_test/feature')->assertStatus(404)->assertJsonPath('code', 'feature-disabled');
});

it('answers a stale version with 412', function (): void {
    throwing('stale', fn (): never => throw new StaleVersionProblem);

    $this->getJson('/api/v1/_test/stale')
        ->assertStatus(412)
        ->assertJsonPath('code', 'stale-version')
        ->assertJsonPath('title', 'Precondition Failed');
});

it('answers a database constraint violation with 409 integrity-violation', function (): void {
    Route::middleware('api')->post('/api/v1/_test/widgets', function (): void {
        Widget::query()->create(['name' => 'same']);
        Widget::query()->create(['name' => 'same']);
    });

    $this->postJson('/api/v1/_test/widgets', [], pdUser())
        ->assertStatus(409)
        ->assertJsonPath('code', 'integrity-violation')
        ->assertJsonPath('detail', 'The change conflicts with existing data')
        ->assertJsonMissingPath('trace');
});

it('reports validation failures with Bean Validation codes and field paths', function (): void {
    Route::middleware('api')->post('/api/v1/_test/validate', fn (Request $request) => $request->validate([
        'name' => ['required', 'string', 'max:200'],
        'code' => ['nullable', 'string', 'regex:/^[A-Z]{3}$/'],
        'email' => ['nullable', 'string', 'email'],
        'items' => ['array', 'min:1'],
        'items.*.name' => ['required', 'string'],
        'amountMinor' => ['nullable', 'integer', 'gt:0'],
        'score' => ['nullable', 'numeric', 'max:100'],
        'birthDate' => ['nullable', 'date', 'before:today'],
        'tags' => ['nullable', 'array', 'max:2'],
    ]));

    $response = $this->postJson('/api/v1/_test/validate', [
        'name' => '',
        'code' => 'abc',
        'email' => 'nope',
        'items' => [['name' => 'ok'], ['name' => '']],
        'amountMinor' => 0,
        'score' => 101,
        'birthDate' => '2999-01-01',
        'tags' => ['a', 'b', 'c'],
    ]);

    $response->assertStatus(422)
        ->assertJsonPath('code', 'validation-failed')
        ->assertJsonPath('detail', 'Validation failed');
    expect($response->json('errors'))->toEqualCanonicalizing([
        ['field' => 'name', 'code' => 'NotBlank', 'message' => 'must not be blank'],
        ['field' => 'code', 'code' => 'Pattern', 'message' => 'must match "^[A-Z]{3}$"'],
        ['field' => 'email', 'code' => 'Email', 'message' => 'must be a well-formed email address'],
        ['field' => 'items[1].name', 'code' => 'NotBlank', 'message' => 'must not be blank'],
        ['field' => 'amountMinor', 'code' => 'Positive', 'message' => 'must be greater than 0'],
        ['field' => 'score', 'code' => 'Max', 'message' => 'must be less than or equal to 100'],
        ['field' => 'birthDate', 'code' => 'Past', 'message' => 'must be a past date'],
        ['field' => 'tags', 'code' => 'Size', 'message' => 'size must be between 0 and 2'],
    ]);
});

it('treats a value of the wrong type as a malformed body, as Jackson does', function (): void {
    Route::middleware('api')->post('/api/v1/_test/typed', fn (Request $request) => $request->validate([
        'name' => ['required', 'string', 'max:5'],
        'count' => ['required', 'integer'],
    ]));

    $this->postJson('/api/v1/_test/typed', ['name' => 'far too long', 'count' => 'many'])
        ->assertStatus(400)
        ->assertJsonPath('code', 'malformed-body')
        ->assertJsonMissingPath('errors');
});

it('answers an illegal argument with 400 invalid-request', function (): void {
    throwing('arg', fn (): never => throw new InvalidArgumentException('limit must be between 1 and 200'));

    $this->getJson('/api/v1/_test/arg')
        ->assertStatus(400)
        ->assertJsonPath('code', 'invalid-request')
        ->assertJsonPath('detail', 'limit must be between 1 and 200');
});

it('answers unparsable JSON bodies with 400 malformed-body', function (string $contentType, string $body): void {
    Route::middleware('api')->match(['post', 'patch'], '/api/v1/_test/body', fn (): array => ['ok' => true]);

    $this->call('PATCH', '/api/v1/_test/body', [], [], [], ['CONTENT_TYPE' => $contentType, 'HTTP_ACCEPT' => 'application/json'], $body)
        ->assertStatus(400)
        ->assertJsonPath('code', 'malformed-body')
        ->assertJsonPath('detail', 'Request body is malformed');
})->with([
    'broken json' => ['application/json', '{"name": '],
    'scalar' => ['application/json', '"text"'],
    'null' => ['application/json; charset=utf-8', 'null'],
    'merge patch' => ['application/merge-patch+json', '{bad}'],
]);

it('lets well-formed and empty JSON bodies through', function (): void {
    Route::middleware('api')->post('/api/v1/_test/body', fn (): array => ['ok' => true]);

    $this->postJson('/api/v1/_test/body', ['a' => 1])->assertOk();
    $this->call('POST', '/api/v1/_test/body', [], [], [], ['CONTENT_TYPE' => 'application/json'], '')->assertOk();
    $this->call('POST', '/api/v1/_test/body', [], [], [], ['CONTENT_TYPE' => 'text/plain'], '{nope')->assertOk();
});

it('answers throttled requests with 429 rate-limited and Retry-After', function (): void {
    Route::middleware(['api', 'throttle:1,1'])->get('/api/v1/_test/limited', fn (): array => ['ok' => true]);

    $this->getJson('/api/v1/_test/limited')->assertOk();
    $response = $this->getJson('/api/v1/_test/limited');

    $response->assertStatus(429)
        ->assertJsonPath('code', 'rate-limited')
        ->assertJsonPath('title', 'Too Many Requests');
    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0);
});

it('keeps the framework status for unknown routes and methods, without a code', function (): void {
    Route::middleware('api')->get('/api/v1/_test/only-get', fn (): array => []);

    $this->getJson('/api/v1/nothing-here', ['X-Request-Id' => 'req-404'])
        ->assertStatus(404)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertExactJson([
            'type' => 'about:blank',
            'title' => 'Not Found',
            'status' => 404,
            'detail' => 'No static resource api/v1/nothing-here.',
            'instance' => '/api/v1/nothing-here',
            'requestId' => 'req-404',
        ]);

    $this->deleteJson('/api/v1/_test/only-get')
        ->assertStatus(405)
        ->assertJsonPath('type', 'about:blank')
        ->assertJsonPath('detail', "Method 'DELETE' is not supported.")
        ->assertJsonMissingPath('code')
        ->assertHeader('Allow');
});

it('hides unexpected errors behind 500 internal-error, even in debug mode', function (): void {
    config(['app.debug' => true]);
    throwing('boom', fn (): never => throw new RuntimeException('secret table name in message'));

    $response = $this->getJson('/api/v1/_test/boom', ['X-Request-Id' => 'req-500']);

    $response->assertStatus(500)->assertExactJson([
        'type' => 'https://taallam.app/problems/internal-error',
        'title' => 'Internal Server Error',
        'status' => 500,
        'detail' => 'An unexpected error occurred',
        'instance' => '/api/v1/_test/boom',
        'code' => 'internal-error',
        'requestId' => 'req-500',
    ]);
    expect($response->getContent())->not->toContain('secret');
});

it('passes responses carried by an exception through unchanged', function (): void {
    throwing('custom', fn (): never => throw new HttpResponseException(response()->json(['own' => true], 418)));

    $this->getJson('/api/v1/_test/custom')->assertStatus(418)->assertExactJson(['own' => true]);
});

it('maps exceptions to problems without a request, for sync batch results', function (): void {
    $renderer = resolve(ProblemRenderer::class);

    $problem = $renderer->problem(new ConflictProblem('slot-taken', 'Taken'));
    expect([$problem->status, $problem->code, $problem->detail])->toBe([409, 'slot-taken', 'Taken'])
        ->and($renderer->problem(new LogicException('x'))->code)->toBe('internal-error')
        ->and(resolve(TenantContext::class)->current())->toBeNull();
});
