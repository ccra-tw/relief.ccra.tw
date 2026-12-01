<?php
// 從 CCNDA 教會名錄更新已綁定教會的名稱、地址、電話、Email、負責人（#10）。名錄是主檔，本系統只存副本。
require __DIR__ . '/../lib/boot.php';
[$n, $miss] = church_sync();
echo "教會同步：更新 {$n}，名錄查無 {$miss}\n";
$k = church_add_check();
echo "名錄新增申請：核可綁定 {$k['approved']}、名錄結案 {$k['closed']}、待人工確認 {$k['unconfirmed']}、審核中 {$k['pending']}、綁定失敗 {$k['failed']}\n";
