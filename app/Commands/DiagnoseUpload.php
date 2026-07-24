<?php

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use ZipArchive;

/**
 * DiagnoseUpload Command - 缺漏上傳的 log 自動診斷
 *
 * 找出 DB 缺漏的上傳 zip，對應到當天的 log-YYYY-MM-DD.log，
 * 解析該次請求的處理紀錄（ZIP file saved → ... → end - response），
 * 自動分類缺漏原因：
 *
 *   [回報成功→之後消失] end 回報成功筆數 = zip 筆數，但資料現在不在 → 寫入後被刪
 *   [當下就沒寫入]      end 回報成功 0 筆（或少於 zip 筆數）→ 被去重跳過或 insert 靜默失敗
 *   [請求中斷]          有 saved 沒 end → PHP fatal / timeout，沒執行到 insert
 *   [有ERROR]           該請求區間出現 ERROR/CRITICAL → 摘要顯示
 *   [無log]             該日 log 已被歸檔或不存在，無法判讀
 *
 * 用法：
 *   php spark patrol:diagnose-upload                     # 診斷最近 7 天的缺漏
 *   php spark patrol:diagnose-upload --since 2026-07-14
 *   php spark patrol:diagnose-upload --dev 20
 *   php spark patrol:diagnose-upload --zip 20_1784527570 # 只診斷單一 zip
 *   php spark patrol:diagnose-upload --limit 50          # 最多診斷 N 個 zip
 */
class DiagnoseUpload extends BaseCommand
{
    protected $group       = 'Patrol';
    protected $name        = 'patrol:diagnose-upload';
    protected $description = '將缺漏上傳對回 log，自動分類失敗原因';
    protected $usage       = 'patrol:diagnose-upload [--since YYYY-MM-DD] [--dev 裝置ID] [--zip 檔名] [--limit N]';
    protected $options     = [
        '--since' => '只診斷此日期之後的 zip，預設最近 7 天（log 通常只保留數天）',
        '--dev'   => '只診斷指定裝置 (dev0101)',
        '--zip'   => '只診斷指定 zip（檔名，可省略 .zip）',
        '--limit' => '最多診斷幾個缺漏 zip（預設 200）',
    ];

    /** @var array<string, array<int, string>|null> 每日 log 快取 */
    private array $logCache = [];

    public function run(array $params): void
    {
        $db = db_connect();

        $since  = $params['since'] ?? CLI::getOption('since') ?? date('Y-m-d', strtotime('-7 days'));
        $devOpt = $params['dev'] ?? CLI::getOption('dev');
        $zipOpt = $params['zip'] ?? CLI::getOption('zip');
        $limit  = (int)($params['limit'] ?? CLI::getOption('limit') ?? 200);

        $sinceTs = strtotime($since);
        if ($sinceTs === false) {
            CLI::error('--since 格式錯誤，請用 YYYY-MM-DD');
            return;
        }
        if ($zipOpt !== null) {
            $zipOpt = basename((string)$zipOpt, '.zip');
            $sinceTs = 0; // 指定 zip 時不限日期
        }

        $zipDir = FCPATH . 'data/pad0203/zip';
        if (!is_dir($zipDir)) {
            CLI::error('找不到 zip 目錄: ' . $zipDir);
            return;
        }

        // ---- 第一步：找出有缺漏的 zip（與 verify-upload 相同的比對邏輯）----
        $zips = glob($zipDir . '/*.zip') ?: [];
        sort($zips, SORT_STRING);

        $targets = []; // zipfile => ['dev'=>, 'ts'=>, 'total'=>n, 'missing'=>n, 'keys'=>[]]
        foreach ($zips as $zipfile) {
            $base = basename($zipfile, '.zip');
            if (!preg_match('/^(\d+)_(\d+)(?:_[0-9a-zA-Z]+)?$/', $base, $m)) {
                continue;
            }
            [, $dev0101, $uploadTs] = $m;

            if ($zipOpt !== null && $base !== $zipOpt) {
                continue;
            }
            if ($devOpt !== null && (string)$devOpt !== $dev0101) {
                continue;
            }
            if ((int)$uploadTs < $sinceTs) {
                continue;
            }

            $records = $this->readRecords($zipfile);
            if ($records === null || count($records) === 0) {
                continue;
            }

            $missing = 0;
            $keys = [];
            foreach ($records as $r) {
                $key = [
                    (int)($r['pad0102'] ?? 0),
                    (int)$dev0101,
                    (int)($r['pad0104'] ?? 0),
                    (string)($r['pad0109'] ?? ''),
                ];
                $row = $db->query(
                    'select pad0101 from pad01 where pad0102=? and pad0103=? and pad0104=? and pad0109=?',
                    $key
                )->getRow();
                if (!$row) {
                    $missing++;
                    $keys[] = $key;
                }
            }

            if ($missing > 0) {
                $targets[$zipfile] = [
                    'dev'     => (int)$dev0101,
                    'ts'      => (int)$uploadTs,
                    'total'   => count($records),
                    'missing' => $missing,
                    'keys'    => $keys,
                ];
                if (count($targets) >= $limit) {
                    CLI::write("已達 --limit {$limit}，僅診斷前 {$limit} 個缺漏 zip", 'yellow');
                    break;
                }
            }
        }

        if (!$targets) {
            CLI::write('此範圍內沒有缺漏的 zip。', 'green');
            return;
        }

        CLI::write('待診斷缺漏 zip 數: ' . count($targets));
        CLI::newLine();

        // ---- 第二步：逐一對回 log 分類 ----
        $tally = [];
        foreach ($targets as $zipfile => $info) {
            $base = basename($zipfile);
            [$class, $note] = $this->classify($base, $info);
            $tally[$class] = ($tally[$class] ?? 0) + 1;

            $color = match ($class) {
                '回報成功→之後消失' => 'red',
                '當下就沒寫入'      => 'yellow',
                '請求中斷'          => 'red',
                '有ERROR'           => 'red',
                default             => 'dark_gray',
            };
            CLI::write(sprintf(
                '%s  上傳 %s  裝置 %d  筆數 %d/缺 %d  → [%s] %s',
                $base,
                date('m-d H:i:s', $info['ts']),
                $info['dev'],
                $info['total'],
                $info['missing'],
                $class,
                $note
            ), $color);
        }

        // ---- 總結 ----
        CLI::newLine();
        CLI::write('==== 診斷總結 ====');
        arsort($tally);
        foreach ($tally as $class => $cnt) {
            CLI::write(sprintf('  [%s] x %d', $class, $cnt));
        }
        CLI::newLine();
        CLI::write('判讀指南：', 'cyan');
        CLI::write('  [當下就沒寫入]      → 部署含 insert try-catch 的 Webapi 後，新 log 會寫出確切原因(errors/exception)');
        CLI::write('  [回報成功→之後消失] → 資料寫入後被刪，需查 DB binlog 或其他共用此 DB 的程式/排程');
        CLI::write('  [請求中斷]          → 查 php-fpm/apache error log 與 max_execution_time、記憶體限制');
        CLI::write('  [無log]             → log 已歸檔，改診斷較近日期 (--since)');
    }

    /**
     * 讀取 zip 內的巡檢紀錄（data.txt / NNNN.txt）
     */
    private function readRecords(string $zipfile): ?array
    {
        $zip = new ZipArchive();
        if ($zip->open($zipfile) !== true) {
            return null;
        }

        $records = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->getNameIndex($i);
            $name  = basename($entry);
            if ($name === '' || strpos($entry, '__MACOSX') !== false || $name[0] === '.') {
                continue;
            }
            if ($name !== 'data.txt' && !preg_match('/^\d+\.txt$/', $name)) {
                continue;
            }
            $content = $zip->getFromIndex($i);
            $rows = json_decode($content, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $rows = json_decode('[' . $content . ']', true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    continue;
                }
            }
            if (isset($rows['pad0102'])) {
                $rows = [$rows];
            }
            if (is_array($rows)) {
                foreach ($rows as $r) {
                    if (is_array($r) && isset($r['pad0102'])) {
                        $records[] = $r;
                    }
                }
            }
        }
        $zip->close();

        return $records;
    }

    /**
     * 在當日 log 中找出此 zip 的請求區間並分類
     * 回傳 [分類, 說明]
     */
    private function classify(string $zipBase, array $info): array
    {
        $lines = $this->loadLog(date('Y-m-d', $info['ts']));
        if ($lines === null) {
            return ['無log', 'log-' . date('Y-m-d', $info['ts']) . '.log 不存在（可能已歸檔）'];
        }

        // 錨點：ZIP file saved 行必含完整 zip 檔名
        $anchor = null;
        foreach ($lines as $i => $line) {
            if (strpos($line, $zipBase) !== false && strpos($line, 'ZIP file saved') !== false) {
                $anchor = $i;
                break;
            }
        }
        if ($anchor === null) {
            return ['無上傳痕跡', 'log 中找不到此 zip 的 saved 紀錄（log 等級或已歸檔？）'];
        }

        // 從錨點往後找同一請求的 end；遇到下一個 start 表示下一請求已開始（序列上傳時=本請求沒有 end）
        $errors = [];
        $endLine = null;
        $scanMax = min(count($lines), $anchor + 400);
        for ($i = $anchor + 1; $i < $scanMax; $i++) {
            $line = $lines[$i];
            if (strpos($line, 'addpad01multi start') !== false) {
                break; // 下一個請求開始了
            }
            if (preg_match('/^(ERROR|CRITICAL)/', $line)) {
                $errors[] = trim(mb_substr($line, 0, 200));
            }
            if (strpos($line, 'addpad01multi end - response') !== false) {
                $endLine = $line;
                break;
            }
        }

        if ($errors) {
            return ['有ERROR', implode(' | ', array_slice($errors, 0, 2))];
        }

        if ($endLine === null) {
            return ['請求中斷', '有 saved 沒 end（PHP fatal / timeout？同時查 web server error log）'];
        }

        // 解析 end 的成功筆數
        $ok = null;
        if (preg_match('/response: (\{.*\})\s*$/', $endLine, $m)) {
            $j = json_decode($m[1], true);
            if (is_array($j) && isset($j['info']) && preg_match('/(\d+)/', $j['info'], $n)) {
                $ok = (int)$n[1];
            }
        }
        if ($ok === null && preg_match('/end - response:.*?(\d+)/', $endLine, $n)) {
            $ok = (int)$n[1];
        }

        if ($ok === null) {
            return ['無法解析', mb_substr($endLine, 0, 160)];
        }
        if ($ok >= $info['total']) {
            return ['回報成功→之後消失', "當時回報成功 {$ok}/{$info['total']} 筆，現在卻不在 DB"];
        }

        return ['當下就沒寫入', "當時回報成功 {$ok}/{$info['total']} 筆（缺 {$info['missing']} 筆被跳過或寫入失敗）"];
    }

    /**
     * 載入某日 log（快取；不存在回傳 null）
     */
    private function loadLog(string $date): ?array
    {
        if (!array_key_exists($date, $this->logCache)) {
            // 只保留最近 3 天快取，避免吃記憶體
            if (count($this->logCache) >= 3) {
                array_shift($this->logCache);
            }
            $file = WRITEPATH . 'logs/log-' . $date . '.log';
            $this->logCache[$date] = is_file($file)
                ? (file($file, FILE_IGNORE_NEW_LINES) ?: [])
                : null;
        }

        return $this->logCache[$date];
    }
}
