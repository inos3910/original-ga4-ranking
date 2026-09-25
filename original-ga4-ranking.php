<?php

/**
 * Plugin Name: Original GA4 Ranking
 * Plugin URI: https://github.com/inos3910/original-ga4-ranking
 * Update URI: https://github.com/inos3910/original-ga4-ranking
 * Description: GA4人気記事ランキング取得プラグイン
 * Author: SHARESL
 * Author URI: https://sharesl.net/
 * Version: 1.1
 */

namespace Sharesl\Original\Ga4\Ranking;

if (!defined('ABSPATH')) {
  exit;
}

use Google\Analytics\Data\V1beta\BetaAnalyticsDataClient;
use Google\Analytics\Data\V1beta\DateRange;
use Google\Analytics\Data\V1beta\Dimension;
use Google\Analytics\Data\V1beta\Filter;
use Google\Analytics\Data\V1beta\Filter\StringFilter;
use Google\Analytics\Data\V1beta\Filter\StringFilter\MatchType;
use Google\Analytics\Data\V1beta\FilterExpression;
use Google\Analytics\Data\V1beta\Metric;
use Google\ApiCore\ApiException;

class Ga4RankingPlugin
{
  private const CACHE_PREFIX = 'original_ga4_ranking_data_';

  public function __construct()
  {
    add_action('plugins_loaded', [$this, 'plugins_loaded']);
  }

  public function plugins_loaded()
  {
    add_action('admin_menu', [$this, 'add_menu']);
    add_action('admin_init', [$this, 'register_settings']);
    add_action('admin_notices', [$this, 'missing_vendor_notice']);
    add_action('transition_post_status', [$this, 'transition_post_status'], 10, 3);
  }

  public function missing_vendor_notice()
  {
    if (!current_user_can('manage_options') || self::autoload_path() !== '') {
      return;
    }
    echo '<div class="notice notice-error"><p>Original GA4 Ranking の依存ライブラリがありません。プラグインディレクトリで composer install を実行してください。</p></div>';
  }

  public function transition_post_status($new_status, $old_status, $post)
  {
    $statuses = ['private', 'trash', 'draft'];
    if (in_array($new_status, $statuses, true)) {
      $this->delete_ranking_cache();
    }
  }

  public function add_menu()
  {
    add_menu_page(
      '人気記事（GA4）設定',
      '人気記事（GA4）設定',
      'manage_options',
      'original_ga4_ranking',
      [$this, 'setting_page_html'],
      'dashicons-admin-settings',
      5
    );
  }

  public function register_settings()
  {
    register_setting('ga4-ranking-settings-group', 'ga4_ranking_credentials', [
      'type' => 'string',
      'sanitize_callback' => [$this, 'sanitize_credentials'],
      'default' => '',
    ]);
    register_setting('ga4-ranking-settings-group', 'ga4_ranking_property_id', [
      'type' => 'string',
      'sanitize_callback' => [$this, 'sanitize_property_id'],
      'default' => '',
    ]);
    register_setting('ga4-ranking-settings-group', 'ga4_ranking_dimension_filter', [
      'type' => 'string',
      'sanitize_callback' => [$this, 'sanitize_dimension_filter'],
      'default' => '',
    ]);

    add_settings_section(
      'ga4_ranking_section',
      '',
      [],
      'ga4-ranking-settings-group'
    );

    add_settings_field(
      'ga4_ranking_credentials',
      'JSONキー',
      [$this, 'render_credentials_field'],
      'ga4-ranking-settings-group',
      'ga4_ranking_section',
      ['label_for' => 'ga4_ranking_credentials']
    );

    add_settings_field(
      'ga4_ranking_property_id',
      'GA4プロパティID',
      [$this, 'render_property_id_field'],
      'ga4-ranking-settings-group',
      'ga4_ranking_section',
      ['label_for' => 'ga4_ranking_property_id']
    );

    add_settings_field(
      'ga4_ranking_dimension_filter',
      'URLフィルター',
      [$this, 'render_url_filter_field'],
      'ga4-ranking-settings-group',
      'ga4_ranking_section',
      ['label_for' => 'ga4_ranking_dimension_filter']
    );
  }

  public function sanitize_credentials($value)
  {
    $value = is_string($value) ? trim($value) : '';
    if ($value === '') {
      return '';
    }

    $credentials = json_decode($value, true);
    if (!is_array($credentials) || empty($credentials['client_email']) || empty($credentials['private_key'])) {
      add_settings_error('ga4_ranking_notice', 'ga4_ranking_credentials', 'JSONキーの形式が正しくありません。');
      return (string) get_option('ga4_ranking_credentials', '');
    }

    return $value;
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
      add_settings_error('ga4_ranking_notice', 'ga4_ranking_dimension_filter', 'URLフィルターは / から指定してください。');
      return (string) get_option('ga4_ranking_dimension_filter', '');
    }
    return $value;
  }

  public function render_credentials_field()
  { ?>
    <p>
      <textarea class="large-text code" id="ga4_ranking_credentials" name="ga4_ranking_credentials" cols="160" rows="7"><?php echo esc_textarea((string) get_option('ga4_ranking_credentials')); ?></textarea>
    </p>
    <p class="description">GCPのサービスアカウントから取得したJSONキー</p>
  <?php
  }

  public function render_property_id_field()
  { ?>
    <p>
      <input class="regular-text code" type="text" id="ga4_ranking_property_id" name="ga4_ranking_property_id" value="<?php echo esc_attr((string) get_option('ga4_ranking_property_id')); ?>">
    </p>
    <p class="description">記事を取得したいGA4プロパティのID</p>
  <?php
  }

  public function render_url_filter_field()
  { ?>
    <p>
      <input class="regular-text code" type="text" id="ga4_ranking_dimension_filter" name="ga4_ranking_dimension_filter" value="<?php echo esc_attr((string) get_option('ga4_ranking_dimension_filter')); ?>">
    </p>
    <p class="description">/column/ など、記事を取得したいディレクトリ</p>
  <?php
  }

  private function delete_ranking_cache()
  {
    global $wpdb;
    $names = [
      $wpdb->esc_like('_transient_' . self::CACHE_PREFIX) . '%',
      $wpdb->esc_like('_transient_timeout_' . self::CACHE_PREFIX) . '%',
    ];
    $wpdb->query($wpdb->prepare(
      "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
      $names[0],
      $names[1]
    ));
  }

  public function setting_page_html()
  {
    if (!current_user_can('manage_options')) {
      return;
    }

    if (isset($_POST['clear_ga4_ranking_cache'])) {
      check_admin_referer('clear_ga4_ranking_cache');
      $this->delete_ranking_cache();
      add_settings_error('ga4_ranking_notice', 'ga4_ranking_notice', 'キャッシュをクリアしました', 'success');
    }
  ?>
    <div class="wrap">
      <h1>人気記事（GA4）設定</h1>
      <?php settings_errors(); ?>
      <div class="admin_optional">
        <form method="post" action="options.php">
          <?php settings_fields('ga4-ranking-settings-group'); ?>
          <?php do_settings_sections('ga4-ranking-settings-group'); ?>
          <?php submit_button(); ?>
        </form>
        <hr>
        <table class="form-table">
          <tr>
            <th scope="row">キャッシュ</th>
            <td>
              <form method="post" action="">
                <?php wp_nonce_field('clear_ga4_ranking_cache'); ?>
                <p>
                  <button type="submit" class="button button-secondary" name="clear_ga4_ranking_cache" value="1">キャッシュをクリア</button>
                </p>
                <p class="description">キャッシュをクリアして次回表示時に最新の情報を取得します。</p>
              </form>
            </td>
          </tr>
        </table>
      </div>
    </div>
<?php
  }

  public static function get_ranking_data($limit = 1000)
  {
    $limit = (int) $limit;
    if ($limit < 1) {
      return [];
    }

    $transient_name = self::CACHE_PREFIX . $limit;
    $rank_data = get_transient($transient_name);
    if (is_array($rank_data) && $rank_data !== []) {
      return $rank_data;
    }

    $json = get_option('ga4_ranking_credentials');
    $property_id = get_option('ga4_ranking_property_id');
    $dimension_filter_dir = get_option('ga4_ranking_dimension_filter');
    if (!is_string($json) || $json === '' || !is_string($property_id) || $property_id === '') {
      return [];
    }

    $credentials = json_decode($json, true);
    if (!is_array($credentials)) {
      return [];
    }

    $autoload = self::autoload_path();
    if ($autoload === '') {
      return [];
    }
    require_once $autoload;

    $client = null;
    try {
      $client = new BetaAnalyticsDataClient([
        'credentials' => $credentials,
      ]);

      $report = [
        'property' => 'properties/' . $property_id,
        'limit' => 1000,
        'dateRanges' => [
          new DateRange([
            'start_date' => '30daysAgo',
            'end_date' => 'yesterday',
          ]),
        ],
        'dimensions' => [
          new Dimension([
            'name' => 'pagePath',
          ]),
        ],
        'metrics' => [
          new Metric([
            'name' => 'screenPageViews',
          ]),
        ],
      ];

      if (is_string($dimension_filter_dir) && $dimension_filter_dir !== '') {
        $report['dimensionFilter'] = new FilterExpression([
          'filter' => new Filter([
            'field_name' => 'pagePath',
            'string_filter' => new StringFilter([
              'match_type' => MatchType::PARTIAL_REGEXP,
              'value' => $dimension_filter_dir . '[^\?]+',
            ]),
          ]),
        ]);
      }

      $response = $client->runReport($report);
    } catch (ApiException $e) {
      return [];
    } finally {
      if ($client instanceof BetaAnalyticsDataClient) {
        $client->close();
      }
    }

    if (!isset($response)) {
      return [];
    }

    $rank_data = [];
    foreach ($response->getRows() as $row) {
      $dimension_values = $row->getDimensionValues();
      $metric_values = $row->getMetricValues();
      if (empty($dimension_values) || empty($metric_values)) {
        continue;
      }

      $page_path = $dimension_values[0]->getValue();
      $post_id = url_to_postid($page_path);
      if (empty($post_id)) {
        continue;
      }

      $post = get_post($post_id);
      if (empty($post) || $post->post_status !== 'publish') {
        continue;
      }

      $rank_data[] = [
        'page_path' => $page_path,
        'pv' => $metric_values[0]->getValue(),
        'post_id' => $post_id,
        'url' => get_permalink($post_id),
      ];

      if (count($rank_data) >= $limit) {
        break;
      }
    }

    set_transient($transient_name, $rank_data, 12 * HOUR_IN_SECONDS);

    return $rank_data;
  }

  private static function autoload_path()
  {
    $path = plugin_dir_path(__FILE__) . 'vendor/autoload.php';
    return is_readable($path) ? $path : '';
  }
}

new Ga4RankingPlugin();
