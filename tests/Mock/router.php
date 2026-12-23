<?php

/**
 * A small stand-in for the ZuvoSign API, for the unit tests. It runs under PHP's built-in server:
 *
 *     ZUVOSIGN_MOCK_STATE=/tmp/state.json php -d enable_post_data_reading=0 -S 127.0.0.1:0 tests/Mock/router.php
 *
 * It keeps envelopes in a state file, answers in the API's shapes and error shape, replays Idempotency-Keys, and can
 * be told to answer the next requests with anything (status, body, headers) to test retries and errors. Control
 * routes start with /__mock/. Invented data only.
 */

declare(strict_types=1);

const PDF = "%PDF-1.7\n% a tiny test file\n%%EOF\n";

$stateFile = (string) getenv('ZUVOSIGN_MOCK_STATE');
$fh = fopen($stateFile, 'c+');
flock($fh, LOCK_EX);
$raw = stream_get_contents($fh);
$state = $raw !== '' && $raw !== false ? json_decode($raw, true) : null;
$state = is_array($state) ? $state : fresh();

function fresh(): array
{
    $events = [];
    for ($i = 1; $i <= 5; $i++) {
        $events[] = ['id' => sprintf('evt_%032x', $i), 'object' => 'event', 'sequence' => $i, 'type' => 'envelope.sent', 'created' => '2026-12-20T10:00:00.000Z', 'mode' => 'test', 'api_version' => '2026-12-17', 'data' => new stdClass()];
    }
    return ['requests' => [], 'forced' => [], 'envelopes' => [], 'order' => [], 'idem' => [], 'events' => $events, 'endpoints' => []];
}

function error(int $status, string $code, string $message, ?string $param = null, string $rid = 'req_mock'): array
{
    $types = [401 => 'authentication_error', 403 => 'permission_error', 429 => 'rate_limit_error'];
    $t = str_starts_with($code, 'idempotency_') ? 'idempotency_error' : ($types[$status] ?? ($status >= 500 ? 'api_error' : 'invalid_request_error'));
    return ['error' => ['type' => $t, 'code' => $code, 'message' => $message, 'param' => $param, 'request_id' => $rid, 'doc_url' => "https://zuvosign.com/developers/docs/errors#$code"]];
}

function hex(int $n): string
{
    return bin2hex(random_bytes($n));
}

/** @return array{0: ?string, 1: list<array{0: string, 1: string, 2: string}>} */
function multipart(string $contentType, string $body): array
{
    if (!preg_match('/boundary=("?)([^";]+)\1/', $contentType, $m)) {
        return [null, []];
    }
    $data = null;
    $files = [];
    foreach (explode('--' . $m[2], $body) as $part) {
        if ($part === '' || str_starts_with($part, '--')) {
            continue;
        }
        $part = substr($part, 2); // CRLF after the boundary
        $split = strpos($part, "\r\n\r\n");
        if ($split === false) {
            continue;
        }
        $head = substr($part, 0, $split);
        $content = substr($part, $split + 4, -2);
        preg_match('/name="([^"]*)"/', $head, $n);
        if (preg_match('/filename="([^"]*)"/', $head, $f)) {
            $files[] = [$n[1] ?? '', $f[1], $content];
        } elseif (($n[1] ?? '') === 'data') {
            $data = $content;
        }
    }
    return [$data, $files];
}

function view(array $e): array
{
    $e['metadata'] = $e['metadata'] === [] ? new stdClass() : $e['metadata'];
    return $e;
}

$method = $_SERVER['REQUEST_METHOD'];
$uri = $_SERVER['REQUEST_URI'];
$path = (string) parse_url($uri, PHP_URL_PATH);
parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
$headers = [];
foreach (getallheaders() as $k => $v) {
    $headers[strtolower($k)] = $v;
}
$body = (string) file_get_contents('php://input');

$out = null; // [status, payload, headers]

// ------------------------------------------------------------------ control
if (str_starts_with($path, '/__mock/')) {
    if ($path === '/__mock/reset') {
        $state = fresh();
        $out = [200, ['ok' => true], []];
    } elseif ($path === '/__mock/force') {
        $state['forced'][] = json_decode($body, true);
        $out = [200, ['ok' => true], []];
    } elseif ($path === '/__mock/requests') {
        $out = [200, $state['requests'], []];
    } elseif ($path === '/__mock/slow') {
        flock($fh, LOCK_UN);
        sleep((int) ($query['seconds'] ?? 3));
        $out = [200, ['slow' => true], []];
    }
    finish($fh, $state, $out[0], $out[1], $out[2], $path !== '/__mock/slow');
}

$state['requests'][] = ['method' => $method, 'path' => $path, 'query' => $query, 'headers' => $headers, 'body' => base64_encode($body)];
$key = "$method $path";

foreach ($state['forced'] as $i => $f) {
    if (str_starts_with($key, $f['match'])) {
        $state['forced'][$i]['times']--;
        if ($state['forced'][$i]['times'] <= 0) {
            array_splice($state['forced'], $i, 1);
        }
        $payload = array_key_exists('text', $f) ? $f['text'] : ($f['json'] ?? new stdClass());
        $h = $f['headers'] ?? [];
        if (array_key_exists('text', $f) && !isset($h['Content-Type'])) {
            $h['Content-Type'] = 'text/html';
        }
        finish($fh, $state, (int) $f['status'], $payload, $h);
    }
}

if (!preg_match('/^Bearer zs_(test|live)_\S+$/', $headers['authorization'] ?? '')) {
    finish($fh, $state, 401, error(401, 'invalid_api_key', 'The key is not one we know.'), []);
}

$idem = $headers['idempotency-key'] ?? null;
if ($idem !== null && $method !== 'GET') {
    $fingerprint = $key . "\n" . $body;
    $prev = $state['idem'][$idem] ?? null;
    if ($prev !== null) {
        if ($prev[0] !== $fingerprint && !str_contains($headers['content-type'] ?? '', 'multipart')) {
            finish($fh, $state, 409, error(409, 'idempotency_key_reused', 'This Idempotency-Key was used with a different request.'), []);
        }
        finish($fh, $state, $prev[1], $prev[2], ['Idempotent-Replayed' => 'true']);
    }
    [$status, $payload, $h] = dispatch($state, $method, $path, $query, $headers, $body);
    if ($status < 500 && !is_string($payload)) {
        $state['idem'][$idem] = [$fingerprint, $status, $payload];
    }
    finish($fh, $state, $status, $payload, $h);
}
[$status, $payload, $h] = dispatch($state, $method, $path, $query, $headers, $body);
finish($fh, $state, $status, $payload, $h);

/** @return array{0: array<mixed>, 1: list<array{0: string, 1: string, 2: string}>} */
function bodyOf(array $headers, string $body): array
{
    $ct = $headers['content-type'] ?? '';
    if (str_starts_with($ct, 'multipart/form-data')) {
        [$data, $files] = multipart($ct, $body);
        return [$data !== null ? json_decode($data, true) : [], $files];
    }
    return [$body !== '' ? (array) json_decode($body, true) : [], []];
}

function dispatch(array &$state, string $m, string $p, array $q, array $headers, string $body): array
{
    $missing = [404, error(404, 'resource_missing', 'No envelope has that id.', 'id'), []];
    if ($m === 'POST' && $p === '/v1/envelopes') {
        [$b, $files] = bodyOf($headers, $body);
        $id = 'env_' . hex(16);
        $docs = [];
        foreach ($files as $i => $f) {
            $docs[] = ['index' => $i, 'file_name' => $f[1], 'page_count' => 2, 'page_sizes' => [[612, 792], [595, 842]], 'sha256' => str_repeat('0', 64), 'signed_sha256' => null, 'signed_available' => false];
        }
        $people = [];
        foreach ($b['recipients'] ?? [] as $i => $r) {
            $people[] = ['id' => 'rcp_' . hex(16), 'object' => 'recipient', 'name' => $r['name'], 'email' => $r['email'], 'role' => $r['role'] ?? 'signer', 'order' => $i + 1, 'status' => 'waiting', 'delivery' => 'email', 'language' => null, 'is_turn' => false, 'sent_at' => null, 'viewed_at' => null, 'signed_at' => null, 'declined_at' => null, 'decline_reason' => null, 'delivery_problem' => null];
        }
        $e = ['id' => $id, 'object' => 'envelope', 'mode' => 'test', 'title' => $b['title'] ?? 'Untitled', 'status' => !empty($b['send']) ? 'sent' : 'draft', 'held' => false, 'scheduled_at' => null, 'sequential' => false, 'expires_in_days' => 30, 'reminder_days' => [3], 'created_at' => '2026-12-20T10:00:00.000Z', 'sent_at' => null, 'expires_at' => null, 'completed_at' => null, 'void_reason' => null, 'sealed' => false, 'external_id' => $b['external_id'] ?? null, 'metadata' => $b['metadata'] ?? [], 'documents' => $docs, 'recipients' => $people, 'fields' => []];
        $state['envelopes'][$id] = $e;
        array_unshift($state['order'], $id);
        return [201, view($e), []];
    }
    if ($m === 'GET' && $p === '/v1/envelopes') {
        $limit = (int) ($q['limit'] ?? 25);
        $ids = array_values(array_filter($state['order'], static fn ($i) => empty($q['status']) || $state['envelopes'][$i]['status'] === $q['status']));
        $start = 0;
        if (!empty($q['cursor'])) {
            $at = array_search($q['cursor'], $ids, true);
            if ($at === false) {
                return [400, error(400, 'invalid_cursor', 'The cursor is not one we gave out.', 'cursor'), []];
            }
            $start = $at + 1;
        }
        $page = array_slice($ids, $start, $limit);
        $more = $start + $limit < count($ids);
        return [200, ['object' => 'list', 'data' => array_map(static fn ($i) => view($state['envelopes'][$i]), $page), 'has_more' => $more, 'next_cursor' => $more ? end($page) : null], []];
    }
    if (preg_match('#^/v1/envelopes/(env_[0-9a-f]+)(/.*)?$#', $p, $mm)) {
        $id = $mm[1];
        $rest = $mm[2] ?? '';
        if (!isset($state['envelopes'][$id])) {
            return $missing;
        }
        $e = &$state['envelopes'][$id];
        if ($m === 'GET' && $rest === '') {
            return [200, view($e), []];
        }
        if ($m === 'PATCH' && $rest === '') {
            [$b] = bodyOf($headers, $body);
            $e = array_merge($e, $b);
            return [200, view($e), []];
        }
        if ($m === 'DELETE' && $rest === '') {
            unset($state['envelopes'][$id]);
            $state['order'] = array_values(array_diff($state['order'], [$id]));
            return [200, ['id' => $id, 'object' => 'envelope', 'deleted' => true], []];
        }
        if ($m === 'PUT' && $rest === '/fields') {
            [$b] = bodyOf($headers, $body);
            $e['fields'] = array_map(static fn ($f) => array_merge(['id' => 'fld_' . hex(16), 'required' => true, 'label' => null, 'filled' => false], $f), $b['fields']);
            return [200, view($e), []];
        }
        if ($m === 'POST' && $rest === '/send') {
            $e['status'] = 'sent';
            return [200, view($e), []];
        }
        if ($m === 'GET' && $rest === '/download') {
            $which = $q['file'] ?? 'signed';
            if ($which === 'zip') {
                return [200, "PK\x03\x04zip", ['Content-Type' => 'application/zip', 'Content-Disposition' => 'attachment; filename="envelope.zip"']];
            }
            if ($which === 'audit_trail') {
                return [200, PDF, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="../../etc/audit trail.pdf"']];
            }
            return [200, PDF, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "attachment; filename=\"$which.pdf\""]];
        }
        if ($m === 'GET' && $rest === '/events') {
            return [200, ['object' => 'list', 'data' => [], 'has_more' => false, 'next_cursor' => null], []];
        }
    }
    if ($m === 'POST' && $p === '/v1/verify') {
        [$b, $files] = bodyOf($headers, $body);
        if ($files === [] && empty($b['content_base64'])) {
            return [400, error(400, 'no_file', 'Send the file to check.', 'file'), []];
        }
        return [200, ['object' => 'verification', 'overall' => 'not_signed', 'report' => ['signatures' => []]], []];
    }
    if ($m === 'GET' && $p === '/v1/usage') {
        return [200, ['object' => 'usage', 'mode' => 'test', 'month' => '2026-12', 'documents' => 3, 'calls' => 41, 'limits' => ['documents_per_month' => 100, 'requests_per_minute' => 60, 'concurrent' => 4, 'file_mb' => 50, 'webhook_endpoints' => 3, 'log_days' => 30, 'embedded' => false], 'plan_ends_at' => null, 'brand_new_key' => 'kept'], []];
    }
    if ($m === 'GET' && $p === '/v1/events') {
        $after = (int) ($q['after'] ?? 0);
        $limit = (int) ($q['limit'] ?? 2);
        $rows = array_values(array_filter($state['events'], static fn ($e) => $e['sequence'] > $after));
        $page = array_slice($rows, 0, $limit);
        return [200, ['object' => 'list', 'data' => $page, 'has_more' => count($rows) > $limit, 'next_after' => $page !== [] ? end($page)['sequence'] : $after], []];
    }
    if ($m === 'POST' && $p === '/v1/webhook-endpoints') {
        [$b] = bodyOf($headers, $body);
        $id = 'whe_' . hex(16);
        $w = ['id' => $id, 'object' => 'webhook_endpoint', 'mode' => 'test', 'url' => $b['url'], 'description' => null, 'events' => $b['events'], 'enabled' => true, 'disabled_reason' => null, 'secret_rolling_until' => null, 'last_success_at' => null, 'created_at' => '2026-12-20T10:00:00.000Z'];
        $state['endpoints'][$id] = $w;
        return [201, $w + ['secret' => 'whsec_' . hex(16)], []];
    }
    if (preg_match('#^/v1/webhook-endpoints/(whe_[0-9a-f]+)/deliveries$#', $p, $mm) && $m === 'GET') {
        $all = [];
        for ($i = 1; $i <= 5; $i++) {
            $all[] = ['id' => "whd_$i", 'object' => 'webhook_delivery', 'endpoint_id' => $mm[1], 'event_id' => sprintf('evt_%032x', $i), 'event_type' => 'test.ping', 'status' => 'succeeded', 'attempts' => 1, 'last_status' => 200, 'last_error' => null, 'last_ms' => 5, 'next_attempt_at' => null, 'created_at' => '2026-12-20T10:00:00.000Z', 'mode' => 'test'];
        }
        $start = isset($q['cursor']) ? (int) substr((string) $q['cursor'], 4) : 0;
        $limit = (int) ($q['limit'] ?? 2);
        $page = array_slice($all, $start, $limit);
        $more = $start + $limit < count($all);
        return [200, ['object' => 'list', 'data' => $page, 'has_more' => $more, 'next_cursor' => $more ? end($page)['id'] : null], []];
    }
    if ($m === 'GET' && $p === '/v1/test/mail') {
        return [200, ['object' => 'list', 'has_more' => false, 'next_cursor' => null, 'data' => []], []];
    }
    return [404, error(404, 'route_not_found', "There is no $m $p."), []];
}

function finish($fh, array $state, int $status, mixed $payload, array $headers, bool $save = true): never
{
    if ($save) {
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($state));
        fflush($fh);
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    if (is_string($payload)) {
        $data = $payload;
        $ctype = $headers['Content-Type'] ?? 'application/pdf';
        unset($headers['Content-Type']);
    } else {
        $data = json_encode($payload, JSON_UNESCAPED_SLASHES);
        $ctype = 'application/json';
    }
    http_response_code($status);
    header('Content-Type: ' . $ctype);
    header('Request-Id: req_' . hex(10));
    foreach ($headers as $k => $v) {
        header("$k: $v");
    }
    echo $data;
    exit;
}
