<?php
declare(strict_types=1);

// php scripts/battle_test.php
// Checks scoring, the local battle stand-in, and the Google sign-in gate.
// The stand-in is not a real Supabase or Google account.

require_once dirname(__DIR__) . '/api/_lib/battle.php';
require_once dirname(__DIR__) . '/api/_lib/auth.php';
require_once dirname(__DIR__) . '/scripts/battle_engine.php';

$failed = 0;
function check(bool $ok, string $message): void
{
    global $failed;
    if ($ok) {
        echo "ok  $message\n";
        return;
    }
    $failed++;
    fwrite(STDERR, "FAIL $message\n");
}

$vocab = json_decode((string) file_get_contents(dirname(__DIR__) . '/data/vocab.json'), true, 512, JSON_THROW_ON_ERROR);
$questions = battle_make_questions($vocab, ['yueyang'], 10, 7);
check(count($questions) === 10, 'ten questions from 岳陽樓記');
$types = [];
foreach ($questions as $question) {
    $types[$question['qtype']] = true;
    $options = $question['options'];
    check(count($options) === 4 && count(array_unique($options)) === 4, 'four distinct options');
    check($question['correct_index'] >= 0 && $question['correct_index'] <= 3, 'correct index in range');
    if ($question['qtype'] === 'sentence_to_word') {
        check(mb_strpos($question['prompt'], $options[$question['correct_index']]) === false, 'sentence hides the word');
    }
}
check(isset($types['word_to_meaning'], $types['sentence_to_word']), 'more than one question type');
check(battle_points(true, 0) === 1000, 'instant correct answer is 1000');
check(battle_points(true, 10000) === 800, 'half time is 800');
check(battle_points(true, 19999) === 600, 'last millisecond is 600');
check(battle_points(true, 20000) === 0 && battle_points(false, 0) === 0, 'late or wrong is 0');
for ($i = 0; $i < 30; $i++) {
    $code = battle_make_code();
    check(battle_code_ok($code) && !preg_match('/[01ILO]/', $code), 'room code avoids ambiguous characters');
}
check(auth_safe_next('https://evil.test/fanwen.php') === '/', 'rejects off-site next');
check(auth_safe_next('//evil.test') === '/', 'rejects protocol-relative next');
check(auth_safe_next('/fanwen.php?code=yueyang') === '/fanwen.php?code=yueyang', 'keeps a local next path');

$battleSql = (string) file_get_contents(dirname(__DIR__) . '/supabase/migrations/20261209100000_battle.sql');
$authSql = (string) file_get_contents(dirname(__DIR__) . '/supabase/migrations/20261209120000_require_signin.sql');
check(str_contains($battleSql, '600 + ((400 * (20000 - p_elapsed_ms)) / 20000)'), 'SQL score formula matches PHP');
check(str_contains($battleSql, 'enable row level security'), 'RLS is enabled on the battle tables');
check(!str_contains($battleSql, 'force row level security'), 'RLS is not forced, so the security-definer functions can still read');
check(str_contains($battleSql, 'case when q.closed_at is not null then q.correct_index else null end'), 'public state hides the key until close');
check(!preg_match('/grant select on public\.questions/i', $battleSql), 'anon is not granted the questions table');
check(str_contains($authSql, 'revoke select on public.fanwen, public.vocab, public.practice_questions from anon'), 'anon cannot read content');
check(str_contains($authSql, 'revoke execute on function public.battle_state(text, text) from anon'), 'anon cannot read battle state');
check(substr_count($authSql, 'for select to authenticated using (true)') === 4, 'signed-in read policies');

$db = sys_get_temp_dir() . '/dse-battle-engine.sqlite';
@unlink($db);
$engine = BattleEngine::open($db);
$t0 = new DateTimeImmutable('2026-12-09T12:00:00.000000+00:00');
$engine->freeze($t0);
$host = battle_make_token();
$player = battle_make_token();
check(!empty($engine->createRoom('AB2K7', $host)['ok']), 'create room');
check(!empty($engine->join('ab 2k7', '甲', $player)['ok']), 'join normalises the code');
check(($engine->join('AB2K7', '甲', battle_make_token())['error'] ?? '') === 'nickname_taken', 'duplicate nickname rejected');
check(!empty($engine->setFanwen($host, ['yueyang'])['ok']), 'choose 範文');
check(!empty($engine->begin($host, [[
    'sort_order' => 1,
    'qtype' => 'word_to_meaning',
    'prompt' => '「微」的意思是：',
    'options' => ['如果沒有', '微小', '衰落', '隱約'],
    'correct_index' => 0,
]])['ok']), 'start one question');
$public = $engine->state('AB2K7', $player);
check(array_key_exists('correct_index', $public['questions'][0]) && $public['questions'][0]['correct_index'] === null, 'open question hides correct_index');
$encoded = json_encode($public, JSON_UNESCAPED_UNICODE);
check(!str_contains($encoded, $host) && !str_contains($encoded, $player), 'public state has no tokens');
check(!empty($engine->submit($player, 0)['ok']), 'submit');
$key = $engine->openKey($host);
check(($key['correct_index'] ?? null) === 0, 'host key is available only to the host token');
$bad = $engine->reveal($host, [['player_id' => $key['answers'][0]['player_id'], 'points' => 0]]);
check(($bad['error'] ?? '') === 'score_mismatch', 'rejects a score that says a correct answer was wrong');
check($engine->state('AB2K7', '')['room']['status'] === 'question', 'rejected score does not close the question');
$awards = battle_awards((int) $key['correct_index'], (string) $key['opened_at'], $key['answers']);
check(($awards[0]['points'] ?? 0) === 1000, 'PHP grades an instant answer at 1000');
check(!empty($engine->reveal($host, $awards)['ok']), 'reveal accepts the PHP score');
$revealed = $engine->state('AB2K7', $player);
check($revealed['questions'][0]['correct_index'] === 0, 'closed question shows the key');
check($revealed['players'][0]['score'] === 1000, 'score is stored');
$engine->freeze($t0->modify('+50 seconds'));
check($engine->state('AB2K7', '')['room']['status'] === 'ended', 'room ends after the host goes quiet');

$root = dirname(__DIR__);
$sqlite = sys_get_temp_dir() . '/dse-battle-http.sqlite';
@unlink($sqlite);
@unlink($sqlite . '.auth.json');
$standinLog = sys_get_temp_dir() . '/dse-standin.log';
$siteLog = sys_get_temp_dir() . '/dse-site.log';
$openLog = sys_get_temp_dir() . '/dse-open.log';
$baseEnv = getenv() ?: [];
unset($baseEnv['SUPABASE_URL'], $baseEnv['SUPABASE_ANON_KEY'], $baseEnv['NEXT_PUBLIC_SUPABASE_URL'], $baseEnv['NEXT_PUBLIC_SUPABASE_ANON_KEY']);

$standin = proc_open(
    'php -S 127.0.0.1:8766 scripts/battle_rest_standin.php',
    [1 => ['file', $standinLog, 'w'], 2 => ['file', $standinLog, 'a']],
    $standinPipes,
    $root,
    $baseEnv + ['BATTLE_SQLITE' => $sqlite]
);
$site = proc_open(
    'php -S 127.0.0.1:8765 router.php',
    [1 => ['file', $siteLog, 'w'], 2 => ['file', $siteLog, 'a']],
    $sitePipes,
    $root,
    $baseEnv + ['SUPABASE_URL' => 'http://127.0.0.1:8766', 'SUPABASE_ANON_KEY' => 'standin-key']
);
$open = proc_open(
    'php -S 127.0.0.1:8767 router.php',
    [1 => ['file', $openLog, 'w'], 2 => ['file', $openLog, 'a']],
    $openPipes,
    $root,
    $baseEnv
);

register_shutdown_function(static function () use ($standin, $site, $open) {
    foreach ([$standin, $site, $open] as $proc) {
        if (is_resource($proc)) {
            proc_terminate($proc);
        }
    }
});

function wait_port(int $port): void
{
    for ($i = 0; $i < 50; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);
        if ($socket) {
            fclose($socket);
            return;
        }
        usleep(100000);
    }
    throw new RuntimeException("port $port did not open");
}

/** @return array{status:int,body:string} */
function http_call(string $method, string $url, ?array $json, string $cookie, bool $follow = false): array
{
    $ch = curl_init($url);
    $headers = ['Accept: text/html,application/json'];
    if ($json !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_TIMEOUT => 20,
    ]);
    if ($json !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_UNESCAPED_UNICODE));
    }
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => (string) $body];
}

try {
    wait_port(8766);
    wait_port(8765);
    wait_port(8767);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n" . file_get_contents($siteLog) . file_get_contents($standinLog));
    exit(1);
}

$locked = http_call('GET', 'http://127.0.0.1:8767/', null, sys_get_temp_dir() . '/dse-empty.cookie');
check(str_contains($locked['body'], '這個網站需要已連接的 Supabase，目前尚未設定。'), 'missing Supabase explains itself');
check(!str_contains($locked['body'], 'action=google') && !str_contains($locked['body'], '岳陽樓記') && !str_contains($locked['body'], 'fanwen-grid'), 'missing Supabase does not open the booklet');

$guest = sys_get_temp_dir() . '/dse-guest.cookie';
@unlink($guest);
foreach (['/', '/fanwen.php', '/flashcards.php', '/quiz.php', '/practice.php', '/writing.php', '/battle.php'] as $path) {
    $page = http_call('GET', 'http://127.0.0.1:8765' . $path, null, $guest);
    check(str_contains($page['body'], '使用 Google 帳戶登入'), "$path shows Google sign-in");
    check(!str_contains($page['body'], 'type="password"') && !str_contains($page['body'], 'fanwen-grid'), "$path hides the booklet");
}
$denied = http_call('POST', 'http://127.0.0.1:8765/battle.php', ['action' => 'create'], $guest);
$deniedJson = json_decode($denied['body'], true);
check($denied['status'] === 401 && ($deniedJson['error'] ?? '') === 'auth', 'battle API rejects an unsigned session');
check(!str_contains($denied['body'], 'host_token'), 'unsigned battle response has no host token');

$teacher = sys_get_temp_dir() . '/dse-teacher.cookie';
$student = sys_get_temp_dir() . '/dse-student.cookie';
@unlink($teacher);
@unlink($student);
$signed = http_call('GET', 'http://127.0.0.1:8765/auth.php?action=google&next=/', null, $teacher, true);
check(str_contains($signed['body'], 'fanwen-grid') && str_contains($signed['body'], 'teacher@school.test'), 'Google sign-in reaches the home page');
check(str_contains($signed['body'], '>登出<'), 'header has sign out');

$created = http_call('POST', 'http://127.0.0.1:8765/battle.php', ['action' => 'create'], $teacher);
$createdJson = json_decode($created['body'], true);
check(!empty($createdJson['ok']) && battle_code_ok((string) ($createdJson['code'] ?? '')), 'host creates a room after sign-in');
$code = (string) ($createdJson['code'] ?? '');
$hostToken = (string) ($createdJson['host_token'] ?? '');

http_call('GET', 'http://127.0.0.1:8765/auth.php?action=google&next=/battle.php', null, $student, true);
$joined = http_call('POST', 'http://127.0.0.1:8765/battle.php', [
    'action' => 'join',
    'code' => $code,
    'nickname' => '',
], $student);
$joinedJson = json_decode($joined['body'], true);
check(($joinedJson['nickname'] ?? '') === '陳小明', 'empty nickname uses the Google name');

$started = http_call('POST', 'http://127.0.0.1:8765/battle.php', [
    'action' => 'start',
    'host_token' => $hostToken,
    'codes' => ['yueyang'],
], $teacher);
$startedJson = json_decode($started['body'], true);
$startedQuestion = is_array($startedJson['question'] ?? null) ? $startedJson['question'] : [];
check(($startedJson['status'] ?? '') === 'question' && array_key_exists('correct_index', $startedQuestion) && $startedQuestion['correct_index'] === null, 'question is shared and the key is hidden');
check(!str_contains($started['body'], $hostToken), 'start response does not echo the host token');

$playerToken = (string) ($joinedJson['player_token'] ?? '');
$answered = http_call('POST', 'http://127.0.0.1:8765/battle.php', [
    'action' => 'answer',
    'player_token' => $playerToken,
    'choice' => 0,
], $student);
$answeredJson = json_decode($answered['body'], true);
check(!empty($answeredJson['accepted']) && !str_contains($answered['body'], 'correct_index'), 'answer response does not say if it was right');

$revealed = http_call('POST', 'http://127.0.0.1:8765/battle.php', [
    'action' => 'reveal',
    'host_token' => $hostToken,
], $teacher);
$revealedJson = json_decode($revealed['body'], true);
$correct = $revealedJson['question']['correct_index'] ?? null;
$score = null;
foreach ($revealedJson['players'] ?? [] as $person) {
    if (($person['nickname'] ?? '') === '陳小明') {
        $score = $person['score'];
    }
}
check(is_int($correct) && is_int($score), 'reveal shows the key and the score');
if (is_int($correct) && is_int($score)) {
    check($correct === 0 ? $score >= 600 && $score <= 1000 : $score === 0, 'score matches the PHP check');
}

$ch = curl_init('http://127.0.0.1:8765/auth.php');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => 'action=signout',
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_COOKIEJAR => $teacher,
    CURLOPT_COOKIEFILE => $teacher,
    CURLOPT_FOLLOWLOCATION => true,
]);
$afterOut = (string) curl_exec($ch);
curl_close($ch);
check(str_contains($afterOut, '使用 Google 帳戶登入') && !str_contains($afterOut, 'fanwen-grid'), 'sign out returns to the Google screen');

if ($failed > 0) {
    fwrite(STDERR, "$failed checks failed\n");
    fwrite(STDERR, file_get_contents($siteLog));
    fwrite(STDERR, file_get_contents($standinLog));
    exit(1);
}
echo "all checks passed\n";
