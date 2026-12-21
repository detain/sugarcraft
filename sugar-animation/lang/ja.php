<?php

/**
 * Japanese translations for sugar-animation.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'decoder.no_file'            => 'sugar-animation：ファイルが見つかりません：{path}',
    'decoder.no_gd'              => 'sugar-animation：GIF をデコードするには GD 画像拡張機能（ext-gd）をインストールしてください - .ansi アートの再生には不要です',
    'decoder.not_gif'            => 'sugar-animation：GIF ファイルではありません',
    'decoder.unreadable'         => 'sugar-animation：ファイルを読み込めません：{path}',
    'decoder.input_too_large'    => 'sugar-animation：ファイルが大きすぎます（最大 {max}）',
    'decoder.not_a_file' => 'sugar-animation：ファイルではありません：{path}',
    'decoder.too_many_frames' => 'sugar-animation：フレーム数が多すぎます（最大 {max}）',
    'decoder.total_cells_too_large' => 'sugar-animation：セル総数が上限を超過（最大 {max} セル）',
    'decoder.grid_too_large'     => 'sugar-animation：セルグリッドが大きすぎます（最大 {max} セル）',
    'decoder.grid_too_small'     => 'sugar-animation：セルグリッドの次元は正の値である必要があります',
    'decoder.truncated'          => 'sugar-animation：GIF が切り詰められています',
    'decoder.screen_too_large'   => 'sugar-animation：GIF の画面サイズが上限（{max} ピクセル）を超過',
    'decoder.screen_too_small'   => 'sugar-animation: GIF画面の寸法は正の値である必要があります',
    'artlibrary.not_a_directory' => 'sugar-animation：ディレクトリではありません：{dir}',
    'artlibrary.cannot_list'     => 'sugar-animation：ディレクトリを一覧できません：{dir}',
    'ansiart.cannot_read'        => 'sugar-animation：アートファイルを読み込めません：{path}',
    'ansiart.read_failed'        => 'sugar-animation：アートファイルの読み込みに失敗しました：{path}',
    'player.status' => 'フレーム {current}/{total}  ·  {preset}  ·  {state}',
    'player.hint' => 'スペース 一時停止   {arrows} 1コマ   d プリセット   q 終了',
    'player.no_frames' => '(フレームなし)',
    'player.quit_hint' => 'q 終了',
    'player.playing' => '再生中',
    'player.paused' => '一時停止中',
    'player.preset.solid' => 'ベタ',
    'player.preset.density' => '密度',
    'ansiart.too_large' => 'sugar-animation: .ansi 入力が大きすぎます (最大 {max})',
    'ansiart.height_mismatch' => 'sugar-animation: 再描画フレームは {declared} 行を宣言していますが {painted} 行を描画します',

    'ansiart.empty' => 'sugar-animation: 空のバイト列、解析対象がありません',
    'ansiart.split_failed' => 'sugar-animation: フレーム分割に失敗しました（PCRE エラー）',
    'ansiart.no_renderable' => 'sugar-animation: バイト列内を描画可能なセルが見つかりません',
    'ansiart.too_many_cells' => 'sugar-animation: セルが多すぎます（最大 {max} セル）',
    'ansiart.frame_out_of_range' => 'sugar-animation: フレーム {frame} は範囲 0..{max} を超えています',
    'artloop.frame_count' => 'sugar-animation: ArtLoop の frameCount は 1 以上である必要があります。取得値: {value}',
    'artloop.cycle_overflow' => 'sugar-animation: ArtLoop のサイクルが非有限の長さにオーバーフローします（frameCount × frameSeconds + pauseSeconds = {cycle}）',
    'artloop.cycle_stalled' => 'sugar-animation: ArtLoop のサイクルは進行しません（frameSeconds と pauseSeconds がともにゼロ）',
    'artloop.elapsed_finite' => 'sugar-animation: ArtLoop の elapsedSeconds は有限である必要があります。取得値: {value}',
    'artloop.elapsed_negative' => 'sugar-animation: ArtLoop の elapsedSeconds は 0 以上である必要があります。取得値: {value}',
    'artloop.duration_finite' => 'sugar-animation: ArtLoop の {name} は有限である必要があります。取得値: {value}',
    'artloop.duration_negative' => 'sugar-animation: ArtLoop の {name} は 0 以上である必要があります。取得値: {value}',
    'artlibrary.unknown_depth' => 'sugar-animation: ArtLibrary の不明な深度タグ \'{tag}\'（期待値 tc|256|16）',
    'artlibrary.rng_range' => 'sugar-animation: ArtLibrary の rng は 0..{max} の int を返す必要があります',
    'player.poll_interval' => 'sugar-animation: Player::{method}() は正の有限なポーリング間隔（秒）または null を必要とします。取得値: {value}。',
    'player.poll_delay' => 'sugar-animation: Player::withWatch() は正の有限なポーリング間隔（秒）または null を必要とします。遅延クロージャの戻り値: {value}。',
    'player.start_index' => 'sugar-animation: Player の開始インデックス {index} は {count} フレームの範囲外です',
    'player.fixed_fps' => 'sugar-animation: Player::withFixedFps() は正の有限な fps を必要とします。取得値: {value}',
    'player.max_seconds' => 'sugar-animation: Player::withMaxSeconds() は正の有限な秒数を必要とします。取得値: {value}',
    'player.loops' => 'sugar-animation: Player::withLoops() は null または 1 以上の再生回数を必要とします。取得値: {value}',
    'gifencoder.loops_negative' => 'sugar-animation: GifEncoder::withLoops() は非負のループ回数（0 = 無限）を必要とします。取得値: {value}。',
    'gifencoder.loops_max' => 'sugar-animation: GifEncoder::withLoops() は {max} 以下のループ回数を必要とします（NETSCAPE フィールドは 16 ビット; 0 = 無限）。取得値: {value}。',
    'gifencoder.no_frames' => 'sugar-animation: GifEncoder::encode() は少なくとも 1 フレーム必要です。',
    'gifencoder.frame_mismatch' => 'sugar-animation: GifEncoder::encode() フレーム {index} は {width}x{height} ですが、すべてのフレームは最初のフレーム（{first}x{second}）と一致する必要があります。',
];
