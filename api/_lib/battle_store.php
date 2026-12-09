<?php
declare(strict_types=1);

require_once __DIR__ . '/supabase.php';

/**
 * Talks to the battle_* functions in supabase/migrations/20261209100000_battle.sql.
 * The anon key is enough: those functions hide the answer key until reveal.
 */
final class SupabaseBattleStore
{
    /** @param array<string, mixed> $args */
    private function rpc(string $name, array $args): array
    {
        try {
            $data = supabase_request('POST', 'rpc/' . $name, [], $args, ['Prefer: return=representation']);
        } catch (Throwable $e) {
            $message = preg_replace('/[0-9a-f]{32,}/i', '[redacted]', $e->getMessage()) ?? 'request failed';
            error_log('[battle] ' . $name . ' ' . $message);
            return ['ok' => false, 'error' => 'server'];
        }
        if (!is_array($data) || !array_key_exists('ok', $data)) {
            error_log('[battle] ' . $name . ' returned an unexpected payload');
            return ['ok' => false, 'error' => 'server'];
        }
        return $data;
    }

    /** @return array<string, mixed> */
    public function createRoom(string $code, string $hostToken): array
    {
        return $this->rpc('battle_create_room', ['p_code' => $code, 'p_host_token' => $hostToken]);
    }

    /** @return array<string, mixed> */
    public function join(string $code, string $nickname, string $playerToken): array
    {
        return $this->rpc('battle_join', [
            'p_code' => $code,
            'p_nickname' => $nickname,
            'p_player_token' => $playerToken,
        ]);
    }

    /** @return array<string, mixed> */
    public function ping(string $hostToken): array
    {
        return $this->rpc('battle_ping', ['p_host_token' => $hostToken]);
    }

    /**
     * @param list<string> $codes
     * @return array<string, mixed>
     */
    public function setFanwen(string $hostToken, array $codes): array
    {
        return $this->rpc('battle_set_fanwen', ['p_host_token' => $hostToken, 'p_codes' => array_values($codes)]);
    }

    /**
     * @param list<array<string, mixed>> $questions
     * @return array<string, mixed>
     */
    public function begin(string $hostToken, array $questions): array
    {
        return $this->rpc('battle_begin', ['p_host_token' => $hostToken, 'p_questions' => $questions]);
    }

    /** @return array<string, mixed> */
    public function submit(string $playerToken, int $choice): array
    {
        return $this->rpc('battle_submit', ['p_player_token' => $playerToken, 'p_choice' => $choice]);
    }

    /** @return array<string, mixed> */
    public function openKey(string $hostToken): array
    {
        return $this->rpc('battle_open_key', ['p_host_token' => $hostToken]);
    }

    /**
     * @param list<array{player_id:string,points:int}> $awards
     * @return array<string, mixed>
     */
    public function reveal(string $hostToken, array $awards): array
    {
        return $this->rpc('battle_reveal', ['p_host_token' => $hostToken, 'p_awards' => $awards]);
    }

    /** @return array<string, mixed> */
    public function next(string $hostToken): array
    {
        return $this->rpc('battle_next', ['p_host_token' => $hostToken]);
    }

    /** @return array<string, mixed> */
    public function close(string $hostToken): array
    {
        return $this->rpc('battle_close', ['p_host_token' => $hostToken]);
    }

    /** @return array<string, mixed> */
    public function state(string $code, string $playerToken): array
    {
        return $this->rpc('battle_state', ['p_code' => $code, 'p_player_token' => $playerToken]);
    }
}
