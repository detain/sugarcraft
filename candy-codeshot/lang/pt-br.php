<?php

/**
 * Brazilian Portuguese translations for candy-codeshot.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.unknown_flag'          => "candy-codeshot: opção desconhecida '{flag}'",
'cli.unexpected_argument'  => "candy-codeshot: argumento inesperado '{arg}' - no máximo um arquivo de entrada",
    'cli.unknown_theme'         => "candy-codeshot: tema desconhecido '{name}'. Conhecidos: dark, light, dracula, tokyo-night, nord ou um caminho para um arquivo de tema JSON",
    'cli.theme_file_unreadable' => "candy-codeshot: o arquivo de tema '{path}' não pôde ser lido como um tema JSON válido",
    'cli.theme_not_regular_file'  => "candy-codeshot: o caminho do tema '{path}' não é um arquivo regular",
    'cli.theme_too_large'         => "candy-codeshot: o arquivo de tema '{path}' excede o limite de {limit} bytes; carregamento recusado",
    'cli.theme_no_recognized_keys' => "candy-codeshot: o arquivo de tema '{path}' não continha nenhuma chave reconhecida por nenhum dos dois dialetos de tema — renderizando com valores padrão integrados",
    'cli.unknown_window_style'  => "candy-codeshot: estilo de janela desconhecido '{style}'. Conhecidos: macos, windows-terminal, iterm, hyper, none",
    'cli.unknown_format'        => "candy-codeshot: formato desconhecido '{format}'. Conhecidos: svg, png",
    'cli.gd_required'           => 'candy-codeshot: ext-gd é obrigatório para saída PNG',
    'cli.gd_image_failed'       => 'candy-codeshot: não foi possível criar a imagem',
    'cli.gd_write_failed'       => 'candy-codeshot: não foi possível gravar o PNG',
    'cli.font_not_found'        => "candy-codeshot: arquivo de fonte não encontrado: '{path}'",
    'cli.font_invalid'          => "candy-codeshot: '{path}' não é um arquivo de fonte válido (esperado TTF, OTF, WOFF ou WOFF2)",
    'cli.bad_highlight'         => "candy-codeshot: formato de destaque inválido '{format}'. Use início:fim (ex. 3:7) ou início:fim:#cor (ex. 3:7:#fffbe6)",
    'cli.read_failed'           => "candy-codeshot: falha ao ler a entrada de '{path}'",
    'cli.read_failed_stdin'     => 'candy-codeshot: falha ao ler a entrada padrão (stdin)',
    'cli.input_too_large'       => 'candy-codeshot: a entrada excede o limite de {limit}; leitura recusada',
    'cli.path_outside_cwd'      => "candy-codeshot: o caminho '{path}' está fora do diretório de trabalho atual (use --unsafe-paths para permitir)",
    'cli.write_failed'          => "candy-codeshot: falha ao escrever '{path}'",
    'cli.missing_value'         => "candy-codeshot: {option} requer um valor",
    'cli.bad_number'            => "candy-codeshot: {option} espera um inteiro não negativo, recebido '{value}'",
    'cli.png_ignores'           => "candy-codeshot: a saída PNG ignora opções somente-SVG: {options} (use --format svg)",
    'cli.highlight_rejected'    => "candy-codeshot: destaque '{spec}' rejeitado: {reason}",
    'cli.format_mismatch'       => "candy-codeshot: o formato de saída '{format}' não corresponde à extensão de '{path}'",
    'cli.usage'                 => <<<'USAGE'
candy-codeshot - renderiza código ou saída de terminal como captura SVG ou PNG

Uso:
  echo "hello" | candy-codeshot --theme dracula > out.svg
  candy-codeshot input.txt --theme tokyo-night --no-window --line-numbers

Os valores das opções são argumentos separados: "--theme dracula", não "--theme=dracula"
(a forma "=" é rejeitada como opção desconhecida).

Opções:
  --theme <nome|arquivo>  Nome do tema (dark, light, dracula, tokyo-night, nord) ou um arquivo de tema JSON (padrão: dark)
  --padding <n>           Espaçamento ao redor do conteúdo (padrão: 24)
  --no-window             Ocultar a janela (semáforos, barra de título)
  --no-shadow             Desativar a sombra
  --no-border             Ocultar a borda
  --line-numbers          Mostrar números de linha
  --border-radius <n>     Raio dos cantos (padrão: 8; somente SVG)
  --window-style <estilo> Estilo de janela: macos, windows-terminal, iterm, hyper, none (padrão: macos)
  --ligatures             Ativar ligaduras (font-variant-ligatures: normal; somente SVG)
  --font <caminho>        Caminho de um arquivo de fonte TTF/OTF/WOFF/WOFF2 para incorporar no SVG (somente SVG)
  --unsafe-paths          Permitir caminhos de entrada/--font/--output/--theme fora do CWD
  --highlight <início:fim[:cor]>
                          Destaca linhas início:fim com cor opcional (cor padrão: a cor de destaque do tema; somente SVG)
  --format <svg|png>      Formato de saída (padrão: svg; png requer ext-gd)
  -t, --type <idioma>     Força o idioma do destaque de sintaxe (padrão: nome do arquivo, shebang, conteúdo)
  -o, --output <caminho>  Escrever a saída em arquivo em vez de stdout
  -h, --help              Mostrar esta mensagem de ajuda
  -v, --version           Mostrar a versão e sair

Notas:
  Os caminhos de entrada, --font, --output e --theme devem permanecer dentro do diretório de trabalho
  atual, salvo com --unsafe-paths. A saída PNG ignora as opções somente-SVG e anuncia
  cada opção descartada em stderr. PNG sem arquivo --output é recusado
  quando stdout é um terminal; a leitura interativa de stdin imprime um
  aviso e aguarda Ctrl-D.
  Um "-" isolado designa stdin (já é o padrão sem arquivo); um "--" isolado encerra a análise de
  opções e todo token seguinte é operando. Os valores de theme e window-style são comparados sem
  distinção de maiúsculas e sublinhados ("Tokyo_Night" e "tokyo-night" escolhem o mesmo tema).

Códigos de saída:
  0  sucesso
  1  falha de E/S (entrada ilegível, saída não gravável, autoload ausente)
  2  erro de uso ou de entrada (opção desconhecida, valor ausente, número inválido, tema/formato/estilo desconhecidos, caminho ou fonte rejeitados, destaque rejeitado, diretório como entrada, entrada acima do limite, ext-gd ausente, PNG para terminal rejeitado, rejeição durante a renderização)

Exemplos:
  cat script.php | candy-codeshot --theme dracula
  candy-codeshot script.php --theme tokyo-night --line-numbers -o out.svg
  candy-codeshot script.php --window-style none --highlight 3:7
  candy-codeshot notes.md --format png -o notes.png
USAGE,
    'cli.is_directory'          => 'candy-codeshot: o caminho de entrada "{path}" é um diretório - passe um arquivo ou envie via stdin',
    'cli.png_to_tty'            => 'candy-codeshot: recusando gravar bytes PNG brutos em um terminal (use --output <arquivo.png>)',
    'cli.stdin_tty'             => 'candy-codeshot: lendo de stdin - passe um arquivo ou envie a entrada (Ctrl-D para encerrar)',
    'cli.render_failed'         => 'candy-codeshot: falha na renderização: {reason}',
    'cli.pixels_exceeded'       => 'candy-codeshot: saída {format} grande demais ({width} x {height} = {pixels} pixels; limite {cap}). Reduza o conteúdo, o espaçamento ou o número de linhas.',
    'cli.font_too_large'        => 'candy-codeshot: arquivo de fonte grande demais para incorporar: {size} bytes excedem o limite de {cap} ({path})',
];
