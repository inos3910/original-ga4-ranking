<?php

namespace Sharesl\Original\Ga4\Ranking;

if (!defined('ABSPATH')) {
  exit;
}

/**
 * 「設定」メニュー配下の管理画面（メニュー登録・設定項目・今すぐ更新ボタン）を担当するクラス。
 */
class SettingsPage
{
  public const OPT_CREDENTIALS = 'ga4_ranking_credentials';
  public const OPT_PROPERTY_ID = 'ga4_ranking_property_id';
  public const OPT_URL_FILTER = 'ga4_ranking_dimension_filter';
  public const OPT_HOSTNAME = 'ga4_ranking_hostname';
  public const OPT_DELETE_ON_UNINSTALL = 'ga4_ranking_delete_data_on_uninstall';

  private const SLUG = 'original_ga4_ranking';
  private const GROUP = 'ga4-ranking-settings-group';

  private RankingCache $cache;

  public function __construct(RankingCache $cache)
  {
    $this->cache = $cache;
  }

  public function register_hooks(): void
  {
    add_action('admin_menu', [$this, 'add_menu']);
    add_action('admin_init', [$this, 'register_settings']);
    add_action('admin_init', [$this, 'maybe_migrate_plaintext_credentials']);
    add_action('admin_init', [$this, 'maybe_schedule_refresh_after_save']);
    add_action('admin_notices', [$this, 'missing_vendor_notice']);
    add_action('added_option', [$this, 'disable_autoload_for_secret_options'], 10, 2);
    add_action('updated_option', [$this, 'disable_autoload_for_secret_options'], 10, 2);
  }

  public function missing_vendor_notice(): void
  {
    if (!current_user_can('manage_options') || Ga4RankingPlugin::autoload_path() !== '') {
      return;
    }
    echo '<div class="notice notice-error"><p>Original GA4 Ranking の依存ライブラリがありません。プラグインディレクトリで composer install を実行してください。</p></div>';
  }

  public function add_menu(): void
  {
    add_options_page(
      '人気記事（GA4）設定',
      '人気記事（GA4）設定',
      'manage_options',
      self::SLUG,
      [$this, 'setting_page_html']
    );
  }

  public function register_settings(): void
  {
    register_setting(self::GROUP, self::OPT_CREDENTIALS, [
      'type' => 'string',
      'sanitize_callback' => [$this, 'sanitize_credentials'],
      'default' => '',
    ]);
    register_setting(self::GROUP, self::OPT_PROPERTY_ID, [
      'type' => 'string',
      'sanitize_callback' => [$this, 'sanitize_property_id'],
      'default' => '',
    ]);
    register_setting(self::GROUP, self::OPT_URL_FILTER, [
      'type' => 'string',
      'sanitize_callback' => [$this, 'sanitize_dimension_filter'],
      'default' => '',
    ]);
    register_setting(self::GROUP, self::OPT_HOSTNAME, [
      'type' => 'string',
      'sanitize_callback' => [$this, 'sanitize_hostname'],
      'default' => '',
    ]);
    register_setting(self::GROUP, self::OPT_DELETE_ON_UNINSTALL, [
      'type' => 'string',
      'sanitize_callback' => [$this, 'sanitize_checkbox'],
      'default' => '',
    ]);

    add_settings_section('ga4_ranking_section', '', null, self::GROUP);

    add_settings_field('ga4_ranking_credentials', 'JSONキー', [$this, 'render_credentials_field'], self::GROUP, 'ga4_ranking_section', ['label_for' => self::OPT_CREDENTIALS]);
    add_settings_field('ga4_ranking_property_id', 'GA4プロパティID', [$this, 'render_property_id_field'], self::GROUP, 'ga4_ranking_section', ['label_for' => self::OPT_PROPERTY_ID]);
    add_settings_field('ga4_ranking_dimension_filter', 'URLフィルター', [$this, 'render_url_filter_field'], self::GROUP, 'ga4_ranking_section', ['label_for' => self::OPT_URL_FILTER]);
    add_settings_field('ga4_ranking_hostname', 'ホスト名フィルター', [$this, 'render_hostname_field'], self::GROUP, 'ga4_ranking_section', ['label_for' => self::OPT_HOSTNAME]);
    add_settings_field('ga4_ranking_delete_data_on_uninstall', '削除時の設定', [$this, 'render_delete_on_uninstall_field'], self::GROUP, 'ga4_ranking_section', ['label_for' => self::OPT_DELETE_ON_UNINSTALL]);
  }

  public function sanitize_credentials($value)
  {
    $value = is_string($value) ? trim($value) : '';
    if ($value === '') {
      return (string) get_option(self::OPT_CREDENTIALS, '');
    }

    // update_option() は sanitize_option 経由でこのコールバックを再度通すため、
    // 既に暗号化済みの値（平文からの移行や「今すぐ更新」経由の保存）はそのまま通す。
    if (Credentials::is_encrypted($value)) {
      return $value;
    }

    $decoded = json_decode($value, true);
    if (!is_array($decoded) || empty($decoded['client_email']) || empty($decoded['private_key'])) {
      $this->add_settings_error_once('ga4_ranking_credentials', 'JSONキーの形式が正しくありません。');
      return (string) get_option(self::OPT_CREDENTIALS, '');
    }

    return Credentials::encrypt($value);
  }

  public function sanitize_property_id($value)
  {
    $value = is_string($value) ? preg_replace('/\D+/', '', $value) : '';
    return is_string($value) ? $value : '';
  }

  public function sanitize_dimension_filter($value)
  {
    $value = is_string($value) ? trim($value) : '';
    if ($value === '') {
      return '';
    }
    if (!str_starts_with($value, '/')) {
      $this->add_settings_error_once('ga4_ranking_dimension_filter', 'URLフィルターは / から指定してください。');
      return (string) get_option(self::OPT_URL_FILTER, '');
    }
    return $value;
  }

  public function sanitize_hostname($value)
  {
    $value = is_string($value) ? trim($value) : '';
    if ($value === '') {
      return '';
    }
    // スキームやパスが混入していたら取り除き、ホスト名相当のみ残す
    $host = wp_parse_url($value, PHP_URL_HOST);
    return is_string($host) && $host !== '' ? $host : $value;
  }

  public function sanitize_checkbox($value): string
  {
    return $value === '1' ? '1' : '';
  }

  private function add_settings_error_once(string $code, string $message, string $type = 'error'): void
  {
    foreach ((array) get_settings_errors('ga4_ranking_notice') as $error) {
      if (($error['code'] ?? '') === $code) {
        return;
      }
    }
    add_settings_error('ga4_ranking_notice', $code, $message, $type);
  }

  /**
   * options.php 経由の保存では autoload を指定できないため、保存後にまとめて無効化する。
   */
  public function disable_autoload_for_secret_options(string $option): void
  {
    if (!in_array($option, [self::OPT_CREDENTIALS, RankingCache::OPTION_NAME], true)) {
      return;
    }
    if (function_exists('wp_set_option_autoload')) {
      wp_set_option_autoload($option, false);
    }
  }

  /**
   * 平文で保存されている既存の認証情報を、管理画面表示時に一度だけ暗号化して置き換える。
   */
  public function maybe_migrate_plaintext_credentials(): void
  {
    if (!is_admin() || !current_user_can('manage_options')) {
      return;
    }
    $value = get_option(self::OPT_CREDENTIALS, '');
    if (!Credentials::looks_like_plaintext_json($value)) {
      return;
    }
    update_option(self::OPT_CREDENTIALS, Credentials::encrypt($value), false);
  }

  /**
   * 設定保存の直後（?settings-updated=true）に、その場での取得予約を入れる。
   */
  public function maybe_schedule_refresh_after_save(): void
  {
    if (!is_admin() || !current_user_can('manage_options')) {
      return;
    }
    $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
    if ($page !== self::SLUG || empty($_GET['settings-updated'])) {
      return;
    }
    RankingCache::schedule_immediate_refresh();
  }

  public function render_credentials_field(): void
  {
    SettingsFields::credentials_field(self::OPT_CREDENTIALS);
  }

  public function render_property_id_field(): void
  {
    SettingsFields::property_id_field(self::OPT_PROPERTY_ID);
  }

  public function render_url_filter_field(): void
  {
    SettingsFields::url_filter_field(self::OPT_URL_FILTER);
  }

  public function render_hostname_field(): void
  {
    SettingsFields::hostname_field(self::OPT_HOSTNAME);
  }

  public function render_delete_on_uninstall_field(): void
  {
    SettingsFields::delete_on_uninstall_field(self::OPT_DELETE_ON_UNINSTALL);
  }

  public function setting_page_html(): void
  {
    if (!current_user_can('manage_options')) {
      return;
    }

    if (isset($_POST['ga4_ranking_refresh_now'])) {
      check_admin_referer('ga4_ranking_refresh_now');
      $ok = $this->cache->refresh();
      add_settings_error('ga4_ranking_notice', 'ga4_ranking_refresh', $ok ? '更新しました。' : '更新に失敗しました。下部のエラー内容をご確認ください。', $ok ? 'success' : 'error');
    }

    SettingsFields::page(self::GROUP, RankingCache::get_raw());
  }
}
