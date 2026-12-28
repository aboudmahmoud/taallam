<?php

declare(strict_types=1);

namespace Tests\Support;

use cebe\openapi\spec\OpenApi;
use cebe\openapi\spec\Operation;
use cebe\openapi\spec\PathItem;
use League\OpenAPIValidation\PSR7\Exception\ValidationFailed;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\PathFinder;
use League\OpenAPIValidation\PSR7\ResponseValidator;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Stream;
use PHPUnit\Framework\AssertionFailedError;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Yaml\Yaml;

/**
 * The frozen HTTP contract, `api/openapi/taallam.yaml` (read-only; 03 §2, 05).
 *
 * Loads the spec once per process and validates responses against it:
 *
 *     OpenApiContract::assertResponseMatches('GET', '/api/v1/jobs/'.$id, $response);
 *
 * or, inside a test, `$this->assertMatchesOpenApi($this->getJson(...))` (see Tests\TestCase).
 */
final class OpenApiContract
{
    private static ?ResponseValidator $validator = null;

    /** Path of the spec; TAALLAM_OPENAPI_SPEC overrides the repository copy. */
    public static function specPath(): string
    {
        $override = getenv('TAALLAM_OPENAPI_SPEC');

        return is_string($override) && $override !== ''
            ? $override
            : dirname(__DIR__, 3).'/api/openapi/taallam.yaml';
    }

    public static function spec(): OpenApi
    {
        return self::validator()->getSchema();
    }

    /**
     * Every operation of the spec.
     *
     * @return list<array{method: string, path: string, operationId: ?string, permission: ?string}>
     */
    public static function operations(): array
    {
        $operations = [];
        foreach (self::spec()->paths->getPaths() as $path => $item) {
            /** @var PathItem $item */
            foreach ($item->getOperations() as $method => $operation) {
                /** @var Operation $operation */
                $extensions = $operation->getExtensions();
                $operations[] = [
                    'method' => strtoupper($method),
                    'path' => $path,
                    'operationId' => $operation->operationId,
                    'permission' => isset($extensions['x-permission']) ? (string) $extensions['x-permission'] : null,
                ];
            }
        }

        return $operations;
    }

    /**
     * Fails the test unless the response matches the spec for the operation that serves
     * `$method $uri` (a concrete URI such as `/api/v1/jobs/0190…`, query string allowed).
     */
    public static function assertResponseMatches(string $method, string $uri, Response $response): void
    {
        $address = self::operationFor($method, $uri);
        $psr = (new PsrHttpFactory(new Psr17Factory, new Psr17Factory, new Psr17Factory, new Psr17Factory))
            ->createResponse($response);
        if (str_contains($psr->getHeaderLine('Content-Type'), 'json')) {
            $psr = $psr->withBody(Stream::create(self::withoutNullMembers((string) $psr->getBody())));
        }

        try {
            self::validator()->validate($address, $psr);
        } catch (ValidationFailed $e) {
            $reasons = [];
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                $reasons[] = $cause->getMessage();
            }

            throw new AssertionFailedError(sprintf(
                "Response of %s %s does not match the OpenAPI contract:\n - %s\nBody: %s",
                strtoupper($method),
                $uri,
                implode("\n - ", $reasons),
                mb_substr((string) $response->getContent(), 0, 2000),
            ));
        }
    }

    /**
     * Jackson writes `null` for absent optional values (no `default-property-inclusion` is
     * configured in the Kotlin application, 05 §2), and Laravel reproduces that, while the
     * contract declares those members without `null`. A `null` member is therefore checked
     * as an absent one: still a failure when the member is `required`.
     */
    private static function withoutNullMembers(string $json): string
    {
        $strip = static function (mixed $value) use (&$strip): mixed {
            if (is_array($value)) {
                return array_map($strip, $value);
            }
            if ($value instanceof \stdClass) {
                $object = new \stdClass;
                foreach (get_object_vars($value) as $name => $member) {
                    if ($member !== null) {
                        $object->{$name} = $strip($member);
                    }
                }

                return $object;
            }

            return $value;
        };

        try {
            $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $json;
        }

        return json_encode($strip($decoded), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    public static function operationFor(string $method, string $uri): OperationAddress
    {
        $path = parse_url($uri, PHP_URL_PATH);
        $matches = (new PathFinder(self::spec(), is_string($path) ? $path : $uri, strtolower($method)))->search();

        if ($matches === []) {
            throw new AssertionFailedError(sprintf('No OpenAPI operation for %s %s.', strtoupper($method), $uri));
        }

        // Prefer a literal path (/classes/new) over a template (/classes/{id}).
        usort($matches, fn (OperationAddress $a, OperationAddress $b): int => substr_count($a->path(), '{') <=> substr_count($b->path(), '{'));

        return $matches[0];
    }

    private static function validator(): ResponseValidator
    {
        return self::$validator ??= (new ValidatorBuilder)->fromJson(self::openApi30Types())->getResponseValidator();
    }

    /**
     * The spec with OpenAPI 3.1 type lists written the 3.0 way the validator reads: `type: [array, 'null']` becomes
     * `type: array, nullable: true` (it otherwise rejects the schema with "items MUST be present if the type is
     * array"). The contract itself is unchanged; only how this copy spells a nullable type.
     */
    private static function openApi30Types(): string
    {
        $fold = static function (mixed $node) use (&$fold): mixed {
            if (is_array($node)) {
                return array_map($fold, $node);
            }
            if (! $node instanceof \stdClass) {
                return $node;
            }
            $out = new \stdClass;
            foreach (get_object_vars($node) as $name => $value) {
                $out->{$name} = $fold($value);
            }
            if (isset($out->type) && is_array($out->type)) {
                $types = array_values(array_filter($out->type, static fn (mixed $t): bool => $t !== 'null'));
                if (count($types) === 1) {
                    $out->type = $types[0];
                    if (count($types) !== count($node->type)) {
                        $out->nullable = true;
                    }
                }
            }

            return $out;
        };

        return json_encode($fold(Yaml::parseFile(self::specPath(), Yaml::PARSE_OBJECT_FOR_MAP)), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
