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
