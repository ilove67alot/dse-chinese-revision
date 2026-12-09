<?php
declare(strict_types=1);

// Tiny PostgREST stand-in for local tests: php -S 127.0.0.1:8099 scripts/battle_rest_standin.php
// Set BATTLE_SQLITE to the database file. Not used in production.

require_once __DIR__ . '/battle_engine.php';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$sqlite = getenv('BATTLE_SQLITE');
if (!$sqlite) {
    $sqlite = sys_get_temp_dir() . '/dse-battle-standin.sqlite';
}
$engine = BattleEngine::open($sqlite);

if (str_starts_with($path, '/auth/v1/')) {
    standin_oauth($path, $sqlite);
    return true;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (preg_match('#^/rest/v1/rpc/([a-z_]+)$#', $path, $match)) {
    $body = json_decode((string) file_get_contents('php://input'), true);
    $args = is_array($body) ? $body : [];
    echo json_encode($engine->dispatch($match[1], $args), JSON_UNESCAPED_UNICODE);
    return true;
}

if ($path === '/rest/v1/fanwen' || $path === '/rest/v1/vocab') {
    echo json_encode(standin_page($path), JSON_UNESCAPED_UNICODE);
    return true;
}

http_response_code(404);
echo json_encode(['message' => 'not found', 'code' => 'PGRST204']);
return true;

/** @return list<array<string, mixed>> */
function standin_page(string $path): array
{
    $root = dirname(__DIR__) . '/data';
    if ($path === '/rest/v1/vocab') {
        $rows = json_decode((string) file_get_contents($root . '/vocab.json'), true, 512, JSON_THROW_ON_ERROR);
    } else {
        $rows = [];
        foreach (glob($root . '/fanwen/*.json') as $file) {
            $rows[] = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        }
        usort($rows, fn($a, $b) => $a['sort_order'] <=> $b['sort_order']);
    }
    $offset = max(0, (int) ($_GET['offset'] ?? 0));
    $limit = max(0, (int) ($_GET['limit'] ?? count($rows)));
    return array_slice($rows, $offset, $limit);
}

function standin_oauth(string $path, string $sqlite): void
{
    $file = $sqlite . '.auth.json';
    $store = standin_auth_load($file);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($path === '/auth/v1/authorize' && $method === 'GET') {
        $redirect = (string) ($_GET['redirect_to'] ?? '');
        $challenge = (string) ($_GET['code_challenge'] ?? '');
        if ($redirect === '' || $challenge === '' || !preg_match('#^https?://#', $redirect)) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'invalid_request']);
            return;
        }
        $store['seq'] = (int) ($store['seq'] ?? 0) + 1;
        $n = $store['seq'];
        $people = [
            1 => ['林老師', 'teacher@school.test'],
            2 => ['陳小明', 'ming@school.test'],
            3 => ['李小華', 'wah@school.test'],
        ];
        [$name, $email] = $people[$n] ?? ['學生' . $n, 'student' . $n . '@school.test'];
        $code = bin2hex(random_bytes(8));
        $store['codes'][$code] = [
            'challenge' => $challenge,
            'id' => sprintf('00000000-0000-4000-8000-%012d', $n),
            'email' => $email,
            'name' => $name,
        ];
        standin_auth_save($file, $store);
        $join = str_contains($redirect, '?') ? '&' : '?';
        header('Location: ' . $redirect . $join . 'code=' . rawurlencode($code), true, 302);
        return;
    }

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    if ($path === '/auth/v1/token' && $method === 'POST') {
        $body = json_decode((string) file_get_contents('php://input'), true);
        $body = is_array($body) ? $body : [];
        $grant = (string) ($_GET['grant_type'] ?? '');
        if ($grant === 'pkce') {
            $code = (string) ($body['auth_code'] ?? '');
            $verifier = (string) ($body['code_verifier'] ?? '');
            $row = $store['codes'][$code] ?? null;
            $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
            if (!is_array($row) || !hash_equals((string) $row['challenge'], $challenge)) {
                http_response_code(400);
                echo json_encode(['error' => 'invalid_grant']);
                return;
            }
            unset($store['codes'][$code]);
            echo json_encode(standin_issue($store, $row), JSON_UNESCAPED_UNICODE);
            standin_auth_save($file, $store);
            return;
        }
        if ($grant === 'refresh_token') {
            $refresh = (string) ($body['refresh_token'] ?? '');
            $row = null;
            foreach ($store['sessions'] as $access => $session) {
                if (($session['refresh_token'] ?? '') === $refresh) {
                    $row = $session;
                    unset($store['sessions'][$access]);
                    break;
                }
            }
            if ($row === null) {
                http_response_code(400);
                echo json_encode(['error' => 'invalid_grant']);
                return;
            }
            echo json_encode(standin_issue($store, $row), JSON_UNESCAPED_UNICODE);
            standin_auth_save($file, $store);
            return;
        }
        http_response_code(400);
        echo json_encode(['error' => 'unsupported_grant']);
        return;
    }

    if ($path === '/auth/v1/user') {
        $token = standin_bearer();
        $session = $store['sessions'][$token] ?? null;
        if ($token === '' || !is_array($session)) {
            http_response_code(401);
            echo json_encode(['message' => 'invalid']);
            return;
        }
        echo json_encode([
            'id' => $session['id'],
            'email' => $session['email'],
            'user_metadata' => ['full_name' => $session['name'], 'name' => $session['name']],
        ], JSON_UNESCAPED_UNICODE);
        return;
    }

    if ($path === '/auth/v1/logout') {
        $token = standin_bearer();
        if ($token !== '') {
            unset($store['sessions'][$token]);
            standin_auth_save($file, $store);
        }
        http_response_code(204);
        return;
    }

    http_response_code(404);
    echo json_encode(['message' => 'not found']);
}

function standin_bearer(): string
{
    $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if ($auth === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $value) {
            if (strcasecmp((string) $name, 'Authorization') === 0) {
                $auth = (string) $value;
            }
        }
    }
    if (preg_match('/Bearer\s+(\S+)/i', $auth, $match)) {
        return $match[1];
    }
    return '';
}

/** @param array<string, mixed> $store @param array<string, mixed> $row @return array<string, mixed> */
function standin_issue(array &$store, array $row): array
{
    $access = 'access-' . bin2hex(random_bytes(16));
    $refresh = 'refresh-' . bin2hex(random_bytes(16));
    $store['sessions'][$access] = [
        'refresh_token' => $refresh,
        'id' => $row['id'],
        'email' => $row['email'],
        'name' => $row['name'],
    ];
    return [
        'access_token' => $access,
        'refresh_token' => $refresh,
        'expires_in' => 3600,
        'token_type' => 'bearer',
        'user' => [
            'id' => $row['id'],
            'email' => $row['email'],
            'user_metadata' => ['full_name' => $row['name'], 'name' => $row['name']],
        ],
    ];
}

/** @return array{seq:int,codes:array<string,mixed>,sessions:array<string,mixed>} */
function standin_auth_load(string $file): array
{
    $empty = ['seq' => 0, 'codes' => [], 'sessions' => []];
    if (!is_file($file)) {
        return $empty;
    }
    $data = json_decode((string) file_get_contents($file), true);
    if (!is_array($data)) {
        return $empty;
    }
    return [
        'seq' => (int) ($data['seq'] ?? 0),
        'codes' => is_array($data['codes'] ?? null) ? $data['codes'] : [],
        'sessions' => is_array($data['sessions'] ?? null) ? $data['sessions'] : [],
    ];
}

function standin_auth_save(string $file, array $data): void
{
    file_put_contents($file, json_encode($data, JSON_UNESCAPED_UNICODE), LOCK_EX);
}
