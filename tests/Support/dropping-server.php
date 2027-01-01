<?php

declare(strict_types=1);

/*
 * Keep-alive HTTP/1.1 server for DroppingServer: answers every GET with the
 * number of other requests received so far; reads those completely and closes
 * the connection without an answer. Prints its port once it listens.
 */

$listener = stream_socket_server('tcp://127.0.0.1:0');

if ($listener === false) {
    exit(1);
}

$name = (string) stream_socket_get_name($listener, false);
echo substr($name, (int) strrpos($name, ':') + 1), "\n";

$connections = [];
$dropped = 0;

while (true) {
    $read = [$listener, ...$connections];
    $write = $except = null;

    // Ends by itself when the test run died without stopping it.
    if ((int) stream_select($read, $write, $except, 30) === 0) {
        exit(0);
    }

    foreach ($read as $socket) {
        if ($socket === $listener) {
            $connection = stream_socket_accept($listener);

            if ($connection !== false) {
                $connections[(int) $connection] = $connection;
            }

            continue;
        }

        $head = '';

        while (!str_ends_with($head, "\r\n\r\n")) {
            $byte = fread($socket, 1);

            if ($byte === false || $byte === '') {
                break;
            }

            $head .= $byte;
        }

        if (str_starts_with($head, 'GET ')) {
            $body = (string) $dropped;
            fwrite($socket, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\n\r\n{$body}");

            continue;
        }

        if ($head !== '') {
            $length = preg_match('/^content-length: (\d+)/mi', $head, $match) === 1 ? (int) $match[1] : 0;

            if ($length > 0) {
                stream_get_contents($socket, $length);
            }

            ++$dropped;
        }

        unset($connections[(int) $socket]);
        fclose($socket);
    }
}
