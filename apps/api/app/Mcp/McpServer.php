<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Mcp\Tools\DeleteRows;
use App\Mcp\Tools\DescribeTable;
use App\Mcp\Tools\GetAdvisors;
use App\Mcp\Tools\GetLogs;
use App\Mcp\Tools\InsertRows;
use App\Mcp\Tools\ListBuckets;
use App\Mcp\Tools\ListObjects;
use App\Mcp\Tools\ListTables;
use App\Mcp\Tools\SelectRows;
use App\Mcp\Tools\UpdateRows;
use Illuminate\Contracts\Container\Container;
use stdClass;
use Throwable;

/**
 * JSON-RPC 2.0 / Model Context Protocol (tools only), one message per call.
 * `handle()` returns the response to send, or null for a notification.
 */
class McpServer
{
    public const PARSE_ERROR = -32700;

    public const INVALID_REQUEST = -32600;

    public const METHOD_NOT_FOUND = -32601;

    public const INVALID_PARAMS = -32602;

    public const INTERNAL_ERROR = -32603;

    /** @var list<class-string<McpTool>> */
    private const TOOLS = [
        ListTables::class, DescribeTable::class, SelectRows::class,
        InsertRows::class, UpdateRows::class, DeleteRows::class,
        ListBuckets::class, ListObjects::class,
        GetAdvisors::class, GetLogs::class,
    ];

    public function __construct(private readonly Container $container) {}

    /**
     * @return array<string, McpTool>
     */
    public function tools(): array
    {
        $tools = [];
        foreach (self::TOOLS as $class) {
            $tool = $this->container->make($class);
            $tools[$tool->name()] = $tool;
        }

        return $tools;
    }

    /**
     * @param  mixed  $message  the decoded JSON body
     * @return array<string, mixed>|null
     */
    public function handle(mixed $message, McpContext $context): ?array
    {
        if (! is_array($message) || array_is_list($message)) {
            return self::error(null, self::INVALID_REQUEST, $message === [] || (is_array($message) && array_is_list($message)) ? 'Batch requests are not supported.' : 'Invalid request.');
        }

        $id = $message['id'] ?? null;
        $isNotification = ! array_key_exists('id', $message);

        // A response of the client to a request of ours: nothing to do.
        if (! array_key_exists('method', $message) && (array_key_exists('result', $message) || array_key_exists('error', $message))) {
            return null;
        }

        if (($message['jsonrpc'] ?? null) !== '2.0'
            || ! is_string($message['method'] ?? null)
            || (! $isNotification && ! is_string($id) && ! is_int($id))
            || (array_key_exists('params', $message) && ! is_array($message['params']))) {
            return self::error(is_string($id) || is_int($id) ? $id : null, self::INVALID_REQUEST, 'Invalid request.');
        }

        $method = $message['method'];
        $params = $message['params'] ?? [];

        if ($isNotification) {
            return null;
        }

        try {
            return match ($method) {
                'initialize' => self::result($id, $this->initialize()),
                'ping' => self::result($id, new stdClass),
                'tools/list' => self::result($id, ['tools' => $this->list($context)]),
                'tools/call' => self::result($id, $this->call($params, $context)),
                default => self::error($id, self::METHOD_NOT_FOUND, 'Method not found.'),
            };
        } catch (McpInvalidParams $exception) {
            return self::error($id, self::INVALID_PARAMS, $exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);

            return self::error($id, self::INTERNAL_ERROR, __('mcp.internal'), ['code' => 'internal_error']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function result(string|int|null $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * @param  array<string, mixed>|null  $data
     * @return array<string, mixed>
     */
    public static function error(string|int|null $id, int $code, string $message, ?array $data = null): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => array_filter(['code' => $code, 'message' => $message, 'data' => $data], static fn (mixed $value): bool => $value !== null)];
    }

    /**
     * @return array<string, mixed>
     */
    private function initialize(): array
    {
        return [
            'protocolVersion' => (string) config('mcp.protocol_version', '2025-06-18'),
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => (array) config('mcp.server'),
            'instructions' => 'Tools act as the owner of the access token: row level security and the token scopes apply. Write tools appear only when the token can write.',
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function list(McpContext $context): array
    {
        $list = [];
        foreach ($this->tools() as $tool) {
            if ($tool->denial($context) === null) {
                $list[] = $tool->definition();
            }
        }

        return $list;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function call(array $params, McpContext $context): array
    {
        $name = $params['name'] ?? null;
        $arguments = $params['arguments'] ?? [];
        $tools = $this->tools();

        if (! is_string($name) || ! isset($tools[$name])) {
            throw new McpInvalidParams('Unknown tool.');
        }
        if (! is_array($arguments) || ($arguments !== [] && array_is_list($arguments))) {
            throw new McpInvalidParams('"arguments" must be an object.');
        }

        $tool = $tools[$name];

        if (($denied = $tool->denial($context)) !== null) {
            return self::toolResult(['error' => ['code' => 'insufficient_scope', 'message' => $denied]], true);
        }

        try {
            return self::toolResult($tool->call($arguments, $context), false);
        } catch (McpToolError $error) {
            return self::toolResult(['error' => ['code' => $error->errorCode, 'message' => $error->getMessage()]], true);
        } catch (McpInvalidParams $error) {
            throw $error;
        } catch (Throwable $exception) {
            report($exception);

            return self::toolResult(['error' => ['code' => 'internal_error', 'message' => __('mcp.tool_internal')]], true);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function toolResult(array $data, bool $isError): array
    {
        return [
            'content' => [['type' => 'text', 'text' => ResultFormatter::encode($data, (int) config('mcp.max_result_bytes', 100 * 1024))]],
            'isError' => $isError,
        ];
    }
}
