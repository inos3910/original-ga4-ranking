<?php
// 外部API・DBを使わず、取得回数・保存データ・取り直しの登録を検証する。
// 実行: php tests/regression.php
define('ABSPATH', __DIR__ . '/');
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('AUTH_KEY', 'dummy');
define('SECURE_AUTH_SALT', 'dummy-salt');

$options = [];
$transients = [];
$cleared_hooks = [];
$scheduled = [];
$actions = [];
$errors = [];

function get_option($k, $d = false) { return $GLOBALS['options'][$k] ?? $d; }
function update_option($k, $v, ...$args) { $GLOBALS['options'][$k] = $v; return true; }
function add_option($k, $v, ...$args) { if (isset($GLOBALS['options'][$k])) return false; return update_option($k, $v); }
function delete_option($k) { unset($GLOBALS['options'][$k]); }
function delete_transient($k) { unset($GLOBALS['transients'][$k]); }
function apply_filters($h, $v) { return $v; }
function add_action($h, $cb) { $GLOBALS['actions'][$h] = $cb; }
function wp_clear_scheduled_hook($h) { $GLOBALS['cleared_hooks'][] = $h; unset($GLOBALS['scheduled'][$h]); }
function wp_next_scheduled($h) { return $GLOBALS['scheduled'][$h] ?? false; }
function wp_schedule_single_event($t, $h) { $GLOBALS['scheduled'][$h] = $t; return true; }
function home_url($p) { return 'https://example.test' . $p; }
function url_to_postid($p) { return str_starts_with($p, '/same') ? 42 : (str_starts_with($p, '/other') ? 7 : 0); }
function wp_parse_url($url, $part) { return parse_url($url, $part); }
function get_settings_errors($s) { return []; }
function add_settings_error(...$args) { $GLOBALS['errors'][] = $args; }
function check($ok, $name) { if (!$ok) throw new RuntimeException('FAIL: ' . $name); echo 'PASS: ' . $name . PHP_EOL; }

foreach (['credentials', 'ga4-client', 'ranking-fetcher', 'ranking-cache', 'ranking-repository', 'settings-page'] as $name) {
  require dirname(__DIR__) . '/includes/class-' . $name . '.php';
}

use Sharesl\Original\Ga4\Ranking\Credentials;
use Sharesl\Original\Ga4\Ranking\RankingCache;
use Sharesl\Original\Ga4\Ranking\RankingFetcher;
use Sharesl\Original\Ga4\Ranking\SettingsPage;

class Client extends Sharesl\Original\Ga4\Ranking\Ga4Client
{
  public $calls = 0;
  public $rows = [];
  public $fail = false;
  public function fetch(array $c, string $id, array $args): array
  {
    $this->calls++;
    if ($this->fail) throw new RuntimeException('テストエラー');
    return $this->rows;
  }
}

/** 保存データの「次回更新」を過去にして、更新時期を過ぎた状態にする */
function make_due() { $GLOBALS['options'][RankingCache::OPTION_NAME]['next_refresh_at'] = time() - 1; }

$client = new Client();
$cache = new RankingCache(new RankingFetcher($client));

// --- 旧版からの移行 ---
$transients[RankingCache::OPTION_NAME] = ['old'];
$cache->register_hooks();
check(count($cleared_hooks) === 3 && !isset($transients[RankingCache::OPTION_NAME]), '旧Cronと1.2.1のtransientを片付ける');
$cache->register_hooks();
check(count($cleared_hooks) === 3, '移行は一度だけ');
check(isset($actions[RankingCache::REFRESH_HOOK]), '裏での取り直しをWP-Cronに登録できる');

// --- 平文の認証情報（v1.0）からの移行 ---
$options['ga4_ranking_credentials'] = '{"client_email":"a@example.test"}';
$options['ga4_ranking_property_id'] = '123';
$client->rows = [['page_path' => '/same', 'pv' => 2], ['page_path' => '/same/', 'pv' => 3], ['page_path' => '/missing', 'pv' => 99]];
$result = $cache->get();
check($client->calls === 1 && $result['rows'] === [['post_id' => 42, 'pv' => 5]], '初回はその場で取得し、同一投稿を合算');
check(Credentials::is_encrypted($options['ga4_ranking_credentials']), '平文の認証情報を取得時に暗号化して保存し直す');
check(Credentials::decrypt($options['ga4_ranking_credentials']) === '{"client_email":"a@example.test"}', '移行後も同じ認証情報として読める');

// --- 期限内・期限切れ ---
$cache->get();
check($client->calls === 1 && $scheduled === [], '更新時期前は取得も登録もしない');
$next = $options[RankingCache::OPTION_NAME]['next_refresh_at'] - time();
check($next > 10 * HOUR_IN_SECONDS && $next <= 11 * HOUR_IN_SECONDS, '次回の更新は取得から11時間後（12時間の期限の前）');

make_due();
$client->rows = [['page_path' => '/other', 'pv' => 10]];
$result = $cache->get();
check($client->calls === 1 && $result['rows'] === [['post_id' => 42, 'pv' => 5]], '更新時期を過ぎても、その場では取得せず前回の結果を返す');
check(isset($scheduled[RankingCache::REFRESH_HOOK]), '更新時期を過ぎたら取り直しを1回登録する');
$cache->get();
check(count($scheduled) === 1, '取り直しは重複して登録しない');

// WP-Cronが取り直しを実行した
unset($scheduled[RankingCache::REFRESH_HOOK]);
check($cache->refresh() === true && $cache->get()['rows'] === [['post_id' => 7, 'pv' => 10]], '裏での取り直しで結果を上書きする');

// --- API失敗時 ---
make_due();
$client->fail = true;
check($cache->refresh() === false, '失敗を返す');
$raw = RankingCache::get_raw();
check($raw['rows'] === [['post_id' => 7, 'pv' => 10]] && $raw['last_error'] !== null, '失敗しても前回の結果を残し、エラーを記録する');
$retry = $raw['next_refresh_at'] - time();
check($retry > 0 && $retry <= 10 * MINUTE_IN_SECONDS, '失敗したら10分後に取り直す');

// --- 設定変更 ---
$client->fail = false;
$options['ga4_ranking_hostname'] = 'new.example.test';
$scheduled = [];
$result = $cache->get();
check($result['rows'] === [['post_id' => 7, 'pv' => 10]] && isset($scheduled[RankingCache::REFRESH_HOOK]), '設定変更後は前回の結果を返しつつ取り直しを登録する');

// --- 多重取得の防止 ---
$calls = $client->calls;
$options['ga4_ranking_fetch_lock'] = time() + 60;
check($cache->refresh() === false && $client->calls === $calls, '取得中は重複してAPIを呼ばない');
unset($options['ga4_ranking_fetch_lock']);
$cache->refresh();
check($client->calls === $calls + 1 && !isset($options['ga4_ranking_fetch_lock']), '取得後にロックを解除する');

// --- 0件 ---
$client->rows = [];
make_due();
$cache->refresh();
$calls = $client->calls;
$cache->get();
check($client->calls === $calls && RankingCache::get_raw()['rows'] === [], '正常な0件は保存し、毎回取り直さない');

// --- 設定画面の入力検証 ---
$settings = new SettingsPage($cache);
check($settings->sanitize_hostname('example.com/') === 'example.com', 'ホスト名の末尾スラッシュ');
check($settings->sanitize_hostname('https://example.com/path') === 'example.com', 'URLからホストを抽出');
check($settings->sanitize_property_id('12abc3') === '123' && count($errors) === 1, '不正IDは以前の値を維持しエラー表示');
check(Credentials::decrypt(Credentials::encrypt('dummy')) === 'dummy', '認証情報の暗号化復号');

echo "回帰テスト完了\n";
