<?php

/**
 * Japanese translations for sugar-ssh-server.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'middleware.cannot_open_stderr' => 'php://stderr を開けません',
    'logger.cannot_open_target'      => 'ログターゲットを開けません：{target}',
    'logger.invalid_target'          => 'ロガーターゲットはパス、リソース、または null である必要があります',
    'bubbletea.bad_factory'          => 'BubbleTea ファクトリーは run() メソッドを持つオブジェクトを返す必要があります；取得：{got}',
    'middleware.cannot_open_stream'   => '{target} を開けません',
    'middleware.stream_not_resource'  => '{target} はリソースである必要があります',
    'bubbletea.requires_host_sshd'    => 'BubbleTea ミドルウェアは HostSshdTransport の下でのみ動作します — InProcessTransport はスーパーバイザの stdio と sugar-pty マスターの間でバイトを中継するため、Program をインラインでマウントすると中継と衝突します。Server::withTransport(new HostSshdTransport()) を渡して Program をスーパーバイザの stdio にマウントするか、ラッパースクリプト付きの Spawn ミドルウェアに移行してください（BubbleTea クラスのドキュメントを参照）。',
    'transport.bad_stdin'             => 'InProcessTransport の runChild() には有効な stdin リソースが必要です',
    'transport.bad_stdout'            => 'InProcessTransport の runChild() には有効な stdout リソースが必要です',
    'transport.nonblocking_stdout' => 'InProcessTransport の runChild() にはブロッキングの stdout リソースが必要です。非ブロッキングのストリームは pump の出力を黙って切り詰めます',
    'spawn.no_transport'              => 'Spawn ミドルウェアには InProcessTransport が必要です — Server::withTransport(new InProcessTransport()) を設定するか、HostSshd の下で BubbleTea を使用してください',
    'spawn.bad_factory_return'        => 'Spawn ファクトリは cmd キーと任意の env キーを含む配列を返す必要があります。取得値 {got}',
    'spawn.bad_cmd'                   => 'Spawn ファクトリ cmd は空でない argv 文字列のリストでなければなりません',
    'spawn.bad_env'                   => 'Spawn ファクトリの env は文字列値の配列でなければなりません',
    'transport.async_timeout'         => '非同期操作は {timeout} 秒でタイムアウトしました',
    'keepalive.invalid_interval'      => 'keepalive 間隔は 1 秒以上でなければなりません',
    'ratelimit.exceeded'              => 'レート制限を超過しました。しばらくしてから再試行してください。',
    'ratelimit.unavailable_denying'   => 'レート制限器が使用できないため接続を拒否します: {why}',
    'ratelimit.degraded_allowing'     => 'レート制限器が劣化しています。接続を許可します (fail-open): {why}',
    'ratelimit.state_lost'            => 'レート制限器の状態を保存できませんでした (この更新は失われます): {why}',
    'auth.unauthorized'               => '許可されていません。({reason})',
    'passwordauth.permission_denied'  => 'パーミッションが拒否されました。',
    'certificateauth.required'        => '証明書が必要ですが提示されませんでした。',
    'certificateauth.rejected'        => '証明書が拒否されました。',
    'certificateauth.env_missing'     => '環境内にクライアント証明書がありません（検索済み: {vars}）。証明書による認証は何も検証していません。',
    'keyboardinteractive.auth_failed' => '認証に失敗しました。',
    'keyboardinteractive.input_visible' => 'この端末はエコーをオフにしていません: ここに入力した内容はすべて表示されます。',
    'channel.exec_refused'            => 'Exec リクエストを拒否しました: {program}',
    'channel.env_dropped' => 'ピアからの環境変数が許容範囲を超えたため破棄されました。',
    'transport.pty_outside_loop' => 'pty() がアクティブなポンプループの外で呼び出されました',
    'transport.channel_outside_loop' => 'アクティブなポンプループの外でのキープアライブチャネルへの書き込み',
    'server.keepalive_unsupported_transport' => 'Server::withKeepalive() は KeepaliveArming シームを持たないトランスポート（HostSshdTransport が該当）にはビートを用意できません。代わりに sshd の ClientAliveInterval/ServerAliveInterval を設定してください',
    'keyboardinteractive.bad_challenge' => 'チャレンジ {index} は、プロンプト文字列または文字列の "prompt" キーを持つ配列でなくてはなります。取得した型: {got}。',
    'auth.reject_user' => 'ユーザーは許可されていません: {name}',
    'auth.reject_key' => '鍵は許可されていません: {fingerprint}',
    'auth.reject_unpaired' => '鍵が要求されたユーザーと対応付けられていません: {fingerprint} (ユーザー {name})',
    'auth.reject_validation' => '鍵の検証に失敗しました: {fingerprint}',
    'auth.allowlist_unsupported' => '認証の許可リストに未対応の型 ({type}) の項目があります — スキップされ、一致することはありません',
    'authmethods.bad_list' => 'Context 内の AuthMethods リストは文字列値のリストでなければなりません',
    'middleware.async_auth_failed' => '認許失敗: {why}',
];
