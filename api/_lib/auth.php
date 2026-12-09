<?php
declare(strict_types=1);

require_once __DIR__ . '/supabase.php';

/**
 * Google sign-in through Supabase Auth (PKCE). Unsigned requests never see
 * the study pages. The access token stays in an HttpOnly cookie.
 */

function current_user(?array $set = null, bool $replace = false): ?array
{
    static $user = null;
    if ($replace) {
        $user = $set;
    }
    return $user;
}

/** Google display name, else the part of the email before @. At most 16 characters. */
function auth_nickname(): string
{
    $user = current_user();
    if (!$user) {
        return '';
    }
    $name = trim((string) ($user['name'] ?? ''));
    if ($name === '') {
        $email = (string) ($user['email'] ?? '');
        $name = explode('@', $email)[0] ?? '';
    }
    $name = trim(preg_replace('/[[:cntrl:]]/u', '', $name) ?? '');
    $name = str_replace(['<', '>'], '', $name);
    if ($name === '') {
        return '';
    }
    if (mb_strlen($name) > 16) {
        $name = mb_substr($name, 0, 16);
    }
    return $name;
}

function require_auth(): void
{
    static $passed = false;
    if ($passed) {
        return;
    }
    header('Cache-Control: no-store');
    if (!supabase_enabled()) {
        render_gate('這個網站需要已連接的 Supabase，目前尚未設定。', false);
        exit;
    }
    if (!auth_restore_session()) {
        $type = $_SERVER['CONTENT_TYPE'] ?? '';
        if (str_contains($type, 'application/json')) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'ok' => false,
                'error' => 'auth',
                'message' => '請先用 Google 帳戶登入。',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
        render_gate('', true);
        exit;
    }
    $passed = true;
}

function auth_handle(): void
{
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $action = (string) ($_POST['action'] ?? $_GET['action'] ?? '');

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $action === 'signout') {
        auth_signout();
        return;
    }
    if ($path === '/auth/callback') {
        auth_callback();
        return;
    }
    if ($action === 'google') {
        auth_start();
        return;
    }
    if (supabase_enabled() && auth_restore_session()) {
        header('Location: /', true, 303);
        exit;
    }
    render_gate(supabase_enabled() ? '' : '這個網站需要已連接的 Supabase，目前尚未設定。', supabase_enabled());
}

function auth_start(): void
{
    if (!supabase_enabled()) {
        render_gate('這個網站需要已連接的 Supabase，目前尚未設定。', false);
        exit;
    }
    $verifier = auth_base64url(random_bytes(32));
    $challenge = auth_base64url(hash('sha256', $verifier, true));
    auth_set_cookie('dse_verifier', $verifier, 600);
    auth_set_cookie('dse_next', auth_safe_next((string) ($_GET['next'] ?? '/')), 600);
    $config = supabase_config();
    $query = http_build_query([
        'provider' => 'google',
        'redirect_to' => auth_origin() . '/auth/callback',
        'code_challenge' => $challenge,
        'code_challenge_method' => 's256',
        'apikey' => $config['key'],
    ], '', '&', PHP_QUERY_RFC3986);
    header('Location: ' . $config['url'] . '/auth/v1/authorize?' . $query, true, 302);
    exit;
}

function auth_callback(): void
{
    if (!supabase_enabled()) {
        render_gate('這個網站需要已連接的 Supabase，目前尚未設定。', false);
        exit;
    }
    if (isset($_GET['error'])) {
        auth_clear_cookie('dse_verifier');
        render_gate('未能用 Google 登入，請再試一次。', true);
        exit;
    }
    $code = is_string($_GET['code'] ?? null) ? $_GET['code'] : '';
    $verifier = is_string($_COOKIE['dse_verifier'] ?? null) ? $_COOKIE['dse_verifier'] : '';
    if ($code === '' || $verifier === '') {
        render_gate('登入已逾時，請再試一次。', true);
        exit;
    }
    $tokens = auth_exchange($code, $verifier);
    auth_clear_cookie('dse_verifier');
    if ($tokens === null) {
        render_gate('未能用 Google 登入，請再試一次。', true);
        exit;
    }
    auth_store_tokens($tokens);
    $next = auth_safe_next(is_string($_COOKIE['dse_next'] ?? null) ? $_COOKIE['dse_next'] : '/');
    auth_clear_cookie('dse_next');
    header('Location: ' . $next, true, 303);
    exit;
}

function auth_signout(): void
{
    $access = is_string($_COOKIE['dse_access'] ?? null) ? $_COOKIE['dse_access'] : '';
    if ($access !== '' && supabase_enabled()) {
        auth_http('POST', '/auth/v1/logout', null, ['Authorization: Bearer ' . $access]);
    }
    foreach (['dse_access', 'dse_refresh', 'dse_verifier', 'dse_next'] as $name) {
        auth_clear_cookie($name);
    }
    header('Location: /', true, 303);
    exit;
}

function auth_restore_session(): bool
{
    $access = is_string($_COOKIE['dse_access'] ?? null) ? $_COOKIE['dse_access'] : '';
    $refresh = is_string($_COOKIE['dse_refresh'] ?? null) ? $_COOKIE['dse_refresh'] : '';
    if ($access !== '') {
        $user = auth_fetch_user($access);
        if ($user) {
            supabase_user_token($access, true);
            current_user($user, true);
            return true;
        }
    }
    if ($refresh === '') {
        return false;
    }
    $tokens = auth_refresh($refresh);
    if ($tokens === null) {
        auth_clear_cookie('dse_access');
        auth_clear_cookie('dse_refresh');
        return false;
    }
    auth_store_tokens($tokens);
    $user = auth_fetch_user($tokens['access_token']);
    if (!$user) {
        return false;
    }
    supabase_user_token($tokens['access_token'], true);
    current_user($user, true);
    return true;
}

/** @return array{access_token:string,refresh_token:string,expires_in:int}|null */
function auth_exchange(string $code, string $verifier): ?array
{
    $result = auth_http('POST', '/auth/v1/token?grant_type=pkce', [
        'auth_code' => $code,
        'code_verifier' => $verifier,
    ]);
    return auth_tokens_from($result);
}

/** @return array{access_token:string,refresh_token:string,expires_in:int}|null */
function auth_refresh(string $refreshToken): ?array
{
    $result = auth_http('POST', '/auth/v1/token?grant_type=refresh_token', [
        'refresh_token' => $refreshToken,
    ]);
    return auth_tokens_from($result);
}

/** @param array{status:int,body:mixed} $result */
function auth_tokens_from(array $result): ?array
{
    $body = $result['body'];
    if ($result['status'] !== 200 || !is_array($body)) {
        return null;
    }
    $access = $body['access_token'] ?? '';
    $refresh = $body['refresh_token'] ?? '';
    if (!is_string($access) || $access === '' || !is_string($refresh) || $refresh === '') {
        return null;
    }
    return [
        'access_token' => $access,
        'refresh_token' => $refresh,
        'expires_in' => max(60, (int) ($body['expires_in'] ?? 3600)),
    ];
}

/** @return array{id:string,email:string,name:string}|null */
function auth_fetch_user(string $accessToken): ?array
{
    $result = auth_http('GET', '/auth/v1/user', null, ['Authorization: Bearer ' . $accessToken]);
    if ($result['status'] !== 200 || !is_array($result['body'])) {
        return null;
    }
    $body = $result['body'];
    $record = isset($body['user']) && is_array($body['user']) ? $body['user'] : $body;
    $id = (string) ($record['id'] ?? '');
    if ($id === '') {
        return null;
    }
    $meta = is_array($record['user_metadata'] ?? null) ? $record['user_metadata'] : [];
    $name = (string) ($meta['full_name'] ?? $meta['name'] ?? '');
    return [
        'id' => $id,
        'email' => (string) ($record['email'] ?? ''),
        'name' => $name,
    ];
}

/** @param array<string, mixed>|null $body @param list<string> $extra @return array{status:int,body:mixed} */
function auth_http(string $method, string $pathAndQuery, ?array $body, array $extra = []): array
{
    $config = supabase_config();
    if ($config === null) {
        return ['status' => 0, 'body' => null];
    }
    $headers = [
        'apikey: ' . $config['key'],
        'Accept: application/json',
        'Content-Type: application/json',
    ];
    $hasAuth = false;
    foreach ($extra as $header) {
        if (stripos($header, 'Authorization:') === 0) {
            $hasAuth = true;
        }
    }
    if (!$hasAuth && str_starts_with($config['key'], 'eyJ')) {
        $headers[] = 'Authorization: Bearer ' . $config['key'];
    }
    $headers = array_merge($headers, $extra);

    $ch = curl_init($config['url'] . $pathAndQuery);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    }
    $response = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($response === false || $response === '') {
        return ['status' => $status, 'body' => null];
    }
    $decoded = json_decode((string) $response, true);
    return ['status' => $status, 'body' => $decoded];
}

/** @param array{access_token:string,refresh_token:string,expires_in:int} $tokens */
function auth_store_tokens(array $tokens): void
{
    auth_set_cookie('dse_access', $tokens['access_token'], $tokens['expires_in']);
    auth_set_cookie('dse_refresh', $tokens['refresh_token'], 60 * 60 * 24 * 30);
}

function auth_set_cookie(string $name, string $value, int $ttl): void
{
    setcookie($name, $value, auth_cookie_options(time() + $ttl));
}

function auth_clear_cookie(string $name): void
{
    setcookie($name, '', auth_cookie_options(time() - 3600));
}

function auth_cookie_options(int $expires): array
{
    return [
        'expires' => $expires,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => auth_https(),
    ];
}

function auth_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    return strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function auth_origin(): string
{
    $configured = getenv('AUTH_SITE_URL');
    if (is_string($configured) && preg_match('#^https?://#', trim($configured))) {
        return rtrim(trim($configured), '/');
    }
    $host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1';
    $scheme = auth_https() ? 'https' : 'http';
    return $scheme . '://' . $host;
}

function auth_safe_next(string $next): string
{
    $parts = parse_url($next);
    if ($parts === false || isset($parts['scheme']) || isset($parts['host'])) {
        return '/';
    }
    $path = $parts['path'] ?? '/';
    if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//') || str_starts_with($path, '/\\')) {
        return '/';
    }
    if (str_starts_with($path, '/auth')) {
        return '/';
    }
    $query = isset($parts['query']) ? '?' . $parts['query'] : '';
    if (preg_match('/[\r\n]/', $path . $query)) {
        return '/';
    }
    return $path . $query;
}

function auth_base64url(string $raw): string
{
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

function render_gate(string $notice, bool $showGoogle): void
{
    data_mode('gate');
    $next = auth_safe_next($_SERVER['REQUEST_URI'] ?? '/');
    $href = '/auth.php?action=google&next=' . rawurlencode($next);
    render_header('登入', '', false);
    ?>
    <section class="gate">
      <p class="eyebrow">HKDSE 中國語文</p>
      <h1 class="page-title">請先登入</h1>
      <p class="lead">學生和老師都要用 Google 帳戶登入，才能看範文、字詞、練習和即時對戰。</p>
      <?php if ($notice !== ''): ?>
        <p class="empty"><?= h($notice) ?></p>
      <?php endif; ?>
      <?php if ($showGoogle): ?>
        <a class="btn btn-primary" href="<?= h($href) ?>">使用 Google 帳戶登入</a>
      <?php endif; ?>
    </section>
    <script>
      try {
        sessionStorage.removeItem('dseBattleHost');
        sessionStorage.removeItem('dseBattlePlayer');
        sessionStorage.removeItem('dseBattleCode');
      } catch (e) {}
    </script>
    <?php
    render_footer();
}
