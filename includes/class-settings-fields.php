<?php

namespace Sharesl\Original\Ga4\Ranking;

if (!defined('ABSPATH')) {
  exit;
}

/**
 * 設定画面の各フィールド・キャッシュ状態のHTML出力を担当するクラス（表示専用）。
 */
class SettingsFields
{
  public static function credentials_status(string $option_name): array
  {
    $stored = get_option($option_name, '');
    if (!is_string($stored) || $stored === '') {
      return ['state' => 'empty'];
    }
    if (!Credentials::is_encrypted($stored)) {
      return ['state' => 'error'];
    }
    $json = Credentials::decrypt($stored);
    if ($json === null) {
      return ['state' => 'error'];
    }
    $decoded = json_decode($json, true);
    $email = is_array($decoded) ? (string) ($decoded['client_email'] ?? '') : '';
    return ['state' => 'ok', 'client_email' => $email];
  }

  public static function credentials_field(string $option_name): void
  {
    $status = self::credentials_status($option_name);
  ?>
    <p>
      <textarea class="large-text code" id="<?php echo esc_attr($option_name); ?>" name="<?php echo esc_attr($option_name); ?>" cols="160" rows="7" placeholder="変更する場合のみ、新しいJSONキーを貼り付けてください"></textarea>
    </p>
    <?php if ($status['state'] === 'ok') : ?>
      <p class="description">保存済み（client_email: <?php echo esc_html($status['client_email']); ?>）</p>
    <?php elseif ($status['state'] === 'error') : ?>
      <p class="description" style="color:#d63638;">保存済みのJSONキーを復号できません。再入力してください。</p>
    <?php else : ?>
      <p class="description">未設定です。GCPのサービスアカウントから取得したJSONキーを貼り付けてください。</p>
    <?php endif; ?>
  <?php
  }

  public static function property_id_field(string $option_name): void
  { ?>
    <p>
      <input class="regular-text code" type="text" id="<?php echo esc_attr($option_name); ?>" name="<?php echo esc_attr($option_name); ?>" value="<?php echo esc_attr((string) get_option($option_name)); ?>">
    </p>
    <p class="description">記事を取得したいGA4プロパティのID</p>
  <?php
  }

  public static function url_filter_field(string $option_name): void
  { ?>
    <p>
      <input class="regular-text code" type="text" id="<?php echo esc_attr($option_name); ?>" name="<?php echo esc_attr($option_name); ?>" value="<?php echo esc_attr((string) get_option($option_name)); ?>">
    </p>
    <p class="description">/column/ など、記事を取得したいディレクトリ（前方一致）</p>
  <?php
  }

  public static function hostname_field(string $option_name): void
  { ?>
    <p>
      <input class="regular-text code" type="text" id="<?php echo esc_attr($option_name); ?>" name="<?php echo esc_attr($option_name); ?>" value="<?php echo esc_attr((string) get_option($option_name)); ?>">
    </p>
    <p class="description">example.com など、集計対象を絞り込みたい場合のホスト名。空欄なら絞り込みません。</p>
  <?php
  }

  public static function delete_on_uninstall_field(string $option_name): void
  {
    $checked = get_option($option_name, '') === '1';
  ?>
    <p>
      <label>
        <input type="checkbox" id="<?php echo esc_attr($option_name); ?>" name="<?php echo esc_attr($option_name); ?>" value="1" <?php checked($checked); ?>>
        プラグイン削除時に設定を削除する
      </label>
    </p>
    <p class="description">チェックを入れて保存した場合のみ、削除時に認証情報・設定・キャッシュを削除します。既定はオフです。</p>
  <?php
  }

  /**
   * 設定フォームとキャッシュ状態・今すぐ更新ボタンを含む画面全体を出力する。
   */
  public static function page(string $settings_group, array $raw): void
  { ?>
    <div class="wrap">
      <h1>人気記事（GA4）設定</h1>
      <?php settings_errors(); ?>
      <div class="admin_optional">
        <form method="post" action="options.php">
          <?php settings_fields($settings_group); ?>
          <?php do_settings_sections($settings_group); ?>
          <?php submit_button(); ?>
        </form>
        <hr>
        <table class="form-table">
          <tr>
            <th scope="row">キャッシュの状態</th>
            <td>
              <p>
                <?php if ($raw['fetched_at']) : ?>
                  最終取得: <?php echo esc_html(wp_date('Y-m-d H:i:s', $raw['fetched_at'])); ?>（<?php echo count($raw['rows']); ?>件）
                  <?php if (!empty($raw['next_refresh_at'])) : ?>
                    <br>次回の更新予定: <?php echo esc_html(wp_date('Y-m-d H:i:s', (int) $raw['next_refresh_at'])); ?> 以降（裏で取り直し、それまでは上記の結果を表示します）
                  <?php endif; ?>
                <?php else : ?>
                  まだ取得していません。
                <?php endif; ?>
              </p>
              <?php if (!empty($raw['last_error'])) : ?>
                <p class="description" style="color:#d63638;">
                  直近のエラー（<?php echo esc_html(wp_date('Y-m-d H:i:s', (int) $raw['last_error_at'])); ?>）: <?php echo esc_html($raw['last_error']); ?>
                </p>
              <?php endif; ?>
              <form method="post" action="">
                <?php wp_nonce_field('ga4_ranking_refresh_now'); ?>
                <p>
                  <button type="submit" class="button button-secondary" name="ga4_ranking_refresh_now" value="1">今すぐ更新</button>
                </p>
                <p class="description">GA4から最新のデータをその場で取得します。</p>
              </form>
            </td>
          </tr>
        </table>
      </div>
    </div>
<?php
  }
}
