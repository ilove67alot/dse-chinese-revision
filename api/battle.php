<?php
declare(strict_types=1);

require_once __DIR__ . '/_lib/layout.php';
require_once __DIR__ . '/_lib/battle.php';
require_once __DIR__ . '/_lib/battle_store.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    battle_handle_request();
    exit;
}

header('Cache-Control: no-store');
render_header('即時對戰', 'battle');

$texts = [];
foreach (get_fanwen_list() as $item) {
    $texts[] = [
        'code' => $item['code'],
        'title' => $item['title'],
        'author' => $item['author'] ?? '',
    ];
}
?>
<h1 class="page-title">即時對戰</h1>
<p class="lead">即時對戰是本站亮點：全班同時回答同一組字詞選擇題，即時比拼排名。主持建立房間，學生憑代碼加入，不用登入。</p>
<div id="battle-root">
  <p class="muted">正在準備房間……</p>
</div>
<noscript><p class="empty">此頁需要瀏覽器腳本，才能即時更新題目和分數。</p></noscript>
<script type="application/json" id="battle-texts"><?= json_encode($texts, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="/assets/battle.js" defer></script>
<?php
render_footer();

function battle_handle_request(): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    $body = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($body)) {
        battle_send(['ok' => false, 'error' => 'bad_choice', 'message' => '請再試一次。'], 400);
        return;
    }
    if (!supabase_enabled()) {
        battle_send([
            'ok' => false,
            'error' => 'unavailable',
            'message' => battle_error_text('unavailable'),
        ], 503);
        return;
    }

    $action = (string) ($body['action'] ?? '');
    $store = new SupabaseBattleStore();
    try {
        $result = match ($action) {
            'create' => battle_action_create($store),
            'join' => battle_action_join($store, $body),
            'state' => battle_action_state($store, $body),
            'texts' => battle_action_texts($store, $body),
            'start' => battle_action_start($store, $body),
            'answer' => battle_action_answer($store, $body),
            'reveal' => battle_action_reveal($store, $body),
            'next' => battle_action_next($store, $body),
            'end' => battle_action_end($store, $body),
            default => battle_fail(['error' => 'bad_choice']),
        };
    } catch (Throwable $e) {
        error_log('[battle] ' . preg_replace('/[0-9a-f]{32,}/i', '[redacted]', $e->getMessage()));
        $result = battle_fail(['error' => 'server']);
    }
    $status = (!empty($result['ok']) || !in_array($result['error'] ?? '', ['server', 'unavailable'], true)) ? 200 : 503;
    if (!empty($result['ok'])) {
        $status = 200;
    }
    battle_send($result, $status);
}

function battle_send(array $payload, int $status): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
}

/** @param array<string, mixed> $result */
function battle_fail(array $result): array
{
    $error = (string) ($result['error'] ?? 'server');
    return ['ok' => false, 'error' => $error, 'message' => battle_error_text($error)];
}

function battle_token(mixed $value): string
{
    $value = is_string($value) ? strtolower($value) : '';
    return preg_match('/^[0-9a-f]{64}$/', $value) ? $value : '';
}

/** @param mixed $codes @return list<string> */
function battle_valid_codes(mixed $codes): array
{
    if (!is_array($codes)) {
        return [];
    }
    $known = fanwen_titles();
    $out = [];
    foreach ($codes as $code) {
        if (is_string($code) && isset($known[$code]) && !in_array($code, $out, true)) {
            $out[] = $code;
        }
    }
    return $out;
}

function battle_action_create(SupabaseBattleStore $store): array
{
    for ($i = 0; $i < 5; $i++) {
        $code = battle_make_code();
        $token = battle_make_token();
        $created = $store->createRoom($code, $token);
        if (!empty($created['ok'])) {
            return ['ok' => true, 'code' => $code, 'host_token' => $token];
        }
        if (($created['error'] ?? '') !== 'conflict') {
            return battle_fail($created);
        }
    }
    return battle_fail(['error' => 'conflict']);
}

/** @param array<string, mixed> $body */
function battle_action_join(SupabaseBattleStore $store, array $body): array
{
    $code = battle_normalize_code((string) ($body['code'] ?? ''));
    $nickname = battle_normalize_nickname((string) ($body['nickname'] ?? ''));
    if (!battle_code_ok($code)) {
        return battle_fail(['error' => 'bad_code']);
    }
    if ($nickname === '') {
        return battle_fail(['error' => 'bad_nickname']);
    }
    $token = battle_make_token();
    $joined = $store->join($code, $nickname, $token);
    if (empty($joined['ok'])) {
        return battle_fail($joined);
    }
    return ['ok' => true, 'code' => $code, 'player_token' => $token, 'nickname' => $nickname];
}

/** @param array<string, mixed> $body */
function battle_action_state(SupabaseBattleStore $store, array $body): array
{
    $code = battle_normalize_code((string) ($body['code'] ?? ''));
    $host = battle_token($body['host_token'] ?? '');
    $player = battle_token($body['player_token'] ?? '');
    if (!battle_code_ok($code)) {
        return battle_fail(['error' => 'not_found']);
    }
    if ($host !== '') {
        $ping = $store->ping($host);
        if (empty($ping['ok'])) {
            return battle_fail($ping);
        }
        if ((string) ($ping['code'] ?? '') !== $code) {
            return battle_fail(['error' => 'forbidden']);
        }
    }
    return battle_present($store->state($code, $player), fanwen_titles());
}

/** @param array<string, mixed> $body */
function battle_action_texts(SupabaseBattleStore $store, array $body): array
{
    $host = battle_token($body['host_token'] ?? '');
    if ($host === '') {
        return battle_fail(['error' => 'forbidden']);
    }
    $codes = battle_valid_codes($body['codes'] ?? []);
    if (!$codes) {
        return battle_fail(['error' => 'no_fanwen']);
    }
    $set = $store->setFanwen($host, $codes);
    return empty($set['ok']) ? battle_fail($set) : ['ok' => true];
}

/** @param array<string, mixed> $body */
function battle_action_start(SupabaseBattleStore $store, array $body): array
{
    $host = battle_token($body['host_token'] ?? '');
    if ($host === '') {
        return battle_fail(['error' => 'forbidden']);
    }
    $codes = battle_valid_codes($body['codes'] ?? []);
    if (!$codes) {
        return battle_fail(['error' => 'no_fanwen']);
    }
    $set = $store->setFanwen($host, $codes);
    if (empty($set['ok'])) {
        return battle_fail($set);
    }
    $questions = battle_make_questions(get_all_vocab(), $codes, BATTLE_QUESTION_COUNT);
    if (!$questions) {
        return battle_fail(['error' => 'no_questions']);
    }
    $begun = $store->begin($host, $questions);
    if (empty($begun['ok'])) {
        return battle_fail($begun);
    }
    $player = battle_token($body['player_token'] ?? '');
    return battle_present($store->state((string) $begun['code'], $player), fanwen_titles());
}

/** @param array<string, mixed> $body */
function battle_action_answer(SupabaseBattleStore $store, array $body): array
{
    $player = battle_token($body['player_token'] ?? '');
    $choice = $body['choice'] ?? null;
    $valid = is_int($choice) || (is_string($choice) && preg_match('/^[0-3]$/', $choice));
    if ($player === '' || !$valid) {
        return battle_fail(['error' => 'bad_choice']);
    }
    $choice = (int) $choice;
    $submitted = $store->submit($player, $choice);
    if (empty($submitted['ok'])) {
        return battle_fail($submitted);
    }
    return ['ok' => true, 'accepted' => true];
}

/** @param array<string, mixed> $body */
function battle_action_reveal(SupabaseBattleStore $store, array $body): array
{
    $host = battle_token($body['host_token'] ?? '');
    if ($host === '') {
        return battle_fail(['error' => 'forbidden']);
    }
    $key = $store->openKey($host);
    if (!empty($key['ok'])) {
        $answers = is_array($key['answers'] ?? null) ? $key['answers'] : [];
        $awards = battle_awards((int) $key['correct_index'], (string) $key['opened_at'], $answers);
        $applied = $store->reveal($host, $awards);
        if (empty($applied['ok'])) {
            return battle_fail($applied);
        }
        $code = (string) ($applied['code'] ?? '');
    } else {
        if (($key['error'] ?? '') !== 'not_question') {
            return battle_fail($key);
        }
        $ping = $store->ping($host);
        if (empty($ping['ok'])) {
            return battle_fail($ping);
        }
        $code = (string) ($ping['code'] ?? '');
    }
    $player = battle_token($body['player_token'] ?? '');
    return battle_present($store->state($code, $player), fanwen_titles());
}

/** @param array<string, mixed> $body */
function battle_action_next(SupabaseBattleStore $store, array $body): array
{
    $host = battle_token($body['host_token'] ?? '');
    if ($host === '') {
        return battle_fail(['error' => 'forbidden']);
    }
    $next = $store->next($host);
    if (empty($next['ok'])) {
        return battle_fail($next);
    }
    $player = battle_token($body['player_token'] ?? '');
    return battle_present($store->state((string) $next['code'], $player), fanwen_titles());
}

/** @param array<string, mixed> $body */
function battle_action_end(SupabaseBattleStore $store, array $body): array
{
    $host = battle_token($body['host_token'] ?? '');
    if ($host === '') {
        return battle_fail(['error' => 'forbidden']);
    }
    $closed = $store->close($host);
    if (empty($closed['ok'])) {
        return battle_fail($closed);
    }
    $player = battle_token($body['player_token'] ?? '');
    return battle_present($store->state((string) $closed['code'], $player), fanwen_titles());
}
