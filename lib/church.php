<?php
// 教會主檔與帳號申請的業務規則（#4）。頁面只負責表單，規則都在這裡，測試直接呼叫。
require_once __DIR__ . '/directory.php';

const CHURCH_ROLES = ['region_worker', 'region_head', 'hq_worker', 'hq_head', 'admin'];

function area_region(int $areaId): ?int {
    $s = rdb()->prepare('SELECT region_id FROM area WHERE id = ? AND active'); $s->execute([$areaId]);
    $r = $s->fetchColumn(); return $r === false ? null : (int)$r;
}

// 區辦角色只能綁到自己區辦底下的區域；服管組與管理者不限
function can_use_area(array $u, int $areaId): bool {
    $rid = area_region($areaId);
    if ($rid === null) return false;
    if (in_array($u['role'], ['hq_worker', 'hq_head', 'admin'], true)) return true;
    return in_array($u['role'], ['region_worker', 'region_head'], true) && (int)$u['region_id'] === $rid;
}

// 綁定名錄教會；回傳錯誤訊息或 null
function church_bind(array $u, string $oid, int $areaId): ?string {
    if (!can_use_area($u, $areaId)) return '只能綁定到您所屬區辦底下的區域。';
    $c = dir_get($oid);
    if (!$c) return '名錄查無這個 oid。';
    $s = rdb()->prepare('INSERT INTO church (oid, name, city, town, address, tel, email, president, area_id, bound_by) VALUES (?,?,?,?,?,?,?,?,?,?) ON CONFLICT (oid) DO NOTHING RETURNING oid');
    $s->execute([$c['oid'], $c['name'], $c['city'], $c['town'], $c['address'], $c['tel'], $c['email'], $c['president'], $areaId, $u['id']]);
    if (!$s->fetchColumn()) return '這間教會已經綁定過了。';
    audit('create', 'church', $c['oid'], ['area_id' => $areaId, 'name' => $c['name']]);
    return null;
}

function church_add_request(array $u, array $f): ?string {
    $areaId = (int)($f['area_id'] ?? 0);
    if (!can_use_area($u, $areaId)) return '只能為您所屬區辦底下的區域提出。';
    // 名錄 add_data 必填：名稱、電話、Email、郵遞區號、縣市、鄉鎮區、地址（少一個名錄就整筆擋下）
    foreach (['name' => '教會名稱', 'tel' => '電話', 'email' => 'Email', 'zipcode' => '郵遞區號', 'city' => '縣市', 'town' => '鄉鎮區', 'address' => '地址'] as $k => $label)
        if (trim($f[$k] ?? '') === '') return "{$label}必填。";
    // 名錄的 add_data 會建一個待審核的名錄資料；「管理密碼」由名錄要求，這裡隨機產生，不給教會也不存明文
    $resp = dir_add(['ocname' => $f['name'], 'passwd' => bin2hex(random_bytes(8)), 'code' => 'TW', 'tel' => $f['tel'],
                     'email1' => trim($f['email']), 'zipcode' => trim($f['zipcode']), 'city' => trim($f['city']), 'town' => trim($f['town']),
                     // 小秘 10/07：申請內容開頭帶「【急難救助系統申請】」，她在名錄後台審核時依此辨識來源（名錄記不到金鑰）
                     'address' => '【急難救助系統申請】' . $f['address']]);
    if (empty($resp['success']) || empty($resp['sn']))   // 名錄沒收下就不要記成「已送出」，否則會一直等不到核可
        return '名錄沒有收下這筆申請：' . (string)($resp['error_message'] ?? $resp['message'] ?? '名錄回應異常') . '（請修正後再送一次）';
    $resp['_key_fp'] = dir_key_fingerprint();   // 送出時用的是哪一把金鑰（只存指紋）；查 add_status 前比對
    $s = rdb()->prepare('INSERT INTO church_add_request (name, tel, email, zipcode, city, town, address, area_id, api_response, requested_by) VALUES (?,?,?,?,?,?,?,?,?,?) RETURNING id');
    $s->execute([$f['name'], $f['tel'], $f['email'] ?? null, $f['zipcode'] ?? null, $f['city'], $f['town'] ?? null, $f['address'], $areaId, json_encode($resp, JSON_UNESCAPED_UNICODE), $u['id']]);
    audit('create', 'church_add_request', $s->fetchColumn(), ['name' => $f['name']]);
    return null;
}

// 同工手動「登記核可」：跟排程走同一條交易化寫入（大沈 12/01 二審），另外檢查區域授權、綁定人記同工
function church_add_approved(array $u, int $reqId, string $oid): ?string {
    if ($oid === '') return '請填名錄核可後的 oid。';
    return church_add_bind_approved($reqId, $oid, $u);
}

// 每天由 bin/church_sync.php 呼叫：對還在等名錄核可的申請查 add_status。
// 大沈 12/01 審查後的規則：
// ・核可 → 在交易內填回 oid 並綁定；oid 已綁在同一區域只補登申請狀態，綁在別區或區域已停用 → 不動、記原因待人工
// ・查無 → 不自動退件。名錄對「別把金鑰送的」「被退件刪除」「序號不存在」都回查無，本地分不出，所以只記原因待人工確認；
//   送出時記下金鑰指紋，現在的金鑰跟送出時不同就直接記「金鑰不一致」，不去解讀查無
// ・結案不新增（closed，小芯 12/01 規格新增）→ 名錄同工看過決定不新增、不會再變 approved：申請改 rejected 停止輪詢，
//   頁面「近 30 天名錄結案」提醒同工到名錄確認是否已有這間教會（有就用搜尋綁定）
// ・沒有 _key_fp 的舊申請 → 記「送出金鑰未記錄」待人工，不當成金鑰不一致（大沈 12/01 二審）
// ・只處理有 sn 的申請。每筆的最近一次查詢結果寫在 api_response._check（頁面顯示給同工）
// 回傳 ['approved'=>n, 'closed'=>n, 'unconfirmed'=>n, 'pending'=>n, 'failed'=>n]
function church_add_check(): array {
    $c = ['approved' => 0, 'closed' => 0, 'unconfirmed' => 0, 'pending' => 0, 'failed' => 0];
    $fp = dir_key_fingerprint();
    $rows = rdb()->query("SELECT * FROM church_add_request WHERE status = 'submitted' ORDER BY id")->fetchAll();
    foreach ($rows as $r) {
        $resp = json_decode((string)$r['api_response'], true) ?: [];
        $sn = (string)($resp['sn'] ?? '');
        if ($sn === '') continue;
        if (($resp['_key_fp'] ?? '') === '') { church_add_note((int)$r['id'], 'key_unknown', '送出金鑰未記錄（較早的申請），自動查詢不可靠，請人工到名錄確認這筆是否已核可'); $c['unconfirmed']++; continue; }
        if ($resp['_key_fp'] !== $fp) { church_add_note((int)$r['id'], 'key_mismatch', '送出時的名錄金鑰跟現在不同，查詢結果不可信，請人工到名錄確認'); $c['unconfirmed']++; continue; }
        $st = dir_status($sn);
        if (!empty($st['success']) && ($st['status'] ?? '') === 'approved' && !empty($st['oid'])) {
            $err = church_add_bind_approved((int)$r['id'], (string)$st['oid']);
            if ($err === null) $c['approved']++; else { church_add_note((int)$r['id'], 'bind_failed', $err); $c['failed']++; }
        } elseif (!empty($st['success']) && ($st['status'] ?? '') === 'closed') {
            $err = church_add_close((int)$r['id'], (string)($st['closed_at'] ?? ''));
            if ($err === null) $c['closed']++;
            elseif ($err !== 'gone') { church_add_note((int)$r['id'], 'close_failed', $err); $c['failed']++; }
        } elseif (!empty($st['success']) && ($st['status'] ?? '') === 'pending') {
            church_add_note((int)$r['id'], 'pending', '名錄審核中'); $c['pending']++;
        } elseif (empty($st['success']) && str_contains((string)($st['error_message'] ?? ''), '查無')) {
            church_add_note((int)$r['id'], 'not_found', '名錄查無這筆申請（可能已被退件），請人工到名錄確認後決定重送或標為退件'); $c['unconfirmed']++;
        } else {
            church_add_note((int)$r['id'], 'error', '名錄回應異常：' . mb_substr(json_encode($st, JSON_UNESCAPED_UNICODE), 0, 200)); $c['failed']++;
        }
    }
    return $c;
}

// 把最近一次自動查詢的結果記在申請上（不改 status）
function church_add_note(int $reqId, string $code, string $msg): void {
    rdb()->prepare("UPDATE church_add_request SET api_response = COALESCE(api_response, '{}'::jsonb) || jsonb_build_object('_check', jsonb_build_object('code', ?::text, 'msg', ?::text, 'at', now())) WHERE id = ?")
        ->execute([$code, $msg, $reqId]);
}

// 名錄結案不新增：交易內「條件更新為 rejected（RETURNING 確認真的改到）＋稽核」，提交成功才算結案（大沈 12/01 三審）
// 回傳 null＝已結案；'gone'＝這段時間同工已先處理（不再是 submitted），什麼都不寫；其他字串＝失敗原因（整筆還原）
function church_add_close(int $reqId, string $closedAt): ?string {
    $msg = '名錄結案不新增' . ($closedAt !== '' ? "（{$closedAt}）" : '') . '：請到名錄確認是否已有這間教會，有就用上方搜尋綁定';
    $db = rdb();
    try {
        $db->beginTransaction();
        $u = $db->prepare("UPDATE church_add_request SET status='rejected', decided_at=now(), api_response = COALESCE(api_response, '{}'::jsonb) || jsonb_build_object('_check', jsonb_build_object('code', 'closed', 'msg', ?::text, 'at', now())) WHERE id = ? AND status = 'submitted' RETURNING id");
        $u->execute([$msg, $reqId]);
        if ($u->fetchColumn() === false) { $db->rollBack(); return 'gone'; }
        audit('update', 'church_add_request', $reqId, ['status' => 'rejected', 'reason' => 'directory_closed', 'closed_at' => $closedAt, 'actor' => 'church_add_check']);
        $db->commit();
        return null;
    } catch (Throwable $e) {
        return '結案寫入失敗（錯誤編號 ' . church_tx_fail($db, 'close', $reqId, $e) . '，請找資訊部）';
    }
}

// 名錄核可後綁定（排程與同工手動共用）：交易內完成「建教會＋申請改 approved＋稽核」，任何一步失敗整筆還原；回傳錯誤訊息或 null
// $u 給了＝同工手動：檢查區域授權、bound_by 記同工；沒給＝排程，bound_by 為 NULL
// 同一 oid 已綁在同一區域只補登申請狀態（讓「綁好但改申請失敗」之後可以重試）
function church_add_bind_approved(int $reqId, string $oid, ?array $u = null): ?string {
    $db = rdb();
    try {
        $db->beginTransaction();
        $q = $db->prepare("SELECT x.*, a.active AS area_active FROM church_add_request x JOIN area a ON a.id = x.area_id WHERE x.id = ? AND x.status = 'submitted' FOR UPDATE OF x");
        $q->execute([$reqId]); $row = $q->fetch();
        if (!$row) { $db->rollBack(); return '找不到待處理的新增申請（可能已核可或結案）。'; }
        if ($u !== null && !can_use_area($u, (int)$row['area_id'])) { $db->rollBack(); return '只能綁定到您所屬區辦底下的區域。'; }
        $actor = $u !== null ? 'manual' : 'church_add_check';
        $ex = $db->prepare('SELECT area_id FROM church WHERE oid = ?'); $ex->execute([$oid]); $bound = $ex->fetchColumn();
        if ($bound !== false && (int)$bound !== (int)$row['area_id']) { $db->rollBack(); return "名錄核可的 oid {$oid} 已綁定在別的區域，請人工確認"; }
        if ($bound === false) {
            if (!$row['area_active']) { $db->rollBack(); return '申請時選的區域已停用，請人工改選區域後綁定'; }
            $cdir = dir_get($oid);
            if (!$cdir) { $db->rollBack(); return "名錄查無 oid {$oid}（可能尚未同步），下次再試"; }
            $db->prepare('INSERT INTO church (oid, name, city, town, address, tel, email, president, area_id, bound_by) VALUES (?,?,?,?,?,?,?,?,?,?)')
               ->execute([$cdir['oid'], $cdir['name'], $cdir['city'], $cdir['town'], $cdir['address'], $cdir['tel'], $cdir['email'], $cdir['president'], $row['area_id'], $u['id'] ?? null]);
            audit('create', 'church', $oid, ['area_id' => (int)$row['area_id'], 'name' => $cdir['name'], 'actor' => $actor]);
        }
        $db->prepare("UPDATE church_add_request SET status='approved', oid=?, decided_at=now() WHERE id=? AND status='submitted'")->execute([$oid, $reqId]);
        audit('update', 'church_add_request', $reqId, ['status' => 'approved', 'oid' => $oid, 'already_bound' => $bound !== false, 'actor' => $actor]);
        $db->commit();
        return null;
    } catch (Throwable $e) {
        return '綁定失敗（錯誤編號 ' . church_tx_fail($db, 'bind', $reqId, $e) . '，請找資訊部）';
    }
}

// 資料庫例外的細節只進伺服器日誌，畫面與 _check 只放固定訊息＋錯誤編號（大沈 12/01：不把 SQL 錯誤內容顯示給同工）
// 大沈 12/01 二審附註：先產生編號並記下原始錯誤，再回滾；回滾本身失敗也用同一編號記下，任何一步都不讓編號路徑走不到
function church_tx_fail(PDO $db, string $where, int $reqId, Throwable $e): string {
    $ref = date('md-His') . '-' . bin2hex(random_bytes(2));
    error_log("relief church_add $where req=$reqId ref=$ref " . get_class($e) . ': ' . $e->getMessage());
    try {
        if ($db->inTransaction()) $db->rollBack();
    } catch (Throwable $r) {
        error_log("relief church_add $where req=$reqId ref=$ref rollback-failed " . get_class($r) . ': ' . $r->getMessage());
    }
    return $ref;
}

// 可以提出急難申請的教會：已綁定且啟用（不在名錄、或名錄還沒核可的，church 表裡根本沒有它）
// 從名錄更新已綁定教會的名稱、地址、聯絡資料（名錄是主檔）。回傳 [更新筆數, 查無筆數]
function church_sync(): array {
    $up = rdb()->prepare('UPDATE church SET name=?, city=?, town=?, address=?, tel=?, email=?, president=?, synced_at=now() WHERE oid=?');
    $n = $miss = 0;
    foreach (rdb()->query('SELECT oid FROM church ORDER BY oid')->fetchAll(PDO::FETCH_COLUMN) as $oid) {
        $c = dir_get((string)$oid);
        if (!$c) { $miss++; continue; }
        $up->execute([$c['name'], $c['city'], $c['town'], $c['address'], $c['tel'], $c['email'], $c['president'], $oid]);
        $n++;
    }
    return [$n, $miss];
}

function church_can_apply(string $oid): bool {
    $s = rdb()->prepare('SELECT 1 FROM church WHERE oid = ? AND active'); $s->execute([$oid]);
    return (bool)$s->fetchColumn();
}

function church_region(string $oid): ?int {
    $s = rdb()->prepare('SELECT a.region_id FROM church c JOIN area a ON a.id = c.area_id WHERE c.oid = ?'); $s->execute([$oid]);
    $r = $s->fetchColumn(); return $r === false ? null : (int)$r;
}

// ---- 教會紀錄（日期／評估／備註，可多筆；只增不改） ----
// 看得到這間教會的同工才能看、才能記：服管組與管理者全部，區辦限自己區辦的教會；教會帳號一律不行
function church_note_allowed(array $u, string $oid): bool {
    if (!in_array($u['role'], CHURCH_ROLES, true)) return false;
    $rid = church_region($oid);
    if ($rid === null) return false;
    if (in_array($u['role'], ['hq_worker', 'hq_head', 'admin'], true)) return true;
    return (int)$u['region_id'] === $rid;
}

function church_note_add(array $u, string $oid, array $f): ?string {
    if (!church_note_allowed($u, $oid)) return '只能為您看得到的已綁定教會記錄。';
    $d = trim((string)($f['note_date'] ?? ''));
    $dt = DateTime::createFromFormat('!Y-m-d', $d);
    if (!$dt || $dt->format('Y-m-d') !== $d) return '日期格式不正確。';
    if ($dt > new DateTime('today')) return '日期不能是未來。';
    $k = (string)($f['contact_kind'] ?? '');
    if (!in_array($k, ['訪視', '電訪'], true)) return '請選訪視或電訪。';
    $ct = trim((string)($f['contact_content'] ?? ''));
    if ($ct === '') return '訪視／電訪內容必填。';
    if (mb_strlen($ct) > 2000) return '訪視／電訪內容限 2000 字。';
    $a = trim((string)($f['assessment'] ?? ''));
    if ($a === '') return '評估必填。';
    if (mb_strlen($a) > 500) return '評估限 500 字。';
    $r = trim((string)($f['remark'] ?? ''));
    if (mb_strlen($r) > 2000) return '備註限 2000 字。';
    $s = rdb()->prepare('INSERT INTO church_note (church_oid, note_date, contact_kind, contact_content, assessment, remark, created_by) VALUES (?,?,?,?,?,?,?) RETURNING id');
    $s->execute([$oid, $d, $k, $ct, $a, $r === '' ? null : $r, $u['id']]);
    audit('create', 'church_note', $s->fetchColumn(), ['church_oid' => $oid, 'note_date' => $d, 'contact_kind' => $k]);
    return null;
}

function church_notes(string $oid): array {
    $s = rdb()->prepare('SELECT n.*, u.display_name AS by_name FROM church_note n JOIN app_user u ON u.id = n.created_by WHERE n.church_oid = ? ORDER BY n.note_date DESC, n.id DESC');
    $s->execute([$oid]);
    return $s->fetchAll();
}

// ---- 教會帳號申請 ----
function account_request_create(array $u, array $f): ?string {
    if ($u['role'] !== 'region_worker') return '教會帳號申請由區辦社工提出。';
    $oid = (string)($f['church_oid'] ?? '');
    $rid = church_region($oid);
    if ($rid === null) return '教會尚未綁定名錄。';
    if ($rid !== (int)$u['region_id']) return '只能為自己區辦的教會申請帳號。';
    $username = strtolower(trim($f['username'] ?? ''));
    if (!preg_match('/^[a-z0-9][a-z0-9._-]{3,30}$/', $username)) return '帳號限 4～31 個英數字（可含 . _ -）。';
    $q = rdb()->prepare('SELECT 1 FROM app_user WHERE username = ? UNION SELECT 1 FROM account_request WHERE username = ? AND status = \'pending\'');
    $q->execute([$username, $username]);
    if ($q->fetchColumn()) return '這個帳號已有人使用或正在申請。';
    $role = $f['role'] ?? 'church_staff';
    if (!in_array($role, ['church_staff', 'church_pastor'], true)) return '角色只能是教會同工或教會牧者。';
    if (trim($f['display_name'] ?? '') === '') return '名稱必填。';
    $s = rdb()->prepare('INSERT INTO account_request (church_oid, username, display_name, role, email, region_id, requested_by) VALUES (?,?,?,?,?,?,?) RETURNING id');
    $s->execute([$oid, $username, trim($f['display_name']), $role, trim($f['email'] ?? '') ?: null, $rid, $u['id']]);
    audit('create', 'account_request', $s->fetchColumn(), ['church_oid' => $oid, 'username' => $username, 'role' => $role]);
    return null;
}

// 區辦主任核可／退回；核可時建帳號、產生初始密碼、寫通知。回傳 [錯誤或 null, 初始密碼或 null]
function account_request_decide(array $u, int $id, bool $approve, string $reason = ''): array {
    $s = rdb()->prepare("SELECT * FROM account_request WHERE id = ? AND status = 'pending'"); $s->execute([$id]);
    $r = $s->fetch();
    if (!$r) return ['找不到待審的帳號申請。', null];
    if ($u['role'] !== 'region_head' || (int)$u['region_id'] !== (int)$r['region_id']) return ['只有該區辦主任可以核可。', null];
    $db = rdb();
    $db->beginTransaction();
    try {
        if (!$approve) {
            if (trim($reason) === '') { $db->rollBack(); return ['退回要寫原因。', null]; }
            $db->prepare("UPDATE account_request SET status='rejected', decided_by=?, decided_at=now(), reject_reason=? WHERE id=?")->execute([$u['id'], $reason, $id]);
            notify('account_rejected', (int)$r['requested_by'], null, '教會帳號申請未核可', "帳號 {$r['username']} 的申請未核可。原因：$reason");
            audit('review', 'account_request', $id, ['result' => 'rejected', 'reason' => $reason]);
            $db->commit();
            return [null, null];
        }
        $pw = rtrim(strtr(base64_encode(random_bytes(9)), '+/', 'Kz'), '=');
        $ins = $db->prepare('INSERT INTO app_user (username, pass_hash, display_name, role, church_oid) VALUES (?,?,?,?,?) RETURNING id');
        $ins->execute([$r['username'], password_hash($pw, PASSWORD_DEFAULT), $r['display_name'], $r['role'], $r['church_oid']]);
        $newId = $ins->fetchColumn();
        $db->prepare("UPDATE account_request SET status='approved', decided_by=?, decided_at=now(), user_id=? WHERE id=?")->execute([$u['id'], $newId, $id]);
        // 初始密碼不進通知信（信可能被轉寄）；由區辦社工當面或電話交給教會，信裡只說帳號已開通
        notify('account_approved', (int)$r['requested_by'], null, '教會帳號已開通', "帳號 {$r['username']} 已開通，請將初始密碼交給教會，首次登入後請教會更改。");
        if ($r['email']) notify('account_approved', null, $r['email'], '急難救助系統帳號已開通', "您的帳號 {$r['username']} 已開通，區辦社工會另外提供初始密碼。");
        audit('review', 'account_request', $id, ['result' => 'approved', 'user_id' => $newId]);
        audit('create', 'user', $newId, ['username' => $r['username'], 'role' => $r['role'], 'via' => 'account_request']);
        $db->commit();
        return [null, $pw];
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
}

// 先記後寄：只寫進 notification，由寄送端另外寄。$key 有給時同一個 key 只記一筆（回傳 0＝已記過）
function notify(string $kind, ?int $toUser, ?string $toEmail, string $subject, string $body, ?string $key = null): int {
    $s = rdb()->prepare('INSERT INTO notification (kind, to_user_id, to_email, subject, body, dedupe_key) VALUES (?,?,?,?,?,?) ON CONFLICT DO NOTHING');
    $s->execute([$kind, $toUser, $toEmail, $subject, $body, $key]);
    return $s->rowCount();
}
