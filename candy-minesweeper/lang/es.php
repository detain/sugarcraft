<?php

/**
 * Spanish translations for candy-minesweeper.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'board.too_small' => 'tablero demasiado pequeño',
    'board.minecount_out_of_range' => 'número de minas fuera de rango',
    'board.rows_shape_mismatch' => 'los datos de la cuadrícula no coinciden con el tablero {width}×{height}',
    'custom.min_rows' => 'las filas deben ser al menos 2',
    'custom.min_cols' => 'las columnas deben ser al menos 2',
    'custom.max_rows' => 'las filas deben ser como máximo 50',
    'custom.max_cols' => 'las columnas deben ser como máximo 50',
    'custom.min_mines' => 'se requiere al menos 1 mina',
    'custom.max_mines' => 'demasiadas minas — deja un área de inicio segura',
    'custom.min_area'            => 'un tablero personalizado necesita al menos 10 celdas (filas × columnas)',
    'custom.label' => '{width}×{height} · {mines} minas',
    'ui.status' => 'minas: {mines}  ·  banderas: {flags}  ·  restantes: {remaining}  ·  tiempo: {time}',
    'ui.status_stats' => '{preset}  ·  banderas: {flags}  ·  restantes: {remaining}  ·  tiempo: {time}  ·  mejor: {best}',
    'ui.preset_easy' => 'fácil',
    'ui.preset_standard' => 'estándar',
    'ui.preset_medium' => 'medio',
    'ui.preset_expert' => 'experto',
    'ui.boom' => '💥 bum — pulsa r para reiniciar · n para otro tablero',
    'ui.cleared' => '★ superado — pulsa r para jugar de nuevo · n para otro tablero',
    'ui.help_rules' => 'un número = minas cercanas · marca las sospechosas · revela todo para ganar',
    'ui.help_moves' => '↑ ↓ ← → / hjkl  mover  ·  espacio / intro  revelar',
    'ui.help_board' => 'clic izquierdo  revelar · f / derecho  bandera/? · c / central  alrededor',
    'ui.help_loss' => '{mark} bandera mala · * mina perdida',
    'ui.help_session' => 'r  reiniciar · n  nueva · S  guardar · L  cargar · q / Esc / Ctrl+C  salir',
    'ui.saved' => 'Partida guardada',
    'ui.restarted' => 'Tablero reiniciado',
    'ui.loaded' => 'Partida cargada',
    'ui.no_save' => 'No hay partida que cargar',
    'ui.load_refused' => 'Partida rechazada (ilegible o manipulada)',
    'ui.save_failed' => 'Error al guardar',
    'ui.chord_not_ready' => 'el acorde necesita banderas que coincidan con el número',
    'ui.confirm_quit' => 'pulsa q de nuevo para salir — la partida no está guardada',
    'ui.resume' => 'Hay una partida esperándote — pulsa L para cargarla',
    'ui.game_over' => 'Partida terminada — pulsa r para reiniciar',
    'ui.flags_full' => 'Todas las banderas colocadas',
    'ui.new_best' => 'NUEVO RÉCORD',
    'ui.beat_best' => '{prev} → NUEVO RÉCORD',
    'ui.picker_title' => 'elige un tablero',
    'ui.picker_custom' => 'personalizado',
    'ui.picker_hint' => '1-4 empezar · c tablero propio · q / Esc atrás',
    'ui.picker_tally' => '{games} jugadas · {wins} ganadas · {rate}%',
    'ui.form_width' => 'ancho',
    'ui.form_height' => 'alto',
    'ui.form_mines' => 'minas',
    'ui.form_hint' => 'teclea dígitos · Tab siguiente · Enter en minas inicia · Esc atrás',
    'ui.fit_notice' => 'candy-minesweeper necesita una terminal de {need} filas; esta tiene {have}. Amplía la ventana: la partida se reanuda en cuanto quepa. Pulsa q para salir, o pulsa n para un tablero más pequeño.',
    'ui.fit_notice_cols' => 'candy-minesweeper necesita una terminal de {need} columnas; esta tiene {have}. Amplía la ventana: la partida se reanuda en cuanto quepa. Pulsa q para salir, o pulsa n para un tablero más pequeño.',
];
