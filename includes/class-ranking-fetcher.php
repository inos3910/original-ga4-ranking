<?php

namespace Sharesl\Original\Ga4\Ranking;

if (!defined('ABSPATH')) {
  exit;
}

/**
 * 保存済みの設定でGA4 APIを呼び、ページパスを投稿IDに解決してPV順に並べるクラス。
 * キャッシュの保存・期限の判断は RankingCache が担当する。
 */
class RankingFetcher
{
  private Ga4Client $client;

  public function __construct(?Ga4Client $client = null)
  {
    $this->client = $client ?? new Ga4Client();
  }

  /**
   * @return array<int,array{post_id:int,pv:int}>
   * @throws \Throwable
   */
  public function fetch_rows(): array
  {
    $json = Credentials::load(SettingsPage::OPT_CREDENTIALS);
    $property_id = (string) get_option(SettingsPage::OPT_PROPERTY_ID, '');

    if ($json === '') {
      throw new \RuntimeException('認証情報が設定されていません。設定画面でJSONキーを入力してください。');
    }
    if ($property_id === '') {
      throw new \RuntimeException('GA4プロパティIDが設定されていません。');
    }
    if ($json === null) {
      throw new \RuntimeException('認証情報の復号に失敗しました。設定画面で再入力してください。');
    }

    $credentials = json_decode($json, true);
    if (!is_array($credentials)) {
      throw new \RuntimeException('認証情報の形式が正しくありません。設定画面で再入力してください。');
    }

    $args = [
      'start_date' => (string) apply_filters('original_ga4_ranking_date_range_start', '30daysAgo'),
      'url_filter' => (string) get_option(SettingsPage::OPT_URL_FILTER, ''),
      'hostname' => (string) get_option(SettingsPage::OPT_HOSTNAME, ''),
      'limit' => (int) apply_filters('original_ga4_ranking_fetch_limit', 1000),
      'timeout' => (int) apply_filters('original_ga4_ranking_api_timeout', 15),
    ];

    return self::aggregate_by_post($this->client->fetch($credentials, $property_id, $args));
  }

  /**
   * page_pathをpost_idに解決し、同じpost_idのPVを合算してPV降順に並べる。
   *
   * @param array<int,array{page_path:string,pv:int}> $raw_rows
   * @return array<int,array{post_id:int,pv:int}>
   */
  private static function aggregate_by_post(array $raw_rows): array
  {
    $totals = [];
    foreach ($raw_rows as $raw_row) {
      $post_id = (int) url_to_postid($raw_row['page_path']);
      if ($post_id <= 0) {
        continue;
      }
      $totals[$post_id] = ($totals[$post_id] ?? 0) + (int) $raw_row['pv'];
    }

    $rows = [];
    foreach ($totals as $post_id => $pv) {
      $rows[] = ['post_id' => $post_id, 'pv' => $pv];
    }

    usort($rows, static fn ($a, $b) => $b['pv'] <=> $a['pv']);

    return $rows;
  }

  /**
   * エラーメッセージから秘密鍵などの機密情報を含みうる断片を取り除く。
   */
  public static function safe_message(\Throwable $e): string
  {
    $message = $e->getMessage();
    if (stripos($message, 'private_key') !== false || stripos($message, 'BEGIN PRIVATE KEY') !== false) {
      return get_class($e) . ': 認証情報に起因するエラーが発生しました。';
    }
    return get_class($e) . ': ' . mb_substr($message, 0, 500);
  }
}
