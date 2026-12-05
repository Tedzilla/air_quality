<?php

declare(strict_types=1);

namespace AirQuality\Tests\Support;

/**
 * Runs PHP's built-in web server on a free local port for the duration of a test.
 */
final class PhpServer
{
    /** @var resource */
    private $process;
    public readonly string $baseUrl;

    /** @param array<string, string> $env extra environment variables for the server */
    public function __construct(string $docRoot, string $router, array $env = [])
    {
        $port = self::freePort();
        $this->baseUrl = 'http://127.0.0.1:' . $port;

        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $docRoot, $router],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            $env + getenv(),
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('Cannot start PHP built-in server');
        }
        $this->process = $process;

        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($socket !== false) {
                fclose($socket);
                return;
            }
            usleep(50_000);
        }
        $this->stop();
        throw new \RuntimeException('PHP built-in server did not start on port ' . $port);
    }

    /**
     * @return array{status: int, body: string, content_type: string, headers: array<string, string>}
     */
    public function get(string $path): array
    {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]);
        $body = file_get_contents($this->baseUrl . $path, false, $context);
        $headers = $http_response_header ?? [];

        preg_match('#^HTTP/\S+ (\d{3})#', $headers[0] ?? '', $match);
        $named = [];
        foreach (array_slice($headers, 1) as $header) {
            if (str_contains($header, ':')) {
                [$name, $value] = explode(':', $header, 2);
                $named[strtolower(trim($name))] = trim($value);
            }
        }

        return [
            'status' => (int) ($match[1] ?? 0),
            'body' => (string) $body,
            'content_type' => $named['content-type'] ?? '',
            'headers' => $named,
        ];
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
    }

    public function __destruct()
    {
        $this->stop();
    }

    private static function freePort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            throw new \RuntimeException('Cannot find a free port: ' . $errstr);
        }
        $name = stream_socket_get_name($server, false);
        fclose($server);

        return (int) substr((string) $name, strrpos((string) $name, ':') + 1);
    }
}
