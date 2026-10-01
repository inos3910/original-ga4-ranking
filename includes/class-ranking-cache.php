<?php

namespace Sharesl\Original\Ga4\Ranking;

if (!defined('ABSPATH')) {
  exit;
}

/**
 * GA4から取得したランキングデータの期限付きキャッシュを担当するクラス。
 *
 * キャッシュ失効時だけGA4 APIを呼ぶ。空の結果や失敗もキャッシュする。
 */
class RankingCache
{
  public const OPTION_NAME = 'ga4_ranking_cache';
  public const HOURLY_HOOK = 'original_ga4_ranking_refresh';
  public const RUN_NOW_HOOK = 'original_ga4_ranking_run_now';
  public const RETRY_HOOK = 'original_ga4_ranking_retry';

  private Ga4Client $client;

  public function __construct(?Ga4Client $client = null)
  {
    $this->client = $client ?? new Ga4Client();
  }

  /** 旧版のCronと永続キャッシュを一度だけ片付ける。 */
  public function register_hooks(): void
  {
    if (get_option('ga4_ranking_cache_version') !== 'transient-1') {
      self::deactivate();
      delete_option(self::OPTION_NAME);
      update_option('ga4_ranking_cache_version', 'transient-1', false);
    }
  }

  public static function activate(): void
  {
    self::deactivate();
  }

  public static function deactivate(): void
  {
    foreach ([self::HOURLY_HOOK, self::RUN_NOW_HOOK, self::RETRY_HOOK] as $hook) {
      wp_clear_scheduled_hook($hook);
    }
  }

  /** 取得条件が変わったキャッシュは使用しない。秘密情報はハッシュにのみ含める。 */
  private static function context(): string
  {
    return hash('sha256', serialize([
      get_option('ga4_ranking_credentials', ''),
      get_option('ga4_ranking_property_id', ''),
      get_option('ga4_ranking_dimension_filter', ''),
      get_option('ga4_ranking_hostname', ''),
      apply_filters('original_ga4_ranking_date_range_start', '30daysAgo'),
      apply_filters('original_ga4_ranking_fetch_limit', 1000),
      home_url('/'),
    ]));
  }

  /** キャッシュがなければ取得する。0件・失敗も期限内は再取得しない。 */
  public function get(): array
  {
    $cache = self::cached();
    if ($cache !== false) {
      return $cache;
    }
    $this->refresh();
    return self::get_raw();
  }

  private static function cached(): array|false
  {
    $cache = get_transient(self::OPTION_NAME);
    return is_array($cache) && ($cache['context'] ?? '') === self::context() ? $cache : false;
  }

  public function refresh(): bool
  {
    $lock = 'ga4_ranking_fetch_lock';
    $expires = (int) get_option($lock, 0);
    if ($expires && $expires < time()) {
      delete_option($lock);
    }
    // add_optionの一意制約で、永続オブジェクトキャッシュの有無によらず多重取得を防ぐ。
    if (!add_option($lock, time() + 120, '', false)) {
      return false;
    }
    $context = self::context();
    try {
      $rows = $this->fetch_rows();
      $cache = ['rows' => $rows, 'fetched_at' => time(), 'last_error' => null, 'last_error_at' => null];
      $ttl = max(60, (int) apply_filters('original_ga4_ranking_refresh_interval', 12 * HOUR_IN_SECONDS));
    } catch (\Throwable $e) {
      $cache = ['rows' => [], 'fetched_at' => null, 'last_error' => self::safe_message($e), 'last_error_at' => time()];
      $ttl = max(60, (int) apply_filters('original_ga4_ranking_error_ttl', 10 * MINUTE_IN_SECONDS));
    }
    // 取得途中に設定が変更されていたら、古い条件の結果を公開しない。
    if ($context !== self::context()) {
      delete_option($lock);
      return false;
    }
    $cache['context'] = $context;
    try {
      set_transient(self::OPTION_NAME, $cache, $ttl);
    } finally {
      delete_option($lock);
    }
    return $cache['last_error'] === null;
  }

  /**
   * @return array<int,array{post_id:int,pv:int}>
   * @throws \Throwable
   */
  private function fetch_rows(): array
  {
    $encrypted = get_option('ga4_ranking_credentials', '');
    $property_id = (string) get_option('ga4_ranking_property_id', '');

    if (!is_string($encrypted) || $encrypted === '') {
      throw new \RuntimeException('認証情報が設定されていません。設定画面でJSONキーを入力してください。');
    }
    if ($property_id === '') {
      throw new \RuntimeException('GA4プロパティIDが設定されていません。');
    }

    $json = Credentials::decrypt($encrypted);
    if ($json === null) {
      throw new \RuntimeException('認証情報の復号に失敗しました。設定画面で再入力してください。');
    }

    $credentials = json_decode($json, true);
    if (!is_array($credentials)) {
      throw new \RuntimeException('認証情報の形式が正しくありません。設定画面で再入力してください。');
    }

    $args = [
      'start_date' => (string) apply_filters('original_ga4_ranking_date_range_start', '30daysAgo'),
      'url_filter' => (string) get_option('ga4_ranking_dimension_filter', ''),
      'hostname' => (string) get_option('ga4_ranking_hostname', ''),
      'limit' => (int) apply_filters('original_ga4_ranking_fetch_limit', 1000),
      'timeout' => (int) apply_filters('original_ga4_ranking_api_timeout', 15),
    ];

    $raw_rows = $this->client->fetch($credentials, $property_id, $args);

    return self::aggregate_by_post($raw_rows);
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
      $post_id = url_to_postid($raw_row['page_path']);
      if (empty($post_id)) {
        continue;
      }
      $post_id = (int) $post_id;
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
  private static function safe_message(\Throwable $e): string
  {
    $message = $e->getMessage();
    if (stripos($message, 'private_key') !== false || stripos($message, 'BEGIN PRIVATE KEY') !== false) {
      return get_class($e) . ': 認証情報に起因するエラーが発生しました。';
    }
    return get_class($e) . ': ' . mb_substr($message, 0, 500);
  }

  /**
   * @return array{fetched_at:?int,rows:array<int,array{post_id:int,pv:int}>,last_error:?string,last_error_at:?int}
   */
  public static function get_raw(): array
  {
    $cache = self::cached();

    return array_merge([
      'fetched_at' => null,
      'rows' => [],
      'last_error' => null,
      'last_error_at' => null,
    ], $cache === false ? [] : $cache);
  }
}
