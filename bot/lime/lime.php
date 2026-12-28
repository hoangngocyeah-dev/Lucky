<?php
#_die();
return (new class {

    use Base;

    private $api;
    private $acc;
    private string $mail;
    private ?string $proxy;
    private string $ua;

    private string $host      = 'https://marsfaucet.top';
    private string $avisoHost = 'https://aviso.bz';
    private string $avisoKey  = 'ak_8d3a958b0ca59118df0067afb4f0b6d1338884a2';
    private string $avisoPlatform = 'Linux armv81';

    // TẮT DEBUG để log sạch hơn
    private bool $debug = false;

    private string $last_raw = '';
    private int    $last_http_code = 0;
    private string $last_effective_url = '';
    private array  $last_headers = [];
    private array  $last_response_headers = [];

    private string $current_csrf = '';
    private string $current_did  = '';
    private string $current_fp   = '';

    private string $cachedHash     = '';
    private string $cachedUserSig  = '';
    private int    $cachedUserId   = 0;
    private string $cachedFp       = '';
    private string $cachedHashFont = '';

    private string $lastDashboardHtml = '';
    private string $lastWatchHtml     = '';

    private int $wait_seconds = 1500; // 25 phút
    private int $min_withdraw = 100;  // min 100 coins

    public function __construct() {
        $this->api = onKeys();

        $this->acc   = Config::credential(['ua' => fn() => Config::uagent('mobile')], 0, ['login', 'PROXY']);
        $this->mail  = trim($this->acc['login'] ?? '');
        $this->proxy = !empty($this->acc['PROXY']) ? $this->acc['PROXY'] : null;

        if ($this->mail === '') {
            die("Không có tài khoản nào được cấu hình trong credential\n");
        }

        $this->ua = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/139.0.0.0 Mobile Safari/537.36';

        $b = Banner::getInstance();
        $b->show();
        $b->task1('ok', 'MarsFaucet.top (FaucetPay Email + No Password + No Captcha)');
        $b->task2('info', "acc: {$this->mail}");
    }

    private function dbg(string $msg): void {
        if ($this->debug) echo FGd['CYN'] . " [DEBUG] {$msg}\n";
    }

    private function dbgBody(string $label, string $raw, int $limit = 600): void {
        if (!$this->debug) return;
        $snip = $raw;
        if (strlen($snip) > $limit) {
            $snip = substr($snip, 0, $limit) . ' ...[+' . (strlen($raw) - $limit) . ' bytes]';
        }
        echo FGd['CYN'] . " [DEBUG] {$label} (len=" . strlen($raw) . ", http={$this->last_http_code}, eff={$this->last_effective_url}):\n";
        echo "         " . str_replace(["\r", "\n"], ' ', $snip) . "\n";
    }

    // =========================================================
    // HTTP
    // =========================================================

    private function req(
        string $url,
        string $method,
        $payload,
        string $ck,
        ?string $referer = null,
        array $headers = [],
        bool $useProxy = true,
        int $maxTry = 3
    ): string {
        for ($try = 1; $try <= $maxTry; $try++) {
            $this->last_raw = '';
            $this->last_http_code = 0;
            $this->last_effective_url = '';
            $this->last_headers = [];
            $this->last_response_headers = [];

            $ch = curl_init($url);
            $h = $headers;
            $h[] = 'Expect:';

            curl_setopt_array($ch, [
                CURLOPT_URL            => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT        => 60,
                CURLOPT_CONNECTTIMEOUT => 30,
                CURLOPT_ENCODING       => '',
                CURLOPT_HTTPHEADER     => $h,
                CURLOPT_USERAGENT      => $this->ua,
                CURLOPT_HEADERFUNCTION => function ($ch, $line) {
                    $len = strlen($line);
                    $trim = trim($line);
                    if ($trim !== '') {
                        $this->last_headers[] = $trim;
                        if (strpos($trim, ':') !== false) {
                            [$k, $v] = explode(':', $trim, 2);
                            $lk = strtolower(trim($k));
                            if ($lk === 'set-cookie') {
                                $this->last_response_headers['set-cookie'][] = trim($v);
                            } else {
                                $this->last_response_headers[$lk] = trim($v);
                            }
                        }
                    }
                    return $len;
                },
            ]);

            if ($referer) curl_setopt($ch, CURLOPT_REFERER, $referer);

            if ($ck !== '') {
                curl_setopt($ch, CURLOPT_COOKIEJAR, $ck);
                curl_setopt($ch, CURLOPT_COOKIEFILE, $ck);
            }

            if ($useProxy && !empty($this->proxy)) {
                $p = parse_url($this->proxy);
                if ($p && !empty($p['host'])) {
                    curl_setopt($ch, CURLOPT_PROXY, $p['host'] . ':' . ($p['port'] ?? 80));
                    if (!empty($p['user'])) {
                        curl_setopt($ch, CURLOPT_PROXYUSERPWD, $p['user'] . ':' . ($p['pass'] ?? ''));
                    }
                }
            }

            if (strtoupper($method) === 'POST') {
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            }

            $res  = curl_exec($ch);
            $err  = curl_error($ch);
            $this->last_http_code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $this->last_effective_url = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);

            if (PHP_VERSION_ID < 80000) @curl_close($ch);

            if ($res === false || $this->last_http_code === 0) {
                $this->last_raw = "CURL_ERROR: {$err}";
                $this->dbg("HTTP {$method} {$url} -> ERR {$err} (try {$try}/{$maxTry})");
                if ($try < $maxTry) {
                    sleep(2);
                    continue;
                }
                return '';
            }

            $this->last_raw = (string)$res;
            $this->dbg("HTTP {$method} {$url} -> {$this->last_http_code} (len=" . strlen($this->last_raw) . ", eff={$this->last_effective_url})");

            if ($this->last_http_code === 500 && stripos($this->last_raw, 'CONNECT tunnel failed') !== false) {
                if ($try < $maxTry) {
                    $this->dbg("Proxy tunnel 500 (try {$try}/{$maxTry}) -> retry");
                    sleep(2);
                    continue;
                }
            }

            return $this->last_raw;
        }

        return '';
    }

    private function chromeHeadersMobile(): array {
        return [
            'sec-ch-ua: "Chromium";v="139", "Not;A=Brand";v="99"',
            'sec-ch-ua-mobile: ?1',
            'sec-ch-ua-platform: "Android"',
        ];
    }

    private function pageHeaders(): array {
        return array_merge([
            'accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7',
            'accept-language: vi-VN,vi;q=0.9,fr-FR;q=0.8,fr;q=0.7,en-US;q=0.6,en;q=0.5',
            'cache-control: no-cache',
            'pragma: no-cache',
            'sec-fetch-dest: document',
            'sec-fetch-mode: navigate',
            'sec-fetch-site: same-origin',
            'sec-fetch-user: ?1',
            'upgrade-insecure-requests: 1',
        ], $this->chromeHeadersMobile());
    }

    private function enterHeaders(): array {
        return array_merge([
            'accept: */*',
            'accept-language: vi-VN,vi;q=0.9,fr-FR;q=0.8,fr;q=0.7,en-US;q=0.6,en;q=0.5',
            'cache-control: no-cache',
            'origin: ' . $this->host,
            'pragma: no-cache',
            'sec-fetch-dest: empty',
            'sec-fetch-mode: cors',
            'sec-fetch-site: same-origin',
        ], $this->chromeHeadersMobile());
    }

    // =========================================================
    // COOKIE JAR
    // =========================================================

    private function readJarCookie(string $ck, string $name): ?string {
        if (!is_file($ck)) return null;
        $lines = file($ck, FILE_IGNORE_NEW_LINES);
        if (!$lines) return null;
        foreach ($lines as $line) {
            if ($line === '' || $line[0] === '#') continue;
            $p = explode("\t", $line);
            if (count($p) >= 7 && $p[5] === $name) return $p[6];
        }
        return null;
    }

    private function ensureJarCookie(string $ck, string $domain, string $name, string $value): void {
        if (!is_file($ck)) file_put_contents($ck, '');
        $lines = file($ck, FILE_IGNORE_NEW_LINES);
        if (!$lines) $lines = [];
        $found = false;
        foreach ($lines as $i => $line) {
            if ($line === '' || $line[0] === '#') continue;
            $p = explode("\t", $line);
            if (count($p) >= 7 && $p[5] === $name) {
                $p[6] = $value;
                $lines[$i] = implode("\t", $p);
                $found = true;
                break;
            }
        }
        if (!$found) {
            $lines[] = implode("\t", [$domain, 'TRUE', '/', 'FALSE', '0', $name, $value]);
        }
        file_put_contents($ck, implode("\n", $lines) . "\n");
    }

    // =========================================================
    // CSRF / FP / DID
    // =========================================================

    private function extractCsrf(string $html): string {
        $patterns = [
            '/<meta[^>]+name=["\']csrf-token["\'][^>]+content=["\']([a-f0-9]{64})["\']/i',
            '/<meta[^>]+name=["\']csrf["\'][^>]+content=["\']([a-f0-9]{64})["\']/i',
            '/name=["\']csrf["\'][^>]*value=["\']([a-f0-9]{64})["\']/i',
            '/name=["\']csrf_token["\'][^>]*value=["\']([a-f0-9]{64})["\']/i',
            '/name=["\']_token["\'][^>]*value=["\']([a-f0-9]{64})["\']/i',
            '/["\']csrf["\']\s*[:=]\s*["\']([a-f0-9]{64})["\']/i',
            '/csrf_token\s*[:=]\s*["\']([a-f0-9]{64})["\']/i',
            '/csrfToken\s*[:=]\s*["\']([a-f0-9]{64})["\']/i',
            '/x-csrf["\']?\s*[:=]\s*["\']([a-f0-9]{64})["\']/i',
            '/data-csrf=["\']([a-f0-9]{64})["\']/i',
        ];
        foreach ($patterns as $pat) {
            if (preg_match($pat, $html, $m)) return $m[1];
        }
        if (preg_match('/csrf[^a-f0-9]{0,40}([a-f0-9]{64})/i', $html, $m)) return $m[1];
        return '';
    }

    private function extractFp(string $html, string $did): string {
        $patterns = [
            '/name=["\']fp["\'][^>]*value=["\']([a-f0-9]{64})["\']/i',
            '/["\']fp["\']\s*[:=]\s*["\']([a-f0-9]{64})["\']/i',
            '/data-fp=["\']([a-f0-9]{64})["\']/i',
            '/fingerprint\s*[:=]\s*["\']([a-f0-9]{64})["\']/i',
        ];
        foreach ($patterns as $pat) {
            if (preg_match($pat, $html, $m)) return $m[1];
        }
        return hash('sha256', $did . '|' . $this->ua . '|' . $this->mail);
    }

    private function ensureDid(string $ck): string {
        $did = $this->readJarCookie($ck, 'mf_did');
        if ($did !== null && preg_match('/^[a-f0-9]{32}$/i', $did)) {
            return $did;
        }
        $did = md5($this->mail . '|' . $this->ua . '|' . microtime(true) . '|' . random_bytes(8));
        $this->ensureJarCookie($ck, '.marsfaucet.top', 'mf_did', $did);
        $this->dbg("Seeded mf_did={$did}");
        return $did;
    }

    // =========================================================
    // LOGIN
    // =========================================================

    private function login(string $ck): bool {
        echo FGd['CYN'] . " [LOGIN] Bắt đầu đăng nhập: {$this->mail}\n";

        @unlink($ck);

        $this->ensureJarCookie($ck, '.marsfaucet.top', 'antibot-hostia', 'true');
        $did = $this->ensureDid($ck);
        $this->current_did = $did;

        $home = $this->req(
            "{$this->host}/",
            'GET',
            null,
            $ck,
            "{$this->host}/",
            $this->pageHeaders(),
            true
        );

        if ($home === '') {
            echo FGd['RED'] . " [LOGIN] ❌ GET / thất bại\n";
            return false;
        }

        $did2 = $this->readJarCookie($ck, 'mf_did');
        if ($did2 !== null && preg_match('/^[a-f0-9]{32}$/i', $did2)) {
            $did = $did2;
            $this->current_did = $did;
        }

        $csrf = $this->extractCsrf($home);
        $fp   = $this->extractFp($home, $did);

        if ($csrf === '') {
            echo FGd['RED'] . " [LOGIN] ❌ Không tìm thấy csrf\n";
            return false;
        }

        $this->current_csrf = $csrf;
        $this->current_fp   = $fp;

        $form = [
            'email' => $this->mail,
            'ref'   => '',
            'csrf'  => $csrf,
            'fp'    => $fp,
            'did'   => $did,
        ];

        $enterOk = false;
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $res = $this->req(
                "{$this->host}/ajax/enter.php",
                'POST',
                $form,
                $ck,
                "{$this->host}/",
                $this->enterHeaders(),
                true
            );

            if ($res === '') {
                echo FGd['YLW'] . " [LOGIN] ⚠ Lần {$attempt}/3: /ajax/enter.php lỗi mạng\n";
                sleep(2);
                continue;
            }

            $json = json_decode($res, true);
            if (is_array($json) && (!empty($json['ok']) || (($json['success'] ?? false) === true))) {
                $enterOk = true;
                break;
            }

            $errMsg = is_array($json) ? (string)($json['error'] ?? $json['msg'] ?? '') : substr($res, 0, 120);
            echo FGd['RED'] . " [LOGIN] ❌ Lần {$attempt}/3: /ajax/enter.php: {$errMsg}\n";
            sleep(2);
        }

        if (!$enterOk) {
            echo FGd['RED'] . " [LOGIN] ❌ Đăng nhập thất bại sau 3 lần\n";
            return false;
        }

        echo FGd['GRN'] . " [LOGIN] ✓ /ajax/enter.php success\n";

        $home2 = $this->req(
            "{$this->host}/",
            'GET',
            null,
            $ck,
            "{$this->host}/",
            $this->pageHeaders(),
            true
        );

        if ($home2 !== '' && $this->isDashboardValid($home2)) {
            $this->lastDashboardHtml = $home2;
            echo FGd['GRN'] . " [✓] Đăng nhập thành công: {$this->mail}\n";
            return true;
        }

        $dash = $this->req(
            "{$this->host}/dashboard",
            'GET',
            null,
            $ck,
            "{$this->host}/",
            $this->pageHeaders(),
            true
        );

        if ($dash !== '') $this->lastDashboardHtml = $dash;

        if ($this->isDashboardValid($dash)) {
            echo FGd['GRN'] . " [✓] Đăng nhập thành công: {$this->mail}\n";
            return true;
        }

        if ($home2 !== '' && stripos($home2, 'logout') !== false) {
            $this->lastDashboardHtml = $home2;
            echo FGd['YLW'] . " [LOGIN] ⚠ Dùng home2 có logout làm dashboard.\n";
            return true;
        }

        echo FGd['RED'] . " [LOGIN] ❌ Dashboard không hợp lệ\n";
        return false;
    }

    private function isDashboardValid(string $dash): bool {
        if ($dash === '') return false;

        $eff  = $this->last_effective_url;
        $path = (string)(parse_url($eff, PHP_URL_PATH) ?? '');

        if ($path === '/' || $path === '' || preg_match('#^/?(login|register)/?$#i', $path)) {
            return false;
        }

        $hasMail    = $this->mail !== '' && stripos($dash, $this->mail) !== false;
        $hasLogout  = stripos($dash, 'logout') !== false || stripos($dash, 'sign out') !== false;
        $hasBalance = stripos($dash, 'balance') !== false;
        $isDashboardPath = stripos($path, 'dashboard') !== false;

        if ($isDashboardPath && ($hasLogout || $hasMail || $hasBalance)) return true;
        if ($hasLogout && strlen($dash) > 10000) return true;

        return false;
    }

    private function isSessionValid(string $ck): bool {
        $dash = $this->req(
            "{$this->host}/dashboard",
            'GET',
            null,
            $ck,
            "{$this->host}/",
            $this->pageHeaders(),
            true
        );
        if ($this->isDashboardValid($dash)) {
            $this->lastDashboardHtml = $dash;
            return true;
        }
        return false;
    }

    // =========================================================
    // AVISO IDENTITY
    // =========================================================

    private function extractAvisoIdentity(string $html, string $csrf = ''): array {
        $hash     = '';
        $userSig  = '';
        $userId   = 0;
        $fp       = '';
        $hashFont = '';

        foreach ([
            '/["\']?(?:userId|user_id|uid)["\']?\s*[:=]\s*["\']?(\d+)["\']?/i',
            '/data-user-?id=["\'](\d+)["\']/i',
        ] as $pat) {
            if (preg_match($pat, $html, $m)) { $userId = (int)$m[1]; break; }
        }

        foreach ([
            '/["\']?(?:hash|userHash|avisoHash|clientHash|hashId)["\']?\s*[:=]\s*["\']([a-f0-9]{64})["\']/i',
            '/data-(?:aviso-)?hash=["\']([a-f0-9]{64})["\']/i',
            '/\bhash\s*[:=]\s*["\']([a-f0-9]{64})["\']/i',
        ] as $pat) {
            if (preg_match($pat, $html, $m)) { $hash = $m[1]; break; }
        }

        foreach ([
            '/["\']?(?:userSig|user_sig|avisoSig|aviso_sig|signature|sig)["\']?\s*[:=]\s*["\']([a-f0-9]{64})["\']/i',
            '/data-(?:user-)?sig(?:nature)?=["\']([a-f0-9]{64})["\']/i',
        ] as $pat) {
            if (preg_match($pat, $html, $m)) { $userSig = $m[1]; break; }
        }

        foreach ([
            '/["\']?(?:fp|fingerprint)["\']?\s*[:=]\s*["\']([a-f0-9]{32})["\']/i',
            '/data-fp=["\']([a-f0-9]{32})["\']/i',
        ] as $pat) {
            if (preg_match($pat, $html, $m)) { $fp = $m[1]; break; }
        }

        foreach ([
            '/["\']?(?:hashFont|hash_font)["\']?\s*[:=]\s*["\']([a-f0-9]{32})["\']/i',
            '/data-hash-?font=["\']([a-f0-9]{32})["\']/i',
        ] as $pat) {
            if (preg_match($pat, $html, $m)) { $hashFont = $m[1]; break; }
        }

        if ($hash === '' || $userSig === '') {
            $clean = $html;
            $ignore = [];
            if ($csrf !== '') $ignore[] = $csrf;
            if ($this->current_csrf !== '') $ignore[] = $this->current_csrf;
            if ($this->current_fp !== '') $ignore[] = $this->current_fp;

            foreach ($ignore as $token) {
                if ($token !== '') $clean = str_replace($token, '', $clean);
            }

            if (preg_match_all('/[a-f0-9]{64}/i', $clean, $matches)) {
                $hex = array_values(array_diff(array_unique($matches[0]), $ignore));
                if ($hash === '' && $userSig === '') {
                    if (isset($hex[0])) $hash = $hex[0];
                    if (isset($hex[1])) $userSig = $hex[1];
                } elseif ($hash === '') {
                    foreach ($hex as $c) if ($c !== $userSig) { $hash = $c; break; }
                } elseif ($userSig === '') {
                    foreach ($hex as $c) if ($c !== $hash) { $userSig = $c; break; }
                }
            }
        }

        return [$hash, $userSig, $userId, $fp, $hashFont];
    }

    private function fetchAvisoIdentity(string $ck): array {
        $watch = $this->req(
            "{$this->host}/watch",
            'GET',
            null,
            $ck,
            "{$this->host}/dashboard",
            $this->pageHeaders(),
            true
        );

        $this->lastWatchHtml = $watch;
        $watchPath = (string)(parse_url($this->last_effective_url, PHP_URL_PATH) ?? '');

        if ($watch === '' || $watchPath === '/' || $watchPath === '' || preg_match('#^/?(login|register)/?$#i', $watchPath)) {
            echo FGd['RED'] . " [WATCH] ❌ /watch lỗi hoặc redirect về '{$watchPath}'\n";
            return ['', '', 0, '', ''];
        }

        [$hash, $userSig, $userId, $fp, $hashFont] = $this->extractAvisoIdentity($watch, $this->current_csrf);

        if ($fp === '')       $fp = $this->current_fp ?: md5($this->mail);
        if ($hashFont === '') $hashFont = md5(md5($this->mail) . 'font');

        if ($hash === '' || $userSig === '' || $userId === 0) {
            [$h2, $s2, $u2, $f2, $hf2] = $this->extractAvisoIdentity($this->lastDashboardHtml, $this->current_csrf);
            if ($hash === '' && $h2 !== '') $hash = $h2;
            if ($userSig === '' && $s2 !== '') $userSig = $s2;
            if ($userId === 0 && $u2 > 0) $userId = $u2;
        }

        $this->cachedHash     = $hash;
        $this->cachedUserSig  = $userSig;
        $this->cachedUserId   = $userId;
        $this->cachedFp       = $fp;
        $this->cachedHashFont = $hashFont;

        $this->dbg("userId={$userId} hash=" . substr($hash, 0, 12) . "...");

        return [$hash, $userSig, $userId, $fp, $hashFont];
    }

    // =========================================================
    // AVISO API
    // =========================================================

    private function avisoGet(string $url, string $ck): array {
        $headers = array_merge([
            'accept: */*',
            'accept-language: en',
            'cache-control: no-cache',
            'origin: ' . $this->host,
            'pragma: no-cache',
            'referer: ' . $this->host . '/',
            'sec-fetch-dest: empty',
            'sec-fetch-mode: cors',
            'sec-fetch-site: cross-site',
            'x-api-key: ' . $this->avisoKey,
        ], $this->chromeHeadersMobile());

        $res = $this->req($url, 'GET', null, $ck, "{$this->host}/", $headers, true);
        $j = json_decode($res, true);
        return is_array($j) ? $j : ['_raw' => $res];
    }

    private function avisoPost(string $url, array $payload, string $ck): array {
        $headers = array_merge([
            'accept: */*',
            'accept-language: en',
            'cache-control: no-cache',
            'content-type: application/json',
            'origin: ' . $this->host,
            'pragma: no-cache',
            'referer: ' . $this->host . '/',
            'sec-fetch-dest: empty',
            'sec-fetch-mode: cors',
            'sec-fetch-site: cross-site',
            'x-api-key: ' . $this->avisoKey,
        ], $this->chromeHeadersMobile());

        $res = $this->req($url, 'POST', json_encode($payload), $ck, "{$this->host}/", $headers, true);
        $j = json_decode($res, true);
        return is_array($j) ? $j : ['_raw' => $res];
    }

    private function parseAvisoTasks(array $res): array {
        $out = [];
        foreach (['ads', 'like', 'sub'] as $cat) {
            if (isset($res[$cat]) && is_array($res[$cat])) {
                foreach ($res[$cat] as $task) {
                    if (isset($task['id'])) {
                        $out[] = [
                            'id'       => $task['id'],
                            'type'     => $task['type'] ?? $cat,
                            'duration' => (int)($task['duration'] ?? 10),
                        ];
                    }
                }
            }
        }
        return $out;
    }

    // =========================================================
    // YOUTUBE TASKS
    // =========================================================

    private function runYoutubeTasks(string $ck) {
        [$hash, $userSig, $userId, $fp, $hashFont] = $this->fetchAvisoIdentity($ck);

        if ($hash === '' || $userSig === '' || $userId === 0) {
            return false;
        }

        $identifyPayload = [
            'hash'        => $hash,
            'ip'          => null,
            'userAgent'   => $this->ua,
            'fingerprint' => [
                'fp'       => $fp,
                'hashFont' => $hashFont,
                'langs'    => 'vi-VN, vi, fr-FR, fr, en-US, en',
                'timezone' => 'Asia/Saigon',
                'platform' => $this->avisoPlatform,
                'gpu'      => "TypeError: Cannot read properties of null (reading 'getExtension')",
                'screen'   => '360x806',
                'memory'   => 4,
                'cpuCores' => 8,
            ],
        ];
        $this->avisoPost("{$this->avisoHost}/api/v1/youtube/tasks/identify", $identifyPayload, $ck);

        $available = $this->avisoGet(
            "{$this->avisoHost}/api/v1/youtube/tasks/available?hash={$hash}&platform=Linux+armv81",
            $ck
        );

        $taskIds = $this->parseAvisoTasks($available);
        if (empty($taskIds)) {
            echo FGd['YLW'] . " [YOUTUBE] Không còn task khả dụng.\n";
            return 0;
        }

        $total = count($taskIds);
        echo FGd['GRN'] . " [YOUTUBE] Có {$total} task khả dụng.\n";

        $done = 0;
        $failCount = 0;

        foreach ($taskIds as $i => $taskData) {
            $num = $i + 1;
            $duration = max(1, (int)$taskData['duration']);

            $startPayload = [
                'taskId'   => (int)$taskData['id'],
                'hash'     => $hash,
                'type'     => $taskData['type'],
                'platform' => $this->avisoPlatform,
                'userId'   => (string)$userId,
                'userSig'  => (string)$userSig,
            ];

            $startRes = $this->avisoPost("{$this->avisoHost}/api/v1/youtube/tasks/start", $startPayload, $ck);

            if (!isset($startRes['attemptId'])) {
                $errMsg = (string)($startRes['error'] ?? $startRes['message'] ?? 'unknown');
                echo FGd['RED'] . " [YOUTUBE] Task {$num}/{$total} lỗi start: {$errMsg}\n";
                if (++$failCount >= 3) break;
                continue;
            }

            $failCount = 0;
            $attemptId = $startRes['attemptId'];

            $this->avisoPost("{$this->avisoHost}/api/v1/youtube/tasks/timer-status", ['attemptId' => $attemptId, 'action' => 'start'], $ck);

            $watchTime = $duration + 1;
            echo FGd['YLW'] . " [YOUTUBE] Đang xem task {$num}/{$total} ({$watchTime}s)...\n";
            sleep($watchTime);

            $this->avisoPost("{$this->avisoHost}/api/v1/youtube/tasks/timer-status", ['attemptId' => $attemptId, 'action' => 'complete', 'watchedTime' => $watchTime], $ck);
            sleep(1);
            $this->avisoPost("{$this->avisoHost}/api/v1/youtube/tasks/timer-status", ['attemptId' => $attemptId, 'action' => 'check'], $ck);

            $completeRes = $this->avisoPost("{$this->avisoHost}/api/v1/youtube/tasks/complete", ['attemptId' => $attemptId], $ck);

            if (isset($completeRes['earned']) || isset($completeRes['ok']) || (($completeRes['success'] ?? false) === true)) {
                echo FGd['GRN'] . " [YOUTUBE] ✓ Task {$num}/{$total} thành công (+" . ($completeRes['earned'] ?? 'OK') . ")\n";
                $done++;
            } else {
                echo FGd['RED'] . " [YOUTUBE] ✗ Task {$num}/{$total} không nhận được thưởng.\n";
            }

            sleep(1);
        }

        echo FGd['CYN'] . " [YOUTUBE] Hoàn tất {$done}/{$total} task.\n";
        return $done;
    }

    // =========================================================
    // WITHDRAW
    // =========================================================

    private function extractCoinBalance(string $html): float {
        $candidates = [];

        if (preg_match('/Available\s+balance[\s\S]{0,600}?>\s*([0-9]+(?:\.[0-9]+)?)\s*</i', $html, $m)) {
            $candidates[] = (float)$m[1];
        }
        if (preg_match('/Available\s+balance[^0-9]{0,200}([0-9]+(?:\.[0-9]+)?)/i', $html, $m)) {
            $candidates[] = (float)$m[1];
        }

        foreach ([
            '/(?:data-)?max=["\']([0-9]+(?:\.[0-9]+)?)["\']/i',
            '/(?:data-)?balance=["\']([0-9]+(?:\.[0-9]+)?)["\']/i',
            '/(?:data-)?amount=["\']([0-9]+(?:\.[0-9]+)?)["\']/i',
            '/value=["\']([0-9]+(?:\.[0-9]+)?)["\'][^>]*(?:name|id)=["\'][^"\']*(?:amount|balance|coins)[^"\']*["\']/i',
            '/(?:name|id)=["\'][^"\']*(?:amount|balance|coins)[^"\']*["\'][^>]*value=["\']([0-9]+(?:\.[0-9]+)?)["\']/i',
        ] as $pat) {
            if (preg_match($pat, $html, $m)) {
                $candidates[] = (float)$m[1];
            }
        }

        foreach ([
            '/["\']?(?:available_?balance|wallet_?balance|coin_?balance|balance|coins|maxAmount|max_amount|maxBalance|userBalance)["\']?\s*[:=]\s*["\']?([0-9]+(?:\.[0-9]+)?)/i',
        ] as $pat) {
            if (preg_match_all($pat, $html, $matches)) {
                foreach ($matches[1] as $v) {
                    $candidates[] = (float)$v;
                }
            }
        }

        $valid = array_filter($candidates, fn($v) => $v > 0);
        if (empty($valid)) return 0.0;

        return (float)max($valid);
    }

    private function attemptWithdraw(string $ck, string $currency, float $amount, string $csrf): array {
        $amountStr = number_format($amount, 2, '.', '');

        $form = [
            'csrf'         => $csrf,
            'pay_currency' => $currency,
            'amount'       => $amountStr,
        ];

        $headers = array_merge([
            'accept: */*',
            'accept-language: vi-VN,vi;q=0.9,fr-FR;q=0.8,fr;q=0.7,en-US;q=0.6,en;q=0.5',
            'cache-control: no-cache',
            'origin: ' . $this->host,
            'pragma: no-cache',
            'sec-fetch-dest: empty',
            'sec-fetch-mode: cors',
            'sec-fetch-site: same-origin',
        ], $this->chromeHeadersMobile());

        $res = $this->req(
            "{$this->host}/ajax/withdraw.php",
            'POST',
            $form,
            $ck,
            "{$this->host}/withdraw",
            $headers,
            true
        );

        $json = json_decode($res, true);
        return is_array($json) ? $json : ['_raw' => $res];
    }

    private function withdrawIfPossible(string $ck): void {
        echo FGd['CYN'] . " [WITHDRAW] Kiểm tra số dư...\n";

        $dash = $this->req(
            "{$this->host}/dashboard",
            'GET',
            null,
            $ck,
            "{$this->host}/",
            $this->pageHeaders(),
            true
        );
        $balDash = $dash !== '' ? $this->extractCoinBalance($dash) : 0.0;

        $html = $this->req(
            "{$this->host}/withdraw",
            'GET',
            null,
            $ck,
            "{$this->host}/dashboard",
            $this->pageHeaders(),
            true
        );

        if ($html === '') {
            echo FGd['YLW'] . " [WITHDRAW] Không tải được trang /withdraw\n";
            return;
        }

        $csrf = $this->extractCsrf($html);
        if ($csrf === '') $csrf = $this->current_csrf;

        $balWithdraw = $this->extractCoinBalance($html);
        $balance = max($balDash, $balWithdraw);

        echo FGd['CYN'] . " [WITHDRAW] Số dư hiện tại: {$balance} coins (min {$this->min_withdraw})\n";

        if ($balance < $this->min_withdraw) {
            echo FGd['YLW'] . " [WITHDRAW] Chưa đủ min {$this->min_withdraw} coins.\n";
            return;
        }

        $tryCurrencies = ['USDT', 'LTC'];

        foreach ($tryCurrencies as $curr) {
            echo FGd['CYN'] . " [WITHDRAW] Thử rút {$curr} max = {$balance}...\n";
            $res = $this->attemptWithdraw($ck, $curr, $balance, $csrf);

            $ok = is_array($res) && (
                !empty($res['ok']) ||
                (($res['success'] ?? false) === true) ||
                (isset($res['status']) && in_array(strtolower((string)$res['status']), ['ok','success','true','1'], true))
            );
            $msg = is_array($res) ? (string)($res['msg'] ?? $res['message'] ?? $res['error'] ?? json_encode($res)) : substr((string)$res, 0, 200);

            if ($ok) {
                echo FGd['GRN'] . " [WITHDRAW] ✓ Rút {$curr} thành công: {$msg}\n";
                return;
            }

            echo FGd['YLW'] . " [WITHDRAW] ✗ Rút {$curr} thất bại: {$msg} -> thử loại tiếp theo...\n";
            sleep(2);
        }

        echo FGd['RED'] . " [WITHDRAW] ❌ Cả USDT và LTC đều không rút được.\n";
    }

    // =========================================================
    // WAIT 25 PHÚT (chia khối 5 phút)
    // =========================================================

    private function waitNext(): void {
        $minutes = round($this->wait_seconds / 60, 1);
        echo FGd['CYN'] . " [WAIT] Chờ {$minutes} phút trước khi kiểm tra lại...\n";

        $end = time() + $this->wait_seconds;
        while (time() < $end) {
            $rem = $end - time();
            $chunk = min(300, max(1, $rem)); // 300 giây = 5 phút
            sleep($chunk);
            $left = max(0, $end - time());
            if ($left > 0) {
                $leftMin = round($left / 60, 1);
                echo FGd['CYN'] . " [WAIT] Còn {$leftMin} phút...\n";
            }
        }

        echo FGd['CYN'] . " [WAIT] Hết thời gian chờ, kiểm tra lại task...\n";
    }

    // =========================================================
    // EXEC
    // =========================================================

    public function exec() {
        $ck = Config::cookie(md5($this->mail));
        $loggedIn = false;

        while (true) {
            if (!$loggedIn) {
                echo FGd['CYN'] . " [AUTH] Đăng nhập...\n";
                $attempt = 0;
                while (true) {
                    $attempt++;
                    if ($this->login($ck)) {
                        echo FGd['GRN'] . " [✓] Đăng nhập thành công sau {$attempt} lần.\n";
                        break;
                    }
                    echo FGd['RED'] . " [✗] Đăng nhập thất bại lần {$attempt}, thử lại sau 5s...\n";
                    sleep(5);
                }
                $loggedIn = true;
            }

            $watched = $this->runYoutubeTasks($ck);

            if ($watched === false) {
                echo FGd['YLW'] . " [AUTH] Session/identity lỗi, đăng nhập lại...\n";
                $loggedIn = false;
                sleep(3);
                continue;
            }

            $this->withdrawIfPossible($ck);

            if ($watched === 0) {
                $this->waitNext();

                if (!$this->isSessionValid($ck)) {
                    echo FGd['YLW'] . " [AUTH] Session hết hạn, đăng nhập lại...\n";
                    $loggedIn = false;
                    sleep(3);
                } else {
                    echo FGd['GRN'] . " [✓] Session hợp lệ, kiểm tra task mới...\n";
                }
            } else {
                echo FGd['CYN'] . " [YOUTUBE] Đã xem {$watched} task, kiểm tra tiếp...\n";
                sleep(2);
            }
        }
    }

})->exec();