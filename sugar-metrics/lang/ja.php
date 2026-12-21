<?php

/**
 * Japanese translations for sugar-metrics.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'jsonstream.cannot_open_target'   => 'メトリクスのターゲットを開けません：{target}',
    'jsonstream.cannot_open_stderr'   => 'php://stderr を開けません',
    'jsonstream.invalid_target'       => 'ターゲットはパス、リソース、または null である必要があります',
    'jsonstream.write_failed'         => 'JsonStream の書き込みに失敗しました: {name}',
    'statsd.socket_not_resource'      => 'existingSocket はリソースである必要があります',
    'statsd.negative_packet'      => 'maxPacketBytes は負数にできません',
    'exposition.write_failed'      => 'エクスポジション応答の書き込みに失敗しました',
    'exposition.socket_not_resource'  => 'クライアントストリームはリソースでなければなりません',
    'exposition.negative_timeout'      => 'timeoutSeconds は負数にできません',
    'exposition.write_timeout'         => 'エクスポジション応答の書き込みがタイムアウトしました: {written} / {total} バイト送信後に {timeout} 秒の期限を超過',
    'statsd.connect_failed'           => 'StatsD の {endpoint} への接続に失敗：{errstr} ({errno})',
    'prom.cannot_open'                => 'prometheus textfile：開けません {path}',
    'prom.rename_failed'              => 'prometheus textfile：リネーム失敗：{tmp} -> {dest}',
    'multibackend.aggregate'          => 'MultiBackend: 子バックエンド {count} 個が失敗しました。エラー: {errors}',
    'descriptor.help_empty'           => 'ディスクリプタの help は空にできません',
    'descriptor.help_invalid'         => 'ディスクリプタの help に制御文字を含めることはできません',
    'descriptor.label_duplicate'       => 'ディスクリプタのラベルキーに重複を含めることはできません：{key}',
    'descriptor.label_empty'          => 'ディスクリプタのラベルキーは空でない文字列でなければなりません',
    'descriptor.label_invalid'        => 'ディスクリプタのラベルキーは有効な Prometheus ラベル名ではありません：{key}',
    'descriptor.name_empty'           => 'ディスクリプタ名は空にできません',
    'descriptor.name_invalid'         => 'ディスクリプタ名は有効な Prometheus メトリクス名ではありません：{name}',
    'descriptor.type_invalid'         => 'ディスクリプターの型は counter、gauge、histogram、summary、upDownCounter、asyncCounter、asyncGauge のいずれかでなければなりません: {type}',
    'jsonstream.encode_failed'        => 'JsonStream はメトリクスのレコードをエンコードできませんでした：{name}',
    'jsonstream.flush_failed'         => 'JsonStream のフラッシュに失敗しました',
    'memory.max_samples'              => 'maxSamplesPerKey は 1 以上である必要があります。指定値: {value}',
    'memory.max_series'               => 'maxSeries は 0 以上である必要があります。指定値: {value}',
    'multibackend.no_children'        => 'MultiBackend には少なくとも 1 つの子バックエンドが必要です',
    'prom.buckets_fold_collision'     => 'ヒストグラム境界は異なる le ラベルに折りたたまれる必要があります。インデックス {index} で衝突',
    'prom.buckets_invalid'            => 'ヒストグラム境界は有限かつ厳密に増加している必要があります。最初の違反はインデックス {index}',
    'prom.duplicate_series'           => 'prometheus textfile: シリーズ {name} がラベル {labels} で重複しています',
    'prom.max_series'                 => 'maxSeriesPerFamily は 1 以上である必要があります。指定値: {limit}',
    'prom.name_collision'             => 'prometheus textfile: "{first}" と "{second}" は同じメトリクス名 "{folded}" にサニタイズされます',
    'prom.name_empty'                  => 'prometheus textfile: メトリクス名 "{name}" はサニタイズ後に空になります。解析不能なエクスポジションの公開は拒否されます',
    'prom.label_key_empty'              => 'prometheus textfile: ラベルキー "{key}" はメトリクス "{name}" においてサニタイズ後に空になります。解析不能なエクスポジションの公開は拒否されます',
    'prom.kind_switch'                 => 'prometheus textfile: 「{name}」はすでに{first}として出力されています。{second}としての出力は拒否されます。1つのメトリック名は2種類のタイプを持てません',
    'prom.bad_line'                    => 'prometheus textfile: 不正なエクスポジション行 "{line}" の公開は拒否されました',
    'prom.reserved_label'             => 'ヒストグラムメトリクス "{name}" は呼び出し元が提供する "le" ラベルを受け付けられません',
    'prom.summary_reserved_label'     => 'サマリーメトリクス "{name}" は呼び出し元が提供する "quantile" ラベルを受け付けられません',
    'prom.two_kinds'                  => 'prometheus textfile: 「{name}」は{first}と{kind}の両方として出力されています。1つのメトリック名は2種類のタイプを持てません',
    'prom.write_incomplete'           => 'prometheus textfile: {path} への書き込みが不完全です: {reason}',
    'prom.chmod_failed'               => 'Prometheus テキストファイル: {path} にファイルモードを設定できませんでした',
    'prom.file_mode'                  => 'Prometheus メトリクス: fileMode は 0〜0777 のオクタル権限マスクである必要があります。指定値 {mode}',
    'registry.cardinality_limit'      => 'cardinalityLimit は 1 以上である必要があります。指定値: {limit}',
    'registry.negative_monotonic'     => '単調な {kind} "{name}" で負の値 {value} は拒否されました',
    'registry.register_conflict'      => 'メトリクス "{name}" は既に {existing} として登録されています。{incoming} として再登録できません',
    'statsd.write_failed'             => 'StatsD の {endpoint} への書き込みに失敗しました',
];
