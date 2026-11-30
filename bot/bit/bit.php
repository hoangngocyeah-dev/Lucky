<?php
#_die();
return (new class {
    
    use Base;
    
    private $api;
    private $acc; // Thêm biến lưu trữ tài khoản giống gamefaucet
    
    private string $host = 'https://helpfpcoin.site'; 
    private string $api_host = 'https://cryptojobss.com'; 
    private string $depin_host = 'https://depinprojectslist.com';
    private string $sctg_key = 'lE8rBTi0kppZV9cwczKOsu3xxm75ChGX';
    
    // Danh sách coin để rút ngẫu nhiên
    private array $list_coins = ['ETH', 'DOGE', 'LTC', 'BCH', 'DASH', 'DGB', 'TRX', 'USDT', 'FEY', 'ZEC', 'BNB'];
    
    private array $ctx = [];
    
    public function __construct() {
        $this->api = onKeys();
        
        // === BẮT ĐẦU CẬP NHẬT: LẤY TÀI KHOẢN GIỐNG GAMEFAUCET.PHP ===
        $this->acc = Config::credential(['ua' => fn() => Config::uagent('mobile')], 0, ['login', 'PROXY']);
        putenv("PROXY=" . ($this->acc['PROXY'] ?? ''));
        Proxy::load();
        Check::Geo();
        
        // Đưa tài khoản vừa lấy được vào mảng $ctx để vòng lặp bên dưới hoạt động
        $this->ctx[] = [
            'mail'  => $this->acc['login'],
            'proxy' => $this->acc['PROXY'] ?? null,
            'ua'    => $this->acc['ua'] ?? Config::uagent('mobile')
        ];
        // === KẾT THÚC CẬP NHẬT ===
        
        $b = Banner::getInstance();
        $b->show();
        $b->task1('ok', "HelpFP Auto Claim & Withdraw");
        $b->task2('info', "total: ".count($this->ctx)." email");
    }
    
    public function exec() {
        while (!empty($this->ctx)) {
            foreach ($this->ctx as $idx => $account) {
                $mail = $account['mail'];
                $proxy = $account['proxy'] ?? null;
                $ua = $account['ua'] ?? Config::uagent('mobile'); // Lấy UA từ config
                $ck = Config::cookie(md5($mail));
                
                @unlink($ck); 
                
                echo "\n" . str_repeat("=", 60) . "\n";
                echo FGd['GRN'] . " [*] BẮT ĐẦU TÀI KHOẢN: {$mail}\n";
                echo str_repeat("=", 60) . "\n";
                
                // === BƯỚC 1: ĐĂNG NHẬP ===
                echo FGd['CYN'] . " [>] Đang đăng nhập...\n";
                $login_payload = http_build_query(['email' => $mail]);
                $this->req($this->host . '/', 'POST', $login_payload, $ck, $this->host . '/', $ua, $proxy);
                
                $user_id = null;
                if (file_exists($ck)) {
                    $cookie_content = file_get_contents($ck);
                    if (preg_match('/user_id\s+([a-zA-Z0-9]+)/i', $cookie_content, $m)) {
                        $user_id = $m[1];
                    }
                }
                
                if (!$user_id) {
                    echo FGd['RED'] . " [-] Login thất bại! Không lấy được user_id từ Cookie.\n";
                    echo FGd['RED'] . " [!] Bỏ qua tài khoản này.\n";
                    @unlink($ck); // Xóa cookie rác
                    unset($this->ctx[$idx]);
                    continue;
                }
                echo FGd['GRN'] . " [+] Đăng nhập thành công! (user_id: {$user_id})\n";
                
                $coin = 'hfc'; 
                $fcj_id = $user_id . '_HFC';
                
                // === BƯỚC 2: VÒNG LẶP CLAIM (FAUCET) ===
                $claim_count = 0;
                while (true) {
                    echo "\n" . str_repeat("-", 40) . "\n";
                    echo FGd['CYN'] . " [>] Đang thực hiện Claim lần thứ " . ($claim_count + 1) . "...\n";
                    
                    // Khởi tạo Session 
                    $go_url = "{$this->host}/go/{$coin}";
                    $this->req($go_url, 'GET', null, $ck, "{$this->host}/faucet", $ua, $proxy);
                    _sle(0.5); 
                    
                    // LẤY CAPTCHA
                    $gen_payload = http_build_query(['action' => 'generate']);
                    $gen_res = $this->req("{$this->api_host}/api/captcha/", 'POST', $gen_payload, $ck, $this->depin_host, $ua, $proxy);
                    $req = json_decode($gen_res, true);
                    
                    if (empty($req) || !isset($req['captcha_id'])) {
                        echo FGd['RED'] . " [-] Không lấy được Captcha! Nghỉ 5s thử lại...\n";
                        _sle(5);
                        continue; // Thử lại claim
                    }
                    
                    $fp_id = md5(uniqid());
                    $result_str = $this->solve_with_sctg($gen_res);
                    
                    if (!$result_str) {
                        echo FGd['RED'] . " [-] Lỗi giải Captcha từ sctg! Nghỉ 5s thử lại...\n";
                        _sle(5);
                        continue; // Thử lại claim
                    }
                    
                    $click_x = 0; $click_y = 0;
                    if (preg_match('/x=(\d+)\D+y=(\d+)/i', $result_str, $matches)) {
                        $click_x = (int)$matches[1]; $click_y = (int)$matches[2];
                    } elseif (preg_match('/(\d+)\s*,\s*(\d+)/', $result_str, $matches)) {
                        $click_x = (int)$matches[1]; $click_y = (int)$matches[2];
                    }
                    
                    if (!$click_x || !$click_y) {
                        echo FGd['RED'] . " [-] Lỗi trích xuất tọa độ! Nghỉ 5s thử lại...\n";
                        _sle(5);
                        continue;
                    }
                    
                    // VERIFY
                    $v_payload = http_build_query([
                        'action' => 'verify',
                        'captcha_id' => $req['captcha_id'],
                        'click_x' => $click_x,
                        'click_y' => $click_y
                    ]);
                    $v_res = $this->req("{$this->api_host}/api/captcha/", 'POST', $v_payload, $ck, $this->depin_host, $ua, $proxy);
                    $verify = json_decode($v_res, true);
                    
                    if (!isset($verify['verified']) || !$verify['verified']) {
                        echo FGd['RED'] . " [-] Verify Captcha thất bại! Nghỉ 5s thử lại...\n";
                        _sle(5);
                        continue;
                    }
                    
                    // CLAIM
                    $c_payload = json_encode([
                        'fcj_id' => $fcj_id,
                        'capdata' => 'ok',
                        'captcha_id' => $req['captcha_id'],
                        'fp_id' => $fp_id
                    ]);
                    $c_res = $this->req("{$this->api_host}/api/fcj/claim.php", 'POST', $c_payload, $ck, $this->depin_host, $ua, $proxy, true);
                    $cla = json_decode($c_res, true);
                    
                    // XỬ LÝ KẾT QUẢ CLAIM
                    if (isset($cla['data']['rewards'])) {
                        $claim_count++;
                        echo FGd['GRN'] . " [+] CLAIM THÀNH CÔNG: +{$cla['data']['rewards']} HFC\n";
                        _sle(15); // Nghỉ 15s để tránh bị đánh dấu spam
                    } else {
                        $msg = isset($cla['message']) ? strtolower($cla['message']) : '';
                        
                        if (strpos($msg, 'wait') !== false || strpos($msg, 'cooldown') !== false) {
                            echo FGd['YLW'] . " [!] Server yêu cầu chờ: " . ($cla['message'] ?? '') . "\n";
                            if (preg_match('/(\d+)\s*second/i', $msg, $time_match)) {
                                $wait_time = (int)$time_match[1] + 2; 
                                _sle($wait_time);
                            } else {
                                _sle(60); 
                            }
                            continue; // Thử lại claim sau khi hết cooldown
                        } 
                        
                        // Nếu là các lỗi khác (Hết 500 lượt, expired, v.v.) -> Dừng vòng lặp claim
                        echo FGd['RED'] . " [-] Claim thất bại! Phản hồi: " . ($cla['message'] ?? $c_res) . "\n";
                        echo FGd['RED'] . " [!] Đã hết lượt hoặc gặp lỗi không thể phục hồi. Dừng Faucet tài khoản này!\n";
                        break; // Phá vỡ vòng lặp while(true), chuyển sang bước rút tiền
                    }
                }
                
                echo "\n" . FGd['GRN'] . " [*] Đã hoàn thành {$claim_count} lần Claim cho tài khoản này.\n";
                
                // === BƯỚC 3: KIỂM TRA SỐ DƯ VÀ RÚT TIỀN TỰ ĐỘNG ===
                echo FGd['CYN'] . " [>] Đang kiểm tra số dư để rút tiền...\n";
                $dash_html = $this->req($this->host . '/dashboard/', 'GET', null, $ck, $this->host . '/', $ua, $proxy);
                
                if (preg_match('/APPROVED.*?([\d\.]+)\s*<[^>]*>\s*HFC/is', $dash_html, $m)) {
                    $balance = (float)$m[1];
                    echo FGd['YLW'] . " [i] Số dư hiện tại: {$balance} HFC\n";
                    
                    if ($balance > 49) {
                        // CHỌN COIN NGẪU NHIÊN
                        $random_coin = $this->list_coins[array_rand($this->list_coins)];
                        echo FGd['CYN'] . " [>] Đang rút toàn bộ {$balance} HFC sang {$random_coin}...\n";
                        $this->withdraw($mail, $balance, $random_coin, $ck, $ua, $proxy);
                    } else {
                        echo FGd['RED'] . " [-] Số dư bằng 0, không thể rút.\n";
                    }
                } else {
                    echo FGd['RED'] . " [-] Không đọc được số dư từ Dashboard.\n";
                }
                
                // === BƯỚC 4: DỌN DẸP VÀ CHUYỂN TÀI KHOẢN ===
                echo FGd['CYN'] . " [>] Đang xóa dữ liệu Cookie của tài khoản này...\n";
                @unlink($ck); // Xóa file cookie
                unset($this->ctx[$idx]); // Xóa tài khoản khỏi danh sách chờ
                
                echo FGd['GRN'] . " [+] Hoàn tất tài khoản {$mail}.\n";
                _sle(2); // Nghỉ 2s trước khi sang tài khoản tiếp theo
            }
            
            if (!empty($this->ctx)) {
                styler("Waiting for next round", fn() => _sle(1));
            }
        }
        
        echo "\n" . str_repeat("=", 60) . "\n";
        echo FGd['GRN'] . " [*] ĐÃ HOÀN THÀNH TẤT CẢ TÀI KHOẢN TRONG DANH SÁCH!\n";
        echo str_repeat("=", 60) . "\n";
    }
    
    // === HÀM RÚT TIỀN TỰ ĐỘNG VỚI COIN ĐƯỢC TRUYỀN VÀO ===
    private function withdraw($mail, $amount, $coin, $ck, $ua, $proxy) {
        $amount = number_format($amount, 2, '.', '');
        
        $payload = http_build_query([
            'withdraw_coin' => $coin,
            'withdraw_email' => $mail,
            'withdraw_amount' => $amount
        ]);
        
        $res = $this->req($this->host . '/dashboard/', 'POST', $payload, $ck, $this->host . '/dashboard/', $ua, $proxy);
        
        if (strpos($res, 'error') !== false || strpos($res, 'invalid') !== false || strpos($res, 'Minimum') !== false) {
            echo FGd['RED'] . " [-] Rút tiền thất bại! Có thể số dư quá nhỏ.\n";
        } else {
            echo FGd['GRN'] . " [+] Đã gửi yêu cầu rút {$amount} HFC sang {$coin} thành công.\n";
        }
        _sle(2);
    }
    
    private function solve_with_sctg($jsonResponse) {
        $url = 'https://sctg.xyz/in.php';
        $data = [
            'key' => $this->sctg_key,
            'method' => 'surfebe',
            'body' => base64_encode($jsonResponse)
        ];
        
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/x-www-form-urlencoded']);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        $response = curl_exec($ch);
        
        if (strpos(trim($response), 'OK|') === 0) {
            $taskId = explode('|', trim($response), 2)[1];
        } else {
            echo FGd['RED'] . "   -> Lỗi gửi sctg: " . $response . "\n";
            return null;
        }
        
        echo FGd['YLW'] . "   -> Đang chờ sctg giải (Task ID: $taskId)...\n";
        
        $pollUrl = 'https://sctg.xyz/res.php?key=' . $this->sctg_key . '&id=' . $taskId . '&action=get';
        $startTime = time();
        while (time() - $startTime < 60) {
            sleep(1);
            $ch = curl_init($pollUrl);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 30);
            $pollResult = trim(curl_exec($ch));
            
            if (strpos($pollResult, 'NOT_READY') === false && strpos($pollResult, 'PROCESSING') === false) {
                if (strpos($pollResult, 'OK|') === 0) {
                    $parts = explode('|', $pollResult);
                    return trim($parts[1]);
                } else {
                    echo FGd['RED'] . "   -> sctg báo lỗi: " . $pollResult . "\n";
                    return null;
                }
            }
        }
        return null;
    }
    
    private function req($url, $method, $payload, $ck, $ref, $ua, $proxy, $is_json = false) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true); 
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_FRESH_CONNECT, true);
        curl_setopt($ch, CURLOPT_FORBID_REUSE, true);
        
        $parsed_ref = parse_url($ref);
        $origin = $parsed_ref['scheme'] . '://' . $parsed_ref['host'];

        $headers = [
            'X-Requested-With: XMLHttpRequest',
            'Accept: application/json, text/plain, */*',
            'Accept-Language: en-US,en;q=0.5',
            'Connection: close',
            "Origin: {$origin}", 
            'Sec-Fetch-Dest: empty',
            'Sec-Fetch-Mode: cors',
            'Sec-Fetch-Site: cross-site'
        ];
        
        if ($is_json) {
            $headers[] = 'Content-Type: application/json';
        } else {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        if ($ck) {
            curl_setopt($ch, CURLOPT_COOKIEJAR, $ck);
            curl_setopt($ch, CURLOPT_COOKIEFILE, $ck);
        }
        if ($ua) curl_setopt($ch, CURLOPT_USERAGENT, $ua);
        if ($ref) curl_setopt($ch, CURLOPT_REFERER, $ref);
        
        if ($proxy) {
            $parsed = parse_url($proxy);
            if ($parsed && isset($parsed['host'])) {
                curl_setopt($ch, CURLOPT_PROXY, $parsed['host'] . ':' . ($parsed['port'] ?? 80));
                if (isset($parsed['user'])) curl_setopt($ch, CURLOPT_PROXYUSERPWD, $parsed['user'] . ':' . ($parsed['pass'] ?? ''));
            }
        }
        
        if (strtoupper($method) === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }
        
        $res = curl_exec($ch);
        return $res;
    }
})->exec();
