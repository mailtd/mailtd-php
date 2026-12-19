<?php

declare(strict_types=1);

// The parent supplies one response per request over stdin.
if (PHP_SAPI !== 'cli') {
    exit(1);
}

$server = stream_socket_server('tcp://127.0.0.1:0');
echo stream_socket_get_name($server, false), "\n";

while (($input = fgets(STDIN)) !== false) {
    $reply = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
    $socket = stream_socket_accept($server, 10);
    if ($socket === false) {
        exit(1);
    }

    $line = trim(fgets($socket));
    $headers = [];
    while (($field = fgets($socket)) !== false && $field !== "\r\n") {
        [$name, $value] = explode(':', $field, 2);
        $headers[strtolower($name)] = trim($value);
    }

    $length = (int) ($headers['content-length'] ?? 0);
    $body = $length > 0 ? stream_get_contents($socket, $length) : '';
    echo json_encode(['line' => $line, 'headers' => $headers, 'body' => base64_encode($body)]), "\n";

    if ($reply !== null) {
        [$status, $data] = $reply;
        $bytes = base64_decode($data, true);
        if (str_contains($bytes, '{address}')) {
            $address = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['address'];
            $bytes = str_replace('{address}', $address, $bytes);
        }
        $fields = ($reply[2] ?? []) + [
            'Content-Type' => 'application/json',
            'Content-Length' => strlen($bytes),
            'Connection' => 'close',
        ];
        fwrite($socket, "HTTP/1.1 $status Test\r\n");
        foreach ($fields as $key => $value) {
            fwrite($socket, "$key: $value\r\n");
        }
        fwrite($socket, "\r\n$bytes");
    }

    fclose($socket);
}
