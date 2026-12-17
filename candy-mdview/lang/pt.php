<?php

/**
 * Portuguese translations for candy-mdview.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'render.unknown_theme' => 'tema desconhecido: {name} — ficheiros de estilo JSON usam --theme-config',
    'render.style_overrides_theme' => 'nota: --style "{style}" substitui --theme "{theme}"',
    'render.config_unreadable' => 'arquivo de configuração ilegível: {path}',
    'render.config_too_large' => 'o arquivo de configuração excede {limit} bytes: {path}',
    'render.config_invalid' => 'o arquivo de configuração não é um objeto JSON válido: {path} ({error})',
    'render.config_unknown_key' => 'chaves desconhecidas no arquivo de configuração {path}: {keys}',
    'render.config_bad_value' => 'valor inválido de {key} em {path}: esperado {expected}',
    'render.theme_config_unreadable' => 'configuração do tema ilegível: {path}',
    'render.theme_config_too_large' => 'configuração do tema excede {limit} bytes: {path}',
    'render.theme_config_unrecognized' => 'a configuração do tema não corresponde ao esquema simples nem ao esquema glamour: {path}',
    'glamour.decoration_unsafe' => 'o campo {slot} do tema só pode conter quebras de linha, tabulações e espaços',
    'render.no_input_tty' => 'sem entrada: indique um ficheiro, envie Markdown pelo standard input ou execute com --help',
    'render.no_input_empty' => 'sem entrada: o standard input está vazio',
    'render.stdin_label' => 'entrada padrão',
    'render.pager_needs_tty' => 'o paginador necessita de um terminal; rendicione para a saída standard sem -p',
    'render.file_missing' => 'não é possível abrir {path}: ficheiro inexistente',
    'render.file_is_directory' => 'não é possível abrir {path}: é um diretório',
    'render.file_unreadable' => 'não é possível abrir {path}: ficheiro ilegível',
    'render.binary_input' => 'renderização de {path} recusada: não é um ficheiro de texto',
    'render.input_too_large' => 'a entrada excede {limit} bytes: {path}',
    'render.output_truncated' => 'a saída excede {limit} bytes: {dropped} bytes eliminados',
    'render.pathological_input' => 'renderização de {path} recusada: sequência de delimitadores de ênfase com mais de {run} caracteres',
    'render.fetch_failed' => 'não foi possível obter {url}: {reason}',
    'render.directory_empty' => 'nenhum documento Markdown em {path}: procurado README.md, README.markdown, index.md ou um único *.md',
    'render.directory_ambiguous' => 'nenhum documento único em {path}: encontrado {found} — especifique um explicitamente',
    'render.directory_chosen' => 'a renderizar {chosen} do argumento de diretório {path}',
    'render.width_invalid' => 'valor de --width inválido: {value} (esperado um inteiro entre 0 e 9999; 0 desativa a quebra de linha)',
    'render.expected_non_empty_string' => 'uma sequência não vazia',
    'render.expected_width_range' => 'um inteiro entre 0 e 9999',
    'render.expected_boolean' => 'um valor booleano',
    'render.expected_keymap_object' => 'um objeto de pares ação: combinação',
    'render.expected_chord_form' => 'uma combinação como "x", "ctrl-x" ou "alt-x"',
];
