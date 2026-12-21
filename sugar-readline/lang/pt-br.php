<?php

/**
 * 'pt-br' translations for sugar-readline.
 *
 * Keys ride lang/en.php verbatim; the {placeholder} tokens are contract
 * (LOCALES.md named-token law — values may reorder them, never rename
 * them). '[y/n]' is key notation and stays untranslated.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return array (
  'confirm.hint' => '[y/n]',
  'confirm.no' => 'Não',
  'confirm.yes' => 'Sim',
  'history.append_lock_failed' => 'não foi possível adquirir a trava de acréscimo em {path}',
  'history.base_missing' => 'o diretório base do histórico não existe: {path}',
  'history.changed_under_us' => 'o caminho do histórico mudou sob nossos pés (possível troca de symlink): {path}',
  'history.chmod_failed' => 'não foi possível definir 0600 no arquivo de histórico {path}',
  'history.clear_temp_failed' => 'não foi possível criar arquivo temporário para limpar o histórico em {dir}',
  'history.create_failed' => 'não foi possível criar o arquivo de histórico {path}',
  'history.lock_acquire_failed' => 'não foi possível adquirir a trava de escrita do histórico {path}',
  'history.lock_changed' => 'a trava do histórico mudou sob nossos pés (possível troca de symlink): {path}',
  'history.lock_open_failed' => 'não foi possível abrir a trava de escrita do histórico {path}',
  'history.not_regular' => 'o caminho do histórico não é um arquivo regular (aberto através de uma troca?): {path}',
  'history.open_failed' => 'não foi possível abrir o arquivo de histórico {path}',
  'history.path_escape' => 'o caminho do histórico escapa do diretório base {base}: {path}',
  'history.replace_failed' => 'não foi possível substituir o arquivo de histórico {path}',
  'history.short_write' => 'escrita curta no arquivo de histórico {path}; a adição foi revertida',
  'history.symlink_refused' => 'rejeitando {what} que é um symlink: {path}',
  'history.temp_create_failed' => 'não foi possível criar o arquivo temporário para reescrever o histórico em {dir}',
  'history.temp_lock_failed' => 'não foi possível travar o arquivo temporário de reescrita do histórico: {path}',
  'history.temp_open_failed' => 'não foi possível abrir o arquivo temporário de reescrita do histórico: {path}',
    'history.tempdir_invalid' => 'o diretório temporário do histórico não existe ou não permite gravação: {dir}',
  'multiselect.hint' => '[seleção múltipla] selecionados: {count}',
  'multiselect.hint_max' => '[seleção múltipla] selecionados: {count} (máx {max})',
  'multiselect.hint_min' => '[seleção múltipla] selecionados: {count} (mín {min})',
  'multiselect.hint_min_max' => '[seleção múltipla] selecionados: {count} (mín {min}) (máx {max})',
  'multiselect.notice_min_unmet' => 'selecione pelo menos {min} antes de enviar ({count} selecionadas)',
  'multiselect.notice_unmarked' => 'desmarcado {item} para respeitar o limite de {max}',
  'multiselect.nothing_to_submit' => 'nenhuma opção corresponde ao filtro',
  'selection.filter_prefix' => '[filtro] ',
  'selection.matches_one' => ' ({count} correspondência)',
  'selection.matches_other' => ' ({count} correspondências)',
  'selection.no_matches' => '(sem correspondências)',
  'selection.nothing_to_submit' => 'nenhuma opção corresponde ao filtro',
  'selection.page' => 'Página {page}/{of}',
  'textarea.notice_max_lines' => 'não é possível adicionar linha: máximo {max} atingido',
  'text.invalid_input' => 'Entrada inválida',
  'text.notice_no_history' => 'o histórico está vazio',
  'text.notice_undo_frame_failed' => 'não é possível registrar o estado de desfazer',
  'text.search_line_forward' => '{label}(i-pesquisa)`{query}\': ',
  'text.search_line_forward_failed' => '{label}(falhou i-pesquisa)`{query}\': ',
  'text.search_line_reverse' => '{label}(pesquisa-i-reversa)`{query}\': ',
  'text.search_line_reverse_failed' => '{label}(falhou pesquisa-i-reversa)`{query}\': ',
  'tty.notice_raw_flip_failed' => 'não é possível mudar para o modo raw; continuando com disciplina canônica',
  'tty.notice_raw_restore_failed' => 'não é possível restaurar o modo raw; {cmd} se o terminal parecer errado',
);
