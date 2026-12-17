<?php

namespace Touch\Tests\Integration;

use RuntimeException;

/**
 * A PHP built-in server (`php -S`) started for a test class, with a Touch front controller named index.php. Stop it
 * in tearDownAfterClass(). Its stdout and stderr go to a log file, see log().
 */
final class BuiltInServer
{
    private const int STARTUP_SECONDS = 10;

    /** @var resource|null */
    private $process;
    private string $log;

    /**
     * @param resource $process
     */
    private function __construct($process, private readonly int $port, string $log)
    {
        $this->process = $process;
        $this->log = $log;
    }

    /**
     * @param string $docroot Directory with the index.php that handles every request.
     * @param list<string> $phpOptions PHP settings for the `-d` option, such as `output_buffering=4096`.
     */
    public static function start(string $docroot, array $phpOptions = []): self
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            throw new RuntimeException("Could not find a free port: {$error}");
        }
        $port = (int) parse_url('tcp://' . stream_socket_get_name($socket, false), PHP_URL_PORT);
        fclose($socket);

        $log = (string) tempnam(sys_get_temp_dir(), 'touch-server-');
        $command = [PHP_BINARY, '-d', 'display_errors=0'];
        foreach ($phpOptions as $option) {
            array_push($command, '-d', $option);
        }
        array_push($command, '-S', '127.0.0.1:' . $port, '-t', $docroot, 'index.php');

        $pipes = [];
        $process = proc_open(
            $command,
            [
                0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'],
                1 => ['file', $log, 'w'],
                2 => ['file', $log, 'a'],
            ],
            $pipes,
            $docroot,
        );
        if ($process === false) {
            unlink($log);
            throw new RuntimeException('Could not start the PHP built-in server');
        }

        $server = new self($process, $port, $log);
        $deadline = microtime(true) + self::STARTUP_SECONDS;
        while (!$server->accepts()) {
            if (!proc_get_status($process)['running'] || microtime(true) > $deadline) {
                $output = $server->log();
                $server->stop();
                throw new RuntimeException(
                    "The PHP built-in server did not accept connections on port {$port}: {$output}",
                );
            }
            usleep(50_000);
        }

        return $server;
    }

    public function __destruct()
    {
        $this->stop();
    }

    public function stop(): void
    {
        if ($this->process !== null) {
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
        }
        if ($this->log !== '' && is_file($this->log)) {
            unlink($this->log);
        }
        $this->log = '';
    }

    /** What the server wrote to its stdout and stderr (PHP errors, error_log() and one line per request). */
    public function log(): string
    {
        return $this->log !== '' ? (string) file_get_contents($this->log) : '';
    }

    /**
     * Sends a request and does not follow redirects.
     *
     * @param list<string> $headers Lines like `Accept: text/plain`.
     */
    public function request(
        string $method,
        string $path,
        array $headers = [],
        string $content = '',
    ): BuiltInServerResponse {
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $content,
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 10,
        ]]);
        $body = file_get_contents('http://127.0.0.1:' . $this->port . $path, false, $context);
        if ($body === false) {
            throw new RuntimeException("No response for {$method} {$path}");
        }

        return BuiltInServerResponse::fromLines(http_get_last_response_headers() ?? [], $body);
    }

    private function accepts(): bool
    {
        $connection = @fsockopen('127.0.0.1', $this->port, $errno, $error, 0.2);
        if ($connection === false) {
            return false;
        }
        fclose($connection);
        return true;
    }
}
