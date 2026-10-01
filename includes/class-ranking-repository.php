<?php

namespace Sharesl\Original\Ga4\Ranking;

if (!defined('ABSPATH')) {
  exit;
}

/**
 * キャッシュ済みのランキングデータ（post_id, pv）を、公開状態などを見ながら
 * テーマから使える形（post_id, url, page_path, title, pv）に整形して返すクラス。
 * キャッシュがない場合はGA4 APIを呼ぶ。
 */
class RankingRepository
{
  /**
   * @param int $limit 返す件数（1未満なら空配列）
   * @param string $post_type 投稿タイプで絞り込む。空なら制限なし
   * @return array<int,array{post_id:int,url:string,page_path:string,title:string,pv:int}>
   */
  public static function get_ranking_data(int $limit = 1000, string $post_type = ''): array
  {
    if ($limit < 1) {
      return [];
    }

    $cache = (new RankingCache())->get();
    $rows = is_array($cache['rows']) ? $cache['rows'] : [];
    if ($rows === []) {
      return [];
    }

    $result = [];
    foreach ($rows as $row) {
      $post_id = (int) ($row['post_id'] ?? 0);
      if ($post_id <= 0) {
        continue;
      }

      $post = get_post($post_id);
      if (!$post instanceof \WP_Post || $post->post_status !== 'publish') {
        continue;
      }
      if ($post->post_password !== '') {
        continue;
      }
      if ($post_type !== '' && $post->post_type !== $post_type) {
        continue;
      }

      $permalink = get_permalink($post);
      if (!is_string($permalink) || $permalink === '') {
        continue;
      }

      $result[] = [
        'post_id' => $post_id,
        'url' => $permalink,
        'page_path' => (string) wp_parse_url($permalink, PHP_URL_PATH),
        'title' => get_the_title($post),
        'pv' => (int) ($row['pv'] ?? 0),
      ];

      if (count($result) >= $limit) {
        break;
      }
    }

    return $result;
  }
}
