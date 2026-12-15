<?php

namespace Sharesl\Original\Ga4\Ranking;

if (!defined('ABSPATH')) {
  exit;
}

/**
 * ランキングデータの保存と更新時期を担当するクラス。
 *
 * - 最後に取得できた結果は期限なしで保存し、表示には常にそれを使う（ランキングを空にしない）
 * - 更新時期（取得から11時間）を過ぎたら、WP-Cronに取り直しを1回だけ登録して裏で上書きする
 * - API失敗時は前回の結果を残し、10分後に取り直す
 * - その場で取得するのは、保存済みの結果が一度もないときだけ
 */
class RankingCache
{
  public const OPTION_NAME = 'ga4_ranking_cache';
  public const REFRESH_HOOK = 'original_ga4_ranking_refresh_async';
  private const LOCK_NAME = 'ga4_ranking_fetch_lock';
  private const CACHE_VERSION = 'persistent-1';
  /** 旧版（1.2.0）が登録していたCron */
  private const LEGACY_HOOKS = ['original_ga4_ranking_refresh', 'original_ga4_ranking_run_now', 'original_ga4_ranking_retry'];

  private RankingFetcher $fetcher;

  public function __construct(?RankingFetcher $fetcher = null)
  {
    $this->fetcher = $fetcher ?? new RankingFetcher();
  }

  public function register_hooks(): void
  {
    add_action(self::REFRESH_HOOK, [$this, 'refresh']);

    // 旧版のCron・キャッシュを一度だけ片付ける
    if (get_option('ga4_ranking_cache_version') !== self::CACHE_VERSION) {
      foreach (self::LEGACY_HOOKS as $hook) {
        wp_clear_scheduled_hook($hook);
      }
      delete_transient(self::OPTION_NAME);
      delete_option(self::OPTION_NAME);
      update_option('ga4_ranking_cache_version', self::CACHE_VERSION, false);
    }
  }

  public static function activate(): void
  {
    self::deactivate();
  }

  public static function deactivate(): void
  {
    foreach (array_merge(self::LEGACY_HOOKS, [self::REFRESH_HOOK]) as $hook) {
      wp_clear_scheduled_hook($hook);
    }
  }

  /** 取得条件（これが変わったら取り直す）。認証情報は結果に影響しないため含めない。 */
  private static function context(): string
  {
    return hash('sha256', serialize([
      get_option(SettingsPage::OPT_PROPERTY_ID, ''),
      get_option(SettingsPage::OPT_URL_FILTER, ''),
      get_option(SettingsPage::OPT_HOSTNAME, ''),
      apply_filters('original_ga4_ranking_date_range_start', '30daysAgo'),
      apply_filters('original_ga4_ranking_fetch_limit', 1000),
      home_url('/'),
    ]));
  }

  /**
   * 表示用の保存データを返す。必要なら裏での取り直しを登録する。
   *
   * @return array{rows:array<int,array{post_id:int,pv:int}>,fetched_at:?int,last_error:?string,last_error_at:?int}
   */
  public function get(): array
  {
    $stored = self::stored();
    if ($stored === null) {
      // 一度も取得していない（更新直後など）ときだけ、その場で取得する
      $this->refresh();
      return self::get_raw();
    }

    if (self::is_due($stored)) {
      self::schedule_refresh();
    }

    return self::get_raw();
  }

  /** GA4から取得して保存する。成功したら true。 */
  public function refresh(): bool
  {
    $expires = (int) get_option(self::LOCK_NAME, 0);
    if ($expires && $expires < time()) {
      delete_option(self::LOCK_NAME);
    }
    // add_optionの一意制約で、永続オブジェクトキャッシュの有無によらず多重取得を防ぐ
    if (!add_option(self::LOCK_NAME, time() + 120, '', false)) {
      return false;
    }

    try {
      $context = self::context();
      $previous = self::stored();
      $now = time();

      try {
        $cache = [
          'rows' => $this->fetcher->fetch_rows(),
          'fetched_at' => $now,
          'last_error' => null,
          'last_error_at' => null,
          'next_refresh_at' => $now + self::refresh_after(),
        ];
      } catch (\Throwable $e) {
        // 失敗しても前回の結果は残し（ランキングを空にしない）、少し間をおいて取り直す
        $cache = [
          'rows' => $previous['rows'] ?? [],
          'fetched_at' => $previous['fetched_at'] ?? null,
          'last_error' => RankingFetcher::safe_message($e),
          'last_error_at' => $now,
          'next_refresh_at' => $now + max(60, (int) apply_filters('original_ga4_ranking_error_ttl', 10 * MINUTE_IN_SECONDS)),
        ];
      }

      // 取得途中に設定が変わっていたら、古い条件の結果は保存しない
      if ($context !== self::context()) {
        return false;
      }

      $cache['context'] = $context;
      update_option(self::OPTION_NAME, $cache, false);
      return $cache['last_error'] === null;
    } finally {
      delete_option(self::LOCK_NAME);
    }
  }

  /** 取得から更新時期までの秒数（既定は12時間の1時間前＝11時間） */
  private static function refresh_after(): int
  {
    $interval = (int) apply_filters('original_ga4_ranking_refresh_interval', 12 * HOUR_IN_SECONDS);
    return max(60, $interval - HOUR_IN_SECONDS);
  }

  private static function is_due(array $stored): bool
  {
    return ($stored['context'] ?? '') !== self::context()
      || time() >= (int) ($stored['next_refresh_at'] ?? 0);
  }

  private static function schedule_refresh(): void
  {
    if (wp_next_scheduled(self::REFRESH_HOOK) === false) {
      wp_schedule_single_event(time(), self::REFRESH_HOOK);
    }
  }

  private static function stored(): ?array
  {
    $stored = get_option(self::OPTION_NAME, null);
    return is_array($stored) && isset($stored['rows']) && is_array($stored['rows']) ? $stored : null;
  }

  /**
   * 保存データをそのまま返す（条件が変わった直後は、取り直しが終わるまで前回の結果を返す）。
   *
   * @return array{rows:array<int,array{post_id:int,pv:int}>,fetched_at:?int,last_error:?string,last_error_at:?int}
   */
  public static function get_raw(): array
  {
    return array_merge([
      'rows' => [],
      'fetched_at' => null,
      'last_error' => null,
      'last_error_at' => null,
    ], self::stored() ?? []);
  }
}
