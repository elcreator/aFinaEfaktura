<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * Minimal stand-ins for the eMCP 0.4 extension contracts and the Laravel MCP 0.5.9 classes the
 * aFinaEfaktura tools touch, so the real tool classes load and run without eMCP installed. Signatures
 * follow the released sources (laravel/mcp v0.5.9 Request, Response, ResponseFactory, Primitive,
 * Tool, attributes and tool annotations; eMCP Contracts, ToolError, ToolRegistry); behaviour is
 * reduced to what the tests observe. Required only by the MCP tests: once declared, eMCP counts
 * as installed for the rest of the process.
 */

namespace EvolutionCMS\eMCP\Contracts {
    interface ToolProvider
    {
        public function server(): string;

        public function tools(): array;
    }

    interface WritesSite
    {
    }

    interface DestructiveSite extends WritesSite
    {
    }

    interface RequiresPermission
    {
        public static function permission(): string|array;
    }

    interface HasDefinitionRevision
    {
        public function definitionRevision(): string;
    }
}

namespace Laravel\Mcp\Server\Attributes {
    abstract class ServerAttribute
    {
        public function __construct(public string $value)
        {
        }
    }

    #[\Attribute(\Attribute::TARGET_CLASS)]
    class Name extends ServerAttribute
    {
    }

    #[\Attribute(\Attribute::TARGET_CLASS)]
    class Description extends ServerAttribute
    {
    }
}

namespace Laravel\Mcp\Server\Tools\Annotations {
    abstract class ToolAnnotation
    {
        public function __construct(public bool $value = true)
        {
        }

        abstract public function key(): string;
    }

    #[\Attribute(\Attribute::TARGET_CLASS)]
    class IsReadOnly extends ToolAnnotation
    {
        public function key(): string
        {
            return 'readOnlyHint';
        }
    }

    #[\Attribute(\Attribute::TARGET_CLASS)]
    class IsDestructive extends ToolAnnotation
    {
        public function key(): string
        {
            return 'destructiveHint';
        }
    }

    #[\Attribute(\Attribute::TARGET_CLASS)]
    class IsIdempotent extends ToolAnnotation
    {
        public function key(): string
        {
            return 'idempotentHint';
        }
    }
}

namespace Laravel\Mcp\Server {
    use Laravel\Mcp\Server\Attributes\Name;
    use Laravel\Mcp\Server\Tools\Annotations\ToolAnnotation;

    abstract class Primitive
    {
        protected string $name = '';

        public function name(): string
        {
            $attributes = (new \ReflectionClass($this))->getAttributes(Name::class);

            return $attributes !== [] ? $attributes[0]->newInstance()->value : $this->name;
        }

        public function eligibleForRegistration(): bool
        {
            return method_exists($this, 'shouldRegister') ? (bool) $this->shouldRegister() : true;
        }
    }

    abstract class Tool extends Primitive
    {
        public function schema(\Illuminate\Contracts\JsonSchema\JsonSchema $schema): array
        {
            return [];
        }

        /** @return array<string, bool> */
        public function annotations(): array
        {
            $out = [];

            foreach ((new \ReflectionClass($this))->getAttributes(ToolAnnotation::class, \ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
                $annotation = $attribute->newInstance();
                $out[$annotation->key()] = $annotation->value;
            }

            return $out;
        }
    }
}

namespace Laravel\Mcp {
    class Request
    {
        public function __construct(private array $arguments = [])
        {
        }

        public function all(mixed $keys = null): array
        {
            return $this->arguments;
        }

        public function get(string $key, mixed $default = null): mixed
        {
            return $this->arguments[$key] ?? $default;
        }
    }

    class Response
    {
        protected function __construct(public readonly string $text, protected bool $isError = false)
        {
        }

        public static function text(string $text): static
        {
            return new static($text);
        }

        public static function structured(array $response): ResponseFactory
        {
            if ($response === []) {
                throw new \InvalidArgumentException('Structured content cannot be empty.');
            }

            return (new ResponseFactory(static::text(json_encode($response, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))))
                ->withStructuredContent($response);
        }

        public static function error(string $text): static
        {
            return new static($text, true);
        }

        public function isError(): bool
        {
            return $this->isError;
        }
    }

    class ResponseFactory
    {
        private ?array $structured = null;

        public function __construct(private Response $response)
        {
        }

        public function withStructuredContent(array $structuredContent): static
        {
            $this->structured = $structuredContent;

            return $this;
        }

        public function getStructuredContent(): ?array
        {
            return $this->structured;
        }

        public function responses(): array
        {
            return [$this->response];
        }
    }
}

namespace EvolutionCMS\eMCP\Support {
    use Laravel\Mcp\Response;

    /** The released ToolError, trimmed to what the tools use: the same codes and candidate rules. */
    final class ToolError
    {
        public const CODES = ['forbidden', 'not_found', 'ambiguous', 'invalid', 'refused', 'store_failure'];

        public static function make(string $code, string $message, int $status = 422, array $extra = []): Response
        {
            if (!in_array($code, self::CODES, true) && !preg_match('/^[a-z0-9][a-z0-9_-]*(\.[a-z0-9][a-z0-9_-]*)+$/', $code)) {
                throw new \InvalidArgumentException("Unknown tool error code [{$code}].");
            }

            $payload = ['ok' => false, 'error' => $code, 'message' => $message, 'status' => $status];

            if (isset($extra['errors']) && is_array($extra['errors']) && $extra['errors'] !== []) {
                $payload['errors'] = $extra['errors'];
            }

            if (isset($extra['candidates']) && is_array($extra['candidates'])) {
                $payload['candidates'] = array_slice(array_map(
                    static fn (array $c) => ['id' => $c['id'], 'title' => (string) ($c['title'] ?? $c['name'] ?? '')],
                    array_values(array_filter($extra['candidates'], static fn ($c) => is_array($c) && isset($c['id']))),
                ), 0, 10);
            }

            unset($extra['errors'], $extra['candidates']);

            foreach ($extra as $key => $value) {
                if (is_string($key) && !array_key_exists($key, $payload)) {
                    $payload[$key] = $value;
                }
            }

            return Response::error((string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
        }
    }

    /** eMCP's per-call gate for tools that only sometimes destroy data; tests set the answer. */
    final class CallPermissions
    {
        public static bool $destructive = false;

        public static function destructiveAllowed(?object $request = null): bool
        {
            return self::$destructive;
        }
    }
}

namespace EvolutionCMS\eMCP\Services {
    use EvolutionCMS\eMCP\Contracts\ToolProvider;
    use Laravel\Mcp\Server\Attributes\Name;
    use Laravel\Mcp\Server\Tool;

    /** Collects providers like the released registry: a tool needs to be a Tool with a #[Name] outside evo.*. */
    final class ToolRegistry
    {
        /** @var array<string, list<class-string>> */
        public array $tools = [];

        /** @var array<class-string, string> */
        public array $rejected = [];

        public function register(ToolProvider $provider): void
        {
            foreach ($provider->tools() as $class) {
                $attributes = class_exists($class) ? (new \ReflectionClass($class))->getAttributes(Name::class) : [];
                $name = $attributes === [] ? '' : $attributes[0]->newInstance()->value;

                if (!is_subclass_of($class, Tool::class) || $name === '' || str_starts_with($name, 'evo.')) {
                    $this->rejected[$class] = 'not acceptable';
                    continue;
                }

                $this->tools[$provider->server()][] = $class;
            }
        }

        /** @return list<class-string> */
        public function toolsFor(string $handle): array
        {
            return $this->tools[$handle] ?? [];
        }
    }
}

namespace EfakturaTests\Mcp {
    use Illuminate\Contracts\JsonSchema\JsonSchema;

    /** Records the schema a tool declares: type, description, required and enum per field. */
    final class SchemaField
    {
        /** What Illuminate\JsonSchema's types have; anything else is a fatal error in eMCP's tools/list. */
        private const METHODS = ['required', 'nullable', 'title', 'description', 'enum', 'default', 'min', 'max', 'pattern', 'format', 'items'];

        public array $spec;

        public function __construct(string $type)
        {
            $this->spec = ['type' => $type, 'required' => false];
        }

        public function __call(string $method, array $args): self
        {
            if (!in_array($method, self::METHODS, true)) {
                throw new \BadMethodCallException("The JSON schema types have no {$method}().");
            }

            $this->spec[$method] = match ($method) {
                'required' => $args[0] ?? true,
                'items' => $args[0] instanceof self ? $args[0]->spec : null,
                default => $args[0] ?? true,
            };

            return $this;
        }
    }

    final class SchemaRecorder implements JsonSchema
    {
        public function object(\Closure|array $properties = [])
        {
            return new SchemaField('object');
        }

        public function array()
        {
            return new SchemaField('array');
        }

        public function string()
        {
            return new SchemaField('string');
        }

        public function integer()
        {
            return new SchemaField('integer');
        }

        public function number()
        {
            return new SchemaField('number');
        }

        public function boolean()
        {
            return new SchemaField('boolean');
        }

        public function union(array $types)
        {
            return new SchemaField(implode('|', $types));
        }

        /** Part of the contract since Laravel 13 (Evolution CMS 3.6). */
        public function anyOf(\Closure|array $schemas)
        {
            return new SchemaField('anyOf');
        }
    }
}
