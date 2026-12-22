<?php
declare(strict_types=1);

// php scripts/battle_test.php
// Checks scoring, the local battle stand-in, and that pages open with no account.
// The stand-in is not a real Supabase.

require_once dirname(__DIR__) . '/api/_lib/battle.php';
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
$battleSql = (string) file_get_contents(dirname(__DIR__) . '/supabase/migrations/20261209100000_battle.sql');
$authSql = (string) file_get_contents(dirname(__DIR__) . '/supabase/migrations/20261209120000_require_signin.sql');
$publicSql = (string) file_get_contents(dirname(__DIR__) . '/supabase/migrations/20261210190000_restore_public_access.sql');
check(str_contains($battleSql, '600 + ((400 * (20000 - p_elapsed_ms)) / 20000)'), 'SQL score formula matches PHP');
check(str_contains($battleSql, 'enable row level security'), 'RLS is enabled on the battle tables');
check(!str_contains($battleSql, 'force row level security'), 'RLS is not forced, so the security-definer functions can still read');
check(str_contains($battleSql, 'case when q.closed_at is not null then q.correct_index else null end'), 'public state hides the key until close');
check(!preg_match('/grant select on public\.questions/i', $battleSql), 'anon is not granted the questions table');
check(str_contains($authSql, 'revoke select on public.fanwen, public.vocab, public.practice_questions from anon'), 'old sign-in migration is kept');
check(str_contains($authSql, 'revoke execute on function public.battle_state(text, text) from anon'), 'old sign-in migration still revokes anon battle');
check(substr_count($authSql, 'for select to authenticated using (true)') === 4, 'old sign-in policies stay in that file');
check(str_contains($publicSql, 'grant select on public.fanwen, public.vocab, public.practice_questions to anon'), 'anon can read content again');
check(str_contains($publicSql, 'grant insert (kind, fanwen_code, category, score, total, nickname) on public.quiz_attempts to anon'), 'anon can insert quiz attempts');
check(str_contains($publicSql, 'grant execute on function public.battle_state(text, text) to anon, authenticated'), 'anon can call battle state');
check(substr_count($publicSql, 'for select to anon, authenticated using (true)') === 4, 'public read policies');
check(substr_count($publicSql, 'drop policy if exists') >= 10, 'restore migration drops policies before recreating them');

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

$openHome = http_call('GET', 'http://127.0.0.1:8767/', null, sys_get_temp_dir() . '/dse-empty.cookie');
check(str_contains($openHome['body'], 'fanwen-grid') && str_contains($openHome['body'], '岳陽樓記'), 'missing Supabase still opens the booklet');
check(str_contains($openHome['body'], '示範模式'), 'missing Supabase says it is using the built-in bank');
check(!str_contains($openHome['body'], 'Google') && !str_contains($openHome['body'], '請先登入'), 'missing Supabase has no sign-in screen');

$guest = sys_get_temp_dir() . '/dse-guest.cookie';
@unlink($guest);
$markers = [
    '/' => 'fanwen-grid',
    '/fanwen.php' => '十二篇範文',
    '/flashcards.php' => '字詞卡',
    '/quiz.php' => '字詞測驗',
    '/practice.php' => '範文練習',
    '/writing.php' => '歷屆卷二寫作題目',
    '/battle.php' => '即時對戰',
];
foreach ($markers as $path => $marker) {
    $page = http_call('GET', 'http://127.0.0.1:8765' . $path, null, $guest);
    check($page['status'] === 200 && str_contains($page['body'], $marker), "$path opens without an account");
    check(!str_contains($page['body'], 'Google') && !str_contains($page['body'], '請先登入') && !str_contains($page['body'], '>登出<'), "$path has no sign-in");
}
$battlePage = http_call('GET', 'http://127.0.0.1:8765/battle.php', null, $guest);
$battleJs = (string) file_get_contents(dirname(__DIR__) . '/assets/battle.js');
check(str_contains($battlePage['body'], '/assets/battle.js') && !str_contains($battlePage['body'], 'data-nickname'), 'battle page has no preset nickname');
check(str_contains($battleJs, '我是學生') && str_contains($battleJs, 'name="nickname"') && str_contains($battleJs, 'required'), 'battle join asks for a typed nickname');
check(!str_contains($battleJs, 'data-nickname') && !str_contains($battleJs, 'auth'), 'battle script does not use a saved Google name');
check(str_contains($battleJs, 'host_play') && str_contains($battleJs, '一同作答') && str_contains($battleJs, 'startCreate'), 'host can choose to join as a participant');
$gone = http_call('GET', 'http://127.0.0.1:8765/auth/callback', null, $guest);
check($gone['status'] === 404 && !str_contains($gone['body'], 'Google'), 'auth callback is gone');

$teacher = sys_get_temp_dir() . '/dse-teacher.cookie';
$student = sys_get_temp_dir() . '/dse-student.cookie';
@unlink($teacher);
@unlink($student);

$created = http_call('POST', 'http://127.0.0.1:8765/battle.php', ['action' => 'create'], $teacher);
$createdJson = json_decode($created['body'], true);
check(!empty($createdJson['ok']) && battle_code_ok((string) ($createdJson['code'] ?? '')), 'host creates a room with no account');
$code = (string) ($createdJson['code'] ?? '');
$hostToken = (string) ($createdJson['host_token'] ?? '');

$emptyJoin = http_call('POST', 'http://127.0.0.1:8765/battle.php', [
    'action' => 'join',
    'code' => $code,
    'nickname' => '',
], $student);
$emptyJson = json_decode($emptyJoin['body'], true);
check(($emptyJson['error'] ?? '') === 'bad_nickname', 'empty nickname is rejected');

$joined = http_call('POST', 'http://127.0.0.1:8765/battle.php', [
    'action' => 'join',
    'code' => $code,
    'nickname' => '陳小明',
], $student);
$joinedJson = json_decode($joined['body'], true);
check(($joinedJson['nickname'] ?? '') === '陳小明', 'join uses the typed nickname');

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

// A host can also play: create a room, then join it with their own nickname and
// keep both tokens. This is exactly the create-then-join the client runs.
$hostPlay = sys_get_temp_dir() . '/dse-hostplay.cookie';
@unlink($hostPlay);
$hpCreated = json_decode(http_call('POST', 'http://127.0.0.1:8765/battle.php', ['action' => 'create'], $hostPlay)['body'], true);
$hpCode = (string) ($hpCreated['code'] ?? '');
$hpHost = (string) ($hpCreated['host_token'] ?? '');
check(!empty($hpCreated['ok']) && battle_code_ok($hpCode) && $hpHost !== '', 'host-participant: room created');

$hpJoined = json_decode(http_call('POST', 'http://127.0.0.1:8765/battle.php', [
    'action' => 'join', 'code' => $hpCode, 'nickname' => '主持',
], $hostPlay)['body'], true);
$hpPlayer = (string) ($hpJoined['player_token'] ?? '');
check(($hpJoined['nickname'] ?? '') === '主持' && $hpPlayer !== '', 'host-participant: host joins as a player');

$hpStarted = json_decode(http_call('POST', 'http://127.0.0.1:8765/battle.php', [
    'action' => 'start', 'host_token' => $hpHost, 'codes' => ['yueyang'],
], $hostPlay)['body'], true);
check(($hpStarted['status'] ?? '') === 'question', 'host-participant: the host can start the game');

$hpAnswered = json_decode(http_call('POST', 'http://127.0.0.1:8765/battle.php', [
    'action' => 'answer', 'player_token' => $hpPlayer, 'choice' => 0,
], $hostPlay)['body'], true);
check(!empty($hpAnswered['accepted']), 'host-participant: the host can submit an answer');

$hpRevealed = json_decode(http_call('POST', 'http://127.0.0.1:8765/battle.php', [
    'action' => 'reveal', 'host_token' => $hpHost, 'player_token' => $hpPlayer,
], $hostPlay)['body'], true);
$hpScored = false;
foreach ($hpRevealed['players'] ?? [] as $person) {
    if (($person['nickname'] ?? '') === '主持' && is_int($person['score'] ?? null)) {
        $hpScored = true;
    }
}
check($hpScored, 'host-participant: the host is on the board with a score');
check(($hpRevealed['question']['your_choice'] ?? null) === 0, 'host-participant: reveal reflects the host own answer at once');

if ($failed > 0) {
    fwrite(STDERR, "$failed checks failed\n");
    fwrite(STDERR, file_get_contents($siteLog));
    fwrite(STDERR, file_get_contents($standinLog));
    exit(1);
}
echo "all checks passed\n";
