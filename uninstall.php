<?php

/**
 * プラグイン削除時の処理。
 *
 * 「プラグイン削除時に設定を削除する」がオンで保存されている場合だけ、
 * このプラグインの options（認証情報・設定・キャッシュ・チェック自体）を削除し、cron を解除する。
 * オフの場合は何も削除しない。
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
  exit;
}

if (get_option('ga4_ranking_delete_data_on_uninstall', '') !== '1') {
  return;
}

$options = [
  'ga4_ranking_credentials',
  'ga4_ranking_property_id',
  'ga4_ranking_dimension_filter',
  'ga4_ranking_hostname',
  'ga4_ranking_delete_data_on_uninstall',
  'ga4_ranking_cache',
  'ga4_ranking_cache_version',
  'ga4_ranking_fetch_lock',
];

foreach ($options as $option) {
  delete_option($option);
}

wp_clear_scheduled_hook('original_ga4_ranking_refresh');
wp_clear_scheduled_hook('original_ga4_ranking_run_now');
wp_clear_scheduled_hook('original_ga4_ranking_retry');
wp_clear_scheduled_hook('original_ga4_ranking_refresh_async');

// 1.2.1 のキャッシュ（transient）が残っている場合に備えて削除する
delete_transient('ga4_ranking_cache');
