<?php

return (new class {
    
    use Base, Mimic;
    
    private $api;
    private $acc;
    private $banner;
    private array $ctx;
    private array $hcf;
    
    private string $host = 'https://earncryptowrs.in';
    private string $r = '';
    private string $ip = '';
    private string $domain;
    
    private string $mail, $pass;
    
    // ===== CẤU HÌNH YOUTUBE =====
    private bool $TEST_YOUTUBE_ONLY = false; 
    private array $manualTaskIds = []; 
    
    private int $startupTasksMin = 2;
    private int $startupTasksMax = 3;
    private int $resetTasksMin = 1;
    private int $resetTasksMax = 2;
    // =================================

    private array $coinQueue = ['ltc', 'doge', 'trx', 'usdt', 'sol', 'bnb', 'zec', 'dash', 'bch', 'xrp', 'ada', 'xlm', 'xmr', 'pepe', 'flt', 'fey', 'usdc', 'pol', 'trump', 'dgb'];
    private int $currentCoinIndex = 0;
    
    private string $xevilHost    = 'http://127.0.0.1:8191';
    private string $xevilKey     = 'lE8rBTi0kppZV9cwczKOsu3xxm75ChGX';
    private int    $xevilTimeout = 180;
    private bool   $useXevil     = true;
    
    private bool $claim = true;
    private bool $SLDONE = true;
    private bool $ADDONE = false;
    private array $headersCF = [];
    
    public function __construct() {
        $this->api = onKeys();
        $this->domain = parse_url($this->host, PHP_URL_HOST);
        
        $this->acc = Config::credential(['ua' => fn() => Config::uagent('nolinux')], false, ['login', 'PROXY']);
        putenv("PROXY=" . $this->acc['PROXY']);
        
        Proxy::load();
        Check::Geo();
        
        $this->mail = $this->acc['login'];
        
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
    
    private function getFaucetCount($html) {
        $text = preg_replace('/<[^>]+>/', ' ', $html);
        $text = preg_replace('/\s+/', ' ', $text);
        
        if (preg_match('/(\d+)\s*\/\s*100/i', $text, $m)) {
            return (int)$m[1];
        }
        return 0;
    }

    public function exec() {
        $claimed = 0;
        $serverRejectCount = 0; // Biến đếm số lần Server từ chối (báo sai captcha/session)
        
        $this->headersCF = inf::Nethead(array_merge($this->headersCF, $this->adcookie()));
        
        // CHẠY YOUTUBE LÚC KHỞI ĐỘNG
        echo "\n" . FGd['YLW'] . " [STARTUP] Bắt đầu làm YouTube ngẫu nhiên ({$this->startupTasksMin}-{$this->startupTasksMax} task)..." . "\033[0m\n";
        $this->executeYouTubeTasks($this->startupTasksMin, $this->startupTasksMax);
        echo "\n" . FGd['GRN'] . " [STARTUP] Đã xử lý xong YouTube. Bắt đầu vào cày Faucet..." . "\033[0m\n";
        _sle(3);

        login:
            Proxy::load();
            Check::Geo();
        
        $this->generateFingerprint($this->acc['ua']);
        
        if ($this->TEST_YOUTUBE_ONLY) {
            echo "\n" . FGd['YLW'] . " [TEST MODE] Đang chạy thử nghiệm tính năng YouTube..." . "\033[0m\n";
            $this->executeYouTubeTasks(1, 1); // Chỉ chạy 1 lần test
            echo "\n" . FGd['YLW'] . " [TEST MODE] Hoàn tất 1 vòng. Chờ 30s để chạy lại..." . "\033[0m\n";
            _sle(30);
            goto login;
        }

        while (true) {
            $targetCoin = $this->coinQueue[$this->currentCoinIndex] ?? 'ltc';
            $dash = null;
            $ret = 0;
            
            do {
                $ret++;
                $l = Inf::check("{$this->host}/app/dashboard", $this->headersCF, '/app/auth/validation');
                
                if ($l['ok']) {
                    $dash = $l['html'];
                    logx('Info', "logged in", false); 
                    _sle(1); _clr();
                    break;
                }
                
                if ($ret >= 10) $this->logger('err', "can't login", 'RETRY LIMIT REACHED, CHECK BROWSER', true);
                
                Logger::X('err', "logging in", false); 
                _sle(3); _clr();
                $po = null;
                
                $_0 = Net::X($this->host.$this->r, 'GET', null, Inf::$cookie, $this->headersCF, '', Inf::$uagent, d: true);
                $_0 = $this->checkCF($this->headersCF, $this->host, $_0);
                
                if (!empty($_0) && $_0 !== 99) {
                    $f = Scraper::payload($_0)[0] ?? null;
                    
                    if (!empty($f)) {
                        $pa = $f['payload'];
                        $cre = [
                            'uid' => md5($this->mail),
                            'dv' => $this->__dv(),
                            'wallet' => $this->mail
                        ];
                        
                        $cap = null;
                        if ($this->useXevil && (($pa['captcha'] ?? '') !== 'mcaptcha')) {
                            $cap = $this->xevilSolve($_0, $this->host . $this->r, $pa);
                        }
                        if (empty($cap) || !is_array($cap)) {
                            $cap = Solve::exec($_0, $this->host, $this->api, $pa);
                        }
                        if (!is_array($cap) || isset($cap['trouble'])) continue;
                        
                        $po = array_merge($pa, $cap, $cre);
                        if (empty($po['private_ip'])) $po['private_ip'] = $this->get_PrivateIP();
                    }
                }
                
                if ($po) {
                    $ve = Net::X($f['url'], 'POST', $po, Inf::$cookie, $this->headersCF, $this->host.$this->r, Inf::$uagent);
                }
                
            } while (empty($dash));
            
            $_fa_all = Scraper::_xP($dash, "//div[contains(@class,'gx-group')][.//span[normalize-space()='Faucets']]/div[contains(@class,'gx-sub')]/a/@href");
            
            $_fa = [];
            foreach ($_fa_all as $fa_url) {
                if (str_contains(strtolower($fa_url), strtolower($targetCoin))) {
                    $_fa[] = $fa_url;
                    break; 
                }
            }
            
            if (empty($_fa)) {
                echo FGd['RED'] . " [HỆ THỐNG] Không tìm thấy Faucet {$targetCoin} trên Dashboard. Chuyển sang coin tiếp theo..." . "\033[0m\n";
                $this->currentCoinIndex++;
                if ($this->currentCoinIndex >= count($this->coinQueue)) $this->currentCoinIndex = 0;
                _sle(1);
                goto login;
            }

            if ($this->claim) {
                $fa = $_fa[0]; 
                $_c = basename(parse_url($fa)['path']);
                
                faucet_loop:
                
                $startFaucet = microtime(true); 
                $failedCaptcha = 0;
                
                $ret99 = 0;
                while (true) {
                    $ret99++;
                    $fau = Net::C($fa, 'GET', null, Inf::$cookie, $this->headersCF, $this->host, Inf::$uagent, d: true);
                    
                    if ($fau === 99) {
                        if ($ret99 >= 5) goto login;
                        continue;
                    }
                    $ret99 = 0;
                    
                    $fau = $this->checkCF($this->headersCF, $fa, $fau);
                    _put('fau.html', $fau);

                    if (preg_match('/Unlock in:\s*(?:<[^>]+>)*\s*(\d+):(\d+)/i', $fau, $m_lock)) {
                        $minutes = (int)$m_lock[1];
                        $seconds = (int)$m_lock[2];
                        $totalWait = ($minutes * 60) + $seconds + 10;
                        
                        echo "\n" . FGd['RED'] . " [CẢNH BÁO] Tài khoản đang bị KHÓA TẠM THỜI!" . "\033[0m\n";
                        echo FGd['RED'] . " [HỆ THỐNG] Sẽ tạm dừng script trong " . gmdate("H:i:s", $totalWait) . " để đợi mở khóa..." . "\033[0m\n";
                        _sle($totalWait);
                        goto login;
                    }
                    
                    $currentClaims = $this->getFaucetCount($fau);
                    echo "\n" . FGd['CYN'] . " [FAUCET] " . strtoupper($targetCoin) . " | Tiến độ: {$currentClaims}/100" . "\033[0m\n";

                    if ($currentClaims >= 100) {
                        echo "\n" . FGd['YLW'] . " [HỆ THỐNG] Đã đạt 100/100 lần Faucet. Bắt buộc phải làm YouTube để reset..." . "\033[0m\n";
                        $this->executeYouTubeTasks($this->resetTasksMin, $this->resetTasksMax);
                        _sle(3);
                        goto faucet_loop; 
                    }
                    
                    if ($ban = $this->isBan($fau)) {
                        styler("waiting for unlocked {$ban['tmr']}", fn() => _sle($ban['sleep']));
                        continue;
                    }
                    
                    $po = null;
                    if (!empty($fau) && $fau !== 99) {
                        $f = Scraper::payload($fau, 'faucetClaimForm')[0] ?? null;
                        if (str_contains($fau, '/app/auth/validation')) goto login;
                        
                        if (!empty($f)) {
                            $timeBeaconStart = microtime(true);
                            $this->get_beacon($fau, $fa); 
                            
                            $pa = $f['payload'];
                            $cre = ['dv' => $this->__dv()];
                            
                            $needCap = false;
                            if (!empty($pa['captcha']) || isset($pa['g-recaptcha-response']) || isset($pa['h-captcha-response'])) {
                                $needCap = true;
                            }
                            
                            $cap = [];
                            if ($needCap) {
                                echo FGd['CYN'] . " [FAUCET] Đang giải captcha... " . "\033[0m";
                                
                                if (($pa['captcha'] ?? '') === 'mcaptcha') {
                                    $cap = $this->mCap($fa, $pa);
                                } else {
                                    if ($this->useXevil) {
                                        $cap = $this->xevilSolve($fau, $fa, $pa);
                                    }
                                    if (empty($cap) || !is_array($cap)) {
                                        $cap = Solve::exec($fau, $this->host, $this->api, $pa);
                                    }
                                }
                                
                                // XỬ LÝ KHI API GIẢI CAPTCHA THẤT BẠI
                                if (!is_array($cap) || isset($cap['trouble'])) {
                                    $failedCaptcha++;
                                    echo FGd['RED'] . "Lỗi API (Không có tọa độ) ({$failedCaptcha}/4)\n" . "\033[0m";
                                    if ($failedCaptcha >= 4) {
                                        echo FGd['RED'] . " [HỆ THỐNG] Lỗi API 4 lần liên tiếp! Nghỉ 60s..." . "\033[0m\n";
                                        _sle(60);
                                        goto faucet_loop;
                                    }
                                    _sle(2);
                                    continue;
                                }
                                echo FGd['GRN'] . "OK\n" . "\033[0m";
                            }
                            
                            $po = array_merge($pa, $cap, $cre);
                        } else {
                             echo FGd['YLW'] . " [FAUCET] Chưa tới thời gian claim. Chờ 10s..." . "\033[0m\n";
                             _sle(10);
                             goto faucet_loop;
                        }
                    }
                    
                    if (!empty($po)) {
                        $timePostStart = microtime(true);
                        $cla = Net::X($f['url'], 'POST', $po, Inf::$cookie, $this->headersCF, $fa, Inf::$uagent);
                        _put('cla.html', $cla);
                        
                        if (empty($cla) || ($cla === 99)) {
                            echo FGd['RED'] . " [FAUCET] Lỗi kết nối server, thử lại..." . "\033[0m\n";
                            _sle(5);
                            goto faucet_loop;
                        }
                        
                        $mf = Scraper::_jP($cla, "/Toast\.fire\(\s*\{.*?icon:\s*['\"]([^'\"]+)['\"].*?title:\s*['\"]([^'\"]+)['\"].*?text:\s*['\"]([^'\"]+)['\"]/s") ?? [];
                        
                        if (!empty($mf[2][0])) {
                            $stt = $mf[1][0];
                            $msg = $mf[3][0];
                            
                            if (stripos($msg, 'Ad blocker') !== false) {
                                echo FGd['RED'] . " [FAUCET] Bị phát hiện Adblock, chờ 5s..." . "\033[0m\n";
                                _sle(5);
                                continue; 
                            }

                            // XỬ LÝ KHI SERVER BÁO SAI CAPTCHA
                            if (preg_match('/captcha/i', $msg) && preg_match('/wrong|invalid|incorrect|expired|fail/i', $msg)) {
                                $serverRejectCount++;
                                echo FGd['RED'] . " [FAUCET] Server báo sai captcha (Tổng số lần liên tiếp: {$serverRejectCount}/5)" . "\033[0m\n";
                                if ($serverRejectCount >= 5) {
                                    echo FGd['RED'] . "\n [FATAL ERROR] Server đã từ chối 5 lần liên tiếp!" . "\033[0m\n";
                                    echo FGd['RED'] . " [FATAL ERROR] Tài khoản có thể đã chạm hạn mức ngày hoặc bị tạm khóa (Flag)." . "\033[0m\n";
                                    echo FGd['RED'] . " [HỆ THỐNG] Tự động DỪNG SCRIPT để bảo vệ tài khoản. Vui lòng chạy lại sau 0h UTC (7h sáng VN)." . "\033[0m\n";
                                    die();
                                }
                                _sle(5);
                                goto faucet_loop;
                            }
                            
                            if (preg_match('/sufficient|could not be processed/i', $msg)) {
                                echo FGd['RED'] . " [HỆ THỐNG] Ví coin " . strtoupper($targetCoin) . " đã cạn kiệt. Tự động chuyển sang coin tiếp theo..." . "\033[0m\n";
                                $this->currentCoinIndex++;
                                if ($this->currentCoinIndex >= count($this->coinQueue)) {
                                    $this->currentCoinIndex = 0; 
                                }
                                _sle(1);
                                goto login;
                            }

                            if (preg_match('/youtube|limit|required|cap reached/i', $msg)) {
                                echo FGd['YLW'] . " [HỆ THỐNG] Web báo đã đạt giới hạn, chuyển sang làm YouTube..." . "\033[0m\n";
                                $this->executeYouTubeTasks($this->resetTasksMin, $this->resetTasksMax);
                                _sle(3);
                                goto faucet_loop; 
                            }

                            if (stripos($stt, 'success') !== false || stripos($msg, 'success') !== false) {
                                $currentClaims++; 
                                $failedCaptcha = 0;
                                $serverRejectCount = 0; // RESET BỘ ĐẾM KHI THÀNH CÔNG
                                
                                $earnedStr = "";
                                if (preg_match('/([\d\.]+)\s+([a-zA-Z]{2,6})/i', $msg, $m_earn)) {
                                    $earnedStr = " (+" . $m_earn[1] . " " . strtoupper($m_earn[2]) . ")";
                                }
                                
                                echo FGd['GRN'] . " [FAUCET] Claim thành công!{$earnedStr} | Tiến độ: {$currentClaims}/100" . "\033[0m\n";
                                
                                if ($currentClaims >= 100) {
                                    echo "\n" . FGd['YLW'] . " [HỆ THỐNG] Đã đạt 100/100 lần Faucet. Chuyển sang làm nhiệm vụ YouTube..." . "\033[0m\n";
                                    $this->executeYouTubeTasks($this->resetTasksMin, $this->resetTasksMax);
                                    _sle(3);
                                    goto faucet_loop; 
                                }
                                
                                echo FGd['CYN'] . " [FAUCET] Chờ 10s để Faucet hồi..." . "\033[0m\n";
                                _sle(10);
                                goto faucet_loop;
                            }
                            
                            if (preg_match('/blacklist|flagged|banned|nti fraud/i', $msg)) die;
                            
                            if (stripos($msg, 'Shortlink')) {
                                if ($this->SLDONE) die;
                                goto login;
                            }
                        } else {
                            // TRƯỜNG HỢP SERVER TRẢ VỀ HTML (INVALID SESSION/CAPTCHA)
                            $serverRejectCount++;
                            echo FGd['RED'] . " [FAUCET] Server từ chối (Invalid Session/Captcha). Tổng số lần liên tiếp: {$serverRejectCount}/5" . "\033[0m\n";
                            
                            if ($serverRejectCount >= 5) {
                                echo FGd['RED'] . "\n [FATAL ERROR] Server đã từ chối 5 lần liên tiếp!" . "\033[0m\n";
                                echo FGd['RED'] . " [FATAL ERROR] Tài khoản có thể đã chạm hạn mức ngày hoặc bị tạm khóa (Flag)." . "\033[0m\n";
                                echo FGd['RED'] . " [HỆ THỐNG] Tự động DỪNG SCRIPT để bảo vệ tài khoản. Vui lòng chạy lại sau 0h UTC (7h sáng VN)." . "\033[0m\n";
                                die();
                            }
                            
                            _sle(10); // Chờ 10s trước khi thử lại
                            goto faucet_loop;
                        }
                    }
                }
            }
        }
    }
    
    // ========================================================
    // HÀM TỔNG CHẠY YOUTUBE NGẪU NHIÊN TỪ MIN ĐẾN MAX
    // ========================================================
    private function executeYouTubeTasks(int $minTasks, int $maxTasks) {
        $html = Net::X("{$this->host}/app/youtube", 'GET', null, Inf::$cookie, $this->headersCF, $this->host, Inf::$uagent);
        if (empty($html) || $html === 99) {
            echo FGd['RED'] . " [YOUTUBE] Không thể tải trang YouTube." . "\033[0m\n";
            return false;
        }

        $hash = ''; $userId = ''; $userSig = ''; $apiKey = 'ak_b2b1566f83d320d4ca57e2b8e16ca62b36e7fbcc';
        if (preg_match('/data-user-hash=["\']([a-f0-9]+)["\']/i', $html, $m)) $hash = $m[1];
        if (preg_match('/data-user-id=["\'](\d+)["\']/i', $html, $m)) $userId = $m[1];
        if (preg_match('/data-user-sig=["\']([a-f0-9]+)["\']/i', $html, $m)) $userSig = $m[1];
        if (preg_match('/data-api-key=["\']([a-f0-9]+)["\']/i', $html, $m)) $apiKey = $m[1];

        if (empty($hash) || empty($userId) || empty($userSig)) return false;

        $identifyPayload = [
            "hash" => $hash, "ip" => null, 
            "userAgent" => "Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/139.0.0.0 Mobile Safari/537.36",
            "fingerprint" => [
                "fp" => "73d60d0c290e9cab472438ac7ca921cf", "hashFont" => "2f48d5374924fd0ce9bb54863fb00708",
                "langs" => "vi-VN, vi, fr-FR, fr, en-US, en", "timezone" => "Asia/Saigon", "platform" => "Linux armv81",
                "gpu" => "Google Inc. (ARM)~ANGLE (ARM, Mali-G57, OpenGL ES 3.2)", "screen" => "360x806", "memory" => 4, "cpuCores" => 8
            ]
        ];
        $this->avisoPost('https://aviso.bz/api/v1/youtube/tasks/identify', $identifyPayload, $apiKey);

        $availableUrl = "https://aviso.bz/api/v1/youtube/tasks/available?hash={$hash}&platform=Linux+armv81";
        $res = $this->avisoGet($availableUrl, $apiKey);
        
        $taskIds = [];
        if (is_array($res)) {
            $categories = ['ads', 'like', 'sub'];
            foreach ($categories as $cat) {
                if (isset($res[$cat]) && is_array($res[$cat])) {
                    foreach ($res[$cat] as $task) {
                        if (isset($task['id'])) {
                            $taskIds[] = [
                                'id' => $task['id'],
                                'type' => $task['type'] ?? $cat,
                                'duration' => isset($task['duration']) ? (int)$task['duration'] : 10
                            ];
                        }
                    }
                }
            }
        }

        if (empty($taskIds)) {
            echo FGd['YLW'] . " [YOUTUBE] Không có task nào khả dụng. Quay lại Faucet..." . "\033[0m\n";
            return false;
        }

        $targetCount = rand($minTasks, $maxTasks);
        $targetCount = min($targetCount, count($taskIds));

        echo FGd['CYN'] . " [YOUTUBE] Tìm thấy " . count($taskIds) . " task. Sẽ chạy ngẫu nhiên {$targetCount} task..." . "\033[0m\n";

        for ($i = 0; $i < $targetCount; $i++) {
            $num = $i + 1;
            $taskData = $taskIds[$i];
            $taskId = $taskData['id'];
            $taskType = $taskData['type'];
            $duration = $taskData['duration'] ?? 5;
            
            $startPayload = [
                "taskId" => (int)$taskId, 
                "hash" => $hash, 
                "type" => $taskType,
                "platform" => "Linux armv81",
                "userId" => (string)$userId, 
                "userSig" => $userSig
            ];
            $startRes = $this->avisoPost('https://aviso.bz/api/v1/youtube/tasks/start', $startPayload, $apiKey);
            
            if (!isset($startRes['attemptId'])) {
                echo FGd['RED'] . " [YOUTUBE] Task {$num}/{$targetCount} - Lỗi Start (Bỏ qua)" . "\033[0m\n";
                continue; 
            }
            
            $attemptId = $startRes['attemptId'];
            $this->avisoPost('https://aviso.bz/api/v1/youtube/tasks/timer-status', ["attemptId" => $attemptId, "action" => "start"], $apiKey);

            $watchTime = $duration + 2; 
            for ($j = $watchTime; $j > 0; $j--) {
                echo "\r" . FGd['CYN'] . " [YOUTUBE] Task {$num}/{$targetCount} (ID: {$taskId}) - Đang chờ {$j}s...   " . "\033[0m";
                _sle(1);
            }
            echo "\r" . str_repeat(" ", 70) . "\r";

            $this->avisoPost('https://aviso.bz/api/v1/youtube/tasks/timer-status', ["attemptId" => $attemptId, "action" => "complete", "watchedTime" => $watchTime], $apiKey);
            $completeRes = $this->avisoPost('https://aviso.bz/api/v1/youtube/tasks/complete', ["attemptId" => $attemptId], $apiKey);
            
            if (isset($completeRes['earned'])) {
                 echo FGd['GRN'] . " [YOUTUBE] Task {$num}/{$targetCount} (ID: {$taskId}) - OK (+$" . $completeRes['earned'] . ")" . "\033[0m\n";
            } else {
                 echo FGd['RED'] . " [YOUTUBE] Task {$num}/{$targetCount} (ID: {$taskId}) - Lỗi Complete (Bỏ qua)" . "\033[0m\n";
            }
            _sle(1); 
        }
        
        return true;
    }

    private function avisoGet($url, $apiKey) {
        $headers = [
            'accept: */*', 'accept-language: en', 'origin: https://earncryptowrs.in', 'referer: https://earncryptowrs.in/',
            'sec-ch-ua: "Chromium";v="139", "Not;A=Brand";v="99"', 'sec-ch-ua-mobile: ?1', 'sec-ch-ua-platform: "Android"',
            'sec-fetch-dest: empty', 'sec-fetch-mode: cors', 'sec-fetch-site: cross-site',
            'user-agent: Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/139.0.0.0 Mobile Safari/537.36',
            'x-api-key: ' . $apiKey
        ];
        $res = Net::X($url, 'GET', null, Inf::$cookie, $headers, 'https://earncryptowrs.in/', Inf::$uagent);
        return json_decode($res, true) ?: ['error' => $res]; 
    }
    
    private function avisoPost($url, $payload, $apiKey) {
        $headers = [
            'accept: */*', 'accept-language: en', 'content-type: application/json', 'origin: https://earncryptowrs.in', 'referer: https://earncryptowrs.in/',
            'sec-ch-ua: "Chromium";v="139", "Not;A=Brand";v="99"', 'sec-ch-ua-mobile: ?1', 'sec-ch-ua-platform: "Android"',
            'sec-fetch-dest: empty', 'sec-fetch-mode: cors', 'sec-fetch-site: cross-site',
            'user-agent: Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/139.0.0.0 Mobile Safari/537.36',
            'x-api-key: ' . $apiKey
        ];
        $res = Net::X($url, 'POST', json_encode($payload), Inf::$cookie, $headers, 'https://earncryptowrs.in/', Inf::$uagent);
        return json_decode($res, true) ?: ['error' => $res]; 
    }
    
    private function get_beacon($html, $reff) {
        $abs = Scraper::_get($html, 'var C=') ?: Scraper::_get($html, 'spcjs.php') ?: Scraper::_get($html, 'footerads.php');
        $key = [];
        if ($abs) {
            $C = json_decode((Scraper::_jP($abs, '/var C=(\{.*?\}),bad=/s')[1][0] ?? ''), 1);
            if (!$C) return $this->logger('err', 'beacon ads', "Nonce beacon json config");
            $nonce = $C['n'] ?? '';
            if (!preg_match('/^[a-f0-9]{24}$/', $nonce)) return $this->logger('err', 'beacon ads', "invalid Nonce: '$nonce'");
            $beacons = $C['b'] ?? []; $footer = $C['q'] ?? [];
            if (count($footer) < 3 || empty($footer[1]) || empty($footer[2])) return $this->logger('err', 'beacon ads', "Invalid Footerads config");
            $cleanUrl = $footer[1]; $cleanVar = $footer[2];
            foreach ($beacons as $i => $b) {
                $b_u = $b[1]; $b_v = $b[2];
                $key[] = $this->extractBcn(Net::X($b_u, 'GET', ['n' => $nonce, 'v' => $b_v, 'r' => bin2hex(random_bytes(5))], Inf::$cookie, $this->headersCF, $reff, Inf::$uagent), $b_v);
            }
        }
        if ($key) {
            $tk = implode('', $key);
            if (strlen($tk) !== 24) return;
            Net::X($cleanUrl, 'GET', ['n' => $nonce, 'c' => '1', 'k' => $tk, 'v' => $cleanVar, 'r' => bin2hex(random_bytes(5))], Inf::$cookie, $this->headersCF, $reff, Inf::$uagent);
        }
    }
    
    private function extractBcn($response, $varname) {
        $var = preg_quote($varname, '/');
        if (preg_match('/window\.' . $var . '\s*=\s*["\']([a-f0-9]{8})["\']/i', $response, $m)) return strtolower($m[1]) ?? '';
        if (preg_match('/["\']([a-f0-9]{8})["\']/i', $response, $m)) return strtolower($m[1]) ?? '';
        return '';
    }
    
    private function xevilCreate(array $task): ?string {
        $ch = curl_init("{$this->xevilHost}/createTask");
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode(['clientKey' => $this->xevilKey, 'task' => $task]), CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10]);
        $resp = curl_exec($ch); $err = curl_error($ch);
        if ($err) { Logger::X('err', "xevil create: $err"); return null; }
        $j = json_decode($resp, true) ?: [];
        if (!empty($j['errorId'])) { Logger::X('err', 'xevil create: ' . ($j['errorDescription'] ?? 'unknown')); return null; }
        return $j['taskId'] ?? null;
    }
    
    private function xevilResult(string $taskId): ?array {
        $deadline = time() + $this->xevilTimeout;
        while (time() < $deadline) {
            _sle(1); 
            $ch = curl_init("{$this->xevilHost}/getTaskResult");
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode(['clientKey' => $this->xevilKey, 'taskId' => $taskId]), CURLOPT_TIMEOUT => 30]);
            $resp = curl_exec($ch); $j = json_decode($resp, true) ?: [];
            $status = $j['status'] ?? '';
            if ($status === 'ready') return $j['solution'] ?? [];
            if (!empty($j['errorId'])) { Logger::X('err', 'xevil result: ' . ($j['errorDescription'] ?? 'unknown')); return null; }
        }
        Logger::X('err', 'xevil result: timeout'); return null;
    }
    
    private function xevilImage(string $html, string $reff, array $form): ?array {
        if (!preg_match('/<img[^>]+src=["\']([^"\']*(?:captcha|securimage|kcaptcha|code)[^"\']*)["\']/i', $html, $m)) return null;
        $src = $m[1];
        if (!preg_match('#^https?://#i', $src)) { $base = parse_url($reff, PHP_URL_SCHEME) . '://' . parse_url($reff, PHP_URL_HOST); $src = $base . '/' . ltrim($src, '/'); }
        $img = Net::X($src, 'GET', null, Inf::$cookie, $this->headersCF, $reff, Inf::$uagent);
        if (empty($img) || $img === 99) return null;
        $taskId = $this->xevilCreate(['type' => 'ImageToTextTask', 'body' => base64_encode($img)]);
        if (!$taskId) return null;
        $sol = $this->xevilResult($taskId); $text = $sol['text'] ?? '';
        if ($text === '') return null;
        $field = null;
        foreach (['captcha','code','captchacode','captcha_code','securimage_code_value','security_code'] as $f) { if (array_key_exists($f, $form)) { $field = $f; break; } }
        if ($field === null) $field = 'captcha';
        return [$field => $text];
    }
    
    private function xevilRecaptchaV2(string $html, string $reff): ?array {
        if (!preg_match('/data-sitekey=["\']([^"\']+)["\']/', $html, $m)) return null;
        $taskId = $this->xevilCreate(['type' => 'RecaptchaV2TaskProxyless', 'websiteURL' => $reff, 'websiteKey' => $m[1]]);
        if (!$taskId) return null;
        $sol = $this->xevilResult($taskId); $tok = $sol['gRecaptchaResponse'] ?? '';
        if ($tok === '') return null; return ['g-recaptcha-response' => $tok];
    }
    
    private function xevilRecaptchaV3(string $html, string $reff, string $action = 'submit'): ?array {
        if (!preg_match('/data-sitekey=["\']([^"\']+)["\']/', $html, $m)) return null;
        $taskId = $this->xevilCreate(['type' => 'RecaptchaV3TaskProxyless', 'websiteURL' => $reff, 'websiteKey' => $m[1], 'pageAction' => $action, 'minScore' => 0.3]);
        if (!$taskId) return null;
        $sol = $this->xevilResult($taskId); $tok = $sol['gRecaptchaResponse'] ?? '';
        if ($tok === '') return null; return ['g-recaptcha-response' => $tok];
    }
    
    private function xevilHcaptcha(string $html, string $reff): ?array {
        if (!preg_match('/data-sitekey=["\']([^"\']+)["\']/', $html, $m)) return null;
        $taskId = $this->xevilCreate(['type' => 'HCaptchaTaskProxyless', 'websiteURL' => $reff, 'websiteKey' => $m[1]]);
        if (!$taskId) return null;
        $sol = $this->xevilResult($taskId); $tok = $sol['gRecaptchaResponse'] ?? $sol['token'] ?? '';
        if ($tok === '') return null; return ['h-captcha-response' => $tok];
    }
    
    private function xevilSolve(string $html, string $reff, array $form): ?array {
        $type = strtolower((string)($form['captcha'] ?? ''));
        if (str_contains($type, 'mcaptcha')) return null;
        if (str_contains($type, 'hcaptcha') || str_contains($html, 'h-captcha')) return $this->xevilHcaptcha($html, $reff);
        if (str_contains($type, 'recaptcha') && str_contains($html, 'g-recaptcha')) {
            if (preg_match('/grecaptcha\.execute|render=explicit/', $html) && !preg_match('/data-size=["\']normal["\']/', $html)) return $this->xevilRecaptchaV3($html, $reff);
            return $this->xevilRecaptchaV2($html, $reff);
        }
        if (str_contains($html, 'g-recaptcha')) return $this->xevilRecaptchaV2($html, $reff);
        if (str_contains($html, 'h-captcha'))  return $this->xevilHcaptcha($html, $reff);
        return $this->xevilImage($html, $reff, $form);
    }
    
    private function solveMcaptchaXevil($mainB64, $hintB64, $text) {
        $apiKey = $this->xevilKey; $url = 'https://sctg.xyz/in.php';
        for ($retry = 1; $retry <= 3; $retry++) {
            $data = ['key' => $apiKey, 'method' => 'necaptcha', 'main_photo' => $mainB64, 'task' => $hintB64, 'textinstructions' => $text];
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data)); curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/x-www-form-urlencoded']); curl_setopt($ch, CURLOPT_RETURNTRANSFER, true); curl_setopt($ch, CURLOPT_TIMEOUT, 30);
            $res = curl_exec($ch);
            $taskId = null;
            if (strpos(trim($res), 'OK|') === 0) { $taskId = explode('|', trim($res), 2)[1]; break; } else { $json = json_decode($res, true); $taskId = $json['taskId'] ?? $json['request'] ?? $json['id'] ?? null; if ($taskId) break; }
            Logger::X('err', "Xevil mcaptcha create (Lần {$retry}): " . (empty($res) ? "Phản hồi rỗng" : substr($res, 0, 50))); _sle(0);
        }
        if (!$taskId) return null;
        $pollUrl = 'https://sctg.xyz/res.php'; $deadline = time() + 60;
        while (time() < $deadline) {
            _sle(1); $pollRes = trim(Net::X("{$pollUrl}?key={$apiKey}&id={$taskId}&action=get4", 'GET', null, Inf::$cookie, [], '', Inf::$uagent));
            if (strpos($pollRes, 'NOT_READY') !== false || strpos($pollRes, 'PROCESSING') !== false) continue;
            if (strpos($pollRes, 'OK|') === 0) {
                $ans = explode('|', $pollRes)[1] ?? ''; $coords = []; $j = json_decode($ans, true);
                if (is_array($j)) { 
                    if (isset($j['x']) && isset($j['y'])) {
                        $coords[] = [(float)$j['x'], (float)$j['y']];
                    } else {
                        foreach ($j as $pt) {
                            if (isset($pt['x']) && isset($pt['y'])) $coords[] = [(float)$pt['x'], (float)$pt['y']];
                            elseif (is_array($pt) && count($pt) >= 2) $coords[] = [(float)$pt[0], (float)$pt[1]];
                        }
                    }
                } else { 
                    if (preg_match_all('/([\d\.]+)[,;\s]+([\d\.]+)/', $ans, $matches)) { 
                        for ($i = 0; $i < count($matches[0]); $i++) { 
                            $coords[] = [(float)$matches[1][$i], (float)$matches[2][$i]]; 
                        } 
                    } 
                }
                if (!empty($coords)) return ['coords' => $coords, 'points' => $coords];
            } else { Logger::X('err', 'Xevil mcaptcha result: ' . substr($pollRes, 0, 100)); break; }
        }
        return null;
    }
    
    private function mCap($reff, $form) {
        $bon = "----WebKitFormBoundary" . bin2hex(random_bytes(16));
        $hasil = $finalCbits = null; $payload = ['scope' => 'claim', 'peek' => 1];
        
        $M_0 = json_decode(Net::X("{$this->host}/mcaptcha/challenge", 'POST', SolveUtils::webkitID($payload, $bon), Inf::$cookie, ["Content-Type: multipart/form-data; boundary=$bon"], $reff, Inf::$uagent) ?: '', 1)['cbits'] ?? null;
        
        if ($M_0) {
            $M_1 = json_decode(Net::X("{$this->host}/mcaptcha/challenge", 'POST', SolveUtils::webkitID(['scope' => 'claim'], $bon), Inf::$cookie, ["Content-Type: multipart/form-data; boundary=$bon"], $reff, Inf::$uagent) ?: '', 1);
            if (!empty($M_1) && isset($M_1['cid']) && isset($M_1['title'])) {
                $main = Net::X($M_1['img'], 'GET', null, Inf::$cookie, $this->headersCF, $reff, Inf::$uagent); 
                $hint = Net::X($M_1['hint'], 'GET', null, Inf::$cookie, $this->headersCF, $reff, Inf::$uagent);
                $text = $M_1['title'].' '.$M_1['keyword']; $sub = $M_1['sub'] ?? '';
                $payload_cap = ['main' => base64_encode($main), 'hint' => base64_encode($hint), 'text' => $text, 'sub' => $sub];
                $hasil = ['scope' => 'claim', 'cid' => $M_1['cid']];
                $solution = null;
                if ($this->useXevil) { $solution = $this->solveMcaptchaXevil($payload_cap['main'], $payload_cap['hint'], $payload_cap['text']); }
                if (!$solution) { Logger::X('warn', 'Xevil mcaptcha failed, fallback to igris'); $solution = $this->igris($payload_cap); }
                if ($solution) {
                    $cid = $M_1['cid']; $salt = $M_1['pow']['salt']; $bits = $M_1['pow']['bits'];
                    $setPOW = microtime(true); $hasil['pow'] = (string)SolveUtils::Pow("{$cid}:{$salt}:", 4)['nonce']; $endPOW = microtime(true);
                    $hasil = array_merge($hasil, $this->__bh($solution['coords'], $payload_cap['main'], (int)round(($endPOW - $setPOW) * 1000)));
                }
            } else if (isset($M_1['status']) && $M_1['status'] == 'passed') $finalCbits = (int)($M_1['cbits'] ?? 13);
        }
        
        if ($hasil && isset($hasil['points'])) {
            $M_2 = json_decode(Net::X("{$this->host}/mcaptcha/verify", 'POST', SolveUtils::webkitID($hasil, $bon), Inf::$cookie, ["Content-Type: multipart/form-data; boundary=$bon"], $reff, Inf::$uagent) ?: '', true);
            if (isset($M_2['status']) || ($M_2['status'] ?? '') == 'ok') $finalCbits = (int)($M_2['cbits'] ?? $M_1['cbits'] ?? 13);
        }
        
        if ($finalCbits) {
            $claimToken = '';
            foreach ($form as $key => $val) { if (strlen($val) === 32 && $key !== 'csrf_test_name') { $claimToken = $val; break; } }
            if (!empty($claimToken)) {
                return ['mc_cpow' => (string)SolveUtils::Pow($claimToken . ':claim:', (int)ceil($finalCbits / 4))['nonce'], 'mc_hp' => '', 'captcha' => 'mcaptcha'];
            }
        }
        return ['trouble' => 1];
    }
    
    private function igris($data, $solver_token = '') {
        $g1 = json_decode(Net::S("https://monster-production-d4ac2a3f.up.railway.app/solve", 'POST', ["scene" => $data['main'], "ref" => $data['hint'], "q" => [$data['text']], "s" => $data['sub']], ["X-Solver-Token: $solver_token"], json: 1) ?: '', 1);
        if (!empty($g1) && isset($g1['coords']) && isset($g1['points'])) return $g1; return null;
    }
    
    private function __bh($solverCoords, $imageBase64, $powMs) {
        $dimensi = getimagesizefromstring(base64_decode(preg_replace('#^data:image/\w+;base64,#i', '', $imageBase64)));
        $imageWidth = $dimensi ? $dimensi[0] : 800; $imageHeight = $dimensi ? $dimensi[1] : 600;
        $screen = $this->get('screen'); $nav = $this->get('navigator'); $tz = $this->get('timezone');
        $env = ['wd' => ($nav['webdriver'] ?? false) ? 1 : 0, 'lg' => count($nav['languages'] ?? ['en-US']), 'sw' => $screen['width'] ?? 1920, 'sh' => $screen['height'] ?? 1080, 'ow' => $screen['outerWidth'] ?? 1920, 'tp' => $nav['maxTouchPoints'] ?? 0, 'hc' => $nav['hardwareConcurrency'] ?? 8, 'dpr' => $screen['devicePixelRatio'] ?? 1.0, 'tz' => $tz['timezoneOffset'] ?? 0, 'ac' => rand(5, 25)];
        $taps = []; $points = []; $baseTime = rand(1000, 3000);
        foreach ($solverCoords as $index => $coord) {
            $rx = round($coord[0] / $imageWidth, 4); $ry = round($coord[1] / $imageHeight, 4);
            $taps[] = [$baseTime + ($index * rand(500, 1500)), (int)round($rx * 1000), (int)round($ry * 1000), 1, ($env['tp'] > 0) ? 'touch' : 'mouse']; $points[] = ['x' => $rx, 'y' => $ry];
        }
        $moves = []; foreach ($this->gen_Mouse() as $move) $moves[] = [$move['t'], (int)min($move['x'], $env['sw']), (int)min($move['y'], $env['sh'])];
        return ['bh' => json_encode(['v' => 1, 't' => $taps, 'm' => $moves, 'e' => $env, 'pw' => $powMs]), 'points' => json_encode($points)];
    }
    
    public function __dv() {
        $fp = $this->browserFingerprint; $n = $fp['navigator'] ?? []; $s = $fp['screen'] ?? []; $t = $fp['timezone'] ?? []; $w = $fp['webgl'] ?? []; $u = $fp['device']['userAgentData'] ?? [];
        $ua = $n['userAgent'] ?? ''; $isAndroid = stripos($ua, 'Android') !== false; $isMobile = $this->_mobile($ua); $mob = $isMobile ? 1 : 0; $isChrome = stripos($ua, 'Chrome') !== false;
        $pf = $n['platform'] ?? 'Win32'; $udp = $u['platform'] ?? 'Windows'; $lg = implode(',', $n['languages'] ?? [$n['language'] ?? 'en-US']);
        $dvFonts = ['Arial','Calibri','Cambria','Segoe UI','Tahoma','Verdana','Helvetica Neue','Roboto','Noto Sans','Ubuntu','DejaVu Sans','Liberation Sans','San Francisco','Menlo','Consolas','Courier New','Georgia','Times New Roman','Nirmala UI','Mangal'];
        $have = array_map('strtolower', $fp['fonts']['fonts'] ?? []); $fo = ''; foreach ($dvFonts as $f) $fo .= in_array(strtolower($f), $have, true) ? '1' : '0';
        $glOk = !empty($w['renderer']) && !empty($w['vendor']); $glv = $glOk ? (string)$w['vendor'] : ''; $glr = $glOk ? (string)$w['renderer'] : ''; $glp = $glOk ? substr(md5(implode(',', $w['extensions'] ?? [])), 0, 8) : '';
        $cv = substr($fp['canvas']['hash'] ?? md5(''), 0, 8); $au = number_format(100 + (hexdec(substr($fp['audio']['hash'] ?? md5(''), 0, 6)) / 0xFFFFFF) * 50, 6, '.', '');
        $dv = [
            'v'=>1, 'wd'=>!empty($n['webdriver'])?1:0, 'tz'=>$t['timezone']??'UTC', 'tzo'=>(int)($t['timezoneOffset']??0), 'lg'=>$lg, 'pf'=>$pf, 'mob'=>$mob, 'udp'=>$udp, 'hc'=>(int)($n['hardwareConcurrency']??8), 'dm'=>(int)($n['deviceMemory']??8), 'mtp'=>(int)($n['maxTouchPoints']??0), 'sw'=>(int)($s['width']??1920), 'sh'=>(int)($s['height']??1080),
            'aw'=>(int)($s['availWidth']??1920), 'ah'=>(int)($s['availHeight']??1040), 'cd'=>(int)($s['colorDepth']??24), 'dpr'=>(float)($s['devicePixelRatio']??($isMobile?2.625:1)), 'ow'=>(int)($s['outerWidth']??$s['width']??1920), 'oh'=>(int)($s['outerHeight']??$s['height']??1080), 'iw'=>(int)($s['innerWidth']??1903), 'ih'=>(int)($s['innerHeight']??960),
            'glv'=>$glv, 'glr'=>$glr, 'glp'=>$glp, 'gl'=> $glOk ? 1 : 0, 'glc'=>0, 'cv'=>$cv, 'fo'=>$fo, 'pl'=>(int)($n['plugins']??($isChrome?5:0)), 'pdf'=>!empty($n['pdfViewerEnabled'])?1:0, 'cr'=>$isChrome?1:0, 'ptr'=>$isMobile?'c':'f', 'hv'=>$isMobile?0:1, 'cookie'=>!empty($n['cookieEnabled'])?1:0, 't'=>(int)(microtime(true)*1000), 'au'=>$au,
        ];
        return base64_encode(json_encode($dv));
    }
    
})->exec();