<?php

declare(strict_types=1);

namespace Tests\Support\Isolation;

use cebe\openapi\spec\Operation;
use cebe\openapi\spec\Schema;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\OpenApiContract;
use Throwable;

/**
 * Endpoints × tenants (P13-T01): a signed-in user of tenant A calls every API operation with the ids of tenant B, in the
 * path and in a body built from the contract's request schema, and the crawler reports
 *
 *  - a response of A that shows a B id (other than one A sent) or one of B's marker texts;
 *  - a 5xx answer (a bad id or body must be refused, not crash);
 *  - any row of B that changed, and any row of A that came to point at a B id.
 *
 * Nothing is mocked: the requests go through the real middleware, permissions and modules.
 */
final class EndpointCrawler
{
    /** Signing out or changing the caller's own credentials would end the crawl's session, not test isolation. */
    private const array SKIP = ['#^api/v1/auth/(?!me$|sessions$)#', '#^api/v1/platform/#', '#^api/v1/ws#'];

    /** Tables that keep ids the client chose itself (a sync op id, an idempotency key): a foreign id there is A's own input. */
    private const array CLIENT_KEYS = ['platform_sync_op', 'platform_idempotency_key'];

    /** @var array<string, list<string>> table => B ids */
    private array $ids = [];

    /** @var array<string, true> */
    private array $all = [];

    /** @var list<string> */
    public array $problems = [];

    public int $requests = 0;

    /** @var array<int, int> status => how many */
    public array $statuses = [];

    /**
     * @param  array<string, string>  $auth  tenant A's caller
     * @param  list<string>  $markers  texts only tenant B holds
     */
    public function __construct(private readonly array $auth, private readonly string $tenantA, private readonly string $tenantB, private readonly array $markers)
    {
        foreach (self::tables() as $table) {
            if (! in_array('id', self::columns($table), true)) {
                continue;
            }
            $ids = DB::table($table)->where('tenant_id', $tenantB)->orderBy('id')->limit(40)->pluck('id')->map(static fn (mixed $v): string => (string) $v)->all();
            if ($ids !== []) {
                $this->ids[$table] = array_values($ids);
                foreach ($ids as $id) {
                    $this->all[strtolower($id)] = true;
                }
            }
        }
        $this->all[strtolower($tenantB)] = true;
    }

    /** @param  (callable(RegisteredRoute): bool)|null  $only */
    public function crawl(?callable $only = null): self
    {
        $before = $this->snapshot($this->tenantB);
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/v1/') || array_any(self::SKIP, static fn (string $p): bool => preg_match($p, $uri) === 1) || ($only !== null && ! $only($route))) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
                foreach ($this->paths($route) as [$path, $sent]) {
                    $this->call($method, $path, $sent);
                    // Filters name records too: a list asked for B's student must not answer with it.
                    if ($method === 'GET' && ($query = $this->query($path)) !== []) {
                        $this->call($method, $path.'?'.http_build_query($query), [...$sent, ...array_values($query)]);
                    }
                }
            }
        }
        $after = $this->snapshot($this->tenantB);
        foreach ($before as $table => $sum) {
            if (($after[$table] ?? null) !== $sum) {
                $this->problems[] = "rows of tenant B changed in {$table}";
            }
        }
        $this->problems = [...$this->problems, ...$this->crossReferences()];

        return $this;
    }

    /** @param  list<string>  $sent */
    private function call(string $method, string $path, array $sent): void
    {
        $body = $method === 'GET' || $method === 'DELETE' ? [] : $this->body($method, $path);
        $sent = [...$sent, ...self::idsIn($body)];
        $this->requests++;
        try {
            $response = test()->json($method, '/'.$path, $body, $this->auth + ['Accept-Language' => 'en']);
        } catch (Throwable $e) {
            $this->problems[] = "{$method} /{$path} threw ".$e::class.': '.mb_substr($e->getMessage(), 0, 200);

            return;
        }
        $status = $response->getStatusCode();
        $this->statuses[$status] = ($this->statuses[$status] ?? 0) + 1;
        $content = (string) $response->baseResponse->getContent();
        if ($status >= 500) {
            $this->problems[] = "{$method} /{$path} answered {$status}: ".mb_substr($content, 0, 300);
        }
        $lower = strtolower($content);
        preg_match_all('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', $lower, $m);
        $leaked = array_values(array_diff(array_unique(array_filter($m[0], fn (string $id): bool => isset($this->all[$id]))), array_map(strtolower(...), $sent)));
        if ($leaked !== []) {
            $this->problems[] = "{$method} /{$path} ({$status}) shows tenant B ids ".implode(', ', array_slice($leaked, 0, 3));
        }
        foreach ($this->markers as $marker) {
            if (str_contains($content, $marker) || str_contains($content, trim((string) json_encode($marker), '"'))) {
                $this->problems[] = "{$method} /{$path} ({$status}) shows tenant B's text {$marker}";
            }
        }
    }

    /**
     * The route with each parameter set to tenant B ids: the ids of the tables its path names, else a spread sample.
     *
     * @return list<array{0: string, 1: list<string>}>
     */
    private function paths(RegisteredRoute $route): array
    {
        $names = $route->parameterNames();
        if ($names === []) {
            return [[$route->uri(), []]];
        }
        $segments = explode('/', $route->uri());
        $choices = [];
        foreach ($names as $name) {
            $at = array_search('{'.$name.'}', $segments, true);
            $before = is_int($at) && $at > 0 ? $segments[$at - 1] : '';
            $choices[$name] = $this->candidates($name, $before);
        }
        $out = [];
        $last = end($names);
        foreach ($choices[$last] as $value) {
            $uri = $route->uri();
            $sent = [];
            foreach ($names as $name) {
                $v = $name === $last ? $value : $choices[$name][0];
                $uri = str_replace(['{'.$name.'}', '{'.$name.'?}'], $v, $uri);
                $sent[] = $v;
            }
            $out[] = [$uri, $sent];
        }

        return $out;
    }

    /** @return non-empty-list<string> */
    private function candidates(string $param, string $segment): array
    {
        $words = array_filter([Str::snake(preg_replace('/Id$/', '', $param) ?? ''), Str::singular(str_replace('-', '_', $segment))], static fn (string $w): bool => $w !== '' && $w !== 'id');
        $found = [];
        foreach ($words as $word) {
            foreach ($this->ids as $table => $ids) {
                if (str_ends_with($table, '_'.$word) || str_ends_with($table, '_'.Str::plural($word))) {
                    $found = [...$found, ...array_slice($ids, 0, 2)];
                }
            }
            if ($found !== []) {
                break;
            }
        }
        if ($found === []) {
            foreach (array_slice($this->ids, 0, 400) as $ids) {
                $found[] = $ids[0];
            }
            $found = array_slice($found, 0, 1);
            $found[] = (string) Str::uuid7();
            // Non-uuid parameters (codes, keys) get a plain value.
            if (! str_contains(strtolower($param), 'id')) {
                $found[] = 'x';
            }
        }

        return array_values(array_unique(array_slice($found, 0, 3)));
    }

    /** @return array<string, string> the operation's uuid query parameters, set to B ids */
    private function query(string $path): array
    {
        try {
            $address = OpenApiContract::operationFor('GET', '/'.$path);
        } catch (Throwable) {
            return [];
        }
        $op = OpenApiContract::spec()->paths->getPath($address->path())?->getOperations()['get'] ?? null;
        $out = [];
        foreach ($op instanceof Operation ? $op->parameters : [] as $p) {
            if ($p->in === 'query' && $p->schema instanceof Schema && $p->schema->format === 'uuid') {
                $out[$p->name] = $this->candidates($p->name, '')[0];
            }
        }

        return $out;
    }

    /** @return array<array-key, mixed> */
    private function body(string $method, string $path): array
    {
        try {
            $address = OpenApiContract::operationFor($method, '/'.$path);
        } catch (Throwable) {
            return [];
        }
        $item = OpenApiContract::spec()->paths->getPath($address->path());
        $op = $item?->getOperations()[strtolower($method)] ?? null;
        if (! $op instanceof Operation || $op->requestBody === null) {
            return [];
        }
        $schema = $op->requestBody->content['application/json']->schema ?? null;
        $value = $schema instanceof Schema ? $this->example($schema, '', 0) : [];

        return is_array($value) ? $value : [];
    }

    private function example(Schema $s, string $name, int $depth): mixed
    {
        if ($depth > 6) {
            return null;
        }
        foreach (['allOf', 'oneOf', 'anyOf'] as $k) {
            if (is_array($s->{$k}) && $s->{$k} !== [] && $s->{$k}[0] instanceof Schema) {
                return $this->example($s->{$k}[0], $name, $depth + 1);
            }
        }
        $type = is_array($s->type) ? ($s->type[0] ?? 'string') : $s->type;
        if ($s->enum !== null && $s->enum !== []) {
            return $s->enum[0];
        }

        return match ($type) {
            'object', null => $this->object($s, $depth),
            'array' => $s->items instanceof Schema ? [$this->example($s->items, Str::singular($name), $depth + 1)] : [],
            'integer' => 1,
            'number' => 1.5,
            'boolean' => true,
            default => match ($s->format) {
                'uuid' => $this->candidates($name, '')[0],
                'date' => now()->toDateString(),
                'date-time' => now()->toIso8601ZuluString(),
                default => 'x',
            },
        };
    }

    /** @return array<string, mixed> */
    private function object(Schema $s, int $depth): array
    {
        $out = [];
        foreach ($s->properties as $prop => $schema) {
            if ($schema instanceof Schema) {
                $out[$prop] = $this->example($schema, (string) $prop, $depth + 1);
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function idsIn(mixed $body): array
    {
        preg_match_all('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', (string) json_encode($body), $m);

        return $m[0];
    }

    /** @return array<string, string> table => checksum of the tenant's rows */
    private function snapshot(string $tenant): array
    {
        $out = [];
        foreach (self::tables() as $table) {
            $cols = implode(', ', array_map(static fn (string $c): string => "coalesce(cast(`{$c}` as char), '~')", self::columns($table)));
            $row = DB::selectOne("select count(*) n, coalesce(sum(crc32(concat_ws('|', {$cols}))), 0) s from `{$table}` where tenant_id = ?", [$tenant]);
            $out[$table] = $row->n.':'.$row->s;
        }

        return $out;
    }

    /** @return list<string> rows of A that hold a B id */
    private function crossReferences(): array
    {
        $out = [];
        foreach (array_diff(self::tables(), self::CLIENT_KEYS) as $table) {
            foreach (DB::table($table)->where('tenant_id', $this->tenantA)->limit(5000)->get() as $row) {
                $text = strtolower((string) json_encode($row));
                preg_match_all('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', $text, $m);
                $hits = array_filter($m[0], fn (string $id): bool => isset($this->all[$id]));
                if ($hits !== []) {
                    $out[] = "a row of tenant A in {$table} refers to tenant B id ".reset($hits);
                    break;
                }
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function tables(): array
    {
        return array_values(array_map(static fn (object $r): string => (string) $r->t, DB::select(
            "select table_name t from information_schema.columns where table_schema = database() and column_name = 'tenant_id' order by table_name",
        )));
    }

    /** @return list<string> */
    private static function columns(string $table): array
    {
        static $cache = [];

        return $cache[$table] ??= array_values(array_map(static fn (object $r): string => (string) $r->c, DB::select(
            "select column_name c from information_schema.columns where table_schema = database() and table_name = ? and extra not like '%GENERATED%' order by ordinal_position",
            [$table],
        )));
    }
}
