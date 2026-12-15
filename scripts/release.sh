#!/usr/bin/env bash
#
# 本番アップロード用のプラグインフォルダと ZIP を release/ に書き出す。
#
# 使い方:
#   bash scripts/release.sh
#
# 出力:
#   release/original-ga4-ranking/              … そのままアップロードするフォルダ
#   release/original-ga4-ranking-<Version>.zip … 管理画面の「アップロードして置き換え」用
#
# コミット済みの内容（git archive HEAD）を元にし、vendor は composer.lock から
# 入れ直す。手元の未コミット物や開発用ファイルは含めない。

set -euo pipefail

SLUG='original-ga4-ranking'
ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
RELEASE_DIR="${ROOT_DIR}/release"
OUT_DIR="${RELEASE_DIR}/${SLUG}"
PHP_BIN="${PHP_BIN:-php}"

# 実行時に不要なファイル（出力から削除する）
DEV_PATHS=(docs tests scripts readme.md .gitignore composer.json composer.lock vendor/.gitignore)

fail() {
  echo "[release] エラー: $*" >&2
  exit 1
}

cd "$ROOT_DIR"

# 1. 前提の確認
for cmd in git composer zip "$PHP_BIN"; do
  command -v "$cmd" >/dev/null 2>&1 || fail "${cmd} が見つかりません。"
done
if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
  fail "追跡対象のファイルに未コミットの変更があります。コミットしてから実行してください。"
fi

# 2. バージョンの読み取り（プラグインヘッダーの Version を正とする）
VERSION="$(sed -n 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*\([0-9A-Za-z._-]*\).*/\1/p' "${SLUG}.php" | head -n 1)"
[ -n "$VERSION" ] || fail "${SLUG}.php から Version を取得できませんでした。"
ZIP_PATH="${RELEASE_DIR}/${SLUG}-${VERSION}.zip"
COMMIT="$(git rev-parse --short HEAD)"
echo "[release] ${SLUG} ${VERSION}（commit ${COMMIT}）を書き出します。"

# 3. 出力先の作り直し
# 前回の出力は先に別名へ退けてから消す（Finder で開いていると削除中に
# .DS_Store が書き込まれ、rm が "Directory not empty" で失敗するため）
mkdir -p "$RELEASE_DIR"
rm -f "$ZIP_PATH"
if [ -e "$OUT_DIR" ]; then
  OLD_DIR="${RELEASE_DIR}/.old-${SLUG}-$$"
  mv "$OUT_DIR" "$OLD_DIR"
  rm -rf "$OLD_DIR" 2>/dev/null || rm -rf "$OLD_DIR" || echo "[release] 注意: 前回の出力 ${OLD_DIR#"$ROOT_DIR"/} を消せませんでした（出力には影響しません）。"
fi
mkdir -p "$OUT_DIR"

# 4. コミット済みの内容だけを取り出す
git archive HEAD | tar -x -C "$OUT_DIR"

# 5. composer.lock どおりに本番用の依存を入れる
echo "[release] composer install --no-dev を実行中..."
composer install --working-dir="$OUT_DIR" --no-dev --no-interaction --no-progress --quiet

# 6. 開発用ファイルの削除
for path in "${DEV_PATHS[@]}"; do
  rm -rf "${OUT_DIR:?}/${path}"
done
# Finder が出力フォルダを開くと .DS_Store が作られるため、ここでも消しておく
find "$OUT_DIR" -name '.DS_Store' -delete

# 7. 出力の検査
[ -f "${OUT_DIR}/vendor/autoload.php" ] || fail "vendor/autoload.php がありません。"
lint_targets=("${OUT_DIR}/${SLUG}.php" "${OUT_DIR}/uninstall.php" "${OUT_DIR}"/includes/*.php "${OUT_DIR}"/vendor/composer/*.php "${OUT_DIR}/vendor/autoload.php")
for file in "${lint_targets[@]}"; do
  "$PHP_BIN" -l "$file" >/dev/null || fail "構文エラー: ${file#"$RELEASE_DIR"/}"
done
OUT_VERSION="$(sed -n 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*\([0-9A-Za-z._-]*\).*/\1/p' "${OUT_DIR}/${SLUG}.php" | head -n 1)"
[ "$OUT_VERSION" = "$VERSION" ] || fail "出力の Version（${OUT_VERSION}）が一致しません。"
PHP_REQUIREMENT="$(grep -oE 'PHP_VERSION_ID >= [0-9]+' "${OUT_DIR}/vendor/composer/platform_check.php" 2>/dev/null || echo '記載なし')"

# 8. ZIP の作成（最上位フォルダは ${SLUG}/）
(cd "$RELEASE_DIR" && zip -qr -X "$(basename "$ZIP_PATH")" "$SLUG" -x '*.DS_Store')

# 9. 結果の表示
FILE_COUNT="$(find "$OUT_DIR" -type f | wc -l | tr -d ' ')"
OUT_SIZE="$(du -sh "$OUT_DIR" | cut -f1)"
echo "[release] 完了"
echo "  フォルダ : release/${SLUG}/（${FILE_COUNT} ファイル、${OUT_SIZE}）"
echo "  ZIP      : release/$(basename "$ZIP_PATH")"
echo "  PHP 要件 : ${PHP_REQUIREMENT}"
