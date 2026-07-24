<?php

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use ZipArchive;

/**
 * VerifyUpload Command - 上傳資料對帳檢核
 *
 * 掃描歷史上傳 zip（public/data/pad0203/zip/{裝置}_{unix}.zip），
 * 解析 zip 內 data.txt / NNNN.txt 的巡檢紀錄，
 * 用與 Webapi::addpad01multi 相同的去重鍵 (pad0102, pad0103, pad0104, pad0109)
 * 比對 pad01，找出「app 有上傳、但 DB 沒寫入」的漏資料。
 *
 * 用法：
 *   php spark patrol:verify-upload                     # 檢核最近 30 天的 zip
 *   php spark patrol:verify-upload --since 2026-07-01  # 檢核指定日期(zip 檔名時間)之後
 *   php spark patrol:verify-upload --since all         # 檢核全部 zip
 *   php spark patrol:verify-upload --dev 123           # 只檢核指定裝置
 *   php spark patrol:verify-upload --detail            # 缺漏明細含表單/人員/巡檢點/結果/照片
 *   php spark patrol:verify-upload --photos            # 同時檢核照片檔案是否存在
 *   php spark patrol:verify-upload --fix               # 將缺漏紀錄補寫入 pad01（會先確認）
 *   php spark patrol:verify-upload --fix --yes         # 補寫入且不詢問
 */
class VerifyUpload extends BaseCommand
{
    protected $group       = 'Patrol';
    protected $name        = 'patrol:verify-upload';
    protected $description = '上傳 zip 與 pad01 對帳，找出漏寫入的巡檢紀錄';
    protected $usage       = 'patrol:verify-upload [--since YYYY-MM-DD|all] [--dev 裝置ID] [--detail] [--photos]';
    protected $options     = [
        '--since'  => '只檢核此日期之後的 zip（依 zip 檔名內的上傳時間），預設最近 30 天，"all" 為全部',
        '--dev'    => '只檢核指定裝置 (dev0101)',
        '--detail' => '缺漏明細加上表單/設備/人員/巡檢點名稱、檢查結果與照片',
        '--photos' => '同時檢核所有紀錄引用的照片檔是否存在於 data/pad0203/{裝置}/',
        '--fix'    => '將缺漏紀錄補寫入 pad01（寫入前逐筆再檢查去重鍵，重跑安全）',
        '--yes'    => '配合 --fix 使用，略過寫入前的確認詢問',
    ];

    private array $nameCache = [];

    public function run(array $params): void
    {
        $db = db_connect();

        $since  = $params['since'] ?? CLI::getOption('since') ?? date('Y-m-d', strtotime('-30 days'));
        $devOpt = $params['dev'] ?? CLI::getOption('dev');
        $detail = array_key_exists('detail', $params) || CLI::getOption('detail') !== null;
        $photos = array_key_exists('photos', $params) || CLI::getOption('photos') !== null;
        $fix    = array_key_exists('fix', $params) || CLI::getOption('fix') !== null;
        $yes    = array_key_exists('yes', $params) || CLI::getOption('yes') !== null;

        $sinceTs = ($since === 'all') ? 0 : strtotime($since);
        if ($sinceTs === false) {
            CLI::error('--since 格式錯誤，請用 YYYY-MM-DD 或 all');
            return;
        }

        $zipDir = FCPATH . 'data/pad0203/zip';
        if (!is_dir($zipDir)) {
            CLI::error('找不到 zip 目錄: ' . $zipDir);
            return;
        }

        $zips = glob($zipDir . '/*.zip') ?: [];
        sort($zips, SORT_STRING);

        $stat = [
            'zips'          => 0,
            'zip_bad'       => 0,
            'records'       => 0,
            'json_bad'      => 0,
            'missing'       => 0,
            'mismatch'      => 0,
            'photo_missing' => 0,
        ];
        $missingRows = [];
        $byDev = [];

        foreach ($zips as $zipfile) {
            // {dev0101}_{unixtime} 或 {dev0101}_{unixtime}_{後綴}
            // 後綴：新版亂數檔名，或同秒撞名被 move() 改成的 _1（這種副本以前被跳過，內容可能從未轉入）
            $base = basename($zipfile, '.zip');
            if (!preg_match('/^(\d+)_(\d+)(?:_[0-9a-zA-Z]+)?$/', $base, $m)) {
                continue;
            }
            [, $dev0101, $uploadTs] = $m;

            if ($devOpt !== null && (string)$devOpt !== $dev0101) {
                continue;
            }
            if ((int)$uploadTs < $sinceTs) {
                continue;
            }

            $stat['zips']++;

            $zip = new ZipArchive();
            if ($zip->open($zipfile) !== true) {
                $stat['zip_bad']++;
                CLI::write('無法開啟 zip: ' . basename($zipfile), 'red');
                continue;
            }

            // 收集 zip 內的資料檔（data.txt 或 CI3 格式 NNNN.txt），路徑層數不拘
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
                    $rows = json_decode('[' . $content . ']', true); // 與上傳端相同的補救
                    if (json_last_error() !== JSON_ERROR_NONE) {
                        $stat['json_bad']++;
                        CLI::write(sprintf('JSON 解析失敗: %s 內 %s', basename($zipfile), $entry), 'yellow');
                        continue;
                    }
                }
                if (isset($rows['pad0102'])) {
                    $rows = [$rows]; // 單筆包成陣列
                }
                if (is_array($rows)) {
                    $records = array_merge($records, $rows);
                }
            }
            $zip->close();

            foreach ($records as $r) {
                if (!is_array($r) || !isset($r['pad0102'])) {
                    continue;
                }
                $stat['records']++;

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
                    // 二次檢查：同 項目+裝置+巡檢時間 但「人員不同」的資料列是否存在？
                    // 存在 → 不是真缺漏，是人員欄位不一致（例如 DB 存成 0），--fix 不應補寫造成重複
                    $alt = $db->query(
                        'select pad0101, pad0104 from pad01 where pad0102=? and pad0103=? and pad0109=?',
                        [$key[0], $key[1], $key[3]]
                    )->getRow();

                    $missing = [
                        'zip'      => basename($zipfile),
                        '上傳時間' => date('Y-m-d H:i:s', (int)$uploadTs),
                        'pad0102'  => $key[0],
                        'pad0103'  => $key[1],
                        'pad0104'  => $key[2],
                        'pad0109'  => $key[3],
                        '狀態'     => $alt
                            ? sprintf('人員不符(DB pad0101=%d, pad0104=%s)', $alt->pad0101, $alt->pad0104)
                            : '缺漏',
                    ];

                    if ($alt) {
                        $stat['mismatch']++;
                    } else {
                        $stat['missing']++;
                        $byDev[$key[1]] = ($byDev[$key[1]] ?? 0) + 1;
                    }

                    if ($detail || $fix) {
                        $missing['_record'] = $r; // 暫存原始紀錄（detail 展開、fix 寫入用）
                    }
                    $missingRows[] = $missing;
                }

                if ($photos) {
                    $stat['photo_missing'] += $this->countMissingPhotos($r, (int)$dev0101, true);
                }
            }
        }

        // ---- 輸出 ----
        CLI::newLine();
        CLI::write('掃描 zip 數:        ' . $stat['zips']);
        CLI::write('損壞 zip 數:        ' . $stat['zip_bad'], $stat['zip_bad'] ? 'red' : 'green');
        CLI::write('zip 內紀錄總數:     ' . $stat['records']);
        CLI::write('JSON 解析失敗檔數:  ' . $stat['json_bad'], $stat['json_bad'] ? 'yellow' : 'green');
        CLI::write('DB 缺漏筆數:        ' . $stat['missing'], $stat['missing'] ? 'red' : 'green');
        CLI::write('人員不符筆數:       ' . $stat['mismatch'] . '（DB 有同筆但 pad0104 不同，不列入缺漏）', $stat['mismatch'] ? 'yellow' : 'green');
        if ($photos) {
            CLI::write('遺失照片數:         ' . $stat['photo_missing'], $stat['photo_missing'] ? 'red' : 'green');
        }

        if ($byDev) {
            ksort($byDev);
            CLI::newLine();
            CLI::write('缺漏分布（裝置 => 筆數）:');
            foreach ($byDev as $dev => $cnt) {
                $devName = $this->lookupName($db, 'select dev0104 v from dev01 where dev0101=?', $dev);
                CLI::write(sprintf('  裝置 %s %s => %d 筆', $dev, $devName ? "({$devName})" : '', $cnt));
            }
        }

        if ($missingRows) {
            if ($detail) {
                foreach ($missingRows as &$row) {
                    $r = $row['_record'];
                    [$result, $photoList, $photoMissing] = $this->summarize($r, (int)$row['pad0103']);
                    $row['表單']     = $this->lookupName($db, 'select fmd0703 v from fmd07 where fmd0701=?', $row['pad0102']);
                    $row['設備']     = $this->lookupName($db, 'select dev0104 v from dev01 where dev0101=?', $row['pad0103']);
                    $row['人員']     = $this->lookupName($db, "select concat(sys0103, sys0104) v from sys01 where sys0101=?", $row['pad0104']);
                    $row['巡檢點']   = $this->lookupName($db, 'select fmd0908 v from fmd09 where fmd0901=?', (int)($r['pad0106'] ?? 0));
                    $row['檢查結果'] = $result;
                    $row['照片']     = $photoList;
                    $row['缺照片數'] = $photoMissing;
                }
                unset($row);
            }

            $csvRows = array_map(static function (array $row): array {
                unset($row['_record']);
                return $row;
            }, $missingRows);

            $csv = WRITEPATH . 'verify_upload_' . ($detail ? 'detail_' : '') . date('Ymd_His') . '.csv';
            $fp = fopen($csv, 'w');
            fwrite($fp, "\xEF\xBB\xBF"); // BOM，Excel 開啟不亂碼
            fputcsv($fp, array_keys($csvRows[0]));
            foreach ($csvRows as $row) {
                fputcsv($fp, $row);
            }
            fclose($fp);
            CLI::newLine();
            CLI::write('缺漏明細已輸出: ' . $csv, 'yellow');
        }

        // ---- 補寫入 ----
        if ($fix && $missingRows) {
            $fixable = count(array_filter($missingRows, static fn ($row) => ($row['狀態'] ?? '') === '缺漏'));
            if ($fixable === 0) {
                CLI::write('沒有可補寫的缺漏（人員不符的不補寫）。', 'yellow');
                return;
            }
            CLI::newLine();
            if (!$yes && CLI::prompt('確定要將 ' . $fixable . ' 筆缺漏補寫入 pad01?', ['y', 'n']) !== 'y') {
                CLI::write('已取消，未寫入任何資料。');
                return;
            }

            $inserted = 0;
            $skipped  = 0;
            $failed   = 0;
            $fixedRows = [];

            foreach ($missingRows as $row) {
                $r = $row['_record'];

                if (($row['狀態'] ?? '') !== '缺漏') {
                    continue; // 人員不符的不補寫，避免同一筆巡檢寫成兩個人員
                }

                if ($row['pad0109'] === '') {
                    $failed++;
                    CLI::write('略過（巡檢時間為空）: ' . $row['zip'] . ' pad0102=' . $row['pad0102'], 'red');
                    continue;
                }

                $pad0107 = $r['pad0107'] ?? '';
                if (is_array($pad0107)) {
                    $pad0107 = json_encode($pad0107, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }

                $data = [
                    'pad0102' => (int)$row['pad0102'],
                    'pad0103' => (int)$row['pad0103'],
                    'pad0104' => (int)$row['pad0104'],
                    'pad0105' => (int)($r['pad0105'] ?? 0),
                    'pad0106' => (int)($r['pad0106'] ?? 0),
                    'pad0107' => $pad0107,
                    'pad0108' => $r['pad0108'] ?? '',
                    'pad0109' => $row['pad0109'],
                    'pad0110' => (float)($r['pad0110'] ?? 0),
                    'pad0111' => (float)($r['pad0111'] ?? 0),
                    'pad0112' => date('Y-m-d H:i:s'), // 實際補寫入時間
                    'pad0113' => 1,
                ];

                // 寫入前再驗一次去重鍵（同一鍵在多個 zip 重複出現時只會寫入一次）
                $exists = $db->query(
                    'select pad0101 from pad01 where pad0102=? and pad0103=? and pad0104=? and pad0109=?',
                    [$data['pad0102'], $data['pad0103'], $data['pad0104'], $data['pad0109']]
                )->getRow();
                if ($exists) {
                    $skipped++;
                    continue;
                }

                try {
                    $db->table('pad01')->insert($data);
                    $newId = $db->insertID();
                    $inserted++;
                    $fixedRows[] = [
                        'pad0101' => $newId,
                        'zip'     => $row['zip'],
                        'pad0102' => $data['pad0102'],
                        'pad0103' => $data['pad0103'],
                        'pad0104' => $data['pad0104'],
                        'pad0109' => $data['pad0109'],
                    ];
                } catch (\Throwable $e) {
                    $failed++;
                    CLI::write('寫入失敗: ' . $row['zip'] . ' pad0102=' . $row['pad0102'] . ' → ' . $e->getMessage(), 'red');
                    log_message('error', '[' . static::class . '] 補寫入失敗 ' . json_encode($data) . ' : ' . $e->getMessage());
                }
            }

            CLI::newLine();
            CLI::write('補寫入完成：成功 ' . $inserted . ' 筆、已存在略過 ' . $skipped . ' 筆、失敗 ' . $failed . ' 筆', $failed ? 'yellow' : 'green');

            if ($fixedRows) {
                $csv = WRITEPATH . 'verify_upload_fixed_' . date('Ymd_His') . '.csv';
                $fp = fopen($csv, 'w');
                fwrite($fp, "\xEF\xBB\xBF");
                fputcsv($fp, array_keys($fixedRows[0]));
                foreach ($fixedRows as $row) {
                    fputcsv($fp, $row);
                }
                fclose($fp);
                CLI::write('補寫入清單已輸出: ' . $csv, 'green');
            }

            CLI::write('提醒：補寫入未同步外部 API (pad01_api)，pad0112 為實際補寫入時間。', 'cyan');
            log_message('info', '[' . static::class . '] 補寫入完成 inserted=' . $inserted . ' skipped=' . $skipped . ' failed=' . $failed);
        }

        log_message('info', '[' . static::class . '] 對帳完成 ' . json_encode($stat));
    }

    /**
     * 名稱查詢（帶快取），SQL 需將欄位別名為 v
     */
    private function lookupName($db, string $sql, int|string $id): string
    {
        $key = $sql . '|' . $id;
        if (!array_key_exists($key, $this->nameCache)) {
            $row = $db->query($sql, [$id])->getRow();
            $this->nameCache[$key] = (string)($row->v ?? '');
        }
        return $this->nameCache[$key];
    }

    /**
     * 將紀錄 pad0107 摘要成「項目=值」清單，並列出照片與缺檔數
     * 回傳 [結果摘要, 照片清單, 缺照片數]
     */
    private function summarize(array $record, int $dev0101): array
    {
        $items = $record['pad0107'] ?? '';
        if (is_string($items)) {
            $items = json_decode($items, true);
        }
        if (!is_array($items)) {
            return ['', '', 0];
        }

        $parts = [];
        $photos = [];
        $missing = 0;
        $dir = FCPATH . 'data/pad0203/' . $dev0101 . '/';

        foreach ($items as $it) {
            if (!is_array($it)) {
                continue;
            }
            $label = (string)($it['fmd0504'] ?? ($it['prompt'] ?? ''));
            $valTxt = '';
            $flag = '';
            if (!empty($it['value'][0]) && is_array($it['value'][0])) {
                $valTxt = (string)array_keys($it['value'][0])[0];
                if ((int)(array_values($it['value'][0])[0] ?? 0) === 1) {
                    $flag = '(異常)'; // 與後台紅字判斷相同
                }
            }
            $txt = $label . '=' . $valTxt . $flag;
            if (!empty($it['info'])) {
                $txt .= '[' . $it['info'] . ']';
            }
            if ($txt !== '=') {
                $parts[] = $txt;
            }
            foreach ((array)($it['files'] ?? []) as $f) {
                $n = basename((string)$f);
                if ($n === '') {
                    continue;
                }
                $photos[] = $n . (file_exists($dir . $n) ? '' : '(缺檔)');
                if (!file_exists($dir . $n)) {
                    $missing++;
                }
            }
        }

        return [implode('; ', $parts), implode(';', $photos), $missing];
    }

    /**
     * 計算紀錄引用但硬碟上不存在的照片數（--photos 全量檢核用）
     */
    private function countMissingPhotos(array $record, int $dev0101, bool $verbose = false): int
    {
        $items = $record['pad0107'] ?? '';
        if (is_string($items)) {
            $items = json_decode($items, true);
        }
        if (!is_array($items)) {
            return 0;
        }

        $missing = 0;
        $dir = FCPATH . 'data/pad0203/' . $dev0101 . '/';
        foreach ($items as $it) {
            foreach ((array)($it['files'] ?? []) as $f) {
                $name = basename((string)$f);
                if ($name !== '' && !file_exists($dir . $name)) {
                    $missing++;
                    if ($verbose) {
                        CLI::write(sprintf('照片遺失: 裝置 %d, %s (巡檢時間 %s)', $dev0101, $name, $record['pad0109'] ?? '?'), 'yellow');
                    }
                }
            }
        }

        return $missing;
    }
}
