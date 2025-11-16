<?php
/////////////////////////////////////////////
// メール受信時に起動する PHP ファイル
// - メール内容を解析し DB に登録
/////////////////////////////////////////////

require_once("DB.php");             // DB 接続情報の読み込み
require_once 'Mail/mimeDecode.php'; // PEAR Mail/mimeDecode 読み込み
require_once 'Mail/mime.php';       // PEAR Mail/mime 読み込み

// 変数定義
$MailBody = "";

/**
 * メールデータを解析する
 * @param $mailTxt メールデータ
 * @return 解析結果オブジェクト
 */

// 標準入力からメールデータを取得
$mailTxt = file_get_contents("php://stdin");

// Mail_mimeDecode 用パラメータ
$params = [];
$params['include_bodies'] = true;  // メール本文を返却
$params['decode_bodies']  = true;  // 本文をデコード
$params['decode_headers'] = true;  // ヘッダーをデコード
$params['crlf'] = "\r\n";          // 改行コード
$params['input'] = $mailTxt;       // メール本文

// メール解析
$structure = Mail_mimeDecode::decode($params);

/////////////////////////////////////////////////////////
// メールアドレス・件名取得
/////////////////////////////////////////////////////////
$myMail = mb_convert_encoding(
    mb_decode_mimeheader($structure->headers['from']),
    'UTF-8',
    'ISO-2022-JP'
);

$diary_subject = mb_convert_encoding(
    $structure->headers['subject'] ?? '--',
    'UTF-8',
    'ISO-2022-JP'
);

/////////////////////////////////////////////////////////
// メール本文取得
/////////////////////////////////////////////////////////
switch (strtolower($structure->ctype_primary)) {
    case "text": // シングルパート (テキストのみ)
        // Gmail 判定
        if (strpos($myMail, "@gmail.com") === false) {
            $diary_body = mb_convert_encoding($structure->body, 'UTF-8', 'ISO-2022-JP');
        } else {
            $diary_body = $structure->body;
        }
        break;

    case "multipart": // マルチパート (画像付きなど)
        foreach ($structure->parts as $part) {
            if (strtolower($part->ctype_primary) === "text") {
                if (strpos($myMail, "@gmail.com") === false) {
                    $diary_body = mb_convert_encoding($part->body, 'UTF-8', 'ISO-2022-JP');
                } else {
                    $diary_body = $part->body;
                }
            }
            break; // 最初のテキストパートのみ使用
        }
        break;

    default:
        $diary_body = "nofile"; // 本文なし
        break;
}

/////////////////////////////////////////////////////////
// メール本文を解析して必要情報を抽出
/////////////////////////////////////////////////////////
$array = explode("\n", $diary_body);
for ($i = 0; $i < count($array); $i++) {
    // 余分な空白削除
    $MailBody = trim($array[$i]);

    // サイト名判定
    if (strpos($array[$i], "メルカリ") !== false) {
        $site_name = "メルカリ";
    }

    // 商品ID抽出
    if (strpos($array[$i], "商品ID") !== false) {
        $mid = str_replace('商品ID : ', '', $MailBody);
    }

    // 商品名抽出
    if (strpos($array[$i], "商品名") !== false) {
        $item_name = str_replace('商品名 : ', '', $MailBody);
        $item_id = str_replace('】', '', mb_substr($item_name, -7));
    }

    // 商品価格抽出
    if (strpos($array[$i], "商品価格") !== false) {
        $item_price = str_replace(['商品価格 : ', '円'], '', $MailBody);
    }

    /////////////////////////////////////////////////////////
    // 購入メール解析
    /////////////////////////////////////////////////////////
    if (strpos($array[$i], "下記の商品を") !== false &&
        strpos($array[$i], "さんが購入しました。") !== false
    ) {
        $buyer_name = str_replace(['下記の商品を', 'さんが購入しました。'], '', $MailBody);
        $status = 0; // 購入
        $kind = 1;   // 未到着
    }

    /////////////////////////////////////////////////////////
    // 取引完了メール解析
    /////////////////////////////////////////////////////////
    if (strpos($array[$i], "下記の商品の取引が完了") !== false) {
        $kind = 2; // 到着済み
    }

    /////////////////////////////////////////////////////////
    // 取引キャンセルメール解析
    /////////////////////////////////////////////////////////
    if (strpos($array[$i], "キャンセル申請成立") !== false) {
        $kind = 3; // 返品
    }
}

/////////////////////////////////////////////////////////
// DB処理
/////////////////////////////////////////////////////////
try {
    $pdo = db("mercari");

    // 返品メール処理
    if ($kind == 3 && $site_name == "メルカリ") {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("UPDATE mercaris SET shorikubun = 3 WHERE mid = :mid");
        $stmt->bindParam(':mid', $mid);
        $stmt->execute();

        // 在庫調整
        $stmt = $pdo->prepare("UPDATE items SET stock = stock+1 WHERE item_id = :item_id");
        $stmt->bindParam(':item_id', $item_id);
        $stmt->execute();
    }

    // 取引完了メール処理
    if ($kind == 2 && $site_name == "メルカリ") {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("UPDATE mercaris SET shorikubun = 2 WHERE mid = :mid");
        $stmt->bindParam(':mid', $mid);
        $stmt->execute();
    }

    // 購入メール処理
    if ($kind == 1 && $site_name == "メルカリ") {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("
            INSERT INTO mercaris (mid, item_name, item_price, buyer_name, shorikubun, created_at)
            VALUES (:mid, :item_name, :item_price, :buyer_name, :shorikubun, CURRENT_TIMESTAMP)
        ");
        $stmt->bindParam(':mid', $mid);
        $stmt->bindParam(':item_name', $item_name);
        $stmt->bindParam(':item_price', $item_price);
        $stmt->bindParam(':buyer_name', $buyer_name);
        $stmt->bindParam(':shorikubun', $kind);
        $stmt->execute();

        // 在庫調整
        $stmt = $pdo->prepare("UPDATE items SET stock = stock-1 WHERE item_id = :item_id");
        $stmt->bindParam(':item_id', $item_id);
        $stmt->execute();

        // 売上更新
        $stmt = $pdo->prepare("UPDATE solds SET sold_count = sold_count+1 WHERE item_id = :item_id");
        $stmt->bindParam(':item_id', $item_id);
        $stmt->execute();

        // 履歴テーブル用に在庫取得
        $stmt = $pdo->prepare("SELECT * FROM items WHERE item_id = :item_id");
        $stmt->bindParam(':item_id', $item_id);
        $stmt->execute();
        $data = $stmt->fetch();
        $stock = $data['stock'] ?? 0;

        // 履歴テーブルにインサート
        $stmt = $pdo->prepare("
            INSERT INTO histories (item_name, item_price, site_name, status, stock, item_id, created_at)
            VALUES (:item_name, :item_price, :site_name, :status, :stock, :item_id, CURRENT_TIMESTAMP)
        ");
        $stmt->bindParam(':item_name', $item_name);
        $stmt->bindParam(':item_price', $item_price);
        $stmt->bindParam(':site_name', $site_name);
        $stmt->bindParam(':status', $status);
        $stmt->bindParam(':stock', $stock);
        $stmt->bindParam(':item_id', $item_id);
        $stmt->execute();

        $pdo->commit();
    }

} catch (PDOException $e) {
    $pdo->rollBack();
    echo "ロールバック";
    die(mb_convert_encoding($e->getMessage(), 'UTF-8','SJIS-win'));
}

// DB 切断
$pdo = null;
?>
