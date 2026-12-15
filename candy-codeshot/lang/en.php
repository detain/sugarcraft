<?php

/**
 * English (default) translations for candy-codeshot.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.unknown_flag'          => "candy-codeshot: unrecognized flag '{flag}'",
    'cli.unexpected_argument'   => "candy-codeshot: unexpected argument '{arg}' - at most one input file may be given",
    'cli.unknown_theme'         => "candy-codeshot: unknown theme '{name}'. Known: dark, light, dracula, tokyo-night, nord, or a path to a JSON theme file",
    'cli.theme_file_unreadable' => "candy-codeshot: theme file '{path}' could not be read as a valid JSON theme",
    'cli.theme_not_regular_file'  => "candy-codeshot: theme path '{path}' is not a regular file",
    'cli.theme_too_large'         => "candy-codeshot: theme file '{path}' exceeds the {limit} byte limit; refusing to load",
    'cli.theme_no_recognized_keys' => "candy-codeshot: theme file '{path}' carried no keys either theme dialect recognizes — rendering with built-in defaults",
    'cli.unknown_window_style'  => "candy-codeshot: unknown window style '{style}'. Known: macos, windows-terminal, iterm, hyper, none",
    'cli.unknown_format'        => "candy-codeshot: unknown format '{format}'. Known: svg, png",
    'cli.gd_required'           => 'candy-codeshot: ext-gd is required for PNG output',
    'cli.gd_image_failed'       => 'candy-codeshot: could not create the image',
    'cli.gd_write_failed'       => 'candy-codeshot: could not write the PNG',
    'cli.font_not_found'        => "candy-codeshot: font file not found: '{path}'",
    'cli.font_invalid'          => "candy-codeshot: '{path}' is not a valid font file (expected TTF, OTF, WOFF or WOFF2)",
    'cli.bad_highlight'         => "candy-codeshot: invalid highlight format '{format}'. Use start:end (e.g. 3:7) or start:end:#color (e.g. 3:7:#fffbe6)",
    'cli.read_failed'           => "candy-codeshot: failed to read input from '{path}'",
    'cli.read_failed_stdin'     => 'candy-codeshot: failed to read stdin',
    'cli.input_too_large'       => 'candy-codeshot: input exceeds the limit of {limit}; refusing to read',
    'cli.path_outside_cwd'      => "candy-codeshot: path '{path}' is outside the current working directory (use --unsafe-paths to allow)",
    'cli.write_failed'          => "candy-codeshot: failed to write '{path}'",
    'cli.missing_value'         => "candy-codeshot: {option} requires a value",
    'cli.bad_number'            => "candy-codeshot: {option} expects a non-negative integer, got '{value}'",
    'cli.png_ignores'           => "candy-codeshot: PNG output ignores SVG-only options: {options} (use --format svg)",
    'cli.highlight_rejected'    => "candy-codeshot: rejected highlight '{spec}': {reason}",
    'cli.format_mismatch'       => "candy-codeshot: output format '{format}' does not match the extension of '{path}'",
    'cli.usage'                 => <<<'USAGE'
candy-codeshot - render code or terminal output to an SVG or PNG screenshot

Usage:
  echo "hello" | candy-codeshot --theme dracula > out.svg
  candy-codeshot input.txt --theme tokyo-night --no-window --line-numbers

Flag values are separate arguments: "--theme dracula", not "--theme=dracula"
(the "=" form is rejected as an unrecognized flag).

Options:
  --theme <name|file>     Theme name (dark, light, dracula, tokyo-night, nord) or a JSON theme file (default: dark)
  --padding <n>           Padding around content (default: 24)
  --no-window             Hide window chrome (traffic lights, title bar)
  --no-shadow             Disable drop shadow
  --no-border             Hide frame border
  --line-numbers          Show line numbers in gutter
  --border-radius <n>     Corner radius (default: 8; SVG only)
  --window-style <style>  Window style: macos, windows-terminal, iterm, hyper, none (default: macos)
  --ligatures             Enable ligatures (font-variant-ligatures: normal; SVG only)
  --font <path>           Path to a TTF/OTF/WOFF/WOFF2 font file to embed in the SVG (SVG only)
  --unsafe-paths          Allow input/--font/--output/--theme paths outside the CWD
  --highlight <start:end[:color]>
                          Highlight lines start:end with optional color (default: the theme's highlight color; SVG only)
  --format <svg|png>      Output format (default: svg; png requires ext-gd)
  -t, --type <lang>       Force language for syntax highlighting (default: filename, shebang, content)
  -o, --output <path>     Write output to file instead of stdout
  -h, --help              Show this help message
  -v, --version           Print version and exit

Notes:
  Input, --font, --output and --theme paths must stay inside the current working
  directory unless --unsafe-paths is given. PNG output ignores the SVG-only options
  above and announces each one it drops on stderr. PNG without an --output
  file is refused when stdout is a terminal; reading stdin interactively
  prints a notice and waits for Ctrl-D. A lone "-" names stdin (the default
  when no file is given anyway); a lone "--" ends option parsing, so every
  token after it is an operand. Theme and window-style values are matched
  case- and underscore-insensitively ("Tokyo_Night" and "tokyo-night" pick
  the same theme).

Exit codes:
  0  success
  1  I/O failure (unreadable input, unwritable output, missing autoload)
  2  usage or input error (bad flag, missing value, bad number, unknown
     theme/format/window-style, refused path or font, refused highlight,
     directory input, oversized input, missing ext-gd, refused PNG-to-terminal,
     mid-render refusal)

Examples:
  cat script.php | candy-codeshot --theme dracula
  candy-codeshot script.php --theme tokyo-night --line-numbers -o out.svg
  candy-codeshot script.php --window-style none --highlight 3:7
  candy-codeshot notes.md --format png -o notes.png
USAGE,
    'cli.is_directory'          => "candy-codeshot: input path '{path}' is a directory - pass a file, or pipe via stdin",
    'cli.png_to_tty'            => 'candy-codeshot: refusing to write raw PNG bytes to a terminal (use --output <file.png>)',
    'cli.stdin_tty'             => 'candy-codeshot: reading from stdin - pass a file or pipe input (Ctrl-D when done)',
    'cli.render_failed'         => 'candy-codeshot: rendering failed: {reason}',
    'cli.pixels_exceeded'       => 'candy-codeshot: {format} output too large ({width} x {height} = {pixels} pixels; cap {cap}). Reduce content, padding or line count.',
    'cli.font_too_large'        => 'candy-codeshot: font file too large to embed: {size} bytes exceed the {cap} limit ({path})',
];
