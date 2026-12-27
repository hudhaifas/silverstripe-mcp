<?php

namespace Hudhaifas\MCP;

use Mcp\Schema\Tool as ToolDefinition;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\ClientGateway;
use Mcp\Server\Exception\ToolCallException;
use Mcp\Server\Handler\ToolHandlerInterface;
use Psr\Log\LoggerInterface;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Validation\ValidationException;
use stdClass;
use Throwable;

/**
 * A tool of the registry as the MCP SDK takes it: its describe() as the definition, and its run() as the handler.
 */
class RegisteredTool implements ToolHandlerInterface
{
    /**
     * @param string $class a Tool
     * @param array $about its describe()
     */
    public function __construct(
        private readonly string $name,
        private readonly string $class,
        private readonly array $about
    ) {
    }

    public function definition(): ToolDefinition
    {
        $title = $this->title();

        return new ToolDefinition(
            $this->name,
            $title,
            $this->inputSchema(),
            $this->about['description'] ?? '',
            // What a tool doesn't say is left out, and the client then supposes the worst
            new ToolAnnotations(
                $title,
                $this->readOnly(),
                $this->about['destructive'] ?? null,
                $this->about['idempotent'] ?? null,
                $this->about['openWorld'] ?? null
            ),
            // ChatGPT asks it of each tool. The server checks the token on every call whatever it says
            meta: ['securitySchemes' => [['type' => 'oauth2', 'scopes' => [$this->readOnly() ? 'read' : 'write']]]]
        );
    }

    private function readOnly(): bool
    {
        return ($this->about['readOnly'] ?? false) === true;
    }

    /** The SDK calls it after checking the arguments against the schema */
    public function execute(array $arguments, ClientGateway $gateway): mixed
    {
        try {
            return $this->run(json_decode(json_encode($arguments), true));
        } catch (ToolException $e) {
            throw new ToolCallException($e->getMessage());
        }
    }

    /** @throws ToolException the only failure it lets out, with a text that is for the caller to read */
    private function run(array $arguments): mixed
    {
        if (!$this->readOnly()) {
            $counted = (array) ($arguments[$this->about['counts'] ?? ''] ?? []);
            Grant::current()->connection->spend(max(1, count($counted)));
        }
        try {
            $result = $this->class::run($arguments);
        } catch (Throwable $e) {
            // The name only: the arguments, and what an unexpected error says, may be private
            Injector::inst()->get(LoggerInterface::class)
                ->warning('[MCP] Tool failed', ['tool' => $this->name, 'error' => get_class($e)]);
            $said = $e instanceof ToolException || $e instanceof ValidationException;
            throw new ToolException($said ? mb_substr($e->getMessage(), 0, 300) : 'The tool failed.');
        }
        if (json_encode($result) === false) {
            throw new ToolException('The result could not be encoded.');
        }

        return $result;
    }

    /** The name people see: describe()'s title, else its name in words (GetPersonChildren: "Get person children") */
    private function title(): string
    {
        $title = trim($this->about['title'] ?? '');

        return $title !== '' ? $title : ucfirst(strtolower(implode(' ', preg_split(
            '/(?<=[a-z])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/',
            $this->name
        ))));
    }

    private function inputSchema(): array
    {
        return RegisteredTool::schema([
            'properties' => $this->about['parameters'] ?? [],
            'type' => 'object',
        ]);
    }

    /**
     * describe()'s way to JSON Schema: 'required' => true on a property becomes a name in its object's list, and an
     * object that names its properties takes no other, unless it says 'additionalProperties'
     */
    private static function schema(array $spec): array
    {
        if (is_bool($spec['required'] ?? null)) {
            unset($spec['required']);
        }
        // Only a description is a text. Anything else that names no type (an enum, oneOf) is left as it was written
        if (!array_diff_key($spec, ['title' => 1, 'description' => 1, 'default' => 1])) {
            $spec['type'] = 'string';
        }
        if (is_array($spec['items'] ?? null)) {
            $spec['items'] = RegisteredTool::schema($spec['items']);
        }
        if (is_array($spec['properties'] ?? null)) {
            $spec += ['additionalProperties' => false];
            $required = array_keys(array_filter(
                $spec['properties'],
                fn($property) => ($property['required'] ?? false) === true
            ));
            if ($required) {
                $spec['required'] = array_values(array_unique([...$spec['required'] ?? [], ...$required]));
            }
            $spec['properties'] = array_map([RegisteredTool::class, 'schema'], $spec['properties']) ?: new stdClass();
        }

        return $spec;
    }
}
