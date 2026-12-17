<?php declare(strict_types=1);

/**
 * A Lambda API for one execution environment: it registers an extension, hands out a single
 * invocation, then keeps the runtime and its extension waiting, as Lambda does.
 *
 * Usage: php api.php <port> <log file> [initialized|unavailable]. Every request goes to the log,
 * one JSON object per line. One process serves every connection, so ending it ends the API.
 */

[, $port, $log] = $_SERVER['argv'];
$registration = $_SERVER['argv'][3] ?? '';
$server = stream_socket_server("tcp://127.0.0.1:$port", $errorCode, $errorMessage);
if ($server === false) {
    fwrite(STDERR, "$errorMessage\n");
    exit(1);
}

$respond = static function ($client, int $status, array $headers, string $body): void {
    $headers[] = 'Content-Length: ' . strlen($body);
    fwrite($client, "HTTP/1.1 $status OK\r\n" . implode("\r\n", $headers) . "\r\n\r\n$body");
};

/** @var array<int, resource> $clients */
$clients = [];
/** @var array<int, string> $received */
$received = [];
$invoked = false;
$read = [$server];
$write = $except = null;
while (stream_select($read, $write, $except, null) !== false) {
    foreach ($read as $stream) {
        if ($stream === $server) {
            $client = stream_socket_accept($server);
            $clients[(int) $client] = $client;
            $received[(int) $client] = '';
            continue;
        }
        $id = (int) $stream;
        $chunk = fread($stream, 65536);
        if ($chunk === '' || $chunk === false) {
            fclose($stream);
            unset($clients[$id], $received[$id]);
            continue;
        }
        $received[$id] .= $chunk;
        // One request at a time per connection: its headers, then the body they announce
        if (! preg_match('/^(\S+) (\S+) HTTP\/1\.1\r\n(.*?)\r\n\r\n(.*)$/s', $received[$id], $request)) {
            continue;
        }
        [, $method, $path, $headers, $body] = $request;
        $length = preg_match('/^Content-Length: (\d+)/mi', $headers, $match) ? (int) $match[1] : 0;
        if (strlen($body) < $length) {
            continue;
        }
        $received[$id] = '';
        $header = static fn (string $name): ?string => preg_match("/^$name: (.*)$/mi", $headers, $match) ? trim($match[1]) : null;
        file_put_contents($log, json_encode([
            'method' => $method,
            'path' => $path,
            'extensionName' => $header('Lambda-Extension-Name'),
            'extensionId' => $header('Lambda-Extension-Identifier'),
            'body' => $body,
        ]) . "\n", FILE_APPEND);

        if ($path === '/2020-01-01/extension/register' && $registration === 'initialized') {
            $respond($stream, 403, [], '{"errorType":"Extension.InvalidExtensionState"}');
        } elseif ($path === '/2020-01-01/extension/register' && $registration === 'unavailable') {
            $respond($stream, 400, [], '{"errorType":"Extension.InvalidExtensionName"}');
        } elseif ($path === '/2020-01-01/extension/register') {
            $respond($stream, 200, ['Lambda-Extension-Identifier: the-extension-id'], '{"functionName":"test"}');
        } elseif ($path === '/2018-06-01/runtime/invocation/next' && ! $invoked) {
            $invoked = true;
            $respond($stream, 200, [
                'Lambda-Runtime-Aws-Request-Id: 1',
                'Lambda-Runtime-Invoked-Function-Arn: test-function-name',
            ], '{"hello":"world"}');
        } elseif ($path === '/2018-06-01/runtime/invocation/1/response') {
            $respond($stream, 202, [], '');
        }
        // The extension's next event and the runtime's next invocation: neither comes
    }
    $read = [$server, ...$clients];
}
