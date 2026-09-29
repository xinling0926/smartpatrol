<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 建立 api01:Flutter 版 loginV2 發出的 API token(只存 SHA-256,不存明文)。
 * 只新增資料表,不動任何既有表,舊 Java 版不受影響。
 */
class CreateApi01Table extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'api0101' => [
                'type'           => 'INT',
                'constraint'     => 10,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'api0102' => [
                'type'       => 'CHAR',
                'constraint' => 64,
                'comment'    => 'token 的 SHA-256(hex)',
            ],
            'api0103' => [
                'type'       => 'INT',
                'constraint' => 10,
                'comment'    => '使用者 sys0101',
            ],
            'api0104' => [
                'type'       => 'INT',
                'constraint' => 10,
                'comment'    => '設備 dev0101',
            ],
            'api0105' => [
                'type'    => 'DATETIME',
                'comment' => '到期時間(驗證成功時順延)',
            ],
            'api0106' => [
                'type'    => 'DATETIME',
                'null'    => true,
                'comment' => '最後使用時間',
            ],
            'api01z2' => [
                'type'    => 'DATETIME',
                'comment' => '建立時間',
            ],
        ]);
        $this->forge->addKey('api0101', true);
        $this->forge->addUniqueKey('api0102');
        $this->forge->addKey('api0104');
        $this->forge->createTable('api01', true);
    }

    public function down()
    {
        $this->forge->dropTable('api01', true);
    }
}
