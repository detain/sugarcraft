<?php

/**
 * Portuguese translations for sugar-widgets.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'tabs.bad_index'              => 'índice de aba fora do intervalo',
    'tabs.neg_width'              => 'a largura das abas deve ser >= 0',
    'tabs.neg_padding'            => 'o preenchimento do rótulo da aba deve ser >= 0',
    'tabs.zone_key_empty'         => 'a chave de zona do separador não pode estar vazia',
    'tabs.close_glyph_empty'      => 'o símbolo de fechar separador não pode estar vazio',
    'tabs.scroll_mark_empty'      => 'a marca de deslocamento do separador não deve estar vazia',
    'progress.width_nonneg'       => 'a largura do progresso tem de ser >= 0',
    'tree.dim_nonneg'             => 'a largura/altura da árvore tem de ser >= 0',
    'help.width_nonneg'           => 'a largura da ajuda tem de ser >= 0',
    'stopwatch.interval_positive' => 'o intervalo do cronómetro tem de ser > 0',
    'timer.duration_nonneg'       => 'a duração do temporizador tem de ser >= 0',
    'timer.interval_positive'     => 'o intervalo do temporizador tem de ser > 0',
    'paginator.arabic_format_invalid' => 'o formato arábico deve conter exatamente dois especificadores %d (por exemplo, "%d/%d") e nenhum outro %',
    'progress.bad_percent_format' => 'formato de porcentagem deve ser um formato válido de um inteiro',
    'progress.bad_value_format' => 'formato de valor deve ser um formato válido de dois inteiros',
    'progress.rune_cell_width' => 'os caracteres da barra devem ter exatamente uma célula de exibição',
    'progress.color_func_type' => 'a função de cor deve retornar uma cor',
    'progress.percent_scale' => 'erro de escala de porcentagem: withPercent({value}) é maior que 1.0 — a escala é 0..1, então uma porcentagem 0-100 como {value} significa withPercent({fraction}) (divida por 100)',
    'tabs.next_tab' => 'próxima aba',
    'tabs.prev_tab' => 'aba anterior',
    'tabs.jump_to' => 'ir para a aba {index}',
    'tabs.close_tab' => 'fechar aba',
    'timer.paused_tag' => 'em pausa',
    'timer.timeout_tag' => 'tempo esgotado',
    'timer.not_started_tag' => 'não iniciado',
    'stopwatch.not_started_tag' => 'não iniciado',
    'stopwatch.paused_tag' => 'em pausa',
    'key.bad_binding' => 'combinação de teclas inválida {key}: use um nome de tecla em minúsculas (ctrl+c, shift+tab, pageup, f5) ou um carácter imprimível',
    'key.bad_binding_type' => 'as teclas da combinação devem ser cadeias de caracteres, recebido {type}',
    'tree.use_branch_for_children' => 'use a fábrica branch() quando um nó tiver filhos',
    'button.pressed' => '{label} ativado',
    'rule.length_nonneg' => 'o comprimento da régua tem de ser >= 0',
    'rule.bad_rune' => 'o carácter da régua tem de ocupar exatamente uma célula',

    // Help/HelpOverlay.php, Key/KeyView.php
    'help_overlay.height_positive' => 'a altura da sobreposição de ajuda tem de ser >= 1',
    'help_overlay.more_marker' => '… mais …',
    'key_view.bad_columns' => 'as colunas da vista de teclas têm de ser uma lista de listas de nomes de ação',
    'key_view.column_size_nonneg' => 'o tamanho de coluna da vista de teclas tem de ser >= 0',

    // Confirm/Confirm.php
    'confirm.word_empty' => 'a palavra de confirmação a escrever não pode estar vazia',
    'confirm.affirmatives_empty' => 'o conjunto de teclas afirmativas deve conter pelo menos uma tecla não vazia',
    'confirm.affirmative_not_string' => 'as teclas afirmativas devem ser strings, recebido {type}',
    'confirm.affirmative_not_single_key' => 'a tecla afirmativa "{key}" tem mais de um caractere, por isso um único toque nunca a pode corresponder',
    'confirm.affirmative_whitespace' => 'as teclas afirmativas não podem ser espaços em branco: Espaço, Enter e Tab não são teclas de carácter, por isso um toque nunca as pode corresponder',
    'confirm.rejected_hint' => '"{typed}" não corresponde a "{word}"',
];
