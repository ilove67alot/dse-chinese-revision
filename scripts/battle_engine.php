<?php
declare(strict_types=1);

// Local stand-in for the battle_* SQL functions. The rules match
// supabase/migrations/20261209100000_battle.sql: tokens stay hidden, the
// answer key is omitted until the question is closed, and a score that does
// not match api/_lib/battle.php is rejected.
// This is for tests when Supabase itself is not reachable. It is not used by the site.

require_once dirname(__DIR__) . '/api/_lib/battle.php';

final class BattleEngine
{
    private ?DateTimeImmutable $frozen = null;

    private function __construct(private PDO $db)
    {
    }

    public static function open(string $path): self
    {
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('pragma foreign_keys = on');
        $pdo->exec('pragma busy_timeout = 3000');
        $engine = new self($pdo);
        $engine->migrate();
        return $engine;
    }

    public function freeze(?DateTimeImmutable $now): void
    {
        $this->frozen = $now;
    }

    /** @param array<string, mixed> $args */
    public function dispatch(string $name, array $args): array
    {
        return match ($name) {
            'battle_create_room' => $this->createRoom((string) ($args['p_code'] ?? ''), (string) ($args['p_host_token'] ?? '')),
            'battle_join' => $this->join((string) ($args['p_code'] ?? ''), (string) ($args['p_nickname'] ?? ''), (string) ($args['p_player_token'] ?? '')),
            'battle_ping' => $this->ping((string) ($args['p_host_token'] ?? '')),
            'battle_set_fanwen' => $this->setFanwen((string) ($args['p_host_token'] ?? ''), array_values($args['p_codes'] ?? [])),
            'battle_begin' => $this->begin((string) ($args['p_host_token'] ?? ''), array_values($args['p_questions'] ?? [])),
            'battle_submit' => $this->submit((string) ($args['p_player_token'] ?? ''), (int) ($args['p_choice'] ?? -1)),
            'battle_open_key' => $this->openKey((string) ($args['p_host_token'] ?? '')),
            'battle_reveal' => $this->reveal((string) ($args['p_host_token'] ?? ''), array_values($args['p_awards'] ?? [])),
            'battle_next' => $this->next((string) ($args['p_host_token'] ?? '')),
            'battle_close' => $this->close((string) ($args['p_host_token'] ?? '')),
            'battle_state' => $this->state((string) ($args['p_code'] ?? ''), (string) ($args['p_player_token'] ?? '')),
            default => ['ok' => false, 'error' => 'server'],
        };
    }

    /** @return array<string, mixed> */
    public function createRoom(string $code, string $hostToken): array
    {
        if (!battle_code_ok($code) || !preg_match('/^[0-9a-f]{64}$/', $hostToken)) {
            return ['ok' => false, 'error' => 'bad_code'];
        }
        try {
            $id = $this->uuid();
            $now = $this->iso();
            $this->db->prepare('insert into rooms (id, code, host_token, status, fanwen_codes, question_count, created_at, host_seen_at) values (?, ?, ?, ?, ?, 0, ?, ?)')
                ->execute([$id, $code, $hostToken, 'lobby', '[]', $now, $now]);
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), 'UNIQUE')) {
                return ['ok' => false, 'error' => 'conflict'];
            }
            throw $e;
        }
        return ['ok' => true, 'id' => $id, 'code' => $code];
    }

    /** @return array<string, mixed> */
    public function join(string $code, string $nickname, string $playerToken): array
    {
        $code = battle_normalize_code($code);
        $nickname = trim($nickname);
        if (!preg_match('/^[0-9a-f]{64}$/', $playerToken)) {
            return ['ok' => false, 'error' => 'forbidden'];
        }
        if ($nickname === '' || mb_strlen($nickname) > 16 || preg_match('/[[:cntrl:]]/u', $nickname)) {
            return ['ok' => false, 'error' => 'bad_nickname'];
        }
        $room = $this->roomByCode($code);
        if (!$room) {
            return ['ok' => false, 'error' => 'not_found'];
        }
        if (in_array($room['status'], ['ended', 'finished'], true)) {
            return ['ok' => false, 'error' => 'ended'];
        }
        if ($room['status'] !== 'lobby') {
            return ['ok' => false, 'error' => 'not_lobby'];
        }
        try {
            $id = $this->uuid();
            $this->db->prepare('insert into players (id, room_id, nickname, player_token, score, joined_at) values (?, ?, ?, ?, 0, ?)')
                ->execute([$id, $room['id'], $nickname, $playerToken, $this->iso()]);
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), 'UNIQUE')) {
                return ['ok' => false, 'error' => 'nickname_taken'];
            }
            throw $e;
        }
        return ['ok' => true, 'id' => $id, 'room_id' => $room['id'], 'code' => $room['code'], 'nickname' => $nickname];
    }

    /** @return array<string, mixed> */
    public function ping(string $hostToken): array
    {
        $room = $this->roomByHost($hostToken);
        if (!$room) {
            return ['ok' => false, 'error' => 'forbidden'];
        }
        if ($room['status'] !== 'ended') {
            $this->db->prepare('update rooms set host_seen_at = ? where id = ?')->execute([$this->iso(), $room['id']]);
        }
        return ['ok' => true, 'code' => $room['code'], 'status' => $room['status']];
    }

    /**
     * @param list<mixed> $codes
     * @return array<string, mixed>
     */
    public function setFanwen(string $hostToken, array $codes): array
    {
        $room = $this->roomByHost($hostToken);
        if (!$room) {
            return ['ok' => false, 'error' => 'forbidden'];
        }
        if ($room['status'] === 'ended') {
            return ['ok' => false, 'error' => 'ended'];
        }
        if ($room['status'] !== 'lobby') {
            return ['ok' => false, 'error' => 'not_lobby'];
        }
        $clean = [];
        foreach ($codes as $code) {
            $code = (string) $code;
            if (!preg_match('/^[a-z0-9]{2,32}$/', $code) || in_array($code, $clean, true)) {
                return ['ok' => false, 'error' => 'no_fanwen'];
            }
            $clean[] = $code;
        }
        if (count($clean) < 1 || count($clean) > 12) {
            return ['ok' => false, 'error' => 'no_fanwen'];
        }
        $this->db->prepare('update rooms set fanwen_codes = ?, host_seen_at = ? where id = ?')
            ->execute([json_encode($clean, JSON_UNESCAPED_UNICODE), $this->iso(), $room['id']]);
        return ['ok' => true, 'code' => $room['code'], 'fanwen_codes' => $clean];
    }

    /**
     * @param list<array<string, mixed>> $questions
     * @return array<string, mixed>
     */
    public function begin(string $hostToken, array $questions): array
    {
        $room = $this->roomByHost($hostToken);
        if (!$room) {
            return ['ok' => false, 'error' => 'forbidden'];
        }
        if ($room['status'] === 'ended') {
            return ['ok' => false, 'error' => 'ended'];
        }
        if ($room['status'] !== 'lobby') {
            return ['ok' => false, 'error' => 'not_lobby'];
        }
        $fanwen = json_decode((string) $room['fanwen_codes'], true);
        if (!is_array($fanwen) || count($fanwen) < 1) {
            return ['ok' => false, 'error' => 'no_fanwen'];
        }
        $n = count($questions);
        if ($n < 1 || $n > 12) {
            return ['ok' => false, 'error' => 'bad_questions'];
        }
        foreach ($questions as $i => $item) {
            if (!$this->questionOk($item, $i)) {
                return ['ok' => false, 'error' => 'bad_questions'];
            }
        }
        $this->db->beginTransaction();
        try {
            $now = $this->iso();
            $insert = $this->db->prepare('insert into questions (id, room_id, sort_order, qtype, prompt, options, correct_index, opened_at, closed_at) values (?, ?, ?, ?, ?, ?, ?, ?, null)');
            foreach ($questions as $i => $item) {
                $insert->execute([
                    $this->uuid(),
                    $room['id'],
                    $i + 1,
                    $item['qtype'],
                    $item['prompt'],
                    json_encode(array_values($item['options']), JSON_UNESCAPED_UNICODE),
                    (int) $item['correct_index'],
                    $i === 0 ? $now : null,
                ]);
            }
            $this->db->prepare('update rooms set status = ?, current_index = 1, question_count = ?, host_seen_at = ? where id = ?')
                ->execute(['question', $n, $now, $room['id']]);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return ['ok' => true, 'code' => $room['code'], 'question_count' => $n];
    }

    /** @return array<string, mixed> */
    public function submit(string $playerToken, int $choice): array
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $playerToken) || $choice < 0 || $choice > 3) {
            return ['ok' => false, 'error' => 'bad_choice'];
        }
        $player = $this->playerByToken($playerToken);
        if (!$player) {
            return ['ok' => false, 'error' => 'forbidden'];
        }
        $room = $this->roomById($player['room_id']);
        if (!$room) {
            return ['ok' => false, 'error' => 'forbidden'];
        }
        if ($room['status'] === 'ended') {
            return ['ok' => false, 'error' => 'ended'];
        }
        if ($room['status'] !== 'question') {
            return ['ok' => false, 'error' => 'not_question'];
        }
        $question = $this->currentQuestion($room);
        if (!$question || $question['opened_at'] === null) {
            return ['ok' => false, 'error' => 'not_question'];
        }
        if ($question['closed_at'] !== null) {
            return ['ok' => false, 'error' => 'closed'];
        }
        if ($this->elapsed($question['opened_at'], $this->iso()) >= BATTLE_TIMER_MS) {
            return ['ok' => false, 'error' => 'time'];
        }
        $existing = $this->db->prepare('select id from answers where question_id = ? and player_id = ?');
        $existing->execute([$question['id'], $player['id']]);
        if ($existing->fetch()) {
            return ['ok' => false, 'error' => 'duplicate'];
        }
        $this->db->prepare('insert into answers (id, question_id, player_id, choice_index, submitted_at, points) values (?, ?, ?, ?, ?, 0)')
            ->execute([$this->uuid(), $question['id'], $player['id'], $choice, $this->iso()]);
        return ['ok' => true, 'accepted' => true];
    }

    /** @return array<string, mixed> */
    public function openKey(string $hostToken): array
    {
        $room = $this->roomByHost($hostToken);
        if (!$room) {
            return ['ok' => false, 'error' => 'forbidden'];
        }
        if ($room['status'] !== 'question') {
            return ['ok' => false, 'error' => 'not_question'];
        }
        $question = $this->currentQuestion($room);
        if (!$question || $question['closed_at'] !== null) {
            return ['ok' => false, 'error' => 'not_question'];
        }
        $rows = $this->db->prepare('select player_id, choice_index, submitted_at from answers where question_id = ?');
        $rows->execute([$question['id']]);
        $answers = [];
        foreach ($rows as $row) {
            $answers[] = [
                'player_id' => $row['player_id'],
                'choice_index' => (int) $row['choice_index'],
                'submitted_at' => $row['submitted_at'],
            ];
        }
        return [
            'ok' => true,
            'code' => $room['code'],
            'opened_at' => $question['opened_at'],
            'correct_index' => (int) $question['correct_index'],
            'answers' => $answers,
        ];
    }

    /**
     * @param list<array<string, mixed>> $awards
     * @return array<string, mixed>
     */
    public function reveal(string $hostToken, array $awards): array
    {
        $room = $this->roomByHost($hostToken);
        if (!$room) {
            return ['ok' => false, 'error' => 'forbidden'];
        }
        if ($room['status'] === 'reveal') {
            return ['ok' => true, 'code' => $room['code'], 'status' => 'reveal'];
        }
        if ($room['status'] === 'ended') {
            return ['ok' => false, 'error' => 'ended'];
        }
        if ($room['status'] !== 'question') {
            return ['ok' => false, 'error' => 'not_question'];
        }
        $question = $this->currentQuestion($room);
        if (!$question || $question['closed_at'] !== null) {
            return ['ok' => false, 'error' => 'not_question'];
        }
        $rows = $this->db->prepare('select * from answers where question_id = ?');
        $rows->execute([$question['id']]);
        $answers = $rows->fetchAll();
        if (count($awards) !== count($answers)) {
            return ['ok' => false, 'error' => 'score_mismatch'];
        }
        $byPlayer = [];
        foreach ($awards as $award) {
            $pid = (string) ($award['player_id'] ?? '');
            if ($pid === '' || isset($byPlayer[$pid]) || !is_numeric($award['points'] ?? null)) {
                return ['ok' => false, 'error' => 'score_mismatch'];
            }
            $byPlayer[$pid] = (int) $award['points'];
        }
        $apply = [];
        foreach ($answers as $answer) {
            if (!array_key_exists($answer['player_id'], $byPlayer)) {
                return ['ok' => false, 'error' => 'score_mismatch'];
            }
            $sent = $byPlayer[$answer['player_id']];
            $elapsed = $this->elapsed($question['opened_at'], $answer['submitted_at']);
            $expected = battle_points((int) $answer['choice_index'] === (int) $question['correct_index'], $elapsed);
            if (($expected === 0) !== ($sent === 0) || abs($expected - $sent) > 1) {
                return ['ok' => false, 'error' => 'score_mismatch'];
            }
            $apply[] = ['id' => $answer['id'], 'player_id' => $answer['player_id'], 'points' => $expected];
        }
        $this->db->beginTransaction();
        try {
            $setAnswer = $this->db->prepare('update answers set points = ? where id = ?');
            $setPlayer = $this->db->prepare('update players set score = score + ? where id = ?');
            foreach ($apply as $item) {
                $setAnswer->execute([$item['points'], $item['id']]);
                $setPlayer->execute([$item['points'], $item['player_id']]);
            }
            $now = $this->iso();
            $this->db->prepare('update questions set closed_at = ? where id = ?')->execute([$now, $question['id']]);
            $this->db->prepare('update rooms set status = ?, host_seen_at = ? where id = ?')->execute(['reveal', $now, $room['id']]);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return ['ok' => true, 'code' => $room['code'], 'status' => 'reveal'];
    }

    /** @return array<string, mixed> */
    public function next(string $hostToken): array
    {
        $room = $this->roomByHost($hostToken);
        if (!$room) {
            return ['ok' => false, 'error' => 'forbidden'];
        }
        if ($room['status'] === 'ended') {
            return ['ok' => false, 'error' => 'ended'];
        }
        if ($room['status'] !== 'reveal') {
            return ['ok' => false, 'error' => 'not_reveal'];
        }
        if ((int) $room['current_index'] < (int) $room['question_count']) {
            $now = $this->iso();
            $updated = $this->db->prepare('update questions set opened_at = ? where room_id = ? and sort_order = ? and opened_at is null');
            $updated->execute([$now, $room['id'], (int) $room['current_index'] + 1]);
            if ($updated->rowCount() !== 1) {
                return ['ok' => false, 'error' => 'not_reveal'];
            }
            $this->db->prepare('update rooms set current_index = current_index + 1, status = ?, host_seen_at = ? where id = ?')
                ->execute(['question', $now, $room['id']]);
            return ['ok' => true, 'code' => $room['code'], 'status' => 'question'];
        }
        $this->db->prepare('update rooms set status = ?, host_seen_at = ? where id = ?')
            ->execute(['finished', $this->iso(), $room['id']]);
        return ['ok' => true, 'code' => $room['code'], 'status' => 'finished'];
    }

    /** @return array<string, mixed> */
    public function close(string $hostToken): array
    {
        $room = $this->roomByHost($hostToken);
        if (!$room) {
            return ['ok' => false, 'error' => 'forbidden'];
        }
        $this->db->prepare('update rooms set status = ?, host_seen_at = ? where id = ?')
            ->execute(['ended', $this->iso(), $room['id']]);
        return ['ok' => true, 'code' => $room['code'], 'status' => 'ended'];
    }

    /** @return array<string, mixed> */
    public function state(string $code, string $playerToken): array
    {
        $code = battle_normalize_code($code);
        $room = $this->roomByCode($code);
        if (!$room) {
            return ['ok' => false, 'error' => 'not_found'];
        }
        $seen = new DateTimeImmutable($room['host_seen_at']);
        $created = new DateTimeImmutable($room['created_at']);
        $now = $this->now();
        if ($room['status'] !== 'ended' && (
            $seen < $now->modify('-' . BATTLE_HOST_TIMEOUT_SEC . ' seconds')
            || $created < $now->modify('-6 hours')
        )) {
            $this->db->prepare('update rooms set status = ? where id = ? and status <> ?')->execute(['ended', $room['id'], 'ended']);
            $room['status'] = 'ended';
        }

        $players = [];
        $playerRows = $this->db->prepare('select id, nickname, score, joined_at from players where room_id = ? order by joined_at');
        $playerRows->execute([$room['id']]);
        foreach ($playerRows as $row) {
            $players[] = [
                'id' => $row['id'],
                'nickname' => $row['nickname'],
                'score' => (int) $row['score'],
                'joined_at' => $row['joined_at'],
            ];
        }

        $questions = [];
        $answers = [];
        $question = $this->currentQuestion($room);
        if ($question && $question['opened_at'] !== null) {
            $closed = $question['closed_at'] !== null;
            $questions[] = [
                'id' => $question['id'],
                'sort_order' => (int) $question['sort_order'],
                'qtype' => $question['qtype'],
                'prompt' => $question['prompt'],
                'options' => json_decode((string) $question['options'], true),
                'correct_index' => $closed ? (int) $question['correct_index'] : null,
                'opened_at' => $question['opened_at'],
                'closed_at' => $question['closed_at'],
            ];
            $answerRows = $this->db->prepare('select question_id, player_id, choice_index, points from answers where question_id = ?');
            $answerRows->execute([$question['id']]);
            foreach ($answerRows as $row) {
                if ($closed) {
                    $answers[] = [
                        'question_id' => $row['question_id'],
                        'player_id' => $row['player_id'],
                        'choice_index' => (int) $row['choice_index'],
                        'points' => (int) $row['points'],
                    ];
                } else {
                    $answers[] = [
                        'question_id' => $row['question_id'],
                        'player_id' => $row['player_id'],
                    ];
                }
            }
        }

        $you = null;
        if (preg_match('/^[0-9a-f]{64}$/', $playerToken)) {
            $player = $this->db->prepare('select id, nickname from players where room_id = ? and player_token = ?');
            $player->execute([$room['id'], $playerToken]);
            $found = $player->fetch();
            if ($found) {
                $choice = null;
                if ($question) {
                    $own = $this->db->prepare('select choice_index from answers where question_id = ? and player_id = ?');
                    $own->execute([$question['id'], $found['id']]);
                    $ownRow = $own->fetch();
                    if ($ownRow) {
                        $choice = (int) $ownRow['choice_index'];
                    }
                }
                $you = ['id' => $found['id'], 'nickname' => $found['nickname'], 'choice_index' => $choice];
            }
        }

        return [
            'ok' => true,
            'server_now' => $this->iso(),
            'room' => [
                'id' => $room['id'],
                'code' => $room['code'],
                'status' => $room['status'],
                'fanwen_codes' => json_decode((string) $room['fanwen_codes'], true) ?: [],
                'current_index' => $room['current_index'] === null ? null : (int) $room['current_index'],
                'question_count' => (int) $room['question_count'],
                'host_seen_at' => $room['host_seen_at'],
            ],
            'players' => $players,
            'questions' => $questions,
            'answers' => $answers,
            'you' => $you,
        ];
    }

    private function migrate(): void
    {
        $this->db->exec(<<<'SQL'
            create table if not exists rooms (
              id text primary key,
              code text not null unique,
              host_token text not null unique,
              status text not null,
              fanwen_codes text not null,
              current_index integer,
              question_count integer not null,
              created_at text not null,
              host_seen_at text not null
            );
            create table if not exists players (
              id text primary key,
              room_id text not null,
              nickname text not null,
              player_token text not null unique,
              score integer not null,
              joined_at text not null,
              unique (room_id, nickname)
            );
            create table if not exists questions (
              id text primary key,
              room_id text not null,
              sort_order integer not null,
              qtype text not null,
              prompt text not null,
              options text not null,
              correct_index integer not null,
              opened_at text,
              closed_at text,
              unique (room_id, sort_order)
            );
            create table if not exists answers (
              id text primary key,
              question_id text not null,
              player_id text not null,
              choice_index integer not null,
              submitted_at text not null,
              points integer not null,
              unique (question_id, player_id)
            );
        SQL);
    }

    /** @param array<string, mixed> $item */
    private function questionOk(array $item, int $index): bool
    {
        $options = $item['options'] ?? null;
        if (!is_array($options) || count($options) !== 4) {
            return false;
        }
        $order = $item['sort_order'] ?? null;
        $correct = $item['correct_index'] ?? null;
        $prompt = (string) ($item['prompt'] ?? '');
        $type = (string) ($item['qtype'] ?? '');
        if ($order !== $index + 1 || !in_array($type, BATTLE_QTYPES, true)) {
            return false;
        }
        if (!is_int($correct) || $correct < 0 || $correct > 3) {
            return false;
        }
        if ($prompt === '' || mb_strlen($prompt) > 800) {
            return false;
        }
        foreach ($options as $option) {
            if (!is_string($option) || $option === '' || mb_strlen($option) > 200) {
                return false;
            }
        }
        return true;
    }

    /** @return array<string, mixed>|null */
    private function roomByHost(string $hostToken): ?array
    {
        $stmt = $this->db->prepare('select * from rooms where host_token = ?');
        $stmt->execute([$hostToken]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** @return array<string, mixed>|null */
    private function roomByCode(string $code): ?array
    {
        $stmt = $this->db->prepare('select * from rooms where code = ?');
        $stmt->execute([$code]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** @return array<string, mixed>|null */
    private function roomById(string $id): ?array
    {
        $stmt = $this->db->prepare('select * from rooms where id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** @return array<string, mixed>|null */
    private function playerByToken(string $token): ?array
    {
        $stmt = $this->db->prepare('select * from players where player_token = ?');
        $stmt->execute([$token]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** @param array<string, mixed> $room */
    private function currentQuestion(array $room): ?array
    {
        if ($room['current_index'] === null) {
            return null;
        }
        $stmt = $this->db->prepare('select * from questions where room_id = ? and sort_order = ?');
        $stmt->execute([$room['id'], (int) $room['current_index']]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    private function elapsed(string $openedAt, string $submittedAt): int
    {
        return battle_elapsed_ms($openedAt, $submittedAt);
    }

    private function now(): DateTimeImmutable
    {
        return $this->frozen ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private function iso(): string
    {
        return $this->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP');
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
