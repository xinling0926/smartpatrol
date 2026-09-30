<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Flutter 版 API 設定(舊 Java 版不使用)。
 */
class FlutterApi extends BaseConfig
{
    /** loginV2 發出的 token 有效天數;每次驗證成功會從當下再順延這麼多天。 */
    public int $tokenTtlDays = 30;

    /** syncdelta 單次回應中「表單 + 子表」資料列的上限;超過就在 z4 邊界截斷並回 more=true。 */
    public int $syncMaxRows = 20000;

    /** Flutter 版 APK 發佈的網站根目錄(檔案放在其下的 data/app_v2/);測試可改為暫存目錄。 */
    public string $releaseRoot = FCPATH;

    /** syncdelta 只送 dev03z2 或 dev03z4 在最近這麼多天內的訊息(避免首次同步帶下多年歷史)。 */
    public int $syncMessageDays = 30;
}
