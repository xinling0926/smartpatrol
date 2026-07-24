<?php

namespace App\Controllers\Tool;

use App\Controllers\AdminController;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/**
 * FormImport - Excel 表單匯入工具（從 CI3 tool/Form_import 遷移）
 *
 * 由 Excel 檔案批次匯入巡檢項目結構（fmd04）與欄位（fmd06）。
 * CI3 使用 PHPExcel（欄位 0-based），CI4 改用 PhpSpreadsheet（欄位 1-based）。
 */
class FormImport extends AdminController
{
    protected $fmd01Model;

    public function initController(\CodeIgniter\HTTP\RequestInterface $request, \CodeIgniter\HTTP\ResponseInterface $response, \Psr\Log\LoggerInterface $logger)
    {
        parent::initController($request, $response, $logger);
        helper('language');
        // 子目錄 controller：設定 folder/controllerName，讓 view 解析與 JS URL 正確
        $this->folder = 'tool/';
        $this->controllerName = 'form_import';
        $this->fmd01Model = model('Fmd01Model');
    }

    public function index(): string
    {
        $this->data['fmd01s'] = $this->fmd01Model->getBy(['fmd0108' => 1]);

        $cod02Model = model('Cod02Model');
        $this->data['fmd0105_opt'] = $cod02Model->getOptionArrayByCode('fmd0105');

        return $this->render();
    }

    public function selectReport(int $fmd0101): string
    {
        $this->data['fmd0101'] = $fmd0101;
        $this->data['fmd01'] = $this->fmd01Model->find($fmd0101);

        return $this->render();
    }

    public function upload(): \CodeIgniter\HTTP\ResponseInterface
    {
        $path = date('YmdHis');
        $dir = FCPATH . 'data/temp/' . $path . '/';
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        $response = ['files' => []];
        $files = $this->request->getFileMultiple('files');
        if ($files) {
            foreach ($files as $file) {
                if ($file->isValid() && !$file->hasMoved()) {
                    $name = $file->getName();
                    try {
                        $file->move($dir, $name, true);
                        $response['files'][] = [
                            'name' => $path . '/' . $name,
                            'size' => filesize($dir . $name),
                            'url'  => base_url('data/temp/' . $path . '/' . $name),
                        ];
                    } catch (\Throwable $e) {
                        $response['files'][] = ['error' => $e->getMessage()];
                    }
                } else {
                    $response['files'][] = ['error' => $file->getErrorString()];
                }
            }
        }

        return $this->response->setJSON($response);
    }

    public function showData(): \CodeIgniter\HTTP\ResponseInterface
    {
        $fn = $this->request->getPost('excel_file');
        if (!$fn) {
            return $this->ajaxReturn('err', ['description' => '未指定檔案!']);
        }

        $fmd0101 = (int)$this->request->getPost('fmd0101');
        $fullPath = FCPATH . 'data/temp/' . $fn;

        $db = db_connect();
        $fmd03Count = (int)($db->query('SELECT COUNT(*) AS c FROM fmd03 WHERE fmd0302 = ?', [$fmd0101])->getRow()->c);

        $fmd04s = $this->readExcelFile($fullPath, $fmd03Count);
        if (!$fmd04s) {
            return $this->ajaxReturn('err', ['description' => $this->message->output()]);
        }

        $fmd03Model = model('Fmd03Model');
        $fmd03s = $fmd03Model->getByFmd0101($fmd0101);

        $header = '<tr><th>序</th>';
        foreach ($fmd03s as $d) {
            $header .= "<th>{$d->fmd0304}</th>";
        }
        $header .= '</tr>';

        $rows = [];
        $columns = count($fmd03s);
        $lastRow = 0;
        foreach ($fmd04s as $node) {
            $rowspan = $node['fmd0410'] > 1 ? " rowspan='{$node['fmd0410']}'" : '';
            $colSpan = $node['fmd0410'] == 0 ? $columns - $node['fmd0403'] + 1 : 0;
            $colspan = $colSpan > 1 ? " colspan='{$colSpan}'" : '';
            if (isset($rows[$node['fmd0409']])) {
                $rows[$node['fmd0409']] .= "<td{$rowspan}{$colspan}>" . htmlspecialchars($node['fmd0404']) . "</td>";
            } else {
                $rows[$node['fmd0409']] = "<td{$rowspan}{$colspan}>" . htmlspecialchars($node['fmd0404']) . "</td>";
            }
            if ($lastRow < $node['fmd0409']) {
                $lastRow = $node['fmd0409'];
            }
        }

        $body = '';
        if ($rows) {
            for ($i = 0; $i <= $lastRow; $i++) {
                $body .= '<tr><td>' . ($i + 1) . '</td>';
                $body .= $rows[$i] ?? '';
                $body .= '</tr>';
            }
        }

        $data = [
            'header'           => $header,
            'body'             => $body,
            'fmd0101'          => $fmd0101,
            'excel_file'       => $fn,
            'old_record_count' => (int)($db->query('SELECT COUNT(*) AS c FROM fmd04 WHERE fmd0402 = ?', [$fmd0101])->getRow()->c),
        ];

        $report = view('tool/form_import/show_data', $data);

        return $this->ajaxReturn('OK', ['report' => $report]);
    }

    public function doImport(): \CodeIgniter\HTTP\ResponseInterface
    {
        $fn = $this->request->getPost('excel_file');
        if (!$fn) {
            return $this->ajaxReturn('err', ['description' => '未指定檔案!']);
        }

        $fmd0101 = (int)$this->request->getPost('fmd0101');
        $fullPath = FCPATH . 'data/temp/' . $fn;

        $db = db_connect();
        $fmd03Count = (int)($db->query('SELECT COUNT(*) AS c FROM fmd03 WHERE fmd0302 = ?', [$fmd0101])->getRow()->c);

        $fmd04s = $this->readExcelFile($fullPath, $fmd03Count);
        if ($fmd04s && $this->save($fmd0101, $fmd04s)) {
            return $this->ajaxReturn('OK', ['description' => '存檔完成。']);
        }

        return $this->ajaxReturn('err', ['description' => $this->message->output()]);
    }

    /**
     * 存檔：清除舊的表單結構後，依 Excel 內容重建 fmd04 / fmd06
     */
    private function save(int $fmd0101, array $data): bool
    {
        $db = db_connect();

        $fmd03Model = model('Fmd03Model');
        $fmd04Model = model('Fmd04Model');
        $fmd05Model = model('Fmd05Model');
        $fmd06Model = model('Fmd06Model');

        $fmd03s = $fmd03Model->getByFmd0101($fmd0101);
        $fmd03Ids = [];
        foreach ($fmd03s as $fmd03) {
            $fmd03Ids[$fmd03->fmd0303] = $fmd03->fmd0301;
        }

        $fmd05s = $fmd05Model->getByFmd0101($fmd0101);

        $db->transStart();

        // 刪掉原本的報表內容
        $db->table('fmd04')->where('fmd0402', $fmd0101)->delete();
        $db->table('fmd06')->where('fmd0602', $fmd0101)->delete();
        $db->table('fmd07')->where('fmd0702', $fmd0101)->delete();
        $db->table('fmd08')->where('fmd0802', $fmd0101)->delete();
        $db->table('fmd09')->where('fmd0902', $fmd0101)->delete();

        $fmd04Ids = [];
        $fmd04Child = []; // 紀錄每個項目底下已寫入幾個子項目
        foreach ($data as $item) {
            $d = [
                'fmd0402' => $fmd0101,
                'fmd0403' => $fmd03Ids[$item['fmd0403']] ?? 0,
                'fmd0404' => $item['fmd0404'],
                'fmd0405' => $item['fmd0405'] ? ($fmd04Ids[$item['fmd0405']] ?? 0) : 0,
                'fmd0407' => 1,
            ];

            // 顯示順序
            if (array_key_exists($d['fmd0405'], $fmd04Child)) {
                $d['fmd0408'] = ++$fmd04Child[$d['fmd0405']];
            } else {
                $fmd04Child[$d['fmd0405']] = 1;
                $d['fmd0408'] = 1;
            }
            $d['fmd0409'] = $item['fmd0409'];
            $d['fmd0410'] = $item['fmd0410'];

            $db->table('fmd04')->insert($d);
            $fmd0401 = $db->insertID();
            $fmd04Ids[$item['fmd0401']] = $fmd0401;

            if ($d['fmd0410'] == 0) {
                // 葉節點：為每個檢查欄位（fmd05）新增一筆 fmd06
                foreach ($fmd05s as $fmd05) {
                    $obj = [
                        'fmd0602' => $fmd0101,
                        'fmd0603' => $fmd0401,
                        'fmd0604' => $fmd05->fmd0501,
                        'fmd0605' => $fmd05->fmd0504,
                        'fmd0606' => $fmd05->fmd0505,
                        'fmd0607' => $fmd05->fmd0506,
                        'fmd0608' => $fmd05->fmd0508,
                        'fmd0609' => $fmd05->fmd0509,
                        'fmd0611' => $fmd05->fmd0507,
                        'fmd0612' => $fmd05->fmd0510,
                        'fmd0613' => $fmd05->fmd0511,
                        'fmd0614' => $fmd05->fmd0512,
                        'fmd0616' => $fmd05->fmd0514,
                    ];
                    $db->table('fmd06')->insert($obj);
                    $id = $db->insertID();
                    $db->table('fmd06')->where('fmd0601', $id)->update(['fmd0617' => $id]);
                }
            }
        }

        $db->transComplete();

        if ($db->transStatus() === false) {
            $this->message->add(lang('Model.update_err_hint'));
            return false;
        }

        return true;
    }

    /**
     * 讀取 Excel 檔案，解析出巡檢項目階層結構
     *
     * @param string $filename           檔案完整路徑
     * @param int    $highestColumnIndex 欄位（階層）數，來自 fmd03 筆數
     * @return array|false
     */
    private function readExcelFile(string $filename, int $highestColumnIndex)
    {
        $fileExt = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if ($fileExt !== 'xls' && $fileExt !== 'xlsx') {
            $this->message->add('不是Excel文件，重新上傳');
            return false;
        }

        if (!file_exists($filename)) {
            $this->message->add('找不到上傳的檔案，請重新上傳');
            return false;
        }

        ini_set('memory_limit', '1024M');
        @set_time_limit(120);

        try {
            $reader = IOFactory::createReader($fileExt === 'xlsx' ? 'Xlsx' : 'Xls');
            $spreadsheet = $reader->load($filename);
        } catch (\Throwable $e) {
            $this->message->add('讀取檔案時發生錯誤:' . $e->getMessage());
            return false;
        }

        $sheet = $spreadsheet->getActiveSheet();
        $highestRow = $sheet->getHighestRow();

        // 取出合併儲存格資訊：非左上角的儲存格 → 對應到左上角（父項）座標
        $mergeCell = [];
        foreach ($sheet->getMergeCells() as $range) {
            $anchor = explode(':', $range)[0];
            foreach (Coordinate::extractAllCellReferencesInRange($range) as $c) {
                if ($c !== $anchor) {
                    $mergeCell[$c] = $anchor;
                }
            }
        }

        // PhpSpreadsheet 欄位為 1-based（1=A）
        $excelData = [];
        for ($row = 2; $row <= $highestRow; $row++) {
            $fmd0405 = '';
            for ($col = 1; $col <= $highestColumnIndex; $col++) {
                $index = Coordinate::stringFromColumnIndex($col) . $row;
                if (array_key_exists($index, $mergeCell)) {
                    $fmd0405 = $mergeCell[$index];
                } else {
                    $obj = ['fmd0401' => $index];
                    $obj['fmd0404'] = (string)$sheet->getCell($index)->getValue();
                    $obj['fmd0405'] = $fmd0405;
                    $obj['fmd0403'] = $col;       // 階層層級（1-based）
                    $obj['fmd0409'] = $row - 2;    // 資料列（0-based）
                    $obj['fmd0410'] = 0;
                    $excelData[$index] = $obj;
                    $fmd0405 = $index;
                }
            }
        }

        // 由右往左累計每個父項底下的子項目數（決定 rowspan）
        for ($i = $highestColumnIndex; $i > 1; $i--) {
            foreach ($excelData as $item) {
                if ($item['fmd0403'] == $i && $item['fmd0405']) {
                    if ($item['fmd0410'] == 0) {
                        $excelData[$item['fmd0405']]['fmd0410']++;
                    } else {
                        $excelData[$item['fmd0405']]['fmd0410'] += $item['fmd0410'];
                    }
                }
            }
        }

        return $excelData;
    }
}
