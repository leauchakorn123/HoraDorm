<?php
// ร่างสัญญาเช่า: เติมข้อมูลจากระบบให้ ส่วนที่ระบบไม่ได้เก็บให้พิมพ์เองก่อนสั่งพิมพ์ (จำไว้ในเบราว์เซอร์ ไม่ลงฐานข้อมูล)
require 'config.php';
require 'ui.php';
requireAdmin();

$branchId = (int)($_GET['branch_id'] ?? 0);
$userId = (int)($_GET['user_id'] ?? 0);
$branch = requireBranch($pdo, $branchId);
$stmt = $pdo->prepare("SELECT u.*, a.NationalID AS OwnerNationalID, a.Signature AS OwnerSignature, c.StartDate, c.EndDate, c.TenantSignature, c.SignedText, c.UpdatedAt AS ConfirmedAt, (SELECT b.RoomRent FROM bills b WHERE b.UserID = u.UserID ORDER BY b.BillMonth DESC, b.BillID DESC LIMIT 1) AS RoomRent
    FROM users u JOIN admin a ON a.AdminID = u.AdminID LEFT JOIN rental_contracts c ON c.UserID = u.UserID WHERE u.UserID = ? AND u.AdminID = ? AND u.BranchID = ?");
$stmt->execute([$userId, $_SESSION['admin_id'], $branchId]);
$tenant = $stmt->fetch();
if (!$tenant) redirect("documents.php?branch_id=$branchId");

// ยืนยันร่าง: เก็บไฟล์ PDF และเนื้อหาที่กรอกไว้ ให้หน้าเอกสารเลือกไฟล์นี้เพื่อส่งผู้เช่า
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $text = $_POST['draft_text'] ?? '';
    $file = $_FILES['draft_pdf'] ?? null;
    $list = is_string($text) && strlen($text) <= 200000 ? json_decode($text, true) : null;
    if (!$tenant['StartDate']) signatureReply('กรุณายืนยันวันที่สัญญาในหน้าเอกสารก่อน');
    if (!$tenant['OwnerSignature']) signatureReply('กรุณาเซ็นชื่อผู้ให้เช่าในหน้าเอกสารก่อน');
    if (($_POST['confirmed_at'] ?? '') !== $tenant['ConfirmedAt']) signatureReply('วันที่สัญญาเพิ่งถูกแก้ไข กรุณาโหลดหน้าใหม่');
    if (!$file || !is_array($list) || !$list || array_filter($list, 'is_string') !== $list) signatureReply('ข้อมูลร่างไม่ครบ กรุณาลองใหม่');
    if ($fileError = documentError($file, DOC_TYPES[0])) signatureReply($fileError);
    $hash = hash_file('sha256', $file['tmp_name']);
    if (!move_uploaded_file($file['tmp_name'], DOC_DIR . draftFile($userId))) signatureReply('เก็บไฟล์ร่างไม่สำเร็จ กรุณาลองใหม่');
    $pdo->prepare("UPDATE rental_contracts SET DraftText = ?, DraftHash = ?, UpdatedAt = UpdatedAt WHERE UserID = ?")->execute([$text, $hash, $userId]);
    $_SESSION['flash_success'] = 'ยืนยันร่างสัญญาแล้ว ระบบเลือกไฟล์ให้แล้ว กดบันทึกและส่งให้ผู้เช่าได้เลย';
    $_SESSION['flash_dates'] = true; // เปิดฟอร์มไว้
    signatureReply();
}

$dormName = preg_match('/^(หอพัก|หอ)/u', $branch['BranchName']) ? $branch['BranchName'] : 'หอพัก ' . $branch['BranchName'];
$tenantName = trim($tenant['FirstName'] . ' ' . $tenant['LastName']);

// ระยะเวลาเช่า นับวันสุดท้ายด้วย เช่น 1 มิ.ย. ถึง 31 มี.ค. = 10 เดือน
$length = '';
if ($tenant['StartDate']) {
    $gap = (new DateTime($tenant['StartDate']))->diff((new DateTime($tenant['EndDate']))->modify('+1 day'));
    $months = $gap->y * 12 + $gap->m;
    $length = trim(($months ? "$months เดือน " : '') . ($gap->d ? "$gap->d วัน" : ''));
}

// ช่องในสัญญา: มีข้อมูลก็เติมให้ ไม่มีเป็นเส้นประไว้พิมพ์หรือเขียนเอง
function blank($value, $hint, $width = 8, $attributes = '') {
    echo '<span class="blank" contenteditable="plaintext-only" role="textbox" aria-label="' . htmlspecialchars($hint) . '" data-hint="' . htmlspecialchars($hint) . '" style="min-width:min(' . $width . 'em, 100%)" ' . $attributes . '>' . htmlspecialchars((string)$value) . '</span>';
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>สัญญาเช่า <?= htmlspecialchars($tenant['Username']) ?> | HoraDorm</title>
    <link rel="stylesheet" href="assets/app.css?v=<?= filemtime('assets/app.css') ?>">
    <?= pwaHead() ?>
    <script src="assets/app.js?v=<?= filemtime('assets/app.js') ?>"></script>
    <script src="assets/pdf.js?v=<?= filemtime('assets/pdf.js') ?>"></script>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Sarabun:ital,wght@0,400;0,700;1,700&display=swap">
    <style>
        .paper { max-width: 210mm; margin: 0 auto; padding: 20mm 18mm; background: #fff; color: #111; border: 1px solid var(--line); border-radius: 6px; font: 16px/2 Sarabun, "Leelawadee UI", Thonburi, Tahoma, sans-serif; }
        .paper h1 { margin-bottom: 0.6em; text-align: center; font-size: 1.35em; color: inherit; }
        .paper p { margin-bottom: 0.5em; color: inherit; }
        .paper .right { text-align: right; }
        .paper .clause { text-indent: 4em; break-inside: avoid; }
        .paper .clause > * { text-indent: 0; }
        .blank { display: inline-block; max-width: 100%; padding: 0 0.5em; border-bottom: 1px dotted #444; line-height: 1.5; text-align: center; overflow-wrap: anywhere; }
        .paper .words { display: inline-block; max-width: 100%; }
        .words .blank { min-width: 8em !important; }
        .blank:empty { background: #fff7d6; }
        .blank:empty::before { content: attr(data-hint); color: #7a5b00; font-size: 0.82em; }
        .blank:focus { outline: 2px solid #7c3aed; outline-offset: 1px; }
        .blank.more { display: block; min-height: 5em; margin: 0.5em 0 1em; padding: 0.4em 0.6em; border: 1px dashed #999; text-align: left; white-space: pre-wrap; }
        .signs { display: grid; grid-template-columns: 1fr 1fr; gap: 2.4em 2em; margin-top: 3em; break-inside: avoid; text-align: center; }
        .signs div { line-height: 1.9; }
        .signed { display: inline-block; width: 12em; max-width: 60%; border-bottom: 1px dotted #444; line-height: 1; vertical-align: baseline; }
        .signed img { display: block; width: 100%; height: 3.2em; object-fit: contain; object-position: bottom; }
        /* กระดาษจำลองสำหรับสร้าง PDF หน้าตาเดียวกับตอนพิมพ์ ไม่ขึ้นกับขนาดจอ */
        .paper.sheet { position: absolute; left: -10000px; top: 0; width: 174mm; max-width: none; padding: 0; border: 0; font-size: 11.5pt; line-height: 1.85; animation: none; }
        .sheet .blank:empty { background: none; }
        .sheet .blank:empty::before { content: '\200b'; }
        .sheet .blank.more { margin: 0.5em 0; border: 0; padding: 0; min-height: 0; }
        .sheet .blank.more:empty { display: none; }
        @page { size: A4; margin: 20mm 18mm; @top-right { color: #111; content: "หน้า " counter(page) " จาก " counter(pages); font: italic bold 10pt Sarabun, "Leelawadee UI", Tahoma, sans-serif; } }
        @media (max-width: 600px) { .paper { padding: 24px 18px; } .paper .clause { text-indent: 2em; } .signs { grid-template-columns: 1fr; } }
        @media print {
            :root, :root[data-theme], body { background: #fff !important; color-scheme: light !important; } /* กันพื้นดำตอนใช้โหมดมืด */
            .navbar, .no-print, .theme-toggle { display: none !important; }
            .container { max-width: none !important; margin: 0 !important; padding: 0 !important; }
            .paper { max-width: none; padding: 0; border: 0; font-size: 11.5pt; line-height: 1.85; animation: none; }
            .blank:empty { background: none; }
            .blank:empty::before { content: '\200b'; }
            .blank.more { border: 0; padding: 0; min-height: 0; }
            .blank.more:empty { display: none; }
            .signs { grid-template-columns: 1fr 1fr; }
            .sheet { display: none; }
        }
        .paper.sheet .clause { text-indent: 4em; }
        .paper.sheet .signs { grid-template-columns: 1fr 1fr; }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="nav-brand">HoraDorm</div>
        <div class="nav-links">
            <a href="documents.php?branch_id=<?= $branchId ?>&user_id=<?= $userId ?>">← กลับหน้าเอกสาร</a>
            <a href="logout.php" class="btn-logout">ออกจากระบบ</a>
        </div>
    </nav>

    <main class="container">
        <div class="card no-print">
            <div class="header-section">
                <div>
                    <h2>ร่างสัญญาเช่า (ห้อง <?= htmlspecialchars($tenant['Username']) ?>)</h2>
                    <p>ช่องสีเหลืองคือข้อมูลที่ยังไม่มีในระบบ พิมพ์ลงบนสัญญาได้เลย หรือเว้นว่างไว้เขียนด้วยมือ</p>
                </div>
                <div class="btn-row">
                    <button type="button" class="btn-secondary" onclick="print()">พิมพ์ / บันทึกเป็น PDF</button>
                    <button type="button" class="btn-primary" id="confirm_draft">ยืนยันร่างสัญญา</button>
                </div>
            </div>
            <p class="form-note">กดยืนยันร่างสัญญา แล้วระบบจะเลือกไฟล์นี้ให้ในหน้าเอกสาร · สิ่งที่พิมพ์จะจำไว้ในเบราว์เซอร์เครื่องนี้<?php if (!$tenant['StartDate']): ?> · ยังไม่ได้กำหนดวันสัญญา <a href="documents.php?branch_id=<?= $branchId ?>&user_id=<?= $userId ?>">กำหนดในหน้าเอกสาร</a><?php endif; ?></p>
            <?php if ($tenant['TenantSignature']): ?><p class="form-note" id="sign_note" role="status"></p><?php endif; ?>
        </div>

        <article class="paper">
            <h1>สัญญาเช่า<?= htmlspecialchars($dormName) ?></h1>
            <p class="right">ทำที่ <?php blank($dormName, 'สถานที่ทำสัญญา', 10); ?></p>
            <p class="right">วันที่ <?php blank(thaiDate($tenant['ConfirmedAt'] ?: date('Y-m-d')), 'วันที่ทำสัญญา', 8); ?></p>

            <p class="clause">สัญญาเช่าหอพักฉบับนี้ทำขึ้นระหว่าง <?php blank('', 'ชื่อบริษัท (ถ้ามี)', 14); ?></p>
            <p>โดย <?php blank($branch['Name'], 'ชื่อผู้ให้เช่า', 12); ?> เลขบัตรประจำตัวประชาชน <?php blank(nationalIdText($tenant['OwnerNationalID']), 'เลขบัตรผู้ให้เช่า', 10); ?></p>
            <p>หมายเลขทะเบียนนิติบุคคล <?php blank('', 'ถ้ามี', 10); ?></p>
            <p>ที่อยู่ <?php blank($branch['Address'], 'ที่อยู่หอพัก', 24); ?></p>
            <p>โทรศัพท์ <?php blank($branch['Phone'], 'เบอร์หอพัก', 8); ?> อีเมล <?php blank($branch['Email'], 'อีเมลหอพัก', 12); ?></p>
            <p>ซึ่งต่อไปในสัญญาเช่าหอพักนี้จะเรียกว่า “ ผู้ให้เช่า ” ฝ่ายหนึ่งกับ</p>

            <p>( นาย / นาง / นางสาว ) <?php blank($tenantName, 'ชื่อผู้เช่า', 18); ?></p>
            <p>เลขบัตรประจำตัวประชาชน / เลขที่หนังสือเดินทาง <?php blank(nationalIdText($tenant['NationalID']), 'เลขบัตรผู้เช่า', 10); ?> อายุ <?php blank('', 'อายุ', 3); ?> ปี</p>
            <p>ที่อยู่ <?php blank($tenant['Address'], 'ที่อยู่ตามบัตรของผู้เช่า', 24); ?></p>
            <p>โทรศัพท์มือถือ <?php blank($tenant['Phone'], 'เบอร์ผู้เช่า', 8); ?> อีเมล <?php blank($tenant['Email'], 'อีเมลผู้เช่า', 12); ?></p>
            <p>ซึ่งต่อไปในสัญญานี้จะเรียกว่า “ ผู้เช่า ” อีกฝ่ายหนึ่ง ทั้งสองฝ่ายได้ตกลงทำสัญญาเช่าหอพักกันมีข้อความดังนี้</p>

            <p class="clause">ข้อ 1. ผู้ให้เช่าตกลงให้เช่าและผู้เช่าตกลงเช่าห้องพักเลขที่ <?php blank($tenant['RoomNumber'] ?: $tenant['Username'], 'เลขห้อง', 4); ?> โดยมีกำหนดระยะเวลาการเช่า <?php blank($length, 'กี่เดือน', 5); ?> ตั้งแต่วันที่ <?php blank($tenant['StartDate'] ? thaiDate($tenant['StartDate']) : '', 'วันเริ่มสัญญา', 8); ?> ครบกำหนดเวลาเช่าในวันที่ <?php blank($tenant['EndDate'] ? thaiDate($tenant['EndDate']) : '', 'วันสิ้นสุดสัญญา', 8); ?></p>

            <p class="clause">ข้อ 2. ผู้ให้เช่าตกลงให้ผู้เช่าชำระค่าเช่าเป็นรายเดือน เดือนละ <?php blank($tenant['RoomRent'] === null ? '' : units($tenant['RoomRent']), 'ค่าเช่า', 5, 'data-money="rent"'); ?> บาท <span class="words">( <?php blank('', 'ตัวอักษร', 8, 'data-words="rent"'); ?> )</span> และชำระค่าน้ำหน่วยละ <?php blank(units($branch['WaterRate']), 'บาท', 2); ?> บาท ค่าไฟฟ้าหน่วยละ <?php blank(units($branch['ElectricRate']), 'บาท', 2); ?> บาท และอื่นๆ ไม่เกินวันที่ <?php blank($branch['DueDay'], 'วันที่', 2); ?> ของทุกเดือน หากผู้เช่าไม่ชำระค่าเช่าตามกำหนด ผู้เช่ายินยอมให้ผู้ให้เช่าปรับหรือยึดเงินค่าประกันหอได้ทันที</p>

            <p class="clause">ข้อ 3. ผู้เช่าตกลงชำระค่าเช่าล่วงหน้าตามที่ผู้ให้เช่าเรียกเก็บจำนวน <?php blank('', 'ค่าเช่าล่วงหน้า', 5, 'data-money="advance"'); ?> บาท <span class="words">( <?php blank('', 'ตัวอักษร', 8, 'data-words="advance"'); ?> )</span> ไว้เรียบร้อยแล้วในวันที่ทำสัญญาเช่าหอพักฉบับนี้</p>

            <p class="clause">ข้อ 4. ผู้เช่าตกลงชำระเงินประกันตามที่ผู้ให้เช่าเรียกเก็บ จำนวน <?php blank('', 'เงินประกัน', 5, 'data-money="deposit"'); ?> บาท <span class="words">( <?php blank('', 'ตัวอักษร', 8, 'data-words="deposit"'); ?> )</span> ไว้เรียบร้อยแล้วในวันที่ทำสัญญาเช่าหอพักฉบับนี้</p>

            <p class="clause">ข้อ 5. ผู้เช่าต้องเช่าห้องพักเป็นเวลาอย่างน้อย <?php blank('', 'เช่น 2 เทอม', 6); ?> หากเลิกเช่าก่อนกำหนดผู้เช่ายินยอมให้ผู้ให้เช่ายึดเงินประกันห้องได้ และหากผู้เช่าจะบอกเลิกสัญญาเช่าเมื่อใดจะต้องแจ้งผู้ให้เช่าทราบล่วงหน้าอย่างน้อย <?php blank('', 'เช่น 30 วัน', 6); ?></p>

            <div class="blank more" contenteditable="plaintext-only" role="textbox" aria-multiline="true" aria-label="ข้อสัญญาเพิ่มเติม" data-hint="พิมพ์หรือวางข้อ 6 เป็นต้นไปตรงนี้ ถ้าเว้นว่างจะไม่แสดงตอนพิมพ์"></div>

            <div class="signs">
                <?php foreach (['ผู้ให้เช่า' => $branch['Name'], 'ผู้เช่า' => $tenantName, 'พยานคนที่ 1' => '', 'พยานคนที่ 2' => ''] as $role => $name): ?>
                <?php $signature = ['ผู้ให้เช่า' => $tenant['OwnerSignature'], 'ผู้เช่า' => $tenant['TenantSignature']][$role] ?? ''; ?>
                <div>ลงชื่อ <?php if ($signature): ?><span class="signed"<?= $role === 'ผู้เช่า' ? ' data-tenant-sign' : '' ?>><img src="<?= htmlspecialchars($signature) ?>" alt="ลายเซ็น<?= $role ?>"></span><?php else: ?>................................................<?php endif; ?> <?= explode('คน', $role)[0] ?><br>( <?php blank($name, "ชื่อ$role", 12); ?> )</div>
                <?php endforeach; ?>
            </div>
        </article>
    </main>

    <script>
        // จำนวนเงินเป็นตัวอักษร เช่น 3500 = สามพันห้าร้อยบาทถ้วน
        function bahtText(amount) {
            const digits = ['', 'หนึ่ง', 'สอง', 'สาม', 'สี่', 'ห้า', 'หก', 'เจ็ด', 'แปด', 'เก้า'], places = ['', 'สิบ', 'ร้อย', 'พัน', 'หมื่น', 'แสน'];
            const read = n => {
                if (n >= 1e6) return read(Math.floor(n / 1e6)) + 'ล้าน' + (n % 1e6 === 1 ? 'เอ็ด' : n % 1e6 ? read(n % 1e6) : '');
                return [...String(n)].map((d, i, all) => {
                    const place = all.length - 1 - i;
                    if (d === '0') return '';
                    if (place === 1) return (d === '1' ? '' : d === '2' ? 'ยี่' : digits[d]) + 'สิบ';
                    return (place === 0 && d === '1' && all.length > 1 ? 'เอ็ด' : digits[d]) + places[place];
                }).join('');
            };
            const [whole, part] = amount.toFixed(2).split('.').map(Number);
            return (whole || !part ? (read(whole) || 'ศูนย์') + 'บาท' : '') + (part ? read(part) + 'สตางค์' : 'ถ้วน');
        }
        // จำเฉพาะช่องที่พิมพ์ต่างจากข้อมูลในระบบ แยกตามผู้เช่า
        const draftKey = <?= json_encode('contract-' . $userId . '-' . $tenant['CreatedAt']) ?>;
        const boxes = [...document.querySelectorAll('.paper .blank:not([data-words])')], original = boxes.map(box => box.textContent);
        // ผู้เช่าเซ็นแล้ว เริ่มจากเนื้อหาฉบับที่เซ็น แม้ข้อมูลในระบบจะเปลี่ยนไปภายหลัง
        const signedText = <?= json_encode($tenant['TenantSignature'] ? $tenant['SignedText'] : null, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
        const signedList = signedText ? JSON.parse(signedText) : [];
        if (signedList.length === boxes.length) boxes.forEach((box, i) => { box.textContent = signedList[i]; });
        try {
            const draft = JSON.parse(localStorage.getItem(draftKey)) || {};
            boxes.forEach((box, i) => { if (typeof draft[i] === 'string') box.textContent = draft[i]; });
        } catch { /* อ่านไม่ได้ ใช้ข้อมูลจากระบบ */ }

        // ลายเซ็นผู้เช่าแสดงเฉพาะเมื่อเนื้อหาตรงกับฉบับที่เซ็น
        const paper = document.querySelector('.paper');
        const draftText = () => JSON.stringify(boxes.map(box => box.innerText.trim()));
        const tenantSign = document.querySelector('[data-tenant-sign]'), signPicture = tenantSign?.firstElementChild;
        function checkSign() {
            if (!tenantSign) return true;
            const same = draftText() === signedText;
            tenantSign.className = same ? 'signed' : '';
            tenantSign.replaceChildren(same ? signPicture : '................................................');
            document.getElementById('sign_note').textContent = same ? 'เนื้อหาตรงกับฉบับที่ผู้เช่าเซ็น ลายเซ็นครบทั้งสองฝ่าย' : 'เนื้อหาไม่ตรงกับฉบับที่ผู้เช่าเซ็น จึงไม่แสดงลายเซ็นผู้เช่า ถ้าส่งฉบับนี้ผู้เช่าต้องเซ็นใหม่';
            return same;
        }
        checkSign();
        paper.addEventListener('input', checkSign);

        const confirmDraft = document.getElementById('confirm_draft');
        confirmDraft.addEventListener('click', async () => {
            const empty = boxes.filter(box => !box.textContent.trim() && !/ถ้ามี|พยาน|ข้อ 6/.test(box.dataset.hint)).length;
            const notes = [empty ? `ยังมีช่องว่าง ${empty} ช่อง` : '', checkSign() ? '' : 'ผู้เช่าต้องเซ็นใหม่ เพราะเนื้อหาต่างจากฉบับที่เซ็นไว้'].filter(Boolean);
            if (!await ask('ยืนยันร่างสัญญานี้ใช่ไหม?\n' + (notes.join(' และ') || 'ระบบจะเลือกไฟล์นี้ให้ในหน้าเอกสาร'), { ok: 'ยืนยันร่างสัญญา' })) return;
            confirmDraft.disabled = true;
            confirmDraft.textContent = 'กำลังสร้างไฟล์...';
            let error = 'ยืนยันร่างไม่สำเร็จ กรุณาโหลดหน้าใหม่แล้วลองอีกครั้ง';
            try {
                const data = new FormData();
                data.set('draft_text', draftText());
                data.set('confirmed_at', <?= json_encode((string)$tenant['ConfirmedAt']) ?>);
                data.set('draft_pdf', await pagesToPdf(await drawContract(paper)), 'draft.pdf');
                error = (await (await fetch(location.href, { method: 'POST', body: data })).json()).error;
                if (!error) return location.href = <?= json_encode("documents.php?branch_id=$branchId&user_id=$userId") ?>;
            } catch (problem) { console.error(problem); }
            confirmDraft.disabled = false;
            confirmDraft.textContent = 'ยืนยันร่างสัญญา';
            tell(error);
        });
        addEventListener('pageshow', event => { if (event.persisted) location.reload(); }); // กดย้อนกลับมา

        paper.addEventListener('input', () => {
            const draft = {};
            boxes.forEach((box, i) => { const text = box.innerText.trim(); if (text !== original[i].trim()) draft[i] = text; });
            try { localStorage.setItem(draftKey, JSON.stringify(draft)); } catch { /* เบราว์เซอร์ไม่ให้เก็บ */ }
        });
        document.querySelectorAll('[data-money]').forEach(box => {
            const words = document.querySelector(`[data-words="${box.dataset.money}"]`);
            const update = () => {
                const text = box.textContent.replace(/[,\s]/g, '');
                words.textContent = /^\d{1,9}(\.\d{1,2})?$/.test(text) ? bahtText(Number(text)) : '';
            };
            box.addEventListener('input', update);
            update();
        });
        document.querySelectorAll('.blank:not(.more)').forEach(box => {
            box.addEventListener('keydown', event => { if (event.key === 'Enter') event.preventDefault(); });
        });
        // ลบจนหมดแล้วเบราว์เซอร์อาจเหลือ <br> ไว้
        document.addEventListener('focusout', event => { if (event.target.matches('.blank') && !event.target.textContent.trim()) event.target.textContent = ''; });
    </script>
</body>
</html>
