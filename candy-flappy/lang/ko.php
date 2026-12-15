<?php

/**
 * Korean translations for candy-flappy. Keys mirror en.php exactly;
 * {placeholder} tokens, key names and separators are contract (LocaleParityTest).
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'ui.score'               => '점수: {score}',
    'ui.best'                => ' 기록: {best}',
    'ui.new_best'            => ' 🏆 신기록: {best}',
    'ui.plain_new_best'      => ' 신기록: {best}',
    'ui.crash_full'          => '💥 {why} — r로 재시작 · q로 종료',
    'ui.crash_short'         => '💥 {why} — r 재시작 · q 종료',
    'ui.crash_floor'         => 'r 재시작 · q 종료',
    'ui.crash_cause_floor'   => '💥 {why} · r 재시작',
    'ui.ready_full'          => 'space/⏎/↑/w 시작 · q 종료',
    'ui.ready_short'         => 'space로 시작 · q 종료',
    'ui.live_full'           => 'space/⏎/↑/w 날갯짓 · r 재시작 · q 종료',
    'ui.live_short'          => 'space로 날갯짓 · q 종료',
    'ui.plain_crash_full'    => 'x {why} - r로 재시작 - q로 종료',
    'ui.plain_crash_short'   => 'x {why} - r 재시작 - q 종료',
    'ui.plain_crash_floor'   => 'r 재시작 - q 종료',
    'ui.plain_crash_cause_floor' => 'x {why} - r 재시작',
    'ui.why_splat'            => '충돌',
    'ui.why_ceiling'          => '천장에 부딪힘',
    'ui.why_ground'           => '바닥에 부딪힘',
    'ui.why_pipe'             => '파이프에 부딪힘',
    'ui.plain_why_splat'      => '충돌',
    'ui.plain_why_ceiling'    => '천장에 부딪힘',
    'ui.plain_why_ground'     => '바닥에 부딪힘',
    'ui.plain_why_pipe'       => '파이프에 부딪힘',
    'ui.plain_ready_full'    => 'space/Enter/up/w 시작 . q 종료',
    'ui.plain_ready_short'   => 'space로 시작 . q 종료',
    'ui.plain_live_full'     => 'space/Enter/up/w 날갯짓 . r 재시작 . q 종료',
    'ui.plain_live_short'    => 'space로 날갯짓 . q 종료',
    'ui.quit_hint' => 'q를 눌러 종료합니다.',
    'ui.quarantine'           => '⚠ 이전 리더보드를 읽을 수 없습니다 — {file}(으)로 보관했습니다',
    'ui.plain_quarantine'     => 'x 이전 리더보드를 읽을 수 없습니다 - {file}(으)로 보관했습니다',
    'notty.line1'            => 'candy-flappy는 출력을 렌더링할 수 있는 터미널이 필요합니다.',
    'notty.line2'            => 'stdout이 대화형 터미널이 아니거나 TERM=dumb이 감지되었습니다.',
    'size.notice'            => 'candy-flappy에는 {need} 터미널이 필요합니다; 이 터미널은 {have}입니다.',
    'size.resume'            => '창 크기를 조정하면 바로 여기서 게임이 이어집니다.',
    'config.no_dir'          => '설정 위치를 찾을 수 없습니다 — $HOME 또는 $XDG_CONFIG_HOME을 설정 파일이 있는 위치로 지정하세요.',
    'config.problem'         => '{path}에서: {detail}',
    'bin.usage'              => "candy-flappy — 터미널용 Flappy Bird 스타일 게임\n\nUsage:\n  candy-flappy            Play\n  candy-flappy --version  Print the version\n  candy-flappy -h, --help Show this help\n\n스페이스/Enter/위/w = 날갯짓 · r = 재시작 · q/Esc = 종료 — 62x21 터미널 필요",
    'bin.unknown_argument'   => 'candy-flappy: 알 수 없는 인자: {arg}',
    'bin.missing_extensions' => 'candy-flappy: 필요한 PHP 확장 기능이 없습니다: {list}',
    'bin.no_tty'             => "candy-flappy: 이 게임은 stdout에서 대화형 터미널이 필요합니다.\n터미널 창에서 실행하거나 FORCE_COLOR=1을 설정해 의도적으로 파이프에 그리십시오.",
    'bin.keys_ignored'       => 'candy-flappy: 키 파일 무시됨: {problem}',
    'bin.new_best'           => 'candy-flappy: 새 최고 점수 — {score}',
];
