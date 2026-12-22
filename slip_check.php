<?php
// ตรวจสลิปกับธนาคารผ่าน EasySlip ถ้าผ่านทุกข้อบิลจะเป็น "ชำระแล้ว" เอง
// ข้อไหนไม่ผ่านหรือไม่แน่ใจ ไม่ปฏิเสธเอง แต่รอเจ้าของหอพักตรวจเหมือนเดิม

const SLIP_BANK_CODES = [
    'กรุงเทพ' => '002', 'กสิกรไทย' => '004', 'กรุงไทย' => '006', 'ทหารไทยธนชาต (ttb)' => '011', 'ไทยพาณิชย์' => '014',
    'ซีไอเอ็มบี ไทย' => '022', 'ยูโอบี' => '024', 'กรุงศรีอยุธยา' => '025', 'ออมสิน' => '030', 'อาคารสงเคราะห์' => '033',
    'ธ.ก.ส.' => '034', 'อิสลามแห่งประเทศไทย' => '066', 'ทิสโก้' => '067', 'เกียรตินาคินภัทร' => '069', 'ไอซีบีซี (ไทย)' => '070', 'แลนด์ แอนด์ เฮ้าส์' => '073',
];
const SLIP_RECHECK_SECONDS = 60; // กันกดตรวจซ้ำรัวๆ จนโควต้าหมด

function slipConfig() {
    static $config = null;
    if ($config === null) {
        $config = is_file(__DIR__ . '/slip_config.php') ? require __DIR__ . '/slip_config.php' : [];
        if (!is_array($config)) $config = [];
    }
    return $config;
}

function slipCheckEnabled() {
    return !empty(slipConfig()['enabled']) && trim(slipConfig()['api_key'] ?? '') !== '';
}

// สลิปที่ยังไม่เคยตรวจ หรือครั้งก่อนตรวจไม่สำเร็จ
function canRecheckSlip($slip) {
    return slipCheckEnabled() && $slip['Status'] === 'Pending' && ($slip['CheckedAt'] === null || $slip['CheckRetry']);
}

// ส่งรูปไปถาม EasySlip คืน [ข้อมูลสลิป, เหตุผลที่ไม่ได้, ลองใหม่ได้ไหม]
function askEasySlip($path) {
    if (!is_file($path)) return [null, 'ไม่พบไฟล์สลิป', false];
    if (filesize($path) > 4 * 1024 * 1024) return [null, 'รูปใหญ่เกิน 4 MB ระบบตรวจอัตโนมัติไม่ได้', false];

    $curl = curl_init(slipConfig()['url'] ?? 'https://api.easyslip.com/v2/verify/bank');
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . trim(slipConfig()['api_key'])],
        CURLOPT_POSTFIELDS => ['image' => new CURLFile($path, mime_content_type($path), 'slip')],
    ]);
    $body = curl_exec($curl);
    $curlError = curl_error($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    $result = is_string($body) ? json_decode($body, true) : null;

    if (($result['success'] ?? null) === true && is_array($result['data']['rawSlip'] ?? null)) return [$result['data']['rawSlip'], '', false];

    $code = is_string($result['error']['code'] ?? null) ? $result['error']['code'] : '';
    // เก็บข้อความเต็มจาก EasySlip ไว้ใน log ของเซิร์ฟเวอร์ จะได้รู้ว่าตรวจไม่ได้เพราะอะไร
    $message = $result['error']['message'] ?? $result['message'] ?? '';
    $message = is_string($message) ? mb_substr(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $message) ?? '', 0, 300) : '';
    error_log('EasySlip: ' . ($code ?: ($curlError ?: 'unexpected response')) . " (HTTP $status)" . ($message !== '' ? " $message" : ''));
    $wait = ' รอหอพักตรวจสลิปนี้';
    if ($code === 'SLIP_NOT_FOUND') return [null, 'ตรวจอัตโนมัติไม่ได้ ไม่พบรายการโอนนี้ที่ธนาคาร หรืออ่าน QR code ในรูปไม่ได้' . $wait, false];
    if ($code === 'IMAGE_SIZE_TOO_LARGE') return [null, 'ตรวจอัตโนมัติไม่ได้ เพราะรูปใหญ่เกินไป' . $wait, false];
    if (in_array($code, ['INVALID_IMAGE_FORMAT', 'INVALID_IMAGE_TYPE', 'VALIDATION_ERROR'], true)) {
        return [null, 'ตรวจอัตโนมัติไม่ได้ เพราะไม่พบ QR code ในรูป หรือ QR ไม่ชัด' . $wait . ' ครั้งหน้าใช้สลิปที่แอปธนาคารบันทึกไว้หลังโอน ซึ่งมี QR code', false];
    }
    return [null, [
        'SLIP_PENDING' => 'ธนาคารยังไม่ส่งข้อมูลรายการนี้ รอประมาณ 5 นาทีแล้วตรวจใหม่',
        'QUOTA_EXCEEDED' => 'โควต้าตรวจสลิปของ EasySlip หมดแล้ว',
        'INVALID_API_KEY' => 'API key ของ EasySlip ไม่ถูกต้อง',
        'MISSING_API_KEY' => 'API key ของ EasySlip ไม่ถูกต้อง',
        'IP_NOT_ALLOWED' => 'EasySlip ไม่อนุญาต IP ของเครื่องนี้',
    ][$code] ?? 'ติดต่อระบบตรวจสลิปไม่ได้' . ($code ? " ($code)" : ''), true];
}

// เลขบัญชีในสลิปปิดบางหลักไว้ เช่น xxx-x-x5678-x เทียบเฉพาะหลักที่เห็น และต้องเห็นอย่างน้อย 3 หลัก
function maskedAccountMatches($masked, $account) {
    $masked = preg_replace('/[^0-9a-z*]/i', '', (string)$masked);
    $account = preg_replace('/\D/', '', (string)$account);
    if ($account === '' || strlen($masked) !== strlen($account)) return false;
    $seen = 0;
    for ($i = 0; $i < strlen($account); $i++) {
        if (!ctype_digit($masked[$i])) continue;
        if ($masked[$i] !== $account[$i]) return false;
        $seen++;
    }
    return $seen >= 3;
}

// ชื่อต้องตรงทั้งคำ ส่วนนามสกุลในสลิปมักถูกตัด เช่น "นาย สมชาย ใ" จึงเทียบแค่ส่วนต้น
function slipNameMatches($slipName, $accountName) {
    $words = function ($name) {
        $name = mb_strtolower(trim(is_string($name) ? $name : ''), 'UTF-8');
        $name = preg_replace('/^(นางสาว|นาง|นาย|น\.\s*ส\.?|ด\.\s*[ชญ]\.?|(mr|mrs|miss|ms)\b\.?)\s*/u', '', $name);
        $name = preg_replace('/[^\p{L}\p{M}\p{N}\s]/u', '', $name);
        return preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY);
    };
    $slip = $words($slipName);
    $account = $words($accountName);
    if (count($slip) < 2 || count($account) < 2 || array_shift($slip) !== array_shift($account)) return false;
    return str_starts_with(implode('', $account), implode('', $slip));
}

// คืนเหตุผลที่ยังยืนยันอัตโนมัติไม่ได้ หรือ '' ถ้าผ่านทุกข้อ
function slipProblem($raw, $bill, $owner) {
    $amount = $raw['amount']['amount'] ?? null;
    if (!is_numeric($amount)) return 'อ่านยอดเงินจากสลิปไม่ได้';
    $diff = round($amount - $bill['TotalAmount'], 2);
    if ($diff != 0) return 'ยอดโอน ' . baht($amount) . ' บาท ' . ($diff < 0 ? 'ขาด ' : 'เกิน ') . baht(abs($diff)) . ' บาท';

    $receiver = $raw['receiver'] ?? [];
    $account = $receiver['account'] ?? [];
    $bankCode = SLIP_BANK_CODES[$owner['BankName'] ?? ''] ?? null;
    if (!$bankCode) return 'หอพักยังไม่ได้ตั้งบัญชีรับเงิน';
    if (($receiver['bank']['id'] ?? '') !== $bankCode || ($account['bank']['type'] ?? '') !== 'BANKAC'
        || !maskedAccountMatches($account['bank']['account'] ?? '', $owner['BankAccount'])) return 'บัญชีผู้รับในสลิปไม่ตรงกับบัญชีของหอพัก';
    if (!slipNameMatches($account['name']['th'] ?? '', $owner['BankAccountName']) && !slipNameMatches($account['name']['en'] ?? '', $owner['BankAccountName'])) return 'ชื่อผู้รับในสลิปไม่ตรงกับชื่อบัญชีของหอพัก';

    $time = is_string($raw['date'] ?? null) ? strtotime($raw['date']) : false;
    if (!$time) return 'อ่านวันที่โอนจากสลิปไม่ได้';
    $billDate = min($bill['IssueDate'] ?? '9999', substr($bill['CreatedAt'], 0, 10));
    if (date('Y-m-d', $time) < $billDate) return 'โอนวันที่ ' . thaiDate(date('Y-m-d', $time)) . ' ซึ่งก่อนวันออกบิล';
    return '';
}

// ตรวจสลิปหนึ่งใบ คืน true ถ้ายืนยันการชำระให้แล้ว
function autoCheckSlip($pdo, $paymentId, $userId) {
    if (!slipCheckEnabled()) return false;
    $lock = null;
    try {
        // จองไว้ก่อน กันกดพร้อมกันสองครั้ง ถ้าหยุดกลางทางยังกดตรวจใหม่ได้
        $stmt = $pdo->prepare("UPDATE payments SET CheckedAt = NOW(), CheckRetry = 1, CheckNote = 'ตรวจสลิปไม่สำเร็จ' WHERE PaymentID = ? AND UserID = ? AND Status = 'Pending'
            AND (CheckedAt IS NULL OR (CheckRetry = 1 AND CheckedAt <= NOW() - INTERVAL " . SLIP_RECHECK_SECONDS . " SECOND))");
        $stmt->execute([$paymentId, $userId]);
        if ($stmt->rowCount() !== 1) return false;

        $stmt = $pdo->prepare("SELECT p.SlipFile, a.BankName, a.BankAccountName, a.BankAccount FROM payments p JOIN users u ON u.UserID = p.UserID JOIN admin a ON a.AdminID = u.AdminID WHERE p.PaymentID = ?");
        $stmt->execute([$paymentId]);
        $owner = $stmt->fetch();
        if (!$owner) return false;

        // ถามธนาคารก่อนเปิด transaction จะได้ไม่ล็อกบิลไว้ระหว่างรอ
        [$raw, $note, $retry] = askEasySlip(__DIR__ . '/uploads/slips/' . basename($owner['SlipFile']));
        $save = $pdo->prepare("UPDATE payments SET TransRef = ?, CheckNote = ?, CheckRetry = ? WHERE PaymentID = ? AND Status = 'Pending'");
        if (!$raw) {
            $save->execute([null, $note, (int)$retry, $paymentId]);
            return false;
        }
        $ref = is_string($raw['transRef'] ?? null) ? trim($raw['transRef']) : '';
        if ($ref === '' || strlen($ref) > 100) {
            $save->execute([null, 'อ่านเลขอ้างอิงของสลิปไม่ได้', 0, $paymentId]);
            return false;
        }

        // สลิปใบเดียวกันที่ส่งมาพร้อมกันหลายบิล ต้องตรวจทีละใบ
        $lock = 'slip_' . md5($ref);
        $stmt = $pdo->prepare("SELECT GET_LOCK(?, 10)");
        $stmt->execute([$lock]);
        if ((int)$stmt->fetchColumn() !== 1) {
            $lock = null;
            return false;
        }

        $pdo->beginTransaction();
        $save->execute([$ref, null, 0, $paymentId]);
        if ($save->rowCount() !== 1) { // เจ้าของหอพักตรวจไปแล้วระหว่างรอ
            $pdo->rollBack();
            return false;
        }
        $stmt = $pdo->prepare("SELECT b.* FROM bills b JOIN payments p ON p.BillID = b.BillID WHERE p.PaymentID = ? FOR UPDATE");
        $stmt->execute([$paymentId]);
        $bill = $stmt->fetch();
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE TransRef = ? AND PaymentID <> ?");
        $stmt->execute([$ref, $paymentId]);
        $problem = $stmt->fetchColumn() > 0 ? 'สลิปนี้เคยส่งมาแล้ว' : slipProblem($raw, $bill, $owner);
        if (!$problem && $bill['Status'] !== 'Pending') $problem = 'สถานะบิลเปลี่ยนไประหว่างตรวจ';

        if ($problem) {
            $save->execute([$ref, $problem, 0, $paymentId]);
        } else {
            $pdo->prepare("UPDATE payments SET Status = 'Approved', ReviewedAt = NOW(), CheckNote = 'ตรวจกับธนาคารผ่านแล้ว' WHERE PaymentID = ?")->execute([$paymentId]);
            $pdo->prepare("UPDATE bills SET Status = 'Paid' WHERE BillID = ?")->execute([$bill['BillID']]);
        }
        $pdo->commit();
        return !$problem;
    } catch (Throwable $e) { // ตรวจไม่ได้ก็ยังส่งสลิปสำเร็จ รอเจ้าของหอพักตรวจ
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Slip check: ' . $e);
        return false;
    } finally {
        if ($lock) $pdo->prepare("DO RELEASE_LOCK(?)")->execute([$lock]);
    }
}

// ยืนยันโดยระบบ ไม่ใช่แอดมินกดเอง
function slipAutoApproved($slip) {
    return $slip['Status'] === 'Approved' && $slip['ReceivedByAdminID'] === null;
}
