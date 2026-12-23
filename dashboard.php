<?php
require 'config.php';
require 'ui.php';
require_once 'push.php';
requireAdmin();
pushJobsIfDue($pdo); // ประกาศที่ตั้งเวลาไว้ และเตือนบิลใกล้ครบกำหนด ถ้าโฮสต์ไม่ได้ตั้ง cron
$branchId = requireBranch($pdo)['BranchID'];

$flash_success = $_SESSION['flash_success'] ?? '';
$flash_error = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$stmt = $pdo->prepare("SELECT a.*, b.BranchID, b.BranchName, b.Address, b.Phone, b.Email as BranchEmail FROM admin a JOIN branches b ON b.BranchID = ? WHERE a.AdminID = ?");
$stmt->execute([$branchId, $_SESSION['admin_id']]);
$admin = $stmt->fetch();

$stmt = $pdo->prepare("SELECT u.*, c.EndDate AS ContractEnd FROM users u LEFT JOIN rental_contracts c ON c.UserID = u.UserID WHERE u.AdminID = ? AND u.BranchID = ? ORDER BY u.CreatedAt DESC");
$stmt->execute([$_SESSION['admin_id'], $branchId]);
$users = $stmt->fetchAll();
$activeCount = count(array_filter($users, fn($u) => ($u['IsActive'] ?? 1) == 1));

// ผู้เช่าที่ส่งสลิปมาและรอตรวจสอบ
$stmt = $pdo->prepare("SELECT p.UserID, COUNT(*) FROM payments p JOIN users u ON p.UserID = u.UserID WHERE p.Status = 'Pending' AND u.AdminID = ? AND u.BranchID = ? GROUP BY p.UserID");
$stmt->execute([$_SESSION['admin_id'], $branchId]);
$slipCount = $stmt->fetchAll(PDO::FETCH_KEY_PAIR); // [UserID => จำนวนสลิป]
$repairCount = openRepairs($pdo, $branchId);
$signedUsers = waitingSigns($pdo, $branchId);
$todoOf = fn($id) => ($slipCount[$id] ?? 0) + ($repairCount[$id] ?? 0) + (int)in_array($id, $signedUsers); // เรื่องค้างของแต่ละห้อง

// สาขาทั้งหมดสำหรับเมนูสลับสาขา
$stmt = $pdo->prepare("SELECT BranchID, BranchName FROM branches WHERE AdminID = ? ORDER BY BranchID");
$stmt->execute([$_SESSION['admin_id']]);
$branches = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= titleCount(array_sum(array_map($todoOf, array_column($users, 'UserID')))) ?>แดชบอร์ด | HoraDorm</title>
    <link rel="stylesheet" href="assets/app.css?v=<?= filemtime('assets/app.css') ?>">
    <?= pwaHead(false, true) ?>
    <script src="assets/app.js?v=<?= filemtime('assets/app.js') ?>"></script>
</head>
<body>
    <nav class="navbar">
        <div class="nav-brand">HoraDorm</div>
        <div class="nav-links">
            <span>สวัสดี, <?= htmlspecialchars($admin['FirstName'] ?: $admin['UserID']) ?></span>
            <select class="branch-switch" aria-label="สลับสาขา" autocomplete="off" onchange="location.href = this.value">
                <?php foreach ($branches as $b): ?>
                <option value="branches.php?select=<?= (int)$b['BranchID'] ?>" <?= $b['BranchID'] == $branchId ? 'selected' : '' ?>>สาขา <?= htmlspecialchars($b['BranchName']) ?></option>
                <?php endforeach; ?>
                <option value="branches.php">ดูสาขาทั้งหมด / สร้างใหม่</option>
            </select>
            <a href="create_user.php" class="nav-extra">สร้างบัญชีผู้ใช้</a>
            <a href="edit_profile.php" class="nav-extra">แก้ไขข้อมูล</a>
            <a href="logout.php" class="btn-logout">ออกจากระบบ</a>
        </div>
    </nav>

    <div class="container">
        
        <!-- Flash Message -->
        <?php if ($flash_success): ?>
            <div class="alert alert-success"><?= htmlspecialchars($flash_success) ?></div>
        <?php endif; ?>
        <?php if ($flash_error): ?>
            <div class="alert alert-error"><?= htmlspecialchars($flash_error) ?></div>
        <?php endif; ?>

        <!-- Welcome Banner -->
        <div class="welcome-banner">
            <h2>ยินดีต้อนรับกลับ</h2>
            <p><?= htmlspecialchars(trim(($admin['Title'] ?? '') . ' ' . $admin['FirstName'] . ' ' . $admin['LastName'])) ?><br>สาขา <strong><?= htmlspecialchars($admin['BranchName'] ?? '-') ?></strong></p>
        </div>

        <!-- Info Cards -->
        <div class="grid-2">
            <div class="card">
                <h2>ข้อมูลบัญชีเจ้าของ</h2>
                <div class="info-row"><strong>ชื่อ:</strong><span><?= htmlspecialchars(trim(($admin['Title'] ?? '') . ' ' . $admin['FirstName'] . ' ' . $admin['LastName'])) ?></span></div>
                <div class="info-row"><strong>UserID:</strong><span><?= htmlspecialchars($admin['UserID']) ?></span></div>
                <div class="info-row"><strong>อีเมล:</strong><span><?= htmlspecialchars($admin['Email'] ?: '-') ?></span></div>
                <div class="info-row"><strong>เลขบัตรประชาชน:</strong><span><?= htmlspecialchars(nationalIdText($admin['NationalID'], true) ?: '-') ?></span></div>
                <div class="info-row"><strong>ธนาคาร:</strong><span><?= htmlspecialchars($admin['BankName'] ?: '-') ?></span></div>
                <div class="info-row"><strong>ชื่อบัญชี:</strong><span><?= htmlspecialchars($admin['BankAccountName'] ?: '-') ?></span></div>
                <div class="info-row"><strong>เลขที่บัญชี:</strong><span><?= htmlspecialchars(bankAccountText($admin['BankAccount']) ?: '-') ?></span></div>
                <p>
                    <a href="edit_profile.php" class="btn-primary">แก้ไขข้อมูล</a>
                </p>
            </div>

            <div class="card">
                <h2>ข้อมูลสาขา</h2>
                <div class="info-row"><strong>ชื่อสาขา:</strong><span><?= htmlspecialchars($admin['BranchName'] ?: '-') ?></span></div>
                <div class="info-row"><strong>ที่อยู่:</strong><span><?= htmlspecialchars($admin['Address'] ?: '-') ?></span></div>
                <div class="info-row"><strong>โทร:</strong><span><?= htmlspecialchars($admin['Phone'] ?: '-') ?></span></div>
                <div class="info-row"><strong>อีเมล:</strong><span><?= htmlspecialchars($admin['BranchEmail'] ?: '-') ?></span></div>
                <p>
                    <a href="report.php?branch=<?= (int)$branchId ?>" class="btn-primary">ดูรายงานรายได้</a>
                </p>
            </div>
        </div>

        <!-- Users Table -->
        <div class="card">
            <!-- ใช้ Form ครอบส่วนหัวและตาราง เพื่อให้ส่งค่าที่ติ๊กถูกไปให้ delete_user.php ได้ -->
            <form method="POST" action="delete_user.php" id="bulkDeleteForm">
                <div class="header-section">
                    <div>
                        <h2>รายชื่อผู้ใช้ (<span id="activeCount"><?= $activeCount ?></span> คน)</h2>
                        <p>เปิดใช้งานอยู่ จากทั้งหมด <?= count($users) ?> คน</p>
                    </div>
                    <div class="btn-row">
                        
                        <!-- ปุ่มลบที่เลือก (โชว์เมื่อมีการติ๊ก) -->
                        <button type="submit" id="btnDeleteBulk" class="btn-danger" data-confirm="ลบผู้ใช้ที่เลือกไว้ทั้งหมดใช่ไหม?&#10;ลบแล้วกู้คืนไม่ได้">
                            ลบที่เลือก
                        </button>

                        <a href="bill_all.php?branch_id=<?= (int)$branchId ?>" class="btn-secondary">ออกบิลทุกห้อง</a>
                        <a href="bulk_create_user.php" class="btn-secondary" data-confirm="สร้าง User ตัวอย่าง 20 คนในสาขานี้ใช่ไหม?" data-ok="สร้าง">สุ่มสร้าง 20 User</a>
                        <a href="create_user.php" class="btn-primary">สร้างบัญชีใหม่</a>
                    </div>
                </div>

                <?php if (empty($users)): ?>
                    <div class="empty">
                        <strong>ยังไม่มีผู้ใช้ในระบบ</strong>
                        <a href="create_user.php" class="btn-primary">สร้างบัญชีแรก</a>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table>
                            <thead>
                                <tr>
                                    <!-- Checkbox Select All -->
                                    <th class="center">
                                        <input type="checkbox" id="selectAll">
                                    </th>
                                    <th>ชื่อผู้ใช้ (Username)</th>
                                    <th>ชื่อ-นามสกุล</th>
                                    <th>บทบาท</th>
                                    <th class="center">เปิดใช้งาน</th>
                                    <th>สิ้นสุดสัญญา</th>
                                    <th>วันที่สร้าง</th>
                                    <th class="center">จัดการ</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($users as $user): $isActive = ($user['IsActive'] ?? 1) == 1; ?>
                                <tr class="<?= $isActive ? '' : 'is-off' ?>">
                                    <!-- Checkbox ของแต่ละแถว -->
                                    <td class="center">
                                        <input type="checkbox" name="ids[]" value="<?= $user['UserID'] ?>" class="user-checkbox">
                                    </td>
                                    <td><strong class="editable-username" data-id="<?= $user['UserID'] ?>" title="ดับเบิลคลิกเพื่อแก้ไข"><?= htmlspecialchars($user['Username']) ?></strong>
                                        <span data-live="user-<?= (int)$user['UserID'] ?>"><?php if (!empty($admin['BranchID']) && isset($slipCount[$user['UserID']])): ?>
                                        <a href="billing.php?branch_id=<?= (int)$admin['BranchID'] ?>&user_id=<?= $user['UserID'] ?>" class="slip-badge">สลิปรอตรวจ</a>
                                        <?php endif; ?>
                                        <?php if ($n = $repairCount[$user['UserID']] ?? 0): ?>
                                        <a href="repair_requests.php?branch_id=<?= (int)$branchId ?>&user_id=<?= (int)$user['UserID'] ?>" class="slip-badge repair-badge">แจ้งซ่อม <?= (int)$n ?></a>
                                        <?php endif; ?>
                                        <?php if (in_array($user['UserID'], $signedUsers)): ?>
                                        <a href="documents.php?branch_id=<?= (int)$branchId ?>&user_id=<?= (int)$user['UserID'] ?>" class="slip-badge sign-badge">ลายเซ็นผู้เช่า 1</a>
                                        <?php endif; ?></span>
                                    </td>
                                    <td><?= htmlspecialchars(trim(($user['FirstName'] ?? '') . ' ' . ($user['LastName'] ?? ''))) ?: '-' ?></td>
                                    <td>
                                        <?php
                                        $roleMap = [
                                            'Staff' => 'พนักงาน',
                                            'Tenant' => 'ผู้เช่า',
                                            'Technician' => 'ช่างซ่อม',
                                        ];
                                        echo $roleMap[$user['Role']] ?? htmlspecialchars($user['Role']);
                                        ?>
                                    </td>
                                    <td class="center">
                                        <label class="switch">
                                            <input type="checkbox" class="status-toggle" data-id="<?= $user['UserID'] ?>" aria-label="เปิดใช้งาน <?= htmlspecialchars($user['Username']) ?>" autocomplete="off" <?= $isActive ? 'checked' : '' ?>>
                                            <span class="slider"></span>
                                        </label>
                                    </td>
                                    <td class="nowrap"><?= $user['ContractEnd'] ? thaiDate($user['ContractEnd']) . ' ' . contractBadge($user['ContractEnd']) : '<a href="documents.php?branch_id=' . (int)$branchId . '&user_id=' . (int)$user['UserID'] . '">กำหนดสัญญา</a>' ?></td>
                                    <td class="nowrap"><?= $user['CreatedAt'] ? thaiDate($user['CreatedAt']) : '-' ?></td>
                                    <td>
                                        <div class="action-btns">
                                            <?php if (!empty($admin['BranchID'])): ?>
                                            <a href="room_management.php?id=<?= (int)$admin['BranchID'] ?>&user_id=<?= $user['UserID'] ?>" class="btn-action btn-manage" data-live="manage-<?= (int)$user['UserID'] ?>">จัดการ<?= redDot($todoOf($user['UserID'])) ?></a>
                                            <?php endif; ?>
                                            <a href="edit_user.php?id=<?= $user['UserID'] ?>" class="btn-action btn-edit">แก้ไข</a>
                                            
                                            <!-- ปุ่มลบรายคน ส่งเฉพาะ delete_id ไม่เกี่ยวกับรายการที่ติ๊ก -->
                                            <button type="submit" name="delete_id" value="<?= $user['UserID'] ?>" class="btn-action btn-delete"
                                                    data-confirm="ลบผู้ใช้ <?= htmlspecialchars($user['Username']) ?> ใช่ไหม?&#10;ลบแล้วกู้คืนไม่ได้">ลบ</button>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </form>
        </div>
    </div>

    <!-- JavaScript จัดการ Checkbox -->
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const selectAll = document.getElementById('selectAll');
            const checkboxes = document.querySelectorAll('.user-checkbox');
            const btnDeleteBulk = document.getElementById('btnDeleteBulk');

            // ฟังก์ชันอัปเดตปุ่มลบ (โชว์/ซ่อน ตามจำนวนที่ติ๊ก)
            function updateDeleteButton() {
                const checkedCount = document.querySelectorAll('.user-checkbox:checked').length;
                if (checkedCount > 0) {
                    btnDeleteBulk.style.display = 'inline-flex';
                    btnDeleteBulk.innerHTML = `ลบที่เลือก (${checkedCount})`;
                } else {
                    btnDeleteBulk.style.display = 'none';
                }
            }

            // เมื่อกด Select All
            if (selectAll) {
                selectAll.addEventListener('change', function() {
                    checkboxes.forEach(cb => cb.checked = selectAll.checked);
                    updateDeleteButton();
                });
            }

            // เมื่อกด Checkbox แต่ละอัน
            checkboxes.forEach(cb => {
                cb.addEventListener('change', function() {
                    // ถ้าติ๊กไม่ครบทุกอัน ให้ Select All ยกเลิกการติ๊ก
                    if (selectAll) {
                        selectAll.checked = document.querySelectorAll('.user-checkbox:checked').length === checkboxes.length;
                    }
                    updateDeleteButton();
                });
            });

            // สวิตช์เปิด/ปิดผู้ใช้ และนับจำนวนที่เปิดใช้งาน
            const toggles = document.querySelectorAll('.status-toggle');
            function refreshStatus(toggle) {
                toggle.closest('tr').classList.toggle('is-off', !toggle.checked);
                document.getElementById('activeCount').textContent = document.querySelectorAll('.status-toggle:checked').length;
            }
            toggles.forEach(toggle => {
                toggle.addEventListener('change', async () => {
                    refreshStatus(toggle);
                    toggle.disabled = true;
                    const formData = new FormData();
                    formData.append('id', toggle.dataset.id);
                    formData.append('active', toggle.checked ? '1' : '0');
                    try {
                        const response = await fetch('toggle_user_status.php', { method: 'POST', body: formData });
                        const data = await response.json();
                        if (data.status !== 'success') throw new Error(data.message);
                        showToast(toggle.checked ? 'เปิดใช้งานแล้ว' : 'ปิดใช้งานแล้ว');
                    } catch (error) {
                        toggle.checked = !toggle.checked;
                        refreshStatus(toggle);
                        tell('เปลี่ยนสถานะไม่สำเร็จ\nกรุณาลองใหม่');
                    }
                    toggle.disabled = false;
                });
            });

            // ดับเบิลคลิก Username เพื่อแก้ไข
            document.querySelectorAll('.editable-username').forEach(el => {
                el.addEventListener('dblclick', function() {
                    const currentUsername = el.textContent.trim();
                    const input = document.createElement('input');
                    input.type = 'text';
                    input.maxLength = 50;
                    input.value = currentUsername;
                    input.className = 'username-input';

                    el.style.display = 'none';
                    el.parentNode.appendChild(input);
                    input.focus();
                    input.select();

                    let finished = false; // กันการบันทึกซ้ำจาก Enter + blur
                    function close() {
                        finished = true;
                        input.remove();
                        el.style.display = '';
                    }

                    async function save() {
                        if (finished) return;
                        const newUsername = input.value.trim();
                        close();
                        if (newUsername === '' || newUsername === currentUsername) return;

                        const formData = new FormData();
                        formData.append('id', el.dataset.id);
                        formData.append('username', newUsername);
                        try {
                            const response = await fetch('update_username_ajax.php', { method: 'POST', body: formData });
                            const data = await response.json();
                            if (data.status === 'success') {
                                el.textContent = newUsername;
                                el.closest('tr').querySelector('.btn-delete').dataset.confirm = `ลบผู้ใช้ ${newUsername} ใช่ไหม?\nลบแล้วกู้คืนไม่ได้`;
                                showToast('อัปเดต Username สำเร็จ');
                            } else {
                                tell('เปลี่ยน Username ไม่สำเร็จ\n' + data.message);
                            }
                        } catch (error) {
                            console.error('Error:', error);
                            tell('เปลี่ยน Username ไม่สำเร็จ\nเชื่อมต่อระบบไม่ได้ กรุณาลองใหม่');
                        }
                    }

                    input.addEventListener('blur', save);
                    input.addEventListener('keydown', function(e) {
                        if (e.key === 'Enter') {
                            e.preventDefault(); // ช่องนี้อยู่ในฟอร์มลบ ห้ามให้ Enter ส่งฟอร์ม
                            save();
                        } else if (e.key === 'Escape') {
                            close();
                        }
                    });
                });
            });

            function showToast(message) {
                const toast = document.createElement('div');
                toast.textContent = message;
                toast.className = 'toast';
                document.body.appendChild(toast);
                setTimeout(() => toast.remove(), 2500);
            }
        });
    </script>
</body>
</html>