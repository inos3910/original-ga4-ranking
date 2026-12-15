<?php

/**
 * Plugin Name: Original GA4 Ranking
 * Plugin URI: https://github.com/inos3910/original-ga4-ranking
 * Update URI: https://github.com/inos3910/original-ga4-ranking
 * Description: GA4人気記事ランキング取得プラグイン
 * Author: SHARESL
 * Author URI: https://sharesl.net/
 * Version: 1.3.0
 * Requires at least: 6.4
 * Requires PHP: 8.2
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

namespace Sharesl\Original\Ga4\Ranking;

if (!defined('ABSPATH')) {
  exit;
}

require_once __DIR__ . '/includes/class-credentials.php';
require_once __DIR__ . '/includes/class-ga4-client.php';
require_once __DIR__ . '/includes/class-ranking-fetcher.php';
require_once __DIR__ . '/includes/class-ranking-cache.php';
require_once __DIR__ . '/includes/class-ranking-repository.php';
require_once __DIR__ . '/includes/class-settings-fields.php';
require_once __DIR__ . '/includes/class-settings-page.php';

/**
 * プラグイン全体の起動を担当するクラス。
 * 設定画面・GA4クライアント・キャッシュ・読み出しは、それぞれ専用クラスに委譲する。
 */
class Ga4RankingPlugin
{
  private RankingCache $cache;

  public function __construct()
  {
    $this->cache = new RankingCache();
    add_action('plugins_loaded', [$this, 'plugins_loaded']);
  }

  public function plugins_loaded(): void
  {
    $this->cache->register_hooks();
    (new SettingsPage($this->cache))->register_hooks();
  }

  public static function activate(): void
  {
    RankingCache::activate();
  }

  public static function deactivate(): void
  {
    RankingCache::deactivate();
  }

  public static function autoload_path(): string
  {
    $path = plugin_dir_path(__FILE__) . 'vendor/autoload.php';
    return is_readable($path) ? $path : '';
  }

  /**
   * テーマ等から呼び出す公開API。保存済みのランキングを返す（更新時期を過ぎていれば裏で取り直す）。
   * 一度も取得していないときだけ、その場でGA4 APIから取得する。
   *
   * @param int $limit 返す件数
   * @param string $post_type 投稿タイプで絞り込む。空なら制限なし
   * @return array<int,array{post_id:int,url:string,page_path:string,title:string,pv:int}>
   */
  public static function get_ranking_data(int $limit = 1000, string $post_type = ''): array
  {
    return RankingRepository::get_ranking_data($limit, $post_type);
  }
}

register_activation_hook(__FILE__, [Ga4RankingPlugin::class, 'activate']);
register_deactivation_hook(__FILE__, [Ga4RankingPlugin::class, 'deactivate']);

new Ga4RankingPlugin();
