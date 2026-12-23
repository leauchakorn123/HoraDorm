<?php
// แจ้งเตือนแบบ push ไปที่มือถือหรือคอมที่ผู้ใช้กดอนุญาตไว้ (มาตรฐาน Web Push: RFC 8030, 8291, 8292)
// ส่งผ่านระบบของ Apple, Google หรือ Mozilla เอง ไม่ต้องสมัครบริการเพิ่ม ใช้งานจริงบนมือถือต้องเปิดเว็บผ่าน HTTPS

const PUSH_CONFIG_FILE = __DIR__ . '/push_config.php'; // กุญแจของเว็บนี้ สร้างเองครั้งแรก ห้ามแชร์
const PUSH_MAX_DEVICES = 10; // ต่อหนึ่งบัญชี

function b64url($data) {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function b64urlDecode($text) {
    if (!is_string($text) || !preg_match('/^[A-Za-z0-9_-]*={0,2}$/', $text)) return false;
    return base64_decode(strtr(rtrim($text, '='), '-_', '+/'), true);
}

// ---------- กุญแจ P-256 ----------
// สร้างจากเลขสุ่มเอง เพราะ openssl_pkey_new บน Windows ต้องมีไฟล์ openssl.cnf
function pushNewKey() {
    $order = 'ffffffff00000000ffffffffffffffffbce6faada7179e84f3b9cac2fc632551';
    do {
        $d = random_bytes(32);
        $hex = bin2hex($d);
    } while ($hex >= $order || trim($hex, '0') === '');
    $key = openssl_pkey_get_private(pushPrivatePem($d));
    if (!$key) throw new RuntimeException('Cannot load EC key');
    return $key;
}

function pushPrivatePem($d) {
    $der = hex2bin('30310201010420') . $d . hex2bin('a00a06082a8648ce3d030107');
    return "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n";
}

// กุญแจสาธารณะแบบ 65 ไบต์ (0x04 || x || y)
function pushRawPublic($key) {
    $ec = openssl_pkey_get_details($key)['ec'];
    return "\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
}

function pushPublicKey($raw) {
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $raw;
    return openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n");
}

// ---------- ตั้งค่า ----------
// sub ใน VAPID ต้องเป็นลิงก์ https ของเว็บ (Apple ไม่รับ localhost) จึงจำโดเมนจริงล่าสุดที่เปิดเว็บไว้
function pushHost() {
    $host = strtolower($_SERVER['HTTP_HOST'] ?? '');
    return preg_match('/^[a-z0-9.-]+(:\d+)?$/', $host) ? $host : '';
}

function isPublicHost($host) {
    $name = preg_replace('/:\d+$/', '', $host);
    return $name !== '' && $name !== 'localhost' && !filter_var($name, FILTER_VALIDATE_IP) && str_contains($name, '.');
}

function pushConfig() {
    static $config = null;
    if ($config !== null) return $config;
    $config = is_file(PUSH_CONFIG_FILE) ? require PUSH_CONFIG_FILE : null;
    $host = pushHost();
    $save = $fresh = false;
    if (!is_array($config) || empty($config['private']) || empty($config['public'])) {
        $key = pushNewKey();
        $ec = openssl_pkey_get_details($key)['ec'];
        $config = ['private' => b64url(str_pad($ec['d'], 32, "\0", STR_PAD_LEFT)), 'public' => b64url(pushRawPublic($key)), 'subject' => 'mailto:noreply@horadorm.invalid'];
        $save = $fresh = true;
    }
    if (isPublicHost($host) && ($config['subject'] ?? '') !== "https://$host") {
        $config['subject'] = "https://$host";
        $save = true;
    }
    if ($save && @file_put_contents(PUSH_CONFIG_FILE, "<?php\n// สร้างโดยระบบ (push.php) ห้ามแชร์ ถ้าลบไฟล์นี้ ทุกเครื่องต้องกดอนุญาตการแจ้งเตือนใหม่\nreturn " . var_export($config, true) . ";\n", LOCK_EX) === false) {
        error_log('Push: cannot write ' . PUSH_CONFIG_FILE);
        // กุญแจใหม่ที่บันทึกไม่ได้ จะเปลี่ยนทุกครั้งที่เปิดหน้า เครื่องต้องลงทะเบียนใหม่ตลอดและส่งไม่ผ่าน จึงหยุดไว้ก่อน
        if ($fresh) {
            $config = null;
            throw new RuntimeException('cannot write ' . basename(PUSH_CONFIG_FILE));
        }
    }
    return $config;
}

// ---------- เข้ารหัสข้อความ (RFC 8291, aes128gcm) ----------
// $senderKey กับ $salt ใส่ได้เฉพาะตอนทดสอบกับตัวอย่างใน RFC
function pushEncrypt($payload, $userPublic, $authSecret, $senderKey = null, $salt = null) {
    $senderKey ??= pushNewKey();
    $salt ??= random_bytes(16);
    $senderPublic = pushRawPublic($senderKey);
    $shared = openssl_pkey_derive(pushPublicKey($userPublic), $senderKey, 32);
    if ($shared === false) throw new RuntimeException('ECDH failed');
    $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $userPublic . $senderPublic, $authSecret);
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
    $cipher = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
    if ($cipher === false) throw new RuntimeException('Encrypt failed');
    return $salt . pack('N', 4096) . chr(65) . $senderPublic . $cipher . $tag;
}

// ---------- ยืนยันตัวเว็บ (VAPID, RFC 8292) ----------
function pushVapid($endpoint, $config) {
    static $cache = [];
    $parts = parse_url($endpoint);
    $audience = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    if (isset($cache[$audience])) return $cache[$audience];
    $data = b64url('{"typ":"JWT","alg":"ES256"}') . '.' . b64url(json_encode(['aud' => $audience, 'exp' => time() + 12 * 3600, 'sub' => $config['subject']], JSON_UNESCAPED_SLASHES));
    $key = openssl_pkey_get_private(pushPrivatePem(b64urlDecode($config['private'])));
    if (!$key || !openssl_sign($data, $der, $key, OPENSSL_ALGO_SHA256)) throw new RuntimeException('VAPID sign failed');
    return $cache[$audience] = 'vapid t=' . $data . '.' . b64url(derToRawSignature($der)) . ', k=' . $config['public'];
}

// ลายเซ็น ECDSA จาก OpenSSL เป็น DER แต่ JWT ใช้ r || s อย่างละ 32 ไบต์
function derToRawSignature($der) {
    $offset = 2 + (ord($der[1]) & 0x80 ? (ord($der[1]) & 0x7f) : 0);
    $raw = '';
    for ($i = 0; $i < 2; $i++) {
        $length = ord($der[$offset + 1]);
        $raw .= str_pad(ltrim(substr($der, $offset + 2, $length), "\0"), 32, "\0", STR_PAD_LEFT);
        $offset += 2 + $length;
    }
    return $raw;
}

// ---------- ส่ง ----------
// $messages = [[แถวจาก push_subscriptions, ข้อความ array], ...] ส่งพร้อมกันทั้งหมด
// เครื่องที่ยกเลิกไปแล้ว (404/410) ลบทิ้ง ส่งไม่สำเร็จไม่ทำให้งานหลักพัง
function sendPushes($pdo, $messages) {
    if (!$messages) return [];
    try {
        $config = pushConfig();
    } catch (Throwable $e) {
        error_log('Push config: ' . $e->getMessage());
        return [];
    }
    $multi = curl_multi_init();
    $handles = [];
    foreach ($messages as $i => [$row, $data]) {
        try {
            $body = pushEncrypt(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), b64urlDecode($row['P256dh']), b64urlDecode($row['Auth']));
            $curl = curl_init($row['Endpoint']);
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | (str_starts_with($row['Endpoint'], 'http://127.0.0.1:') ? CURLPROTO_HTTP : 0),
                CURLOPT_HTTPHEADER => [
                    'Authorization: ' . pushVapid($row['Endpoint'], $config),
                    'Content-Encoding: aes128gcm',
                    'Content-Type: application/octet-stream',
                    'TTL: 86400', // เครื่องปิดอยู่ เก็บไว้ส่งให้ภายใน 1 วัน
                    'Urgency: ' . ($data['urgency'] ?? 'normal'),
                ],
            ]);
            curl_multi_add_handle($multi, $curl);
            $handles[$i] = $curl;
        } catch (Throwable $e) {
            error_log('Push encrypt: ' . $e->getMessage());
        }
    }
    do {
        $status = curl_multi_exec($multi, $running);
        if ($running) curl_multi_select($multi, 1);
    } while ($running && $status === CURLM_OK);
    $failed = []; // ข้อผิดพลาดของการเชื่อมต่อ เช่น ต่อเครื่องปลายทางไม่ได้
    while ($info = curl_multi_info_read($multi)) if ($info['result'] !== CURLE_OK) $failed[spl_object_id($info['handle'])] = curl_strerror($info['result']);

    $results = [];
    $gone = $sent = [];
    foreach ($handles as $i => $curl) {
        $code = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $results[$i] = $code;
        $id = $messages[$i][0]['SubscriptionID'];
        if ($code >= 200 && $code < 300) $sent[] = $id;
        elseif (in_array($code, [404, 410], true)) $gone[] = $id;
        else error_log("Push: HTTP $code " . parse_url($messages[$i][0]['Endpoint'], PHP_URL_HOST) . ' ' . ($failed[spl_object_id($curl)] ?? substr((string)curl_multi_getcontent($curl), 0, 200)));
        curl_multi_remove_handle($multi, $curl);
        curl_close($curl);
    }
    curl_multi_close($multi);
    try {
        if ($gone) $pdo->prepare('DELETE FROM push_subscriptions WHERE SubscriptionID IN (' . implode(',', array_map('intval', $gone)) . ')')->execute();
        if ($sent) $pdo->prepare('UPDATE push_subscriptions SET LastSentAt = NOW() WHERE SubscriptionID IN (' . implode(',', array_map('intval', $sent)) . ')')->execute();
    } catch (Throwable $e) {
        error_log('Push cleanup: ' . $e->getMessage());
    }
    return $results;
}

// ---------- เครื่องของใครบ้าง ----------
// ใช้ได้เฉพาะเครื่องที่ลงทะเบียนตอนรหัสผ่านยังเป็นชุดปัจจุบัน เปลี่ยนผู้เช่าหรือเปลี่ยนรหัสแล้วเครื่องเก่าจะไม่ได้รับอีก
function pushDevices($pdo, $role, $ids) {
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $sql = $role === 'Tenant'
        ? "SELECT s.*, u.PasswordHash, u.IsActive FROM push_subscriptions s JOIN users u ON u.UserID = s.OwnerID WHERE s.Role = 'Tenant' AND s.OwnerID IN ($in)"
        : "SELECT s.*, a.PasswordHash, 1 AS IsActive FROM push_subscriptions s JOIN admin a ON a.AdminID = s.OwnerID WHERE s.Role = 'Admin' AND s.OwnerID IN ($in)";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($ids);
    $devices = $stale = [];
    foreach ($stmt->fetchAll() as $row) {
        if (!$row['IsActive']) continue; // ปิดบัญชีชั่วคราว เปิดอีกครั้งก็ได้รับต่อ
        if (!hash_equals(passStamp($row['PasswordHash']), $row['PassStamp'])) $stale[] = (int)$row['SubscriptionID'];
        else $devices[$row['OwnerID']][] = $row;
    }
    if ($stale) $pdo->prepare('DELETE FROM push_subscriptions WHERE SubscriptionID IN (' . implode(',', $stale) . ')')->execute();
    return $devices;
}

// เลขบนไอคอนแอป ให้ตรงกับจุดแดงในเว็บ
function tenantTodoCount($pdo, $userId) {
    $stmt = $pdo->prepare("SELECT
        (SELECT COUNT(*) FROM bills WHERE UserID = u.UserID AND Status = 'Unpaid')
        + (SELECT COUNT(*) FROM documents d WHERE d.UserID = u.UserID AND d.DocumentID > u.SeenDocumentID)
        + (SELECT COUNT(*) FROM announcements a WHERE (a.UserID = u.UserID OR (a.UserID IS NULL AND a.BranchID = u.BranchID)) AND a.PublishAt <= NOW() AND a.PublishAt > COALESCE(u.AnnouncementsSeenAt, u.CreatedAt, '2000-01-01'))
        FROM users u WHERE u.UserID = ?");
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

function ownerTodoCount($pdo, $adminId) {
    $stmt = $pdo->prepare("SELECT
        (SELECT COUNT(*) FROM payments p JOIN users u ON p.UserID = u.UserID JOIN branches b ON b.BranchID = u.BranchID WHERE b.AdminID = ? AND p.Status = 'Pending')
        + (SELECT COUNT(*) FROM repair_requests r JOIN branches b ON b.BranchID = r.BranchID WHERE b.AdminID = ? AND r.UserID IS NOT NULL AND r.Status IN ('New', 'Doing'))
        + (SELECT COUNT(*) FROM rental_contracts c JOIN users u ON u.UserID = c.UserID JOIN branches b ON b.BranchID = u.BranchID WHERE b.AdminID = ? AND " . SIGN_WAITING . ")");
    $stmt->execute([$adminId, $adminId, $adminId]);
    return (int)$stmt->fetchColumn();
}

// ส่งข้อความถึงหลายคนในครั้งเดียว $messages = [ID => [หัวข้อ, ข้อความ, หน้าที่เปิดเมื่อแตะ, tag]]
// $role คือ Tenant (ID = UserID) หรือ Admin (ID = AdminID) ข้อผิดพลาดเก็บลง log ไม่ทำให้งานหลักพัง
function notifyEach($pdo, $role, $messages) {
    try {
        $queue = [];
        foreach (pushDevices($pdo, $role, array_keys($messages)) as $id => $devices) {
            [$title, $body, $url, $tag] = $messages[$id] + [2 => '', 3 => ''];
            $data = ['title' => mb_strimwidth($title, 0, 100, '…', 'UTF-8'), 'body' => mb_strimwidth($body, 0, 200, '…', 'UTF-8'), 'url' => $url, 'tag' => $tag,
                'badge' => $role === 'Tenant' ? tenantTodoCount($pdo, $id) : ownerTodoCount($pdo, $id)];
            foreach ($devices as $device) $queue[] = [$device, $data];
        }
        return sendPushes($pdo, $queue);
    } catch (Throwable $e) {
        error_log('Notify: ' . $e->getMessage());
        return [];
    }
}

function notifyTenants($pdo, $userIds, $title, $body, $url = 'tenant_dashboard.php', $tag = '') {
    return notifyEach($pdo, 'Tenant', array_fill_keys(array_map('intval', (array)$userIds), [$title, $body, $url, $tag]));
}

function notifyOwner($pdo, $adminId, $title, $body, $url = 'branches.php', $tag = '') {
    return notifyEach($pdo, 'Admin', [(int)$adminId => [$title, $body, $url, $tag]]);
}

// เจ้าของหอของผู้เช่าคนนี้ และเลขห้องไว้ใส่ในข้อความ
function tenantOwner($pdo, $userId) {
    $stmt = $pdo->prepare("SELECT b.AdminID, b.BranchID, u.Username FROM users u JOIN branches b ON b.BranchID = u.BranchID WHERE u.UserID = ?");
    $stmt->execute([$userId]);
    return $stmt->fetch() ?: null;
}

// ผู้เช่าที่ได้รับประกาศนี้ (ทั้งสาขาหรือห้องเดียว)
function announcementTenants($pdo, $announcement) {
    if ($announcement['UserID']) return [(int)$announcement['UserID']];
    $stmt = $pdo->prepare("SELECT UserID FROM users WHERE BranchID = ?");
    $stmt->execute([$announcement['BranchID']]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

function notifyAnnouncement($pdo, $announcementId) {
    $stmt = $pdo->prepare("UPDATE announcements SET NotifiedAt = NOW() WHERE AnnouncementID = ? AND NotifiedAt IS NULL AND PublishAt <= NOW()");
    $stmt->execute([$announcementId]);
    if (!$stmt->rowCount()) return; // ส่งไปแล้ว หรือยังไม่ถึงเวลา
    $stmt = $pdo->prepare("SELECT * FROM announcements WHERE AnnouncementID = ?");
    $stmt->execute([$announcementId]);
    $news = $stmt->fetch();
    if ($news) notifyTenants($pdo, announcementTenants($pdo, $news), 'ประกาศ: ' . mb_strimwidth($news['Title'], 0, 80, '…', 'UTF-8'), mb_strimwidth(preg_replace('/\s+/u', ' ', $news['Content']), 0, 140, '…', 'UTF-8'), 'tenant_announcements.php', 'news-' . $news['AnnouncementID']);
}

// ---------- งานตามเวลา: ประกาศที่ตั้งเวลาไว้ และเตือนบิลใกล้ครบกำหนด ----------
// เรียกจาก cron_notify.php ทุก 15 นาที ถ้าโฮสต์ไม่มี cron หน้าแดชบอร์ดจะเรียกให้เองไม่เกิน 10 นาทีครั้ง
function runPushJobs($pdo) {
    $done = ['news' => 0, 'due' => 0, 'late' => 0];
    updateLateFees($pdo);

    // ประกาศที่ถึงเวลาแล้ว ถ้าเก่าเกิน 2 วัน (เช่นเพิ่งเปิดระบบ) ไม่ส่งย้อนหลัง
    $pdo->exec("UPDATE announcements SET NotifiedAt = NOW() WHERE NotifiedAt IS NULL AND PublishAt < NOW() - INTERVAL 2 DAY");
    foreach ($pdo->query("SELECT AnnouncementID FROM announcements WHERE NotifiedAt IS NULL AND PublishAt <= NOW()")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        notifyAnnouncement($pdo, $id);
        $done['news']++;
    }

    // เตือนบิล เฉพาะ 8 โมงเช้าถึง 2 ทุ่ม คนละครั้งต่อบิล
    $hour = (int)date('G');
    if ($hour >= 8 && $hour < 20) {
        foreach ([
            'due' => [1, "DueDate = CURDATE() + INTERVAL 1 DAY", 'บิลเดือน%s ครบกำหนดพรุ่งนี้', 'ยอด %s บาท ชำระก่อนครบกำหนดจะได้ไม่เสียค่าปรับ'],
            'late' => [2, "DueDate < CURDATE() AND DueDate >= CURDATE() - INTERVAL 3 DAY", 'บิลเดือน%s เลยกำหนดชำระแล้ว', 'ยอดตอนนี้ %s บาท กรุณาชำระและส่งสลิป'],
        ] as $kind => [$bit, $when, $title, $body]) {
            $bills = $pdo->query("SELECT BillID, UserID, BillMonth, TotalAmount FROM bills WHERE Status = 'Unpaid' AND UserID IS NOT NULL AND DueDate IS NOT NULL AND $when AND (Reminded & $bit) = 0")->fetchAll();
            $messages = [];
            foreach ($bills as $bill) {
                // ทำเครื่องหมายก่อนส่ง cron สองรอบซ้อนกันจะได้ไม่เตือนซ้ำ
                $stmt = $pdo->prepare("UPDATE bills SET Reminded = Reminded | $bit WHERE BillID = ? AND (Reminded & $bit) = 0");
                $stmt->execute([$bill['BillID']]);
                if (!$stmt->rowCount() || isset($messages[$bill['UserID']])) continue;
                $messages[$bill['UserID']] = [sprintf($title, thaiMonth($bill['BillMonth'])), sprintf($body, baht($bill['TotalAmount'])), 'tenant_bills.php', 'bill-' . $bill['BillID']];
            }
            if ($messages) notifyEach($pdo, 'Tenant', $messages);
            $done[$kind] = count($messages);
        }
    }

    // เครื่องที่ไม่ได้เปิดแอปเกิน 90 วัน และการจำล็อกอินที่หมดอายุ
    $pdo->exec("DELETE FROM push_subscriptions WHERE UpdatedAt < NOW() - INTERVAL 90 DAY");
    $pdo->exec("DELETE FROM remember_tokens WHERE ExpiresAt < NOW()");
    return $done;
}

// ใช้แทน cron: เรียกจากหน้าแดชบอร์ด ทำงานจริงไม่เกิน 10 นาทีครั้ง
function pushJobsIfDue($pdo) {
    $tick = __DIR__ . '/uploads/.push_tick';
    if (is_file($tick) && filemtime($tick) > time() - 600) return;
    $lock = @fopen($tick, 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return; // อีกหน้ากำลังทำอยู่
    touch($tick);
    try {
        runPushJobs($pdo);
    } catch (Throwable $e) {
        error_log('Push jobs: ' . $e->getMessage());
    }
    flock($lock, LOCK_UN);
    fclose($lock);
}

// สลิปใหม่: แจ้งเจ้าของหอ ว่ารอตรวจ หรือระบบตรวจผ่านแล้ว
function notifySlip($pdo, $paymentId, $approved) {
    try {
        $stmt = $pdo->prepare("SELECT p.AmountPaid, p.UserID, bl.BillMonth, b.AdminID, b.BranchID, u.Username FROM payments p JOIN bills bl ON bl.BillID = p.BillID JOIN users u ON u.UserID = p.UserID JOIN branches b ON b.BranchID = u.BranchID WHERE p.PaymentID = ?");
        $stmt->execute([$paymentId]);
        $slip = $stmt->fetch();
        if (!$slip) return;
        notifyOwner($pdo, $slip['AdminID'], ($approved ? 'ได้รับเงินแล้ว ห้อง ' : 'สลิปใหม่รอตรวจ ห้อง ') . $slip['Username'],
            'บิลเดือน' . thaiMonth($slip['BillMonth']) . ' ยอด ' . baht($slip['AmountPaid']) . ' บาท' . ($approved ? ' ระบบตรวจสลิปผ่านแล้ว' : ''),
            "billing.php?branch_id={$slip['BranchID']}&user_id={$slip['UserID']}", 'slip-' . $paymentId);
    } catch (Throwable $e) {
        error_log('Notify slip: ' . $e->getMessage());
    }
}
