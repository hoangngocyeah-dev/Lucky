<?php

return (new class {
    use Base;
    
    private $api;
    private $api_sl;      // tertuyul riêng cho shortlink / hcaptcha login
    private $api_cf;      // xevil cho cloudflare
    private $acc;
    private $banner;
    private array $ctx;
    private array $hcf;
    
    private string $host = 'https://99faucet.com';
    private string $ip = '';
    private string $domain;
    
    private string $mail, $pass;
    private string $uf = '';
    
    private bool $limit = false;
    private bool $claim = true;
    private bool $SLDONE = false;
    private bool $ADDONE = false;
    private bool $BCDONE = false;
    private array $skipped = [];
    private array $headersCF = [];
    private string $cfClearance = '';
    private string $cfUa = '';
    private bool $can_withdraw = true;
    
    private int $withdrawMin = 1;
    private string $tertuyulKey = 'a99dd5e22beff844bb9e503e285245b6';
    
    // Chế độ gọn: tắt toàn bộ debug.
    private function dbg(string $tag, $msg): void { return; }

    // Tắt log chi tiết; chỉ giữ bộ đếm faucet.
    private function quietLog(...$args): void { return; }
    
    private function toHtml($res): string {
        if (is_string($res)) return $res;
        if (is_int($res)) return (string)$res;
        if (is_array($res)) {
            foreach (['html', 'body', 'content', 'response', 'data', 'text'] as $k) {
                if (isset($res[$k]) && is_string($res[$k])) {
                    return $res[$k];
                }
            }
            foreach ($res as $v) {
                if (is_string($v) && strlen($v) > 20) return $v;
                if (is_array($v)) {
                    $nested = $this->toHtml($v);
                    if ($nested !== '') return $nested;
                }
            }
            return '';
        }
        if (is_object($res) && method_exists($res, '__toString')) {
            return (string)$res;
        }
        return '';
    }
    
    private function decodeDeep($val, int $depth = 0) {
        if ($depth > 10) return $val;
        
        if (is_array($val)) {
            $out = [];
            foreach ($val as $k => $v) {
                $out[$k] = $this->decodeDeep($v, $depth + 1);
            }
            return $out;
        }
        
        if (is_string($val)) {
            $trim = trim($val);
            if ($trim === '') return $val;
            
            if ($trim[0] === '{' || $trim[0] === '[' || $trim[0] === '"') {
                $json = json_decode($trim, true);
                if (is_array($json) || (is_string($json) && $json !== $val && $json !== '')) {
                    return $this->decodeDeep($json, $depth + 1);
                }
            }
            
            if (preg_match('/^[A-Za-z0-9+\/_-]+={0,2}$/', $trim) && strlen($trim) > 16) {
                $b64 = strtr($trim, '-_', '+/');
                $pad = strlen($b64) % 4;
                if ($pad) $b64 .= str_repeat('=', 4 - $pad);
                $dec = base64_decode($b64, true);
                if ($dec !== false && $dec !== '' && $dec !== $val && preg_match('/^[\x20-\x7E\r\n\t]+$/', $dec)) {
                    if (str_contains($dec, 'cf_clearance') || str_contains($dec, '{') || str_contains($dec, '"') || str_starts_with($dec, '0.')) {
                        return $this->decodeDeep($dec, $depth + 1);
                    }
                }
            }
            return $val;
        }
        return $val;
    }
    
    private function extractCfCookies($res): array {
        $decoded = $this->decodeDeep($res);
        $all = [];
        $this->collectCookies($decoded, $all);
        $cf = [];
        foreach ($all as $k => $v) {
            $lk = strtolower($k);
            if (str_starts_with($lk, 'cf_') || str_starts_with($lk, '__cf_') || in_array($lk, ['cf_clearance', '__cf_bm', '__cflb', '__cfduid'], true)) {
                $cf[$k] = $v;
            }
        }
        return $cf;
    }
    
    private function collectCookies($val, array &$cookies): void {
        if (is_array($val)) {
            if (isset($val['name'], $val['value']) && is_string($val['name']) && is_string($val['value'])) {
                $cookies[$val['name']] = $val['value'];
            }
            foreach ($val as $v) {
                $this->collectCookies($v, $cookies);
            }
        } elseif (is_string($val)) {
            if (preg_match_all('/(cf_clearance|__cf_bm|cf_chl_2|__cflb)=([^;\s"\']+)/i', $val, $ms, PREG_SET_ORDER)) {
                foreach ($ms as $m) {
                    $cookies[$m[1]] = $m[2];
                }
            }
            if (str_contains($val, '"name"') && str_contains($val, '"value"')) {
                if (preg_match_all('/"name"\s*:\s*"([^"]+)"\s*,\s*"value"\s*:\s*"([^"]+)"/', $val, $ms2, PREG_SET_ORDER)) {
                    foreach ($ms2 as $m) {
                        $cookies[$m[1]] = $m[2];
                    }
                }
            }
        }
    }
    
    private function extractCfClearance($res): ?string {
        $decoded = $this->decodeDeep($res);
        return $this->findCfClearance($decoded);
    }
    
    private function findCfClearance($val): ?string {
        if (is_string($val)) {
            if (preg_match('/cf_clearance=([^;\s"\']+)/i', $val, $m)) return $m[1];
            if (preg_match('/"name"\s*:\s*"cf_clearance"\s*,\s*"value"\s*:\s*"([^"]+)"/i', $val, $m)) return $m[1];
            return null;
        }
        if (is_array($val)) {
            if (isset($val['name'], $val['value'])
                && strtolower((string)$val['name']) === 'cf_clearance'
                && is_string($val['value']) && $val['value'] !== '') {
                return $val['value'];
            }
            foreach (['cf_clearance', 'cfClearance', 'clearance'] as $k) {
                if (!empty($val[$k]) && is_string($val[$k])) {
                    if (preg_match('/cf_clearance=([^;\s"\']+)/i', $val[$k], $m)) return $m[1];
                    return $val[$k];
                }
            }
            foreach ($val as $v) {
                $found = $this->findCfClearance($v);
                if ($found) return $found;
            }
        }
        return null;
    }
    
    private function findUserAgent($val): ?string {
        if (is_array($val)) {
            foreach ($val as $k => $v) {
                if (is_string($k) && strtolower($k) === 'user-agent' && is_string($v)) {
                    $ua = trim(stripslashes($v), "\"'");
                    if (stripos($ua, 'mozilla') !== false) return $ua;
                }
                $found = $this->findUserAgent($v);
                if ($found) return $found;
            }
        } elseif (is_string($val)) {
            if (preg_match('/"user-agent"\s*:\s*"((?:\\\\.|[^"\\\\])+)"/i', $val, $m)) {
                $ua = trim(stripslashes($m[1]), "\"'");
                if (stripos($ua, 'mozilla') !== false) return $ua;
            }
        }
        return null;
    }
    
    private function findAllHeaders($val): array {
        $headers = [];
        if (is_array($val)) {
            if (isset($val['headers']) && is_array($val['headers'])) {
                foreach ($val['headers'] as $k => $v) {
                    if (is_string($k) && is_string($v)) {
                        $headers[$k] = stripslashes($v);
                    }
                }
            }
            foreach ($val as $k => $v) {
                if (is_string($k)) {
                    $lk = strtolower($k);
                    if (preg_match('/^(sec-ch-ua.*|sec-fetch-.*|accept|accept-language|upgrade-insecure-requests|cache-control|pragma)$/', $lk) && is_string($v)) {
                        $headers[$k] = stripslashes($v);
                    }
                }
                $sub = $this->findAllHeaders($v);
                if (!empty($sub)) {
                    $headers = array_merge($headers, $sub);
                }
            }
        } elseif (is_string($val)) {
            if (preg_match_all('/"(sec-ch-ua[^"]*|sec-fetch-[^"]*|accept|accept-language|upgrade-insecure-requests)"\s*:\s*"((?:\\\\.|[^"\\\\])+)"/i', $val, $ms, PREG_SET_ORDER)) {
                foreach ($ms as $m) {
                    $headers[$m[1]] = stripslashes($m[2]);
                }
            }
        }
        return $headers;
    }
    
    private function removeCookieFromJar(string $name): void {
        $jar = Inf::$cookie;
        $this->unsetCookieRecursive($jar, strtolower($name));
        if (is_string($jar)) {
            $jar = preg_replace('/(?:^|;\s*)' . preg_quote($name, '/') . '=[^;]*/i', '', $jar);
            $jar = ltrim($jar, '; ');
        }
        Inf::$cookie = $jar;
    }
    
    private function unsetCookieRecursive(&$jar, string $lname): void {
        if (!is_array($jar)) return;
        foreach ($jar as $k => &$v) {
            if (is_string($k) && strtolower($k) === $lname) {
                unset($jar[$k]);
            } elseif (is_array($v)) {
                $this->unsetCookieRecursive($v, $lname);
            }
        }
    }
    
    private function applyCfHeaders(array $cfHeaders): void {
        if (empty($cfHeaders)) return;
        
        $this->headersCF = array_values(array_filter($this->headersCF, function ($h) use ($cfHeaders) {
            if (!str_contains($h, ':')) return true;
            $k = strtolower(trim(explode(':', $h, 2)[0]));
            if ($k === 'user-agent' || $k === 'cookie') return true;
            foreach ($cfHeaders as $hk => $hv) {
                if (strtolower($hk) === $k) return false;
            }
            return true;
        }));
        
        $existing = [];
        foreach ($this->headersCF as $h) {
            if (str_contains($h, ':')) {
                $existing[strtolower(trim(explode(':', $h, 2)[0]))] = true;
            }
        }
        
        foreach ($cfHeaders as $k => $v) {
            $lk = strtolower($k);
            if (in_array($lk, ['user-agent', 'host', 'cookie', 'content-length', 'content-type'], true)) continue;
            if (isset($existing[$lk])) continue;
            $this->headersCF[] = "{$k}: {$v}";
            $existing[$lk] = true;
        }
        
        $required = [
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7',
            'Sec-Fetch-Dest' => 'document',
            'Sec-Fetch-Mode' => 'navigate',
            'Sec-Fetch-Site' => 'same-origin',
            'Upgrade-Insecure-Requests' => '1',
        ];
        foreach ($required as $k => $v) {
            $lk = strtolower($k);
            if (!isset($existing[$lk])) {
                $this->headersCF[] = "{$k}: {$v}";
                $existing[$lk] = true;
            }
        }
        
        $this->dbg('CF', "Đã đồng bộ headers CF: " . json_encode($this->headersCF));
    }
    
    public function __construct() {
        $this->api_cf = Api::use('xevil', 'lE8rBTi0kppZV9cwczKOsu3xxm75ChGX');
        $other        = Api::use('tertuyul', $this->tertuyulKey);
        
        $this->api_sl = $other;
        
        $this->api = new class($this->api_cf, $other) extends Provider {
            public function __construct(
                private Provider $cf,
                private Provider $other
            ) {
                parent::__construct('router');
            }
            
            protected function get_api($method, array $params) {
                throw new Exception("Direct get_api on router is not supported");
            }
            
            protected function res_api($jobId) {
                throw new Exception("Direct res_api on router is not supported");
            }
            
            public function token($siteKey, $siteUrl, $type, array $extraParams = []) {
                $t = strtolower((string)$type);
                if (in_array($t, ['cft', 'turnstile', 'cf', 'cloudflare'], true)) {
                    return $this->cf->token($siteKey, $siteUrl, $type, $extraParams);
                }
                return $this->other->token($siteKey, $siteUrl, $type, $extraParams);
            }
            
            public function access($siteUrl, $type, array $extraParams = []) {
                $t = strtolower((string)$type);
                if (in_array($t, ['interstitial', 'cft', 'cf', 'cloudflare'], true)) {
                    return $this->cf->access($siteUrl, $type, $extraParams);
                }
                return $this->other->access($siteUrl, $type, $extraParams);
            }
            
            public function base64($img, $type = 'ocr', array $extra = []) {
                return $this->other->base64($img, $type, $extra);
            }
            
            public function atb(array $data) {
                return $this->other->atb($data);
            }
        };
        
        $this->domain = parse_url($this->host, PHP_URL_HOST);
        
        $this->acc = Config::credential(['ua' => fn() => Config::uagent('mobile')], 0, ['mail', 'pass', 'PROXY']);
        putenv("PROXY=" . $this->acc['PROXY']);
        
        Proxy::load();
        Check::Geo();
        
        $this->mail = $this->acc['mail'];
        $this->pass = $this->acc['pass'];
        $this->uf   = substr(hash('sha256', $this->mail . '|' . $this->ip . '|' . $this->acc['ua']), 0, 16);
        
        Inf::setup(
            $this->acc['ua'], 
            Config::cookie($this->mail),
            $this->ip,
            false, 
            $this->mail
        );
        
        $b = $this->banner = Banner::getInstance();
        $b->show();
        $b->task1('ok', $this->mail);
        $b->task2('ok', "site: " . $this->host);
    }

    // ================== LOGIN HCAPTCHA FALLBACK ==================
    
    private function tertuyulHcaptchaDirect(string $sitekey, string $pageurl): ?string {
        if ($sitekey === '') return null;
        
        $post = [
            'key'     => $this->tertuyulKey,
            'method'  => 'hcaptcha',
            'sitekey' => $sitekey,
            'pageurl' => $pageurl,
            'json'    => '1',
        ];
        
        $proxyEnv = getenv('PROXY') ?: ($this->acc['PROXY'] ?? '');
        if (!empty($proxyEnv)) {
            $u = parse_url($proxyEnv);
            if ($u && !empty($u['host']) && !empty($u['port'])) {
                $scheme = strtolower($u['scheme'] ?? 'http');
                $hostPort = "{$u['host']}:{$u['port']}";
                if (!empty($u['user'])) {
                    $hostPort .= ":{$u['user']}:" . ($u['pass'] ?? '');
                }
                $post['proxy'] = $hostPort;
                $post['proxytype'] = $scheme;
            }
        }
        
        $this->dbg('LOGIN-HC', "POST tertuyul in.php method=hcaptcha sitekey=$sitekey");
        
        $raw = $this->httpPost('http://api.tertuyul.my.id/in.php', $post);
        $task = json_decode((string)$raw, true);
        if (($task['status'] ?? 0) != 1) {
            $this->dbg('LOGIN-HC', "in.php fail: " . json_encode($task));
            return null;
        }
        
        $taskId = $task['request'];
        
        for ($i = 0; $i < 30; $i++) {
            sleep(3);
            
            $p2 = [
                'key'    => $this->tertuyulKey,
                'action' => 'get',
                'id'     => $taskId,
                'json'   => '1',
            ];
            
            $raw2 = $this->httpPost('http://api.tertuyul.my.id/res.php', http_build_query($p2));
            $res = json_decode((string)$raw2, true);
            
            if (($res['status'] ?? 0) == 1 && !empty($res['request'])) {
                $token = (string)$res['request'];
                $this->dbg('LOGIN-HC', "Token len=" . strlen($token));
                return $token;
            }
            
            if (($res['request'] ?? '') === 'CAPCHA_NOT_READY') {
                continue;
            }
            
            if (isset($res['status']) && $res['status'] == 0 && ($res['request'] ?? '') !== 'CAPCHA_NOT_READY') {
                $this->dbg('LOGIN-HC', "res.php fail: " . json_encode($res));
                return null;
            }
        }
        
        return null;
    }
    
    private function httpPost(string $url, $data): ?string {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $data,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT        => 45,
            ]);
            $raw = curl_exec($ch);
            $err = curl_error($ch);
            if ($err) $this->dbg('HTTP', "curl err=$err");
            if (PHP_VERSION_ID < 80000) curl_close($ch);
            return is_string($raw) ? $raw : null;
        }
        
        $ctx = stream_context_create([
            'http' => [
                'method'  => 'POST',
                'header'  => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content' => is_array($data) ? http_build_query($data) : $data,
                'timeout' => 45,
            ]
        ]);
        $raw = @file_get_contents($url, false, $ctx);
        return is_string($raw) ? $raw : null;
    }

    public function exec() {
        $skipped = [];
        $lastClaimTime = 0;
        $successfulClaims = 0;
        $claimsSinceWithdraw = 0;
        $withdrawTarget = rand(15, 30);
        
        try {
        login:
            Proxy::load();
            Check::Geo();
        
        while (true) {
            $dash = null;
            $ret = 0; 
            
            $this->dbg('LOGIN', "=== BẮT ĐẦU KIỂM TRA ĐĂNG NHẬP ===");
            
            do {
                $ret++;
                $l = Inf::check("{$this->host}/dashboard", $this->headersCF, '/login', true);
                
                if (!empty($l['ok'])) {
                    $dash = $this->toHtml($l['html'] ?? '');
                    _put('debug_dashboard_ok.html', $dash);
                    $this->dbg('LOGIN', "=> ĐĂNG NHẬP THÀNH CÔNG! len=" . strlen($dash));
                    // Đã tắt log đăng nhập. 
                    _sle(3); _clr();
                    break;
                }
                
                if ($ret >= 10) {
                    $this->quietLog('err', "can't login", 'RETRY LIMIT REACHED, CHECK BROWSER', true);
                }
                
                // Đã tắt log đăng nhập. 
                _sle(3); _clr();
                
                $ua = $this->cfUa ?: Inf::$uagent;
                $_0 = Net::C("{$this->host}/login", 'GET', null, Inf::$cookie, $this->headersCF, "{$this->host}/", $ua, d: true);
                $_0 = $this->toHtml($_0);
                if ($_0 === '' || $_0 === '99') continue;
                
                if ($this->isCloudflareChallenge($_0)) {
                    $this->dbg('LOGIN', 'Phát hiện Cloudflare challenge trên /login; bỏ qua lượt đăng nhập này.');
                    continue;
                }
                if ($_0 === '' || $_0 === '99') continue;
                
                $f = Scraper::payload($_0)[0] ?? null;
                if (!empty($f)) {
                    $pa = $f['payload'];
                    
                    $uf = $pa['uf'] ?? $this->uf;
                    if (empty($uf)) {
                        $uf = Scraper::_jP($_0, '/name=["\']uf["\'][^>]*value=["\']([a-f0-9]{32,64})["\']/i')[1][0] ?? null;
                    }
                    if (empty($uf)) {
                        $uf = $this->uf;
                    }
                    
                    // Giải hCaptcha login bằng Tertuyul
                    $cap = Solve::exec($_0, $this->host, $this->api_sl, $pa);
                    $hToken = '';
                    if (!isset($cap['trouble'])) {
                        $hToken = $cap['h-captcha-response'] ?? $cap['g-recaptcha-response'] ?? '';
                    }
                    
                    // Fallback trực tiếp Tertuyul nếu Solve::exec không trả token
                    if ($hToken === '') {
                        $sitekey = $pa['sitekey'] ?? '';
                        if ($sitekey === '' && preg_match('/data-sitekey=["\']([^"\']+)["\']/i', $_0, $skm)) {
                            $sitekey = $skm[1];
                        }
                        if ($sitekey !== '') {
                            $directToken = $this->tertuyulHcaptchaDirect($sitekey, "{$this->host}/login");
                            if ($directToken !== null && $directToken !== '') {
                                $hToken = $directToken;
                            }
                        }
                    }
                    
                    if ($hToken === '') {
                        $this->dbg('LOGIN', "Không lấy được hCaptcha token, thử lại...");
                        continue;
                    }
                    
                    $cre = [
                        'email'                 => $this->mail,
                        'password'              => $this->pass,
                        'captcha'               => 'hcaptcha',
                        'g-recaptcha-response'  => $hToken,
                        'h-captcha-response'    => $hToken,
                        'ci_csrf_token'         => $pa['ci_csrf_token'] ?? '',
                        'uf'                    => $uf,
                        'utt'                   => TIMEZONE(),
                        'ls'                    => LANGUAGE(),
                    ];
                    
                    $po = array_merge($pa, $cre);
                    $ve = Net::C("{$this->host}/auth/login", 'POST', $po, Inf::$cookie, $this->headersCF, "{$this->host}/login", $ua, d: true);
                    $ve = $this->toHtml($ve);
                    
                    $msg_d = Scraper::_xP($ve, "//div[contains(@class, 'alert-danger')]")[0] ?? null;
                    if (!empty($msg_d)) {
                        if (stripos($msg_d, 'captcha') !== false) continue;
                        $this->quietLog('err', '', $msg_d, 1);
                    }
                }
                
            } while (empty($dash));
            
            $this->can_withdraw = !str_contains($dash, 'confirm your email');
            
            $_bal = $this->extractBalance($dash);
            $this->dbg('DASH', "Số dư: " . var_export($_bal, true));
            if ($_bal !== '') {
                $this->quietLog('', "balance", "$_bal");
            }
            
            $setF = 0;
            if (!$this->limit && $this->claim) {
                if (!empty($lastClaimTime)) {
                    $remain = 200 - (time() - $lastClaimTime);
                    if ($remain > 0) {
                        $remain += rand(5, 15);
                        $this->dbg('FAUCET', "Cooldown còn {$remain}s, chờ trước khi lấy /faucet...");
                        _sle($remain);
                    }
                }
                
                $ret99 = 0; 
                $cfRetry = 0;
                $faucetUrl = "{$this->host}/faucet";
                
                while (true) {
                    Inf::injectCookie(Inf::$cookie, '0', $this->host, 'faucet_link_url_cookie');
                    
                    $ret99++;
                    $this->dbg('FAUCET', "GET $faucetUrl (lần $ret99)...");
                    
                    $ua = $this->cfUa ?: Inf::$uagent;
                    $fauRaw = Net::C($faucetUrl, 'GET', null, Inf::$cookie, $this->headersCF, "{$this->host}/dashboard", $ua, d: true);
                    $fau = $this->toHtml($fauRaw);
                    
                    if ($fau === '99' || $fau === '') {
                        $cfRetry++;
                        $this->dbg('CF', "GET /faucet trả về 99/empty (lần $cfRetry) -> thử handleCF...");
                        if ($cfRetry > 6) {
                            $this->dbg('CF', "Vượt CF quá nhiều lần, quay lại login");
                            goto login;
                        }
                        
                        $solved = $this->toHtml($this->handleCF($faucetUrl, ''));
                        if ($solved !== '' && $solved !== '99' && !$this->isCloudflareChallenge($solved)) {
                            $fau = $solved;
                            $cfRetry = 0;
                        } else {
                            $this->dbg('CF', "handleCF chưa giải được (len=" . strlen($solved) . "), chờ 5s...");
                            _sle(5);
                            continue;
                        }
                    }
                    
                    if ($this->isCloudflareChallenge($fau)) {
                        $cfRetry++;
                        $this->dbg('CF', "Phát hiện Cloudflare challenge (lần $cfRetry).");
                        
                        if ($cfRetry > 6) {
                            $this->dbg('CF', "Vượt CF quá nhiều lần, quay lại login");
                            goto login;
                        }
                        
                        $beforeLen = strlen($fau);
                        $fau = $this->toHtml($this->handleCF($faucetUrl, $fau));
                        $afterLen = strlen($fau);
                        $this->dbg('CF', "Sau checkCF: before=$beforeLen -> after=$afterLen");
                        
                        if ($fau === '' || $fau === '99') {
                            _sle(5);
                            continue;
                        }
                        
                        if ($this->isCloudflareChallenge($fau)) {
                            $this->dbg('CF', "Vẫn còn CF challenge, thử lại sau 5s...");
                            _sle(5);
                            continue;
                        }
                        
                        $cfRetry = 0;
                    }
                    
                    _put('debug_faucet_get.html', $fau);
                    $this->dbg('FAUCET', "GET /faucet OK, len=" . strlen($fau));
                    
                    if (str_contains($fau, '/login') && !str_contains($fau, 'faucet')) {
                        $this->dbg('FAUCET', "Session hết hạn -> quay lại login");
                        continue 2;
                    }
                    
                    if (str_contains($fau, 'Daily limit reached')) {
                        $this->quietLog('err', 'fct', 'Daily limit reached');
                        $this->claim = false;
                        break;
                    }
                    
                    if ($_bal === '') {
                        $_bal = $this->extractBalance($fau);
                        if ($_bal !== '') $this->quietLog('', "balance", "$_bal");
                    }
                    
                    $parsed = $this->parseFaucetPage($fau);
                    $this->dbg('PARSE', $parsed);
                    
                    if (empty($parsed['token'])) {
                        $wait = $this->extractCooldownSeconds($fau);
                        if ($wait <= 0) {
                            $wait = 200;
                        }
                        $wait += rand(5, 15);
                        $this->dbg('FAUCET', "Không tìm thấy token form (cooldown), chờ {$wait}s...");
                        _sle($wait);
                        continue;
                    }
                    
                    // ===== GIẢI ANTIBOT =====
                    $antibotStr = $this->solveAntibotApi($parsed);
                    $this->dbg('ANTIBOT', "antibotlinks => " . var_export($antibotStr, true));
                    
                    if ($antibotStr === '' && (!empty($parsed['antibot_items']) || $parsed['main_src'] !== '')) {
                        $this->dbg('ANTIBOT', "Không giải được antibot, thử lại...");
                        _sle(5);
                        continue;
                    }
                    
                    // ===== GIẢI ICONCAPTCHA FAUCET (width=318) =====
                    try {
                        Inf::injectCookie(Inf::$cookie, 'iconcaptcha', $this->host, 'captcha');
                    } catch (\Throwable $e) {}
                    
                    $wid = $parsed['ic_wid'] ?: $this->genUuid();
                    $icLoad = $this->iconcaptchaLoad($wid, $faucetUrl, 318);
                    $cid = $icLoad['cid'] ?? $this->genUuid();
                    $this->dbg('ICONCAPTCHA', "wid=$wid | cid=$cid | selected=" . (!empty($icLoad['selected']) ? 'YES' : 'NO') . " | raw=" . ($icLoad['raw'] ?? ''));
                    
                    $verifyUrl = "{$this->host}/faucet/verify";
                    $po = [
                        'antibotlinks'   => $antibotStr,
                        'ci_csrf_token'  => $parsed['ci_csrf_token'] ?? '',
                        'token'          => $parsed['token'],
                        'captcha'        => 'iconcaptcha',
                        'ic-rq'          => '1',
                        'ic-wid'         => $wid,
                        'ic-cid'         => $cid,
                        'ic-hp'          => '',
                        'uf'             => $parsed['uf'] ?: $this->uf,
                        'utt'            => TIMEZONE(),
                        'ls'             => LANGUAGE(),
                    ];
                    
                    if (!empty($parsed['hidden'])) {
                        $po = array_merge($parsed['hidden'], $po);
                    }
                    
                    $this->dbg('VERIFY', "POST $verifyUrl payload=" . json_encode($po));
                    
                    $ua = $this->cfUa ?: Inf::$uagent;
                    $claRaw = Net::C($verifyUrl, 'POST', $po, Inf::$cookie, $this->headersCF, $faucetUrl, $ua, d: true);
                    $cla = $this->toHtml($claRaw);
                    
                    if ($cla === '' || $cla === '99') {
                        $this->dbg('VERIFY', "POST verify thất bại (empty/99), thử handleCF...");
                        $cla = $this->toHtml($this->handleCF($verifyUrl, ''));
                        if ($cla === '' || $cla === '99') {
                            continue;
                        }
                    }
                    
                    if ($this->isCloudflareChallenge($cla)) {
                        $cla = $this->toHtml($this->handleCF($verifyUrl, $cla));
                    }
                    
                    _put('debug_faucet_verify.html', $cla);
                    $this->checkATB($this->atbfail, $cla);
                    
                    $mf = Scraper::_jP($cla, "/Swal\.fire\(\{.*?title\s*:\s*(['\"])(.*?)\\1.*?\}\)/s")[2][0]
                        ?? Scraper::_xP($cla, "//div[contains(@class, 'alert-danger')]")[0]
                        ?? Scraper::_xP($cla, "//div[contains(@class, 'alert-success')]")[0]
                        ?? null;
                    
                    $this->dbg('VERIFY', "msg=" . var_export($mf, true) . " | cookie captcha=" . ($this->getCookie('captcha') ?? 'N/A'));
                    
                    $claimed = false;
                    if (!empty($mf)) {
                        $msg = $mf;
                        $stt = (stripos($msg, 'has been added') !== false || stripos($msg, 'success') !== false || stripos($msg, 'claimed') !== false) ? 'ok' : 'err';
                        $this->quietLog($stt, 'fct', $msg);
                        if ($stt === 'ok') {
                            $claimed = true;
                        }
                    } else {
                        if (stripos($cla, 'Claim Left') !== false || $this->getCookie('captcha') === 'iconcaptcha') {
                            $this->quietLog('ok', 'fct', 'Claimed (redirect/cookie)');
                            $claimed = true;
                        }
                    }
                    
                    // ===== LOG FAUCET THÀNH CÔNG =====
                    if ($claimed) {
                        $setF = microtime(true);
                        $lastClaimTime = time();
                        $successfulClaims++;
                        $claimsSinceWithdraw++;

                        $remain  = max(0, $withdrawTarget - $claimsSinceWithdraw);
                        $balText = ($_bal !== '') ? " | Balance: {$_bal}" : '';

                        $line = "Faucet #{$successfulClaims} OK | "
                              . "{$claimsSinceWithdraw}/{$withdrawTarget} "
                              . "(còn {$remain} lượt){$balText}";

                        // Padding đủ dài để xóa ký tự thừa từ dòng trước
                        echo "\r" . str_pad($line, 110, ' ');

                        // Rút khi đạt mốc ngẫu nhiên 15-30 lượt.
                        if ($claimsSinceWithdraw >= $withdrawTarget && $this->can_withdraw) {
                            echo "\n";
                            echo "== Đủ {$withdrawTarget} lượt faucet. Đang thử rút tiền... ==\n";
                            $withdrawOk = $this->tryWithdraw();
                            echo $withdrawOk
                                ? ">> Rút tiền: THÀNH CÔNG.\n"
                                : ">> Rút tiền: THẤT BẠI, tiếp tục faucet.\n";

                            // Reset cho chu kỳ tiếp theo
                            $claimsSinceWithdraw = 0;
                            $withdrawTarget = rand(15, 30);
                            echo "== Chu kỳ mới: cần {$withdrawTarget} lượt faucet để rút tiếp. ==\n";
                        }
                        break;
                    }
                    
                    _sle(10);
                }
            }
            
            // PTC
            $ua = $this->cfUa ?: Inf::$uagent;
            $adsRaw = Net::C("{$this->host}/ptc", 'GET', null, Inf::$cookie, $this->headersCF, "{$this->host}/dashboard", $ua, d: true);
            $ads = $this->toHtml($adsRaw);
            if ($ads !== '' && $ads !== '99') {
                if ($this->isCloudflareChallenge($ads)) {
                    $ads = $this->toHtml($this->handleCF("{$this->host}/ptc", $ads));
                }
                $ptcList = $this->parsePtcAds($ads);
                if ($ptcList['total'] <= 1) $this->ADDONE = true;
            }
            
            // Shortlinks
            if (!$this->SLDONE) {
                $ret99 = 0;
                $up = ['earnow','shortano', 'shortino', 'fc-lc'];
                do {
                    $ret99++;
                    $ua = $this->cfUa ?: Inf::$uagent;
                    $shoRaw = Net::C("{$this->host}/links", 'GET', null, Inf::$cookie, $this->headersCF, "{$this->host}/dashboard", $ua, d: true);
                    $sho = $this->toHtml($shoRaw);
                    if ($sho === '' || $sho === '99') {
                        if ($ret99 >= 5) goto login;
                        _sle(5);
                        continue;
                    }
                    $ret99 = 0;
                    
                    if ($this->isCloudflareChallenge($sho)) {
                        $sho = $this->toHtml($this->handleCF("{$this->host}/links", $sho));
                    }
                    
                    $short = Shortlinks::extract($sho);
                    if (empty($short)) $this->SLDONE = true;
                    
                    $can_process = false; 
                    foreach ($short as $links => [$idd, $lmt]) {
                        if (!Shortlinks::limit($lmt) || isset($skipped[$idd])) continue;
                        $can_process = true;
                        
                        $ud = $this->host.'/links/go/'.$idd;
                        $loc = $this->parseShortL($ud, "{$this->host}/links");
                        if (!$loc) {
                            $skipped[$idd] = true; 
                            continue;
                        }
                        $loc_u = parse_url($loc)['host'] ?? '';
                        $is_bl = false;
                        foreach ($up as $blacklisted) {
                            if (str_contains($loc_u, $blacklisted)) {
                                $skipped[$idd] = true;
                                $is_bl = true;
                                break; 
                            }
                        }
                        if ($is_bl) continue;
                        
                        $start = microtime(true);
                        $bakk = Shortlinks::exec($this->api_sl, $loc);
                        $wait = 130 - (int)(microtime(true) - $start);
                        if (!$bakk) {
                            $skipped[$idd] = true; 
                            continue;
                        }
                        if ($wait > 0) _sle((int)ceil($wait));
                        
                        $retVer = 0;
                        while ($retVer <= 3) {
                            $retVer++;
                            $verRaw = Net::C($bakk, 'GET', null, Inf::$cookie, $this->headersCF, $loc, $ua, d: true);
                            $ver = $this->toHtml($verRaw);
                            if ($ver !== '' && $ver !== '99') {
                                $msh = Scraper::_jP($ver, "/Swal\.fire\(\{.*?title\s*:\s*(['\"])(.*?)\\1.*?\}\)/s");
                                if (!empty($msh[2][0])) $this->quietLog('ok', 'sho', $msh[2][0]);
                                break 3;
                            }
                        }
                    }
                    if (!$can_process) $this->SLDONE = true;
                } while (!$this->SLDONE);
            }
            
            if ($this->SLDONE && $this->ADDONE && !$this->claim) {
                _sle(600);
            }
        }
        } catch (\Throwable $e) {
            echo "\n[FATAL-ERROR] " . $e->getMessage() . "\n";
            echo "File: " . $e->getFile() . ":" . $e->getLine() . "\n";
            echo $e->getTraceAsString() . "\n";
        }
    }
    
    // ================== WITHDRAW ==================
    
    private function parseWithdrawMethods(string $html): array {
        $methods = [];
        if (!preg_match_all('/<input[^>]*name=["\']method["\'][^>]*>/i', $html, $ms, PREG_OFFSET_CAPTURE)) {
            return $methods;
        }
        $tags = $ms[0];
        $total = strlen($html);
        
        foreach ($tags as $idx => $tagInfo) {
            $tag = $tagInfo[0];
            $offset = $tagInfo[1];
            if (!preg_match('/value=["\'](\d+)["\']/i', $tag, $vm)) continue;
            $val = $vm[1];
            
            $start = max(0, $offset - 100);
            if (isset($tags[$idx + 1])) {
                $end = $tags[$idx + 1][1] - 50;
            } else {
                $end = min($total, $offset + 2000);
            }
            if ($end <= $start) {
                $end = min($total, $offset + 2000);
            }
            $chunk = substr($html, $start, $end - $start);
            $text = trim(preg_replace('/\s+/', ' ', strip_tags($chunk)));
            
            $inStock = (stripos($text, 'In Stock') !== false) && (stripos($text, 'Out of Stock') === false);
            $isFaucetpay = (stripos($text, 'Faucetpay') !== false);
            $min = 0;
            if (preg_match('/Minimum\s*:\s*([\d,]+)\s*Coins/i', $text, $mm)) {
                $min = (int)str_replace(',', '', $mm[1]);
            }
            $percent = 100;
            if (preg_match('/(\d+)\s*%/', $text, $pm)) {
                $percent = (int)$pm[1];
            }
            $name = '';
            if (preg_match('/([A-Za-z0-9\s\-]+?)\s*-\s*(Faucetpay|Coinbase|Cwallet|Direct)/i', $text, $nm)) {
                $name = trim($nm[0]);
            }
            
            $methods[] = [
                'id'        => $val,
                'in_stock'  => $inStock && $percent > 0,
                'faucetpay' => $isFaucetpay,
                'min'       => $min,
                'percent'   => $percent,
                'name'      => $name,
                'text'      => substr($text, 0, 180),
            ];
        }
        return $methods;
    }
    
    private function tryWithdraw(): bool {
        if (!$this->can_withdraw) return false;
        
        $this->dbg('WITHDRAW', "=== TỰ ĐỘNG RÚT MAX BALANCE (RANDOM COIN FAUCETPAY, BỎ BTC) ===");
        $withdrawUrl = "{$this->host}/withdraw";
        $ua = $this->cfUa ?: Inf::$uagent;
        
        $resRaw = Net::C($withdrawUrl, 'GET', null, Inf::$cookie, $this->headersCF, "{$this->host}/dashboard", $ua, d: true);
        $html = $this->toHtml($resRaw);
        
        if ($html === '' || $html === '99' || $this->isCloudflareChallenge($html)) {
            $html = $this->toHtml($this->handleCF($withdrawUrl, $html));
        }
        if ($html === '' || $html === '99') {
            $this->dbg('WITHDRAW', "Không GET được /withdraw");
            return false;
        }
        _put('debug_withdraw_get.html', $html);
        
        if (str_contains($html, '/login') && !str_contains($html, 'withdraw')) {
            $this->dbg('WITHDRAW', "Session hết hạn");
            return false;
        }
        
        // 1. Lấy max balance
        $amount = 0;
        if (preg_match('/<input[^>]+name=["\']amount["\'][^>]*value=["\']([^"\']+)["\']/i', $html, $m)) {
            $amount = (int)floor((float)str_replace(',', '', $m[1]));
        }
        if ($amount <= 0) {
            $balStr = $this->extractBalance($html);
            if ($balStr !== '') {
                $amount = (int)floor((float)str_replace(',', '', $balStr));
            }
        }
        if ($amount <= 0) {
            $dashRaw = Net::C("{$this->host}/dashboard", 'GET', null, Inf::$cookie, $this->headersCF, $withdrawUrl, $ua, d: true);
            $dashHtml = $this->toHtml($dashRaw);
            if ($dashHtml !== '' && $dashHtml !== '99') {
                $balStr = $this->extractBalance($dashHtml);
                if ($balStr !== '') {
                    $amount = (int)floor((float)str_replace(',', '', $balStr));
                }
            }
        }
        if ($amount <= 0) {
            if (preg_match('/fa-bitcoin.*?([0-9][0-9,]*(?:\.[0-9]+)?)/is', $html, $m)) {
                $amount = (int)floor((float)str_replace(',', '', $m[1]));
            }
        }
        
        $this->dbg('WITHDRAW', "Max balance amount: $amount");
        if ($amount < $this->withdrawMin) {
            $this->dbg('WITHDRAW', "Số dư $amount < {$this->withdrawMin}, bỏ qua");
            return false;
        }
        
        // 2. CSRF
        $csrf = '';
        if (preg_match('/name=["\']ci_csrf_token["\'][^>]*value=["\']([^"\']*)["\']/i', $html, $m)) {
            $csrf = $m[1];
        }
        
        // 3. Chọn coin FaucetPay NGẪU NHIÊN (BỎ BTC)
        $methods = $this->parseWithdrawMethods($html);
        $this->dbg('WITHDRAW', "Methods parsed: " . json_encode($methods));
        
        // Gom tất cả coin FaucetPay hợp lệ (loại BTC)
        $validCoins = [];
        
        foreach ($methods as $mth) {
            if (!$mth['in_stock'] || $mth['min'] > $amount) continue;
            if (!$mth['faucetpay']) continue;

            $nameLower = strtolower(($mth['name'] ?? '') . ' ' . ($mth['text'] ?? ''));

            if (str_contains($nameLower, 'bitcoin') || preg_match('/\bbtc\b/i', $nameLower)) {
                $this->dbg('WITHDRAW', "Bỏ qua coin BTC: " . ($mth['name'] ?? ''));
                continue;
            }

            $validCoins[] = $mth;
        }

        $chosen = null;
        if (!empty($validCoins)) {
            $chosen = $validCoins[array_rand($validCoins)];
            $this->dbg('WITHDRAW', "Chọn ngẫu nhiên trong " . count($validCoins)
                . " coin FaucetPay (loại BTC): " . ($chosen['name'] ?? ''));
        }

        if (!$chosen) {
            $this->dbg('WITHDRAW', "Không có coin FaucetPay non-BTC khả dụng (in_stock & min <= $amount)");
            return false;
        }
        $this->dbg('WITHDRAW', "Chọn method cuối: " . json_encode($chosen));
        
        // 4. IconCaptcha cho /withdraw (width=298 theo Network)
        try {
            Inf::injectCookie(Inf::$cookie, 'iconcaptcha', $this->host, 'captcha');
        } catch (\Throwable $e) {}
        
        $wid = $this->genUuid();
        $icLoad = $this->iconcaptchaLoad($wid, $withdrawUrl, 298);
        $cid = $icLoad['cid'] ?? $this->genUuid();
        $this->dbg('WITHDRAW', "IconCaptcha wid=$wid cid=$cid selected=" . (!empty($icLoad['selected']) ? 'YES' : 'NO'));
        if (empty($icLoad['selected'])) {
            $this->dbg('WITHDRAW', "IconCaptcha chưa giải xong");
            return false;
        }
        
        // 5. POST /withdraw/withdraw
        $postUrl = "{$this->host}/withdraw/withdraw";
        $po = [
            'method'        => $chosen['id'],
            'amount'        => (string)$amount,
            'wallet'        => $this->mail,
            'ci_csrf_token' => $csrf,
            'captcha'       => 'iconcaptcha',
            'ic-rq'         => '1',
            'ic-wid'        => $wid,
            'ic-cid'        => $cid,
            'ic-hp'         => '',
        ];
        $this->dbg('WITHDRAW', "POST $postUrl payload=" . json_encode($po));
        
        $claRaw = Net::C($postUrl, 'POST', $po, Inf::$cookie, $this->headersCF, $withdrawUrl, $ua, d: true);
        $cla = $this->toHtml($claRaw);
        
        if ($cla === '' || $cla === '99') {
            $cla = $this->toHtml($this->handleCF($postUrl, ''));
        }
        if ($this->isCloudflareChallenge($cla)) {
            $cla = $this->toHtml($this->handleCF($postUrl, $cla));
        }
        _put('debug_withdraw_verify.html', $cla);
        
        $swal = Scraper::_jP($cla, "/Swal\.fire\(\{.*?title\s*:\s*(['\"])(.*?)\\1.*?\}\)/s")[2][0] ?? null;
        $danger = Scraper::_xP($cla, "//div[contains(@class, 'alert-danger')]")[0] ?? null;
        $success = Scraper::_xP($cla, "//div[contains(@class, 'alert-success')]")[0] ?? null;
        
        $mf = $swal ?? $danger ?? $success ?? null;
        $this->dbg('WITHDRAW', "Response msg=" . var_export($mf, true) . " | html_len=" . strlen($cla));
        
        if (!empty($mf)) {
            $msgLower = strtolower($mf);
            $isError = str_contains($msgLower, 'fail')
                || str_contains($msgLower, 'error')
                || str_contains($msgLower, 'invalid')
                || str_contains($msgLower, 'minimum')
                || str_contains($msgLower, 'insufficient')
                || str_contains($msgLower, 'not enough')
                || str_contains($msgLower, 'wrong')
                || str_contains($msgLower, 'limit')
                || str_contains($msgLower, 'captcha')
                || str_contains($msgLower, 'banned')
                || str_contains($msgLower, 'locked');
            
            if ($isError) {
                $this->quietLog('err', 'wd', $mf);
                return false;
            }
            
            $this->quietLog('ok', 'wd', $mf);
            return true;
        }
        
        // Không có message lỗi: kiểm tra redirect /withdraw để tránh báo fail giả
        if ($cla !== '' && (
            stripos($cla, 'Withdrawals') !== false
            || stripos($cla, 'withdraw/withdraw') !== false
            || stripos($cla, 'Withdraw') !== false
            || strlen($cla) > 1000
        )) {
            $this->quietLog('ok', 'wd', 'Withdrawal submitted (redirected)');
            return true;
        }
        
        $checkRaw = Net::C($withdrawUrl, 'GET', null, Inf::$cookie, $this->headersCF, $postUrl, $ua, d: true);
        $checkHtml = $this->toHtml($checkRaw);
        $checkDanger = Scraper::_xP($checkHtml, "//div[contains(@class, 'alert-danger')]")[0] ?? null;
        if (empty($checkDanger)) {
            $this->quietLog('ok', 'wd', 'Withdrawal submitted (confirmed via /withdraw)');
            return true;
        }
        
        $this->quietLog('err', 'wd', $checkDanger);
        return false;
    }
    
    // ================== CLOUDFLARE ==================
    
    private function isCloudflareChallenge($html): bool {
        $html = $this->toHtml($html);
        if ($html === '' || $html === '99') return false;
        
        $l = strtolower($html);
        return str_contains($l, 'cf_chl')
            || str_contains($l, 'just a moment')
            || str_contains($l, 'challenge-platform')
            || str_contains($l, 'cf_chl_opt')
            || str_contains($l, 'window._cf_chl_opt')
            || str_contains($l, 'cdn-cgi/challenge-platform')
            || (str_contains($l, 'cloudflare') && (str_contains($l, 'turnstile') || str_contains($l, 'cf-turnstile')))
            || str_contains($l, 'cf-turnstile');
    }
    
    private function handleCF(string $url, $html): string {
        $html = $this->toHtml($html);
        $this->dbg('CF', "Bắt đầu handleCF cho $url | input len=" . strlen($html));
        
        if (method_exists($this, 'checkCF')) {
            $this->dbg('CF', "Gọi \$this->checkCF() cho $url");
            try {
                $res = $this->checkCF($this->headersCF, $url, $html);
                
                $clearance = $this->extractCfClearance($res);
                if ($clearance) {
                    $this->cfClearance = $clearance;
                    $this->removeCookieFromJar('cf_clearance');
                    Inf::injectCookie(Inf::$cookie, $clearance, $this->host, 'cf_clearance');
                    $this->dbg('CF', "checkCF lấy được cf_clearance=" . substr($clearance, 0, 20) . "...");
                }
                
                $out = $this->toHtml($res);
                $this->dbg('CF', "checkCF xong, len=" . strlen($out) . " | headersCF=" . json_encode($this->headersCF));
                
                if ($out !== '' && $out !== '99' && !$this->isCloudflareChallenge($out)) {
                    return $out;
                }
            } catch (\Throwable $e) {
                $this->dbg('CF', "checkCF lỗi: " . $e->getMessage());
            }
        }
        
        try {
            $proxy = getenv('PROXY') ?: ($this->acc['PROXY'] ?? '');
            $this->dbg('CF', "Fallback access(interstitial) qua router -> xevil | proxy=" . $proxy);
            $res = $this->api->access($url, 'interstitial', [
                'proxy' => $proxy,
            ]);
            
            $decoded = $this->decodeDeep($res);
            
            $cfCookies = $this->extractCfCookies($res);
            $clearance = $cfCookies['cf_clearance'] ?? $this->extractCfClearance($res);
            $xevilUa   = $this->findUserAgent($decoded);
            $cfHeaders = $this->findAllHeaders($decoded);
            
            $this->dbg('CF', "Cookies CF: " . json_encode(array_keys($cfCookies))
                . " | cf_clearance=" . ($clearance ? substr($clearance, 0, 20) . '...' : 'NONE')
                . " | UA=" . var_export($xevilUa, true));
            
            if ($xevilUa) {
                $this->cfUa = $xevilUa;
                Inf::$uagent = $xevilUa;
            }
            
            $this->applyCfHeaders($cfHeaders);
            
            $this->removeCookieFromJar('cf_clearance');
            $this->removeCookieFromJar('__cf_bm');
            
            foreach ($cfCookies as $cname => $cval) {
                try {
                    Inf::injectCookie(Inf::$cookie, $cval, $this->host, $cname);
                } catch (\Throwable $e) {
                    $this->dbg('CF', "inject cookie $cname lỗi: " . $e->getMessage());
                }
            }
            
            if ($clearance) {
                $this->cfClearance = $clearance;
                _sle(2);
                
                $ua = $this->cfUa ?: Inf::$uagent;
                $retryRaw = Net::C($url, 'GET', null, Inf::$cookie, $this->headersCF, $this->host . '/dashboard', $ua, d: true);
                $retry = $this->toHtml($retryRaw);
                $this->dbg('CF', "Retry sau cf_clearance: len=" . strlen($retry) . " | still_challenge=" . ($this->isCloudflareChallenge($retry) ? 'YES' : 'NO'));
                
                if ($retry !== '' && $retry !== '99' && !$this->isCloudflareChallenge($retry)) {
                    return $retry;
                }
                return $retry;
            }
            
            $this->dbg('CF', "Fallback không trích xuất được cf_clearance từ response");
        } catch (\Throwable $e) {
            $this->dbg('CF', "Fallback lỗi: " . $e->getMessage());
        }
        
        return $html;
    }
    
    // ================== ANTIBOT ==================
    
    private function normalizeWordToDigit(string $txt): ?int {
        $wordMap = [
            'zero'=>0,'one'=>1,'two'=>2,'three'=>3,'four'=>4,
            'five'=>5,'six'=>6,'seven'=>7,'eight'=>8,'nine'=>9,'ten'=>10,
            'mot'=>1,'hai'=>2,'ba'=>3,'bon'=>4,'nam'=>5,'sau'=>6,'bay'=>7,'tam'=>8,'chin'=>9,
        ];
        $txt = strtolower(trim($txt));
        $clean = preg_replace('/[^a-z0-9]/', '', $txt);
        if ($clean === '') return null;
        
        if (ctype_digit($clean)) {
            $v = (int)$clean;
            if ($v >= 0 && $v <= 10) return $v;
        }
        if (isset($wordMap[$clean])) return $wordMap[$clean];
        
        foreach ($wordMap as $w => $d) {
            if ($clean === $w || levenshtein($clean, $w) <= 1) return $d;
        }
        return null;
    }
    
    private function downloadImgB64(string $src): ?string {
        if ($src === '') return null;
        if (str_starts_with($src, 'data:image')) {
            $parts = explode(',', $src, 2);
            return $parts[1] ?? null;
        }
        if (str_starts_with($src, '//')) $src = 'https:' . $src;
        $url = str_starts_with($src, 'http') ? $src : $this->host . '/' . ltrim($src, '/');
        $ua = $this->cfUa ?: Inf::$uagent;
        $imgData = Net::C($url, 'GET', null, Inf::$cookie, $this->headersCF, "{$this->host}/faucet", $ua);
        if (is_array($imgData)) {
            $imgData = $imgData['body'] ?? $imgData['content'] ?? $imgData['html'] ?? null;
        }
        if (!is_string($imgData) || $imgData === '' || $imgData === '99') return null;
        if (str_starts_with(trim($imgData), '<')) return null;
        return base64_encode($imgData);
    }
    
    private function preprocessB64(string $b64): ?string {
        $bin = base64_decode($b64, true);
        if ($bin === false || $bin === '') return null;
        $tmpDir = _lib('ocr', $this->host, $this->mail);
        $raw = $tmpDir . '/raw_' . bin2hex(random_bytes(4)) . '.png';
        _put($raw, $bin);
        $pre = pre($raw, 128);
        if ($pre === 300 || !file_exists($pre)) {
            @unlink($raw);
            return null;
        }
        $out = _get($pre);
        @unlink($raw);
        @unlink($pre);
        return ($out !== false && $out !== '') ? base64_encode($out) : null;
    }
    
    private function ocrTesseract(string $imgData, string $whitelist = '', array $psms = [7, 8, 13]): array {
        if ($imgData === '') return [];
        $tmpDir = _lib('ocr', $this->host, $this->mail);
        $raw = $tmpDir . '/raw_' . bin2hex(random_bytes(4)) . '.png';
        _put($raw, $imgData);
        $results = [];
        try {
            foreach ([128, 160, 100] as $th) {
                $pre = pre($raw, $th);
                if ($pre === 300 || !file_exists($pre)) continue;
                foreach ($psms as $psm) {
                    $out = [];
                    $cmd = "tesseract " . escapeshellarg($pre) . " stdout --psm $psm";
                    if ($whitelist !== '') {
                        $cmd .= " -c tessedit_char_whitelist=" . escapeshellarg($whitelist);
                    }
                    $cmd .= " 2>/dev/null";
                    @exec($cmd, $out);
                    $txt = strtolower(preg_replace('/[^a-z0-9]/i', '', implode('', $out)));
                    if ($txt !== '') $results[] = $txt;
                }
                @unlink($pre);
            }
        } finally {
            if (file_exists($raw)) @unlink($raw);
        }
        return array_values(array_unique($results));
    }
    
    private function mapOrderToCodes(string $order, array $items): string {
        $order = trim($order);
        if ($order === '' || empty($items)) return '';
        
        if (preg_match_all('/\+?(\d{3,6})/', $order, $cm) && count($cm[1]) > 0 && !preg_match('/[a-z]/i', $order)) {
            $codes = array_map(fn($it) => preg_replace('/\D/', '', (string)($it['code'] ?? '')), $items);
            $allMatch = true;
            foreach ($cm[1] as $num) {
                if (!in_array($num, $codes, true)) { $allMatch = false; break; }
            }
            if ($allMatch && count($cm[1]) === count($items)) {
                return implode(' ', $cm[1]);
            }
        }
        
        $tokens = [];
        if (preg_match('/[a-z]/i', $order)) {
            $parts = preg_split('/[^a-z0-9]+/i', strtolower($order), -1, PREG_SPLIT_NO_EMPTY);
            $tokens = $parts ?: [];
        } elseif (preg_match('/[,\s;|\-.+]+/', $order)) {
            $parts = preg_split('/[,\s;|\-.+]+/', $order, -1, PREG_SPLIT_NO_EMPTY);
            $tokens = $parts ?: [];
        } else {
            $tokens = str_split($order);
        }
        
        $n = count($items);
        if ($n === 0) return '';
        
        $hasWordDigit = false;
        foreach ($items as $it) {
            if (($it['word_digit'] ?? null) !== null) { $hasWordDigit = true; break; }
        }
        
        $numericTokens = array_filter($tokens, fn($t) => ctype_digit((string)$t));
        $maxTok = $numericTokens ? max(array_map('intval', $numericTokens)) : 0;
        $valueMode = $hasWordDigit || (bool)preg_match('/[a-z]/i', $order) || $maxTok > $n;
        
        $used = [];
        $outCodes = [];
        foreach ($tokens as $tok) {
            $tokStr = (string)$tok;
            $code = null;
            
            if ($valueMode) {
                $d = $this->normalizeWordToDigit($tokStr);
                if ($d !== null) {
                    foreach ($items as $idx => $it) {
                        if (isset($used[$idx])) continue;
                        if (($it['word_digit'] ?? null) === $d) {
                            $code = preg_replace('/\D/', '', (string)$it['code']);
                            $used[$idx] = true;
                            break;
                        }
                    }
                }
            }
            
            if ($code === null && ctype_digit($tokStr)) {
                $idx = (int)$tokStr - 1;
                if (isset($items[$idx]) && !isset($used[$idx])) {
                    $code = preg_replace('/\D/', '', (string)$items[$idx]['code']);
                    $used[$idx] = true;
                } else {
                    $codes = array_map(fn($it) => preg_replace('/\D/', '', (string)($it['code'] ?? '')), $items);
                    $pos = array_search($tokStr, $codes, true);
                    if ($pos !== false && !isset($used[$pos])) {
                        $code = $codes[$pos];
                        $used[$pos] = true;
                    }
                }
            }
            
            if ($code !== null && $code !== '') {
                $outCodes[] = $code;
            } else {
                $this->dbg('ANTIBOT', "Không map được token=$tokStr (valueMode=" . ($valueMode ? '1' : '0') . ")");
            }
        }
        
        return implode(' ', $outCodes);
    }
    
    private function solveAntibotApi(array $parsed): string {
        $items = $parsed['antibot_items'] ?? [];
        $mainSrc = $parsed['main_src'] ?? '';
        
        if (empty($items) || $mainSrc === '') {
            $this->dbg('ANTIBOT', "Thiếu items/mainSrc, items=" . count($items) . " main=$mainSrc");
            return '';
        }
        
        $mainB64 = $this->downloadImgB64($mainSrc);
        if ($mainB64 === null) {
            $this->dbg('ANTIBOT', "Không tải được main image: $mainSrc");
            return '';
        }
        
        $order = $this->tertuyulAntibotDirect($mainB64, $items);
        if ($order !== null && $order !== '') {
            $order = trim($order);
            $this->dbg('ANTIBOT', "tertuyul order=$order");
            
            if (preg_match_all('/(\d{3,6})/', $order, $cm) && count($cm[1]) > 0 && !preg_match('/[a-z]/i', $order)) {
                $codes = array_map(fn($it) => preg_replace('/\D/', '', (string)($it['code'] ?? '')), $items);
                $valid = true;
                foreach ($cm[1] as $num) {
                    if (!in_array($num, $codes, true)) { $valid = false; break; }
                }
                if ($valid && count($cm[1]) === count($items)) {
                    $res = implode(' ', $cm[1]);
                    $this->dbg('ANTIBOT', "antibotlinks (direct digits) => $res");
                    return $res;
                }
            }
            
            $mapped = $this->mapOrderToCodes($order, $items);
            if ($mapped !== '') {
                $this->dbg('ANTIBOT', "antibotlinks (mapped) => $mapped");
                return $mapped;
            }
            
            $fallback = preg_replace('/^Order:\s*/i', '', $order);
            $fallback = trim(str_replace('+', ' ', $fallback));
            if ($fallback !== '') {
                $this->dbg('ANTIBOT', "antibotlinks (raw order) => $fallback");
                return $fallback;
            }
        }
        
        $this->dbg('ANTIBOT', "Direct API thất bại, fallback OCR...");
        $nItems = count($items);
        
        foreach ($items as $idx => &$it) {
            if (($it['word_digit'] ?? null) !== null) continue;
            
            if (!empty($it['alt'])) {
                $d = $this->normalizeWordToDigit($it['alt']);
                if ($d !== null) { $it['word_digit'] = $d; continue; }
            }
            
            if (!empty($it['src']) && !str_starts_with($it['src'], 'data:image')) {
                $path = parse_url($it['src'], PHP_URL_PATH) ?: '';
                $base = pathinfo($path, PATHINFO_FILENAME);
                $d = $this->normalizeWordToDigit($base);
                if ($d !== null) { $it['word_digit'] = $d; continue; }
            }
            
            $b64 = $this->downloadImgB64($it['src'] ?? '');
            if ($b64 !== null) {
                $raw = base64_decode($b64, true);
                if ($raw !== false) {
                    $w = $this->ocrWordTertuyul($raw);
                    $d = $w !== null ? $this->normalizeWordToDigit($w) : null;
                    if ($d !== null) { $it['word_digit'] = $d; continue; }
                    
                    $cands = $this->ocrTesseract($raw, 'abcdefghijklmnopqrstuvwxyz', [7, 8, 13]);
                    foreach ($cands as $cand) {
                        $d = $this->normalizeWordToDigit($cand);
                        if ($d !== null) { $it['word_digit'] = $d; break; }
                    }
                }
            }
            
            $this->dbg('ANTIBOT', "Item #$idx chưa xác định được word_digit: alt=" . var_export($it['alt'] ?? '', true));
        }
        unset($it);
        
        $mainDigits = [];
        $candidates = [];
        
        $mainRaw = base64_decode($mainB64, true);
        if ($mainRaw !== false) {
            $txt = $this->ocrWordTertuyul($mainRaw);
            if ($txt !== null) $candidates[] = $txt;
            
            $localCands = $this->ocrTesseract($mainRaw, '0123456789', [7, 8, 13]);
            foreach ($localCands as $lc) $candidates[] = $lc;
        }
        
        $this->dbg('ANTIBOT-OCR', "main candidates=" . json_encode($candidates));
        
        foreach ($candidates as $cand) {
            $digits = preg_replace('/[^0-9]/', '', $cand);
            if (strlen($digits) === $nItems) {
                $mainDigits = str_split($digits);
                break;
            }
            $tokens = preg_split('/[^a-z0-9]+/i', strtolower($cand), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $mappedDigits = [];
            foreach ($tokens as $tk) {
                $d = $this->normalizeWordToDigit($tk);
                if ($d !== null) $mappedDigits[] = (string)$d;
            }
            if (count($mappedDigits) === $nItems) {
                $mainDigits = $mappedDigits;
                break;
            }
        }
        
        if (empty($mainDigits)) {
            $this->dbg('ANTIBOT', "Không lấy được main order đúng ($nItems số)");
            return '';
        }
        
        $mapped = $this->mapOrderToCodes(implode(' ', $mainDigits), $items);
        $this->dbg('ANTIBOT', "mainOrder=" . implode(' ', $mainDigits) . " => codes=$mapped");
        return $mapped;
    }
    
    private function tertuyulAntibotDirect(string $mainB64, array $items): ?string {
        $post = [
            'key'    => $this->tertuyulKey,
            'method' => 'antibot',
            'main'   => $mainB64,
            'json'   => '1',
        ];
        
        $idx = 0;
        foreach ($items as $it) {
            $idx++;
            $b64 = $this->downloadImgB64($it['src'] ?? '');
            if ($b64 === null) {
                $this->dbg('ANTIBOT-API', "Không lấy được ảnh item #$idx");
                return null;
            }
            $post[(string)$idx] = $b64;
        }
        
        $this->dbg('ANTIBOT-API', "POST in.php method=antibot main + $idx items");
        
        if (function_exists('curl_init')) {
            $ch = curl_init('http://api.tertuyul.my.id/in.php');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $post,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT        => 40,
            ]);
            $raw = curl_exec($ch);
            $err = curl_error($ch);
            if ($err) $this->dbg('ANTIBOT-API', "curl in.php err=$err");
            if (PHP_VERSION_ID < 80000) curl_close($ch);
        } else {
            $boundary = '----WebKitFormBoundary' . bin2hex(random_bytes(8));
            $body = '';
            foreach ($post as $k => $v) {
                $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$k}\"\r\n\r\n{$v}\r\n";
            }
            $body .= "--{$boundary}--\r\n";
            $ctx = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'header' => "Content-Type: multipart/form-data; boundary={$boundary}\r\n",
                    'content' => $body,
                    'timeout' => 40,
                ]
            ]);
            $raw = @file_get_contents('http://api.tertuyul.my.id/in.php', false, $ctx);
        }
        
        $this->dbg('ANTIBOT-API', "in.php raw=" . substr((string)$raw, 0, 300));
        
        $task = json_decode((string)$raw, true);
        if (($task['status'] ?? 0) != 1) {
            $this->dbg('ANTIBOT-API', "in.php fail: " . json_encode($task));
            return null;
        }
        
        $taskId = $task['request'];
        
        for ($i = 0; $i < 20; $i++) {
            sleep(3);
            
            $p2 = [
                'key'    => $this->tertuyulKey,
                'action' => 'get',
                'id'     => $taskId,
                'json'   => '1',
            ];
            
            $raw2 = $this->httpPost('http://api.tertuyul.my.id/res.php', http_build_query($p2));
            $res = json_decode((string)$raw2, true);
            $this->dbg('ANTIBOT-API', "res.php raw=" . substr((string)$raw2, 0, 300));
            
            if (($res['status'] ?? 0) == 1) {
                $order = (string)($res['request'] ?? '');
                $order = preg_replace('/^Order:\s*/i', '', trim($order));
                $this->dbg('ANTIBOT-API', "Order=$order");
                return $order;
            }
            
            if (($res['request'] ?? '') === 'CAPCHA_NOT_READY') {
                continue;
            }
            
            $this->dbg('ANTIBOT-API', "res.php fail: " . json_encode($res));
            return null;
        }
        
        $this->dbg('ANTIBOT-API', "Timeout chờ kết quả antibot");
        return null;
    }
    
    private function ocrWordTertuyul(string $imgData): ?string {
        try {
            $b64 = base64_encode($imgData);
            $res = $this->api->base64($b64, 'ocr');
            $this->dbg('OCR-TERT', "raw=" . json_encode($res));
            
            $txt = null;
            if (is_string($res)) {
                $txt = $res;
            } elseif (is_array($res)) {
                foreach (['text', 'answer', 'solution', 'result', 'data', 'request', 'done'] as $k) {
                    if (!empty($res[$k]) && is_string($res[$k])) { $txt = $res[$k]; break; }
                }
                if (!$txt && !empty($res['data']) && is_array($res['data'])) {
                    foreach (['text', 'answer', 'solution'] as $k) {
                        if (!empty($res['data'][$k]) && is_string($res['data'][$k])) { $txt = $res['data'][$k]; break; }
                    }
                }
            }
            if ($txt) {
                $txt = strtolower(preg_replace('/[^a-z0-9]/i', '', $txt));
                if ($txt !== '') return $txt;
            }
        } catch (\Throwable $e) {
            $this->dbg('OCR-TERT', "Lỗi: " . $e->getMessage());
        }
        return null;
    }
    
    private function ocrWordLocal($imgData): ?string {
        if (empty($imgData)) return null;
        $tmpDir = _lib('ocr', $this->host, $this->mail);
        $raw = $tmpDir . '/raw.png';
        _put($raw, $imgData);
        $words = [];
        try {
            $pre = pre($raw, 128);
            if ($pre === 300 || !file_exists($pre)) return null;
            foreach ([7, 8, 13] as $psm) {
                $out = [];
                @exec("tesseract " . escapeshellarg($pre) . " stdout --psm $psm 2>/dev/null", $out);
                $txt = strtolower(preg_replace('/[^a-z0-9]/i', '', implode('', $out)));
                if ($txt !== '') $words[] = $txt;
            }
            if (file_exists($pre)) @unlink($pre);
        } finally {
            if (file_exists($raw)) @unlink($raw);
        }
        return $words[0] ?? null;
    }
    
    // ================== ICONCAPTCHA ==================
    
    private function parseCoordFromRes($res): ?array {
        if (is_string($res)) {
            $trim = trim($res);
            if ($trim === '') return null;
            $j = json_decode($trim, true);
            if (is_array($j)) {
                $res = $j;
            } else {
                if (preg_match('/x\s*=\s*(-?\d+)\s*,\s*y\s*=\s*(-?\d+)(?:\s*,\s*w\s*=\s*(\d+))?/i', $trim, $m)) {
                    return ['x' => (int)$m[1], 'y' => (int)$m[2], 'width' => (int)($m[3] ?? 318)];
                }
                if (preg_match('/(-?\d+)\s*[,;xX:\s]\s*(-?\d+)/', $trim, $m)) {
                    return ['x' => (int)$m[1], 'y' => (int)$m[2], 'width' => 318];
                }
                return null;
            }
        }
        if (is_array($res)) {
            foreach (['done','text','answer','result','request','data','solution'] as $k) {
                if (!empty($res[$k])) {
                    $c = $this->parseCoordFromRes($res[$k]);
                    if ($c) return $c;
                }
            }
            if (isset($res['x'], $res['y'])) {
                return [
                    'x' => (int)$res['x'],
                    'y' => (int)$res['y'],
                    'width' => (int)($res['width'] ?? 318),
                ];
            }
        }
        return null;
    }
    
    // ===== RSCAPTCHA / ICONCAPTCHA SOLVER: ƯU TIÊN XEVIL, FALLBACK TERTUYUL =====
    private function solveIconCaptchaCoord(string $imgB64): ?array {
        // Danh sách type gửi cho Xevil (thử lần lượt đến khi có tọa độ).
        $xevilTypes = ['rs_icon', 'icon_up', 'onlyfaucet_click', 'iconorder', 'base64'];
        
        foreach ($xevilTypes as $type) {
            try {
                $res = $this->api_cf->base64($imgB64, $type);
                $this->dbg('ICONCAPTCHA-XEVIL', "type=$type raw=" . json_encode($res));
                
                $coord = $this->parseCoordFromRes($res);
                if ($coord) {
                    $this->dbg('ICONCAPTCHA-XEVIL', "Đã giải thành công với type=$type");
                    return $coord;
                }
            } catch (\Throwable $e) {
                $this->dbg('ICONCAPTCHA-XEVIL', "type=$type lỗi: " . $e->getMessage());
            }
        }
        
        // Fallback: nếu Xevil thất bại, thử lại với tertuyul như cũ.
        $this->dbg('ICONCAPTCHA', "Xevil thất bại, fallback sang tertuyul...");
        $types = ['rs_icon', 'icon_up', 'onlyfaucet_click', 'iconorder'];
        foreach ($types as $type) {
            try {
                $res = $this->api->base64($imgB64, $type);
                $this->dbg('ICONCAPTCHA-TERT', "type=$type raw=" . json_encode($res));
                
                $coord = $this->parseCoordFromRes($res);
                if ($coord) {
                    return $coord;
                }
            } catch (\Throwable $e) {
                $this->dbg('ICONCAPTCHA-TERT', "type=$type lỗi: " . $e->getMessage());
            }
        }
        
        return null;
    }
    
    private function decodeIconLoad($res): mixed {
        $trim = trim((string)$this->toHtml($res));
        if ($trim === '' || $trim === '99') return null;
        
        if (preg_match('/^[A-Za-z0-9+\/_-]+={0,2}$/', $trim)) {
            $b64 = strtr($trim, '-_', '+/');
            $pad = strlen($b64) % 4;
            if ($pad) $b64 .= str_repeat('=', 4 - $pad);
            $dec = base64_decode($b64, true);
            if ($dec !== false && $dec !== '') {
                $j = json_decode($dec, true);
                if (is_array($j)) return $j;
                return $dec;
            }
        }
        
        $j = json_decode($trim, true);
        if (is_array($j)) return $j;
        
        return $trim;
    }
    
    private function findImageInResponse($res): ?string {
        if (is_string($res)) {
            $trim = trim($res);
            if (str_starts_with($trim, 'data:image')) return explode(',', $trim, 2)[1] ?? null;
            if (preg_match('/^[A-Za-z0-9+\/]{200,}={0,2}$/', $trim)) return $trim;
            $j = json_decode($trim, true);
            if (is_array($j)) return $this->findImageInResponse($j);
            return null;
        }
        if (is_array($res)) {
            foreach (['image', 'img', 'challenge_image', 'result_image', 'solution_image', 'background', 'challenge'] as $k) {
                if (!empty($res[$k])) {
                    $found = $this->findImageInResponse($res[$k]);
                    if ($found) return $found;
                }
            }
            foreach ($res as $v) {
                $found = $this->findImageInResponse($v);
                if ($found) return $found;
            }
        }
        return null;
    }
    
    private function iconcaptchaLoad(string $wid, string $referer, int $widgetWidth = 318): array {
        $now = (int)(microtime(true) * 1000);
        $initSent = $now - rand(20000, 60000);
        
        $payloadJson = json_encode([
            'widgetId' => $wid,
            'action' => 'LOAD',
            'theme' => 'light',
            'timestamp' => $now,
            'initTimestamp' => $initSent,
        ]);
        $payload = base64_encode($payloadJson);
        
        $boundary = '----WebKitFormBoundary' . bin2hex(random_bytes(8));
        $body = "--{$boundary}\r\n"
              . "Content-Disposition: form-data; name=\"payload\"\r\n\r\n"
              . "{$payload}\r\n"
              . "--{$boundary}--\r\n";
        
        $headers = array_merge($this->headersCF, [
            "Content-Type: multipart/form-data; boundary={$boundary}",
            "X-Requested-With: XMLHttpRequest",
            "Origin: {$this->host}",
            "Referer: {$referer}",
        ]);
        
        $ua = $this->cfUa ?: Inf::$uagent;
        $res = Net::C("{$this->host}/iconcaptcha", 'POST', $body, Inf::$cookie, $headers, $referer, $ua, d: true);
        $res = $this->toHtml($res);
        
        if (is_string($res)) _put('debug_iconcaptcha_load.json', $res);
        $this->dbg('ICONCAPTCHA', "LOAD raw len=" . strlen((string)$res));
        
        $decoded = $this->decodeIconLoad($res);
        
        $challengeId = null;
        $cid = null;
        $imgB64 = null;
        
        if (is_array($decoded)) {
            foreach (['challengeId', 'challenge_id', 'identifier', 'id'] as $k) {
                if (!empty($decoded[$k]) && is_string($decoded[$k])) {
                    $challengeId = $decoded[$k];
                    $cid = $decoded[$k];
                    break;
                }
            }
            if (!$challengeId && !empty($decoded['challenge']) && is_array($decoded['challenge'])) {
                foreach (['challengeId', 'challenge_id', 'identifier', 'id'] as $k) {
                    if (!empty($decoded['challenge'][$k]) && is_string($decoded['challenge'][$k])) {
                        $challengeId = $decoded['challenge'][$k];
                        $cid = $challengeId;
                        break;
                    }
                }
            }
            if (!$challengeId && !empty($decoded['cid']) && is_string($decoded['cid'])) {
                $cid = $decoded['cid'];
                $challengeId = $cid;
            }
            
            if (!empty($decoded['initTimestamp'])) {
                $initSent = (int)$decoded['initTimestamp'];
            }
            
            $imgB64 = $this->findImageInResponse($decoded);
        } elseif (is_string($decoded)) {
            if (preg_match('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $decoded, $m)) {
                $challengeId = $m[0];
                $cid = $m[0];
            }
            if (preg_match('/^[A-Za-z0-9+\/]{200,}={0,2}$/', trim($decoded))) {
                $imgB64 = trim($decoded);
            }
        }
        
        if (!$challengeId && is_string($res)
            && preg_match('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $res, $m)) {
            $challengeId = $m[0];
            $cid = $m[0];
        }
        
        $this->dbg('ICONCAPTCHA', "cid=" . var_export($cid, true)
            . " challengeId=" . var_export($challengeId, true)
            . " img=" . ($imgB64 ? 'len=' . strlen($imgB64) : 'NULL'));
        
        $selected = false;
        if ($imgB64 && $challengeId) {
            $coord = $this->solveIconCaptchaCoord($imgB64);
            if ($coord) {
                $x = (int)$coord['x'];
                $y = (int)$coord['y'];
                $w = $widgetWidth;
                
                $this->dbg('ICONCAPTCHA', "SELECTION x=$x y=$y width=$w challengeId=$challengeId");
                
                $selPayload = base64_encode(json_encode([
                    'widgetId' => $wid,
                    'challengeId' => $challengeId,
                    'action' => 'SELECTION',
                    'x' => $x,
                    'y' => $y,
                    'width' => $w,
                    'timestamp' => (int)(microtime(true) * 1000),
                    'initTimestamp' => $initSent,
                ]));
                
                $sBody = "--{$boundary}\r\n"
                       . "Content-Disposition: form-data; name=\"payload\"\r\n\r\n"
                       . "{$selPayload}\r\n"
                       . "--{$boundary}--\r\n";
                
                $sHeaders = array_merge($this->headersCF, [
                    "Content-Type: multipart/form-data; boundary={$boundary}",
                    "X-Requested-With: XMLHttpRequest",
                    "Origin: {$this->host}",
                    "Referer: {$referer}",
                ]);
                
                $sRes = Net::C("{$this->host}/iconcaptcha", 'POST', $sBody, Inf::$cookie, $sHeaders, $referer, $ua, d: true);
                $sRes = $this->toHtml($sRes);
                
                $sDecoded = $this->decodeIconLoad($sRes);
                $this->dbg('ICONCAPTCHA', "SELECTION decoded=" . json_encode($sDecoded));
                
                $selected = true;
            } else {
                $this->dbg('ICONCAPTCHA', "Solver không trả được tọa độ");
            }
        }
        
        return [
            'cid' => $cid,
            'challengeId' => $challengeId,
            'selected' => $selected,
            'raw' => is_string($res) ? substr($res, 0, 200) : '',
        ];
    }
    
    // ================== PARSERS ==================
    
    private function extractCooldownSeconds(string $html): int {
        if ($html === '') return 0;
        
        if (preg_match_all('/(\d{1,2})\s*:\s*(\d{2})/', $html, $ms, PREG_SET_ORDER)) {
            $candidates = [];
            foreach ($ms as $m) {
                $sec = (int)$m[1] * 60 + (int)$m[2];
                if ($sec >= 30 && $sec <= 3600) $candidates[] = $sec;
            }
            if (!empty($candidates)) {
                return max($candidates);
            }
        }
        
        if (preg_match('/(?:data-(?:timer|time|countdown|seconds|cooldown)|(?:var|let|const)\s+(?:timer|countdown|cooldown|wait|time|seconds))\s*[:=]\s*["\']?(\d{2,4})/i', $html, $m)) {
            $sec = (int)$m[1];
            if ($sec >= 30 && $sec <= 3600) return $sec;
        }
        
        if (preg_match('/(?:cooldown|wait|next\s+claim|claim\s+in|remaining)\D{0,20}(\d{2,4})\s*(?:s|sec|seconds)?/i', $html, $m)) {
            $sec = (int)$m[1];
            if ($sec >= 30 && $sec <= 3600) return $sec;
        }
        
        return 0;
    }
    
    private function extractBalance(string $html): string {
        $patterns = [
            "/<i[^>]*class=[\"'][^\"']*fa-bitcoin[^\"']*[\"'][^>]*>.*?([0-9][0-9,]*(?:\.[0-9]+)?)/is",
            "/class=[\"'][^\"']*balance[^\"']*[\"'][^>]*>.*?([0-9][0-9,]*(?:\.[0-9]+)?)/is",
            "/(?:Balance|Coins)\s*[:\-]?\s*([0-9][0-9,]*(?:\.[0-9]+)?)/i",
        ];
        foreach ($patterns as $p) {
            if (preg_match($p, $html, $m)) return trim($m[1]);
        }
        return '';
    }
    
    private function parseFaucetPage(string $html): array {
        $res = [
            'token' => '',
            'uf' => '',
            'ci_csrf_token' => '',
            'ic_wid' => '',
            'main_src' => '',
            'antibot_order' => [],
            'antibot_items' => [],
            'antibot_value' => '',
            'hidden' => [],
        ];
        
        if (preg_match('/name=["\']token["\'][^>]*value=["\']([^"\']+)["\']/i', $html, $m)) $res['token'] = $m[1];
        if (preg_match('/name=["\']uf["\'][^>]*value=["\']([a-f0-9]{8,64})["\']/i', $html, $m)) $res['uf'] = $m[1];
        if (preg_match('/name=["\']ci_csrf_token["\'][^>]*value=["\']([^"\']*)["\']/i', $html, $m)) $res['ci_csrf_token'] = $m[1];
        
        if (empty($res['token']) && preg_match('/token\s*[:=]\s*["\']([A-Za-z0-9_\-]{10,})["\']/i', $html, $m)) $res['token'] = $m[1];
        if (empty($res['uf']) && preg_match('/uf\s*[:=]\s*["\']([a-f0-9]{8,64})["\']/i', $html, $m)) $res['uf'] = $m[1];
        
        if (preg_match_all('/<input[^>]+type=["\']hidden["\'][^>]*>/i', $html, $hs)) {
            foreach ($hs[0] as $tag) {
                if (preg_match('/name=["\']([^"\']+)["\'][^>]*value=["\']([^"\']*)["\']/i', $tag, $nm)) {
                    $res['hidden'][$nm[1]] = $nm[2];
                }
            }
        }
        
        if (preg_match('/following\s+order.*?<img[^>]+src=["\']([^"\']+)["\']/is', $html, $m)) {
            $res['main_src'] = $m[1];
        } elseif (preg_match('/alert-warning[^>]*>.*?<img[^>]+src=["\']([^"\']+)["\']/is', $html, $m)) {
            $res['main_src'] = $m[1];
        } elseif (preg_match('/<img[^>]+(?:class|id)=["\'][^"\']*(?:antibot|main|order)[^"\']*["\'][^>]+src=["\']([^"\']+)["\']/i', $html, $m)) {
            $res['main_src'] = $m[1];
        }
        
        if (preg_match('/var\s+ablinks\s*=\s*(\[.*?\])\s*(?:;|<\/script>)/is', $html, $m)) {
            $rawArr = $m[1];
            $decodedArr = json_decode($rawArr, true);
            
            $parseItems = function ($itemHtml) use (&$res) {
                if (!is_string($itemHtml)) return;
                $rel = '';
                $src = '';
                $alt = '';
                
                if (preg_match('/rel=["\']([+\d]+)["\']/i', $itemHtml, $cm)) {
                    $rel = preg_replace('/\D/', '', $cm[1]);
                }
                if (preg_match('/<img[^>]+src=["\']([^"\']+)["\']/i', $itemHtml, $sm)) {
                    $src = html_entity_decode(stripslashes($sm[1]), ENT_QUOTES);
                }
                if (preg_match('/(?:alt|title)=["\']([^"\']+)["\']/i', $itemHtml, $am)) {
                    $alt = html_entity_decode(stripslashes($am[1]), ENT_QUOTES);
                }
                
                if ($rel !== '' && $src !== '') {
                    $res['antibot_items'][] = [
                        'code' => $rel,
                        'src' => $src,
                        'alt' => $alt,
                        'word_digit' => null,
                    ];
                }
            };
            
            if (is_array($decodedArr)) {
                foreach ($decodedArr as $itemHtml) {
                    $parseItems($itemHtml);
                }
            } else {
                if (preg_match_all('/rel=\\\\?["\']([+\d]+)\\\\?["\'][^>]*>.*?<img[^>]+src=\\\\?["\']([^"\']+)\\\\?["\']/is', $rawArr, $ms, PREG_SET_ORDER)) {
                    foreach ($ms as $mm) {
                        $rel = preg_replace('/\D/', '', $mm[1]);
                        if ($rel !== '') {
                            $res['antibot_items'][] = [
                                'code' => $rel,
                                'src' => html_entity_decode(stripslashes($mm[2]), ENT_QUOTES),
                                'alt' => '',
                                'word_digit' => null,
                            ];
                        }
                    }
                }
            }
        }
        
        if (empty($res['antibot_items']) &&
            preg_match_all('/rel=\\\\?["\']([+\d]+)\\\\?["\'][^>]*>.*?<img[^>]+src=\\\\?["\']([^"\']+)\\\\?["\']/is', $html, $ms, PREG_SET_ORDER)) {
            foreach ($ms as $mm) {
                $rel = preg_replace('/\D/', '', $mm[1]);
                if ($rel !== '') {
                    $res['antibot_items'][] = [
                        'code' => $rel,
                        'src' => html_entity_decode(stripslashes($mm[2]), ENT_QUOTES),
                        'alt' => '',
                        'word_digit' => null,
                    ];
                }
            }
        }
        
        return $res;
    }
    
    private function genUuid(): string {
        $d = random_bytes(16);
        $d[6] = chr(ord($d[6]) & 0x0f | 0x40);
        $d[8] = chr(ord($d[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
    }
    
    private function getCookie(string $name): ?string {
        if (is_array(Inf::$cookie)) return Inf::$cookie[$name] ?? null;
        if (is_string(Inf::$cookie) && preg_match('/' . preg_quote($name, '/') . '=([^;]+)/', Inf::$cookie, $m)) {
            return $m[1];
        }
        return null;
    }
    
    private function parseShortL($ud, $sl, $po = null) {
        $getLok = 0;
        $ua = $this->cfUa ?: Inf::$uagent;
        while ($getLok <= 3) {
            $getLok++;
            $lokRaw = Net::C($ud, 'POST', $po, Inf::$cookie, $this->headersCF, $sl, $ua, d: true);
            $lok = $this->toHtml($lokRaw);
            if ($lok !== '' && $lok !== '99') {
                return Scraper::_pP($lok, 'location.href')[0] ?? null;
            }
        }
        return null;
    }
    
    private function parsePtcAds($html) {
        $html = $this->toHtml($html);
        $host = $this->host;
        if (empty($html) || $html === '99') return ['total' => 0, 'local' => [], 'bctt' => [], 'owme' => [], 'external' => []];
        $xp = Scraper::dom($html);
        if (!$xp) return ['total' => 0, 'local' => [], 'bctt' => [], 'owme' => [], 'external' => []];
        $result = ['local' => [], 'bctt' => [], 'owme' => [], 'external' => []];
        $host = str_replace('www.', '', parse_url($host, PHP_URL_HOST) ?: $host);
        $baseUrl = (parse_url($host, PHP_URL_SCHEME) ? $host : 'https://' . $host);
        $baseUrl = rtrim($baseUrl, '/');
        foreach ($xp->query("//div[contains(@class,'ptc_cards')]") as $card) {
            $btn = $xp->query(".//button/@onclick", $card);
            if ($btn->length === 0) continue;
            preg_match("/(?:window\.location\s*=\s*|window\.open\s*\(\s*|location\.href=')'([^']+)'/", $btn->item(0)->value, $m);
            if (empty($m[1])) continue;
            $url = $m[1];
            if (strpos($url, 'http') !== 0 && strpos($url, '//') !== 0) {
                $url = (strpos($url, '/') === 0) ? $baseUrl . $url : $baseUrl . '/' . $url;
            } elseif (strpos($url, '//') === 0) {
                $url = 'https:' . $url;
            }
            $timer = 5;
            $spans = $xp->query(".//span", $card);
            foreach ($spans as $span) {
                $text = trim($span->textContent);
                if (preg_match('/(\d+)\s*s/', $text, $tm)) { $timer = (int)$tm[1]; break; }
            }
            $uHost = str_replace('www.', '', parse_url($url, PHP_URL_HOST) ?: '');
            if ($uHost === $host) $result['local'][] = [$url, $timer];
            elseif (strpos($url, 'bitcotasks.com') !== false) $result['bctt'][] = [$url, $timer];
            else $result['external'][] = [$url, $timer];
        }
        $result['total'] = count($result['local']) + count($result['bctt']) + count($result['owme']) + count($result['external']);
        return $result;
    }
    
})->exec();


function pre($in_put, $threshold = 128) {
    $put_in = dirname($in_put) . DIRECTORY_SEPARATOR . 'pre_' . basename($in_put);
    $img = @imagecreatefromstring(_get($in_put));
    if (!$img) return 300;
    $width  = imagesx($img);
    $height = imagesy($img);
    $scale = 3;
    $newWidth  = $width * $scale;
    $newHeight = $height * $scale;
    $clean = imagecreatetruecolor($newWidth, $newHeight);
    imagecopyresampled($clean, $img, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
    imagefilter($clean, IMG_FILTER_GRAYSCALE);
    imagefilter($clean, IMG_FILTER_CONTRAST, 40); 
    for ($y = 0; $y < $newHeight; $y++) {
        for ($x = 0; $x < $newWidth; $x++) {
            $rgb = imagecolorat($clean, $x, $y);
            $r = ($rgb >> 16) & 0xFF;
            if ($r < $threshold) {
                $color = imagecolorallocate($clean, 0, 0, 0);
            } else {
                $color = imagecolorallocate($clean, 255, 255, 255);
            }
            imagesetpixel($clean, $x, $y, $color);
        }
    }
    $topLeft = imagecolorat($clean, 0, 0);
    if (($topLeft & 0xFF) < 128) imagefilter($clean, IMG_FILTER_NEGATE);
    imagepng($clean, $put_in);
    @imagedestroy($img);
    return $put_in;
}