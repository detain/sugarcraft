<?php

/**
 * Korean translations for candy-codeshot.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.unknown_flag'          => "candy-codeshot: 인식할 수 없는 플래그 '{flag}'",
'cli.unexpected_argument'  => "candy-codeshot: 예상치 못한 인자 '{arg}' - 입력 파일은 최대 하나만 허용",
    'cli.unknown_theme'         => "candy-codeshot: 알 수 없는 테마 '{name}'. 알려진 테마: dark, light, dracula, tokyo-night, nord 또는 JSON 테마 파일 경로",
    'cli.theme_file_unreadable' => "candy-codeshot: 테마 파일 '{path}'을(를) 유효한 JSON 테마로 읽을 수 없습니다",
    'cli.theme_not_regular_file'  => "candy-codeshot: 테마 경로 '{path}'는 일반 파일이 아닙니다",
    'cli.theme_too_large'         => "candy-codeshot: 테마 파일 '{path}'이(가) {limit}바이트 한도를 초과하여 로드하지 않습니다",
    'cli.theme_no_recognized_keys' => "candy-codeshot: 테마 파일 '{path}'에 두 테마 형식이 인식하는 키가 없습니다 — 기본값으로 렌더링합니다",
    'cli.unknown_window_style'  => "candy-codeshot: 알 수 없는 창 스타일 '{style}'. 알려진 스타일: macos, windows-terminal, iterm, hyper, none",
    'cli.unknown_format'        => "candy-codeshot: 알 수 없는 형식 '{format}'. 알려진 형식: svg, png",
    'cli.gd_required'           => 'candy-codeshot: PNG 출력에는 ext-gd가 필요합니다',
    'cli.gd_image_failed'       => 'candy-codeshot: 이미지를 만들 수 없습니다',
    'cli.gd_write_failed'       => 'candy-codeshot: PNG를 쓸 수 없습니다',
    'cli.font_not_found'        => "candy-codeshot: 글꼴 파일을 찾을 수 없습니다: '{path}'",
    'cli.font_invalid'          => "candy-codeshot: '{path}'는 유효한 글꼴 파일이 아닙니다 (TTF, OTF, WOFF 또는 WOFF2 필요)",
    'cli.bad_highlight'         => "candy-codeshot: 잘못된 강조 형식 '{format}'. 시작:끝 (예: 3:7) 또는 시작:끝:#색 (예: 3:7:#fffbe6)을 사용하세요",
    'cli.read_failed'           => "candy-codeshot: '{path}' 입력을 읽지 못했습니다",
    'cli.read_failed_stdin'     => 'candy-codeshot: stdin을 읽지 못했습니다',
    'cli.input_too_large'       => 'candy-codeshot: 입력이 제한값 {limit}을 초과합니다(읽기 거부)',
    'cli.path_outside_cwd'      => "candy-codeshot: 경로 '{path}'가 현재 작업 디렉터리 밖에 있습니다 (허용하려면 --unsafe-paths 사용)",
    'cli.write_failed'          => "candy-codeshot: 쓰기 실패 '{path}'",
    'cli.missing_value'         => "candy-codeshot: {option}에는 값이 필요합니다",
    'cli.bad_number'            => "candy-codeshot: {option}은(는) 음이 아닌 정수를 기대합니다, 받은 값 '{value}'",
    'cli.png_ignores'           => "candy-codeshot: PNG 출력은 SVG 전용 옵션을 무시합니다: {options} (--format svg를 사용하세요)",
    'cli.highlight_rejected'    => "candy-codeshot: 강조 '{spec}' 거부됨: {reason}",
    'cli.format_mismatch'       => "candy-codeshot: 출력 형식 '{format}'이(가) '{path}'의 확장자와 일치하지 않습니다",
    'cli.usage'                 => <<<'USAGE'
candy-codeshot - 코드 또는 터미널 출력을 SVG 또는 PNG 스크린샷으로 렌더링

사용법:
  echo "hello" | candy-codeshot --theme dracula > out.svg
  candy-codeshot input.txt --theme tokyo-night --no-window --line-numbers

플래그 값은 별도 인자입니다: "--theme dracula", "--theme=dracula"가 아님
("=" 형식은 인식할 수 없는 플래그로 거부됩니다).

옵션:
  --theme <name|file>     테마 이름(dark, light, dracula, tokyo-night, nord) 또는 JSON 테마 파일 (기본: dark)
  --padding <n>           내용 주변 여백 (기본: 24)
  --no-window             창 장식 숨김 (신호등, 제목 표시줄)
  --no-shadow             그림자 효과 비활성화
  --no-border             테두리 숨김
  --line-numbers          줄 번호 표시
  --border-radius <n>     모서리 반지름 (기본: 8; SVG 전용)
  --window-style <style>  창 스타일: macos, windows-terminal, iterm, hyper, none (기본: macos)
  --ligatures             합자(Ligature) 활성화 (font-variant-ligatures: normal; SVG 전용)
  --font <path>           SVG에 포함할 TTF/OTF/WOFF/WOFF2 글꼴 파일 경로 (SVG 전용)
  --unsafe-paths          입력/--font/--output/--theme 경로의 CWD 외부 접근 허용
  --highlight <start:end[:color]>
                          시작:끝 줄을 선택적 색으로 강조 (기본 색: 테마의 강조 색; SVG 전용)
  --format <svg|png>      출력 형식 (기본: svg; png는 ext-gd 필요)
  -t, --type <lang>       구문 강조 언어 강제 (기본: 파일명, shebang, 내용)
  -o, --output <path>     stdout 대신 파일로 출력
  -h, --help              이 도움말 표시
  -v, --version           버전 출력 후 종료

주의:
  입력, --font, --output 및 --theme 경로는 --unsafe-paths가 없으면 현재 작업 디렉터리 내에
  있어야 합니다. PNG 출력은 위 SVG 전용 옵션을 무시하며 각 생략된 옵션을
  stderr로 알림니다. stdout이 터미널이면 --output 파일 없는 PNG 출력은
  거부됩니다. 대화형 stdin 읽기는 알림을 출력하고 Ctrl-D를 기다립니다.
  단독 "-"은 stdin을 나타냅니다(파일이 없을 때의 기본값과 동일). 단독 "--"는 옵션 해석을 끝내며
  이후 모든 토큰은 피연산자입니다. theme과 window-style 값은 대소문자와 밑줄/하이픈 차이를
  무시하고 비교합니다("Tokyo_Night"과 "tokyo-night"은 같은 테마).

종료 코드:
  0  성공
  1  I/O 실패 (입력 읽기 실패, 출력 쓰기 실패, autoload 없음)
  2  사용법 또는 입력 오류 (잘못된 플래그, 값 누락, 잘못된 숫자, 알 수 없는 테마/형식/스타일, 거부된 경로 또는 글꼴, 거부된 강조 표시, 디렉터리 입력, 입력 크기 초과, ext-gd 누락, 터미널로 PNG 출력 거부, 렌더링 중 거부)

예시:
  cat script.php | candy-codeshot --theme dracula
  candy-codeshot script.php --theme tokyo-night --line-numbers -o out.svg
  candy-codeshot script.php --window-style none --highlight 3:7
  candy-codeshot notes.md --format png -o notes.png
USAGE,
    'cli.is_directory'          => 'candy-codeshot: 입력 경로 "{path}"는 디렉터리입니다 - 파일을 전달하거나 stdin으로 파이프하세요',
    'cli.png_to_tty'            => 'candy-codeshot: 원시 PNG 바이트를 터미널에 쓰는 것을 거부합니다 (--output <file.png> 사용)',
    'cli.stdin_tty'             => 'candy-codeshot: stdin에서 읽는 중 - 파일을 전달하거나 입력을 파이프하세요 (Ctrl-D로 종료)',
    'cli.render_failed'         => 'candy-codeshot: 렌더링 실패: {reason}',
    'cli.pixels_exceeded'       => 'candy-codeshot: {format} 출력이 너무 큽니다 ({width} x {height} = {pixels}픽셀; 제한 {cap}). 콘텐츠, 여백 또는 줄 수를 줄이세요.',
    'cli.font_too_large'        => 'candy-codeshot: 글꼴 파일을 포함하기에 너무 큽니다: {size}바이트가 제한 {cap}를 초과합니다 ({path})',
];
