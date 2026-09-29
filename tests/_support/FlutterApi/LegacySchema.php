<?php

namespace Tests\Support\FlutterApi;

use CodeIgniter\Database\Forge;

/**
 * 測試用舊版資料表(正式庫沒有對應 migration)。
 * 欄位依正式庫 `php spark db:table <表> --metadata`(2026-09-29 唯讀查詢);
 * 一律可為 NULL、型別放寬,只求 Query Builder 查詢能在 SQLite 上跑。每個測試重建以隔離資料。
 */
final class LegacySchema
{
    /** 表 => 欄位(空白分隔,第一欄為整數主鍵;型別 i=整數 s=字串 d=日期時間 f=浮點) */
    public const TABLES = [
        'sys01' => 'sys0101 sys0102:s sys0103:s sys0104:s sys0105:s sys0106:s sys0107:s sys0108:i sys0109:s sys0110:s sys0111:s sys0112:d sys0113:d sys0114:s sys0115:d sys0116:s sys0117:s sys0118:s sys0119:s sys0120:s sys01z1:i sys01z2:d sys01z3:i sys01z4:d sys0121:i',
        'sys10' => 'sys1001 sys1002:s sys1003:s sys1004:s sys10z1:i sys10z2:d sys10z3:i sys10z4:d',
        'ent01' => 'ent0101 ent0102:s ent0103:s ent0104:i ent0105:s ent01z1:i ent01z2:d ent01z3:i ent01z4:d',
        'ent02' => 'ent0201 ent0202:i ent0203:s ent0204:s ent0205:d ent0206:s ent0207:s ent02z1:i ent02z2:d ent02z3:i ent02z4:d',
        'ent10' => 'ent1001 ent1002:i ent1003:s ent1004:s ent1005:i ent1006:i ent1007:i ent10z1:i ent10z2:d ent10z3:i ent10z4:d',
        'dev01' => 'dev0101 dev0102:i dev0103:i dev0104:s dev0105:s dev0106:i dev0107:s dev0108:s dev0109:d dev0110:s dev0111:s dev0112:s dev0113:s dev01z1:i dev01z2:d dev01z3:i dev01z4:d',
        'dev03' => 'dev0301 dev0302:i dev0303:i dev0304:s dev0305:s dev0306:i dev0307:s dev0308:d dev0309:d dev0310:i dev03z1:i dev03z2:d dev03z3:i dev03z4:d',
        'fmd01' => 'fmd0101 fmd0102:i fmd0103:s fmd0104:s fmd0105:i fmd0106:i fmd0107:i fmd0108:i fmd0109:s fmd0110:i fmd01z1:i fmd01z2:d fmd01z3:i fmd01z4:d fmd0111:d fmd0112:i',
        'fmd02' => 'fmd0201 fmd0202:i fmd0203:i fmd0204:s fmd0205:s fmd0206:s fmd0207:i fmd02z1:i fmd02z2:d fmd02z3:i fmd02z4:d',
        'fmd03' => 'fmd0301 fmd0302:i fmd0303:i fmd0304:s fmd0305:i fmd0306:i fmd03z1:i fmd03z2:d fmd03z3:i fmd03z4:d',
        'fmd04' => 'fmd0401 fmd0402:i fmd0403:i fmd0404:s fmd0405:i fmd0406:i fmd0407:i fmd0408:i fmd0409:i fmd0410:i fmd04z1:i fmd04z2:d fmd04z3:i fmd04z4:d',
        'fmd05' => 'fmd0501 fmd0502:i fmd0503:i fmd0504:s fmd0505:i fmd0506:i fmd0507:i fmd0508:s fmd0509:s fmd0510:i fmd0511:i fmd0512:s fmd0513:i fmd0514:i fmd05z1:i fmd05z2:d fmd05z3:i fmd05z4:d',
        'fmd06' => 'fmd0601 fmd0602:i fmd0603:i fmd0604:i fmd0605:s fmd0606:i fmd0607:i fmd0608:s fmd0609:s fmd0610:i fmd0611:i fmd0612:i fmd0613:i fmd0614:s fmd0615:i fmd0616:i fmd06z1:i fmd06z2:d fmd06z3:i fmd06z4:d fmd0617:i fmd0618:s fmd0619:i',
        'fmd07' => 'fmd0701 fmd0702:i fmd0703:s fmd0704:s fmd0705:i fmd0706:s fmd07z1:i fmd07z2:d fmd07z3:i fmd07z4:d fmd0707:i fmd0708:i',
        'fmd08' => 'fmd0801 fmd0802:i fmd0803:i fmd0804:s fmd0805:i fmd0806:i fmd08z1:i fmd08z2:d fmd08z3:i fmd08z4:d',
        'fmd09' => 'fmd0901 fmd0902:i fmd0903:i fmd0904:i fmd0905:s fmd0906:s fmd0907:i fmd0908:s fmd0909:s fmd0910:f fmd0911:f fmd09z1:i fmd09z2:d fmd09z3:i fmd09z4:d',
        'fmd10' => 'fmd1001 fmd1002:s fmd1003:s fmd1004:s fmd1005:s fmd1006:i fmd1007:s fmd1008:s fmd1009:i fmd1010:i fmd1011:d fmd1012:i fmd10z1:i fmd10z2:d fmd10z3:i fmd10z4:d',
        'log01' => 'log0101 log0102:s log0103:s log0104:s log0105:s log0106:s log0107:s',
        'log02' => 'log0201 log0202:s log0203:s log0204:s log0205:i log0206:i log0207:i',
    ];

    private const TYPES = ['i' => 'INTEGER', 's' => 'TEXT', 'd' => 'DATETIME', 'f' => 'REAL'];

    public static function create(Forge $forge): void
    {
        foreach (self::TABLES as $table => $spec) {
            $forge->dropTable($table, true);
            $columns = explode(' ', $spec);
            $pk = array_shift($columns);
            $fields = [$pk => ['type' => 'INTEGER', 'auto_increment' => true]];
            foreach ($columns as $column) {
                [$name, $type] = explode(':', $column);
                $fields[$name] = ['type' => self::TYPES[$type], 'null' => true];
            }
            $forge->addField($fields);
            $forge->addKey($pk, true);
            $forge->createTable($table);
        }
    }
}
