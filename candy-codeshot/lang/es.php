<?php

/**
 * Spanish translations for candy-codeshot.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.unknown_flag'          => "candy-codeshot: bandera desconocida '{flag}'",
'cli.unexpected_argument'  => "candy-codeshot: argumento inesperado '{arg}' - como máximo un archivo de entrada",
    'cli.unknown_theme'         => "candy-codeshot: tema desconocido '{name}'. Conocidos: dark, light, dracula, tokyo-night, nord o una ruta a un archivo de tema JSON",
    'cli.theme_file_unreadable' => "candy-codeshot: el archivo de tema '{path}' no se pudo leer como un tema JSON válido",
    'cli.theme_not_regular_file'  => "candy-codeshot: la ruta del tema '{path}' no es un archivo regular",
    'cli.theme_too_large'         => "candy-codeshot: el archivo de tema '{path}' excede el límite de {limit} bytes; carga rechazada",
    'cli.theme_no_recognized_keys' => "candy-codeshot: el archivo de tema '{path}' no contenía ninguna clave reconocida por ninguno de los dos dialectos de tema; se representa con los valores predeterminados integrados",
    'cli.unknown_window_style'  => "candy-codeshot: estilo de ventana desconocido '{style}'. Conocidos: macos, windows-terminal, iterm, hyper, none",
    'cli.unknown_format'        => "candy-codeshot: formato desconocido '{format}'. Conocidos: svg, png",
    'cli.gd_required'           => 'candy-codeshot: ext-gd es obligatorio para la salida PNG',
    'cli.gd_image_failed'       => 'candy-codeshot: no se pudo crear la imagen',
    'cli.gd_write_failed'       => 'candy-codeshot: no se pudo escribir el PNG',
    'cli.font_not_found'        => "candy-codeshot: archivo de fuente no encontrado: '{path}'",
    'cli.font_invalid'          => "candy-codeshot: '{path}' no es un archivo de fuente válido (se esperaba TTF, OTF, WOFF o WOFF2)",
    'cli.bad_highlight'         => "candy-codeshot: formato de resaltado inválido '{format}'. Use inicio:fin (p. ej. 3:7) o inicio:fin:#color (p. ej. 3:7:#fffbe6)",
    'cli.read_failed'           => "candy-codeshot: error al leer la entrada de '{path}'",
    'cli.read_failed_stdin'     => 'candy-codeshot: error al leer la entrada estándar (stdin)',
    'cli.input_too_large'       => 'candy-codeshot: la entrada supera el límite de {limit}; lectura rechazada',
    'cli.path_outside_cwd'      => "candy-codeshot: la ruta '{path}' está fuera del directorio de trabajo actual (use --unsafe-paths para permitirlo)",
    'cli.write_failed'          => "candy-codeshot: error al escribir '{path}'",
    'cli.missing_value'         => "candy-codeshot: {option} requiere un valor",
    'cli.bad_number'            => "candy-codeshot: {option} espera un entero no negativo, se recibió '{value}'",
    'cli.png_ignores'           => "candy-codeshot: la salida PNG ignora opciones solo-SVG: {options} (use --format svg)",
    'cli.highlight_rejected'    => "candy-codeshot: resaltado '{spec}' rechazado: {reason}",
    'cli.format_mismatch'       => "candy-codeshot: el formato de salida '{format}' no coincide con la extensión de '{path}'",
    'cli.usage'                 => <<<'USAGE'
candy-codeshot - renderiza código o salida de terminal a una captura SVG o PNG

Uso:
  echo "hello" | candy-codeshot --theme dracula > out.svg
  candy-codeshot input.txt --theme tokyo-night --no-window --line-numbers

Los valores de las banderas son argumentos separados: "--theme dracula", no "--theme=dracula"
(la forma "=" se rechaza como bandera no reconocida).

Opciones:
  --theme <nombre|archivo> Nombre del tema (dark, light, dracula, tokyo-night, nord) o un archivo de tema JSON (por defecto: dark)
  --padding <n>           Relleno alrededor del contenido (por defecto: 24)
  --no-window             Ocultar la ventana (semáforos, barra de título)
  --no-shadow             Desactivar la sombra
  --no-border             Ocultar el borde
  --line-numbers          Mostrar números de línea
  --border-radius <n>     Radio de las esquinas (por defecto: 8; solo SVG)
  --window-style <estilo> Estilo de ventana: macos, windows-terminal, iterm, hyper, none (por defecto: macos)
  --ligatures             Activar ligaduras (font-variant-ligatures: normal; solo SVG)
  --font <ruta>           Ruta a un archivo de fuente TTF/OTF/WOFF/WOFF2 para incrustar en el SVG (solo SVG)
  --unsafe-paths          Permitir rutas de entrada/--font/--output/--theme fuera del CWD
  --highlight <inicio:fin[:color]>
                          Resalta líneas inicio:fin con color opcional (color por defecto: el color de resaltado del tema; solo SVG)
  --format <svg|png>      Formato de salida (por defecto: svg; png requiere ext-gd)
  -t, --type <idioma>     Fuerza el idioma del resaltado de sintaxis (por defecto: nombre de archivo, shebang, contenido)
  -o, --output <ruta>     Escribir la salida a un archivo en lugar de stdout
  -h, --help              Mostrar este mensaje de ayuda
  -v, --version           Imprimir la versión y salir

Notas:
  Las rutas de entrada, --font, --output y --theme deben permanecer dentro del directorio de trabajo
  actual salvo con --unsafe-paths. La salida PNG ignora las opciones solo-SVG y
  anuncia cada opción descartada en stderr. PNG sin archivo --output se
  rechaza cuando stdout es una terminal; la lectura interactiva de stdin
  imprime un aviso y espera Ctrl-D.
  Un "-" suelto designa stdin (ya es el valor predeterminado sin archivo); un "--" suelto termina el
  análisis de opciones y todo token posterior es un operando. Los valores de theme y window-style se
  comparan sin distinguir mayúsculas ni guiones bajos ("Tokyo_Night" y "tokyo-night" eligen el mismo tema).

Códigos de salida:
  0  éxito
  1  fallo de E/S (entrada ilegible, salida no escribible, autoload ausente)
  2  error de uso o de entrada (opción desconocida, valor ausente, número no válido, tema/formato/estilo desconocidos, ruta o fuente rechazada, resaltado rechazado, directorio como entrada, entrada sobredimensionada, falta ext-gd, PNG a terminal rechazado, rechazo durante el renderizado)

Ejemplos:
  cat script.php | candy-codeshot --theme dracula
  candy-codeshot script.php --theme tokyo-night --line-numbers -o out.svg
  candy-codeshot script.php --window-style none --highlight 3:7
  candy-codeshot notes.md --format png -o notes.png
USAGE,
    'cli.is_directory'          => 'candy-codeshot: la ruta de entrada "{path}" es un directorio - pase un archivo o enrútelo por stdin',
    'cli.png_to_tty'            => 'candy-codeshot: rechaza escribir bytes PNG sin procesar en un terminal (use --output <archivo.png>)',
    'cli.stdin_tty'             => 'candy-codeshot: leyendo de stdin - pase un archivo o enrute la entrada (Ctrl-D para terminar)',
    'cli.render_failed'         => 'candy-codeshot: fallo al renderizar: {reason}',
    'cli.pixels_exceeded'       => 'candy-codeshot: salida {format} demasiado grande ({width} x {height} = {pixels} píxeles; límite {cap}). Reduzca el contenido, el relleno o el número de líneas.',
    'cli.font_too_large'        => 'candy-codeshot: fuente demasiado grande para incrustar: {size} bytes superan el límite {cap} ({path})',
];
