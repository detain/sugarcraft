<?php

/**
 * Russian translations for candy-sql.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'database.no_file' => 'файл SQLite не найден: {path}',
    'complete.in_literal' => 'внутри строки или комментария нечего дополнять',
    'complete.nothing' => 'нечего дополнять — введите начало ключевого слова',
    'complete.none_keyword' => 'нет ключевого слова для "{word}"',
    'complete.none_table' => 'нет таблицы для "{word}"',
    'complete.none_column' => 'нет столбца для "{word}"',
    'complete.none_qualified' => 'в {qualifier} нет столбца для "{word}"',
    'complete.list' => '{count} вариантов для "{word}": {list}{more}',
    'complete.done' => 'дополнено {word} → {insert}',
    'complete.inserted' => 'вставлено {insert}',
    'edit.refuse_readonly' => 'сеанс только для чтения — редактирование отключено',
    'edit.refuse_no_table' => 'сначала откройте просмотр таблицы — результаты запроса нельзя править на месте',
    'edit.refuse_no_rows' => 'под курсором нет строки',
    'edit.refuse_no_pk' => 'у таблицы нет первичного ключа — строки нельзя безопасно адресовать; напишите оператор в панели запроса',
    'edit.refuse_pk_hidden' => 'первичный ключ строки — NULL или двоичная заглушка — адресовать строку нельзя',
    'edit.refuse_binary' => 'двоичные и большие ячейки здесь не редактируются — используйте оператор в панели запроса',
    'edit.refuse_schema' => 'не удалось прочитать схему {table} — редактирование отклонено',
    'edit.prompt_cell' => 'правка {table}.{column} = {value}  (enter — просмотр · ctrl+n — NULL · esc — отмена)',
    'edit.prompt_insert' => 'новая строка в {table} — {column} ({type}) [{n}/{total}] = {value}  (enter — далее · пусто = DEFAULT · ctrl+n — NULL · esc — отмена)',
    'edit.prompt_confirm' => '{sql}  (enter — выполнить · esc — отмена)',
    'edit.cancelled' => 'редактирование отменено',
    'edit.unchanged' => 'значение не изменилось — ничего не записано',
    'edit.done_update' => 'обновлена 1 строка в {table}',
    'edit.done_insert' => 'добавлена 1 строка в {table}',
    'edit.done_delete' => 'удалена 1 строка из {table}',
    'edit.none_changed' => 'ни одна строка не изменена — значение уже было или строки нет; просмотр обновлён',
    'edit.failed' => 'запись не удалась — откат выполнен, ничего не изменено: {reason}',
    'edit.too_many' => 'отклонено: оператор затронул бы строк: {count} — откат выполнен, ничего не изменено',
    'ui.title.tables' => ' таблицы ',
    'ui.title.rows' => ' строки ',
    'ui.title.query' => ' запрос ',
    'ui.title.admin' => ' админ ',
    'ui.title.explain' => ' план ',
    'ui.help.query' => 'tab  сменить панель  ·  ctrl+r / ctrl+e / ctrl+enter  выполнить  ·  enter  новая строка  ·  ↑/↓  история  ·  esc / ctrl+c  отменить запрос  ·  ctrl+c  выход в покое',
    'ui.help.rows' => 'tab  сменить панель  ·  j/k  строка  ·  h/l  ячейка  ·  e  правка  ·  o  новая строка  ·  D  удалить  ·  y  копир.  ·  x  экспорт  ·  q / esc  выход',
    'ui.help.browse' => 'tab  сменить панель  ·  enter  загрузить таблицу  ·  x  экспорт  ·  i  импорт  ·  q / esc  выход',
    'ui.help.empty' => 'tab  сменить панель  ·  q / esc  выход',
    'param.prompt' => 'заполнитель {index}/{total} ({label}) - введите значение, Enter привяжет (пусто = NULL), Esc отменит',
    'param.line' => 'параметр {label} ({index}/{total}) = {value} · пусто = NULL · Enter далее · Esc отмена',
    'param.cancel' => 'ввод параметра отменён — запрос не выполнен',
    'param.mixed' => 'смешивание ? и :name не поддерживается — используйте один стиль',
    'help.title' => 'справка по клавишам — панель {pane}',
    'help.close' => 'нажмите любую клавишу для закрытия',
    'help.cycle' => 'переключить панель',
    'help.list_cursor' => 'переместить курсор списка',
    'help.editor_cursor' => 'переместить курсор редактора',
    'help.cell_cursor' => 'переместить курсор ячейки',
    'help.page_browse' => 'листать предпросмотр таблицы окнами по 100 строк',
    'help.edit_cell' => 'изменить ячейку под курсором',
    'help.insert_row' => 'вставить строку',
    'help.delete_row' => 'удалить строку под курсором',
    'help.yank_cell' => 'скопировать ячейку в буфер обмена',
    'help.load_table' => 'загрузить выделенную таблицу',
    'help.newline' => 'новая строка в редакторе',
    'help.run' => 'выполнить запрос',
    'help.fav_add' => 'сохранить в избранное',
    'help.fav_remove' => 'убрать из избранного',
    'help.backspace' => 'удалить последний символ',
    'help.file_line' => 'открыть строку экспорта / импорта',
    'help.history_trend' => 'прочитать тренд истории',
    'help.tx' => 'управление транзакциями (:tx)',
    'help.param_prompt' => 'спрашивает каждое связанное значение',
    'help.overlay' => 'эта справка по клавишам',
    'help.quit' => 'отменить выполнение / выход по панели',
    'help.cancel_quit' => 'отменить выполняемый запрос, иначе выйти',
    'help.ad_pause' => 'пауза/возобновление автообновления',
    'help.ad_reset' => 'обновить данные страницы (сброс кэша)',
    'help.ad_rows' => 'навигация по строкам',
    'help.ad_edit' => 'изменить выбранную переменную',
    'help.ad_rw_filter' => 'переключить фильтр чтение/запись',
    'help.ad_search' => 'фокус на поиск',
    'help.ad_sleeping_filter' => 'скрывать спящие',
    'help.ad_background_filter' => 'скрывать фоновые',
    'help.ad_info_filter' => 'пропустить полную инфу',
    'help.ad_kill' => 'подготовить kill соединения/запроса',
    'help.ad_detail_tabs' => 'фокус на вкладки деталей; Tab / 1 - 3 переключают, Esc выходит',
    'help.ad_confirm' => 'выполнить подготовленное (иначе отменить)',
    'help.ad_stage' => 'подготовить commit (PerfSchema)',
    'help.ad_units' => 'переключить формат единиц (Отчёты)',
    'help.ad_csv' => 'собрать CSV в состояние страницы (Отчёты)',
    'help.ad_alerts' => 'сбросить все оповещения (Панель)',
    'help.ad_debug' => 'очистить журнал / дорожку ошибок (Отладка)',
    'help.ad_pages' => 'переключить страницу администрирования',
    'yank.refuse_no_cell' => 'под курсором нет ячейки',
    'yank.osc52' => 'ячейка скопирована в буфер — терминал может игнорировать OSC 52',
    'yank.plain' => 'этот терминал не поддерживает OSC 52 — текст ячейки: {text}',
    'yank.plain_null' => 'этот терминал не поддерживает OSC 52 — ячейка равна NULL',
    'yank.too_big' => 'ячейка занимает {bytes} байт — больше лимита OSC 52',
    'ui.help.result' => 'tab  сменить панель  ·  j/k  строка  ·  h/l  ячейка  ·  y  копир.  ·  x  экспорт  ·  q / esc  выход',
    'ui.help.admin' => '1-{count}  выбор страницы  ·  j/k  навигация  ·  p  пауза  ·  r  сброс  ·  tab  сменить панель  ·  q  назад  ·  esc  закрыть диалог или отменить запрос',
    'ui.no_tables' => '(нет таблиц)',
    'ui.no_match' => '(нет совпадений)',
    'ui.loading' => 'загрузка…',
    'ui.empty' => '(пусто)',
    'ui.admin_unavailable' => 'страница администрирования недоступна: {reason}',
    'ui.error' => 'ошибка: {message}',
    'io.prompt_export' => 'в CSV → {path}  (enter — записать · esc — отмена)',
    'io.prompt_replace' => 'ЗАМЕНИТЬ {path}?  (enter — подтвердить · esc — отмена)',
    'io.prompt_import_path' => 'импорт CSV ← {path}  (enter · esc — отмена)',
    'io.prompt_import_table' => 'импорт {source} → таблица {table}  (enter · esc — отмена)',
    'bar.tables' => 'Таблиц: {count}',
    'bar.cycle' => 'Tab:смена',
    'bar.navigate' => '↑↓:навигация',
    'bar.load' => 'Enter:загрузка',
    'bar.run' => 'Ctrl+R:выполнить',
    'bar.select' => '1-{count}:выбор',
    'bar.nav' => 'j/k:ход',
    'bar.quit' => 'q:выход',
    'bar.paused' => '[ПАУЗА]',
    'bar.tx' => '[TX]',
    'picker.title' => 'сохранённые подключения',
    'picker.help' => '[↑↓/j/k] выбор   [Enter] подключиться   [q] отмена',
    'result.empty' => '(пустой набор результатов)',
    'explain.no_plan' => '(нет плана запроса — запрос не вернул строк)',
    'explain.title' => ' ПЛАН ЗАПРОСА ',
    'status.live_refresh_off' => 'живое обновление админки отключено — ssl-mode с проверкой TLS (только синхронный транспорт)',
    'status.async_failed' => 'Асинхронная команда завершилась ошибкой: {message}',
    'status.file_cancelled' => 'ввод файла отменён',
    'status.path_required' => 'требуется путь — esc отменяет',
    'status.no_such_file' => 'файл не найден — продолжайте ввод или esc для отмены',
    'status.table_required' => 'укажите целевую таблицу — esc отменяет',
    'status.export_failed' => 'экспорт не удался: {message}',
    'status.exported' => 'экспортировано строк: {count} в {path}',
    'status.export_nothing' => 'нечего экспортировать — сначала выполните запрос или выберите таблицу',
    'status.import_failed' => 'импорт не удался: {message}',
    'status.imported' => '{path} импортирован в {table}',
    'status.history' => 'история {pos}/{count}',
    'status.conn_lost' => 'соединение потеряно; повторите',
    'status.destructive' => '⚠ деструктивный запрос — повторите ctrl+r (без изменений) для подтверждения',
    'status.running' => 'выполняется запрос…',
    'status.explain_failed' => 'ошибка EXPLAIN: {message}',
    'status.explain_plan' => 'план выполнения — любой запрос или просмотр таблицы заменит его',
    'status.end_of_table' => 'конец таблицы — следующей страницы нет',
    'status.first_page' => 'уже на первой странице',
    'status.nothing_to_save' => 'нечего сохранять',
    'status.saved' => 'сохранено ({count})',
    'status.removed' => 'удалено ({count})',
    'status.affected_one' => 'Затронута 1 строка',
    'status.affected' => 'Затронуто {count} строк',
    'status.row_one' => '1 строка',
    'status.rows' => '{count} строк',
    'status.page' => 'страница {page} (строки {first}–{last})',
    'editor.placeholder' => '-- введите SQL, ctrl+r для запуска --',
    'err.async_query_unsupported' => 'Этот драйвер не поддерживает асинхронные запросы',
    'err.async_browse_unsupported' => 'Асинхронный просмотр не поддерживается этим драйвером',
    'dash.title' => 'Панель производительности',
    'dash.fetching' => 'Получение метрик сервера...',
    'dash.back_hint' => 'Нажмите [q], чтобы вернуться к списку таблиц',
    'dash.recent_queries' => 'Недавние запросы',
    'dash.no_queries' => '(запросов пока нет)',
    'dash.header_pg' => 'Панель производительности{status} | PostgreSQL {version}{uptime}',
    'dash.header_mysql' => 'Панель производительности{status} | MySQL {version} | Время работы: {uptime}',
    'dash.uptime_segment' => ' | Время работы: {uptime}',
    'pane.process_list' => 'Список процессов',
    'pane.variables' => 'Переменные',
    'pane.status' => 'Состояние',
    'pane.query_stats' => 'Статистика запросов',
    'pane.dashboard' => 'Панель',
    'pane.table_stats' => 'Статистика таблиц',
    'pane.perf_schema' => 'Performance Schema',
    'pane.debug' => 'Отладка',
    'page.no_data' => 'Данных пока нет.',
    'page.error' => 'Ошибка: {message}',
    'page.loading' => 'Загрузка…',
    'page.fetching' => 'Получение данных с сервера.',
    'debug.title' => 'Журнал отладки',
    'debug.entries' => ' (записей: {count})',
    'debug.errors_only' => '[только ошибки]',
    'debug.empty' => '(записей журнала нет)',
    'debug.more' => '↑ ещё записей: {count}',
    'debug.help' => '[j/k] ход  [f] только ошибки  [c] очистить  [q] назад',
    'reports.cannot_access' => 'Нет доступа к отчётам о производительности: {message}',
    'reports.title' => 'Отчёты о производительности',
    'reports.categories' => 'Категории',
    'reports.no_data' => '(нет данных)',
    'reports.loading' => 'Загрузка отчётов…',
    'reports.loading_one' => 'Загрузка {caption}…',
    'reports.no_data_for' => 'Нет данных для {caption}',
    'reports.help' => '[j/k] строки  [h/l] категория  [[]/[]] отчёт  [,/.] столбец  [c] единица  [r] обновить  [x] экспорт  [q] назад',
    'reports.unavailable' => 'Отчёты о производительности недоступны',
    'reports.ensure' => 'Убедитесь, что используется MySQL 5.6.6+ с performance_schema=enabled и установленной схемой sys.',
    'conn.kill_cancelled' => 'Kill отменён',
    'conn.none_selected' => 'Подключение не выбрано',
    'conn.refuse_background' => 'Отказ в завершении фонового потока',
    'conn.verb_kill_query' => 'Завершение запроса',
    'conn.verb_kill' => 'Завершение',
    'conn.sent' => '{verb} отправлено подключению {id}',
    'conn.failed' => '{verb} не удалось для подключения {id}',
    'conn.confirm_verb_query' => 'Отменить выполняющийся запрос на',
    'conn.confirm_verb_kill' => 'KILL',
    'conn.confirm' => '{verb} подключение {id} ({user}@{host})?  [y] подтвердить   [любая другая клавиша] отмена',
    'conn.help_empty' => '[j/k] ход  [f] фильтр  [r] обновить',
    'conn.help_full' => '[j/k] ход  [K] kill  [X] kill запроса  [f] фильтр  [r] обновить',
    'conn.help_tabs' => '[tab/1-3] вкладка деталей  [esc] готово',
    'conn.footer_rows' => 'Соединений: {total}',
    'conn.tab_details' => 'Подробности',
    'conn.tab_attributes' => 'Атрибуты',
    'conn.tab_mdl' => 'MDL',
    'conn.detail_none' => 'Нет данных {tab} для потока {id}',
    'conn.detail_pending' => 'Поток {id}: нажмите [enter], чтобы загрузить {tab}',
    'conn.vars_fail' => 'Не удалось получить переменные сервера',
    'vars.load_fail' => 'Не удалось загрузить переменные: {message}',
    'vars.unknown_error' => 'Неизвестная ошибка',
    'vars.not_dynamic' => 'Ошибка 1238: \'{name}\' не динамическая — нажмите [p] для PERSIST_ONLY',
    'vars.new_value' => 'новое значение > ',
    'vars.edit_head' => 'Правка ({mode}) {name} (сейчас: {current})',
    'vars.scope_explain' => 'GLOBAL = только во время работы (теряется при перезапуске) · PERSIST = во время работы + файл конфигурации · PERSIST_ONLY = только файл конфигурации (применяется при следующем перезапуске)',
    'vars.edit_help' => 'Введите новое значение, [p] сменить режим, [Enter] подтвердить, [Esc] отмена',
    'reports.back' => '[q] назад',
    'err.dsn_empty' => 'DSN не может быть пустым',
    'err.dsn_no_separator' => 'Недопустимый DSN: отсутствует разделитель "://"',
    'err.driver_unsupported' => 'Неподдерживаемый драйвер: {driver}',
    'err.dsn_sqlite_invalid' => 'Недопустимый DSN SQLite',
    'err.dsn_parse_failed' => 'Недопустимый DSN: сбой parse_url()',
    'err.dsn_no_host' => 'Недопустимый DSN: отсутствует хост',
    'err.driver_choose' => 'Неподдерживаемый драйвер: {driver} — выберите один из {list}',
    'err.args_missing' => 'Не хватает обязательных аргументов: укажите --driver и --db (или используйте --dsn)',
    'err.opt_needs_value' => 'Параметру --{name} требуется значение',
    'err.opt_unknown' => 'Неизвестный параметр: --{name}',
    'err.csv_not_found' => 'CSV-файл не найден: {path}',
    'err.csv_unreadable' => 'Не удаётся прочитать CSV-файл \'{path}\': проверьте, что он существует и доступен для чтения',
    'err.csv_no_headers' => 'Не удаётся прочитать заголовки CSV из: {path}',
    'err.csv_no_columns' => 'В CSV-файле нет столбцов: {path}',
    'err.dest_unwritable' => 'Не удаётся открыть \'{path}\' для записи: проверьте, что каталог существует и доступен для записи',
    'err.export_buffer' => 'Не удалось создать буфер экспорта',
    'err.csv_partial' => 'Экспорт CSV таблицы {table} записал {written} из {expected} строк — таблица изменилась во время экспорта или драйвер проигнорировал окно пагинации; неполный файл не будет выдан за полный',
    'err.sql_partial' => 'SQL-дамп таблицы {table} записал {written} из {expected} строк — таблица изменилась во время дампа или драйвер проигнорировал окно пагинации; неполный файл не будет выдан за полный',
    'err.table_unreadable' => 'Таблица не найдена или недоступна для чтения: {table} ({message})',
    'err.dml_no_prepare' => 'это подключение не может выполнять подготовленные запросы',
    'err.dml_refused' => 'сервер отклонил запрос',
    'alert.connection_critical' => 'Использование соединений критически высокое',
    'alert.connection_elevated' => 'Использование соединений повышено',
    'alert.aborted_elevated' => 'Доля прерванных соединений повышена',
    'alert.thread_elevated' => 'Число работающих потоков повышено',
    'alert.slow_query_time' => 'Время медленного запроса установлено в {seconds} с',
    'alert.connections_at' => 'Соединений {pct}% от максимума ({connected}/{max})',
    'alert.connection_error_one' => 'Обнаружена {count} ошибка соединения',
    'alert.connection_error_other' => 'Обнаружено ошибок соединения: {count}',
    'alert.threshold_ratio_connection_warning' => 'Порог предупреждения по соединениям должен быть от 0.0 до 1.0',
    'alert.threshold_ratio_connection_critical' => 'Критический порог по соединениям должен быть от 0.0 до 1.0',
    'alert.threshold_ratio_thread_running' => 'Порог работающих потоков должен быть от 0.0 до 1.0',
    'alert.threshold_aborted_rate' => 'Порог доли прерываний должен быть >= 0.0',
    'alert.threshold_slow_query' => 'Порог медленных запросов должен быть >= 0.0',
    'alert.threshold_connection_errors' => 'Порог ошибок соединения должен быть >= 0',
    'history.err_mkdir' => 'Не удалось создать каталог истории: {dir}',
    'history.err_chmod' => 'Не удалось защитить файл истории: {path} (режим {mode})',
    'history.err_unusable' => 'Хранилище истории непригодно: {error} — удалите файл истории или исправьте его права для восстановления.',
    'query.cancelled' => 'Асинхронный запрос отменён',
    'tx.unknown' => 'Неизвестная команда {command} — :tx начинает, подтверждает или откатывает транзакцию',
    'tx.async_refusal' => ':tx привязан к асинхронному соединению; оператор с заполнителями не может выполняться на нём. Сначала подтвердите или откатите транзакцию либо выполните связываемый оператор при не открытом асинхронном :tx.',
    'tx.already_open' => 'Транзакция уже открыта — :tx commit или :tx rollback',
    'tx.no_tx' => 'Открытая транзакция отсутствует — :tx начнёт её',
    'tx.opened' => 'Транзакция начата — операторы идут в ней до :tx commit или :tx rollback',
    'tx.committed' => 'Транзакция подтверждена',
    'tx.rolled_back' => 'Транзакция откатана',
    'tx.arm_rollback' => 'ROLLBACK отбрасывает все изменения с момента BEGIN — нажмите клавишу запуска ещё раз для подтверждения',
    'tx.failed' => 'Команда транзакции завершилась ошибкой: {message}',
    'history.none' => 'Читать нечего — история состояний записывает только сессии MySQL (включается --history)',
    'history.empty' => 'Нет замеров за последние {minutes} мин — тренду нужно хотя бы два',
    'history.unreadable' => 'Хранилище истории нечитаемо: {message}',
    'history.status' => 'Тренд истории — {samples} строк за последние {minutes} мин',
    'query.timed_out' => 'Асинхронный запрос превысил время ожидания через {seconds} с',
    'reports.err_meta_missing' => 'Файл метаданных отчётов не найден: {path}',
    'reports.err_meta_read' => 'Не удалось прочитать файл метаданных отчётов: {path}',
    'reports.err_not_in_catalog' => 'Отчёт не найден в каталоге: {name}',
    'reports.err_view_unavailable' => 'Представление недоступно на этом сервере: {name}',
    'reports.err_loading' => 'Ошибка загрузки отчёта: {error}',
    'variables.err_meta_missing' => 'Файл метаданных переменных не найден: {path}',
    'variables.err_meta_read' => 'Не удалось прочитать файл метаданных переменных: {path}',
    'resilience.statement_timeout_default' => 'Время выполнения оператора истекло',
    'resilience.statement_timeout_after' => 'Время выполнения оператора истекло через {seconds} с',
    'variables.err_prepare' => 'Не удалось подготовить оператор на этом соединении',
    'variables.err_not_editable' => 'Переменная не редактируется',
    'variables.err_persist_mariadb' => 'Для сохранения требуется MariaDB 11.1+ — этот сервер не поддерживает SET PERSIST.',
    'variables.err_persist_mysql' => 'Для сохранения требуется MySQL 8.0.16+ — этот сервер не поддерживает SET PERSIST.',
    'conn.err_empty_user_mysql' => 'ReactMysqlConnection: пустое имя пользователя — отказ подключаться к MySQL под предполагаемым "root"; укажите пользователя явно',
    'conn.err_empty_user_pg' => 'ReactPostgresConnection: пустое имя пользователя — отказ подключаться к PostgreSQL под предполагаемым "postgres"; укажите пользователя явно',
    'conn.err_sslmode_unrecognised' => 'ReactPostgresConnection: нераспознанный sslmode "{mode}"; ожидается одно из {allowed} — молчаливый отброс опечатки понизит защиту до "prefer", допускающего открытый текст',
    'store.err_read' => 'Не удалось прочитать файл подключений: {path} (удалите его или исправьте права)',
    'store.err_json' => 'Файл подключений не является корректным JSON ({error}): {path}',
    'store.err_shape' => 'Файл подключений должен быть объектом JSON с картой "connections": {path}',
    'store.err_connections_type' => 'Значение "connections" должно быть объектом JSON имя -> настройки: {path}',
    'store.err_unknown' => 'Неизвестное подключение \'{name}\' — сохранённые подключения: {saved}',
    'store.none' => '(нет)',
    'store.err_pass_env_unset' => 'Подключение \'{name}\' берёт пароль из ${var} — экспортируйте её перед подключением',
    'store.err_mkdir' => 'Не удалось создать каталог подключений: {dir}',
    'store.err_write' => 'Не удалось записать файл подключений: {path}',
    'store.err_replace' => 'Не удалось заменить файл подключений: {path}',
    'store.err_entry_type' => 'Подключение \'{name}\' должно соответствовать объекту JSON с настройками',
    'store.err_plaintext_pass' => 'Подключение \'{name}\' хранит пароль \'pass\' открытым текстом — connections.json никогда не содержит секретов: замените на "pass-env": "VAR_NAME"',
    'store.err_unknown_setting' => 'У подключения \'{name}\' неизвестная настройка \'{field}\' — допустимы: {allowed}',
    'store.err_setting_type' => 'Настройка \'{field}\' подключения \'{name}\' должна быть строкой или числом',
    'store.err_setting_empty' => 'Настройка \'{field}\' подключения \'{name}\' не должна быть пустой',
    'store.err_needs_driver' => 'Подключению \'{name}\' нужен \'driver\'',
    'store.err_driver' => 'Подключение \'{name}\' использует неподдерживаемый драйвер \'{driver}\' — выберите один из: {allowed}',
    'store.err_port' => 'Настройка \'port\' подключения \'{name}\' должна быть числом',
    'store.err_pass_env' => 'Настройка \'pass-env\' подключения \'{name}\' должна быть именем переменной окружения',
    'store.err_name' => 'Недопустимое имя подключения \'{name}\' — используйте буквы, цифры, точку, дефис или подчёркивание (1-64 символа)',
    'store.err_secure' => 'Не удалось защитить {path} (режим {mode})',
    'db.err_dsn_semicolon' => 'Хост и имя базы данных не должны содержать \';\' — это разделитель параметров PDO DSN',
    'db.err_unknown_pg_ssl' => 'Неизвестный ssl-mode PostgreSQL: {mode}',
    'db.err_unknown_mysql_ssl' => 'Неизвестный ssl-mode MySQL: {mode}',
    'db.err_pg_driver' => 'Нельзя подключиться к драйверу, отличному от PostgreSQL, через коннектор PostgreSQL',
    'db.err_mysql_driver' => 'Коннектор MySQL принимает только драйвер mysql (получен \'{driver}\')',
    'db.err_reconnect' => 'Не удалось переподключиться после ошибки соединения: {error}',
    'db.err_quote_no_connection' => 'Невозможно экранировать без соединения',
    'dml.err_key_required' => 'требуется ключ строки: оператор, который мог бы затронуть более одной строки, отклонён',
    'dml.err_key_null' => 'столбец ключа {column} равен NULL: строку невозможно адресовать',
    'dml.err_empty_table' => 'имя таблицы не должно быть пустым',
    'dml.err_empty_column' => 'имя столбца не должно быть пустым',
    'dml.err_empty_key_column' => 'имя столбца ключа не должно быть пустым',
    'status.already_saved' => 'уже сохранено ({count})',
    'status.not_in_favorites' => 'нет в избранном ({count})',
    'status.gtid_mariadb' => 'GTID_MODE недоступен: в MariaDB нет переменной gtid_mode.',
    'status.gtid_version' => 'GTID_MODE требует MySQL 5.7.6 или новее (сервер {version}).',
    'caption.blocks_hit' => 'Попадания блоков',
    'caption.blocks_read' => 'Прочитано блоков',
    'caption.buffer_pool_read_reqs' => 'Запросы чтения буферного пула',
    'caption.buffer_pool_usage' => 'Использование буферного пула',
    'caption.buffer_pool_write_reqs' => 'Запросы записи буферного пула',
    'caption.bytes_in' => 'Принято байт',
    'caption.bytes_out' => 'Отправлено байт',
    'caption.cache_hit_rate' => 'Доля попаданий в кэш',
    'caption.commits' => 'Фиксации',
    'caption.connections' => 'Соединения',
    'caption.deadlocks' => 'Взаимоблокировки',
    'caption.disk_reads_not_from_pool' => 'Чтения с диска (не из пула)',
    'caption.disk_write_requests' => 'Запросы записи на диск',
    'caption.doublewrite_writes' => 'Записи doublewrite',
    'caption.innodb_disk_reads' => 'Чтения диска InnoDB',
    'caption.innodb_disk_writes' => 'Записи диска InnoDB',
    'caption.insert_buffer' => 'Буфер вставки',
    'caption.pages_created' => 'Создано страниц',
    'caption.pages_flushed' => 'Сброшено страниц',
    'caption.pages_read' => 'Прочитано страниц',
    'caption.read_ahead' => 'Упреждающее чтение',
    'caption.redo_log_bytes_written' => 'Записано байт redo-лога',
    'caption.redo_log_writes' => 'Записи redo-лога',
    'caption.rollbacks' => 'Откаты',
    'caption.row_lock_time' => 'Время блокировки строк',
    'caption.row_lock_waits' => 'Ожидания блокировок строк',
    'caption.shared_buffers' => 'Разделяемые буферы',
    'caption.sql_statements' => 'SQL-операторы',
    'caption.table_open_cache' => 'Кэш открытых таблиц',
    'caption.temp_bytes' => 'Временные байты',
    'caption.temp_files' => 'Временные файлы',
    'caption.transactions' => 'Транзакции',
    'caption.tuples_fetched' => 'Получено кортежей',
    'caption.tuples_returned' => 'Возвращено кортежей',
    'caption.traffic' => 'Трафик',
    'caption.key_efficiency' => 'Эффективность ключей',
    'caption.selects_per_second' => 'SELECT в секунду',
    'caption.innodb_buffer_usage' => 'Использование буфера InnoDB',
    'caption.innodb_reads_per_second' => 'Чтений InnoDB в секунду',
    'caption.innodb_writes_per_second' => 'Записей InnoDB в секунду',
    'widget.tip.bytes_in' => 'Входящий трафик: всего {Bytes_received} байт',
    'widget.tip.bytes_out' => 'Исходящий трафик: всего {Bytes_sent} байт',
    'widget.tip.client_connections' => 'Клиентские соединения: {Threads_connected}',
    'widget.tip.connections_level' => 'Уровень соединений относительно max_connections',
    'widget.tip.table_open_cache' => 'Доля попаданий в кэш открытых таблиц',
    'widget.tip.sql_statements' => 'Частота операторов SQL: select / insert / update / delete / create / alter / drop',
    'widget.tip.buffer_pool_usage' => 'Использование буферного пула InnoDB в процентах (по байтам)',
    'widget.tip.buffer_pool_read_reqs' => 'Запросов чтения буферного пула InnoDB в секунду',
    'widget.tip.buffer_pool_write_reqs' => 'Запросов записи буферного пула InnoDB в секунду',
    'widget.tip.disk_reads_not_from_pool' => 'Чтений буферного пула InnoDB с диска в секунду',
    'widget.tip.innodb_disk_writes' => 'Байт данных InnoDB, записанных на диск в секунду',
    'widget.tip.disk_write_requests' => 'Запросов записи в файлы данных InnoDB в секунду',
    'widget.tip.innodb_disk_reads' => 'Байт данных InnoDB, прочитанных с диска в секунду',
    'widget.tip.row_lock_waits' => 'Ожиданий блокировок строк InnoDB в секунду',
    'widget.tip.row_lock_time' => 'Время блокировок строк InnoDB в секунду (миллисекунды)',
    'widget.tip.pages_flushed' => 'Страниц InnoDB сброшено в секунду',
    'widget.tip.pages_created' => 'Страниц InnoDB создано в секунду',
    'widget.tip.pages_read' => 'Страниц InnoDB прочитано в секунду',
    'widget.tip.insert_buffer' => 'Размер буфера вставки InnoDB (страницы)',
    'widget.tip.read_ahead' => 'Упреждающее чтение буферного пула InnoDB в секунду',
    'widget.tip.redo_log_bytes_written' => 'Байт redo-лога InnoDB, записанных в секунду',
    'widget.tip.redo_log_writes' => 'Записей redo-лога InnoDB в секунду',
    'widget.tip.doublewrite_writes' => 'Записей doublewrite InnoDB в секунду',
    'widget.tip.alter_rate' => 'Частота команд ALTER (все Com_alter_*)',
    'widget.tip.create_rate' => 'Частота команд CREATE (все Com_create_*)',
    'widget.tip.drop_rate' => 'Частота команд DROP (все Com_drop_*)',
    'widget.tip.select_rate' => 'Частота SELECT',
    'widget.tip.insert_rate' => 'Частота INSERT',
    'widget.tip.update_rate' => 'Частота UPDATE',
    'widget.tip.delete_rate' => 'Частота DELETE',
    'widget.tip.tuples_fetched_total' => 'Строк получено из БД: всего {tup_fetched}',
    'widget.tip.tuples_fetched_rate' => 'Частота получения строк',
    'widget.tip.tuples_returned_total' => 'Строк возвращено клиенту: всего {tup_returned}',
    'widget.tip.tuples_returned_rate' => 'Частота возврата строк',
    'widget.tip.blocks_read_total' => 'Прочитано блоков диска: всего {blks_read}',
    'widget.tip.blocks_hit_total' => 'Попаданий в буферный кэш: всего {blks_hit}',
    'widget.tip.active_backends' => 'Активных бэкендов: {numbackends}',
    'widget.tip.transaction_rates' => 'Частота транзакций: фиксации / откаты',
    'widget.tip.commit_rate' => 'Частота фиксации транзакций',
    'widget.tip.rollback_rate' => 'Частота откатов транзакций',
    'widget.tip.tuple_insert_rate' => 'Частота вставки кортежей',
    'widget.tip.tuple_update_rate' => 'Частота обновления кортежей',
    'widget.tip.tuple_delete_rate' => 'Частота удаления кортежей',
    'widget.tip.deadlock_rate' => 'Частота взаимоблокировок',
    'widget.tip.shared_buffers' => 'Настройка shared_buffers PostgreSQL (размер буферного пула)',
    'widget.tip.cache_hit_rate' => 'Доля попаданий в буферный кэш: blks_hit / (blks_hit + blks_read)',
    'widget.tip.temp_files' => 'Частота создания временных файлов',
    'widget.tip.temp_bytes' => 'Байт, записанных во временные файлы, в секунду',
    'dash.data_written' => 'записано данных {kb} кБ/с',
    'dash.writes_ops' => 'записей {n} оп/с',
    'dash.log_written' => 'записано лога {kb} кБ/с',
    'dash.read_reqs' => 'запросов чтения {n} стр/с',
    'dash.write_reqs' => 'запросов записи {n} стр/с',
    'dash.disk_reads' => 'чтений с диска {n} /с',
    'metrics.busy_proxy' => 'индикатор загрузки {pct}%',
    'metrics.cpu_load' => 'нагрузка ЦП {load}',
    'metrics.no_samples' => 'пока нет данных',
    'metrics.connections_count' => '{count} соединений',
    'metrics.traffic_rate' => '{kb} кб/с',
    'metrics.server_metrics' => 'Метрики сервера',
    'explain.query_block' => 'БЛОК ЗАПРОСА #{id} (стоимость: {cost})',
    'variables.footer_tree' => '[j/k] дерево',
    'variables.footer_rows' => '[j/k] строки',
    'variables.footer_categories' => '[c] категории',
    'variables.footer_edit' => '[Enter/e] изменить (динамические)',
    'variables.footer_rw_filter' => '[w] фильтр rw',
    'variables.footer_search' => '[s] поиск',
    'variables.footer_back' => '[q] назад',
    'srv.title' => 'Состояние сервера',
    'srv.features' => 'Возможности',
    'srv.stored_programs' => 'Хранимые программы',
    'srv.directories' => 'Каталоги',
    'srv.data_directory' => 'Каталог данных',
    'srv.temp_directory' => 'Временный каталог',
    'srv.log_directory' => 'Каталог журналов',
    'srv.pid_file' => 'PID-файл',
    'srv.tls_active' => 'TLS активен',
    'srv.tls_cipher' => 'Шифр TLS',
    'srv.tls_version' => 'Версия TLS',
    'srv.ssl_support' => 'Поддержка SSL',
    'srv.ssl_ca' => 'SSL CA',
    'srv.ssl_cert' => 'Сертификат SSL',
    'srv.ssl_key' => 'Ключ SSL',
    'srv.tls_secure' => 'TLS / защищённое соединение',
    'srv.replication' => 'Репликация',
    'srv.repl_denied' => 'Недостаточно прав (REPLICATION CLIENT)',
    'srv.repl_error' => 'Ошибка доступа к состоянию репликации',
    'srv.not_configured' => 'Не настроено',
    'srv.channel' => 'Канал',
    'srv.source_host' => 'Хост источника',
    'srv.source_port' => 'Порт источника',
    'srv.replica_io' => 'IO реплики работает',
    'srv.replica_sql' => 'SQL реплики работает',
    'srv.seconds_behind' => 'Секунд отставания от источника',
    'srv.relay_log_file' => 'Файл relay-лога',
    'srv.relay_pos' => 'Позиция relay',
    'srv.repl_channel_title' => 'Репликация › {channel}',
    'srv.default' => 'По умолчанию',
    'srv.firewall' => 'Брандмауэр',
    'srv.mysql_firewall' => 'Брандмауэр MySQL',
    'srv.caught_up' => '0 с (синхронизировано)',
    'srv.host' => 'Хост',
    'srv.socket' => 'Сокет',
    'srv.port' => 'Порт',
    'srv.version' => 'Версия',
    'srv.uptime' => 'Время работы',
    'srv.running_since' => 'Работает с',
    'srv.unknown' => 'Неизвестно',
    'srv.server_information' => 'Сведения о сервере',
    'perf.tab_easy_setup' => 'Простая настройка',
    'perf.tab_instruments' => 'Инструменты',
    'perf.tab_consumers' => 'Потребители',
    'perf.tab_actors' => 'Акторы',
    'perf.tab_objects' => 'Объекты',
    'perf.tab_threads' => 'Потоки',
    'perf.tab_options' => 'Параметры',
    'perf.title' => 'Performance Schema',
    'perf.read_only' => '[ТОЛЬКО ЧТЕНИЕ]',
    'perf.nothing_to_commit' => 'Нечего применять',
    'perf.commit_planning_failed' => 'Не удалось спланировать применение: {error}',
    'perf.err_prepare' => 'Не удалось подготовить оператор: {sql}',
    'perf.committed_one' => 'Применён {count} оператор',
    'perf.committed_other' => 'Применено операторов: {count}',
    'perf.applied_one' => '{label} применено — {count} оператор',
    'perf.applied_other' => '{label} применено — операторов: {count}',
    'perf.commit_failed' => '{label}: сбой на операторе {position} из {total}: {error} — предыдущие операторы применены, состояние сервера частичное.',
    'perf.err_access_denied' => 'Доступ запрещён: не хватает необходимых прав',
    'perf.err_not_enabled' => 'Performance Schema не включена',
    'perf.err_cannot_connect' => 'Не удалось подключиться к базе данных',
    'perf.state_fully' => 'Полностью включено',
    'perf.state_default' => 'Настройка по умолчанию',
    'perf.state_custom' => 'Пользовательская настройка',
    'perf.state_disabled' => 'Отключено',
    'perf.state_unknown' => 'Неизвестно',
    'perf.current_state' => 'Текущее состояние: {state}',
    'perf.readonly_note' => '(Режим только чтения - нет прав на изменение)',
    'perf.keys_hint' => 'Клавиша "[" Включить Performance Schema полностью   Клавиша "]" Отключить   Клавиша "." Сбросить по умолчанию',
    'perf.default_instruments' => 'Инструменты по умолчанию: stage/%, statement/%, wait/%',
    'perf.default_consumers' => 'Потребители по умолчанию: events_statements_history, events_waits_history и др.',
    'perf.none_instruments' => '(инструменты недоступны)',
    'perf.none_consumers' => '(потребители недоступны)',
    'perf.none_actors' => '(акторы не настроены)',
    'perf.none_objects' => '(правила объектов не настроены)',
    'perf.none_threads' => '(потоки недоступны)',
    'perf.total_instruments_one' => 'Всего: {count} инструмент',
    'perf.total_instruments_other' => 'Всего: {count} инструментов',
    'perf.total_consumers_one' => 'Всего: {count} потребитель',
    'perf.total_consumers_other' => 'Всего: {count} потребителей',
    'perf.total_actors_one' => 'Всего: {count} актор',
    'perf.total_actors_other' => 'Всего: {count} акторов',
    'perf.total_objects_one' => 'Всего: {count} правило объекта',
    'perf.total_objects_other' => 'Всего: {count} правил объектов',
    'perf.total_threads_one' => 'Всего: {count} поток',
    'perf.total_threads_other' => 'Всего: {count} потоков',
    'perf.col_thread_id' => 'ID потока',
    'perf.col_name' => 'Имя',
    'perf.col_type' => 'Тип',
    'perf.col_user' => 'Пользователь',
    'perf.timer_options' => 'Параметры таймера',
    'perf.none_timers' => '(таймеры недоступны - только чтение)',
    'perf.col_timer_name' => 'Имя таймера',
    'perf.col_implementation' => 'Реализация',
    'perf.col_scale_factor' => 'Коэффициент масштаба',
    'perf.timer_readonly_note' => 'Конфигурация таймера доступна только для чтения (определяется сборкой сервера)',
    'perf.footer_nav' => '[j/k] навигация  [Space] переключить',
    'perf.footer_actions' => '  [c] подготовить применение ([y] выполнить)  [r] отменить',
    'perf.footer_back' => '  [q] назад',
    'perf.pending_one' => 'Ожидает: {count} изменение',
    'perf.pending_other' => 'Ожидает: {count} изменений',
    'cli.err_not_tty' => 'этот запускатель управляет интерактивным терминалом и отказывается выводить ANSI в канал (код выхода 2) — запустите его в pty (например, script -qec \'candy-sql app.sqlite\' /dev/null) или рендерите без интерфейса из кода библиотеки (ResultTable::renderPlain()).',
    'cli.history_disabled' => 'запись истории ОТКЛЮЧЕНА ({path}): {error}',
    'cli.tls_sync' => 'ssl-mode \'{mode}\' требует проверенного TLS — административный транспорт ReactPHP не может это обеспечить, поэтому живое обновление администрирования ОТКЛЮЧЕНО, а запросы и загрузка таблиц выполняются синхронно поверх TLS-соединения.',
    'cli.no_connection_selected' => 'подключение не выбрано — укажите путь, DSN или --connect=<name>',
    'cli.usage_line' => 'ИСПОЛЬЗОВАНИЕ: candy-sql [OPTIONS] [path-or-dsn]',
    'cli.usage_help_line' => '       candy-sql --help   # полная справка по использованию',
    'cli.tip_saved_connections' => '       Совет: сохраните именованные подключения в {path} и запускайте с --connect=<name>.',
    'help.summary' => 'candy-sql - Терминальный SQL-клиент для SQLite, MySQL и PostgreSQL',
    'help.usage' => 'ИСПОЛЬЗОВАНИЕ
  candy-sql [OPTIONS] [path-or-dsn]',
    'help.arguments' => 'АРГУМЕНТЫ
  path-or-dsn
    Путь к файлу базы SQLite, например: app.sqlite
    Или строка DSN, например:  mysql://user:pass@localhost:3306/dbname

  Если аргументы не указаны вовсе: в интерактивном терминале при наличии
  сохранённых подключений их предлагает селектор; иначе печатается
  короткая строка использования, и процесс завершается со статусом 2
  (неверный вызов) — запустите --help, чтобы увидеть этот полный экран.',
    'help.options' => 'ПАРАМЕТРЫ
  --help, -h
    Показать этот экран справки.

  --version, -V
    Показать номер версии.

  --connect=<name>
    Подключиться к записи с указанным именем из файла сохранённых подключений
    ($XDG_CONFIG_HOME/candy-sql/connections.json, по умолчанию
    $HOME/.config/candy-sql/connections.json). Нельзя сочетать с явными
    аргументами подключения. Пароли никогда не хранятся на диске: запись
    называет свой секрет через "pass-env", а переменная читается при
    подключении. См. СОХРАНЁННЫЕ ПОДКЛЮЧЕНИЯ ниже.',
    'help.option_dsn' => '  --dsn=<dsn>
    Полная строка подключения DSN.
    Формат: <driver>://<user>:<pass>@<host>:<port>/<dbname>[?ssl-mode=<mode>]
    Примеры:
      mysql://root:secret@localhost:3306/mydb?ssl-mode=require
      pgsql://postgres:pass@db.example.com:5432/production
      sqlite:///var/data/app.sqlite
      sqlite://:memory:',
    'help.option_params' => '  --driver=<driver>
  --db=<dbname>
  --host=<host>
  --port=<port>
  --user=<user>
  --pass=<pass>
  --ssl-mode=<mode>
    Отдельные параметры подключения (все, кроме --driver и --db, необязательны).
    --driver должен быть одним из: sqlite, mysql, pgsql
    --ssl-mode по умолчанию "prefer" для MySQL. "require" и "verify_*"
    включают TLS с проверкой сертификата сервера; доверие к УЦ нужно
    настроить на стороне сервера или в my.cnf (см. README). В этих
    проверяемых режимах транспорт ReactPHP, допускающий открытый текст,
    отклоняется — запросы выполняются синхронно поверх TLS-соединения, а
    живое обновление админ-панели отключено (об этом сообщают уведомление
    при запуске и строка состояния приложения).
    Предпочитайте CANDY_SQL_PASS вместо --pass=, чтобы пароль не попал в
    командную строку процесса (видимую в ps).',
    'help.examples' => 'ПРИМЕРЫ
  # SQLite (по умолчанию — простой путь или DSN)
  candy-sql app.sqlite
  candy-sql sqlite:///var/data/app.sqlite
  candy-sql sqlite://:memory:

  # MySQL через DSN
  candy-sql mysql://root:secret@localhost:3306/mydb
  candy-sql --dsn=mysql://root:secret@localhost:3306/mydb

  # MySQL через отдельные параметры
  CANDY_SQL_PASS=secret candy-sql --driver=mysql --host=localhost --port=3306 --user=root --db=mydb

  # PostgreSQL
  candy-sql pgsql://postgres:pass@db.example.com:5432/mydb
  candy-sql --driver=pgsql --host=db.example.com --port=5432 --user=postgres --pass=pass --db=mydb',
    'help.saved_intro' => 'СОХРАНЁННЫЕ ПОДКЛЮЧЕНИЯ
  Перечислите именованные серверы один раз и подключайтесь к ним всегда:

    $HOME/.config/candy-sql/connections.json  (каталог 0700, файл 0600)',
    'help.saved_fields' => '  Поля: driver (sqlite|mysql|pgsql), host, port, user, db, ssl-mode,
  pass-env. Любое другое поле отклоняется, а поле "pass" с открытым
  текстом отклоняется всегда — укажите вместо него переменную в pass-env.
  Запуск без аргументов в интерактивном терминале показывает эти записи
  в виде селектора; --connect=<name> подключает к одной напрямую.',
    'help.editing' => 'РЕДАКТИРОВАНИЕ
  Панель Rows предпросмотра TABLE — редактируемая сетка: h/l (или ←/→)
  двигают курсор ячейки, а три сочетания меняют данные — каждое
  показывает точную инструкцию в строке состояния и ничего не записывает,
  пока Enter не подтвердит:

    e   изменить ячейку под курсором (Ctrl+N задаёт NULL)
    o   вставить строку (Enter проходит по столбцам; пустой ввод
        оставляет столбцу его DEFAULT, Ctrl+N сохраняет NULL)
    D   удалить строку под курсором

  Строки адресуются только по полному PRIMARY KEY: таблица без него,
  ключ NULL/двоичный, двоичная ячейка и любой результат запроса
  отклоняются с именованной строкой состояния. Значения — связанные
  параметры; каждая запись выполняется в транзакции, которая откатывается,
  если затронута не ровно одна строка (UPDATE, записывающий уже имеющееся
  значение, сообщается как отсутствие изменений). Esc отменяет открытую
  строку редактирования.',
    'help.editing_readonly' => '  --read-only
    Отключает сочетания редактирования на время сеанса. Это страхует от
    случайности; оно не фильтрует инструкции панели Query — для жёсткой
    гарантии подключайтесь как пользователь БД только для чтения.',
    'help.history' => 'ИСТОРИЯ
  По умолчанию каждый снимок опроса администрирования записывается в
  $HOME/.candy-sql/history.db (каталог 0700 / файл 0600) как автономный
  журнал аудита. Страницы Dashboard и Reports в приложении не читают
  этот файл — они опрашивают живой сервер.',
    'help.history_flags' => '  --no-history
    Полностью отключить запись (на диск ничего не пишется).

  --history=<path>
    Хранить снимки в <path> вместо расположения по умолчанию.',
    'help.keyboard' => 'ГОРЯЧИЕ КЛАВИШИ (TUI)
  Tab          Переключает фокус между панелями (Tables → Rows → Query → Admin)
  ↑ / ↓        Перемещение по строкам списка (или j/k) — в панели Tables сдвиг
               только локальный; предпросмотр никогда не загружается
  /            (Панель Tables) открывает строку живого фильтра по именам таблиц;
               буквы удлиняют её, ↑/↓ двигают курсор, Enter подтверждает и
               загружает, Backspace правит, Esc отменяет и очищает
  Enter        Загружает строки выбранной таблицы
  Space        Загружает строки выбранной таблицы (псевдоним Enter)
  PgDn / PgUp  (Панель Tables/Rows, на предпросмотре таблицы) листает предпросмотр
               окнами по 100 строк — лимит просмотра стал размером страницы
  Ctrl+Enter   Выполняет текущий запрос
  Ctrl+R       Выполняет текущий запрос
  Ctrl+E       Выполняет текущий запрос
  EXPLAIN …    (Редактор Query, ведущее ключевое слово) набранный EXPLAIN идёт через
               ExplainView: панель Rows показывает цветное дерево плана, а не плоскую
               сетку провайдера — и любой модификатор ANALYZE УДАЛЯЕТСЯ, инспектор
               никогда не выполняет то, что исследует
  e / o / D    (Панель Rows, предпросмотр таблицы) изменить ячейку / вставить
               строку / удалить строку — см. РЕДАКТИРОВАНИЕ; h/l двигают курсор ячейки
  Ctrl+Space   Дополняет у курсора (редактор Query): ключевые слова SQL, имена таблиц
               после FROM/JOIN/INTO/UPDATE и столбцы по контексту (WHERE/SELECT/ORDER BY,
               с префиксом `alias.` / `table.`, список INSERT INTO t (...)) из загруженной
               схемы. Один кандидат дополняется, общий префикс продвигается, иначе
               строка состояния перечисляет кандидатов
  Ctrl+F       Добавляет текущий запрос в список избранного (только состояние сеанса —
               ни одна панель его не показывает, и он не сохраняется)
  Ctrl+Shift+F Удаляет текущий запрос из списка избранного
  1-8          Переход к панели администрирования (только при фокусе на панели Admin)
  q            Выход из панелей Tables/Rows; из Admin возвращает в Tables
  x            (Tables/Rows, живой результат) экспортирует текущие строки по пути CSV
               — защита от перезаписи действует, пока Enter не подтвердит
  i            (Tables/Rows) импортирует файл CSV в именованную таблицу
  Ctrl+S       Экспортирует живой результат/предпросмотр в CSV из любой панели
  Esc          Выход из панелей Tables/Rows; отменяет открытый диалог Admin
  Backspace    Удаляет символ перед курсором (редактор Query)',
    'help.see_also' => 'СМ. ТАКЖЕ
  https://github.com/sugarcraft/candy-sql',
];
