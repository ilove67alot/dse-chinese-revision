# DSE 中文溫習站

這是 HKDSE 中文科十二篇範文的溫習網站，用 PHP 寫成，資料存放在 Supabase。

| 頁面 | 網址 | 內容 |
| --- | --- | --- |
| 首頁 | `/` | 功能入口、十二篇範文 |
| 範文 | `/fanwen`, `/fanwen?code=yueyang` | 原文、段落大意、主旨、寫作手法、溫習重點、重點字詞 |
| 字詞卡 | `/flashcards` | 706 張字詞卡，可按範文及類別（通假字／古今異義／詞類活用／一詞多義）篩選，「已掌握」標記存在學生自己的瀏覽器 |
| 字詞測驗 | `/quiz` | 隨機多項選擇題（10／20／30 題），交卷後即時評分 |
| 即時對戰 | `/battle` | 老師開房，學生憑代碼同時作答字詞選擇題，即時排名 |
| 範文練習 | `/practice` | 每篇範文 5 題原創 DSE 模式題目（選擇題及短答），交卷後顯示答案及解說 |
| 寫作題目 | `/writing` | DSE 卷二歷屆寫作題目，實用寫作（甲部）與命題寫作分開，可按年份及題型篩選 |

全站都要先用 Google 帳戶登入。未設定 Supabase 時，頁面只會說明需要連接資料庫，不會開放內容。已登入而資料庫暫時連不上時，內容頁會改用 `data/` 的 JSON，頁尾會出現提示，此時不會記錄成績，即時對戰也不能進行。

## 部署（Vercel + Supabase）

### 1. 建立資料庫

最簡單的方法是在 Supabase dashboard 打開 **SQL Editor**：

1. 貼上 `supabase/migrations/20261121000000_init_schema.sql` 的全部內容，然後按 Run。
2. 貼上 `supabase/seed.sql` 的全部內容，然後按 Run。
3. 貼上 `supabase/migrations/20261209100000_battle.sql` 的全部內容，然後按 Run。
4. 貼上 `supabase/migrations/20261209120000_require_signin.sql` 的全部內容，然後按 Run。這一步關掉匿名讀取，只准已登入的用戶讀內容和進行對戰。

如果第 1、2 步以前已經做過，只需跑第 3 步和第 4 步。四個檔案都可以重複執行，不會產生重複資料。

如果你在 Supabase 用了 GitHub integration（Project Settings → Integrations → GitHub），請把 "Supabase directory" 設成 `dse-chinese-revision/supabase`（如果本資料夾就是 repo 根目錄，則設成 `supabase`）。這樣 migration 會在合併到 production branch 時自動執行。不過 Supabase 只會為 preview branch 自動執行 `seed.sql`，所以 production 仍然要在 SQL Editor 手動執行一次 `seed.sql`。

### 2. 安全設定

- 所有資料表都開啟了 Row Level Security。
- 內容資料表（`fanwen`、`vocab`、`practice_questions`、`writing_questions`）只供已登入用戶讀取，不能寫入。匿名的 anon key 讀不到。
- `writing_questions.source_url` 及 `verification` 是內部欄位，公開 API 讀不到。
- `quiz_attempts` 只可由已登入用戶新增，不可讀取；分數和題數都有範圍檢查。
- 即時對戰的 `rooms`、`players`、`questions`、`answers` 不開放直接讀寫。建立房間、加入、作答和讀取公開狀態都經 `battle_*` 函式。答題期間讀不到正確答案，也不能改別人的分數。評分在網站的 PHP 完成，資料庫會拒絕和公式不符的分數。
- 網站只需要 **anon / publishable key**，不需要也不應該使用 service_role / secret key。

### 3. 部署到 Vercel

1. 在 Vercel 匯入此 GitHub repo。如果本資料夾不是 repo 根目錄，請把 **Root Directory** 設成 `dse-chinese-revision`。
2. Framework Preset 選 **Other**，Build Command 和 Output Directory 留空。
3. 在 **Environment Variables** 加入以下兩個變數（數值在 Supabase → Project Settings → API）：
   - `SUPABASE_URL`，例如 `https://abcd1234.supabase.co`
   - `SUPABASE_ANON_KEY`，即 anon 或 publishable key
   如果你用 Vercel 的 Supabase integration，它會自動加入的 `NEXT_PUBLIC_SUPABASE_URL` 和 `NEXT_PUBLIC_SUPABASE_ANON_KEY` 也可以直接使用。
4. 按 Deploy。PHP 由 `vercel.json` 指定的社群 runtime [`vercel-php`](https://github.com/vercel-community/php) 執行，不需要其他設定。

### 4. 開啟 Google 登入

沒有電郵密碼表單。學生和老師都按「使用 Google 帳戶登入」。第一次登入就會在 Supabase 建立帳戶。Client ID 和 Client secret 只貼在 Supabase 和 Google Cloud 的畫面，不要貼到別處。

在 Google Cloud Console：

1. 打開 [Google Cloud Console](https://console.cloud.google.com/)，選或建立一個專案。
2. 打開 **Google Auth Platform**（舊介面叫 **APIs & Services → OAuth consent screen**）。User type 選 **External**，應用程式名稱可填「DSE 中文溫習站」，然後儲存。
3. 若狀態仍是 **Testing**，把學生的 Google 電郵加到 **Test users**，或按 **Publish app**，否則只有測試名單裡的帳戶能登入。
4. **APIs & Services → Credentials → Create credentials → OAuth client ID**。
5. Application type 選 **Web application**。
6. **Authorized redirect URIs** 按 **Add URI**，填 Supabase 的回呼網址：`https://<project-ref>.supabase.co/auth/v1/callback`。`project-ref` 就是 Supabase 網址 `https://<project-ref>.supabase.co` 裡的那一段（Project Settings → API 也可以看到）。按 Create。Client ID 和 Client secret 留在這個畫面，下一步貼進 Supabase。

在 Supabase：

1. **Authentication → Sign In / Providers**（或 **Providers**）→ **Google** → 打開 **Enable Sign in with Google**。
2. 把上一步的 Client ID 貼到 **Client ID**，Client secret 貼到 **Client Secret**，按 **Save**。
3. 確認 **Allow new users to sign up** 是開啟的，否則學生第一次不能登入。
4. **Authentication → URL Configuration**。
   - **Site URL** 填 Vercel 的網址，例如 `https://<project>.vercel.app`。
   - **Redirect URLs** 按 **Add URL**，加入 `https://<project>.vercel.app/auth/callback`。
   - 若要在自己電腦試登入，再加 `http://127.0.0.1:8000/auth/callback`（埠號要和 `php -S` 一樣）。
5. 按 **Save**。

### 5. 查看學生成績

在 Supabase → Table Editor → `quiz_attempts` 可以看到每次交卷的時間、類型、範文、分數及學生自填的暱稱。

## 本機測試

需要 PHP 8.1 或以上，並啟用 curl 擴充。

```bash
cd dse-chinese-revision
php -S localhost:8000 router.php
# 連接 Supabase 後，瀏覽器會要求用 Google 登入：
SUPABASE_URL=https://xxxx.supabase.co SUPABASE_ANON_KEY=xxxx php -S localhost:8000 router.php
```

未設定上述兩個環境變數時，任何頁面都只會說明網站需要 Supabase，不會顯示題庫。即時對戰的主持頁要保持開啟；約 45 秒沒有心跳，房間會結束。對戰的預設名字用 Google 顯示名稱。

## 修改內容

內容都存放在 `data/` 內：

- `data/fanwen/*.json`：範文
- `data/vocab.json`：字詞
- `data/practice.json`：練習題
- `data/writing.json`：寫作題目

修改後執行 `php scripts/build_seed.php` 重新產生 `supabase/seed.sql`，再到 SQL Editor 執行一次。

## 檔案結構

```
api/            每個頁面一個 PHP 檔（Vercel serverless function）
api/_lib/       共用程式：Supabase REST、資料讀取、版面
assets/         style.css、app.js
data/           內容 JSON（Supabase 不可用時的後備資料）
scripts/        build_seed.php
supabase/       config.toml、migrations/、seed.sql
router.php      本機 php -S 用的路由
vercel.json     Vercel 設定
```
