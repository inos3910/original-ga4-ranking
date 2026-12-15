# WordPress プラグイン Original GA4 Ranking

## バージョン

v1.3.0 （2026-12-15）

## 概要

- GA4 の API を使って WordPress の人気記事ランキングを取得するプラグイン
- composer で PHP 用のクライアントライブラリをインストールし、記事を取得する関数を定義
- 管理画面に必要項目を入力すればすぐに使える
- 最後に取得できた結果を期限なしで保存し、表示には常にそれを使う（一度取得できたあとはランキングが空にならない）
- 取得から11時間たつと（12時間の期限の前に）、WP-Cron に取り直しを1回登録し、裏で新しい結果に上書きする。訪問者を待たせない
- API 失敗時は前回の結果を表示し続け、10分後に取り直す
- 対象期間は既定 30 日間、一度の取得件数は既定 1000 件（いずれもフィルターフックで変更可能）

## 動作環境

PHP 8.2 以上（8.3 で動作確認済み）。依存ライブラリ（google/analytics-data）の要求バージョンに合わせている。

PHP の sodium 拡張は必須ではない。拡張がない環境では、WordPress 本体に同梱されている代替実装（sodium_compat）で暗号化・復号する。

WP-Cron が動いている必要がある。サーバーの cron で `wp-cron.php` を定期実行していれば、取り直しは遅くとも次の実行時に行われる。

## 主な使い方

### 1, composer で必要ファイルをインストール

動かしたい環境にファイル一式を設置して下記コマンドを使う。

`composer install`

### 2, プラグインを有効化

有効化すると、WordPress メニューの「設定」配下に「人気記事（GA4）設定」という項目が追加される。旧版のGA4用Cronは自動解除する。

### 3, 管理画面で各種設定

「設定」→「人気記事（GA4）設定」から各種設定を保存する。

- JSON キー：GCP サービスアカウントを作成してキーを取得する。保存すると暗号化して DB に保存され、画面には `client_email` と「保存済み」だけが表示される。空欄のまま保存すると既存の値を残す
- GA4 プロパティ ID：対象の GA4 アカウントで確認
- URL フィルター：絞り込みたい URL のパスを前方一致（`BEGINS_WITH`）で指定する。`/column/` と設定した場合は `/column/` から始まるパスの記事のみを集計する
- ホスト名フィルター：`example.com` のように指定すると、そのホスト名のアクセスだけに絞り込む。空欄なら絞り込まない（開発・ステージング環境のPVが混ざるのを防ぎたい場合に使う）
- プラグイン削除時に設定を削除する：チェックを入れて保存した場合のみ、プラグイン削除時に認証情報・設定・キャッシュを削除する。既定はオフ（削除しても設定は残る）

取得条件を変更すると、取り直しが終わるまでは前回の結果を表示し、裏で新しい条件の結果を取得する。「今すぐ更新」ボタンを押すと、その場で同期的に取得する。

### 4, 認証情報の暗号化と鍵

- 認証情報（JSON キー）は `sodium_crypto_secretbox` で暗号化して保存する。DB の値には平文の秘密鍵は含まれない
- 暗号化の鍵は、wp-config.php に定数 `ORIGINAL_GA4_RANKING_KEY` を定義していればその値から導出する。定義していなければ `AUTH_KEY` と `SECURE_AUTH_SALT` から導出する
- salt を変更する・環境を移すなどして復号できなくなった場合は、設定画面に「保存済みのJSONキーを復号できません。再入力してください。」と表示される。この場合は JSON キーを再入力して保存し直す
- 導入前から平文で保存されていた JSON キーは、管理画面を開いたとき、またはランキングを取得するときに自動的に暗号化して置き換える（一度きり）。v1.0 から更新した直後もランキングは取得できる

### 5, キャッシュとエラー時の挙動

- 取得結果は `post_id` と `pv`（PV数）だけを option `ga4_ranking_cache`（autoload なし）に期限なしで保存する。同じ投稿に解決されるパスは合算し、PV の降順で保存する
- 公開状態の確認・パスワード保護付き投稿の除外・URL の生成は、読み出し時（`get_ranking_data` 呼び出し時）に行う
- 取得から11時間を過ぎたアクセスで、WP-Cron に取り直し（`original_ga4_ranking_refresh_async`）を1回だけ登録する。そのアクセスには前回の結果を返す。更新の間隔は `original_ga4_ranking_refresh_interval`（既定12時間。その1時間前に取り直す）で変更できる
- その場で GA4 から取得するのは、保存済みの結果が一度もないとき（初回）だけ。取得中の他のアクセスには空を返す
- GA4 API の呼び出しに失敗した場合（認証エラー・タイムアウトなど）は、前回の結果を残したままエラー内容を記録し、10分後（`original_ga4_ranking_error_ttl`）に取り直す。記録したエラー内容に秘密鍵などの機密情報は含めない
- API のタイムアウトは既定 15 秒（フィルターフックで変更可能）

### 6, コーディングする

```php
<?php
use Sharesl\Original\Ga4\Ranking\Ga4RankingPlugin;

if (!class_exists('Sharesl\Original\Ga4\Ranking\Ga4RankingPlugin')) {
  return;
}

// 10件表示する。第2引数で post_type を絞り込める（省略時は制限なし）
$limit = 10;
$popular_query = Ga4RankingPlugin::get_ranking_data($limit, 'post');
if (empty($popular_query)) {
  return;
}

foreach ((array) $popular_query as $article) :
  // post_idが空の場合はスキップ
  if (empty($article['post_id'])) {
    continue;
  }

  // 記事が見つからない場合はスキップ（get_ranking_data 側で公開状態・パスワード保護は除外済み）
  $post = get_post($article['post_id']);
  if (empty($post)) {
    continue;
  }

  // 記事がある場合はWP_Postオブジェクトでゴニョゴニョ
  var_dump($post);
  // タイトル（get_the_title相当、文字列）
  var_dump($article['title']);
  // PV数（整数）
  var_dump($article['pv']);
  // URL（get_permalink相当、文字列）
  var_dump($article['url']);
  // アクセスされたページの代表パス。外部から解決された値なので、出力する場合は必ず esc_html / esc_url でエスケープする
  echo esc_html($article['page_path']);
endforeach;
```

#### 戻り値の型

`get_ranking_data($limit, $post_type)` は、以下のキーを持つ連想配列の配列を返す（データが無ければ空配列）。

| キー | 型 | 内容 |
| --- | --- | --- |
| `post_id` | int | 投稿ID |
| `url` | string | `get_permalink()` で生成したURL |
| `page_path` | string | アクセスされたページの代表パス（外部から偽装できる値の可能性があるため、出力時は必ずエスケープする） |
| `title` | string | 投稿タイトル |
| `pv` | int | 期間内のページビュー数 |

### 7, プラグイン削除時の設定について

プラグインを削除しても、既定では設定（認証情報・GA4プロパティID・URLフィルター・ホスト名フィルター・キャッシュ）は削除されない。削除したい場合は、設定画面の「プラグイン削除時に設定を削除する」にチェックを入れて保存してからプラグインを削除する。

## リリース手順

本番にアップロードするものは、次のスクリプトで `release/` に書き出す。

```sh
bash scripts/release.sh
```

- コミット済みの内容（`git archive HEAD`）を元にし、`vendor/` は `composer.lock` から `composer install --no-dev` で入れ直す。追跡対象のファイルに未コミットの変更があると止まる。
- `readme.md` `docs/` `tests/` `scripts/` `composer.json` `composer.lock` など、実行時に使わないファイルは含めない（中身は `original-ga4-ranking.php` `uninstall.php` `includes/` `vendor/` だけ）。
- 出力は次の2つ。
  - `release/original-ga4-ranking/`：そのままアップロードするフォルダ
  - `release/original-ga4-ranking-<Version>.zip`：管理画面の「プラグインを追加 → アップロード → 置き換え」用
- PHP のコマンドを変えたい場合は `PHP_BIN=/path/to/php bash scripts/release.sh` とする。

本番では、既存の `wp-content/plugins/original-ga4-ranking/` に上書きアップロードしない。別の場所に上げてからフォルダごと入れ替えるか、ZIP で置き換える。上書きすると、転送中に新旧のファイルが混ざってエラーになることがある。

## 参考 URL

サービスアカウントの取得方法は下記でわかりやすく解説されていたものを勉強させていただきました。

- https://tech.excite.co.jp/entry/2023/04/11/104500
- https://twinkangaroos.com/how-to-run-google-analytics-data-api-ga4-with-php.html

## 変更履歴

### v1.2.0（2026-09-26）

- 認証情報（JSONキー）を `sodium_crypto_secretbox` で暗号化して保存するように変更。既存の平文データは管理画面を開いたときに自動移行する
- GA4 からの取得を WP-Cron による定期取得に変更。フロント表示時は API を呼ばず、キャッシュ済みデータを読むだけになった
- API エラー時も直前のキャッシュを残し、エラー内容を記録して30分後に再試行するように変更（0件・エラー時に毎回APIを呼んでいた問題を解消）
- 同じ投稿に解決される複数のパスのPVを合算し、PVの降順で並べるように変更（**ランキングの並び順が変わる可能性がある**）
- URL フィルターを正規表現の部分一致から前方一致（`BEGINS_WITH`）に変更（**フィルターの挙動が変わる可能性がある**）
- ホスト名フィルター、`post_type` 引数、期間・更新間隔・取得件数・タイムアウトのフィルターフックを追加
- 設定メニューを「設定」配下に移動（**メニューの場所が変わる**）
- プラグイン削除時に設定を削除するかどうかを選べるように変更（既定はオフ。旧バージョンでは削除時に秘密鍵を含む設定がDBに残っていた）
- `google/analytics-data` を 0.11.2 から 0.27.0 に更新し、新しいクライアントAPI（`BetaAnalyticsDataClient` + `RunReportRequest`）に書き換え。`composer audit` の脆弱性を0件にした
- PHP の動作要件を 8.2 以上に変更（依存ライブラリの要求に合わせた）
- 1ファイルにまとまっていた実装を、起動・設定画面・暗号化・GA4クライアント・キャッシュ・読み出しの各クラスに分割

### v1.1

- 初期バージョン

### v1.2.1

Cronを廃止しtransient方式へ変更。多重取得を抑制し、設定条件の異なるキャッシュを除外。ホスト名とプロパティIDの入力検証を修正。失敗TTLは `original_ga4_ranking_error_ttl` で変更できる。キャッシュがないアクセスには取得待ちが発生する。

### v1.3.0（2026-12-15）

- キャッシュの期限切れでランキングが空になる問題を解消。最後の取得結果を期限なしで保存し、取得から11時間後に WP-Cron で裏から取り直して上書きする。訪問者が取得を待つのは初回だけ
- API 失敗時も前回の結果を表示し続け、10分後に取り直す
- 平文の認証情報（v1.0 で保存したもの）を、ランキング取得時にも暗号化へ移行する。更新直後に管理画面を開かなくてもランキングが表示される
- キャッシュ条件から認証情報を外した（暗号化し直すたびに条件が変わって取り直していたため）
- `composer.json` から `ext-sodium` の必須指定を外した。拡張がなくても WordPress 同梱の代替実装で動く
- GA4 取得処理を `RankingFetcher` クラスに分離
