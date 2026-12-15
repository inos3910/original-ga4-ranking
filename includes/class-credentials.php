<?php

namespace Sharesl\Original\Ga4\Ranking;

if (!defined('ABSPATH')) {
  exit;
}

/**
 * GA4サービスアカウントの認証情報（JSONキー）を暗号化・復号するクラス。
 *
 * - 暗号化: sodium_crypto_secretbox。呼ぶたびに乱数のnonceを付ける
 * - 保存形式: バージョン接頭辞 + base64(nonce . ciphertext)
 * - 鍵: 定数 ORIGINAL_GA4_RANKING_KEY があればそれを使い、なければ AUTH_KEY と SECURE_AUTH_SALT から導出する
 */
class Credentials
{
  private const VERSION_PREFIX = 'v1:';

  /**
   * 平文のJSON文字列を暗号化して保存用の文字列にする。
   */
  public static function encrypt(string $plaintext): string
  {
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $ciphertext = sodium_crypto_secretbox($plaintext, $nonce, self::key());
    return self::VERSION_PREFIX . base64_encode($nonce . $ciphertext);
  }

  /**
   * 暗号化済み文字列を復号する。復号できない場合は null を返す。
   */
  public static function decrypt(string $encoded): ?string
  {
    if (!self::is_encrypted($encoded)) {
      return null;
    }

    $raw = base64_decode(substr($encoded, strlen(self::VERSION_PREFIX)), true);
    if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
      return null;
    }

    $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $ciphertext = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $plaintext = sodium_crypto_secretbox_open($ciphertext, $nonce, self::key());

    return $plaintext === false ? null : $plaintext;
  }

  /**
   * 保存済みの認証情報を平文のJSON文字列で返す。
   * 旧版の平文データならその場で暗号化して保存し直す（一度きり）。
   *
   * @return string|null 未設定なら空文字、復号できなければ null
   */
  public static function load(string $option_name): ?string
  {
    $stored = get_option($option_name, '');
    if (!is_string($stored) || $stored === '') {
      return '';
    }
    if (self::looks_like_plaintext_json($stored)) {
      self::migrate_plaintext($option_name);
      return $stored;
    }
    return self::decrypt($stored);
  }

  /**
   * 平文で保存されている旧版の認証情報を暗号化して置き換える。
   */
  public static function migrate_plaintext(string $option_name): void
  {
    $stored = get_option($option_name, '');
    if (!self::looks_like_plaintext_json($stored)) {
      return;
    }
    update_option($option_name, self::encrypt($stored), false);
  }

  /**
   * この暗号化形式で保存された値かどうか（バージョン接頭辞で判定）。
   */
  public static function is_encrypted($value): bool
  {
    return is_string($value) && str_starts_with($value, self::VERSION_PREFIX);
  }

  /**
   * JSONとして解釈できる文字列（＝移行対象の平文データ）かどうか。
   */
  public static function looks_like_plaintext_json($value): bool
  {
    if (!is_string($value) || $value === '' || self::is_encrypted($value)) {
      return false;
    }
    return is_array(json_decode($value, true));
  }

  private static function key(): string
  {
    $seed = defined('ORIGINAL_GA4_RANKING_KEY')
      ? (string) ORIGINAL_GA4_RANKING_KEY
      : (string) AUTH_KEY . (string) SECURE_AUTH_SALT;

    return sodium_crypto_generichash($seed, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
  }
}
