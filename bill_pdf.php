<?php
// บิลแบบ A4 สำหรับดาวน์โหลดเป็น PDF หรือพิมพ์ เฉพาะผู้เช่าเจ้าของบิล หรือ Admin เจ้าของสาขา
require 'config.php';
require 'ui.php';
requireLogin();
updateLateFees($pdo);

$stmt = $pdo->prepare("SELECT b.*, br.BranchName, br.Address, br.Phone, COALESCE(u.Username, b.RoomNumber, '-') AS Room, TRIM(CONCAT(COALESCE(u.FirstName, ''), ' ', COALESCE(u.LastName, ''))) AS TenantName
    FROM bills b JOIN branches br ON br.BranchID = b.BranchID LEFT JOIN users u ON u.UserID = b.UserID
    WHERE b.BillID = ? AND " . (isAdmin() ? 'br.AdminID' : 'b.UserID') . " = ?");
$stmt->execute([(int)($_GET['id'] ?? 0), isAdmin() ? $_SESSION['admin_id'] : $_SESSION['user_id']]);
$bill = $stmt->fetch();
if (!$bill) {
    http_response_code(404);
    exit('ไม่พบบิล');
}

$back = isAdmin() ? ($bill['UserID'] ? 'billing.php?branch_id=' . (int)$bill['BranchID'] . '&user_id=' . (int)$bill['UserID'] : 'report.php') : 'tenant_bills.php';
$title = 'บิลห้อง ' . $bill['Room'] . ' เดือน' . thaiMonth($bill['BillMonth']);
$data = [
    'file' => 'Bill-' . preg_replace('/[^\p{L}\p{M}\p{N}_-]+/u', '_', $bill['Room']) . '-' . $bill['BillMonth'] . '.pdf',
    'branch' => 'หอพักสาขา ' . $bill['BranchName'],
    'address' => trim(preg_replace('/\s+/u', ' ', (string)$bill['Address'])),
    'phone' => $bill['Phone'] ? 'โทร ' . $bill['Phone'] : '',
    'info' => [
        ['เลขที่บิล', sprintf('%06d', $bill['BillID'])],
        ['ประจำเดือน', thaiMonth($bill['BillMonth'])],
        ['ห้อง', $bill['Room']],
        ['วันออกบิล', thaiDate($bill['IssueDate'] ?? $bill['CreatedAt'])],
        ['ผู้เช่า', $bill['TenantName'] ?: '-'],
        ['ครบกำหนดชำระ', $bill['DueDate'] ? thaiDate($bill['DueDate']) : '-'],
    ],
    'lines' => array_map(fn($l) => [$l[0], $l[1], baht($l[2])], billLines($bill)),
    'total' => baht($bill['TotalAmount']) . ' บาท',
    'status' => ['Unpaid' => 'ค้างชำระ', 'Pending' => 'รอยืนยันสลิป', 'Paid' => 'ชำระแล้ว'][$bill['Status']],
    'statusColor' => ['Unpaid' => '#b4232c', 'Pending' => '#8a5300', 'Paid' => '#12714a'][$bill['Status']],
    'note' => $bill['Status'] === 'Unpaid' ? lateFeeText($bill) : '',
];
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($title) ?> | HoraDorm</title>
    <link rel="stylesheet" href="assets/app.css?v=<?= filemtime('assets/app.css') ?>">
    <?= pwaHead() ?>
    <script src="assets/app.js?v=<?= filemtime('assets/app.js') ?>"></script>
    <script src="assets/pdf.js?v=<?= filemtime('assets/pdf.js') ?>"></script>
</head>
<body class="bill-paper-page">
    <nav class="navbar">
        <div class="nav-brand">HoraDorm</div>
        <div class="nav-links">
            <a href="<?= htmlspecialchars($back) ?>">← กลับ</a>
            <a href="logout.php" class="btn-logout">ออกจากระบบ</a>
        </div>
    </nav>

    <main class="container medium">
        <div class="btn-row bill-paper-actions">
            <button type="button" class="btn-primary" id="download" disabled>ดาวน์โหลด PDF</button>
            <button type="button" class="btn-secondary" onclick="print()">พิมพ์</button>
        </div>
        <canvas class="bill-paper" id="paper" width="1654" height="2339" role="img" aria-label="<?= htmlspecialchars("$title ยอดรวม $data[total] $data[status]") ?>"></canvas>
    </main>

    <script>
        const bill = <?= json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
        const canvas = document.getElementById('paper');
        const ctx = canvas.getContext('2d');
        const LEFT = 70, RIGHT = 757; // กระดาษ A4 กว้าง 827 สูง 1169 หน่วย

        function text(value, x, y, { size = 16, weight = 400, color = '#221a35', align = 'left', width = RIGHT - LEFT } = {}) {
            ctx.font = `${weight} ${size}px Kanit, sans-serif`;
            ctx.fillStyle = color;
            ctx.textAlign = align;
            ctx.fillText(value, x, y, width);
        }
        function rule(y, color = '#ddd5ec') {
            ctx.fillStyle = color;
            ctx.fillRect(LEFT, y, RIGHT - LEFT, 1);
        }
        // ตัดบรรทัดตามคำไทย
        function wrap(value, size, width) {
            ctx.font = `400 ${size}px Kanit, sans-serif`;
            const words = window.Intl && Intl.Segmenter ? [...new Intl.Segmenter('th', { granularity: 'word' }).segment(value)].map(s => s.segment) : value.split(/(?= )/);
            const lines = [''];
            for (const word of words) {
                const last = lines[lines.length - 1];
                if (last && ctx.measureText(last + word).width > width) lines.push(word);
                else lines[lines.length - 1] = last + word;
            }
            return lines;
        }

        function draw() {
            ctx.setTransform(2, 0, 0, 2, 0, 0);
            ctx.fillStyle = '#fff';
            ctx.fillRect(0, 0, 827, 1170);
            ctx.fillStyle = '#6d28d9';
            ctx.fillRect(0, 0, 827, 10);

            text(bill.branch, LEFT, 82, { size: 26, weight: 600, width: 430 });
            text('ใบแจ้งค่าใช้จ่าย', RIGHT, 82, { size: 24, weight: 600, color: '#6d28d9', align: 'right', width: 230 });
            text(bill.status, RIGHT, 110, { size: 16, weight: 500, color: bill.statusColor, align: 'right' });
            let y = 110;
            for (const line of [...(bill.address ? wrap(bill.address, 15, 430).slice(0, 4) : []), bill.phone].filter(Boolean)) {
                text(line.trim(), LEFT, y, { size: 15, color: '#5f5674', width: 430 });
                y += 23;
            }

            y = Math.max(y + 8, 150);
            rule(y);
            bill.info.forEach(([label, value], i) => {
                const x = i % 2 ? 430 : LEFT;
                const rowY = y + 36 + Math.floor(i / 2) * 32;
                text(label, x, rowY, { color: '#5f5674', size: 15 });
                text(value, x + (i % 2 ? 125 : 95), rowY, { weight: 500, width: i % 2 ? 200 : 250 });
            });

            y += 130;
            ctx.fillStyle = '#f3ecfd';
            ctx.fillRect(LEFT, y, RIGHT - LEFT, 38);
            text('รายการ', LEFT + 14, y + 25, { weight: 500, size: 15 });
            text('จำนวนเงิน (บาท)', RIGHT - 14, y + 25, { weight: 500, size: 15, align: 'right' });
            y += 38;
            for (const [label, note, amount] of bill.lines) {
                text(label, LEFT + 14, y + 26, { width: 280 });
                if (note) text(note, 380, y + 26, { size: 14, color: '#5f5674', width: 230 });
                text(amount, RIGHT - 14, y + 26, { align: 'right', width: 130 });
                y += 40;
                rule(y);
            }
            text('ยอดรวมทั้งหมด', LEFT + 14, y + 42, { size: 19, weight: 600 });
            text(bill.total, RIGHT - 14, y + 42, { size: 24, weight: 600, color: '#6d28d9', align: 'right', width: 320 });
            if (bill.note) text(bill.note, LEFT + 14, y + 84, { size: 14, color: '#b4232c' });
        }

        const button = document.getElementById('download');
        button.addEventListener('click', async () => {
            const link = document.createElement('a');
            link.href = URL.createObjectURL(await pagesToPdf([canvas]));
            link.download = bill.file;
            document.body.append(link);
            link.click();
            link.remove();
            setTimeout(() => URL.revokeObjectURL(link.href), 60000);
        });

        // รอฟอนต์ก่อนวาด ถ้าโหลดไม่ได้ใช้ฟอนต์ของเครื่องแทน
        const fonts = [400, 500, 600].map(w => document.fonts.load(`${w} 16px Kanit`, 'กขA1'));
        Promise.race([Promise.allSettled(fonts), new Promise(done => setTimeout(done, 4000))]).then(() => { draw(); button.disabled = false; });
    </script>
</body>
</html>
