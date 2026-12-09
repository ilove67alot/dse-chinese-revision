<?php
declare(strict_types=1);

// Question building, scoring, and the public view of a room.
// The same point formula is enforced again in supabase/migrations/20261209100000_battle.sql.

const BATTLE_TIMER_MS = 20000;
const BATTLE_BASE_POINTS = 600;
const BATTLE_SPEED_POINTS = 400;
const BATTLE_QUESTION_COUNT = 10;
const BATTLE_CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
const BATTLE_HOST_TIMEOUT_SEC = 45;
const BATTLE_QTYPES = ['word_to_meaning', 'def_to_word', 'sentence_to_word'];

function battle_make_token(): string
{
    return bin2hex(random_bytes(32));
}

function battle_make_code(int $length = 5): string
{
    $length = max(4, min(6, $length));
    $alphabet = BATTLE_CODE_ALPHABET;
    $max = strlen($alphabet) - 1;
    $code = '';
    for ($i = 0; $i < $length; $i++) {
        $code .= $alphabet[random_int(0, $max)];
    }
    return $code;
}

function battle_normalize_code(string $code): string
{
    $code = mb_convert_kana($code, 'as', 'UTF-8');
    $code = strtoupper(preg_replace('/\s+/u', '', $code) ?? '');
    return $code;
}

function battle_code_ok(string $code): bool
{
    return (bool) preg_match('/^[' . BATTLE_CODE_ALPHABET . ']{4,6}$/', $code);
}

/** Empty string when the nickname cannot be used. */
function battle_normalize_nickname(string $nickname): string
{
    $nickname = trim(preg_replace('/[[:cntrl:]]/u', '', $nickname) ?? '');
    $nickname = str_replace(['<', '>'], '', $nickname);
    if ($nickname === '' || mb_strlen($nickname) > 16) {
        return '';
    }
    return $nickname;
}

function battle_points(bool $correct, int $elapsedMs): int
{
    if (!$correct || $elapsedMs < 0 || $elapsedMs >= BATTLE_TIMER_MS) {
        return 0;
    }
    return BATTLE_BASE_POINTS + intdiv(BATTLE_SPEED_POINTS * (BATTLE_TIMER_MS - $elapsedMs), BATTLE_TIMER_MS);
}

function battle_elapsed_ms(string $openedAt, string $submittedAt): int
{
    try {
        $open = new DateTimeImmutable($openedAt);
        $done = new DateTimeImmutable($submittedAt);
    } catch (Exception) {
        return -1;
    }
    $seconds = (float) $done->format('U.u') - (float) $open->format('U.u');
    if ($seconds < 0) {
        return -1;
    }
    return (int) floor($seconds * 1000 + 1e-6);
}

/** @param array<int, array<string, mixed>> $answers */
function battle_awards(int $correctIndex, string $openedAt, array $answers): array
{
    $awards = [];
    foreach ($answers as $answer) {
        $elapsed = battle_elapsed_ms($openedAt, (string) ($answer['submitted_at'] ?? ''));
        $awards[] = [
            'player_id' => (string) ($answer['player_id'] ?? ''),
            'points' => battle_points((int) ($answer['choice_index'] ?? -1) === $correctIndex, $elapsed),
        ];
    }
    return $awards;
}

function battle_error_text(string $code): string
{
    return match ($code) {
        'not_found' => '找不到這個房間代碼。',
        'bad_code' => '房間代碼須為 4 至 6 位，只含大階字母及數字，不含 0、1、I、L、O。',
        'bad_nickname' => '請輸入 1 至 16 字的名字。',
        'nickname_taken' => '這個名字已有人使用，請換一個。',
        'not_lobby' => '對戰已經開始，不能再加入。',
        'ended' => '這場對戰已結束。',
        'no_fanwen' => '請先選擇至少一篇範文。',
        'no_questions' => '所選範文的字詞不足，未能出題。',
        'closed', 'time' => '作答時間已過。',
        'duplicate' => '你已經答過這一題。',
        'bad_choice' => '請選擇一個答案。',
        'forbidden' => '未能核對身份，請重新加入或建立房間。',
        'not_question' => '現在不是作答時間。',
        'not_reveal' => '請先揭曉這一題的答案。',
        'score_mismatch' => '評分未能核對，請再試一次。',
        'bad_questions', 'conflict' => '未能開始這一場，請再試一次。',
        'unavailable' => '即時對戰需要已連接的 Supabase 資料庫，目前尚未設定。其他溫習頁面仍可照常使用。',
        'server' => '暫時未能連接對戰服務，請稍後再試。',
        default => '未能完成這個操作，請再試一次。',
    };
}

/**
 * @param list<array<string, mixed>> $vocab
 * @param list<string> $fanwenCodes
 * @return list<array{sort_order:int,qtype:string,prompt:string,options:list<string>,correct_index:int}>
 */
function battle_make_questions(array $vocab, array $fanwenCodes, int $count = BATTLE_QUESTION_COUNT, ?int $seed = null): array
{
    $rng = battle_rng($seed);
    $wanted = array_fill_keys($fanwenCodes, true);
    $pool = [];
    foreach ($vocab as $entry) {
        $word = trim((string) ($entry['word'] ?? ''));
        $definition = trim((string) ($entry['definition'] ?? ''));
        $code = (string) ($entry['fanwen_code'] ?? '');
        if ($word === '' || $definition === '' || !isset($wanted[$code])) {
            continue;
        }
        $entry['word'] = $word;
        $entry['definition'] = $definition;
        $entry['sentence'] = trim((string) ($entry['sentence'] ?? ''));
        $pool[] = $entry;
    }
    if (count($pool) < 4) {
        return [];
    }
    $pool = battle_shuffle($pool, $rng);
    $questions = [];
    foreach ($pool as $i => $entry) {
        if (count($questions) >= $count) {
            break;
        }
        $first = $i % 3;
        $types = [BATTLE_QTYPES[$first], BATTLE_QTYPES[($first + 1) % 3], BATTLE_QTYPES[($first + 2) % 3]];
        foreach ($types as $type) {
            $made = battle_one_question($entry, $pool, $type, $rng);
            if ($made !== null) {
                $questions[] = $made;
                break;
            }
        }
    }
    foreach ($questions as $n => &$question) {
        $question['sort_order'] = $n + 1;
    }
    unset($question);
    return $questions;
}

/**
 * @param array<string, mixed> $entry
 * @param list<array<string, mixed>> $pool
 * @param callable(int):int $rng
 * @return array{sort_order:int,qtype:string,prompt:string,options:list<string>,correct_index:int}|null
 */
function battle_one_question(array $entry, array $pool, string $type, callable $rng): ?array
{
    $word = (string) $entry['word'];
    $definition = (string) $entry['definition'];
    if ($type === 'def_to_word') {
        if (mb_strpos($definition, $word) !== false) {
            return null;
        }
        $wrongs = battle_distractors($entry, $pool, 'word', $rng);
        if (count($wrongs) < 3) {
            return null;
        }
        $correct = $word;
        $prompt = '下列哪一個詞解作「' . $definition . '」？';
    } elseif ($type === 'sentence_to_word') {
        $sentence = (string) ($entry['sentence'] ?? '');
        if ($sentence === '' || mb_strpos($sentence, $word) === false) {
            return null;
        }
        $blank = str_repeat('□', mb_strlen($word));
        $parts = explode($word, $sentence);
        $blanked = implode($blank, $parts);
        if ($blanked === $sentence || mb_strpos($blanked, $word) !== false) {
            return null;
        }
        $wrongs = battle_distractors($entry, $pool, 'word', $rng, $blanked);
        if (count($wrongs) < 3) {
            return null;
        }
        $correct = $word;
        $prompt = '「' . $blanked . '」空格應填：';
    } else {
        $wrongs = battle_distractors($entry, $pool, 'definition', $rng);
        if (count($wrongs) < 3) {
            return null;
        }
        $correct = $definition;
        $sentence = (string) ($entry['sentence'] ?? '');
        $prompt = $sentence !== ''
            ? '「' . $sentence . '」一句中，「' . $word . '」的意思是：'
            : '「' . $word . '」的意思是：';
    }

    if (mb_strlen($prompt) > 800 || mb_strlen($correct) > 200) {
        return null;
    }
    $options = battle_shuffle(array_merge([$correct], array_slice($wrongs, 0, 3)), $rng);
    $index = array_search($correct, $options, true);
    if ($index === false || count(array_unique($options)) !== 4) {
        return null;
    }
    return [
        'sort_order' => 0,
        'qtype' => $type,
        'prompt' => $prompt,
        'options' => array_values($options),
        'correct_index' => (int) $index,
    ];
}

/**
 * @param array<string, mixed> $entry
 * @param list<array<string, mixed>> $pool
 * @param callable(int):int $rng
 * @return list<string>
 */
function battle_distractors(array $entry, array $pool, string $field, callable $rng, string $hiddenIn = ''): array
{
    $correct = (string) $entry[$field];
    $same = [];
    $other = [];
    foreach ($pool as $item) {
        if (($item['id'] ?? null) === ($entry['id'] ?? null)) {
            continue;
        }
        $value = trim((string) ($item[$field] ?? ''));
        if ($value === '' || $value === $correct) {
            continue;
        }
        if ($hiddenIn !== '' && mb_strpos($hiddenIn, $value) !== false) {
            continue;
        }
        if ($field === 'definition') {
            if (mb_strpos($value, $correct) !== false || mb_strpos($correct, $value) !== false) {
                continue;
            }
        }
        if (($item['fanwen_code'] ?? '') === ($entry['fanwen_code'] ?? '')) {
            $same[$value] = true;
        } else {
            $other[$value] = true;
        }
    }
    $picked = battle_draw(array_keys($same), 3, $rng);
    if (count($picked) < 3) {
        $picked = array_merge($picked, battle_draw(array_keys($other), 3 - count($picked), $rng));
    }
    return array_slice($picked, 0, 3);
}

/** @param callable(int):int $rng */
function battle_shuffle(array $items, callable $rng): array
{
    $items = array_values($items);
    for ($i = count($items) - 1; $i > 0; $i--) {
        $j = $rng($i + 1);
        [$items[$i], $items[$j]] = [$items[$j], $items[$i]];
    }
    return $items;
}

/**
 * @param list<string> $items
 * @param callable(int):int $rng
 * @return list<string>
 */
function battle_draw(array $items, int $count, callable $rng): array
{
    if ($count <= 0 || !$items) {
        return [];
    }
    return array_slice(battle_shuffle($items, $rng), 0, $count);
}

/** @return callable(int):int */
function battle_rng(?int $seed): callable
{
    if ($seed === null) {
        return fn(int $max) => $max <= 1 ? 0 : random_int(0, $max - 1);
    }
    $state = $seed & 0x7fffffff;
    if ($state === 0) {
        $state = 1;
    }
    return function (int $max) use (&$state): int {
        if ($max <= 1) {
            return 0;
        }
        $state = ($state * 1103515245 + 12345) & 0x7fffffff;
        return $state % $max;
    };
}

/**
 * Shapes a battle_state payload for the browser. Drops the answer key while
 * the question is still open, even if a store returned it by mistake.
 *
 * @param array<string, mixed> $state
 * @param array<string, string> $titles
 * @return array<string, mixed>
 */
function battle_present(array $state, array $titles): array
{
    if (empty($state['ok'])) {
        $error = (string) ($state['error'] ?? 'server');
        return ['ok' => false, 'error' => $error, 'message' => battle_error_text($error)];
    }
    $room = is_array($state['room'] ?? null) ? $state['room'] : [];
    unset($room['host_token']);
    $codes = $room['fanwen_codes'] ?? [];
    if (is_string($codes)) {
        $decoded = json_decode($codes, true);
        $codes = is_array($decoded) ? $decoded : [];
    }
    $fanwen = [];
    foreach ($codes as $code) {
        $code = (string) $code;
        $fanwen[] = ['code' => $code, 'title' => $titles[$code] ?? $code];
    }

    $players = [];
    foreach ($state['players'] ?? [] as $player) {
        if (!is_array($player)) {
            continue;
        }
        $players[] = [
            'id' => (string) ($player['id'] ?? ''),
            'nickname' => (string) ($player['nickname'] ?? ''),
            'score' => (int) ($player['score'] ?? 0),
            'joined_at' => (string) ($player['joined_at'] ?? ''),
        ];
    }

    $questions = array_values(array_filter($state['questions'] ?? [], 'is_array'));
    $current = $questions[0] ?? null;
    $closed = is_array($current) && !empty($current['closed_at']);
    $questionId = is_array($current) ? (string) ($current['id'] ?? '') : '';

    $answeredIds = [];
    $gains = [];
    foreach ($state['answers'] ?? [] as $answer) {
        if (!is_array($answer) || (string) ($answer['question_id'] ?? '') !== $questionId) {
            continue;
        }
        $pid = (string) ($answer['player_id'] ?? '');
        $answeredIds[$pid] = true;
        if ($closed) {
            $gains[$pid] = (int) ($answer['points'] ?? 0);
        }
    }

    $you = is_array($state['you'] ?? null) ? $state['you'] : null;
    $youId = $you ? (string) ($you['id'] ?? '') : '';
    foreach ($players as &$player) {
        $player['gain'] = $closed ? ($gains[$player['id']] ?? 0) : null;
        $player['is_you'] = $youId !== '' && $player['id'] === $youId;
    }
    unset($player);
    usort($players, fn($a, $b) => [$b['score'], $a['joined_at'], $a['id']] <=> [$a['score'], $b['joined_at'], $b['id']]);

    $question = null;
    if (is_array($current) && !empty($current['opened_at'])) {
        $opened = new DateTimeImmutable((string) $current['opened_at']);
        $question = [
            'index' => (int) ($current['sort_order'] ?? $room['current_index'] ?? 0),
            'total' => (int) ($room['question_count'] ?? 0),
            'qtype' => (string) ($current['qtype'] ?? ''),
            'prompt' => (string) ($current['prompt'] ?? ''),
            'options' => array_values(array_map('strval', $current['options'] ?? [])),
            'opened_at' => $opened->format('Y-m-d\TH:i:s.uP'),
            'closes_at' => $opened->modify('+' . (int) (BATTLE_TIMER_MS / 1000) . ' seconds')->format('Y-m-d\TH:i:s.uP'),
            'correct_index' => $closed ? (int) $current['correct_index'] : null,
            'answered_count' => count($answeredIds),
            'your_choice' => $you && array_key_exists('choice_index', $you) && $you['choice_index'] !== null
                ? (int) $you['choice_index'] : null,
            'your_points' => $closed && $youId !== '' ? ($gains[$youId] ?? null) : null,
        ];
    }

    return [
        'ok' => true,
        'server_now' => (string) ($state['server_now'] ?? (new DateTimeImmutable('now'))->format('Y-m-d\TH:i:s.uP')),
        'code' => (string) ($room['code'] ?? ''),
        'status' => (string) ($room['status'] ?? ''),
        'fanwen_codes' => array_column($fanwen, 'code'),
        'fanwen' => $fanwen,
        'players' => $players,
        'question' => $question,
    ];
}
