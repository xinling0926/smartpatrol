<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;
use Config\Database;

/**
 * 訊息回條(webapi/messageAck/receive|read;舊 Java 版與 Flutter 版共用)。
 *
 * 回應格式與舊版相同。加嚴:設備須存在且啟用(DeviceAuth),訊息須屬於設備的企業且為廣播或指定本機。
 * 只在尚未記錄時寫入時間(先到先記);不更新 dev03z4(回條不需同步給其他設備)。
 */
final class MessageAck
{
    public const NOT_FOUND = 'Message not found';

    private BaseConnection $db;
    private DeviceAuth $auth;

    public function __construct(?BaseConnection $db = null, ?DeviceAuth $auth = null)
    {
        $this->db = $db ?? Database::connect();
        $this->auth = $auth ?? new DeviceAuth($this->db);
    }

    /**
     * @param array<string, mixed> $post 請求參數(dev0301、dev0101、dev0105)
     *
     * @return array<string, string>
     */
    public function handle(string $action, array $post): array
    {
        $dev0301 = (int) ($post['dev0301'] ?? 0);
        if ($dev0301 <= 0) {
            return ['status' => 'fail', 'info' => 'Missing dev0301'];
        }

        [$code, $device] = $this->auth->find((int) ($post['dev0101'] ?? 0), trim((string) ($post['dev0105'] ?? '')));
        if ($code !== DeviceAuth::OK) {
            return ['status' => 'fail', 'info' => lang('Webapi.' . $code)];
        }

        $column = match ($action) {
            'receive' => 'dev0308',
            'read'    => 'dev0309',
            default   => null,
        };
        if ($column === null) {
            return ['status' => 'fail', 'info' => 'Invalid action. Use: receive or read'];
        }

        $visible = $this->db->table('dev03')
            ->where('dev0301', $dev0301)
            ->where('dev0310', (int) $device->dev0102)
            ->whereIn('dev0302', [0, (int) $device->dev0101])
            ->countAllResults() > 0;
        if (! $visible) {
            return ['status' => 'fail', 'info' => self::NOT_FOUND];
        }

        $now = date('Y-m-d H:i:s');
        $this->db->table('dev03')->where('dev0301', $dev0301)->where($column, null)->update([$column => $now]);

        return [
            'status' => 'success',
            'info'   => $column === 'dev0308' ? 'Receive time updated' : 'Read time updated',
            $column  => $now,
        ];
    }
}
