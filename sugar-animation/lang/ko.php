<?php

/**
 * Korean translations for sugar-animation.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'decoder.no_file'            => 'sugar-animation: 파일을 찾을 수 없음: {path}',
    'decoder.no_gd'              => 'sugar-animation: GIF를 디코딩하려면 GD 이미지 확장(ext-gd)을 설치하십시오 - .ansi 아트 재생에는 필요하지 않습니다',
    'decoder.not_gif'            => 'sugar-animation: GIF 파일 아님',
    'decoder.unreadable'         => 'sugar-animation: 파일을 읽을 수 없습니다: {path}',
    'decoder.input_too_large'    => 'sugar-animation: 파일이 너무 큽니다 (최대 {max})',
    'decoder.not_a_file' => 'sugar-animation: 파일이 아님: {path}',
    'decoder.too_many_frames' => 'sugar-animation: 프레임이 너무 많음 (최대 {max})',
    'decoder.total_cells_too_large' => 'sugar-animation: 총 셀 예산 초과 (최대 {max} 셀)',
    'decoder.grid_too_large'     => 'sugar-animation: 셀 그리드가 너무 큽니다 (최대 {max} 셀)',
    'decoder.grid_too_small'     => 'sugar-animation: 셀 그리드 차원은 양수여야 함',
    'decoder.truncated'          => 'sugar-animation: 잘린 GIF',
    'decoder.screen_too_large'   => 'sugar-animation: GIF 화면 크기가 최대값({max} 픽셀) 초과',
    'decoder.screen_too_small'   => 'sugar-animation: GIF 화면 치수는 양수여야 합니다',
    'artlibrary.not_a_directory' => 'sugar-animation: 디렉터리가 아닙니다: {dir}',
    'artlibrary.cannot_list'     => 'sugar-animation: 디렉터리를 나열할 수 없습니다: {dir}',
    'ansiart.cannot_read'        => 'sugar-animation: 아트 파일을 읽을 수 없습니다: {path}',
    'ansiart.read_failed'        => 'sugar-animation: 아트 파일 읽기 실패: {path}',
    'player.status' => '프레임 {current}/{total}  ·  {preset}  ·  {state}',
    'player.hint' => '스페이스 일시정지   {arrows} 한 칸   d 프리셋   q 종료',
    'player.no_frames' => '(프레임 없음)',
    'player.quit_hint' => 'q 종료',
    'player.playing' => '재생 중',
    'player.paused' => '일시정지됨',
    'player.preset.solid' => '단색',
    'player.preset.density' => '밀도',
    'ansiart.too_large' => 'sugar-animation: .ansi 입력이 너무 큽니다 (최대 {max})',
    'ansiart.height_mismatch' => 'sugar-animation: 다시 그리기 프레임이 {declared}행을 선언했지만 {painted}행을 그림',

    'ansiart.empty' => 'sugar-animation: 빈 바이트 문자열, 파싱할 내용이 없습니다',
    'ansiart.split_failed' => 'sugar-animation: 프레임 분할 실패 (PCRE 오류)',
    'ansiart.no_renderable' => 'sugar-animation: 바이트 문자열에서 렌더링 가능한 셀을 찾지 못했습니다',
    'ansiart.too_many_cells' => 'sugar-animation: 셀이 너무 많습니다 (최대 {max}셀)',
    'ansiart.frame_out_of_range' => 'sugar-animation: 프레임 {frame}이 범위 0..{max}를 벗어났습니다',
    'artloop.frame_count' => 'sugar-animation: ArtLoop frameCount는 1 이상이어야 합니다, 입력값: {value}',
    'artloop.cycle_overflow' => 'sugar-animation: ArtLoop 주기가 유한하지 않은 길이로 오버플로됩니다 (frameCount × frameSeconds + pauseSeconds = {cycle})',
    'artloop.cycle_stalled' => 'sugar-animation: ArtLoop 주기는 진행되지 않습니다 (frameSeconds와 pauseSeconds가 모두 0)',
    'artloop.elapsed_finite' => 'sugar-animation: ArtLoop elapsedSeconds는 유한해야 합니다, 입력값: {value}',
    'artloop.elapsed_negative' => 'sugar-animation: ArtLoop elapsedSeconds는 0 이상이어야 합니다, 입력값: {value}',
    'artloop.duration_finite' => 'sugar-animation: ArtLoop {name}은(는) 유한해야 합니다, 입력값: {value}',
    'artloop.duration_negative' => 'sugar-animation: ArtLoop {name}은(는) 0 이상이어야 합니다, 입력값: {value}',
    'artlibrary.unknown_depth' => 'sugar-animation: ArtLibrary 알 수 없는 깊이 태그 \'{tag}\' (기대값 tc|256|16)',
    'artlibrary.rng_range' => 'sugar-animation: ArtLibrary rng는 0..{max} 범위의 int를 반환해야 합니다',
    'player.poll_interval' => 'sugar-animation: Player::{method}()은(는) 양의 유한한 폴링 간격(초) 또는 null이 필요합니다, 입력값: {value}.',
    'player.poll_delay' => 'sugar-animation: Player::withWatch()는 양의 유한한 폴링 간격(초) 또는 null이 필요합니다; 지연 클로저가 반환한 값: {value}.',
    'player.start_index' => 'sugar-animation: Player 시작 인덱스 {index}이(가) {count}프레임 범위를 벗어났습니다',
    'player.fixed_fps' => 'sugar-animation: Player::withFixedFps()는 양의 유한한 fps가 필요합니다, 입력값: {value}',
    'player.max_seconds' => 'sugar-animation: Player::withMaxSeconds()는 양의 유한한 초 수가 필요합니다, 입력값: {value}',
    'player.loops' => 'sugar-animation: Player::withLoops()는 null 또는 1 이상의 재생 수가 필요합니다, 입력값: {value}',
    'gifencoder.loops_negative' => 'sugar-animation: GifEncoder::withLoops()는 음이 아닌 루프 수(0 = 무한)가 필요합니다, 입력값: {value}.',
    'gifencoder.loops_max' => 'sugar-animation: GifEncoder::withLoops()는 {max} 이하의 루프 수가 필요합니다 (NETSCAPE 필드는 16비트; 0 = 무한), 입력값: {value}.',
    'gifencoder.no_frames' => 'sugar-animation: GifEncoder::encode()는 최소 한 개의 프레임이 필요합니다.',
    'gifencoder.frame_mismatch' => 'sugar-animation: GifEncoder::encode() 프레임 {index}은(는) {width}x{height}이지만, 모든 프레임은 첫 프레임({first}x{second})과 일치해야 합니다.',
];
