<?php

/**
 * Simplified Chinese translations for candy-codeshot.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.unknown_flag'          => "candy-codeshot：无法识别的标志 '{flag}'",
'cli.unexpected_argument'  => "candy-codeshot: 意外参数 '{arg}' - 最多只能指定一个输入文件",
    'cli.unknown_theme'         => "candy-codeshot：未知的主题 '{name}'。已知：dark, light, dracula, tokyo-night, nord，或 JSON 主题文件的路径",
    'cli.theme_file_unreadable' => "candy-codeshot: 主题文件 '{path}' 无法作为有效的 JSON 主题读取",
    'cli.theme_not_regular_file'  => "candy-codeshot: 主题路径 '{path}' 不是常规文件",
    'cli.theme_too_large'         => "candy-codeshot: 主题文件 '{path}' 超过 {limit} 字节限制；拒绝加载",
    'cli.theme_no_recognized_keys' => "candy-codeshot: 主题文件 '{path}' 不包含任何一种主题格式可识别的键 — 使用内置默认值渲染",
    'cli.unknown_window_style'  => "candy-codeshot：未知的窗口样式 '{style}'。已知：macos, windows-terminal, iterm, hyper, none",
    'cli.unknown_format'        => "candy-codeshot：未知的格式 '{format}'。已知：svg, png",
    'cli.gd_required'           => 'candy-codeshot：PNG 输出需要 ext-gd',
    'cli.gd_image_failed'       => 'candy-codeshot：无法创建图像',
    'cli.gd_write_failed'       => 'candy-codeshot：无法写入 PNG',
    'cli.font_not_found'        => "candy-codeshot：找不到字体文件：'{path}'",
    'cli.font_invalid'          => "candy-codeshot：'{path}' 不是有效的字体文件（期望 TTF、OTF、WOFF 或 WOFF2）",
    'cli.bad_highlight'         => "candy-codeshot：无效的高亮格式 '{format}'。请使用 开始:结束（例如 3:7）或 开始:结束:#颜色（例如 3:7:#fffbe6）",
    'cli.read_failed'           => "candy-codeshot：读取输入失败：'{path}'",
    'cli.read_failed_stdin'     => 'candy-codeshot：读取 stdin 失败',
    'cli.input_too_large'       => 'candy-codeshot：输入超过上限 {limit}，拒绝读取',
    'cli.path_outside_cwd'      => "candy-codeshot：路径 '{path}' 位于当前工作目录之外（使用 --unsafe-paths 允许）",
    'cli.write_failed'          => "candy-codeshot：写入失败 '{path}'",
    'cli.missing_value'         => "candy-codeshot：{option} 需要一个值",
    'cli.bad_number'            => "candy-codeshot：{option} 期望非负整数，收到 '{value}'",
    'cli.png_ignores'           => "candy-codeshot：PNG 输出会忽略仅限 SVG 的选项：{options}（请使用 --format svg）",
    'cli.highlight_rejected'    => "candy-codeshot：高亮 '{spec}' 被拒绝：{reason}",
    'cli.format_mismatch'       => "candy-codeshot：输出格式 '{format}' 与 '{path}' 的扩展名不匹配",
    'cli.usage'                 => <<<'USAGE'
candy-codeshot - 将代码或终端输出渲染为 SVG 或 PNG 截图

用法:
  echo "hello" | candy-codeshot --theme dracula > out.svg
  candy-codeshot input.txt --theme tokyo-night --no-window --line-numbers

标志的值是独立参数："--theme dracula"，而不是 "--theme=dracula"
（"=" 形式会被当作无法识别的标志拒绝）。

选项:
  --theme <name|file>     主题名称（dark, light, dracula, tokyo-night, nord）或 JSON 主题文件（默认：dark）
  --padding <n>           内容周围的留白（默认：24）
  --no-window             隐藏窗口装饰（红绿灯、标题栏）
  --no-shadow             禁用阴影
  --no-border             隐藏边框
  --line-numbers          显示行号
  --border-radius <n>     圆角半径（默认：8；仅限 SVG）
  --window-style <style>  窗口样式：macos, windows-terminal, iterm, hyper, none（默认：macos）
  --ligatures             启用连字（font-variant-ligatures: normal；仅限 SVG）
  --font <path>           要嵌入 SVG 的 TTF/OTF/WOFF/WOFF2 字体文件路径（仅限 SVG）
  --unsafe-paths          允许输入/--font/--output/--theme 路径位于当前目录之外
  --highlight <start:end[:color]>
                          以可选颜色高亮行 start:end（默认颜色：主题高亮色；仅限 SVG）
  --format <svg|png>      输出格式（默认：svg；png 需要 ext-gd）
  -t, --type <lang>       强制指定语法高亮语言（默认：文件名、shebang、内容）
  -o, --output <path>     将输出写入文件而非 stdout
  -h, --help              显示此帮助信息
  -v, --version           打印版本并退出

注意:
  除非提供 --unsafe-paths，输入、--font、--output 和 --theme 路径必须保持在当前工作目录内。
  PNG 输出会忽略上述仅限 SVG 的选项，并在 stderr 上逐一宣布被丢弃的选项。
  当 stdout 是终端时，缺少 --output 文件的 PNG 输出会被拒绝；
  交互式读取 stdin 会打印提示并等待 Ctrl-D。
  单独的 "-" 表示 stdin(不给文件时本就是默认行为);单独的 "--" 结束选项解析,其后的每个参数都是操作数。
  theme 和 window-style 的值在匹配时不区分大小写与下划线("Tokyo_Night" 和 "tokyo-night" 选择同一主题)。

退出码:
  0  成功
  1  I/O 失败 (不可读输入、不可写输出、缺少 autoload)
  2  用法或输入错误 (无效参数、缺少值、无效数字、未知主题/格式/样式、被拒路径或字体、被拒高亮、目录输入、输入超出大小上限、缺少 ext-gd、拒绝 PNG 输出到终端、渲染中途拒绝)

示例:
  cat script.php | candy-codeshot --theme dracula
  candy-codeshot script.php --theme tokyo-night --line-numbers -o out.svg
  candy-codeshot script.php --window-style none --highlight 3:7
  candy-codeshot notes.md --format png -o notes.png
USAGE,
    'cli.is_directory'          => "candy-codeshot：输入路径 '{path}' 是目录 - 请传入文件或经 stdin 管道输入",
    'cli.png_to_tty'            => 'candy-codeshot：拒绝向终端写入原始 PNG 字节 (使用 --output <file.png>)',
    'cli.stdin_tty'             => 'candy-codeshot：正在从 stdin 读取 - 请传入文件或管道输入 (Ctrl-D 结束)',
    'cli.render_failed'         => 'candy-codeshot：渲染失败: {reason}',
    'cli.pixels_exceeded'       => 'candy-codeshot：{format} 输出过大 ({width} x {height} = {pixels} 像素; 上限 {cap})。请减少内容、边距或行数。',
    'cli.font_too_large'        => 'candy-codeshot：字体文件过大无法嵌入: {size} 字节超过 {cap} 限制 ({path})',
];
