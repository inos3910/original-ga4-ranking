<?php
// 外部API・DBを使わず、取得回数とキャッシュ境界を検証する。
define('ABSPATH',__DIR__.'/');define('MINUTE_IN_SECONDS',60);define('HOUR_IN_SECONDS',3600);define('AUTH_KEY','dummy');define('SECURE_AUTH_SALT','dummy-salt');
$options=[];$transients=[];$ttl=[];$hooks=[];$calls=0;
function get_option($k,$d=false){return $GLOBALS['options'][$k]??$d;}
function update_option($k,$v,...$args){$GLOBALS['options'][$k]=$v;return true;}
function add_option($k,$v,...$args){if(isset($GLOBALS['options'][$k]))return false;return update_option($k,$v);}
function delete_option($k){unset($GLOBALS['options'][$k]);}
function get_transient($k){return $GLOBALS['transients'][$k]??false;}
function set_transient($k,$v,$t){$GLOBALS['transients'][$k]=$v;$GLOBALS['ttl'][$k]=$t;}
function apply_filters($h,$v){return $v;}
function wp_clear_scheduled_hook($h){$GLOBALS['hooks'][]=$h;}
function home_url($p){return 'https://example.test'.$p;}
function url_to_postid($p){return str_starts_with($p,'/same')?42:0;}
function wp_parse_url($url,$part){return parse_url($url,$part);}
function get_settings_errors($s){return [];}
function add_settings_error(...$args){$GLOBALS['errors'][]=$args;}
function check($ok,$name){if(!$ok)throw new RuntimeException('FAIL: '.$name);echo 'PASS: '.$name.PHP_EOL;}
foreach(['credentials','ga4-client','ranking-cache','ranking-repository','settings-page'] as $name){require dirname(__DIR__).'/includes/class-'.$name.'.php';}
use Sharesl\Original\Ga4\Ranking\Credentials;
use Sharesl\Original\Ga4\Ranking\RankingCache;
use Sharesl\Original\Ga4\Ranking\SettingsPage;
class Client extends Sharesl\Original\Ga4\Ranking\Ga4Client {
 public $calls=0;public $rows=[];public $fail=false;
 public function fetch(array $c,string $id,array $args):array{$this->calls++;if($this->fail)throw new RuntimeException('テストエラー');return $this->rows;}
}
$client=new Client();$cache=new RankingCache($client);$cache->register_hooks();check(count($hooks)===3,'旧Cronを解除');$cache->register_hooks();check(count($hooks)===3,'移行は一度だけ');
$options['ga4_ranking_credentials']=Credentials::encrypt('{}');$options['ga4_ranking_property_id']='123';
check($cache->get()['rows']===[] && $client->calls===1,'初回取得で0件');$cache->get();check($client->calls===1 && $ttl[RankingCache::OPTION_NAME]===43200,'0件を12時間キャッシュ');
$transients=[];$client->rows=[['page_path'=>'/same','pv'=>2],['page_path'=>'/same/','pv'=>3],['page_path'=>'/missing','pv'=>99]];
check($cache->get()['rows']===[['post_id'=>42,'pv'=>5]],'同一投稿を合算');$cache->get();check($client->calls===2,'期限内は再取得しない');
$options['ga4_ranking_hostname']='new.example.test';$client->fail=true;$result=$cache->get();check($result['rows']===[] && $result['last_error']!==null,'条件変更時に旧結果を返さない');check($ttl[RankingCache::OPTION_NAME]===600,'失敗を10分キャッシュ');$cache->get();check($client->calls===3,'障害中の連続取得を抑止');
$transients=[];$options['ga4_ranking_fetch_lock']=time()+60;$cache->get();check($client->calls===3,'取得中の重複API呼び出しを抑止');unset($options['ga4_ranking_fetch_lock']);$client->fail=false;$cache->get();check($client->calls===4 && !isset($options['ga4_ranking_fetch_lock']),'取得後にロック解除');
$settings=new SettingsPage($cache);check($settings->sanitize_hostname('example.com/')==='example.com','ホスト名の末尾スラッシュ');check($settings->sanitize_hostname('https://example.com/path')==='example.com','URLからホストを抽出');check($settings->sanitize_property_id('12abc3')==='123' && count($GLOBALS['errors'])===1,'不正IDは以前の値を維持しエラー表示');
check(Credentials::decrypt(Credentials::encrypt('dummy'))==='dummy','認証情報の暗号化復号');
echo "回帰テスト完了\n";
