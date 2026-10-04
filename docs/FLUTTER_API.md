# Flutter 版 API(feature/flutter-api)

Flutter 版 app(`tw.com.xinling.patrol`)專用的後端端點與相關修正。**舊 Java 版不呼叫這些端點**;
既有端點除 `changepass` / `changeface` 的安全修正外行為不變。契約全文見 Flutter 專案
`docs/api-contract-m1.md`。

## 變更一覽

| 項目 | 檔案 |
|---|---|
| `POST webapi/loginV2`:帳密登入,回傳綁定設備的 API token | `app/Controllers/FlutterApi.php`、`app/Libraries/FlutterApi/LoginV2.php` |
| `POST webapi/syncdelta`:依各表 `{表}z4` 增量同步主檔 | `app/Controllers/FlutterApi.php`、`app/Libraries/FlutterApi/SyncDelta.php` |
| API token(新表 `api01`,只存 SHA-256) | `app/Libraries/FlutterApi/ApiToken.php`、`app/Database/Migrations/2026-09-29-000001_CreateApi01Table.php` |
| 設定(token 天數 30、同步列上限 20000) | `app/Config/FlutterApi.php` |
| 共用設備檢核 | `app/Libraries/DeviceAuth.php` |
| `changepass` / `changeface`:設備檢核 + 使用者須屬設備企業 + 更新 `sys01z3/z4` | `app/Controllers/Webapi.php`、`app/Models/Sys01Model.php`(`touchUpdated`) |
| `POST webapi/versionV2`:Flutter 版(private flavor)最新 APK 資訊(匿名) | `app/Controllers/FlutterApi.php`、`app/Libraries/FlutterApi/ApkRelease.php` |
| 後台「Android 管理」上傳依 APK 套件名分流(Flutter 版 → `data/app_v2/` + sys10 `app2_*`) | `app/Controllers/SystemSetting.php` |
| `messageAck/receive|read`(舊端點)邏輯移到 `MessageAck`:加設備與訊息範圍檢核,回應格式不變 | `app/Libraries/MessageAck.php`、`app/Controllers/Webapi.php` |
| 路由(`webapi` 群組內新增三行) | `app/Config/Routes.php` |
| 測試(SQLite 記憶體庫,`tests/flutterapi` 98 tests) | `tests/flutterapi/*`、`tests/_support/FlutterApi/*` |

## 對舊 Java 版的影響

- 新端點、新表:舊版不會用到。
- `changepass` / `changeface`:舊版每次都帶 `dev0101` / `dev0105`(`Util.getParams`),只要設備已註冊、
  啟用且使用者屬於該企業(與舊版 `login` 的條件相同),行為與回應欄位不變。新增的拒絕情形:
  設備不符 / 未啟用 / 停用、企業停用、使用者不屬於設備企業(原本任何人都能改任何帳號的頭像)。
- `sys01z4` 被更新後,舊版下次登入的增量 zip 會多帶該使用者一列(新雜湊/頭像),屬預期改善。

## versionV2 / APK 發佈(M4c-2)

- 後台上傳時以 APK 的套件名判斷:`tw.com.xinling.patrol` → 存成 `public/data/app_v2/patrol-{versionCode}.apk`(伺服器產生檔名、先寫 .tmp 再改名),
  並寫入 sys10 `app2_version` / `app2_version_num` / `app2_download_url` / `app2_filesize` / `app2_sha256`(不存在就建立);
  其他 APK 完全走原流程(舊 Java 版的 `app_*` 與 `webapi/version` 不變)。
- 拒絕:版本號小於目前發佈版;相同版本號但內容不同;看起來是 Flutter 版卻無法解析(不會落到舊版槽位)。
- `versionV2` 回傳目前發佈版(檔案須存在且大小相符),否則 `versionCode: 0`。app 端會再驗大小、SHA-256、套件名、版本與簽章。
- 發版流程見 Flutter 專案 `docs/release-runbook.md`。

## 訊息(M4d)

- `messageAck`:舊版參數與回應不變;新增拒絕 — 設備不存在/未啟用/停用/企業停用(回設備狀態訊息)、訊息不屬於此設備
  (回 `Message not found`)。只在尚未記錄時寫入時間,不更新 `dev03z4`。
- syncdelta 只送 `dev03z2` 或 `dev03z4` 在近 `Config\FlutterApi::$syncMessageDays`(30)天內的訊息。
- **部署順序**:Flutter App schema v3(M4d)會在升級時清空本機訊息並全量重拉,後端須先(或同時)部署本分支 ≥ `4cc800a`。
- 部署前確認 `SELECT COUNT(*) FROM dev03 WHERE dev0302 IS NULL OR dev0310 IS NULL` 為 0。

## syncdelta 規則摘要

- 範圍比照舊版 login zip:sys01 / ent10 / fmd10 為設備企業全部;fmd01 為企業內 `fmd0108 ∈ (2,3,4)`,
  設備有限定部門時只含該部門及下級;fmd02~fmd09 只給 `fmd0108 = 2` 的表單,表單在增量內時子表全量重送。
  另含:ent01(自己的企業)、dev01(自己這台,不含 `dev0113`)、dev03(企業廣播 + 指定本機)。
  sys01 只送白名單欄位(不含 `sys0112~0116` 等)。`tag01` / `tag10` 正式庫不存在,不回傳。
- 生效時間戳 = max(z2, z4);篩選 `(z2 > ts OR z4 > ts)`;空字串或格式錯誤 = 該表全量。
- 頂層表沉澱 2 秒(同一秒稍後 commit 的列留到下次);子表自身異動只看 z4,回看 `min(ts, 現在 − 30 天)`
  (`regtags` 以裝置時間寫 `fmd09z4`)。
- 本機 dev01 有異動 → 全部改全量;限定部門設備遇到範圍內部門異動 → 表單改全量。
- 以全量送出的表(時間戳為空/不合法或被強制全量)列在 `"reset": [...]`,client 先清空這些表再套用;全量也照常分頁(`more`)。
- 表單相關列超過 `syncMaxRows` 時在 z4 邊界截斷並回 `"more": true`;生效 z4 為 NULL 的表單(排在最前)不在群內截斷
  (否則 client 水位永遠是 NULL、續拉拿回同一批)。
- 任何身分問題一律回 `{"status":"error","info":"token 失效"}`(HTTP 200)。

## 部署檢查清單

1. **合併前**:主工作目錄 `main` 有未提交的變更(含 `Webapi.php`、`Routes.php`),`git merge` 會拒絕;
   請先 commit 或 stash。本分支的變更與那些修改不在同一段落。
2. 部署會執行 `php spark migrate --all` → 建立 `api01`。確認正式庫原本沒有 `api01`
   (migration 使用 IF NOT EXISTS,已存在時會靜默略過)。
3. 確認 `public/data/app_v2/` 可由網站直接下載(與既有 `data/app/` 相同的靜態檔規則)。
4. **Authorization 標頭**:Apache + php-fpm 需把 `Authorization` 傳給 PHP。部署後以真實主機驗證:
   先用測試帳號呼叫 `webapi/loginV2` 取得 token,再帶 `Authorization: Bearer <token>` 呼叫
   `webapi/syncdelta`,應回 `status=success`;若回 `token 失效`,檢查 `.htaccess` 的
   `E=HTTP_AUTHORIZATION` 規則與 php-fpm 設定(程式已同時讀 `REDIRECT_HTTP_AUTHORIZATION`)。
5. production 的 log threshold(4)會記錄 `[loginV2]` 與 `[FlutterApi]` 的 error;密碼與 token 不會寫入 log。
6. **syncdelta reset 協定(R1)與 Flutter App 須一起上線**:本分支 ≥ `7dac595` 的強制全量會分頁並靠 client 清表;
   不認得 `reset` 的舊 Flutter build 遇到強制全量會漏資料,反之 R1 App 接舊後端時會清掉全量旗標卻不清表。
   試用裝置須先更新到 R1 以後的 App;在此之前不要在後台編輯試用裝置(dev01)。

## 已知限制與後續

- **AD 帳號**:共用的 `User::adVerify` 傳入 `host/port/rootDn`,但 `Ldap` 讀 `ad_host/ad_port/ad_rootDn`,
  AD 帳號登入必定拋例外(舊版 `login` 也一樣)。`loginV2` 會回「伺服器錯誤」且不計入失敗次數。需另行修正。
- **既有安全問題(本分支未改)**:`register` 對知道企業代碼者回傳全企業使用者的 `sys0105/sys0106`;
  `changepass` 驗舊密碼沒有節流;改密碼不會撤銷該使用者的 API token。
- **log01/log02 欄位型別與 `User` 程式不一致**(例:`log0102` 為 datetime 卻寫入帳號):
  登入失敗次數/鎖定可能在正式庫失效;`loginV2` 會記 error 並繼續。
- 增量同步沒有刪除通知(tombstone):被刪除或移出範圍的列只在全量(`reset`)時才會從裝置消失——本機設備異動、
  限定部門範圍變動、App 換伺服器或重新註冊;一般增量時被移到別企業或刪除的使用者會留在舊設備(同舊版)。
- `reset` 的 dev03 只重送近 30 天:強制全量會清掉裝置上更舊的訊息(含未讀)。
- 沉澱 2 秒:強制全量時 2 秒內剛修改的列不在本批、但本機已清表,會暫時消失到下次同步(極罕見)。
- 部門跨企業搬移時,不限部門的設備不會重置表單。
