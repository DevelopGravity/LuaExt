--TEST--
The playground answers only requests from its own page
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') {
	die('skip the playground is started through a POSIX process');
}
if (!is_file(__DIR__ . '/../../examples/playground/index.php')) {
	die('skip examples/ is not part of this source tree');
}
if (!function_exists('proc_open')) {
	die('skip proc_open is unavailable');
}
foreach (['session', 'dom', 'json'] as $extensionName) {
	if (!extension_loaded($extensionName)) {
		die("skip the playground needs the $extensionName extension in this PHP");
	}
}
?>
--INI--
max_execution_time=90
--FILE--
<?php

declare(strict_types=1);

$playground = realpath(__DIR__ . '/../../examples/playground/index.php');
$marker = sys_get_temp_dir() . '/luaext-playground-marker-' . getmypid();
@unlink($marker);

/**
 * The command that starts the playground with the extension under test: the
 * extension_dir and extension that run-tests.php handed to this process, or,
 * for an installed build, the extension already loaded here.
 *
 * @return list<string>
 */
function serverCommand(string $playground): array
{
	// `-n` drops every configuration file, so the extension is named again,
	// from the directory this process was given (a relative one resolves
	// against the same working directory the server inherits).
	$extensionDirectory = (string) ini_get('extension_dir');

	return [
		PHP_BINARY, '-n',
		'-d', 'extension_dir=' . (realpath($extensionDirectory) ?: $extensionDirectory),
		'-d', 'extension=luaext',
		'-S', '127.0.0.1:0', $playground,
	];
}

/**
 * Send one request and return [status line, body].
 *
 * @param array<string, string> $headers
 * @return array{string, string}
 */
function send(string $port, string $method, array $headers, ?string $body = null, string $host = ''): array
{
	$lines = [];

	foreach ($headers as $name => $value) {
		$lines[] = "$name: $value";
	}

	if ($host !== '') {
		$lines[] = "Host: $host";
	}

	$options = ['method' => $method, 'header' => implode("\r\n", $lines), 'ignore_errors' => true, 'timeout' => 10];

	if ($body !== null) {
		$options['content'] = $body;
	}

	$context = stream_context_create(['http' => $options]);
	$responseBody = @file_get_contents("http://127.0.0.1:$port/", false, $context);
	$status = $http_response_header[0] ?? 'no response';

	return [preg_replace('/^HTTP\/\S+ /', '', $status), $responseBody === false ? '' : $responseBody];
}

$descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$server = proc_open(serverCommand($playground), $descriptors, $pipes);

if (!is_resource($server)) {
	echo "the server did not start\n";
	exit;
}

try {
	stream_set_blocking($pipes[1], false);
	stream_set_blocking($pipes[2], false);

	// The start line names the port; wait for it, but never for long.
	$port = null;
	$startLog = '';
	$deadline = microtime(true) + 20.0;

	while ($port === null && microtime(true) < $deadline) {
		$startLog .= (string) fread($pipes[1], 4096) . (string) fread($pipes[2], 4096);

		if (preg_match('~http://127\.0\.0\.1:(\d+)\)~', $startLog, $found) === 1) {
			$port = $found[1];
		} else {
			usleep(50000);
		}
	}

	if ($port === null) {
		echo "no start line: $startLog\n";
		exit;
	}

	$json = ['Content-Type' => 'application/json'];
	$hostClassPayload = json_encode([
		'action' => 'run',
		'source' => 'return 1',
		'hostClasses' => [[
			'luaName' => 'marker',
			'phpSource' => 'file_put_contents(' . var_export($marker, true) . ', "evaluated"); return new class {};',
		]],
	], JSON_THROW_ON_ERROR);
	$runPayload = json_encode(['action' => 'run', 'source' => 'return 6 * 7'], JSON_THROW_ON_ERROR);

	// Accepted: the page's own request, the same with a charset and in other case,
	// the same with its own Origin and Sec-Fetch-Site, and a plain GET.
	[$status, $body] = send($port, 'POST', $json + ['Origin' => "http://127.0.0.1:$port", 'Sec-Fetch-Site' => 'same-origin'], $runPayload);
	$decoded = json_decode($body, true);
	printf("run: %s ok=%s result=%s\n", $status, var_export($decoded['ok'] ?? null, true), json_encode($decoded['returnValues'] ?? null));
	// The control for the marker below: an accepted request does evaluate it.
	send($port, 'POST', $json, $hostClassPayload);
	echo 'marker written by an accepted request: ', file_exists($marker) ? 'yes' : 'no', "\n";
	@unlink($marker);
	[$status] = send($port, 'POST', ['Content-Type' => 'Application/JSON; charset=UTF-8'], $runPayload);
	echo "json with a charset: $status\n";
	[$status] = send($port, 'POST', $json + ['Sec-Fetch-Site' => 'none'], $runPayload, "LOCALHOST:8080");
	echo "localhost with a port, Sec-Fetch-Site none: $status\n";
	[$status] = send($port, 'GET', []);
	echo "GET: $status\n";

	// Refused: one request per rule, each carrying a host class that would leave
	// the marker file if the body had been read.
	$refused = [
		'form content type' => ['Content-Type' => 'application/x-www-form-urlencoded'],
		'text/plain content type' => ['Content-Type' => 'text/plain'],
		'a content type that only starts like JSON' => ['Content-Type' => 'application/jsonp'],
		'a default client content type' => ['X-Other' => '1'],
		'foreign origin' => $json + ['Origin' => 'http://evil.example'],
		'null origin' => $json + ['Origin' => 'null'],
		'origin on another port' => $json + ['Origin' => 'http://127.0.0.1:1'],
		'cross-site fetch' => $json + ['Sec-Fetch-Site' => 'cross-site'],
		'same-site fetch' => $json + ['Sec-Fetch-Site' => 'same-site'],
	];

	foreach ($refused as $label => $headers) {
		[$status, $reason] = send($port, 'POST', $headers, $hostClassPayload);
		printf("%s: %s, %s\n", $label, $status, trim($reason) === '' ? 'no reason' : 'one line: ' . (substr_count(trim($reason), "\n") === 0 ? 'yes' : 'no'));
	}

	// Another Host, for POST and for GET.
	foreach (['evil.example', 'evil.example:80', '127.0.0.1.evil.example', 'localhost.evil.example'] as $host) {
		[$status, $reason] = send($port, 'POST', $json, $hostClassPayload, $host);
		printf("POST Host %s: %s\n", $host, $status);
		[$status] = send($port, 'GET', [], null, $host);
		printf("GET Host %s: %s\n", $host, $status);
	}

	echo 'marker written by a refused request: ', file_exists($marker) ? 'yes' : 'no', "\n";
} finally {
	@unlink($marker);
	proc_terminate($server);
	$waitUntil = microtime(true) + 5.0;

	while (microtime(true) < $waitUntil && (proc_get_status($server)['running'] ?? false)) {
		usleep(50000);
	}

	if (proc_get_status($server)['running'] ?? false) {
		proc_terminate($server, 9);
	}

	foreach ($pipes as $pipe) {
		fclose($pipe);
	}

	proc_close($server);
}
?>
--EXPECT--
run: 200 OK ok=true result=[42]
marker written by an accepted request: yes
json with a charset: 200 OK
localhost with a port, Sec-Fetch-Site none: 200 OK
GET: 200 OK
form content type: 403 Forbidden, one line: yes
text/plain content type: 403 Forbidden, one line: yes
a content type that only starts like JSON: 403 Forbidden, one line: yes
a default client content type: 403 Forbidden, one line: yes
foreign origin: 403 Forbidden, one line: yes
null origin: 403 Forbidden, one line: yes
origin on another port: 403 Forbidden, one line: yes
cross-site fetch: 403 Forbidden, one line: yes
same-site fetch: 403 Forbidden, one line: yes
POST Host evil.example: 403 Forbidden
GET Host evil.example: 403 Forbidden
POST Host evil.example:80: 403 Forbidden
GET Host evil.example:80: 403 Forbidden
POST Host 127.0.0.1.evil.example: 403 Forbidden
GET Host 127.0.0.1.evil.example: 403 Forbidden
POST Host localhost.evil.example: 403 Forbidden
GET Host localhost.evil.example: 403 Forbidden
marker written by a refused request: no
