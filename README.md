# NexaPress 収益・決済管理

NexaPress の一般会員向けに月額プラン、単品、従量課金、回数券、期間パスを提供できます。日本円の決済サービスは、管理画面で接続したものが購入画面に表示されます。

| 販売方式 | Stripe | PayPay | PayPal |
| --- | --- | --- | --- |
| 単品・従量課金の請求・回数券・期間パス | 対応 | 対応 | 対応 |
| 月額会員の自動更新 | 対応 | — | 対応 |

## インストール

1. NexaPress 2.4.3 以降、64ビット版 PHP 8.0 以降と cURL、PDO MySQL を用意します。
2. 管理画面の「拡張機能」から NexaPress 会員機能 1.1.0 以降を追加・有効化します。購入者限定の掲示板を作る場合は、配布ページのコミュニティ連携用ZIPでコミュニティ 1.1.0 以降も追加・有効化します。 [会員機能の配布ページ](https://github.com/aki-sho/nexapress-members/releases/tag/v1.1.0)
3. 「拡張機能を追加」で「NexaPress 収益・決済管理」をインストールし、有効化します。配布ページのZIPは「ZIPファイルから追加」からもインストールできます。管理メニューの「収益・決済管理」を開き、「設定」で公開サイトのURLとポイントの条件を保存します。 [収益・決済管理の配布ページ](https://github.com/aki-sho/nexapress-payments/releases/latest)
4. NexaPress のメニューに商品一覧の `/payments/plans` を登録できます。購入・契約の `/payments/account` は会員マイページから開けます。サブディレクトリに設置した場合はそれぞれの前に設置先のパスを付けます。

「拡張機能を追加」のカードでは公開カタログに登録したサムネイルを表示します。同じ画像をZIP内の `assets/thumbnail.webp` にも収録しています。

## Stripe への接続

管理画面の「収益・決済管理 → 設定」にある「Stripe の接続」から、StripeダッシュボードとWebhook設定を開けます。同じ画面でWebhook URLをコピーし、接続に必要な項目の設定状況を確認できます。

サーバーの PHP プロセスへ次の環境変数を渡します。値はサイト運用者が Stripe のダッシュボードから取得します。

| 変数 | 設定 |
| --- | --- |
| `NEXAPRESS_PAYMENTS_MODE` | テスト時は `test`、本番では `live` |
| `NEXAPRESS_PAYMENTS_STRIPE_KEY` | 選択したモードの Stripe API シークレットキー |
| `NEXAPRESS_PAYMENTS_WEBHOOK_SECRET` | 同じモードの Webhook エンドポイントの署名シークレット |

Stripe でサイトのURLに `/payments/webhook` を付けたURLを登録し、API バージョンに `2025-01-27.acacia` を指定します。次のイベントを購読します。

- `checkout.session.completed`、`checkout.session.expired`、`checkout.session.async_payment_succeeded`、`checkout.session.async_payment_failed`
- `payment_intent.payment_failed`
- `invoice.paid`、`invoice.payment_failed`
- `customer.subscription.updated`、`customer.subscription.deleted`
- `refund.created`、`refund.updated`、`refund.failed`
- `payout.created`、`payout.updated`、`payout.paid`、`payout.failed`、`payout.canceled`

Stripe カスタマーポータルで、支払い方法の変更と期間末の契約解除を有効にします。月額プランの価格改定は新規申込に適用されます。今の契約を維持する場合は既存の Stripe 価格が使われます。

## PayPal への接続

1. 「収益・決済管理 → 設定」で「決済後に戻るサイトのURL」に公開サイトのHTTPS URLを保存します。
2. 「PayPal の接続」から「PayPalのSandboxを開く」を押します。PayPalの「REST API apps」一覧で「Default Application」など決済に使うアプリ名をクリックし、Client IDとSecretをコピーします。 [PayPalのAPI認証情報](https://developer.paypal.com/api/rest)
3. CMSの「PayPalのClient ID」「PayPalのSecret」に値を貼り付け、「PayPalに接続して保存」を押します。CMSがPayPalに接続し、決済通知の送信先と必要なイベントを登録します。
4. 「サンドボックスで購入を確認する」に沿って商品を購入します。PayPal側の購入者には「Testing Tools → Sandbox Accounts」のPersonalテストアカウントを使用します。 [PayPalのテストアカウント](https://developer.paypal.com/sandbox-testing/accounts)

CMSで保存する接続情報は決済モードごとに暗号化します。復元時はデータベースと暗号化に使う `storage/nexapress-paypal-key.php` を併せて復元してください。環境変数で接続する場合は、同一アプリのClient ID・Secret・Webhook IDを設定します。3つの環境変数がそろっている場合は、その設定が有効です。

## PayPay への接続

「収益・決済管理 → 設定 → PayPay の接続」で開発者ダッシュボードと決済通知先URLを確認し、同じ環境のAPIキー・APIシークレット・加盟店IDをPHP環境変数に設定します。テストでは開発者ダッシュボードのテストユーザーを使います。 [PayPay Web決済](https://developer.paypay.ne.jp/products/docs/webpayment)

| 項目 | テスト（モード `test`） | 本番（モード `live`） |
| --- | --- | --- |
| PayPay APIキー | `NEXAPRESS_PAYMENTS_TEST_PAYPAY_API_KEY` | `NEXAPRESS_PAYMENTS_LIVE_PAYPAY_API_KEY` |
| PayPay APIシークレット | `NEXAPRESS_PAYMENTS_TEST_PAYPAY_API_SECRET` | `NEXAPRESS_PAYMENTS_LIVE_PAYPAY_API_SECRET` |
| PayPay 加盟店ID | `NEXAPRESS_PAYMENTS_TEST_PAYPAY_MERCHANT_ID` | `NEXAPRESS_PAYMENTS_LIVE_PAYPAY_MERCHANT_ID` |
| PayPal Client ID | `NEXAPRESS_PAYMENTS_TEST_PAYPAL_CLIENT_ID` | `NEXAPRESS_PAYMENTS_LIVE_PAYPAL_CLIENT_ID` |
| PayPal Secret | `NEXAPRESS_PAYMENTS_TEST_PAYPAL_CLIENT_SECRET` | `NEXAPRESS_PAYMENTS_LIVE_PAYPAL_CLIENT_SECRET` |
| PayPal Webhook ID | `NEXAPRESS_PAYMENTS_TEST_PAYPAL_WEBHOOK_ID` | `NEXAPRESS_PAYMENTS_LIVE_PAYPAL_WEBHOOK_ID` |

テストと本番では注文、顧客、閲覧権、クーポンの使用回数、ポイント残高がそれぞれ記録されます。商品一覧、購入条件、クーポンの定義と設定はサイト内で共通です。本番に切り替えるときは本番用の2種類のキーとHTTPSのURLを設定します。

## 管理と会員の操作

| 販売方式 | 管理者と会員の操作 |
| --- | --- |
| 月額会員 | Stripe または PayPal が毎月更新します。各回の決済確定で閲覧権が有効になります。会員は「購入・契約」から使った決済サービスの契約管理画面を開けます。 |
| 単品 | 1回の支払いで購入します。対象の投稿・固定ページ・掲示板を継続して閲覧できます。 |
| 従量課金 | 管理者が利用日・単価に対する数量を記録し、月末を過ぎてから締めます。会員が確定した明細を「購入・契約」で支払います。 |
| 回数券 | 回数・有効日数を指定します。管理者が受付番号で消化し、会員は残回数と期限を確認できます。 |
| 期間パス | 決済確定から指定日数の閲覧権が有効になります。 |

「購入者限定」で商品に投稿、固定ページ、掲示板カテゴリを割り当てられます。同じ対象に複数の商品を指定した場合、いずれかの有効な閲覧権で利用できます。最後の購入条件を解除した後の公開範囲は、会員・コミュニティ管理で選べます。

定額・割合クーポンに有効期限、対象商品、初回購入限定、会員ごと・全体の上限を設定できます。決済額に応じた購入特典と管理者によるキャンペーン特典は、支払いで1ポイントを1円として使えます。設定によってクーポンと併用できます。月額契約でのクーポンとポイント利用は初回に適用します。日本円で0円になった買い切り商品はサイト内で確定します。有償の決済は50円以上です。

管理者は「決済・返金」で決済方法と支払い履歴を確認し、全額・一部返金を依頼できます。PayPay の返金結果と、PayPal の通知待ちの状態は、各注文の「決済・返金を同期」で確認できます。全額返金が確定すると該当注文の閲覧権を終了し、使用ポイントを元の有効期限で戻します。返金分の購入特典は残高から調整します。

「売上・入金」では月ごとの決済額、返金額、決済手数料、Stripe 入金予定・状態、販売方式ごとの合計を確認でき、支払い明細をCSVで出力できます。決済手数料が取得待ちの場合や既存の入金を取り込む場合は「Stripe と同期」を使います。

従量課金を外部のPHPサービスから記録する場合は、そのサービスで会員と商品を認証・確定してから `NexaPressPayments\Billing::record($memberId, $productId, $reference, $quantity, $timestamp)` を呼び出します。受付番号は同じ会員・商品内で重複計上を防ぐために使います。

[Stripe Checkout](https://docs.stripe.com/api/checkout/sessions/create) · [Stripe Webhook](https://docs.stripe.com/webhooks) · [Stripe カスタマーポータル](https://docs.stripe.com/customer-management)
