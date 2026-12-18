
<?php

declare(strict_types=1);

/**
 * Mercari Mail Processor
 *
 * メルカリのメールを解析し、注文・在庫・売上・履歴を更新する。
 *
 * 処理対象:
 * - 購入
 * - 取引完了
 * - キャンセル
 */

require_once __DIR__ . '/DB.php';
require_once 'Mail/mimeDecode.php';

// ==================================================
// Configuration
// ==================================================

const KIND_PURCHASE = 1;
const KIND_COMPLETE = 2;
const KIND_CANCEL   = 3;

const SITE_MERCARI = 'メルカリ';

/**
 * 許可する送信元ドメイン。
 *
 * Gmail転送を利用する場合は、実際のFromヘッダーを確認して設定する。
 * 空配列は送信元検証を無効にするため、本番環境では推奨しない。
 */
const ALLOWED_SENDER_DOMAINS = [
    'mercari.jp',
];

// ==================================================
// Exceptions
// ==================================================

final class MailProcessingException extends RuntimeException
{
}

// ==================================================
// Mail Parser
// ==================================================

/**
 * メールを解析する。
 */
function parseMail(string $rawMail): object
{
    $params = [
        'include_bodies' => true,
        'decode_bodies'  => true,
        'decode_headers' => true,
        'crlf'           => "\r\n",
        'input'          => $rawMail,
    ];

    $structure = Mail_mimeDecode::decode($params);

    if (!is_object($structure)) {
        throw new MailProcessingException('メールの解析に失敗しました。');
    }

    return $structure;
}

/**
 * Fromヘッダーからメールアドレスを取得する。
 */
function getSenderAddress(object $structure): string
{
    $from = $structure->headers['from'] ?? '';

    if (!is_string($from) || $from === '') {
        throw new MailProcessingException('送信元情報がありません。');
    }

    $from = mb_decode_mimeheader($from);

    if (preg_match('/<\s*([^<>]+)\s*>/', $from, $matches)) {
        $address = trim($matches[1]);
    } else {
        $address = trim($from);
    }

    if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
        throw new MailProcessingException('送信元メールアドレスが不正です。');
    }

    return strtolower($address);
}

/**
 * 送信元ドメインを検証する。
 */
function isAllowedSender(string $sender): bool
{
    if (ALLOWED_SENDER_DOMAINS === []) {
        return false;
    }

    $domain = substr(strrchr($sender, '@'), 1);

    foreach (ALLOWED_SENDER_DOMAINS as $allowedDomain) {
        if (strcasecmp($domain, $allowedDomain) === 0) {
            return true;
        }
    }

    return false;
}

/**
 * MIMEパートの本文をUTF-8に変換する。
 */
function convertBodyToUtf8(object $part): string
{
    $body = $part->body ?? '';

    if (!is_string($body)) {
        return '';
    }

    $charset = $part->ctype_parameters['charset'] ?? 'ISO-2022-JP';

    if (!is_string($charset) || $charset === '') {
        $charset = 'ISO-2022-JP';
    }

    $converted = mb_convert_encoding($body, 'UTF-8', $charset);

    if (!mb_check_encoding($converted, 'UTF-8')) {
        throw new MailProcessingException('メール本文の文字コード変換に失敗しました。');
    }

    return $converted;
}

/**
 * MIME構造からテキスト本文を再帰的に取得する。
 */
function extractTextPart(object $structure): string
{
    $primary = strtolower($structure->ctype_primary ?? '');
    $secondary = strtolower($structure->ctype_secondary ?? '');

    if ($primary === 'text' && $secondary === 'plain') {
        return convertBodyToUtf8($structure);
    }

    if ($primary !== 'multipart') {
        return '';
    }

    $parts = $structure->parts ?? [];

    foreach ($parts as $part) {
        if (!is_object($part)) {
            continue;
        }

        $text = extractTextPart($part);

        if ($text !== '') {
            return $text;
        }
    }

    return '';
}

/**
 * メール本文を取得する。
 */
function extractMailBody(object $structure): string
{
    $body = extractTextPart($structure);

    if ($body === '') {
        throw new MailProcessingException('テキスト形式のメール本文がありません。');
    }

    return $body;
}

// ==================================================
// Body Parser
// ==================================================

/**
 * メール本文から商品情報・取引情報を抽出する。
 *
 * @return array{
 *     site_name: ?string,
 *     mid: ?string,
 *     item_name: ?string,
 *     item_id: ?string,
 *     item_price: ?string,
 *     buyer_name: ?string,
 *     kind: ?int
 * }
 */
function parseBody(string $body): array
{
    $info = [
        'site_name'  => null,
        'mid'        => null,
        'item_name'  => null,
        'item_id'    => null,
        'item_price' => null,
        'buyer_name' => null,
        'kind'       => null,
    ];

    $lines = preg_split('/\r\n|\r|\n/', $body);

    foreach ($lines as $rawLine) {
        $line = trim($rawLine);

        if ($line === '') {
            continue;
        }

        // サイト名
        if (str_contains($line, 'メルカリ')) {
            $info['site_name'] = SITE_MERCARI;
        }

        // 商品ID
        if (preg_match('/^商品ID\s*[:：]\s*(.+)$/u', $line, $matches)) {
            $info['mid'] = trim($matches[1]);
        }

        // 商品名
        if (preg_match('/^商品名\s*[:：]\s*(.+)$/u', $line, $matches)) {
            $info['item_name'] = trim($matches[1]);

            // 商品名末尾の【123456】から商品IDを取得
            if (preg_match('/【(\d{6})】\s*$/u', $info['item_name'], $idMatches)) {
                $info['item_id'] = $idMatches[1];
            }
        }

        // 商品価格
        if (preg_match('/^商品価格\s*[:：]\s*([\d,]+)\s*円?$/u', $line, $matches)) {
            $info['item_price'] = str_replace(',', '', $matches[1]);
        }

        // 購入メール
        if (
            str_contains($line, '下記の商品を')
            && str_contains($line, 'さんが購入しました。')
        ) {
            $buyer = str_replace(
                ['下記の商品を', 'さんが購入しました。'],
                '',
                $line
            );

            $info['buyer_name'] = trim($buyer);
            $info['kind'] = KIND_PURCHASE;
        }

        // 取引完了メール
        if (str_contains($line, '下記の商品の取引が完了')) {
            $info['kind'] = KIND_COMPLETE;
        }

        // キャンセルメール
        if (str_contains($line, 'キャンセル申請成立')) {
            $info['kind'] = KIND_CANCEL;
        }
    }

    return $info;
}

/**
 * 抽出した情報を検証する。
 */
function validateMailInfo(array $info): void
{
    if ($info['site_name'] !== SITE_MERCARI) {
        throw new MailProcessingException('対象サイトのメールではありません。');
    }

    if (empty($info['mid'])) {
        throw new MailProcessingException('取引IDを取得できませんでした。');
    }

    if (!in_array($info['kind'], [
        KIND_PURCHASE,
        KIND_COMPLETE,
        KIND_CANCEL,
    ], true)) {
        throw new MailProcessingException('メールの種類を判定できませんでした。');
    }

    if (
        $info['kind'] === KIND_PURCHASE
        && (
            empty($info['item_id'])
            || empty($info['item_name'])
            || $info['item_price'] === null
            || empty($info['buyer_name'])
        )
    ) {
        throw new MailProcessingException('購入メールの必須項目が不足しています。');
    }
}

// ==================================================
// Database
// ==================================================

/**
 * 購入処理。
 *
 * 注文登録・在庫減算・売上加算・履歴登録を
 * 1つのトランザクションで実行する。
 */
function handlePurchase(PDO $pdo, array $info): void
{
    // 注文の重複登録を防止
    $stmt = $pdo->prepare(
        'INSERT INTO mercaris
            (mid, item_id, item_name, item_price, buyer_name, shorikubun, created_at)
         VALUES
            (:mid, :item_id, :item_name, :item_price, :buyer_name, :kind, CURRENT_TIMESTAMP)'
    );

    try {
        $stmt->execute([
            ':mid'        => $info['mid'],
            ':item_id'    => $info['item_id'],
            ':item_name'  => $info['item_name'],
            ':item_price' => $info['item_price'],
            ':buyer_name' => $info['buyer_name'],
            ':kind'       => KIND_PURCHASE,
        ]);
    } catch (PDOException $e) {
        // UNIQUE制約による重複登録の場合は正常終了扱い
        if ($e->getCode() === '23000') {
            return;
        }

        throw $e;
    }

    // 在庫を減算（在庫がない場合は処理全体を中止）
    $stmt = $pdo->prepare(
        'UPDATE items
         SET stock = stock - 1
         WHERE item_id = :item_id
           AND stock > 0'
    );

    $stmt->execute([
        ':item_id' => $info['item_id'],
    ]);

    if ($stmt->rowCount() !== 1) {
        throw new MailProcessingException(
            '在庫が不足しているか、商品が存在しません。'
        );
    }

    // 売上数を加算
    $stmt = $pdo->prepare(
        'UPDATE solds
         SET sold_count = sold_count + 1
         WHERE item_id = :item_id'
    );

    $stmt->execute([
        ':item_id' => $info['item_id'],
    ]);

    if ($stmt->rowCount() !== 1) {
        throw new MailProcessingException('売上情報を更新できませんでした。');
    }

    // 更新後の在庫数を取得
    $stmt = $pdo->prepare(
        'SELECT stock
         FROM items
         WHERE item_id = :item_id'
    );

    $stmt->execute([
        ':item_id' => $info['item_id'],
    ]);

    $stock = $stmt->fetchColumn();

    if ($stock === false) {
        throw new MailProcessingException('在庫情報を取得できませんでした。');
    }

    // 操作履歴を登録
    $stmt = $pdo->prepare(
        'INSERT INTO histories
            (item_name, item_price, site_name, status, stock, item_id, created_at)
         VALUES
            (:item_name, :item_price, :site_name, :status, :stock, :item_id, CURRENT_TIMESTAMP)'
    );

    $stmt->execute([
        ':item_name'  => $info['item_name'],
        ':item_price' => $info['item_price'],
        ':site_name'  => SITE_MERCARI,
        ':status'     => KIND_PURCHASE,
        ':stock'      => (int) $stock,
        ':item_id'    => $info['item_id'],
    ]);
}

/**
 * 取引完了処理。
 */
function handleComplete(PDO $pdo, array $info): void
{
    // 取引中の注文だけを完了状態に変更
    $stmt = $pdo->prepare(
        'UPDATE mercaris
         SET shorikubun = :complete
         WHERE mid = :mid
           AND shorikubun = :purchase'
    );

    $stmt->execute([
        ':complete' => KIND_COMPLETE,
        ':mid'      => $info['mid'],
        ':purchase' => KIND_PURCHASE,
    ]);

    // 更新件数0は、注文が存在しないか処理済み
    if ($stmt->rowCount() === 0) {
        $check = $pdo->prepare(
            'SELECT shorikubun FROM mercaris WHERE mid = :mid'
        );

        $check->execute([':mid' => $info['mid']]);

        if ($check->fetchColumn() === false) {
            throw new MailProcessingException('完了対象の注文が存在しません。');
        }
    }
}

/**
 * キャンセル処理。
 *
 * 注文状態を確認してから在庫を戻す。
 * すでにキャンセル済みなら何もしない。
 */
function handleCancel(PDO $pdo, array $info): void
{
    // 注文レコードをロック
    $stmt = $pdo->prepare(
        'SELECT item_id, shorikubun
         FROM mercaris
         WHERE mid = :mid
         FOR UPDATE'
    );

    $stmt->execute([
        ':mid' => $info['mid'],
    ]);

    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($order === false) {
        throw new MailProcessingException('キャンセル対象の注文が存在しません。');
    }

    // キャンセル済みなら二重処理しない
    if ((int) $order['shorikubun'] === KIND_CANCEL) {
        return;
    }

    // 購入・取引完了以外はキャンセルできない
    if (!in_array((int) $order['shorikubun'], [
        KIND_PURCHASE,
        KIND_COMPLETE,
    ], true)) {
        throw new MailProcessingException('注文の状態が不正です。');
    }

    $itemId = (string) $order['item_id'];

    // 注文状態を変更
    $stmt = $pdo->prepare(
        'UPDATE mercaris
         SET shorikubun = :cancel
         WHERE mid = :mid'
    );

    $stmt->execute([
        ':cancel' => KIND_CANCEL,
        ':mid'    => $info['mid'],
    ]);

    // 在庫を戻す
    $stmt = $pdo->prepare(
        'UPDATE items
         SET stock = stock + 1
         WHERE item_id = :item_id'
    );

    $stmt->execute([
        ':item_id' => $itemId,
    ]);

    if ($stmt->rowCount() !== 1) {
        throw new MailProcessingException('キャンセル後の在庫復元に失敗しました。');
    }
}

/**
 * メールの種類に応じてDB処理を実行する。
 */
function processMail(PDO $pdo, array $info): void
{
    $pdo->beginTransaction();

    try {
        switch ($info['kind']) {
            case KIND_PURCHASE:
                handlePurchase($pdo, $info);
                break;

            case KIND_COMPLETE:
                handleComplete($pdo, $info);
                break;

            case KIND_CANCEL:
                handleCancel($pdo, $info);
                break;

            default:
                throw new MailProcessingException('未対応の処理種別です。');
        }

        $pdo->commit();

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }
}

// ==================================================
// Main
// ==================================================

try {
    // 標準入力からメールを取得
    $rawMail = file_get_contents('php://stdin');

    if ($rawMail === false || trim($rawMail) === '') {
        throw new MailProcessingException('受信メールが空です。');
    }

    // メール解析
    $structure = parseMail($rawMail);

    // 送信元検証
    $sender = getSenderAddress($structure);

    if (!isAllowedSender($sender)) {
        throw new MailProcessingException(
            '許可されていない送信元です: ' . $sender
        );
    }

    // 本文解析
    $body = extractMailBody($structure);
    $info = parseBody($body);

    // 入力値検証
    validateMailInfo($info);

    // DB接続
    $pdo = db('mercari');

    $pdo->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

    $pdo->setAttribute(
        PDO::ATTR_EMULATE_PREPARES,
        false
    );

    // DB処理
    processMail($pdo, $info);

} catch (Throwable $e) {

    error_log(sprintf(
        '[MercariMailProcessor] %s: %s',
        get_class($e),
        $e->getMessage()
    ));
}

exit(0);
