<?php

namespace Sharesl\Original\Ga4\Ranking;

if (!defined('ABSPATH')) {
  exit;
}

/**
 * GA4から取得したランキングデータの保存・更新（WP-Cron）を担当するクラス。
 *
 * フロント側は本クラスが保存した option を読むだけで、GA4 APIは呼ばない。
 */
class RankingCache
{
  public const OPTION_NAME = 'ga4_ranking_cache';
  public const HOURLY_HOOK = 'original_ga4_ranking_refresh';
  public const RUN_NOW_HOOK = 'original_ga4_ranking_run_now';
  public const RETRY_HOOK = 'original_ga4_ranking_retry';

  private const RETRY_DELAY = 30 * MINUTE_IN_SECONDS;

  private Ga4Client $client;

  public function __construct(?Ga4Client $client = null)
  {
    $this->client = $client ?? new Ga4Client();
  }

  public function register_hooks(): void
  {
    add_action(self::HOURLY_HOOK, [$this, 'maybe_refresh']);
    add_action(self::RUN_NOW_HOOK, [$this, 'refresh']);
    add_action(self::RETRY_HOOK, [$this, 'refresh']);
  }

  public static function activate(): void
  {
    if (!wp_next_scheduled(self::HOURLY_HOOK)) {
      wp_schedule_event(time(), 'hourly', self::HOURLY_HOOK);
    }
  }

  public static function deactivate(): void
  {
    wp_clear_scheduled_hook(self::HOURLY_HOOK);
    wp_clear_scheduled_hook(self::RUN_NOW_HOOK);
    wp_clear_scheduled_hook(self::RETRY_HOOK);
  }

  /**
   * hourly cron から呼ばれる。更新間隔が経過していれば取得する。
   */
  public function maybe_refresh(): void
  {
    $cache = self::get_raw();
    $interval = (int) apply_filters('original_ga4_ranking_refresh_interval', 12 * HOUR_IN_SECONDS);
    $fetched_at = (int) ($cache['fetched_at'] ?? 0);

    if ($fetched_at > 0 && (time() - $fetched_at) < $interval) {
      return;
    }

    $this->refresh();
  }

  /**
   * 直ちに再取得する単発イベントを（重複がなければ）予約する。
   */
  public static function schedule_immediate_refresh(): void
  {
    if (!wp_next_scheduled(self::RUN_NOW_HOOK)) {
      wp_schedule_single_event(time() + 1, self::RUN_NOW_HOOK);
    }
  }

  private static function schedule_retry(): void
  {
    if (!wp_next_scheduled(self::RETRY_HOOK)) {
      wp_schedule_single_event(time() + self::RETRY_DELAY, self::RETRY_HOOK);
    }
  }

  /**
   * GA4から取得し直し、post_idごとにPVを合算してPV降順で保存する。
   * 例外はここで捕まえ、失敗時は前回のrowsを残してエラーを記録する。
   */
  public function refresh(): bool
  {
    $cache = self::get_raw();

    try {
      $rows = $this->fetch_rows();
      $cache['rows'] = $rows;
      $cache['fetched_at'] = time();
      $cache['last_error'] = null;
      $cache['last_error_at'] = null;
      update_option(self::OPTION_NAME, $cache, false);
      return true;
    } catch (\Throwable $e) {
      $cache['last_error'] = self::safe_message($e);
      $cache['last_error_at'] = time();
      update_option(self::OPTION_NAME, $cache, false);
      self::schedule_retry();
      return false;
    }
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
    $cache = get_option(self::OPTION_NAME, []);
    if (!is_array($cache)) {
      $cache = [];
    }

    return array_merge([
      'fetched_at' => null,
      'rows' => [],
      'last_error' => null,
      'last_error_at' => null,
    ], $cache);
  }
}
